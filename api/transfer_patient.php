<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if($_SERVER['REQUEST_METHOD']!=='POST'){
    http_response_code(405);
    echo json_encode(['error'=>'POST only']);
    exit;
}
requireDoctor();

$data=json_decode(file_get_contents('php://input'),true);
if(!is_array($data)){
    http_response_code(400);
    echo json_encode(['error'=>'Invalid request.']);
    exit;
}
if(!is_string($data['csrf_token']??null)||!validateCSRFToken($data['csrf_token'])){
    http_response_code(403);
    echo json_encode(['error'=>'This request expired. Reload the consultation and try again.']);
    exit;
}
$triageId=filter_var($data['triage_id']??null,FILTER_VALIDATE_INT);
$department=is_string($data['department']??null)?trim($data['department']):'';
$reason=is_string($data['reason']??null)?trim($data['reason']):'';
$db=db();
if(!$triageId||$triageId<1||!in_array($department,hospitalDepartments($db),true)
    ||$reason===''||mb_strlen($reason,'UTF-8')>1000){
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid destination and enter a referral reason (up to 1,000 characters).']);
    exit;
}

$actorId=(int)($_SESSION['uid']??0);
$routine=routineTriageSql();
$inTransaction=false;
try{
    ensureTriageReferralSchema($db);
    if(!$db->begin_transaction())throw new RuntimeException('Unable to begin patient transfer: '.$db->error);
    $inTransaction=true;
    $currentStmt=$db->prepare("SELECT tr.department,tr.status,tr.doctor_id,tr.dss_category,tr.ai_class,tr.mews_total,
            tr.pwd,tr.dss_priority_score,$routine AS routine_case,p.id AS patient_id,p.first_name,p.last_name,q.queue_class
        FROM triage_records tr JOIN patients p ON p.id=tr.patient_id
        LEFT JOIN queue q ON q.triage_id=tr.id
        WHERE tr.id=? FOR UPDATE");
    if(!$currentStmt)throw new RuntimeException('Unable to prepare patient transfer: '.$db->error);
    $currentStmt->bind_param('i',$triageId);
    if(!$currentStmt->execute())throw new RuntimeException('Unable to load patient for transfer: '.$currentStmt->error);
    $current=$currentStmt->get_result()->fetch_assoc();
    $currentStmt->close();
    if(!doctorCanAccessTriage($db,$triageId,$actorId)){
        $db->rollback();$inTransaction=false;
        http_response_code(403);
        echo json_encode(['error'=>'You are not authorized to transfer this patient.']);
        exit;
    }
    if(!$current){
        $db->rollback();$inTransaction=false;
        http_response_code(404);
        echo json_encode(['error'=>'Patient record not found.']);
        exit;
    }
    $currentCategory=(int)($current['dss_category']??0);
    if(in_array($current['status'],['Completed','Done','Draft'],true)||!$current['routine_case']){
        $db->rollback();$inTransaction=false;
        http_response_code(409);
        echo json_encode(['error'=>'Only active non-emergency consultations can be transferred here. Emergency cases must use the Emergency Queue.']);
        exit;
    }
    if((int)($current['doctor_id']??0)!==$actorId||!in_array($current['status'],['In Consultation','In Progress'],true)){
        $db->rollback();$inTransaction=false;
        http_response_code(409);
        echo json_encode(['error'=>'Only the doctor currently handling this active consultation can transfer it.']);
        exit;
    }
    $fromDepartment=trim((string)($current['department']??''))?:'OPD';
    $isEmergencyTransfer=isEmergencyDepartment($department);
    $history=$db->prepare("INSERT INTO triage_referrals
        (triage_id,from_department,to_department,from_doctor_id,to_doctor_id,referred_by,reason)
        VALUES (?,?,?,?,NULL,?,?)");
    if(!$history)throw new RuntimeException('Unable to prepare referral history: '.$db->error);
    $history->bind_param('issiis',$triageId,$fromDepartment,$department,$actorId,$actorId,$reason);
    if(!$history->execute())throw new RuntimeException('Unable to save referral history: '.$history->error);
    $history->close();

    if($isEmergencyTransfer){
        $emergencyPriority=triagePriorityScore(2,(int)($current['mews_total']??0));
        $update=$db->prepare("UPDATE triage_records
            SET department=?,doctor_id=NULL,status='Waiting',disposition='ER Referral',
                ai_class='EMERGENCY',dss_category=2,dss_acuity='Emergent',dss_department='ER',
                dss_alert='ER NOW',dss_priority_score=?,updated_at=NOW()
            WHERE id=?");
        if(!$update)throw new RuntimeException('Unable to prepare Emergency classification: '.$db->error);
        $update->bind_param('sii',$department,$emergencyPriority,$triageId);
    }else{
        $update=$db->prepare("UPDATE triage_records SET department=?,doctor_id=NULL,status='Waiting',updated_at=NOW() WHERE id=?");
        if(!$update)throw new RuntimeException('Unable to prepare patient reassignment: '.$db->error);
        $update->bind_param('si',$department,$triageId);
    }
    if(!$update->execute())throw new RuntimeException('Unable to reassign patient: '.$update->error);
    $update->close();
    $queueUpdate=$db->prepare($isEmergencyTransfer
        ?"UPDATE queue SET status='Completed',called_at=NULL WHERE triage_id=? AND status<>'Completed'"
        :"UPDATE queue SET status='Waiting',called_at=NULL WHERE triage_id=?");
    if(!$queueUpdate)throw new RuntimeException('Unable to prepare queue reassignment: '.$db->error);
    $queueUpdate->bind_param('i',$triageId);
    if(!$queueUpdate->execute())throw new RuntimeException('Unable to update the destination queue: '.$queueUpdate->error);
    $queueUpdate->close();
    if(!$isEmergencyTransfer&&$current['queue_class']===null){
        $category=$currentCategory>=3&&$currentCategory<=5?$currentCategory:null;
        addToQueue($triageId,$current['ai_class'],(bool)$current['pwd'],$category,$current['dss_priority_score']);
    }
    if($isEmergencyTransfer){
        $emergencyInsert=$db->prepare("INSERT INTO emergency_queue
            (patient_id,triage_id,classified_at,emergency_status)
            VALUES (?,?,NOW(),'Pending')
            ON DUPLICATE KEY UPDATE classified_at=VALUES(classified_at),emergency_status='Pending',
                acknowledged_by=NULL,acknowledged_at=NULL,destination=NULL,
                destination_updated_by=NULL,destination_updated_at=NULL,completed_at=NULL,outcome_notes=NULL");
        if(!$emergencyInsert)throw new RuntimeException('Unable to prepare Emergency Queue entry: '.$db->error);
        $patientId=(int)$current['patient_id'];
        $emergencyInsert->bind_param('ii',$patientId,$triageId);
        if(!$emergencyInsert->execute())throw new RuntimeException('Unable to add patient to the Emergency Queue: '.$emergencyInsert->error);
        $emergencyInsert->close();

        $emergencyLookup=$db->prepare('SELECT emergency_id FROM emergency_queue WHERE triage_id=? LIMIT 1');
        if(!$emergencyLookup)throw new RuntimeException('Unable to prepare Emergency Queue lookup: '.$db->error);
        $emergencyLookup->bind_param('i',$triageId);
        if(!$emergencyLookup->execute())throw new RuntimeException('Unable to load Emergency Queue entry: '.$emergencyLookup->error);
        $emergencyRecord=$emergencyLookup->get_result()->fetch_assoc();
        $emergencyLookup->close();
        if(!$emergencyRecord)throw new RuntimeException('Emergency Queue entry was not created.');
        $emergencyId=(int)$emergencyRecord['emergency_id'];
        $eventNotes='Referred from '.$fromDepartment.' to ER. Reason: '.$reason;
        $emergencyEvent=$db->prepare("INSERT INTO emergency_queue_events
            (emergency_id,event_type,new_value,changed_by,notes,changed_at)
            VALUES (?,'classified','Pending',?,?,NOW())");
        if(!$emergencyEvent)throw new RuntimeException('Unable to prepare Emergency referral history: '.$db->error);
        $emergencyEvent->bind_param('iis',$emergencyId,$actorId,$eventNotes);
        if(!$emergencyEvent->execute())throw new RuntimeException('Unable to record Emergency referral history: '.$emergencyEvent->error);
        $emergencyEvent->close();
    }
    if(!$db->commit())throw new RuntimeException('Unable to complete patient transfer: '.$db->error);
    $inTransaction=false;
    $patientName=formatPatientName($current['first_name'].' '.$current['last_name']);
    $details='Transferred '.$patientName.' (triage record #'.$triageId.') from '.$fromDepartment.' to '.$department.'. Reason: '.$reason;
    writeAuditLog($db,'patient_referred','triage_records',$triageId,$details);
    echo json_encode([
        'success'=>true,
        'department'=>$department,
        'emergency_queue'=>$isEmergencyTransfer,
        'view'=>($current['queue_class']??'')==='N'?'opd':'urgent'
    ]);
}catch(Throwable $error){
    if($inTransaction)$db->rollback();
    http_response_code(500);
    echo json_encode(['error'=>$error->getMessage()]);
}

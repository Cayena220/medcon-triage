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
$triageId=(int)($data['triage_id']??0);
$action=is_string($data['action']??null)?trim($data['action']):'save';
if(!$triageId||!in_array($action,['save','complete','approve_prescription'],true)){
    http_response_code(400);
    echo json_encode(['error'=>'Invalid consultation request.']);
    exit;
}
$textField=static function($key)use($data){
    $value=$data[$key]??'';
    return is_string($value)?trim($value):'';
};
$diagnosis=$textField('diagnosis');
$assessmentNotes=$textField('assessment_notes');
$testsProcedures=$textField('tests_procedures');
$followUpInstructions=$textField('follow_up_instructions');
$prescription=$textField('prescription');
foreach([
    'diagnosis'=>$diagnosis,
    'assessment_notes'=>$assessmentNotes,
    'tests_procedures'=>$testsProcedures,
    'follow_up_instructions'=>$followUpInstructions,
    'prescription'=>$prescription
] as $field=>$value){
    $maximumLength=$field==='prescription'?2000:($field==='diagnosis'?1000:20000);
    if(mb_strlen($value,'UTF-8')>$maximumLength){
        http_response_code(400);
        echo json_encode(['error'=>'Field length limit exceeded: diagnosis 1,000 characters, prescription 2,000, and other fields 20,000.']);
        exit;
    }
}
$disposition=$textField('final_disposition');
$validDispositions=['','OPD','Outpatient follow-up','Admit','Discharged','For Labs'];
if(!in_array($disposition,$validDispositions,true)){
    http_response_code(400);
    echo json_encode(['error'=>'Invalid patient disposition.']);
    exit;
}
$status=$action==='complete'?'Completed':'In Consultation';
if($action==='approve_prescription'&&$prescription===''){
    http_response_code(400);
    echo json_encode(['error'=>'Enter a prescription before approving it.']);
    exit;
}

$db=db();
$doctorId=(int)($_SESSION['uid']??0);
$routine=routineTriageSql();
$inTransaction=false;
try{
    if(!$db->begin_transaction())throw new RuntimeException('Unable to begin patient update: '.$db->error);
    $inTransaction=true;
    $currentStmt=$db->prepare("SELECT tr.diagnosis,tr.doctor_assessment_notes,tr.tests_procedures,
            tr.prescription,tr.prescription_approved_by,tr.prescription_approved_at,
            p.id AS patient_id,p.first_name,p.last_name,$routine AS routine_case,tr.status
        FROM triage_records tr JOIN patients p ON p.id=tr.patient_id
        WHERE tr.id=? FOR UPDATE");
    if(!$currentStmt)throw new RuntimeException('Unable to prepare patient update: '.$db->error);
    $currentStmt->bind_param('i',$triageId);
    if(!$currentStmt->execute())throw new RuntimeException('Unable to load current consultation: '.$currentStmt->error);
    $current=$currentStmt->get_result()->fetch_assoc();
    $currentStmt->close();
    if(!doctorCanAccessTriage($db,$triageId,$doctorId)){
        $db->rollback();$inTransaction=false;
        http_response_code(403);
        echo json_encode(['error'=>'You are not authorized to update this department’s patient record.']);
        exit;
    }
    if(!$current){
        $db->rollback();$inTransaction=false;
        http_response_code(404);
        echo json_encode(['error'=>'Patient record not found.']);
        exit;
    }
    if(!$current['routine_case']){
        $db->rollback();$inTransaction=false;
        http_response_code(409);
        echo json_encode(['error'=>'Emergency cases are managed in the Emergency Queue, not ordinary consultations.']);
        exit;
    }
    if(!in_array($current['status'],['In Consultation','In Progress'],true)){
        $db->rollback();$inTransaction=false;
        http_response_code(409);
        echo json_encode(['error'=>'Open an active consultation before saving clinical changes.']);
        exit;
    }

    $prescriptionChanged=trim((string)($current['prescription']??''))!==$prescription
        ||trim((string)($current['diagnosis']??''))!==$diagnosis
        ||trim((string)($current['doctor_assessment_notes']??''))!==$assessmentNotes
        ||trim((string)($current['tests_procedures']??''))!==$testsProcedures;
    $isApproved=(int)($current['prescription_approved_by']??0)===$doctorId&&!empty($current['prescription_approved_at']);
    if($status==='Completed'&&$prescription!==''&&($prescriptionChanged||!$isApproved)&&$action!=='approve_prescription'){
        $db->rollback();$inTransaction=false;
        http_response_code(409);
        echo json_encode(['error'=>'Approve the current prescription before completing this consultation.']);
        exit;
    }
    $legacyNotes=$diagnosis;
    if($assessmentNotes!=='')$legacyNotes.="\n\nAssessment Notes:\n".$assessmentNotes;
    if($testsProcedures!=='')$legacyNotes.="\n\nRecommended Tests / Procedures:\n".$testsProcedures;
    if($prescription!=='')$legacyNotes.="\n\nPrescription / Plan:\n".$prescription;
    $shouldApprove=$action==='approve_prescription';
    $resetApproval=$prescriptionChanged&&!$shouldApprove;
    $diagnosisChanged=trim((string)($current['diagnosis']??''))!==$diagnosis;
    $diagnosisTimestamp=$diagnosisChanged?($diagnosis===''?'diagnosed_at=NULL,':'diagnosed_at=NOW(),'):'';
    $sql="UPDATE triage_records SET diagnosis=?,doctor_assessment_notes=?,tests_procedures=?,follow_up_instructions=?,prescription=?,
        doctor_notes=?,disposition=?,status=?,doctor_id=?,"
        .$diagnosisTimestamp
        .($shouldApprove?'prescription_approved_by=?,prescription_approved_at=NOW(),':($resetApproval?'prescription_approved_by=NULL,prescription_approved_at=NULL,':''))
        .($status==='Completed'?'done_at=NOW(),':'')
        ."updated_at=NOW() WHERE id=?";
    $update=$db->prepare($sql);
    if(!$update)throw new RuntimeException('Unable to prepare patient update: '.$db->error);
    if($shouldApprove){
        $update->bind_param('ssssssssiii',$diagnosis,$assessmentNotes,$testsProcedures,$followUpInstructions,$prescription,$legacyNotes,$disposition,$status,$doctorId,$doctorId,$triageId);
    }else{
        $update->bind_param('ssssssssii',$diagnosis,$assessmentNotes,$testsProcedures,$followUpInstructions,$prescription,$legacyNotes,$disposition,$status,$doctorId,$triageId);
    }
    if(!$update->execute())throw new RuntimeException('Unable to save consultation: '.$update->error);
    $update->close();

    $queueUpdate=$db->prepare('UPDATE queue SET status=? WHERE triage_id=?');
    if(!$queueUpdate)throw new RuntimeException('Unable to prepare queue update: '.$db->error);
    $queueUpdate->bind_param('si',$status,$triageId);
    if(!$queueUpdate->execute())throw new RuntimeException('Unable to update queue status: '.$queueUpdate->error);
    $queueUpdate->close();
    if(!$db->commit())throw new RuntimeException('Unable to complete patient update: '.$db->error);
    $inTransaction=false;
    $patientName=formatPatientName($current['first_name'].' '.$current['last_name']);
    if($shouldApprove){
        writeAuditLog($db,'prescription_approved','triage_records',$triageId,'Doctor approved prescription for '.$patientName.' (patient #'.(int)$current['patient_id'].')');
        echo json_encode(['success'=>true,'status'=>$status,'approved'=>true]);
        exit;
    }
    $completed=$status==='Completed';
    $auditAction=$completed?'triage_completed':'triage_updated';
    $auditDetails='Doctor '.($completed?'completed':'updated').' consultation assessment and treatment plan for '.$patientName
        .' (patient #'.(int)$current['patient_id'].', triage record #'.$triageId.'); disposition '.$disposition.'; status '.$status;
    writeAuditLog($db,$auditAction,'triage_records',$triageId,$auditDetails);
    echo json_encode(['success'=>true,'status'=>$status,'disposition'=>$disposition]);
}catch(Throwable $error){
    if($inTransaction)$db->rollback();
    http_response_code(500);
    echo json_encode(['error'=>$error->getMessage()]);
}

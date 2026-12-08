<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if($_SERVER['REQUEST_METHOD']!=='POST'){
    http_response_code(405);
    echo json_encode(['error'=>'POST only']);
    exit;
}
if(!loggedIn()){
    http_response_code(401);
    echo json_encode(['error'=>'Sign in to update Emergency cases.']);
    exit;
}
if(!isDoctor()){
    http_response_code(403);
    echo json_encode(['error'=>'You are not authorized to update Emergency cases.']);
    exit;
}

$data=json_decode(file_get_contents('php://input'),true);
if(!is_array($data)){
    http_response_code(400);
    echo json_encode(['error'=>'Invalid request.']);
    exit;
}
if(!validateCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN']??'')){
    http_response_code(403);
    echo json_encode(['error'=>'This request expired. Reload the Emergency Queue and try again.']);
    exit;
}

$db=db();
$actorId=(int)$_SESSION['uid'];
$accountQuery=$db->prepare("SELECT email,role,department FROM users
    WHERE id=? AND is_active=1 AND approval_status='approved' LIMIT 1");
if(!$accountQuery){
    http_response_code(500);
    echo json_encode(['error'=>'Unable to verify your Emergency Queue access.']);
    exit;
}
$accountQuery->bind_param('i',$actorId);
if(!$accountQuery->execute()){
    $accountQuery->close();
    http_response_code(500);
    echo json_encode(['error'=>'Unable to verify your Emergency Queue access.']);
    exit;
}
$account=$accountQuery->get_result()->fetch_assoc();
$accountQuery->close();
if(!$account||!gmailAddressIsValid($account['email'])
    ||strtolower($account['email'])!==strtolower((string)($_SESSION['email']??''))
    ||$account['role']!==role()){
    $_SESSION=[];
    session_destroy();
    http_response_code(401);
    echo json_encode(['error'=>'Your account is no longer authorized. Sign in again.']);
    exit;
}
if(isOutpatientDepartment($account['department']??'')){
    http_response_code(403);
    echo json_encode(['error'=>'OPD doctors cannot access or update the Emergency Queue.']);
    exit;
}
$emergencyId=filter_var($data['emergency_id']??null,FILTER_VALIDATE_INT);
$action=is_string($data['action']??null)?trim($data['action']):'';
$value=is_string($data['value']??null)?trim($data['value']):'';
$statusValue=is_string($data['status']??null)?trim($data['status']):'';
$destinationValue=is_string($data['destination']??null)?trim($data['destination']):'';
$allowedStatuses=['Pending','Acknowledged','In Treatment','Completed'];
$allowedDestinations=['Emergency Treatment Room (ETR)','ER Holding Area','Resuscitation Area'];
if(!$emergencyId||$emergencyId<1){
    http_response_code(400);
    echo json_encode(['error'=>'A valid Emergency Queue record is required.']);
    exit;
}
if($action==='status'&&!in_array($value,$allowedStatuses,true)){
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid Emergency status.']);
    exit;
}
if($action==='destination'&&$value!==''&&!in_array($value,$allowedDestinations,true)){
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid Emergency destination.']);
    exit;
}
if($action==='update'&&!in_array($statusValue,$allowedStatuses,true)){
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid Emergency status.']);
    exit;
}
if($action==='update'&&$destinationValue!==''&&!in_array($destinationValue,$allowedDestinations,true)){
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid Emergency destination.']);
    exit;
}
if(!in_array($action,['status','destination','update'],true)){
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid Emergency Queue update.']);
    exit;
}
$outcomeNotes='';

$inTransaction=false;
try{
    if(!$db->begin_transaction())throw new RuntimeException('Unable to begin the Emergency Queue update: '.$db->error);
    $inTransaction=true;
    $caseQuery=$db->prepare("SELECT eq.triage_id,eq.emergency_status,eq.destination
        FROM emergency_queue eq
        JOIN triage_records tr ON tr.id=eq.triage_id AND tr.patient_id=eq.patient_id
        WHERE eq.emergency_id=?
            AND (tr.dss_category BETWEEN 1 AND 2 OR UPPER(tr.ai_class)='EMERGENCY')
        LIMIT 1 FOR UPDATE");
    if(!$caseQuery)throw new RuntimeException('Unable to verify the Emergency case: '.$db->error);
    $caseQuery->bind_param('i',$emergencyId);
    if(!$caseQuery->execute()){
        $error=$caseQuery->error;$caseQuery->close();
        throw new RuntimeException('Unable to verify the Emergency case: '.$error);
    }
    $case=$caseQuery->get_result()->fetch_assoc();
    $caseQuery->close();
    if(!$case){
        $db->rollback();$inTransaction=false;
        http_response_code(404);
        echo json_encode(['error'=>'Emergency Queue record not found.']);
        exit;
    }
    if(!doctorCanAccessTriage($db,(int)$case['triage_id'],$actorId)){
        $db->rollback();$inTransaction=false;
        http_response_code(403);
        echo json_encode(['error'=>'This Emergency case belongs to another department.']);
        exit;
    }

    $oldStatus=(string)$case['emergency_status'];
    $oldDestination=$case['destination'];
    $statusToSave=$action==='update'?$statusValue:$value;
    $destinationToSave=$action==='update'?$destinationValue:$value;
    $newDestination=$destinationToSave===''?null:$destinationToSave;
    $statusChanged=$action!=='destination'&&$oldStatus!==$statusToSave;
    $destinationChanged=$action!=='status'&&$oldDestination!==$newDestination;
    if(!$statusChanged&&!$destinationChanged){
        if(!$db->commit())throw new RuntimeException('Unable to finish the Emergency Queue update: '.$db->error);
        $inTransaction=false;
        $message=$action==='status'
            ?'Emergency status is already up to date.'
            :($action==='destination'?'Emergency destination is already up to date.':'There are no Emergency Queue changes to save.');
        echo json_encode(['success'=>true,'changed'=>false,'message'=>$message]);
        exit;
    }

    if($statusChanged){
        if($statusToSave==='Acknowledged'){
            $update=$db->prepare("UPDATE emergency_queue
                SET emergency_status='Acknowledged',
                    acknowledged_by=COALESCE(acknowledged_by,?),
                    acknowledged_at=COALESCE(acknowledged_at,NOW())
                WHERE emergency_id=?");
            if(!$update)throw new RuntimeException('Unable to prepare Emergency acknowledgment: '.$db->error);
            $update->bind_param('ii',$actorId,$emergencyId);
        }elseif($statusToSave==='Completed'){
            $update=$db->prepare("UPDATE emergency_queue
                SET emergency_status='Completed',
                    completed_at=NOW(),
                    outcome_notes=NULL
                WHERE emergency_id=?");
            if(!$update)throw new RuntimeException('Unable to prepare Emergency completion: '.$db->error);
            $update->bind_param('i',$emergencyId);
        }elseif($statusToSave==='In Treatment'){
            $update=$db->prepare("UPDATE emergency_queue
                SET emergency_status='In Treatment',
                    completed_at=NULL
                WHERE emergency_id=?");
            if(!$update)throw new RuntimeException('Unable to prepare Emergency treatment status: '.$db->error);
            $update->bind_param('i',$emergencyId);
        }else{
            $update=$db->prepare("UPDATE emergency_queue
                SET emergency_status='Pending',
                    completed_at=NULL
                WHERE emergency_id=?");
            if(!$update)throw new RuntimeException('Unable to prepare Pending status: '.$db->error);
            $update->bind_param('i',$emergencyId);
        }
        if(!$update->execute()){
            $error=$update->error;$update->close();
            throw new RuntimeException('Unable to save Emergency status: '.$error);
        }
        $update->close();
        $eventType='status';
        $eventNotes=null;
        $event=$db->prepare("INSERT INTO emergency_queue_events
            (emergency_id,event_type,old_value,new_value,notes,changed_by,changed_at)
            VALUES (?,?,?,?,?,?,NOW())");
        if(!$event)throw new RuntimeException('Unable to prepare Emergency status history: '.$db->error);
        $event->bind_param('issssi',$emergencyId,$eventType,$oldStatus,$statusToSave,$eventNotes,$actorId);
        if(!$event->execute()){
            $error=$event->error;$event->close();
            throw new RuntimeException('Unable to record Emergency status history: '.$error);
        }
        $event->close();
    }
    if($destinationChanged){
        $update=$db->prepare("UPDATE emergency_queue
            SET destination=?,destination_updated_by=?,destination_updated_at=NOW()
            WHERE emergency_id=?");
        if(!$update)throw new RuntimeException('Unable to prepare Emergency destination update: '.$db->error);
        $update->bind_param('sii',$newDestination,$actorId,$emergencyId);
        if(!$update->execute()){
            $error=$update->error;$update->close();
            throw new RuntimeException('Unable to save Emergency destination: '.$error);
        }
        $update->close();
        $eventType='destination';
        $event=$db->prepare("INSERT INTO emergency_queue_events
            (emergency_id,event_type,old_value,new_value,changed_by,changed_at)
            VALUES (?,?,?,?,?,NOW())");
        if(!$event)throw new RuntimeException('Unable to prepare Emergency destination history: '.$db->error);
        $event->bind_param('isssi',$emergencyId,$eventType,$oldDestination,$newDestination,$actorId);
        if(!$event->execute()){
            $error=$event->error;$event->close();
            throw new RuntimeException('Unable to record Emergency destination history: '.$error);
        }
        $event->close();
    }

    if(!$db->commit())throw new RuntimeException('Unable to commit the Emergency Queue update: '.$db->error);
    $inTransaction=false;
    if($statusChanged){
        writeAuditLog(
            $db,
            'emergency_status_updated',
            'emergency_queue',
            $emergencyId,
            'Emergency status changed from '.$oldStatus.' to '.$statusToSave.' (triage record #'.(int)$case['triage_id'].')'
        );
    }
    if($destinationChanged){
        $oldDestinationLabel=$oldDestination===null?'Not assigned':(string)$oldDestination;
        $newDestinationLabel=$newDestination===null?'Not assigned':$newDestination;
        writeAuditLog(
            $db,
            'emergency_destination_updated',
            'emergency_queue',
            $emergencyId,
            'Emergency destination changed from '.$oldDestinationLabel.' to '.$newDestinationLabel.' (triage record #'.(int)$case['triage_id'].')'
        );
    }
    $message=$statusChanged&&$destinationChanged
        ?'Emergency status and destination updated successfully.'
        :($statusChanged?'Emergency status updated successfully.':'Emergency destination updated successfully.');
    echo json_encode(['success'=>true,'changed'=>true,'message'=>$message]);
}catch(Throwable $error){
    if($inTransaction)$db->rollback();
    error_log('Emergency Queue update failed: '.$error->getMessage());
    http_response_code(500);
    echo json_encode(['error'=>'Unable to save the Emergency Queue update: '.$error->getMessage()]);
}

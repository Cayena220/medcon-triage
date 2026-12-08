<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error'=>'POST only']);
    exit;
}
requireLogin();
if (!isDepartmentNurse()) {
    http_response_code(403);
    echo json_encode(['error'=>'Only department nurses can manage the consultation queue.']);
    exit;
}

$data=json_decode(file_get_contents('php://input'),true);
if (!is_array($data) || !is_string($data['csrf_token']??null) || !validateCSRFToken($data['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['error'=>'Reload the queue and try again.']);
    exit;
}
$action=$data['action']??'';
$queueId=filter_var($data['qid']??null,FILTER_VALIDATE_INT);
$doctorId=filter_var($data['doctor_id']??null,FILTER_VALIDATE_INT);
$statusChanges=['hold'=>'On Hold','no_show'=>'No Show','return'=>'Waiting'];
if (!in_array($action,['assign','call_next','hold','no_show','return'],true)
    || ($action!=='call_next' && $queueId<1)
    || (in_array($action,['assign','call_next'],true) && $doctorId<1)) {
    http_response_code(400);
    echo json_encode(['error'=>'Choose a valid queue action, ticket, and doctor.']);
    exit;
}

$db=db();
$nurseId=(int)$_SESSION['uid'];
$department=triageDepartmentSql();
$routine=routineTriageSql();
$coverage=departmentNurseDoctorScopeSql();
$inTransaction=false;
try {
    if ($action==='assign') ensureTriageReferralSchema($db);
    if (!$db->begin_transaction()) throw new RuntimeException('Unable to start queue transaction.');
    $inTransaction=true;
    if ($action==='call_next') {
        // Lock the doctor so concurrent requests cannot call two tickets for the same doctor.
        $doctor=$db->execute_query("SELECT TRIM(d.department) AS department FROM users d JOIN users n ON n.id=?
            WHERE d.id=? AND d.role='doctor' AND d.is_active=1 AND d.approval_status='approved'
              AND $coverage FOR UPDATE",[$nurseId,$doctorId])->fetch_assoc();
        if (!$doctor) throw new DomainException('You are not assigned to call patients for this doctor.',403);
        $called=$db->execute_query("SELECT q.id FROM queue q JOIN triage_records tr ON tr.id=q.triage_id
            WHERE tr.doctor_id=? AND $department=? AND q.status='Called' AND tr.status='Called' AND $routine
            LIMIT 1 FOR UPDATE",[$doctorId,$doctor['department']])->fetch_assoc();
        if ($called) throw new DomainException('This doctor already has a called patient. Start the consultation or update that ticket first.',409);
        $ticket=$db->execute_query("SELECT q.id,q.triage_id,q.queue_class,q.queue_number
            FROM queue q JOIN triage_records tr ON tr.id=q.triage_id
            JOIN users d ON d.id=tr.doctor_id AND TRIM(d.department)=$department
            WHERE d.id=? AND q.queue_class IN ('U','N') AND q.status='Waiting' AND tr.status='Waiting'
              AND $routine
            ORDER BY CASE q.queue_class WHEN 'U' THEN 0 ELSE 1 END,q.added_at,tr.id LIMIT 1 FOR UPDATE",[$doctorId])->fetch_assoc();
        if (!$ticket) throw new DomainException('This doctor has no waiting patients.',404);
        $newStatus='Called';
        $auditAction='call_patient';
    } else {
        $ticket=$db->execute_query("SELECT q.id,q.triage_id,q.queue_class,q.queue_number,q.status AS queue_status,
                tr.status,tr.doctor_id,d.id AS eligible_doctor_id,($coverage AND d.id IS NOT NULL) AS can_manage
            FROM queue q JOIN triage_records tr ON tr.id=q.triage_id
            JOIN users n ON n.id=? AND n.role='dept_nurse' AND n.is_active=1 AND n.approval_status='approved'
                AND TRIM(n.department)=$department
            LEFT JOIN users d ON d.id=tr.doctor_id AND d.role='doctor' AND d.is_active=1
                AND d.approval_status='approved' AND TRIM(d.department)=$department
            WHERE q.id=? AND q.queue_class IN ('U','N') AND $routine FOR UPDATE",[$nurseId,$queueId])->fetch_assoc();
        if (!$ticket) throw new DomainException('This ticket is outside your department queue.',403);
        if ($ticket['status']!==$ticket['queue_status']) throw new DomainException('The ticket status changed. Refresh the queue.',409);

        if ($action==='assign') {
            if ($ticket['eligible_doctor_id']!==null || !in_array($ticket['status'],['Waiting','Called','On Hold','No Show'],true)) {
                throw new DomainException('This ticket is no longer awaiting assignment. Refresh the queue.',409);
            }
            $target=$db->execute_query("SELECT d.id FROM users d JOIN users n ON n.id=?
                WHERE d.id=? AND d.role='doctor' AND d.is_active=1 AND d.approval_status='approved'
                  AND TRIM(d.department)=TRIM(n.department)",[$nurseId,$doctorId])->fetch_assoc();
            if (!$target) throw new DomainException('Choose an active, approved doctor in your department.',400);
            $newStatus=$ticket['status']==='Called'?'Waiting':$ticket['status'];
            $auditAction='doctor_assigned';
        } else {
            if (!$ticket['can_manage']) throw new DomainException('This patient is managed by the nurse covering the assigned doctor.',403);
            $eligible=$action==='return'
                ? in_array($ticket['status'],['On Hold','No Show'],true)
                : $ticket['status']==='Called';
            if (!$eligible) throw new DomainException('The ticket status changed. Refresh the queue.',409);
            $newStatus=$statusChanges[$action];
            $auditAction='queue_'.$action;
            $doctorId=(int)$ticket['doctor_id'];
        }
    }

    $ticketId=(int)$ticket['id'];
    $triageId=(int)$ticket['triage_id'];
    if (!$db->execute_query("UPDATE queue SET status=?,called_at=CASE
            WHEN ?='Called' THEN NOW() WHEN ?='Waiting' THEN NULL ELSE called_at END WHERE id=?",
        [$newStatus,$newStatus,$newStatus,$ticketId])
        || !$db->execute_query('UPDATE triage_records SET status=?,doctor_id=? WHERE id=?',[$newStatus,$doctorId,$triageId])) {
        throw new RuntimeException('Unable to update the consultation queue.');
    }
    if ($action==='assign' && !$db->execute_query("UPDATE triage_referrals r
        JOIN (SELECT id FROM triage_referrals WHERE triage_id=? ORDER BY referred_at DESC,id DESC LIMIT 1) latest
            ON latest.id=r.id
        JOIN triage_records tr ON tr.id=r.triage_id AND r.to_department=$department
        SET r.to_doctor_id=? WHERE r.to_doctor_id IS NULL",[$triageId,$doctorId])) {
        throw new RuntimeException('Unable to record the doctor on the latest referral.');
    }
    $code=queueCode($ticket['queue_class'],$ticket['queue_number']);
    if (!writeAuditLog($db,$auditAction,'triage_records',$triageId,$code.' · Doctor #'.$doctorId.' · '.$newStatus)
        || !$db->commit()) {
        throw new RuntimeException('Unable to commit the consultation queue update.');
    }
    echo json_encode(['success'=>true,'status'=>$newStatus,'queue_code'=>$code,'triage_id'=>$triageId]);
} catch (DomainException $error) {
    if ($inTransaction) $db->rollback();
    http_response_code($error->getCode());
    echo json_encode(['error'=>$error->getMessage()]);
} catch (Throwable $error) {
    if ($inTransaction) $db->rollback();
    error_log('Department nurse queue action failed: '.$error->getMessage());
    http_response_code(500);
    echo json_encode(['error'=>'Unable to update the queue. Refresh and try again.']);
}

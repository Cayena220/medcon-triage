<?php
require_once 'includes/config.php';
requireLogin();
if (!isDepartmentNurse()) {
    http_response_code(403);
    exit('This page is for department nurses.');
}
$title='Department Nurse Queue';
$db=db();
$nurseId=(int)$_SESSION['uid'];
$nurse=$db->execute_query('SELECT department FROM users WHERE id=?',[$nurseId])->fetch_assoc();
$department=trim((string)($nurse['department']??''));
$recordDepartment=triageDepartmentSql();
$routine=routineTriageSql();
$coverage=departmentNurseDoctorScopeSql();
$date=$_GET['day']??date('Y-m-d');
if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !dobOk($date)) $date=date('Y-m-d');

$doctors=$pending=$activeByDoctor=$completed=[];
if ($department!=='') {
    $doctors=$db->execute_query("SELECT d.id,d.full_name,$coverage AS can_manage,
            COUNT(CASE WHEN tr.status='Waiting' THEN 1 END) AS waiting,
            COUNT(CASE WHEN tr.status='Called' THEN 1 END) AS called,
            COUNT(CASE WHEN tr.status IN ('Called','In Consultation','In Progress') THEN 1 END) AS in_service
        FROM users d JOIN users n ON n.id=?
        LEFT JOIN triage_records tr ON tr.doctor_id=d.id AND $recordDepartment=TRIM(d.department) AND $routine
            AND tr.status IN ('Waiting','Called','In Consultation','In Progress')
        WHERE d.role='doctor' AND d.is_active=1 AND d.approval_status='approved'
            AND TRIM(d.department)=TRIM(n.department)
        GROUP BY d.id,d.full_name,d.department,n.role,n.is_active,n.approval_status,n.department,n.department_nurse_doctor_id
        ORDER BY d.full_name,d.id",[$nurseId])->fetch_all(MYSQLI_ASSOC);

    $tickets=$db->execute_query("SELECT q.id AS qid,tr.id AS record_id,q.queue_class,q.queue_number,q.queue_day,tr.status,tr.doctor_id,
            d.id AS eligible_doctor_id,tr.primary_complaint,tr.additional_notes,tr.bp_systolic,tr.bp_diastolic,
            tr.heart_rate,tr.respiratory_rate,tr.temperature,tr.spo2,p.first_name,p.last_name,
            (d.id IS NOT NULL AND $coverage) AS can_manage,
            ".departmentNurseTriageScopeSql($nurseId)." AS can_view
        FROM queue q JOIN triage_records tr ON tr.id=q.triage_id JOIN patients p ON p.id=tr.patient_id
        JOIN users n ON n.id=? AND TRIM(n.department)=$recordDepartment
        LEFT JOIN users d ON d.id=tr.doctor_id AND d.role='doctor' AND d.is_active=1
            AND d.approval_status='approved' AND TRIM(d.department)=$recordDepartment
        WHERE q.queue_class IN ('U','N') AND $routine
            AND tr.status IN ('Waiting','Called','In Consultation','In Progress','On Hold','No Show')
            AND ((d.id IS NOT NULL AND $coverage)
                OR (d.id IS NULL AND tr.status IN ('Waiting','Called','On Hold','No Show')))
        ORDER BY CASE q.queue_class WHEN 'U' THEN 0 ELSE 1 END,q.added_at,tr.id",[$nurseId])->fetch_all(MYSQLI_ASSOC);
    foreach ($tickets as $ticket) {
        if ($ticket['can_manage']) $activeByDoctor[(int)$ticket['doctor_id']][]=$ticket;
        else $pending[]=$ticket;
    }

    $completed=$db->execute_query("SELECT tr.id,tr.done_at,p.first_name,p.last_name,d.full_name AS doctor_name
        FROM triage_records tr JOIN patients p ON p.id=tr.patient_id
        JOIN users d ON d.id=tr.doctor_id AND d.role='doctor' AND d.is_active=1 AND d.approval_status='approved'
            AND TRIM(d.department)=$recordDepartment
        JOIN users n ON n.id=? AND $coverage
        WHERE tr.status IN ('Done','Completed') AND tr.done_at>=? AND tr.done_at<DATE_ADD(?,INTERVAL 1 DAY)
        ORDER BY tr.done_at DESC,tr.id DESC",[$nurseId,$date,$date])->fetch_all(MYSQLI_ASSOC);
}
require 'includes/layout_top.php';
?>
<header class="topbar">
  <div class="tb-l"><h2><?= $department!==''?clean(hospitalDepartmentName($department)):'Department Nurse Queue' ?></h2></div>
  <div class="tb-r"><a class="btn b-blue" href="all_records.php">Patient Records</a><a class="btn b-ghost" href="?<?= clean(http_build_query(['day'=>$date])) ?>">Refresh queue</a></div>
</header>
<main class="body">
<?php if ($department===''): ?>
  <div class="alert info">Ask the Super Admin to set your department in Manage Users.</div>
<?php else: ?>
  <?php if (isEmergencyDepartment($department)): ?><div class="alert info">Emergency referrals go directly to the Emergency Queue.</div><?php endif; ?>
  <section class="card mb">
    <div class="ch"><h3>Awaiting Doctor Assignment</h3></div>
    <div class="table-scroll"><table class="tbl">
      <thead><tr><th>Ticket</th><th>Patient</th><th>Triage assessment</th><th>Assign doctor</th></tr></thead>
      <tbody>
      <?php foreach ($pending as $ticket): ?>
        <tr>
          <td><?= clean(queueCode($ticket['queue_class'],$ticket['queue_number'])) ?><br><small><?= clean($ticket['queue_day']) ?></small></td>
          <td><?php if($ticket['can_view']): ?><a href="view_record.php?id=<?= (int)$ticket['record_id'] ?>&amp;back=department_nurse"><?php endif; ?><?= clean(formatPatientName($ticket['last_name'].', '.$ticket['first_name'])) ?><?php if($ticket['can_view']): ?></a><?php endif; ?></td>
          <td><?= clean($ticket['primary_complaint']) ?>
            <details><summary>Checkup details</summary>
              <div>BP <?= clean($ticket['bp_systolic'].'/'.$ticket['bp_diastolic']) ?> · Pulse <?= (int)$ticket['heart_rate'] ?> · Respiration <?= (int)$ticket['respiratory_rate'] ?></div>
              <div>Temperature <?= clean($ticket['temperature']) ?> °C · SpO₂ <?= (int)$ticket['spo2'] ?>%</div>
              <div><?= nl2br(clean($ticket['additional_notes'])) ?></div>
            </details>
          </td>
          <td>
            <?php if ($doctors): ?>
              <form class="audit-filters" data-queue-action="assign" data-ticket="<?= (int)$ticket['qid'] ?>">
                <select name="doctor_id" aria-label="Available doctor" required>
                  <option value="">Choose doctor</option>
                  <?php foreach ($doctors as $doctor): ?>
                    <option value="<?= (int)$doctor['id'] ?>">Dr. <?= clean($doctor['full_name']) ?> · <?= (int)$doctor['waiting'] ?> waiting · <?= (int)$doctor['in_service'] ?> called or in consultation</option>
                  <?php endforeach; ?>
                </select>
                <button class="btn b-blue">Assign</button>
              </form>
            <?php else: ?>No active doctors. Patient stays in this queue.<?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$pending): ?><tr><td colspan="4">No patients awaiting assignment.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <?php foreach ($doctors as $doctor): if (!$doctor['can_manage']) continue; ?>
    <?php $doctorId=(int)$doctor['id']; $rows=$activeByDoctor[$doctorId]??[]; ?>
    <section class="card mb">
      <div class="ch">
        <h3>Dr. <?= clean($doctor['full_name']) ?>’s Queue</h3>
        <form data-queue-action="call_next">
          <input type="hidden" name="doctor_id" value="<?= $doctorId ?>">
          <button class="btn b-blue" <?= (int)$doctor['waiting']===0||(int)$doctor['called']>0?'disabled':'' ?>>Call Next Patient</button>
        </form>
      </div>
      <div class="table-scroll"><table class="tbl">
        <thead><tr><th>Ticket</th><th>Patient</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $ticket): ?>
          <tr>
            <td><?= clean(queueCode($ticket['queue_class'],$ticket['queue_number'])) ?><br><small><?= clean($ticket['queue_day']) ?></small></td>
            <td><?php if($ticket['can_view']): ?><a href="view_record.php?id=<?= (int)$ticket['record_id'] ?>&amp;back=department_nurse"><?php endif; ?><?= clean(formatPatientName($ticket['last_name'].', '.$ticket['first_name'])) ?><?php if($ticket['can_view']): ?></a><?php endif; ?></td>
            <td><?= clean($ticket['status']==='In Progress'?'In Consultation':$ticket['status']) ?></td>
            <td>
              <?php if ($ticket['status']==='Called'): ?>
                <form class="audit-filters" data-ticket="<?= (int)$ticket['qid'] ?>">
                  <button class="btn b-ghost" value="hold">On Hold</button>
                  <button class="btn b-ghost" value="no_show">No Show</button>
                </form>
              <?php elseif (in_array($ticket['status'],['On Hold','No Show'],true)): ?>
                <form data-queue-action="return" data-ticket="<?= (int)$ticket['qid'] ?>">
                  <button class="btn b-ghost">Return to queue</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="4">No active patients for this doctor.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </section>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($department!==''): ?>
  <section class="card">
    <div class="ch"><h3>Visit Summaries</h3></div>
    <div class="cb"><form method="get" class="audit-filters"><label>Date <input type="date" name="day" value="<?= clean($date) ?>" required></label><button class="btn b-blue">Show visits</button></form></div>
    <div class="table-scroll"><table class="tbl">
      <thead><tr><th>Patient</th><th>Doctor</th><th>Completed</th><th>Summary</th></tr></thead>
      <tbody>
      <?php foreach ($completed as $visit): ?>
        <tr>
          <td><a href="view_record.php?id=<?= (int)$visit['id'] ?>&amp;back=department_nurse"><?= clean(formatPatientName($visit['last_name'].', '.$visit['first_name'])) ?></a></td>
          <td>Dr. <?= clean($visit['doctor_name']) ?></td>
          <td><?= clean(formatTriageRecordDateTime($visit['done_at'])) ?></td>
          <td><a class="btn b-ghost" href="prescription_print.php?id=<?= (int)$visit['id'] ?>" target="_blank" rel="noopener">Print summary</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$completed): ?><tr><td colspan="4">No completed visits for this date.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
</main>
<script>
const departmentQueueToken=<?= json_encode(generateCSRFToken()) ?>;
document.querySelectorAll('form[data-queue-action], form[data-ticket]').forEach(form=>{
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    const button=event.submitter;
    const action=form.dataset.queueAction||button?.value;
    const doctorId=new FormData(form).get('doctor_id');
    if(button) button.disabled=true;
    try {
      const response=await fetch('api/queue_action.php',{
        method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action,qid:form.dataset.ticket,doctor_id:doctorId,csrf_token:departmentQueueToken})
      });
      const result=await response.json();
      if(!response.ok||!result.success) throw new Error(result.error||'Unable to update the queue.');
      window.setNextSnackbar(result.queue_code+' · '+(action==='assign'?'Doctor assigned':result.status),'success');
      window.location.reload();
    } catch(error) {
      window.showSnackbar(error.message,'error');
      if(button) button.disabled=false;
    }
  });
});
</script>
<?php require 'includes/layout_bot.php'; ?>

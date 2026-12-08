<?php
require_once 'includes/config.php';
requireDoctorStationView();
$db=db(); $t=date('Y-m-d'); $did=(int)$_SESSION['uid'];
if(isDoctor()){
    $departmentStmt=$db->prepare("SELECT department FROM users
        WHERE id=? AND role='doctor' AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$departmentStmt)die('Unable to verify Doctor department: '.clean($db->error));
    $departmentStmt->bind_param('i',$did);
    if(!$departmentStmt->execute())die('Unable to verify Doctor department: '.clean($departmentStmt->error));
    $departmentRow=$departmentStmt->get_result()->fetch_assoc();
    $departmentStmt->close();
    if($departmentRow&&isEmergencyDepartment($departmentRow['department']??'')){
        header('Location: emergency_queue.php',true,303);
        exit;
    }
}

// Keep the regular consultation queues separate; urgent remains the default.
$view=is_string($_GET['view']??null)?$_GET['view']:'urgent';
if(!in_array($view,['urgent','opd'],true))$view='urgent';
$title=$view==='urgent'?'Urgent Queue':'Non-Urgent Queue';
require_once 'includes/layout_top.php';

$doctorVisibilityCondition=doctorTriageScopeSql($did);
$all_sql = "SELECT q.*,q.status AS q_status,tr.*,p.last_name,p.first_name,p.middle_name,p.date_of_birth,p.sex,p.address,
        pm.contact_number,pm.hospital_mrn,pm.medical_history,pm.allergies,q.id AS qid,
        tr.triage_nurse_name,triage_nurse.full_name AS nurse_account_name,
        TIMESTAMPDIFF(MINUTE, q.added_at, NOW()) as waiting_minutes
        FROM queue q
        JOIN triage_records tr ON q.triage_id=tr.id
        JOIN patients p ON tr.patient_id=p.id
        LEFT JOIN patient_master pm ON pm.id=COALESCE(tr.patient_master_id,p.patient_master_id)
        LEFT JOIN users triage_nurse ON triage_nurse.id=tr.nurse_id
        WHERE q.status IN ('Waiting','Called','In Consultation','On Hold','No Show')
            AND q.queue_class IN ('U','N')
            AND (tr.dss_category IS NULL OR tr.dss_category NOT BETWEEN 1 AND 2)
            AND UPPER(COALESCE(tr.ai_class,''))<>'EMERGENCY'
            AND $doctorVisibilityCondition
        ORDER BY (q.status IN ('On Hold','No Show')),CASE q.queue_class WHEN 'U' THEN 0 ELSE 1 END,q.added_at ASC,tr.id ASC";
$allStmt=$db->prepare($all_sql);
if(!$allStmt){die('Unable to load shared consultation queue: '.clean($db->error));}
if(!$allStmt->execute()){die('Unable to load shared consultation queue: '.clean($allStmt->error));}
$allQ=$allStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$allStmt->close();

$doctorRecordScope=$doctorVisibilityCondition;
$done_today=queryCount($db, "SELECT COUNT(*) c FROM queue q
    JOIN triage_records tr ON q.triage_id=tr.id
    WHERE tr.done_at>='$t 00:00:00' AND tr.done_at<DATE_ADD('$t',INTERVAL 1 DAY)
        AND tr.status IN ('Completed','Done') AND q.status IN ('Completed','Done')
        AND q.queue_class IN ('U','N')
        AND (tr.dss_category IS NULL OR tr.dss_category NOT BETWEEN 1 AND 2)
        AND UPPER(COALESCE(tr.ai_class,''))<>'EMERGENCY'
        AND $doctorRecordScope");
$in_prog=queryCount($db, "SELECT COUNT(*) c FROM triage_records tr
    WHERE tr.status IN ('Called','In Consultation','In Progress')
        AND (tr.dss_category IS NULL OR tr.dss_category NOT BETWEEN 1 AND 2)
        AND UPPER(COALESCE(tr.ai_class,''))<>'EMERGENCY'
        AND $doctorRecordScope");

// Show only the selected regular queue.
$filteredQ=$view==='urgent'
    ?array_filter($allQ,fn($r)=>$r['queue_class']==='U')
    :array_filter($allQ,fn($r)=>$r['queue_class']==='N');

// Separate by priority for display
$doctorPageLimit=20;
$requestedDoctorPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$doctorPage=is_int($requestedDoctorPage)&&$requestedDoctorPage>0?$requestedDoctorPage:1;
$doctorPages=max(1,(int)ceil(count($filteredQ)/$doctorPageLimit));
$doctorPage=min($doctorPage,$doctorPages);
$doctorOffset=($doctorPage-1)*$doctorPageLimit;
$filteredQ=array_values($filteredQ);
$pagedFilteredQ=array_slice($filteredQ,$doctorOffset,$doctorPageLimit);
$pagedAllQ=array_values($pagedFilteredQ);

// Helper: format waiting time
function formatWait($mins) {
    $mins=max(0,(int)$mins);
    if ($mins < 60) return formatQuantityWithUnit($mins,'minutes');
    $h = floor($mins / 60);
    $m = $mins % 60;
    $parts=[formatQuantityWithUnit($h,'hours')];
    if($m>0)$parts[]=formatQuantityWithUnit($m,'minutes');
    return implode(' ',$parts);
}
function doctorPatientAge($dateOfBirth) {
    $age=calculatePatientAge($dateOfBirth);
    return $age===null?'—':(string)$age;
}
function doctorClinicalValue($value,$isTemporaryCase,$unit='') {
    if($isTemporaryCase&&(float)$value===0.0)return 'Not recorded';
    return clean((string)$value.$unit);
}
?>
<div class="topbar">
  <div class="tb-l">
    <h2><?= clean($title) ?></h2>
  </div>
  <div class="tb-r"><a class="btn b-ghost" href="?<?= clean(http_build_query(['view'=>$view,'page'=>$doctorPage])) ?>">Refresh queue</a></div>
</div>

<div class="body">
<style>
.priority-queue-section .queue-item{padding:8px 10px!important;gap:8px!important}
.priority-queue-section .queue-item>div:first-child{min-width:40px!important;font-size:15px!important}
</style>

<!-- Selected consultation queue -->
<?php if (!empty($pagedAllQ)): ?>
<div class="priority-queue-section" style="margin-bottom:14px;background:var(--bg2);border-radius:12px;padding:12px;border:1px solid var(--border)">
  
  <div class="queue-list" style="display:flex;flex-direction:column;gap:8px">
  <?php 
  // Urgent tickets go first; each class follows enqueue time.
  usort($pagedAllQ, function($a, $b) {
    if (($a['queue_class']??'N') !== ($b['queue_class']??'N')) return ($a['queue_class']??'N')==='U'?-1:1;
    $arrivalOrder=strcmp((string)$a['added_at'],(string)$b['added_at']);
    return $arrivalOrder!==0?$arrivalOrder:((int)$a['id']-(int)$b['id']);
  });
  
  foreach ($pagedAllQ as $idx => $row): 
    $isUrgent = $row['queue_class']==='U';
    $mews = (int)$row['mews_total'];
    $waitMins = $row['waiting_minutes'] ?? 0;
    $patientName=!empty($row['is_unidentified'])?'Unidentified patient':formatPatientName($row['last_name'].', '.$row['first_name'].' '.$row['middle_name']);
    $patientDisposition=trim((string)($row['disposition']??''));
    $needsErReferral=strcasecmp($patientDisposition,'ER Referral')===0;
    
    // Color coding
    $borderColor = $isUrgent ? 'var(--orange)' : 'var(--green)';
    $bgColor = $isUrgent ? 'rgba(217,119,6,0.1)' : 'rgba(34,197,94,0.1)';
    $dssCategory=(int)($row['dss_category']??0);
    $badgeText = $dssCategory ? triageCategoryLabel($dssCategory) : triageClassLabel($row['ai_class']);
  ?>
    <div class="queue-item" style="display:flex;align-items:center;gap:12px;padding:12px;background:<?= $bgColor ?>;border-left:4px solid <?= $borderColor ?>;border-radius:8px">
      <div style="font-weight:800;font-size:18px;color:var(--t1);min-width:50px"><?= clean(queueCode($row['queue_class'],$row['queue_number'])) ?><?php if($row['queue_day']!==$t): ?><small style="display:block;color:var(--t2);font-size:11px"><?= clean($row['queue_day']) ?></small><?php endif; ?></div>
      <div style="flex:1">
        <div style="font-weight:600;color:var(--t1)"><?= clean($patientName) ?></div>
        <?php if($needsErReferral): ?><div class="er-badge badge-critical" style="display:inline-block;margin-top:5px;font-size:12px">ER REFERRAL REQUIRED</div><?php endif; ?>
        <?php if(!empty($row['temporary_case_id'])): ?><div style="font-size:11px;color:var(--orange2)"><?= clean($row['temporary_case_id']) ?></div><?php endif; ?>
        <div style="font-size:12px;color:var(--t2)"><?= clean($row['primary_complaint'] ?: 'Complaint not recorded') ?><?= (int)($row['duration_value']??0)>0?' · '.clean(formatQuantityWithUnit($row['duration_value'],$row['duration_unit']??'')):'' ?> · Recorded <?= clean(formatTriageRecordDateTime($row['created_at']??null)) ?> · <?= clean(formatWait($waitMins)) ?></div>
        <?php $endorsedBy=triageNurseDisplayName($row['nurse_account_name']??'',$row['triage_nurse_name']??''); ?>
        <?php if($endorsedBy!==''): ?><div style="font-size:12px;color:var(--t2);margin-top:3px"><strong>Endorsed By:</strong> <?= clean($endorsedBy) ?> · <?= clean(formatTriageRecordDateTime($row['triaged_at']??null)) ?></div><?php endif; ?>
      </div>
      <div style="display:flex;align-items:center;gap:8px">
        <span style="background:<?= $borderColor ?>20;color:<?= $borderColor ?>;padding:4px 10px;border-radius:12px;font-size:11px;font-weight:600"><?= $badgeText ?></span>
        <span style="background:var(--bg3);padding:4px 8px;border-radius:6px;font-size:12px;color:var(--t1)">MEWS: <?= $mews ?></span>
      </div>
      <div>
        <?php if (($row['q_status']??'') === 'Waiting'): ?>
          <span class="pill pn">Waiting to be called</span>
          <a href="view_record.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm b-ghost">View triage</a>
        <?php elseif(in_array($row['q_status'],['On Hold','No Show'],true)): ?>
          <strong><?= clean($row['q_status']) ?></strong>
        <?php else: ?>
          <?php if($row['q_status']==='Called'): ?>
          <span class="pill pu">Called</span>
          <?php endif; ?>
          <a href="consult.php?id=<?= $row['id'] ?>&amp;return_view=<?= clean($view) ?>&amp;return_page=<?= $doctorPage ?>" class="btn btn-sm b-green"><?= $row['q_status']==='Called'?'Start Consultation':'Continue' ?></a>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
</div>
<?php if($doctorPages>1): ?>
<nav class="audit-pagination" aria-label="Doctor consultation queue pages">
  <?php if($doctorPage>1): ?><a href="doctor_dashboard.php?<?= clean(http_build_query(['view'=>$view,'page'=>$doctorPage-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
  <?php $firstDoctorPage=max(1,$doctorPage-2);$lastDoctorPage=min($doctorPages,$doctorPage+2); ?>
  <?php for($pageNumber=$firstDoctorPage;$pageNumber<=$lastDoctorPage;$pageNumber++): ?>
    <a href="doctor_dashboard.php?<?= clean(http_build_query(['view'=>$view,'page'=>$pageNumber])) ?>" class="<?= $pageNumber=== $doctorPage?'current':'' ?>"><?= $pageNumber ?></a>
  <?php endfor; ?>
  <?php if($doctorPage<$doctorPages): ?><a href="doctor_dashboard.php?<?= clean(http_build_query(['view'=>$view,'page'=>$doctorPage+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
</nav>
<?php endif; ?>

<style>
@keyframes pulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(220,38,38,0.4); }
  50% { box-shadow: 0 0 0 8px rgba(220,38,38,0); }
}
</style>
<?php endif; ?>

<?php if ($in_prog > 0): ?>
<div class="alert info"><?= $in_prog ?> patient(s) currently being seen.</div>
<?php endif; ?>

<?php if (!$filteredQ): ?>
<div class="card"><div class="cb" style="text-align:center;padding:60px;color:var(--t3)">
  <div style="font-size:16px;font-weight:600;margin-bottom:6px">No patients in this view</div>
  <div style="font-size:13px">Patients appear here after the department nurse assigns them to you.</div>
</div></div>
<?php endif; ?>
</div>

<?php require_once 'includes/layout_bot.php'; ?>

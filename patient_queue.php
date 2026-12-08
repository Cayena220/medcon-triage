<?php
require_once 'includes/config.php';
requireNurseStationView();
$title='Patient Queue';
$db=db();

$emergencyResult=$db->query("SELECT tr.id,tr.status,tr.created_at,tr.primary_complaint,tr.temporary_case_id,
        tr.dss_category,tr.ai_class,tr.mews_total,p.last_name,p.first_name
    FROM triage_records tr
    JOIN patients p ON p.id=tr.patient_id
    LEFT JOIN emergency_queue eq ON eq.triage_id=tr.id AND eq.patient_id=tr.patient_id
    WHERE (tr.dss_category BETWEEN 1 AND 2 OR UPPER(tr.ai_class)='EMERGENCY')
        AND tr.status IN ('Referred','Waiting','Called','In Progress','In Consultation')
        AND (eq.emergency_id IS NULL OR eq.emergency_status<>'Completed')
    ORDER BY tr.created_at ASC,tr.id ASC");
if(!$emergencyResult)die('Unable to load active Emergency patients: '.clean($db->error));
$emergencyPatients=$emergencyResult->fetch_all(MYSQLI_ASSOC);

$department=triageDepartmentSql();
$queueResult=$db->query("SELECT q.queue_number,q.queue_class,q.status AS queue_status,q.added_at,
        tr.id,tr.status AS triage_status,tr.created_at,tr.primary_complaint,tr.temporary_case_id,
        tr.dss_category,tr.ai_class,p.last_name,p.first_name,d.id AS eligible_doctor_id
    FROM queue q
    JOIN triage_records tr ON tr.id=q.triage_id
    JOIN patients p ON p.id=tr.patient_id
    LEFT JOIN users d ON d.id=tr.doctor_id AND d.role='doctor' AND d.is_active=1
        AND d.approval_status='approved' AND TRIM(d.department)=$department
    WHERE q.queue_class IN ('U','N')
        AND q.status IN ('Waiting','Called','In Consultation','On Hold','No Show')
        AND tr.status IN ('Waiting','Called','In Consultation','In Progress','On Hold','No Show')
    ORDER BY (q.status IN ('On Hold','No Show')),CASE q.queue_class WHEN 'U' THEN 0 ELSE 1 END,q.added_at ASC,tr.id ASC");
if(!$queueResult)die('Unable to load active Patient Queue entries: '.clean($db->error));
$queuePatients=$queueResult->fetch_all(MYSQLI_ASSOC);

$waitingResult=$db->query("SELECT
        SUM(queue_class='U' AND status='Waiting') AS urgent_waiting,
        SUM(queue_class='N' AND status='Waiting') AS nonurgent_waiting
    FROM queue WHERE queue_class IN ('U','N')");
if(!$waitingResult)die('Unable to load current waiting counts: '.clean($db->error));
$waitingCounts=$waitingResult->fetch_assoc();
$queueLimit=20;
$emergencyPageValue=$_GET['emergency_page']??1;
$regularPageValue=$_GET['regular_page']??1;
$emergencyRequested=is_string($emergencyPageValue)?filter_var($emergencyPageValue,FILTER_VALIDATE_INT):false;
$regularRequested=is_string($regularPageValue)?filter_var($regularPageValue,FILTER_VALIDATE_INT):false;
$emergencyPage=is_int($emergencyRequested)&&$emergencyRequested>0?$emergencyRequested:1;
$regularPage=is_int($regularRequested)&&$regularRequested>0?$regularRequested:1;
$emergencyPages=max(1,(int)ceil(count($emergencyPatients)/$queueLimit));
$regularPages=max(1,(int)ceil(count($queuePatients)/$queueLimit));
$emergencyPage=min($emergencyPage,$emergencyPages);
$regularPage=min($regularPage,$regularPages);
$emergencyOffset=($emergencyPage-1)*$queueLimit;
$regularOffset=($regularPage-1)*$queueLimit;
$emergencyPagePatients=array_slice($emergencyPatients,$emergencyOffset,$queueLimit);
$regularPagePatients=array_slice($queuePatients,$regularOffset,$queueLimit);

require_once 'includes/layout_top.php';
?>
<div class="topbar"><div class="tb-l"><h2>Patient Queue</h2></div><div class="tb-r"><span><?= count($queuePatients)+count($emergencyPatients) ?> active patient<?= count($queuePatients)+count($emergencyPatients)===1?'':'s' ?></span></div></div>
<div class="body">
  <style>
    .patient-queue-choices{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-bottom:18px}
    .patient-queue-choice{display:flex;align-items:center;justify-content:space-between;gap:14px;width:100%;min-height:88px;padding:18px;border:2px solid var(--border);border-radius:12px;background:var(--bg2);color:var(--t1);text-align:left;cursor:pointer;transition:border-color .15s,box-shadow .15s}
    .patient-queue-choice[data-queue-target="emergency-panel"]{border-color:rgba(220,38,38,.45)}
    .patient-queue-choice[data-queue-target="regular-panel"]{border-color:rgba(22,163,74,.45)}
    .patient-queue-choice[aria-pressed="true"]{box-shadow:0 0 0 2px currentColor}
    .patient-queue-choice[data-queue-target="emergency-panel"][aria-pressed="true"]{color:var(--red2)}
    .patient-queue-choice[data-queue-target="regular-panel"][aria-pressed="true"]{color:var(--green2)}
    .patient-queue-choice-title{display:block;font-size:18px;font-weight:750;color:var(--t1)}
    .patient-queue-choice-meta{display:block;margin-top:3px;font-size:12px;color:var(--t2)}
    .patient-queue-choice-count{flex:none;font-size:13px;font-weight:700;color:var(--t1)}
    .patient-queue-panel[hidden]{display:none}
    .patient-queue-panel .cb{padding:16px}
    .patient-queue-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:12px}
    .patient-queue-heading h3{margin:0;font-size:17px}
    .patient-queue-empty{text-align:center;color:var(--t3);padding:30px 12px}
    .patient-queue-table{min-width:900px}
    .patient-queue-table-emergency{min-width:720px}
    .patient-queue-number{font-weight:800;color:var(--blue2);white-space:nowrap}
    .patient-queue-name{font-weight:650;color:var(--t1)}
    .patient-queue-wait{white-space:nowrap}
    .patient-queue-details{white-space:nowrap}
    .patient-queue-details a{color:var(--blue2);font-weight:650;text-decoration:none}
    .patient-queue-details a:hover{text-decoration:underline}
    @media(max-width:700px){.patient-queue-choices{grid-template-columns:1fr}.patient-queue-choice{min-height:76px;padding:14px}}
  </style>
  <div class="patient-queue-choices" aria-label="Choose a patient queue">
    <button type="button" class="patient-queue-choice" data-queue-target="emergency-panel" aria-controls="emergency-panel" aria-pressed="true">
      <span>
        <span class="patient-queue-choice-title">Emergency Queue</span>
        <span class="patient-queue-choice-meta">Immediate attention; no queue number</span>
      </span>
      <span class="patient-queue-choice-count"><?= count($emergencyPatients) ?> active</span>
    </button>
    <button type="button" class="patient-queue-choice" data-queue-target="regular-panel" aria-controls="regular-panel" aria-pressed="false">
      <span>
        <span class="patient-queue-choice-title">Urgent / Non-Urgent Queue</span>
        <span class="patient-queue-choice-meta"><?= (int)($waitingCounts['urgent_waiting']??0) ?> Urgent waiting · <?= (int)($waitingCounts['nonurgent_waiting']??0) ?> Non-Urgent waiting</span>
      </span>
      <span class="patient-queue-choice-count"><?= count($queuePatients) ?> active</span>
    </button>
  </div>
  <?php
  $sections=[
      ['id'=>'emergency-panel','title'=>'Emergency Queue','patients'=>$emergencyPagePatients,'emergency'=>true,'hidden'=>false,'total'=>count($emergencyPatients),'page'=>$emergencyPage,'pages'=>$emergencyPages,'offset'=>$emergencyOffset,'pageParam'=>'emergency_page'],
      ['id'=>'regular-panel','title'=>'Urgent / Non-Urgent Queue','patients'=>$regularPagePatients,'emergency'=>false,'hidden'=>true,'total'=>count($queuePatients),'page'=>$regularPage,'pages'=>$regularPages,'offset'=>$regularOffset,'pageParam'=>'regular_page']
  ];
  foreach($sections as $section):
  ?>
  <section class="card patient-queue-panel" id="<?= $section['id'] ?>" aria-label="<?= clean($section['title']) ?>" <?= $section['hidden']?'hidden':'' ?>>
    <div class="cb">
      <div class="patient-queue-heading">
        <h3><?= clean($section['title']) ?></h3>
        <span class="pill <?= $section['emergency']?'pe':'pn' ?>"><?= $section['total'] ?> active</span>
      </div>
      <?php if(!$section['patients']): ?>
        <div class="patient-queue-empty">No active <?= strtolower(clean($section['title'])) ?> patients.</div>
      <?php else: ?>
        <div class="table-scroll table-scroll-wide">
          <table class="tbl patient-queue-table <?= $section['emergency']?'patient-queue-table-emergency':'' ?>">
            <thead>
              <?php if($section['emergency']): ?>
                <tr><th>Patient Name</th><th>Classification</th><th>MEWS Score</th><th>Recorded Date/Time</th><th>Details</th></tr>
              <?php else: ?>
                <tr><th>Queue Number</th><th>Patient Name</th><th>Triage Classification</th><th>Recorded Date/Time</th><th>Waiting Time</th><th>Current Status</th><th>Details</th></tr>
              <?php endif; ?>
            </thead>
            <tbody>
              <?php foreach($section['patients'] as $patient):
                $isEmergency=$section['emergency'];
                $patientName=!empty($patient['last_name'])?formatPatientName($patient['last_name'].', '.$patient['first_name']):'Unidentified patient';
              ?>
                <tr class="<?= $isEmergency?'patient-log-emergency':'' ?>">
                  <?php if($isEmergency): ?>
                    <td>
                      <span class="patient-queue-name"><?= clean($patientName) ?></span>
                      <?php if(!empty($patient['temporary_case_id'])): ?><div style="font-size:11px;color:var(--orange2)"><?= clean($patient['temporary_case_id']) ?></div><?php endif; ?>
                    </td>
                    <td><span class="pill pe">Emergency</span></td>
                    <td><?php if($patient['mews_total']===null): ?>—<?php else: $queueMews=(int)$patient['mews_total']; ?><strong style="color:var(--t1)"><?= $queueMews ?></strong><?php endif; ?></td>
                    <td><?= clean(formatTriageRecordDateTime($patient['created_at']??null)) ?></td>
                    <td class="patient-queue-details"><a href="view_record.php?id=<?= (int)$patient['id'] ?>">View details</a></td>
                  <?php else:
                    $patientStatus=$patient['queue_status'];
                    $patientStatus=$patientStatus==='In Progress'?'In Consultation'
                        :($patientStatus==='Referred'?'Called':$patientStatus);
                    $statusClass=$patientStatus==='Waiting'?'pw':'pc';
                    if($patientStatus==='Waiting'&&$patient['eligible_doctor_id']===null)$patientStatus='Awaiting Doctor Assignment';
                    $queueNumber=queueCode($patient['queue_class'],$patient['queue_number']);
                    $classification=$patient['queue_class']==='U'?'Urgent':'Non-Urgent';
                    $classificationClass=$patient['queue_class']==='U'?'pu':'pn';
                    $waitingTimestamp=strtotime((string)$patient['added_at']);
                    $waitingMinutes=max(0,(int)floor((time()-($waitingTimestamp?:time()))/60));
                    $waitingText=$waitingMinutes>=60
                        ?intdiv($waitingMinutes,60).'h '.($waitingMinutes%60).'m'
                        :$waitingMinutes.' min';
                  ?>
                    <td><span class="patient-queue-number"><?= clean($queueNumber) ?></span></td>
                    <td>
                      <span class="patient-queue-name"><?= clean($patientName) ?></span>
                      <?php if(!empty($patient['temporary_case_id'])): ?><div style="font-size:11px;color:var(--orange2)"><?= clean($patient['temporary_case_id']) ?></div><?php endif; ?>
                    </td>
                    <td><span class="pill <?= $classificationClass ?>"><?= clean($classification) ?></span></td>
                    <td><?= clean(formatTriageRecordDateTime($patient['created_at']??null)) ?></td>
                    <td class="patient-queue-wait"><?= clean($waitingText) ?></td>
                    <td><span class="pill <?= $statusClass ?>"><?= clean($patientStatus) ?></span></td>
                    <td class="patient-queue-details"><a href="view_record.php?id=<?= (int)$patient['id'] ?>">View details</a></td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if($section['pages']>1): ?>
      <nav class="audit-pagination" aria-label="<?= clean($section['title']) ?> pages">
        <?php if($section['page']>1): ?><a href="patient_queue.php?<?= clean(http_build_query([$section['pageParam']=>$section['page']-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
        <?php $firstQueuePage=max(1,$section['page']-2);$lastQueuePage=min($section['pages'],$section['page']+2); ?>
        <?php for($pageNumber=$firstQueuePage;$pageNumber<=$lastQueuePage;$pageNumber++): ?>
          <a href="patient_queue.php?<?= clean(http_build_query([$section['pageParam']=>$pageNumber])) ?>" class="<?= $pageNumber===$section['page']?'current':'' ?>"><?= $pageNumber ?></a>
        <?php endfor; ?>
        <?php if($section['page']<$section['pages']): ?><a href="patient_queue.php?<?= clean(http_build_query([$section['pageParam']=>$section['page']+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
      </nav>
      <?php endif; ?>
    </div>
  </section>
  <?php endforeach; ?>
</div>
<script>
document.querySelectorAll('[data-queue-target]').forEach(function(button){
  button.addEventListener('click',function(){
    var targetId=button.getAttribute('data-queue-target');
    document.querySelectorAll('[data-queue-target]').forEach(function(choice){
      choice.setAttribute('aria-pressed',String(choice===button));
    });
    document.querySelectorAll('.patient-queue-panel').forEach(function(panel){
      panel.hidden=panel.id!==targetId;
    });
  });
});
</script>
<?php require_once 'includes/layout_bot.php'; ?>

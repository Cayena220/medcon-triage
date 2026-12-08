<?php
require_once 'includes/config.php';
requireDoctorStationView();
$title='Patients';
$db=db();
$view=(string)($_GET['view']??'active');
if(!in_array($view,['active','archived'],true))$view='active';
$search=trim((string)($_GET['q']??''));
$classification=(string)($_GET['class']??'');
if(!in_array($classification,['','EMERGENCY','URGENT','OPD'],true))$classification='';
$isOpdDoctor=false;
if(isDoctor()){
    $departmentStmt=$db->prepare("SELECT department FROM users
        WHERE id=? AND role='doctor' AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$departmentStmt)die('Unable to verify Doctor department: '.clean($db->error));
    $doctorId=(int)($_SESSION['uid']??0);
    $departmentStmt->bind_param('i',$doctorId);
    if(!$departmentStmt->execute())die('Unable to verify Doctor department: '.clean($departmentStmt->error));
    $doctorRow=$departmentStmt->get_result()->fetch_assoc();
    $departmentStmt->close();
    $isOpdDoctor=$doctorRow&&isOutpatientDepartment($doctorRow['department']??'');
}
$requestedPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$page=is_int($requestedPage)&&$requestedPage>0?$requestedPage:1;
$limit=20;
$classificationSql="CASE
    WHEN tr.dss_category BETWEEN 1 AND 2 THEN 'EMERGENCY'
    WHEN tr.dss_category BETWEEN 3 AND 4 THEN 'URGENT'
    WHEN tr.dss_category=5 THEN 'OPD'
    WHEN UPPER(tr.ai_class)='EMERGENCY' THEN 'EMERGENCY'
    WHEN UPPER(tr.ai_class)='URGENT' THEN 'URGENT'
    ELSE 'OPD' END";
$did=(int)($_SESSION['uid']??0);
$doctorDepartmentCondition=doctorTriageScopeSql($did);
$completedStatusCondition="tr.status IN ('Done','Completed')";
$archivedCondition="((($classificationSql)='EMERGENCY' AND ($completedStatusCondition OR eq.emergency_status='Completed'))
    OR (($classificationSql)<>'EMERGENCY' AND $completedStatusCondition))";
$statusCondition=$view==='active'
    ?"tr.status IN ('Referred','Waiting','Called','In Progress','In Consultation')
        AND (($classificationSql)<>'EMERGENCY' OR eq.emergency_id IS NULL OR eq.emergency_status<>'Completed')"
    :$archivedCondition;
$where=[$statusCondition,$doctorDepartmentCondition];$params=[];$types='';
if($search!==''){
    $where[]="(CAST(tr.id AS CHAR) LIKE ? OR p.last_name LIKE ? OR p.first_name LIKE ? OR p.middle_name LIKE ? OR tr.primary_complaint LIKE ? OR tr.temporary_case_id LIKE ?)";
    $term='%'.$search.'%';array_push($params,$term,$term,$term,$term,$term,$term);$types.='ssssss';
}
if($classification!==''){$where[]="($classificationSql)=?";$params[]=$classification;$types.='s';}
$whereSql=implode(' AND ',$where);
$fromSql='FROM triage_records tr JOIN patients p ON tr.patient_id=p.id
    LEFT JOIN queue q ON q.triage_id=tr.id
    LEFT JOIN emergency_queue eq ON eq.triage_id=tr.id AND eq.patient_id=tr.patient_id';
$countStmt=$db->prepare("SELECT COUNT(DISTINCT tr.id) AS total $fromSql WHERE $whereSql");
if(!$countStmt)die('Unable to prepare patient count: '.clean($db->error));
if($types!=='')$countStmt->bind_param($types,...$params);
if(!$countStmt->execute())die('Unable to count patients: '.clean($countStmt->error));
$total=(int)($countStmt->get_result()->fetch_assoc()['total']??0);$countStmt->close();
$activeCount=(int)($db->query("SELECT COUNT(DISTINCT tr.id) AS c
    FROM triage_records tr
    LEFT JOIN emergency_queue eq ON eq.triage_id=tr.id AND eq.patient_id=tr.patient_id
    WHERE tr.status IN ('Referred','Waiting','Called','In Progress','In Consultation')
      AND (($classificationSql)<>'EMERGENCY' OR eq.emergency_id IS NULL OR eq.emergency_status<>'Completed')
      AND $doctorDepartmentCondition")->fetch_assoc()['c']??0);
$archivedCount=(int)($db->query("SELECT COUNT(DISTINCT tr.id) AS c
    FROM triage_records tr
    LEFT JOIN emergency_queue eq ON eq.triage_id=tr.id AND eq.patient_id=tr.patient_id
    WHERE $archivedCondition AND $doctorDepartmentCondition")->fetch_assoc()['c']??0);
$totalPages=max(1,(int)ceil($total/$limit));
$page=min($page,$totalPages);$offset=($page-1)*$limit;
$stmt=$db->prepare("SELECT tr.*,eq.emergency_status AS emergency_status,
        p.last_name,p.first_name,p.date_of_birth,p.sex,q.queue_number,q.queue_class,q.priority,q.status AS q_status
    $fromSql WHERE $whereSql
    ORDER BY CASE WHEN ($classificationSql)='EMERGENCY' THEN 0 ELSE 1 END,
    q.priority DESC,q.added_at ASC,tr.created_at ASC,tr.id DESC LIMIT ? OFFSET ?");
if(!$stmt)die('Unable to prepare patient list: '.clean($db->error));
$queryTypes=$types.'ii';$queryParams=$params;$queryParams[]=$limit;$queryParams[]=$offset;
$stmt->bind_param($queryTypes,...$queryParams);
if(!$stmt->execute())die('Unable to load patients: '.clean($stmt->error));
$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
$queryValues=['view'=>$view,'q'=>$search,'class'=>$classification];
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <h2>Patients</h2>
  </div>
</div>

<div class="body">

<!-- View Tabs -->
<div class="view-tabs" style="margin-bottom:18px">
  <a href="?view=active" class="view-tab <?= $view==='active'?'active':'' ?>">
    <span class="vt-label">Active</span>
    <span class="vt-count <?= $activeCount>0?'opd':'' ?>"><?= $activeCount ?></span>
  </a>
  <a href="?view=archived" class="view-tab <?= $view==='archived'?'active':'' ?>">
    <span class="vt-label">Archived (Completed)</span>
    <span class="vt-count"><?= $archivedCount ?></span>
  </a>
</div>

<div class="card"><div class="cb">
  <form method="GET" class="audit-filters">
    <input type="hidden" name="view" value="<?= clean($view) ?>">
    <input type="search" name="q" value="<?= clean($search) ?>" placeholder="Search patient, complaint, case ID, or record #" aria-label="Search patients">
    <select name="class" aria-label="Filter by classification">
      <option value="">All classifications</option>
      <?php if(!$isOpdDoctor): ?><option value="EMERGENCY" <?= $classification==='EMERGENCY'?'selected':'' ?>>Emergency</option><?php endif; ?>
      <option value="URGENT" <?= $classification==='URGENT'?'selected':'' ?>>Urgent</option>
      <option value="OPD" <?= $classification==='OPD'?'selected':'' ?>>Non-Urgent</option>
    </select>
    <button type="submit" class="btn b-blue">Filter</button>
    <?php if($search!==''||$classification!==''): ?><a href="my_patients.php?view=<?= clean($view) ?>" class="btn b-ghost">Reset</a><?php endif; ?>
  </form>
</div></div>

<?php if(!$rows): ?>
<div class="card"><div class="cb" style="text-align:center;padding:50px;color:var(--t3)">
  <div><?= $view==='active'?'No active patients. Complete consultations to archive them.':'No archived patients yet.' ?></div>
</div></div>
<?php else: ?>
<div class="card">
<div class="table-scroll table-scroll-wide"><table class="tbl">
  <thead><tr><th>Queue</th><th>Patient</th><th>Age/Gender</th><th>Complaint</th><th>Classification</th><th>Recorded Date/Time</th><th>Disposition</th><th></th></tr></thead>
  <tbody>
  <?php foreach($rows as $r):
    $category=(int)($r['dss_category']??0);
    $badgeCls=$category?triageCategoryLabel($category):triageClassLabel($r['ai_class']);
    $pc=$badgeCls==='Emergency'?'pe':($badgeCls==='Urgent'?'pu':'pn');
    $patientAge=calculatePatientAge($r['date_of_birth']??null);
    $age=$patientAge===null?'—':$patientAge.'y';
    $recordStatus=$badgeCls==='Emergency'&&!empty($r['emergency_status'])
        ?$r['emergency_status']
        :($r['status']==='Done'?'Completed':($r['status']==='In Progress'?'In Consultation':($r['status']==='Referred'?'Called':$r['status'])));
    $patientName=!empty($r['is_unidentified'])?'Unidentified patient':formatPatientName($r['last_name'].', '.$r['first_name']);
  ?>
  <tr>
    <td style="font-weight:700;color:<?= $badgeCls==='Emergency'?'var(--red2)':($badgeCls==='Urgent'?'var(--orange2)':'var(--blue2)') ?>"><?= $badgeCls==='Emergency'?'—':clean(queueCode($r['queue_class'],$r['queue_number'],$category?:$r['ai_class'])) ?></td>
    <td><strong><?= clean($patientName) ?></strong><?php if(!empty($r['temporary_case_id'])): ?><div style="font-size:10px;color:var(--orange2)"><?= clean($r['temporary_case_id']) ?></div><?php endif; ?></td>
    <td style="color:var(--t2)"><?= $age ?> / <?= $r['sex'] ? $r['sex'][0] : '—' ?></td>
    <td style="color:var(--t2)"><?= clean(mb_substr($r['primary_complaint']??'—',0,24)) ?></td>
    <td><span class="pill <?= $pc ?>"><?= $badgeCls ?></span></td>
    <td style="font-size:12px;color:var(--t2)"><?= clean(formatTriageRecordDateTime($r['created_at']??null)) ?></td>
    <td style="font-size:12px"><?= $r['disposition'] ?></td>
    <td>
      <?php if($badgeCls!=='Emergency'&&$recordStatus!=='Completed'&&in_array($r['status'],['In Progress','In Consultation','Called'],true)&&isDoctor()): ?>
      <a href="consult.php?id=<?= $r['id'] ?>&amp;return_view=<?= ($r['queue_class']??'')==='N'?'opd':'urgent' ?>" class="btn b-blue" style="padding:5px 11px;font-size:12px"><?= $r['status']==='Called'?'Start Consultation':'Continue' ?></a>
      <?php else: ?>
      <a href="view_record.php?id=<?= $r['id'] ?>" style="color:var(--blue2);font-size:12px;text-decoration:none">View</a>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
<?php endif; ?>
<?php if($totalPages>1): ?><nav class="audit-pagination" aria-label="My patient pages">
  <?php if($page>1): ?><a href="my_patients.php?<?= clean(http_build_query($queryValues+['page'=>$page-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
  <?php $firstPage=max(1,$page-2);$lastPage=min($totalPages,$page+2);
  if($firstPage>1): ?><a href="my_patients.php?<?= clean(http_build_query($queryValues+['page'=>1])) ?>">1</a><?php if($firstPage>2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
  <?php for($pageNumber=$firstPage;$pageNumber<=$lastPage;$pageNumber++): ?><a href="my_patients.php?<?= clean(http_build_query($queryValues+['page'=>$pageNumber])) ?>" class="<?= $pageNumber===$page?'current':'' ?>"><?= $pageNumber ?></a><?php endfor; ?>
  <?php if($lastPage<$totalPages): ?><?php if($lastPage<$totalPages-1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="my_patients.php?<?= clean(http_build_query($queryValues+['page'=>$totalPages])) ?>"><?= $totalPages ?></a><?php endif; ?>
  <?php if($page<$totalPages): ?><a href="my_patients.php?<?= clean(http_build_query($queryValues+['page'=>$page+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
</nav><?php endif; ?>
</div>
<?php require_once 'includes/layout_bot.php'; ?>

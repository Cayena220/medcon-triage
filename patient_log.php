<?php
require_once 'includes/config.php';
require_once 'includes/history_filters.php';
requireNurseStationView();
$title='Patient Log';
$db=db();

$search=trim((string)($_GET['q']??''));
$historyFilters=patientHistoryFilters();
$historyOrder=patientHistoryOrder($historyFilters);
$today=date('Y-m-d');
$dateFrom=trim((string)($_GET['from']??$today));
$dateTo=trim((string)($_GET['to']??$today));
if(($dateFrom==='all'||$dateTo==='all')||(!isset($_GET['from'])&&!isset($_GET['to'])&&($_GET['date']??'')==='all')){
    $dateFrom='';
    $dateTo='';
}elseif(isset($_GET['date'])&&!isset($_GET['from'])&&!isset($_GET['to'])){
    $legacyDate=trim((string)$_GET['date']);
    $dateFrom=$legacyDate==='today'?$today:$legacyDate;
    $dateTo=$dateFrom;
}
$calendarRange=patientHistoryDateRange($historyFilters);
if($calendarRange!==null)[$dateFrom,$dateTo]=$calendarRange;
$classification=trim((string)($_GET['class']??''));
$requestedPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$page=is_int($requestedPage)&&$requestedPage>0?$requestedPage:1;
$limit=20;
$filterError='';
$validDateFrom=$dateFrom===''?true:(DateTime::createFromFormat('!Y-m-d',$dateFrom) instanceof DateTime&&DateTime::createFromFormat('!Y-m-d',$dateFrom)->format('Y-m-d')===$dateFrom);
$validDateTo=$dateTo===''?true:(DateTime::createFromFormat('!Y-m-d',$dateTo) instanceof DateTime&&DateTime::createFromFormat('!Y-m-d',$dateTo)->format('Y-m-d')===$dateTo);
if(!$validDateFrom||!$validDateTo){$filterError='Enter valid calendar dates.';$dateFrom='';$dateTo='';}
elseif($dateFrom!==''&&$dateTo!==''&&$dateFrom>$dateTo){$filterError='The From date must be on or before the To date.';$dateFrom='';$dateTo='';}
if(!in_array($classification,['','DRAFT','EMERGENCY','URGENT','OPD'],true))$classification='';

$classificationSql="CASE
    WHEN tr.status='Draft' THEN 'DRAFT'
    WHEN tr.dss_category BETWEEN 1 AND 2 THEN 'EMERGENCY'
    WHEN tr.dss_category BETWEEN 3 AND 4 THEN 'URGENT'
    WHEN tr.dss_category = 5 THEN 'OPD'
    WHEN UPPER(tr.ai_class)='EMERGENCY' THEN 'EMERGENCY'
    WHEN UPPER(tr.ai_class)='URGENT' THEN 'URGENT'
    ELSE 'OPD' END";
$where=['1=1'];$params=[];$types='';
if($search!==''){
    $where[]="(CAST(tr.id AS CHAR) LIKE ? OR p.last_name LIKE ? OR p.first_name LIKE ? OR p.middle_name LIKE ? OR tr.primary_complaint LIKE ?)";
    $term='%'.$search.'%';
    array_push($params,$term,$term,$term,$term,$term);
    $types.='sssss';
}
if($historyFilters['temporary_id']!==''){$where[]='tr.temporary_case_id=?';$params[]=$historyFilters['temporary_id'];$types.='s';}
if($dateFrom!==''){$where[]='tr.created_at >= ?';$params[]=$dateFrom.' 00:00:00';$types.='s';}
if($dateTo!==''){$where[]='tr.created_at < DATE_ADD(?, INTERVAL 1 DAY)';$params[]=$dateTo;$types.='s';}
if($classification!==''){$where[]="($classificationSql)=?";$params[]=$classification;$types.='s';}
$whereSql=implode(' AND ',$where);
$fromSql='FROM triage_records tr JOIN patients p ON tr.patient_id=p.id';

$summary=$db->prepare("SELECT COUNT(DISTINCT tr.id) AS total,
    COUNT(DISTINCT CASE WHEN tr.status='Draft' THEN tr.id END) AS pending,
    COUNT(DISTINCT CASE WHEN ($classificationSql)='EMERGENCY' THEN tr.id END) AS emergency,
    COUNT(DISTINCT CASE WHEN ($classificationSql)='URGENT' THEN tr.id END) AS urgent,
    COUNT(DISTINCT CASE WHEN ($classificationSql)='OPD' THEN tr.id END) AS non_urgent
    $fromSql WHERE $whereSql");
if(!$summary)die('Unable to prepare patient-log summary: '.clean($db->error));
if($types!=='')$summary->bind_param($types,...$params);
if(!$summary->execute())die('Unable to load patient-log summary: '.clean($summary->error));
$counts=$summary->get_result()->fetch_assoc();$summary->close();
$total=(int)($counts['total']??0);
$totalPages=max(1,(int)ceil($total/$limit));
$page=min($page,$totalPages);
$offset=($page-1)*$limit;

$sql="SELECT tr.*,p.last_name,p.first_name,p.date_of_birth,p.age AS patient_age,p.sex
    $fromSql WHERE $whereSql
    ORDER BY $historyOrder LIMIT ? OFFSET ?";
$stmt=$db->prepare($sql);
if(!$stmt)die('Unable to prepare patient-log entries: '.clean($db->error));
$queryTypes=$types.'ii';$queryParams=$params;$queryParams[]=$limit;$queryParams[]=$offset;
$stmt->bind_param($queryTypes,...$queryParams);
if(!$stmt->execute())die('Unable to load patient-log entries: '.clean($stmt->error));
$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
$queryValues=$historyFilters+['q'=>$search,'from'=>$dateFrom,'to'=>$dateTo,'class'=>$classification];
$exportUrl='api/export.php?'.http_build_query($queryValues);
require_once 'includes/layout_top.php';
?>
<div class="topbar"><div class="tb-l"><h2>Patient Log</h2></div><div class="tb-r"><span><?= number_format($total) ?> records · <?= number_format((int)$counts['pending']) ?> pending assessment</span></div></div>
<div class="body">
<?php if($filterError): ?><div class="alert danger" data-snackbar="warning"><?= clean($filterError) ?></div><?php endif; ?>
<div class="mets">
  <div class="met"><div class="mn"><?= $total ?></div><div class="ml">Total</div></div>
  <div class="met hl-r"><div class="mn"><?= (int)$counts['emergency'] ?></div><div class="ml">Emergency</div></div>
  <div class="met hl-o"><div class="mn"><?= (int)$counts['urgent'] ?></div><div class="ml">Urgent</div></div>
  <div class="met hl-g"><div class="mn"><?= (int)$counts['non_urgent'] ?></div><div class="ml">Non-Urgent</div></div>
</div>
<div class="card" style="margin-bottom:14px"><div class="cb" style="padding:11px 16px">
  <form method="GET" class="audit-filters patient-log-filters history-toolbar">
    <?php renderPatientHistoryFilters($historyFilters); ?>
    <input type="search" name="q" value="<?= clean($search) ?>" placeholder="Search patient, complaint, or record ID" aria-label="Search patients">
    <label style="display:flex;align-items:center;gap:6px;color:var(--t2);font-size:12px">From <input type="date" name="from" data-min-date="1900-01-01" data-max-date="<?= $today ?>" value="<?= clean($dateFrom) ?>" aria-label="From date"></label>
    <label style="display:flex;align-items:center;gap:6px;color:var(--t2);font-size:12px">To <input type="date" name="to" data-min-date="1900-01-01" data-max-date="<?= $today ?>" value="<?= clean($dateTo) ?>" aria-label="To date"></label>
    <select name="class" aria-label="Filter by classification">
      <option value="">All classifications</option>
      <option value="DRAFT" <?= $classification==='DRAFT'?'selected':'' ?>>Assessment pending</option>
      <option value="EMERGENCY" <?= $classification==='EMERGENCY'?'selected':'' ?>>Emergency</option>
      <option value="URGENT" <?= $classification==='URGENT'?'selected':'' ?>>Urgent</option>
      <option value="OPD" <?= $classification==='OPD'?'selected':'' ?>>Non-Urgent</option>
    </select>
    <button type="submit" class="btn b-blue">Filter</button>
    <?php if(isNurse()): ?><a href="<?= clean($exportUrl) ?>" class="btn b-ghost">CSV</a><?php endif; ?>
  </form>
  <div style="display:flex;gap:8px;margin-top:8px">
    <?php
      $todayParams=['temporary_id'=>$historyFilters['temporary_id'],'sort'=>$historyFilters['sort'],'q'=>$search,'from'=>$today,'to'=>$today,'class'=>$classification];
      $allParams=['temporary_id'=>$historyFilters['temporary_id'],'sort'=>$historyFilters['sort'],'q'=>$search,'from'=>'all','to'=>'all','class'=>$classification];
    ?>
    <a class="btn b-ghost" href="patient_log.php?<?= htmlspecialchars(http_build_query($todayParams),ENT_QUOTES,'UTF-8') ?>">Today</a>
    <a class="btn b-ghost" href="patient_log.php?<?= htmlspecialchars(http_build_query($allParams),ENT_QUOTES,'UTF-8') ?>">All dates</a>
  </div>
</div></div>
<div class="card patient-log-print-area">
  <div class="table-scroll table-scroll-wide"><table class="tbl">
    <thead><tr><th>#</th><th>Patient</th><th>Age/Gender</th><th>Complaint</th><th>MEWS</th><th>Classification</th><th>Recorded Date &amp; Time</th><th></th></tr></thead>
    <tbody>
    <?php if(!$rows): ?><tr><td colspan="8" style="text-align:center;color:var(--t3);padding:40px">No records match these filters.</td></tr>
    <?php else: foreach($rows as $r):
      $category=(int)($r['dss_category']??0);
      $draft=$r['status']==='Draft';
      $label=$draft?'Assessment pending':($category?triageCategoryLabel($category):triageClassLabel($r['ai_class']));
      $pillClass=$draft?'pdraft':($label==='Emergency'?'pe':($label==='Urgent'?'pu':'pn'));
      $temporaryCase=!empty($r['temporary_case_id']);
      $mewsValue=$r['mews_total']??null;
      $mewsDisplay=$draft||$mewsValue===null?'—':(string)(int)$mewsValue;
      $calculatedAge=calculatePatientAge($r['date_of_birth']??null);
      if($calculatedAge===null&&isset($r['patient_age'])&&(int)$r['patient_age']>0)$calculatedAge=(int)$r['patient_age'];
      $age=$calculatedAge===null?'—':$calculatedAge.'y';
    ?>
      <tr class="<?= $label==='Emergency'?'patient-log-emergency':'' ?>">
        <td style="color:var(--t2)">#<?= (int)$r['id'] ?></td>
        <td><strong><?= clean(formatPatientName($r['last_name'].', '.$r['first_name'])) ?></strong><?php if(!empty($r['temporary_case_id'])): ?><div style="font-size:10px;color:var(--orange2)"><?= clean($r['temporary_case_id']) ?></div><?php endif; ?></td>
        <td style="color:var(--t2)"><?= clean($age) ?> / <?= !empty($r['sex'])?clean(substr($r['sex'],0,1)):'—' ?></td>
        <td style="color:var(--t2)"><?= clean(mb_substr(trim((string)($r['primary_complaint']??''))?:($temporaryCase||$draft?'Assessment pending':'—'),0,22)) ?></td>
        <td><?= clean($mewsDisplay) ?></td>
        <td><span class="pill <?= $pillClass ?>"><?= clean($label) ?></span></td>
        <td style="color:var(--t2);font-size:12px"><?= clean(formatTriageRecordDateTime($r['created_at']??null)) ?></td>
        <td style="white-space:nowrap">
          <?php if(isNurse()&&$r['status']==='Draft'): ?><a href="triage.php?resume_draft=<?= (int)$r['id'] ?>" class="btn b-blue" style="padding:5px 9px;font-size:12px">Resume Draft</a><?php endif; ?>
          <a href="view_record.php?id=<?= (int)$r['id'] ?>&amp;back=patient_log" style="color:var(--blue2);font-size:12px;text-decoration:none;margin-left:6px">View</a>
        </td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table></div>
</div>
<?php if($totalPages>1): ?><nav class="audit-pagination" aria-label="Patient log pages">
  <?php if($page>1): ?><a href="patient_log.php?<?= clean(http_build_query($queryValues+['page'=>$page-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
  <?php $firstPage=max(1,$page-2);$lastPage=min($totalPages,$page+2);
  if($firstPage>1): ?><a href="patient_log.php?<?= clean(http_build_query($queryValues+['page'=>1])) ?>">1</a><?php if($firstPage>2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
  <?php for($pageNumber=$firstPage;$pageNumber<=$lastPage;$pageNumber++): ?><a href="patient_log.php?<?= clean(http_build_query($queryValues+['page'=>$pageNumber])) ?>" class="<?= $pageNumber===$page?'current':'' ?>"><?= $pageNumber ?></a><?php endfor; ?>
  <?php if($lastPage<$totalPages): ?><?php if($lastPage<$totalPages-1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="patient_log.php?<?= clean(http_build_query($queryValues+['page'=>$totalPages])) ?>"><?= $totalPages ?></a><?php endif; ?>
  <?php if($page<$totalPages): ?><a href="patient_log.php?<?= clean(http_build_query($queryValues+['page'=>$page+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
</nav><?php endif; ?>
</div>
<?php require_once 'includes/layout_bot.php'; ?>

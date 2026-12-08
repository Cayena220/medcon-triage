<?php
require_once 'includes/config.php';
require_once 'includes/history_filters.php';
if(isDepartmentNurse())requireLogin();
else requireReportsAccess();
$title=isDepartmentNurse()?'Department Patient Records':'All Records';
require_once 'includes/layout_top.php';
$db=db();
$requestedPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$page=is_int($requestedPage)&&$requestedPage>0?$requestedPage:1;
$lim=20;
$q=trim((string)($_GET['q']??'')); $cf=(string)($_GET['class']??'');
$historyFilters=patientHistoryFilters();
$historyOrder=patientHistoryOrder($historyFilters);
$today=date('Y-m-d');
$ticket=is_string($_GET['ticket']??null)?strtoupper(trim($_GET['ticket'])):'';
$ticketFilter=preg_match('/^([UN])-?([0-9]{1,8})$/D',$ticket,$ticketParts)===1;
$dateFrom=is_string($_GET['from']??null)?trim($_GET['from']):'';
$dateTo=is_string($_GET['to']??null)?trim($_GET['to']):'';
$calendarRange=patientHistoryDateRange($historyFilters);
if($calendarRange!==null)[$dateFrom,$dateTo]=$calendarRange;
$filterError='';
$validDateFrom=$dateFrom===''||(DateTime::createFromFormat('!Y-m-d',$dateFrom) instanceof DateTime&&DateTime::createFromFormat('!Y-m-d',$dateFrom)->format('Y-m-d')===$dateFrom);
$validDateTo=$dateTo===''||(DateTime::createFromFormat('!Y-m-d',$dateTo) instanceof DateTime&&DateTime::createFromFormat('!Y-m-d',$dateTo)->format('Y-m-d')===$dateTo);
if(!$validDateFrom||!$validDateTo){
    $filterError='Enter valid calendar dates.';
    $dateFrom='';$dateTo='';
}elseif($dateFrom!==''&&$dateTo!==''&&$dateFrom>$dateTo){
    $filterError='The From date must be on or before the To date.';
    $dateFrom='';$dateTo='';
}
if(!in_array($cf,['','EMERGENCY','URGENT','OPD'],true))$cf='';
$where="tr.status<>'Draft'"; $p=[]; $ty='';
if(isDepartmentNurse())$where.=' AND '.departmentNurseTriageScopeSql((int)$_SESSION['uid']);
$classificationSql="CASE
    WHEN tr.dss_category BETWEEN 1 AND 2 THEN 'EMERGENCY'
    WHEN tr.dss_category BETWEEN 3 AND 4 THEN 'URGENT'
    WHEN tr.dss_category=5 THEN 'OPD'
    WHEN UPPER(tr.ai_class)='EMERGENCY' THEN 'EMERGENCY'
    WHEN UPPER(tr.ai_class)='URGENT' THEN 'URGENT'
    ELSE 'OPD' END";
if($q){$where.=" AND (p.last_name LIKE ? OR p.first_name LIKE ? OR p.middle_name LIKE ? OR tr.primary_complaint LIKE ? OR CAST(tr.id AS CHAR) LIKE ?)";$s="%$q%";array_push($p,$s,$s,$s,$s,$s);$ty.='sssss';}
if($historyFilters['temporary_id']!==''){$where.=' AND tr.temporary_case_id=?';$p[]=$historyFilters['temporary_id'];$ty.='s';}
if($ticketFilter){
    $where.=' AND q.queue_class=? AND q.queue_number=?';
    $p[]=$ticketParts[1];$p[]=(int)$ticketParts[2];$ty.='si';
}
if($cf){$where.=" AND ($classificationSql)=?";$p[]=$cf;$ty.='s';}
if($dateFrom!==''){$where.=' AND tr.created_at >= ?';$p[]=$dateFrom.' 00:00:00';$ty.='s';}
if($dateTo!==''){$where.=' AND tr.created_at < DATE_ADD(?, INTERVAL 1 DAY)';$p[]=$dateTo;$ty.='s';}
$fromSql="FROM triage_records tr JOIN patients p ON tr.patient_id=p.id LEFT JOIN queue q ON q.triage_id=tr.id";
$cs=$db->prepare("SELECT COUNT(DISTINCT tr.id) AS total $fromSql WHERE $where");
if(!$cs)die('Unable to prepare records count: '.clean($db->error));
if($ty!=='')$cs->bind_param($ty,...$p);
if(!$cs->execute())die('Unable to count records: '.clean($cs->error));
$tot=(int)($cs->get_result()->fetch_assoc()['total']??0);$cs->close();
$tp=max(1,(int)ceil($tot/$lim));
$page=min($page,$tp);
$off=($page-1)*$lim;
$rows=[];
$st=$db->prepare("SELECT tr.*,p.last_name,p.first_name,p.date_of_birth,p.age AS patient_age,p.sex,q.queue_number,q.queue_class,q.priority $fromSql WHERE $where ORDER BY $historyOrder LIMIT $lim OFFSET $off");
if(!$st)die('Unable to prepare patient records: '.clean($db->error));
if($ty!=='')$st->bind_param($ty,...$p);
if(!$st->execute())die('Unable to load patient records: '.clean($st->error));
$rows=$st->get_result()->fetch_all(MYSQLI_ASSOC);$st->close();
$queryValues=$historyFilters+['ticket'=>$ticket,'q'=>$q,'class'=>$cf,'from'=>$dateFrom,'to'=>$dateTo];
$todayUrl='all_records.php?'.http_build_query(['q'=>$q,'class'=>$cf,'from'=>$today,'to'=>$today]);
?>
<style>
@media print {
  @page { size: landscape; margin: 10mm; }
  body * { visibility: hidden !important; }
  .records-print-area,
  .records-print-area * { visibility: visible !important; }
  .records-print-area {
    position: absolute !important;
    inset: 0 auto auto 0 !important;
    width: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    box-shadow: none !important;
    overflow: visible !important;
    background: #fff !important;
    color: #000 !important;
  }
  .records-print-area .table-scroll { overflow: visible !important; }
  .records-print-area .table-scroll > .tbl { min-width: 0 !important; }
  .records-print-area table { width: 100%; border-collapse: collapse; }
  .records-print-area th,
  .records-print-area td {
    padding: 5px 6px !important;
    border: 1px solid #999 !important;
    background: #fff !important;
    color: #000 !important;
    font-size: 9pt !important;
    white-space: normal !important;
  }
  .records-print-area th { font-weight: 700; }
  .records-print-area th:last-child,
  .records-print-area td:last-child { display: none !important; }
}
</style>
<div class="topbar">
  <div class="tb-l">
    <h2><?= clean($title) ?></h2>
  </div>
  <div class="tb-r">
    <button type="button" onclick="window.print()" class="btn b-ghost">Print</button>
  </div>
</div>
<div class="body">
<?php if($filterError): ?><div class="alert danger" data-snackbar="warning"><?= clean($filterError) ?></div><?php endif; ?>
<div class="card" style="margin-bottom:14px">
  <div class="cb" style="padding:11px 16px">
    <form id="filterForm" class="audit-filters history-toolbar" method="GET">
      <?php renderPatientHistoryFilters($historyFilters); ?>
      <label>Queue ticket <input type="search" name="ticket" value="<?= clean($ticket) ?>" placeholder="U-001 or N-001" pattern="[UuNn]-?[0-9]{1,8}"></label>
      <input type="search" name="q" value="<?= clean($q) ?>" placeholder="Search patient, complaint, or record ID…" aria-label="Search patient records" style="padding:7px 10px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-family:inherit;font-size:13px;width:220px">
      <label style="display:flex;align-items:center;gap:6px;color:var(--t2);font-size:12px">From <input type="date" name="from" max="<?= clean($today) ?>" value="<?= clean($dateFrom) ?>" aria-label="From date" style="padding:7px 8px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-family:inherit;font-size:13px"></label>
      <label style="display:flex;align-items:center;gap:6px;color:var(--t2);font-size:12px">To <input type="date" name="to" max="<?= clean($today) ?>" value="<?= clean($dateTo) ?>" aria-label="To date" style="padding:7px 8px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-family:inherit;font-size:13px"></label>
      <select name="class" onchange="document.getElementById('filterForm').submit()" style="padding:7px 10px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-family:inherit;font-size:13px;cursor:pointer">
        <option value="">All</option>
        <option value="EMERGENCY" <?= $cf==='EMERGENCY'?'selected':'' ?>>Emergency</option>
        <option value="URGENT" <?= $cf==='URGENT'?'selected':'' ?>>Urgent</option>
        <option value="OPD" <?= $cf==='OPD'?'selected':'' ?>>Non-Urgent</option>
      </select>
      <button type="submit" class="btn b-blue" style="padding:7px 14px">Search</button>
      <a href="<?= clean($todayUrl) ?>" class="btn b-ghost" style="padding:7px 14px">Today</a>
      <a href="all_records.php" class="btn b-ghost" style="padding:7px 14px">Reset</a>
    </form>
  </div>
</div>
<div class="card records-print-area"><div class="table-scroll table-scroll-wide"><table class="tbl all-records-table">
  <thead><tr><th>#</th><th>Date/Time</th><th>Patient</th><th>Age/Gender</th><th>Complaint</th><th>MEWS</th><th>Classification</th><th>Queue</th><th>Department</th><th>Status</th><th>Disposition</th><th></th></tr></thead>
  <tbody>
  <?php if(!$rows): ?>
    <tr><td colspan="12" style="text-align:center;color:var(--t3);padding:40px">No records found.</td></tr>
  <?php else: foreach($rows as $r):
    $cls=$r['ai_class'];$mt=$r['mews_total'];
    $category=(int)($r['dss_category']??0);
    $badgeCls=$category?triageCategoryLabel($category):triageClassLabel($cls);
    $pc=$badgeCls==='Emergency'?'pe':($badgeCls==='Urgent'?'pu':'pn');
    $temporaryCase=!empty($r['temporary_case_id']);
    $mewsIncomplete=$temporaryCase&&((int)$r['bp_systolic']===0||(int)$r['heart_rate']===0||(int)$r['respiratory_rate']===0||(float)$r['temperature']===0.0||(int)$r['spo2']===0);
    $patientAge=calculatePatientAge($r['date_of_birth']??null);
    if($patientAge===null&&isset($r['patient_age'])&&(int)$r['patient_age']>0)$patientAge=(int)$r['patient_age'];
    $age=$patientAge===null?'—':$patientAge.'y';
  ?>
    <tr>
      <td style="color:var(--t2)">#<?= $r['id'] ?></td>
      <td style="font-size:12px;color:var(--t2)"><?= clean(formatTriageRecordDateTime($r['created_at']??null)) ?></td>
      <td><strong><?= clean(formatPatientName($r['last_name'].', '.$r['first_name'])) ?></strong><?php if(!empty($r['temporary_case_id'])): ?><div style="font-size:10px;color:var(--orange2)"><?= clean($r['temporary_case_id']) ?></div><?php endif; ?></td>
      <td style="color:var(--t2)"><?= clean($age) ?>/<?= !empty($r['sex'])?$r['sex'][0]:'—' ?></td>
      <td style="color:var(--t2)"><?= clean(mb_substr(trim((string)($r['primary_complaint']??''))?:($temporaryCase?'Assessment pending':'—'),0,20)) ?></td>
      <td><span style="font-weight:800;color:var(--t1)"><?= $mewsIncomplete?'—':$mt ?></span></td>
      <td><span class="pill <?= $pc ?>"><?= $badgeCls ?></span></td>
      <td style="font-weight:700;color:<?= $badgeCls==='Emergency'?'var(--red2)':($badgeCls==='Urgent'?'var(--orange2)':'var(--blue2)') ?>"><?= $badgeCls==='Emergency'?'—':clean(queueCode($r['queue_class'],$r['queue_number'],$category?:$r['ai_class'])) ?></td>
      <td><?= clean(hospitalDepartmentName(trim((string)$r['department']) ?: 'OPD')) ?></td>
      <td><?= clean($r['status']) ?></td>
      <td style="font-size:12px"><?= clean((string)$r['disposition']) ?></td>
      <td><a href="view_record.php?id=<?= $r['id'] ?>&amp;back=all_records" style="color:var(--blue2);font-size:12px;text-decoration:none">View</a></td>
    </tr>
  <?php endforeach;endif; ?>
  </tbody>
</table></div></div>
<style>
.records-print-area .all-records-table{font-size:13px}
.records-print-area .all-records-table th,
.records-print-area .all-records-table td{padding:7px 9px;line-height:1.35;white-space:nowrap}
</style>
<?php if($tp>1): ?><nav class="audit-pagination" aria-label="Patient record pages">
  <?php if($page>1): ?><a href="all_records.php?<?= clean(http_build_query($queryValues+['page'=>$page-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
  <?php $firstPage=max(1,$page-2);$lastPage=min($tp,$page+2);
  if($firstPage>1): ?><a href="all_records.php?<?= clean(http_build_query($queryValues+['page'=>1])) ?>">1</a><?php if($firstPage>2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
  <?php for($pageNumber=$firstPage;$pageNumber<=$lastPage;$pageNumber++): ?><a href="all_records.php?<?= clean(http_build_query($queryValues+['page'=>$pageNumber])) ?>" class="<?= $pageNumber===$page?'current':'' ?>"><?= $pageNumber ?></a><?php endfor; ?>
  <?php if($lastPage<$tp): ?><?php if($lastPage<$tp-1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="all_records.php?<?= clean(http_build_query($queryValues+['page'=>$tp])) ?>"><?= $tp ?></a><?php endif; ?>
  <?php if($page<$tp): ?><a href="all_records.php?<?= clean(http_build_query($queryValues+['page'=>$page+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
</nav><?php endif; ?>
</div>
<?php require_once 'includes/layout_bot.php'; ?>

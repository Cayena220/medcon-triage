<?php
require_once 'includes/config.php';
requireReportsAccess();
$title='Referral Records';
$month=is_string($_GET['month']??null)?$_GET['month']:'';
if($month!==''&&!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month))$month='';
$page=max(1,(int)($_GET['page']??1));
$db=db();
ensureTriageReferralSchema($db);
$range=$month?"WHERE r.referred_at>=? AND r.referred_at<DATE_ADD(?,INTERVAL 1 MONTH)":"";
$dates=$month?[$month.'-01',$month.'-01']:[];
$total=(int)$db->execute_query("SELECT COUNT(*) FROM triage_referrals r $range",$dates)->fetch_row()[0];
$pages=max(1,(int)ceil($total/25));
$page=min($page,$pages);
$offset=($page-1)*25;
$rows=$db->execute_query("SELECT r.*,p.first_name,p.last_name,actor.full_name AS referred_by_name,target.full_name AS assigned_doctor
    FROM triage_referrals r JOIN triage_records t ON t.id=r.triage_id JOIN patients p ON p.id=t.patient_id
    LEFT JOIN users actor ON actor.id=r.referred_by LEFT JOIN users target ON target.id=r.to_doctor_id
    $range ORDER BY r.referred_at DESC,r.id DESC LIMIT 25 OFFSET $offset",$dates)->fetch_all(MYSQLI_ASSOC);
require 'includes/layout_top.php';
?>
<header class="topbar"><div class="tb-l"><h2>Referral Records</h2></div><div class="tb-r"><?= number_format($total) ?> referrals</div></header>
<main class="body"><section class="card">
  <div class="cb"><form class="audit-filters" method="get"><label>Month <input type="month" name="month" value="<?= clean($month) ?>"></label>
    <button class="btn b-blue">Filter</button><a class="btn b-ghost" href="referral_records.php">All months</a></form></div>
  <div class="table-scroll table-scroll-wide"><table class="tbl">
    <thead><tr><th>Date</th><th>Patient</th><th>From</th><th>To</th><th>Referred by</th><th>Assigned Doctor</th><th>Reason</th></tr></thead>
    <tbody><?php foreach($rows as $row): ?>
    <tr><td><?= clean(formatTriageRecordDateTime($row['referred_at'])) ?></td>
      <td><a href="view_record.php?id=<?= (int)$row['triage_id'] ?>"><?= clean(formatPatientName($row['last_name'].', '.$row['first_name'])) ?></a></td>
      <td><?= clean(hospitalDepartmentName($row['from_department'])) ?></td><td><?= clean(hospitalDepartmentName($row['to_department'])) ?></td>
      <td><?= clean($row['referred_by_name']??'—') ?></td><td><?= clean($row['assigned_doctor']??'Department queue') ?></td><td><?= clean($row['reason']) ?></td></tr>
    <?php endforeach; ?>
    <?php if(!$rows): ?><tr><td colspan="7">No referral records match.</td></tr><?php endif; ?></tbody>
  </table></div>
</section>
<?php if($pages>1): ?><nav class="audit-pagination" aria-label="Referral pages">
  <?php if($page>1): ?><a href="?<?= clean(http_build_query(['month'=>$month,'page'=>$page-1])) ?>">Previous</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?></span>
  <?php if($page<$pages): ?><a href="?<?= clean(http_build_query(['month'=>$month,'page'=>$page+1])) ?>">Next</a><?php endif; ?>
</nav><?php endif; ?>
</main>
<?php require 'includes/layout_bot.php'; ?>

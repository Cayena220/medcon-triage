<?php
require_once 'includes/config.php';
requireSuperAdmin();
$title='Operations Dashboard';
$date=$_GET['day']??date('Y-m-d');
if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!dobOk($date))$date=date('Y-m-d');
$ticket=is_string($_GET['ticket']??null)?strtoupper(trim($_GET['ticket'])):'';
$queueClass='';
$queueNumber=0;
if(preg_match('/^([UN])-?(\d{1,8})$/D',$ticket,$parts)){
    $queueClass=$parts[1];
    $queueNumber=(int)$parts[2];
}elseif(preg_match('/^\d{1,8}$/D',$ticket)){
    $queueNumber=(int)$ticket;
}
$db=db();
$counts=$db->execute_query("SELECT queue_class,COUNT(*) AS total FROM queue WHERE queue_day=? GROUP BY queue_class",[$date])->fetch_all(MYSQLI_ASSOC);
$tickets=$db->execute_query("SELECT queue_day,queue_number,queue_class,status,added_at,called_at
    FROM queue WHERE queue_day=? AND (?=0 OR queue_number=?) AND (?='' OR queue_class=?)
    ORDER BY queue_class,queue_number",[$date,$queueNumber,$queueNumber,$queueClass,$queueClass])->fetch_all(MYSQLI_ASSOC);
require 'includes/layout_top.php';
?>
<header class="topbar"><div class="tb-l"><h2>Operations Dashboard</h2></div><div class="tb-r"><a class="btn b-ghost" href="audit_log.php">Audit Log</a></div></header>
<main class="body">
  <section class="card">
    <div class="ch"><h3>Queue ticket history</h3></div>
    <div class="cb">
      <form method="get" class="audit-filters">
        <label>Date <input type="date" name="day" value="<?= clean($date) ?>" required></label>
        <label>Ticket <input type="search" name="ticket" value="<?= clean($ticket) ?>" placeholder="U-001 or N-001" pattern="[UuNn]?-?[0-9]{1,8}"></label>
        <button class="btn b-blue">Find tickets</button>
      </form>
      <p class="analytics-caption">Tickets restart daily in each queue. Use the date with the ticket number to trace a visit.</p>
    </div>
    <div class="table-scroll"><table class="tbl">
      <thead><tr><th>Ticket</th><th>Status</th><th>Issued</th><th>Last called</th></tr></thead>
      <tbody>
      <?php foreach($tickets as $row): ?>
      <tr><td><?= clean(queueCode($row['queue_class'],$row['queue_number'])) ?></td><td><?= clean($row['status']) ?></td>
      <td><?= clean(formatTriageRecordDateTime($row['added_at'])) ?></td><td><?= $row['called_at']?clean(formatTriageRecordDateTime($row['called_at'])):'—' ?></td></tr>
      <?php endforeach; ?>
      <?php if(!$tickets): ?><tr><td colspan="4">No tickets match.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
  <section class="card"><div class="ch"><h3>Tickets issued on <?= clean($date) ?></h3></div>
    <div class="cb"><?php foreach($counts as $count): ?><p><?= $count['queue_class']==='U'?'Urgent':'Non-urgent' ?> · <?= number_format((int)$count['total']) ?></p><?php endforeach; ?>
    <?php if(!$counts): ?><p>No tickets issued on this date.</p><?php endif; ?></div>
  </section>
</main>
<?php require 'includes/layout_bot.php'; ?>

<?php
require_once 'includes/config.php';
requireNurseStationView();
if(isNurse()){
    header('Location: triage.php',true,303);
    exit;
}
$title = 'Patient Information';
$db = db();
$total = queryCount($db, "SELECT COUNT(*) c FROM triage_records");
$emergency = queryCount($db, "SELECT COUNT(*) c FROM triage_records WHERE ai_class='EMERGENCY'");
$opd = max(0, $total - $emergency);

require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <h2>Patient Information</h2>
  </div>
</div>
<div class="body">
  <div class="mets">
    <div class="met">
      <div class="mn"><?= $total ?></div>
      <div class="ml">Total</div>
    </div>
    <div class="met hl-r">
      <div class="mn"><?= $emergency ?></div>
      <div class="ml">Emergency</div>
    </div>
    <div class="met hl-g">
      <div class="mn"><?= $opd ?></div>
      <div class="ml">Non-Emergency</div>
    </div>
  </div>
  <div style="display:grid;grid-template-columns:repeat(<?= isNurse()?2:1 ?>,minmax(0,1fr));gap:10px">
    <?php if(isNurse()): ?><a href="triage.php" class="btn b-green" style="min-height:54px;justify-content:center">New Patient Triage</a><?php endif; ?>
    <a href="patient_log.php" class="btn b-ghost" style="min-height:54px;justify-content:center">Patient Log</a>
  </div>
</div>
<?php require_once 'includes/layout_bot.php'; ?>

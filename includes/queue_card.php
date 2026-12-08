<?php
// $row must be in scope — contains merged queue + triage + patient data
$cls  = $row['ai_class'];
$mt   = $row['mews_total'];
$age  = calculatePatientAge($row['date_of_birth']??null);
$qst  = $row['status']; // Waiting or Called
$pclass = $cls==='EMERGENCY' ? 'emergency' : ($cls==='URGENT' ? 'urgent' : 'non-urgent');
if ($qst === 'Called') $pclass = 'in-progress';
$risks = json_decode($row['ai_risk_signals']??'[]', true) ?: [];
?>
<div class="q-card <?= $pclass ?>">
  <div class="q-num"><?= clean(queueCode($row['queue_class']??null,$row['queue_number']??null,$row['dss_category']??$row['ai_class']??null)) ?></div>
  <div class="q-info">
    <div class="q-name"><?= clean(formatPatientName($row['last_name'].', '.$row['first_name'])) ?>
      <span style="font-size:12px;font-weight:400;color:var(--t2);margin-left:6px"><?= $age===null?'—':$age.'y' ?> / <?= $row['sex'] ?></span>
      <?php if ($qst==='Called'): ?>
      <span class="pill pc" style="margin-left:6px">Called</span>
      <?php endif; ?>
    </div>
    <div class="q-meta">
      <span style="margin-right:10px"><?= clean(mb_substr($row['primary_complaint']??'',0,30)) ?></span>
      <span style="margin-right:10px">BP <?= $row['bp_systolic'] ?>/<?= $row['bp_diastolic'] ?> &nbsp; HR <?= $row['heart_rate'] ?> &nbsp; Temp <?= $row['temperature'] ?>°C &nbsp; SpO2 <?= $row['spo2'] ?>%</span>
    </div>
    <div class="q-meta" style="margin-top:3px">
      <?php if(!empty($row['dss_category'])): ?><span style="margin-right:10px"><?= clean(triageCategoryLabel($row['dss_category'])) ?></span><?php endif; ?>
      <span style="margin-right:10px">Queue status <strong><?= clean($cls) ?></strong></span>
      <span style="margin-right:10px">MEWS <strong style="color:var(--t1)"><?= $mt ?></strong></span>
      <?php if ($risks): ?>
      <span style="color:var(--red2);font-size:11px"><?= clean($risks[0]??'') ?></span>
      <?php endif; ?>
      <span style="color:var(--t3);font-size:11px;margin-left:8px">Triaged <?= date('H:i',strtotime($row['created_at'])) ?></span>
    </div>
  </div>
  <div class="q-actions">
    <?php if ($qst === 'Waiting'): ?>
    <span class="pill pn">Waiting to be called</span>
    <?php elseif (in_array($qst,['Called','In Consultation','In Progress'],true)): ?>
    <a href="consult.php?id=<?= $row['id'] ?>" class="btn b-blue"><?= $qst==='Called'?'Start Consultation':'Continue' ?></a>
    <?php endif; ?>
    <a href="view_record.php?id=<?= $row['id'] ?>" class="btn b-ghost" target="_blank">Details</a>
  </div>
</div>

<?php
require_once 'includes/config.php';
requireReportsAccess();
$title = 'Analytics / Reports';
$db = db();
require_once 'includes/admin_analytics_data.php';
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l"><h2>Analytics / Reports</h2></div>
  <div class="tb-r">
    <a href="api/export_analytics.php?<?= clean(http_build_query(['year'=>$reportYear,'start_date'=>$startInput,'end_date'=>$endInput])) ?>" class="btn b-blue">Full CSV Report</a>
  </div>
</div>
<div class="body analytics-report-area">
  <div class="analytics-controls">
    <h3>Patient and triage statistics</h3>
    <form method="GET" class="audit-filters" id="report-filter-form">
      <label for="report-year">Report year</label>
      <select id="report-year" name="year">
        <?php for($yearOption=$currentYear;$yearOption>=max(2000,$currentYear-10);$yearOption--): ?>
        <option value="<?= $yearOption ?>" <?= $reportYear===$yearOption?'selected':'' ?>><?= $yearOption ?></option>
        <?php endfor; ?>
      </select>
      <label for="report-start-date">From</label><input id="report-start-date" type="date" name="start_date" value="<?= clean($startInput) ?>">
      <label for="report-end-date">To</label><input id="report-end-date" type="date" name="end_date" value="<?= clean($endInput) ?>">
      <button type="submit" class="btn b-blue">Apply</button>
    </form>
  </div>
  <div class="analytics-summary">
    <div class="analytics-summary-card"><span>Triaged · <?= clean($reportRangeLabel) ?></span><strong><?= number_format($selectedPeriodTotal) ?></strong></div>
    <div class="analytics-summary-card"><span>Highest-volume department</span><strong><?= clean($busiestDepartment) ?><?= $busiestDepartmentCount?' · '.number_format($busiestDepartmentCount):'' ?></strong></div>
    <div class="analytics-summary-card"><span>Busiest arrival hour</span><strong><?= $peakHourIndex === false ? '—' : clean($hourLabels[$peakHourIndex]) ?></strong></div>
  </div>
  <div class="analytics-grid">
    <section class="card">
      <div class="ch"><h3>Monthly Triage Volume</h3></div>
      <div class="cb">
        <div class="analytics-chart-scroll">
          <?= renderAnalyticsLineChart($dateLabels, $dailyCounts, 'Monthly triage volume for '.$reportRangeLabel, '#3b82f6', true) ?>
        </div>
      </div>
    </section>
    <section class="card">
      <div class="ch"><h3>Classification Distribution</h3></div>
      <div class="cb classification-chart">
        <?= renderClassificationPie($classificationCounts) ?>
        <div>
          <ul class="analytics-legend">
            <?php foreach ($classificationCounts as $label => $total):
                $color = ['Emergency'=>'#dc2626','Urgent'=>'#f97316','Non-Urgent'=>'#22c55e'][$label];
            ?>
              <li><span class="legend-dot" style="background:<?= $color ?>"></span><span><?= clean($label) ?></span><strong><?= number_format($total) ?></strong></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    </section>
    <section class="card analytics-wide">
      <div class="ch"><h3>Patient Volume by Department</h3></div>
      <div class="cb">
        <?php if($departmentCounts): ?>
        <div class="table-scroll"><table class="tbl"><thead><tr><th>Department</th><th>Patients</th></tr></thead><tbody>
          <?php foreach($departmentCounts as $departmentName=>$departmentTotal): ?>
          <tr><td><?= clean($departmentName) ?></td><td><strong><?= number_format($departmentTotal) ?></strong></td></tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <?php else: ?><p class="analytics-caption">No non-draft triage records in this range.</p><?php endif; ?>
      </div>
    </section>
    <section class="card analytics-wide">
      <div class="ch"><h3>Peak Arrival Hours</h3></div>
      <div class="cb">
        <p class="analytics-caption">Number of patients arriving during each hour</p>
        <div class="analytics-chart-scroll analytics-hour-scroll">
          <?= renderAnalyticsLineChart($hourLabels, $hourlyCounts, 'Patient arrivals by hour of day', '#3b82f6', true) ?>
        </div>
      </div>
    </section>
  </div>
</div>
<script>
document.getElementById('report-year').addEventListener('change',function(){
  document.getElementById('report-start-date').value=this.value+'-01-01';
  document.getElementById('report-end-date').value=this.value+'-12-31';
});
</script>
<?php require_once 'includes/layout_bot.php'; ?>

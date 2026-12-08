<?php
require_once 'includes/config.php';
requireReportsAccess();
$title = 'Dashboard';
$db = db();

require_once 'includes/admin_analytics_data.php';

$today = date('Y-m-d');
$dailyDate = $_GET['daily_date'] ?? $today;
$invalidDailyDate = !$validReportDate($dailyDate) || $dailyDate > $today;
if ($invalidDailyDate) $dailyDate = $today;
$dailyLabel = date('M j, Y', strtotime($dailyDate));
$dailyEnd = (new DateTimeImmutable($dailyDate))->modify('+1 day')->format('Y-m-d');

$dailySummary = $db->prepare("SELECT COUNT(*) AS triaged,
    COALESCE(SUM((dss_category BETWEEN 1 AND 2 OR UPPER(ai_class)='EMERGENCY')
        AND status IN ('Referred','Waiting','Called','In Progress','In Consultation')),0) AS active_emergencies,
    (SELECT COUNT(*) FROM triage_records
        WHERE status IN ('Done','Completed') AND done_at >= ? AND done_at < ?) AS completed
    FROM triage_records WHERE status <> 'Draft' AND created_at >= ? AND created_at < ?");
$dailySummary->bind_param('ssss', $dailyDate, $dailyEnd, $dailyDate, $dailyEnd);
$dailySummary->execute();
$dailyMetrics = $dailySummary->get_result()->fetch_assoc();
$dailySummary->close();

$dailyDepartments = $db->prepare("SELECT COALESCE(NULLIF(TRIM(department),''),'OPD') AS department_name,
    SUM(created_at >= ? AND created_at < ?) AS triaged,
    SUM(IF(status IN ('Done','Completed') AND done_at >= ? AND done_at < ?,1,0)) AS completed
    FROM triage_records WHERE status <> 'Draft' AND (
        (created_at >= ? AND created_at < ?) OR
        (status IN ('Done','Completed') AND done_at >= ? AND done_at < ?))
    GROUP BY department_name ORDER BY triaged DESC, completed DESC, department_name");
$dailyDepartments->bind_param('ssssssss', $dailyDate, $dailyEnd, $dailyDate, $dailyEnd,
    $dailyDate, $dailyEnd, $dailyDate, $dailyEnd);
$dailyDepartments->execute();
$dailyDepartmentRows = $dailyDepartments->get_result()->fetch_all(MYSQLI_ASSOC);
$dailyDepartments->close();

$dailyComplaints = $db->prepare("SELECT TRIM(primary_complaint) AS complaint, COUNT(*) AS total
    FROM triage_records WHERE status <> 'Draft' AND created_at >= ? AND created_at < ?
        AND NULLIF(TRIM(primary_complaint),'') IS NOT NULL
    GROUP BY complaint ORDER BY total DESC, complaint LIMIT 8");
$dailyComplaints->bind_param('ss', $dailyDate, $dailyEnd);
$dailyComplaints->execute();
$dailyComplaintRows = $dailyComplaints->get_result()->fetch_all(MYSQLI_ASSOC);
$dailyComplaints->close();

$departmentChoices=array_values(array_unique(array_merge(hospitalDepartments($db,true),array_keys($departmentCounts))));
$volumeDepartment=is_string($_GET['department']??null)&&in_array($_GET['department'],$departmentChoices,true)?$_GET['department']:'';
$intervals=['hour'=>'Hour of day','day'=>'Day','week'=>'Week','month'=>'Month','year'=>'Year'];
$interval=is_string($_GET['interval']??null)&&isset($intervals[$_GET['interval']])?$_GET['interval']:'month';
$periodSql=match($interval){
    'hour'=>"CONCAT(LPAD(HOUR(created_at),2,'0'),':00')",
    'day'=>'DATE(created_at)',
    'week'=>'DATE(DATE_SUB(created_at,INTERVAL WEEKDAY(created_at) DAY))',
    'year'=>'YEAR(created_at)',
    default=>"DATE_FORMAT(created_at,'%Y-%m')"
};
$departmentSql="COALESCE(NULLIF(TRIM(department),''),'Unassigned')";
$periodVolumes=$db->execute_query("SELECT $periodSql AS bucket,COUNT(*) AS total
    FROM triage_records WHERE status<>'Draft' AND created_at>=? AND created_at<DATE_ADD(?,INTERVAL 1 DAY)
        AND (?='' OR $departmentSql=?) GROUP BY bucket ORDER BY bucket",[$start,$end,$volumeDepartment,$volumeDepartment])->fetch_all(MYSQLI_ASSOC);
$volumeByBucket=array_column($periodVolumes,'total','bucket');
$volumeLabels=[];
if($interval==='hour'){
    $volumeLabels=$hourLabels;
}else{
    $cursor=match($interval){
        'week'=>$startDate->modify('monday this week'),
        'month'=>$startDate->modify('first day of this month'),
        'year'=>$startDate->setDate((int)$startDate->format('Y'),1,1),
        default=>$startDate,
    };
    $format=match($interval){'month'=>'Y-m','year'=>'Y',default=>'Y-m-d'};
    while($cursor<=$endDate&&count($volumeLabels)<=400){
        $volumeLabels[]=$cursor->format($format);
        $cursor=$cursor->modify('+1 '.$interval);
    }
}
$volumeTooLong=count($volumeLabels)>400;
$volumeCounts=array_map(static fn($label)=>(int)($volumeByBucket[$label]??0),$volumeLabels);
$periodLength=(int)$startDate->diff($endDate)->days+1;
$previousStart=$startDate->modify('-'.$periodLength.' days')->format('Y-m-d');
$previousEnd=$startDate->modify('-1 day')->format('Y-m-d');
$previousRows=$db->execute_query("SELECT $departmentSql AS dept,COUNT(*) AS total FROM triage_records
    WHERE status<>'Draft' AND created_at>=? AND created_at<DATE_ADD(?,INTERVAL 1 DAY) GROUP BY dept",[$previousStart,$previousEnd])->fetch_all(MYSQLI_ASSOC);
$previousDepartments=array_column($previousRows,'total','dept');
$comparisonDepartments=array_unique(array_merge(array_keys($departmentCounts),array_keys($previousDepartments)));

$dailyRecordsUrl = 'all_records.php?'.http_build_query(['from'=>$dailyDate,'to'=>$dailyDate]);

require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <h2>Admin Dashboard</h2>
  </div>
  <div class="tb-r">
    <a href="<?= clean($dailyRecordsUrl) ?>" class="btn b-ghost">View Daily Records</a>
    <a href="api/export_analytics.php?<?= clean(http_build_query(['year'=>$reportYear,'start_date'=>$startInput,'end_date'=>$endInput])) ?>" class="btn b-blue">Operations CSV</a>
  </div>
</div>
<div class="body admin-dashboard-body">
  <style>
    .admin-dashboard-body .mets{gap:12px;margin-bottom:12px}
    .admin-dashboard-body .met{height:auto;min-height:82px;padding:11px 16px;border-radius:11px}
    .admin-dashboard-body .met .mn{font-size:30px;line-height:1}
    .admin-dashboard-body .met .ml{margin-top:5px;font-size:12px;line-height:1.25}
    .admin-dashboard-body .admin-section-heading{margin-bottom:7px}
    .admin-dashboard-body .analytics-controls{min-height:0;margin-bottom:10px;gap:12px}
    .admin-dashboard-body .analytics-summary{gap:10px;margin-bottom:10px}
    .admin-dashboard-body .analytics-summary-card{min-height:76px;padding:10px 14px}
    .admin-dashboard-body .analytics-summary-card strong{font-size:22px}
    .admin-dashboard-body .analytics-grid{gap:10px}
    .admin-dashboard-body .analytics-grid .card .ch{padding:12px 16px}
    .admin-dashboard-body .analytics-grid .card .cb{padding:14px 16px}
    .admin-dashboard-body .analytics-caption{margin-top:2px}
    .admin-dashboard-body .analytics-line-chart{margin-top:7px}
    .admin-dashboard-body .classification-chart{min-height:180px;gap:14px}
    .admin-dashboard-body .analytics-pie-chart{width:min(160px,42%)}
    .admin-dashboard-body .analytics-legend{gap:7px;margin-top:8px}
    .admin-dashboard-body .daily-breakdown{margin-bottom:20px}
    .admin-dashboard-body .daily-breakdown th:last-child,.admin-dashboard-body .daily-breakdown td:last-child{text-align:right}
    @media(max-width:768px){
      .admin-dashboard-body .met{min-height:74px;padding:10px 12px}
      .admin-dashboard-body .met .mn{font-size:27px}
    }
  </style>
  <section class="card"><div class="cb analytics-controls">
    <h3>Monthly operations workbook</h3>
    <form method="GET" action="api/export_analytics.php">
      <input type="hidden" name="format" value="xlsx">
      <label for="workbook-month">Month</label><input type="month" id="workbook-month" name="month" value="<?= clean(substr($dailyDate,0,7)) ?>" required>
      <button class="btn b-ghost">Download Excel workbook</button>
    </form>
  </div></section>
  <section aria-labelledby="daily-report-heading">
    <div class="analytics-controls">
      <h3 id="daily-report-heading">Daily report · <?= clean($dailyLabel) ?></h3>
      <form method="GET" action="admin_dashboard.php">
        <input type="hidden" name="year" value="<?= $reportYear ?>">
        <input type="hidden" name="start_date" value="<?= clean($startInput) ?>">
        <input type="hidden" name="end_date" value="<?= clean($endInput) ?>">
        <label for="daily-report-date">Report date</label>
        <input type="date" id="daily-report-date" name="daily_date" value="<?= clean($dailyDate) ?>" max="<?= clean($today) ?>" required>
        <button type="submit" class="btn b-blue">Show Day</button>
      </form>
    </div>
    <?php if ($invalidDailyDate): ?>
      <div class="alert warn" role="status">Choose a valid report date on or before today.</div>
    <?php endif; ?>
    <div class="mets">
      <div class="met hl-b"><div class="mn"><?= (int)$dailyMetrics['triaged'] ?></div><div class="ml">Triaged</div></div>
      <div class="met hl-r"><div class="mn"><?= (int)$dailyMetrics['active_emergencies'] ?></div><div class="ml">Open Emergency Cases</div></div>
      <div class="met hl-g"><div class="mn"><?= (int)$dailyMetrics['completed'] ?></div><div class="ml">Completed</div></div>
    </div>
    <div class="analytics-grid daily-breakdown">
      <section class="card">
        <div class="ch"><h3>Department Activity</h3></div>
        <div class="cb">
          <?php if ($dailyDepartmentRows): ?>
          <div class="table-scroll"><table class="tbl">
            <thead><tr><th>Department</th><th>Triaged</th><th>Completed</th></tr></thead>
            <tbody>
              <?php foreach ($dailyDepartmentRows as $department): ?>
              <tr><td><?= clean(hospitalDepartmentName($department['department_name'])) ?></td>
                <td><?= number_format((int)$department['triaged']) ?></td>
                <td><?= number_format((int)$department['completed']) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php else: ?><p class="analytics-caption">No department activity on this date.</p><?php endif; ?>
        </div>
      </section>
      <section class="card">
        <div class="ch"><h3>Most Common Presenting Complaints</h3></div>
        <div class="cb">
          <?php if ($dailyComplaintRows): ?>
          <div class="table-scroll"><table class="tbl">
            <thead><tr><th>Complaint</th><th>Cases</th></tr></thead>
            <tbody>
              <?php foreach ($dailyComplaintRows as $complaint): ?>
              <tr><td><?= clean($complaint['complaint']) ?></td><td><?= number_format((int)$complaint['total']) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php else: ?><p class="analytics-caption">No presenting complaints recorded on this date.</p><?php endif; ?>
        </div>
      </section>
    </div>
  </section>

  <div class="analytics-controls">
    <h3>Patient and triage analytics</h3>
    <form method="GET" action="admin_dashboard.php">
      <input type="hidden" name="daily_date" value="<?= clean($dailyDate) ?>">
      <label for="dashboard-report-year">Report year</label>
      <select id="dashboard-report-year" name="year">
        <?php for($yearOption=$currentYear;$yearOption>=max(2000,$currentYear-10);$yearOption--): ?>
        <option value="<?= $yearOption ?>" <?= $reportYear===$yearOption?'selected':'' ?>><?= $yearOption ?></option>
        <?php endfor; ?>
      </select>
      <label for="dashboard-report-start-date">From</label><input id="dashboard-report-start-date" type="date" name="start_date" value="<?= clean($startInput) ?>">
      <label for="dashboard-report-end-date">To</label><input id="dashboard-report-end-date" type="date" name="end_date" value="<?= clean($endInput) ?>">
      <input type="hidden" name="department" value="<?= clean($volumeDepartment) ?>">
      <input type="hidden" name="interval" value="<?= clean($interval) ?>">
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
          <?= renderAnalyticsLineChart($dateLabels, $dailyCounts, 'Monthly triage volume for '.$reportRangeLabel, '#3b82f6', true, 230) ?>
        </div>
      </div>
    </section>
    <section class="card">
      <div class="ch"><h3>Peak Arrival Hours</h3></div>
      <div class="cb">
        <p class="analytics-caption">Number of patients arriving during each hour</p>
        <div class="analytics-chart-scroll analytics-hour-scroll">
          <?= renderAnalyticsLineChart($hourLabels, $hourlyCounts, 'Patient arrivals by hour of day', '#3b82f6', true, 230) ?>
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
              <li><span class="legend-dot" style="background:<?= $color ?>"></span><span><?= clean($label) ?></span><a href="all_records.php?<?= clean(http_build_query(['class'=>['Emergency'=>'EMERGENCY','Urgent'=>'URGENT','Non-Urgent'=>'OPD'][$label],'from'=>$start,'to'=>$end])) ?>"><?= number_format($total) ?> records</a></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    </section>
    <section class="card analytics-wide">
      <div class="ch"><h3>Patient Volume by Department</h3></div>
      <div class="cb">
        <form class="audit-filters" method="get" action="admin_dashboard.php">
          <input type="hidden" name="daily_date" value="<?= clean($dailyDate) ?>">
          <input type="hidden" name="year" value="<?= $reportYear ?>">
          <input type="hidden" name="start_date" value="<?= clean($start) ?>">
          <input type="hidden" name="end_date" value="<?= clean($end) ?>">
          <label>Department <select name="department"><option value="">All departments</option>
            <?php foreach($departmentChoices as $option): ?>
            <option value="<?= clean($option) ?>" <?= $option===$volumeDepartment?'selected':'' ?>><?= clean(hospitalDepartmentName($option)) ?></option>
            <?php endforeach; ?>
          </select></label>
          <label>Group by <select name="interval"><?php foreach($intervals as $key=>$label): ?>
            <option value="<?= $key ?>" <?= $key===$interval?'selected':'' ?>><?= $label ?></option>
          <?php endforeach; ?></select></label>
          <button class="btn b-blue">Update chart</button>
        </form>
        <?php if($volumeTooLong): ?>
          <p class="analytics-caption">Choose a shorter date range or group by week, month, or year.</p>
        <?php else: ?>
          <div class="analytics-chart-scroll"><?= renderAnalyticsLineChart($volumeLabels,$volumeCounts,'Patient volume by '.$intervals[$interval],'#3b82f6',false,230) ?></div>
        <?php endif; ?>
        <p class="analytics-caption">Previous comparison period · <?= clean($previousStart) ?> to <?= clean($previousEnd) ?></p>
        <?php if($comparisonDepartments): ?>
        <div class="table-scroll"><table class="tbl"><thead><tr><th>Department</th><th>Selected period</th><th>Previous period</th><th>Change</th></tr></thead><tbody>
          <?php foreach($comparisonDepartments as $name):
            $current=$departmentCounts[$name]??0;
            $previous=$previousDepartments[$name]??0;
          ?>
          <tr><td><?= clean(hospitalDepartmentName($name)) ?></td><td><?= number_format($current) ?></td><td><?= number_format($previous) ?></td>
            <td><?= $current>$previous?'+':'' ?><?= number_format($current-$previous) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <?php else: ?><p class="analytics-caption">No triage records in either period.</p><?php endif; ?>
      </div>
    </section>

  </div>
</div>
<script>
document.getElementById('dashboard-report-year').addEventListener('change',function(){
  document.getElementById('dashboard-report-start-date').value=this.value+'-01-01';
  document.getElementById('dashboard-report-end-date').value=this.value+'-12-31';
});
</script>
<?php require_once 'includes/layout_bot.php'; ?>

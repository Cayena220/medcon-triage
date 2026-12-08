<?php
$currentYear=(int)date('Y');
$yearValue=filter_var($_GET['year']??$currentYear,FILTER_VALIDATE_INT);
$reportYear=is_int($yearValue)&&$yearValue>=2000&&$yearValue<=$currentYear?$yearValue:$currentYear;
$startInput=is_string($_GET['start_date']??null)?trim($_GET['start_date']):'';
$endInput=is_string($_GET['end_date']??null)?trim($_GET['end_date']):'';
$validReportDate=static function($value){
    if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value))return false;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    $errors=DateTimeImmutable::getLastErrors();
    return $date!==false&&($errors===false||($errors['warning_count']===0&&$errors['error_count']===0))&&$date->format('Y-m-d')===$value;
};
if($validReportDate($startInput)&&$validReportDate($endInput)&&$startInput<=$endInput){
    $startDate=DateTimeImmutable::createFromFormat('!Y-m-d',$startInput);
    $endDate=DateTimeImmutable::createFromFormat('!Y-m-d',$endInput);
    $reportRangeLabel=$startDate->format('M j, Y').' – '.$endDate->format('M j, Y');
}else{
    $reportYear=$validReportDate($startInput)?(int)substr($startInput,0,4):$reportYear;
    if($reportYear>$currentYear||$reportYear<2000)$reportYear=$currentYear;
    $startDate=new DateTimeImmutable($reportYear.'-01-01');
    $endDate=new DateTimeImmutable($reportYear.'-12-31');
    $startInput=$startDate->format('Y-m-d');
    $endInput=$endDate->format('Y-m-d');
    $reportRangeLabel=(string)$reportYear;
}
$start=$startDate->format('Y-m-d');
$end=$endDate->format('Y-m-d');
$monthCursor=$startDate->modify('first day of this month');
$lastMonth=$endDate->modify('first day of this month');
$dateKeys=[];
$dateLabels=[];
while($monthCursor<=$lastMonth){
    $dateKeys[]=$monthCursor->format('Y-m');
    $dateLabels[]=$monthCursor->format('M Y');
    $monthCursor=$monthCursor->modify('+1 month');
}
$dailyCounts=array_fill(0,count($dateKeys),0);

$dailyStmt = $db->prepare("SELECT DATE_FORMAT(created_at,'%Y-%m') AS triage_month, COUNT(*) AS total
    FROM triage_records
    WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY) AND status <> 'Draft'
    GROUP BY triage_month ORDER BY triage_month");
if (!$dailyStmt) die('Unable to prepare monthly triage report: '.clean($db->error));
$dailyStmt->bind_param('ss', $start, $end);
if (!$dailyStmt->execute()) die('Unable to load monthly triage report: '.clean($dailyStmt->error));
$dailyResult = $dailyStmt->get_result();
$dailyMap = [];
while ($row = $dailyResult->fetch_assoc()) $dailyMap[$row['triage_month']] = (int)$row['total'];
$dailyStmt->close();
foreach ($dateKeys as $index => $dateKey) $dailyCounts[$index] = $dailyMap[$dateKey] ?? 0;

$classificationCounts = [
    'Emergency'=>0,
    'Urgent'=>0,
    'Non-Urgent'=>0
];
$classificationStmt = $db->prepare("SELECT CASE
        WHEN tr.dss_category BETWEEN 1 AND 2 THEN 'Emergency'
        WHEN tr.dss_category BETWEEN 3 AND 4 THEN 'Urgent'
        WHEN tr.dss_category = 5 THEN 'Non-Urgent'
        WHEN q.priority >= 4 THEN 'Emergency'
        WHEN q.priority BETWEEN 2 AND 3 THEN 'Urgent'
        WHEN UPPER(tr.ai_class)='EMERGENCY' THEN 'Emergency'
        WHEN UPPER(tr.ai_class)='URGENT' THEN 'Urgent'
        ELSE 'Non-Urgent'
    END AS classification_label, COUNT(DISTINCT tr.id) AS total
    FROM triage_records tr
    LEFT JOIN queue q ON q.triage_id=tr.id
    WHERE tr.status <> 'Draft' AND tr.created_at>=? AND tr.created_at<DATE_ADD(?,INTERVAL 1 DAY)
    GROUP BY classification_label");
if (!$classificationStmt) die('Unable to prepare classification report: '.clean($db->error));
$classificationStmt->bind_param('ss',$start,$end);
if(!$classificationStmt->execute())die('Unable to load classification report: '.clean($classificationStmt->error));
$classificationResult=$classificationStmt->get_result();
while ($row = $classificationResult->fetch_assoc()) {
    $label=$row['classification_label'];
    $classificationCounts[$label]+=(int)$row['total'];
}
$classificationStmt->close();

$hourlyCounts = array_fill(0, 24, 0);
$hourStmt = $db->prepare("SELECT HOUR(created_at) AS arrival_hour, COUNT(*) AS total
    FROM triage_records WHERE status <> 'Draft' AND created_at>=? AND created_at<DATE_ADD(?,INTERVAL 1 DAY)
    GROUP BY HOUR(created_at) ORDER BY arrival_hour");
if (!$hourStmt) die('Unable to prepare peak-hours report: '.clean($db->error));
$hourStmt->bind_param('ss',$start,$end);
if(!$hourStmt->execute())die('Unable to load peak-hours report: '.clean($hourStmt->error));
$hourResult=$hourStmt->get_result();
while ($row = $hourResult->fetch_assoc()) $hourlyCounts[(int)$row['arrival_hour']] = (int)$row['total'];
$hourStmt->close();

$departmentCounts=[];
$departmentStmt=$db->prepare("SELECT COALESCE(NULLIF(TRIM(tr.department),''),'Unassigned') AS department_name,COUNT(*) AS total
    FROM triage_records tr
    WHERE tr.status<>'Draft' AND tr.created_at>=? AND tr.created_at<DATE_ADD(?,INTERVAL 1 DAY)
    GROUP BY department_name ORDER BY total DESC,department_name");
if(!$departmentStmt)die('Unable to prepare department report: '.clean($db->error));
$departmentStmt->bind_param('ss',$start,$end);
if(!$departmentStmt->execute())die('Unable to load department report: '.clean($departmentStmt->error));
$departmentResult=$departmentStmt->get_result();
while($row=$departmentResult->fetch_assoc())$departmentCounts[$row['department_name']]=(int)$row['total'];
$departmentStmt->close();
$hourLabels = [];
for ($hour = 0; $hour < 24; $hour++) $hourLabels[] = sprintf('%02d:00', $hour);
$selectedPeriodTotal = array_sum($dailyCounts);
$busiestDepartment='—';
$busiestDepartmentCount=0;
foreach($departmentCounts as $departmentName=>$departmentTotal){
    if($departmentTotal>$busiestDepartmentCount){
        $busiestDepartment=$departmentName;
        $busiestDepartmentCount=$departmentTotal;
    }
}
$peakHourCount = max($hourlyCounts);
$peakHourIndex = $peakHourCount > 0 ? array_search($peakHourCount, $hourlyCounts, true) : false;

function renderAnalyticsLineChart($labels, $values, $description, $stroke, $showAllLabels = false, $height = 280) {
    $width = 760;
    $height = max(160, (int)$height);
    $left = 42;
    $right = 14;
    $top = 18;
    $bottom = 42;
    $plotWidth = $width - $left - $right;
    $plotHeight = $height - $top - $bottom;
    $maxValue = max(1, ...$values);
    $step = max(1, (int)ceil($maxValue / 4));
    $pointCount = count($values);
    $coordinates = [];
    foreach ($values as $index => $value) {
        $x = $left + ($pointCount > 1 ? $index * $plotWidth / ($pointCount - 1) : $plotWidth / 2);
        $y = $top + $plotHeight - ((int)$value / ($step * 4)) * $plotHeight;
        $coordinates[] = [round($x, 2), round($y, 2), (int)$value];
    }
    $points = implode(' ', array_map(static function ($point) { return $point[0].','.$point[1]; }, $coordinates));
    $svg = '<svg class="analytics-line-chart" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="'.clean($description).'">';
    for ($tick = 0; $tick <= 4; $tick++) {
        $y = $top + $plotHeight - $tick * $plotHeight / 4;
        $svg .= '<line x1="'.$left.'" y1="'.$y.'" x2="'.($width - $right).'" y2="'.$y.'" class="chart-grid"/>';
        $svg .= '<text x="'.($left - 9).'" y="'.($y + 4).'" class="chart-tick" text-anchor="end">'.($tick * $step).'</text>';
    }
    if ($pointCount > 0) {
        $svg .= '<polyline points="'.$points.'" fill="none" stroke="'.$stroke.'" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>';
        foreach ($coordinates as $index => $point) {
            $svg .= '<circle cx="'.$point[0].'" cy="'.$point[1].'" r="3.5" fill="'.$stroke.'"><title>'.clean($labels[$index]).': '.$point[2].'</title></circle>';
            if ($showAllLabels || $pointCount <= 10 || $index % 5 === 0 || $index === $pointCount - 1) {
                $svg .= '<text x="'.$point[0].'" y="'.($height - 15).'" class="chart-label" text-anchor="middle">'.clean($labels[$index]).'</text>';
            }
        }
    }
    return $svg.'</svg>';
}

function renderClassificationPie($counts) {
    $colors = ['Emergency'=>'#dc2626','Urgent'=>'#f97316','Non-Urgent'=>'#22c55e'];
    $total = array_sum($counts);
    $cx = 100;
    $cy = 100;
    $radius = 82;
    $svg = '<svg class="analytics-pie-chart" viewBox="0 0 200 200" role="img" aria-label="Patient classifications">';
    if ($total === 0) {
        $svg .= '<circle cx="100" cy="100" r="82" fill="#64748b"/>';
    } else {
        $angle = -M_PI / 2;
        foreach ($counts as $label => $count) {
            if ($count === 0) continue;
            $fraction = $count / $total;
            if ($fraction >= 1) {
                $svg .= '<circle cx="100" cy="100" r="82" fill="'.$colors[$label].'"/>';
                continue;
            }
            $nextAngle = $angle + 2 * M_PI * $fraction;
            $x1 = $cx + $radius * cos($angle);
            $y1 = $cy + $radius * sin($angle);
            $x2 = $cx + $radius * cos($nextAngle);
            $y2 = $cy + $radius * sin($nextAngle);
            $largeArc = ($nextAngle - $angle) > M_PI ? 1 : 0;
            $svg .= '<path d="M '.$cx.' '.$cy.' L '.round($x1, 3).' '.round($y1, 3).' A '.$radius.' '.$radius.' 0 '.$largeArc.' 1 '.round($x2, 3).' '.round($y2, 3).' Z" fill="'.$colors[$label].'"/>';
            $angle = $nextAngle;
        }
    }
    return $svg.'</svg>';
}

$pieTotal = array_sum($classificationCounts);

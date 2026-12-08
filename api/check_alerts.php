<?php
require_once '../includes/config.php';
header('Content-Type: application/json');

requireLogin();
if(!isDoctor()&&!isAdmin()&&!isNurse()){
    http_response_code(403);
    echo json_encode(['error'=>'Unauthorized to receive patient alerts.']);
    exit;
}

$db = db();
$t = date('Y-m-d');
$since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
$sinceTime = date('Y-m-d H:i:s', $since);
$doctorAlertScope=isDoctor()?'AND '.doctorTriageScopeSql((int)$_SESSION['uid']):'';

$alerts = [];

// Check for new emergency patients since last check
$emergQuery = "SELECT tr.id, tr.mews_total, tr.primary_complaint, tr.ai_risk_signals,
               p.last_name, p.first_name, tr.created_at
               FROM triage_records tr
               JOIN patients p ON tr.patient_id = p.id
               WHERE tr.ai_class = 'EMERGENCY'
               AND tr.status IN ('Referred','Waiting','Called','In Progress','In Consultation')
               $doctorAlertScope
               AND tr.created_at > ?
               ORDER BY tr.created_at DESC
               LIMIT 5";

$stmt = $db->prepare($emergQuery);
$stmt->bind_param('s', $sinceTime);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $risks = json_decode($row['ai_risk_signals'] ?? '[]', true) ?: [];
    $reason = $risks[0] ?? 'Emergency classification';
    
    $alerts[] = [
        'type' => 'emergency',
        'patient' => formatPatientName($row['last_name'] . ', ' . $row['first_name']),
        'patient_id' => $row['id'],
        'mews' => $row['mews_total'],
        'reason' => $reason,
        'time' => $row['created_at']
    ];
}

// Check for high MEWS scores (>=7) that are urgent
$highMewsQuery = "SELECT tr.id, tr.mews_total, p.last_name, p.first_name
                  FROM triage_records tr
                  JOIN patients p ON tr.patient_id = p.id
                  JOIN queue q ON q.triage_id = tr.id
                  WHERE tr.mews_total >= 7
                  AND q.status = 'Waiting'
                  $doctorAlertScope
                  AND q.added_at > ?
                  ORDER BY q.added_at DESC
                  LIMIT 3";

$stmt2 = $db->prepare($highMewsQuery);
$stmt2->bind_param('s', $sinceTime);
$stmt2->execute();
$result2 = $stmt2->get_result();

while ($row = $result2->fetch_assoc()) {
    $alerts[] = [
        'type' => 'high_mews',
        'patient' => formatPatientName($row['last_name'] . ', ' . $row['first_name']),
        'patient_id' => $row['id'],
        'mews' => $row['mews_total'],
        'time' => date('Y-m-d H:i:s')
    ];
}

// Check ER capacity
$erCapacity = getERCapacity();
if ($erCapacity['status'] === 'full') {
    $alerts[] = [
        'type' => 'er_full',
        'current' => $erCapacity['current'],
        'max' => $erCapacity['max'],
        'time' => date('Y-m-d H:i:s')
    ];
}

echo json_encode(['alerts' => $alerts, 'timestamp' => time()]);

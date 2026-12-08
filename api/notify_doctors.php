<?php
require_once '../includes/config.php';
header('Content-Type: application/json');

requireLogin();

// Allow all logged-in users to receive notifications (doctor, admin, nurse)
if (!isDoctor() && !isAdmin() && !isNurse()) {
    echo json_encode(['error' => 'Unauthorized - Must be logged in']);
    exit;
}

$db = db();
$alerts = [];

// Create notifications table if it doesn't exist
$db->query("CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(20) NOT NULL DEFAULT 'emergency',
    message TEXT NOT NULL,
    patient_id INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    INDEX idx_created (created_at),
    INDEX idx_unread (is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if (!$db->query("SELECT 1 FROM notifications LIMIT 0")) {
    http_response_code(500);
    echo json_encode(['error'=>'Unable to read notifications: '.$db->error]);
    exit;
}

$hasCursor=isset($_GET['since_id']);
$sinceId=$hasCursor?max(0,(int)$_GET['since_id']):0;
if(!$hasCursor){
    $latest=$db->query("SELECT COALESCE(MAX(id),0) AS latest_id FROM notifications");
    if(!$latest){http_response_code(500);echo json_encode(['error'=>'Unable to initialize notification cursor: '.$db->error]);exit;}
    $sinceId=(int)$latest->fetch_assoc()['latest_id'];
}
$lastId=$sinceId;
$doctorId=(int)($_SESSION['uid']??0);
$doctorNotificationFilter=isDoctor()
    ?"AND EXISTS (SELECT 1 FROM triage_records tr WHERE tr.id=n.patient_id AND ".doctorTriageScopeSql($doctorId).")"
    :'';
$stmt = $db->prepare("SELECT n.id, n.type, n.message, n.patient_id, n.created_at
               FROM notifications n
               WHERE n.id > ? $doctorNotificationFilter
               ORDER BY id ASC
               LIMIT 10");
if(!$stmt){http_response_code(500);echo json_encode(['error'=>'Unable to prepare notification lookup: '.$db->error]);exit;}
$stmt->bind_param('i', $sinceId);
if(!$stmt->execute()){$error=$stmt->error;$stmt->close();http_response_code(500);echo json_encode(['error'=>'Unable to load notifications: '.$error]);exit;}
$result = $stmt->get_result();

if ($result && is_object($result)) {
    while ($row = $result->fetch_assoc()) {
        $lastId=(int)$row['id'];
        $data = json_decode($row['message'], true);
        if ($data) {
            $alerts[] = [
                'type' => $data['type'] ?? 'emergency',
                'patient' => $data['patient'] ?? 'Unknown',
                'patient_id' => $row['patient_id'],
                'mews' => $data['mews'] ?? 0,
                'classification' => $data['classification'] ?? 'EMERGENCY',
                'complaint' => $data['complaint'] ?? '',
                'queue_number' => $data['queue_number'] ?? '',
                'time' => $row['created_at']
            ];
        }
    }
}
$stmt->close();

$erCapacity = isset($_GET['alerts_only']) ? null : getERCapacity();

echo json_encode([
    'success' => true,
    'alerts' => $alerts,
    'er_capacity' => $erCapacity,
    'since_id' => $lastId,
    'timestamp' => time()
]);

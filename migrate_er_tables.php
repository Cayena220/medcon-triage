<?php
// ER Capacity Tables Migration
require_once 'includes/config.php';
if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'], true)){
    http_response_code(404);
    exit;
}
requireSuperAdmin();
http_response_code(403);
exit('Super Admin access is view-only.');
if($_SERVER['REQUEST_METHOD']!=='POST'||!validateCSRFToken($_POST['csrf_token']??'')){
    http_response_code($_SERVER['REQUEST_METHOD']==='POST'?400:200);
    echo '<!doctype html><meta charset="utf-8"><title>Confirm ER migration</title><link rel="stylesheet" href="css/fonts.css"><h1>ER capacity migration</h1><p>This updates ER configuration tables. Continue only during an approved maintenance window.</p><form method="post">'.csrfField().'<button type="submit">Run migration</button></form>';
    exit;
}

echo '<link rel="stylesheet" href="css/fonts.css"><style>body,button,input,select,textarea{font-family:Inter,"Segoe UI",Roboto,Arial,sans-serif}</style><h2>ER Capacity Tables Migration</h2>';

$db = db();

// Create er_config table
$sql1 = "CREATE TABLE IF NOT EXISTS `er_config` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `max_capacity` INT DEFAULT 10,
  `current_count` INT DEFAULT 0,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if ($db->query($sql1)) {
    echo "Table 'er_config' created successfully<br>";
} else {
    echo "Error creating 'er_config': " . $db->error . "<br>";
}

// Create hospital_contacts table
$sql2 = "CREATE TABLE IF NOT EXISTS `hospital_contacts` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `address` TEXT,
  `phone` VARCHAR(50),
  `email` VARCHAR(100),
  `distance_km` DECIMAL(5,1) DEFAULT 0,
  `is_available` TINYINT(1) DEFAULT 1,
  `specialties` TEXT,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if ($db->query($sql2)) {
    echo "Table 'hospital_contacts' created successfully<br>";
} else {
    echo "Error creating 'hospital_contacts': " . $db->error . "<br>";
}

// Insert default ER config
$check = $db->query("SELECT COUNT(*) as c FROM er_config");
if ($check && $check->fetch_assoc()['c'] == 0) {
    $db->query("INSERT INTO er_config (max_capacity, current_count) VALUES (10, 0)");
    echo "Default ER config inserted<br>";
}

// Insert default hospitals — intentionally BLANK (add only Bago City / Negros Occidental referral hospitals manually if needed)
$check2 = $db->query("SELECT COUNT(*) as c FROM hospital_contacts");
if ($check2 && $check2->fetch_assoc()['c'] == 0) {
    echo "hospital_contacts table ready — add referral hospitals manually later if needed.<br>";
}

echo "<br><strong>Migration complete!</strong><br>";
echo "<a href='nurse_dashboard.php' style='color:green'>Go to Nurse Dashboard →</a>";

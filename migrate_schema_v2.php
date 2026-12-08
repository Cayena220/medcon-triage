<?php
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
    echo '<!doctype html><meta charset="utf-8"><title>Confirm schema migration</title><link rel="stylesheet" href="css/fonts.css"><h1>Schema migration</h1><p>This updates the existing database schema. Continue only during an approved maintenance window.</p><form method="post">'.csrfField().'<button type="submit">Run migration</button></form>';
    exit;
}
$db = db();
$db->query("SET FOREIGN_KEY_CHECKS=0");
$msgs = [];

// Ensure login auditing exists on databases created before the transfer package.
$auditSql = "CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT DEFAULT NULL,
  `action` VARCHAR(80) NOT NULL DEFAULT '',
  `table_name` VARCHAR(80) NOT NULL DEFAULT '',
  `record_id` INT DEFAULT 0,
  `details` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_audit_created` (`created_at`),
  INDEX `idx_audit_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if ($db->query($auditSql)) $msgs[] = "audit_log table OK";
else $msgs[] = "audit_log ERROR: ".$db->error;

// 1. New patient_master table for returning patient registry
$sql = "CREATE TABLE IF NOT EXISTS `patient_master` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `last_name` VARCHAR(100) NOT NULL DEFAULT '',
  `first_name` VARCHAR(100) NOT NULL DEFAULT '',
  `middle_name` VARCHAR(100) DEFAULT '',
  `date_of_birth` DATE DEFAULT NULL,
  `age` INT DEFAULT 0,
  `sex` VARCHAR(10) DEFAULT '',
  `address` TEXT DEFAULT NULL,
  `contact_number` VARCHAR(30) DEFAULT '',
  `hospital_mrn` VARCHAR(50) DEFAULT '',
  `medical_history` TEXT DEFAULT NULL,
  `allergies` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if ($db->query($sql)) $msgs[] = "patient_master table OK";
else $msgs[] = "patient_master ERROR: ".$db->error;

// 2. Add new columns to patients table (legacy patient table remains but links to master)
$cols = [
    "ADD COLUMN `patient_master_id` INT DEFAULT NULL AFTER `id`",
    "ADD COLUMN `is_returning` TINYINT(1) DEFAULT 0 AFTER `address`",
    "ADD CONSTRAINT `fk_pt_master` FOREIGN KEY (`patient_master_id`) REFERENCES `patient_master`(`id`) ON DELETE SET NULL"
];
foreach ($cols as $c) {
    // Skip FK if patient_master empty-safe check
    if (strpos($c, 'FOREIGN KEY') !== false) {
        $db->query("ALTER TABLE `patients` DROP FOREIGN KEY IF EXISTS `fk_pt_master`");
    }
    $check = $db->query("ALTER TABLE `patients` $c");
    if ($check) $msgs[] = "patients ADD OK: ".substr($c, 0, 50);
    else $msgs[] = "patients SKIP/ERROR (may already exist): ".$db->error;
}

// 3. Add new columns to triage_records table (returning-patient registry)
$cols2 = [
    "ADD COLUMN `is_returning` TINYINT(1) DEFAULT 0 AFTER `disposition`",
    "ADD COLUMN `patient_master_id` INT DEFAULT NULL AFTER `is_returning`",
    "ADD CONSTRAINT `fk_tr_master` FOREIGN KEY (`patient_master_id`) REFERENCES `patient_master`(`id`) ON DELETE SET NULL"
];
foreach ($cols2 as $c) {
    if (strpos($c, 'FOREIGN KEY') !== false) {
        $db->query("ALTER TABLE `triage_records` DROP FOREIGN KEY IF EXISTS `fk_tr_master`");
    }
    $check = $db->query("ALTER TABLE `triage_records` $c");
    if ($check) $msgs[] = "triage_records ADD OK: ".substr($c, 0, 55);
    else $msgs[] = "triage_records SKIP/ERROR: ".$db->error;
}

// 3b. Department recommendation and nurse confirmation fields
$departmentCols = [
  "ADD COLUMN `department` VARCHAR(80) DEFAULT 'OPD' AFTER `ai_risk_signals`",
  "ADD COLUMN `department_reason` TEXT DEFAULT NULL AFTER `department`",
  "ADD COLUMN `nurse_override_comment` TEXT DEFAULT NULL AFTER `department_reason`",
  "ADD COLUMN `nurse_confirmed` TINYINT(1) DEFAULT 0 AFTER `nurse_override_comment`"
];
foreach ($departmentCols as $c) {
  $check = $db->query("ALTER TABLE `triage_records` $c");
  if ($check) $msgs[] = "triage_records department field added";
  else $msgs[] = "triage_records department field skipped (may already exist)";
}

// 3c. Department and doctor referral history
$referralTable="CREATE TABLE IF NOT EXISTS `triage_referrals` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `triage_id` INT NOT NULL,
  `from_department` VARCHAR(80) NOT NULL,
  `to_department` VARCHAR(80) NOT NULL,
  `from_doctor_id` INT DEFAULT NULL,
  `to_doctor_id` INT DEFAULT NULL,
  `referred_by` INT DEFAULT NULL,
  `reason` TEXT NOT NULL,
  `referred_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_triage_referrals_record` (`triage_id`,`referred_at`),
  CONSTRAINT `fk_triage_referrals_record` FOREIGN KEY (`triage_id`) REFERENCES `triage_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_triage_referrals_from_doctor` FOREIGN KEY (`from_doctor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_triage_referrals_to_doctor` FOREIGN KEY (`to_doctor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_triage_referrals_actor` FOREIGN KEY (`referred_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if ($db->query($referralTable)) $msgs[] = "triage_referrals table ready";
else $msgs[] = "triage_referrals table error: ".$db->error;

// 4. Ensure er_config and hospital_contacts tables exist (from migrate_er_tables.php)
$sql3 = "CREATE TABLE IF NOT EXISTS `er_config` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `max_capacity` INT DEFAULT 10,
  `current_count` INT DEFAULT 0,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
$db->query($sql3);

$sql4 = "CREATE TABLE IF NOT EXISTS `hospital_contacts` (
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
$db->query($sql4);

// Seed default ER config if empty
$chk = $db->query("SELECT COUNT(*) c FROM er_config");
if ($chk && $chk->fetch_assoc()['c'] == 0) {
    $db->query("INSERT INTO er_config (max_capacity, current_count) VALUES (10,0)");
    $msgs[] = "Default ER config inserted";
}
$chk2 = $db->query("SELECT COUNT(*) c FROM hospital_contacts");
if ($chk2 && $chk2->fetch_assoc()['c'] == 0) {
    $msgs[] = "hospital_contacts table ready (no default hospitals — add manually if needed)";
}

$db->query("SET FOREIGN_KEY_CHECKS=1");
?><!DOCTYPE html><html><head><title>Schema Migration v2</title><link rel="stylesheet" href="css/fonts.css">
<style>body{font-family:Inter,"Segoe UI",Roboto,Arial,sans-serif;background:#0f172a;color:#e2e8f0;padding:30px}.box{max-width:720px;margin:0 auto;background:#1e293b;border-radius:10px;padding:24px}h1{font-size:18px;margin-bottom:14px}.ok{color:#4ade80}.err{color:#f87171}.line{font-size:13px;padding:4px 0;border-bottom:1px solid #334155}.go{display:inline-block;margin-top:16px;padding:10px 18px;background:#2563eb;color:#fff;text-decoration:none;border-radius:7px;font-weight:700}.wa{background:rgba(217,119,6,.15);border:1px solid #d97706;color:#fcd34d;padding:10px 12px;border-radius:7px;font-size:13px;margin-bottom:14px}</style>
</head><body><div class="box">
<h1>Schema Migration v2 — Department Recommendation</h1>
<div class="wa">This upgrades your existing database. Run ONCE then delete this file.</div>
<?php foreach ($msgs as $m): ?>
  <div class="line <?= strpos($m,'ERROR')!==false || strpos($m,'SKIP')!==false ? 'err' : 'ok' ?>"><?= htmlspecialchars($m) ?></div>
<?php endforeach; ?>
<a href="nurse_dashboard.php" class="go">Return to Dashboard</a>
</div></body></html>

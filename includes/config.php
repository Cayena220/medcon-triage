<?php
// ============================================================
//  MedCon configuration
// ============================================================
$localDbConfigPath = __DIR__ . '/db_config.local.php';
$localDbConfig = [];
if (is_file($localDbConfigPath)) {
    $loadedDbConfig = require $localDbConfigPath;
    if (!is_array($loadedDbConfig)) {
        error_log('MedCon database configuration file must return an array.');
        http_response_code(503);
        exit('Database configuration is invalid. Contact your system administrator.');
    }
    $localDbConfig = $loadedDbConfig;
}

$dbSettings = [
    'DB_HOST' => ['IOPD_DB_HOST', 'host', '127.0.0.1'],
    'DB_USER' => ['IOPD_DB_USER', 'user', 'root'],
    'DB_PASS' => ['IOPD_DB_PASS', 'pass', ''],
    'DB_NAME' => ['IOPD_DB_NAME', 'name', 'iopd_triage2']
];
foreach ($dbSettings as $constant => [$environmentVariable, $configKey, $defaultValue]) {
    $environmentValue = getenv($environmentVariable);
    $value = $environmentValue !== false
        ? $environmentValue
        : (array_key_exists($configKey, $localDbConfig) ? $localDbConfig[$configKey] : $defaultValue);
    if (!is_string($value)) {
        error_log('MedCon database configuration values must be strings.');
        http_response_code(503);
        exit('Database configuration is invalid. Contact your system administrator.');
    }
    if ($constant !== 'DB_PASS' && trim($value) === '') {
        error_log('MedCon database configuration is missing a required value.');
        http_response_code(503);
        exit('Database configuration is incomplete. Contact your system administrator.');
    }
    define($constant, $value);
}

if (getenv('IOPD_ENV') === 'production' && (strtolower(DB_USER) === 'root' || DB_PASS === '')) {
    error_log('MedCon production database configuration requires a non-root user and a password.');
    http_response_code(503);
    exit('Production database configuration is incomplete. Contact your system administrator.');
}
define('ADMIN_GMAIL', 'dnkhim@gmail.com');
define('CHIEF_REPORTS_EMAIL', 'nicole@gmail.com');
date_default_timezone_set('Asia/Manila');

// ============== TRIAGE SYSTEM SETTINGS =================
define('TRIAGE_CLASSIFICATION_MODE',  '3-TIER');  // EMERGENCY / URGENT / OPD
define('SPO2_MIN',                     0);
define('SPO2_MAX',                    100);
define('BP_SYSTOLIC_MIN',             40);
define('BP_SYSTOLIC_MAX',             300);
define('BP_DIASTOLIC_MIN',             20);
define('BP_DIASTOLIC_MAX',            200);
define('HEART_RATE_MIN',               20);
define('HEART_RATE_MAX',              250);
define('RESPIRATORY_RATE_MIN',          1);
define('RESPIRATORY_RATE_MAX',        100);
define('TEMPERATURE_MIN',             25.0);
define('TEMPERATURE_MAX',             45.0);
define('WEIGHT_MIN',                   0.1);
define('WEIGHT_MAX',                 500.0);
define('HEIGHT_MIN',                   20);
define('HEIGHT_MAX',                  250);
define('ENABLE_RETURNING_PATIENT',    true);     // Pre-triage search prompt
// Date of Birth — strict global limits (year range + reject future)
define('DOB_MIN', '1900-01-01');
define('DOB_MAX', date('Y-m-d')); // A birth date cannot be later than today.
if (!function_exists('dobOk')) {
    function dobOk($dob) {
        if ($dob===null) return true;
        if (!is_string($dob)) return false;
        if (trim($dob)==='') return true;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$dob)) return false;
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$dob);
        $dateErrors=DateTimeImmutable::getLastErrors();
        if (!$date || ($dateErrors!==false && ($dateErrors['warning_count']>0 || $dateErrors['error_count']>0)) || $date->format('Y-m-d')!==$dob) return false;
        if ($dob<DOB_MIN || $dob>DOB_MAX || $dob>date('Y-m-d')) return false;
        return true;
    }
}
if (!function_exists('calculatePatientAge')) {
    function calculatePatientAge($dateOfBirth, $asOfDate = null) {
        if (!is_string($dateOfBirth) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateOfBirth)) return null;
        $birthDate=DateTimeImmutable::createFromFormat('!Y-m-d',$dateOfBirth);
        $dateErrors=DateTimeImmutable::getLastErrors();
        if (!$birthDate || ($dateErrors!==false && ($dateErrors['warning_count']>0 || $dateErrors['error_count']>0)) || $birthDate->format('Y-m-d')!==$dateOfBirth) return null;
        if ($asOfDate instanceof DateTimeInterface) {
            $today=DateTimeImmutable::createFromInterface($asOfDate)->setTime(0,0);
        } elseif (is_string($asOfDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/',$asOfDate)) {
            $today=DateTimeImmutable::createFromFormat('!Y-m-d',$asOfDate);
            $asOfErrors=DateTimeImmutable::getLastErrors();
            if (!$today || ($asOfErrors!==false && ($asOfErrors['warning_count']>0 || $asOfErrors['error_count']>0)) || $today->format('Y-m-d')!==$asOfDate) return null;
        } elseif ($asOfDate===null) {
            $today=new DateTimeImmutable('today');
        } else {
            return null;
        }
        if ($birthDate>$today) return null;
        return $birthDate->diff($today)->y;
    }
}
if (!function_exists('pregnancyComplaintNeedsSexReview')) {
    function pregnancyComplaintNeedsSexReview($sex, $complaint) {
        if(!is_scalar($sex)||!is_scalar($complaint))return false;
        if (strtolower(trim((string)$sex))!=='male') return false;
        return preg_match('/\b(?:pregnan\w*|gestation\w*|prenatal|antenatal|obstetric\w*)\b/iu',(string)$complaint)===1;
    }
}
if (!function_exists('formatQuantityWithUnit')) {
    function formatQuantityWithUnit($value, $unit) {
        if (!is_numeric($value) || (int)$value < 0 || !is_string($unit)) return '';
        $quantity=(int)$value;
        $unit=strtolower(trim($unit));
        if (substr($unit,-1)==='s') $unit=substr($unit,0,-1);
        $units=[
            'second'=>'seconds',
            'minute'=>'minutes',
            'hour'=>'hours',
            'day'=>'days',
            'week'=>'weeks',
            'month'=>'months',
            'year'=>'years'
        ];
        if (!isset($units[$unit])) return '';
        return $quantity.' '.($quantity===1?$unit:$units[$unit]);
    }
}
if (!function_exists('formatTriageRecordDateTime')) {
    function formatTriageRecordDateTime($value) {
        if (!is_string($value)) return 'Date unavailable';
        $value=trim($value);
        if ($value===''||$value==='0000-00-00 00:00:00') return 'Date unavailable';
        $timestamp=strtotime($value);
        return $timestamp===false?'Date unavailable':date('M d, Y g:i A',$timestamp);
    }
}
if (!function_exists('formatPatientAddress')) {
    function formatPatientAddress($profile) {
        if (!is_array($profile)) return '';
        $parts=[];
        foreach (['address_line','address_barangay','address_city','address_province','address_region'] as $field) {
            $part=trim((string)($profile[$field]??''));
            if ($part!=='') $parts[]=$part;
        }
        return $parts?implode(', ',$parts):trim((string)($profile['address']??''));
    }
}
if (!function_exists('formatPatientName')) {
    function formatPatientName($name) {
        if (!is_string($name)) return '';
        $name=preg_replace('/\s+/u',' ',trim($name));
        if (!is_string($name)) $name=trim($name);
        $name=mb_convert_case($name,MB_CASE_TITLE,'UTF-8');
        return preg_replace_callback("/(['’])(\p{L})/u",static function($match) {
            return $match[1].mb_strtoupper($match[2],'UTF-8');
        },$name)??$name;
    }
}
// ============================================================

// Singleton DB connection
function db() {
    static $c = null;
    if ($c === null) {
        try {
            $c = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        } catch (mysqli_sql_exception $e) {
            error_log('MedCon database connection failed: ' . $e->getMessage());
            http_response_code(503);
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626">
                <h2>Service temporarily unavailable</h2><p>The database connection is unavailable. Contact your system administrator.</p></div>');
        }
        if ($c->connect_error) {
            error_log('MedCon database connection failed: ' . $c->connect_error);
            http_response_code(503);
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626">
                <h2>Service temporarily unavailable</h2><p>The database connection is unavailable. Contact your system administrator.</p></div>');
        }
        $c->set_charset('utf8mb4');
        $c->query("SET time_zone='+08:00'");
        $emailColumn = $c->query("SHOW COLUMNS FROM users LIKE 'email'");
        if (!$emailColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check account email schema: '.clean($c->error).'</p></div>');
        }
        if ($emailColumn->num_rows === 0 && !$c->query("ALTER TABLE users ADD COLUMN email VARCHAR(254) DEFAULT NULL AFTER username")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add account email field: '.clean($c->error).'</p></div>');
        }
        $emailColumn->free();
        $approvalColumn = $c->query("SHOW COLUMNS FROM users LIKE 'approval_status'");
        if (!$approvalColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check account approval schema: '.clean($c->error).'</p></div>');
        }
        if ($approvalColumn->num_rows === 0 && !$c->query("ALTER TABLE users ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'approved' AFTER email")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add account approval field: '.clean($c->error).'</p></div>');
        }
        $approvalColumn->free();
        $usernameColumn = $c->query("SHOW COLUMNS FROM users LIKE 'username'");
        if (!$usernameColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check username schema: '.clean($c->error).'</p></div>');
        }
        if ($usernameColumn->num_rows && !$c->query("ALTER TABLE users MODIFY username VARCHAR(254) NOT NULL")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to update username field size: '.clean($c->error).'</p></div>');
        }
        $usernameColumn->free();
        $emailIndex = $c->query("SHOW INDEX FROM users WHERE Column_name='email'");
        if (!$emailIndex) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check account email index: '.clean($c->error).'</p></div>');
        }
        if ($emailIndex->num_rows === 0 && !$c->query("ALTER TABLE users ADD UNIQUE KEY uq_users_email (email)")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to create unique account email index: '.clean($c->error).'</p></div>');
        }
        $emailIndex->free();
        $departmentColumn = $c->query("SHOW COLUMNS FROM users LIKE 'department'");
        if (!$departmentColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check doctor department schema: '.clean($c->error).'</p></div>');
        }
        if ($departmentColumn->num_rows === 0 && !$c->query("ALTER TABLE users ADD COLUMN department VARCHAR(80) DEFAULT NULL AFTER role")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add doctor department field: '.clean($c->error).'</p></div>');
        }
        $departmentColumn->free();
        $nurseLinkColumn=$c->query("SHOW COLUMNS FROM users WHERE Field='department_nurse_doctor_id'");
        if(!$nurseLinkColumn)die('Unable to check department nurse accounts: '.clean($c->error));
        $addNurseLink=$nurseLinkColumn->num_rows===0;
        $nurseLinkColumn->free();
        if($addNurseLink){
            try{
                if(!$c->query('ALTER TABLE users ADD COLUMN department_nurse_doctor_id INT DEFAULT NULL')&&$c->errno!==1060){
                    die('Unable to prepare department nurse accounts: '.clean($c->error));
                }
            }catch(mysqli_sql_exception $error){
                if($error->getCode()!==1060)throw $error;
            }
        }
        $legacyNurses=$c->query("SELECT 1 FROM users WHERE role='secretary' LIMIT 1");
        if(!$legacyNurses)die('Unable to check legacy department nurse accounts: '.clean($c->error));
        if($legacyNurses->num_rows){
            $legacyNurseLink=$c->query("SHOW COLUMNS FROM users WHERE Field='secretary_doctor_id'");
            if(!$legacyNurseLink)die('Unable to check the legacy doctor assignment: '.clean($c->error));
            $doctorLink=$legacyNurseLink->num_rows?'n.secretary_doctor_id':'n.department_nurse_doctor_id';
            $legacyNurseLink->free();
            if(!$c->query("UPDATE users n LEFT JOIN users d ON d.id=$doctorLink AND d.role='doctor'
                SET n.role='dept_nurse',n.department=COALESCE(NULLIF(TRIM(n.department),''),NULLIF(TRIM(d.department),'')),
                    n.department_nurse_doctor_id=d.id WHERE n.role='secretary'")){
                die('Unable to migrate department nurse accounts: '.clean($c->error));
            }
        }
        $legacyNurses->free();
        $promoteChief=$c->prepare("UPDATE users SET role='chief' WHERE email=? AND role='admin'");
        if(!$promoteChief)die('Unable to assign Chief of Hospital reporting access: '.clean($c->error));
        $chiefEmail=CHIEF_REPORTS_EMAIL;
        $promoteChief->bind_param('s',$chiefEmail);
        if(!$promoteChief->execute())die('Unable to assign Chief of Hospital reporting access: '.clean($promoteChief->error));
        $promoteChief->close();
        foreach ([
            'address_region' => "VARCHAR(100) DEFAULT NULL AFTER address",
            'address_province' => "VARCHAR(100) DEFAULT NULL AFTER address_region",
            'address_city' => "VARCHAR(100) DEFAULT NULL AFTER address_province",
            'address_barangay' => "VARCHAR(100) DEFAULT NULL AFTER address_city",
            'address_line' => "VARCHAR(255) DEFAULT NULL AFTER address_barangay"
        ] as $columnName=>$definition) {
            $addressColumn=$c->query("SHOW COLUMNS FROM patient_master LIKE '$columnName'");
            if (!$addressColumn) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check patient address schema: '.clean($c->error).'</p></div>');
            }
            if ($addressColumn->num_rows===0 && !$c->query("ALTER TABLE patient_master ADD COLUMN `$columnName` $definition")) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add patient address field '.$columnName.': '.clean($c->error).'</p></div>');
            }
            $addressColumn->free();
        }
        if (!$c->query("DROP TABLE IF EXISTS staff_sick_leave")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to remove the obsolete sick-leave table: '.clean($c->error).'</p></div>');
        }
        foreach ([
            'diagnosis' => 'TEXT DEFAULT NULL',
            'diagnosed_at' => 'DATETIME DEFAULT NULL',
            'prescription' => 'TEXT DEFAULT NULL',
            'doctor_assessment_notes' => 'TEXT DEFAULT NULL',
            'tests_procedures' => 'TEXT DEFAULT NULL',
            'prescription_approved_by' => 'INT DEFAULT NULL',
            'prescription_approved_at' => 'DATETIME DEFAULT NULL'
        ] as $doctorColumn=>$definition) {
            $doctorColumnInfo=$c->query("SHOW COLUMNS FROM triage_records LIKE '$doctorColumn'");
            if(!$doctorColumnInfo)die('Unable to check Doctor assessment schema: '.clean($c->error));
            if($doctorColumnInfo->num_rows===0&&!$c->query("ALTER TABLE triage_records ADD COLUMN `$doctorColumn` $definition")){
                die('Unable to add Doctor assessment field '.$doctorColumn.': '.clean($c->error));
            }
            $doctorColumnInfo->free();
        }
        if (!$c->query("CREATE TABLE IF NOT EXISTS app_migrations (
            migration_key VARCHAR(120) NOT NULL PRIMARY KEY,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare application migrations: '.clean($c->error).'</p></div>');
        }
        if (!$c->query("CREATE TABLE IF NOT EXISTS custom_departments (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            department_name VARCHAR(80) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            department_code VARCHAR(80) DEFAULT NULL,
            display_name VARCHAR(80) DEFAULT NULL,
            is_builtin TINYINT(1) NOT NULL DEFAULT 0,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_custom_department_name (department_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare department management: '.clean($c->error).'</p></div>');
        }
        foreach ([
            'is_active'=>'TINYINT(1) NOT NULL DEFAULT 1',
            'department_code'=>'VARCHAR(80) DEFAULT NULL',
            'display_name'=>'VARCHAR(80) DEFAULT NULL',
            'is_builtin'=>'TINYINT(1) NOT NULL DEFAULT 0',
            'created_by'=>'INT DEFAULT NULL',
            'created_at'=>'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'updated_at'=>'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
        ] as $departmentColumn=>$definition) {
            $departmentColumnInfo=$c->query("SHOW COLUMNS FROM custom_departments LIKE '$departmentColumn'");
            if(!$departmentColumnInfo)die('Unable to check department management schema: '.clean($c->error));
            $departmentColumnExists=$departmentColumnInfo->num_rows>0;
            $departmentColumnInfo->free();
            if(!$departmentColumnExists&&!$c->query("ALTER TABLE custom_departments ADD COLUMN `$departmentColumn` $definition")){
                die('Unable to add department management field '.$departmentColumn.': '.clean($c->error));
            }
        }
        $departmentCodeIndex=$c->query("SHOW INDEX FROM custom_departments WHERE Key_name='uq_department_code'");
        if(!$departmentCodeIndex)die('Unable to check department code index: '.clean($c->error));
        $hasDepartmentCodeIndex=$departmentCodeIndex->num_rows>0;
        $departmentCodeIndex->free();
        if(!$hasDepartmentCodeIndex&&!$c->query('ALTER TABLE custom_departments ADD UNIQUE KEY uq_department_code (department_code)')){
            die('Unable to add department code index: '.clean($c->error));
        }
        if(!$c->query("INSERT IGNORE INTO custom_departments
            (department_name,department_code,display_name,is_builtin,is_active) VALUES
            ('OPD','OPD','Outpatient Department',1,1),
            ('ER','ER','Emergency Room',1,1),
            ('OR','OR','Operating Room',1,1),
            ('IM','IM','Internal Medicine',1,1),
            ('GS','GS','General Surgery',1,1),
            ('PEDIA','PEDIA','Pediatrics',1,1),
            ('OB/GYN','OB/GYN','Obstetrics and Gynecology',1,1),
            ('ORTHO','ORTHO','Orthopedics',1,1),
            ('ENT','ENT','Ear, Nose, and Throat',1,1),
            ('DR','DR','Delivery Room',1,1)")){
            die('Unable to initialize built-in departments: '.clean($c->error));
        }
        if (!$c->query("CREATE TABLE IF NOT EXISTS emergency_queue (
            emergency_id INT NOT NULL AUTO_INCREMENT,
            patient_id INT NOT NULL,
            triage_id INT NOT NULL,
            classified_at DATETIME NOT NULL,
            emergency_status ENUM('Pending','Acknowledged','In Treatment','Completed') NOT NULL DEFAULT 'Pending',
            destination VARCHAR(80) DEFAULT NULL,
            acknowledged_by INT DEFAULT NULL,
            acknowledged_at DATETIME DEFAULT NULL,
            destination_updated_by INT DEFAULT NULL,
            destination_updated_at DATETIME DEFAULT NULL,
            completed_at DATETIME DEFAULT NULL,
            outcome_notes TEXT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (emergency_id),
            UNIQUE KEY uq_emergency_triage_id (triage_id),
            KEY idx_emergency_status_classified (emergency_status,classified_at),
            KEY idx_emergency_patient (patient_id),
            CONSTRAINT fk_emergency_queue_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
            CONSTRAINT fk_emergency_queue_triage FOREIGN KEY (triage_id) REFERENCES triage_records(id) ON DELETE RESTRICT,
            CONSTRAINT fk_emergency_queue_ack_user FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_emergency_queue_destination_user FOREIGN KEY (destination_updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare the Emergency Queue: '.clean($c->error).'</p></div>');
        }
        if (!$c->query("CREATE TABLE IF NOT EXISTS emergency_queue_events (
            event_id INT NOT NULL AUTO_INCREMENT,
            emergency_id INT NOT NULL,
            event_type ENUM('classified','imported','status','destination','outcome') NOT NULL,
            old_value VARCHAR(100) DEFAULT NULL,
            new_value VARCHAR(100) DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            changed_by INT DEFAULT NULL,
            changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (event_id),
            KEY idx_emergency_events_time (emergency_id,changed_at,event_id),
            KEY idx_emergency_events_actor (changed_by),
            CONSTRAINT fk_emergency_event_case FOREIGN KEY (emergency_id) REFERENCES emergency_queue(emergency_id) ON DELETE RESTRICT,
            CONSTRAINT fk_emergency_event_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare Emergency Queue history: '.clean($c->error).'</p></div>');
        }
        $emergencyMigrationKey='emergency-queue-audited-v1';
        $emergencyMigrationQuery=$c->prepare('SELECT migration_key FROM app_migrations WHERE migration_key=? LIMIT 1');
        if(!$emergencyMigrationQuery){
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check Emergency Queue migration status: '.clean($c->error).'</p></div>');
        }
        $emergencyMigrationQuery->bind_param('s',$emergencyMigrationKey);
        if(!$emergencyMigrationQuery->execute()){
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check Emergency Queue migration status: '.clean($emergencyMigrationQuery->error).'</p></div>');
        }
        $emergencyMigrationApplied=(bool)$emergencyMigrationQuery->get_result()->fetch_assoc();
        $emergencyMigrationQuery->close();
        if(!$emergencyMigrationApplied){
            if(!$c->query("INSERT INTO emergency_queue
                (patient_id,triage_id,classified_at,emergency_status,completed_at,created_at)
                SELECT tr.patient_id,tr.id,tr.created_at,
                    CASE
                        WHEN tr.status IN ('Done','Completed') THEN 'Completed'
                        WHEN tr.status IN ('In Consultation','In Progress') THEN 'In Treatment'
                        WHEN tr.status='Called' THEN 'Acknowledged'
                        ELSE 'Pending'
                    END,
                    CASE WHEN tr.status IN ('Done','Completed') THEN COALESCE(tr.done_at,tr.updated_at,tr.created_at) ELSE NULL END,
                    tr.created_at
                FROM triage_records tr
                WHERE tr.dss_category BETWEEN 1 AND 2 OR UPPER(tr.ai_class)='EMERGENCY'
                ON DUPLICATE KEY UPDATE emergency_id=emergency_id")){
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add existing Emergency cases to the Emergency Queue: '.clean($c->error).'</p></div>');
            }
            if(!$c->query("INSERT INTO emergency_queue_events
                (emergency_id,event_type,new_value,changed_at)
                SELECT eq.emergency_id,'imported',eq.emergency_status,eq.classified_at
                FROM emergency_queue eq
                WHERE NOT EXISTS (
                        SELECT 1 FROM emergency_queue_events existing_event
                        WHERE existing_event.emergency_id=eq.emergency_id
                            AND existing_event.event_type IN ('classified','imported')
                )")){
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add Emergency Queue history for existing cases: '.clean($c->error).'</p></div>');
            }
            $markEmergencyMigration=$c->prepare('INSERT INTO app_migrations (migration_key) VALUES (?) ON DUPLICATE KEY UPDATE applied_at=CURRENT_TIMESTAMP');
            if(!$markEmergencyMigration){
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare Emergency Queue migration marker: '.clean($c->error).'</p></div>');
            }
            $markEmergencyMigration->bind_param('s',$emergencyMigrationKey);
            if(!$markEmergencyMigration->execute()){
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to record Emergency Queue migration status: '.clean($markEmergencyMigration->error).'</p></div>');
            }
            $markEmergencyMigration->close();
        }
        $mewsMigrationKey='mews-user-vital-ranges-v6-restore';
        $mewsMigrationQuery=$c->prepare('SELECT migration_key FROM app_migrations WHERE migration_key=? LIMIT 1');
        if(!$mewsMigrationQuery){
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check MEWS migration status: '.clean($c->error).'</p></div>');
        }
        $mewsMigrationQuery->bind_param('s',$mewsMigrationKey);
        if(!$mewsMigrationQuery->execute()){
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check MEWS migration status: '.clean($mewsMigrationQuery->error).'</p></div>');
        }
        $mewsFormulaApplied=(bool)$mewsMigrationQuery->get_result()->fetch_assoc();
        $mewsMigrationQuery->close();
        $mewsSpo2Column = $c->query("SHOW COLUMNS FROM triage_records LIKE 'mews_spo2'");
        if (!$mewsSpo2Column) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check MEWS schema: '.clean($c->error).'</p></div>');
        }
        $mewsSpo2WasMissing = $mewsSpo2Column->num_rows === 0;
        $mewsSpo2Column->free();
        foreach ([
            'dss_category' => "TINYINT DEFAULT NULL",
            'dss_acuity' => "VARCHAR(40) DEFAULT NULL",
            'dss_department' => "VARCHAR(80) DEFAULT NULL",
            'dss_alert' => "VARCHAR(30) DEFAULT NULL",
            'dss_priority_score' => "INT DEFAULT NULL",
            'dss_recommended_category' => "TINYINT DEFAULT NULL",
            'submission_token' => "CHAR(36) DEFAULT NULL",
            'gcs_eye' => "TINYINT DEFAULT NULL",
            'gcs_verbal' => "TINYINT DEFAULT NULL",
            'gcs_motor' => "TINYINT DEFAULT NULL",
            'gcs_total' => "TINYINT DEFAULT NULL",
            'gcs_untestable' => "VARCHAR(80) DEFAULT NULL",
            'mews_spo2' => "TINYINT DEFAULT 0 AFTER mews_temp"
        ] as $column=>$definition) {
            $dssColumn = $c->query("SHOW COLUMNS FROM triage_records LIKE '$column'");
            if (!$dssColumn) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check DSS schema: '.clean($c->error).'</p></div>');
            }
            if ($dssColumn->num_rows === 0 && !$c->query("ALTER TABLE triage_records ADD COLUMN `$column` $definition")) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add DSS field '.$column.': '.clean($c->error).'</p></div>');
            }
            $dssColumn->free();
        }
        $nurseNameColumn = $c->query("SHOW COLUMNS FROM triage_records LIKE 'triage_nurse_name'");
        if (!$nurseNameColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:red">Unable to check the nurse-name schema: '.clean($c->error).'</div>');
        }
        if ($nurseNameColumn->num_rows === 0) {
            if (!$c->query("ALTER TABLE triage_records ADD COLUMN triage_nurse_name VARCHAR(200) DEFAULT NULL AFTER nurse_id")) {
                die('<div style="font-family:sans-serif;padding:40px;color:red">Unable to add the nurse-name field: '.clean($c->error).'</div>');
            }
            if (!$c->query("UPDATE triage_records tr
                JOIN users nurse ON nurse.id=tr.nurse_id
                SET tr.triage_nurse_name=NULLIF(TRIM(nurse.full_name),'')
                WHERE tr.triage_nurse_name IS NULL OR TRIM(tr.triage_nurse_name)=''")) {
                die('<div style="font-family:sans-serif;padding:40px;color:red">Unable to backfill nurse names: '.clean($c->error).'</div>');
            }
        }
        $nurseNameColumn->free();
        foreach ([
            'triaged_at' => "DATETIME DEFAULT NULL AFTER triage_nurse_name",
            'follow_up_instructions' => "TEXT DEFAULT NULL"
        ] as $workflowColumn=>$definition) {
            $workflowColumnInfo=$c->query("SHOW COLUMNS FROM triage_records LIKE '$workflowColumn'");
            if(!$workflowColumnInfo){
                die('<div style="font-family:sans-serif;padding:40px;color:red">Unable to check patient workflow schema: '.clean($c->error).'</div>');
            }
            $workflowColumnWasMissing=$workflowColumnInfo->num_rows===0;
            $workflowColumnInfo->free();
            if($workflowColumnWasMissing&&!$c->query("ALTER TABLE triage_records ADD COLUMN `$workflowColumn` $definition")){
                die('<div style="font-family:sans-serif;padding:40px;color:red">Unable to add patient workflow field '.$workflowColumn.': '.clean($c->error).'</div>');
            }
            if($workflowColumn==='triaged_at'&&$workflowColumnWasMissing&&!$c->query("UPDATE triage_records SET triaged_at=created_at WHERE status<>'Draft' AND created_at IS NOT NULL")){
                die('<div style="font-family:sans-serif;padding:40px;color:red">Unable to preserve existing triage submission times: '.clean($c->error).'</div>');
            }
        }
        if ($mewsSpo2WasMissing || !$mewsFormulaApplied) {
            $mewsRecords = $c->query("SELECT id,bp_systolic,heart_rate,respiratory_rate,temperature,spo2,temporary_case_id FROM triage_records");
            if (!$mewsRecords) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to load records for MEWS recalculation: '.clean($c->error).'</p></div>');
            }
            $mewsUpdate = $c->prepare("UPDATE triage_records
                SET mews_bp=?,mews_hr=?,mews_rr=?,mews_temp=?,mews_spo2=?,mews_total=?
                WHERE id=?");
            if (!$mewsUpdate) {
                $mewsRecords->free();
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare MEWS recalculation: '.clean($c->error).'</p></div>');
            }
            while ($mewsRecord = $mewsRecords->fetch_assoc()) {
                $scores = calcMEWS(
                    $mewsRecord['bp_systolic'],
                    $mewsRecord['heart_rate'],
                    $mewsRecord['respiratory_rate'],
                    $mewsRecord['temperature'],
                    !empty($mewsRecord['temporary_case_id'])&&(int)$mewsRecord['spo2']===0
                        ? null
                        : $mewsRecord['spo2']
                );
                $scoreBp=(int)$scores['bp'];
                $scoreHr=(int)$scores['hr'];
                $scoreRr=(int)$scores['rr'];
                $scoreTemp=(int)$scores['temp'];
                $scoreSpo2=(int)$scores['spo2'];
                $scoreTotal=(int)$scores['total'];
                $recordId=(int)$mewsRecord['id'];
                $mewsUpdate->bind_param('iiiiiii',$scoreBp,$scoreHr,$scoreRr,$scoreTemp,$scoreSpo2,$scoreTotal,$recordId);
                if (!$mewsUpdate->execute()) {
                    $mewsUpdate->close();
                    $mewsRecords->free();
                    die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to save recalculated MEWS scores: '.clean($mewsUpdate->error).'</p></div>');
                }
            }
            $mewsUpdate->close();
            $mewsRecords->free();
            if (!$c->query("UPDATE triage_records
                SET dss_priority_score=(6-dss_category)*100+LEAST(GREATEST(COALESCE(mews_total,0),0),99)
                WHERE dss_category BETWEEN 1 AND 5")) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to refresh triage priority scores after MEWS migration: '.clean($c->error).'</p></div>');
            }
            $markMewsMigration=$c->prepare('INSERT INTO app_migrations (migration_key) VALUES (?) ON DUPLICATE KEY UPDATE applied_at=CURRENT_TIMESTAMP');
            if(!$markMewsMigration){
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to prepare MEWS migration marker: '.clean($c->error).'</p></div>');
            }
            $markMewsMigration->bind_param('s',$mewsMigrationKey);
            if(!$markMewsMigration->execute()){
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to record MEWS migration status: '.clean($markMewsMigration->error).'</p></div>');
            }
            $markMewsMigration->close();
        }
        $auditActorColumn = $c->query("SHOW COLUMNS FROM audit_log LIKE 'actor_name'");
        if (!$auditActorColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check audit actor schema: '.clean($c->error).'</p></div>');
        }
        if ($auditActorColumn->num_rows === 0) {
            if (!$c->query("ALTER TABLE audit_log ADD COLUMN actor_name VARCHAR(150) NOT NULL DEFAULT '' AFTER user_id")) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to add audit actor names: '.clean($c->error).'</p></div>');
            }
            if (!$c->query("UPDATE audit_log a LEFT JOIN users u ON u.id=a.user_id
                SET a.actor_name=COALESCE(u.full_name,'') WHERE a.actor_name='' AND a.user_id IS NOT NULL")) {
                die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to backfill audit actor names: '.clean($c->error).'</p></div>');
            }
        }
        $auditActorColumn->free();
        $createdAtColumn=$c->query("SHOW COLUMNS FROM triage_records LIKE 'created_at'");
        if(!$createdAtColumn)die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check triage record dates: '.clean($c->error).'</p></div>');
        $createdAtInfo=$createdAtColumn->fetch_assoc();
        $createdAtColumn->free();
        if(!$createdAtInfo)die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>The triage record date field is missing.</p></div>');
        if(strtoupper((string)$createdAtInfo['Null'])==='YES'){
            $missingCreatedAt=$c->query("SELECT COUNT(*) AS total FROM triage_records WHERE created_at IS NULL");
            if(!$missingCreatedAt)die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check existing triage record dates: '.clean($c->error).'</p></div>');
            $missingCount=(int)($missingCreatedAt->fetch_assoc()['total']??0);
            $missingCreatedAt->free();
            if($missingCount===0){
                if(!$c->query("ALTER TABLE triage_records MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP")){
                    die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to require a created date for triage records: '.clean($c->error).'</p></div>');
                }
            }else{
                error_log('MedCon triage records contain '.$missingCount.' entries without a creation timestamp; automatic date correction was skipped.');
            }
        }
        $submissionIndex = $c->query("SHOW INDEX FROM triage_records WHERE Key_name='uq_triage_submission_token'");
        if (!$submissionIndex) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check triage submission protection: '.clean($c->error).'</p></div>');
        }
        if ($submissionIndex->num_rows === 0 && !$c->query("ALTER TABLE triage_records ADD UNIQUE KEY uq_triage_submission_token (submission_token)")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to enable duplicate triage submission protection: '.clean($c->error).'</p></div>');
        }
        $submissionIndex->free();
        $acuityColumn = $c->query("SHOW COLUMNS FROM triage_records LIKE 'dss_acuity'");
        if (!$acuityColumn) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to check DSS acuity field size: '.clean($c->error).'</p></div>');
        }
        $acuityColumnInfo = $acuityColumn->fetch_assoc();
        $acuityColumn->free();
        if ($acuityColumnInfo && strtolower($acuityColumnInfo['Type']) === 'varchar(20)' && !$c->query("ALTER TABLE triage_records MODIFY dss_acuity VARCHAR(40) DEFAULT NULL")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to expand DSS acuity field: '.clean($c->error).'</p></div>');
        }
        $ownerQuery=$c->prepare("SELECT id FROM users WHERE email=? LIMIT 1");
        if(!$ownerQuery) die('Unable to check administrator Gmail: '.clean($c->error));
        $ownerEmail=ADMIN_GMAIL;
        $ownerQuery->bind_param('s',$ownerEmail);
        if(!$ownerQuery->execute()) die('Unable to check administrator Gmail: '.clean($ownerQuery->error));
        $ownerExists=(bool)$ownerQuery->get_result()->fetch_assoc();
        $ownerQuery->close();
        if(!$ownerExists){
            $legacyAdmin=$c->query("SELECT id FROM users WHERE username='admin' AND role='admin' AND (email IS NULL OR email='') ORDER BY id LIMIT 1");
            if(!$legacyAdmin) die('Unable to locate the initial administrator account: '.clean($c->error));
            if($legacyRow=$legacyAdmin->fetch_assoc()){
                $bindAdmin=$c->prepare("UPDATE users SET email=? WHERE id=?");
                if(!$bindAdmin) die('Unable to assign administrator Gmail: '.clean($c->error));
                $legacyId=(int)$legacyRow['id'];
                $bindAdmin->bind_param('si',$ownerEmail,$legacyId);
                if(!$bindAdmin->execute()) die('Unable to assign administrator Gmail: '.clean($bindAdmin->error));
                $bindAdmin->close();
            }
            $legacyAdmin->free();
        }
        $promoteOwner=$c->prepare("UPDATE users SET role='superadmin' WHERE email=? AND role='admin'");
        if(!$promoteOwner) die('Unable to assign Super Admin access: '.clean($c->error));
        $promoteOwner->bind_param('s',$ownerEmail);
        if(!$promoteOwner->execute()) die('Unable to assign Super Admin access: '.clean($promoteOwner->error));
        $promoteOwner->close();
        $restrictSuperAdmins=$c->prepare("UPDATE users SET is_active=0 WHERE role='superadmin' AND (email IS NULL OR email<>?)");
        if(!$restrictSuperAdmins) die('Unable to restrict Super Admin accounts: '.clean($c->error));
        $restrictSuperAdmins->bind_param('s',$ownerEmail);
        if(!$restrictSuperAdmins->execute()) die('Unable to restrict Super Admin accounts: '.clean($restrictSuperAdmins->error));
        $restrictSuperAdmins->close();
        ensureQueueManagementSchema($c);
        $priorityExpression = "CASE
            WHEN tr.dss_category BETWEEN 1 AND 5 THEN COALESCE(
                tr.dss_priority_score,
                (6-tr.dss_category)*100+LEAST(GREATEST(COALESCE(tr.mews_total,0),0),99)
            )
            WHEN tr.ai_class='EMERGENCY' THEN 3
            WHEN tr.ai_class='URGENT' THEN 2
            ELSE 1
        END";
        if (!$c->query("UPDATE queue q JOIN triage_records tr ON tr.id=q.triage_id
            SET q.priority=$priorityExpression
            WHERE q.priority IS NULL OR q.priority<>$priorityExpression")) {
            die('<div style="font-family:sans-serif;padding:40px;color:#dc2626"><h2>Database Error</h2><p>Unable to update triage queue priorities: '.clean($c->error).'</p></div>');
        }
    }
    return $c;
}

function ensurePatientOccupationColumn($connection) {
    $column=$connection->query("SHOW COLUMNS FROM patient_master LIKE 'occupation'");
    if(!$column)throw new RuntimeException('Unable to inspect patient occupation schema: '.$connection->error);
    $exists=$column->num_rows>0;
    $column->free();
    if(!$exists&&!$connection->query("ALTER TABLE patient_master ADD COLUMN occupation VARCHAR(100) NOT NULL DEFAULT '' AFTER contact_number")){
        throw new RuntimeException('Unable to add patient occupation field: '.$connection->error);
    }
}

function findPotentialPatientProfiles($connection, $lastName, $firstName, $dateOfBirth, $excludeId = 0, $middleName = '', $sex = '') {
    $stmt=$connection->prepare("SELECT id,last_name,first_name,middle_name,date_of_birth,sex,hospital_mrn
        FROM patient_master
        WHERE id<>? AND (
            (LOWER(REPLACE(TRIM(last_name),' ',''))=LOWER(REPLACE(TRIM(?),' ',''))
                AND LOWER(REPLACE(TRIM(first_name),' ',''))=LOWER(REPLACE(TRIM(?),' ','')))
        )
        ORDER BY (COALESCE(DATE_FORMAT(date_of_birth,'%Y-%m-%d'),'')=?) DESC,
            (middle_name=?) DESC,(sex=?) DESC,id
        ");
    if(!$stmt)throw new RuntimeException('Unable to prepare patient duplicate check: '.$connection->error);
    $stmt->bind_param('isssss',$excludeId,$lastName,$firstName,$dateOfBirth,$middleName,$sex);
    if(!$stmt->execute()){
        $error=$stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to check for possible duplicate patients: '.$error);
    }
    $matches=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $matches;
}

function patientProfileIdentityMatches($profile, $lastName, $firstName, $middleName, $dateOfBirth, $sex, $allowMissingDateOfBirth = false) {
    $normalize=static function($value) {
        return mb_strtolower(preg_replace('/\s+/u',' ',trim((string)$value)),'UTF-8');
    };
    return ($allowMissingDateOfBirth||trim((string)$dateOfBirth)!=='')
        &&$normalize($profile['last_name']??'')===$normalize($lastName)
        &&$normalize($profile['first_name']??'')===$normalize($firstName)
        &&$normalize($profile['middle_name']??'')===$normalize($middleName)
        &&(($allowMissingDateOfBirth&&trim((string)($profile['date_of_birth']??''))==='')
            ||(string)($profile['date_of_birth']??'')===(string)$dateOfBirth)
        &&($normalize($profile['sex']??'')===''||$normalize($sex)===''||$normalize($profile['sex'])===$normalize($sex));
}

function ensureQueueManagementSchema($connection) {
    $addedColumn=false;
    foreach([
        'queue_class'=>"CHAR(1) DEFAULT NULL AFTER queue_number",
        'queue_day'=>"DATE DEFAULT NULL AFTER queue_class"
    ] as $columnName=>$definition){
        $column=$connection->query("SHOW COLUMNS FROM queue LIKE '$columnName'");
        if(!$column)throw new RuntimeException('Unable to inspect queue schema: '.$connection->error);
        $exists=$column->num_rows>0;
        $column->free();
        if(!$exists){
            if(!$connection->query("ALTER TABLE queue ADD COLUMN `$columnName` $definition")){
                throw new RuntimeException('Unable to add queue field '.$columnName.': '.$connection->error);
            }
            $addedColumn=true;
        }
    }

    $backfill=$connection->query("UPDATE queue q
        JOIN triage_records tr ON tr.id=q.triage_id
        SET q.queue_day=COALESCE(q.queue_day,DATE(q.added_at),DATE(tr.created_at)),
            q.queue_class=CASE
                WHEN tr.dss_category BETWEEN 1 AND 2 OR UPPER(tr.ai_class)='EMERGENCY' THEN NULL
                WHEN tr.dss_category BETWEEN 3 AND 4 OR UPPER(tr.ai_class)='URGENT' THEN 'U'
                WHEN tr.dss_category=5 OR UPPER(tr.ai_class)='OPD' THEN 'N'
                ELSE NULL
            END
        WHERE q.queue_day IS NULL
            OR (q.queue_class IS NULL AND (
                tr.dss_category BETWEEN 3 AND 5 OR UPPER(tr.ai_class) IN ('URGENT','OPD')
            ))");
    if(!$backfill)throw new RuntimeException('Unable to backfill existing queue records: '.$connection->error);

    $queueIndex=$connection->query("SHOW INDEX FROM queue WHERE Key_name='uq_queue_daily_class_number'");
    if(!$queueIndex)throw new RuntimeException('Unable to inspect queue number uniqueness: '.$connection->error);
    $hasQueueIndex=$queueIndex->num_rows>0;
    $queueIndex->free();
    if(!$hasQueueIndex){
        $numberRows=$connection->query("SELECT id,queue_day,queue_class,queue_number
            FROM queue WHERE queue_day IS NOT NULL AND queue_class IN ('U','N')
            ORDER BY queue_day,queue_class,added_at,id");
        if(!$numberRows)throw new RuntimeException('Unable to inspect existing queue numbers: '.$connection->error);
        $seenNumbers=[];$lastNumbers=[];$numberUpdates=[];
        while($numberRow=$numberRows->fetch_assoc()){
            $key=$numberRow['queue_day'].'|'.$numberRow['queue_class'];
            $number=(int)$numberRow['queue_number'];
            if(!isset($lastNumbers[$key]))$lastNumbers[$key]=0;
            if($number<1||isset($seenNumbers[$key][$number])){
                $number=++$lastNumbers[$key];
                $numberUpdates[]=[(int)$numberRow['id'],$number];
            }else{
                $lastNumbers[$key]=max($lastNumbers[$key],$number);
            }
            $seenNumbers[$key][$number]=true;
        }
        $numberRows->free();
        if($numberUpdates){
            $numberUpdate=$connection->prepare('UPDATE queue SET queue_number=? WHERE id=?');
            if(!$numberUpdate)throw new RuntimeException('Unable to prepare existing queue number repair: '.$connection->error);
            foreach($numberUpdates as [$queueId,$number]){
                $numberUpdate->bind_param('ii',$number,$queueId);
                if(!$numberUpdate->execute()){
                    $error=$numberUpdate->error;$numberUpdate->close();
                    throw new RuntimeException('Unable to repair existing queue numbers: '.$error);
                }
            }
            $numberUpdate->close();
        }
        if(!$connection->query("ALTER TABLE queue ADD UNIQUE KEY uq_queue_daily_class_number (queue_day,queue_class,queue_number)")){
            $error=$connection->error;
            throw new RuntimeException('Unable to enforce unique daily queue numbers: '.$error);
        }
    }

    $counterTable=$connection->query("SHOW TABLES LIKE 'queue_counters'");
    if(!$counterTable)throw new RuntimeException('Unable to inspect queue counters: '.$connection->error);
    $counterTableExists=$counterTable->num_rows>0;
    $counterTable->free();
    if(!$connection->query("CREATE TABLE IF NOT EXISTS queue_counters (
        queue_day DATE NOT NULL,
        queue_class CHAR(1) NOT NULL,
        last_number INT NOT NULL DEFAULT 0,
        PRIMARY KEY (queue_day,queue_class)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")){
        throw new RuntimeException('Unable to prepare daily queue counters: '.$connection->error);
    }
    if(!$counterTableExists||$addedColumn){
        if(!$connection->query("INSERT INTO queue_counters (queue_day,queue_class,last_number)
            SELECT queue_day,queue_class,MAX(queue_number)
            FROM queue
            WHERE queue_day IS NOT NULL AND queue_class IN ('U','N')
            GROUP BY queue_day,queue_class
            ON DUPLICATE KEY UPDATE last_number=GREATEST(last_number,VALUES(last_number))")){
            throw new RuntimeException('Unable to initialize daily queue counters: '.$connection->error);
        }
    }
}

function queueCode($queueClass,$queueNumber,$classification=null) {
    $number=(int)$queueNumber;
    if($number<1)return '—';
    $queueClass=strtoupper((string)$queueClass);
    if(!in_array($queueClass,['U','N'],true)){
        $classificationText=strtoupper((string)$classification);
        if($classificationText==='EMERGENCY'||(is_numeric($classification)&&((int)$classification<=2))){
            return '—';
        }
        $queueClass=($classificationText==='URGENT'||(is_numeric($classification)&&in_array((int)$classification,[3,4],true)))?'U':'N';
    }
    return $queueClass.'-'.str_pad((string)$number,3,'0',STR_PAD_LEFT);
}

// Session
if (session_status() === PHP_SESSION_NONE) session_start();

// ── Auth helpers ─────────────────────────────────────────────
function loggedIn()   { return !empty($_SESSION['uid']); }
function role()       { return $_SESSION['role'] ?? ''; }
function gmailAddressIsValid($email) {
    return is_string($email) && filter_var($email,FILTER_VALIDATE_EMAIL) && preg_match('/@gmail\.com$/i',$email) === 1;
}
function triageDepartmentSql(string $record = 'tr'): string {
    return "COALESCE(NULLIF(TRIM($record.department),''),'OPD')";
}

function routineTriageSql(string $record = 'tr'): string {
    return "(($record.dss_category IS NULL OR $record.dss_category NOT BETWEEN 1 AND 2)
        AND UPPER(COALESCE($record.ai_class,''))<>'EMERGENCY'
        AND NOT EXISTS (SELECT 1 FROM emergency_queue er
            WHERE er.triage_id=$record.id AND er.patient_id=$record.patient_id))";
}

// Compare the live account, rather than the session, when granting queue access.
function departmentNurseDoctorScopeSql(string $nurse = 'n', string $doctor = 'd'): string {
    return "($nurse.role='dept_nurse' AND $nurse.is_active=1 AND $nurse.approval_status='approved'
        AND TRIM($nurse.department)=TRIM($doctor.department)
        AND ($nurse.department_nurse_doctor_id=$doctor.id OR NOT EXISTS (
            SELECT 1 FROM users covering_nurse
            WHERE covering_nurse.role='dept_nurse' AND covering_nurse.is_active=1
                AND covering_nurse.approval_status='approved'
                AND TRIM(covering_nurse.department)=TRIM($doctor.department)
                AND covering_nurse.department_nurse_doctor_id=$doctor.id
        )))";
}

function departmentNurseTriageScopeSql(int $nurseId, string $record = 'tr'): string {
    $department=triageDepartmentSql($record);
    $coverage=departmentNurseDoctorScopeSql('records_nurse','records_doctor');
    return "($record.status<>'Draft' AND EXISTS (
        SELECT 1 FROM users records_nurse
        LEFT JOIN users records_doctor ON records_doctor.id=$record.doctor_id AND records_doctor.role='doctor'
        WHERE records_nurse.id=$nurseId AND records_nurse.role='dept_nurse'
            AND records_nurse.is_active=1 AND records_nurse.approval_status='approved'
            AND TRIM(records_nurse.department)=$department
            AND ($record.doctor_id IS NULL OR $coverage)
    ))";
}

// Use the same department and assignment rules for lists and individual encounters.
function doctorTriageScopeSql(int $doctorId, string $record = 'tr'): string {
    $department=triageDepartmentSql($record);
    $routine=routineTriageSql($record);
    return "EXISTS (
        SELECT 1 FROM users doctor_scope
        WHERE doctor_scope.id=$doctorId AND doctor_scope.role='doctor'
            AND doctor_scope.is_active=1 AND doctor_scope.approval_status='approved'
            AND NULLIF(TRIM(doctor_scope.department),'') IS NOT NULL
            AND $department=TRIM(doctor_scope.department)
            AND (
                ($routine AND $record.doctor_id=doctor_scope.id)
                OR (NOT $routine AND UPPER(TRIM(doctor_scope.department))<>'OPD' AND (
                    $record.doctor_id IS NULL OR $record.doctor_id=doctor_scope.id OR NOT EXISTS (
                        SELECT 1 FROM users assigned_doctor
                        WHERE assigned_doctor.id=$record.doctor_id AND assigned_doctor.role='doctor'
                            AND assigned_doctor.is_active=1 AND assigned_doctor.approval_status='approved'
                            AND TRIM(assigned_doctor.department)=TRIM(doctor_scope.department)
                    )
                ))
            )
    )";
}

function doctorCanAccessTriage($connection, $triageId, $doctorId) {
    $scope = doctorTriageScopeSql((int)$doctorId);
    $stmt=$connection->prepare("SELECT tr.id FROM triage_records tr WHERE tr.id=? AND $scope LIMIT 1");
    if(!$stmt) throw new RuntimeException('Unable to check doctor access: '.$connection->error);
    $stmt->bind_param('i',$triageId);
    if(!$stmt->execute()) throw new RuntimeException('Unable to check doctor access: '.$stmt->error);
    $allowed=(bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $allowed;
}
function isDepartmentNurse() { return role()==='dept_nurse'; }
function isNurse()    { return role() === 'nurse'; }
function isDoctor()   { return role() === 'doctor'; }
function isChiefOfHospital(){ return role()==='chief'&&strtolower((string)($_SESSION['email']??''))===CHIEF_REPORTS_EMAIL; }
function isAdmin()    { return in_array(role(),['admin','superadmin'],true) && (role()!=='superadmin'||strtolower((string)($_SESSION['email']??''))===ADMIN_GMAIL); }
function isSuperAdmin(){ return role()==='superadmin'&&strtolower((string)($_SESSION['email']??''))===ADMIN_GMAIL; }
function canManageUserRole($targetRole,$targetUserId=null) {
    if(!isAdmin())return false;
    $targetRole=strtolower(trim((string)$targetRole));
    if(isSuperAdmin()&&$targetRole==='superadmin') {
        return (int)$targetUserId===(int)($_SESSION['uid']??0);
    }
    return in_array($targetRole,isSuperAdmin()?['admin','doctor','nurse','dept_nurse']:['doctor','nurse'],true);
}
function manageableUserRoleSql() {
    if(!isAdmin())return '1=0';
    if(isSuperAdmin()) {
        $userId=(int)($_SESSION['uid']??0);
        return "(role IN ('admin','doctor','nurse','dept_nurse') OR (role='superadmin' AND id=$userId))";
    }
    return "role IN ('doctor','nurse')";
}

function sendNoCacheHeaders() {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

function requireLogin() {
    sendNoCacheHeaders();
    if (!loggedIn()) { header('Location: '.root().'login.php'); exit; }
    $stmt=db()->prepare("SELECT email,role FROM users WHERE id=? AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$stmt) die('Unable to verify account status: '.clean(db()->error));
    $uid=(int)$_SESSION['uid'];
    $stmt->bind_param('i',$uid);
    if(!$stmt->execute()) die('Unable to verify account status: '.clean($stmt->error));
    $account=$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$account||!gmailAddressIsValid($account['email'])||strtolower($account['email'])!==strtolower((string)($_SESSION['email']??''))||$account['role']!==role()){
        $_SESSION=[];
        session_destroy();
        header('Location: '.root().'login.php');
        exit;
    }
    if (isSuperAdmin()) {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $managementPages = ['manage_users.php', 'manage_departments.php'];
        $allowed = in_array($page, $managementPages, true) && in_array($method, ['GET', 'HEAD', 'POST'], true);
        $allowed = $allowed || (in_array($page,['audit_log.php','operations.php'],true) && in_array($method, ['GET', 'HEAD'], true));
        if (!$allowed) {
            http_response_code(403);
            exit('Super Admin access is limited to operations, user accounts, departments, and the audit log.');
        }
    }
}
function requireNurse()  { requireLogin(); if (!isNurse())  { header('Location: '.root().'login.php'); exit; } }
function requireDoctor() { requireLogin(); if (!isDoctor()) { header('Location: '.root().'login.php'); exit; } }
function requireNurseStationView() { requireNurse(); }
function requireDoctorStationView() { requireDoctor(); }
function requireAdmin()  {
    requireLogin();
    if (!isAdmin()) { header('Location: '.root().'login.php'); exit; }
    $stmt=db()->prepare("SELECT id FROM users WHERE id=? AND role=? AND (role<>'superadmin' OR email=?) AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$stmt) die('Unable to verify administrator account: '.clean(db()->error));
    $uid=(int)$_SESSION['uid']; $currentRole=role(); $email=ADMIN_GMAIL;
    $stmt->bind_param('iss',$uid,$currentRole,$email);
    if(!$stmt->execute()) die('Unable to verify administrator account: '.clean($stmt->error));
    $authorized=(bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$authorized) { $_SESSION=[]; session_destroy(); header('Location: '.root().'login.php'); exit; }
}
function verifyCurrentAdminPassword($connection,$password) {
    if(!is_string($password)||$password==='')return ['ok'=>false,'error'=>'Enter your current administrator password to continue.'];
    $stmt=$connection->prepare("SELECT password FROM users WHERE id=? AND is_active=1 LIMIT 1");
    if(!$stmt)return ['ok'=>false,'error'=>'Unable to verify administrator password: '.$connection->error];
    $userId=(int)($_SESSION['uid']??0);
    $stmt->bind_param('i',$userId);
    if(!$stmt->execute()){$error=$stmt->error;$stmt->close();return ['ok'=>false,'error'=>'Unable to verify administrator password: '.$error];}
    $row=$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return ['ok'=>$row&&password_verify($password,$row['password']),'error'=>'Administrator password is incorrect.'];
}
function requireReportsAccess() {
    requireLogin();
    if(!isAdmin()&&!isChiefOfHospital()){header('Location: '.root().'login.php');exit;}
    $account=db()->prepare("SELECT id FROM users WHERE id=? AND email=? AND role=? AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$account)die('Unable to verify report access: '.clean(db()->error));
    $uid=(int)($_SESSION['uid']??0);
    $email=strtolower((string)($_SESSION['email']??''));
    $currentRole=(string)role();
    $account->bind_param('iss',$uid,$email,$currentRole);
    if(!$account->execute())die('Unable to verify report access: '.clean($account->error));
    $authorized=(bool)$account->get_result()->fetch_assoc();
    $account->close();
    if(!$authorized){$_SESSION=[];session_destroy();header('Location: '.root().'login.php');exit;}
}
function requireSuperAdmin() {
    requireLogin();
    if(!isSuperAdmin()) { header('Location: '.root().'login.php'); exit; }
    $stmt=db()->prepare("SELECT id FROM users WHERE id=? AND role='superadmin' AND email=? AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$stmt) die('Unable to verify Super Admin account: '.clean(db()->error));
    $uid=(int)$_SESSION['uid'];$email=ADMIN_GMAIL;
    $stmt->bind_param('is',$uid,$email);
    if(!$stmt->execute()) die('Unable to verify Super Admin account: '.clean($stmt->error));
    $authorized=(bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$authorized){$_SESSION=[];session_destroy();header('Location: '.root().'login.php');exit;}
}

function writeAuditLog($db, $action, $tableName, $recordId = 0, $details = '', $userId = null, $ipAddress = null) {
    $uid = $userId !== null ? (int)$userId : (loggedIn() ? (int)$_SESSION['uid'] : null);
    $actorName = $uid !== null && $uid > 0 ? trim((string)($_SESSION['name'] ?? '')) : '';
    $recordId = (int)$recordId;
    $action = (string)$action;
    $tableName = (string)$tableName;
    $details = (string)$details;
    $ipAddress = $ipAddress !== null ? (string)$ipAddress : (string)($_SERVER['REMOTE_ADDR'] ?? '');
    try {
        $stmt = $db->prepare("INSERT INTO audit_log (user_id,actor_name,action,table_name,record_id,details,ip_address) VALUES (?,?,?,?,?,?,?)");
        if (!$stmt) {
            error_log('Audit logging failed: '.$db->error);
            return false;
        }
        $stmt->bind_param('isssiss', $uid, $actorName, $action, $tableName, $recordId, $details, $ipAddress);
        if (!$stmt->execute()) {
            error_log('Audit logging failed: '.$stmt->error);
            $stmt->close();
            return false;
        }
        $stmt->close();
        return true;
    } catch (mysqli_sql_exception $e) {
        error_log('Audit logging failed: '.$e->getMessage());
        return false;
    }
}

function root() {
    $s = str_replace('\\','/',$_SERVER['SCRIPT_FILENAME']);
    return strpos($s,'/api/') !== false ? '../' : '';
}

function clean($v) { return htmlspecialchars(strip_tags(trim((string)$v))); }
function triageNurseDisplayName($currentAccountName,$savedName='') {
    $currentAccountName=trim((string)$currentAccountName);
    if($currentAccountName!=='')return $currentAccountName;
    return trim((string)$savedName);
}

function queryCount($connection, $sql) {
    $result = $connection->query($sql);
    if ($result === false) {
        throw new RuntimeException('Unable to retrieve count: '.$connection->error);
    }
    if (!($result instanceof mysqli_result)) {
        throw new RuntimeException('Count query did not return a result set.');
    }
    $row = $result->fetch_assoc();
    $result->free();
    if (!isset($row['c']) || !is_numeric($row['c'])) {
        throw new RuntimeException('Count query returned an invalid result.');
    }
    return (int)$row['c'];
}

if (!function_exists('calcMEWS')) {
    function calcMEWS($sys,$hr,$rr,$tmp,$spo2=null) {
        $sys=(int)$sys;
        $hr=(int)$hr;
        $rr=(int)$rr;
        $tmp=(float)$tmp;
        $bp=0;
        if($sys>0){
            if($sys<=70)$bp=3;
            elseif($sys<=80)$bp=2;
            elseif($sys<=100)$bp=1;
            elseif($sys>=200)$bp=2;
        }
        $h=0;
        if($hr>0){
            if($hr<=40)$h=2;
            elseif($hr<=50)$h=1;
            elseif($hr<=100)$h=0;
            elseif($hr<=110)$h=1;
            elseif($hr<=129)$h=2;
            else $h=3;
        }
        $r=0;
        if($rr>0){
            if($rr<=11)$r=2;
            elseif($rr<=20)$r=0;
            elseif($rr<=24)$r=2;
            else $r=3;
        }
        $t=0;
        if($tmp>0){
            if($tmp<=35.0)$t=2;
            elseif($tmp>=38.5)$t=2;
        }
        $o=0;
        if($spo2!==null&&$spo2!==''&&is_numeric($spo2)){
            if((float)$spo2<85)$o=3;
            elseif((float)$spo2<=89)$o=2;
            elseif((float)$spo2<=92)$o=1;
        }
        return ['bp'=>$bp,'hr'=>$h,'rr'=>$r,'temp'=>$t,'spo2'=>$o,'total'=>($bp+$h+$r+$t+$o)];
    }
}

function isCriticalMewsVital($parameter,$value) {
    $value=(float)$value;
    if($parameter==='spo2')return $value<90;
    if($value<=0)return false;
    switch($parameter){
        case 'systolic_bp': return $value<90||$value>=180;
        case 'heart_rate': return $value<40||$value>=130;
        case 'respiratory_rate': return $value<12||$value>=30;
        case 'temperature': return $value<35||$value>=40;
        default: return false;
    }
}

function mewsScoreClass($score) {
    $score = (int)$score;
    return $score >= 7 ? 'me' : ($score >= 5 ? 'mu' : ($score >= 3 ? 'my' : 'mn'));
}

function mewsRiskLabel($score) {
    $score = (int)$score;
    return $score >= 7 ? 'Very High Risk' : ($score >= 5 ? 'High Risk' : ($score >= 3 ? 'Medium Risk' : 'Low Risk'));
}

function mewsScoreLabel($score) {
    $score = (int)$score;
    return $score >= 3 ? 'Elevated score – clinical review required' : 'Lower score (0–2)';
}

function bloodPressureAssessment($systolic,$diastolic) {
    $systolic=(int)$systolic;
    $diastolic=(int)$diastolic;
    if($systolic<=0||$diastolic<=0)return ['label'=>'Not recorded','level'=>''];
    if($systolic===120&&$diastolic===80)return ['label'=>'Normal','level'=>'g'];
    if($systolic>180)return ['label'=>'Severe Hypertension','level'=>'r'];
    if($systolic>=140||$diastolic>=90)return ['label'=>'Stage 2 Hypertension','level'=>'r'];
    if($systolic>=130||$diastolic>=80)return ['label'=>'Stage 1 Hypertension','level'=>'y'];
    if($systolic>=120&&$systolic<=129&&$diastolic<80)return ['label'=>'Elevated','level'=>'y'];
    if($systolic<=70||$diastolic<=40)return ['label'=>'Stage 3 Hypotension (Severe)','level'=>'r'];
    if($systolic<=80||$diastolic<=50)return ['label'=>'Stage 2 Hypotension (Moderate)','level'=>'r'];
    if($systolic<=85||$diastolic<=55)return ['label'=>'Stage 1 Hypotension (Mild)','level'=>'y'];
    if($systolic<=90||$diastolic<=60)return ['label'=>'Low','level'=>'y'];
    return ['label'=>'Normal','level'=>'g'];
}

function vitalSignAssessment($parameter,$value) {
    if($value===null||$value===''||!is_numeric($value))return ['label'=>'Not recorded','level'=>''];
    $value=(float)$value;
    if($parameter!=='spo2'&&$value<=0)return ['label'=>'Not recorded','level'=>''];
    switch($parameter){
        case 'systolic_bp':
            if($value<=70)return ['label'=>'Stage 3 Hypotension (Severe)','level'=>'r'];
            if($value<=80)return ['label'=>'Stage 2 Hypotension (Moderate)','level'=>'r'];
            if($value<=85)return ['label'=>'Stage 1 Hypotension (Mild)','level'=>'y'];
            if($value<=90)return ['label'=>'Low','level'=>'y'];
            if($value<=119)return ['label'=>'Normal','level'=>'g'];
            if($value<=129)return ['label'=>'Elevated','level'=>'y'];
            if($value<=139)return ['label'=>'Stage 1 Hypertension','level'=>'y'];
            if($value<=180)return ['label'=>'Stage 2 Hypertension','level'=>'r'];
            return ['label'=>'Severe Hypertension','level'=>'r'];
        case 'heart_rate':
            if($value<=40)return ['label'=>'Bradycardia','level'=>'r'];
            if($value<60)return ['label'=>'Low','level'=>$value<=40?'r':'y'];
            if($value<=100)return ['label'=>'Normal','level'=>'g'];
            return ['label'=>'Tachycardia','level'=>$value>=130?'r':'y'];
        case 'temperature':
            if($value<28.0)return ['label'=>'Severe Hypothermia','level'=>'r'];
            if($value<32.0)return ['label'=>'Moderate Hypothermia','level'=>'r'];
            if($value<=35.0)return ['label'=>'Mild Hypothermia','level'=>'y'];
            if($value<36.5)return ['label'=>'Low Temperature','level'=>'y'];
            if($value<=37.5)return ['label'=>'Normal','level'=>'g'];
            if($value<38.0)return ['label'=>'Elevated Temperature','level'=>'y'];
            if($value<=43.0)return ['label'=>'Fever / Hyperthermia','level'=>'r'];
            return ['label'=>'High Fever','level'=>'r'];
        case 'spo2':
            if($value<90)return ['label'=>'Low Blood Oxygen','level'=>'r'];
            if($value<95)return ['label'=>'Below Normal','level'=>'y'];
            if($value<=100)return ['label'=>'Normal','level'=>'g'];
            return ['label'=>'Invalid Reading','level'=>''];
        case 'respiratory_rate':
            if($value<12)return ['label'=>'Bradypnea','level'=>'y'];
            if($value<=20)return ['label'=>'Normal','level'=>'g'];
            return ['label'=>'Tachypnea','level'=>'y'];
        default:
            return ['label'=>'Not recorded','level'=>''];
    }
}

function mewsDirectionLabel($parameter,$value,$diastolic=null) {
    if ($value === null || $value === '' || !is_numeric($value)) {
        return 'Not recorded';
    }
    $value = (float)$value;
    if ($value <= 0) {
        return 'Not recorded';
    }
    switch ($parameter) {
        case 'systolic_bp':
            $assessment=bloodPressureAssessment($value,(int)$diastolic);
            if(stripos($assessment['label'],'Hypotension')!==false||$assessment['label']==='Low')return 'Low';
            if(stripos($assessment['label'],'Hypertension')!==false||$assessment['label']==='Elevated')return 'High';
            return $assessment['label']==='Not recorded'?'Not recorded':'Normal';
        case 'heart_rate':
            if ($value < 60) return 'Low';
            if ($value > 100) return 'High';
            return 'Normal';
        case 'respiratory_rate':
            if ($value < 12) return 'Low';
            if ($value > 20) return 'High';
            return 'Normal';
        case 'temperature':
            if ($value < 36.5) return 'Low';
            if ($value > 37.5) return 'High';
            return 'Normal';
        case 'spo2':
            if ($value < 95) return 'Low';
            return 'Normal';
        default:
            return 'Not recorded';
    }
}

function vitalAssessmentColor($level) {
    if($level==='r')return 'var(--red2)';
    if($level==='y')return 'var(--orange2)';
    if($level==='g')return 'var(--green2)';
    return 'var(--t2)';
}

function vitalSignCardClass($level) {
    if($level==='r')return 'vr';
    if($level==='y')return 'vy';
    if($level==='g')return 'vg';
    return '';
}

function oxygenSaturationAssessment($spo2) {
    if ($spo2 === null || $spo2 === '' || !is_numeric($spo2)) {
        return ['level'=>'unknown','status'=>'Not recorded','message'=>'SpO₂ was not recorded.'];
    }
    $value = (int)$spo2;
    if ($value < 90) {
        return ['level'=>'critical','status'=>'Low Blood Oxygen','message'=>'SpO₂ is below 90%; review the reading and promptly reassess the patient.'];
    }
    if ($value < 95) {
        return ['level'=>'low','status'=>'Below Normal','message'=>'SpO₂ is 90–94%; review the reading and reassess the patient.'];
    }
    if ($value <= 100) {
        return ['level'=>'normal','status'=>'Normal','message'=>'SpO₂ is 95–100%.'];
    }
    return ['level'=>'unknown','status'=>'Invalid Reading','message'=>'SpO₂ is above the valid measurement range; verify the reading.'];
}

if (!function_exists('validateVitalSigns')) {
    function validateVitalSigns($data, $requireAll = true) {
        $ranges = [
            'bp_systolic' => [BP_SYSTOLIC_MIN, BP_SYSTOLIC_MAX, 'Please enter a valid Blood Pressure.'],
            'bp_diastolic' => [BP_DIASTOLIC_MIN, BP_DIASTOLIC_MAX, 'Please enter a valid Blood Pressure.'],
            'heart_rate' => [HEART_RATE_MIN, HEART_RATE_MAX, 'Heart Rate is out of valid range.'],
            'respiratory_rate' => [RESPIRATORY_RATE_MIN, RESPIRATORY_RATE_MAX, 'Respiratory Rate is out of valid range.'],
            'temperature' => [TEMPERATURE_MIN, TEMPERATURE_MAX, 'Temperature entered is invalid.'],
            'spo2' => [SPO2_MIN, SPO2_MAX, 'SpO2 is out of valid range.']
        ];
        foreach ($ranges as $field => [$min, $max, $message]) {
            $value = $data[$field] ?? '';
            if ($value === '' || $value === null) {
                if ($requireAll) return $message;
                continue;
            }
            if (!is_numeric($value) || (float)$value < $min || (float)$value > $max) return $message;
            if ($requireAll && $field==='spo2' && (float)$value===0.0) return 'SpO₂ must be greater than 0% for a completed triage assessment.';
            if (in_array($field, ['bp_systolic','bp_diastolic','heart_rate','respiratory_rate','spo2'], true)
                && floor((float)$value) !== (float)$value) {
                return 'Blood pressure, heart rate, respiratory rate, and SpO₂ must be entered as whole numbers.';
            }
        }
        $systolic = $data['bp_systolic'] ?? '';
        $diastolic = $data['bp_diastolic'] ?? '';
        if ($systolic !== '' && $systolic !== null && $diastolic !== '' && $diastolic !== null
            && is_numeric($systolic) && is_numeric($diastolic) && (float)$systolic <= (float)$diastolic) {
            return 'Systolic blood pressure must be higher than diastolic blood pressure.';
        }
        foreach ([
            'weight'=>[WEIGHT_MIN,WEIGHT_MAX,'Weight must be between '.WEIGHT_MIN.' and '.WEIGHT_MAX.' kg.'],
            'height'=>[HEIGHT_MIN,HEIGHT_MAX,'Height must be between '.HEIGHT_MIN.' and '.HEIGHT_MAX.' cm.']
        ] as $field=>[$min,$max,$message]) {
            $value=$data[$field]??'';
            if ($value===''||$value===null) continue;
            if (!is_numeric($value)||(float)$value<$min||(float)$value>$max) return $message;
        }
        return null;
    }
}

if (!function_exists('recommendDepartment')) {
    function hospitalDepartments($connection,$includeInactive=false) {
        $builtinDepartments=['OPD','ER','OR','IM','GS','PEDIA','OB/GYN','ORTHO','ENT','DR'];
        $builtinStates=[];
        $customDepartments=[];
        $result=$connection->query('SELECT department_name,department_code,is_builtin,is_active FROM custom_departments ORDER BY department_name');
        if(!$result)die('Unable to load department list: '.clean($connection->error));
        while($row=$result->fetch_assoc()){
            $department=trim((string)$row['department_name']);
            if((int)$row['is_builtin']===1){
                $code=strtoupper(trim((string)($row['department_code']??'')));
                if(in_array($code,$builtinDepartments,true))$builtinStates[$code]=(int)$row['is_active']===1;
            }elseif($department!==''){
                $customDepartments[]=['name'=>$department,'is_active'=>(int)$row['is_active']===1];
            }
        }
        $result->free();
        $departments=[];
        foreach($builtinDepartments as $builtinDepartment){
            if($includeInactive||!array_key_exists($builtinDepartment,$builtinStates)||$builtinStates[$builtinDepartment]){
                $departments[]=$builtinDepartment;
            }
        }
        foreach($customDepartments as $customDepartment){
            if(!$includeInactive&&!$customDepartment['is_active'])continue;
            $matchesExisting=false;
            foreach($departments as $existingDepartment){
                if(strcasecmp($existingDepartment,$customDepartment['name'])===0){$matchesExisting=true;break;}
            }
            if(!$matchesExisting)$departments[]=$customDepartment['name'];
        }
        return $departments;
    }
    function isOutpatientDepartment($department) {
        return strtoupper(trim((string)$department))==='OPD';
    }
    function isEmergencyDepartment($department) {
        return strtoupper(trim((string)$department))==='ER';
    }
    function hospitalDepartmentName($department) {
        $department=trim((string)$department);
        $names=[
            'OPD'=>'Outpatient Department',
            'ER'=>'Emergency Room',
            'OR'=>'Operating Room',
            'IM'=>'Internal Medicine',
            'GS'=>'General Surgery',
            'PEDIA'=>'Pediatrics',
            'OB/GYN'=>'Obstetrics and Gynecology',
            'ORTHO'=>'Orthopedics',
            'ENT'=>'Ear, Nose, and Throat',
            'DR'=>'Delivery Room'
        ];
        $code=strtoupper($department);
        if(!isset($names[$code]))return $department;
        static $displayNames=[];
        if(!array_key_exists($code,$displayNames)){
            $connection=db();
            $stmt=$connection->prepare('SELECT display_name FROM custom_departments WHERE department_code=? AND is_builtin=1 LIMIT 1');
            if(!$stmt)die('Unable to load department display name: '.clean($connection->error));
            $stmt->bind_param('s',$code);
            if(!$stmt->execute())die('Unable to load department display name: '.clean($stmt->error));
            $row=$stmt->get_result()->fetch_assoc();
            $stmt->close();
            $displayNames[$code]=trim((string)($row['display_name']??''))?:$names[$code];
        }
        return $displayNames[$code].' ('.$code.')';
    }
    function ensureTriageReferralSchema($connection) {
        $sql="CREATE TABLE IF NOT EXISTS triage_referrals (
            id INT AUTO_INCREMENT PRIMARY KEY,
            triage_id INT NOT NULL,
            from_department VARCHAR(80) NOT NULL,
            to_department VARCHAR(80) NOT NULL,
            from_doctor_id INT DEFAULT NULL,
            to_doctor_id INT DEFAULT NULL,
            referred_by INT DEFAULT NULL,
            reason TEXT NOT NULL,
            referred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_triage_referrals_record (triage_id,referred_at),
            CONSTRAINT fk_triage_referrals_record FOREIGN KEY (triage_id) REFERENCES triage_records(id) ON DELETE CASCADE,
            CONSTRAINT fk_triage_referrals_from_doctor FOREIGN KEY (from_doctor_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_triage_referrals_to_doctor FOREIGN KEY (to_doctor_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_triage_referrals_actor FOREIGN KEY (referred_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        if(!$connection->query($sql))throw new RuntimeException('Unable to prepare patient referral history: '.$connection->error);
    }

    function detectSymptomCategory($complaint, $notes) {
        $text = strtolower(trim((string)$complaint).' '.trim((string)$notes));
        $categories = [
            'Neurological symptoms' => ['headache','migraine','dizz','vertigo','seizure','stroke','numb','weakness','faint'],
            'Respiratory symptoms' => ['cough','cold','asthma','shortness of breath','sob','breathing','wheez','sputum','lung'],
            'Cardiovascular symptoms' => ['chest pain','palpitation','heart','hypertens','blood pressure'],
            'Gastrointestinal symptoms' => ['stomach','abdomen','abdom','belly','vomit','diarrhea','constip','nausea'],
            'Infectious symptoms' => ['fever','flu','chill','infect','dengue','covid'],
            'Pregnancy or labor symptoms' => ['pregnan','labor','labour','contraction','delivery','obstetric','gynec'],
            'ENT symptoms' => ['ear pain','earache','hearing loss','ear discharge','nosebleed','epistaxis','throat','tonsil','sinus','vertigo','dizziness','swallowing'],
            'Musculoskeletal symptoms' => ['fracture','broken bone','sprain','dislocation','joint pain','back pain','bone','muscle pain'],
            'Surgical symptoms' => ['surgery','operative','operation','appendicitis','hernia','gallbladder','open wound','burn']
        ];
        foreach ($categories as $category=>$keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($text, $keyword) !== false) return $category;
            }
        }
        return 'General symptoms';
    }

    function recommendDepartment($complaint, $notes, $classification, $spo2 = 0, $age = null, $sex = null) {
        $symptomCategory = detectSymptomCategory($complaint, $notes);
        if ($classification === 'EMERGENCY' || ($spo2 > 0 && $spo2 < 90)) {
            return ['department'=>'ER', 'category'=>$symptomCategory, 'reason'=>'Patient is classified as an emergency and requires immediate Emergency Room assessment.'];
        }
        $text = strtolower(trim((string)$complaint).' '.trim((string)$notes));
        $erSymptoms=[
            'chest pain','crushing chest pain','cardiac arrest','difficulty breathing',
            'severe breathing','not breathing','unresponsive','unconscious','stroke',
            'slurred speech','facial droop','seizure','convulsion','major trauma',
            'severe bleeding','massive bleeding','active labor','anaphylaxis','choking'
        ];
        foreach($erSymptoms as $keyword){
            if(str_contains($text,$keyword)){
                return ['department'=>'ER','category'=>$symptomCategory,'reason'=>'The complaint contains an Emergency/ER red flag: '.$keyword.'.'];
            }
        }
        if (is_numeric($age) && (int)$age < 18) {
            return ['department'=>'PEDIA', 'category'=>$symptomCategory, 'reason'=>'Patient is under 18 and should be assessed by Pediatrics.'];
        }
        $isFemale = is_string($sex) && strcasecmp($sex, 'Female') === 0;
        $rules = [
            'OR' => ['schedule surgery','scheduled surgery','for surgery','operation schedule','operative procedure','pre-operative','preoperative'],
            'DR' => $isFemale ? ['labor pain','labour pain','in labor','in labour','laboring','labouring','contraction','delivery','giving birth'] : [],
            'OB/GYN' => $isFemale ? ['pregnan','menstrual','vaginal bleeding','gynec','prenatal','antenatal'] : [],
            'ORTHO' => ['fracture','broken bone','sprain','dislocation','orthopedic','orthopaedic'],
            'ENT' => ['ear pain','earache','hearing loss','ear discharge','nosebleed','epistaxis','tonsil','tonsillitis','sinus','sore throat','throat pain','swallowing difficulty','dizziness','vertigo'],
            'GS' => ['surgery','surgical','appendicitis','hernia','gallbladder'],
            'IM' => ['diabetes','hypertension','asthma','kidney disease','renal','heart disease','palpitations','chest pain','infection','fever','cough','pneumonia','blood pressure','thyroid'],
            'OPD' => []
        ];
        foreach ($rules as $department=>$keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($text, $keyword) !== false) {
                    return ['department'=>$department, 'category'=>$symptomCategory, 'reason'=>'Detected '.$symptomCategory.'; complaint and history match the recommended hospital service.'];
                }
            }
        }
        $queueDescription = $classification === 'URGENT'
            ? 'Patient is urgent and should receive priority consultation.'
            : 'Patient is non-urgent and may proceed to outpatient consultation.';
        return ['department'=>'OPD', 'category'=>$symptomCategory, 'reason'=>'Detected '.$symptomCategory.'; '.$queueDescription];
    }

    function validateGcsAssessment($data, $requireComplete = true) {
        $gcsOptions = [
            'gcs_eye' => ['4','3','2','1'],
            'gcs_verbal' => ['5','4','3','2','1'],
            'gcs_motor' => ['6','5','4','3','2','1']
        ];
        if ($requireComplete) {
            $hasAnyResponse=false;
            foreach(array_keys($gcsOptions) as $field){
                if((string)($data[$field]??'')!==''){$hasAnyResponse=true;break;}
            }
            if(!$hasAnyResponse)return null;
        }
        foreach ($gcsOptions as $field=>$allowedValues) {
            $value = (string)($data[$field] ?? '');
            if (!$requireComplete && $value === '') {
                continue;
            }
            if (!in_array($value, $allowedValues, true)) {
                return 'Select a valid scored response for each GCS component assessed.';
            }
        }
        return null;
    }

    function validateDecisionSupportAssessment($data) {
        $gcsError = validateGcsAssessment($data);
        if ($gcsError) return $gcsError;
        if (isset($data['duration_value']) && $data['duration_value'] !== '') {
            $duration=filter_var($data['duration_value'],FILTER_VALIDATE_INT);
            if($duration===false||$duration<1||$duration>365){
                return 'Duration must be a whole number from 1 to 365.';
            }
            if(!in_array(strtolower(trim((string)($data['duration_unit'] ?? ''))),['hours','days','weeks','months'],true)){
                return 'Select a valid duration unit.';
            }
        }
        if(isset($data['onset_type'])&&$data['onset_type']!==''&&!in_array(strtolower(trim((string)$data['onset_type'])),['sudden','gradual','continuous','intermittent'],true)){
            return 'Select a valid onset type.';
        }
        if (isset($data['dss_override']) && $data['dss_override'] !== '') {
            $override = filter_var($data['dss_override'], FILTER_VALIDATE_INT);
            if ($override === false || !in_array($override, [1,2,3,4,5], true)) {
                return 'Select a valid DSS final classification.';
            }
            if (trim((string)($data['dss_override_reason'] ?? '')) === '') {
                return 'Enter a reason for changing the DSS category.';
            }
        }
        return null;
    }

    function assessGlasgowComaScale($data) {
        $components = [
            'gcs_eye' => ['label'=>'Eye','score'=>(int)($data['gcs_eye'] ?? 0)],
            'gcs_verbal' => ['label'=>'Verbal','score'=>(int)($data['gcs_verbal'] ?? 0)],
            'gcs_motor' => ['label'=>'Motor','score'=>(int)($data['gcs_motor'] ?? 0)]
        ];
        $scores = [];
        $allScored = true;
        foreach ($components as $field=>$component) {
            $value = (string)($data[$field] ?? '');
            if ($value !== '' && ctype_digit($value)) {
                $scores[$field] = (int)$value;
            } else {
                $scores[$field] = null;
                $allScored = false;
            }
        }
        $total = $allScored
            ? $scores['gcs_eye'] + $scores['gcs_verbal'] + $scores['gcs_motor']
            : null;
        if ($total !== null) {
            $status = 'GCS '.$total.'/15 (E'.$scores['gcs_eye'].' V'.$scores['gcs_verbal'].' M'.$scores['gcs_motor'].')';
        } else {
            $status = 'Not recorded.';
        }
        return [
            'eye'=>$scores['gcs_eye'],
            'verbal'=>$scores['gcs_verbal'],
            'motor'=>$scores['gcs_motor'],
            'total'=>$total,
            'untestable'=>[],
            'untestable_text'=>'',
            'status'=>$status
        ];
    }

    function obstetricTriageRisk($data) {
        $text=strtolower(trim(
            (string)($data['primary_complaint'] ?? '').' '.
            (string)($data['additional_notes'] ?? '')
        ));
        $pregnant=str_contains($text,'pregnan') || str_contains($text,'obstet')
            || str_contains($text,'antenatal') || str_contains($text,'prenatal');
        $duration=(int)($data['duration_value'] ?? 0);
        $unit=strtolower(trim((string)($data['duration_unit'] ?? '')));
        $gestationMonths=$duration;
        if($unit==='weeks'||$unit==='week')$gestationMonths=(int)ceil($duration/4.345);
        elseif($unit==='days'||$unit==='day')$gestationMonths=(int)ceil($duration/30.437);
        if(!$pregnant&&$gestationMonths>0&&str_contains($text,'month'))$pregnant=true;

        $immediateKeywords=[
            'bleeding','vaginal bleeding','severe abdominal pain','severe headache',
            'seizure','convulsion','difficulty breathing','shortness of breath',
            'chest pain','reduced fetal movement','no fetal movement','water broke',
            'waters broke','active labor','in labor','contraction'
        ];
        foreach($immediateKeywords as $keyword){
            if(!$pregnant)continue;
            if(str_contains($text,$keyword))return ['pregnant'=>$pregnant,'level'=>1,'reason'=>'Pregnancy with obstetric red flags: '.$keyword.'; immediate obstetric/ER assessment is required.'];
        }

        $pregnancySystolic=(int)($data['bp_systolic'] ?? 0);
        $pregnancyDiastolic=(int)($data['bp_diastolic'] ?? 0);
        $pregnancySpo2=(int)($data['spo2'] ?? 0);
        if($pregnant&&(
            ($pregnancySystolic>=140||$pregnancyDiastolic>=90)
            ||($pregnancySpo2>0&&$pregnancySpo2<95)
        )) {
            $findings=[];
            if($pregnancySystolic>=140||$pregnancyDiastolic>=90)$findings[]='hypertension';
            if($pregnancySpo2>0&&$pregnancySpo2<95)$findings[]='low SpO₂';
            return ['pregnant'=>true,'level'=>1,'reason'=>'Pregnant patient with '.implode(', ', $findings).'; immediate obstetric/ER assessment is required.'];
        }

        if($pregnant&&$gestationMonths>=7){
            return ['pregnant'=>true,'level'=>2,'reason'=>'Late pregnancy ('.$gestationMonths.' months gestation) requires priority obstetric assessment.'];
        }
        if($pregnant){
            return ['pregnant'=>true,'level'=>3,'reason'=>'Pregnancy requires obstetric review and priority clinical assessment.'];
        }
        return ['pregnant'=>false,'level'=>null,'reason'=>''];
    }

    function symptomTimelineRisk($data) {
        $value=(int)($data['duration_value'] ?? 0);
        $unit=strtolower(trim((string)($data['duration_unit'] ?? '')));
        $hours=$value;
        if($unit==='days'||$unit==='day')$hours=$value*24;
        elseif($unit==='weeks'||$unit==='week')$hours=$value*168;
        elseif($unit==='months'||$unit==='month')$hours=$value*730;

        $onset=strtolower(trim((string)($data['onset_type'] ?? '')));
        $text=strtolower(trim(
            (string)($data['primary_complaint'] ?? '').' '.
            (string)($data['additional_notes'] ?? '')
        ));
        $redFlags=[
            'chest pain','stroke','slurred speech','facial droop','severe headache',
            'difficulty breathing','shortness of breath','severe bleeding','bleeding',
            'unresponsive','unconscious','seizure','convulsion','major trauma',
            'head injury','labor','contraction','active labor','anaphylaxis','choking'
        ];
        foreach($redFlags as $flag){
            if(str_contains($text,$flag)&&($onset==='sudden'||$hours>0&&$hours<=24)){
                return ['level'=>1,'reason'=>'The '.$flag.' is reported with '.$onset.' onset or an acute course of '.$value.' '.$unit.'; immediate reassessment is required.'];
            }
        }
        if($hours>=672){
            return ['level'=>5,'reason'=>'The complaint has lasted '.$value.' '.$unit.'; review for stable Non-Urgent outpatient care unless new red flags are present.'];
        }
        return ['level'=>null,'reason'=>''];
    }

    function hospitalTriageRisk($data) {
        $text=strtolower(trim(
            (string)($data['primary_complaint'] ?? '').' '.
            (string)($data['additional_notes'] ?? '')
        ));
        $systolic=(int)($data['bp_systolic'] ?? 0);
        $diastolic=(int)($data['bp_diastolic'] ?? 0);
        $heartRate=(int)($data['heart_rate'] ?? 0);
        $respiratoryRate=(int)($data['respiratory_rate'] ?? 0);
        $temperature=(float)($data['temperature'] ?? 0);
        $spo2=(int)($data['spo2'] ?? 0);
        $emergencyKeywords=[
            'cardiac arrest','not breathing','no breathing','unresponsive','unconscious',
            'anaphylaxis','severe allergic reaction','cyanosis','blue lips',
            'active seizure','status epilepticus','stroke','facial droop','slurred speech',
            'sudden weakness','chest pain','crushing chest pain','massive bleeding',
            'severe hemorrhage','head injury','major trauma','drowning',
            'difficulty breathing','severe asthma','choking'
        ];
        foreach($emergencyKeywords as $keyword){
            if(str_contains($text,$keyword)){
                return ['level'=>1,'reason'=>'Immediate clinical red flag: '.$keyword.'; Emergency/ER assessment is required.'];
            }
        }

        $emergency=false;
        $findings=[];
        if($spo2>0&&$spo2<90){$emergency=true;$findings[]='SpO₂ '.$spo2.'%';}
        if($systolic>0&&$systolic<=70||$diastolic>0&&$diastolic<=40){$emergency=true;$findings[]='severe hypotension '.$systolic.'/'.$diastolic.' mmHg';}
        if($systolic>=180||$diastolic>=120){$emergency=true;$findings[]='severe hypertension '.$systolic.'/'.$diastolic.' mmHg';}
        if($heartRate>0&&($heartRate<40||$heartRate>=130)){$emergency=true;$findings[]='critical heart rate '.$heartRate.' bpm';}
        if($respiratoryRate>0&&($respiratoryRate<8||$respiratoryRate>=30)){$emergency=true;$findings[]='critical respiratory rate '.$respiratoryRate.'/min';}
        if($temperature>0&&($temperature<33||$temperature>=40)){$emergency=true;$findings[]='critical temperature '.$temperature.' °C';}
        if($emergency){
            return ['level'=>1,'reason'=>'Immediate vital-sign red flags: '.implode(', ', $findings).'; reassess and escalate under hospital protocol.'];
        }

        $emergentKeywords=[
            'severe headache','severe abdominal pain','abdominal pain','high fever',
            'altered mental status','confusion','fainting','syncope','severe weakness',
            'vomiting blood','blood in stool','melena','black stool','dehydration',
            'asthma attack','asthma','fracture','open wound','burn','poisoning','overdose'
        ];
        foreach($emergentKeywords as $keyword){
            if(str_contains($text,$keyword)){
                return ['level'=>2,'reason'=>'High-risk presentation: '.$keyword.'; Emergent assessment and direct clinical review are required.'];
            }
        }

        if($temperature>38||($heartRate>100&&$heartRate<130)||($respiratoryRate>20&&$respiratoryRate<30)){
            return ['level'=>3,'reason'=>'Abnormal fever or vital-sign pattern requires Urgent reassessment.'];
        }
        if(str_contains($text,'fever')||str_contains($text,'cough')||str_contains($text,'vomit')||str_contains($text,'diarrhea')){
            return ['level'=>4,'reason'=>'Symptomatic presentation requires Semi-Urgent/priority OPD review.'];
        }
        return ['level'=>null,'reason'=>''];
    }

    function simplifyDecisionSupportReasons($reasons) {
        if(!is_array($reasons))return [];
        $simplified=[];
        $spo2Index=null;
        $spo2Priority=0;

        foreach($reasons as $reason){
            if(!is_string($reason))continue;
            $reason=trim($reason);
            if($reason==='')continue;
            if(stripos($reason,'Elevated five-parameter MEWS score')===0)continue;

            $spo2Reason=null;
            $currentSpo2Priority=0;
            if(preg_match('/^Critical (?:SpO₂|SpO2) reading \((\d+)\)/u',$reason,$matches)){
                $spo2Reason='SpO₂ '.$matches[1].'%: critical.';
                $currentSpo2Priority=3;
            }elseif(preg_match('/^Immediate vital-sign red flags: (?:SpO₂|SpO2) (\d+)%;\s*(?:reassess|immediate)/u',$reason,$matches)){
                $spo2Reason='SpO₂ '.$matches[1].'%: critical.';
                $currentSpo2Priority=3;
            }elseif(preg_match('/^(?:SpO₂|SpO2) is (below \d+%|\d+[–-]\d+%)/u',$reason,$matches)){
                $range=$matches[1];
                $rangeKey=str_replace('–','-',$range);
                $status=[
                    'below 85%'=>'severe hypoxemia',
                    '85-89%'=>'moderate hypoxemia',
                    '90-91%'=>'hypoxemia',
                    '92-93%'=>'low oxygen saturation',
                    '94-95%'=>'slightly low'
                ][$rangeKey]??'abnormal';
                $spo2Reason='SpO₂ '.$range.': '.$status.'.';
                $currentSpo2Priority=2;
            }elseif(preg_match('/^(?:SpO₂|SpO2) is ([^(;]+)/u',$reason,$matches)){
                $spo2Reason='SpO₂: '.trim($matches[1]).'.';
                $currentSpo2Priority=1;
            }
            if($spo2Reason!==null){
                if($spo2Index===null){
                    $spo2Index=count($simplified);
                    $simplified[]='';
                }
                if($currentSpo2Priority>$spo2Priority){
                    $simplified[$spo2Index]=$spo2Reason;
                    $spo2Priority=$currentSpo2Priority;
                }
                continue;
            }

            if(preg_match('/^(Systolic blood pressure|Heart rate|Respiratory rate|Temperature) is ([^;(]+)/i',$reason,$matches)){
                $reason=$matches[1].': '.trim($matches[2]).'.';
            }elseif(preg_match('/^Critical (Systolic blood pressure|Heart rate|Respiratory rate|Temperature) reading \(([^)]+)\)/i',$reason,$matches)){
                $reason='Critical '.$matches[1].' ('.$matches[2].').';
            }else{
                $reason=preg_replace('/;\s*(?:review|reassess|clinical review|immediate reassessment|priority reassessment|urgent reassessment).*$/iu','.',$reason);
                if(stripos($reason,'No automatic category is supported by the recorded findings')===0){
                    $reason='No automatic category supported; nurse review required.';
                }
            }
            $reason=trim(preg_replace('/\s+/u',' ',$reason));
            if($reason!=='')$simplified[]=$reason;
        }

        $result=[];
        foreach($simplified as $reason){
            if($reason!=='')$result[]=$reason;
        }
        return array_values(array_unique($result));
    }

    function classifyDecisionSupport($data, $mewsTotal = null, $categoryOverride = null) {
        $spo2Value=$data['spo2']??null;
        $spo2=!empty($data['is_unidentified'])&&(int)$spo2Value===0
            ?null
            :($spo2Value!==null&&$spo2Value!==''&&is_numeric($spo2Value)?(int)$spo2Value:null);
        $mews = calcMEWS(
            $data['bp_systolic'] ?? 0,
            $data['heart_rate'] ?? 0,
            $data['respiratory_rate'] ?? 0,
            $data['temperature'] ?? 0,
            $spo2
        );
        if ($mewsTotal === null) {
            $mewsTotal = (int)$mews['total'];
        }

        $gcs = assessGlasgowComaScale($data);
        $oxygenAssessment = oxygenSaturationAssessment($spo2);
        $reasons=[];
        $candidates=[];
        $criticalVitals=[];
        $vitalAssessments=[];
        foreach ([
            'Systolic blood pressure'=>['key'=>'systolic_bp','score'=>$mews['bp'],'value'=>(int)($data['bp_systolic'] ?? 0)],
            'Heart rate'=>['key'=>'heart_rate','score'=>$mews['hr'],'value'=>(int)($data['heart_rate'] ?? 0)],
            'Respiratory rate'=>['key'=>'respiratory_rate','score'=>$mews['rr'],'value'=>(int)($data['respiratory_rate'] ?? 0)],
            'Temperature'=>['key'=>'temperature','score'=>$mews['temp'],'value'=>(float)($data['temperature'] ?? 0)],
            'SpO₂'=>['key'=>'spo2','score'=>$mews['spo2'],'value'=>(int)($data['spo2'] ?? 0)]
        ] as $label=>$vital) {
            $assessmentValue=$vital['key']==='spo2'?$spo2:$vital['value'];
            $assessment=$vital['key']==='systolic_bp'
                ?bloodPressureAssessment($vital['value'],(int)($data['bp_diastolic']??0))
                :vitalSignAssessment($vital['key'],$assessmentValue);
            $vitalAssessments[$vital['key']]=$assessment;
            if ($vital['key']==='spo2' ? $spo2!==null : $vital['value'] > 0) {
                $critical = isCriticalMewsVital($vital['key'],$vital['value']);
                if ($critical) {
                    $criticalVitals[]=$label;
                    $reasons[]='Critical '.$label.' reading ('.$vital['value'].'); immediate reassessment and escalation under hospital protocol are recommended.';
                } elseif ($assessment['level']==='y' || $assessment['level']==='r') {
                    $reasons[]=$label.' is '.$assessment['label'].' (MEWS score '.$vital['score'].'); review the reading and patient.';
                }
            }
        }
        $systolic=(int)($data['bp_systolic']??0);
        $diastolic=(int)($data['bp_diastolic']??0);
        if (($systolic>=120||$diastolic>=80)&&!($systolic===120&&$diastolic===80)) {
            $reasons[]='Blood pressure is outside the normal range; review the reading and the patient.';
        }
        if($gcs['total']!==null&&$gcs['total']<9){$candidates[]=1;$reasons[]='GCS is below 9';}
        elseif($gcs['total']!==null&&$gcs['total']<=12){$candidates[]=2;$reasons[]='GCS is 9 to 12';}
        if($mewsTotal>=3){$reasons[]='Elevated five-parameter MEWS score ('.$mewsTotal.'); clinical review is required, but MEWS alone does not determine classification.';}
        if($spo2!==null&&$spo2<90){$candidates[]=1;$reasons[]=$oxygenAssessment['message'];}
        elseif($spo2!==null&&$spo2<93){$reasons[]=$oxygenAssessment['message'];}
        $obstetricRisk=obstetricTriageRisk($data);
        if($obstetricRisk['level']!==null){
            $candidates[]=$obstetricRisk['level'];
            $reasons[]=$obstetricRisk['reason'];
        }
        $hospitalRisk=hospitalTriageRisk($data);
        if($hospitalRisk['level']!==null){
            $candidates[]=$hospitalRisk['level'];
            $reasons[]=$hospitalRisk['reason'];
        }
        $timelineRisk=symptomTimelineRisk($data);
        if($timelineRisk['level']!==null){
            $candidates[]=$timelineRisk['level'];
            $reasons[]=$timelineRisk['reason'];
        }
        $recommendedCategory=$candidates
            ?min($candidates)
            :($mewsTotal<=2?5:null);
        $category=$recommendedCategory;
        $needsReview=$recommendedCategory===null;
        if($needsReview){
            $reasons[]='MEWS is elevated without a specific Emergency or Urgent trigger; nurse review is required to determine classification.';
        }
        if ($categoryOverride !== null && $categoryOverride !== '') {
            $categoryOverride = (int)$categoryOverride;
            $category = $categoryOverride;
            $reasons[] = 'Nurse-selected final DSS category: '.$categoryOverride.' — '.trim((string)($data['dss_override_reason']??''));
        }
        $acuityByCategory=[1=>'Immediate / Resuscitation',2=>'Emergent',3=>'Urgent',4=>'Semi-Urgent / Acute',5=>'Non-Urgent'];
        $responseByCategory=[1=>0,2=>10,3=>30,4=>60,5=>120];
        $acuity=$category===null?'Nurse Review Required':$acuityByCategory[$category];
        $alert=$category===null?'NURSE_REVIEW':($category<=2?'ER NOW':($category<=4?'PRIORITY_QUEUED':'NONE'));
        $classification=$category===null?'REVIEW':($category<=2?'EMERGENCY':($category<=4?'URGENT':'OPD'));
        $department = recommendDepartment(
            $data['primary_complaint'] ?? '',
            $data['additional_notes'] ?? '',
            $classification,
            $spo2??0,
            $data['age'] ?? null,
            $data['sex'] ?? null
        );

        return [
            'category'=>$category,
            'recommended_category'=>$recommendedCategory,
            'acuity'=>$acuity,
            'classification'=>$classification,
            'department'=>$department['department'],
            'department_reason'=>$department['reason'],
            'alert'=>$alert,
            'mews_total'=>$mewsTotal,
            'vital_assessments'=>$vitalAssessments,
            'spo2_assessment'=>$oxygenAssessment,
            'critical_vitals'=>$criticalVitals,
            'gcs_status'=>$gcs['status'],
            'gcs_eye'=>$gcs['eye'],
            'gcs_verbal'=>$gcs['verbal'],
            'gcs_motor'=>$gcs['motor'],
            'gcs_total'=>$gcs['total'],
            'gcs_untestable'=>$gcs['untestable_text'],
            'abcd_status'=>'Not calculated: ABCD findings require direct clinical observation.',
            'requires_review'=>$needsReview||$category===null,
            'response_minutes'=>$category===null?null:$responseByCategory[$category],
            'priority_score'=>$category===null?0:triagePriorityScore($category, $mewsTotal),
            'reasons'=>simplifyDecisionSupportReasons($reasons)
        ];
    }
}

function triagePriorityScore($category, $mewsTotal) {
    if ($category === null) return 0;
    $category = max(1, min(5, (int)$category));
    $mewsTotal = max(0, min(99, (int)$mewsTotal));
    return ((6-$category)*100)+$mewsTotal;
}

// ── CSRF Protection ─────────────────────────────────────────
function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCSRFToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . generateCSRFToken() . '">';
}

// ── Queue helpers ────────────────────────────────────────────
function priorityFromClass($cls) {
    return match($cls) { 'EMERGENCY'=>3, 'URGENT'=>2, default=>1 };
}

function triageClassLabel($classification) {
    return match(strtoupper((string)$classification)) {
        'EMERGENCY'=>'Emergency',
        'URGENT'=>'Urgent',
        'OPD'=>'Non-Urgent',
        default=>'Nurse review required'
    };
}

function triageCategoryLabel($category) {
    if (!is_numeric($category)) return 'Nurse review required';
    $category=(int)$category;
    if ($category>=1&&$category<=2) return 'Emergency';
    if ($category>=3&&$category<=4) return 'Urgent';
    if ($category===5) return 'Non-Urgent';
    return 'Nurse review required';
}

function addToQueue($triage_id, $cls, $is_pwd = false, $category = null, $priority_score = null) {
    if ($cls === 'EMERGENCY' || ($category !== null && (int)$category <= 2)) {
        return;
    }
    $db  = db();
    if($category!==null&&in_array((int)$category,[3,4],true)){
        $queueClass='U';
    }elseif($category!==null&&(int)$category===5){
        $queueClass='N';
    }elseif(strtoupper((string)$cls)==='URGENT'){
        $queueClass='U';
    }elseif(strtoupper((string)$cls)==='OPD'){
        $queueClass='N';
    }else{
        throw new RuntimeException('Unable to assign a queue number to an unclassified patient.');
    }
    $pri = $priority_score !== null
        ? max(0, (int)$priority_score)
        : (($category >= 1 && $category <= 5)
            ? 6 - (int)$category
            : priorityFromClass($cls));
    if ($category === null && $is_pwd && $cls !== 'EMERGENCY') {
        $pri = max($pri, 2);
    }
    $today=date('Y-m-d');
    $init=$db->prepare("INSERT INTO queue_counters (queue_day,queue_class,last_number)
        SELECT ?,?,COALESCE(MAX(queue_number),0) FROM queue WHERE queue_day=? AND queue_class=?
        ON DUPLICATE KEY UPDATE last_number=queue_counters.last_number");
    if(!$init)throw new RuntimeException('Unable to initialize queue number: '.$db->error);
    $init->bind_param('ssss',$today,$queueClass,$today,$queueClass);
    if(!$init->execute()){
        $error=$init->error;$init->close();
        throw new RuntimeException('Unable to initialize queue number: '.$error);
    }
    $init->close();

    $counter=$db->prepare("SELECT last_number FROM queue_counters WHERE queue_day=? AND queue_class=? FOR UPDATE");
    if(!$counter)throw new RuntimeException('Unable to lock queue number: '.$db->error);
    $counter->bind_param('ss',$today,$queueClass);
    if(!$counter->execute()){
        $error=$counter->error;$counter->close();
        throw new RuntimeException('Unable to lock queue number: '.$error);
    }
    $counterRow=$counter->get_result()->fetch_assoc();
    $counter->close();
    if(!$counterRow)throw new RuntimeException('Unable to read the daily queue counter.');
    $qnum=(int)$counterRow['last_number']+1;

    $advance=$db->prepare('UPDATE queue_counters SET last_number=? WHERE queue_day=? AND queue_class=?');
    if(!$advance)throw new RuntimeException('Unable to advance queue number: '.$db->error);
    $advance->bind_param('iss',$qnum,$today,$queueClass);
    if(!$advance->execute()){
        $error=$advance->error;$advance->close();
        throw new RuntimeException('Unable to advance queue number: '.$error);
    }
    $advance->close();

    $stmt = $db->prepare("INSERT INTO queue (triage_id,priority,queue_number,queue_class,queue_day,status)
        VALUES (?,?,?,?,?,'Waiting')
        ON DUPLICATE KEY UPDATE priority=VALUES(priority),queue_number=VALUES(queue_number),
            queue_class=VALUES(queue_class),queue_day=VALUES(queue_day),status='Waiting'");
    if (!$stmt) {
        throw new RuntimeException('Unable to add patient to queue: '.$db->error);
    }
    $stmt->bind_param('iiiss',$triage_id,$pri,$qnum,$queueClass,$today);
    if (!$stmt->execute()) {
        $error=$stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to add patient to queue: '.$error);
    }
    $stmt->close();
}

// ER Capacity Management
function getERCapacity() {
    $db = db();
    $t = date('Y-m-d');
    
    // Check if er_config table exists
    $tableCheck = $db->query("SHOW TABLES LIKE 'er_config'");
    if (!$tableCheck || $tableCheck->num_rows === 0) {
        // Return default capacity if table doesn't exist
        return [
            'current' => 0,
            'max' => 10,
            'percentage' => 0,
            'status' => 'normal',
            'available' => 10
        ];
    }
    
    // Count current ER patients (Emergency + Urgent with ER disposition)
    $current = (int)$db->query("SELECT COUNT(*) c FROM triage_records tr 
        WHERE DATE(tr.created_at)='$t' 
        AND tr.disposition='ER Referral' 
        AND tr.status IN ('Referred','Waiting','Called','In Progress','In Consultation')")->fetch_assoc()['c'];
    
    // Get max capacity
    $config = $db->query("SELECT max_capacity FROM er_config LIMIT 1")->fetch_assoc();
    $max = $config ? (int)$config['max_capacity'] : 10;
    
    // Update current count
    $db->query("UPDATE er_config SET current_count=$current");
    
    $percentage = $max > 0 ? ($current / $max) * 100 : 0;
    $status = 'normal';
    if ($percentage >= 100) $status = 'full';
    elseif ($percentage >= 90) $status = 'critical';
    elseif ($percentage >= 75) $status = 'warning';
    
    return [
        'current' => $current,
        'max' => $max,
        'percentage' => round($percentage, 1),
        'status' => $status,
        'available' => max(0, $max - $current)
    ];
}

function checkERCapacityAndAlert() {
    $capacity = getERCapacity();
    $alerts = [];
    
    if ($capacity['status'] === 'full') {
        $alerts[] = [
            'type' => 'danger',
            'title' => 'ER AT FULL CAPACITY',
            'message' => "ER is at {$capacity['current']}/{$capacity['max']} patients (100%). Consider hospital transfer."
        ];
    } elseif ($capacity['status'] === 'critical') {
        $alerts[] = [
            'type' => 'warning',
            'title' => 'ER NEAR CAPACITY',
            'message' => "ER is at {$capacity['current']}/{$capacity['max']} patients ({$capacity['percentage']}%). Prepare for possible transfers."
        ];
    }
    
    return ['capacity' => $capacity, 'alerts' => $alerts];
}
?>

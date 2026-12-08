<?php
require_once 'includes/config.php';
if(session_status()===PHP_SESSION_NONE)session_start();
if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'], true)){
    http_response_code(404);
    exit;
}
$configuredDb=null;
$installationCheckWarning='';
$mysqliAvailable=extension_loaded('mysqli');
if(!$mysqliAvailable){
    $installationCheckWarning='PHP MySQLi is not enabled. Enable the mysqli extension in php.ini and restart Apache before installing.';
}else{
    try{
        $configuredDb=@new mysqli(DB_HOST,DB_USER,DB_PASS,DB_NAME);
        if($configuredDb->connect_error){
            $connectionError=$configuredDb->connect_error;
            $connectionErrorCode=(int)$configuredDb->connect_errno;
            $configuredDb=null;
            if($connectionErrorCode!==1049){
                error_log('MedCon installer could not reach the saved database configuration: '.$connectionError);
                $installationCheckWarning='The saved database settings could not be reached. Confirm MySQL is running, then enter this computer’s database settings below.';
            }
        }
    }catch(mysqli_sql_exception $e){
        $configuredDb=null;
        if((int)$e->getCode()!==1049){
            error_log('MedCon installer could not reach the saved database configuration: '.$e->getMessage());
            $installationCheckWarning='The saved database settings could not be reached. Confirm MySQL is running, then enter this computer’s database settings below.';
        }
    }
}
if($configuredDb){
    $usersTable=$configuredDb->query("SHOW TABLES LIKE 'users'");
    if(!$usersTable){
        $configuredDb->close();
        http_response_code(503);
        exit('Unable to verify installation status. Database setup is unavailable.');
    }
    $isInstalled=false;
    if($usersTable->num_rows>0){
        $userRows=$configuredDb->query("SELECT 1 FROM users LIMIT 1");
        if(!$userRows){
            $configuredDb->close();
            http_response_code(503);
            exit('Unable to verify installation status. Database setup is unavailable.');
        }
        $isInstalled=$userRows->num_rows>0;
        $userRows->free();
    }
    $usersTable->free();
    $configuredDb->close();
    if($isInstalled){
        requireSuperAdmin();
        http_response_code(403);
        exit('Super Admin access is view-only.');
    }
}
$host=$_POST['host']??'127.0.0.1'; $user=$_POST['user']??'root';
$pass=$_POST['pass']??'';         $name=$_POST['name']??'iopd_triage2';
$adminPassword=$_POST['admin_password']??'';
$regularAdminPassword=$_POST['regular_admin_password']??'';
$doctorPassword=$_POST['doctor_password']??'';
$nursePassword=$_POST['nurse_password']??'';
$msgs=[]; $done=false;
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$mysqliAvailable){
        $msgs[]=['e',$installationCheckWarning];
    }elseif(!validateCSRFToken($_POST['csrf_token']??'')){
        $msgs[]=['e','Installation request expired. Reload this page and try again.'];
    }elseif(!preg_match('/^[A-Za-z0-9_]{1,64}$/',$name)){
        $msgs[]=['e','Database name may contain only letters, numbers, and underscores.'];
    }elseif(strlen($adminPassword)<8||strlen($regularAdminPassword)<8||strlen($doctorPassword)<8||strlen($nursePassword)<8){
        $msgs[]=['e','Enter passwords of at least 8 characters for the Super Admin, Admin, Doctor, and Nurse accounts.'];
    }else{
      mysqli_report(MYSQLI_REPORT_OFF);
      $conn=@new mysqli($host,$user,$pass);
      if($conn->connect_error){$msgs[]=['e',htmlspecialchars('Cannot connect: '.$conn->connect_error,ENT_QUOTES,'UTF-8')];}
      else{
        $conn->set_charset('utf8mb4');
        if(!$conn->query("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")){
            $msgs[]=['e','Unable to create database: '.$conn->error];
        }elseif(!$conn->select_db($name)){
            $msgs[]=['e','Unable to select database: '.$conn->error];
        }else{
        $installerTableNames=[
            'users','notifications','app_migrations','audit_log','patient_master',
            'patients','triage_records','queue','queue_counters','triage_referrals',
            'alert_logs','er_config','hospital_contacts','emergency_queue','emergency_queue_events'
        ];
        $existingTables=$conn->query("SHOW TABLES");
        if(!$existingTables){
            $msgs[]=['e','Unable to check whether the database is empty: '.$conn->error];
        }else{
        $existingTableNames=[];
        while($tableRow=$existingTables->fetch_row())$existingTableNames[]=(string)$tableRow[0];
        $existingTables->free();
        $resumeInstall=false;
        if($existingTableNames){
            $resumeInstall=true;
            foreach($existingTableNames as $existingTableName){
                if(!in_array($existingTableName,$installerTableNames,true)){
                    $resumeInstall=false;
                    break;
                }
                $quotedTable='`'.str_replace('`','``',$existingTableName).'`';
                $tableHasRows=$conn->query("SELECT 1 FROM {$quotedTable} LIMIT 1");
                if(!$tableHasRows){
                    $resumeInstall=false;
                    break;
                }
                if($tableHasRows->num_rows>0)$resumeInstall=false;
                $tableHasRows->free();
            }
            foreach([
                'users'=>['full_name','username','email','password','role'],
                'triage_records'=>['patient_id','nurse_id','bp_systolic','diagnosis','prescription','doctor_id','status','created_at']
            ] as $requiredTable=>$requiredColumns){
                if(!$resumeInstall){
                    $resumeInstall=false;
                    break;
                }
                if(!in_array($requiredTable,$existingTableNames,true))continue;
                $requiredColumnResult=$conn->query("SHOW COLUMNS FROM `{$requiredTable}`");
                if(!$requiredColumnResult){
                    $resumeInstall=false;
                    break;
                }
                $availableColumns=[];
                while($columnRow=$requiredColumnResult->fetch_assoc())$availableColumns[(string)$columnRow['Field']]=true;
                $requiredColumnResult->free();
                foreach($requiredColumns as $requiredColumn){
                    if(!isset($availableColumns[$requiredColumn])){
                        $resumeInstall=false;
                        break 2;
                    }
                }
            }
            if(!$resumeInstall){
                $msgs[]=['e','Installation stopped: this database contains tables or records that are not a verified, empty iOPD setup. Choose a new, empty database. No existing tables were changed.'];
            }else{
                $msgs[]=['s','An incomplete, empty iOPD installation was found. Resuming setup without changing existing records.'];
            }
        }
        if(!$existingTableNames||$resumeInstall){
        if($resumeInstall){
            $msgs[]=['s',"Empty, incomplete database <strong>".htmlspecialchars($name,ENT_QUOTES,'UTF-8')."</strong> ready to resume."];
        }else{
            $msgs[]=['s',"Empty database <strong>".htmlspecialchars($name,ENT_QUOTES,'UTF-8')."</strong> ready."];
        }
        $tables=["CREATE TABLE `users` (`id` INT AUTO_INCREMENT PRIMARY KEY,`full_name` VARCHAR(150) NOT NULL DEFAULT '',`username` VARCHAR(254) NOT NULL UNIQUE,`email` VARCHAR(254) DEFAULT NULL UNIQUE,`password` VARCHAR(255) NOT NULL DEFAULT '',`role` VARCHAR(10) NOT NULL DEFAULT 'nurse',`department` VARCHAR(80) DEFAULT NULL,`department_nurse_doctor_id` INT DEFAULT NULL,`approval_status` VARCHAR(20) NOT NULL DEFAULT 'approved',`is_active` TINYINT(1) DEFAULT 1,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `notifications` (`id` INT AUTO_INCREMENT PRIMARY KEY,`type` VARCHAR(20) NOT NULL DEFAULT 'opd',`message` TEXT NOT NULL,`patient_id` INT DEFAULT NULL,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,`is_read` TINYINT(1) NOT NULL DEFAULT 0,INDEX `idx_created` (`created_at`),INDEX `idx_unread` (`is_read`,`created_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `app_migrations` (`migration_key` VARCHAR(120) NOT NULL PRIMARY KEY,`applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `audit_log` (`id` INT AUTO_INCREMENT PRIMARY KEY,`user_id` INT DEFAULT NULL,`actor_name` VARCHAR(150) NOT NULL DEFAULT '',`action` VARCHAR(80) NOT NULL DEFAULT '',`table_name` VARCHAR(80) NOT NULL DEFAULT '',`record_id` INT DEFAULT 0,`details` TEXT DEFAULT NULL,`ip_address` VARCHAR(45) DEFAULT NULL,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX `idx_audit_created` (`created_at`),INDEX `idx_audit_user` (`user_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `patient_master` (`id` INT AUTO_INCREMENT PRIMARY KEY,`last_name` VARCHAR(100) NOT NULL DEFAULT '',`first_name` VARCHAR(100) NOT NULL DEFAULT '',`middle_name` VARCHAR(100) DEFAULT '',`date_of_birth` DATE DEFAULT NULL,`age` INT DEFAULT 0,`sex` VARCHAR(10) DEFAULT '',`address` TEXT DEFAULT NULL,`address_region` VARCHAR(100) DEFAULT NULL,`address_province` VARCHAR(100) DEFAULT NULL,`address_city` VARCHAR(100) DEFAULT NULL,`address_barangay` VARCHAR(100) DEFAULT NULL,`address_line` VARCHAR(255) DEFAULT NULL,`contact_number` VARCHAR(30) DEFAULT '',`occupation` VARCHAR(100) NOT NULL DEFAULT '',`hospital_mrn` VARCHAR(50) DEFAULT '',`medical_history` TEXT DEFAULT NULL,`allergies` TEXT DEFAULT NULL,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,`updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `patients` (`id` INT AUTO_INCREMENT PRIMARY KEY,`patient_master_id` INT DEFAULT NULL,`last_name` VARCHAR(100) NOT NULL DEFAULT '',`first_name` VARCHAR(100) NOT NULL DEFAULT '',`middle_name` VARCHAR(100) DEFAULT '',`date_of_birth` DATE DEFAULT NULL,`age` INT DEFAULT 0,`sex` VARCHAR(10) DEFAULT '',`address` TEXT DEFAULT NULL,`is_returning` TINYINT(1) DEFAULT 0,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY (`patient_master_id`) REFERENCES `patient_master`(`id`) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `triage_records` (`id` INT AUTO_INCREMENT PRIMARY KEY,`patient_id` INT NOT NULL,`nurse_id` INT DEFAULT NULL,`triage_nurse_name` VARCHAR(200) DEFAULT NULL,`triaged_at` DATETIME DEFAULT NULL,`patient_master_id` INT DEFAULT NULL,`is_returning` TINYINT(1) DEFAULT 0,`bp_systolic` INT DEFAULT 0,`bp_diastolic` INT DEFAULT 0,`heart_rate` INT DEFAULT 0,`respiratory_rate` INT DEFAULT 0,`temperature` DECIMAL(4,1) DEFAULT 0.0,`spo2` INT DEFAULT 0,`weight` DECIMAL(5,1) DEFAULT 0.0,`height` DECIMAL(5,1) DEFAULT 0.0,`bmi` DECIMAL(4,1) DEFAULT 0.0,`primary_complaint` VARCHAR(255) DEFAULT '',`duration_value` INT DEFAULT 0,`duration_unit` VARCHAR(20) DEFAULT 'days',`additional_notes` TEXT DEFAULT NULL,`onset_type` VARCHAR(20) DEFAULT 'Gradual',`mews_bp` INT DEFAULT 0,`mews_hr` INT DEFAULT 0,`mews_rr` INT DEFAULT 0,`mews_temp` INT DEFAULT 0,`mews_spo2` TINYINT DEFAULT 0,`mews_total` INT DEFAULT 0,`ai_class` VARCHAR(20) DEFAULT 'OPD',`ai_confidence` INT DEFAULT 0,`ai_recommendation` TEXT DEFAULT NULL,`ai_risk_signals` TEXT DEFAULT NULL,`disposition` VARCHAR(20) DEFAULT 'OPD',`status` VARCHAR(20) DEFAULT 'Waiting',`doctor_notes` TEXT DEFAULT NULL,`diagnosis` TEXT DEFAULT NULL,`diagnosed_at` DATETIME DEFAULT NULL,`prescription` TEXT DEFAULT NULL,`doctor_assessment_notes` TEXT DEFAULT NULL,`tests_procedures` TEXT DEFAULT NULL,`follow_up_instructions` TEXT DEFAULT NULL,`doctor_id` INT DEFAULT NULL,`seen_at` DATETIME DEFAULT NULL,`done_at` DATETIME DEFAULT NULL,`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,`updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`),FOREIGN KEY (`patient_master_id`) REFERENCES `patient_master`(`id`) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `queue` (`id` INT AUTO_INCREMENT PRIMARY KEY,`triage_id` INT NOT NULL UNIQUE,`priority` INT DEFAULT 0,`queue_number` INT DEFAULT 0,`queue_class` CHAR(1) DEFAULT NULL,`queue_day` DATE DEFAULT NULL,`status` VARCHAR(20) DEFAULT 'Waiting',`called_at` DATETIME DEFAULT NULL,`added_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY `uq_queue_daily_class_number` (`queue_day`,`queue_class`,`queue_number`),FOREIGN KEY (`triage_id`) REFERENCES `triage_records`(`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `queue_counters` (`queue_day` DATE NOT NULL,`queue_class` CHAR(1) NOT NULL,`last_number` INT NOT NULL DEFAULT 0,PRIMARY KEY (`queue_day`,`queue_class`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `triage_referrals` (`id` INT AUTO_INCREMENT PRIMARY KEY,`triage_id` INT NOT NULL,`from_department` VARCHAR(80) NOT NULL,`to_department` VARCHAR(80) NOT NULL,`from_doctor_id` INT DEFAULT NULL,`to_doctor_id` INT DEFAULT NULL,`referred_by` INT DEFAULT NULL,`reason` TEXT NOT NULL,`referred_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,KEY `idx_triage_referrals_record` (`triage_id`,`referred_at`),CONSTRAINT `fk_triage_referrals_record` FOREIGN KEY (`triage_id`) REFERENCES `triage_records` (`id`) ON DELETE CASCADE,CONSTRAINT `fk_triage_referrals_from_doctor` FOREIGN KEY (`from_doctor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,CONSTRAINT `fk_triage_referrals_to_doctor` FOREIGN KEY (`to_doctor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,CONSTRAINT `fk_triage_referrals_actor` FOREIGN KEY (`referred_by`) REFERENCES `users` (`id`) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `alert_logs` (`id` INT AUTO_INCREMENT PRIMARY KEY,`triage_id` INT NOT NULL,`message` TEXT DEFAULT NULL,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY (`triage_id`) REFERENCES `triage_records`(`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `er_config` (`id` INT AUTO_INCREMENT PRIMARY KEY,`max_capacity` INT DEFAULT 10,`current_count` INT DEFAULT 0,`updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE `hospital_contacts` (`id` INT AUTO_INCREMENT PRIMARY KEY,`name` VARCHAR(150) NOT NULL,`address` TEXT,`phone` VARCHAR(50),`email` VARCHAR(100),`distance_km` DECIMAL(5,1) DEFAULT 0,`is_available` TINYINT(1) DEFAULT 1,`specialties` TEXT,`created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"];
        $tables[] = "CREATE TABLE `emergency_queue` (
            `emergency_id` INT NOT NULL AUTO_INCREMENT,
            `patient_id` INT NOT NULL,
            `triage_id` INT NOT NULL,
            `classified_at` DATETIME NOT NULL,
            `emergency_status` ENUM('Pending','Acknowledged','In Treatment','Completed') NOT NULL DEFAULT 'Pending',
            `destination` VARCHAR(80) DEFAULT NULL,
            `acknowledged_by` INT DEFAULT NULL,
            `acknowledged_at` DATETIME DEFAULT NULL,
            `destination_updated_by` INT DEFAULT NULL,
            `destination_updated_at` DATETIME DEFAULT NULL,
            `completed_at` DATETIME DEFAULT NULL,
            `outcome_notes` TEXT DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`emergency_id`),
            UNIQUE KEY `uq_emergency_triage_id` (`triage_id`),
            KEY `idx_emergency_status_classified` (`emergency_status`,`classified_at`),
            KEY `idx_emergency_patient` (`patient_id`),
            CONSTRAINT `fk_emergency_queue_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE RESTRICT,
            CONSTRAINT `fk_emergency_queue_triage` FOREIGN KEY (`triage_id`) REFERENCES `triage_records` (`id`) ON DELETE RESTRICT,
            CONSTRAINT `fk_emergency_queue_ack_user` FOREIGN KEY (`acknowledged_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_emergency_queue_destination_user` FOREIGN KEY (`destination_updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $tables[] = "CREATE TABLE `emergency_queue_events` (
            `event_id` INT NOT NULL AUTO_INCREMENT,
            `emergency_id` INT NOT NULL,
            `event_type` ENUM('classified','imported','status','destination','outcome') NOT NULL,
            `old_value` VARCHAR(100) DEFAULT NULL,
            `new_value` VARCHAR(100) DEFAULT NULL,
            `notes` TEXT DEFAULT NULL,
            `changed_by` INT DEFAULT NULL,
            `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`event_id`),
            KEY `idx_emergency_events_time` (`emergency_id`,`changed_at`,`event_id`),
            KEY `idx_emergency_events_actor` (`changed_by`),
            CONSTRAINT `fk_emergency_event_case` FOREIGN KEY (`emergency_id`) REFERENCES `emergency_queue` (`emergency_id`) ON DELETE RESTRICT,
            CONSTRAINT `fk_emergency_event_user` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $runInstallStatement=static function($sql,$label) use($conn,&$msgs){
            try{
                if($conn->query($sql)!==false)return true;
                $error=$conn->error;
            }catch(mysqli_sql_exception $e){
                $error=$e->getMessage();
            }
            $msgs[]=['e',htmlspecialchars($label.': '.$error,ENT_QUOTES,'UTF-8')];
            return false;
        };
        $ok=true;
        $existingTableLookup=array_fill_keys($existingTableNames,true);
        foreach($tables as $sql){
            if(preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)`/i',$sql,$tableMatch)
                &&isset($existingTableLookup[$tableMatch[1]])){
                continue;
            }
            if(!$runInstallStatement($sql,'Table creation failed')){$ok=false;break;}
        }
        if($ok){
          $schemaChanges=[
            "ALTER TABLE triage_records ADD COLUMN department VARCHAR(80) DEFAULT 'OPD' AFTER ai_risk_signals",
            "ALTER TABLE triage_records ADD COLUMN department_reason TEXT DEFAULT NULL AFTER department",
            "ALTER TABLE triage_records ADD COLUMN nurse_override_comment TEXT DEFAULT NULL AFTER department_reason",
            "ALTER TABLE triage_records ADD COLUMN nurse_confirmed TINYINT(1) DEFAULT 0 AFTER nurse_override_comment",
            "ALTER TABLE triage_records ADD COLUMN pwd TINYINT(1) DEFAULT 0 AFTER nurse_confirmed",
            "ALTER TABLE triage_records ADD COLUMN dss_category TINYINT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN dss_acuity VARCHAR(40) DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN dss_department VARCHAR(80) DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN dss_alert VARCHAR(30) DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN dss_priority_score INT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN dss_recommended_category TINYINT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN submission_token CHAR(36) DEFAULT NULL",
            "ALTER TABLE triage_records ADD UNIQUE KEY uq_triage_submission_token (submission_token)",
            "ALTER TABLE triage_records ADD COLUMN gcs_eye TINYINT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN gcs_verbal TINYINT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN gcs_motor TINYINT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN gcs_total TINYINT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN gcs_untestable VARCHAR(80) DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN temporary_case_id VARCHAR(32) DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN is_unidentified TINYINT(1) DEFAULT 0",
            "ALTER TABLE triage_records ADD UNIQUE KEY uq_temporary_case_id (temporary_case_id)",
            "ALTER TABLE triage_records ADD COLUMN diagnosis TEXT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN prescription TEXT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN doctor_assessment_notes TEXT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN tests_procedures TEXT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN prescription_approved_by INT DEFAULT NULL",
            "ALTER TABLE triage_records ADD COLUMN prescription_approved_at DATETIME DEFAULT NULL"
          ];
          foreach($schemaChanges as $sql){
              if(preg_match('/^ALTER TABLE `?([A-Za-z0-9_]+)`? ADD COLUMN `?([A-Za-z0-9_]+)/i',$sql,$schemaMatch)){
                  $columnCheck=$conn->query("SHOW COLUMNS FROM `{$schemaMatch[1]}` LIKE '".$conn->real_escape_string($schemaMatch[2])."'");
                  if(!$columnCheck){
                      $msgs[]=['e','Unable to inspect schema before resuming installation: '.htmlspecialchars($conn->error,ENT_QUOTES,'UTF-8')];
                      $ok=false;
                      break;
                  }
                  $alreadyExists=$columnCheck->num_rows>0;
                  $columnCheck->free();
                  if($alreadyExists)continue;
              }elseif(preg_match('/^ALTER TABLE `?([A-Za-z0-9_]+)`? ADD UNIQUE KEY `?([A-Za-z0-9_]+)/i',$sql,$schemaMatch)){
                  $indexCheck=$conn->query("SHOW INDEX FROM `{$schemaMatch[1]}` WHERE Key_name='".$conn->real_escape_string($schemaMatch[2])."'");
                  if(!$indexCheck){
                      $msgs[]=['e','Unable to inspect schema before resuming installation: '.htmlspecialchars($conn->error,ENT_QUOTES,'UTF-8')];
                      $ok=false;
                      break;
                  }
                  $alreadyExists=$indexCheck->num_rows>0;
                  $indexCheck->free();
                  if($alreadyExists)continue;
              }
              if(!$runInstallStatement($sql,'Schema update failed')){
                  $ok=false;
                  break;
              }
          }
          if($ok){
            $msgs[]=['s','All tables created.'];
            $localDbConfig = [
                'host' => $host,
                'user' => $user,
                'pass' => $pass,
                'name' => $name
            ];
            $localDbConfigContent = "<?php\nreturn " . var_export($localDbConfig, true) . ";\n";
            if(file_put_contents(__DIR__.'/includes/db_config.local.php',$localDbConfigContent)===false){
                $msgs[]=['e','Unable to save database settings. Check the includes directory permissions.'];
                $ok=false;
            }
          }
          if($ok){
            $accounts=[
                ['Hermie','admin',ADMIN_GMAIL,$adminPassword,'superadmin',null],
                ['Nicole','nicole','nicole@gmail.com',$regularAdminPassword,'admin',null],
                ['Chene E. Liong',substr(strstr('chene.e.liong@gmail.com','@',true),0,60).'_'.substr(hash('sha256','chene.e.liong@gmail.com'),0,12),'chene.e.liong@gmail.com',$doctorPassword,'doctor','ER'],
                ['Lesporzado',substr(strstr('lesporzado@gmail.com','@',true),0,60).'_'.substr(hash('sha256','lesporzado@gmail.com'),0,12),'lesporzado@gmail.com',$nursePassword,'nurse',null]
            ];
            $st=$conn->prepare("INSERT INTO users (full_name,username,email,password,role,department,approval_status,is_active) VALUES (?,?,?,?,?,?, 'approved',1)");
            if(!$st){$msgs[]=['e','Unable to prepare initial account creation: '.$conn->error];$ok=false;}
            else{
                if(!$conn->begin_transaction()){
                    $msgs[]=['e','Unable to begin initial account setup: '.$conn->error];
                    $ok=false;
                }else{
                    foreach($accounts as[$fullName,$username,$email,$plainPassword,$role,$department]){
                        $passwordHash=password_hash($plainPassword,PASSWORD_DEFAULT);
                        $st->bind_param('ssssss',$fullName,$username,$email,$passwordHash,$role,$department);
                        if(!$st->execute()){
                            $msgs[]=['e','Unable to create the initial '.$role.' account: '.$st->error];
                            $ok=false;
                            break;
                        }
                    }
                    if($ok&&!$runInstallStatement("INSERT INTO er_config (max_capacity, current_count) VALUES (10,0)",'Unable to seed ER capacity')){
                        $ok=false;
                    }
                    if($ok){
                        if(!$conn->commit()){
                            $msgs[]=['e','Unable to complete initial account setup: '.$conn->error];
                            $conn->rollback();
                            $ok=false;
                        }else{
                            $msgs[]=['s','Initial Admin, Super Admin, Doctor (ER), and Nurse accounts created.'];
                            $msgs[]=['s','ER capacity config seeded.'];
                        }
                    }else{
                        $conn->rollback();
                    }
                }
                $st->close();
            }
            $done=$ok;
          }
            }
          }
          }
        }
    }
}
}
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Install — iOPD Triage v2</title>
<link rel="stylesheet" href="css/fonts.css?v=<?= filemtime(__DIR__.'/css/fonts.css') ?>">
<style>*{box-sizing:border-box;margin:0;padding:0}body{font-family:Inter,"Segoe UI",Roboto,Arial,sans-serif;background:#0f172a;color:#f1f5f9;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}.box{background:#1e293b;border:1px solid #334155;border-radius:14px;padding:38px;width:100%;max-width:490px}h1{font-size:21px;margin-bottom:4px}.sub{color:#64748b;font-size:13px;margin-bottom:26px}.fg{margin-bottom:14px}label{display:block;font-size:12px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;margin-bottom:5px}input{width:100%;padding:9px 12px;background:#0f172a;border:1px solid #334155;border-radius:7px;color:#f1f5f9;font-size:14px;outline:none;font-family:inherit}.fg .note{font-size:12px;color:#475569;margin-top:4px}.btn{width:100%;padding:11px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:700;cursor:pointer;font-family:inherit;margin-top:6px}.btn:hover{background:#1d4ed8}.msg{padding:9px 12px;border-radius:7px;font-size:13px;margin-bottom:9px;display:flex;gap:8px}.s{background:rgba(22,163,74,.15);border:1px solid #16a34a;color:#86efac}.e{background:rgba(220,38,38,.15);border:1px solid #dc2626;color:#fca5a5}.creds{background:#0f172a;border-radius:7px;padding:12px;font-size:13px;margin:14px 0}.creds table{width:100%;border-collapse:collapse}.creds th{color:#64748b;font-size:11px;text-align:left;padding:4px 8px;text-transform:uppercase;border-bottom:1px solid #334155}.creds td{padding:6px 8px}.go{display:block;text-align:center;background:#2563eb;color:#fff;text-decoration:none;padding:11px;border-radius:8px;font-weight:700;font-size:15px;margin-top:12px}.warn{background:rgba(217,119,6,.15);border:1px solid #d97706;color:#fcd34d;border-radius:7px;padding:10px 12px;font-size:12px;margin-bottom:12px}</style></head><body>
<div class="box">
<h1>iOPD Triage System v2</h1>
<div class="sub">Initial database setup; installed systems require Super Admin access</div>
<?php if($done): ?>
<div style="text-align:center;padding:10px 0">
  <h2 style="color:#22c55e;font-size:20px;margin-bottom:8px">Installation Complete!</h2>
  <p style="color:#94a3b8;font-size:13px;margin-bottom:14px">Initial Admin, Super Admin, Doctor, and Nurse accounts were created with the passwords entered during setup.</p>
  <p style="color:#94a3b8;font-size:12px;margin-bottom:14px">Database connection and initial schema setup completed successfully.</p>
  <div class="creds"><table>
    <tr><th>Role</th><th>Email</th><th>Department</th></tr>
    <tr><td>Admin</td><td>nicole@gmail.com</td><td>—</td></tr>
    <tr><td>Super Admin</td><td><?= htmlspecialchars(ADMIN_GMAIL) ?></td><td>—</td></tr>
    <tr><td>Doctor</td><td>chene.e.liong@gmail.com</td><td>ER</td></tr>
    <tr><td>Nurse</td><td>lesporzado@gmail.com</td><td>—</td></tr>
  </table></div>
  <p style="color:#94a3b8;font-size:12px;margin-bottom:14px">Passwords are stored as hashes and are not displayed. This local-password setup does not verify Gmail ownership.</p>
  <div class="warn">Delete <strong>install.php</strong> after setup!</div>
  <a href="login.php" class="go">Open iOPD Triage</a>
</div>
<?php else: ?>
<?php if($installationCheckWarning!==''): ?><div class="msg e"><?= htmlspecialchars($installationCheckWarning,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
<?php foreach($msgs as[$t,$m]): ?><div class="msg <?= $t ?>"><?= $m ?></div><?php endforeach; ?>
<form method="POST">
  <?= csrfField() ?>
  <div class="fg"><label>MySQL Host</label><input name="host" value="<?= htmlspecialchars($host) ?>" placeholder="127.0.0.1"></div>
  <div class="fg"><label>MySQL Username</label><input name="user" value="<?= htmlspecialchars($user) ?>" placeholder="root"></div>
  <div class="fg"><label>MySQL Password</label><input type="password" name="pass" placeholder="Leave empty if none"></div>
  <div class="fg"><label>Database Name</label><input name="name" value="<?= htmlspecialchars($name) ?>"><div class="note">Will be created automatically.</div></div>
  <div class="fg"><label>Super Admin Password · <?= htmlspecialchars(ADMIN_GMAIL) ?></label><input type="password" name="admin_password" required minlength="8" autocomplete="new-password"><div class="note">Minimum 8 characters. Passwords are hashed before storage.</div></div>
  <div class="fg"><label>Admin Password · nicole@gmail.com</label><input type="password" name="regular_admin_password" required minlength="8" autocomplete="new-password"><div class="note">Minimum 8 characters. Passwords are hashed before storage.</div></div>
  <div class="fg"><label>Doctor Password · chene.e.liong@gmail.com (ER)</label><input type="password" name="doctor_password" required minlength="8" autocomplete="new-password"></div>
  <div class="fg"><label>Nurse Password · lesporzado@gmail.com</label><input type="password" name="nurse_password" required minlength="8" autocomplete="new-password"></div>
  <button type="submit" class="btn">Install Now</button>
</form>
<div style="margin-top:16px;background:#0f172a;border-radius:7px;padding:12px;font-size:12px;color:#64748b;line-height:1.9"><strong style="color:#94a3b8">This will:</strong><br>1. Create a database if needed; it must contain no tables<br>2. Create application tables, including notifications, and the initial Admin, Super Admin, Doctor (ER), and Nurse accounts<br>3. Save DB settings to the protected local configuration file<br>4. Start with no patient, triage, or historical records; this is a fresh-install setup, not a data transfer<br><br>Existing databases are never overwritten.</div>
<?php endif; ?>
</div><script src="js/password-toggle.js?v=<?= filemtime(__DIR__.'/js/password-toggle.js') ?>"></script></body></html>

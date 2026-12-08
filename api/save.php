<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD']!=='POST'){echo json_encode(['error'=>'POST only']);exit;}

function respondWithExistingSubmission($db,$token) {
    $stmt=$db->prepare("SELECT tr.id,tr.patient_id,tr.patient_master_id,tr.is_returning,tr.temporary_case_id,tr.dss_category,tr.dss_priority_score,tr.ai_class,tr.department,q.queue_number,q.queue_class
        FROM triage_records tr LEFT JOIN queue q ON q.triage_id=tr.id
        WHERE tr.submission_token=? LIMIT 1");
    if(!$stmt){http_response_code(500);echo json_encode(['error'=>'Unable to verify previous triage submission.']);exit;}
    $stmt->bind_param('s',$token);
    if(!$stmt->execute()){$stmt->close();http_response_code(500);echo json_encode(['error'=>'Unable to verify previous triage submission.']);exit;}
    $existing=$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$existing)return false;
    $existingCategory=$existing['dss_category']===null?null:(int)$existing['dss_category'];
    $existingIsEmergency=($existingCategory!==null&&$existingCategory<=2)
        ||strtoupper((string)$existing['ai_class'])==='EMERGENCY';
    $existingQueueNumber=$existingIsEmergency
        ?null
        :($existing['queue_number']===null?null:(int)$existing['queue_number']);
    $existingQueueCode=$existingIsEmergency?'—':queueCode($existing['queue_class'],$existingQueueNumber,$existingCategory??$existing['ai_class']);
    echo json_encode([
        'success'=>true,'duplicate'=>true,'id'=>(int)$existing['id'],
        'patient_id'=>(int)$existing['patient_id'],
        'patient_master_id'=>$existing['patient_master_id']===null?null:(int)$existing['patient_master_id'],
        'is_returning'=>(int)$existing['is_returning'],
        'temporary_case_id'=>$existing['temporary_case_id'],
        'dss_category'=>$existingCategory,
        'queue_priority_score'=>$existing['dss_priority_score']===null?null:(int)$existing['dss_priority_score'],
        'queue_number'=>$existingQueueNumber,
        'queue_code'=>$existingQueueCode,
        'department'=>$existing['department']
    ]);
    exit;
}

$d=json_decode(file_get_contents('php://input'),true);
if(!is_array($d)){echo json_encode(['error'=>'Invalid JSON']);exit;}
requireLogin();
if(!isNurse()){http_response_code(403);echo json_encode(['error'=>'Only nurses can save triage records.']);exit;}
$submissionToken=trim((string)($d['submission_token']??''));
if(!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i',$submissionToken)){
    http_response_code(400);echo json_encode(['error'=>'Invalid or missing submission token. Reload the triage form and try again.']);exit;
}
$resumeDraftValue=trim((string)($d['resume_draft_id']??''));
if($resumeDraftValue!==''&&!ctype_digit($resumeDraftValue)){
    http_response_code(400);echo json_encode(['error'=>'Invalid draft ID.']);exit;
}
$resumeDraftId=$resumeDraftValue===''?0:(int)$resumeDraftValue;
$isTemporaryEmergency=!empty($d['temporary_emergency'])&&!empty($d['is_unidentified']);
if(empty($d['draft'])&&!$isTemporaryEmergency
    &&pregnancyComplaintNeedsSexReview($d['sex']??'',$d['primary_complaint']??'')
    &&empty($d['pregnancy_sex_reviewed'])){
    http_response_code(422);
    echo json_encode(['error'=>'Review the recorded sex and pregnancy-related complaint before saving this triage. This reminder does not delay urgent or emergency care.']);
    exit;
}
if($isTemporaryEmergency&&empty($d['alert_er'])){
    http_response_code(400);echo json_encode(['error'=>'Temporary emergency cases must be submitted for immediate ER referral.']);exit;
}

$vitalError = validateVitalSigns($d, empty($d['draft'])&&!$isTemporaryEmergency);
if ($vitalError) { echo json_encode(['error'=>$vitalError]); exit; }
if (!empty($d['draft'])||$isTemporaryEmergency) {
    $gcsError = validateGcsAssessment($d, false);
    if ($gcsError) { echo json_encode(['error'=>$gcsError]); exit; }
}
if (isset($d['duration_value']) && $d['duration_value'] !== '' &&
    (!preg_match('/^\d+$/', (string)$d['duration_value']) || (int)$d['duration_value'] < 1 || (int)$d['duration_value'] > 365)) {
    echo json_encode(['error'=>'Duration must be a whole number from 1 to 365.']); exit;
}

$db=db();
try {
    ensurePatientOccupationColumn($db);
} catch (RuntimeException $e) {
    http_response_code(500);echo json_encode(['error'=>$e->getMessage()]);exit;
}

// Upgrade older databases automatically before using department fields.
$departmentColumns = [
    'department' => "VARCHAR(80) DEFAULT 'OPD' AFTER ai_risk_signals",
    'department_reason' => "TEXT DEFAULT NULL AFTER department",
    'nurse_override_comment' => "TEXT DEFAULT NULL AFTER department_reason",
    'nurse_confirmed' => "TINYINT(1) DEFAULT 0 AFTER nurse_override_comment",
    'pwd' => "TINYINT(1) DEFAULT 0 AFTER nurse_confirmed",
    'dss_category' => "TINYINT DEFAULT NULL",
    'dss_acuity' => "VARCHAR(40) DEFAULT NULL",
    'dss_department' => "VARCHAR(80) DEFAULT NULL",
    'dss_alert' => "VARCHAR(30) DEFAULT NULL",
    'dss_priority_score' => "INT DEFAULT NULL",
    'dss_recommended_category' => "TINYINT DEFAULT NULL",
    'gcs_eye' => "TINYINT DEFAULT NULL",
    'gcs_verbal' => "TINYINT DEFAULT NULL",
    'gcs_motor' => "TINYINT DEFAULT NULL",
    'gcs_total' => "TINYINT DEFAULT NULL",
    'gcs_untestable' => "VARCHAR(80) DEFAULT NULL",
    'temporary_case_id' => "VARCHAR(32) DEFAULT NULL",
    'is_unidentified' => "TINYINT(1) DEFAULT 0"
];
foreach ($departmentColumns as $column=>$definition) {
    $columnCheck = $db->query("SHOW COLUMNS FROM triage_records LIKE '$column'");
    if (!$columnCheck) {
        echo json_encode(['error'=>'Unable to inspect triage schema: '.$db->error]);exit;
    }
    $acuityColumn = $db->query("SHOW COLUMNS FROM triage_records LIKE 'dss_acuity'");
    if (!$acuityColumn) {
        echo json_encode(['error'=>'Unable to inspect DSS acuity field size: '.$db->error]);exit;
    }
    $acuityColumnInfo = $acuityColumn->fetch_assoc();
    $acuityColumn->free();
    if ($acuityColumnInfo && strtolower($acuityColumnInfo['Type']) === 'varchar(20)' && !$db->query("ALTER TABLE triage_records MODIFY dss_acuity VARCHAR(40) DEFAULT NULL")) {
        echo json_encode(['error'=>'Unable to expand DSS acuity field: '.$db->error]);exit;
    }
    if ($columnCheck->num_rows === 0 && !$db->query("ALTER TABLE triage_records ADD COLUMN `$column` $definition")) {
        echo json_encode(['error'=>'Unable to upgrade triage schema for '.$column.': '.$db->error]);exit;
    }
}
$temporaryIndex = $db->query("SHOW INDEX FROM triage_records WHERE Key_name='uq_temporary_case_id'");
if (!$temporaryIndex) {
    echo json_encode(['error'=>'Unable to inspect temporary case ID index: '.$db->error]);exit;
}
if ($temporaryIndex->num_rows === 0 && !$db->query("ALTER TABLE triage_records ADD UNIQUE KEY uq_temporary_case_id (temporary_case_id)")) {
    echo json_encode(['error'=>'Unable to enable temporary emergency case IDs: '.$db->error]);exit;
}
if (empty($d['draft'])&&!$isTemporaryEmergency) {
    $assessmentError = validateDecisionSupportAssessment($d);
    if ($assessmentError) { echo json_encode(['error'=>$assessmentError]);exit; }
    $hasRecommendation = isset($d['decision_support']['category'])
        && in_array((int)$d['decision_support']['category'], [1,2,3,4,5], true);
    $hasNurseDecision = isset($d['dss_override'])
        && in_array((int)$d['dss_override'], [1,2,3,4,5], true)
        && trim((string)($d['dss_override_reason'] ?? '')) !== '';
    if (!$hasRecommendation && !$hasNurseDecision) {
        echo json_encode(['error'=>'DSS cannot assign a classification from available data. A documented nurse-reviewed final classification is required before saving.']);exit;
    }
}

$notificationSchema=$db->query("CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(20) NOT NULL DEFAULT 'opd',
    message TEXT NOT NULL,
    patient_id INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    is_read TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if(!$notificationSchema){http_response_code(500);echo json_encode(['error'=>'Unable to prepare triage notifications: '.$db->error]);exit;}
$notificationReadColumn=$db->query("SHOW COLUMNS FROM notifications LIKE 'is_read'");
if(!$notificationReadColumn){http_response_code(500);echo json_encode(['error'=>'Unable to inspect notification schema: '.$db->error]);exit;}
if($notificationReadColumn->num_rows===0&&!$db->query("ALTER TABLE notifications ADD COLUMN is_read TINYINT(1) NOT NULL DEFAULT 0 AFTER created_at")){
    http_response_code(500);echo json_encode(['error'=>'Unable to upgrade notification read status: '.$db->error]);exit;
}
$notificationReadColumn->free();
$notificationUnreadIndex=$db->query("SHOW INDEX FROM notifications WHERE Key_name='idx_unread'");
if(!$notificationUnreadIndex){http_response_code(500);echo json_encode(['error'=>'Unable to inspect notification indexes: '.$db->error]);exit;}
if($notificationUnreadIndex->num_rows===0&&!$db->query("ALTER TABLE notifications ADD INDEX idx_unread (is_read, created_at)")){
    http_response_code(500);echo json_encode(['error'=>'Unable to add notification read-status index: '.$db->error]);exit;
}
$notificationUnreadIndex->free();
if(respondWithExistingSubmission($db,$submissionToken))exit;
if(!$db->begin_transaction()){http_response_code(500);echo json_encode(['error'=>'Unable to start a safe triage save: '.$db->error]);exit;}
$resumeDraftRecord=null;
if($resumeDraftId>0){
    $draftLock=$db->prepare("SELECT id,patient_id,patient_master_id,is_unidentified FROM triage_records WHERE id=? AND status='Draft' LIMIT 1 FOR UPDATE");
    if(!$draftLock){
        $db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to prepare draft update: '.$db->error]);exit;
    }
    $draftLock->bind_param('i',$resumeDraftId);
    if(!$draftLock->execute()){
        $error=$draftLock->error;$draftLock->close();$db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to verify the saved draft: '.$error]);exit;
    }
    $resumeDraftRecord=$draftLock->get_result()->fetch_assoc();
    $draftLock->close();
    if(!$resumeDraftRecord){
        $db->rollback();
        http_response_code(409);echo json_encode(['error'=>'This draft is no longer available. Reload Patient Log to check its status.']);exit;
    }
}

// ============ 1. PATIENT_MASTER linkage (returning-patient registry) ============
$ln  =formatPatientName(trim($d['last_name']??''));   $fn=formatPatientName(trim($d['first_name']??''));
$mn  =formatPatientName(trim($d['middle_name']??''));
$dobInput=$d['date_of_birth']??'';
$dob=is_string($dobInput)?trim($dobInput):$dobInput;
$age=0;                           $sex=trim($d['sex']??'');
$addr=trim($d['address']??'');
$contact=trim((string)($d['contact_number']??''));
$occupation=trim((string)($d['occupation']??''));
$addrRegion=trim($d['address_region']??'');
$addrProvince=trim($d['address_province']??'');
$addrCity=trim($d['address_city']??'');
$addrBarangay=trim($d['address_barangay']??'');
$addrLine=trim($d['address_line']??'');
$phid=trim($d['patient_master_id']??'');
$pwd = !empty($d['pwd']) ? 1 : 0;
$isUnidentified = !empty($d['is_unidentified']) ? 1 : 0;
if($resumeDraftRecord&&!empty($resumeDraftRecord['patient_master_id'])){
    $savedProfileId=(int)$resumeDraftRecord['patient_master_id'];
    if($isUnidentified||($phid!==''&&(int)$phid!==$savedProfileId)){
        $db->rollback();
        http_response_code(409);echo json_encode(['error'=>'This draft is linked to a different patient profile. Reopen it from Patient Log and verify the patient identity.']);exit;
    }
    $phid=(string)$savedProfileId;
}
$temporaryCaseId = null;
if(strlen($contact)>30){
    http_response_code(400);echo json_encode(['error'=>'Contact number must be 30 characters or fewer.']);exit;
}
if(mb_strlen($occupation)>100){
    http_response_code(400);echo json_encode(['error'=>'Occupation must be 100 characters or fewer.']);exit;
}
if($phid!==''&&!ctype_digit($phid)){
    $db->rollback();
    http_response_code(400);echo json_encode(['error'=>'Invalid Patient Registry profile ID.']);exit;
}
if ($isUnidentified) {
    $ln='Unknown';
    $fn='Patient';
    $mn='';
    $dob=null;
    $age=0;
    $sex='';
    $contact='';
    $occupation='';
    $temporaryCaseId=strtoupper(trim((string)($d['temporary_case_id']??'')));
    if(!preg_match('/^TEMP-\d{8}-[A-F0-9]{12}$/',$temporaryCaseId)){
        $db->rollback();
        http_response_code(400);
        echo json_encode(['error'=>'Temporary Case ID is missing or invalid. Reload triage and try again.']);
        exit;
    }
} elseif(!$ln||!$fn){echo json_encode(['error'=>'Patient name required']);exit;}
$validSex=['Male','Female'];
if($sex!=='' && !in_array($sex,$validSex,true)){echo json_encode(['error'=>'Invalid Sex — must be Male or Female only.']);exit;}
if (!$isUnidentified && empty($d['draft']) && ($dob===null || $dob==='')) {
    echo json_encode(['error'=>'Date of Birth is required for identified patients.']);exit;
}
if ($dob && $dob!=='') {
    if (!dobOk($dob)) {
        echo json_encode(['error'=>'Invalid Date of Birth: must be between '.DOB_MIN.' and '.DOB_MAX.' and not in the future.']);exit;
    }
} else {
    $dob=null;
}
if($dob!==null){
    $age=calculatePatientAge($dob);
    if($age===null){
        echo json_encode(['error'=>'Unable to calculate age from the supplied Date of Birth.']);exit;
    }
}

$masterId=null;
$isReturning=0;

if (!$isUnidentified && $phid!=='') {
    $chk = $db->prepare("SELECT id,last_name,first_name,middle_name,date_of_birth,sex FROM patient_master WHERE id=? LIMIT 1 FOR UPDATE");
    if(!$chk){
        $db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to verify selected Patient Registry profile: '.$db->error]);exit;
    }
    $profileId=(int)$phid;
    $chk->bind_param('i',$profileId);
    if(!$chk->execute()){
        $error=$chk->error;$chk->close();$db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to verify selected Patient Registry profile: '.$error]);exit;
    }
    $profile=$chk->get_result()->fetch_assoc();
    $chk->close();
    if(!$profile){
        $db->rollback();
        http_response_code(404);echo json_encode(['error'=>'The selected Patient Registry profile no longer exists. Search again.']);exit;
    }
    if(!patientProfileIdentityMatches($profile,$ln,$fn,$mn,$dob,$sex,$resumeDraftId>0)){
        $db->rollback();
        http_response_code(409);
        echo json_encode(['error'=>'The selected Patient Registry profile does not match the patient name and birth date. Search for the correct profile.']);
        exit;
    }
    $masterId=(int)$profile['id'];
    $isReturning=array_key_exists('patient_registry_is_returning',$d)
        ?(!empty($d['patient_registry_is_returning'])?1:0)
        :1;
}
if (!$masterId && !$isUnidentified) {
    try {
        $possibleProfiles=findPotentialPatientProfiles($db,$ln,$fn,$dob,0,$mn,$sex);
    } catch (RuntimeException $e) {
        $db->rollback();
        http_response_code(500);
        echo json_encode(['error'=>$e->getMessage()]);
        exit;
    }
    $identityMatches=array_values(array_filter($possibleProfiles,static function($profile)use($ln,$fn,$mn,$dob,$sex){
        return patientProfileIdentityMatches($profile,$ln,$fn,$mn,$dob,$sex);
    }));
    if(count($identityMatches)===1){
        $masterId=(int)$identityMatches[0]['id'];
        $isReturning=1;
    }elseif(count($identityMatches)>1){
        $db->rollback();
        http_response_code(409);
        echo json_encode(['error'=>'More than one existing profile matches this patient. Select the correct profile in Returning Patient Lookup.']);
        exit;
    }elseif($possibleProfiles&&empty($d['confirm_possible_duplicate'])){
        $db->rollback();
        http_response_code(409);
        echo json_encode([
            'error'=>'One or more profiles have the same first and last name. Review their dates of birth and other details before continuing.',
            'requires_duplicate_confirmation'=>true,
            'possible_duplicates'=>array_map(static function($profile){
                return [
                    'id'=>(int)$profile['id'],
                    'last_name'=>$profile['last_name'],
                    'first_name'=>$profile['first_name'],
                    'middle_name'=>$profile['middle_name'],
                    'date_of_birth'=>$profile['date_of_birth'],
                    'sex'=>$profile['sex']
                ];
            },$possibleProfiles)
        ]);
        exit;
    }
}
if (!$masterId && !$isUnidentified) {
    $sm=$db->prepare("INSERT INTO patient_master (last_name,first_name,middle_name,date_of_birth,age,sex,address,address_region,address_province,address_city,address_barangay,address_line,contact_number,occupation) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    if(!$sm){$db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to prepare patient profile: '.$db->error]);exit;}
    $sm->bind_param('ssssisssssssss',$ln,$fn,$mn,$dob,$age,$sex,$addr,$addrRegion,$addrProvince,$addrCity,$addrBarangay,$addrLine,$contact,$occupation);
    if(!$sm->execute()){$error=$sm->error;$sm->close();$db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to save patient profile: '.$error]);exit;}
    $masterId=$db->insert_id;
    $sm->close();
}
if($resumeDraftId>0&&$masterId){
    $profileUpdate=$db->prepare("UPDATE patient_master SET last_name=?,first_name=?,middle_name=?,date_of_birth=?,age=?,sex=?,address=?,address_region=?,address_province=?,address_city=?,address_barangay=?,address_line=?,contact_number=?,occupation=? WHERE id=?");
    if(!$profileUpdate){
        $db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to prepare draft patient profile update: '.$db->error]);exit;
    }
    $profileUpdate->bind_param('ssssisssssssssi',$ln,$fn,$mn,$dob,$age,$sex,$addr,$addrRegion,$addrProvince,$addrCity,$addrBarangay,$addrLine,$contact,$occupation,$masterId);
    if(!$profileUpdate->execute()){
        $error=$profileUpdate->error;$profileUpdate->close();$db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to update the draft patient profile: '.$error]);exit;
    }
    $profileUpdate->close();
}

// ============ 2. PATIENTS row ============
$s=$db->prepare($resumeDraftId>0
    ?"UPDATE patients SET patient_master_id=?,is_returning=?,last_name=?,first_name=?,middle_name=?,date_of_birth=?,age=?,sex=?,address=? WHERE id=?"
    :"INSERT INTO patients (patient_master_id,is_returning,last_name,first_name,middle_name,date_of_birth,age,sex,address) VALUES (?,?,?,?,?,?,?,?,?)");
if(!$s){$db->rollback();http_response_code(500);echo json_encode(['error'=>'Prepare patients: '.$db->error]);exit;}
$pid=$resumeDraftId>0?(int)$resumeDraftRecord['patient_id']:0;
if($resumeDraftId>0)$s->bind_param('iissssissi',$masterId,$isReturning,$ln,$fn,$mn,$dob,$age,$sex,$addr,$pid);
else $s->bind_param('iissssiss',$masterId,$isReturning,$ln,$fn,$mn,$dob,$age,$sex,$addr);
if(!$s->execute()){$error=$s->error;$s->close();$db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to save patient record: '.$error]);exit;}
if($resumeDraftId===0)$pid=$db->insert_id;
$s->close();

// ============ 3. VITALS ============
$sys=(int)($d['bp_systolic']??0);   $dia=(int)($d['bp_diastolic']??0);
$hr =(int)($d['heart_rate']??0);    $rr =(int)($d['respiratory_rate']??0);
$tmp=(float)($d['temperature']??0); $spValue=$d['spo2']??null; $sp=(int)($spValue??0);
$wt =(float)($d['weight']??0);      $ht =(float)($d['height']??0);
$bmi=($wt>0&&$ht>0)?round($wt/(($ht/100)**2),1):0.0;
if (empty($d['draft']) && ($sp < SPO2_MIN || $sp > SPO2_MAX)) { echo json_encode(['error'=>'SpO2 must be between '.SPO2_MIN.'% and '.SPO2_MAX.'%.']); exit; }

// ============ 4. COMPLAINT ============
$cmp=trim($d['primary_complaint']??''); $dv=(int)($d['duration_value']??0);
$du =trim($d['duration_unit']??'days'); $nt=trim($d['additional_notes']??'');
$dv=min(365,max(0,$dv));
$on =trim($d['onset_type']??'Gradual');
$gcsAssessment=assessGlasgowComaScale($d);
$gcsEye=$gcsAssessment['eye'];
$gcsVerbal=$gcsAssessment['verbal'];
$gcsMotor=$gcsAssessment['motor'];
$gcsTotal=$gcsAssessment['total'];
$gcsUntestable=$gcsAssessment['untestable_text']!==''?$gcsAssessment['untestable_text']:null;

// ============ 5. MEWS ============
$mewsSpo2=$isUnidentified&&$sp===0?null:$spValue;
$mews=calcMEWS($sys,$hr,$rr,$tmp,$mewsSpo2);
$mb=(int)$mews['bp'];$mh=(int)$mews['hr'];$mr=(int)$mews['rr'];$mt_=(int)$mews['temp'];$mo=(int)$mews['spo2'];$mtot=(int)$mews['total'];

// ============ 6. DSS TRIAGE CLASSIFICATION ============
$classificationOverride=$isTemporaryEmergency?1:($d['dss_override']??null);
if($isTemporaryEmergency){
    $d['dss_override_reason']='Temporary emergency case submitted for immediate ER referral.';
}
$decisionSupport = empty($d['draft'])
    ? classifyDecisionSupport($d, $mtot, $classificationOverride)
    : ['category'=>5,'recommended_category'=>null,'acuity'=>'Non-Urgent','classification'=>'OPD','department'=>'OPD','department_reason'=>'Draft has not been analyzed.','alert'=>'NONE','priority_score'=>0,'reasons'=>[]];
if(empty($d['draft'])&&$decisionSupport['category']===null){
    echo json_encode(['error'=>'Assessment needs nurse review. Select and document a final DSS classification before saving.']);exit;
}
$erAlertRequested=!empty($d['alert_er'])||$isTemporaryEmergency;
$dssCategory=empty($d['draft'])?(int)$decisionSupport['category']:null;
if($erAlertRequested){
    $dssCategory=1;
    $decisionSupport['acuity']='Emergency';
    $decisionSupport['classification']='EMERGENCY';
    $decisionSupport['department']='ER';
    $decisionSupport['department_reason']='Nurse initiated ER alert.';
    $decisionSupport['alert']='ER NOW';
    $decisionSupport['priority_score']=triagePriorityScore(1,$mtot);
    $decisionSupport['reasons']=array_values(array_filter($decisionSupport['reasons'],static function($reason){
        return $reason!=='Nurse initiated ER alert'
            &&strpos((string)$reason,'Nurse-selected final DSS category: 1 — Nurse initiated ER alert')!==0;
    }));
}
if (empty($d['draft']) && !$isTemporaryEmergency) {
    $nurseDecisionRequired = $decisionSupport['recommended_category'] === null
        || $decisionSupport['recommended_category'] !== $decisionSupport['category']
        || $erAlertRequested;
    if ($nurseDecisionRequired && empty($d['final_confirmation'])) {
        echo json_encode(['error'=>'Review and confirm the nurse-selected classification or ER alert before saving.']);exit;
    }
}
$cls=$decisionSupport['classification'];
$priorityScore=(int)$decisionSupport['priority_score'];
$conf=100;
$rec=empty($d['draft'])
    ? ([1=>'Immediate resuscitation required.',2=>'Emergent assessment within 10 minutes required.',3=>'Urgent assessment within 30 minutes required.',4=>'Semi-urgent assessment within 60 minutes required.',5=>'Non-urgent assessment within 120 minutes recommended.'][$dssCategory]??'Nurse review required.')
    : 'Draft has not been analyzed.';
$risk=json_encode($decisionSupport['reasons']);
$dept=$erAlertRequested?'ER':$decisionSupport['department'];
$deptReason=$decisionSupport['department_reason'];
$overrideComment='';
$finalConfirmed=($isTemporaryEmergency||!empty($d['final_confirmation']))?1:0;
$overrideReason=$isTemporaryEmergency?'Temporary emergency case submitted for immediate ER referral.':trim((string)($d['dss_override_reason']??''));
if (empty($d['draft']) && $decisionSupport['recommended_category'] !== $decisionSupport['category'] && $overrideReason==='') {
    echo json_encode(['error'=>'A reason is required when the nurse changes or supplies the final DSS classification.']);exit;
}
if ($overrideReason!==''&&!$erAlertRequested) $overrideComment=$overrideReason;
if (!in_array($dept,hospitalDepartments($db),true)) {
    echo json_encode(['error'=>'Choose a valid hospital department before saving this triage record.']);
    exit;
}
$stat=empty($d['draft'])?($cls==='EMERGENCY'?'Referred':'Waiting'):'Draft';
$triagedAt=$stat==='Draft'?null:date('Y-m-d H:i:s');
$assignedDoctorId=null;
$disp=$dssCategory!==null&&$dssCategory<=2?'ER Referral':'OPD';
$nid =(int)($_SESSION['uid']??0);
$triageNurseName=trim((string)($_SESSION['name']??''));
$nurseNameStmt=$db->prepare("SELECT full_name FROM users WHERE id=? LIMIT 1");
if(!$nurseNameStmt){echo json_encode(['error'=>'Unable to verify triage nurse: '.$db->error]);exit;}
$nurseNameStmt->bind_param('i',$nid);
if(!$nurseNameStmt->execute()){echo json_encode(['error'=>'Unable to verify triage nurse: '.$nurseNameStmt->error]);exit;}
$nurseNameRow=$nurseNameStmt->get_result()->fetch_assoc();
$nurseNameStmt->close();
if($nurseNameRow&&trim((string)$nurseNameRow['full_name'])!==''){
    $triageNurseName=trim((string)$nurseNameRow['full_name']);
}
$dssAcuity=(string)$decisionSupport['acuity'];
$dssDepartment=(string)$decisionSupport['department'];
$dssAlert=(string)$decisionSupport['alert'];
$dssPriorityScore=(int)$decisionSupport['priority_score'];
$dssRecommendedCategory=$decisionSupport['recommended_category'];

// ============ 7. INSERT OR UPDATE TRIAGE RECORD ============
$triageColumns=[
    'nurse_id','triage_nurse_name','triaged_at','patient_id','patient_master_id','is_returning',
    'bp_systolic','bp_diastolic','heart_rate','respiratory_rate','temperature','spo2','weight','height','bmi',
    'primary_complaint','duration_value','duration_unit','additional_notes',
    'onset_type','gcs_eye','gcs_verbal','gcs_motor','gcs_total','gcs_untestable',
    'mews_bp','mews_hr','mews_rr','mews_temp','mews_spo2','mews_total',
    'ai_class','ai_confidence','ai_recommendation','ai_risk_signals',
    'department','department_reason','nurse_override_comment','nurse_confirmed','pwd',
    'dss_category','dss_acuity','dss_department','dss_alert','dss_priority_score','dss_recommended_category',
    'temporary_case_id','is_unidentified','submission_token','disposition','status','doctor_id'
];
$columnSql=implode(',',array_map(static function($column){return '`'.$column.'`';},$triageColumns));
if($resumeDraftId>0){
    $assignments=implode(',',array_map(static function($column){return '`'.$column.'`=?';},$triageColumns));
    $sql="UPDATE triage_records SET $assignments WHERE id=? AND status='Draft'";
}else{
    $sql="INSERT INTO triage_records ($columnSql) VALUES (".implode(',',array_fill(0,count($triageColumns),'?')).")";
}

$s2=$db->prepare($sql);
if(!$s2){$db->rollback();http_response_code(500);echo json_encode(['error'=>'Prepare triage: '.$db->error]);exit;}

$types = '';
$types .= 'issiii';   // nurse, nurse name, submission time, patient, master, is_returning
$types .= 'iiiididdd';// sys,dia,hr,rr,tmp,sp,wt,ht,bmi
$types .= 'siss';     // cmp,dv,du,nt
$types .= 's';        // onset
$types .= 'iiiis';    // gcs E,V,M,total, untestable components
$types .= 'iiiiii';   // mb,mh,mr,mt_,mo,mtot
    $types .= 'siss';     // cls,conf,rec,risk
    $types .= 'sssi';     // department,reason,override comment,confirmed
    $types .= 'i';       // pwd
    $types .= 'isssiisi'; // DSS recommendation/final, temporary ID, unidentified flag
    $types .= 's';        // idempotency token
    $types .= 'ssi';      // disp,stat, assigned doctor

if($resumeDraftId>0){
    $s2->bind_param($types.'i',
  $nid,$triageNurseName,$triagedAt,$pid,$masterId,$isReturning,
      $sys,$dia,$hr,$rr,$tmp,$sp,$wt,$ht,$bmi,
      $cmp,$dv,$du,$nt,
      $on,
      $gcsEye,$gcsVerbal,$gcsMotor,$gcsTotal,$gcsUntestable,
      $mb,$mh,$mr,$mt_,$mo,$mtot,
      $cls,$conf,$rec,$risk,
      $dept,$deptReason,$overrideComment,$finalConfirmed,
      $pwd,
      $dssCategory,$dssAcuity,$dssDepartment,$dssAlert,$dssPriorityScore,$dssRecommendedCategory,
      $temporaryCaseId,$isUnidentified,$submissionToken,
      $disp,$stat,$assignedDoctorId,$resumeDraftId
    );
}else{
    $s2->bind_param($types,
      $nid,$triageNurseName,$triagedAt,$pid,$masterId,$isReturning,
      $sys,$dia,$hr,$rr,$tmp,$sp,$wt,$ht,$bmi,
      $cmp,$dv,$du,$nt,
      $on,
      $gcsEye,$gcsVerbal,$gcsMotor,$gcsTotal,$gcsUntestable,
      $mb,$mh,$mr,$mt_,$mo,$mtot,
      $cls,$conf,$rec,$risk,
      $dept,$deptReason,$overrideComment,$finalConfirmed,
      $pwd,
      $dssCategory,$dssAcuity,$dssDepartment,$dssAlert,$dssPriorityScore,$dssRecommendedCategory,
      $temporaryCaseId,$isUnidentified,$submissionToken,
      $disp,$stat,$assignedDoctorId
    );
}
if(!$s2->execute()){
    $errorNumber=$s2->errno;
    $error=$s2->error;
    $s2->close();
    $db->rollback();
    if($errorNumber===1062&&respondWithExistingSubmission($db,$submissionToken))exit;
    http_response_code(500);echo json_encode(['error'=>'Insert triage: '.$error]);exit;
}
$tid=$resumeDraftId>0?$resumeDraftId:(int)$db->insert_id;
$s2->close();
writeAuditLog($db,$resumeDraftId>0?'patient_updated':'patient_added','patients',$pid,($resumeDraftId>0?'Updated':'Registered').' patient during triage: '.$fn.' '.$ln);
$triageAuditAction=$resumeDraftId===0?'triage_created':($stat==='Draft'?'triage_draft_updated':'triage_draft_submitted');
writeAuditLog($db,$triageAuditAction,'triage_records',$tid,($resumeDraftId>0?'Updated saved draft':'Created triage assessment').' for '.$fn.' '.$ln.' (patient #'.$pid.'); DSS recommended Category '.($dssRecommendedCategory??'requires review').'; nurse final Category '.($dssCategory??'not assigned').($overrideReason!==''?'; override reason: '.$overrideReason:''));

// ============ 8. Queue (DSS category and MEWS priority) ============
$qnum=0; $queueClass=null; $plabel='';
$needsRoutineQueue=$dssCategory!==null&&$dssCategory>=3&&$dssCategory<=5;
if($stat!=='Draft'&&$needsRoutineQueue) {
    try {
        addToQueue($tid,$cls,(bool)$pwd,$dssCategory,$priorityScore);
        $q=$db->prepare("SELECT queue_number,queue_class,priority FROM queue WHERE triage_id=? LIMIT 1");
        if(!$q)throw new RuntimeException($db->error);
        $q->bind_param('i',$tid);
        if(!$q->execute())throw new RuntimeException($q->error);
        if($qrow=$q->get_result()->fetch_assoc()){
            $qnum=(int)$qrow['queue_number'];
            $queueClass=$qrow['queue_class'];
            $plabel=$cls;
        }
        $q->close();
    } catch (Throwable $e) {
        $db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to add patient to queue: '.$e->getMessage()]);exit;
    }
}

if($stat!=='Draft'&&$dssCategory!==null&&$dssCategory>=1&&$dssCategory<=2){
    $emergencyInsert=$db->prepare("INSERT INTO emergency_queue (patient_id,triage_id,classified_at,emergency_status)
        VALUES (?,?,NOW(),'Pending')
        ON DUPLICATE KEY UPDATE triage_id=VALUES(triage_id)");
    if(!$emergencyInsert){
        $db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to prepare Emergency Queue entry: '.$db->error]);exit;
    }
    $emergencyInsert->bind_param('ii',$pid,$tid);
    if(!$emergencyInsert->execute()){
        $error=$emergencyInsert->error;$emergencyInsert->close();$db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to add the Emergency case to its queue: '.$error]);exit;
    }
    $newEmergencyCase=$emergencyInsert->affected_rows===1;
    $emergencyId=(int)$db->insert_id;
    $emergencyInsert->close();
    if($newEmergencyCase){
        $emergencyEvent=$db->prepare("INSERT INTO emergency_queue_events
            (emergency_id,event_type,new_value,changed_by,changed_at)
            VALUES (?,'classified','Pending',?,NOW())");
        if(!$emergencyEvent){
            $db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to prepare Emergency classification history: '.$db->error]);exit;
        }
        $emergencyEvent->bind_param('ii',$emergencyId,$nid);
        if(!$emergencyEvent->execute()){
            $error=$emergencyEvent->error;$emergencyEvent->close();$db->rollback();
            http_response_code(500);echo json_encode(['error'=>'Unable to record Emergency classification history: '.$error]);exit;
        }
        $emergencyEvent->close();
    }
}

// ============ 9. ER ALERT ============
if($erAlertRequested || ($dssCategory!==null && $dssCategory<=2)){
    $msg="EMERGENCY: $fn $ln | BP:{$sys}/{$dia} HR:{$hr} MEWS:{$mtot}";
    $s3=$db->prepare("INSERT INTO alert_logs (triage_id,message) VALUES (?,?)");
    if(!$s3){$db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to record emergency alert: '.$db->error]);exit;}
    $s3->bind_param('is',$tid,$msg);
    if(!$s3->execute()){$error=$s3->error;$s3->close();$db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to record emergency alert: '.$error]);exit;}
    $s3->close();
    $notificationMessage=json_encode([
        'type'=>'emergency',
        'classification'=>'EMERGENCY',
        'patient'=>trim($ln.', '.$fn),
        'mews'=>$mtot,
        'complaint'=>$cmp
    ],JSON_UNESCAPED_UNICODE);
    if($notificationMessage===false){
        $db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to prepare the ER arrival notification.']);exit;
    }
    $notification=$db->prepare("INSERT INTO notifications (type,message,patient_id) VALUES ('emergency',?,?)");
    if(!$notification){$db->rollback();http_response_code(500);echo json_encode(['error'=>'Unable to prepare the ER arrival notification: '.$db->error]);exit;}
    $notification->bind_param('si',$notificationMessage,$tid);
    if(!$notification->execute()){
        $error=$notification->error;$notification->close();$db->rollback();
        http_response_code(500);echo json_encode(['error'=>'Unable to create the ER arrival notification: '.$error]);exit;
    }
    $notification->close();
}

if(!$db->commit()){
    $error=$db->error;
    $db->rollback();
    http_response_code(500);echo json_encode(['error'=>'Unable to complete triage save: '.$error]);exit;
}

echo json_encode([
  'success'=>true,
  'id'=>$tid,
  'patient_id'=>$pid,
  'patient_master_id'=>$masterId,
  'is_returning'=>$isReturning,
  'temporary_case_id'=>$temporaryCaseId,
  'dss_category'=>$dssCategory,
  'dispatch_category'=>$dssCategory,
  'queue_priority_score'=>$priorityScore,
  'queue_number'=>$qnum?:null,
  'queue_code'=>$qnum?queueCode($queueClass,$qnum):'—',
  'priority_label'=>$plabel,
  'department'=>$dept
]);

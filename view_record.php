<?php
require_once 'includes/config.php';
requireLogin();
if(!isNurse()&&!isDepartmentNurse()&&!isDoctor()&&!isAdmin()&&!isChiefOfHospital()){
    http_response_code(403);
    exit('You are not authorized to view patient records.');
}
if(isDepartmentNurse()&&!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)){
    http_response_code(405);
    exit('Department patient records are read-only.');
}
$title='Triage Record';
$id=(int)($_GET['id']??0);
if(!$id){header('Location: '.(isDepartmentNurse()?'all_records.php':'nurse_dashboard.php'));exit;}
$backOrigin=trim((string)($_GET['back']??''));
$doctorBackView=is_string($_GET['view']??null)&&in_array($_GET['view'],['urgent','opd'],true)?$_GET['view']:'urgent';
$requestedDoctorBackPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$doctorBackPage=is_int($requestedDoctorBackPage)&&$requestedDoctorBackPage>0?$requestedDoctorBackPage:1;
$backPages=[
    'patient_log'=>'patient_log.php',
    'patient_registry'=>'patient_registry.php',
    'patient_queue'=>'patient_queue.php',
    'doctor_dashboard'=>'doctor_dashboard.php',
    'my_patients'=>'my_patients.php',
    'all_records'=>'all_records.php',
    'department_nurse'=>'department_nurse.php'
];
$backUrl=$backPages[$backOrigin]??null;
if($backOrigin==='doctor_dashboard'){
    $backUrl='doctor_dashboard.php?'.http_build_query(['view'=>$doctorBackView,'page'=>$doctorBackPage]);
}
if($backUrl===null){
    $backUrl=isDoctor()
        ?'doctor_dashboard.php'
        :(isNurse()?'nurse_dashboard.php':'all_records.php');
}

$db=db();
if(isDoctor()&&!doctorCanAccessTriage($db,$id,(int)($_SESSION['uid']??0))){
    http_response_code(403);
    exit('This patient record belongs to another department or is assigned to another doctor.');
}
try {
    ensurePatientOccupationColumn($db);
} catch (RuntimeException $e) {
    http_response_code(500);
    die('Unable to prepare patient occupation field: '.clean($e->getMessage()));
}
$reconcileError='';
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='reconcile_temporary') {
    requireNurse();
    $token=$_POST['csrf_token']??'';
    $last=formatPatientName((string)($_POST['last_name']??''));
    $first=formatPatientName((string)($_POST['first_name']??''));
    $middle=formatPatientName((string)($_POST['middle_name']??''));
    $newDob=trim((string)($_POST['date_of_birth']??''));
    $newSex=trim((string)($_POST['sex']??''));
    if (!validateCSRFToken($token)) {
        http_response_code(400);
        $reconcileError='Security token expired. Reload the page and try again.';
    } elseif ($last==='' || $first==='' || $newDob==='' || !dobOk($newDob) || !in_array($newSex,['Male','Female'],true)) {
        $reconcileError='Enter the patient’s name, a valid date of birth, and gender.';
    } else {
        $case=$db->prepare("SELECT patient_id,is_unidentified FROM triage_records WHERE id=? AND temporary_case_id IS NOT NULL");
        if(!$case){$reconcileError='Unable to prepare identity reconciliation: '.$db->error;}
        else{
            $case->bind_param('i',$id);
            if(!$case->execute()){$reconcileError='Unable to check temporary case: '.$case->error;}
            else{
                $caseRow=$case->get_result()->fetch_assoc();
                if(!$caseRow||!(int)$caseRow['is_unidentified']){$reconcileError='This record is not an unidentified temporary case.';}
                else{
                    $patientId=(int)$caseRow['patient_id'];
                    $patient=$db->prepare("SELECT address FROM patients WHERE id=?");
                    if(!$patient){$reconcileError='Unable to prepare patient lookup: '.$db->error;}
                    else{
                        $patient->bind_param('i',$patientId);
                        if(!$patient->execute()){$reconcileError='Unable to load temporary patient: '.$patient->error;}
                        else{
                            $patientRow=$patient->get_result()->fetch_assoc();
                            if(!$patientRow){$reconcileError='Temporary patient record not found.';}
                            else{
                                $dobDate=new DateTimeImmutable($newDob);
                                $age=(int)$dobDate->diff(new DateTimeImmutable('today'))->y;
                                $address=(string)($patientRow['address']??'');
                                if(!$db->begin_transaction()){$reconcileError='Unable to start identity reconciliation: '.$db->error;}
                                $failure=$reconcileError;
                                $master=$db->prepare("INSERT INTO patient_master (last_name,first_name,middle_name,date_of_birth,age,sex,address) VALUES (?,?,?,?,?,?,?)");
                                $updated=false;
                                if($master&&$failure===''){
                                    $master->bind_param('ssssiss',$last,$first,$middle,$newDob,$age,$newSex,$address);
                                    if($master->execute()){
                                        $masterId=(int)$db->insert_id;
                                        $updatePatient=$db->prepare("UPDATE patients SET patient_master_id=?,last_name=?,first_name=?,middle_name=?,date_of_birth=?,age=?,sex=? WHERE id=?");
                                        $updateTriage=$db->prepare("UPDATE triage_records SET patient_master_id=?,is_unidentified=0 WHERE id=? AND is_unidentified=1");
                                        if($updatePatient&&$updateTriage){
                                            $updatePatient->bind_param('issssisi',$masterId,$last,$first,$middle,$newDob,$age,$newSex,$patientId);
                                            $updateTriage->bind_param('ii',$masterId,$id);
                                            $updated=$updatePatient->execute()&&$updateTriage->execute()&&$updateTriage->affected_rows===1;
                                            if(!$updated)$failure=$updateTriage->error?:($updatePatient->error?:'The temporary case was changed before reconciliation.');
                                        }else{$failure=$db->error;}
                                    }else{$failure=$master->error;}
                                }elseif(!$master){$failure=$db->error;
                                }
                                if($updated&&$db->commit()){
                                    writeAuditLog($db,'temporary_identity_reconciled','triage_records',$id,'Temporary emergency case identity was reconciled');
                                    $reconcileBack=$backOrigin!==''?'&back='.rawurlencode($backOrigin):'';
                                    header('Location: view_record.php?id='.$id.$reconcileBack,true,303);
                                    exit;
                                }
                                $db->rollback();
                                $reconcileError='Unable to save the reconciled identity: '.($failure?:$db->error);
                            }
                        }
                    }
                }
            }
        }
    }
}
$departmentScope=isDepartmentNurse()?' AND '.departmentNurseTriageScopeSql((int)$_SESSION['uid']):'';
$stmt=$db->prepare("SELECT tr.*,pm.id AS resolved_patient_master_id,p.last_name,p.first_name,p.middle_name,p.date_of_birth,p.age AS patient_age,p.sex,p.address,pm.contact_number,pm.occupation,q.queue_number,q.queue_class,q.status AS q_status,q.priority,approver.full_name AS prescription_approver_name,triage_nurse.full_name AS nurse_account_name,assigned_doctor.full_name AS assigned_doctor_name FROM triage_records tr JOIN patients p ON tr.patient_id=p.id LEFT JOIN patient_master pm ON pm.id=COALESCE(tr.patient_master_id,p.patient_master_id) LEFT JOIN queue q ON q.triage_id=tr.id LEFT JOIN users approver ON approver.id=tr.prescription_approved_by LEFT JOIN users triage_nurse ON triage_nurse.id=tr.nurse_id LEFT JOIN users assigned_doctor ON assigned_doctor.id=tr.doctor_id WHERE tr.id=? $departmentScope");

if(!$stmt){header('Location: nurse_dashboard.php');exit;}

$stmt->bind_param('i',$id);
$stmt->execute();
$result=$stmt->get_result();

if(!$result){header('Location: nurse_dashboard.php');exit;}

$r=$result->fetch_assoc();
if(!$r&&isDepartmentNurse()){
    http_response_code(403);
    exit('This patient record is outside your department coverage.');
}
$stmt->close();

if(!is_array($r)||empty($r)){echo '<p style="padding:40px;color:red">Record not found.</p>';require_once 'includes/layout_bot.php';exit;}
if ((isAdmin() || isChiefOfHospital()) && ($r['status'] ?? '') === 'Draft') {
    http_response_code(403);
    exit('Draft assessments are available in the nurse station.');
}
$patientMasterId=(int)($r['resolved_patient_master_id']??0);
$patientId=(int)($r['patient_id']??0);
$recentPatientEncounters=[];
try{
    ensureTriageReferralSchema($db);
}catch(RuntimeException $error){
    http_response_code(500);
    die('Unable to prepare patient referral history: '.clean($error->getMessage()));
}
$historyScope=isDoctor()?' AND '.doctorTriageScopeSql((int)$_SESSION['uid'],'history_record'):'';
if(isDepartmentNurse())$historyScope=' AND '.departmentNurseTriageScopeSql((int)$_SESSION['uid'],'history_record');
$historySql=$patientMasterId>0
    ?"SELECT history_record.id,COALESCE(history_record.triaged_at,history_record.created_at) AS encounter_at,
            history_record.primary_complaint,history_record.dss_category,history_record.ai_class,
            history_record.disposition,history_record.status,u.full_name AS doctor_name,
            (SELECT GROUP_CONCAT(CONCAT(referral.to_department,' (',DATE_FORMAT(referral.referred_at,'%b %e, %Y %l:%i %p'),')') ORDER BY referral.referred_at SEPARATOR '; ')
                FROM triage_referrals referral WHERE referral.triage_id=history_record.id) AS referral_history
        FROM triage_records history_record JOIN patients history_patient ON history_patient.id=history_record.patient_id
        LEFT JOIN users u ON u.id=history_record.doctor_id
        WHERE COALESCE(history_record.patient_master_id,history_patient.patient_master_id)=?
            AND history_record.id<>? AND history_record.status<>'Draft' $historyScope
        ORDER BY COALESCE(history_record.triaged_at,history_record.created_at) DESC,history_record.id DESC LIMIT 10"
    :"SELECT history_record.id,COALESCE(history_record.triaged_at,history_record.created_at) AS encounter_at,
            history_record.primary_complaint,history_record.dss_category,history_record.ai_class,
            history_record.disposition,history_record.status,u.full_name AS doctor_name,
            (SELECT GROUP_CONCAT(CONCAT(referral.to_department,' (',DATE_FORMAT(referral.referred_at,'%b %e, %Y %l:%i %p'),')') ORDER BY referral.referred_at SEPARATOR '; ')
                FROM triage_referrals referral WHERE referral.triage_id=history_record.id) AS referral_history
        FROM triage_records history_record
        LEFT JOIN users u ON u.id=history_record.doctor_id
        WHERE history_record.patient_id=? AND history_record.id<>? AND history_record.status<>'Draft' $historyScope
        ORDER BY COALESCE(history_record.triaged_at,history_record.created_at) DESC,history_record.id DESC LIMIT 10";
$historyStmt=$db->prepare($historySql);
if(!$historyStmt){
    http_response_code(500);
    die('Unable to prepare patient encounter timeline: '.clean($db->error));
}
$historyParams=[$patientMasterId>0?$patientMasterId:$patientId,$id];
$historyTypes='ii';
$historyStmt->bind_param($historyTypes,...$historyParams);
if(!$historyStmt->execute()){
    http_response_code(500);
    die('Unable to load patient encounter timeline: '.clean($historyStmt->error));
}
$recentPatientEncounters=$historyStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$historyStmt->close();
writeAuditLog(
    $db,
    'patient_record_viewed',
    'triage_records',
    $id,
    'Viewed patient triage record for '.trim((string)($r['first_name']??'').' '.(string)($r['last_name']??''))
);

// Safely extract all values with defaults - ensure $r is array first
if (!is_array($r)) {
    $r = [];
}
$cls=isset($r['ai_class'])&&is_string($r['ai_class'])?$r['ai_class']:'OPD';
$mt=isset($r['mews_total'])?(int)$r['mews_total']:0;
$age=calculatePatientAge($r['date_of_birth']??null);
if($age===null&&isset($r['patient_age'])&&is_numeric($r['patient_age'])&&(int)$r['patient_age']>0){
    $age=(int)$r['patient_age'];
}
$risks=(isset($r['ai_risk_signals'])&&is_string($r['ai_risk_signals']))
       ?json_decode($r['ai_risk_signals'],true)?:[]
       :[];
$risks=simplifyDecisionSupportReasons($risks);
// Patient fields
$last_name=isset($r['last_name'])?$r['last_name']:'Unknown';
$first_name=isset($r['first_name'])?$r['first_name']:'Patient';
$middle_name=isset($r['middle_name'])?$r['middle_name']:'';
$sex=isset($r['sex'])&&trim((string)$r['sex'])!==''?$r['sex']:'Not recorded';
$dob=isset($r['date_of_birth'])?$r['date_of_birth']:'';
$address=isset($r['address'])?$r['address']:'';
$contact_number=isset($r['contact_number'])?$r['contact_number']:'';
$occupation=isset($r['occupation'])?$r['occupation']:'';
// Queue fields
$queue_number=isset($r['queue_number'])?$r['queue_number']:'';
$queue_code=queueCode($r['queue_class']??null,$queue_number,$r['dss_category']??$r['ai_class']??null);
$q_status=isset($r['q_status'])?$r['q_status']:'';
$isEmergencyCase=strtoupper((string)($r['ai_class']??''))==='EMERGENCY'
    || (isset($r['dss_category'])&&(int)$r['dss_category']>=1&&(int)$r['dss_category']<=2);
// Vitals
$bp_systolic=isset($r['bp_systolic'])?(int)$r['bp_systolic']:0;
$bp_diastolic=isset($r['bp_diastolic'])?(int)$r['bp_diastolic']:0;
$heart_rate=isset($r['heart_rate'])?(int)$r['heart_rate']:0;
$respiratory_rate=isset($r['respiratory_rate'])?(int)$r['respiratory_rate']:0;
$temperature=isset($r['temperature'])?(float)$r['temperature']:0;
$spo2=isset($r['spo2'])?(int)$r['spo2']:0;
$weight=isset($r['weight'])?(float)$r['weight']:0;
$height=isset($r['height'])?(float)$r['height']:0;
$bmi=isset($r['bmi'])?(float)$r['bmi']:0;
// Other
$primary_complaint=isset($r['primary_complaint'])?$r['primary_complaint']:'';
$duration_value=isset($r['duration_value'])?$r['duration_value']:'';
$duration_unit=isset($r['duration_unit'])?$r['duration_unit']:'';
$duration_text=formatQuantityWithUnit($duration_value,$duration_unit);
$additional_notes=isset($r['additional_notes'])?$r['additional_notes']:'';
$onset_type=isset($r['onset_type'])?$r['onset_type']:'';
$department=isset($r['department'])&&trim((string)$r['department'])!==''?$r['department']:'Not recorded';
$department_reason=isset($r['department_reason'])?$r['department_reason']:'';
$nurse_override_comment=isset($r['nurse_override_comment'])?$r['nurse_override_comment']:'';
$normalizeDisplayText=static function($value){
    return strtolower(rtrim(trim((string)$value)," \t\n\r\0\x0B.!?"));
};
$normalizedDepartmentReason=$normalizeDisplayText($department_reason);
$normalizedNurseNote=$normalizeDisplayText($nurse_override_comment);
$nurseNoteDuplicatesReason=$normalizedNurseNote!==''&&$normalizedNurseNote===$normalizedDepartmentReason;
$risks=array_values(array_filter($risks,static function($risk)use($normalizedDepartmentReason,$normalizedNurseNote){
    $risk=trim((string)$risk);
    $normalizedRisk=strtolower(rtrim($risk," \t\n\r\0\x0B.!?"));
    if($risk===''||($normalizedDepartmentReason!==''&&$normalizedRisk===$normalizedDepartmentReason)||($normalizedNurseNote!==''&&$normalizedRisk===$normalizedNurseNote))return false;
    if(stripos($risk,'No automatic category')===0)return false;
    if(stripos($risk,'GCS could not be calculated')===0)return false;
    if(stripos($risk,'GCS could not be calculated')!==false)return false;
    if(stripos($risk,'Nurse-selected final DSS category')!==false)return false;
    if(stripos($risk,'nurse review is required')!==false&&stripos($risk,'Nurse-selected final DSS category')===false)return false;
    return $normalizedNurseNote===''||strpos($risk,'Nurse-selected final DSS category:')!==0||strpos(strtolower($risk),$normalizedNurseNote)===false;
}));
$disposition=isset($r['disposition'])?$r['disposition']:'OPD';
$diagnosis=isDoctor() ? (string)($r['diagnosis'] ?? $r['doctor_notes'] ?? '') : '';
$assessmentNotes=isDoctor() ? (string)($r['doctor_assessment_notes'] ?? '') : '';
$testsProcedures=isset($r['tests_procedures'])?$r['tests_procedures']:'';
$followUpInstructions=isset($r['follow_up_instructions'])?$r['follow_up_instructions']:'';
$prescription=isset($r['prescription'])?$r['prescription']:'';
$prescriptionApproved=!empty($r['prescription_approved_by'])&&!empty($r['prescription_approved_at']);
$status=isset($r['status'])?$r['status']:'';
if($status==='Draft')$disposition='Not assessed';
// MEWS scores
$mews_bp=isset($r['mews_bp'])?(int)$r['mews_bp']:0;
$mews_hr=isset($r['mews_hr'])?(int)$r['mews_hr']:0;
$mews_rr=isset($r['mews_rr'])?(int)$r['mews_rr']:0;
$mews_temp=isset($r['mews_temp'])?(int)$r['mews_temp']:0;
$mews_spo2=isset($r['mews_spo2'])?(int)$r['mews_spo2']:0;
$isTemporaryCase=!empty($r['temporary_case_id']);
$bpNotRecorded=$bp_systolic===0&&$bp_diastolic===0;
$hrNotRecorded=$heart_rate===0;
$rrNotRecorded=$respiratory_rate===0;
$temperatureNotRecorded=(float)$temperature===0.0;
$spo2NotRecorded=$spo2===0;
$weightNotRecorded=(float)$weight===0.0;
$heightNotRecorded=(float)$height===0.0;
$bmiNotRecorded=(float)$bmi===0.0;
$mewsNotCalculated=$bp_systolic===0||$heart_rate===0||$respiratory_rate===0||(float)$temperature===0.0||$spo2===0;
$durationDisplay=(int)$duration_value>0&&$duration_text!==''?$duration_text:'Not recorded';

require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <h2>Record #<?= $id ?></h2>
    <div style="margin-top:3px;color:var(--t2);font-size:12px">Recorded: <?= clean(formatTriageRecordDateTime($r['created_at']??null)) ?></div>
  </div>
  <div class="tb-r">
    <a href="<?= clean($backUrl) ?>" class="btn b-ghost">← Back</a>
    <?php if(isDoctor()&&$q_status==='Called'): ?>
    <a href="consult.php?id=<?= $id ?>&amp;return_view=<?= clean($doctorBackView) ?>&amp;return_page=<?= $doctorBackPage ?>" class="btn b-blue">Start Consultation</a>
    <?php endif; ?>
    <?php if(isDoctor()&&in_array($status,['In Consultation','In Progress'],true)
        &&(int)($r['doctor_id']??0)===(int)($_SESSION['uid']??0)): ?>
    <a href="consult.php?id=<?= $id ?>&amp;return_view=<?= clean($doctorBackView) ?>&amp;return_page=<?= $doctorBackPage ?>" class="btn b-blue">Return to Consultation</a>
    <?php endif; ?>
    <?php if(isDoctor()&&in_array($status,['Done','Completed'],true)
        &&(int)($r['doctor_id']??0)===(int)($_SESSION['uid']??0)): ?>
    <a href="consult.php?id=<?= $id ?>&amp;reopen=1&amp;return_view=<?= clean($doctorBackView) ?>&amp;return_page=<?= $doctorBackPage ?>" class="btn b-blue">Edit / Approve Prescription</a>
    <?php endif; ?>
  </div>
</div>
<div class="body">
<div class="record-layout" style="display:grid;grid-template-columns:1fr 290px;gap:17px;align-items:start">
<div>
  <div class="card">
    <div class="ch"><h3>Patient</h3></div>
    <div class="cb">
      <div class="g3">
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">FULL NAME</div><div style="font-size:15px;font-weight:700"><?= clean(formatPatientName($last_name.', '.$first_name.' '.$middle_name)) ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">DOB / AGE</div><div style="font-weight:600"><?= $dob?:'—' ?> (<?= $age===null?'—':$age ?> yrs)</div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">GENDER</div><div style="font-weight:600"><?= $sex ?></div></div>
      </div>
      <div style="margin-top:12px;font-size:14px"><strong>Doctor in charge</strong> <span><?= clean(trim((string)($r['assigned_doctor_name']??''))?:'Not assigned') ?></span></div>
      <?php $recordEndorsedBy=triageNurseDisplayName($r['nurse_account_name']??'',$r['triage_nurse_name']??''); ?>
      <?php if($status!=='Draft'&&$recordEndorsedBy!==''): ?><div style="margin-top:10px;font-size:12px;color:var(--t2)"><strong>Endorsed By:</strong> <?= clean($recordEndorsedBy) ?> · <?= clean(formatTriageRecordDateTime($r['triaged_at']??$r['created_at']??null)) ?></div><?php endif; ?>
      <?php if(!empty($r['temporary_case_id'])): ?>
      <div class="alert danger" role="alert" style="margin-top:12px;margin-bottom:0"><strong>Emergency referral.</strong> Temporary case ID: <?= clean($r['temporary_case_id']) ?><?= !empty($r['is_unidentified'])?' — patient identity pending.':' — patient identity reconciled.' ?></div>
      <?php endif; ?>
      <div class="g4" style="margin-top:10px">
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">ADDRESS</div><div><?= clean($address?:'—') ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">CONTACT NUMBER</div><div><?= clean($contact_number?:'—') ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">OCCUPATION</div><div><?= clean($occupation?:'—') ?></div></div>
      </div>
    </div>
  </div>
    <?php if($recentPatientEncounters): ?>
    <div class="card patient-encounters">
      <div class="ch"><h3>Recent Patient History</h3></div>
      <div class="table-scroll"><table class="tbl">
        <thead><tr><th>Date / Time</th><th>Complaint</th><th>Classification</th><th>Doctor / Disposition</th><th>Referral History</th><th>Status</th><th></th></tr></thead>
        <tbody><?php foreach($recentPatientEncounters as $historyEncounter):
          $historyClass=$historyEncounter['dss_category']!==null&&$historyEncounter['dss_category']!==''?triageCategoryLabel($historyEncounter['dss_category']):triageClassLabel($historyEncounter['ai_class']);
        ?>
          <tr>
            <td><?= clean(formatTriageRecordDateTime($historyEncounter['encounter_at']??null)) ?></td>
            <td><?= clean($historyEncounter['primary_complaint']?:'Not recorded') ?></td>
            <td><?= clean($historyClass) ?></td>
            <td><?= clean($historyEncounter['doctor_name']?:'Not recorded') ?><div style="font-size:11px;color:var(--t2)"><?= clean($historyEncounter['disposition']?:'Not recorded') ?></div></td>
            <td><?= clean($historyEncounter['referral_history']?:'None recorded') ?></td>
            <td><?= clean($historyEncounter['status']?:'Not recorded') ?></td>
            <td><a class="btn b-ghost" style="padding:5px 9px;font-size:12px" href="view_record.php?id=<?= (int)$historyEncounter['id'] ?>&amp;back=<?= clean($backOrigin?:'all_records') ?><?= $backOrigin==='doctor_dashboard'?'&amp;view='.clean($doctorBackView).'&amp;page='.$doctorBackPage:'' ?>">View record</a></td>
          </tr>
        <?php endforeach; ?></tbody>
      </table></div>
    </div>
    <?php endif; ?>
    <?php if(!empty($r['is_unidentified'])&&isNurse()): ?>
    <div class="card">
      <div class="ch"><h3>Identify Patient</h3></div>
      <div class="cb">
        <?php if($reconcileError): ?><div class="alert danger" data-snackbar="error"><?= clean($reconcileError) ?></div><?php endif; ?>
        <p style="font-size:13px;color:var(--t2);margin-bottom:12px">Enter the patient's identity to link it with this temporary emergency record.</p>
        <form method="POST">
          <input type="hidden" name="action" value="reconcile_temporary">
          <?= csrfField() ?>
          <div class="g2 reconcile-form-grid">
            <div class="fg"><label>Last Name</label><input name="last_name" required maxlength="100"></div>
            <div class="fg"><label>First Name</label><input name="first_name" required maxlength="100"></div>
            <div class="fg"><label>Middle Name</label><input name="middle_name" maxlength="100"></div>
            <div class="fg">
              <label for="reconcile_dob_year">Date of Birth</label>
              <div class="date-picker-controls" data-date-controls="reconcile_dob">
                <select id="reconcile_dob_year" aria-label="Birth year" aria-required="true" data-date-part="year"></select>
                <select id="reconcile_dob_month" aria-label="Birth month" aria-required="true" data-date-part="month"></select>
                <select id="reconcile_dob_day" aria-label="Birth day" aria-required="true" data-date-part="day"></select>
              </div>
              <input type="hidden" name="date_of_birth" id="reconcile_dob" data-date-picker data-date-required="true" data-min-date="<?= DOB_MIN ?>" data-max-date="<?= DOB_MAX ?>">
            </div>
            <div class="fg"><label>Gender</label><select name="sex" required><option value="">Select</option><option>Male</option><option>Female</option></select></div>
          </div>
          <div class="reconcile-form-actions">
            <button type="submit" class="btn b-blue">Update Patient Information</button>
          </div>
        </form>
      </div>
    </div>
    <?php endif; ?>
  <div class="card">
    <div class="ch"><h3>Vital Signs</h3></div>
    <div class="cb">
      <?php
      $s=$bp_systolic;$d_=$bp_diastolic;
      $bpAssessment=$bpNotRecorded?['level'=>'']:bloodPressureAssessment($s,$d_);
      $hrAssessment=$hrNotRecorded?['level'=>'']:vitalSignAssessment('heart_rate',$heart_rate);
      $temperatureAssessment=$temperatureNotRecorded?['level'=>'']:vitalSignAssessment('temperature',$temperature);
      $spo2Assessment=$spo2NotRecorded?['level'=>'']:vitalSignAssessment('spo2',$spo2);
      $respiratoryAssessment=$rrNotRecorded?['level'=>'']:vitalSignAssessment('respiratory_rate',$respiratory_rate);
      $bpc=vitalSignCardClass($bpAssessment['level']);
      $hrc=vitalSignCardClass($hrAssessment['level']);
      $tpc=vitalSignCardClass($temperatureAssessment['level']);
      $spc=vitalSignCardClass($spo2Assessment['level']);
      ?>
      <div class="g4 mb">
        <div class="vb <?= $bpc ?>"><label>Blood Pressure</label><div style="font-size:22px;font-weight:800"><?= $bpNotRecorded?'Not recorded':$s.'/'.$d_ ?></div><?php if(!$bpNotRecorded): ?><div class="vu">mmHg</div><?php endif; ?></div>
        <div class="vb <?= $hrc ?>"><label>Heart Rate</label><div style="font-size:22px;font-weight:800"><?= $hrNotRecorded?'Not recorded':$heart_rate ?></div><?php if(!$hrNotRecorded): ?><div class="vu">bpm</div><?php endif; ?></div>
        <div class="vb <?= $tpc ?>"><label>Temp</label><div style="font-size:22px;font-weight:800"><?= $temperatureNotRecorded?'Not recorded':$temperature ?></div><?php if(!$temperatureNotRecorded): ?><div class="vu">°C</div><?php endif; ?></div>
        <div class="vb <?= $spc ?>"><label>SpO₂</label><div style="font-size:22px;font-weight:800"><?= $spo2NotRecorded?'Not recorded':$spo2 ?></div><?php if(!$spo2NotRecorded): ?><div class="vu">%</div><?php endif; ?></div>
      </div>
      <div class="g4">
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">RESP. RATE</div><div style="font-weight:700;color:<?= vitalAssessmentColor($respiratoryAssessment['level']) ?>"><?= $rrNotRecorded?'Not recorded':$respiratory_rate.'/min' ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">WEIGHT</div><div style="font-weight:700"><?= $weightNotRecorded?'Not recorded':$weight.' kg' ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">HEIGHT</div><div style="font-weight:700"><?= $heightNotRecorded?'Not recorded':$height.' cm' ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">BMI</div><div style="font-weight:700"><?= $bmiNotRecorded?'Not recorded':$bmi ?></div></div>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="ch"><h3>Complaint &amp; History</h3></div>
    <div class="cb">
      <div class="g2 mb">
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">CHIEF COMPLAINT</div><div style="font-size:15px;font-weight:700"><?= clean($primary_complaint?:($isTemporaryCase||$status==='Draft'?'Not recorded':'—')) ?></div></div>
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:3px">DURATION</div><div style="font-weight:600"><?= clean($durationDisplay) ?></div></div>
      </div>
      <div style="margin-bottom:10px"><div style="font-size:11px;color:var(--t2);margin-bottom:3px">NOTES</div>
        <div style="background:var(--bg3);border:1px solid var(--border);border-radius:6px;padding:9px;font-size:13px"><?= nl2br(clean($additional_notes?:($status==='Draft'?'Not recorded':'—'))) ?></div>
      </div>
      <div class="g2">
        <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">ONSET</div><div style="font-weight:600"><?= clean($onset_type?:'Not recorded') ?></div></div>
      </div>
    </div>
  </div>
  <?php if($diagnosis||$assessmentNotes||$testsProcedures||$followUpInstructions||$prescription): ?>
  <div class="card">
    <div class="ch"><h3>Doctor's Assessment &amp; Treatment</h3></div>
    <div class="cb">
      <?php if($diagnosis): ?><div class="mb"><strong>Diagnosis</strong><?php if(!empty($r['diagnosed_at'])): ?> <small><?= clean(formatTriageRecordDateTime($r['diagnosed_at'])) ?></small><?php endif; ?><div class="record-notes"><?= nl2br(clean($diagnosis)) ?></div></div><?php endif; ?>
      <?php if($assessmentNotes): ?><div class="mb"><strong>Doctor notes</strong><div class="record-notes"><?= nl2br(clean($assessmentNotes)) ?></div></div><?php endif; ?>
      <?php if($testsProcedures): ?><div class="mb"><strong>Recommended tests / procedures</strong><div class="record-notes"><?= nl2br(clean($testsProcedures)) ?></div></div><?php endif; ?>
      <?php if($followUpInstructions): ?><div class="mb"><strong>Follow-up instructions</strong><div class="record-notes"><?= nl2br(clean($followUpInstructions)) ?></div></div><?php endif; ?>
      <?php if($prescription): ?>
      <div class="mb"><strong>Prescription / plan</strong><div class="record-notes"><?= nl2br(clean($prescription)) ?></div>
        <?php if($prescriptionApproved): ?>
          <div style="margin-top:8px;font-size:12px;color:var(--green2,#15803d)">Approved by <?= clean((string)($r['prescription_approver_name']?:'Doctor')) ?> · <?= clean(date('M j, Y g:i A',strtotime($r['prescription_approved_at']))) ?></div>
        <?php else: ?>
          <div style="margin-top:8px;font-size:12px;color:var(--orange2)">Awaiting Doctor approval.</div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div style="margin-top:10px;font-size:12px;color:var(--t2)">Final Disposition: <strong><?= $disposition ?></strong> &nbsp;|&nbsp; Status: <strong><?= $status ?></strong></div>
    </div>
  </div>
  <?php endif; ?>
</div>
<div>
  <div class="rp">
    <h3>Triage Result</h3>
    <?php if($status==='Draft'): ?>
    <div class="dss-box">
      <div class="dss-title">Assessment pending</div>
      <div class="dss-note">No triage classification or MEWS score has been assigned. Record verified symptoms and observations, then resume and submit this draft for assessment.</div>
    </div>
    <?php else: ?>
    <?php
    $recordCategory=(int)($r['dss_category']??0);
    $recommendedCategory=(int)($r['dss_recommended_category']??0);
    $isDssRecord=!empty($r['dss_category']);
    $recordLabel=$recordCategory?triageCategoryLabel($recordCategory):triageClassLabel($cls);
    $recommendedLabel=$recommendedCategory?triageCategoryLabel($recommendedCategory):'';
    $gcsComponents='E'.($r['gcs_eye']??'—').' V'.($r['gcs_verbal']??'—').' M'.($r['gcs_motor']??'—');
    $gcsDisplay=(int)($r['gcs_total']??0)>0?'GCS '.(int)$r['gcs_total'].'/15 ('.$gcsComponents.')'
        :(!empty($r['gcs_untestable'])?'Legacy unscored components: '.$r['gcs_untestable']:'Not recorded');
    ?>
    <div class="cls-main <?= $recordCategory>0&&$recordCategory<=2?'ce':($recordCategory<=4&&$recordCategory>0?'cu':'cn') ?>"><?= $recordCategory?clean(triageCategoryLabel($recordCategory)):clean(triageClassLabel($cls)) ?></div>
    <?php if($recordCategory): ?>
    <div class="cls-sub"><?= [1=>'Immediate',2=>'Within 10 minutes',3=>'Within 30 minutes',4=>'Within 60 minutes',5=>'Within 120 minutes'][$recordCategory]??'' ?></div>
    <?php endif; ?>
    <?php if($isDssRecord): ?>
    <div class="dss-box">
      <div class="dss-title">DSS Assessment <span>Decision Support</span></div>
      <?php if($recommendedCategory===0||$recommendedLabel!==$recordLabel): ?>
      <div class="dss-line"><span>Recommended classification</span><strong><?= $recommendedCategory?clean(triageCategoryLabel($recommendedCategory)):'Not recorded' ?></strong></div>
      <?php endif; ?>
      <div class="dss-line"><span>GCS</span><strong><?= clean($gcsDisplay) ?></strong></div>
      <div class="dss-line"><span>Suggested department</span><strong><?= clean($r['dss_department']?:'Not recorded') ?></strong></div>
      <div class="dss-line"><span>Suggested action</span><strong><?= clean(str_replace('_',' ',$r['dss_alert']?:'NONE')) ?></strong></div>
    </div>
    <?php endif; ?>
    <?php if($risks): ?>
    <div class="risk-list" style="margin-bottom:12px"><h4>Risks</h4>
      <?php foreach($risks as $i=>$sg): ?>
      <div class="ri"><div class="rd <?= $i<2?'dr':'do' ?>"></div><span><?= clean($sg) ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div style="margin-bottom:12px">
      <?php 
      $mewsComponents = [
        ['Systolic BP',$mews_bp,'systolic_bp',$bp_systolic],
        ['Heart Rate',$mews_hr,'heart_rate',$heart_rate],
        ['Respiratory Rate',$mews_rr,'respiratory_rate',$respiratory_rate],
        ['Temperature',$mews_temp,'temperature',$temperature],
        ['SpO₂',$mews_spo2,'spo2',$spo2]
      ];
      $missingVitalParameters=[];
      if($bpNotRecorded)$missingVitalParameters[]='systolic_bp';
      if($hrNotRecorded)$missingVitalParameters[]='heart_rate';
      if($rrNotRecorded)$missingVitalParameters[]='respiratory_rate';
      if($temperatureNotRecorded)$missingVitalParameters[]='temperature';
      if($spo2NotRecorded)$missingVitalParameters[]='spo2';
      foreach($mewsComponents as [$label,$score,$parameter,$value]):
        $assessmentValue=in_array($parameter,$missingVitalParameters,true)?null:$value;
        $assessment=vitalSignAssessment($parameter,$assessmentValue);
        $direction=mewsDirectionLabel($parameter,$assessmentValue,$parameter==='systolic_bp'?$bp_diastolic:null);
        $assessment=$parameter==='systolic_bp'
            ?bloodPressureAssessment($bp_systolic,$bp_diastolic)
            :$assessment;
        $scoreColorClass=$score>=3?'critical':($score>0?'warning':'zero');
        $hasRecordedValue=$assessmentValue!==null&&$assessmentValue!==''&&is_numeric($assessmentValue)&&(float)$assessmentValue>0;
        $isCriticalVital=$hasRecordedValue&&isCriticalMewsVital($parameter,$assessmentValue);
        $directionColorClass=$isCriticalVital||$assessment['level']==='r'
            ?'critical'
            :($assessment['level']==='y'?'p':'normal');
      ?>
      <div class="mews-row"><span><?= clean($label) ?></span><span class="mews-sc"><?php if($direction==='Not recorded'): ?>—<?php else: ?><span class="mews-component-score <?= $scoreColorClass ?>"><?= (int)$score ?></span> - <span class="mews-direction <?= $directionColorClass ?>"><?= clean($direction) ?></span><?php endif; ?></span></div>
      <?php endforeach; ?>
      <div class="mews-tot">
        <span class="mews-total-title">MEWS</span>
        <span class="mews-total-value">
          <span class="mews-num <?= $mewsNotCalculated?'mn':mewsScoreClass($mt) ?>"><?= $mewsNotCalculated?'—':$mt ?></span>
          <?php if(!$mewsNotCalculated): ?><span class="mews-risk-label <?= mewsScoreClass($mt) ?>"><?= clean(mewsRiskLabel($mt)) ?></span><?php endif; ?>
        </span>
      </div>
    </div>
    <div style="margin-bottom:12px">
      <div style="font-size:11px;color:var(--t2);margin-bottom:5px;text-transform:uppercase;font-weight:700">Disposition</div>
      <span class="pill <?= $disposition==='ER Referral'?'per':'pop' ?>" style="font-size:13px;padding:5px 13px"><?= $disposition ?></span>
    </div>
    <?php if(!$isTemporaryCase&&!$isEmergencyCase): ?>
    <div style="margin-bottom:12px;background:rgba(37,99,235,.1);border:1px solid var(--blue);border-radius:7px;padding:10px 13px">
      <div style="font-size:11px;color:var(--blue2);font-weight:700;margin-bottom:3px">QUEUE POSITION</div>
      <div style="font-size:24px;font-weight:800;color:var(--blue2)"><?= clean($queue_code) ?></div>
      <div style="font-size:12px;color:var(--t2)"><?= clean($q_status) ?></div>
    </div>
    <?php endif; ?>
    <div class="dept-box" style="margin-top:12px">
      <div class="dept-line"><span>DEPARTMENT</span><strong><?= clean($department) ?></strong></div>
      <?php if($department_reason): ?><div class="dept-line"><span>REASON</span><strong><?= clean($department_reason) ?></strong></div><?php endif; ?>
      <?php if($nurse_override_comment&&!$nurseNoteDuplicatesReason): ?><div class="dept-line"><span>NURSE NOTE</span><strong><?= clean($nurse_override_comment) ?></strong></div><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
</div></div>
<?php require_once 'includes/layout_bot.php'; ?>

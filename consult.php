<?php
require_once 'includes/config.php';
requireDoctor();
$title = 'Patient Consultation';
$id = (int)($_GET['id']??0);
$returnView=is_string($_GET['return_view']??null)&&in_array($_GET['return_view'],['urgent','opd'],true)?$_GET['return_view']:'urgent';
$requestedReturnPage=filter_var($_GET['return_page']??1,FILTER_VALIDATE_INT);
$returnPage=is_int($requestedReturnPage)&&$requestedReturnPage>0?$requestedReturnPage:1;
$returnQueueUrl='doctor_dashboard.php?'.http_build_query(['view'=>$returnView,'page'=>$returnPage]);
$returnQueueLabel=$returnView==='urgent'?'Urgent Queue':'Non-Urgent Queue';
if (!$id) { header('Location: doctor_dashboard.php'); exit; }

$db = db();
$doctorId = (int)$_SESSION['uid'];
if (!$db->begin_transaction()) {
    die('Unable to begin consultation: '.clean($db->error));
}
// Get patient data with proper error handling
$routine=routineTriageSql();
$stmt = $db->prepare("SELECT tr.*,$routine AS routine_case,p.last_name,p.first_name,p.middle_name,p.date_of_birth,p.sex,p.address,triage_nurse.full_name AS nurse_account_name FROM triage_records tr JOIN patients p ON tr.patient_id=p.id LEFT JOIN users triage_nurse ON triage_nurse.id=tr.nurse_id WHERE tr.id=? FOR UPDATE");
if (!$stmt) {
    header('Location: doctor_dashboard.php');
    exit;
}

$stmt->bind_param('i', $id);
$stmt->execute();
$result = $stmt->get_result();

if (!$result) {
    header('Location: doctor_dashboard.php');
    exit;
}

$r = $result->fetch_assoc();
$stmt->close();
if(!$r || !doctorCanAccessTriage($db,$id,$doctorId)){
    $db->rollback();
    http_response_code(403);
    exit('This patient record is assigned to another doctor or department.');
}
$completedEncounter=is_array($r)&&in_array($r['status']??'', ['Done','Completed'], true);
$reopeningCompleted=$completedEncounter
    &&($_GET['reopen']??'')==='1';

if(!$r['routine_case']){
    $db->rollback();
    header('Location: emergency_queue.php');
    exit;
}
if(isEmergencyDepartment($r['department']??'')) {
    $returnQueueUrl='my_patients.php';
    $returnQueueLabel='Patients';
}
if(!$completedEncounter&&!in_array($r['status'],['Called','In Consultation','In Progress'],true)){
    $db->rollback();
    http_response_code(409);
    exit('The department nurse must call this patient before you can start the consultation.');
}

// Extra safety check - ensure $r is an array
if (!is_array($r) || empty($r) || !isset($r['last_name']) || !isset($r['first_name'])) {
    header('Location: doctor_dashboard.php');
    exit;
}

if($completedEncounter&&!$reopeningCompleted){
    header('Location: view_record.php?id='.$id);
    exit;
}
if($reopeningCompleted&&(int)($r['doctor_id']??0)!==(int)($_SESSION['uid']??0)){
    http_response_code(403);
    exit('Only the Doctor who completed this encounter can reopen it for prescription editing.');
}
$consultationStarted=false;
$consultationStarted=$r['status']!=='In Consultation'||(int)($r['doctor_id']??0)!==$doctorId;
$queueUpdate=$db->prepare("UPDATE queue SET status='In Consultation',called_at=COALESCE(called_at,NOW()) WHERE triage_id=?");
if(!$queueUpdate){$db->rollback();die('Unable to update queue status: '.clean($db->error));}
$queueUpdate->bind_param('i',$id);
if(!$queueUpdate->execute()){$error=$queueUpdate->error;$queueUpdate->close();$db->rollback();die('Unable to update queue status: '.clean($error));}
$queueUpdate->close();
$triageUpdate=$db->prepare("UPDATE triage_records SET status='In Consultation',doctor_id=?,seen_at=COALESCE(seen_at,NOW()),done_at=NULL WHERE id=?");
if(!$triageUpdate){$db->rollback();die('Unable to update patient status: '.clean($db->error));}
$triageUpdate->bind_param('ii',$doctorId,$id);
if(!$triageUpdate->execute()){$error=$triageUpdate->error;$triageUpdate->close();$db->rollback();die('Unable to update patient status: '.clean($error));}
$triageUpdate->close();
if(!$db->commit()){$db->rollback();die('Unable to start consultation: '.clean($db->error));}
$consultationAction=$reopeningCompleted
    ?'consultation_reopened'
    :(!$consultationStarted?'consultation_viewed':'consultation_started');
$consultationActivity=$reopeningCompleted
    ?'reopened'
    :($consultationAction==='consultation_started'?'started':'viewed');
writeAuditLog(
    $db,
    $consultationAction,
    'triage_records',
    $id,
    'Doctor '.$consultationActivity.' consultation for '.trim((string)$r['first_name'].' '.(string)$r['last_name'])
);

// Safely extract values with defaults - ensure $r is array first
if (!is_array($r)) {
    $r = [];
}
$cls   = isset($r['ai_class']) && is_string($r['ai_class']) ? $r['ai_class'] : 'OPD';
$mt    = isset($r['mews_total']) ? (int)$r['mews_total'] : 0;
$patientAge=calculatePatientAge($r['date_of_birth']??null);
$age=$patientAge===null?'—':$patientAge;
$risks = (isset($r['ai_risk_signals']) && is_string($r['ai_risk_signals'])) 
         ? json_decode($r['ai_risk_signals'], true) ?: [] 
         : [];
$risks = simplifyDecisionSupportReasons($risks);

// Ensure required patient fields exist
$last_name = isset($r['last_name']) ? $r['last_name'] : 'Unknown';
$first_name = isset($r['first_name']) ? $r['first_name'] : 'Patient';
$middle_name = isset($r['middle_name']) ? $r['middle_name'] : '';
$sex = isset($r['sex']) ? $r['sex'] : '—';
$dob = isset($r['date_of_birth']) ? $r['date_of_birth'] : '';
$address = isset($r['address']) ? $r['address'] : '';
$bp_systolic = isset($r['bp_systolic']) ? (int)$r['bp_systolic'] : 0;
$bp_diastolic = isset($r['bp_diastolic']) ? (int)$r['bp_diastolic'] : 0;
$heart_rate = isset($r['heart_rate']) ? (int)$r['heart_rate'] : 0;
$respiratory_rate = isset($r['respiratory_rate']) ? (int)$r['respiratory_rate'] : 0;
$temperature = isset($r['temperature']) ? (float)$r['temperature'] : 0;
$spo2 = isset($r['spo2']) ? (int)$r['spo2'] : 0;
$weight = isset($r['weight']) ? (float)$r['weight'] : 0;
$height = isset($r['height']) ? (float)$r['height'] : 0;
$bmi = isset($r['bmi']) ? (float)$r['bmi'] : 0;
$primary_complaint = isset($r['primary_complaint']) ? $r['primary_complaint'] : '';
$duration_value = isset($r['duration_value']) ? $r['duration_value'] : '';
$duration_unit = isset($r['duration_unit']) ? $r['duration_unit'] : '';
$duration_text = formatQuantityWithUnit($duration_value, $duration_unit);
$additional_notes = isset($r['additional_notes']) ? $r['additional_notes'] : '';
$onset_type = isset($r['onset_type']) ? $r['onset_type'] : '';
// AI fields
$department = isset($r['department']) ? $r['department'] : 'OPD';
$department_reason = isset($r['department_reason']) ? $r['department_reason'] : '';
$doctor_notes = isset($r['doctor_notes']) ? $r['doctor_notes'] : '';
$diagnosis = isset($r['diagnosis'])&&$r['diagnosis']!==null ? $r['diagnosis'] : $doctor_notes;
$assessmentNotes = isset($r['doctor_assessment_notes']) ? $r['doctor_assessment_notes'] : '';
$testsProcedures = isset($r['tests_procedures']) ? $r['tests_procedures'] : '';
$followUpInstructions = isset($r['follow_up_instructions']) ? $r['follow_up_instructions'] : '';
$prescription = isset($r['prescription']) ? $r['prescription'] : '';
$prescriptionApproved = (int)($r['prescription_approved_by']??0)===$doctorId&&!empty($r['prescription_approved_at']);
$disposition = isset($r['disposition']) ? $r['disposition'] : 'OPD';
// MEWS component scores
$mews_bp = isset($r['mews_bp']) ? (int)$r['mews_bp'] : 0;
$mews_hr = isset($r['mews_hr']) ? (int)$r['mews_hr'] : 0;
$mews_rr = isset($r['mews_rr']) ? (int)$r['mews_rr'] : 0;
$mews_temp = isset($r['mews_temp']) ? (int)$r['mews_temp'] : 0;
$mews_spo2 = isset($r['mews_spo2']) ? (int)$r['mews_spo2'] : 0;
$isTemporaryCase=!empty($r['temporary_case_id']);
$bpNotRecorded=$isTemporaryCase&&$bp_systolic===0&&$bp_diastolic===0;
$hrNotRecorded=$isTemporaryCase&&$heart_rate===0;
$rrNotRecorded=$isTemporaryCase&&$respiratory_rate===0;
$temperatureNotRecorded=$isTemporaryCase&&(float)$temperature===0.0;
$spo2NotRecorded=$isTemporaryCase&&$spo2===0;
$weightNotRecorded=$isTemporaryCase&&(float)$weight===0.0;
$heightNotRecorded=$isTemporaryCase&&(float)$height===0.0;
$bmiNotRecorded=$isTemporaryCase&&(float)$bmi===0.0;
$mewsNotCalculated=$isTemporaryCase&&($bp_systolic===0||$heart_rate===0||$respiratory_rate===0||(float)$temperature===0.0||$spo2===0);
$durationDisplay=(int)$duration_value>0&&$duration_text!==''?$duration_text:'Not recorded';
$consultClassification=!empty($r['dss_category'])?triageCategoryLabel($r['dss_category']):triageClassLabel($cls);
$referralDepartment=trim((string)($r['department']??''))?:'OPD';
ensureTriageReferralSchema($db);
$referralHistoryStmt=$db->prepare("SELECT referral.from_department,referral.to_department,referral.reason,
        referral.referred_at,target_doctor.full_name AS target_doctor_name,actor.full_name AS referred_by_name
    FROM triage_referrals referral
    LEFT JOIN users target_doctor ON target_doctor.id=referral.to_doctor_id
    LEFT JOIN users actor ON actor.id=referral.referred_by
    WHERE referral.triage_id=? ORDER BY referral.referred_at DESC,referral.id DESC");
if(!$referralHistoryStmt)die('Unable to prepare patient referral history: '.clean($db->error));
$referralHistoryStmt->bind_param('i',$id);
if(!$referralHistoryStmt->execute())die('Unable to load patient referral history: '.clean($referralHistoryStmt->error));
$referralHistory=$referralHistoryStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$referralHistoryStmt->close();

require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <a href="<?= clean($returnQueueUrl) ?>" class="btn b-ghost" aria-label="Back to <?= clean($returnQueueLabel) ?>">← <?= clean($returnQueueLabel) ?></a>
    <h2>Consult</h2>
  </div>
</div>
<div class="body">
<div class="consult-layout" style="display:grid;grid-template-columns:1fr 1fr;gap:18px">

<!-- LEFT: Patient + Triage Data -->
<div>
<?php if($consultClassification==='Emergency'): ?>
<div class="alert danger" role="alert" style="margin-bottom:14px"><strong>EMERGENCY — Immediate ER referral required.</strong> This case is handled separately from the routine queue.</div>
<?php endif; ?>

<div class="card">
  <div class="ch"><h3>Patient</h3></div>
  <div class="cb">
    <div style="font-size:18px;font-weight:700;margin-bottom:6px"><?= clean(formatPatientName((string)($last_name.', '.$first_name.' '.$middle_name))) ?></div>
    <div style="color:var(--t2);font-size:13px;margin-bottom:12px"><?= $age ?> years old &nbsp;|&nbsp; <?= $sex ?> &nbsp;|&nbsp; DOB: <?= $dob?:'—' ?></div>
    <?php $consultEndorsedBy=triageNurseDisplayName($r['nurse_account_name']??'',$r['triage_nurse_name']??''); ?>
    <?php if($consultEndorsedBy!==''): ?><div style="font-size:12px;color:var(--t2);margin-bottom:12px"><strong>Endorsed By:</strong> <?= clean($consultEndorsedBy) ?> · <?= clean(formatTriageRecordDateTime($r['triaged_at']??$r['created_at']??null)) ?></div><?php endif; ?>
    <div class="g2">
      <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">ADDRESS</div><div style="font-size:13px"><?= clean((string)($address?:'—')) ?></div></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="ch"><h3>Vital Signs from Triage</h3></div>
  <div class="cb">
    <?php
    $s=$bp_systolic; $dia=$bp_diastolic;
    $bpAssessment=$bpNotRecorded?['level'=>'']:bloodPressureAssessment($s,$dia);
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
      <div class="vb <?= $bpc ?>"><label>Blood Pressure</label><div style="font-size:22px;font-weight:800"><?= $bpNotRecorded?'Not recorded':$s.'/'.$dia ?></div><?php if(!$bpNotRecorded): ?><div class="vu">mmHg</div><?php endif; ?></div>
      <div class="vb <?= $hrc ?>"><label>Heart Rate</label><div style="font-size:22px;font-weight:800"><?= $hrNotRecorded?'Not recorded':$heart_rate ?></div><?php if(!$hrNotRecorded): ?><div class="vu">bpm</div><?php endif; ?></div>
      <div class="vb <?= $tpc ?>"><label>Temperature</label><div style="font-size:22px;font-weight:800"><?= $temperatureNotRecorded?'Not recorded':$temperature ?></div><?php if(!$temperatureNotRecorded): ?><div class="vu">°C</div><?php endif; ?></div>
      <div class="vb <?= $spc ?>"><label>SpO₂</label><div style="font-size:22px;font-weight:800"><?= $spo2NotRecorded?'Not recorded':$spo2 ?></div><?php if(!$spo2NotRecorded): ?><div class="vu">%</div><?php endif; ?></div>
    </div>
    <div class="g4">
      <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">RESP. RATE</div><div style="font-weight:700;color:<?= vitalAssessmentColor($respiratoryAssessment['level']) ?>"><?= $rrNotRecorded?'Not recorded':$respiratory_rate.'/min' ?></div></div>
      <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">WEIGHT</div><div style="font-weight:700"><?= $weightNotRecorded?'Not recorded':$weight.' kg' ?></div></div>
      <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">HEIGHT</div><div style="font-weight:700"><?= $heightNotRecorded?'Not recorded':$height.' cm' ?></div></div>
      <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">BMI</div><div style="font-weight:700"><?= $bmiNotRecorded?'Not recorded':$bmi ?></div></div>
    </div>
    <div style="margin-top:12px;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--bg3)">
      <strong>Glasgow Coma Scale:</strong>
      <?php if((int)($r['gcs_total']??0)>0): ?>
        <?= (int)$r['gcs_total'] ?>/15 (E<?= (int)$r['gcs_eye'] ?> V<?= (int)$r['gcs_verbal'] ?> M<?= (int)$r['gcs_motor'] ?>)
      <?php elseif(!empty($r['gcs_untestable'])): ?>
        Legacy unscored components: <?= clean($r['gcs_untestable']) ?>
      <?php else: ?>
        Not recorded
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card">
  <div class="ch"><h3>Complaint &amp; History</h3></div>
  <div class="cb">
    <div style="margin-bottom:10px"><div style="font-size:11px;color:var(--t2);margin-bottom:3px">CHIEF COMPLAINT</div><div style="font-size:15px;font-weight:700"><?= clean((string)($primary_complaint?:($isTemporaryCase?'Not recorded':'—'))) ?><?php if((int)$duration_value>0&&$duration_text!==''): ?> <span style="font-size:13px;font-weight:400;color:var(--t2)">for <?= clean($duration_text) ?></span><?php endif; ?></div></div>
    <div style="margin-bottom:10px"><div style="font-size:11px;color:var(--t2);margin-bottom:3px">ADDITIONAL NOTES</div><div style="background:var(--bg3);border:1px solid var(--border);border-radius:6px;padding:9px;font-size:13px"><?= nl2br(clean((string)($additional_notes?:'—'))) ?></div></div>
    <div class="g2">
      <div><div style="font-size:11px;color:var(--t2);margin-bottom:2px">ONSET</div><div style="font-weight:600"><?= $onset_type ?></div></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="ch"><h3>Transfer / Refer Patient</h3></div>
  <div class="cb">
    <?php if(!in_array(($r['status']??''),['Completed','Done','Draft'],true)): ?>
    <p style="font-size:11px;line-height:1.4;color:var(--t2);margin:0 0 8px">The destination department nurse assigns the next doctor. ER referrals go directly to the Emergency Queue.</p>
    <form id="referral-form" class="doctor-referral-form" onsubmit="return submitPatientReferral(event)">
      <?= csrfField() ?>
      <input type="hidden" name="triage_id" value="<?= $id ?>">
      <div class="g2 mb">
        <label class="fg">Destination department
          <select name="department" id="referral-department" required>
            <?php foreach(hospitalDepartments($db) as $departmentOption): ?>
            <option value="<?= clean($departmentOption) ?>" <?= $departmentOption===$referralDepartment?'selected':'' ?>><?= clean(hospitalDepartmentName($departmentOption)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <label class="fg mb">Referral reason
        <textarea name="reason" required maxlength="1000" rows="2" placeholder="Document the clinical reason for this transfer or referral."></textarea>
      </label>
      <button type="submit" class="btn b-blue">Transfer / Refer</button>
    </form>
    <?php endif; ?>
    <?php if($referralHistory): ?>
    <div style="margin-top:16px">
      <strong>Referral history</strong>
      <?php foreach($referralHistory as $referral): ?>
      <div style="margin-top:8px;padding:10px;border:1px solid var(--border);border-radius:8px">
        <div style="font-weight:700"><?= clean($referral['from_department']) ?> → <?= clean($referral['to_department']) ?><?= !empty($referral['target_doctor_name'])?' — Dr. '.clean($referral['target_doctor_name']):'' ?></div>
        <div style="font-size:12px;color:var(--t2)"><?= clean($referral['referred_by_name']??'Staff') ?> · <?= clean(formatTriageRecordDateTime($referral['referred_at'])) ?></div>
        <div style="margin-top:4px"><?= nl2br(clean($referral['reason'])) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

</div><!-- /left -->

<!-- RIGHT: Triage Result + Doctor Notes -->
<div>

<div class="card">
  <div class="ch"><h3>Triage Assessment</h3></div>
  <div class="cb">
    <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px">
      <span class="cls-badge <?= $consultClassification==='Emergency'?'be':($consultClassification==='Urgent'?'bu':'bn') ?>"><?= clean($consultClassification) ?></span>
      <span class="cls-main <?= $consultClassification==='Emergency'?'ce':($consultClassification==='Urgent'?'cu':'cn') ?>" style="font-size:22px"><?= clean($consultClassification) ?></span>
    </div>

    <?php if ($risks): ?>
    <div class="risk-list" style="margin-bottom:11px">
      <h4>Risk Signals</h4>
      <?php foreach($risks as $i=>$sig): ?>
      <div class="ri"><div class="rd <?= $i<2?'dr':'do' ?>"></div><span><?= clean($sig) ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- MEWS -->
    <div style="margin-bottom:11px">
      <?php 
      $mewsComponents = [
        ['Systolic BP',$mews_bp,'systolic_bp',$bp_systolic],
        ['Heart Rate',$mews_hr,'heart_rate',$heart_rate],
        ['Respiratory Rate',$mews_rr,'respiratory_rate',$respiratory_rate],
        ['Temperature',$mews_temp,'temperature',$temperature],
        ['SpO₂',$mews_spo2,'spo2',$spo2]
      ];
      foreach($mewsComponents as [$label,$score,$parameter,$value]):
        $assessmentValue=$isTemporaryCase&&(float)$value===0.0?null:$value;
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
        <span class="mews-total-title">Total MEWS</span>
        <span class="mews-total-value">
          <span class="mews-num <?= $mewsNotCalculated?'mn':mewsScoreClass($mt) ?>"><?= $mewsNotCalculated?'—':$mt ?></span>
          <?php if(!$mewsNotCalculated): ?><span class="mews-risk-label <?= mewsScoreClass($mt) ?>"><?= clean(mewsRiskLabel($mt)) ?></span><?php endif; ?>
        </span>
      </div>
    </div>

    <div class="dept-box" style="margin-top:12px">
      <div class="dept-line"><span>DEPARTMENT</span><strong><?= clean($department) ?></strong></div>
      <?php if($department_reason): ?><div class="dept-line"><span>REASON</span><strong><?= clean($department_reason) ?></strong></div><?php endif; ?>
    </div>
  </div>
</div>

<!-- Doctor Notes Form -->
<div class="card">
  <div class="ch"><h3>Doctor's Assessment & Notes</h3></div>
  <div class="cb">
    <form id="df" class="doctor-consult-form" onsubmit="return false">
      <?= csrfField() ?>
      <input type="hidden" name="triage_id" value="<?= $id ?>">

      <div class="fg mb"><label for="doctor-diagnosis">Diagnosis</label>
        <textarea id="doctor-diagnosis" name="diagnosis" rows="2" maxlength="1000" placeholder="Clinical diagnosis and clinical impression…"><?= clean((string)$diagnosis) ?></textarea>
      </div>
      <div class="fg mb"><label for="doctor-notes">Doctor Notes</label>
        <textarea id="doctor-notes" name="assessment_notes" rows="2" maxlength="20000" placeholder="Observations, remarks, and other findings…"><?= clean((string)$assessmentNotes) ?></textarea>
      </div>
      <div class="fg mb"><label>Recommended Laboratory Tests / Procedures</label>
        <textarea name="tests_procedures" rows="2" placeholder="Tests, imaging, or procedures recommended by the Doctor…"><?= clean((string)$testsProcedures) ?></textarea>
      </div>
      <div class="fg mb"><label>Follow-up Instructions</label>
        <textarea name="follow_up_instructions" rows="2" maxlength="20000" placeholder="Follow-up timing, return precautions, and next steps…"><?= clean((string)$followUpInstructions) ?></textarea>
      </div>

      <div class="g2 mb">
        <div class="fg"><label for="visit-outcome">Visit outcome</label>
          <select name="final_disposition" id="visit-outcome">
            <option value="">Select if applicable</option>
            <option value="Outpatient follow-up" <?= $disposition==='Outpatient follow-up'?'selected':'' ?>>Outpatient follow-up</option>
            <option value="Admit" <?= $disposition==='Admit'?'selected':'' ?>>Admit to Ward</option>
            <option value="Discharged" <?= $disposition==='Discharged'?'selected':'' ?>>Discharged</option>
            <option value="For Labs" <?= $disposition==='For Labs'?'selected':'' ?>>For Labs / Imaging</option>
          </select>
        </div>
        <div class="fg"><label>Status</label>
          <input type="text" id="final_status_display" value="In Consultation" readonly>
          <input type="hidden" name="final_status" id="final_status" value="In Consultation">
        </div>
      </div>

      <div class="fg mb"><label>Prescription / Plan</label>
        <textarea name="prescription" rows="2" placeholder="Medication, dose, route, frequency, duration, and instructions…"><?= clean((string)$prescription) ?></textarea>
      </div>
      <p style="font-size:12px;color:var(--t2)">Prescription status: <strong><?= $prescriptionApproved?'Approved':'Not approved' ?></strong>. The department nurse can print an approved prescription after the visit is completed.</p>

      <div class="btn-row">
        <button type="button" class="btn b-green" onclick="completeConsult()">Complete Visit</button>
        <button type="button" class="btn b-blue"  onclick="saveNotes(this)">Save Notes</button>
        <button type="button" class="btn b-blue" onclick="approvePrescription(this)">Approve Prescription</button>
        <a href="view_record.php?id=<?= $id ?>&amp;back=doctor_dashboard&amp;view=<?= clean($returnView) ?>&amp;page=<?= $returnPage ?>" class="btn b-ghost" target="_blank" rel="noopener">View Patient Result</a>
        <a href="<?= clean($returnQueueUrl) ?>" class="btn b-ghost">← Back to Queue</a>
      </div>
    </form>
  </div>
</div>

</div><!-- /right -->
</div><!-- /grid -->
</div>

<script>
<?php if($reopeningCompleted): ?>
const reopenedUrl=new URL(window.location.href);
reopenedUrl.searchParams.delete('reopen');
window.history.replaceState({},'',reopenedUrl);
<?php endif; ?>
function fd2(){const o={};new FormData(document.getElementById('df')).forEach((v,k)=>o[k]=v);return o;}
async function submitPatientReferral(event){
  event.preventDefault();
  const form=document.getElementById('referral-form');
  const data={};
  new FormData(form).forEach((value,key)=>data[key]=value);
  try{
    const response=await fetch('api/transfer_patient.php',{
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify(data),
      credentials:'same-origin'
    });
    const result=await response.json();
    if(!response.ok||!result.success){
      window.showSnackbar(result.error||'Unable to transfer this patient.','error');
      return false;
    }
    window.setNextSnackbar(result.emergency_queue
      ?'Patient referred to the Emergency Queue and classified as Emergency.'
      :'Patient sent to the '+result.department+' department nurse for assignment.','success');
    window.location.href='doctor_dashboard.php?view='+encodeURIComponent(result.view||'urgent');
  }catch(error){
    window.showSnackbar('Unable to transfer this patient: '+error.message,'error');
  }
  return false;
}

async function saveNotes(button){
  try{
    const r=await fetch('api/doctor_save.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({...fd2(),action:'save'}),credentials:'same-origin'});
    const d=await r.json();
    if(!r.ok||d.error||!d.success){window.showSnackbar(d.error||'Unable to save consultation notes.','error');return;}
    if(d.status==='Completed'){
      window.setNextSnackbar('Consultation completed and discharged.','success');
      window.location.href='view_record.php?id='+<?= $id ?>+'&back=doctor_dashboard&view='+encodeURIComponent(<?= json_encode($returnView) ?>)+'&page='+<?= $returnPage ?>;
      return;
    }
    button.textContent='Saved!';
    setTimeout(()=>button.textContent='Save Notes',2000);
    window.showSnackbar('Consultation notes saved.','success');
  }catch(error){
    window.showSnackbar('Unable to save consultation notes: '+error.message,'error');
  }
}

async function approvePrescription(button){
  try{
    const data={...fd2(),action:'approve_prescription'};
    const r=await fetch('api/doctor_save.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data),credentials:'same-origin'});
    const d=await r.json();
    if(!r.ok||d.error||!d.success){window.showSnackbar(d.error||'Unable to approve this prescription.','error');return;}
    button.textContent='Approved';
    window.showSnackbar('Prescription approved. The department nurse can print it after the visit is completed.','success');
    setTimeout(()=>window.location.reload(),900);
  }catch(error){
    window.showSnackbar('Unable to approve prescription: '+error.message,'error');
  }
}

async function completeConsult(){
  try{
    const data={...fd2(),action:'complete',complete:true};
    const r=await fetch('api/doctor_save.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data),credentials:'same-origin'});
    const d=await r.json();
    if(!r.ok||d.error||!d.success){window.showSnackbar(d.error||'Unable to complete this consultation.','error');return;}
    window.setNextSnackbar('Visit completed. The department nurse can print the summary.','success');
    window.location.href=<?= json_encode($returnQueueUrl) ?>;
  }catch(error){
    window.showSnackbar('Unable to complete consultation: '+error.message,'error');
  }
}
</script>

<?php require_once 'includes/layout_bot.php'; ?>

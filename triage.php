<?php
require_once 'includes/config.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
requireNurse();
$resumeDraftValue=$_GET['resume_draft']??'';
$resumeDraftId=$resumeDraftValue===''?0:filter_var($resumeDraftValue,FILTER_VALIDATE_INT);
if($resumeDraftId===false||$resumeDraftId<0){
    http_response_code(400);
    exit('Invalid draft ID.');
}
$resumeDraftId=(int)$resumeDraftId;
$title=$resumeDraftId>0?'Resume Triage Draft':'New Patient Triage';
$temporaryCaseId='TEMP-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(6)));
require_once 'includes/layout_top.php';
$db=db(); $t=date('Y-m-d');

$waiting=queryCount($db, "SELECT COUNT(*) c FROM queue q JOIN triage_records tr ON q.triage_id=tr.id WHERE DATE(tr.created_at)='$t' AND q.status='Waiting'");
$er=queryCount($db, "SELECT COUNT(*) c FROM triage_records WHERE DATE(created_at)='$t' AND (disposition='ER Referral' OR ai_class='EMERGENCY')");
?>
<div class="topbar">
  <div class="tb-l">
    <h2><?= $resumeDraftId>0?'Resume Triage Draft':'New Patient Triage' ?></h2>
  </div>
</div>
<div class="body">
<div id="emergencyAlertModal" class="emergency-alert-overlay" role="alertdialog" aria-modal="true" aria-labelledby="emergencyAlertTitle" aria-describedby="emergencyAlertMessage" style="display:none">
  <div class="emergency-alert-dialog">
    <div class="emergency-alert-symbol" aria-hidden="true">!</div>
    <h2 id="emergencyAlertTitle">EMERGENCY ALERT</h2>
    <p id="emergencyAlertMessage">Patient identified as an EMERGENCY. Immediate ER referral is required. No routine queue number was assigned.</p>
    <div class="emergency-alert-actions">
      <button type="button" id="emergencyAlertSend" class="btn b-red" style="display:none" onclick="sendEmergencyAlertFromModal()">Alert ER Now</button>
      <button type="button" id="emergencyAlertAcknowledge" class="btn b-ghost" onclick="closeEmergencyAlert()">Review Triage</button>
    </div>
  </div>
</div>
<div class="triage-layout" style="display:grid;grid-template-columns:1fr 470px;gap:18px;align-items:start">

<!-- ===== PATIENT LOOKUP MODAL ===== -->
<div id="rpModal" class="rp-modal" aria-hidden="true">
  <section class="rp-modal-card" role="dialog" aria-modal="true" aria-labelledby="rpModalTitle">
    <header class="rp-modal-header">
      <h2 id="rpModalTitle">Returning Patient Lookup</h2>
      <button type="button" class="rp-modal-close" onclick="closeRpModal()" aria-label="Close patient lookup">×</button>
    </header>
    <div class="rp-modal-body">
      <p class="rp-modal-intro">Showing up to 5 recent profiles. Search by name or hospital MRN to find other patients in the registry.</p>
      <div class="rp-search-row">
        <input id="rpSearch" class="rp-search-input" type="text" aria-label="Search patients" placeholder="Search by name or hospital MRN…" oninput="rpDoSearch(this.value)">
        <button type="button" class="btn b-blue" onclick="rpDoSearch(document.getElementById('rpSearch').value)">Search</button>
      </div>
      <div id="rpResults" class="rp-results" aria-live="polite"></div>
    </div>
    <footer class="rp-modal-footer">
      <button type="button" class="btn b-ghost" onclick="closeRpModal()">New Patient</button>
      <p>Select a match to fill in this form.</p>
    </footer>
  </section>
</div>

<div id="duplicateReviewModal" class="rp-modal" aria-hidden="true">
  <section class="rp-modal-card" role="alertdialog" aria-modal="true" aria-labelledby="duplicateReviewTitle" aria-describedby="duplicateReviewIntro">
    <header class="rp-modal-header">
      <h2 id="duplicateReviewTitle">Possible Matching Patients</h2>
      <button type="button" class="rp-modal-close" onclick="closeDuplicateReview('cancel')" aria-label="Close duplicate review">×</button>
    </header>
    <div class="rp-modal-body">
      <p class="rp-modal-intro" id="duplicateReviewIntro"></p>
      <div id="duplicateReviewMatches" class="rp-results" role="list" aria-label="Possible matching patient profiles"></div>
      <p class="rp-modal-intro" style="margin:14px 0 0">Continue only after verifying this is a different patient.</p>
    </div>
    <footer class="rp-modal-footer" style="justify-content:flex-end;flex-wrap:wrap">
      <button type="button" class="btn b-ghost" onclick="closeDuplicateReview('cancel')">Cancel</button>
      <button type="button" class="btn b-blue" onclick="closeDuplicateReview('review')">Review patient matches</button>
      <button type="button" class="btn b-red" id="duplicateReviewContinue" onclick="closeDuplicateReview('continue')">Continue as different patient</button>
    </footer>
  </section>
</div>

<!-- ===== FORM ===== -->
<div><form id="tf" onsubmit="return false">
<input type="hidden" name="patient_master_id" id="pmid_f" value="">
<input type="hidden" name="patient_registry_is_returning" id="patient_registry_is_returning" value="0">
<input type="hidden" name="resume_draft_id" id="resume_draft_id" value="<?= $resumeDraftId ?>">
<input type="hidden" name="submission_token" id="submission_token" value="">
<input type="hidden" name="temporary_case_id" id="temporary_case_id" value="<?= clean($temporaryCaseId) ?>">
<div id="draftResumeBanner" class="alert info" style="display:none;margin-bottom:14px"></div>

<div class="card" id="patientInformationCard">
  <div class="ch" style="display:flex;align-items:center;justify-content:space-between">
    <h3>Patient Information</h3>
    <button type="button" id="returningPatientLookup" class="btn b-ghost" onclick="openRpModal()" style="padding:6px 12px;font-size:12px">Lookup Returning Patient</button>
  </div>
  <div class="cb">
    <div id="rpLinkedBanner" style="display:none;margin-bottom:12px;padding:9px 12px;border-radius:7px;background:#ecfdf5;color:#065f46;font-size:12.5px;font-weight:600;border:1px solid #a7f3d0"></div>
    <label style="display:flex;align-items:center;gap:8px;margin-bottom:16px;text-transform:none;letter-spacing:0;font-size:14px">
      <input type="checkbox" name="is_unidentified" id="is_unidentified" value="1" onchange="toggleUnidentifiedPatient()">
      Temporary emergency case (patient identity unavailable)
    </label>
    <div id="temporaryIdNotice" class="alert warn" style="display:none">Temporary Case ID for this assessment: <strong><?= clean($temporaryCaseId) ?></strong>. This ID is assigned before the result and will be saved with the emergency referral. Enter the patient’s identity later from the triage record.</div>
    <div class="g3 mb">
      <div class="fg"><label>Last Name</label><input name="last_name" id="ln_f" required placeholder="dela Cruz"></div>
      <div class="fg"><label>First Name</label><input name="first_name" id="fn_f" required placeholder="Maria"></div>
      <div class="fg"><label>Middle Name</label><input name="middle_name" id="mn_f" placeholder="Santos"></div>
    </div>
    <div class="g4 mb">
      <div class="fg">
        <label for="dob_trigger">Birth Date</label>
        <div class="date-picker" data-date-controls="dob"></div>
        <input type="hidden" name="date_of_birth" id="dob" data-date-picker data-date-required="true" data-min-date="<?= DOB_MIN ?>" data-max-date="<?= DOB_MAX ?>">
      </div>
      <div class="fg"><label>Age</label><input type="number" name="age" id="age_f" placeholder="—" min="0" max="150" readonly></div>
      <div class="fg"><label>Sex</label>
        <select name="sex" id="sex_f" required><option value="">Select</option><option>Male</option><option>Female</option></select>
      </div>
    </div>
    <div class="g2 mb">
      <div class="fg"><label>Contact Number</label><input type="tel" name="contact_number" id="contact_f" maxlength="30" placeholder="e.g., 09XX XXX XXXX"></div>
      <div class="fg"><label>Occupation (Optional)</label><input name="occupation" id="occupation_f" maxlength="100" placeholder="e.g., Teacher"></div>
    </div>
    <div class="g4 mb">
      <div class="fg">
        <label id="address_region_label" for="address_region_trigger">Region</label>
        <div class="address-picker">
          <button type="button" class="address-picker-trigger" id="address_region_trigger" aria-labelledby="address_region_label address_region_value" aria-haspopup="listbox" aria-expanded="false" aria-controls="address_region_menu" disabled>
            <span id="address_region_value">Loading regions…</span><span class="address-picker-chevron" aria-hidden="true"></span>
          </button>
          <div class="address-picker-menu" id="address_region_menu" role="listbox" aria-labelledby="address_region_label" hidden></div>
          <select id="address_region" class="address-native-select" name="address_region" aria-hidden="true" tabindex="-1" hidden disabled><option value="">Loading regions…</option></select>
        </div>
      </div>
      <div class="fg">
        <label id="address_province_label" for="address_province_trigger">Province</label>
        <div class="address-picker">
          <button type="button" class="address-picker-trigger" id="address_province_trigger" aria-labelledby="address_province_label address_province_value" aria-haspopup="listbox" aria-expanded="false" aria-controls="address_province_menu" disabled>
            <span id="address_province_value">Choose Region First</span><span class="address-picker-chevron" aria-hidden="true"></span>
          </button>
          <div class="address-picker-menu" id="address_province_menu" role="listbox" aria-labelledby="address_province_label" hidden></div>
          <select id="address_province" class="address-native-select" name="address_province" aria-hidden="true" tabindex="-1" hidden disabled><option value="">Choose Region First</option></select>
        </div>
      </div>
      <div class="fg">
        <label id="address_city_label" for="address_city_trigger">City / Municipality</label>
        <div class="address-picker">
          <button type="button" class="address-picker-trigger" id="address_city_trigger" aria-labelledby="address_city_label address_city_value" aria-haspopup="listbox" aria-expanded="false" aria-controls="address_city_menu" disabled>
            <span id="address_city_value">Choose Province First</span><span class="address-picker-chevron" aria-hidden="true"></span>
          </button>
          <div class="address-picker-menu" id="address_city_menu" role="listbox" aria-labelledby="address_city_label" hidden></div>
          <select id="address_city" class="address-native-select" name="address_city" aria-hidden="true" tabindex="-1" hidden disabled><option value="">Choose Province First</option></select>
        </div>
      </div>
      <div class="fg">
        <label id="address_barangay_label" for="address_barangay_trigger">Barangay</label>
        <div class="address-picker">
          <button type="button" class="address-picker-trigger" id="address_barangay_trigger" aria-labelledby="address_barangay_label address_barangay_value" aria-haspopup="listbox" aria-expanded="false" aria-controls="address_barangay_menu" disabled>
            <span id="address_barangay_value">Choose City First</span><span class="address-picker-chevron" aria-hidden="true"></span>
          </button>
          <div class="address-picker-menu" id="address_barangay_menu" role="listbox" aria-labelledby="address_barangay_label" hidden></div>
          <select id="address_barangay" class="address-native-select" name="address_barangay" aria-hidden="true" tabindex="-1" hidden disabled><option value="">Choose City First</option></select>
        </div>
      </div>
    </div>
    <div class="g2 mb">
      <div class="fg address-line-field"><label>Street / House No. / Landmark</label><input name="address_line" id="ad_line" placeholder="e.g., 123 Rizal St., near plaza"></div>
    </div>
    <div id="rpAddressMissingNotice" class="alert warn" role="status" style="display:none;margin-bottom:12px">No address is saved for this patient yet. Enter the complete address above; it will be saved to the Patient Registry.</div>
    <input type="hidden" name="address" id="ad_f">
  </div>
</div>

<div class="card" id="vitalSignsCard">
  <div class="ch"><h3>Vital Signs</h3></div>
  <div class="cb">
    <div class="vitals-grid">
      <div class="vb" id="vbp">
        <label>Blood Pressure</label>
        <div class="vital-bp-inputs">
          <input type="number" name="bp_systolic" id="bps" aria-label="Systolic blood pressure" placeholder="120" min="40" max="300" inputmode="numeric" oninput="limitNumericRange(this);colorV()">
          <span style="color:var(--t2);font-size:16px">/</span>
          <input type="number" name="bp_diastolic" id="bpd" aria-label="Diastolic blood pressure" placeholder="80" min="20" max="200" inputmode="numeric" oninput="limitNumericRange(this);colorV()">
        </div>
        <div class="vu">mmHg</div><div class="vs" id="st_bp"></div>
      </div>
      <div class="vb" id="vhr">
        <label for="hr">Heart Rate</label>
        <input type="number" name="heart_rate" id="hr" placeholder="75" min="20" max="250" inputmode="numeric" oninput="limitNumericRange(this);colorV()">
        <div class="vu">bpm</div><div class="vs" id="st_hr"></div>
      </div>
      <div class="vb" id="vtmp">
        <label for="tmp">Temperature</label>
        <input type="number" name="temperature" id="tmp" placeholder="37.0" min="25" max="45" step="0.1" inputmode="decimal" oninput="limitNumericRange(this);colorV()">
        <div class="vu">°C</div><div class="vs" id="st_tmp"></div>
      </div>
      <div class="vb" id="vspo">
        <label for="spo">SpO₂</label>
        <input type="number" name="spo2" id="spo" placeholder="e.g. 98" min="0" max="100" inputmode="numeric" oninput="limitNumericRange(this);colorV()">
        <div class="vu">% (range 0-100)</div><div class="vs" id="st_spo"></div>
      </div>
      <div class="vb" id="vrr">
        <label for="rr">Respiratory Rate</label>
        <input type="number" name="respiratory_rate" id="rr" placeholder="16" min="1" max="100" inputmode="numeric" oninput="limitNumericRange(this);colorV()">
        <div class="vu">/min</div><div class="vs" id="st_rr"></div>
      </div>
      <div class="vb">
        <label for="wt">Weight (kg)</label>
        <input type="number" name="weight" id="wt" placeholder="e.g., 65.0" min="0.1" max="500" step="0.1" oninput="limitNumericRange(this);calcBMI()">
        <div class="vu">kg</div>
      </div>
      <div class="vb">
        <label for="ht">Height (cm)</label>
        <input type="number" name="height" id="ht" placeholder="e.g., 170" min="20" max="250" oninput="limitNumericRange(this);calcBMI()">
        <div class="vu">cm</div>
      </div>
      <div class="vb">
        <label for="bmi">BMI</label>
        <input name="bmi" id="bmi" readonly placeholder="—">
        <div class="vu">kg/m²</div>
      </div>
    </div>
    <details class="vital-reference">
      <summary>Vital Sign Reference</summary>
      <dl>
        <dt>Blood pressure (mmHg)</dt>
        <dd>120/80 is labeled normal in this reference. Elevated is 120–129 systolic and below 80 diastolic. Stage 1 is 130–139 systolic or 80–89 diastolic. Stage 2 is at least 140 systolic or 90 diastolic. Severe hypertension starts above 180 systolic.</dd>
        <dd>Low blood pressure thresholds are 90/60 (low), 85/55 (mild), 80/50 (moderate), and 70/40 (severe).</dd>
        <dt>Heart rate (bpm)</dt>
        <dd>40 or below indicates bradycardia, 60–100 is normal, and above 100 indicates tachycardia.</dd>
        <dt>Temperature (°C)</dt>
        <dd>Below 28 is severe hypothermia, 28 to below 32 is moderate, and 32–35 is mild. 36.5–37.5 is normal and 38–43 is fever or hyperthermia.</dd>
        <dt>SpO₂ (%)</dt>
        <dd>95–100 is normal, 90–94 is below normal, and below 90 indicates low blood oxygen.</dd>
        <dt>Respiratory rate (breaths/min)</dt>
        <dd>Below 12 indicates bradypnea, 12–20 is normal, and above 20 indicates tachypnea.</dd>
      </dl>
    </details>
  </div>
</div>

<div class="card" id="gcsCard">
  <div class="ch"><h3>Glasgow Coma Scale (GCS) · Optional</h3></div>
  <div class="cb">
    <p class="gcs-guidance">If GCS is not assessed, leave all three responses blank. If assessed, select a scored response for all three components.</p>
    <div class="gcs-grid">
      <div class="fg gcs-field">
        <label for="gcs_eye"><span>Eye Opening</span><span class="gcs-max">E · MAX 4</span></label>
        <select id="gcs_eye" name="gcs_eye" onchange="updateGcsTotal()">
          <option value="">Choose observed response</option>
          <option value="4">4 — Spontaneous</option>
          <option value="3">3 — To sound</option>
          <option value="2">2 — To pressure</option>
          <option value="1">1 — None</option>
        </select>
      </div>
      <div class="fg gcs-field">
        <label for="gcs_verbal"><span>Verbal Response</span><span class="gcs-max">V · MAX 5</span></label>
        <select id="gcs_verbal" name="gcs_verbal" onchange="updateGcsTotal()">
          <option value="">Choose observed response</option>
          <option value="5">5 — Oriented</option>
          <option value="4">4 — Confused</option>
          <option value="3">3 — Inappropriate words</option>
          <option value="2">2 — Incomprehensible sounds</option>
          <option value="1">1 — None</option>
        </select>
      </div>
      <div class="fg gcs-field">
        <label for="gcs_motor"><span>Motor Response</span><span class="gcs-max">M · MAX 6</span></label>
        <select id="gcs_motor" name="gcs_motor" onchange="updateGcsTotal()">
          <option value="">Choose observed response</option>
          <option value="6">6 — Obeys commands</option>
          <option value="5">5 — Localizes pressure</option>
          <option value="4">4 — Normal flexion (withdrawal from pain)</option>
          <option value="3">3 — Abnormal flexion</option>
          <option value="2">2 — Extension</option>
          <option value="1">1 — None</option>
        </select>
      </div>
    </div>
    <div class="gcs-summary" aria-live="polite">
      <strong>Total GCS</strong>
      <span id="gcs_total_preview">—</span>
    </div>
    <div style="font-size:11px;color:var(--t3);margin-top:6px">GCS is optional. If assessed, select a scored response for all three components. If a component cannot be assessed, leave GCS unscored and document the limitation in the clinical notes.</div>
    <p class="gcs-guidance">Common GCS ranges: 13–15 mild, 9–12 moderate, 3–8 severe. This label is a guide only; assess the observed responses and follow your facility’s protocol.</p>
  </div>
</div>

<div class="card" id="chiefComplaintCard">
  <div class="ch"><h3>Chief Complaint</h3></div>
  <div class="cb">
    <div class="g2 mb">
      <div class="fg"><label>Primary Complaint</label><input name="primary_complaint" required placeholder="e.g., Headache / Dizziness"></div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:11px">
        <div class="fg"><label>Duration</label><input type="number" name="duration_value" placeholder="2" min="1" max="365" oninput="limitNumericRange(this);updateDurationUnitLabel()"></div>
        <div class="fg"><label>Unit</label><select name="duration_unit" onchange="updateDurationUnitLabel()"><option value="hours" data-singular="Hour" data-plural="Hours">Hours</option><option value="days" data-singular="Day" data-plural="Days" selected>Days</option><option value="weeks" data-singular="Week" data-plural="Weeks">Weeks</option><option value="months" data-singular="Month" data-plural="Months">Months</option></select></div>
      </div>
    </div>
    <div id="pregnancySexReviewNotice" class="alert warn" role="note" hidden>
      <strong>Review patient details</strong>
      <span>The complaint includes pregnancy-related terms while the recorded sex is Male. Verify the demographic information and complaint with the patient. If both are correct, document relevant context and continue according to clinical protocol. This reminder does not delay urgent or emergency care.</span>
      <label style="display:flex;align-items:flex-start;gap:8px;text-transform:none;letter-spacing:0">
        <input type="checkbox" name="pregnancy_sex_reviewed" value="1">
        I reviewed the patient details and complaint and confirm they are recorded as intended.
      </label>
    </div>
    <div class="fg"><label>Onset Type</label>
      <select name="onset_type"><option value="Sudden">Sudden</option><option value="Gradual" selected>Gradual</option><option value="Continuous">Continuous</option><option value="Intermittent">Intermittent</option></select>
    </div>
    <div class="fg"><label>Additional Notes / History</label><textarea name="additional_notes" placeholder="Medical history, medications, allergies, symptoms…"></textarea></div>
  </div>
</div>

<div class="btn-row" id="regularTriageActions">
  <button type="button" class="btn b-green" onclick="runAI()">Submit for Triage Analysis</button>
  <button type="button" class="btn b-ghost" onclick="saveDraft()">Save Draft</button>
  <button type="button" class="btn b-ghost" onclick="clearAll()">Clear</button>
</div>
<div class="btn-row" id="temporaryEmergencyActions" style="display:none">
  <button type="button" class="btn b-red" onclick="saveTemporaryEmergencyCase()">Save Temporary Emergency Case</button>
  <button type="button" class="btn b-ghost" onclick="clearAll()">Clear</button>
</div>

</form></div>

<!-- ===== TRIAGE RESULT PANEL ===== -->
<div id="triageResultPanel"><div class="rp">
  <h3>Triage Result</h3>

  <div id="rp0" style="text-align:center;padding:38px 0;color:var(--t2)">
    <div style="font-size:13px;line-height:1.7">Fill in patient data<br>then click <strong>Submit for Triage Analysis</strong></div>
  </div>

  <div id="rp1" style="display:none" class="spin-wrap">
    <div class="spin"></div><div style="font-size:13px">Analyzing…</div>
  </div>

  <div id="rp2" style="display:none">
    <div id="r_main"  class="cls-main"></div>

    <div id="r_sub" class="cls-sub"></div>

    <section class="dss-box" id="r_dss" style="display:none" aria-label="Decision support">
      <div class="dss-title">DSS Assessment <span>Decision Support</span></div>
      <div class="dss-line" id="r_dss_recommendation_row"><span>Automated recommendation</span><strong id="r_dss_category"></strong></div>
      <div class="dss-line"><span>Response time</span><strong id="r_dss_response"></strong></div>
      <details class="triage-result-details dss-more">
        <summary>Assessment details and rationale</summary>
        <div class="dss-line"><span>GCS</span><strong id="r_dss_gcs"></strong></div>
        <div class="dss-line"><span>MEWS</span><strong id="r_dss_mews"></strong></div>
        <div class="dss-line"><span>Review status</span><strong id="r_dss_review"></strong></div>
        <div class="dss-line"><span>Suggested department</span><strong id="r_dss_department"></strong></div>
        <div class="dss-line"><span>Suggested action</span><strong id="r_dss_alert"></strong></div>
      </details>
      <div class="dss-final-decision">
        <div class="fg">
          <label for="dss_final_category" id="dss_final_category_label">Change classification (optional)</label>
          <select id="dss_final_category">
            <option value="">Keep recommended classification</option>
            <option value="1">Emergency</option>
            <option value="3">Urgent</option>
            <option value="5">Non-Urgent</option>
          </select>
        </div>
        <div class="fg" id="dss_final_reason_wrap" style="display:none">
          <label for="dss_final_reason">Reason for nurse decision</label>
          <textarea id="dss_final_reason" rows="2" placeholder="Document why the final classification differs or was selected after review"></textarea>
        </div>
        <label class="dss-confirm" id="dssConfirmLabel"><input type="checkbox" id="final_confirmation" name="final_confirmation" form="tf" value="1"> I reviewed the clinical findings and confirm the nurse-selected final classification.</label>
      </div>
    </section>

    <div style="margin-bottom:12px">
      <div class="risk-list"><h4>Key Risk Signals</h4><div id="r_risks"></div></div>
    </div>
    <div class="alert danger" id="r_critical_vital_alert" role="alert" style="display:none">
      <strong>Critical vital-sign warning</strong><span id="r_critical_vital_message"></span>
    </div>

    <button class="btn-er" id="r_er" onclick="doER()" style="display:none">Alert ER Now</button>
    <div class="dept-box" id="r_department" style="display:none">
      <details class="triage-result-details department-more">
        <summary><span>Recommended department</span><strong id="r_dept"></strong></summary>
        <div class="department-details-body">
          <div class="dept-line"><span>DETECTED SYMPTOMS</span><strong id="r_symptom_category"></strong></div>
          <div class="dept-line"><span>REASON</span><strong id="r_dept_reason"></strong></div>
        </div>
      </details>
    </div>
    <button class="btn-done" id="saveTriageButton" onclick="doSave()">Save Triage Record</button>

    <details class="triage-result-details mews-more">
      <summary>MEWS Breakdown <span class="mews-summary-total"><strong class="mews-num" id="r_mtot">—</strong><span class="mews-risk-label" id="r_mrisk"></span></span></summary>
      <div id="r_mrows"></div>
    </details>

  </div>
  <div id="triageFeedback" class="triage-feedback" role="status" aria-live="polite" style="display:none"></div>
  <div id="clearConfirm" class="clear-confirm" style="display:none">
    <span>Clear all entered assessment information?</span>
    <button type="button" class="btn b-ghost" onclick="cancelClearAll()">Keep information</button>
    <button type="button" class="btn b-red" onclick="confirmClearAll()">Clear form</button>
  </div>
</div></div>

</div></div>

<script>
let aiRes = null;
const RESUME_DRAFT_ID=<?= $resumeDraftId ?>;
let draftLoadState=RESUME_DRAFT_ID?'loading':'ready';
let emergencyAlertRedirectAfterClose=false;

const DOB_MIN='1900-01-01';
const DOB_MAX='<?= date('Y-m-d') ?>';
function dobToIso(value){
  const text=String(value||'').trim();
  let year,month,day;
  const isoMatch=text.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  const displayMatch=text.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
  if(isoMatch){year=Number(isoMatch[1]);month=Number(isoMatch[2]);day=Number(isoMatch[3]);}
  else if(displayMatch){month=Number(displayMatch[1]);day=Number(displayMatch[2]);year=Number(displayMatch[3]);}
  else return '';
  const date=new Date(Date.UTC(year,month-1,day));
  if(date.getUTCFullYear()!==year||date.getUTCMonth()!==month-1||date.getUTCDate()!==day)return '';
  return year+'-'+String(month).padStart(2,'0')+'-'+String(day).padStart(2,'0');
}
function formatDobInput(input,finalize=false){
  const raw=input.value.replace(/[^0-9/]/g,'');
  if(raw.includes('/')){
    const parts=raw.split('/').slice(0,3);
    let month=parts[0].slice(0,2), day=(parts[1]||'').slice(0,2), year=(parts[2]||'').slice(0,4);
    if(finalize&&month.length===1)month='0'+month;
    if(finalize&&day.length===1)day='0'+day;
    input.value=[month,day,year].filter((part,index)=>index===0||part!==''||raw.endsWith('/')).join('/').slice(0,10);
    return;
  }
  const digits=raw.replace(/\D/g,'').slice(0,8);
  input.value=digits.length>4?digits.slice(0,2)+'/'+digits.slice(2,4)+'/'+digits.slice(4):digits.length===4?digits.slice(0,2)+'/'+digits.slice(2)+'/':digits.length===2?digits+'/':digits.length>2?digits.slice(0,2)+'/'+digits.slice(2):digits;
}
function formatDobDisplay(value){
  const iso=dobToIso(value);
  return iso?iso.slice(5,7)+'/'+iso.slice(8,10)+'/'+iso.slice(0,4):'';
}
function dobInRange(v){
  const iso=dobToIso(v);
  if(!v)return true;
  if(!iso||iso<DOB_MIN||iso>DOB_MAX)return false;
  return true;
}
function calcAge(showError=false) {
  const dob=document.getElementById('dob');
  const ageField=document.getElementById('age_f');
  const v=dobToIso(dob.value);
  if(dob.value&&!v){
    ageField.value='';
    return;
  }
  if(v&&!dobInRange(v)){
    ageField.value='';
    return;
  }
  if (!v) {
    ageField.value='';
    return;
  }
  const [year,month,day]=v.split('-').map(Number);
  const today=new Date();
  let age=today.getFullYear()-year;
  if(today.getMonth()+1<month||(today.getMonth()+1===month&&today.getDate()<day))age--;
  ageField.value=age>=0?age:'';
}
function calcBMI() {
  const w=parseFloat(document.getElementById('wt').value);
  const h=parseFloat(document.getElementById('ht').value)/100;
  document.getElementById('bmi').value=(w&&h)?(w/(h*h)).toFixed(1):'';
}
function updateDurationUnitLabel(){
  const value=Number(document.querySelector('[name="duration_value"]').value);
  const unit=document.querySelector('[name="duration_unit"]');
  Array.from(unit.options).forEach(option=>{
    option.textContent=value===1?option.dataset.singular:option.dataset.plural;
  });
}

function limitNumericRange(input){
  if(!input)return;
  const value=input.value;
  const previous=input.dataset.lastAcceptedValue||'';
  if(value!==''&&Number.isFinite(Number(input.max))&&Number(value)>Number(input.max)){
    input.value=previous;
    return;
  }

  input.dataset.lastAcceptedValue=value;
}

function invalidateTriageAnalysis(){
  document.getElementById('final_confirmation').checked=false;
  if(!aiRes)return;
  aiRes=null;
  document.getElementById('rp2').style.display='none';
  document.getElementById('rp0').style.display='block';
}

function invalidateAnalysisForAssessmentChange(event){
  const fields=['bp_systolic','bp_diastolic','heart_rate','respiratory_rate','temperature','spo2','gcs_eye','gcs_verbal','gcs_motor','date_of_birth','sex','primary_complaint','duration_value','duration_unit','additional_notes','onset_type'];
  if(fields.includes(event.target.name))invalidateTriageAnalysis();
}

function gcsRangeLabel(total){
  if(total>=13&&total<=15)return 'Mild range';
  if(total>=9&&total<=12)return 'Moderate range';
  if(total>=3&&total<=8)return 'Severe range';
  return '';
}

function updateGcsTotal(){
  const fields=['gcs_eye','gcs_verbal','gcs_motor'];
  const values=fields.map((field)=>document.getElementById(field).value);
  const display=document.getElementById('gcs_total_preview');
  if(values.some((value)=>value==='')){
    display.textContent='—';
    return;
  }
  if(values.some((value)=>!Number.isInteger(Number(value)))){
    display.textContent='Select scored responses for all three components.';
    return;
  }
  const [eye,verbal,motor]=values.map(Number);
  const total=eye+verbal+motor;
  display.textContent=total+' / 15 — '+gcsRangeLabel(total)+' (E'+eye+' V'+verbal+' M'+motor+')';
}

function setV(bid,sid,lv,lbl){
  const el=document.getElementById(bid);
  el.className='vb'+(lv==='r'?' vr':lv==='y'?' vy':lv==='g'?' vg':'');
  const c={r:'var(--red2)',y:'var(--orange2)',g:'var(--green2)','':'var(--t2)'};
  document.getElementById(sid).innerHTML='<span style="color:'+c[lv]+';font-size:11px">'+lbl+'</span>';
}

function getBloodPressureAssessment(systolic,diastolic){
  if(systolic<=0||diastolic<=0)return {label:'',level:''};
  if(systolic===120&&diastolic===80)return {label:'Normal',level:'g'};
  if(systolic>180)return {label:'Severe Hypertension',level:'r'};
  if(systolic>=140||diastolic>=90)return {label:'Stage 2 Hypertension',level:'r'};
  if(systolic>=130||diastolic>=80)return {label:'Stage 1 Hypertension',level:'y'};
  if(systolic>=120&&systolic<=129&&diastolic<80)return {label:'Elevated',level:'y'};
  if(systolic<=70||diastolic<=40)return {label:'Stage 3 Hypotension (Severe)',level:'r'};
  if(systolic<=80||diastolic<=50)return {label:'Stage 2 Hypotension (Moderate)',level:'r'};
  if(systolic<=85||diastolic<=55)return {label:'Stage 1 Hypotension (Mild)',level:'y'};
  if(systolic<=90||diastolic<=60)return {label:'Low',level:'y'};
  return {label:'Normal',level:'g'};
}

function colorV(){
  const s=+document.getElementById('bps').value||0;
  const dia=+document.getElementById('bpd').value||0;
  const h=+document.getElementById('hr').value||0;
  const tp=+document.getElementById('tmp').value||0;
  const sp=+document.getElementById('spo').value||0;
  const rr=+document.getElementById('rr').value||0;
  const bpAssessment=getBloodPressureAssessment(s,dia);
  setV('vbp','st_bp',bpAssessment.level,bpAssessment.label);
  // HR
  if(h>0&&h<=40)setV('vhr','st_hr','r','Bradycardia');
  else if(h>40&&h<60)setV('vhr','st_hr','y','Low');
  else if(h>=60&&h<=100)setV('vhr','st_hr','g','Normal');
  else if(h>100)setV('vhr','st_hr',h>=130?'r':'y','Tachycardia');
  else setV('vhr','st_hr','','');
  // Temp
  if(tp>0&&tp<28)setV('vtmp','st_tmp','r','Severe Hypothermia');
  else if(tp>=28&&tp<32)setV('vtmp','st_tmp','r','Moderate Hypothermia');
  else if(tp>=32&&tp<=35)setV('vtmp','st_tmp','y','Mild Hypothermia');
  else if(tp>35&&tp<36.5)setV('vtmp','st_tmp','y','Low Temperature');
  else if(tp>=36.5&&tp<=37.5)setV('vtmp','st_tmp','g','Normal');
  else if(tp>37.5&&tp<38)setV('vtmp','st_tmp','y','Elevated Temperature');
  else if(tp>=38&&tp<=43)setV('vtmp','st_tmp','r','Fever / Hyperthermia');
  else if(tp>43)setV('vtmp','st_tmp','r','High Fever');
  else setV('vtmp','st_tmp','','');
  // SpO2
  if(document.getElementById('spo').value===''||(document.getElementById('is_unidentified').checked&&sp===0))setV('vspo','st_spo','','');
  else if(sp<90)setV('vspo','st_spo','r','Low Blood Oxygen');
  else if(sp<95)setV('vspo','st_spo','y','Below Normal');
  else if(sp<=100)setV('vspo','st_spo','g','Normal');
  else setV('vspo','st_spo','','Invalid Reading');
  // RR
  if(rr>0&&rr<12)setV('vrr','st_rr','y','Bradypnea');
  else if(rr>=12&&rr<=20)setV('vrr','st_rr','g','Normal');
  else if(rr>20)setV('vrr','st_rr','y','Tachypnea');
  else setV('vrr','st_rr','','');
}

function fd(){
  const o={};
  new FormData(document.getElementById('tf')).forEach((v,k)=>o[k]=k==='date_of_birth'?dobToIso(v):v);
  o.is_unidentified=document.getElementById('is_unidentified').checked?1:0;
  o.address = buildAddressString();
  o.pwd = document.getElementById('pwd_f')?.checked ? 1 : 0;
  return o;
}
function showTriageFeedback(message,tone='error'){
  const feedback=document.getElementById('triageFeedback');
  feedback.textContent=message;
  feedback.className='triage-feedback '+(tone==='success'?'success':'error');
  feedback.style.display='block';
  if(typeof window.showSnackbar==='function')window.showSnackbar(message,tone);
}
function ensureDraftReady(){
  if(draftLoadState==='ready')return true;
  showTriageFeedback(draftLoadState==='loading'
    ?'Please wait while the saved draft is loading.'
    :'The draft could not be loaded. Start a new triage or reopen the draft from Patient Log.');
  return false;
}
function showEmergencyAlert(title,message,redirectAfterClose=false,showErAction=false){
  const modal=document.getElementById('emergencyAlertModal');
  document.querySelector('.triage-layout').classList.add('emergency-modal-open');
  document.getElementById('emergencyAlertTitle').textContent=title;
  document.getElementById('emergencyAlertMessage').textContent=message;
  emergencyAlertRedirectAfterClose=redirectAfterClose;
  document.getElementById('emergencyAlertSend').style.display=showErAction?'inline-flex':'none';
  const acknowledge=document.getElementById('emergencyAlertAcknowledge');
  acknowledge.textContent=redirectAfterClose?'Acknowledge':'Review Triage';
  acknowledge.className='btn '+(redirectAfterClose?'b-red':'b-ghost');
  modal.style.display='flex';
  playAlertSound();
  (showErAction?document.getElementById('emergencyAlertSend'):acknowledge).focus();
}
function closeEmergencyAlert(){
  document.getElementById('emergencyAlertModal').style.display='none';
  document.querySelector('.triage-layout').classList.remove('emergency-modal-open');
  if(emergencyAlertRedirectAfterClose){
    window.location.href='triage.php';
    return;
  }
  document.getElementById('r_er').focus();
  document.getElementById('r_er').scrollIntoView({behavior:'smooth',block:'center'});
}
function sendEmergencyAlertFromModal(){
  document.getElementById('emergencyAlertModal').style.display='none';
  document.querySelector('.triage-layout').classList.remove('emergency-modal-open');
  doER();
}
function clearTriageFeedback(){
  const feedback=document.getElementById('triageFeedback');
  feedback.textContent='';
  feedback.style.display='none';
  feedback.className='triage-feedback';
}
function updateFinalCategory(){
  const finalCategorySelect=document.getElementById('dss_final_category');
  const selectedValue=finalCategorySelect.value;
  const selected=selectedValue?Number(selectedValue):null;
  const recommendedValue=aiRes?.decision_support?.recommended_category;
  const recommended=recommendedValue===null||recommendedValue===undefined?null:Number(recommendedValue);
  const changesCategory=selected!==null&&recommended!==null
    &&triageCategoryGroup(selected)!==triageCategoryGroup(recommended);
  const category=recommended===null?selected:(changesCategory?selected:recommended);
  if(selected!==null&&recommended!==null&&!changesCategory)finalCategorySelect.value='';
  const needsNurseDecision=recommended===null||changesCategory;
  const manualDecisionSelected=needsNurseDecision&&selected!==null;
  document.getElementById('dss_final_reason_wrap').style.display=manualDecisionSelected?'block':'none';
  document.getElementById('dssConfirmLabel').style.display=manualDecisionSelected?'flex':'none';
  if(!manualDecisionSelected){
    document.getElementById('dss_final_reason').value='';
    document.getElementById('final_confirmation').checked=false;
  }
  const response={1:'Immediate',2:'Within 10 minutes',3:'Within 30 minutes',4:'Within 60 minutes',5:'Within 120 minutes'};
  const tone=category===null?'u':(category<=2?'e':(category<=4?'u':'n'));
  const main=document.getElementById('r_main');
  main.className='cls-main '+(tone==='e'?'ce':(tone==='u'?'cu':'cn'));
  main.textContent=category===null?'Nurse review required':triageCategoryLabel(category);
  document.getElementById('r_sub').textContent=category===null
    ? 'Review the findings and select a final classification.'
    : 'Review the clinical findings before saving.';
  const showRecommendation=recommended===null||category===null
    ||triageCategoryGroup(category)!==triageCategoryGroup(recommended);
  document.getElementById('r_dss_recommendation_row').style.display=showRecommendation?'flex':'none';
  document.getElementById('r_dss_category').textContent=recommended===null
    ? 'No automatic classification — nurse review required'
    : triageCategoryLabel(recommended);
  document.getElementById('dss_final_category_label').textContent=recommended===null
    ? 'Final nurse classification'
    : 'Change classification (optional)';
  finalCategorySelect.options[0].textContent=recommended===null
    ? 'Select final classification'
    : 'Keep recommended classification';
  document.getElementById('r_dss_response').textContent=category===null?'Nurse review required':response[category];
  document.getElementById('saveTriageButton').textContent=category!==null&&Number(category)<=2
    ?'Save Emergency Arrival & Notify Doctor'
    :category!==null?'Save & Send to Department Nurse':'Save Triage Record';
}
function triageCategoryGroup(category){
  const value=Number(category);
  if(value===1||value===2)return 'Emergency';
  if(value===3||value===4)return 'Urgent';
  if(value===5)return 'Non-Urgent';
  return null;
}
function triageCategoryControlValue(category){
  const group=triageCategoryGroup(category);
  return group==='Emergency'?'1':group==='Urgent'?'3':group==='Non-Urgent'?'5':'';
}
function triageCategoryLabel(category){
  const value=Number(category);
  if(value===1||value===2)return 'Emergency';
  if(value===3||value===4)return 'Urgent';
  if(value===5)return 'Non-Urgent';
  return 'Nurse review required';
}
function toggleUnidentifiedPatient(){
  const unknown=document.getElementById('is_unidentified').checked;
  const last=document.getElementById('ln_f');
  const first=document.getElementById('fn_f');
  const middle=document.getElementById('mn_f');
  const dob=document.getElementById('dob');
  const sex=document.getElementById('sex_f');
  const contact=document.getElementById('contact_f');
  const occupation=document.getElementById('occupation_f');
  [last,first,middle,sex,contact,occupation].forEach(field=>{field.disabled=unknown;});
  if(typeof window.setDatePickerDisabled==='function')window.setDatePickerDisabled(dob,unknown);
  last.value=unknown?'Unknown':'';
  first.value=unknown?'Patient':'';
  middle.value='';
  dob.value='';
  dob.dispatchEvent(new Event('change',{bubbles:true}));
  sex.value='';
  contact.value='';
  occupation.value='';
  document.getElementById('age_f').value='';
  document.getElementById('temporaryIdNotice').style.display=unknown?'block':'none';
  document.getElementById('rpLinkedBanner').style.display='none';
  document.getElementById('rpAddressMissingNotice').style.display='none';
  document.getElementById('pmid_f').value='';
  document.getElementById('patient_registry_is_returning').value='0';
  document.getElementById('returningPatientLookup').style.display=unknown?'none':'inline-flex';
  document.getElementById('vitalSignsCard').style.display=unknown?'none':'';
  document.getElementById('chiefComplaintCard').style.display=unknown?'none':'';
  document.getElementById('regularTriageActions').style.display=unknown?'none':'flex';
  document.getElementById('temporaryEmergencyActions').style.display=unknown?'flex':'none';
  document.getElementById('rp0').textContent=unknown
    ? 'Temporary emergency cases are sent directly for ER referral and are not given a routine queue number.'
    : 'Fill in patient data then click Submit for Triage Analysis.';
  document.getElementById('rp0').style.display='block';
  document.getElementById('rp2').style.display='none';
  document.getElementById('r_er').style.display='none';
  aiRes=null;
  if(unknown){
    ['bps','bpd','hr','tmp','spo','rr','wt','ht','bmi','primary_complaint','duration_value','additional_notes']
      .forEach(id=>{const field=document.getElementById(id);if(field)field.value='';});
    clearTriageFeedback();
  }
  updatePregnancyComplaintWarning();
}
let addressData = {};
let addressDataReady=Promise.resolve();
let patientAddressFillPromise=Promise.resolve();
let patientAddressFillRequest=0;
const addressPickerIds=['address_region','address_province','address_city','address_barangay'];
function renderAddressPicker(selectId){
  const select=document.getElementById(selectId);
  const trigger=document.getElementById(selectId+'_trigger');
  const value=document.getElementById(selectId+'_value');
  const menu=document.getElementById(selectId+'_menu');
  if(!select||!trigger||!value||!menu)return;
  trigger.disabled=select.disabled;
  value.textContent=select.options[select.selectedIndex]?.textContent||'Select';
  menu.replaceChildren();
  Array.from(select.options).filter((option)=>option.value!=='').forEach((option)=>{
    const item=document.createElement('button');
    item.type='button';
    item.className='address-picker-option';
    item.setAttribute('role','option');
    item.setAttribute('aria-selected',String(option.value===select.value));
    item.textContent=option.textContent;
    item.addEventListener('click',()=>selectAddressPickerOption(selectId,option.value));
    menu.appendChild(item);
  });
}
function renderAddressPickers(){
  addressPickerIds.forEach(renderAddressPicker);
}
function closeAddressPickers(){
  addressPickerIds.forEach((selectId)=>{
    const trigger=document.getElementById(selectId+'_trigger');
    const menu=document.getElementById(selectId+'_menu');
    if(trigger)trigger.setAttribute('aria-expanded','false');
    if(menu)menu.hidden=true;
  });
  document.getElementById('patientInformationCard').classList.remove('address-list-open');
}
function toggleAddressPicker(selectId){
  const select=document.getElementById(selectId);
  const trigger=document.getElementById(selectId+'_trigger');
  const menu=document.getElementById(selectId+'_menu');
  if(!select||!trigger||!menu||select.disabled)return;
  if(!menu.hidden){closeAddressPickers();return;}
  closeAddressPickers();
  menu.hidden=false;
  trigger.setAttribute('aria-expanded','true');
  document.getElementById('patientInformationCard').classList.add('address-list-open');
}
function selectAddressPickerOption(selectId,value){
  const select=document.getElementById(selectId);
  const trigger=document.getElementById(selectId+'_trigger');
  if(!select||select.disabled)return;
  select.value=value;
  if(selectId==='address_region')updateAddressProvinceOptions();
  else if(selectId==='address_province')updateAddressCityOptions();
  else if(selectId==='address_city')updateAddressBarangayOptions();
  renderAddressPickers();
  closeAddressPickers();
  trigger.focus();
}
function handleAddressPickerKeydown(event,selectId){
  const menu=document.getElementById(selectId+'_menu');
  const trigger=document.getElementById(selectId+'_trigger');
  if(event.key==='Escape'){
    event.preventDefault();
    closeAddressPickers();
    trigger.focus();
    return;
  }
  const options=Array.from(menu.querySelectorAll('.address-picker-option'));
  const current=options.indexOf(document.activeElement);
  let next=null;
  if(event.key==='ArrowDown')next=Math.min(options.length-1,current+1);
  else if(event.key==='ArrowUp')next=Math.max(0,current-1);
  else if(event.key==='Home')next=0;
  else if(event.key==='End')next=options.length-1;
  if(next!==null&&options[next]){
    event.preventDefault();
    options[next].focus();
  }
}
function initAddressPickers(){
  addressPickerIds.forEach((selectId)=>{
    const trigger=document.getElementById(selectId+'_trigger');
    const menu=document.getElementById(selectId+'_menu');
    if(!trigger||!menu)return;
    trigger.addEventListener('click',()=>toggleAddressPicker(selectId));
    trigger.addEventListener('keydown',(event)=>{
      if(event.key==='ArrowDown'||event.key==='ArrowUp'){
        event.preventDefault();
        toggleAddressPicker(selectId);
        const options=Array.from(menu.querySelectorAll('.address-picker-option'));
        const target=event.key==='ArrowUp'?options[options.length-1]:options[0];
        target?.focus();
      }
    });
    menu.addEventListener('keydown',(event)=>handleAddressPickerKeydown(event,selectId));
  });
  document.addEventListener('click',(event)=>{
    if(!event.target.closest('.address-picker'))closeAddressPickers();
  });
  document.addEventListener('focusin',(event)=>{
    if(!event.target.closest('.address-picker'))closeAddressPickers();
  });
  renderAddressPickers();
}
function buildAddressString(){
  const region = document.getElementById('address_region')?.value || '';
  const province = document.getElementById('address_province')?.value || '';
  const city = document.getElementById('address_city')?.value || '';
  const barangay = document.getElementById('address_barangay')?.value || '';
  const line = document.getElementById('ad_line')?.value || '';
  return [line, barangay, city, province, region].filter(Boolean).join(', ');
}
function clearPatientAddress(){
  const region=document.getElementById('address_region');
  if(region){
    region.value='';
    updateAddressProvinceOptions();
  }
  const line=document.getElementById('ad_line');
  const address=document.getElementById('ad_f');
  if(line)line.value='';
  if(address)address.value='';
  renderAddressPickers();
}
function takeAddressSuffix(address,candidates){
  const trimmed=address.trim();
  for(const candidate of [...candidates].sort((a,b)=>b.length-a.length)){
    if(trimmed.toLowerCase()===candidate.toLowerCase())return {value:candidate,remaining:''};
    const escaped=candidate.replace(/[.*+?^${}()|[\]\\]/g,'\\$&');
    const match=trimmed.match(new RegExp(',\\s*'+escaped+'\\s*$','i'));
    if(match)return {value:candidate,remaining:trimmed.slice(0,match.index).trim()};
  }
  return null;
}
function parseLegacyPatientAddress(address){
  let remaining=String(address||'').trim();
  if(!remaining)return null;
  const region=takeAddressSuffix(remaining,Object.keys(addressData));
  if(!region)return null;
  remaining=region.remaining;
  const province=takeAddressSuffix(remaining,Object.keys(addressData[region.value]||{}));
  if(!province)return null;
  remaining=province.remaining;
  const city=takeAddressSuffix(remaining,Object.keys(addressData[region.value]?.[province.value]||{}));
  if(!city)return null;
  remaining=city.remaining;
  const barangay=takeAddressSuffix(remaining,addressData[region.value]?.[province.value]?.[city.value]||[]);
  if(!barangay)return null;
  remaining=barangay.remaining;
  return {region:region.value,province:province.value,city:city.value,barangay:barangay.value,line:remaining};
}
async function populateAddressFromProfile(profile){
  const request=++patientAddressFillRequest;
  await addressDataReady;
  if(request!==patientAddressFillRequest)return;
  clearPatientAddress();
  const legacy=parseLegacyPatientAddress(profile.address||'');
  const hasStructuredLocation=Boolean(profile.address_region||profile.address_province||profile.address_city||profile.address_barangay);
  const parts={
    region:profile.address_region||legacy?.region||'',
    province:profile.address_province||legacy?.province||'',
    city:profile.address_city||legacy?.city||'',
    barangay:profile.address_barangay||legacy?.barangay||'',
    line:profile.address_line||(legacy?legacy.line:(hasStructuredLocation?'':profile.address||''))
  };
  const region=document.getElementById('address_region');
  region.value=parts.region;
  updateAddressProvinceOptions();
  const province=document.getElementById('address_province');
  province.value=parts.province;
  updateAddressCityOptions();
  const city=document.getElementById('address_city');
  city.value=parts.city;
  updateAddressBarangayOptions();
  const barangay=document.getElementById('address_barangay');
  barangay.value=parts.barangay;
  const selectionsValid=(!parts.region||region.value===parts.region)
    &&(!parts.province||province.value===parts.province)
    &&(!parts.city||city.value===parts.city)
    &&(!parts.barangay||barangay.value===parts.barangay);
  if(!selectionsValid){
    region.value='';
    updateAddressProvinceOptions();
    parts.line=profile.address||profile.address_line||'';
  }
  document.getElementById('ad_line').value=parts.line;
  document.getElementById('ad_f').value=buildAddressString();
  renderAddressPickers();
}
function updateAddressProvinceOptions(){
  const region = document.getElementById('address_region').value;
  const provinceEl = document.getElementById('address_province');
  const cityEl = document.getElementById('address_city');
  const barangayEl = document.getElementById('address_barangay');
  provinceEl.innerHTML = '<option value="">Choose Region First</option>';
  cityEl.innerHTML = '<option value="">Choose Province First</option>';
  barangayEl.innerHTML = '<option value="">Choose City First</option>';
  provinceEl.disabled = true;
  cityEl.disabled = true;
  barangayEl.disabled = true;
  if (!region) return;
  if (!Object.prototype.hasOwnProperty.call(addressData, region)) {
    provinceEl.innerHTML = '<option value="">No provinces available</option>';
    return;
  }
  const provinces = Object.keys(addressData[region]);
  provinceEl.innerHTML = '<option value="">Select Province</option>';
  provinces.forEach((p)=>{ const opt = document.createElement('option'); opt.value = p; opt.textContent = p; provinceEl.appendChild(opt); });
  provinceEl.disabled = provinces.length === 0;
  if (!provinces.length) provinceEl.innerHTML = '<option value="">No provinces available</option>';
}
function updateAddressCityOptions(){
  const region = document.getElementById('address_region').value;
  const province = document.getElementById('address_province').value;
  const cityEl = document.getElementById('address_city');
  const barangayEl = document.getElementById('address_barangay');
  cityEl.innerHTML = '<option value="">Choose Province First</option>';
  barangayEl.innerHTML = '<option value="">Choose City First</option>';
  cityEl.disabled = true;
  barangayEl.disabled = true;
  if (!region || !province) return;
  if (!Object.prototype.hasOwnProperty.call(addressData[region] || {}, province)) {
    cityEl.innerHTML = '<option value="">No cities available</option>';
    return;
  }
  const cities = Object.keys(addressData[region][province]);
  cityEl.innerHTML = '<option value="">Select City</option>';
  cities.forEach((c)=>{ const opt = document.createElement('option'); opt.value = c; opt.textContent = c; cityEl.appendChild(opt); });
  cityEl.disabled = cities.length === 0;
  if (!cities.length) cityEl.innerHTML = '<option value="">No cities available</option>';
}
function updateAddressBarangayOptions(){
  const region = document.getElementById('address_region').value;
  const province = document.getElementById('address_province').value;
  const city = document.getElementById('address_city').value;
  const barangayEl = document.getElementById('address_barangay');
  barangayEl.innerHTML = '<option value="">Choose City First</option>';
  barangayEl.disabled = true;
  if (!region || !province || !city) return;
  if (!addressData[region] || !addressData[region][province] || !Object.prototype.hasOwnProperty.call(addressData[region][province], city)) {
    barangayEl.innerHTML = '<option value="">No barangays available</option>';
    return;
  }
  const barangays = addressData[region][province][city];
  if (!Array.isArray(barangays) || barangays.length === 0) {
    barangayEl.innerHTML = '<option value="">No barangays available</option>';
    return;
  }
  barangayEl.innerHTML = '<option value="">Select Barangay</option>';
  barangays.forEach((b)=>{ const opt = document.createElement('option'); opt.value = b; opt.textContent = b; barangayEl.appendChild(opt); });
  barangayEl.disabled = false;
}
const vitalRanges={
  bp_systolic:[40,300,'Systolic BP must be between 40 and 300 mmHg.'],
  bp_diastolic:[20,200,'Diastolic BP must be between 20 and 200 mmHg.'],
  heart_rate:[20,250,'Heart Rate must be between 20 and 250 bpm.'],
  respiratory_rate:[1,100,'Respiratory Rate must be between 1 and 100 breaths/min.'],
  temperature:[25,45,'Temperature must be between 25 and 45 °C.'],
  spo2:[0,100,'SpO₂ must be between 0 and 100%.']
};
const validationLabels={
  last_name:'Last Name',first_name:'First Name',sex:'Sex',date_of_birth:'Birth Date',
  bp_systolic:'Systolic BP',  bp_diastolic:'Diastolic BP',heart_rate:'Heart Rate',
  respiratory_rate:'Respiratory Rate',temperature:'Temperature',spo2:'SpO₂',
  primary_complaint:'Primary Complaint',additional_notes:'Additional Notes / History',
  pregnancy_sex_reviewed:'Pregnancy-related complaint review',
  duration_value:'Duration',duration_unit:'Duration unit',
  weight:'Weight',height:'Height',
  gcs_eye:'GCS Eye Opening',gcs_verbal:'GCS Verbal Response',gcs_motor:'GCS Motor Response',
};
const validationGroups=[
  {label:'Patient Information',fields:['last_name','first_name','date_of_birth','sex']},
  {label:'Vital Signs',fields:['bp_systolic','bp_diastolic','heart_rate','temperature','spo2','respiratory_rate','weight','height']},
  {label:'Chief Complaint',fields:['primary_complaint','duration_value','duration_unit','pregnancy_sex_reviewed']},
  {label:'Glasgow Coma Scale',fields:['gcs_eye','gcs_verbal','gcs_motor']},
  {label:'Additional Notes / History',fields:['additional_notes']},
];
let validationAttempted=false;
let saveInProgress=false;
let pregnancyReviewKey='';
function newSubmissionToken(){
  if(window.crypto?.randomUUID)return window.crypto.randomUUID();
  const bytes=new Uint8Array(16);
  window.crypto.getRandomValues(bytes);
  bytes[6]=(bytes[6]&0x0f)|0x40;
  bytes[8]=(bytes[8]&0x3f)|0x80;
  const hex=Array.from(bytes,value=>value.toString(16).padStart(2,'0')).join('');
  return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`;
}
function rotateSubmissionToken(){
  document.getElementById('submission_token').value=newSubmissionToken();
}
function pregnancyComplaintNeedsSexReview(sex,complaint){
  return String(sex||'').trim().toLowerCase()==='male'
    &&/\b(?:pregnan\w*|gestation\w*|prenatal|antenatal|obstetric\w*)\b/i.test(String(complaint||''));
}
function updatePregnancyComplaintWarning(){
  const sex=document.getElementById('sex_f').value;
  const complaint=document.querySelector('[name="primary_complaint"]').value;
  const reviewKey=sex+'|'+complaint.trim().toLowerCase();
  const notice=document.getElementById('pregnancySexReviewNotice');
  const acknowledgement=document.querySelector('[name="pregnancy_sex_reviewed"]');
  const reviewNeeded=pregnancyComplaintNeedsSexReview(sex,complaint);
  if(reviewKey!==pregnancyReviewKey){
    acknowledgement.checked=false;
    pregnancyReviewKey=reviewKey;
  }
  notice.hidden=!reviewNeeded;
  if(!reviewNeeded)acknowledgement.removeAttribute('aria-invalid');
  if(validationAttempted)updateValidationHighlights(collectValidationIssues());
}
function collectValidationIssues(){
  const d=fd();
  const issues=[];
  const addIssue=(field,message)=>{
    const element=document.querySelector(`[name="${field}"]`);
    if(!element)return;
    const existing=issues.find(issue=>issue.field===field);
    if(existing)existing.message+=' '+message;
    else issues.push({
      field,
      label:validationLabels[field]||field,
      message,
      element,
      focusElement:field==='date_of_birth'&&typeof window.getDatePickerFocusElement==='function'
        ?window.getDatePickerFocusElement(element)
        :element
    });
  };

  if(!d.is_unidentified){
    [['last_name',d.last_name],['first_name',d.first_name]].forEach(([field,value])=>{
      if(!String(value||'').trim())addIssue(field,'This field is required.');
      else if(String(value).trim().length>100)addIssue(field,'Must be 100 characters or fewer.');
    });
    if(!d.sex)addIssue('sex','Select the patient’s gender.');
    else if(!['Male','Female'].includes(d.sex))addIssue('sex','Select Male or Female.');
    if(!d.date_of_birth)addIssue('date_of_birth','This field is required.');
    else if(!dobToIso(d.date_of_birth))addIssue('date_of_birth','Enter a valid calendar date.');
    else if(!dobInRange(d.date_of_birth))addIssue('date_of_birth','Use a date from January 1, 1900 through today.');
  }

  for(const [field,[min,max,message]] of Object.entries(vitalRanges)){
    const raw=String(d[field]??'').trim();
    if(raw==='')addIssue(field,'This field is required.');
    else if(!Number.isFinite(Number(raw))||Number(raw)<min||Number(raw)>max)addIssue(field,message);
    else if(field!=='temperature'&&!Number.isInteger(Number(raw)))addIssue(field,'Enter a whole number. '+message);
    else if(field==='temperature'&&!/^\d+(?:\.\d)?$/.test(raw))addIssue(field,'Enter a temperature to one decimal place. '+message);
  }
  const systolic=Number(d.bp_systolic),diastolic=Number(d.bp_diastolic);
  if(Number.isFinite(systolic)&&Number.isFinite(diastolic)&&systolic>0&&diastolic>0&&systolic<=diastolic){
    addIssue('bp_diastolic','Must be lower than the systolic blood pressure.');
  }

  if(!String(d.primary_complaint||'').trim())addIssue('primary_complaint','Describe the patient’s chief complaint.');
  else if(String(d.primary_complaint).trim().length>255)addIssue('primary_complaint','Must be 255 characters or fewer.');
  if(pregnancyComplaintNeedsSexReview(d.sex,d.primary_complaint)&&!d.pregnancy_sex_reviewed){
    addIssue('pregnancy_sex_reviewed','Review the recorded sex and pregnancy-related complaint before continuing.');
  }

  const duration=String(d.duration_value??'').trim();
  if(duration!==''&&(!Number.isInteger(Number(duration))||Number(duration)<1||Number(duration)>365)){
    addIssue('duration_value','Enter a whole number from 1 to 365, or leave it blank.');
  }
  if(duration!==''&&!['hours','days','weeks','months'].includes(d.duration_unit)){
    addIssue('duration_unit','Select a valid duration unit.');
  }
  [['weight',0.1,500,'Weight must be between 0.1 and 500 kg.'],['height',20,250,'Height must be between 20 and 250 cm.']].forEach(([field,min,max,message])=>{
    const raw=String(d[field]??'').trim();
    if(raw==='')return;
    if(!Number.isFinite(Number(raw))||Number(raw)<min||Number(raw)>max)addIssue(field,message);
    else if(field==='weight'&&!/^\d+(?:\.\d)?$/.test(raw))addIssue(field,'Enter weight to one decimal place or less.');
    else if(field==='height'&&!Number.isInteger(Number(raw)))addIssue(field,'Enter height as a whole number.');
  });
  const gcsOptions={
    gcs_eye:['1','2','3','4'],
    gcs_verbal:['1','2','3','4','5'],
    gcs_motor:['1','2','3','4','5','6']
  };
  const hasGcsResponse=Object.keys(gcsOptions).some(field=>String(d[field]??'')!=='');
  if(hasGcsResponse){
    Object.entries(gcsOptions).forEach(([field,allowed])=>{
      if(!allowed.includes(String(d[field]??'')))addIssue(field,'Complete all GCS components or leave GCS unrecorded.');
    });
  }
  return issues.sort((a,b)=>{
    if(a.element===b.element)return 0;
    return a.element.compareDocumentPosition(b.element)&4?-1:1;
  });
}
function updateValidationHighlights(issues){
  const form=document.getElementById('tf');
  form.querySelectorAll('.field-invalid').forEach(wrapper=>wrapper.classList.remove('field-invalid'));
  form.querySelectorAll('[aria-invalid="true"]').forEach(element=>element.removeAttribute('aria-invalid'));
  if(!validationAttempted)return;
  issues.forEach(issue=>{
    issue.element.setAttribute('aria-invalid','true');
    const wrapper=issue.element.closest('.fg,.vb')||issue.element;
    wrapper.classList.add('field-invalid');
  });
}
function scrollToTriageResult(){
  const panel=document.getElementById('triageResultPanel');
  if(!panel)return;
  requestAnimationFrame(()=>{
    panel.scrollIntoView({behavior:'smooth',block:'start'});
  });
}

function validate(){
  updatePregnancyComplaintWarning();
  const issues=collectValidationIssues();
  validationAttempted=true;
  if(issues.length>0){
    updateValidationHighlights(issues);
    const groupedFields=validationGroups.map(group=>{
      const fieldNames=issues.filter(issue=>group.fields.includes(issue.field)).map(issue=>issue.label);
      return fieldNames.length?group.label+':\n- '+fieldNames.join(', '):'';
    }).filter(Boolean);
    window.showSnackbar('Please complete the required fields:\n\n'+groupedFields.join('\n\n'),'error',8000,'center');
    const first=issues[0].focusElement;
    first.scrollIntoView({behavior:'smooth',block:'center'});
    first.focus({preventScroll:true});
    return false;
  }
  updateValidationHighlights(issues);
  return true;
}
function refreshValidationHighlights(){
  if(!validationAttempted)return;
  updateValidationHighlights(collectValidationIssues());
}

async function postWithDuplicateReview(url,payload){
  const patientSearch=[payload.last_name,payload.first_name,payload.middle_name].filter(Boolean).join(' ');
  const send=()=>fetch(url,{
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify(payload),
    credentials:'same-origin'
  });
  const readResponse=async response=>{
    const text=await response.text();
    try{return {data:JSON.parse(text),text};}
    catch(e){throw new Error('Server: '+text.substring(0,300));}
  };
  let response=await send();
  let result=await readResponse(response);
  if(response.status===409&&result.data.requires_duplicate_confirmation){
    const matches=Array.isArray(result.data.possible_duplicates)?result.data.possible_duplicates:[];
    const choice=await confirmDuplicateProfiles(result.data.error||'One or more existing profiles have the same first and last name.',matches);
    if(choice!=='continue'){
      if(choice==='review')openRpModal(patientSearch);
      throw new Error(choice==='review'
        ?'Review the matching profiles before continuing.'
        :'Possible matching profiles were not confirmed.');
    }
    payload.confirm_possible_duplicate=1;
    response=await send();
    result=await readResponse(response);
  }
  if(response.status===409){
    openRpModal(patientSearch);
  }
  if(!response.ok||result.data.error)throw new Error(result.data.error||'Request failed with status '+response.status+'.');
  return result.data;
}

let duplicateReviewResolver=null;
function confirmDuplicateProfiles(message,matches){
  const modal=document.getElementById('duplicateReviewModal');
  const intro=document.getElementById('duplicateReviewIntro');
  const list=document.getElementById('duplicateReviewMatches');
  intro.textContent=message;
  list.replaceChildren();
  matches.forEach(profile=>{
    const row=document.createElement('div');
    row.className='rp-result';
    row.setAttribute('role','listitem');
    const details=document.createElement('div');
    details.className='rp-result-details';
    const name=document.createElement('span');
    name.className='rp-result-name';
    name.textContent='Profile #'+profile.id+': '+[profile.last_name,profile.first_name,profile.middle_name].filter(Boolean).join(', ');
    const meta=document.createElement('span');
    meta.className='rp-result-meta';
    meta.textContent='DOB '+(profile.date_of_birth||'Not recorded')+' · '+(profile.sex||'Sex not recorded');
    details.append(name,meta);
    row.appendChild(details);
    list.appendChild(row);
  });
  document.getElementById('duplicateReviewContinue').disabled=matches.length===0;
  modal.style.display='flex';
  modal.setAttribute('aria-hidden','false');
  return new Promise(resolve=>{
    duplicateReviewResolver=resolve;
    modal.querySelector('.rp-modal-close').focus();
  });
}
function closeDuplicateReview(choice){
  const modal=document.getElementById('duplicateReviewModal');
  modal.style.display='none';
  modal.setAttribute('aria-hidden','true');
  const resolve=duplicateReviewResolver;
  duplicateReviewResolver=null;
  if(resolve)resolve(choice);
}

// Required field labels
function markRequired(){
  const reqFields=['last_name','first_name','sex','date_of_birth','bp_systolic','bp_diastolic','heart_rate','respiratory_rate','temperature','spo2','primary_complaint'];
  reqFields.forEach(name=>{
    const el=document.querySelector(`[name="${name}"]`);
    if(el){
      const label=el.closest('.fg,.vb')?.querySelector('label');
      if(label && !label.textContent.includes('*')){
        label.innerHTML=label.textContent+' <span style="color:var(--red2)">*</span>';
      }
    }
  });
}

async function runAI(){
  if(!ensureDraftReady())return;
  clearTriageFeedback();
  if(!validate())return;
  document.getElementById('rp0').style.display='none';
  document.getElementById('rp1').style.display='block';
  document.getElementById('rp2').style.display='none';
  scrollToTriageResult();
  let patientProfileSaved=false;
  try{
    await patientAddressFillPromise;
    const profile=await postWithDuplicateReview('api/save_patient_profile.php',fd());
    if(!Number.isInteger(Number(profile.patient_master_id))||Number(profile.patient_master_id)<1){
      throw new Error('Patient Registry did not return a valid profile ID.');
    }
    document.getElementById('pmid_f').value=String(profile.patient_master_id);
    document.getElementById('patient_registry_is_returning').value=profile.is_returning?'1':'0';
    const linkedBanner=document.getElementById('rpLinkedBanner');
    linkedBanner.style.display='block';
    linkedBanner.textContent='PATIENT PROFILE SAVED TO REGISTRY • ID #'+profile.patient_master_id;
    document.getElementById('rpAddressMissingNotice').style.display='none';
    patientProfileSaved=true;

    const res=await fetch('api/analyze.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(fd())});
    const txt=await res.text();
    let data;
    try{data=JSON.parse(txt);}catch(e){throw new Error('Server: '+txt.substring(0,200));}
    if(!res.ok||data.error)throw new Error(data.error||'Unable to analyze the triage assessment.');
    aiRes=data; renderResult(data);
  }catch(e){
    showTriageFeedback(patientProfileSaved
      ? 'Triage analysis failed. The patient profile was saved to Patient Registry. '+e.message
      : 'Unable to save the patient profile to Patient Registry: '+e.message,'error');
    document.getElementById('rp0').style.display='block';
  }finally{document.getElementById('rp1').style.display='none';}
}

function renderResult(r){
  document.getElementById('rp2').style.display='block';
  clearTriageFeedback();
  scrollToTriageResult();
  const dss=r.decision_support||{};
  const dssCategory=dss.category===null||dss.category===undefined?null:Number(dss.category);
  const recommendedValue=dss.recommended_category;
  const recommendedCategory=recommendedValue===null||recommendedValue===undefined?null:Number(recommendedValue);
  document.getElementById('dss_final_category').value='';
  document.getElementById('dss_final_reason').value='';
  document.getElementById('final_confirmation').checked=false;
  updateFinalCategory();
  document.getElementById('r_dss_mews').textContent=String(dss.mews_total??r.mews_total??'—');
  const gcsTotal=Number(dss.gcs_total);
  const gcsRange=Number.isInteger(gcsTotal)?gcsRangeLabel(gcsTotal):'';
  document.getElementById('r_dss_gcs').textContent=(dss.gcs_status||'GCS unavailable.')+(gcsRange?' — '+gcsRange+' (common range)':'');
  document.getElementById('r_dss_review').textContent=dss.requires_review
    ? 'Nurse review required'
    : 'Automatic classification — nurse confirmation optional';
  document.getElementById('r_dss_department').textContent=dss.department||'OPD';
  document.getElementById('r_dss_alert').textContent=(dss.alert||'NONE').replace(/_/g,' ');
  document.getElementById('r_dss').style.display='block';

  const rl=document.getElementById('r_risks');
  const sg=r.risk_signals||[];
  rl.replaceChildren();
  if(sg.length){
    sg.forEach(signal=>{
      const row=document.createElement('div');
      row.className='ri';
      const dot=document.createElement('div');
      dot.className='rd '+(/critical|immediate|high-risk|severe|red flag/i.test(signal)?'dr':'do');
      const text=document.createElement('span');
      text.textContent=signal;
      row.append(dot,text);
      rl.appendChild(row);
    });
  }else{
    const empty=document.createElement('div');
    empty.style.cssText='font-size:12px;color:var(--t3)';
    empty.textContent='No major risk signals.';
    rl.appendChild(empty);
  }
  const criticalVitals=Array.isArray(dss.critical_vitals)?dss.critical_vitals:[];
  const criticalAlert=document.getElementById('r_critical_vital_alert');
  document.getElementById('r_critical_vital_message').textContent=criticalVitals.length
    ?criticalVitals.join(', ')+': immediate reassessment and escalation under hospital protocol are recommended.'
    :'';
  criticalAlert.style.display=criticalVitals.length?'flex':'none';
  const hasEmergencyAlert=(dssCategory!==null&&dssCategory<=2)
    ||(recommendedCategory!==null&&recommendedCategory<=2);
  document.getElementById('r_er').style.display=hasEmergencyAlert?'block':'none';

  const mews=r.mews||{};
  const criticalMewsLabels=new Set(criticalVitals.map((label)=>String(label).toLowerCase()));
  const assessments=dss.vital_assessments||{};
  const mewsRows=[
    ['Systolic BP','bp','systolic_bp','Systolic blood pressure'],
    ['Heart Rate','hr','heart_rate','Heart rate'],
    ['Respiratory Rate','rr','respiratory_rate','Respiratory rate'],
    ['Temperature','temp','temperature','Temperature'],
    ['SpO₂','spo2','spo2','SpO₂']
  ];
  const mewsContainer=document.getElementById('r_mrows');
  mewsContainer.replaceChildren();
  mewsRows.forEach(([label,key,assessmentKey,criticalLabel])=>{
    const points=Number(mews[key])||0;
    const assessment=assessments[assessmentKey]||{label:'Not recorded',level:''};
    const critical=criticalMewsLabels.has(criticalLabel.toLowerCase());
    const row=document.createElement('div');
    row.className='mews-row';
    const name=document.createElement('span');
    name.textContent=label;
    const status=document.createElement('span');
    status.className='mews-sc';
    let direction='Normal';
    const assessmentLabel=String(assessment.label||'');
    if(assessmentLabel==='Not recorded'){
      direction='—';
    }else if(/low|hypo|brady/i.test(assessmentLabel)){
      direction='Low';
    }else if(/high|hypertension|tachy|fever|hyperthermia|elevated/i.test(assessmentLabel)){
      direction='High';
    }else if(points>0){
      direction='High';
    }
    if(direction==='—'){
      status.textContent='—';
    }else{
      const score=document.createElement('span');
      score.className='mews-component-score '+(points>=3?'critical':(points>0?'warning':'zero'));
      score.textContent=String(points);
      const directionLabel=document.createElement('span');
      directionLabel.className='mews-direction '+(critical||assessment.level==='r'
        ?'critical'
        :(assessment.level==='y'?'p':'normal'));
      directionLabel.textContent=direction;
      status.append(score,document.createTextNode(' - '),directionLabel);
    }
    row.append(name,status);
    mewsContainer.appendChild(row);
  });
  const mt=r.mews_total||0;
  const tEl=document.getElementById('r_mtot');
  const totalLevel=mt>=7?'me':(mt>=5?'mu':(mt>=3?'my':'mn'));
  tEl.className='mews-num '+totalLevel;
  tEl.textContent=String(mt);
  const riskLabel=document.getElementById('r_mrisk');
  riskLabel.className='mews-risk-label '+totalLevel;
  riskLabel.textContent=mt>=7?'Very High Risk':(mt>=5?'High Risk':(mt>=3?'Medium Risk':'Low Risk'));
  document.getElementById('r_symptom_category').textContent=r.symptom_category||'General symptoms';
  document.getElementById('r_dept').textContent=r.department||r.recommended_dept||'OPD';
  document.getElementById('r_dept_reason').textContent=r.department_reason||'Nurse review required.';
  document.getElementById('r_department').style.display='block';
  if(hasEmergencyAlert){
    showEmergencyAlert(
      'EMERGENCY ASSESSMENT',
      'The triage assessment recommends immediate ER review. This result has not been saved or sent yet.',
      false,
      true
    );
  }
}

// Sound alert for critical cases
function playAlertSound(){
  try{
    const AudioContext=window.AudioContext||window.webkitAudioContext;
    if(!AudioContext)return;
    const ctx=new AudioContext();
    const osc=ctx.createOscillator();
    const gain=ctx.createGain();
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.type='square';
    osc.frequency.setValueAtTime(880,ctx.currentTime);
    osc.frequency.exponentialRampToValueAtTime(440,ctx.currentTime+0.3);
    gain.gain.setValueAtTime(0.3,ctx.currentTime);
    gain.gain.exponentialRampToValueAtTime(0.01,ctx.currentTime+0.3);
    osc.start(ctx.currentTime);
    osc.stop(ctx.currentTime+0.3);
    // Second beep
    setTimeout(()=>{
      const osc2=ctx.createOscillator();
      const gain2=ctx.createGain();
      osc2.connect(gain2);
      gain2.connect(ctx.destination);
      osc2.type='square';
      osc2.frequency.setValueAtTime(880,ctx.currentTime);
      osc2.frequency.exponentialRampToValueAtTime(440,ctx.currentTime+0.3);
      gain2.gain.setValueAtTime(0.3,ctx.currentTime);
      gain2.gain.exponentialRampToValueAtTime(0.01,ctx.currentTime+0.3);
      osc2.start(ctx.currentTime);
      osc2.stop(ctx.currentTime+0.3);
    },400);
  }catch(e){console.log('Sound alert failed:',e);}
}

async function postSave(extra){
  await patientAddressFillPromise;
  const payload={...(aiRes||{}),...fd(),...extra};
  if(!extra.draft&&!Object.prototype.hasOwnProperty.call(extra,'final_confirmation')){
    payload.final_confirmation=document.getElementById('final_confirmation').checked?1:0;
  }
  return postWithDuplicateReview('api/save.php',payload);
}

async function doSave(){
  if(!ensureDraftReady())return;
  if(saveInProgress)return;
  clearTriageFeedback();
  if(!aiRes){showTriageFeedback('Submit the assessment for triage analysis before saving.');return;}
  if(!validate())return;
  const dss=aiRes.decision_support||{};
  const recommendedValue=dss.recommended_category;
  const recommended=recommendedValue===null||recommendedValue===undefined?null:Number(recommendedValue);
  const selectedValue=document.getElementById('dss_final_category').value;
  const selected=selectedValue?Number(selectedValue):null;
  const changesCategory=selected!==null&&recommended!==null
    &&triageCategoryGroup(selected)!==triageCategoryGroup(recommended);
  const needsNurseDecision=recommended===null||changesCategory;
  const category=recommended===null?selected:(changesCategory?selected:recommended);
  if(category===null){
    showTriageFeedback('Select the nurse-reviewed final classification.');
    document.getElementById('dss_final_category').focus();
    return;
  }
  const reason=document.getElementById('dss_final_reason').value.trim();
  if(needsNurseDecision&&!reason){
    showTriageFeedback('Enter a reason for the nurse-selected final classification.');
    document.getElementById('dss_final_reason').focus();
    return;
  }
  if(needsNurseDecision&&!requireFinalConfirmation())return;
  saveInProgress=true;
  const saveDetails={};
  if(needsNurseDecision){
    saveDetails.dss_override=String(category);
    saveDetails.dss_override_reason=reason;
  }
  try{
    const r=await postSave(saveDetails);
    if(r.error)throw new Error(r.error);
    if(!r.queue_number){
      const patientName=[document.getElementById('fn_f').value,document.getElementById('ln_f').value].filter(Boolean).join(' ');
      const caseDetails=[patientName,r.temporary_case_id?'Temporary Case ID '+r.temporary_case_id:null].filter(Boolean).join(' · ');
      showEmergencyAlert('ER REFERRAL SENT',caseDetails+' — sent to the ER immediately. No queue number was assigned.',true);
    }else{
      showTriageFeedback('Queue '+(r.queue_code||r.queue_number)+' · Sent to the '+r.department+' department for nurse assignment.','success');
      setTimeout(()=>{window.location.href='triage.php';},1800);
    }
  }catch(e){saveInProgress=false;showTriageFeedback('Unable to save triage: '+e.message,'error');}
}

async function saveTemporaryEmergencyCase(){
  if(!ensureDraftReady())return;
  if(saveInProgress)return;
  clearTriageFeedback();
  if(!document.getElementById('is_unidentified').checked){
    showTriageFeedback('Select Temporary emergency case before saving this record.');
    return;
  }
  saveInProgress=true;
  try{
    const r=await postSave({
      temporary_emergency:true,
      alert_er:true,
      dss_override:'1',
      dss_override_reason:'Temporary emergency case submitted for immediate ER referral.',
      final_confirmation:1
    });
    if(r.error)throw new Error(r.error);
    const caseId=r.temporary_case_id?'Temporary Case ID '+r.temporary_case_id:'Temporary emergency case';
    showEmergencyAlert('ER REFERRAL SENT',caseId+' — sent to the ER immediately. No queue number was assigned.',true);
  }catch(e){
    saveInProgress=false;
    showTriageFeedback('Unable to save temporary emergency case: '+e.message,'error');
  }
}

function requireFinalConfirmation(){
  if(document.getElementById('final_confirmation').checked)return true;
  showTriageFeedback('Review the DSS result and confirm the final triage decision before saving.');
  document.getElementById('final_confirmation').focus();
  return false;
}

async function doER(){
  if(saveInProgress)return;
  clearTriageFeedback();
  if(!aiRes){
    showTriageFeedback('Submit the assessment for triage analysis before sending an ER alert.');
    return;
  }
  if(!validate()){
    return;
  }
  saveInProgress=true;
  try{
    const d=fd();
    const r=await postSave({alert_er:true,dss_override:'1',dss_override_reason:'Nurse initiated ER alert',final_confirmation:1});
    if(r.error)throw new Error(r.error);
    window.setNextSnackbar('ER alert sent for '+(d.first_name+' '+d.last_name).trim()+'. No queue number was assigned.','success');
    window.location.href='triage.php';
  }catch(e){
    saveInProgress=false;
    showTriageFeedback('Unable to send ER alert: '+e.message,'error');
  }
}

async function saveDraft(){
  if(!ensureDraftReady())return;
  if(saveInProgress)return;
  clearTriageFeedback();
  const d=fd();
  if(!d.last_name||!d.first_name){showTriageFeedback('Enter the patient’s first and last name before saving a draft.');return;}
  saveInProgress=true;
  try{
    const updatingDraft=Boolean(document.getElementById('resume_draft_id').value);
    const r=await postSave({draft:true});
    if(r.error)throw new Error(r.error);
    activateDraftResume(r.id);
    showTriageFeedback((updatingDraft?'Draft updated':'Draft saved')+' · Triage #'+r.id+'.','success');
    rotateSubmissionToken();
  }catch(e){showTriageFeedback('Unable to save draft: '+e.message,'error');}
  finally{saveInProgress=false;}
}

function clearAll(){
  clearTriageFeedback();
  document.getElementById('clearConfirm').style.display='flex';
}
function cancelClearAll(){
  document.getElementById('clearConfirm').style.display='none';
}
function confirmClearAll(){
  document.getElementById('tf').reset();
  updatePregnancyComplaintWarning();
  document.getElementById('resume_draft_id').value='';
  document.querySelector('.topbar .tb-l h2').textContent='New Patient Triage';
  document.getElementById('draftResumeBanner').style.display='none';
  draftLoadState='ready';
  window.history.replaceState({},'','triage.php');
  patientAddressFillRequest++;
  patientAddressFillPromise=Promise.resolve();
  document.getElementById('address_region').value='';
  updateAddressProvinceOptions();
  renderAddressPickers();
  rotateSubmissionToken();
  validationAttempted=false;
  updateValidationHighlights([]);
  toggleUnidentifiedPatient();
  document.getElementById('rp0').style.display='block';
  document.getElementById('rp2').style.display='none';
  document.getElementById('clearConfirm').style.display='none';
  document.getElementById('dss_final_category').value='';
  document.getElementById('dss_final_reason').value='';
  document.getElementById('dss_final_reason_wrap').style.display='none';
  document.getElementById('final_confirmation').checked=false;
  clearTriageFeedback();
  aiRes=null;
  ['vbp','vhr','vtmp','vspo','vrr'].forEach(id=>{const el=document.getElementById(id);if(el)el.className='vb';});
  ['st_bp','st_hr','st_tmp','st_spo','st_rr'].forEach(id=>{const el=document.getElementById(id);if(el)el.textContent='';});
}

function activateDraftResume(draftId){
  const id=Number(draftId);
  if(!Number.isInteger(id)||id<1)throw new Error('The saved draft did not return a valid ID.');
  document.getElementById('resume_draft_id').value=String(id);
  document.querySelector('.topbar .tb-l h2').textContent='Resume Triage Draft';
  const banner=document.getElementById('draftResumeBanner');
  banner.textContent='Draft #'+id+' is loaded. Save Draft updates this record; complete the assessment to submit it to the appropriate workflow.';
  banner.style.display='block';
  draftLoadState='ready';
  window.history.replaceState({},'','triage.php?resume_draft='+id);
}

async function loadSavedDraft(draftId){
  try{
    const response=await fetch('api/load_draft.php?id='+encodeURIComponent(draftId),{
      credentials:'same-origin',
      cache:'no-store'
    });
    const result=await response.json();
    if(!response.ok||!result.success||!result.draft){
      throw new Error(result.error||'Unable to load this draft.');
    }
    const draft=result.draft;
    document.getElementById('is_unidentified').checked=Number(draft.is_unidentified)===1;
    toggleUnidentifiedPatient();
    const fieldNames=[
      'last_name','first_name','middle_name','date_of_birth','sex',
      'contact_number','occupation','bp_systolic','bp_diastolic','heart_rate',
      'respiratory_rate','temperature','spo2','weight','height','gcs_eye',
      'gcs_verbal','gcs_motor','primary_complaint','duration_value','duration_unit',
      'additional_notes','onset_type'
    ];
    fieldNames.forEach((name)=>{
      const field=document.querySelector('#tf [name="'+name+'"]');
      if(!field)return;
      const value=draft[name];
      field.value=value===null||value===undefined?'':String(value);
      if(name==='date_of_birth')field.dispatchEvent(new Event('change',{bubbles:true}));
    });
    updatePregnancyComplaintWarning();
    calcAge();
    document.getElementById('pmid_f').value=draft.patient_master_id||'';
    document.getElementById('patient_registry_is_returning').value=Number(draft.is_returning)?'1':'0';
    document.getElementById('resume_draft_id').value=String(draft.draft_id);
    if(draft.temporary_case_id)document.getElementById('temporary_case_id').value=draft.temporary_case_id;
    const pwdField=document.getElementById('pwd_f');
    if(pwdField)pwdField.checked=Number(draft.pwd)===1;
    patientAddressFillPromise=populateAddressFromProfile({
      address:draft.address||'',
      address_region:draft.address_region||'',
      address_province:draft.address_province||'',
      address_city:draft.address_city||'',
      address_barangay:draft.address_barangay||'',
      address_line:draft.address_line||''
    });
    await patientAddressFillPromise;
    calcAge();
    calcBMI();
    colorV();
    updateGcsTotal();
    updateDurationUnitLabel();
    aiRes=null;
    document.getElementById('rp2').style.display='none';
    document.getElementById('rp0').textContent='Review the saved assessment, make any needed updates, and submit it for triage analysis when ready.';
    const patientName=[draft.first_name,draft.last_name].filter(Boolean).join(' ');
    const linkedBanner=document.getElementById('rpLinkedBanner');
    if(draft.patient_master_id){
      linkedBanner.style.display='block';
      linkedBanner.textContent='DRAFT PATIENT PROFILE LINKED • '+patientName+' • ID #'+draft.patient_master_id;
    }
    activateDraftResume(draft.draft_id);
  }catch(error){
    draftLoadState='failed';
    const banner=document.getElementById('draftResumeBanner');
    banner.textContent='Unable to resume this draft: '+String(error.message||error)+' ';
    const newTriageLink=document.createElement('a');
    newTriageLink.href='triage.php';
    newTriageLink.textContent='Start a new triage';
    newTriageLink.style.color='inherit';
    newTriageLink.style.textDecoration='underline';
    banner.appendChild(newTriageLink);
    banner.style.display='block';
    showTriageFeedback('The draft could not be loaded. It has not been changed. '+String(error.message||error));
  }
}

// ============ Returning Patient Lookup ============
let rpTimer=null;
function openRpModal(searchText=null){
  const modal=document.getElementById('rpModal');
  modal.style.display='flex';
  modal.setAttribute('aria-hidden','false');
  setTimeout(()=>document.getElementById('rpSearch').focus(),80);
  const currentName=[document.getElementById('ln_f').value,document.getElementById('fn_f').value,document.getElementById('mn_f').value].filter(Boolean).join(' ');
  rpDoSearch(searchText===null?currentName:searchText);
}
function closeRpModal(){
  const modal=document.getElementById('rpModal');
  modal.style.display='none';
  modal.setAttribute('aria-hidden','true');
}
async function rpDoSearch(q){
  clearTimeout(rpTimer);
  rpTimer=setTimeout(async ()=>{
    try{
      const query=(q||'').trim();
      const r=await fetch('api/search_patient.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({query,limit:query?50:5}),credentials:'same-origin'});
      const d=await r.json();
      if(!r.ok||!d.ok)throw new Error(d.error||'Patient search failed.');
      const el=document.getElementById('rpResults');
      el.replaceChildren();
      if(!d.results||!d.results.length){
        const empty=document.createElement('p');
        empty.className='rp-results-message';
        empty.textContent='No matching patients. Select New Patient below to continue.';
        el.appendChild(empty);
        return;
      }
      d.results.forEach(p=>{
        const visits=+p.visit_count||0;
        const last=p.last_visit?new Date(p.last_visit):null;
        const lastTxt=last?last.toLocaleDateString():'No prior visits';
        const name=(p.last_name||'')+', '+(p.first_name||'')+(p.middle_name?' '+p.middle_name:'');
        const dobTxt=p.date_of_birth||'—';
        const result=document.createElement('button');
        result.type='button';
        result.className='rp-result';
        result.addEventListener('click',()=>rpSelect(p));

        const details=document.createElement('span');
        details.className='rp-result-details';
        const heading=document.createElement('span');
        heading.className='rp-result-heading';
        const patientName=document.createElement('span');
        patientName.className='rp-result-name';
        patientName.textContent=name;
        const visitCount=document.createElement('span');
        visitCount.className='rp-result-count';
        visitCount.textContent=visits+' visit'+(visits===1?'':'s');
        heading.append(patientName,visitCount);

        const metadata=document.createElement('span');
        metadata.className='rp-result-meta';
        const displayedAge=p.age===null||p.age===undefined?'—':p.age;
        metadata.textContent=dobTxt+' ('+displayedAge+'y / '+(p.sex||'—')+')';
        details.append(heading,metadata);
        const profileAddress=p.address||[
          p.address_line,p.address_barangay,p.address_city,p.address_province,p.address_region
        ].filter((part)=>String(part||'').trim()!=='').join(', ');
        if(profileAddress){
          const address=document.createElement('span');
          address.className='rp-result-address';
          address.textContent=profileAddress;
          details.appendChild(address);
        }
        const appendProfileDetail=(label,value)=>{
          const text=String(value||'').trim();
          if(!text)return;
          const detail=document.createElement('span');
          detail.className='rp-result-meta';
          detail.textContent=label+': '+text.slice(0,180)+(text.length>180?'…':'');
          details.appendChild(detail);
        };
        appendProfileDetail('Medical history',p.medical_history);
        appendProfileDetail('Allergies',p.allergies);
        if(p.last_consultation_at){
          appendProfileDetail('Latest consultation',new Date(p.last_consultation_at).toLocaleDateString());
        }

        const lastVisit=document.createElement('span');
        lastVisit.className='rp-result-last-visit';
        lastVisit.textContent='Last: '+lastTxt;
        result.append(details,lastVisit);
        el.appendChild(result);
      });
    }catch(e){
      const results=document.getElementById('rpResults');
      results.replaceChildren();
      const error=document.createElement('p');
      error.className='rp-results-message rp-results-error';
      error.textContent='Search failed. Please try again.';
      results.appendChild(error);
    }
  },140);
}
function rpSelect(p){
  document.getElementById('pmid_f').value=p.id||'';
  document.getElementById('patient_registry_is_returning').value='1';
  if(p.last_name)document.getElementById('ln_f').value=p.last_name;
  if(p.first_name)document.getElementById('fn_f').value=p.first_name;
  if(p.middle_name)document.getElementById('mn_f').value=p.middle_name;
  if(p.date_of_birth){
    const dob=document.getElementById('dob');
    dob.value=p.date_of_birth;
    dob.dispatchEvent(new Event('change',{bubbles:true}));
  }
  if(p.sex)document.getElementById('sex_f').value=p.sex;
  updatePregnancyComplaintWarning();
  document.getElementById('contact_f').value=p.contact_number||'';
  document.getElementById('occupation_f').value=p.occupation||'';
  patientAddressFillPromise=populateAddressFromProfile(p);
  calcAge();
  closeRpModal();
  const savedAddress=[p.address,p.address_line,p.address_barangay,p.address_city,p.address_province,p.address_region]
    .some((value)=>String(value||'').trim()!=='');
  document.getElementById('rpAddressMissingNotice').style.display=savedAddress?'none':'block';
  const banner=document.getElementById('rpLinkedBanner');
  const visits=+p.visit_count||0;
  banner.style.display='block';
  banner.textContent='RETURNING PATIENT LINKED • '+visits+' prior visit'+(visits===1?'':'s')+' • ID #'+p.id;
}
// Auto-open lookup prompt on first visit (after page settles)
document.addEventListener('DOMContentLoaded',()=>{
  rotateSubmissionToken();
  markRequired();
  const triageForm=document.getElementById('tf');
  triageForm.addEventListener('input',refreshValidationHighlights);
  triageForm.addEventListener('change',refreshValidationHighlights);
  triageForm.addEventListener('input',invalidateAnalysisForAssessmentChange);
  triageForm.addEventListener('change',invalidateAnalysisForAssessmentChange);
  document.getElementById('dss_final_category').addEventListener('change',()=>{
    updateFinalCategory();
    clearTriageFeedback();
  });
  document.getElementById('sex_f').addEventListener('change',updatePregnancyComplaintWarning);
  document.querySelector('[name="primary_complaint"]').addEventListener('input',updatePregnancyComplaintWarning);
  document.getElementById('dss_final_reason').addEventListener('input',clearTriageFeedback);
  updatePregnancyComplaintWarning();
  updateDurationUnitLabel();
  const dobEl=document.getElementById('dob');
  if(dobEl){
    dobEl.addEventListener('input',()=>calcAge());
    dobEl.addEventListener('change',()=>calcAge());
  }
  initAddressPickers();
  addressDataReady=loadAddressData();
  if(RESUME_DRAFT_ID>0){
    sessionStorage.setItem('rp_seen','1');
    loadSavedDraft(RESUME_DRAFT_ID);
  }else if(!sessionStorage.getItem('rp_seen')){
    setTimeout(openRpModal,350);
    sessionStorage.setItem('rp_seen','1');
  }
});

async function loadAddressData(){
  const regionEl=document.getElementById('address_region');
  try{
    const response=await fetch('data/philippines_address.json',{cache:'force-cache'});
    if(!response.ok)throw new Error(`Location data request failed (${response.status}).`);
    const data=await response.json();
    if(!data || typeof data!=='object' || !Object.keys(data).length)throw new Error('Location data is empty or invalid.');
    addressData=data;
    regionEl.innerHTML='<option value="">Select Region</option>';
    Object.keys(addressData).sort((a,b)=>a.localeCompare(b)).forEach((region)=>{
      const option=document.createElement('option');
      option.value=region;
      option.textContent=region;
      regionEl.appendChild(option);
    });
    regionEl.disabled=false;
    renderAddressPickers();
  }catch(error){
    regionEl.innerHTML='<option value="">Location list unavailable</option>';
    regionEl.disabled=true;
    renderAddressPickers();
    console.error('Unable to load Philippine address data:',error);
  }
}

</script>
<?php require_once 'includes/layout_bot.php'; ?>

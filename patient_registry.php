<?php
require_once 'includes/config.php';
requireNurseStationView();
$db=db();
try {
    ensurePatientOccupationColumn($db);
} catch (RuntimeException $e) {
    http_response_code(500);
    die('Unable to prepare patient occupation field: '.clean($e->getMessage()));
}
$title='Patient Registry';
$error='';
$notice='';
$possibleDuplicates=[];

function patientRegistryRedirect($notice) {
    header('Location: patient_registry.php?notice='.urlencode($notice),true,303);
    exit;
}

if ($_SERVER['REQUEST_METHOD']==='POST' && !isNurse()) {
    http_response_code(403);
    $error='Super Admin access to the patient registry is read-only.';
} elseif ($_SERVER['REQUEST_METHOD']==='POST') {
    $action=(string)($_POST['action']??'');
    if (!validateCSRFToken($_POST['csrf_token']??'')) {
        http_response_code(400);
        $error='Security token expired. Reload the page and try again.';
    } elseif ($action==='save') {
        $id=(int)($_POST['id']??0);
        $last=formatPatientName((string)($_POST['last_name']??''));
        $first=formatPatientName((string)($_POST['first_name']??''));
        $middle=formatPatientName((string)($_POST['middle_name']??''));
        $dobInput=trim((string)($_POST['date_of_birth']??''));
        $sex=trim((string)($_POST['sex']??''));
        $address=trim((string)($_POST['address']??''));
        $contact=trim((string)($_POST['contact_number']??''));
        $occupation=trim((string)($_POST['occupation']??''));
        $mrn='';
        $history=trim((string)($_POST['medical_history']??''));
        $allergies=trim((string)($_POST['allergies']??''));
        $dob=$dobInput===''?null:$dobInput;

        if ($id<0) {
            $error='Invalid patient profile.';
        } elseif ($last==='' || $first==='') {
            $error='Last name and first name are required.';
        } elseif (mb_strlen($last)>100 || mb_strlen($first)>100 || mb_strlen($middle)>100) {
            $error='Patient names must be 100 characters or fewer.';
        } elseif ($sex!=='' && !in_array($sex,['Male','Female'],true)) {
            $error='Select a valid sex or leave it blank.';
        } elseif ($dob!==null && !dobOk($dob)) {
            $error='Date of birth must be a valid date between '.DOB_MIN.' and '.DOB_MAX.'.';
        } elseif (strlen($contact)>30 || mb_strlen($occupation)>100) {
            $error='Contact number must be 30 characters or fewer and occupation 100 characters or fewer.';
        } else {
            $age=$dob!==null?calculatePatientAge($dob):0;
            try{
                $profileMatches=findPotentialPatientProfiles($db,$last,$first,(string)($dob??''),$id,$middle,$sex);
            }catch(RuntimeException $e){
                $error=$e->getMessage();
                $profileMatches=[];
            }
            if($error===''){
                $identityMatches=array_values(array_filter($profileMatches,static function($profile)use($last,$first,$middle,$dob,$sex){
                    return patientProfileIdentityMatches($profile,$last,$first,$middle,(string)($dob??''),$sex);
                }));
                if($identityMatches){
                    $error='An exact matching patient profile already exists (ID #'.(int)$identityMatches[0]['id'].'). Open or update the existing profile instead of creating a duplicate.';
                }elseif($profileMatches&&empty($_POST['confirm_possible_duplicate'])){
                    $possibleDuplicates=$profileMatches;
                    $error='Profiles with the same first and last name were found. Review the matches and confirm this is a different patient before saving.';
                }
            }
            if ($error==='' && $id>0) {
                $currentAddressStmt=$db->prepare('SELECT address FROM patient_master WHERE id=? LIMIT 1');
                if(!$currentAddressStmt){
                    $error='Unable to check the current patient address: '.$db->error;
                }else{
                    $currentAddressStmt->bind_param('i',$id);
                    if(!$currentAddressStmt->execute()){
                        $error='Unable to check the current patient address: '.$currentAddressStmt->error;
                    }else{
                        $currentAddress=$currentAddressStmt->get_result()->fetch_assoc();
                        if(!$currentAddress)$error='Patient profile not found; it may have been deleted.';
                        $addressChanged=$currentAddress&&(string)($currentAddress['address']??'')!==$address;
                    }
                    $currentAddressStmt->close();
                }
            }
            if ($error==='' && $id>0) {
                $addressPartsUpdate=$addressChanged?',address_region=NULL,address_province=NULL,address_city=NULL,address_barangay=NULL,address_line=NULL':'';
                $stmt=$db->prepare("UPDATE patient_master SET last_name=?,first_name=?,middle_name=?,date_of_birth=?,age=?,sex=?,address=?,contact_number=?,occupation=?,medical_history=?,allergies=?$addressPartsUpdate WHERE id=?");
                if (!$stmt) {
                    $error='Unable to prepare patient update: '.$db->error;
                } elseif($error==='') {
                    $stmt->bind_param('ssssissssssi',$last,$first,$middle,$dob,$age,$sex,$address,$contact,$occupation,$history,$allergies,$id);
                    $updated=$stmt->execute();
                    $updateError=$stmt->error;
                    $stmt->close();
                    if (!$updated) {
                        $error='Unable to update patient: '.$updateError;
                    } else {
                        $check=$db->prepare("SELECT id FROM patient_master WHERE id=?");
                        if (!$check) {
                            $error='Unable to verify updated patient profile: '.$db->error;
                        } else {
                            $check->bind_param('i',$id);
                            if (!$check->execute()) {
                                $error='Unable to verify updated patient profile: '.$check->error;
                            } elseif (!$check->get_result()->fetch_assoc()) {
                                $error='Patient profile not found; it may have been deleted.';
                            } else {
                                $check->close();
                                writeAuditLog($db,'patient_registry_updated','patient_master',$id,'Updated patient registry profile for '.$first.' '.$last);
                                patientRegistryRedirect('updated');
                            }
                            $check->close();
                        }
                    }
                }
            } else {
                $stmt=$db->prepare("INSERT INTO patient_master (last_name,first_name,middle_name,date_of_birth,age,sex,address,contact_number,occupation,hospital_mrn,medical_history,allergies) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
                if (!$stmt) {
                    $error='Unable to prepare patient creation: '.$db->error;
                } else {
                    $stmt->bind_param('ssssisssssss',$last,$first,$middle,$dob,$age,$sex,$address,$contact,$occupation,$mrn,$history,$allergies);
                    if (!$stmt->execute()) {
                        $error='Unable to add patient: '.$stmt->error;
                    } else {
                        $id=(int)$db->insert_id;
                        $stmt->close();
                        writeAuditLog($db,'patient_registry_created','patient_master',$id,'Created patient registry profile for '.$first.' '.$last);
                        patientRegistryRedirect('added');
                    }
                    $stmt->close();
                }
            }
        }
    } else {
        $error='Invalid patient registry action.';
    }
}

$noticeMessages=[
    'added'=>'Patient profile added.',
    'updated'=>'Patient profile updated.',
];
$notice=$noticeMessages[(string)($_GET['notice']??'')]??'';
$search=trim((string)($_GET['q']??''));
$searchLike='%'.$search.'%';
$requestedPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$registryPage=is_int($requestedPage)&&$requestedPage>0?$requestedPage:1;
$registryLimit=20;
$registryCountStmt=$db->prepare("SELECT COUNT(*) AS total FROM patient_master pm".
    ($search!==''?" WHERE pm.last_name LIKE ? OR pm.first_name LIKE ? OR pm.middle_name LIKE ? OR pm.hospital_mrn LIKE ?":''));
if(!$registryCountStmt){
    $error=$error?:'Unable to prepare patient count: '.$db->error;
    $registryTotal=0;
}else{
    if($search!=='')$registryCountStmt->bind_param('ssss',$searchLike,$searchLike,$searchLike,$searchLike);
    if(!$registryCountStmt->execute()){
        $error=$error?:'Unable to count patient profiles: '.$registryCountStmt->error;
        $registryTotal=0;
    }else{
        $registryTotal=(int)($registryCountStmt->get_result()->fetch_assoc()['total']??0);
    }
    $registryCountStmt->close();
}
$registryPages=max(1,(int)ceil($registryTotal/$registryLimit));
$registryPage=min($registryPage,$registryPages);
$registryOffset=($registryPage-1)*$registryLimit;
$registryQueryValues=['q'=>$search,'list'=>1];
$listSql="SELECT pm.id,pm.last_name,pm.first_name,pm.middle_name,pm.date_of_birth,pm.sex,
    pm.address,pm.address_region,pm.address_province,pm.address_city,pm.address_barangay,pm.address_line,
    pm.contact_number,pm.occupation,pm.hospital_mrn,pm.medical_history,pm.allergies,
    (SELECT COUNT(*) FROM patient_master same_name
     WHERE same_name.last_name=pm.last_name AND same_name.first_name=pm.first_name) AS same_name_profile_count,
    (SELECT COUNT(*) FROM triage_records tr LEFT JOIN patients p ON p.id=tr.patient_id
     WHERE tr.patient_master_id=pm.id OR p.patient_master_id=pm.id) AS visit_count
    FROM patient_master pm";
if ($search!=='') {
    $listSql.=" WHERE pm.last_name LIKE ? OR pm.first_name LIKE ? OR pm.middle_name LIKE ? OR pm.hospital_mrn LIKE ?";
}
$listSql.=" ORDER BY pm.last_name,pm.first_name LIMIT ? OFFSET ?";
$list=$db->prepare($listSql);
$patients=[];
if (!$list) {
    $error=$error?:'Unable to prepare patient list: '.$db->error;
} else {
    if ($search!=='')$list->bind_param('ssssii',$searchLike,$searchLike,$searchLike,$searchLike,$registryLimit,$registryOffset);
    else $list->bind_param('ii',$registryLimit,$registryOffset);
    if (!$list->execute()) {
        $error=$error?:'Unable to load patient registry: '.$list->error;
    } else {
        $patients=$list->get_result()->fetch_all(MYSQLI_ASSOC);
    }
    $list->close();
}

    $viewId=(int)($_GET['view']??0);
        if($viewId===0&&$search!==''&&$registryTotal===1&&empty($_GET['list'])){
        $viewId=(int)$patients[0]['id'];
    }
    $viewedPatient=null;
    $recentEncounters=[];
    if($viewId>0){
        $view=$db->prepare("SELECT id,last_name,first_name,middle_name,date_of_birth,sex,address,address_region,address_province,address_city,address_barangay,address_line,contact_number,occupation,hospital_mrn,medical_history,allergies FROM patient_master WHERE id=?");
        if(!$view){
            $error=$error?:'Unable to prepare patient profile: '.$db->error;
        }else{
            $view->bind_param('i',$viewId);
            if(!$view->execute()){
                $error=$error?:'Unable to load patient profile: '.$view->error;
            }else{
                $viewedPatient=$view->get_result()->fetch_assoc();
                if(!$viewedPatient)$error=$error?:'Patient profile not found.';
            }
            $view->close();
        }
        if($viewedPatient){
            $encounters=$db->prepare("SELECT tr.id,COALESCE(tr.triaged_at,tr.created_at) AS encounter_at,tr.primary_complaint,tr.ai_class,tr.dss_category,tr.status,
                    tr.temporary_case_id,tr.disposition,tr.seen_at,tr.done_at,u.full_name AS doctor_name
                FROM triage_records tr
                LEFT JOIN users u ON u.id=tr.doctor_id
                WHERE tr.status<>'Draft'
                  AND (tr.patient_master_id=? OR tr.patient_id IN (SELECT p.id FROM patients p WHERE p.patient_master_id=?))
                  AND tr.created_at IS NOT NULL AND tr.created_at<>'0000-00-00 00:00:00'
                ORDER BY COALESCE(tr.triaged_at,tr.created_at) DESC,tr.id DESC LIMIT 10");
            if(!$encounters){
                $error=$error?:'Unable to prepare patient encounter history: '.$db->error;
            }else{
                $encounters->bind_param('ii',$viewId,$viewId);
                if(!$encounters->execute()){
                    $error=$error?:'Unable to load patient encounter history: '.$encounters->error;
                }else{
                    $recentEncounters=$encounters->get_result()->fetch_all(MYSQLI_ASSOC);
                }
                $encounters->close();
            }
            writeAuditLog($db,'patient_profile_viewed','patient_master',$viewId,'Viewed patient registry profile for '.$viewedPatient['first_name'].' '.$viewedPatient['last_name']);
        }
    }

    $editId=isNurse()?(int)($_GET['edit']??0):0;
$editing=null;
if ($editId>0) {
    $edit=$db->prepare("SELECT id,last_name,first_name,middle_name,date_of_birth,sex,address,contact_number,occupation,medical_history,allergies FROM patient_master WHERE id=?");
    if (!$edit) {
        $error=$error?:'Unable to prepare patient editor: '.$db->error;
    } else {
        $edit->bind_param('i',$editId);
        if (!$edit->execute()) {
            $error=$error?:'Unable to load patient for editing: '.$edit->error;
        } else {
            $editing=$edit->get_result()->fetch_assoc();
            if (!$editing) $error=$error?:'Patient profile not found.';
        }
        $edit->close();
    }
}
if($editing){
    writeAuditLog($db,'patient_profile_edit_viewed','patient_master',(int)$editing['id'],'Opened patient registry profile editor for '.$editing['first_name'].' '.$editing['last_name']);
}
$showForm=isNurse()&&($editing!==null || isset($_GET['add']) || ($error!=='' && ($_POST['action']??'')==='save'));
$formPatient=$editing?:[
    'id'=>0,'last_name'=>'','first_name'=>'','middle_name'=>'','date_of_birth'=>'','sex'=>'',
    'address'=>'','contact_number'=>'','occupation'=>'','medical_history'=>'','allergies'=>''
];
if ($error!=='' && ($_POST['action']??'')==='save') {
    foreach (['last_name','first_name','middle_name','date_of_birth','sex','address','contact_number','occupation','medical_history','allergies'] as $field) {
        $formPatient[$field]=(string)($_POST[$field]??'');
    }
    $formPatient['id']=(int)($_POST['id']??0);
}
$isEditingProfile=$showForm&&(int)$formPatient['id']>0;
$latestEditEncounter=null;
$editStatusLoaded=false;
if($isEditingProfile){
    $editStatus=$db->prepare("SELECT tr.status,COALESCE(tr.triaged_at,tr.created_at) AS encounter_at
        FROM triage_records tr
        WHERE tr.status<>'Draft'
          AND (tr.patient_master_id=? OR tr.patient_id IN (SELECT p.id FROM patients p WHERE p.patient_master_id=?))
          AND tr.created_at IS NOT NULL AND tr.created_at<>'0000-00-00 00:00:00'
        ORDER BY COALESCE(tr.triaged_at,tr.created_at) DESC,tr.id DESC LIMIT 1");
    if(!$editStatus){
        $error=$error?:'Unable to prepare patient status lookup: '.$db->error;
    }else{
        $editPatientId=(int)$formPatient['id'];
        $editStatus->bind_param('ii',$editPatientId,$editPatientId);
        if(!$editStatus->execute()){
            $error=$error?:'Unable to load latest patient status: '.$editStatus->error;
        }else{
            $latestEditEncounter=$editStatus->get_result()->fetch_assoc()?:null;
            $editStatusLoaded=true;
        }
        $editStatus->close();
    }
}
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <div>
      <h2>Patient Registry</h2>
    </div>
  </div>
</div>
<div class="body registry-page">
  <?php if($error): ?><div class="alert danger" data-snackbar="error"><?= clean($error) ?></div><?php endif; ?>
  <?php if($notice): ?><div class="alert success" data-snackbar="success"><?= clean($notice) ?></div><?php endif; ?>
  <?php if($viewedPatient): ?>
    <div class="card patient-profile-view">
      <div class="ch">
        <div><h3><?= clean(formatPatientName($viewedPatient['last_name'].', '.$viewedPatient['first_name'].' '.$viewedPatient['middle_name'])) ?></h3><span>Patient profile</span></div>
        <div class="patient-profile-actions">
          <a href="patient_registry.php<?= $search!==''?'?q='.urlencode($search).'&amp;list=1':'?list=1' ?>" class="btn b-ghost">Back to registry</a>
          <?php if(isNurse()): ?><a href="patient_registry.php?edit=<?= (int)$viewedPatient['id'] ?>#patient-form" class="btn b-blue">Edit profile</a><?php endif; ?>
        </div>
      </div>
      <div class="cb">
        <div class="patient-profile-grid">
          <div><span>Date of Birth</span><strong><?= !empty($viewedPatient['date_of_birth'])?clean($viewedPatient['date_of_birth']):'Not recorded' ?></strong></div>
          <div><span>Sex</span><strong><?= clean($viewedPatient['sex']?:'Not recorded') ?></strong></div>
          <div><span>Contact Number</span><strong><?= clean($viewedPatient['contact_number']?:'Not recorded') ?></strong></div>
          <div><span>Occupation</span><strong><?= clean($viewedPatient['occupation']?:'Not recorded') ?></strong></div>
          <div><span>Hospital MRN</span><strong><?= clean($viewedPatient['hospital_mrn']?:'Not recorded') ?></strong></div>
          <?php $displayAddress=formatPatientAddress($viewedPatient); ?>
          <div><span>Address</span><strong><?= clean($displayAddress?:'Not recorded') ?></strong></div>
          <div><span>Allergies</span><strong><?= clean($viewedPatient['allergies']?:'Not recorded') ?></strong></div>
          <div><span>Medical History</span><strong><?= clean($viewedPatient['medical_history']?:'Not recorded') ?></strong></div>
        </div>
      </div>
    </div>
    <div class="card patient-encounters">
      <div class="ch"><h3>Recent Triage Records</h3></div>
      <div class="table-scroll"><table class="tbl">
        <thead><tr><th>Date / Time</th><th>Complaint</th><th>Doctor / Disposition</th><th>Classification</th><th>Status</th><th></th></tr></thead>
        <tbody>
          <?php if(!$recentEncounters): ?><tr><td colspan="6" class="audit-empty">No dated triage records found.</td></tr>
          <?php else: foreach($recentEncounters as $encounter):
            $encounterClass=$encounter['dss_category']!==null&&$encounter['dss_category']!==''?triageCategoryLabel($encounter['dss_category']):triageClassLabel($encounter['ai_class']);
            $recordedAt=strtotime((string)$encounter['encounter_at']);
            if($recordedAt===false)continue;
          ?>
            <tr>
              <td><time datetime="<?= clean(date(DATE_ATOM,$recordedAt)) ?>"><?= clean(date('M d, Y g:i:s A',$recordedAt)) ?></time></td>
              <td><?= clean($encounter['primary_complaint']?:'Not recorded') ?></td>
              <td><?= clean($encounter['doctor_name']?:'Not recorded') ?><div style="font-size:11px;color:var(--t2)"><?= clean($encounter['disposition']?:'Not recorded') ?></div></td>
              <td><?= clean($encounterClass) ?></td>
              <td><?= clean($encounter['status']) ?></td>
              <td><a class="btn b-ghost" style="padding:5px 9px;font-size:12px" href="view_record.php?id=<?= (int)$encounter['id'] ?>&amp;back=patient_registry">View record</a></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table></div>
    </div>
  <?php else: ?>
  <?php if($showForm): ?>
  <div class="card" id="patient-form" style="margin-bottom:16px">
    <div class="ch"><h3><?= (int)$formPatient['id']>0?'Edit Patient Profile':'Add Patient Profile' ?></h3></div>
    <div class="cb">
      <?php if($isEditingProfile): ?>
      <div class="patient-edit-status" role="group" aria-label="Latest patient visit status">
        <div><span>Latest triage status</span><strong><?= !$editStatusLoaded?'Unavailable':($latestEditEncounter?clean($latestEditEncounter['status']):'No linked triage records') ?></strong></div>
        <div><span>Last visit</span><strong><?= !$editStatusLoaded?'Unavailable':($latestEditEncounter?clean(formatTriageRecordDateTime($latestEditEncounter['encounter_at']??null)):'—') ?></strong></div>
      </div>
      <?php endif; ?>
      <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int)$formPatient['id'] ?>">
        <?php if($possibleDuplicates): ?>
        <div class="alert warn" role="alert">
          <strong>Possible same-name profiles found.</strong> Compare each birth date and other patient details before adding this patient.
          <ul style="margin:8px 0 8px 20px">
            <?php foreach($possibleDuplicates as $possible): ?>
            <li><a href="patient_registry.php?edit=<?= (int)$possible['id'] ?>#patient-form">Profile #<?= (int)$possible['id'] ?> · <?= clean(formatPatientName($possible['last_name'].', '.$possible['first_name'].' '.$possible['middle_name'])) ?> · DOB <?= clean($possible['date_of_birth']?:'Not recorded') ?></a></li>
            <?php endforeach; ?>
          </ul>
          <label style="display:flex;align-items:flex-start;gap:8px;text-transform:none;letter-spacing:0">
            <input type="checkbox" name="confirm_possible_duplicate" value="1" required>
            I reviewed these profiles and confirmed this is a different patient.
          </label>
        </div>
        <?php endif; ?>
        <div class="patient-registry-edit-grid mb">
          <div class="fg"><label for="last_name">Last Name *</label><input id="last_name" name="last_name" maxlength="100" required value="<?= clean(formatPatientName($formPatient['last_name'])) ?>"></div>
          <div class="fg"><label for="first_name">First Name *</label><input id="first_name" name="first_name" maxlength="100" required value="<?= clean(formatPatientName($formPatient['first_name'])) ?>"></div>
          <div class="fg"><label for="middle_name">Middle Name</label><input id="middle_name" name="middle_name" maxlength="100" value="<?= clean(formatPatientName($formPatient['middle_name'])) ?>"></div>
          <div class="fg">
            <label for="date_of_birth_trigger">Date of Birth</label>
            <div class="date-picker" data-date-controls="date_of_birth"></div>
            <input id="date_of_birth" type="hidden" name="date_of_birth" data-date-picker data-min-date="<?= DOB_MIN ?>" data-max-date="<?= DOB_MAX ?>" value="<?= clean($formPatient['date_of_birth']??'') ?>">
          </div>
          <div class="fg"><label for="sex">Sex</label><select id="sex" name="sex"><option value="">Not recorded</option><option value="Male" <?= $formPatient['sex']==='Male'?'selected':'' ?>>Male</option><option value="Female" <?= $formPatient['sex']==='Female'?'selected':'' ?>>Female</option></select></div>
          <div class="fg"><label for="contact_number">Contact Number</label><input id="contact_number" name="contact_number" maxlength="30" value="<?= clean($formPatient['contact_number']) ?>"></div>
          <div class="fg"><label for="occupation">Occupation</label><input id="occupation" name="occupation" maxlength="100" value="<?= clean($formPatient['occupation']??'') ?>"></div>
          <div class="fg"><label for="address">Address</label><input id="address" name="address" value="<?= clean($formPatient['address']) ?>"></div>
          <div class="fg patient-edit-history"><label for="allergies">Allergies</label><textarea id="allergies" name="allergies" rows="2"><?= clean($formPatient['allergies']) ?></textarea></div>
          <div class="fg patient-edit-history"><label for="medical_history">Medical History</label><textarea id="medical_history" name="medical_history" rows="2"><?= clean($formPatient['medical_history']) ?></textarea></div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <button type="submit" class="btn b-blue"><?= (int)$formPatient['id']>0?'Update Patient':'Save Patient' ?></button>
          <a href="patient_registry.php" class="btn b-ghost"><?= $isEditingProfile?'Back to profiles':'Cancel' ?></a>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>
  <?php if(!$showForm): ?>
  <div class="card registry-search-card">
    <div class="cb">
      <form method="GET" class="registry-search-form">
        <label class="registry-search-field">
          <span>Find a patient</span>
          <input type="search" name="q" value="<?= clean($search) ?>" placeholder="Search by name or hospital MRN" aria-label="Search patient name or hospital MRN">
        </label>
        <div class="registry-search-actions">
          <button class="btn b-blue" type="submit">Search profiles</button>
          <?php if($search!==''): ?><a href="patient_registry.php" class="btn b-ghost">Clear search</a><?php endif; ?>
        </div>
      </form>
    </div>
  </div>
  <div class="card registry-table-card">
    <div class="ch registry-table-heading">
      <div>
        <h3>Patient Profiles</h3>
        <p class="registry-table-help"><?= isNurse()?'Select a patient name to view the profile. Use Edit to update it.':'Select a patient name to view the profile and recent triage status.' ?></p>
      </div>
      <?php if(isNurse()): ?><a href="patient_registry.php?add=1#patient-form" class="btn b-green">Add Patient</a><?php endif; ?>
    </div>
    <div class="table-scroll"><table class="tbl">
    <thead><tr><th>Patient</th><th>DOB / Age</th><th>Sex</th><th>Contact</th><th>Hospital MRN</th><th>Visits</th><?php if(isNurse()): ?><th class="patient-registry-action-cell">Action</th><?php endif; ?></tr></thead>
    <tbody>
      <?php if(!$patients): ?><tr><td colspan="<?= isNurse()?7:6 ?>">
        <div class="registry-empty-state">
          <div class="registry-empty-icon" aria-hidden="true">
            <svg viewBox="0 0 48 48" fill="none"><circle cx="24" cy="16" r="7" stroke="currentColor" stroke-width="2.5"/><path d="M10 39c0-7.18 5.82-13 13-13h2c7.18 0 13 5.82 13 13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/><path d="M37 9v10M32 14h10" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg>
          </div>
          <?php if($search!==''): ?>
            <h4>No matching profiles</h4>
            <p>No patient profile matched “<?= clean($search) ?>”. Check the spelling or search using another name or hospital MRN.</p>
            <a href="patient_registry.php" class="btn b-ghost">Clear search</a>
          <?php else: ?>
            <h4>No patient profiles yet</h4>
            <p>Use <strong>Add Patient</strong> above to create a profile for faster identification during future triage.</p>
          <?php endif; ?>
        </div>
      </td></tr>
      <?php else: foreach($patients as $patient):
        $ageValue=calculatePatientAge($patient['date_of_birth']??null);
      ?>
      <tr>
        <td><a class="patient-profile-link" href="patient_registry.php?view=<?= (int)$patient['id'] ?><?= $search!==''?'&amp;q='.urlencode($search):'' ?>"><strong><?= clean(formatPatientName($patient['last_name'].', '.$patient['first_name'].' '.$patient['middle_name'])) ?></strong></a><?php if((int)$patient['same_name_profile_count']>1): ?><small style="display:block;color:var(--orange2);font-size:11px">Possible duplicate name — verify DOB and details</small><?php endif; ?></td>
        <td><?= !empty($patient['date_of_birth'])&&$patient['date_of_birth']!=='0000-00-00'?clean($patient['date_of_birth']).' / '.(int)$ageValue.'y':'—' ?></td>
        <td><?= clean($patient['sex']?:'—') ?></td>
        <td><?= clean($patient['contact_number']?:'—') ?></td>
        <td><?= clean($patient['hospital_mrn']?:'—') ?></td>
        <td><?= (int)$patient['visit_count'] ?></td>
        <?php if(isNurse()): ?><td class="patient-registry-action-cell"><a class="btn b-ghost" href="patient_registry.php?edit=<?= (int)$patient['id'] ?>#patient-form">Edit</a></td><?php endif; ?>
      </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table></div>
  <?php if($registryPages>1): ?><nav class="audit-pagination registry-pagination" aria-label="Patient profile pages">
    <?php if($registryPage>1): ?><a href="patient_registry.php?<?= clean(http_build_query($registryQueryValues+['page'=>$registryPage-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
    <?php $firstRegistryPage=max(1,$registryPage-2);$lastRegistryPage=min($registryPages,$registryPage+2);
    if($firstRegistryPage>1): ?><a href="patient_registry.php?<?= clean(http_build_query($registryQueryValues+['page'=>1])) ?>">1</a><?php if($firstRegistryPage>2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
    <?php for($pageNumber=$firstRegistryPage;$pageNumber<=$lastRegistryPage;$pageNumber++): ?><a href="patient_registry.php?<?= clean(http_build_query($registryQueryValues+['page'=>$pageNumber])) ?>" class="<?= $pageNumber===$registryPage?'current':'' ?>"><?= $pageNumber ?></a><?php endfor; ?>
    <?php if($lastRegistryPage<$registryPages): ?><?php if($lastRegistryPage<$registryPages-1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="patient_registry.php?<?= clean(http_build_query($registryQueryValues+['page'=>$registryPages])) ?>"><?= $registryPages ?></a><?php endif; ?>
    <?php if($registryPage<$registryPages): ?><a href="patient_registry.php?<?= clean(http_build_query($registryQueryValues+['page'=>$registryPage+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
  </nav><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<style>
.patient-edit-status{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px;margin-bottom:18px;padding:12px 14px;border:1px solid var(--border);border-radius:10px;background:var(--bg3)}
.patient-edit-status>div{display:flex;flex-direction:column;gap:3px;min-width:0}
.patient-edit-status span{color:var(--t2);font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
.patient-edit-status strong{color:var(--t1);font-size:14px;overflow-wrap:anywhere}
.registry-page .registry-search-card .cb{padding:18px 20px}
.registry-pagination{margin:0 12px 14px}
.registry-search-form{display:flex;align-items:flex-end;gap:14px}
.registry-search-field{display:flex;flex:1;flex-direction:column;gap:7px;min-width:0;color:var(--t2);font-size:12px;font-weight:700;letter-spacing:.04em}
.registry-search-field input{width:100%}
.registry-search-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
.registry-table-heading{display:flex;align-items:center;justify-content:space-between;gap:14px}
.registry-table-heading>div{min-width:0}
.registry-result-count{display:block;margin-top:3px;color:var(--t2);font-size:12px;font-weight:500;letter-spacing:0;text-transform:none}
.registry-table-help{margin-top:5px;color:var(--t2);font-size:12px;line-height:1.4}
.registry-table-heading>.btn{flex:none}
.registry-empty-state{display:flex;min-height:290px;flex-direction:column;align-items:center;justify-content:center;gap:10px;padding:32px 20px;text-align:center;white-space:normal}
.registry-empty-icon{display:grid;width:58px;height:58px;place-items:center;margin-bottom:4px;border:1px solid var(--border);border-radius:16px;background:var(--bg3);color:var(--blue2)}
.registry-empty-icon svg{width:34px;height:34px}
.registry-empty-state h4{font-size:17px;font-weight:700;color:var(--t1)}
.registry-empty-state p{max-width:440px;margin-bottom:6px;color:var(--t2);font-size:14px;line-height:1.55}
.registry-table-card .table-scroll>.tbl{min-width:760px}
.tbl th.patient-registry-action-cell,.tbl td.patient-registry-action-cell{width:100px;text-align:center;white-space:nowrap}
.patient-registry-action-cell .btn{min-width:72px;justify-content:center;padding:7px 12px}
.patient-registry-edit-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));align-items:start;gap:clamp(10px,1.2vw,16px)}
.patient-registry-edit-grid .fg{grid-column:span 1;min-width:0}
.patient-registry-edit-grid .fg input:not([type="hidden"]),
.patient-registry-edit-grid .fg select,
.patient-registry-edit-grid .fg textarea{height:46px;min-height:46px}
.patient-registry-edit-grid textarea{resize:none}
.patient-profile-link{color:inherit;text-decoration:none}
.patient-profile-link:hover{color:var(--blue2)}
.patient-profile-actions{display:flex;gap:8px;flex-wrap:wrap}
.patient-profile-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.patient-profile-grid>div{min-width:0;padding:12px;border:1px solid var(--border);border-radius:8px;background:var(--bg3)}
.patient-profile-grid span{display:block;color:var(--t2);font-size:12px;font-weight:600}
.patient-profile-grid strong{display:block;margin-top:3px;overflow-wrap:anywhere}
.patient-encounters{margin-top:16px}
@media(max-width:1024px){
  .patient-registry-edit-grid{grid-template-columns:repeat(3,minmax(0,1fr))}
}
@media(max-width:768px){
  .patient-registry-edit-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
  .registry-table-heading{align-items:flex-start}
  .registry-search-form{align-items:stretch;flex-direction:column}
  .registry-search-actions{width:100%}
  .registry-search-actions .btn{flex:1;justify-content:center}
  .registry-empty-state{min-height:250px;padding:26px 16px}
  .patient-profile-grid{grid-template-columns:1fr}
  .patient-profile-view .ch{align-items:flex-start;flex-direction:column;gap:12px}
}
@media(max-width:520px){
  .patient-registry-edit-grid{grid-template-columns:minmax(0,1fr)}
  .patient-registry-edit-grid .fg,.patient-registry-edit-grid .patient-edit-history{grid-column:auto}
}
</style>
<?php require_once 'includes/layout_bot.php'; ?>

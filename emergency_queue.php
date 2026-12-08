<?php
require_once 'includes/config.php';
requireDoctorStationView();
$title='Emergency Queue';
$db=db();
$doctorId=(int)($_SESSION['uid']??0);
if(isDoctor()){
    $departmentStmt=$db->prepare("SELECT department FROM users
        WHERE id=? AND role='doctor' AND is_active=1 AND approval_status='approved' LIMIT 1");
    if(!$departmentStmt)die('Unable to verify Emergency Queue access: '.clean($db->error));
    $departmentStmt->bind_param('i',$doctorId);
    if(!$departmentStmt->execute())die('Unable to verify Emergency Queue access: '.clean($departmentStmt->error));
    $doctorRow=$departmentStmt->get_result()->fetch_assoc();
    $departmentStmt->close();
    if($doctorRow&&isOutpatientDepartment($doctorRow['department']??'')){
        http_response_code(403);
        exit('The Emergency Queue is not available to OPD doctors.');
    }
}
$emergencyDepartmentCondition=doctorTriageScopeSql($doctorId);

$caseResult=$db->query("SELECT eq.emergency_id,eq.triage_id,eq.classified_at,eq.emergency_status,
        eq.destination,tr.primary_complaint,tr.temporary_case_id,tr.is_unidentified,
            tr.triage_nurse_name,tr.triaged_at,triage_nurse.full_name AS nurse_account_name,
        p.last_name,p.first_name,p.middle_name,p.date_of_birth,p.age,p.sex
    FROM emergency_queue eq
    JOIN triage_records tr ON tr.id=eq.triage_id AND tr.patient_id=eq.patient_id
    JOIN patients p ON p.id=eq.patient_id
    LEFT JOIN users triage_nurse ON triage_nurse.id=tr.nurse_id
    WHERE (tr.dss_category BETWEEN 1 AND 2 OR UPPER(tr.ai_class)='EMERGENCY')
        AND eq.emergency_status<>'Completed'
        AND $emergencyDepartmentCondition
    ORDER BY CASE eq.emergency_status
        WHEN 'Pending' THEN 0
        WHEN 'Acknowledged' THEN 1
        WHEN 'In Treatment' THEN 2
        ELSE 3
    END,
    CASE WHEN eq.emergency_status='Completed' THEN 1 ELSE 0 END,
    eq.classified_at DESC,eq.emergency_id DESC");
if(!$caseResult)die('Unable to load Emergency Queue: '.clean($db->error));
$emergencyCases=$caseResult->fetch_all(MYSQLI_ASSOC);

$emergencyLimit=20;
$emergencyRequested=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$emergencyPage=is_int($emergencyRequested)&&$emergencyRequested>0?$emergencyRequested:1;
$emergencyPages=max(1,(int)ceil(count($emergencyCases)/$emergencyLimit));
$emergencyPage=min($emergencyPage,$emergencyPages);
$emergencyOffset=($emergencyPage-1)*$emergencyLimit;
$emergencyCases=array_slice($emergencyCases,$emergencyOffset,$emergencyLimit);

$destinations=['Emergency Treatment Room (ETR)','ER Holding Area','Resuscitation Area'];
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <h2>Emergency Queue</h2>
  </div>
  <div class="tb-r"><button type="button" class="btn b-ghost" onclick="window.location.reload()">Refresh</button></div>
</div>

<div class="body">
  <div class="eq-now-banner" role="alert">
    <div><strong>ER Now Alert</strong><span>These patients require immediate attention.</span></div>
  </div>
  <div id="emergency-queue-message" class="eq-message" role="status" aria-live="polite"></div>
  <div class="card">
    <?php if(!$emergencyCases): ?>
      <div class="cb eq-empty">No active Emergency cases.</div>
    <?php else: ?>
      <div class="table-scroll table-scroll-wide">
        <table class="tbl emergency-queue-table">
          <thead><tr>
            <th>Patient</th><th>Age / Sex</th><th>Chief Complaint</th><th>Endorsed By</th><th>Time Classified</th>
            <th>Status</th><th>Destination</th><?php if(isDoctor()): ?><th>Action</th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php foreach($emergencyCases as $case):
            $emergencyId=(int)$case['emergency_id'];
            $status=(string)$case['emergency_status'];
            $patientName=!empty($case['is_unidentified'])
                ?'Unidentified patient'
                :formatPatientName($case['last_name'].', '.$case['first_name'].' '.($case['middle_name']??''));
            $age=calculatePatientAge($case['date_of_birth']??null);
            if($age===null&&(int)($case['age']??0)>0)$age=(int)$case['age'];
            $sex=trim((string)($case['sex']??''));
          ?>
          <tr class="eq-row" data-emergency-id="<?= $emergencyId ?>">
            <td class="eq-patient-cell">
              <strong><?= clean($patientName) ?></strong>
              <?php if(!empty($case['temporary_case_id'])): ?><div class="eq-case-id"><?= clean($case['temporary_case_id']) ?></div><?php endif; ?>
            </td>
            <td class="eq-demographics"><?= $age===null?'—':clean((string)$age) ?> / <?= $sex!==''?clean($sex):'—' ?></td>
            <td class="eq-complaint"><?= clean(trim((string)$case['primary_complaint'])?:'Not recorded') ?></td>
            <?php $emergencyEndorsedBy=triageNurseDisplayName($case['nurse_account_name']??'',$case['triage_nurse_name']??''); ?>
            <td><?= $emergencyEndorsedBy!==''?clean($emergencyEndorsedBy):'<span style="color:var(--t3)">Not recorded</span>' ?><?php if($emergencyEndorsedBy!==''): ?><div style="font-size:11px;color:var(--t2)"><?= clean(formatTriageRecordDateTime($case['triaged_at']??null)) ?></div><?php endif; ?></td>
            <td class="eq-time"><?= clean(formatTriageRecordDateTime($case['classified_at'])) ?></td>
            <td>
              <?php if(isDoctor()): ?>
              <select id="emergency-status-<?= $emergencyId ?>" class="eq-select eq-status-select" data-action-field="status" data-saved-status="<?= clean($status) ?>" aria-label="Update status">
                <?php foreach(['Pending','Acknowledged','In Treatment','Completed'] as $statusOption): ?>
                  <option value="<?= clean($statusOption) ?>" <?= $status===$statusOption?'selected':'' ?>><?= clean($statusOption) ?></option>
                <?php endforeach; ?>
              </select>
              <?php else: ?>
              <?= clean($status) ?>
              <?php endif; ?>
            </td>
            <td>
              <?php if(isDoctor()): ?>
              <div class="eq-current-destination" hidden><?= $case['destination']!==null?clean($case['destination']):'Not assigned' ?></div>
              <select id="emergency-destination-<?= $emergencyId ?>" class="eq-select eq-destination-select" data-action-field="destination" aria-label="Assign destination">
                <option value="">Select destination</option>
                <?php foreach($destinations as $destination): ?>
                  <option value="<?= clean($destination) ?>" <?= $case['destination']===$destination?'selected':'' ?>><?= clean($destination) ?></option>
                <?php endforeach; ?>
              </select>
              <?php else: ?>
              <?= $case['destination']!==null?clean($case['destination']):'Not assigned' ?>
              <?php endif; ?>
            </td>
            <?php if(isDoctor()): ?>
            <td>
              <div class="eq-action-stack">
                <button type="button" class="btn b-blue eq-update-button" onclick="updateEmergencyRecord(<?= $emergencyId ?>,'update')"><?= empty($case['destination'])?'Assign':'Update' ?></button>
              </div>
            </td>
            <?php endif; ?>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
  <?php if($emergencyPages>1): ?>
  <nav class="audit-pagination" aria-label="Emergency Queue pages">
    <?php if($emergencyPage>1): ?><a href="emergency_queue.php?page=<?= $emergencyPage-1 ?>" aria-label="Previous page">Previous</a><?php endif; ?>
    <?php $firstEmergencyPage=max(1,$emergencyPage-2);$lastEmergencyPage=min($emergencyPages,$emergencyPage+2); ?>
    <?php for($pageNumber=$firstEmergencyPage;$pageNumber<=$lastEmergencyPage;$pageNumber++): ?>
      <a href="emergency_queue.php?page=<?= $pageNumber ?>" class="<?= $pageNumber==$emergencyPage?'current':'' ?>"><?= $pageNumber ?></a>
    <?php endfor; ?>
    <?php if($emergencyPage<$emergencyPages): ?><a href="emergency_queue.php?page=<?= $emergencyPage+1 ?>" aria-label="Next page">Next</a><?php endif; ?>
  </nav>
  <?php endif; ?>
</div>

<?php if(isDoctor()): ?>
<script>
const emergencyCsrfToken = <?= json_encode(generateCSRFToken(),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
let emergencyFormDirty = false;

function showEmergencyQueueMessage(message,isError){
  const element=document.getElementById('emergency-queue-message');
  element.textContent=message;
  element.classList.toggle('error',Boolean(isError));
  element.classList.toggle('success',!isError);
}

function refreshEmergencyUpdateButton(row){
  const statusField=row.querySelector('[data-action-field="status"]');
  const destination=row.querySelector('.eq-current-destination').textContent.trim();
  const hasStatusChange=statusField.value!==statusField.dataset.savedStatus;
  row.querySelector('.eq-update-button').textContent=destination!=='Not assigned'||hasStatusChange?'Update':'Assign';
}

async function updateEmergencyRecord(emergencyId,action){
  const row=document.querySelector('[data-emergency-id="'+emergencyId+'"]');
  const statusField=row.querySelector('[data-action-field="status"]');
  const destinationField=row.querySelector('[data-action-field="destination"]');
  const buttons=row.querySelectorAll('button');
  const payload=action==='update'
    ?{emergency_id:emergencyId,action:action,status:statusField.value,destination:destinationField.value}
    :{emergency_id:emergencyId,action:action,value:statusField.value};
  buttons.forEach(function(item){item.disabled=true;});
  try{
    const response=await fetch('api/emergency_action.php',{
      method:'POST',
      credentials:'same-origin',
      headers:{'Content-Type':'application/json','X-CSRF-Token':emergencyCsrfToken},
      body:JSON.stringify(payload)
    });
    const result=await response.json();
    if(!response.ok||!result.success)throw new Error(result.error||'Unable to update the Emergency Queue.');
    if(action==='status'||action==='update'){
      statusField.dataset.savedStatus=statusField.value;
    }
    if(action==='destination'||action==='update'){
      row.querySelector('.eq-current-destination').textContent=destinationField.value||'Not assigned';
    }
    refreshEmergencyUpdateButton(row);
    const savedDestination=row.querySelector('.eq-current-destination').textContent.trim();
    const selectedDestination=destinationField.value||'Not assigned';
    emergencyFormDirty=statusField.value!==statusField.dataset.savedStatus||selectedDestination!==savedDestination;
    showEmergencyQueueMessage(result.message||'Emergency Queue updated.',false);
    if(result.changed&&!emergencyFormDirty){
      window.setTimeout(function(){window.location.reload();},150);
    }else{
      buttons.forEach(function(item){item.disabled=false;});
    }
  }catch(error){
    showEmergencyQueueMessage(error.message||'Unable to update the Emergency Queue.',true);
    buttons.forEach(function(item){item.disabled=false;});
  }
}

document.querySelectorAll('.eq-select').forEach(function(select){
  select.addEventListener('change',function(){
    emergencyFormDirty=true;
    const row=select.closest('.eq-row');
    refreshEmergencyUpdateButton(row);
  });
});
window.setInterval(function(){
  if(!document.hidden&&!emergencyFormDirty)window.location.reload();
},15000);
</script>
<?php endif; ?>
<?php require_once 'includes/layout_bot.php'; ?>

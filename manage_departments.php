<?php
require_once 'includes/config.php';
requireSuperAdmin();
$title='Manage Departments';
$db=db();
$msg='';
$mtype='info';
function departmentNameAvailable($connection,$departmentName,$excludeId,&$error) {
    $stmt=$connection->prepare("SELECT id FROM custom_departments
        WHERE id<>? AND (
            LOWER(department_name)=LOWER(?)
            OR (is_builtin=1 AND LOWER(COALESCE(display_name,''))=LOWER(?))
        )
        LIMIT 1");
    if(!$stmt){$error='Unable to check department name: '.$connection->error;return false;}
    $stmt->bind_param('iss',$excludeId,$departmentName,$departmentName);
    if(!$stmt->execute()){$error='Unable to check department name: '.$stmt->error;$stmt->close();return false;}
    $exists=(bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return !$exists;
}
if(is_array($_SESSION['manage_departments_notice']??null)){
    $notice=$_SESSION['manage_departments_notice'];
    $msg=is_string($notice['message']??null)?$notice['message']:'';
    $mtype=in_array($notice['type']??'',['success','danger','warning','info'],true)?$notice['type']:'info';
    unset($_SESSION['manage_departments_notice']);
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    $csrfToken=$_POST['csrf_token']??'';
    if(!is_string($csrfToken)||!validateCSRFToken($csrfToken)){
        http_response_code(400);
        $msg='Your security token has expired. Reload the page and try again.';
        $mtype='danger';
    }else{
        $actionValue=$_POST['action']??'';
        $action=is_string($actionValue)?$actionValue:'';
        if(!in_array($action,['department_add','department_edit','department_status'],true)){
            http_response_code(400);
            $msg='Invalid department action.';
            $mtype='danger';
        }else{
            $passwordCheck=verifyCurrentAdminPassword($db,$_POST['admin_password']??'');
            if(!$passwordCheck['ok']){
                $msg=$passwordCheck['error'];
                $mtype='danger';
            }elseif($action==='department_add'){
                $departmentNameValue=$_POST['department_name']??'';
                $departmentName=is_string($departmentNameValue)?preg_replace('/\s+/u',' ',trim($departmentNameValue)):'';
                if(!is_string($departmentName)||$departmentName===''||mb_strlen($departmentName,'UTF-8')>80){
                    $msg='Enter a department name of 1 to 80 characters.';
                    $mtype='danger';
                }else{
                    $nameCheckError='';
                    if(!departmentNameAvailable($db,$departmentName,0,$nameCheckError)){
                        $msg=$nameCheckError!==''?$nameCheckError:'That department already exists.';
                        $mtype='danger';
                    }else{
                        $createdBy=(int)($_SESSION['uid']??0);
                        $departmentStmt=$db->prepare('INSERT INTO custom_departments (department_name,created_by) VALUES (?,?)');
                        if(!$departmentStmt){
                            $msg='Unable to prepare department creation: '.$db->error;
                            $mtype='danger';
                        }else{
                            $departmentStmt->bind_param('si',$departmentName,$createdBy);
                            if($departmentStmt->execute()){
                                $departmentId=(int)$db->insert_id;
                                $departmentStmt->close();
                                writeAuditLog($db,'department_created','custom_departments',$departmentId,'Added department '.$departmentName);
                                $_SESSION['manage_departments_notice']=[
                                    'message'=>'Department added. It is now available for doctor accounts and referrals.',
                                    'type'=>'success'
                                ];
                                header('Location: manage_departments.php',true,303);
                                exit;
                            }
                            $departmentError=$departmentStmt->error;
                            $duplicateError=$departmentStmt->errno===1062;
                            $departmentStmt->close();
                            $msg=$duplicateError?'That department already exists.':'Unable to add department: '.$departmentError;
                            $mtype='danger';
                        }
                    }
                }
            }elseif($action==='department_edit'){
                $departmentId=(int)($_POST['department_id']??0);
                $departmentNameValue=$_POST['department_name']??'';
                $departmentName=is_string($departmentNameValue)?preg_replace('/\s+/u',' ',trim($departmentNameValue)):'';
                if($departmentId<1||!is_string($departmentName)||$departmentName===''||mb_strlen($departmentName,'UTF-8')>80){
                    $msg='Enter a department name of 1 to 80 characters.';
                    $mtype='danger';
                }else{
                    $currentDepartmentStmt=$db->prepare('SELECT department_name,department_code,display_name,is_builtin FROM custom_departments WHERE id=? LIMIT 1');
                    if(!$currentDepartmentStmt){
                        $msg='Unable to prepare department lookup: '.$db->error;
                        $mtype='danger';
                    }else{
                        $currentDepartmentStmt->bind_param('i',$departmentId);
                        if(!$currentDepartmentStmt->execute()){
                            $msg='Unable to load department: '.$currentDepartmentStmt->error;
                            $mtype='danger';
                        }else{
                            $currentDepartment=$currentDepartmentStmt->get_result()->fetch_assoc();
                            if(!$currentDepartment){
                                $msg='Department not found.';
                                $mtype='danger';
                            }else{
                                $isBuiltin=(int)$currentDepartment['is_builtin']===1;
                                $oldDepartmentName=$isBuiltin
                                    ?trim((string)$currentDepartment['display_name'])
                                    :(string)$currentDepartment['department_name'];
                                $nameCheckError='';
                                if(!departmentNameAvailable($db,$departmentName,$departmentId,$nameCheckError)){
                                    $msg=$nameCheckError!==''?$nameCheckError:'That department name is already in use.';
                                    $mtype='danger';
                                }elseif($oldDepartmentName===$departmentName){
                                    $msg='No department name change was needed.';
                                }elseif($isBuiltin){
                                    $rename=$db->prepare('UPDATE custom_departments SET display_name=? WHERE id=? AND is_builtin=1');
                                    if(!$rename){
                                        $msg='Unable to prepare department update: '.$db->error;
                                        $mtype='danger';
                                    }else{
                                        $rename->bind_param('si',$departmentName,$departmentId);
                                        if($rename->execute()&&$rename->affected_rows===1){
                                            $rename->close();
                                            writeAuditLog($db,'department_updated','custom_departments',$departmentId,'Renamed built-in department '.$oldDepartmentName.' to '.$departmentName);
                                            $_SESSION['manage_departments_notice']=[
                                                'message'=>'Department updated. Existing staff assignments and records were preserved.',
                                                'type'=>'success'
                                            ];
                                            header('Location: manage_departments.php',true,303);
                                            exit;
                                        }
                                        $msg='Unable to update department: '.$rename->error;
                                        $mtype='danger';
                                        $rename->close();
                                    }
                                }else{
                                    ensureTriageReferralSchema($db);
                                    if(!$db->begin_transaction()){
                                        $msg='Unable to begin department update: '.$db->error;
                                        $mtype='danger';
                                    }else{
                                        $rename=$db->prepare('UPDATE custom_departments SET department_name=? WHERE id=?');
                                        if(!$rename){
                                            $db->rollback();
                                            $msg='Unable to prepare department update: '.$db->error;
                                            $mtype='danger';
                                        }else{
                                            $rename->bind_param('si',$departmentName,$departmentId);
                                            $renamed=$rename->execute();
                                            $renameError=$rename->error;
                                            $rename->close();
                                            if(!$renamed){
                                                $db->rollback();
                                                $msg='Unable to update department: '.$renameError;
                                                $mtype='danger';
                                            }else{
                                                $referenceUpdates=[
                                                    ['UPDATE users SET department=? WHERE department=?','ss'],
                                                    ['UPDATE triage_records SET department=? WHERE department=?','ss'],
                                                    ['UPDATE triage_referrals SET from_department=? WHERE from_department=?','ss'],
                                                    ['UPDATE triage_referrals SET to_department=? WHERE to_department=?','ss']
                                                ];
                                                $referenceError='';
                                                foreach($referenceUpdates as [$sql,$types]){
                                                    $referenceStmt=$db->prepare($sql);
                                                    if(!$referenceStmt){$referenceError=$db->error;break;}
                                                    $referenceStmt->bind_param($types,$departmentName,$oldDepartmentName);
                                                    if(!$referenceStmt->execute())$referenceError=$referenceStmt->error;
                                                    $referenceStmt->close();
                                                    if($referenceError!=='')break;
                                                }
                                                if($referenceError!==''){
                                                    $db->rollback();
                                                    $msg='Unable to update department assignments: '.$referenceError;
                                                    $mtype='danger';
                                                }elseif(!$db->commit()){
                                                    $db->rollback();
                                                    $msg='Unable to commit department update: '.$db->error;
                                                    $mtype='danger';
                                                }else{
                                                    writeAuditLog($db,'department_updated','custom_departments',$departmentId,'Renamed department '.$oldDepartmentName.' to '.$departmentName);
                                                    $_SESSION['manage_departments_notice']=[
                                                        'message'=>'Department updated. Staff assignments and referral history were preserved.',
                                                        'type'=>'success'
                                                    ];
                                                    header('Location: manage_departments.php',true,303);
                                                    exit;
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        $currentDepartmentStmt->close();
                    }
                }
            }else{
                $departmentId=(int)($_POST['department_id']??0);
                $newActiveValue=filter_var($_POST['is_active']??null,FILTER_VALIDATE_INT);
                if($departmentId<1||!in_array($newActiveValue,[0,1],true)){
                    $msg='Choose a valid department status.';
                    $mtype='danger';
                }else{
                    $existingDepartmentStmt=$db->prepare('SELECT department_name,is_active FROM custom_departments WHERE id=? LIMIT 1');
                    if(!$existingDepartmentStmt){
                        $msg='Unable to prepare department lookup: '.$db->error;
                        $mtype='danger';
                    }else{
                        $existingDepartmentStmt->bind_param('i',$departmentId);
                        if(!$existingDepartmentStmt->execute()){
                            $msg='Unable to load department: '.$existingDepartmentStmt->error;
                            $mtype='danger';
                        }else{
                            $existingDepartment=$existingDepartmentStmt->get_result()->fetch_assoc();
                            if(!$existingDepartment){
                                $msg='Department not found.';
                                $mtype='danger';
                            }elseif((int)$existingDepartment['is_active']===$newActiveValue){
                                $msg=$newActiveValue===1?'Department is already active.':'Department is already inactive.';
                            }else{
                                $departmentStmt=$db->prepare('UPDATE custom_departments SET is_active=? WHERE id=?');
                                if(!$departmentStmt){
                                    $msg='Unable to prepare department status update: '.$db->error;
                                    $mtype='danger';
                                }else{
                                    $departmentStmt->bind_param('ii',$newActiveValue,$departmentId);
                                    if($departmentStmt->execute()&&$departmentStmt->affected_rows===1){
                                        $departmentStmt->close();
                                        writeAuditLog($db,'department_status_updated','custom_departments',$departmentId,
                                            $newActiveValue===1?'Reactivated department.':'Deactivated department; existing staff and records were preserved.');
                                        $_SESSION['manage_departments_notice']=[
                                            'message'=>$newActiveValue===1?'Department reactivated.':'Department deactivated. Existing staff assignments and records were preserved.',
                                            'type'=>'success'
                                        ];
                                        header('Location: manage_departments.php',true,303);
                                        exit;
                                    }
                                    $msg='Unable to update department status: '.$departmentStmt->error;
                                    $mtype='danger';
                                    $departmentStmt->close();
                                }
                            }
                        }
                        $existingDepartmentStmt->close();
                    }
                }
            }
        }
    }
}

$departments=hospitalDepartments($db,true);
$departmentResult=$db->query('SELECT id,department_name,department_code,display_name,is_builtin,is_active,created_at FROM custom_departments ORDER BY department_name');
if(!$departmentResult)die('Unable to load departments: '.clean($db->error));
$departmentRecords=$departmentResult->fetch_all(MYSQLI_ASSOC);
$departmentRecordByName=[];
foreach($departmentRecords as $departmentRecord){
    $departmentRecordName=(int)$departmentRecord['is_builtin']===1
        ?(string)$departmentRecord['department_code']
        :(string)$departmentRecord['department_name'];
    $departmentRecordByName[mb_strtolower(trim($departmentRecordName),'UTF-8')]=$departmentRecord;
}
$doctorStmt=$db->query("SELECT full_name,department,is_active,approval_status
    FROM users
    WHERE role='doctor' AND department IS NOT NULL AND TRIM(department)<>''
    ORDER BY department,full_name");
if(!$doctorStmt)die('Unable to load department doctors: '.clean($db->error));
$doctorsByDepartment=[];
while($doctor=$doctorStmt->fetch_assoc()){
    $departmentKey=mb_strtolower(trim((string)$doctor['department']),'UTF-8');
    $doctorsByDepartment[$departmentKey][]=$doctor;
}
$doctorStmt->free();

require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l"><h2>Manage Departments</h2></div>
  <div class="tb-r"><button type="button" class="btn b-blue" onclick="openDepartmentAddDialog()">Add Department</button></div>
</div>
<div class="body department-page">
  <?php if($msg): ?><div class="alert <?= clean($mtype) ?>" data-snackbar="<?= clean($mtype) ?>"><?= clean($msg) ?></div><?php endif; ?>
  <div class="card">
    <div class="ch department-list-heading">
      <div><h3>Department List</h3><span>View and manage existing departments.</span></div>
      <div class="department-list-tools">
        <label><input id="departmentSearch" type="search" aria-label="Search departments" placeholder="Search department..."></label>
        <label><select id="departmentStatusFilter" aria-label="Filter departments by status"><option value="all">All Status</option><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
      </div>
    </div>
    <div class="table-scroll"><table class="tbl" id="department-table">
      <thead><tr><th>#</th><th>Department</th><th>Status</th><th>Staffs</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach($departments as $departmentIndex=>$departmentOption):
          $departmentKey=mb_strtolower(trim((string)$departmentOption),'UTF-8');
          $departmentRecord=$departmentRecordByName[$departmentKey]??null;
          $departmentIsActive=$departmentRecord===null||(int)$departmentRecord['is_active']===1;
          $departmentDoctors=$doctorsByDepartment[$departmentKey]??[];
          $departmentLabel=hospitalDepartmentName($departmentOption);
          $editableDepartmentName=$departmentRecord&&((int)$departmentRecord['is_builtin']===1)
              ?(string)$departmentRecord['display_name']
              :(string)($departmentRecord['department_name']??$departmentOption);
        ?>
        <tr data-department-row data-department="<?= clean(mb_strtolower($departmentOption.' '.$departmentLabel,'UTF-8')) ?>" data-status="<?= $departmentIsActive?'active':'inactive' ?>">
          <td class="department-row-number"><?= $departmentIndex+1 ?></td>
          <td><strong><?= clean($departmentLabel) ?></strong></td>
          <td><span class="pill <?= $departmentIsActive?'pn':'pdraft' ?>"><?= $departmentIsActive?'Active':'Inactive' ?></span></td>
          <td>
            <details class="department-doctor-details">
              <summary><?= count($departmentDoctors) ?></summary>
              <?php if(!$departmentDoctors): ?><p>No doctors assigned.</p>
              <?php else: ?><ul>
                <?php foreach($departmentDoctors as $departmentDoctor): ?>
                <li>
                  <?= clean($departmentDoctor['full_name']) ?>
                  <?php if((int)$departmentDoctor['is_active']!==1): ?><small>Inactive account</small>
                  <?php elseif(($departmentDoctor['approval_status']??'approved')!=='approved'): ?><small>Pending approval</small><?php endif; ?>
                </li>
                <?php endforeach; ?>
              </ul><?php endif; ?>
            </details>
          </td>
          <td class="department-actions-cell">
            <?php if($departmentRecord): ?>
            <button type="button" class="btn b-blue department-action-button" data-department-id="<?= (int)$departmentRecord['id'] ?>" data-department-name="<?= clean($editableDepartmentName) ?>" data-status-department-name="<?= clean($departmentLabel) ?>" data-is-active="<?= $departmentIsActive?1:0 ?>" onclick="openDepartmentEdit(this)">Edit</button>
            <?php else: ?><span>—</span><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="department-list-bottom">
      <div class="department-list-footer" id="departmentListSummary" aria-live="polite"></div>
      <nav class="department-pagination" id="departmentPagination" aria-label="Department pages" hidden>
        <button type="button" id="departmentPreviousPage" aria-label="Previous page">Previous</button>
        <span id="departmentPageStatus" aria-live="polite"></span>
        <button type="button" id="departmentNextPage" aria-label="Next page">Next</button>
      </nav>
    </div>
  </div>
</div>
<dialog id="departmentAddDialog" class="department-dialog" aria-labelledby="departmentAddTitle">
  <form method="POST" class="department-dialog-form">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="department_add">
    <h3 id="departmentAddTitle">Add Department</h3>
    <label class="fg">Department name
      <input type="text" name="department_name" required maxlength="80" value="<?= clean(is_string($_POST['department_name']??null)?$_POST['department_name']:'') ?>" placeholder="e.g. Cardiology">
    </label>
    <label class="fg">Confirm Super Admin password
      <input type="password" name="admin_password" required autocomplete="current-password">
    </label>
    <div class="department-dialog-actions">
      <button type="button" class="btn b-ghost" onclick="closeDepartmentDialog('departmentAddDialog')">Cancel</button>
      <button type="submit" class="btn b-blue">Add Department</button>
    </div>
  </form>
</dialog>
<dialog id="departmentEditDialog" class="department-dialog" aria-labelledby="departmentEditTitle">
  <form method="POST" class="department-dialog-form">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="department_edit">
    <input type="hidden" name="department_id">
    <h3 id="departmentEditTitle">Edit Department</h3>
    <label class="fg">Department name
      <input type="text" name="department_name" required maxlength="80">
    </label>
    <div class="department-edit-status">
      <span><strong>Status</strong><small id="departmentEditStatusLabel"></small></span>
      <button type="button" class="btn b-red" id="departmentEditStatusButton" onclick="openDepartmentStatusFromEdit(this)">Deactivate</button>
    </div>
    <label class="fg">Confirm Super Admin password
      <input type="password" name="admin_password" required autocomplete="current-password">
    </label>
    <div class="department-dialog-actions">
      <button type="button" class="btn b-ghost" onclick="closeDepartmentDialog('departmentEditDialog')">Cancel</button>
      <button type="submit" class="btn b-blue">Save name</button>
    </div>
  </form>
</dialog>
<dialog id="departmentStatusDialog" class="department-dialog" aria-labelledby="departmentStatusTitle">
  <form method="POST" class="department-dialog-form">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="department_status">
    <input type="hidden" name="department_id">
    <input type="hidden" name="is_active">
    <h3 id="departmentStatusTitle">Update Department Status</h3>
    <p id="departmentStatusMessage"></p>
    <label class="fg">Confirm Super Admin password
      <input type="password" name="admin_password" required autocomplete="current-password">
    </label>
    <div class="department-dialog-actions">
      <button type="button" class="btn b-ghost" onclick="closeDepartmentDialog('departmentStatusDialog')">Cancel</button>
      <button type="submit" class="btn b-red" id="departmentStatusSubmit">Deactivate</button>
    </div>
  </form>
</dialog>
<style>
.department-page,.department-page button,.department-page input,.department-page select,.department-dialog,.department-dialog *{font-family:Inter,"Segoe UI",Roboto,Arial,sans-serif}
.department-page .card{margin-bottom:12px;border-radius:10px}
.department-page .card>.ch{min-height:44px;padding:10px 16px}
.department-page .card>.cb{padding:16px}
.department-page .tbl{font-size:13px}
.department-page .tbl th{padding:7px 10px;font-size:10px}
.department-page .tbl td{padding:7px 10px}
.department-list-heading{gap:16px}
.department-list-heading>div:first-child span{display:block;color:var(--t2);font-size:12px;font-weight:400;text-transform:none;letter-spacing:0}
.department-list-tools{display:flex;gap:8px;align-items:center}
.department-list-tools input,.department-list-tools select{height:34px;padding:6px 10px;background:var(--bg3);border:1px solid var(--border);border-radius:7px;color:var(--t1);font:inherit;font-size:12px}
.department-list-tools input{width:220px}
.department-list-tools select{min-width:130px}
.department-row-number{color:var(--t2)}
.department-doctor-details summary{cursor:pointer;color:var(--blue2);font-weight:700;text-align:center;min-width:32px;white-space:nowrap}
.department-doctor-details ul{margin:9px 0 0;padding-left:19px}
.department-doctor-details li{margin:4px 0}
.department-doctor-details small{display:block;color:var(--t2);font-size:11px}
.department-doctor-details p{margin:8px 0 0;color:var(--t2)}
.department-actions-cell{white-space:nowrap}
.department-page .department-action-button{min-height:32px;padding:5px 9px;font-size:11px;line-height:1.2;border-radius:6px}
.department-list-bottom{position:relative;display:flex;align-items:center;justify-content:space-between;gap:16px;padding:6px 14px;border-top:1px solid var(--muted-border)}
.department-list-footer{padding:5px 0;color:var(--t2);font-size:12px}
.department-pagination{position:absolute;left:50%;transform:translateX(-50%);display:flex;justify-content:center;align-items:center;gap:8px;padding:2px 0}
.department-pagination[hidden]{display:none}
.department-pagination button{padding:5px 10px;border:1px solid var(--border);border-radius:6px;background:var(--bg3);color:var(--t1);font:inherit;font-size:12px;cursor:pointer}
.department-pagination button:disabled{opacity:.5;cursor:not-allowed}
.department-pagination span{color:var(--t2);font-size:13px}
.department-dialog{width:min(94vw,460px);max-width:460px;margin:auto;padding:0;border:1px solid var(--border);border-radius:14px;background:var(--bg2);color:var(--t1);box-shadow:0 20px 60px rgba(0,0,0,.4)}
.department-dialog::backdrop{background:rgba(2,6,23,.68)}
.department-dialog-form{display:grid;gap:12px;padding:18px}
.department-dialog-form h3{font-size:16px}
.department-dialog-form .fg{margin:0}
.department-dialog-form .fg input{font-size:15px}
.department-dialog-form>p{color:var(--t2)}
.department-edit-status{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--bg3)}
.department-edit-status small{display:block;margin-top:2px;color:var(--t2);font-size:12px}
.department-edit-status .btn{min-height:32px;padding:5px 10px;font-size:12px}
.department-dialog-actions{display:flex;justify-content:flex-end;gap:8px}
.department-dialog-actions .btn{padding:9px 14px;font-size:13px}
@media(max-width:720px){
  .department-page .card>.cb{padding:12px}
  .department-list-heading{align-items:flex-start;flex-direction:column}
  .department-list-tools{width:100%}
  .department-list-tools label:first-child{flex:1}
  .department-list-tools input{width:100%}
  .department-list-bottom{align-items:flex-start;flex-direction:column;gap:4px}
  .department-pagination{position:static;align-self:center;transform:none}
}
</style>
<script>
const departmentSearch=document.getElementById('departmentSearch');
const departmentStatusFilter=document.getElementById('departmentStatusFilter');
const departmentRows=[...document.querySelectorAll('#department-table tbody tr[data-department-row]')];
const departmentListSummary=document.getElementById('departmentListSummary');
const departmentPagination=document.getElementById('departmentPagination');
const departmentPreviousPage=document.getElementById('departmentPreviousPage');
const departmentNextPage=document.getElementById('departmentNextPage');
const departmentPageStatus=document.getElementById('departmentPageStatus');
const departmentPageSize=10;
let currentDepartmentPage=1;
function renderDepartmentPage(){
  const query=departmentSearch.value.trim().toLocaleLowerCase();
  const status=departmentStatusFilter.value;
  const filteredRows=departmentRows.filter((row)=>
    row.dataset.department.includes(query)&&(status==='all'||row.dataset.status===status)
  );
  const totalPages=Math.max(1,Math.ceil(filteredRows.length/departmentPageSize));
  currentDepartmentPage=Math.min(currentDepartmentPage,totalPages);
  const firstRow=(currentDepartmentPage-1)*departmentPageSize;
  const visibleRows=filteredRows.slice(firstRow,firstRow+departmentPageSize);
  departmentRows.forEach((row)=>{row.hidden=!visibleRows.includes(row);});
  departmentListSummary.textContent=filteredRows.length
    ?'Showing '+(firstRow+1)+'–'+(firstRow+visibleRows.length)+' of '+filteredRows.length+' departments'
    :'No departments match your filters';
  departmentPagination.hidden=totalPages<=1;
  departmentPageStatus.textContent='Page '+currentDepartmentPage+' of '+totalPages;
  departmentPreviousPage.disabled=currentDepartmentPage===1;
  departmentNextPage.disabled=currentDepartmentPage===totalPages;
}
function resetDepartmentPage(){
  currentDepartmentPage=1;
  renderDepartmentPage();
}
departmentSearch.addEventListener('input',resetDepartmentPage);
departmentStatusFilter.addEventListener('change',resetDepartmentPage);
departmentPreviousPage.addEventListener('click',()=>{
  if(currentDepartmentPage>1){currentDepartmentPage--;renderDepartmentPage();}
});
departmentNextPage.addEventListener('click',()=>{
  currentDepartmentPage++;
  renderDepartmentPage();
});
renderDepartmentPage();
function openDepartmentAddDialog(){
  const form=document.querySelector('#departmentAddDialog form');
  form.elements.department_name.value='';
  form.elements.admin_password.value='';
  document.getElementById('departmentAddDialog').showModal();
}
function openDepartmentEdit(button){
  const form=document.querySelector('#departmentEditDialog form');
  const isActive=button.dataset.isActive==='1';
  form.elements.department_id.value=button.dataset.departmentId;
  form.elements.department_name.value=button.dataset.departmentName;
  form.elements.admin_password.value='';
  const statusButton=document.getElementById('departmentEditStatusButton');
  statusButton.dataset.departmentId=button.dataset.departmentId;
  statusButton.dataset.departmentName=button.dataset.statusDepartmentName;
  statusButton.dataset.isActive=button.dataset.isActive;
  statusButton.textContent=isActive?'Deactivate':'Reactivate';
  statusButton.className='btn '+(isActive?'b-red':'b-blue');
  document.getElementById('departmentEditStatusLabel').textContent=isActive?'Active':'Inactive';
  document.getElementById('departmentEditDialog').showModal();
}
function openDepartmentStatusFromEdit(button){
  closeDepartmentDialog('departmentEditDialog');
  openDepartmentStatus(button);
}
function openDepartmentStatus(button){
  const form=document.querySelector('#departmentStatusDialog form');
  const isActive=button.dataset.isActive==='1';
  form.elements.department_id.value=button.dataset.departmentId;
  form.elements.is_active.value=isActive?'0':'1';
  form.elements.admin_password.value='';
  document.getElementById('departmentStatusMessage').textContent=
    (isActive?'Deactivate ':'Reactivate ')+button.dataset.departmentName+'?';
  const submit=document.getElementById('departmentStatusSubmit');
  submit.textContent=isActive?'Deactivate':'Reactivate';
  submit.className='btn '+(isActive?'b-red':'b-blue');
  document.getElementById('departmentStatusDialog').showModal();
}
function closeDepartmentDialog(dialogId){
  const dialog=document.getElementById(dialogId);
  dialog.close();
  const passwordInput=dialog.querySelector('input[name="admin_password"]');
  if(passwordInput)passwordInput.value='';
}
<?php if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='department_add'&&$mtype!=='success'): ?>document.getElementById('departmentAddDialog').showModal();<?php endif; ?>
</script>
<?php require_once 'includes/layout_bot.php'; ?>

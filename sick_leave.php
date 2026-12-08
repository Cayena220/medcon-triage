<?php
require_once 'includes/config.php';
requireAdmin();
$canManageSickLeave=isSuperAdmin();
if(!$canManageSickLeave&&($_SERVER['REQUEST_METHOD']==='POST'||isset($_GET['edit']))){
    http_response_code(403);
    exit('Only the Super Admin can create or change sick-leave records.');
}
$title='Sick Leave';
$db=db();
$sickLeaveDateMax=date('Y').'-12-31';
$error='';
$notice=(($_GET['saved']??'')==='1')?'Sick-leave record saved.':'';

function verifySickLeaveAdminPassword($db,$password) {
    if(!is_string($password)||$password==='')return ['ok'=>false,'error'=>'Enter your current administrator password to confirm this action.'];
    $stmt=$db->prepare("SELECT password FROM users WHERE id=? AND is_active=1 LIMIT 1");
    if(!$stmt)return ['ok'=>false,'error'=>'Unable to verify administrator password: '.$db->error];
    $uid=(int)($_SESSION['uid']??0);
    $stmt->bind_param('i',$uid);
    if(!$stmt->execute()){$error=$stmt->error;$stmt->close();return ['ok'=>false,'error'=>'Unable to verify administrator password: '.$error];}
    $row=$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$row||!password_verify($password,$row['password'])){
        return ['ok'=>false,'error'=>'Administrator password is incorrect.'];
    }
    return ['ok'=>true,'error'=>''];
}
$formData=[
    'id'=>0,
    'staff_user_id'=>'',
    'start_date'=>'',
    'end_date'=>'',
    'status'=>'pending'
];

$validDate=static function($value) use ($sickLeaveDateMax){
    if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value))return false;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    $dateErrors=DateTimeImmutable::getLastErrors();
    return $date!==false
        &&($dateErrors===false||($dateErrors['warning_count']===0&&$dateErrors['error_count']===0))
        &&$date->format('Y-m-d')===$value
        &&$value>=DOB_MIN
        &&$value<=$sickLeaveDateMax;
};

if($_SERVER['REQUEST_METHOD']==='POST'){
    $csrfToken=$_POST['csrf_token']??'';
    $postedId=$_POST['id']??'0';
    $parsedId=is_string($postedId)?filter_var($postedId,FILTER_VALIDATE_INT):false;
    $formData=[
        'id'=>$parsedId===false?-1:(int)$parsedId,
        'staff_user_id'=>is_string($_POST['staff_user_id']??null)?trim($_POST['staff_user_id']):'',
        'start_date'=>is_string($_POST['start_date']??null)?trim($_POST['start_date']):'',
        'end_date'=>is_string($_POST['end_date']??null)?trim($_POST['end_date']):'',
        'status'=>is_string($_POST['status']??null)?trim($_POST['status']):''
    ];
    if(!is_string($csrfToken)||!validateCSRFToken($csrfToken)){
        http_response_code(400);
        $error='Your security token has expired. Reload the page and try again.';
    }elseif((int)$formData['id']<0
        ||!ctype_digit((string)$formData['staff_user_id'])
        ||(int)$formData['staff_user_id']<1
        ||!$validDate($formData['start_date'])
        ||!$validDate($formData['end_date'])
        ||$formData['start_date']>$formData['end_date']
        ||!in_array($formData['status'],['pending','approved','cancelled'],true)){
        $error='Choose a staff member, valid dates in order, and a valid approval status.';
    }else{
        $staffId=(int)$formData['staff_user_id'];
        $recordId=(int)$formData['id'];
        $passwordCheck=verifySickLeaveAdminPassword($db,is_string($_POST['admin_password']??null)?$_POST['admin_password']:'');
        if(!$passwordCheck['ok'])$error=$passwordCheck['error'];
        if($recordId>0){
            $recordCheck=$db->prepare("SELECT id FROM staff_sick_leave WHERE id=? LIMIT 1");
            if(!$recordCheck){
                $error='Unable to prepare sick-leave record validation: '.clean($db->error);
            }else{
                $recordCheck->bind_param('i',$recordId);
                if(!$recordCheck->execute()){
                    $error='Unable to validate sick-leave record: '.clean($recordCheck->error);
                }elseif(!$recordCheck->get_result()->fetch_assoc()){
                    $error='Sick-leave record not found.';
                }
                $recordCheck->close();
            }
        }
        $staffCheck=$error===''?$db->prepare("SELECT u.id FROM users u
            WHERE u.id=? AND u.role IN ('nurse','doctor','admin','superadmin')
              AND ((u.is_active=1 AND u.approval_status='approved')
                OR EXISTS (SELECT 1 FROM staff_sick_leave sl WHERE sl.id=? AND sl.staff_user_id=u.id))
            LIMIT 1"):false;
        if(!$staffCheck){
            if($error==='')$error='Unable to prepare staff validation: '.clean($db->error);
        }else{
            $staffCheck->bind_param('ii',$staffId,$recordId);
            if(!$staffCheck->execute()){
                $error='Unable to validate staff member: '.clean($staffCheck->error);
            }elseif(!$staffCheck->get_result()->fetch_assoc()){
                $error='Select an active, approved staff account.';
            }
            $staffCheck->close();
        }
        if($error===''&&$formData['status']==='approved'){
            $overlap=$db->prepare("SELECT sl.id,u.full_name
                FROM staff_sick_leave sl
                JOIN users u ON u.id=sl.staff_user_id
                WHERE sl.staff_user_id=? AND sl.status='approved'
                  AND sl.start_date<=? AND sl.end_date>=?
                  AND sl.id<>?
                LIMIT 1");
            if(!$overlap){
                $error='Unable to check overlapping sick-leave records: '.$db->error;
            }else{
                $overlap->bind_param('issi',$staffId,$formData['end_date'],$formData['start_date'],$recordId);
                if(!$overlap->execute()){
                    $error='Unable to check overlapping sick-leave records: '.$overlap->error;
                }else{
                    $existing=$overlap->get_result()->fetch_assoc();
                    if($existing)$error='This staff member already has approved sick leave overlapping those dates.';
                }
                $overlap->close();
            }
        }
        if($error===''){
            $actorId=(int)$_SESSION['uid'];
            if((int)$formData['id']>0){
                $save=$db->prepare("UPDATE staff_sick_leave SET staff_user_id=?,start_date=?,end_date=?,status=?,updated_by=? WHERE id=?");
                if(!$save){
                    $error='Unable to prepare sick-leave update: '.clean($db->error);
                }else{
                    $save->bind_param('isssii',$staffId,$formData['start_date'],$formData['end_date'],$formData['status'],$actorId,$recordId);
                }
            }else{
                $save=$db->prepare("INSERT INTO staff_sick_leave (staff_user_id,start_date,end_date,status,created_by,updated_by) VALUES (?,?,?,?,?,?)");
                if(!$save){
                    $error='Unable to prepare sick-leave record: '.clean($db->error);
                }else{
                    $save->bind_param('isssii',$staffId,$formData['start_date'],$formData['end_date'],$formData['status'],$actorId,$actorId);
                }
            }
            if(isset($save)&&$save){
                if(!$save->execute()){
                    $error='Unable to save sick-leave record: '.clean($save->error);
                }else{
                    $savedId=(int)$formData['id']>0?(int)$formData['id']:(int)$db->insert_id;
                    $action=(int)$formData['id']>0?'staff_sick_leave_updated':'staff_sick_leave_created';
                    writeAuditLog($db,$action,'staff_sick_leave',$savedId,'Sick-leave record saved; status '.$formData['status']);
                    $save->close();
                    header('Location: sick_leave.php?saved=1',true,303);
                    exit;
                }
                $save->close();
            }
        }
    }
}

$staffMembers=[];
if($canManageSickLeave){
    $staffResult=$db->query("SELECT id,full_name,role,is_active,approval_status FROM users
        WHERE role IN ('nurse','doctor','admin','superadmin')
        ORDER BY full_name,id");
    if(!$staffResult)die('Unable to load staff accounts: '.clean($db->error));
    $staffMembers=$staffResult->fetch_all(MYSQLI_ASSOC);
}

if($_SERVER['REQUEST_METHOD']!=='POST'&&isset($_GET['edit'])){
    $editValue=$_GET['edit'];
    $editId=is_string($editValue)?filter_var($editValue,FILTER_VALIDATE_INT):false;
    if(!$editId||$editId<1){
        http_response_code(400);
        $error='Select a valid sick-leave record.';
    }else{
        $edit=$db->prepare("SELECT id,staff_user_id,start_date,end_date,status FROM staff_sick_leave WHERE id=? LIMIT 1");
        if(!$edit)die('Unable to prepare sick-leave editor: '.clean($db->error));
        $edit->bind_param('i',$editId);
        if(!$edit->execute())die('Unable to load sick-leave record: '.clean($edit->error));
        $record=$edit->get_result()->fetch_assoc();
        $edit->close();
        if(!$record){
            http_response_code(404);
            $error='Sick-leave record not found.';
        }else{
            $formData=$record;
        }
    }
}

$searchValue=$_GET['q']??'';
$search=is_string($searchValue)?trim($searchValue):'';
$statusValue=$_GET['status']??'';
$statusFilter=is_string($statusValue)?$statusValue:'';
if(!in_array($statusFilter,['','pending','approved','cancelled'],true))$statusFilter='';
$pageValue=$_GET['page']??'1';
$requestedPage=is_string($pageValue)?filter_var($pageValue,FILTER_VALIDATE_INT):false;
$page=is_int($requestedPage)&&$requestedPage>0?$requestedPage:1;
$limit=20;
$where=[];$types='';$params=[];
if($search!==''){
    $where[]="(u.full_name LIKE ? OR CAST(sl.id AS CHAR) LIKE ?)";
    $term='%'.$search.'%';
    $params[]=$term;$params[]=$term;$types.='ss';
}
if($statusFilter!==''){
    $where[]='sl.status=?';$params[]=$statusFilter;$types.='s';
}
$whereSql=$where?' WHERE '.implode(' AND ',$where):'';
$countStmt=$db->prepare("SELECT COUNT(*) AS total FROM staff_sick_leave sl JOIN users u ON u.id=sl.staff_user_id".$whereSql);
if(!$countStmt)die('Unable to prepare sick-leave count: '.clean($db->error));
if($types!=='')$countStmt->bind_param($types,...$params);
if(!$countStmt->execute())die('Unable to count sick-leave records: '.clean($countStmt->error));
$total=(int)($countStmt->get_result()->fetch_assoc()['total']??0);
$countStmt->close();
$totalPages=max(1,(int)ceil($total/$limit));
$page=min($page,$totalPages);
$offset=($page-1)*$limit;
$list=$db->prepare("SELECT sl.id,sl.staff_user_id,sl.start_date,sl.end_date,sl.status,sl.created_at,u.full_name,u.role
    FROM staff_sick_leave sl JOIN users u ON u.id=sl.staff_user_id".$whereSql."
    ORDER BY sl.start_date DESC,sl.id DESC LIMIT ? OFFSET ?");
if(!$list)die('Unable to prepare sick-leave list: '.clean($db->error));
$listTypes=$types.'ii';$listParams=$params;$listParams[]=$limit;$listParams[]=$offset;
$list->bind_param($listTypes,...$listParams);
if(!$list->execute())die('Unable to load sick-leave records: '.clean($list->error));
$records=$list->get_result()->fetch_all(MYSQLI_ASSOC);
$list->close();
$queryValues=['q'=>$search,'status'=>$statusFilter];
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l"><h2>Sick Leave</h2></div>
  <?php if($canManageSickLeave): ?>
  <div class="tb-r">
    <button type="button" class="btn b-blue" onclick="openSickLeaveForm()">Add Sick Leave</button>
  </div>
  <?php endif; ?>
</div>
<div class="body">
  <?php if($notice): ?><div class="alert success" data-snackbar="success"><?= clean($notice) ?></div><?php endif; ?>
  <?php if($error): ?><div class="alert danger" data-snackbar="error"><?= clean($error) ?></div><?php endif; ?>
  <?php if(!$canManageSickLeave): ?><p class="sick-leave-note" style="margin:0 0 16px">View-only access: staff names, leave dates, and approval status are shown. Medical details are not collected.</p><?php endif; ?>
  <div class="card">
    <div class="cb">
      <form method="GET" class="audit-filters">
        <input type="search" name="q" value="<?= clean($search) ?>" placeholder="Search staff member or record number" aria-label="Search sick-leave records">
        <select name="status" aria-label="Filter by approval status">
          <option value="">All statuses</option>
          <option value="pending" <?= $statusFilter==='pending'?'selected':'' ?>>Pending</option>
          <option value="approved" <?= $statusFilter==='approved'?'selected':'' ?>>Approved</option>
          <option value="cancelled" <?= $statusFilter==='cancelled'?'selected':'' ?>>Cancelled</option>
        </select>
        <button type="submit" class="btn b-blue">Filter</button>
        <?php if($search!==''||$statusFilter!==''): ?><a href="sick_leave.php" class="btn b-ghost">Reset</a><?php endif; ?>
      </form>
    </div>
    <div class="audit-page-summary">Showing <?= $total===0?0:$offset+1 ?>–<?= min($offset+$limit,$total) ?> of <?= number_format($total) ?> records</div>
    <div class="table-scroll"><table class="tbl">
      <thead><tr><th>Staff member</th><th>Role</th><th>Leave dates</th><th>Status</th><th>Recorded</th><?php if($canManageSickLeave): ?><th>Action</th><?php endif; ?></tr></thead>
      <tbody>
      <?php if(!$records): ?>
        <tr><td colspan="<?= $canManageSickLeave?6:5 ?>" class="audit-empty">
          <strong>No sick-leave records found.</strong>
          <?php if($canManageSickLeave): ?><div style="margin-top:6px">Use <strong>Add Sick Leave</strong> to create the first record.</div><?php endif; ?>
        </td></tr>
      <?php else: foreach($records as $record): ?>
        <tr>
          <td><strong><?= clean($record['full_name']) ?></strong></td>
          <td><?= clean(ucfirst($record['role'])) ?></td>
          <td><?= clean(date('M d, Y',strtotime($record['start_date']))) ?> – <?= clean(date('M d, Y',strtotime($record['end_date']))) ?></td>
          <td><?= clean(ucfirst($record['status'])) ?></td>
          <td><?= clean(date('M d, Y',strtotime($record['created_at']))) ?></td>
          <?php if($canManageSickLeave): ?><td><a class="btn b-ghost" style="padding:5px 9px;font-size:12px" href="sick_leave.php?<?= clean(http_build_query($queryValues+['page'=>$page,'edit'=>(int)$record['id']])) ?>">Edit</a></td><?php endif; ?>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table></div>
  </div>
  <?php if($totalPages>1): ?><nav class="audit-pagination" aria-label="Sick-leave pages">
    <?php if($page>1): ?><a href="sick_leave.php?<?= clean(http_build_query($queryValues+['page'=>$page-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
    <?php $firstPage=max(1,$page-2);$lastPage=min($totalPages,$page+2);
    if($firstPage>1): ?><a href="sick_leave.php?<?= clean(http_build_query($queryValues+['page'=>1])) ?>">1</a><?php if($firstPage>2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
    <?php for($pageNumber=$firstPage;$pageNumber<=$lastPage;$pageNumber++): ?><a href="sick_leave.php?<?= clean(http_build_query($queryValues+['page'=>$pageNumber])) ?>" class="<?= $pageNumber===$page?'current':'' ?>"><?= $pageNumber ?></a><?php endfor; ?>
    <?php if($lastPage<$totalPages): ?><?php if($lastPage<$totalPages-1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="sick_leave.php?<?= clean(http_build_query($queryValues+['page'=>$totalPages])) ?>"><?= $totalPages ?></a><?php endif; ?>
    <?php if($page<$totalPages): ?><a href="sick_leave.php?<?= clean(http_build_query($queryValues+['page'=>$page+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
  </nav><?php endif; ?>
</div>
  <dialog id="sick-leave-form-dialog" class="user-profile-dialog" aria-labelledby="sick-leave-form-title">
    <div class="user-profile-shell">
      <header class="user-profile-heading">
        <div>
          <h2 id="sick-leave-form-title"><?= (int)$formData['id']>0?'Edit Sick-Leave Record':'Add Sick-Leave Record' ?></h2>
          <p>Choose the staff member, date range, and approval status. Leave dates can be scheduled through December 31, <?= date('Y') ?>.</p>
        </div>
        <button type="button" class="btn b-ghost" onclick="closeSickLeaveForm()" aria-label="Close sick-leave form">Close</button>
      </header>
      <div class="cb">
        <?php if(!$staffMembers): ?>
          <p>No active, approved staff accounts are available.</p>
        <?php else: ?>
        <form method="POST" id="sick-leave-form" onsubmit="openSickLeaveConfirmation(event)">
          <?= csrfField() ?>
          <input type="hidden" name="id" value="<?= (int)$formData['id'] ?>">
          <input type="hidden" name="admin_password" id="sick-leave-admin-password">
          <div class="sick-leave-grid mb">
            <div class="fg">
              <label for="sick-leave-staff">Staff member</label>
              <select id="sick-leave-staff" name="staff_user_id" required>
                <option value="">Select staff member</option>
                <?php foreach($staffMembers as $staff): ?>
                <option value="<?= (int)$staff['id'] ?>" <?= (string)$formData['staff_user_id']===(string)$staff['id']?'selected':'' ?>>
                  <?= clean($staff['full_name']) ?> — <?= clean(ucfirst($staff['role'])) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="fg">
              <label for="sick-leave-status">Approval status</label>
              <select id="sick-leave-status" name="status" required>
                <option value="pending" <?= $formData['status']==='pending'?'selected':'' ?>>Pending</option>
                <option value="approved" <?= $formData['status']==='approved'?'selected':'' ?>>Approved</option>
                <option value="cancelled" <?= $formData['status']==='cancelled'?'selected':'' ?>>Cancelled</option>
              </select>
            </div>
            <div class="fg"><label for="sick-leave-start">First day</label><input id="sick-leave-start" type="date" name="start_date" required data-date-required="true" data-min-date="<?= DOB_MIN ?>" data-max-date="<?= $sickLeaveDateMax ?>" value="<?= clean($formData['start_date']) ?>"></div>
            <div class="fg"><label for="sick-leave-end">Last day</label><input id="sick-leave-end" type="date" name="end_date" required data-date-required="true" data-min-date="<?= DOB_MIN ?>" data-max-date="<?= $sickLeaveDateMax ?>" value="<?= clean($formData['end_date']) ?>"></div>
          </div>
          <footer class="user-profile-footer">
            <button type="button" class="btn b-ghost" onclick="closeSickLeaveForm()">Cancel</button>
            <button type="submit" class="btn b-blue"><?= (int)$formData['id']>0?'Save Changes':'Save Sick Leave' ?></button>
          </footer>
        </form>
        <?php endif; ?>
      </div>
    </div>
  </dialog>
  <dialog id="sick-leave-confirm-dialog" class="user-profile-dialog" aria-labelledby="sick-leave-confirm-title">
    <div class="user-profile-shell">
      <header class="user-profile-heading">
        <div>
          <h2 id="sick-leave-confirm-title">Confirm Sick Leave</h2>
          <p>Review the details before saving.</p>
        </div>
        <button type="button" class="btn b-ghost" onclick="closeSickLeaveConfirmation()" aria-label="Close confirmation">Close</button>
      </header>
      <div class="cb">
        <div class="alert info" id="sick-leave-confirm-summary"></div>
        <div class="fg mb">
          <label for="sick-leave-confirm-password">Confirm your administrator password</label>
          <input type="password" id="sick-leave-confirm-password" autocomplete="current-password" required>
        </div>
        <footer class="user-profile-footer">
          <button type="button" class="btn b-ghost" onclick="closeSickLeaveConfirmation()">Cancel</button>
          <button type="button" class="btn b-blue" onclick="submitSickLeaveConfirmation()">Confirm &amp; Save</button>
        </footer>
      </div>
    </div>
  </dialog>
<style>
.sick-leave-note{margin-top:14px;color:var(--t2);font-size:12px}
  .sick-leave-confirm-summary strong{display:block}
.sick-leave-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.sick-leave-grid .sick-leave-dialog-full{grid-column:1/-1}
@media(max-width:640px){.sick-leave-grid{grid-template-columns:1fr}}
</style>
  <script>
  const sickLeaveFormDialog=document.getElementById('sick-leave-form-dialog');
  const sickLeaveConfirmDialog=document.getElementById('sick-leave-confirm-dialog');
  function openSickLeaveForm(){
    if(!sickLeaveFormDialog)return;
    if(typeof sickLeaveFormDialog.showModal==='function')sickLeaveFormDialog.showModal();
  }
  function closeSickLeaveForm(){
    if(sickLeaveFormDialog?.open)sickLeaveFormDialog.close();
  }
  function openSickLeaveConfirmation(event){
    event.preventDefault();
    const form=document.getElementById('sick-leave-form');
    if(!form.checkValidity()){
      form.reportValidity();
      return;
    }
    const staffSelect=document.getElementById('sick-leave-staff');
    if(!staffSelect.value){
      staffSelect.setCustomValidity('Select a staff member.');
      staffSelect.reportValidity();
      staffSelect.setCustomValidity('');
      return;
    }
    const staffName=staffSelect.options[staffSelect.selectedIndex]?.text||'Selected staff';
    const status=document.getElementById('sick-leave-status').options[document.getElementById('sick-leave-status').selectedIndex].text;
    const start=document.getElementById('sick-leave-start').value;
    const end=document.getElementById('sick-leave-end').value;
    if(!start||!end){
      window.showSnackbar?.('Select both the first day and last day.','error');
      const missingInput=!start?document.getElementById('sick-leave-start'):document.getElementById('sick-leave-end');
      const focusElement=typeof window.getDatePickerFocusElement==='function'
        ?window.getDatePickerFocusElement(missingInput):missingInput;
      focusElement?.focus();
      return;
    }
    if(start>end){
      window.showSnackbar?.('The first day cannot be after the last day.','error');
      document.getElementById('sick-leave-end').focus();
      return;
    }
    document.getElementById('sick-leave-confirm-summary').innerHTML=
      '<strong>'+staffName.replace(/[&<>"']/g,character=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[character]))+'</strong>'+
      '<span>'+start+' to '+end+' — '+status+'</span>';
    document.getElementById('sick-leave-confirm-password').value='';
    closeSickLeaveForm();
    if(typeof sickLeaveConfirmDialog.showModal==='function')sickLeaveConfirmDialog.showModal();
    else if(window.confirm('Save this sick-leave record?'))submitSickLeaveConfirmation();
  }
  function closeSickLeaveConfirmation(){
    document.getElementById('sick-leave-confirm-password').value='';
    if(sickLeaveConfirmDialog.open)sickLeaveConfirmDialog.close();
    openSickLeaveForm();
  }
  function submitSickLeaveConfirmation(){
    const password=document.getElementById('sick-leave-confirm-password').value;
    if(password===''){
      document.getElementById('sick-leave-confirm-password').setCustomValidity('Enter your administrator password.');
      document.getElementById('sick-leave-confirm-password').reportValidity();
      document.getElementById('sick-leave-confirm-password').setCustomValidity('');
      return;
    }
    document.getElementById('sick-leave-admin-password').value=password;
    document.getElementById('sick-leave-confirm-password').value='';
    if(sickLeaveConfirmDialog.open)sickLeaveConfirmDialog.close();
    document.getElementById('sick-leave-form').submit();
  }
  sickLeaveConfirmDialog?.addEventListener?.('click',(event)=>{
    if(event.target===sickLeaveConfirmDialog)closeSickLeaveConfirmation();
  });
  sickLeaveFormDialog?.addEventListener?.('click',(event)=>{
    if(event.target===sickLeaveFormDialog)closeSickLeaveForm();
  });
  <?php if((int)$formData['id']>0): ?>
  openSickLeaveForm();
  <?php endif; ?>
  </script>
<?php require_once 'includes/layout_bot.php'; ?>

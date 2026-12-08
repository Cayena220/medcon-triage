<?php
require_once 'includes/config.php';
requireSuperAdmin();
$title='Manage Users';
$db=db();
$msg='';
$mtype=$msg?'success':'info';
if(is_array($_SESSION['manage_users_notice']??null)){
    $notice=$_SESSION['manage_users_notice'];
    $msg=is_string($notice['message']??null)?$notice['message']:'';
    $mtype=in_array($notice['type']??'',['success','danger','warning','info'],true)?$notice['type']:'info';
    unset($_SESSION['manage_users_notice']);
}
$departments=hospitalDepartments($db);
$activeDoctors=$db->query("SELECT id,full_name,department FROM users WHERE role='doctor' AND is_active=1 AND approval_status='approved' ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);
$doctorDepartments=array_column($activeDoctors,'department','id');
$allDepartments=hospitalDepartments($db,true);
$inactiveDepartments=array_values(array_diff($allDepartments,$departments));
$csrfToken=$_POST['csrf_token']??'';
if($_SERVER['REQUEST_METHOD']==='POST'&&(!is_string($csrfToken)||!validateCSRFToken($csrfToken))){
    http_response_code(400);
    $msg='Your security token has expired. Reload the page and try again.';$mtype='danger';
}elseif($_SERVER['REQUEST_METHOD']==='POST'){
    $actionValue=$_POST['action']??'';
    $act=is_string($actionValue)?$actionValue:'';
    $targetActions=['profile_update','name','email','department','set_status','chpw'];
    $targetRole='';$targetEmail='';$targetDepartment='';$targetIsActive=false;$targetApproved=false;
    if(in_array($act,$targetActions,true)){
        $targetId=(int)($_POST['uid']??0);
        $targetStmt=$db->prepare("SELECT role,email,department,is_active,approval_status FROM users WHERE id=? LIMIT 1");
        if($targetId<1){
            http_response_code(400);
            $msg='Invalid account selected.';$mtype='danger';$act='authorization_failed';
        }elseif(!$targetStmt){
            $msg='Unable to verify target account: '.$db->error;$mtype='danger';$act='authorization_failed';
        }else{
            $targetStmt->bind_param('i',$targetId);
            if(!$targetStmt->execute()){
                $msg='Unable to verify target account: '.$targetStmt->error;$mtype='danger';$act='authorization_failed';
            }else{
                $target=$targetStmt->get_result()->fetch_assoc();
                if(!$target){
                    http_response_code(404);
                    $msg='Account not found.';$mtype='danger';$act='authorization_failed';
                }elseif(!canManageUserRole($target['role'],$targetId)){
                    http_response_code(403);
                    $msg='You are not authorized to manage that account.';$mtype='danger';$act='authorization_failed';
                }else{
                    $targetRole=strtolower((string)$target['role']);
                    $targetEmail=strtolower((string)($target['email']??''));
                    $targetDepartment=trim((string)($target['department']??''));
                    $targetIsActive=(int)$target['is_active']===1;
                    $targetApproved=($target['approval_status']??'approved')==='approved';
                }
            }
            $targetStmt->close();
        }
    }
    if($act==='add'&&!in_array((string)($_POST['role']??''),isSuperAdmin()?['nurse','doctor','admin','dept_nurse']:['nurse','doctor'],true)){
        http_response_code(403);
        $msg='You are not authorized to create an account with that role.';$mtype='danger';$act='authorization_failed';
    }
    if(in_array($act,['add','profile_update','name','email','department','set_status','chpw'],true)){
        $passwordCheck=verifyCurrentAdminPassword($db,$_POST['admin_password']??'');
        if(!$passwordCheck['ok']){
            $msg=$passwordCheck['error'];$mtype='danger';$act='reauth_failed';
        }
    }
    if($act==='add'){
        $fullNameValue=$_POST['full_name']??'';
        $emailValue=$_POST['email']??'';
        $roleValue=$_POST['role']??'';
        $departmentValue=$_POST['department']??'';
        $fn=is_string($fullNameValue)?trim($fullNameValue):'';
        $email=is_string($emailValue)?strtolower(trim($emailValue)):'';
        $rl=is_string($roleValue)?trim($roleValue):'';
        $department=is_string($departmentValue)?trim($departmentValue):'';
        $linkedDoctorId=(int)($_POST['department_nurse_doctor_id']??0)?:null;
        $validDoctorLink=$linkedDoctorId===null||trim((string)($doctorDepartments[$linkedDoctorId]??''))===$department;
        $pw=$_POST['password']??'';
        $confirmPassword=$_POST['confirm_password']??'';
        $assignableRoles=isSuperAdmin()?['nurse','doctor','admin','dept_nurse']:['nurse','doctor'];
        if($fn!==''&&mb_strlen($fn,'UTF-8')<=150&&gmailAddressIsValid($email)&&$email!==ADMIN_GMAIL
            &&is_string($pw)&&strlen($pw)>=8&&is_string($confirmPassword)&&hash_equals($pw,$confirmPassword)
            &&in_array($rl,$assignableRoles,true)
            &&(!in_array($rl,['doctor','dept_nurse'],true)||in_array($department,$departments,true))
            &&($rl!=='dept_nurse'||$validDoctorLink)){
            $passwordHash=password_hash($pw,PASSWORD_DEFAULT);
            if(!in_array($rl,['doctor','dept_nurse'],true)) $department=null;
            if($rl!=='dept_nurse') $linkedDoctorId=null;
            $un=substr(strstr($email,'@',true),0,60).'_'.substr(hash('sha256',$email),0,12);
            $s=$db->prepare("INSERT INTO users (full_name,username,email,password,role,department,department_nurse_doctor_id,is_active,approval_status) VALUES (?,?,?,?,?,?,?,1,'approved')");
            if(!$s){$msg='Unable to prepare account creation: '.$db->error;$mtype='danger';}
            else{
                $s->bind_param('ssssssi',$fn,$un,$email,$passwordHash,$rl,$department,$linkedDoctorId);
                if($s->execute()){
                    writeAuditLog($db,'user_created','users',(int)$db->insert_id,'Created '.$rl.' account');
                    $msg="Account for '$email' added.";$mtype='success';
                }else{$msg='Error: '.$s->error;$mtype='danger';}
            }
        }else{$msg='Enter a name, a unique @gmail.com address, and matching passwords of at least 8 characters. Choose an active department when required and any linked doctor from that department.';$mtype='danger';}
    }elseif($act==='profile_update'){
        $uid=(int)($_POST['uid']??0);
        $fullName=trim((string)($_POST['full_name']??''));
        $email=strtolower(trim((string)($_POST['email']??'')));
        $username=trim((string)($_POST['username']??''));
        $department=trim((string)($_POST['department']??''));
        $linkedDoctorId=(int)($_POST['department_nurse_doctor_id']??0)?:null;
        $validDoctorLink=$linkedDoctorId===null||(isset($doctorDepartments[$linkedDoctorId])&&trim($doctorDepartments[$linkedDoctorId])===$department);
        $nurseRoles=['nurse','dept_nurse'];
        $profileIsNurse=in_array($targetRole,$nurseRoles,true);
        $profileRole=$profileIsNurse?($_POST['nurse_role']??$targetRole):$targetRole;
        $isOwnerSelf=isSuperAdmin()&&$targetRole==='superadmin'&&$uid===(int)$_SESSION['uid'];
        $emailAllowed=gmailAddressIsValid($email)&&($email!==ADMIN_GMAIL||($isOwnerSelf&&$email===$targetEmail));
        $usernameValid=$username!==''&&mb_strlen($username,'UTF-8')<=254&&preg_match('/^\S+$/u',$username);
        $profileValid=$uid>0&&$fullName!==''&&mb_strlen($fullName,'UTF-8')<=150&&$emailAllowed&&$usernameValid
            &&(!$profileIsNurse||in_array($profileRole,$nurseRoles,true))
            &&(!in_array($profileRole,['doctor','dept_nurse'],true)||in_array($department,$departments,true)||($department!==''&&$department===$targetDepartment))
            &&($profileRole!=='dept_nurse'||$validDoctorLink);
        if($profileValid){
            $roleScope=manageableUserRoleSql();
            if($targetRole==='doctor'){
                $s=$db->prepare("UPDATE users SET full_name=?,email=?,username=?,department=? WHERE id=? AND $roleScope AND LOWER(role)='doctor'");
                if(!$s){$msg='Unable to prepare profile update: '.$db->error;$mtype='danger';}
                else{
                    $s->bind_param('ssssi',$fullName,$email,$username,$department,$uid);
                    $profileUpdated=$s->execute();
                }
            }elseif($profileIsNurse){
                if($profileRole==='nurse'){
                    $department=null;
                    $linkedDoctorId=null;
                }
                $s=$db->prepare("UPDATE users SET full_name=?,email=?,username=?,role=?,department=?,department_nurse_doctor_id=? WHERE id=? AND role=?");
                if(!$s){$msg='Unable to prepare profile update: '.$db->error;$mtype='danger';}
                else{
                    $s->bind_param('sssssiis',$fullName,$email,$username,$profileRole,$department,$linkedDoctorId,$uid,$targetRole);
                    $profileUpdated=$s->execute();
                }
            }else{
                $s=$db->prepare("UPDATE users SET full_name=?,email=?,username=? WHERE id=? AND $roleScope");
                if(!$s){$msg='Unable to prepare profile update: '.$db->error;$mtype='danger';}
                else{
                    $s->bind_param('sssi',$fullName,$email,$username,$uid);
                    $profileUpdated=$s->execute();
                }
            }
            if(isset($profileUpdated)&&$profileUpdated){
                if($s->affected_rows>0){
                    if($uid===(int)$_SESSION['uid']){
                        $_SESSION['name']=$fullName;
                        $_SESSION['email']=$email;
                    }
                    $profileChange=$profileRole===$targetRole?'Updated account profile':'Changed role from '.$targetRole.' to '.$profileRole;
                    writeAuditLog($db,'user_profile_updated','users',$uid,$profileChange);
                    $msg='Profile information updated.';$mtype='success';
                }else{$msg='No profile changes were needed.';$mtype='info';}
                $s->close();
            }elseif(isset($profileUpdated)){
                $msg=$s->errno===1062?'That email address or username is already assigned.':'Unable to update profile: '.$s->error;
                $mtype='danger';
                $s->close();
            }
        }else{$msg='Enter a valid name, Gmail address, username, and doctor department where applicable.';$mtype='danger';}
    }elseif($act==='name'){
        $uid=(int)($_POST['uid']??0);
        $fullName=trim((string)($_POST['full_name']??''));
        if($uid>0&&$fullName!==''&&mb_strlen($fullName,'UTF-8')<=150){
            $roleScope=manageableUserRoleSql();
            $s=$db->prepare("UPDATE users SET full_name=? WHERE id=? AND $roleScope AND full_name<>?");
            if(!$s){$msg='Unable to prepare name update: '.$db->error;$mtype='danger';}
            else{
                $s->bind_param('sis',$fullName,$uid,$fullName);
                if($s->execute()){
                    if($s->affected_rows>0){
                        if($uid===(int)$_SESSION['uid']) $_SESSION['name']=$fullName;
                        writeAuditLog($db,'user_name_updated','users',$uid,'Updated account display name');
                        $msg='Account name updated.';$mtype='success';
                    }else{
                        $check=$db->prepare("SELECT id FROM users WHERE id=?");
                        if(!$check){$msg='Unable to verify account: '.$db->error;$mtype='danger';}
                        else{
                            $check->bind_param('i',$uid);
                            if(!$check->execute()){$msg='Unable to verify account: '.$check->error;$mtype='danger';}
                            elseif($check->get_result()->fetch_assoc()){$msg='No name change was needed.';$mtype='info';}
                            else{$msg='Account not found.';$mtype='danger';}
                        }
                    }
                }else{$msg='Unable to update account name: '.$s->error;$mtype='danger';}
            }
        }else{$msg='Enter a valid name of 1 to 150 characters.';$mtype='danger';}
    }elseif($act==='email'){
        $uid=(int)($_POST['uid']??0);
        $email=strtolower(trim($_POST['email']??''));
        if($uid>0&&gmailAddressIsValid($email)&&$email!==ADMIN_GMAIL){
            $emailRoleScope=isSuperAdmin()?"role IN ('nurse','doctor','admin','dept_nurse')":"role IN ('nurse','doctor')";
            $s=$db->prepare("UPDATE users SET email=? WHERE id=? AND $emailRoleScope");
            if(!$s){$msg='Unable to prepare Gmail update: '.$db->error;$mtype='danger';}
            else{
                $s->bind_param('si',$email,$uid);
                if($s->execute()){
                    if($s->affected_rows>0){
                        writeAuditLog($db,'user_email_updated','users',$uid,'Updated account email address');
                        $msg='Gmail address updated.';$mtype='success';
                    }
                    else{$msg='No change was made. Confirm the account is in your permitted role scope and that the Gmail address is not already assigned.';$mtype='danger';}
                }else{$msg='Unable to update Gmail address: '.$s->error;$mtype='danger';}
            }
        }else{$msg='Enter a valid, non-admin @gmail.com address.';$mtype='danger';}
    }elseif($act==='department'){
        $uid=(int)($_POST['uid']??0);
        $department=trim($_POST['department']??'');
        if($uid>0&&in_array($department,$departments,true)){
            $s=$db->prepare("UPDATE users SET department=? WHERE id=? AND role='doctor'");
            if(!$s){$msg='Unable to prepare doctor department update: '.$db->error;$mtype='danger';}
            else{
                $s->bind_param('si',$department,$uid);
                if($s->execute()&&$s->affected_rows>=0){
                    writeAuditLog($db,'doctor_department_updated','users',$uid,'Updated doctor department to '.$department);
                    $msg='Doctor department updated.';$mtype='success';
                }
                else{$msg='Unable to update doctor department: '.$s->error;$mtype='danger';}
            }
        }else{$msg='Choose a valid department.';$mtype='danger';}
    }elseif($act==='set_status'){
        $uid=(int)($_POST['uid']??0);
        $isActive=isset($_POST['is_active'])?(int)$_POST['is_active']:-1;
        $deactivationReason=is_string($_POST['deactivation_reason']??null)?trim($_POST['deactivation_reason']):'';
        if($uid!=(int)$_SESSION['uid']){
            if($uid>0&&in_array($isActive,[0,1],true)){
                if($isActive===0&&($deactivationReason===''||mb_strlen($deactivationReason,'UTF-8')>500)){
                    $msg='Enter a deactivation reason (maximum 500 characters).';$mtype='danger';
                }else{
                    $roleScope=manageableUserRoleSql();
                    $s=$db->prepare("UPDATE users SET is_active=?,approval_status=IF(?=1,'approved',approval_status) WHERE id=? AND $roleScope");
                    if(!$s){$msg='Unable to prepare account status update: '.$db->error;$mtype='danger';}
                    else{
                        $s->bind_param('iii',$isActive,$isActive,$uid);
                        if($s->execute()&&$s->affected_rows>0){
                            $auditDetails=$isActive===0
                                ?'Deactivated account. Reason: '.$deactivationReason
                                :'Activated account.';
                            writeAuditLog($db,'user_status_updated','users',$uid,$auditDetails);
                            $_SESSION['manage_users_notice']=[
                                'message'=>$isActive===0?'Account deactivated successfully.':'Account activated successfully.',
                                'type'=>'success'
                            ];
                            header('Location: manage_users.php',true,303);
                            exit;
                        }
                        $msg=$s->errno?'Unable to update account status: '.$s->error:'Account status was unchanged.';$mtype='danger';
                    }
                }
            }else{$msg='Invalid account status request.';$mtype='danger';}
        }else{$msg='Cannot deactivate own account.';$mtype='danger';}
    }elseif($act==='chpw'){
        $uid=(int)($_POST['uid']??0); $pw=$_POST['new_password']??''; $confirmPassword=$_POST['confirm_password']??'';
        if($uid>0&&strlen($pw)>=8&&hash_equals($pw,$confirmPassword)){
            $h=password_hash($pw,PASSWORD_DEFAULT);
            $roleScope=manageableUserRoleSql();
            $s=$db->prepare("UPDATE users SET password=? WHERE id=? AND $roleScope");
            if(!$s){$msg='Unable to prepare password change: '.$db->error;$mtype='danger';}
            else{
                $s->bind_param('si',$h,$uid);
                if($s->execute()&&$s->affected_rows>0){
                    writeAuditLog($db,'user_password_changed','users',$uid,'Changed account password');
                    $msg='Password changed.';$mtype='success';
                }else{$msg=$s->errno?'Unable to change password: '.$s->error:'Account was not changed.';$mtype='danger';}
                $s->close();
            }
        }else{$msg='Enter a valid user, a password of at least 8 characters, and matching new passwords.';$mtype='danger';}
    }
}
$userSearch=trim((string)($_GET['q']??''));
$roleFilter=(string)($_GET['role']??'');
$statusFilter=(string)($_GET['status']??'');
$roleOptions=isSuperAdmin()?['superadmin'=>'Super Admin','chief'=>'Chief of Hospital','dept_nurse'=>'Department Nurse','admin'=>'Admin','doctor'=>'Doctor','nurse'=>'Nurse']:['doctor'=>'Doctor','nurse'=>'Nurse'];
if($roleFilter!==''&&!array_key_exists($roleFilter,$roleOptions))$roleFilter='';
if(!in_array($statusFilter,['','active','inactive'],true))$statusFilter='';
$requestedPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$userPage=is_int($requestedPage)&&$requestedPage>0?$requestedPage:1;
$userLimit=20;
$userWhere=[];$userTypes='';$userParams=[];
if(!isSuperAdmin())$userWhere[]="role IN ('doctor','nurse')";
if($userSearch!==''){
$userWhere[]="(full_name LIKE ? OR email LIKE ? OR role LIKE ? OR department LIKE ?)";
$userTerm='%'.$userSearch.'%';
array_push($userParams,$userTerm,$userTerm,$userTerm,$userTerm);
$userTypes.='ssss';
}
if($roleFilter!==''){$userWhere[]='role=?';$userParams[]=$roleFilter;$userTypes.='s';}
if($statusFilter==='active')$userWhere[]="users.is_active=1 AND users.approval_status='approved'";
elseif($statusFilter==='inactive')$userWhere[]="users.is_active=0 AND users.approval_status<>'pending'";
$countSql="SELECT COUNT(*) AS total FROM users";
if($userWhere)$countSql.=" WHERE ".implode(' AND ',$userWhere);
$countStmt=$db->prepare($countSql);
if(!$countStmt){die('Unable to prepare user count: '.clean($db->error));}
if($userTypes!=='')$countStmt->bind_param($userTypes,...$userParams);
if(!$countStmt->execute()){die('Unable to count users: '.clean($countStmt->error));}
$userTotal=(int)$countStmt->get_result()->fetch_assoc()['total'];
$countStmt->close();
$userPages=max(1,(int)ceil($userTotal/$userLimit));
$userPage=min($userPage,$userPages);
$userOffset=($userPage-1)*$userLimit;

$userSql="SELECT users.* FROM users".($userWhere?' WHERE '.implode(' AND ',$userWhere):'')
." ORDER BY CASE role WHEN 'superadmin' THEN 1 WHEN 'admin' THEN 2 WHEN 'doctor' THEN 3 WHEN 'nurse' THEN 4 ELSE 5 END, full_name LIMIT ? OFFSET ?";
$usersStmt=$db->prepare($userSql);
if(!$usersStmt){die('Unable to prepare user list: '.clean($db->error));}
$userListTypes=$userTypes.'ii';
$userListParams=$userParams;$userListParams[]=$userLimit;$userListParams[]=$userOffset;
$usersStmt->bind_param($userListTypes,...$userListParams);
if(!$usersStmt->execute()){die('Unable to load users: '.clean($usersStmt->error));}
$users=$usersStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$usersStmt->close();
$role_colors=['nurse'=>'var(--green2)','doctor'=>'var(--blue2)','admin'=>'var(--orange2)','superadmin'=>'var(--blue2)','chief'=>'var(--blue2)'];
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l">
    <h2>Manage Users</h2>
  </div>
  <div class="tb-r">
    <button type="button" class="btn b-blue" onclick="openAddUserDialog()">Add New User</button>
  </div>
</div>
<div class="body">
<?php if($msg): ?><div class="alert <?= clean($mtype) ?>" data-snackbar="<?= clean($mtype) ?>"><?= clean($msg) ?></div><?php endif; ?>
<div class="users-layout" style="display:grid;grid-template-columns:1fr;gap:17px;align-items:start">
<div class="card">
  <div class="cb">
    <form method="GET" class="user-filters">
      <input type="search" name="q" value="<?= clean($userSearch) ?>" placeholder="Search name, email, role, or department" aria-label="Search users">
      <select name="role" aria-label="Filter users by role">
        <option value="">All roles</option>
        <?php foreach($roleOptions as $roleValue=>$roleLabel): ?>
          <option value="<?= $roleValue ?>" <?= $roleFilter===$roleValue?'selected':'' ?>><?= $roleLabel ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status" aria-label="Filter users by status">
        <option value="">All statuses</option>
        <option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Active</option>
        <option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Inactive</option>
      </select>
      <button type="submit" class="btn b-blue">Filter</button>
      <?php if($userSearch!==''||$roleFilter!==''||$statusFilter!==''): ?><a href="manage_users.php" class="btn b-ghost">Reset</a><?php endif; ?>
    </form>
  </div>
  <div class="table-scroll"><table class="tbl">
  <thead><tr><th>#</th><th>Profile</th><th>Email</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($users as $index=>$u):
    $userRole=strtolower((string)$u['role']);
    $userManageable=canManageUserRole($userRole,(int)$u['id']);
    $userStatusLabel=($u['approval_status']??'approved')==='pending'
        ?'Pending approval'
        :((int)$u['is_active']===1?'Active':'Inactive');
    $userStatusClass=$userStatusLabel==='Active'?'pn':'pu';
  ?>
  <tr data-user-row="<?= (int)$u['id'] ?>"
      data-full-name="<?= clean($u['full_name']) ?>" data-email="<?= clean($u['email']??'') ?>"
      data-username="<?= clean($u['username']??'') ?>" data-role="<?= clean($userRole) ?>"
      data-department="<?= clean($u['department']??'') ?>" data-linked-doctor="<?= (int)($u['department_nurse_doctor_id']??0) ?>" data-active="<?= (int)$u['is_active'] ?>"
      data-can-manage="<?= $userManageable?'1':'0' ?>"
      data-approval-status="<?= clean($u['approval_status']??'approved') ?>"
      data-status="<?= clean($userStatusLabel) ?>"
      data-created="<?= !empty($u['created_at'])?clean(date('M d, Y',strtotime($u['created_at']))):'Not recorded' ?>">
    <td style="color:var(--t2)">#<?= $userOffset+$index+1 ?></td>
    <td><strong><?= clean($u['full_name']) ?></strong></td>
    <td style="color:var(--t2)"><?= clean($u['email']??'') ?></td>
    <td><span style="color:<?= $role_colors[$userRole]??'var(--t2)' ?>;font-weight:700;font-size:12px"><?= clean($roleOptions[$userRole]??ucfirst($userRole)) ?></span></td>
    <td>
      <span class="pill <?= $userStatusClass ?>"><?= clean($userStatusLabel) ?></span>
    </td>
    <td class="user-action-cell">
      <?php if($userManageable): ?>
      <div class="user-row-actions">
        <button type="button" class="btn b-blue" onclick="openUserProfile(<?= (int)$u['id'] ?>)">Edit</button>
      </div>
      <?php endif; ?>
      <div class="legacy-user-actions">
      <?php if($userManageable): ?>
      <div style="display:flex;gap:7px;align-items:center;flex-wrap:wrap">
        <button type="button" onclick="showName(<?= (int)$u['id'] ?>)" class="btn b-ghost" style="padding:4px 9px;font-size:12px">Name</button>
        <form method="POST" id="name<?= (int)$u['id'] ?>" style="display:none;width:100%">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="name">
          <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
          <div style="display:flex;gap:6px;align-items:center;margin-top:5px">
            <input type="text" name="full_name" required maxlength="150" value="<?= clean($u['full_name']) ?>" placeholder="Account display name" style="min-width:190px;padding:5px 7px">
            <button type="submit" class="btn b-blue" style="padding:5px 10px;font-size:12px">Save</button>
          </div>
        </form>
        <?php if($u['id']!=(int)$_SESSION['uid']): ?>
        <form method="POST" class="user-status-form" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap" onsubmit="return confirmUserStatus(this,event)">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="set_status">
          <input type="hidden" name="uid" value="<?= $u['id'] ?>">
          <input type="hidden" name="is_active" value="<?= $u['is_active']?0:1 ?>">
          <?php if($u['is_active']): ?><textarea name="deactivation_reason" required maxlength="500" placeholder="Reason for deactivation" aria-label="Required reason for deactivation" rows="1" style="width:180px;padding:5px 7px"></textarea><?php endif; ?>
          <input type="password" name="admin_password" required autocomplete="current-password" placeholder="Your password" aria-label="Confirm your administrator password" style="width:125px;padding:5px 7px">
          <button type="submit" class="btn <?= $u['is_active']?'b-red':'b-blue' ?>" style="padding:4px 9px;font-size:12px"><?= !$u['is_active']&&($u['approval_status']??'approved')==='pending'?'Approve':($u['is_active']?'Deactivate':'Activate') ?></button>
        </form>
        <?php endif; ?>
        <details class="user-more-actions">
        <summary class="btn b-ghost" aria-label="More actions for <?= clean($u['full_name']) ?>">More</summary>
        <div class="user-more-actions-menu">
        <?php if(in_array($userRole,['nurse','doctor'],true)||(isSuperAdmin()&&$userRole==='admin')): ?>
        <button type="button" onclick="showEmail(<?= (int)$u['id'] ?>)" class="btn b-ghost" style="padding:4px 9px;font-size:12px">Gmail</button>
        <form method="POST" id="email<?= (int)$u['id'] ?>" style="display:none;width:100%">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="email">
          <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
          <div style="display:flex;gap:6px;align-items:center;margin-top:5px">
            <input type="email" name="email" required pattern=".+@gmail\.com" value="<?= clean($u['email']??'') ?>" placeholder="name@gmail.com" style="min-width:190px;padding:5px 7px">
            <button type="submit" class="btn b-blue" style="padding:5px 10px;font-size:12px">Save</button>
          </div>
        </form>
        <?php endif; ?>
        <?php if($userRole==='doctor'): ?>
        <button type="button" onclick="showDepartment(<?= (int)$u['id'] ?>)" class="btn b-ghost" style="padding:4px 9px;font-size:12px">Department</button>
        <form method="POST" id="department<?= (int)$u['id'] ?>" style="display:none;width:100%">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="department">
          <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
          <div style="display:flex;gap:6px;align-items:center;margin-top:5px">
            <select name="department" required style="min-width:145px;padding:5px 7px">
              <option value="">Assign department</option>
              <?php foreach($departments as $departmentOption): ?>
              <option value="<?= clean($departmentOption) ?>" <?= ($u['department']??'')===$departmentOption?'selected':'' ?>><?= clean(hospitalDepartmentName($departmentOption)) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="btn b-blue" style="padding:5px 10px;font-size:12px">Save</button>
          </div>
        </form>
        <?php endif; ?>
        </div>
        </details>
        <button onclick="showPW(<?= $u['id'] ?>)" class="btn b-ghost" style="padding:4px 9px;font-size:12px">Change PW</button>
        <form method="POST" id="pw<?= $u['id'] ?>" style="display:none">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="chpw">
          <input type="hidden" name="uid" value="<?= $u['id'] ?>">
          <div style="display:flex;gap:6px;align-items:center;margin-top:5px">
            <input type="password" name="admin_password" required autocomplete="current-password" placeholder="Your admin password" aria-label="Current administrator password" style="padding:5px 9px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-size:12px;font-family:inherit;width:160px">
            <input type="password" name="new_password" required minlength="8" autocomplete="new-password" placeholder="New password (min 8)" style="padding:5px 9px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-size:12px;font-family:inherit;width:160px">
            <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password" placeholder="Confirm new password" style="padding:5px 9px;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--t1);font-size:12px;font-family:inherit;width:160px">
            <button type="submit" class="btn b-blue" style="padding:5px 10px;font-size:12px">Save</button>
          </div>
        </form>
      </div>
      <?php else: ?><span style="color:var(--t2)">Protected account</span><?php endif; ?>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
</div>
<?php if($userPages>1): ?>
<nav class="audit-pagination" aria-label="Staff account pages">
  <?php $userQueryValues=['q'=>$userSearch,'role'=>$roleFilter,'status'=>$statusFilter]; ?>
  <?php if($userPage>1): ?><a href="manage_users.php?<?= clean(http_build_query($userQueryValues+['page'=>$userPage-1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
  <?php $firstUserPage=max(1,$userPage-2);$lastUserPage=min($userPages,$userPage+2);
  if($firstUserPage>1): ?><a href="manage_users.php?<?= clean(http_build_query($userQueryValues+['page'=>1])) ?>">1</a><?php if($firstUserPage>2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
  <?php for($pageNumber=$firstUserPage;$pageNumber<=$lastUserPage;$pageNumber++): ?><a href="manage_users.php?<?= clean(http_build_query($userQueryValues+['page'=>$pageNumber])) ?>" class="<?= $pageNumber=== $userPage?'current':'' ?>"><?= $pageNumber ?></a><?php endfor; ?>
  <?php if($lastUserPage<$userPages): ?><?php if($lastUserPage<$userPages-1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="manage_users.php?<?= clean(http_build_query($userQueryValues+['page'=>$userPages])) ?>"><?= $userPages ?></a><?php endif; ?>
  <?php if($userPage<$userPages): ?><a href="manage_users.php?<?= clean(http_build_query($userQueryValues+['page'=>$userPage+1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
</nav>
<?php endif; ?>
<dialog id="add-user-dialog" class="user-profile-dialog add-user-dialog" aria-labelledby="add-user-dialog-title">
  <div class="user-profile-shell">
    <header class="user-profile-heading">
      <div><h2 id="add-user-dialog-title">Add New User</h2></div>
      <button type="button" class="btn b-ghost" onclick="closeAddUserDialog()" aria-label="Close Add New User">Close</button>
    </header>
    <form method="POST" class="user-profile-form add-user-form">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="add">
      <div class="fg mb"><label>Full Name</label><input name="full_name" required maxlength="150" value="<?= clean(is_string($_POST['full_name']??null)?$_POST['full_name']:'') ?>" placeholder="Juan dela Cruz, RN"></div>
      <div class="fg mb"><label>Gmail address</label><input type="email" name="email" required pattern=".+@gmail\.com" value="<?= clean(is_string($_POST['email']??null)?$_POST['email']:'') ?>" placeholder="name@gmail.com"></div>
      <div class="fg mb"><label>New password (min 8)</label><input type="password" name="password" required minlength="8" autocomplete="new-password" placeholder="••••••••"></div>
      <div class="fg mb"><label>Confirm new password</label><input type="password" name="confirm_password" required minlength="8" autocomplete="new-password" placeholder="Repeat new password"></div>
      <div class="fg mb"><label>Role</label>
        <select name="role" id="new_user_role">
          <option value="nurse" <?= ($_POST['role']??'')==='nurse'?'selected':'' ?>>Nurse</option>
          <option value="doctor" <?= ($_POST['role']??'')==='doctor'?'selected':'' ?>>Doctor</option>
          <option value="dept_nurse" <?= ($_POST['role']??'')==='dept_nurse'?'selected':'' ?>>Department Nurse</option>
          <?php if(isSuperAdmin()): ?><option value="admin" <?= ($_POST['role']??'')==='admin'?'selected':'' ?>>Admin</option><?php endif; ?>
        </select>
      </div>
      <p id="new-user-permissions" class="analytics-caption" aria-live="polite"></p>
      <div class="fg mb" id="doctor_department_field" style="display:none"><label for="new_user_department">Department</label>
        <select name="department" id="new_user_department">
          <option value="">Select department</option>
          <?php foreach($departments as $departmentOption): ?>
          <option value="<?= clean($departmentOption) ?>" <?= ($_POST['department']??'')===$departmentOption?'selected':'' ?>><?= clean(hospitalDepartmentName($departmentOption)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fg mb" id="linked-doctor-field" hidden>
        <label for="linked-doctor">Assigned Doctor (optional)</label>
        <select name="department_nurse_doctor_id" id="linked-doctor">
          <option value="">Department coverage</option>
          <?php foreach($activeDoctors as $doctor): ?>
          <option value="<?= (int)$doctor['id'] ?>" data-department="<?= clean($doctor['department']) ?>" <?= (int)($_POST['department_nurse_doctor_id']??0)===(int)$doctor['id']?'selected':'' ?>><?= clean($doctor['full_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fg mb"><label>Confirm your administrator password</label><input type="password" name="admin_password" required autocomplete="current-password" placeholder="Your current password"></div>
      <button type="submit" class="btn b-blue" style="width:100%">Add User</button>
    </form>
  </div>
</dialog>
<dialog id="user-profile-dialog" class="user-profile-dialog" aria-labelledby="user-profile-dialog-title">
  <div class="user-profile-shell">
    <header class="user-profile-heading">
      <div>
        <h2 id="user-profile-dialog-title">User profile</h2>
        <p id="user-profile-subtitle"></p>
      </div>
      <button type="button" class="btn b-ghost" onclick="closeUserProfile()" aria-label="Close profile">Close</button>
    </header>
    <form method="POST" id="user-profile-form" class="user-profile-form">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="profile_update">
      <input type="hidden" name="uid" id="profile-uid">
      <div class="user-profile-grid">
        <label>Full name<input type="text" name="full_name" id="profile-full-name" required maxlength="150"></label>
        <label>Email address<input type="email" name="email" id="profile-email" required pattern=".+@gmail\.com"></label>
        <label>Username<input type="text" name="username" id="profile-username" required maxlength="254"></label>
        <div class="profile-read-field" id="profile-role-display"><span>Role</span><strong id="profile-role"></strong></div>
        <label id="profile-nurse-role-field" hidden>Nursing Role
          <select name="nurse_role" id="profile-nurse-role" disabled>
            <option value="nurse">Nurse</option>
            <option value="dept_nurse">Department Nurse</option>
          </select>
        </label>
        <label id="profile-department-field">Department
          <select name="department" id="profile-department">
            <option value="">Select department</option>
            <?php foreach($allDepartments as $departmentOption): ?>
            <option value="<?= clean($departmentOption) ?>" data-inactive="<?= in_array($departmentOption,$inactiveDepartments,true)?'1':'0' ?>"><?= clean(hospitalDepartmentName($departmentOption)) ?><?= in_array($departmentOption,$inactiveDepartments,true)?' (Inactive)':'' ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label id="profile-linked-doctor-field" hidden>Assigned Doctor (optional)
          <select name="department_nurse_doctor_id" id="profile-linked-doctor">
            <option value="">Department coverage</option>
            <?php foreach($activeDoctors as $doctor): ?>
            <option value="<?= (int)$doctor['id'] ?>" data-department="<?= clean($doctor['department']) ?>"><?= clean($doctor['full_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="profile-read-field"><span>Status</span><strong id="profile-status"></strong></div>
        <div class="profile-read-field"><span>Created</span><strong id="profile-created"></strong></div>
        <label id="profile-admin-password-field">Confirm your administrator password
          <input type="password" name="admin_password" id="profile-admin-password" required autocomplete="current-password">
        </label>
      </div>
      <footer class="user-profile-footer">
        <button type="button" class="btn b-ghost" onclick="closeUserProfile()">Cancel</button>
        <button type="submit" class="btn b-blue" id="profile-save-button">Save changes</button>
      </footer>
    </form>
    <div class="user-profile-secondary-actions">
      <details id="profile-status-details">
        <summary id="profile-status-summary">Deactivate account</summary>
        <p>Enter your administrator password to confirm. A reason is required when deactivating; deactivation preserves the account and its records.</p>
        <form method="POST" onsubmit="return confirmUserStatus(this,event)">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="set_status">
          <input type="hidden" name="uid" id="profile-status-uid">
          <input type="hidden" name="is_active" id="profile-status-value">
          <label id="profile-deactivation-reason-field" hidden>Reason for deactivation
            <textarea name="deactivation_reason" id="profile-deactivation-reason" maxlength="500" rows="3"></textarea>
          </label>
          <label>Current administrator password<input type="password" name="admin_password" required autocomplete="current-password"></label>
          <button type="submit" class="btn b-red" id="profile-status-submit">Deactivate account</button>
        </form>
      </details>
      <details id="profile-password-details">
        <summary>Change password</summary>
        <form method="POST">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="chpw">
          <input type="hidden" name="uid" id="profile-password-uid">
          <label>Current administrator password<input type="password" name="admin_password" required autocomplete="current-password"></label>
          <label>New password<input type="password" name="new_password" required minlength="8" autocomplete="new-password"></label>
          <label>Confirm new password<input type="password" name="confirm_password" required minlength="8" autocomplete="new-password"></label>
          <button type="submit" class="btn b-blue">Save password</button>
        </form>
      </details>
    </div>
  </div>
</dialog>
<dialog id="user-status-confirm-dialog" class="user-profile-dialog user-status-confirm-dialog" aria-labelledby="user-status-confirm-title" aria-describedby="user-status-confirm-message">
  <div class="user-profile-shell">
    <header class="user-profile-heading">
      <div>
        <h2 id="user-status-confirm-title">Confirm account change</h2>
        <p id="user-status-confirm-subtitle">Review this change before continuing.</p>
      </div>
    </header>
    <div class="user-status-confirm-body">
      <p id="user-status-confirm-message"></p>
    </div>
    <footer class="user-profile-footer">
      <button type="button" class="btn b-ghost" onclick="closeUserStatusConfirm()">Cancel</button>
      <button type="button" class="btn b-red" id="user-status-confirm-button">Confirm</button>
    </footer>
  </div>
</dialog>
</div>
<script>
const userProfileDialog=document.getElementById('user-profile-dialog');
const addUserDialog=document.getElementById('add-user-dialog');
const userStatusConfirmDialog=document.getElementById('user-status-confirm-dialog');
let pendingUserStatusForm=null;
function openAddUserDialog(){addUserDialog.showModal();}
function closeAddUserDialog(){addUserDialog.close();}
addUserDialog.addEventListener('click',(event)=>{
  if(event.target===addUserDialog)closeAddUserDialog();
});
function openUserProfile(id){
  const row=document.querySelector('[data-user-row="'+Number(id)+'"]');
  if(!row)return;
  const canManage=row.dataset.canManage==='1';
  const isOwner=row.dataset.role==='superadmin';
  const isActive=row.dataset.active==='1';
  const adminPasswordField=document.getElementById('profile-admin-password-field');
  const adminPassword=document.getElementById('profile-admin-password');
  adminPassword.value='';
  adminPassword.disabled=!canManage;
  adminPasswordField.hidden=!canManage;
  document.getElementById('profile-uid').value=row.dataset.userRow;
  document.getElementById('profile-status-uid').value=row.dataset.userRow;
  document.getElementById('profile-password-uid').value=row.dataset.userRow;
  document.getElementById('profile-full-name').value=row.dataset.fullName;
  document.getElementById('profile-email').value=row.dataset.email;
  document.getElementById('profile-username').value=row.dataset.username;
  document.getElementById('profile-role').textContent=row.dataset.role.charAt(0).toUpperCase()+row.dataset.role.slice(1);
  document.getElementById('profile-status').textContent=row.dataset.status;
  document.getElementById('profile-created').textContent=row.dataset.created;
  const emailField=document.getElementById('profile-email');
  const usernameField=document.getElementById('profile-username');
  const nameField=document.getElementById('profile-full-name');
  nameField.readOnly=!canManage;
  emailField.readOnly=!canManage||isOwner;
  usernameField.readOnly=!canManage;
  const departmentSelect=document.getElementById('profile-department');
  departmentSelect.querySelectorAll('option[data-inactive="1"]').forEach(option=>{
    option.disabled=option.value!==row.dataset.department;
  });
  departmentSelect.value=row.dataset.department;
  const linkedDoctor=document.getElementById('profile-linked-doctor');
  linkedDoctor.value=row.dataset.linkedDoctor==='0'?'':row.dataset.linkedDoctor;
  const profileNurseRole=document.getElementById('profile-nurse-role');
  const canChangeNurseRole=canManage&&['nurse','dept_nurse'].includes(row.dataset.role);
  document.getElementById('profile-role-display').hidden=canChangeNurseRole;
  document.getElementById('profile-nurse-role-field').hidden=!canChangeNurseRole;
  profileNurseRole.disabled=!canChangeNurseRole;
  profileNurseRole.value=row.dataset.role;
  profileNurseRole.onchange=()=>setProfileDepartmentFields(profileNurseRole.value,canManage);
  setProfileDepartmentFields(row.dataset.role,canManage);
  document.getElementById('profile-save-button').hidden=!canManage;
  document.getElementById('user-profile-dialog-title').textContent=row.dataset.fullName;
  document.getElementById('user-profile-subtitle').textContent=row.dataset.email;
  const statusDetails=document.getElementById('profile-status-details');
  statusDetails.hidden=!canManage||row.dataset.userRow==='<?= (int)($_SESSION['uid']??0) ?>';
  statusDetails.open=false;
  document.getElementById('profile-status-summary').textContent=isActive?'Deactivate account':'Activate account';
  document.getElementById('profile-status-value').value=isActive?'0':'1';
  const statusButton=document.getElementById('profile-status-submit');
  statusButton.textContent=isActive?'Deactivate account':'Activate account';
  statusButton.className='btn '+(isActive?'b-red':'b-blue');
  const reasonField=document.getElementById('profile-deactivation-reason-field');
  const reasonInput=document.getElementById('profile-deactivation-reason');
  reasonField.hidden=!isActive;
  reasonInput.required=isActive;
  reasonInput.value='';
  const passwordDetails=document.getElementById('profile-password-details');
  passwordDetails.hidden=!canManage;
  passwordDetails.open=false;
  userProfileDialog.showModal();
}
function closeUserProfile(){userProfileDialog.close();}
userProfileDialog.addEventListener('click',(event)=>{
  if(event.target===userProfileDialog)closeUserProfile();
});
function confirmUserStatus(form,event){
  if(form.dataset.statusConfirmed==='1'){
    delete form.dataset.statusConfirmed;
    return true;
  }
  event.preventDefault();
  const isDeactivating=form.querySelector('input[name="is_active"]').value==='0';
  const reason=form.querySelector('[name="deactivation_reason"]');
  if(isDeactivating&&(!reason||!reason.value.trim())){
    window.showSnackbar('Enter a reason for deactivating this account.','warning');
    if(reason)reason.focus();
    return false;
  }
  pendingUserStatusForm=form;
  const userId=form.querySelector('[name="uid"]').value;
  const userRow=document.querySelector('[data-user-row="'+Number(userId)+'"]');
  const userName=userRow?userRow.dataset.fullName:'this account';
  document.getElementById('user-status-confirm-title').textContent=isDeactivating?'Deactivate account?':'Activate account?';
  document.getElementById('user-status-confirm-subtitle').textContent=userName;
  document.getElementById('user-status-confirm-message').textContent=isDeactivating
    ?'This user will lose access, but their account and records will be preserved. The deactivation reason will be recorded in the activity log.'
    :'This user will be able to access their account again.';
  const confirmButton=document.getElementById('user-status-confirm-button');
  confirmButton.textContent=isDeactivating?'Deactivate account':'Activate account';
  confirmButton.className='btn '+(isDeactivating?'b-red':'b-blue');
  userStatusConfirmDialog.showModal();
  return false;
}
function closeUserStatusConfirm(){
  pendingUserStatusForm=null;
  userStatusConfirmDialog.close();
}
document.getElementById('user-status-confirm-button').addEventListener('click',()=>{
  if(!pendingUserStatusForm)return;
  const form=pendingUserStatusForm;
  pendingUserStatusForm=null;
  userStatusConfirmDialog.close();
  form.dataset.statusConfirmed='1';
  form.requestSubmit();
});
userStatusConfirmDialog.addEventListener('click',(event)=>{
  if(event.target===userStatusConfirmDialog)closeUserStatusConfirm();
});
const newUserRole=document.getElementById('new_user_role');
const departmentField=document.getElementById('doctor_department_field');
const newUserDepartment=document.getElementById('new_user_department');
function filterLinkedDoctors(select,department){
  for(const option of select.options){
    option.disabled=option.hidden=Boolean(option.value)&&option.dataset.department!==department;
  }
  if(select.selectedIndex<0||select.options[select.selectedIndex].disabled)select.value='';
}
function setProfileDepartmentFields(role,canManage){
  const usesDepartment=['doctor','dept_nurse'].includes(role);
  const department=document.getElementById('profile-department');
  const linkedDoctor=document.getElementById('profile-linked-doctor');
  document.getElementById('profile-department-field').hidden=!usesDepartment;
  document.getElementById('profile-linked-doctor-field').hidden=role!=='dept_nurse';
  department.disabled=!canManage||!usesDepartment;
  department.required=canManage&&usesDepartment;
  linkedDoctor.disabled=!canManage||role!=='dept_nurse';
  filterLinkedDoctors(linkedDoctor,department.value);
}
function toggleDoctorDepartment(){
  const isDepartmentNurse=newUserRole.value==='dept_nurse';
  const usesDepartment=newUserRole.value==='doctor'||isDepartmentNurse;
  document.getElementById('linked-doctor-field').hidden=!isDepartmentNurse;
  const linkedDoctor=document.getElementById('linked-doctor');
  linkedDoctor.disabled=!isDepartmentNurse;
  filterLinkedDoctors(linkedDoctor,newUserDepartment.value);
  const permissions={
    nurse:'Register patients and submit triage assessments.',
    doctor:'Handle assigned cases, record diagnoses, approve prescriptions, and refer patients.',
    dept_nurse:'View department patient records, assign triaged patients, call patients for covered doctors, and print completed visit summaries.',
    admin:'Read hospital reports, patient records, and the staff directory.'
  };
  document.getElementById('new-user-permissions').textContent=permissions[newUserRole.value]||'';
  departmentField.style.display=usesDepartment?'block':'none';
  newUserDepartment.required=usesDepartment;
  newUserDepartment.disabled=!usesDepartment;
}
newUserRole.addEventListener('change',toggleDoctorDepartment);
newUserDepartment.addEventListener('change',toggleDoctorDepartment);
document.getElementById('profile-department').addEventListener('change',event=>{
  filterLinkedDoctors(document.getElementById('profile-linked-doctor'),event.target.value);
});
toggleDoctorDepartment();
<?php if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='add'&&$mtype!=='success'): ?>openAddUserDialog();<?php endif; ?>
</script>
<?php require_once 'includes/layout_bot.php'; ?>

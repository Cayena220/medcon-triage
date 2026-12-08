<?php
require_once 'includes/config.php';
requireReportsAccess();
$title='Staff Directory';
$search=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,100):'';
$roleFilter=in_array($_GET['role']??null,['doctor','nurse','dept_nurse'],true)?$_GET['role']:'';
$staff=db()->execute_query("SELECT u.full_name,u.email,u.role,u.department,u.is_active,u.approval_status,doctor.full_name AS assigned_doctor
    FROM users u LEFT JOIN users doctor ON doctor.id=u.department_nurse_doctor_id AND doctor.department=u.department
    WHERE u.role IN ('doctor','nurse','dept_nurse') AND (?='' OR u.role=?)
        AND (u.full_name LIKE ? OR u.email LIKE ?) ORDER BY u.role,u.full_name",
    [$roleFilter,$roleFilter,'%'.$search.'%','%'.$search.'%'])->fetch_all(MYSQLI_ASSOC);
require 'includes/layout_top.php';
?>
<header class="topbar"><div class="tb-l"><h2>Staff Directory</h2></div></header>
<main class="body"><section class="card">
  <div class="cb"><form class="audit-filters" method="get">
    <label>Find staff <input type="search" name="q" value="<?= clean($search) ?>" placeholder="Name or Gmail"></label>
    <label>Role <select name="role">
      <option value="">All roles</option>
      <?php foreach(['doctor'=>'Doctor','nurse'=>'Nurse','dept_nurse'=>'Department Nurse'] as $key=>$label): ?>
      <option value="<?= $key ?>" <?= $roleFilter===$key?'selected':'' ?>><?= $label ?></option>
      <?php endforeach; ?>
    </select></label><button class="btn b-blue">Filter</button>
  </form></div>
  <div class="table-scroll"><table class="tbl">
    <thead><tr><th>Name</th><th>Gmail</th><th>Role</th><th>Assignment</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach($staff as $user): ?>
    <tr><td><?= clean($user['full_name']) ?></td><td><?= clean($user['email']) ?></td>
      <td><?= $user['role']==='dept_nurse'?'Department Nurse':clean(ucfirst($user['role'])) ?></td>
      <td><?= clean(($user['department']?hospitalDepartmentName($user['department']):'—').($user['assigned_doctor']?' · '.$user['assigned_doctor']:'')) ?></td>
      <td><?= $user['is_active']?clean(ucfirst($user['approval_status'])):'Inactive' ?></td></tr>
    <?php endforeach; ?>
    <?php if(!$staff): ?><tr><td colspan="5">No staff match.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section></main>
<?php require 'includes/layout_bot.php'; ?>

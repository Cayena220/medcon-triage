<?php
require_once __DIR__.'/config.php';
$pg = basename($_SERVER['PHP_SELF'],'.php');
$rootPath = root();
$rl = role();
$doctorViewNav=($_GET['view']??'urgent')==='opd'?'opd':'urgent';
$sidebarDepartmentName='';
$sidebarDepartmentCode='';
if(isDoctor()){
    $doctorId=(int)($_SESSION['uid']??0);
    $departmentStmt=db()->prepare("SELECT department FROM users WHERE id=? AND role='doctor' LIMIT 1");
    if(!$departmentStmt)die('Unable to load Doctor department for sidebar: '.clean(db()->error));
    $departmentStmt->bind_param('i',$doctorId);
    if(!$departmentStmt->execute())die('Unable to load Doctor department for sidebar: '.clean($departmentStmt->error));
    $departmentRow=$departmentStmt->get_result()->fetch_assoc();
    $departmentStmt->close();
    $sidebarDepartmentCode=strtoupper(trim((string)($departmentRow['department']??'')));
    $sidebarDepartmentName=$sidebarDepartmentCode!==''?hospitalDepartmentName($sidebarDepartmentCode):'Department not assigned';
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= clean($title ?? 'MedCon') ?><?= isset($title) ? ' · MedCon' : '' ?></title>
<link rel="icon" type="image/jpeg" href="<?= $rootPath ?>assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/../assets/medcon-logo.jpg') ?>">
<link rel="stylesheet" href="<?= $rootPath ?>css/fonts.css?v=<?= filemtime(__DIR__.'/../css/fonts.css') ?>">
<link rel="stylesheet" href="<?= $rootPath ?>css/style.css?v=<?= filemtime(__DIR__.'/../css/style.css') ?>">
<script>
  (function(){
    try{if(localStorage.getItem('medcon-theme')!=='dark')document.documentElement.classList.add('light');}catch(e){}
  })();
</script>
</head>
<body>
<!-- SVG ICON SPRITE (invisible, referenced via <svg><use href="#i-xxx"></svg> — no visible icons unless explicitly used) -->
<svg width="0" height="0" style="position:absolute;visibility:hidden" aria-hidden="true">
  <defs>
    <symbol id="i-home" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9.5L12 3l9 6.5V20a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V9.5z"/></symbol>
    <symbol id="i-user" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-8 8-8s8 3.6 8 8"/></symbol>
    <symbol id="i-heart" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21s-7-4.35-9.5-8.5C.86 9.3 2.4 5 6.5 5c2.2 0 3.7 1.2 4.5 2.5.8-1.3 2.3-2.5 4.5-2.5 4.1 0 5.64 4.3 4 7.5C19 16.65 12 21 12 21z"/></symbol>
    <symbol id="i-lungs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v18"/><path d="M8 7c-2 0-5 2-5 6 0 3 2 5 4 5 1 0 2-1 2-2V7"/><path d="M16 7c2 0 5 2 5 6 0 3-2 5-4 5-1 0-2-1-2-2V7"/></symbol>
    <symbol id="i-search" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></symbol>
    <symbol id="i-file" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></symbol>
    <symbol id="i-plus" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></symbol>
    <symbol id="i-bell" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></symbol>
    <symbol id="i-logout" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></symbol>
    <symbol id="i-queue" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><circle cx="4" cy="6" r="1" fill="currentColor"/><circle cx="4" cy="12" r="1" fill="currentColor"/><circle cx="4" cy="18" r="1" fill="currentColor"/></symbol>
    <symbol id="i-chart" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></symbol>
    <symbol id="i-alert" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></symbol>
    <symbol id="i-shield" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></symbol>
    <symbol id="i-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></symbol>
    <symbol id="i-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></symbol>
    <symbol id="i-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A8.5 8.5 0 1 1 11.2 3 6.5 6.5 0 0 0 21 12.8z"/></symbol>
  </defs>
</svg>
<div class="wrap">
<aside class="sidebar">
  <div class="sb-logo">
    <img class="sb-brand-mark" src="<?= $rootPath ?>assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/../assets/medcon-logo.jpg') ?>" alt="Bago City Hospital logo">
    <div class="sb-brand-text">
      <div class="sn">MedCon</div>
      <div class="ss">Bago City Hospital</div>
    </div>
  </div>
  <nav class="sb-nav" aria-label="Main navigation">

    <?php if (isSuperAdmin()): ?>
    <div class="sb-sec">
      <a class="sb-a admin-color <?= $pg==='operations'?'on':'' ?>" href="<?= $rootPath ?>operations.php">Dashboard</a>
      <a class="sb-a admin-color <?= $pg==='manage_users'?'on':'' ?>" href="<?= $rootPath ?>manage_users.php">Manage Users</a>
      <a class="sb-a admin-color <?= $pg==='manage_departments'?'on':'' ?>" href="<?= $rootPath ?>manage_departments.php">Manage Departments</a>
      <a class="sb-a admin-color <?= $pg==='audit_log'?'on':'' ?>" href="<?= $rootPath ?>audit_log.php">Audit Log</a>
    </div>
    <?php elseif (isAdmin() || isChiefOfHospital()): ?>
    <div class="sb-sec">
      <a class="sb-a admin-color <?= $pg==='admin_dashboard'?'on':'' ?>" href="<?= $rootPath ?>admin_dashboard.php">Dashboard</a>
      <a class="sb-a admin-color <?= $pg==='all_records'?'on':'' ?>" href="<?= $rootPath ?>all_records.php">All Records</a>
      <a class="sb-a admin-color <?= $pg==='staff_directory'?'on':'' ?>" href="<?= $rootPath ?>staff_directory.php">Staff Directory</a>
      <a class="sb-a admin-color <?= $pg==='referral_records'?'on':'' ?>" href="<?= $rootPath ?>referral_records.php">Referrals</a>
      <a class="sb-a admin-color <?= $pg==='admin_analytics'?'on':'' ?>" href="<?= $rootPath ?>admin_analytics.php">Analytics</a>
    </div>
    <?php endif; ?>

    <?php if (isDepartmentNurse()): ?><div class="sb-sec">
      <a class="sb-a nurse-color <?= $pg==='department_nurse'?'on':'' ?>" href="<?= $rootPath ?>department_nurse.php">Department Queue</a>
      <a class="sb-a nurse-color <?= $pg==='all_records'?'on':'' ?>" href="<?= $rootPath ?>all_records.php">Patient Records</a>
    </div><?php endif; ?>

    <?php if (isNurse()): ?>
    <div class="sb-sec">
      <a class="sb-a nurse-color <?= ($pg==='nurse_dashboard'||($pg==='triage'&&isNurse()))?'on':'' ?>" href="<?= $rootPath . (isNurse()?'triage.php':'nurse_dashboard.php') ?>">Patient Information</a>
      <a class="sb-a nurse-color <?= $pg==='patient_queue'?'on':'' ?>" href="<?= $rootPath ?>patient_queue.php">Patient Queue</a>
      <a class="sb-a nurse-color <?= $pg==='patient_log'?'on':'' ?>" href="<?= $rootPath ?>patient_log.php">Patient Log</a>
      <a class="sb-a nurse-color <?= $pg==='patient_registry'?'on':'' ?>" href="<?= $rootPath ?>patient_registry.php">Patient Registry</a>
    </div>
    <?php endif; ?>

    <?php if (isDoctor()): ?>
    <div class="sb-sec">
      <a class="sb-a doc-color <?= $pg==='my_patients'?'on':'' ?>" href="<?= $rootPath ?>my_patients.php">Patients</a>
      <?php if(!isOutpatientDepartment($sidebarDepartmentCode)): ?>
      <a class="sb-a doc-color <?= $pg==='emergency_queue'?'on':'' ?>" href="<?= $rootPath ?>emergency_queue.php">Emergency Queue</a>
      <?php endif; ?>
      <?php if(!isEmergencyDepartment($sidebarDepartmentCode)): ?>
      <a class="sb-a doc-color <?= $pg==='doctor_dashboard'&&$doctorViewNav==='urgent'?'on':'' ?>" href="<?= $rootPath ?>doctor_dashboard.php?view=urgent">Urgent Queue</a>
      <a class="sb-a doc-color <?= $pg==='doctor_dashboard'&&$doctorViewNav==='opd'?'on':'' ?>" href="<?= $rootPath ?>doctor_dashboard.php?view=opd">Non-Urgent Queue</a>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </nav>
  <div class="sb-foot">
    <div class="sb-user-card" role="group" aria-label="Signed-in user and display settings">
      <div class="sb-user-details">
        <div class="un"><?= clean($_SESSION['name']??'User') ?></div>
        <div class="ur" style="color:<?= in_array($rl,['superadmin','chief','doctor'],true)?'var(--blue2)':(in_array($rl,['nurse','dept_nurse'],true)?'var(--green2)':'var(--orange2)') ?>">
          <?= $rl==='chief'?'Admin':($rl==='dept_nurse'?'Department Nurse':ucfirst($rl)) ?>
        </div>
        <?php if(isDoctor()): ?><div class="sb-department"><?= clean($sidebarDepartmentName) ?></div><?php endif; ?>
      </div>
      <button type="button" class="theme-toggle" id="themeToggle" aria-label="Switch to light mode" title="Switch to light mode" aria-pressed="false">
        <svg class="theme-icon theme-sun" aria-hidden="true"><use href="#i-sun"></use></svg>
        <svg class="theme-icon theme-moon" aria-hidden="true"><use href="#i-moon"></use></svg>
      </button>
    </div>
    <button type="button" class="sb-signout" id="signOutOpen" aria-haspopup="dialog" aria-controls="signOutDialog">
      <span>Sign out</span>
    </button>
  </div>
</aside>
<div class="signout-overlay" id="signOutDialog" role="alertdialog" aria-modal="true" aria-labelledby="signOutTitle" aria-describedby="signOutMessage" hidden>
  <div class="signout-dialog">
    <div class="signout-dialog-heading">
      <h2 id="signOutTitle">Sign out?</h2>
      <p id="signOutMessage">Are you sure you want to sign out of your account?</p>
    </div>
    <div class="signout-dialog-actions">
      <button type="button" class="btn b-ghost" id="signOutCancel">Cancel</button>
      <a class="btn b-red" href="<?= $rootPath ?>logout.php">Sign out</a>
    </div>
  </div>
</div>
<div class="main">

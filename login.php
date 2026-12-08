<?php
require_once 'includes/config.php';
if(loggedIn()&&!gmailAddressIsValid($_SESSION['email']??'')){
    $_SESSION=[];
    session_destroy();
    session_start();
}
if (loggedIn()) {
    if(isSuperAdmin())header('Location: operations.php');
    elseif(isChiefOfHospital())header('Location: admin_dashboard.php');
    elseif (isAdmin()) header('Location: admin_dashboard.php');
    elseif (isDoctor()) header('Location: my_patients.php');
    elseif(isDepartmentNurse()) header('Location: department_nurse.php');
    else header('Location: triage.php');
    exit;
}
$error = '';

// Rate limiting: max 5 attempts per 15 minutes
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateKey = 'login_attempts_' . $ip;
if (!isset($_SESSION[$rateKey])) $_SESSION[$rateKey] = ['count'=>0,'time'=>time()];
if (time() - $_SESSION[$rateKey]['time'] > 900) $_SESSION[$rateKey] = ['count'=>0,'time'=>time()];

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if ($_SESSION[$rateKey]['count'] >= 5) {
        $error = 'Too many login attempts. Please try again in 15 minutes.';
    } else {
        $u = strtolower(trim($_POST['email']??''));
        $p = $_POST['password']??'';
        $s = db()->prepare("SELECT id,full_name,email,password,role FROM users WHERE email=? AND is_active=1 AND approval_status='approved'");
        if(!$s){$error='Unable to check login details. Please try again later.';}
        else {
        $s->bind_param('s',$u); $s->execute();
        $row = $s->get_result()->fetch_assoc();
        if (gmailAddressIsValid($u) && $row && ($row['role']!=='superadmin'||strtolower($row['email'])===ADMIN_GMAIL) && password_verify($p,$row['password'])) {
            session_regenerate_id(true);
            $_SESSION['uid']  = $row['id'];
            $_SESSION['name'] = $row['full_name'];
            $_SESSION['role'] = $row['role'];
            $_SESSION['email'] = strtolower($row['email']);
            $_SESSION[$rateKey] = ['count'=>0,'time'=>time()]; // Reset on success
            
            writeAuditLog(db(),'login_success','users',(int)$row['id'],'User logged in successfully',(int)$row['id'],$ip);
            
            if($row['role']==='chief'&&strtolower($row['email'])===CHIEF_REPORTS_EMAIL)header('Location: admin_dashboard.php');
            elseif ($row['role']==='superadmin') header('Location: operations.php');
            elseif ($row['role']==='admin') header('Location: admin_dashboard.php');
            elseif ($row['role']==='doctor') header('Location: my_patients.php');
            elseif($row['role']==='dept_nurse') header('Location: department_nurse.php');
            else header('Location: triage.php');
            exit;
        }
        $_SESSION[$rateKey]['count']++;
        if(!$error) $error = 'Incorrect Gmail or password, or the account is awaiting approval. (' . (5-$_SESSION[$rateKey]['count']) . ' attempts remaining)';
        
        writeAuditLog(db(),'login_failed','users',0,"Failed login attempt for Gmail: $u",0,$ip);
        }
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>MedCon</title>
<link rel="icon" type="image/jpeg" href="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>">
<script>
  try{if(localStorage.getItem('medcon-theme')!=='dark')document.documentElement.classList.add('light');}catch(e){}
</script>
<link rel="stylesheet" href="css/fonts.css?v=<?= filemtime(__DIR__.'/css/fonts.css') ?>">
<link rel="stylesheet" href="css/style.css?v=<?= filemtime(__DIR__.'/css/style.css') ?>">
</head>
<body>
<div class="login-wrap">
<div class="login-box">
  <img class="login-logo" src="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>" alt="Bago City Hospital logo">
  <h1>MedCon</h1>
  <p class="sub">Bago City Hospital</p>

  <?php if ($error): ?><div class="err" role="alert"><?= clean($error) ?></div><?php endif; ?>

  <form method="POST">
    <div class="fg"><label for="login_email">Gmail address</label><input id="login_email" type="email" name="email" required autocomplete="username" pattern=".+@gmail\.com" placeholder="name@gmail.com"></div>
    <div class="fg">
      <label for="login_password">Password</label>
      <input id="login_password" type="password" name="password" required autocomplete="current-password">
    </div>
    <button type="submit" class="btn-login">Sign in</button>
  </form>
</div>
</div>
<script src="js/password-toggle.js?v=<?= filemtime(__DIR__.'/js/password-toggle.js') ?>"></script>
<script src="js/snackbar.js?v=<?= filemtime(__DIR__.'/js/snackbar.js') ?>"></script>
</body></html>

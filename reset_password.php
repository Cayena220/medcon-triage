<?php
// reset_password.php
// Authorized administrator only: reset passwords for managed accounts.

require_once 'includes/config.php';
requireSuperAdmin();
http_response_code(403);
exit('Super Admin access is view-only.');

$msg = ''; $mtype = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validateCSRFToken($_POST['csrf_token'] ?? '')) {
    http_response_code(400);
    $msg = 'Your security token has expired. Reload the page and try again.'; $mtype = 'e';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $newpass  = $_POST['new_password'] ?? '';
    $confirm  = $_POST['confirm'] ?? '';

    if (!$username || !$newpass) {
        $msg = 'Please fill in all fields.'; $mtype = 'e';
    } elseif ($newpass !== $confirm) {
        $msg = 'Passwords do not match.'; $mtype = 'e';
    } elseif (strlen($newpass) < 8) {
        $msg = 'Password must be at least 8 characters.'; $mtype = 'e';
    } else {
        $db = db();
        // Check if user exists
        $s = $db->prepare("SELECT id, full_name, role FROM users WHERE username = ?");
        $s->bind_param('s', $username);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();

        if (!$row) {
            $msg = "User '$username' not found. Check spelling."; $mtype = 'e';
        } else {
            $hash = password_hash($newpass, PASSWORD_DEFAULT);
            $u = $db->prepare("UPDATE users SET password = ? WHERE username = ?");
            $u->bind_param('ss', $hash, $username);
            if ($u->execute()) {
                $msg = "Password for <strong>{$row['full_name']}</strong> ({$row['role']}) updated successfully!"; $mtype = 's';
            } else {
                $msg = 'Update failed: ' . $u->error; $mtype = 'e';
            }
        }
    }
}

// List current users
$users = [];
try {
    $users = db()->query("SELECT id, full_name, username, role, is_active FROM users ORDER BY role, full_name")->fetch_all(MYSQLI_ASSOC);
} catch (Exception $e) {
    // DB not set up yet
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MedCon</title>
<link rel="icon" type="image/jpeg" href="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>">
<link rel="stylesheet" href="css/fonts.css?v=<?= filemtime(__DIR__.'/css/fonts.css') ?>">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: Inter, "Segoe UI", Roboto, Arial, sans-serif; background: #0f172a; color: #f1f5f9; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
.box { background: #1e293b; border: 1px solid #334155; border-radius: 14px; padding: 36px; width: 100%; max-width: 520px; }
.brand-logo { display: block; width: 76px; height: 76px; object-fit: contain; border-radius: 12px; margin: 0 auto 14px; }
.ico { font-size: 40px; margin-bottom: 10px; text-align: center; }
h1 { text-align: center; font-size: 20px; margin-bottom: 4px; }
.sub { text-align: center; color: #64748b; font-size: 13px; margin-bottom: 24px; }
.warn { background: rgba(217,119,6,.15); border: 1px solid #d97706; color: #fcd34d; border-radius: 8px; padding: 11px 14px; font-size: 13px; margin-bottom: 20px; line-height: 1.6; }
.users { background: #0f172a; border-radius: 8px; padding: 14px; margin-bottom: 22px; }
.users h3 { font-size: 12px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 10px; }
.user-row { display: flex; align-items: center; gap: 10px; padding: 7px 0; border-bottom: 1px solid #1e293b; font-size: 13px; }
.user-row:last-child { border: none; }
.role-badge { font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 20px; }
.nurse  { background: rgba(22,163,74,.2);  color: #86efac; }
.doctor { background: rgba(37,99,235,.16); color: var(--blue2); }
.admin  { background: rgba(217,119,6,.2);  color: #fcd34d; }
.active  { color: #86efac; font-size: 11px; }
.inactive { color: #ef4444; font-size: 11px; }
.divider { border: none; border-top: 1px solid #334155; margin: 20px 0; }
.fg { margin-bottom: 14px; }
label { display: block; font-size: 12px; font-weight: 600; color: #94a3b8; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 5px; }
input { width: 100%; padding: 10px 12px; background: #0f172a; border: 1px solid #334155; border-radius: 7px; color: #f1f5f9; font-size: 14px; outline: none; font-family: inherit; transition: border-color .2s; }
input:focus { border-color: #3b82f6; }
.btn { width: 100%; padding: 11px; background: #2563eb; color: #fff; border: none; border-radius: 8px; font-size: 15px; font-weight: 700; cursor: pointer; font-family: inherit; }
.btn:hover { background: #1d4ed8; }
.msg { padding: 10px 13px; border-radius: 7px; font-size: 13px; margin-bottom: 16px; }
.msg.s { background: rgba(22,163,74,.15); border: 1px solid #16a34a; color: #86efac; }
.msg.e { background: rgba(220,38,38,.15); border: 1px solid #dc2626; color: #fca5a5; }
.snackbar-region { position: fixed; right: 20px; bottom: 20px; z-index: 3000; display: grid; gap: 10px; width: min(420px,calc(100vw - 32px)); pointer-events: none; }
.snackbar { display: flex; align-items: flex-start; gap: 11px; padding: 13px 14px; border: 1px solid #334155; border-left: 4px solid #3b82f6; border-radius: 11px; background: #1e293b; color: #f1f5f9; box-shadow: 0 12px 32px rgba(0,0,0,.24); font-size: 14px; line-height: 1.45; pointer-events: auto; animation: snackbar-in .18s ease-out; }
.snackbar.success { border-left-color: #22c55e; }
.snackbar.warning { border-left-color: #f59e0b; }
.snackbar.error { border-left-color: #ef4444; }
.snackbar-icon { display: grid; place-items: center; flex: none; width: 22px; height: 22px; border-radius: 50%; background: rgba(59,130,246,.16); color: #3b82f6; font-weight: 800; }
.snackbar.success .snackbar-icon { background: rgba(34,197,94,.16); color: #22c55e; }
.snackbar.warning .snackbar-icon { background: rgba(245,158,11,.16); color: #f59e0b; }
.snackbar.error .snackbar-icon { background: rgba(239,68,68,.16); color: #ef4444; }
.snackbar-message { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.snackbar-close { flex: none; border: 0; background: transparent; color: #94a3b8; font: inherit; font-size: 20px; line-height: 1; cursor: pointer; padding: 0 2px; }
.snackbar-close:hover { color: #f1f5f9; }
.snackbar.is-hiding { opacity: 0; transform: translateY(8px); transition: opacity .18s,transform .18s; }
@keyframes snackbar-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
@media (prefers-reduced-motion: reduce) { .snackbar { animation: none; } .snackbar.is-hiding { transition: none; } }
.links { display: flex; gap: 10px; margin-top: 18px; }
.link-btn { flex: 1; text-align: center; padding: 9px; border-radius: 7px; text-decoration: none; font-size: 13px; font-weight: 600; border: 1px solid #334155; color: #94a3b8; }
.link-btn:hover { border-color: #3b82f6; color: #3b82f6; }
</style>
</head>
<body>
<div class="box">
  <img class="brand-logo" src="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>" alt="Bago City Hospital logo">
  <h1>Password Reset Tool</h1>
  <div class="sub">iOPD Triage System — Bago City Hospital</div>

  <div class="warn">
    <strong>Administrator only:</strong> This password reset tool requires the authorized administrator account.
  </div>

  <?php if ($users): ?>
  <div class="users">
    <h3>Current User Accounts</h3>
    <?php foreach ($users as $u): ?>
    <div class="user-row">
      <span style="color: #f1f5f9; font-weight: 600; min-width: 140px;"><?= htmlspecialchars($u['full_name']) ?></span>
      <code style="color: #94a3b8; font-size: 12px; flex: 1;"><?= htmlspecialchars($u['username']) ?></code>
      <span class="role-badge <?= $u['role'] ?>"><?= ucfirst($u['role']) ?></span>
      <span class="<?= $u['is_active'] ? 'active' : 'inactive' ?>"><?= $u['is_active'] ? '● Active' : '○ Inactive' ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php else: ?>
  <div class="msg e">Cannot connect to database. Please run <a href="install.php" style="color:#fca5a5">install.php</a> first.</div>
  <?php endif; ?>

  <hr class="divider">
  <h2 style="font-size: 15px; margin-bottom: 16px;">Reset a Password</h2>

  <?php if ($msg): ?>
  <div class="msg <?= $mtype ?>" data-snackbar="<?= clean($mtype) ?>"><?= $msg ?></div>
  <?php endif; ?>

  <form method="POST">
    <?= csrfField() ?>
    <div class="fg">
      <label>Username (from table above)</label>
      <input name="username" required placeholder="e.g. nurse1, doctor1, admin" autocomplete="off"
             value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">
    </div>
    <div class="fg">
      <label>New Password</label>
      <input type="password" name="new_password" required minlength="8" placeholder="Minimum 8 characters" autocomplete="new-password">
    </div>
    <div class="fg">
      <label>Confirm Password</label>
      <input type="password" name="confirm" required placeholder="Type password again" autocomplete="new-password">
    </div>
    <button type="submit" class="btn">Reset Password</button>
  </form>

  <div class="links">
    <a href="login.php"  class="link-btn">→ Go to Login</a>
  </div>
</div>
<script src="js/password-toggle.js?v=<?= filemtime(__DIR__.'/js/password-toggle.js') ?>"></script>
<script src="js/snackbar.js?v=<?= filemtime(__DIR__.'/js/snackbar.js') ?>"></script>
</body>
</html>

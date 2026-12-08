<?php
require_once 'includes/config.php';
if(!isSuperAdmin()){
    http_response_code(403);
    exit('Only Super Admin may view the Audit Log.');
}
requireSuperAdmin();
$title = 'Audit Log';
$db = db();

$search = trim((string)($_GET['q'] ?? ''));
$userFilter = trim((string)($_GET['user'] ?? ''));
$actionFilter = trim((string)($_GET['action'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit=20;
$offset = ($page - 1) * $limit;
$filterError = '';
$validDate = static function ($value) {
    if ($value === '') return true;
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
};
if (!$validDate($from) || !$validDate($to)) {
    $filterError = 'Enter valid start and end dates.';
    $from = '';
    $to = '';
} elseif ($from !== '' && $to !== '' && $from > $to) {
    $filterError = 'The start date must be on or before the end date.';
    $from = '';
    $to = '';
}

// Clinical activity remains visible without its record identifiers or free-text details.
$managementEvent = "a.table_name IN ('users','custom_departments')";
$visibleDetails = "CASE WHEN $managementEvent THEN a.details ELSE NULL END";
$where = ['1=1'];
$types = '';
$params = [];
if ($search !== '') {
    $where[] = "(a.action LIKE ? OR ($visibleDetails) LIKE ? OR a.table_name LIKE ? OR a.actor_name LIKE ? OR u.full_name LIKE ? OR u.role LIKE ?)";
    $term = '%'.$search.'%';
    array_push($params, $term, $term, $term, $term, $term, $term);
    $types .= 'ssssss';
}
if ($userFilter !== '' && ctype_digit($userFilter)) {
    $where[] = 'a.user_id = ?';
    $params[] = (int)$userFilter;
    $types .= 'i';
} elseif ($userFilter === '-1') {
    $where[] = '(a.user_id IS NULL OR (a.user_id <> 0 AND u.id IS NULL))';
}
if ($actionFilter !== '') {
    $where[] = 'a.action = ?';
    $params[] = $actionFilter;
    $types .= 's';
}
if ($from !== '') {
    $where[] = 'a.created_at >= ?';
    $params[] = $from.' 00:00:00';
    $types .= 's';
}
if ($to !== '') {
    $where[] = 'a.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $to;
    $types .= 's';
}
$whereSql = implode(' AND ', $where);

$usersResult = $db->query("SELECT id, full_name, role FROM users ORDER BY full_name");
if (!$usersResult) die('Unable to load audit-log user filters: '.clean($db->error));
$users = $usersResult->fetch_all(MYSQLI_ASSOC);
$actionsResult = $db->query("SELECT DISTINCT action FROM audit_log WHERE action <> '' ORDER BY action");
if (!$actionsResult) die('Unable to load audit-log action filters: '.clean($db->error));
$actions = $actionsResult->fetch_all(MYSQLI_ASSOC);

$count = 0;
$countStmt = $db->prepare("SELECT COUNT(*) AS total FROM audit_log a LEFT JOIN users u ON u.id=a.user_id WHERE $whereSql");
if (!$countStmt) die('Unable to prepare audit-log count: '.clean($db->error));
if ($types !== '') $countStmt->bind_param($types, ...$params);
if (!$countStmt->execute()) die('Unable to count audit-log records: '.clean($countStmt->error));
$count = (int)$countStmt->get_result()->fetch_assoc()['total'];
$countStmt->close();
$totalPages = max(1, (int)ceil($count / $limit));
$page = min($page, $totalPages);
$offset = ($page - 1) * $limit;

$stmt = $db->prepare("SELECT a.id,a.user_id,a.actor_name,a.action,a.table_name,CASE WHEN $managementEvent THEN a.record_id ELSE 0 END AS record_id,
    $visibleDetails AS details,a.ip_address,a.created_at,
    u.full_name,u.role
    FROM audit_log a LEFT JOIN users u ON u.id=a.user_id
    WHERE $whereSql ORDER BY a.created_at DESC,a.id DESC LIMIT $limit OFFSET $offset");
if (!$stmt) die('Unable to prepare audit-log entries: '.clean($db->error));
if ($types !== '') $stmt->bind_param($types, ...$params);
if (!$stmt->execute()) die('Unable to load audit-log entries: '.clean($stmt->error));
$entries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$queryValues = ['q'=>$search,'user'=>$userFilter,'action'=>$actionFilter,'from'=>$from,'to'=>$to];
require_once 'includes/layout_top.php';
?>
<div class="topbar">
  <div class="tb-l"><h2>Audit Log</h2></div>
  <div class="tb-r"><span><?= number_format($count) ?> recorded activities</span></div>
</div>
<div class="body">
  <?php if ($filterError): ?><div class="alert danger" data-snackbar="error"><?= clean($filterError) ?></div><?php endif; ?>
  <div class="card">
    <div class="cb">
      <form method="GET" class="audit-filters">
        <input type="search" name="q" value="<?= clean($search) ?>" placeholder="Search user or activity">
        <select name="user" aria-label="Filter by user">
          <option value="">All users</option>
          <?php foreach ($users as $user): ?>
            <option value="<?= (int)$user['id'] ?>" <?= $userFilter === (string)$user['id'] ? 'selected' : '' ?>><?= clean($user['full_name']) ?></option>
          <?php endforeach; ?>
          <option value="0" <?= $userFilter === '0' ? 'selected' : '' ?>>Failed login / unknown</option>
          <option value="-1" <?= $userFilter === '-1' ? 'selected' : '' ?>>System / deleted user</option>
        </select>
        <select name="action" aria-label="Filter by action">
          <option value="">All actions</option>
          <?php foreach ($actions as $item): ?>
            <option value="<?= clean($item['action']) ?>" <?= $actionFilter === $item['action'] ? 'selected' : '' ?>><?= clean(str_replace('_', ' ', $item['action'])) ?></option>
          <?php endforeach; ?>
        </select>
        <label>From <input type="date" name="from" value="<?= clean($from) ?>"></label>
        <label>To <input type="date" name="to" value="<?= clean($to) ?>"></label>
        <button class="btn b-blue" type="submit">Filter</button>
        <a class="btn b-ghost" href="audit_log.php">Reset</a>
      </form>
    </div>
  </div>
  <div class="card">
    <div class="audit-table-wrap">
      <table class="tbl">
        <thead><tr><th>Date / Time</th><th>User</th><th>Action</th><th>Details</th><th>Record</th></tr></thead>
        <tbody>
          <?php if (!$entries): ?>
            <tr><td colspan="5" class="audit-empty">No activity matches these filters.</td></tr>
          <?php else: foreach ($entries as $entry):
              $userName = trim((string)($entry['actor_name']??'')) ?: ($entry['full_name'] ?: ((int)$entry['user_id'] === 0 ? 'Unknown login' : 'System / deleted user'));
          ?>
            <tr>
              <td><?= clean(date('M d, Y H:i:s', strtotime($entry['created_at']))) ?></td>
              <td><strong><?= clean($userName) ?></strong><?php if ($entry['role']): ?><small class="audit-role"><?= clean(ucfirst($entry['role'])) ?></small><?php endif; ?></td>
              <td><span class="audit-action"><?= clean(str_replace('_', ' ', $entry['action'])) ?></span></td>
              <td class="audit-details"><?= nl2br(clean($entry['details'] ?? '')) ?></td>
              <td><?= clean($entry['table_name']) ?><?= (int)$entry['record_id'] ? ' #'.(int)$entry['record_id'] : '' ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php if ($totalPages > 1): ?>
    <nav class="audit-pagination" aria-label="Audit log pages">
      <?php if ($page > 1):
          $pageUrl = 'audit_log.php?'.http_build_query($queryValues + ['page'=>$page - 1]);
      ?>
        <a href="<?= clean($pageUrl) ?>" aria-label="Previous page">Previous</a>
      <?php endif; ?>
      <?php
        $firstPage = max(1, $page - 2);
        $lastPage = min($totalPages, $page + 2);
        if ($firstPage > 1):
          $pageUrl = 'audit_log.php?'.http_build_query($queryValues + ['page'=>1]);
      ?>
        <a href="<?= clean($pageUrl) ?>">1</a>
        <?php if ($firstPage > 2): ?><span aria-hidden="true">…</span><?php endif; ?>
      <?php endif; ?>
      <?php for ($pageNumber = $firstPage; $pageNumber <= $lastPage; $pageNumber++):
          $pageUrl = 'audit_log.php?'.http_build_query($queryValues + ['page'=>$pageNumber]);
      ?>
        <a href="<?= clean($pageUrl) ?>" class="<?= $pageNumber === $page ? 'current' : '' ?>"><?= $pageNumber ?></a>
      <?php endfor; ?>
      <?php if ($lastPage < $totalPages):
          if ($lastPage < $totalPages - 1):
      ?>
        <span aria-hidden="true">…</span>
      <?php endif;
          $pageUrl = 'audit_log.php?'.http_build_query($queryValues + ['page'=>$totalPages]);
      ?>
        <a href="<?= clean($pageUrl) ?>"><?= $totalPages ?></a>
      <?php endif; ?>
      <?php if ($page < $totalPages):
          $pageUrl = 'audit_log.php?'.http_build_query($queryValues + ['page'=>$page + 1]);
      ?>
        <a href="<?= clean($pageUrl) ?>" aria-label="Next page">Next</a>
      <?php endif; ?>
    </nav>
  <?php endif; ?>
</div>
<?php require_once 'includes/layout_bot.php'; ?>

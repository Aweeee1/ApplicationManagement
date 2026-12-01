<?php
require __DIR__ . '/../auth/session.php';
require_admin();
$pdo = db();
$q = trim($_GET['q'] ?? '');
$action = trim($_GET['action'] ?? '');
$where = []; $params = [];
if ($q !== '') { $where[] = '(user_name LIKE ? OR details LIKE ? OR ip LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
if ($action !== '') { $where[] = 'action = ?'; $params[] = $action; }
$w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$per = 25;
$cnt = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_audit_logs' . $w); $cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$p = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
$st = $pdo->prepare('SELECT * FROM dbo.apptrack_audit_logs' . $w . ' ORDER BY id DESC OFFSET ' . (($p - 1) * $per) . ' ROWS FETCH NEXT ' . $per . ' ROWS ONLY');
$st->execute($params);
$logs = $st->fetchAll();
$actions = $pdo->query('SELECT DISTINCT action FROM dbo.apptrack_audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$qs = fn(int $n) => url('pages/audit-logs.php?' . http_build_query(['q' => $q, 'action' => $action, 'p' => $n]));
$title = 'Audit logs';
$bodyClass = 'admin-page';
$logIcon = function (string $a): string {
    $a = strtolower($a);
    if (str_contains($a, 'fail')) return 'shield-exclamation';
    if (str_contains($a, 'login') || str_contains($a, 'sign')) return 'box-arrow-in-right';
    if (str_contains($a, 'logout')) return 'box-arrow-right';
    if (str_contains($a, 'delete') || str_contains($a, 'remove')) return 'trash3';
    if (str_contains($a, 'creat') || str_contains($a, 'add') || str_contains($a, 'regist')) return 'plus-circle';
    if (str_contains($a, 'updat') || str_contains($a, 'edit') || str_contains($a, 'status')) return 'pencil-square';
    return 'activity';
};
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
  <div class="hero-text"><span class="hero-date">Administration</span><h1>Audit logs</h1><p><?= $total ?> <?= $total === 1 ? 'entry' : 'entries' ?><?= ($q !== '' || $action !== '') ? ' match your filters' : ' recorded' ?></p></div>
</header>

<form class="toolbar anim-up" style="--i:1" method="get">
  <div class="search"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search user, details or IP" aria-label="Search logs"></div>
  <select class="form-select" name="action" aria-label="Action"><option value="">All actions</option>
    <?php foreach ($actions as $a): ?><option <?= $a === $action ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?></select>
  <div class="tb-actions"><button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button><a class="btn btn-outline-secondary" href="<?= url('pages/audit-logs.php') ?>">Reset</a></div>
</form>

<section class="panel anim-up" style="--i:2"><div class="table-responsive">
<table class="table table-hover align-middle dtable compact">
  <thead><tr><th>Time</th><th>User</th><th>Action</th><th class="d-none d-md-table-cell">Details</th><th class="d-none d-lg-table-cell">IP</th></tr></thead>
  <tbody>
  <?php foreach ($logs as $l): $ts = strtotime($l['created_at']); ?>
    <tr><td class="num"><?= e(date('j M Y', $ts)) ?><small><?= e(date('g:i:s a', $ts)) ?></small></td><td class="fw-semibold"><?= e($l['user_name']) ?></td>
      <td><span class="log-ico"><i class="bi bi-<?= $logIcon($l['action']) ?>"></i></span><a class="log-act" href="<?= url('pages/audit-logs.php?action=' . urlencode($l['action'])) ?>"><?= e($l['action']) ?></a><small class="d-md-none"><?= e($l['details']) ?></small></td>
      <td class="d-none d-md-table-cell"><?= e($l['details']) ?></td><td class="d-none d-lg-table-cell num small text-body-secondary"><?= e($l['ip']) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$logs): ?><tr><td colspan="5"><div class="empty-state"><i class="bi bi-clipboard-data"></i><h2>No log entries</h2><p>Nothing matches these filters.</p></div></td></tr><?php endif; ?>
  </tbody>
</table></div></section>

<?php if ($pages > 1): ?>
<nav aria-label="Pages"><ul class="pagination justify-content-center flex-wrap mb-0">
  <li class="page-item <?= $p <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= $qs($p - 1) ?>"><i class="bi bi-chevron-left"></i> Previous</a></li>
  <li class="page-item disabled"><span class="page-link">Page <?= $p ?> of <?= $pages ?></span></li>
  <li class="page-item <?= $p >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= $qs($p + 1) ?>">Next <i class="bi bi-chevron-right"></i></a></li>
</ul></nav>
<?php endif; ?>

</div>
<?php include __DIR__ . '/../components/footer.php'; ?>
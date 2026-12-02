<?php
require __DIR__ . '/../auth/session.php';
require_login();
$pdo = db();
$counts = array_fill_keys(STATUSES, 0);
foreach ($pdo->query('SELECT status, COUNT(*) c FROM dbo.apptrack_applications GROUP BY status') as $r) $counts[$r['status']] = (int)$r['c'];
$total = array_sum($counts);
$fromWeb = (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_applications WHERE source='public'")->fetchColumn();
$recent = $pdo->query('SELECT id, applicant_name, email, phone, position, status, notes, source, cv_file, cv_name, self_updated_at, secret_expires_at, created_by, created_at, updated_at FROM dbo.apptrack_applications ORDER BY created_at DESC, id DESC OFFSET 0 ROWS FETCH NEXT 8 ROWS ONLY')->fetchAll();
if (is_admin()) {
    $userCount = (int)$pdo->query('SELECT COUNT(*) FROM dbo.apptrack_users')->fetchColumn();
    $pending = (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_users WHERE status='pending'")->fetchColumn();
    $logs = $pdo->query('SELECT * FROM dbo.apptrack_audit_logs ORDER BY id DESC OFFSET 0 ROWS FETCH NEXT 8 ROWS ONLY')->fetchAll();
}
$prev = $pdo->prepare("SELECT created_at FROM dbo.apptrack_audit_logs WHERE user_id = ? AND action = 'Login' ORDER BY id DESC OFFSET 1 ROWS FETCH NEXT 1 ROWS ONLY");
$prev->execute([$_SESSION['user']['id']]);
$lastLogin = $prev->fetchColumn();
$fails = 0;
if ($lastLogin) { $f = $pdo->prepare("SELECT COUNT(*) FROM dbo.apptrack_audit_logs WHERE user_id = ? AND action = 'Failed login' AND created_at > ?"); $f->execute([$_SESSION['user']['id'], $lastLogin]); $fails = (int)$f->fetchColumn(); }
$byPos = [];
foreach ($pdo->query('SELECT position, COUNT(*) c FROM dbo.apptrack_applications GROUP BY position ORDER BY c DESC, position OFFSET 0 ROWS FETCH NEXT 6 ROWS ONLY') as $r) $byPos[$r['position']] = (int)$r['c'];
$maxPos = $byPos ? max($byPos) : 0;
$tiles = 7 + (is_admin() ? 1 : 0);
$cols = is_admin() ? 3 : 2;
$title = 'Dashboard';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<?php
$first = explode(' ', $_SESSION['user']['name'])[0];
$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$ic = ['Pending' => 'hourglass-split', 'Reviewing' => 'search', 'Interview' => 'chat-dots', 'Approved' => 'check2-circle', 'Rejected' => 'x-circle'];
$actIcon = function (string $a): string {
    $a = strtolower($a);
    if (str_contains($a, 'fail')) return 'shield-exclamation';
    if (str_contains($a, 'login') || str_contains($a, 'sign')) return 'box-arrow-in-right';
    if (str_contains($a, 'delete') || str_contains($a, 'remove')) return 'trash3';
    if (str_contains($a, 'creat') || str_contains($a, 'add') || str_contains($a, 'regist')) return 'plus-circle';
    if (str_contains($a, 'updat') || str_contains($a, 'edit') || str_contains($a, 'status')) return 'pencil-square';
    if (str_contains($a, 'approv')) return 'check2-circle';
    return 'activity';
};
$ini = fn(string $n): string => strtoupper(mb_substr(trim($n) ?: '?', 0, 1));
$tiles = 7 + (is_admin() ? 1 : 0);
?>
<div class="dash">

<?php if (is_admin() && $pending): ?>
<div class="dash-alert warn flash-in" role="status"><i class="bi bi-person-exclamation"></i><span><strong><?= $pending ?> <?= $pending === 1 ? 'person is' : 'people are' ?> waiting for account approval.</strong></span><a class="dash-btn dark" href="<?= url('pages/users.php?status=pending') ?>">Review now</a></div>
<?php endif; ?>
<?php if ($fails): ?><div class="dash-alert warn flash-in" role="status"><i class="bi bi-shield-exclamation"></i><span><strong><?= $fails ?> wrong password <?= $fails === 1 ? 'try was' : 'tries were' ?> made on your account</strong> since you last signed in. If that was not you, ask an administrator to reset your password.</span></div><?php endif; ?>

<header class="hero-card anim-up">
  <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
  <div class="hero-text">
    <span class="hero-date"><i class="bi bi-calendar3"></i> <?= e(date('l, j F Y')) ?></span>
    <h1><?= $greet ?>, <?= e($first) ?></h1>
    <p><?php if ($total): ?>You have <strong><?= $counts['Pending'] ?></strong> pending and <strong><?= $counts['Interview'] ?></strong> at interview stage out of <strong><?= $total ?></strong> applications.<?php else: ?>No applications yet. Add one, or share your public page.<?php endif; ?><?php if ($lastLogin): ?> <span class="hero-last"><i class="bi bi-clock-history"></i> Last signed in <?= e(date('j M Y, g:i a', strtotime($lastLogin))) ?></span><?php endif; ?></p>
  </div>
  <a class="dash-btn primary" href="<?= url('pages/applications.php?new=1') ?>"><i class="bi bi-plus-lg"></i> New application</a>
</header>

<section class="kpi-strip" style="--tiles:<?= $tiles ?>" aria-label="Totals">
  <a class="kpi total anim-up" style="--i:0" href="<?= url('pages/applications.php') ?>"><span class="kpi-ico"><i class="bi bi-inboxes"></i></span><span class="kpi-num" data-count="<?= $total ?>"><?= $total ?></span><span class="kpi-label">All applications</span></a>
  <?php $k = 0; foreach ($counts as $s => $n): $k++; ?>
    <a class="kpi st-<?= strtolower($s) ?> anim-up" style="--i:<?= $k ?>" href="<?= url('pages/applications.php?status=' . urlencode($s)) ?>"><span class="kpi-ico"><i class="bi bi-<?= $ic[$s] ?? 'circle' ?>"></i></span><span class="kpi-num" data-count="<?= $n ?>"><?= $n ?></span><span class="kpi-label"><?= e($s) ?></span></a>
  <?php endforeach; ?>
  <a class="kpi st-web anim-up" style="--i:6" href="<?= url('pages/applications.php?source=public') ?>"><span class="kpi-ico"><i class="bi bi-globe2"></i></span><span class="kpi-num" data-count="<?= $fromWeb ?>"><?= $fromWeb ?></span><span class="kpi-label">From public page</span></a>
  <?php if (is_admin()): ?>
    <a class="kpi st-users anim-up" style="--i:7" href="<?= url('pages/users.php') ?>"><span class="kpi-ico"><i class="bi bi-people"></i></span><span class="kpi-num" data-count="<?= $userCount ?>"><?= $userCount ?></span><span class="kpi-label">System users</span></a>
  <?php endif; ?>
</section>

<div class="dash-grid cols-<?= is_admin() ? 3 : 2 ?>">
  <div class="dash-col">
    <section class="panel anim-up" style="--i:8">
      <div class="panel-head"><h2>Pipeline</h2><span class="panel-hint">select a row to filter</span></div>
      <div class="panel-body">
        <?php if ($total): ?>
        <div class="pipe-stack" role="img" aria-label="Share of applications by status">
          <?php foreach ($counts as $s => $n): if (!$n) continue; ?><span class="seg st-<?= strtolower($s) ?>" style="flex:<?= $n ?>" title="<?= e($s) ?>: <?= $n ?>"></span><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php foreach ($counts as $s => $n): $pct = $total ? round($n / $total * 100) : 0; ?>
          <a class="bar-row st-<?= strtolower($s) ?>" href="<?= url('pages/applications.php?status=' . urlencode($s)) ?>">
            <span class="bar-name"><span class="dot"></span><?= e($s) ?></span>
            <span class="bar"><span class="bar-fill" style="width:<?= $pct ?>%"></span></span>
            <span class="bar-val"><?= $n ?></span><span class="bar-pct"><?= $pct ?>%</span>
          </a>
        <?php endforeach; ?>
        <?php if (!$total): ?><p class="empty">No applications yet. Add one, or share your public page, to see the pipeline fill up.</p><?php endif; ?>
      </div>
    </section>
    <section class="panel grow anim-up" style="--i:9">
      <div class="panel-head"><h2>By position</h2><a href="<?= url('pages/applications.php') ?>">View all</a></div>
      <div class="panel-body">
        <?php $r = 0; foreach ($byPos as $pos => $n): $r++; $w = $maxPos ? round($n / $maxPos * 100) : 0; ?>
          <a class="bar-row pos" href="<?= url('pages/applications.php?position=' . urlencode($pos)) ?>">
            <span class="bar-name"><span class="rank"><?= $r ?></span><span class="clip"><?= e($pos) ?></span></span>
            <span class="bar"><span class="bar-fill" style="width:<?= $w ?>%"></span></span>
            <span class="bar-val"><?= $n ?></span>
          </a>
        <?php endforeach; ?>
        <?php if (!$byPos): ?><p class="empty">Positions will appear here once applications arrive.</p><?php endif; ?>
      </div>
    </section>
  </div>

  <section class="panel list-panel anim-up" style="--i:10">
    <div class="panel-head"><h2>Latest applications</h2><a href="<?= url('pages/applications.php') ?>">View all</a></div>
    <div class="rows">
      <?php foreach ($recent as $r): ?>
        <a class="row-item" href="<?= url('pages/applications.php?open=' . $r['id']) ?>">
          <span class="av st-<?= strtolower($r['status']) ?>"><?= e($ini($r['applicant_name'])) ?></span>
          <span class="row-main"><span class="row-title clip"><?= e($r['applicant_name']) ?></span><small class="clip"><?= e($r['position']) ?> · <?= e(date('j M', strtotime($r['created_at']))) ?></small></span>
          <?= badge($r['status']) ?>
        </a>
      <?php endforeach; ?>
      <?php if (!$recent): ?><p class="empty pad">Nothing here yet.</p><?php endif; ?>
    </div>
  </section>

  <?php if (is_admin()): ?>
  <section class="panel list-panel anim-up" style="--i:11">
    <div class="panel-head"><h2>Recent activity</h2><a href="<?= url('pages/audit-logs.php') ?>">View all logs</a></div>
    <div class="rows">
      <?php foreach ($logs as $l): ?>
        <a class="row-item" href="<?= url('pages/audit-logs.php?action=' . urlencode($l['action'])) ?>">
          <span class="av act"><i class="bi bi-<?= $actIcon($l['action']) ?>"></i></span>
          <span class="row-main"><span class="row-title clip"><?= e($l['user_name']) ?> <span class="muted">· <?= e($l['action']) ?></span></span><small class="clip"><?= e($l['details']) ?></small></span>
          <small class="row-time"><?= e(date('j M, g:i a', strtotime($l['created_at']))) ?></small>
        </a>
      <?php endforeach; ?>
      <?php if (!$logs): ?><p class="empty pad">No activity yet.</p><?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>

</div>
<?php include __DIR__ . '/../components/footer.php'; ?>
<?php
// Administrator notifications: new applications and applicant updates.
// (The notify_admins() function that creates them lives in services/notifications.php.)
require __DIR__ . '/../auth/session.php';
require_admin();

$pdo = db();
$uid = (int)$_SESSION['user']['id'];
$show = ($_GET['show'] ?? '') === 'unread' ? 'unread' : 'all';
$self = url('pages/notifications.php');

// ---- Mark as read (POST, then redirect back so a refresh does not repeat it) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('danger', 'Your session expired. Please try again.');
        redirect($self);
    }

    if (($_POST['do'] ?? '') === 'read_all') {
        $pdo->prepare('UPDATE dbo.apptrack_notifications SET is_read = 1, read_at = GETDATE() WHERE user_id = ? AND is_read = 0')
            ->execute([$uid]);
        flash('success', 'All notifications marked as read.');
    } elseif (($_POST['do'] ?? '') === 'read_one') {
        $pdo->prepare('UPDATE dbo.apptrack_notifications SET is_read = 1, read_at = GETDATE() WHERE id = ? AND user_id = ? AND is_read = 0')
            ->execute([(int)($_POST['id'] ?? 0), $uid]);
    }
    redirect($self . ($show === 'unread' ? '?show=unread' : ''));
}

// ---- Counts and the current page of notifications ----
$cnt = $pdo->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END), 0) AS unread FROM dbo.apptrack_notifications WHERE user_id = ?');
$cnt->execute([$uid]);
$counts = $cnt->fetch();
$totalAll = (int)$counts['total'];
$unread = (int)$counts['unread'];
$total = $show === 'unread' ? $unread : $totalAll;

$per = 15;
$pages = max(1, (int)ceil($total / $per));
$p = min(max(1, (int)($_GET['p'] ?? 1)), $pages);

$st = $pdo->prepare('SELECT n.id, n.application_id, n.type, n.title, n.message, n.is_read, n.created_at, a.applicant_name
                     FROM dbo.apptrack_notifications n
                     LEFT JOIN dbo.apptrack_applications a ON a.id = n.application_id
                     WHERE n.user_id = ?' . ($show === 'unread' ? ' AND n.is_read = 0' : '') . '
                     ORDER BY n.id DESC OFFSET ' . (($p - 1) * $per) . ' ROWS FETCH NEXT ' . $per . ' ROWS ONLY');
$st->execute([$uid]);
$items = $st->fetchAll();

$qs = fn(int $n) => url('pages/notifications.php?' . http_build_query(['show' => $show === 'unread' ? 'unread' : null, 'p' => $n]));
$icon = fn(string $t) => $t === 'applicant_updated' ? 'pencil-square' : 'person-plus';
$tag = fn(string $t) => $t === 'applicant_updated' ? 'Updated' : 'New';

// "5 minutes ago", "3 hours ago", or a date for anything older than a week.
$when = function ($ts): string {
    $t = strtotime((string)$ts);
    if (!$t) return '';
    $s = max(0, time() - $t);
    if ($s < 60) return 'just now';
    if ($s < 3600) { $m = intdiv($s, 60); return $m . ($m === 1 ? ' minute ago' : ' minutes ago'); }
    if ($s < 86400) { $h = intdiv($s, 3600); return $h . ($h === 1 ? ' hour ago' : ' hours ago'); }
    if ($s < 604800) { $d = intdiv($s, 86400); return $d . ($d === 1 ? ' day ago' : ' days ago'); }
    return date('j M Y, g:i a', $t);
};

$title = 'Notifications';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
  <div class="hero-text">
    <span class="hero-date">Administration</span>
    <h1>Notifications</h1>
    <p><?= $unread ?> unread &middot; <?= $totalAll ?> in total</p>
  </div>
  <?php if ($unread > 0): ?>
  <form method="post" class="ms-auto position-relative">
    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
    <input type="hidden" name="do" value="read_all">
    <button class="btn btn-primary dash-btn" type="submit"><i class="bi bi-check2-all"></i> Mark all as read</button>
  </form>
  <?php endif; ?>
</header>

<div class="toolbar anim-up" style="--i:1">
  <div class="btn-group" role="group" aria-label="Filter notifications">
    <a class="btn btn-outline-primary <?= $show === 'all' ? 'active' : '' ?>" href="<?= e($self) ?>">All</a>
    <a class="btn btn-outline-primary <?= $show === 'unread' ? 'active' : '' ?>" href="<?= e($self . '?show=unread') ?>">Unread<?= $unread ? ' (' . $unread . ')' : '' ?></a>
  </div>
</div>

<section class="panel anim-up" style="--i:2">
  <div class="rows flow">
  <?php foreach ($items as $n): $isNew = !(int)$n['is_read']; ?>
    <div class="row-item notif <?= $isNew ? 'unread' : '' ?>">
      <span class="av act" aria-hidden="true"><i class="bi bi-<?= $icon($n['type']) ?>"></i></span>
      <div class="notif-body">
        <div class="notif-head">
          <strong><?= e($n['title']) ?></strong>
          <span class="badge text-bg-<?= $n['type'] === 'applicant_updated' ? 'info' : 'success' ?>"><?= $tag($n['type']) ?></span>
          <?php if ($isNew): ?><span class="badge text-bg-warning">Unread</span><?php endif; ?>
        </div>
        <p class="notif-msg"><?= e($n['message']) ?></p>
        <div class="notif-meta">
          <span><i class="bi bi-clock" aria-hidden="true"></i> <?= e($when($n['created_at'])) ?></span>
          <?php if (!empty($n['applicant_name'])): ?>
          <a href="<?= e(url('pages/applications.php?q=' . urlencode($n['applicant_name']))) ?>"><i class="bi bi-journal-text" aria-hidden="true"></i> View application</a>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($isNew): ?>
      <form method="post" class="notif-side">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="do" value="read_one">
        <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
        <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-check2"></i> Mark read</button>
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <?php if (!$items): ?>
    <div class="empty-state">
      <i class="bi bi-bell" aria-hidden="true"></i>
      <h2><?= $show === 'unread' ? 'You are all caught up' : 'No notifications yet' ?></h2>
      <p><?= $show === 'unread' ? 'There is nothing unread.' : 'You will see new applications and applicant updates here.' ?></p>
    </div>
  <?php endif; ?>
  </div>
</section>

<?php if ($pages > 1): ?>
<nav aria-label="Pages"><ul class="pagination justify-content-center flex-wrap mb-0">
  <li class="page-item <?= $p <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($qs($p - 1)) ?>"><i class="bi bi-chevron-left"></i> Previous</a></li>
  <li class="page-item disabled"><span class="page-link">Page <?= $p ?> of <?= $pages ?></span></li>
  <li class="page-item <?= $p >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($qs($p + 1)) ?>">Next <i class="bi bi-chevron-right"></i></a></li>
</ul></nav>
<?php endif; ?>

</div>
<?php include __DIR__ . '/../components/footer.php'; ?>

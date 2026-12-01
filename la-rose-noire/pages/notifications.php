<?php
require __DIR__ . '/../auth/session.php';

require_admin();

$pdo = db();

$userId = (int)$_SESSION['user']['id'];

// Handle notification actions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!csrf_ok()) {

        flash(
            'danger',
            'Your session expired. Please try again.'
        );

        redirect(url('pages/notifications.php'));

    }

    $action = $_POST['action'] ?? '';

    // Mark one notification as read.
    if ($action === 'mark_read') {

        $id = (int)($_POST['notification_id'] ?? 0);

        $stmt = $pdo->prepare("
            UPDATE notifications

            SET
                is_read = 1,
                read_at = NOW()

            WHERE id = ?
            AND user_id = ?
        ");

        $stmt->execute([$id, $userId]);

        $applicationId = (int)($_POST['application_id'] ?? 0);

        // Open the corresponding application.
        if ($applicationId > 0) {

            redirect(
                url('pages/applications.php?open=' . $applicationId)
            );

        }

        redirect(url('pages/notifications.php'));

    }

    // Mark all notifications as read.
    if ($action === 'mark_all') {

        $stmt = $pdo->prepare("
            UPDATE notifications

            SET
                is_read = 1,
                read_at = NOW()

            WHERE user_id = ?
            AND is_read = 0
        ");

        $stmt->execute([$userId]);

        flash(
            'success',
            'All notifications have been marked as read.'
        );

        redirect(url('pages/notifications.php'));

    }

}

// Retrieve administrator notifications.
$stmt = $pdo->prepare("
    SELECT
        n.*,
        a.applicant_name,
        a.position

    FROM notifications n

    LEFT JOIN applications a
        ON a.id = n.application_id

    WHERE n.user_id = ?

    ORDER BY
        n.created_at DESC,
        n.id DESC

    LIMIT 200
");

$stmt->execute([$userId]);

$notifications = $stmt->fetchAll();

// Calculate unread notifications.
$unread = 0;

foreach ($notifications as $notification) {

    if (!(int)$notification['is_read']) {
        $unread++;
    }

}

$title = 'Notifications';
$bodyClass = 'admin-page';
$newApps = 0;
foreach ($notifications as $nn) if ($nn['type'] === 'new_application') $newApps++;
$updates = count($notifications) - $newApps;

include __DIR__ . '/../components/header.php';

?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
  <div class="hero-text"><span class="hero-date">Administration</span><h1>Notifications</h1><p>Stay updated on new applications and changes submitted by applicants.</p></div>
  <?php if ($unread > 0): ?>
  <div class="hero-actions"><form method="post"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="mark_all"><button type="submit" class="btn btn-outline-primary"><i class="bi bi-check2-all"></i> Mark all as read</button></form></div>
  <?php endif; ?>
</header>

<section class="kpi-strip" style="--tiles:4" aria-label="Summary">
  <div class="kpi static anim-up" style="--i:0"><span class="kpi-ico"><i class="bi bi-bell"></i></span><span class="kpi-num"><?= count($notifications) ?></span><span class="kpi-label">Recent notifications</span></div>
  <div class="kpi static st-rejected anim-up" style="--i:1"><span class="kpi-ico"><i class="bi bi-envelope-exclamation"></i></span><span class="kpi-num"><?= $unread ?></span><span class="kpi-label">Unread</span></div>
  <div class="kpi static st-approved anim-up" style="--i:2"><span class="kpi-ico"><i class="bi bi-person-plus"></i></span><span class="kpi-num"><?= $newApps ?></span><span class="kpi-label">New applications</span></div>
  <div class="kpi static st-reviewing anim-up" style="--i:3"><span class="kpi-ico"><i class="bi bi-person-lines-fill"></i></span><span class="kpi-num"><?= $updates ?></span><span class="kpi-label">Applicant updates</span></div>
</section>

<section class="panel anim-up" style="--i:4">
  <div class="panel-head"><h2>Inbox</h2><span class="panel-hint">Latest 200 notifications</span></div>
  <div class="rows flow">
    <?php foreach ($notifications as $nt):
        $isUnread = !(int)$nt['is_read'];
        $isNew = $nt['type'] === 'new_application';
    ?>
      <div class="row-item notif <?= $isUnread ? 'unread' : '' ?>">
        <span class="av <?= $isNew ? 'st-approved' : 'st-reviewing' ?>"><i class="bi bi-<?= $isNew ? 'person-plus' : 'person-lines-fill' ?>" aria-hidden="true"></i></span>
        <div class="notif-body">
          <div class="notif-head"><strong><?= e($nt['title']) ?></strong>
            <span class="badge <?= $isNew ? 'text-bg-success' : 'text-bg-primary' ?>"><?= $isNew ? 'New application' : 'Application updated' ?></span>
            <span class="badge <?= $isUnread ? 'text-bg-danger' : 'text-bg-secondary' ?>"><?= $isUnread ? 'Unread' : 'Read' ?></span></div>
          <p class="notif-msg"><?= e($nt['message']) ?></p>
          <div class="notif-meta">
            <?php if (!empty($nt['applicant_name'])): ?><span><i class="bi bi-person"></i> <?= e($nt['applicant_name']) ?></span><span><i class="bi bi-briefcase"></i> <?= e($nt['position']) ?></span><?php endif; ?>
            <span><i class="bi bi-clock"></i> <?= e(date('F j, Y \a\t g:i A', strtotime($nt['created_at']))) ?></span>
          </div>
        </div>
        <div class="notif-side">
          <?php if (!empty($nt['application_id'])): ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="mark_read"><input type="hidden" name="notification_id" value="<?= (int)$nt['id'] ?>"><input type="hidden" name="application_id" value="<?= (int)$nt['application_id'] ?>"><button type="submit" class="btn btn-sm btn-outline-primary">View application <i class="bi bi-arrow-right"></i></button></form>
          <?php elseif ($isUnread): ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="mark_read"><input type="hidden" name="notification_id" value="<?= (int)$nt['id'] ?>"><button type="submit" class="btn btn-sm btn-outline-secondary">Mark read</button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <?php if (empty($notifications)): ?><div class="empty-state"><i class="bi bi-bell-slash"></i><h2>No notifications yet</h2><p>New applications and applicant updates will appear here.</p></div><?php endif; ?>
  </div>
</section>

</div>
<?php include __DIR__ . '/../components/footer.php'; ?>
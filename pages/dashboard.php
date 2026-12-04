<?php
require __DIR__ . '/../auth/session.php';
require_login();
require_once __DIR__ . '/../services/tracking.php';
require_once __DIR__ . '/../services/owners.php';
$pdo = db();
$counts = array_fill_keys(STATUSES, 0);
foreach ($pdo->query('SELECT status, COUNT(*) c FROM dbo.apptrack_applications' . rb_where('application') . ' GROUP BY status') as $r) $counts[$r['status']] = (int)$r['c'];
$total = array_sum($counts);
$recent = $pdo->query('SELECT id, applicant_name, email, phone, position, status, notes, source, cv_file, cv_name, self_updated_at, secret_expires_at, created_by, created_at, updated_at FROM dbo.apptrack_applications' . rb_where('application') . ' ORDER BY created_at DESC, id DESC OFFSET 0 ROWS FETCH NEXT 8 ROWS ONLY')->fetchAll();
if (can('users.manage')) {
    $pending = (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_users WHERE status='pending'" . rb_and('user'))->fetchColumn();
    $logs = $pdo->query('SELECT * FROM dbo.apptrack_audit_logs ORDER BY id DESC OFFSET 0 ROWS FETCH NEXT 8 ROWS ONLY')->fetchAll();
}
$prev = $pdo->prepare("SELECT created_at FROM dbo.apptrack_audit_logs WHERE user_id = ? AND action = 'Login' ORDER BY id DESC OFFSET 1 ROWS FETCH NEXT 1 ROWS ONLY");
$prev->execute([$_SESSION['user']['id']]);
$lastLogin = $prev->fetchColumn();
$fails = 0;
if ($lastLogin) { $f = $pdo->prepare("SELECT COUNT(*) FROM dbo.apptrack_audit_logs WHERE user_id = ? AND action = 'Failed login' AND created_at > ?"); $f->execute([$_SESSION['user']['id'], $lastLogin]); $fails = (int)$f->fetchColumn(); }
$byPos = [];
foreach ($pdo->query('SELECT position, COUNT(*) c FROM dbo.apptrack_applications' . rb_where('application') . ' GROUP BY position ORDER BY c DESC, position OFFSET 0 ROWS FETCH NEXT 6 ROWS ONLY') as $r) $byPos[$r['position']] = (int)$r['c'];
$maxPos = $byPos ? max($byPos) : 0;
$upcoming = [];   // the signed-in person's own next interviews (where they are the interviewer)
if (tbl_ready('apptrack_interviews')) {
    $ivSt = $pdo->prepare("SELECT TOP 5 i.scheduled_at, i.duration_minutes, i.mode, i.location_or_link, a.id, a.applicant_name, a.position FROM dbo.apptrack_interviews i JOIN dbo.apptrack_applications a ON a.id = i.application_id WHERE i.[status] = 'scheduled' AND i.interviewer_id = ? AND i.scheduled_at >= DATEADD(HOUR, -1, SYSDATETIME())" . rb_and('application', 'a') . ' ORDER BY i.scheduled_at');
    $ivSt->execute([(int)$_SESSION['user']['id']]);
    $upcoming = $ivSt->fetchAll();
}
// Needs your attention: things that are waiting on someone. Each one links to the matching list.
$staleDays = 3;
$attention = [];
$stale = (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_applications WHERE [status] = 'Pending' AND created_at < DATEADD(DAY, -$staleDays, SYSDATETIME())" . rb_and('application'))->fetchColumn();
if ($stale) $attention[] = ['hourglass-split', 'wait', $stale, $stale === 1 ? "application has waited more than $staleDays days for a first look" : "applications have waited more than $staleDays days for a first look",
    url('pages/applications.php?status=Pending&to=' . date('Y-m-d', strtotime("-$staleDays days"))), 'Review'];
if (tbl_ready('apptrack_interviews')) {
    $noResult = (int)$pdo->query("SELECT COUNT(DISTINCT i.application_id) FROM dbo.apptrack_interviews i JOIN dbo.apptrack_applications a ON a.id = i.application_id WHERE i.[status] = 'scheduled' AND DATEADD(MINUTE, i.duration_minutes, i.scheduled_at) < SYSDATETIME()" . rb_and('application', 'a'))->fetchColumn();
    if ($noResult) $attention[] = ['calendar-x', 'stop', $noResult, $noResult === 1 ? 'interview has passed with no result recorded' : 'interviews have passed with no result recorded',
        url('pages/applications.php?iv=past'), 'Record results'];
}
if (owner_ready()) {
    $unowned = (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_applications WHERE assigned_to IS NULL AND [status] NOT IN ('Accepted', 'Rejected', 'Withdrawn')" . rb_and('application'))->fetchColumn();
    if ($unowned) $attention[] = ['person-dash', 'info', $unowned, $unowned === 1 ? 'open application has no one in charge' : 'open applications have no one in charge',
        url('pages/applications.php?owner=none'), 'Assign'];
}
$title = 'Dashboard';
$bodyClass = 'admin-page';
$extraCss = ['styles/dashboard.css'];   // this page's layout; colours follow each user's Customize settings
include __DIR__ . '/../components/header.php';

$first = explode(' ', $_SESSION['user']['name'])[0];
$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
// Icon for each kind of audit entry in Recent activity.
$actIcon = function (string $a): string {
    $a = strtolower($a);
    if (str_contains($a, 'fail') || str_contains($a, 'block')) return 'shield-exclamation';
    if (str_contains($a, 'login') || str_contains($a, 'sign')) return 'box-arrow-in-right';
    if (str_contains($a, 'logout')) return 'box-arrow-right';
    if (str_contains($a, 'restor')) return 'arrow-counterclockwise';
    if (str_contains($a, 'delete') || str_contains($a, 'remove') || str_contains($a, 'purge') || str_contains($a, 'emptied')) return 'trash3';
    if (str_contains($a, 'creat') || str_contains($a, 'add') || str_contains($a, 'regist') || str_contains($a, 'upload')) return 'plus-circle';
    if (str_contains($a, 'updat') || str_contains($a, 'edit') || str_contains($a, 'status')) return 'pencil-square';
    if (str_contains($a, 'approv')) return 'check2-circle';
    if (str_contains($a, 'previewed') || str_contains($a, 'download') || str_contains($a, 'export')) return 'file-earmark-arrow-down';
    return 'activity';
};
$ini = fn(string $n): string => strtoupper(mb_substr(trim($n) ?: '?', 0, 1));

// The hiring stages in order, then the decisions (which need HR Supervisor or above).
$decisions = ['Shortlisted', 'Accepted', 'Rejected'];
if (withdraw_ready()) $decisions[] = 'Withdrawn';   // the applicant pulled out (shown with the outcomes)
$inProgress = array_values(array_diff(STATUSES, $decisions, ['Withdrawn']));
$stage = function (string $s) use ($counts, $total): string {
    $n = $counts[$s] ?? 0;
    $pct = $total ? round($n / $total * 100) : 0;
    return '<a class="db-stage st-' . status_slug($s) . ($n === 0 ? ' is-zero' : '') . '" href="' . e(url('pages/applications.php?status=' . urlencode($s))) . '">'
        . '<span class="db-stage-num">' . $n . '</span>'
        . '<span class="db-stage-name"><span class="dot" aria-hidden="true"></span>' . e($s) . '</span>'
        . '<span class="db-stage-pct">' . ($total ? $pct . '% of all' : '&nbsp;') . '</span></a>';
};
?>
<div class="db">

<?php if (can('users.manage') && $pending): ?>
<div class="dash-alert warn" role="status"><i class="bi bi-person-exclamation" aria-hidden="true"></i><span><strong><?= $pending ?> <?= $pending === 1 ? 'person is' : 'people are' ?> waiting for account approval.</strong></span><a class="dash-btn dark" href="<?= url('pages/users.php?status=pending') ?>">Review now</a></div>
<?php endif; ?>
<?php if ($fails): ?><div class="dash-alert warn" role="status"><i class="bi bi-shield-exclamation" aria-hidden="true"></i><span><strong><?= $fails ?> wrong password <?= $fails === 1 ? 'try was' : 'tries were' ?> made on your account</strong> since you last signed in. If that was not you, ask an administrator to reset your password.</span></div><?php endif; ?>

<!-- Greeting and the one main action -->
<header class="db-head">
  <div>
    <p class="db-date"><?= e(date('l, j F Y')) ?></p>
    <h1 class="db-title"><?= $greet ?>, <?= e($first) ?></h1>
    <p class="db-summary">
      <?php if ($total): ?>
        <strong><?= $counts['Pending'] ?></strong> pending and <strong><?= $counts['Scheduled for Interview'] ?></strong> scheduled for interview, out of <?= $total ?> <?= $total === 1 ? 'application' : 'applications' ?>.
      <?php else: ?>
        No applications yet. Add one, or share the careers page.
      <?php endif; ?>
      <?php if ($lastLogin): ?><span class="db-last">Last signed in <?= e(fmt_datetime($lastLogin)) ?></span><?php endif; ?>
    </p>
  </div>
  <a class="btn btn-primary db-new" href="<?= url('pages/applications.php?new=1') ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> New application</a>
</header>

<!-- Needs your attention: only shown when something is waiting -->
<?php if ($attention): ?>
<section class="db-card db-attn" aria-labelledby="attnTitle">
  <div class="db-card-head"><h2 id="attnTitle"><i class="bi bi-flag" aria-hidden="true"></i> Needs your attention</h2></div>
  <ul class="db-attn-list">
    <?php foreach ($attention as [$ic, $tone, $n, $text, $href, $act]): ?>
      <li><a class="db-attn-row tone-<?= $tone ?>" href="<?= e($href) ?>">
        <span class="db-attn-ico" aria-hidden="true"><i class="bi bi-<?= $ic ?>"></i></span>
        <span class="db-attn-text"><strong><?= $n ?></strong> <?= e($text) ?></span>
        <span class="db-attn-act"><?= e($act) ?> <i class="bi bi-chevron-right" aria-hidden="true"></i></span>
      </a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php else: ?>
<p class="db-allclear"><i class="bi bi-check2-circle" aria-hidden="true"></i> Nothing is waiting on anyone right now.</p>
<?php endif; ?>


<!-- Every status once, in hiring order. Select a stage to open those applications. -->
<section class="db-card db-stages" aria-labelledby="stagesTitle">
  <div class="db-card-head">
    <h2 id="stagesTitle">Applications by stage</h2>
    <a href="<?= url('pages/applications.php') ?>">View all <?= $total ?></a>
  </div>

  <?php if ($total): ?>
  <div class="db-share" role="img" aria-label="Share of applications in each stage">
    <?php foreach ($counts as $s => $n): if (!$n) continue; ?><span class="st-<?= status_slug($s) ?>" style="flex:<?= $n ?>" title="<?= e($s) ?>: <?= $n ?>"></span><?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="db-stage-groups">
    <div class="db-stage-group">
      <h3>In progress</h3>
      <div class="db-stage-row" style="--n:<?= count($inProgress) ?>"><?php foreach ($inProgress as $s) echo $stage($s); ?></div>
    </div>
    <div class="db-stage-group">
      <h3><?= withdraw_ready() ? 'Decisions and withdrawals' : 'Decisions' ?></h3>
      <div class="db-stage-row" style="--n:<?= count($decisions) ?>"><?php foreach ($decisions as $s) echo $stage($s); ?></div>
    </div>
  </div>
</section>

<div class="db-grid <?= can('users.manage') ? 'with-activity' : '' ?>">

  <!-- Newest applications -->
  <section class="db-card" aria-labelledby="latestTitle">
    <div class="db-card-head"><h2 id="latestTitle">Latest applications</h2><a href="<?= url('pages/applications.php') ?>">View all</a></div>
    <ul class="db-list">
      <?php foreach ($recent as $r): ?>
        <li><a class="db-row" href="<?= url('pages/applications.php?open=' . $r['id']) ?>">
          <span class="av st-<?= status_slug($r['status']) ?>" aria-hidden="true"><?= e($ini($r['applicant_name'])) ?></span>
          <span class="db-row-main"><span class="db-row-title"><?= e($r['applicant_name']) ?></span><small><?= e($r['position']) ?></small></span>
          <span class="db-row-side"><?= badge($r['status']) ?><small><?= e(fmt_date($r['created_at'])) ?></small></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
    <?php if (!$recent): ?><p class="db-empty">New applications will appear here.</p><?php endif; ?>
  </section>

  <div class="db-col">
    <!-- Next interviews -->
    <section class="db-card" aria-labelledby="ivTitle">
      <div class="db-card-head"><h2 id="ivTitle">Your upcoming interviews</h2><a href="<?= url('pages/calendar.php?who=me') ?>">My calendar</a></div>
      <?php if ($upcoming): ?>
        <ul class="db-list">
          <?php foreach ($upcoming as $u): $ts = strtotime($u['scheduled_at']); $today = date('Y-m-d', $ts) === date('Y-m-d'); ?>
            <li><a class="db-row" href="<?= url('pages/applications.php?open=' . $u['id']) ?>">
              <span class="db-when<?= $today ? ' today' : '' ?>" aria-hidden="true"><b><?= e(date('j', $ts)) ?></b><?= e(date('M', $ts)) ?></span>
              <span class="db-row-main">
                <span class="db-row-title"><?= e($u['applicant_name']) ?></span>
                <small><?= e($u['position']) ?></small>
                <small><?= $today ? 'Today' : e(date('l', $ts)) ?>, <?= e(fmt_time($ts)) ?>, <?= e(strtolower(INTERVIEW_MODES[$u['mode']] ?? '')) ?><?= $u['location_or_link'] && !preg_match('#^https?://#i', $u['location_or_link']) ? ', ' . e($u['location_or_link']) : '' ?></small>
              </span>
            </a></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="db-empty">You have no interviews coming up. They appear here when you are chosen as the interviewer. <a href="<?= url('pages/calendar.php') ?>">See everyone's interviews</a></p>
      <?php endif; ?>
    </section>

    <!-- Which roles get the most applications -->
    <section class="db-card" aria-labelledby="posTitle">
      <div class="db-card-head"><h2 id="posTitle">Applications by role</h2><a href="<?= url('pages/jobs.php') ?>">Jobs</a></div>
      <?php if ($byPos): ?>
        <ul class="db-list db-roles">
          <?php foreach ($byPos as $pos => $n): $w = $maxPos ? round($n / $maxPos * 100) : 0; ?>
            <li><a class="db-role" href="<?= url('pages/applications.php?position=' . urlencode($pos)) ?>">
              <span class="db-role-name"><?= e($pos) ?></span>
              <span class="db-role-num"><?= $n ?></span>
              <span class="db-role-bar" aria-hidden="true"><span style="width:<?= $w ?>%"></span></span>
            </a></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="db-empty">Roles will appear here once applications arrive.</p>
      <?php endif; ?>
    </section>
  </div>

  <?php if (can('users.manage')): ?>
  <!-- What people did in the system -->
  <section class="db-card" aria-labelledby="actTitle">
    <div class="db-card-head"><h2 id="actTitle">Recent activity</h2><a href="<?= url('pages/audit-logs.php') ?>">Audit logs</a></div>
    <ul class="db-list">
      <?php foreach ($logs as $l): ?>
        <li><a class="db-row" href="<?= url('pages/audit-logs.php?action=' . urlencode($l['action'])) ?>">
          <span class="db-act" aria-hidden="true"><i class="bi bi-<?= $actIcon($l['action']) ?>"></i></span>
          <span class="db-row-main">
            <span class="db-row-title"><?= e($l['action']) ?></span>
            <small><?= e($l['user_name']) ?><?= $l['details'] !== '' && $l['details'] !== null ? ': ' . e($l['details']) : '' ?></small>
          </span>
          <small class="db-time"><?= e(fmt_datetime($l['created_at'])) ?></small>
        </a></li>
      <?php endforeach; ?>
    </ul>
    <?php if (!$logs): ?><p class="db-empty">Sign-ins and changes will appear here.</p><?php endif; ?>
  </section>
  <?php endif; ?>

</div>
</div>
<?php include __DIR__ . '/../components/footer.php'; ?>

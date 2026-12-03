<?php
// Analytics: how many applications arrive, where they come from, how far they get, and how long hiring takes.
// Everything is worked out from the applications, their status history and the interviews, for the chosen period.
// Applications in the Archive are left out. Without the status history table (connection/features_update.sql)
// the stage and timing figures fall back to each application's current status.
require __DIR__ . '/../auth/session.php';
require_perm('analytics.view');
require_once __DIR__ . '/../services/tracking.php';
$pdo = db();

// ---- Period ----
$ranges = ['30' => 'Last 30 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'all' => 'All time'];
$range = isset($ranges[$_GET['range'] ?? '']) ? (string)$_GET['range'] : '90';
$days = $range === 'all' ? null : (int)$range;
$since = $days ? (new DateTime('today'))->modify('-' . ($days - 1) . ' days') : null;
$sinceSql = $since ? $since->format('Y-m-d 00:00:00') : null;

// ---- Applications received in the period ----
$st = $pdo->prepare('SELECT id, status, source, position, created_at FROM dbo.apptrack_applications WHERE 1 = 1' . rb_and('application')
    . ($sinceSql ? ' AND created_at >= ?' : '') . ' ORDER BY created_at');
$st->execute($sinceSql ? [$sinceSql] : []);
$apps = [];
foreach ($st->fetchAll() as $r) {
    $apps[(int)$r['id']] = ['status' => $r['status'], 'source' => $r['source'], 'position' => $r['position'], 'created' => strtotime($r['created_at']),
                            'seen' => [$r['status'] => true], 'firstMove' => null, 'accepted' => null];
}
$totalApps = count($apps);

// ---- Their status history: which stages each one reached, and when ----
$hasHistory = tbl_ready('apptrack_status_history');
if ($hasHistory && $totalApps) {
    $st = $pdo->prepare('SELECT h.application_id, h.to_status, h.changed_at FROM dbo.apptrack_status_history h JOIN dbo.apptrack_applications a ON a.id = h.application_id WHERE 1 = 1'
        . rb_and('application', 'a') . ($sinceSql ? ' AND a.created_at >= ?' : '') . ' ORDER BY h.changed_at, h.id');
    $st->execute($sinceSql ? [$sinceSql] : []);
    foreach ($st->fetchAll() as $h) {
        $id = (int)$h['application_id'];
        if (!isset($apps[$id])) continue;
        $t = strtotime($h['changed_at']);
        $apps[$id]['seen'][$h['to_status']] = true;
        if ($h['to_status'] !== 'Pending' && $apps[$id]['firstMove'] === null) $apps[$id]['firstMove'] = $t;
        if ($h['to_status'] === 'Accepted' && $apps[$id]['accepted'] === null) $apps[$id]['accepted'] = $t;
    }
}

$reached = function (array $statuses) use ($apps): int {
    $c = 0;
    foreach ($apps as $a) if (array_intersect_key($a['seen'], array_flip($statuses))) $c++;
    return $c;
};
$median = function (array $v): ?float {
    if (!$v) return null;
    sort($v); $m = intdiv(count($v), 2);
    return count($v) % 2 ? $v[$m] : ($v[$m - 1] + $v[$m]) / 2;
};
$daysText = fn(?float $d): string => $d === null ? '—' : ($d < 1 ? 'Under 1' : (string)round($d));

// ---- Headline numbers ----
$accepted = 0; $rejected = 0; $withdrawn = 0; $fromWeb = 0; $hire = []; $review = [];
foreach ($apps as $a) {
    if ($a['status'] === 'Accepted') $accepted++;
    if ($a['status'] === 'Rejected') $rejected++;
    if ($a['status'] === 'Withdrawn') $withdrawn++;
    if ($a['source'] === 'public') $fromWeb++;
    if ($a['accepted']) $hire[] = ($a['accepted'] - $a['created']) / 86400;
    if ($a['firstMove']) $review[] = ($a['firstMove'] - $a['created']) / 86400;
}
$open = $totalApps - $accepted - $rejected - $withdrawn;
$hireMedian = $median($hire);
$reviewMedian = $median($review);
$pct = fn(int $part, int $whole): int => $whole ? (int)round($part / $whole * 100) : 0;

// ---- How far applications got ----
$stages = [
    ['Received', $totalApps, 'Every application in this period'],
    ['Reviewed', $reached(['Reviewed', 'Scheduled for Interview', 'Interviewed', 'Shortlisted', 'Accepted']), 'Looked at by the team'],
    ['Interview scheduled', $reached(['Scheduled for Interview', 'Interviewed']), 'Booked for an interview'],
    ['Interviewed', $reached(['Interviewed']), 'Interview took place'],
    ['Accepted', $reached(['Accepted']), 'Offered the role'],
];

// ---- Applications received over time: weekly up to 90 days, monthly beyond ----
$byMonth = !$days || $days > 90;
$buckets = [];
$start = $since ? clone $since : ($totalApps ? (new DateTime('@' . min(array_column($apps, 'created'))))->setTimezone(new DateTimeZone(date_default_timezone_get())) : new DateTime('today'));
$cur = $byMonth ? (clone $start)->modify('first day of this month')->setTime(0, 0) : (clone $start)->modify('monday this week')->setTime(0, 0);
$end = new DateTime('today');
while ($cur <= $end) {
    $buckets[$cur->format('Y-m-d')] = ['from' => clone $cur, 'n' => 0];
    $cur->modify($byMonth ? '+1 month' : '+1 week');
}
foreach ($apps as $a) {
    $d = (new DateTime('@' . $a['created']))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $key = $byMonth ? $d->format('Y-m-01') : (clone $d)->modify('monday this week')->format('Y-m-d');
    if (isset($buckets[$key])) $buckets[$key]['n']++;
}
$maxBucket = max(1, ...array_column($buckets, 'n'));
$scaleTop = max(1, (int)ceil($maxBucket / ($maxBucket > 10 ? 5 : 1)) * ($maxBucket > 10 ? 5 : 1));   // a round number for the top line
$labelEvery = max(1, (int)ceil(count($buckets) / 8));   // about 8 dates under the chart, so they never collide

// ---- By role ----
$roles = [];
foreach ($apps as $a) {
    $p = $a['position'] ?: 'No role';
    $roles[$p] ??= ['n' => 0, 'iv' => 0, 'acc' => 0];
    $roles[$p]['n']++;
    if (isset($a['seen']['Interviewed'])) $roles[$p]['iv']++;
    if (isset($a['seen']['Accepted'])) $roles[$p]['acc']++;
}
uasort($roles, fn($x, $y) => $y['n'] <=> $x['n']);
$maxRole = $roles ? max(array_column($roles, 'n')) : 1;

// ---- Interviews ----
$iv = ['upcoming' => 0, 'completed' => 0, 'cancelled' => 0, 'no_show' => 0];
$hasInterviews = tbl_ready('apptrack_interviews');
if ($hasInterviews) {
    $iv['upcoming'] = (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_interviews i JOIN dbo.apptrack_applications a ON a.id = i.application_id WHERE i.[status] = 'scheduled' AND i.scheduled_at >= SYSDATETIME() AND i.scheduled_at < DATEADD(DAY, 14, SYSDATETIME())" . rb_and('application', 'a'))->fetchColumn();
    $st = $pdo->prepare('SELECT i.[status], COUNT(*) AS c FROM dbo.apptrack_interviews i JOIN dbo.apptrack_applications a ON a.id = i.application_id WHERE 1 = 1' . rb_and('application', 'a')
        . ($sinceSql ? ' AND i.scheduled_at >= ?' : '') . ' GROUP BY i.[status]');
    $st->execute($sinceSql ? [$sinceSql] : []);
    foreach ($st->fetchAll() as $r) if (isset($iv[$r['status']]) && $r['status'] !== 'upcoming') $iv[$r['status']] = (int)$r['c'];
}

$periodText = $range === 'all' ? 'since the first application' : 'in the ' . strtolower($ranges[$range]);
$title = 'Analytics';
$bodyClass = 'admin-page';
$extraCss = ['styles/dashboard.css', 'styles/analytics.css'];
include __DIR__ . '/../components/header.php';
?>
<div class="db an">

<header class="db-head">
  <div>
    <h1 class="db-title">Analytics</h1>
    <p class="db-summary">Applications received <?= e($periodText) ?>, how far they got, and how long hiring took.</p>
  </div>
  <nav class="an-range" aria-label="Period">
    <?php foreach ($ranges as $k => $label): ?>
      <a class="<?= $k === $range ? 'on' : '' ?>" href="<?= url('pages/analytics.php?range=' . $k) ?>" <?= $k === $range ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
</header>

<?php if (!$hasHistory): ?>
  <div class="dash-alert warn" role="status"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Stage and timing figures use each application's current status only, because the status history is not set up. Run <code>connection/features_update.sql</code> once for the full picture.</span></div>
<?php endif; ?>

<!-- Headline numbers -->
<section class="an-stats" aria-label="Headline numbers">
  <div class="an-stat">
    <span class="an-stat-num"><?= $totalApps ?></span>
    <span class="an-stat-label">Applications received</span>
    <span class="an-stat-sub"><?= $fromWeb ?> from the careers page, <?= $totalApps - $fromWeb ?> added by staff</span>
  </div>
  <div class="an-stat">
    <span class="an-stat-num"><?= $accepted ?></span>
    <span class="an-stat-label">Accepted</span>
    <span class="an-stat-sub"><?= $totalApps ? $pct($accepted, $totalApps) . '% of applications. ' : '' ?><?= $open ?> still open, <?= $rejected ?> rejected<?= $withdrawn ? ', ' . $withdrawn . ' withdrawn' : '' ?></span>
  </div>
  <div class="an-stat">
    <span class="an-stat-num"><?= $daysText($hireMedian) ?></span>
    <span class="an-stat-label">Days to hire</span>
    <span class="an-stat-sub"><?= $hire ? 'Typical time from applying to accepted (' . count($hire) . ' hired)' : 'No one hired in this period yet' ?></span>
  </div>
  <div class="an-stat">
    <span class="an-stat-num"><?= $daysText($reviewMedian) ?></span>
    <span class="an-stat-label">Days to first review</span>
    <span class="an-stat-sub"><?= $review ? 'Typical wait before the first status change' : 'No applications moved on yet' ?></span>
  </div>
</section>

<div class="an-grid">

  <!-- Applications received over time -->
  <section class="db-card an-wide" aria-labelledby="trendTitle">
    <div class="db-card-head">
      <h2 id="trendTitle">Applications received <?= $byMonth ? 'each month' : 'each week' ?></h2>
      <span class="an-note"><?= $byMonth ? 'By month' : 'Weeks start on Monday' ?></span>
    </div>
    <?php if ($totalApps): ?>
    <div class="an-chart" role="img" aria-label="Bar chart of applications received <?= $byMonth ? 'per month' : 'per week' ?>. The table below the chart has every value.">
      <div class="an-yaxis" aria-hidden="true"><span><?= $scaleTop ?></span><span><?= $scaleTop >= 2 ? e((string)round($scaleTop / 2, 1)) : '' ?></span><span>0</span></div>
      <div class="an-plot">
        <div class="an-grid-lines" aria-hidden="true"><span></span><span></span><span></span></div>
        <div class="an-bars" style="--count:<?= count($buckets) ?>">
          <?php $i = 0; foreach ($buckets as $b): $i++;
            $label = $byMonth ? $b['from']->format('M Y') : 'Week of ' . $b['from']->format('j M');
            $tip = $label . ': ' . $b['n'] . ($b['n'] === 1 ? ' application' : ' applications'); ?>
            <div class="an-col" tabindex="0" aria-label="<?= e($tip) ?>" data-tip="<?= e($tip) ?>">
              <span class="an-bar<?= $b['n'] ? '' : ' zero' ?>" style="height:<?= round($b['n'] / $scaleTop * 100, 2) ?>%"></span>
              <span class="an-x" aria-hidden="true"><?= ($i - 1) % $labelEvery === 0 ? e($byMonth ? $b['from']->format('M') : $b['from']->format('j M')) : '' ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <details class="an-table-toggle">
      <summary>Show as a table</summary>
      <table class="table dtable compact mb-0">
        <thead><tr><th scope="col"><?= $byMonth ? 'Month' : 'Week starting' ?></th><th scope="col" class="text-end">Applications</th></tr></thead>
        <tbody><?php foreach ($buckets as $b): ?><tr><td><?= e($byMonth ? $b['from']->format('F Y') : $b['from']->format('j M Y')) ?></td><td class="text-end num"><?= $b['n'] ?></td></tr><?php endforeach; ?></tbody>
      </table>
    </details>
    <?php else: ?>
      <p class="db-empty">No applications were received in this period. Choose a longer period above.</p>
    <?php endif; ?>
  </section>

  <!-- How far applications got -->
  <section class="db-card" aria-labelledby="reachTitle">
    <div class="db-card-head"><h2 id="reachTitle">How far applications got</h2><span class="an-note">Share of all received</span></div>
    <?php if ($totalApps): ?>
    <ul class="an-reach">
      <?php foreach ($stages as [$name, $count, $hint]): $p = $pct($count, $totalApps); ?>
        <li tabindex="0" data-tip="<?= e("$name: $count of $totalApps ($p%). $hint.") ?>">
          <span class="an-reach-name"><?= e($name) ?></span>
          <span class="an-reach-val"><b><?= $count ?></b> <small><?= $p ?>%</small></span>
          <span class="an-track" aria-hidden="true"><span style="width:<?= $p ?>%"></span></span>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="an-foot">An application counts for every stage it ever reached, even if it later moved on or was rejected.</p>
    <?php else: ?>
      <p class="db-empty">Nothing to show for this period.</p>
    <?php endif; ?>
  </section>

  <!-- Where applications come from + interviews -->
  <div class="db-col">
    <section class="db-card" aria-labelledby="srcTitle">
      <div class="db-card-head"><h2 id="srcTitle">Where applications come from</h2></div>
      <?php if ($totalApps): $pw = $pct($fromWeb, $totalApps); ?>
        <div class="an-split" role="img" aria-label="<?= $pw ?>% from the careers page, <?= 100 - $pw ?>% added by staff">
          <?php if ($fromWeb): ?><span class="web" style="flex:<?= $fromWeb ?>"></span><?php endif; ?>
          <?php if ($totalApps - $fromWeb): ?><span class="staff" style="flex:<?= $totalApps - $fromWeb ?>"></span><?php endif; ?>
        </div>
        <ul class="an-legend">
          <li><span class="key web" aria-hidden="true"></span>Careers page <b><?= $fromWeb ?></b> <small><?= $pw ?>%</small></li>
          <li><span class="key staff" aria-hidden="true"></span>Added by staff <b><?= $totalApps - $fromWeb ?></b> <small><?= 100 - $pw ?>%</small></li>
        </ul>
      <?php else: ?>
        <p class="db-empty">Nothing to show for this period.</p>
      <?php endif; ?>
    </section>

    <section class="db-card" aria-labelledby="ivTitle">
      <div class="db-card-head"><h2 id="ivTitle">Interviews</h2><a href="<?= url('pages/calendar.php') ?>">Calendar</a></div>
      <?php if ($hasInterviews): ?>
        <dl class="an-iv">
          <div><dt>Coming up in the next 14 days</dt><dd><?= $iv['upcoming'] ?></dd></div>
          <div><dt>Completed <?= e($periodText) ?></dt><dd><?= $iv['completed'] ?></dd></div>
          <div><dt>Cancelled <?= e($periodText) ?></dt><dd><?= $iv['cancelled'] ?></dd></div>
          <?php if ($iv['no_show']): ?><div><dt>Did not attend</dt><dd><?= $iv['no_show'] ?></dd></div><?php endif; ?>
        </dl>
      <?php else: ?>
        <p class="db-empty">Interviews are not set up yet. Run <code>connection/features_update.sql</code> once.</p>
      <?php endif; ?>
    </section>
  </div>

  <!-- By role -->
  <section class="db-card an-wide" aria-labelledby="roleTitle">
    <div class="db-card-head"><h2 id="roleTitle">By role</h2><a href="<?= url('pages/jobs.php') ?>">Jobs</a></div>
    <?php if ($roles): ?>
    <div class="table-responsive">
      <table class="table dtable mb-0 an-roles">
        <thead><tr><th scope="col">Role</th><th scope="col">Applications</th><th scope="col" class="text-end">Interviewed</th><th scope="col" class="text-end">Accepted</th><th scope="col" class="text-end">Accepted rate</th></tr></thead>
        <tbody>
          <?php foreach ($roles as $role => $r): ?>
            <tr>
              <td><a class="an-role-link" href="<?= url('pages/applications.php?position=' . urlencode($role)) ?>"><?= e($role) ?></a></td>
              <td><span class="an-inline"><b class="num"><?= $r['n'] ?></b><span class="an-track" aria-hidden="true"><span style="width:<?= round($r['n'] / $maxRole * 100) ?>%"></span></span></span></td>
              <td class="text-end num"><?= $r['iv'] ?></td>
              <td class="text-end num"><?= $r['acc'] ?></td>
              <td class="text-end num"><?= $pct($r['acc'], $r['n']) ?>%</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
      <p class="db-empty">Nothing to show for this period.</p>
    <?php endif; ?>
  </section>

</div>
</div>
<?php include __DIR__ . '/../components/footer.php'; ?>

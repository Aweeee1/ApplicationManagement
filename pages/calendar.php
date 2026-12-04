<?php
// Interview calendar: every interview in a month grid or a week time grid (?view=week). Select one to see its
// details in a pop-up, open the application, or save it to your own calendar (.ics). On a computer, a scheduled
// interview can be dragged to another day (month) or time (week); the Reschedule window then opens with the new
// time filled in, so the usual checks, notifications and emails still apply.
// Interviews are created from the application's Edit window (status "Scheduled for Interview").
require __DIR__ . '/../auth/session.php';
require_perm('calendar.view');
require_once __DIR__ . '/../services/tracking.php';
$pdo = db();
$ready = tbl_ready('apptrack_interviews');

// ---- Month shown (?month=2026-12), interviewer filter (?who=12 or ?who=me), cancelled shown or not ----
$ym = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$first = DateTime::createFromFormat('!Y-m-d', $ym . '-01');
$last = (clone $first)->modify('last day of this month');
$gridStart = (clone $first)->modify('monday this week');
$gridEnd = (clone $last)->modify('sunday this week');
$prevYm = (clone $first)->modify('-1 month')->format('Y-m');
$nextYm = (clone $first)->modify('+1 month')->format('Y-m');
// Week view (?view=week&week=2026-11-30, the Monday): seven days with the hours down the side.
$view = ($_GET['view'] ?? '') === 'week' ? 'week' : 'month';
$wkIn = (string)($_GET['week'] ?? '');
$wkBase = preg_match('/^\d{4}-\d{2}-\d{2}$/', $wkIn) && strtotime($wkIn) ? new DateTime($wkIn) : ($ym === date('Y-m') ? new DateTime('today') : clone $first);
$wkStart = (clone $wkBase)->modify('monday this week');
$wkEnd = (clone $wkStart)->modify('+6 days');
$wk = $wkStart->format('Y-m-d');
$thisMonday = (new DateTime('today'))->modify('monday this week')->format('Y-m-d');
if ($view === 'week') { $gridStart = clone $wkStart; $gridEnd = clone $wkEnd; $ym = $wkStart->format('Y-m'); }
$whoRaw = (string)($_GET['who'] ?? '');
$who = $whoRaw === 'me' ? (int)$_SESSION['user']['id'] : (int)$whoRaw;
$showCancelled = ($_GET['cancelled'] ?? '') === '1';
$link = function (array $over = []) use ($ym, $wk, $view, $whoRaw, $showCancelled): string {
    $base = $view === 'week' ? ['view' => 'week', 'week' => $wk] : ['month' => $ym];
    $q = array_filter(array_merge($base, ['who' => $whoRaw, 'cancelled' => $showCancelled ? '1' : ''], $over), fn($v) => $v !== '' && $v !== null);
    return url('pages/calendar.php' . ($q ? '?' . http_build_query($q) : ''));
};
$rangeLabel = $view === 'week'
    ? ($wkStart->format('Y-m') === $wkEnd->format('Y-m') ? $wkStart->format('j') : ($wkStart->format('Y') === $wkEnd->format('Y') ? $wkStart->format('j M') : $wkStart->format('j M Y'))) . ' – ' . $wkEnd->format('j M Y')
    : $first->format('F Y');
$inView = fn(string $d): bool => $view === 'week' ? ($d >= $wkStart->format('Y-m-d') && $d <= $wkEnd->format('Y-m-d')) : substr($d, 0, 7) === $ym;

$events = []; $interviewers = [];
if ($ready) {
    $sql = 'SELECT i.id, i.scheduled_at, i.duration_minutes, i.mode, i.location_or_link, i.interviewer_id, i.interviewer_name, i.[status],
                   a.id AS app_id, a.applicant_name, a.position, a.email, a.phone
            FROM dbo.apptrack_interviews i JOIN dbo.apptrack_applications a ON a.id = i.application_id
            WHERE i.scheduled_at >= ? AND i.scheduled_at < ?' . rb_and('application', 'a');
    $params = [$gridStart->format('Y-m-d 00:00:00'), (clone $gridEnd)->modify('+1 day')->format('Y-m-d 00:00:00')];
    // Cancelled interviews are always loaded; "Show cancelled" only shows or hides them in the browser (scripts/calendar.js).
    if ($who > 0) { $sql .= ' AND i.interviewer_id = ?'; $params[] = $who; }
    $st = $pdo->prepare($sql . ' ORDER BY i.scheduled_at, i.id');
    $st->execute($params);
    foreach ($st->fetchAll() as $r) {
        $t = strtotime($r['scheduled_at']);
        $events[date('Y-m-d', $t)][] = [
            'id' => (int)$r['id'], 'app' => (int)$r['app_id'], 'name' => $r['applicant_name'], 'role' => $r['position'],
            'email' => $r['email'], 'phone' => $r['phone'],
            'start' => date('Y-m-d\TH:i:s', $t), 'end' => date('Y-m-d\TH:i:s', $t + 60 * (int)$r['duration_minutes']),
            'when' => date('l, j F Y', $t), 'time' => date('g:i A', $t) . ' to ' . date('g:i A', $t + 60 * (int)$r['duration_minutes']),
            'short' => date('g:i A', $t), 'minutes' => (int)$r['duration_minutes'],
            'mode' => INTERVIEW_MODES[$r['mode']] ?? '', 'where' => (string)$r['location_or_link'],
            'who' => (string)$r['interviewer_name'], 'status' => $r['status'],
            // raw values for the Reschedule window
            'at' => date('Y-m-d\TH:i', $t), 'mode_key' => $r['mode'], 'who_id' => (int)$r['interviewer_id'], 'when_short' => date('D', $t) . ', ' . fmt_datetime($t),
            'url' => url('pages/applications.php?open=' . (int)$r['app_id']),
            'mins' => (int)date('G', $t) * 60 + (int)date('i', $t),   // minutes after midnight, for the week grid
            'movable' => $r['status'] === 'scheduled' && $t > time(),
        ];
    }
    // People who have interviews booked, for the filter
    $interviewers = $pdo->query("SELECT DISTINCT interviewer_id, interviewer_name FROM dbo.apptrack_interviews WHERE interviewer_id IS NOT NULL AND interviewer_name IS NOT NULL ORDER BY interviewer_name")->fetchAll();
}

$statusText = ['scheduled' => 'Scheduled', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'Did not attend'];
$statusIcon = ['scheduled' => 'calendar-event', 'completed' => 'check-circle', 'cancelled' => 'x-circle', 'no_show' => 'person-x'];
$inMonthAll = 0; $inMonthActive = 0;   // with and without cancelled interviews
foreach ($events as $d => $list) if ($inView($d)) foreach ($list as $ev0) { $inMonthAll++; if ($ev0['status'] !== 'cancelled') $inMonthActive++; }
$inMonth = $showCancelled ? $inMonthAll : $inMonthActive;
$today = date('Y-m-d');

// Week grid: the hours shown (8 AM to 6 PM, wider if an interview falls outside), and side-by-side lanes for interviews
// that overlap on the same day.
$h0 = 8; $h1 = 18;
$lanes = [];
if ($view === 'week') {
    foreach ($events as $d => $list) {
        if (!$inView($d)) continue;
        foreach ($list as $e0) { $h0 = min($h0, intdiv($e0['mins'], 60)); $h1 = max($h1, (int)ceil(($e0['mins'] + $e0['minutes']) / 60)); }
        $ends = []; $cluster = []; $clusterEnd = -1;
        foreach ($list as $i0 => $e0) {
            $start = $e0['mins']; $end = $start + max(15, $e0['minutes']);
            if ($start >= $clusterEnd && $cluster) { foreach ($cluster as $c0) $lanes[$d][$c0][1] = count($ends); $cluster = []; $ends = []; }
            $lane = 0; while (isset($ends[$lane]) && $ends[$lane] > $start) $lane++;
            $ends[$lane] = $end; $lanes[$d][$i0] = [$lane, 1]; $cluster[] = $i0; $clusterEnd = max($clusterEnd, $end);
        }
        foreach ($cluster as $c0) $lanes[$d][$c0][1] = count($ends);
    }
    $h1 = min(24, max($h1, $h0 + 1));
}
$hourLabel = fn(int $h): string => $h === 0 || $h === 24 ? '12 AM' : ($h < 12 ? $h . ' AM' : ($h === 12 ? '12 PM' : ($h - 12) . ' PM'));

$title = 'Calendar';
$bodyClass = 'admin-page';
$extraCss = ['styles/dashboard.css', 'styles/calendar.css'];
include __DIR__ . '/../components/header.php';
?>
<div class="db cal-page<?= $showCancelled ? '' : ' hide-cancelled' ?>" id="calPage">

<header class="db-head">
  <div>
    <h1 class="db-title">Interview calendar</h1>
    <p class="db-summary" id="calCount" data-active="<?= $inMonthActive ?>" data-all="<?= $inMonthAll ?>"><span class="js-n"><?= $inMonth ?> <?= $inMonth === 1 ? 'interview' : 'interviews' ?></span> <?= $view === 'week' ? 'in the week of ' . e($rangeLabel) : 'in ' . e($first->format('F Y')) ?><?= $who ? ' for ' . e($who === (int)$_SESSION['user']['id'] ? 'you' : (array_column($interviewers, 'interviewer_name', 'interviewer_id')[$who] ?? 'this interviewer')) : '' ?>.<span class="js-hint"<?= $inMonth ? '' : ' hidden' ?>> Select an interview to see its details<span class="cal-drag-hint">, or drag a scheduled one to move it</span>.</span></p>
  </div>
</header>

<?php if (!$ready): ?>
  <div class="dash-alert warn" role="status"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Interviews are not set up yet. Run <code>connection/features_update.sql</code> once.</span></div>
<?php endif; ?>

<!-- Month and filters, in one row -->
<div class="cal-bar">
  <div class="cal-nav">
    <?php if ($view === 'week'): ?>
    <a class="btn btn-outline-secondary" href="<?= e($link(['week' => (clone $wkStart)->modify('-7 days')->format('Y-m-d')])) ?>" aria-label="Previous week"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <h2 class="cal-month"><?= e($rangeLabel) ?></h2>
    <a class="btn btn-outline-secondary" href="<?= e($link(['week' => (clone $wkStart)->modify('+7 days')->format('Y-m-d')])) ?>" aria-label="Next week"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
    <?php if ($wk !== $thisMonday): ?><a class="btn btn-outline-secondary" href="<?= e($link(['week' => $thisMonday])) ?>">Today</a><?php endif; ?>
    <?php else: ?>
    <a class="btn btn-outline-secondary" href="<?= e($link(['month' => $prevYm])) ?>" aria-label="Previous month"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <h2 class="cal-month"><?= e($first->format('F Y')) ?></h2>
    <a class="btn btn-outline-secondary" href="<?= e($link(['month' => $nextYm])) ?>" aria-label="Next month"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
    <?php if ($ym !== date('Y-m')): ?><a class="btn btn-outline-secondary" href="<?= e($link(['month' => date('Y-m')])) ?>">Today</a><?php endif; ?>
    <?php endif; ?>
    <div class="cal-views" role="group" aria-label="Calendar view">
      <a class="cal-view-btn<?= $view === 'month' ? ' on' : '' ?>" href="<?= e($link(['view' => null, 'week' => null, 'month' => $view === 'week' ? $wkStart->format('Y-m') : $ym])) ?>"<?= $view === 'month' ? ' aria-current="page"' : '' ?>>Month</a>
      <a class="cal-view-btn<?= $view === 'week' ? ' on' : '' ?>" href="<?= e($link(['view' => 'week', 'month' => null, 'week' => $view === 'week' ? $wk : ($ym === date('Y-m') ? $thisMonday : $first->format('Y-m-d'))])) ?>"<?= $view === 'week' ? ' aria-current="page"' : '' ?>>Week</a>
    </div>
  </div>
  <form class="cal-filters" method="get">
    <?php if ($view === 'week'): ?><input type="hidden" name="view" value="week"><input type="hidden" name="week" value="<?= e($wk) ?>"><?php else: ?><input type="hidden" name="month" value="<?= e($ym) ?>"><?php endif; ?>
    <label class="visually-hidden" for="calWho">Interviewer</label>
    <select class="form-select" id="calWho" name="who">
      <option value="">Everyone's interviews</option>
      <option value="me" <?= $whoRaw === 'me' ? 'selected' : '' ?>>My interviews</option>
      <?php foreach ($interviewers as $iv): if ((int)$iv['interviewer_id'] === (int)$_SESSION['user']['id']) continue; ?>
        <option value="<?= (int)$iv['interviewer_id'] ?>" <?= $whoRaw === (string)$iv['interviewer_id'] ? 'selected' : '' ?>><?= e($iv['interviewer_name']) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="form-check form-switch mb-0">
      <input class="form-check-input" type="checkbox" role="switch" id="calCancelled" name="cancelled" value="1" <?= $showCancelled ? 'checked' : '' ?>>
      <label class="form-check-label" for="calCancelled">Show cancelled</label>
    </div>
    <noscript><button class="btn btn-outline-secondary">Apply</button></noscript>
  </form>
</div>

<?php if ($view === 'month'): ?>
<!-- Month grid (tablets and computers) -->
<section class="db-card cal-card" aria-label="<?= e($first->format('F Y')) ?>">
  <table class="cal-grid">
    <thead><tr><?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $d): ?><th scope="col"><span class="d-none d-xl-inline"><?= $d ?></span><span class="d-xl-none"><?= substr($d, 0, 3) ?></span></th><?php endforeach; ?></tr></thead>
    <tbody>
      <?php for ($day = clone $gridStart; $day <= $gridEnd; ):
        echo '<tr>';
        for ($c = 0; $c < 7; $c++, $day->modify('+1 day')):
          $key = $day->format('Y-m-d'); $list = $events[$key] ?? [];
          $cls = ($day->format('Y-m') !== $ym ? ' out' : '') . ($key === $today ? ' today' : '') . ($c >= 5 ? ' weekend' : ''); ?>
          <td class="cal-day<?= $cls ?>" data-date="<?= $key ?>">
            <span class="cal-date"<?= $key === $today ? ' aria-current="date"' : '' ?>><span class="visually-hidden"><?= e($day->format('l, j F')) ?></span><span aria-hidden="true"><?= $day->format('j') ?></span></span>
            <?php foreach ($list as $ev): ?>
              <button type="button" class="cal-ev s-<?= e($ev['status']) ?>" data-ev="<?= e(json_encode($ev)) ?>"<?= $ev['movable'] ? ' draggable="true"' : '' ?>>
                <i class="bi bi-<?= $statusIcon[$ev['status']] ?? 'calendar-event' ?>" aria-hidden="true"></i>
                <span class="cal-ev-time"><?= e($ev['short']) ?></span>
                <span class="cal-ev-name"><?= e($ev['name']) ?></span>
                <span class="visually-hidden">, <?= e($statusText[$ev['status']] ?? '') ?></span>
              </button>
            <?php endforeach; ?>
          </td>
        <?php endfor;
        echo '</tr>';
      endfor; ?>
    </tbody>
  </table>
</section>
<?php else: ?>
<!-- Week grid (tablets and computers): the hours down the side, each interview placed at its time -->
<section class="db-card cal-card cal-week" aria-label="Week of <?= e($rangeLabel) ?>" style="--h0:<?= $h0 ?>;--hours:<?= $h1 - $h0 ?>">
  <div class="wk-head">
    <div class="wk-gutter" aria-hidden="true"></div>
    <?php for ($i = 0, $day = clone $wkStart; $i < 7; $i++, $day->modify('+1 day')): $key = $day->format('Y-m-d'); ?>
      <div class="wk-dayhead<?= $key === $today ? ' today' : '' ?><?= $i >= 5 ? ' weekend' : '' ?>"<?= $key === $today ? ' aria-current="date"' : '' ?>><span><?= $day->format('D') ?></span><b><?= $day->format('j') ?></b></div>
    <?php endfor; ?>
  </div>
  <div class="wk-body">
    <div class="wk-times" aria-hidden="true">
      <?php for ($h = $h0; $h < $h1; $h++): ?><div class="wk-time"><span><?= $hourLabel($h) ?></span></div><?php endfor; ?>
    </div>
    <?php for ($i = 0, $day = clone $wkStart; $i < 7; $i++, $day->modify('+1 day')): $key = $day->format('Y-m-d'); ?>
      <div class="wk-col<?= $key === $today ? ' today' : '' ?><?= $key < $today ? ' past' : '' ?><?= $i >= 5 ? ' weekend' : '' ?>" data-date="<?= $key ?>">
        <span class="visually-hidden"><?= e($day->format('l, j F')) ?></span>
        <?php foreach ($events[$key] ?? [] as $i0 => $ev): [$lane, $nl] = $lanes[$key][$i0] ?? [0, 1]; ?>
          <button type="button" class="cal-ev wk-ev s-<?= e($ev['status']) ?><?= $ev['minutes'] < 60 ? ' short' : '' ?>" data-ev="<?= e(json_encode($ev)) ?>"<?= $ev['movable'] ? ' draggable="true"' : '' ?>
            style="--top:<?= $ev['mins'] - $h0 * 60 ?>;--len:<?= max(15, $ev['minutes']) ?>;--lane:<?= $lane ?>;--lanes:<?= $nl ?>">
            <span class="cal-ev-time"><i class="bi bi-<?= $statusIcon[$ev['status']] ?? 'calendar-event' ?>" aria-hidden="true"></i> <?= e($ev['short']) ?></span>
            <span class="cal-ev-name"><?= e($ev['name']) ?></span>
            <span class="wk-ev-role"><?= e($ev['role']) ?></span>
            <span class="visually-hidden">, <?= e($statusText[$ev['status']] ?? '') ?></span>
          </button>
        <?php endforeach; ?>
      </div>
    <?php endfor; ?>
  </div>
</section>
<?php endif; ?>

<!-- The same interviews as a list (phones) -->
<section class="db-card cal-agenda" aria-label="Interviews in <?= e($rangeLabel) ?>">
  <?php foreach ($events as $key => $list): if (!$inView($key)) continue; $d = new DateTime($key);
        $onlyCancelled = !array_filter($list, fn($x) => $x['status'] !== 'cancelled'); ?>
    <div class="cal-agenda-group<?= $onlyCancelled ? ' only-cancelled' : '' ?>">
    <h3 class="cal-agenda-day<?= $key === $today ? ' today' : '' ?>"><?= e($d->format('l, j F')) ?><?= $key === $today ? ' <span class="badge text-bg-warning">Today</span>' : '' ?></h3>
    <ul class="db-list">
      <?php foreach ($list as $ev): ?>
        <li class="<?= $ev['status'] === 'cancelled' ? 's-cancelled-item' : '' ?>"><button type="button" class="db-row cal-ev-row s-<?= e($ev['status']) ?>" data-ev="<?= e(json_encode($ev)) ?>">
          <span class="cal-ev-clock"><?= e($ev['short']) ?></span>
          <span class="db-row-main"><span class="db-row-title"><?= e($ev['name']) ?></span><small><?= e($ev['role']) ?><?= $ev['who'] ? ', with ' . e($ev['who']) : '' ?></small></span>
          <span class="badge text-bg-<?= ['scheduled' => 'warning', 'completed' => 'success', 'cancelled' => 'secondary', 'no_show' => 'danger'][$ev['status']] ?? 'secondary' ?>"><?= e($statusText[$ev['status']] ?? '') ?></span>
        </button></li>
      <?php endforeach; ?>
    </ul>
    </div>
  <?php endforeach; ?>
  <p class="db-empty pt-3 js-empty"<?= $inMonth ? ' hidden' : '' ?>>No interviews in <?= e($view === 'week' ? 'this week' : $first->format('F Y')) ?>.</p>
</section>

<?php if ($ready): ?>
  <p class="cal-hint js-empty"<?= $inMonth ? ' hidden' : '' ?>>No interviews in <?= e($view === 'week' ? 'this week' : $first->format('F Y')) ?><?= $who ? ' for this person' : '' ?>. Interviews appear here when an application's status is set to <strong>Scheduled for Interview</strong> and a date is chosen.</p>
<?php endif; ?>

</div>

<!-- Interview details pop-up -->
<div class="modal fade" id="calModal" tabindex="-1" aria-labelledby="calTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <div class="min-w-0">
          <h2 class="modal-title h5 text-truncate" id="calTitle"></h2>
          <div class="cal-m-role text-truncate" id="calRole"></div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="cal-m-status" id="calStatus"></p>
        <dl class="cal-m-list">
          <div><dt>Date</dt><dd id="calWhen"></dd></div>
          <div><dt>Time</dt><dd id="calTime"></dd></div>
          <div><dt>Held</dt><dd id="calMode"></dd></div>
          <div><dt id="calWhereLabel">Location</dt><dd id="calWhere"></dd></div>
          <div><dt>Interviewer</dt><dd id="calWho2"></dd></div>
          <div><dt>Contact</dt><dd id="calContact"></dd></div>
        </dl>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" id="calIcs"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Add to my calendar</button>
        <button type="button" class="btn btn-outline-danger me-auto" id="calCancel"><i class="bi bi-calendar-x" aria-hidden="true"></i> Cancel interview</button>
        <button type="button" class="btn btn-outline-secondary" id="calResched"><i class="bi bi-calendar2-week" aria-hidden="true"></i> Reschedule</button>
        <a class="btn btn-primary" id="calOpen" href="#"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open application</a>
      </div>
    </div>
  </div>
</div>

<!-- Cancel interview: confirm, with an optional reason -->
<div class="modal fade" id="calCancelModal" tabindex="-1" aria-labelledby="calCancelTitle" aria-hidden="true" data-api="<?= e(url('api/interviews.php')) ?>" data-csrf="<?= e(csrf()) ?>">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="calCancelForm" novalidate>
      <div class="modal-header">
        <h2 class="modal-title h5" id="calCancelTitle">Cancel this interview?</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-3" id="calCancelText"></p>
        <label class="form-label" for="calCancelReason">Reason <span class="text-body-secondary fw-normal">(optional)</span></label>
        <textarea class="form-control" id="calCancelReason" name="reason" rows="3" maxlength="300" placeholder="For example, the applicant asked to withdraw"></textarea>
        <div class="form-text">Saved in the status history. The application goes back to <strong>Reviewed</strong>, and the interviewer gets a notification.</div>
        <div class="alert alert-danger form-msg d-none mt-3 mb-0" role="alert"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep the interview</button>
        <button type="submit" class="btn btn-danger" id="calCancelGo"><i class="bi bi-calendar-x" aria-hidden="true"></i> Cancel interview</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../components/reschedule-modal.php'; ?>
<script src="<?= url('scripts/calendar.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/calendar.js') ?>"></script>
<?php include __DIR__ . '/../components/footer.php'; ?>

<?php
// Interview calendar: every interview in a month grid. Select one to see its details in a pop-up,
// open the application, or save it to your own calendar (.ics).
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
$whoRaw = (string)($_GET['who'] ?? '');
$who = $whoRaw === 'me' ? (int)$_SESSION['user']['id'] : (int)$whoRaw;
$showCancelled = ($_GET['cancelled'] ?? '') === '1';
$link = function (array $over = []) use ($ym, $whoRaw, $showCancelled): string {
    $q = array_filter(array_merge(['month' => $ym, 'who' => $whoRaw, 'cancelled' => $showCancelled ? '1' : ''], $over), fn($v) => $v !== '' && $v !== null);
    return url('pages/calendar.php' . ($q ? '?' . http_build_query($q) : ''));
};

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
            'at' => date('Y-m-d\TH:i', $t), 'mode_key' => $r['mode'], 'who_id' => (int)$r['interviewer_id'], 'when_short' => date('D j M, g:i A', $t),
            'url' => url('pages/applications.php?open=' . (int)$r['app_id']),
        ];
    }
    // People who have interviews booked, for the filter
    $interviewers = $pdo->query("SELECT DISTINCT interviewer_id, interviewer_name FROM dbo.apptrack_interviews WHERE interviewer_id IS NOT NULL AND interviewer_name IS NOT NULL ORDER BY interviewer_name")->fetchAll();
}

$statusText = ['scheduled' => 'Scheduled', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'Did not attend'];
$statusIcon = ['scheduled' => 'calendar-event', 'completed' => 'check-circle', 'cancelled' => 'x-circle', 'no_show' => 'person-x'];
$inMonthAll = 0; $inMonthActive = 0;   // with and without cancelled interviews
foreach ($events as $d => $list) if (substr($d, 0, 7) === $ym) foreach ($list as $ev0) { $inMonthAll++; if ($ev0['status'] !== 'cancelled') $inMonthActive++; }
$inMonth = $showCancelled ? $inMonthAll : $inMonthActive;
$today = date('Y-m-d');

$title = 'Calendar';
$bodyClass = 'admin-page';
$extraCss = ['styles/dashboard.css', 'styles/calendar.css'];
include __DIR__ . '/../components/header.php';
?>
<div class="db cal-page<?= $showCancelled ? '' : ' hide-cancelled' ?>" id="calPage">

<header class="db-head">
  <div>
    <h1 class="db-title">Interview calendar</h1>
    <p class="db-summary" id="calCount" data-active="<?= $inMonthActive ?>" data-all="<?= $inMonthAll ?>"><span class="js-n"><?= $inMonth ?> <?= $inMonth === 1 ? 'interview' : 'interviews' ?></span> in <?= e($first->format('F Y')) ?><?= $who ? ' for ' . e($who === (int)$_SESSION['user']['id'] ? 'you' : (array_column($interviewers, 'interviewer_name', 'interviewer_id')[$who] ?? 'this interviewer')) : '' ?>.<span class="js-hint"<?= $inMonth ? '' : ' hidden' ?>> Select an interview to see its details.</span></p>
  </div>
</header>

<?php if (!$ready): ?>
  <div class="dash-alert warn" role="status"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Interviews are not set up yet. Run <code>connection/features_update.sql</code> once.</span></div>
<?php endif; ?>

<!-- Month and filters, in one row -->
<div class="cal-bar">
  <div class="cal-nav">
    <a class="btn btn-outline-secondary" href="<?= e($link(['month' => $prevYm])) ?>" aria-label="Previous month"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <h2 class="cal-month"><?= e($first->format('F Y')) ?></h2>
    <a class="btn btn-outline-secondary" href="<?= e($link(['month' => $nextYm])) ?>" aria-label="Next month"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
    <?php if ($ym !== date('Y-m')): ?><a class="btn btn-outline-secondary" href="<?= e($link(['month' => date('Y-m')])) ?>">Today</a><?php endif; ?>
  </div>
  <form class="cal-filters" method="get">
    <input type="hidden" name="month" value="<?= e($ym) ?>">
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
          <td class="cal-day<?= $cls ?>">
            <span class="cal-date"<?= $key === $today ? ' aria-current="date"' : '' ?>><span class="visually-hidden"><?= e($day->format('l, j F')) ?></span><span aria-hidden="true"><?= $day->format('j') ?></span></span>
            <?php foreach ($list as $ev): ?>
              <button type="button" class="cal-ev s-<?= e($ev['status']) ?>" data-ev="<?= e(json_encode($ev)) ?>">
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

<!-- The same interviews as a list (phones) -->
<section class="db-card cal-agenda" aria-label="Interviews in <?= e($first->format('F Y')) ?>">
  <?php foreach ($events as $key => $list): if (substr($key, 0, 7) !== $ym) continue; $d = new DateTime($key);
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
  <p class="db-empty pt-3 js-empty"<?= $inMonth ? ' hidden' : '' ?>>No interviews in <?= e($first->format('F Y')) ?>.</p>
</section>

<?php if ($ready): ?>
  <p class="cal-hint js-empty"<?= $inMonth ? ' hidden' : '' ?>>No interviews in <?= e($first->format('F Y')) ?><?= $who ? ' for this person' : '' ?>. Interviews appear here when an application's status is set to <strong>Scheduled for Interview</strong> and a date is chosen.</p>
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

<?php
// Interview actions that do not need the whole application form.
//   POST action=reschedule  application_id, interview_at (2026-12-18T13:00), interview_duration, interview_mode,
//                            interview_where, interviewer_id, reason (optional)
// Moving an interview uses the same checks as booking one (a future time, no double-booked interviewer),
// is saved in one transaction with a status-history entry, is written to the audit log, and notifies the
// interviewer (or both interviewers, when it is handed to someone else).
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/tracking.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!tbl_ready('apptrack_interviews')) json_out(['ok' => false, 'message' => 'Interviews are not set up yet. Run connection/features_update.sql once.'], 500);
if (($_POST['action'] ?? '') !== 'reschedule') json_out(['ok' => false, 'message' => 'Unknown action.'], 400);

$appId = (int)($_POST['application_id'] ?? 0);
$st = db()->prepare('SELECT id, applicant_name, position, status FROM dbo.apptrack_applications WHERE id = ?' . rb_and('application'));
$st->execute([$appId]);
$app = $st->fetch();
if (!$app) json_out(['ok' => false, 'message' => 'Application not found.'], 404);
if ($app['status'] !== STATUS_SCHEDULED)
    json_out(['ok' => false, 'message' => 'Only applications that are Scheduled for Interview have an interview to move. This one is ' . $app['status'] . '.'], 422);

$reason = trim((string)($_POST['reason'] ?? ''));
if (mb_strlen($reason) > 300) json_out(['ok' => false, 'message' => 'The reason is too long (300 characters max).'], 422);

$current = interview_current($appId);   // null for an older application that was scheduled before dates were recorded
[$iv, $err] = clean_interview($_POST, $current, $appId);
if ($err) json_out(['ok' => false, 'message' => implode(' ', $err)], 422);

// Same time, length, mode, place and interviewer: nothing to do.
$fmt = function (?string $at): string {
    if (!$at) return 'no date';
    $t = strtotime($at);
    return date('D j M Y', $t) . ' at ' . date('g:i A', $t);
};
if ($current
    && substr((string)$current['scheduled_at'], 0, 16) === substr($iv['at'], 0, 16)
    && (int)$current['duration_minutes'] === (int)$iv['duration']
    && (string)$current['mode'] === (string)$iv['mode']
    && (string)($current['location_or_link'] ?? '') === (string)($iv['where'] ?? '')
    && (int)($current['interviewer_id'] ?? 0) === (int)($iv['interviewer_id'] ?? 0))
    json_out(['ok' => false, 'message' => 'Nothing changed. Choose a new date, time, place or interviewer.'], 422);

$from = $current ? $fmt($current['scheduled_at']) : 'no date';
$to = $fmt($iv['at']);
$note = 'Interview moved from ' . $from . ' to ' . $to
    . ((int)($current['interviewer_id'] ?? 0) !== (int)($iv['interviewer_id'] ?? 0) ? ', now with ' . ($iv['interviewer_name'] ?: 'no interviewer') : '')
    . ($reason !== '' ? '. Reason: ' . $reason : '');

db_tx(function () use ($appId, $iv, $current, $note) {
    interview_apply($appId, STATUS_SCHEDULED, $iv, $current);
    status_log($appId, STATUS_SCHEDULED, STATUS_SCHEDULED, $note);   // the status stays the same; the entry records the move
});

interview_notify($appId, (string)$app['applicant_name'], (string)$app['position'], $current, $iv, STATUS_SCHEDULED);
audit('Rescheduled interview', "#$appId {$app['applicant_name']}: $from to $to" . ($reason !== '' ? " ($reason)" : ''));
flash('success', 'Interview with ' . $app['applicant_name'] . ' moved to ' . $to . '.' . ($iv['interviewer_id'] && (int)$iv['interviewer_id'] !== (int)$_SESSION['user']['id'] ? ' The interviewer has been notified.' : ''));
json_out(['ok' => true, 'at' => $iv['at']]);

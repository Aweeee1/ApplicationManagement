<?php
// Public endpoint: the applicant withdraws their own application ("Check my application" on the careers page).
//   POST csrf, secret_key, reason (optional, one of WITHDRAW_REASONS)
// The secret key proves who they are. It works even after it has expired for editing, because withdrawing only
// closes the application. The status becomes Withdrawn, any booked interview is cancelled (the interviewer is told
// in the bell), the status history keeps the reason, HR and the owner are notified, and the applicant gets a
// confirmation email when email is switched on. Needs connection/withdraw_update.sql.
define('IS_API', true);
set_exception_handler(function (Throwable $e) {   // any database or PHP failure still answers with JSON, and is logged
    error_log('withdraw endpoint: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
    echo json_encode(['ok' => false, 'message' => 'The server had a problem withdrawing your application. Please try again in a moment.']);
    exit;
});
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/secret.php';
require_once __DIR__ . '/../services/tracking.php';
require_once __DIR__ . '/../services/notifications.php';
require_once __DIR__ . '/../services/mailer.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!withdraw_ready()) json_out(['ok' => false, 'message' => 'Withdrawing online is not available yet. Please reply to any email from us and we will withdraw it for you.'], 503);

$app = secret_require((string)($_POST['secret_key'] ?? ''), true);
$appId = (int)$app['id'];
$from = (string)$app['status'];

if ($from === STATUS_WITHDRAWN) json_out(['ok' => false, 'message' => 'This application has already been withdrawn.'], 409);
if ($from === 'Rejected') json_out(['ok' => false, 'message' => 'This application is already closed, so there is nothing to withdraw.'], 409);

$reason = (string)($_POST['reason'] ?? '');
if ($reason !== '' && !in_array($reason, WITHDRAW_REASONS, true)) $reason = '';

$current = interview_current($appId);   // a booked interview, if any
$applicant = ['id' => null, 'name' => (string)$app['applicant_name']];   // history and audit show the applicant, not a staff member
$note = 'Withdrawn by the applicant' . ($reason !== '' ? '. Reason: ' . $reason : '') . ($current ? '. Their booked interview was cancelled.' : '');

db_tx(function (PDO $pdo) use ($appId, $from, $current, $note, $applicant) {
    // Only changes the row if nobody else changed the status a moment ago.
    $st = $pdo->prepare('UPDATE dbo.apptrack_applications SET status = ?, withdrawn_at = GETDATE() WHERE id = ? AND status = ?');
    $st->execute([STATUS_WITHDRAWN, $appId, $from]);
    if ($st->rowCount() !== 1) throw new RuntimeException('withdraw: status changed while withdrawing #' . $appId);
    status_log($appId, $from, STATUS_WITHDRAWN, $note, $applicant);
    interview_apply($appId, STATUS_WITHDRAWN, null, $current);   // marks a booked interview as cancelled
});

$who = $app['applicant_name'] . ($app['position'] ? ' (' . $app['position'] . ')' : '');
interview_notify($appId, (string)$app['applicant_name'], (string)$app['position'], $current, null, STATUS_WITHDRAWN);
notify_admins($appId, 'application_withdrawn', 'Applicant withdrew their application', $who . ' withdrew their application' . ($reason !== '' ? ': ' . $reason : '') . '.');
$owner = (int)($app['assigned_to'] ?? 0);
if ($owner) {   // the owner hears about it too, unless the HR notification above already reached them
    $r = db()->prepare('SELECT role FROM dbo.apptrack_users WHERE id = ?');
    $r->execute([$owner]);
    if (in_array((string)$r->fetchColumn(), roles_with('notifications'), true)) $owner = 0;
}
if ($owner) notify_user($owner, $appId, 'application_withdrawn', 'Your applicant withdrew', $who . ' withdrew their application' . ($reason !== '' ? ': ' . $reason : '') . '.');
audit('Applicant withdrew application', "#$appId {$app['applicant_name']}: was $from" . ($reason !== '' ? " ($reason)" : ''), $applicant);
withdraw_mail($appId);

$app['status'] = STATUS_WITHDRAWN;
$app['withdrawn_at'] = date('Y-m-d H:i:s');
json_out([
    'ok' => true,
    'progress' => applicant_progress($app),
    'message' => 'Your application has been withdrawn. Thank you for your interest in La Rose Noire. You are welcome to apply again at any time.',
]);

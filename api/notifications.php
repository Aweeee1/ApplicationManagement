<?php
// Bell dropdown endpoint: mark one or all of your own notifications as read. Open to everyone signed in.
define('IS_API', true);
set_exception_handler(function (Throwable $e) {
    error_log('notifications endpoint: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
    echo json_encode(['ok' => false, 'message' => 'Could not update notifications.']);
    exit;
});
require __DIR__ . '/../auth/session.php';
require_login();   // everyone has the bell; each person can only mark their own notifications (user_id = me below)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);

$pdo = db();
$uid = (int)$_SESSION['user']['id'];

if (($_POST['do'] ?? '') === 'read_all') {
    $pdo->prepare('UPDATE dbo.apptrack_notifications SET is_read = 1, read_at = GETDATE() WHERE user_id = ? AND is_read = 0')->execute([$uid]);
} elseif (($_POST['do'] ?? '') === 'read_one') {
    $pdo->prepare('UPDATE dbo.apptrack_notifications SET is_read = 1, read_at = GETDATE() WHERE id = ? AND user_id = ? AND is_read = 0')
        ->execute([(int)($_POST['id'] ?? 0), $uid]);
} else {
    json_out(['ok' => false, 'message' => 'Unknown action.'], 400);
}

$cnt = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_notifications WHERE user_id = ? AND is_read = 0');
$cnt->execute([$uid]);
json_out(['ok' => true, 'unread' => (int)$cnt->fetchColumn()]);

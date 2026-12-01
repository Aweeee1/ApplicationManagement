<?php
// Lets the signed-in person add, replace or remove their own profile picture.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/avatar.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
// A file bigger than PHP's post_max_size arrives as an empty request, so say so plainly.
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) json_out(['ok' => false, 'message' => 'That picture is too big. Please choose one under ' . avatar_max_mb() . ' MB.'], 413);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);

$pdo = db();
$me = (int)$_SESSION['user']['id'];
$cur = $pdo->prepare('SELECT avatar FROM dbo.apptrack_users WHERE id = ?');
$cur->execute([$me]);
$old = $cur->fetchColumn() ?: null;
$action = $_POST['action'] ?? '';

if ($action === 'upload') {
    if (empty($_FILES['avatar'])) json_out(['ok' => false, 'message' => 'No picture was received. Please choose one and try again.'], 400);
    [$name, $err] = avatar_save($_FILES['avatar']);
    if ($err) json_out(['ok' => false, 'message' => $err], 422);
    $pdo->prepare('UPDATE dbo.apptrack_users SET avatar = ? WHERE id = ?')->execute([$name, $me]);
    avatar_delete($old);
    audit('Changed profile picture', 'Uploaded a new picture');
    flash('success', 'Your profile picture has been updated.');
    json_out(['ok' => true]);
}

if ($action === 'remove') {
    $pdo->prepare('UPDATE dbo.apptrack_users SET avatar = NULL WHERE id = ?')->execute([$me]);
    avatar_delete($old);
    audit('Removed profile picture', 'Went back to initials');
    flash('success', 'Your profile picture has been removed.');
    json_out(['ok' => true]);
}

json_out(['ok' => false, 'message' => 'Unknown action.'], 400);

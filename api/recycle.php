<?php
// Archive actions (HR Manager and above): restore an archived application, user or role.
// Archived items are never erased, so there is no "delete for good" or "empty" here.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../connection/jobs.php';
require_perm('recycle.view');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);

$pdo = db();
$action = $_POST['action'] ?? '';
$type = $_POST['type'] ?? '';
$id = (int)($_POST['id'] ?? 0);
$me = (int)$_SESSION['user']['id'];

function fail(string $m, int $c = 422) { json_out(['ok' => false, 'message' => $m], $c); }

if (in_array($action, ['purge', 'empty'], true)) fail('Archived items are kept in the database for good and cannot be erased. You can restore them instead.', 403);
if ($action !== 'restore') fail('Unknown action.', 400);
if (!in_array($type, ['application', 'user', 'job'], true)) fail('Unknown item type.', 400);
if (!recycle_ready($type)) fail('The Archive is not set up yet. Run connection/recycle_bin.sql in SSMS once.', 500);

$names = ['application' => 'application', 'user' => 'user', 'job' => 'role'];
$noun = $names[$type];

// ---------------------------------------------------------------- restore
if ($action === 'restore') {
    if ($type === 'application') {
        $st = $pdo->prepare('SELECT applicant_name FROM dbo.apptrack_applications WHERE id = ? AND deleted_at IS NOT NULL');
        $st->execute([$id]);
        $label = $st->fetchColumn();
        if ($label === false) fail('That application is not in the Archive.', 404);
        try {
            $pdo->prepare('UPDATE dbo.apptrack_applications SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
        } catch (Throwable $e) {
            // The applicant has applied again for the same role since this one was deleted.
            if (is_unique_violation($e)) fail('This applicant already has a newer application for the same role that is still open, so this one cannot be restored as well. Reject or delete the newer one first, or leave this one in the Archive.', 409);
            throw $e;
        }
        audit('Restored application', "#$id $label");
    } elseif ($type === 'user') {
        $st = $pdo->prepare('SELECT email, name FROM dbo.apptrack_users WHERE id = ? AND deleted_at IS NOT NULL');
        $st->execute([$id]);
        $u = $st->fetch();
        if (!$u) fail('That user is not in the Archive.', 404);
        $pdo->prepare('UPDATE dbo.apptrack_users SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
        $label = $u['name'];
        audit('Restored user', "#$id {$u['email']}");
    } else {
        $st = $pdo->prepare('SELECT title FROM dbo.apptrack_jobs WHERE id = ? AND deleted_at IS NOT NULL');
        $st->execute([$id]);
        $label = $st->fetchColumn();
        if ($label === false) fail('That role is not in the Archive.', 404);
        $dup = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE title = ? AND id <> ? AND deleted_at IS NULL');
        $dup->execute([$label, $id]);
        if ((int)$dup->fetchColumn() > 0) fail('A role with this title already exists. Rename that role first, then restore this one.');
        $pdo->prepare('UPDATE dbo.apptrack_jobs SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
        audit('Restored job', "#$id $label");
    }
    flash('success', ucfirst($noun) . ' "' . $label . '" was restored.' . ($type === 'job' ? ' Reopen it when you want it on the careers page.' : ''));
    json_out(['ok' => true]);
}

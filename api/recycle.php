<?php
// Recycle Bin actions (HR Manager and above; deleting for good is HR Director only): restore an item, delete one for good, or empty a tab.
// Jobs can be restored here, but are never deleted for good (see the Jobs notes in README.md).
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

if (!in_array($action, ['restore', 'purge', 'empty'], true)) fail('Unknown action.', 400);
if ($action !== 'restore' && !can('recycle.purge')) fail('Only the ' . perm_role_label('recycle.purge') . ' can delete items for good. You can restore them instead.', 403);
if (!in_array($type, ['application', 'user', 'job'], true)) fail('Unknown item type.', 400);
if (!recycle_ready($type)) fail('The Recycle Bin is not set up yet. Run connection/recycle_bin.sql in SSMS once.', 500);
if ($type === 'job' && $action !== 'restore') fail('Roles are never deleted for good. You can restore this one.');

$names = ['application' => 'application', 'user' => 'user', 'job' => 'role'];
$noun = $names[$type];

// ---------------------------------------------------------------- restore
if ($action === 'restore') {
    if ($type === 'application') {
        $st = $pdo->prepare('SELECT applicant_name FROM dbo.apptrack_applications WHERE id = ? AND deleted_at IS NOT NULL');
        $st->execute([$id]);
        $label = $st->fetchColumn();
        if ($label === false) fail('That application is not in the Recycle Bin.', 404);
        try {
            $pdo->prepare('UPDATE dbo.apptrack_applications SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
        } catch (Throwable $e) {
            // The applicant has applied again for the same role since this one was deleted.
            if (is_unique_violation($e)) fail('This applicant already has a newer application for the same role that is still open, so this one cannot be restored as well. Reject or delete the newer one first, or keep this one in the bin.', 409);
            throw $e;
        }
        audit('Restored application', "#$id $label");
    } elseif ($type === 'user') {
        $st = $pdo->prepare('SELECT email, name FROM dbo.apptrack_users WHERE id = ? AND deleted_at IS NOT NULL');
        $st->execute([$id]);
        $u = $st->fetch();
        if (!$u) fail('That user is not in the Recycle Bin.', 404);
        $pdo->prepare('UPDATE dbo.apptrack_users SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
        $label = $u['name'];
        audit('Restored user', "#$id {$u['email']}");
    } else {
        $st = $pdo->prepare('SELECT title FROM dbo.apptrack_jobs WHERE id = ? AND deleted_at IS NOT NULL');
        $st->execute([$id]);
        $label = $st->fetchColumn();
        if ($label === false) fail('That role is not in the Recycle Bin.', 404);
        $dup = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE title = ? AND id <> ? AND deleted_at IS NULL');
        $dup->execute([$label, $id]);
        if ((int)$dup->fetchColumn() > 0) fail('A role with this title already exists. Rename that role first, then restore this one.');
        $pdo->prepare('UPDATE dbo.apptrack_jobs SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
        audit('Restored job', "#$id $label");
    }
    flash('success', ucfirst($noun) . ' "' . $label . '" was restored.' . ($type === 'job' ? ' Reopen it when you want it on the careers page.' : ''));
    json_out(['ok' => true]);
}

// ---------------------------------------------------------------- delete for good
$purge = $type === 'application' ? 'recycle_purge_application' : 'recycle_purge_user';

if ($action === 'purge') {
    $label = $purge($pdo, $id);
    if ($label === null) fail('That ' . $noun . ' is not in the Recycle Bin. Only items in the bin can be deleted for good.', 404);
    audit('Permanently deleted ' . $noun, $label);
    flash('success', ucfirst($noun) . ' deleted for good.');
    json_out(['ok' => true]);
}

// empty: everything of this type that is in the bin
$ids = $pdo->query('SELECT id FROM ' . RECYCLE_TABLES[$type] . ' WHERE deleted_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
$n = 0;
foreach ($ids as $rid) if ($purge($pdo, (int)$rid) !== null) $n++;
audit('Emptied Recycle Bin', "$n {$noun}" . ($n === 1 ? '' : 's') . ' deleted for good');
flash('success', $n === 0 ? 'The bin was already empty.' : "$n {$noun}" . ($n === 1 ? '' : 's') . ' deleted for good.');
json_out(['ok' => true]);

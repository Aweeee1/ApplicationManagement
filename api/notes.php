<?php
// Staff-only: the private note thread and the status history of one application.
//   GET  ?id=123                      -> { notes: [...], history: [...] }
//   POST action=add    id, body       -> adds a note
//   POST action=delete note_id        -> removes a note from the thread (its author, or HR Manager and above).
//                                        The note is archived, not erased, once connection/archive_update.sql has been run.
// Applicants never see any of this.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/applications.php';
require_once __DIR__ . '/../services/tracking.php';
require_login();

$pdo = db();
$hasNotes = tbl_ready('apptrack_notes');
$hasHistory = tbl_ready('apptrack_status_history');

function app_row(int $id): ?array {
    $st = db()->prepare('SELECT id, applicant_name FROM dbo.apptrack_applications WHERE id = ?' . rb_and('application'));
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = (int)($_GET['id'] ?? 0);
    if (!app_row($id)) json_out(['ok' => false, 'message' => 'Application not found.'], 404);
    $notes = []; $history = [];
    if ($hasNotes) {
        $st = $pdo->prepare('SELECT id, author_id, author_name, body, created_at FROM dbo.apptrack_notes WHERE application_id = ?' . rb_and('note') . ' ORDER BY created_at DESC, id DESC');
        $st->execute([$id]);
        $notes = $st->fetchAll();
    }
    if ($hasHistory) {
        $st = $pdo->prepare('SELECT from_status, to_status, changed_by_name, note, changed_at FROM dbo.apptrack_status_history WHERE application_id = ? ORDER BY changed_at DESC, id DESC');
        $st->execute([$id]);
        $history = $st->fetchAll();
    }
    json_out(['ok' => true, 'notes' => $notes, 'history' => $history, 'notes_ready' => $hasNotes, 'history_ready' => $hasHistory,
              'me' => (int)$_SESSION['user']['id'], 'can_delete_any' => can('applications.delete')]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!$hasNotes) json_out(['ok' => false, 'message' => 'Staff notes are not set up yet. Run connection/features_update.sql once.'], 500);
$action = $_POST['action'] ?? '';

if ($action === 'add') {
    $id = (int)($_POST['id'] ?? 0);
    $app = app_row($id);
    if (!$app) json_out(['ok' => false, 'message' => 'Application not found.'], 404);
    $body = trim((string)preg_replace("/\r\n?/", "\n", (string)($_POST['body'] ?? '')));
    if ($body === '') json_out(['ok' => false, 'message' => 'Write a note first.'], 422);
    if (mb_strlen($body) > 2000) json_out(['ok' => false, 'message' => 'That note is too long (2000 characters max).'], 422);
    $pdo->prepare('INSERT INTO dbo.apptrack_notes (application_id, author_id, author_name, body) VALUES (?,?,?,?)')
        ->execute([$id, $_SESSION['user']['id'], mb_substr($_SESSION['user']['name'], 0, 120), $body]);
    $nid = (int)$pdo->lastInsertId();
    audit('Added staff note', "#$id {$app['applicant_name']}");
    // The person in charge hears about notes others add (a short preview; the full note is in the panel).
    require_once __DIR__ . '/../services/notifications.php';
    notify_in_charge($id, 'note_added', 'New note', notify_actor() . ' added a note on ' . $app['applicant_name'] . ': "' . (mb_strlen($body) > 120 ? mb_substr($body, 0, 117) . '…' : $body) . '"');
    $row = $pdo->prepare('SELECT id, author_id, author_name, body, created_at FROM dbo.apptrack_notes WHERE id = ?');
    $row->execute([$nid]);
    json_out(['ok' => true, 'note' => $row->fetch()]);
}

if ($action === 'delete') {
    $nid = (int)($_POST['note_id'] ?? 0);
    $st = $pdo->prepare('SELECT n.id, n.author_id, n.application_id, a.applicant_name FROM dbo.apptrack_notes n JOIN dbo.apptrack_applications a ON a.id = n.application_id WHERE n.id = ?' . rb_and('note', 'n'));
    $st->execute([$nid]);
    $n = $st->fetch();
    if (!$n) json_out(['ok' => false, 'message' => 'Note not found.'], 404);
    if ((int)$n['author_id'] !== (int)$_SESSION['user']['id'] && !can('applications.delete'))
        json_out(['ok' => false, 'message' => 'You can only delete your own notes.'], 403);
    if (!recycle_ready('note'))
        json_out(['ok' => false, 'message' => 'Removing notes is switched off until connection/archive_update.sql has been run in SSMS, so no note is ever erased.'], 500);
    $pdo->prepare('UPDATE dbo.apptrack_notes SET deleted_at = SYSDATETIME(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL')->execute([$_SESSION['user']['id'], $nid]);
    audit('Archived staff note', "#{$n['application_id']} {$n['applicant_name']} (note #$nid, kept in the database)");
    json_out(['ok' => true]);
}

json_out(['ok' => false, 'message' => 'Unknown action.'], 400);

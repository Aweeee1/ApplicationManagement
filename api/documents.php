<?php
// Staff-only: the documents of one application, for the Documents section of the applicant popup.
//   GET  ?id=12                         -> { ready, documents: [...], kinds: [...], max_mb }
//   POST action=upload id, kind, file   -> stores the file and returns the new list
// Uploading a CV here also makes it the application's current CV (the older CV stays listed as a previous version).
// ID documents can only be opened or uploaded with the 'documents.view_id' permission.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/documents.php';
require_login();

function doc_app(int $id): ?array {
    $st = db()->prepare('SELECT id, applicant_name, source, cv_file, cv_name FROM dbo.apptrack_applications WHERE id = ?' . rb_and('application'));
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

// What the popup needs to draw the section and its upload form.
function doc_payload(int $appId): array {
    $kinds = [];
    foreach (doc_staff_kinds() as $k) $kinds[] = ['value' => $k, 'label' => doc_kind_label($k), 'accept' => '.' . implode(',.', doc_exts($k))];
    return ['ok' => true, 'ready' => docs_ready(), 'documents' => doc_list($appId), 'kinds' => $kinds, 'max_mb' => MAX_CV_MB,
            'id_note' => can('documents.view_id') ? null : 'ID documents can only be opened by ' . perm_role_label('documents.view_id') . ' or above.'];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = (int)($_GET['id'] ?? 0);
    if (!doc_app($id)) json_out(['ok' => false, 'message' => 'Application not found.'], 404);
    json_out(doc_payload($id));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
// A file bigger than PHP allows arrives as an empty request.
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) json_out(['ok' => false, 'message' => 'That file is too big. Please send a file under ' . MAX_CV_MB . ' MB.'], 413);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!docs_ready()) json_out(['ok' => false, 'message' => 'Documents are not set up yet. Run connection/documents_update.sql once.'], 500);
if (($_POST['action'] ?? '') !== 'upload') json_out(['ok' => false, 'message' => 'Unknown action.'], 400);

$id = (int)($_POST['id'] ?? 0);
$app = doc_app($id);
if (!$app) json_out(['ok' => false, 'message' => 'Application not found.'], 404);

$kind = (string)($_POST['kind'] ?? '');
if (!isset(DOC_KINDS[$kind])) json_out(['ok' => false, 'message' => 'Choose what kind of document this is.'], 422);
if (!doc_can_view($kind)) json_out(['ok' => false, 'message' => 'Uploading ID documents needs ' . perm_role_label('documents.view_id') . ' or above.'], 403);

$cnt = db()->prepare('SELECT COUNT(*) FROM dbo.apptrack_documents WHERE application_id = ?');
$cnt->execute([$id]);
if ((int)$cnt->fetchColumn() >= DOC_MAX_PER_APPLICATION) json_out(['ok' => false, 'message' => 'This application already has ' . DOC_MAX_PER_APPLICATION . ' documents, which is the limit.'], 422);

$up = $_FILES['file'] ?? null;
if (!$up || $up['error'] === UPLOAD_ERR_NO_FILE) json_out(['ok' => false, 'message' => 'Choose a file to upload.'], 422);
[$stored, $orig, $problem] = store_upload($up, doc_exts($kind));
if ($problem) json_out(['ok' => false, 'message' => $problem], 422);

try {
    db_tx(function (PDO $pdo) use ($app, $kind, $stored, $orig) {
        $previous = null;
        if ($kind === 'cv') {
            // The new CV becomes the application's current CV everywhere (list, dashboard, CV button).
            $previous = ['stored' => $app['cv_file'], 'orig' => $app['cv_name'], 'by' => $app['source'] === 'public' ? 'applicant' : 'staff'];
            $pdo->prepare('UPDATE dbo.apptrack_applications SET cv_file = ?, cv_name = ? WHERE id = ?')->execute([$stored, $orig, $app['id']]);
        }
        doc_record($pdo, (int)$app['id'], $kind, $stored, (string)$orig, 'staff', $previous);
    });
} catch (Throwable $e) {
    @unlink(cv_path($stored));   // nothing was saved, so the file is not needed
    throw $e;
}

if ($kind === 'cv') doc_after_cv_replaced($app['cv_file']);
audit('Uploaded document', "#$id {$app['applicant_name']}: " . doc_kind_label($kind) . " \"$orig\"");
json_out(doc_payload($id) + ['message' => doc_kind_label($kind) . ' uploaded.', 'cv_changed' => $kind === 'cv']);

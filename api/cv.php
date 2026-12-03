<?php
// Staff-only file delivery for CVs and every other applicant document. Sign-in is required, and every
// preview or download is written to the audit log. Preview requests (&view=1) are served inline;
// ordinary requests download the file.
//   ?id=12            -> the application's current CV (the CV buttons on the list and dashboard)
//   ?doc=34           -> one document from apptrack_documents (the Documents section of the applicant popup)
// ID documents also need the 'documents.view_id' permission (services/roles.php).
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/applications.php';
require_once __DIR__ . '/../services/documents.php';
require_login();

function file_fail(int $code, string $msg) { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($msg); }

$preview = isset($_GET['view']) && $_GET['view'] === '1';

if (isset($_GET['doc'])) {
    // ---- one document by its id
    if (!docs_ready()) file_fail(404, 'Documents are not set up yet.');
    $docId = (int)$_GET['doc'];
    $st = db()->prepare('SELECT d.id, d.application_id, d.kind, d.stored_name, d.original_name, a.applicant_name
                         FROM dbo.apptrack_documents d JOIN dbo.apptrack_applications a ON a.id = d.application_id
                         WHERE d.id = ?' . rb_and('application', 'a'));
    $st->execute([$docId]);
    $d = $st->fetch();
    if (!$d) file_fail(404, 'That document was not found.');
    if (!doc_can_view($d['kind'])) {
        audit('Blocked document access', "#{$d['application_id']} {$d['applicant_name']}: " . doc_kind_label($d['kind']) . " (document #$docId)");
        file_fail(403, 'Opening ID documents needs ' . perm_role_label('documents.view_id') . ' or above.');
    }
    $appId = (int)$d['application_id'];
    $stored = $d['stored_name'];
    $originalName = $d['original_name'];
    $what = doc_kind_label($d['kind']);
    $label = "#$appId {$d['applicant_name']}: $what \"$originalName\"";
    $action = $preview ? 'Previewed document' : 'Downloaded document';
} else {
    // ---- the application's current CV (unchanged behaviour)
    $appId = (int)($_GET['id'] ?? 0);
    $st = db()->prepare('SELECT applicant_name, cv_file, cv_name FROM dbo.apptrack_applications WHERE id = ?' . rb_and('application'));
    $st->execute([$appId]);
    $r = $st->fetch();
    if (!$r || !$r['cv_file']) file_fail(404, 'No CV is on file for this application.');
    $stored = $r['cv_file'];
    $originalName = $r['cv_name'] ?: '';
    $what = 'CV';
    $label = "#$appId {$r['applicant_name']}";
    $action = $preview ? 'Previewed CV' : 'Downloaded CV';
}

$path = cv_path($stored);
if (!is_file($path)) file_fail(404, 'The file for this ' . strtolower($what) . ' is missing from the server.');

$ext = doc_ext($stored);
if ($originalName === '') $originalName = ($what === 'CV' ? 'resume' : 'document') . ".$ext";
audit($action, $label);

header('Content-Type: ' . (DOC_MIME[$ext] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
$fallback = ($what === 'CV' ? 'resume' : 'document') . '.' . $ext;   // plain ASCII name for very old browsers
header('Content-Disposition: ' . ($preview ? 'inline' : 'attachment') . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($originalName));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);

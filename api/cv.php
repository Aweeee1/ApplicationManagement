<?php
// Staff-only CV delivery. Preview requests are served inline; ordinary requests download the file.
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/applications.php';
require_login();
$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare('SELECT applicant_name, cv_file, cv_name FROM dbo.apptrack_applications WHERE id = ?');
$st->execute([$id]);
$r = $st->fetch();
$path = $r && $r['cv_file'] ? cv_path($r['cv_file']) : '';
if ($path === '' || !is_file($path)) { http_response_code(404); exit('No CV is on file for this application.'); }
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = ['pdf' => 'application/pdf', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
$preview = isset($_GET['view']) && $_GET['view'] === '1';
if ($preview) {
    audit('Previewed CV', "#$id {$r['applicant_name']}");
} else {
    audit('Downloaded CV', "#$id {$r['applicant_name']}");
}
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
$originalName = $r['cv_name'] ?: "resume.$ext";
$disposition = $preview ? 'inline' : 'attachment';
header('Content-Disposition: ' . $disposition . '; filename="resume.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($originalName));
header('X-Content-Type-Options: nosniff');
readfile($path);

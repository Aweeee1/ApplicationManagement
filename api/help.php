<?php
// Public endpoint: "Check or update my application". The applicant enters the secret key they were given when they applied.
// A correct key always shows where the application is (status steps). While the key is still valid, the current
// details are also returned so they can be edited; after it expires the check is read-only.
define('IS_API', true);
set_exception_handler(function (Throwable $e) {   // any database or PHP failure still answers with JSON, and is logged
    error_log('help endpoint: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
    echo json_encode(['ok' => false, 'message' => 'The server had a problem checking your key. Please try again in a moment.']);
    exit;
});
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/secret.php';
require_once __DIR__ . '/../services/tracking.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!empty($_POST['website'])) json_out(['ok' => false, 'message' => 'That secret key is not right.'], 403);   // honeypot: bots fill this

$app = secret_require((string)($_POST['secret_key'] ?? ''), true);
$canEdit = (int)$app['key_valid'] === 1;
json_out(['ok' => true, 'can_edit' => $canEdit, 'expires' => $app['key_expires'], 'progress' => applicant_progress($app), 'application' => !$canEdit
    ? ['position' => $app['position'], 'applicant_name' => $app['applicant_name']]
    : [
    'applicant_name' => $app['applicant_name'], 'last_name' => $app['last_name'] ?? '', 'first_name' => $app['first_name'] ?? '',
    'middle_initial' => $app['middle_initial'] ?? '', 'email' => $app['email'], 'phone' => $app['phone'],
    'position' => $app['position'], 'notes' => $app['notes'], 'cv_name' => $app['cv_name'],
]]);
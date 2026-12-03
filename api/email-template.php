<?php
// Email templates for an application.
//   GET  ?id=12&code=interview_invite   -> the filled-in subject and body, ready to review
//   POST action=log (id, code, via)     -> records in the audit log that an email was prepared
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/tracking.php';
require_once __DIR__ . '/../services/email_templates.php';
require_login();

$id = (int)($_REQUEST['id'] ?? 0);
$code = (string)($_REQUEST['code'] ?? '');
if (!isset(EMAIL_TEMPLATES[$code])) json_out(['ok' => false, 'message' => 'Unknown email template.'], 404);
$need = EMAIL_TEMPLATES[$code]['needs'];
if ($need !== null && !can($need)) json_out(['ok' => false, 'message' => 'The ' . strtolower(EMAIL_TEMPLATES[$code]['name']) . ' email needs ' . perm_role_label($need) . ' or above.'], 403);

$st = db()->prepare('SELECT id, applicant_name, first_name, email, position FROM dbo.apptrack_applications WHERE id = ?' . rb_and('application'));
$st->execute([$id]);
$app = $st->fetch();
if (!$app) json_out(['ok' => false, 'message' => 'Application not found.'], 404);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
    $via = in_array($_POST['via'] ?? '', ['email app', 'copy'], true) ? $_POST['via'] : 'email app';
    audit('Prepared email', "#$id {$app['applicant_name']}: " . EMAIL_TEMPLATES[$code]['name'] . " ($via)");
    json_out(['ok' => true]);
}

$iv = tbl_ready('apptrack_interviews') ? interview_current($id) : null;
$mail = email_template_fill($code, $app, $iv);
json_out(['ok' => true, 'to' => $app['email'], 'subject' => $mail['subject'], 'body' => $mail['body'], 'missing' => $mail['missing']]);

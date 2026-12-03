<?php
// Applicant secret keys, for the Admin only (permission 'secrets.view' in services/roles.php).
//   POST action=view   id   -> the applicant's key (decrypted), when one is stored
//   POST action=reset  id   -> issues a new key (the old one stops working) and returns it; the change window
//                              starts again for SECRET_KEY_DAYS days. Used for applications whose key was never stored.
// Every look-up and reset is written to the audit log.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/secret.php';
require_perm('secrets.view');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!secret_store_ready()) json_out(['ok' => false, 'message' => 'Saving secret keys is not set up yet. Run connection/secret_keys_update.sql in SSMS once.'], 500);

$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$st = db()->prepare("SELECT id, applicant_name, source, secret_key_enc, FORMAT(secret_expires_at, 'MMMM d, yyyy, h:mm tt', 'en-US') AS expires,
                            CASE WHEN secret_expires_at > GETDATE() THEN 1 ELSE 0 END AS valid
                     FROM dbo.apptrack_applications WHERE id = ?");   // archived applications too: an applicant may still ask
$st->execute([$id]);
$app = $st->fetch();
if (!$app) json_out(['ok' => false, 'message' => 'Application not found.'], 404);

if ($action === 'view') {
    $key = secret_decrypt($app['secret_key_enc']);
    if ($key === null) json_out(['ok' => true, 'stored' => false, 'message' => $app['source'] === 'public'
        ? 'This key was not saved: the applicant applied before keys were stored. Issue a new key if they need one.'
        : 'This application was added by staff, so it has no key yet. Issue one if the applicant needs it.']);
    audit('Viewed secret key', "#$id {$app['applicant_name']}");
    json_out(['ok' => true, 'stored' => true, 'key' => $key, 'expires' => $app['expires'], 'valid' => (int)$app['valid'] === 1]);
}

if ($action === 'reset') {
    $key = secret_new();
    db()->prepare('UPDATE dbo.apptrack_applications SET secret_hash = ?, secret_key_enc = ?, secret_expires_at = DATEADD(DAY, ' . (int)SECRET_KEY_DAYS . ', GETDATE()) WHERE id = ?')
        ->execute([secret_hash($key), secret_encrypt($key), $id]);
    $exp = db()->prepare("SELECT FORMAT(secret_expires_at, 'MMMM d, yyyy, h:mm tt', 'en-US') FROM dbo.apptrack_applications WHERE id = ?");
    $exp->execute([$id]);
    audit('Issued new secret key', "#$id {$app['applicant_name']} (the old key no longer works)");
    json_out(['ok' => true, 'stored' => true, 'key' => $key, 'expires' => $exp->fetchColumn(), 'valid' => true, 'reset' => true]);
}

json_out(['ok' => false, 'message' => 'Unknown action.'], 400);

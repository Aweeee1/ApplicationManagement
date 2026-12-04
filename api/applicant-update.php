<?php
// Public endpoint: applicants can update their application using their secret key.

define('IS_API', true);
set_exception_handler(function (Throwable $e) {   // any database or PHP failure still answers with JSON, and is logged
    error_log('help endpoint: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
    echo json_encode(['ok' => false, 'message' => 'The server had a problem checking your key. Please try again in a moment.']);
    exit;
});

require __DIR__ . '/../auth/session.php';

require_once __DIR__ . '/../services/applications.php';
require_once __DIR__ . '/../services/secret.php';
require_once __DIR__ . '/../services/notifications.php';
require_once __DIR__ . '/../services/documents.php';
require_once __DIR__ . '/../connection/jobs.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

// Detect oversized POST requests.
if (
    empty($_POST) &&
    empty($_FILES) &&
    (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
) {
    json_out([
        'ok' => false,
        'message' => 'That file is too big. Please send a file under ' . MAX_CV_MB . ' MB.'
    ], 413);
}

// CSRF validation.
if (!csrf_ok()) {
    json_out([
        'ok' => false,
        'message' => 'Your session expired. Refresh the page and try again.'
    ], 419);
}

// Validate secret key.
$app = secret_require(
    (string)($_POST['secret_key'] ?? '')
);

// A withdrawn or rejected application is closed: its details can no longer be changed.
if (in_array($app['status'], ['Withdrawn', 'Rejected'], true)) {
    json_out([
        'ok' => false,
        'message' => 'This application is closed, so its details can no longer be changed. You are welcome to apply again on the careers page.'
    ], 409);
}

// Allowed positions.
$roles = array_column(jobs(), 'title');
$roles[] = $app['position'];

// Validate submitted information.
[$f, $err] = clean_application([
    'last_name' => $_POST['last_name'] ?? '',
    'first_name' => $_POST['first_name'] ?? '',
    'middle_initial' => $_POST['middle_initial'] ?? '',
    'email' => $_POST['email'] ?? '',
    'phone' => $_POST['phone'] ?? '',
    'position' => $_POST['position'] ?? $app['position'],
    'notes' => $_POST['notes'] ?? '',
    'status' => $app['status']
], true);   // true = three-part name and digits-only phone

if (!in_array($f['position'], $roles, true)) {
    $err[] = 'Choose one of the open roles.';
}

if ($err) {
    json_out([
        'ok' => false,
        'message' => implode(' ', $err)
    ], 422);
}

// Preserve existing CV unless replaced.
$cvFile = $app['cv_file'];
$cvName = $app['cv_name'];

$newCv = false;

$up = $_FILES['cv'] ?? null;

if ($up && $up['error'] !== UPLOAD_ERR_NO_FILE) {

    [$stored, $orig, $problem] = store_cv($up);

    if ($problem) {
        json_out([
            'ok' => false,
            'message' => $problem
        ], 422);
    }

    $cvFile = $stored;
    $cvName = $orig;
    $newCv = true;

}

// Detect modified fields.
$labels = [
    'applicant_name' => 'name',
    'email' => 'email',
    'phone' => 'phone',
    'position' => 'position',
    'notes' => 'about me'
];

$changed = [];

foreach ($labels as $k => $label) {

    if ((string)$f[$k] !== (string)$app[$k]) {
        $changed[] = $label;
    }

}

if ($newCv) {
    $changed[] = 'CV';
}

// No changes: do not create a notification.
if (!$changed) {

    json_out([
        'ok' => true,
        'changed' => false,
        'message' => 'Nothing was changed. Edit a detail and save again, or close this page.'
    ]);

}

$pdo = db();

// The new details and the role link are saved together, or not at all.
try {

    db_tx(function (PDO $pdo) use ($f, $cvFile, $cvName, $app, $newCv) {

        $pdo->prepare("
            UPDATE dbo.apptrack_applications

            SET
                applicant_name = ?,
                last_name = ?,
                first_name = ?,
                middle_initial = ?,
                email = ?,
                phone = ?,
                position = ?,
                notes = ?,
                cv_file = ?,
                cv_name = ?,
                self_updated_at = GETDATE()

            WHERE id = ?
        ")->execute([
            $f['applicant_name'],
            $f['last_name'],
            $f['first_name'],
            $f['middle_initial'],
            $f['email'],
            $f['phone'],
            $f['position'],
            $f['notes'],
            $cvFile,
            $cvName,
            $app['id']
        ]);

        // Keep the role link in step if the applicant chose a different role.
        job_link_application((int)$app['id'], $f['position']);

        // A new CV becomes the current one; the replaced CV stays listed for staff as an older version.
        if ($newCv) {
            doc_record($pdo, (int)$app['id'], 'cv', $cvFile, (string)$cvName, 'applicant',
                ['stored' => $app['cv_file'] ?? null, 'orig' => $app['cv_name'] ?? null, 'by' => ($app['source'] ?? '') === 'public' ? 'applicant' : 'staff']);
        }
    });

} catch (Throwable $e) {

    if ($newCv) {
        @unlink(cv_path($cvFile));
    }

    // The new email and role would match another application of theirs that is still open.
    if (is_unique_violation($e)) {
        json_out([
            'ok' => false,
            'message' => 'You already have an application for ' . $f['position'] . ' with this email address that is still being looked at. Choose a different role, or keep your current details.'
        ], 409);
    }

    throw $e;

}

// The replaced CV is kept as an older version when the documents table exists (deleted otherwise, as before).
if ($newCv) {
    doc_after_cv_replaced($app['cv_file'] ?? null);
}

// Audit log.
audit(
    'Applicant updated details',
    "#{$app['id']} {$f['applicant_name']}: " . implode(', ', $changed),
    ['id' => null, 'name' => $f['applicant_name']]
);

// Create administrator notification.
// Tell HR, and the person in charge (once, even if they are also in HR).
$inCharge = in_charge_of((int)$app['id']);
notify_admins(
    (int)$app['id'],
    'applicant_updated',
    'Applicant updated their application',
    $f['applicant_name'] .
    ' updated: ' . implode(', ', $changed) . '.',
    [$inCharge]
);
if ($inCharge) notify_user($inCharge, (int)$app['id'], 'applicant_updated', 'Your applicant updated their details', $f['applicant_name'] . ' updated: ' . implode(', ', $changed) . '.');

// Return success.
json_out([
    'ok' => true,
    'changed' => true,
    'cv_name' => $cvName,
    'message' => 'Your changes were saved. Our team can see them now. Your secret key still works until ' . $app['key_expires'] . '.'
]);
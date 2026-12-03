<?php
// Public endpoint: anyone can submit an application with a CV or resume.

define('IS_API', true);

require __DIR__ . '/../auth/session.php';

require_once __DIR__ . '/../services/applications.php';
require_once __DIR__ . '/../services/secret.php';
require_once __DIR__ . '/../services/notifications.php';
require_once __DIR__ . '/../services/tracking.php';
require_once __DIR__ . '/../services/duplicates.php';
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

// Honeypot protection.
if (!empty($_POST['website'])) {
    json_out([
        'ok' => true,
        'message' => 'Thank you. We received your application.'
    ]);
}

// Rate limiting.
if ($w = throttle_wait('apply-ip', client_ip(), 5, 60)) {
    json_out([
        'ok' => false,
        'message' => 'Too many applications from this device. Please try again in ' . wait_text($w) . '.'
    ], 429);
}

if (time() - ($_SESSION['last_apply'] ?? 0) < 30) {
    json_out([
        'ok' => false,
        'message' => 'Please wait a few seconds before sending another application.'
    ], 429);
}

// Validate application fields.
[$f, $err] = clean_application($_POST, true);   // true = three-part name and digits-only phone

if ($err) {
    json_out([
        'ok' => false,
        'message' => implode(' ', $err)
    ], 422);
}

// Only roles that are open right now can be applied for (a closed role or one past its closing date is refused).
if (!in_array($f['position'], job_titles(), true)) {
    json_out([
        'ok' => false,
        'message' => 'That role is not open for applications right now. Please choose a role from the careers page.'
    ], 422);
}

// The same email address cannot apply twice for the same role (a Rejected or Withdrawn application does not count, so people can re-apply).
// A matching phone number alone is accepted; staff see a "Possible duplicate" badge on the list instead.
if (DUPLICATE_BLOCK_PUBLIC) {
    foreach (find_duplicates($f['email'], '', $f['position']) as $dup) {
        if (in_array($dup['status'], ['Rejected', 'Withdrawn'], true)) continue;   // closed applications do not block a new one
        json_out([
            'ok' => false,
            'duplicate' => true,
            'message' => 'It looks like you have already applied for ' . $f['position'] . ' with this email address, and your application is still being looked at, so there is no need to send it again. If you need to change something, use the secret key you were given when you applied.'
        ], 409);
    }
}

// Handle CV upload.
$cv = [null, null];

$up = $_FILES['cv'] ?? null;

if ($up && $up['error'] !== UPLOAD_ERR_NO_FILE) {

    [$stored, $orig, $problem] = store_cv($up);

    if ($problem) {
        json_out([
            'ok' => false,
            'message' => $problem
        ], 422);
    }

    $cv = [$stored, $orig];

} elseif (CV_REQUIRED) {

    json_out([
        'ok' => false,
        'message' => 'Please attach your CV or resume.'
    ], 422);

}

// Generate the applicant's one-time secret key.
$pdo = db();

$key = secret_new();

// The application, its role link and the first status-history line are saved in one transaction,
// so a failure part-way never leaves an application without its history.
try {

    $id = db_tx(function (PDO $pdo) use ($f, $cv, $key) {

        $pdo->prepare("
            INSERT INTO dbo.apptrack_applications
            (
                applicant_name,
                last_name,
                first_name,
                middle_initial,
                email,
                phone,
                position,
                status,
                notes,
                source,
                cv_file,
                cv_name,
                secret_hash,
                secret_expires_at
            )
            VALUES (
                ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, 'public', ?, ?, ?,
                DATEADD(DAY, " . (int)SECRET_KEY_DAYS . ", GETDATE())
            )
        ")->execute([
            $f['applicant_name'],
            $f['last_name'],
            $f['first_name'],
            $f['middle_initial'],
            $f['email'],
            $f['phone'],
            $f['position'],
            $f['notes'],
            $cv[0],
            $cv[1],
            secret_hash($key)
        ]);

        // Retrieve the newly created application ID.
        $id = (int)$pdo->lastInsertId();

        // Keep an encrypted copy of the key, so the Admin can look it up if the applicant loses it.
        secret_store($pdo, $id, $key);

        // Remember which role this application is for.
        job_link_application($id, $f['position']);

        // First line of the status history.
        status_log($id, null, 'Pending', 'Application received from the careers page', ['id' => null, 'name' => $f['applicant_name'] . ' (applicant)']);

        // The CV is also listed in the applicant's documents.
        if ($cv[0]) {
            doc_record($pdo, $id, 'cv', $cv[0], (string)$cv[1], 'applicant');
        }

        return $id;
    });

} catch (Throwable $e) {

    if ($cv[0]) {
        @unlink(cv_path($cv[0]));
    }

    // Two copies sent at the same moment both pass the duplicate check above; the unique index
    // (connection/integrity_update.sql) lets only the first one in. The second gets the usual friendly answer.
    if (is_unique_violation($e)) {
        json_out([
            'ok' => false,
            'duplicate' => true,
            'message' => 'It looks like you have already applied for ' . $f['position'] . ' with this email address, and your application is still being looked at, so there is no need to send it again. If you need to change something, use the secret key you were given when you applied.'
        ], 409);
    }

    throw $e;

}

// Create the administrator notification.
notify_admins(
    $id,
    'new_application',
    'New application received',
    $f['applicant_name'] .
    ' submitted an application for ' .
    $f['position'] . '.'
);

// Retrieve secret-key expiration date.
$exp = $pdo->query("
    SELECT FORMAT(
        secret_expires_at,
        'MMMM d, yyyy, h:mm tt',
        'en-US'
    )
    FROM dbo.apptrack_applications
    WHERE id = $id
")->fetchColumn();

// Audit logging.
audit(
    'Public application',
    "#$id {$f['applicant_name']} ({$f['position']})" .
    ($cv[0] ? ' + CV' : ''),
    ['id' => null, 'name' => $f['applicant_name']]
);

// Update rate-limit information.
$_SESSION['last_apply'] = time();

throttle_hit('apply-ip', client_ip());

// Return the secret key to the applicant. The database keeps its hash and an encrypted copy (services/secret.php).
json_out([
    'ok' => true,
    'message' => 'Thank you. We received your application and CV, and will be in touch.',
    'secret_key' => $key,
    'expires' => $exp,
    'position' => $f['position']
]);
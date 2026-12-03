<?php
// API replies must be pure JSON. Anything printed before the answer (a PHP warning, a stray space or byte-order mark
// in a file) is held back here and thrown away by json_out(), which also writes it to the PHP error log.
if (defined('IS_API')) ob_start();
// PHP warnings are written to a log file, never into a reply. On IIS, warnings that go to the default error output
// are added to the end of the page, which breaks the JSON that the forms read.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if ((string)ini_get('error_log') === '') ini_set('error_log', rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'apptrack-php-errors.log');

require_once __DIR__ . '/../connection/config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../services/helpers.php';
require_once __DIR__ . '/../services/audit.php';
require_once __DIR__ . '/../services/avatar.php';
require_once __DIR__ . '/../services/recycle.php';
require_once __DIR__ . '/../services/roles.php';

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

session_name('lrn_session');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Strict',
    'secure' => $https,
    'path' => '/'
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

security_headers();

// Pages (not the JSON APIs): an unexpected error shows a friendly page instead of a PHP error, and is logged.
if (!defined('IS_API')) {
    set_exception_handler(function (Throwable $e) {
        error_log('Page error on ' . ($_SERVER['REQUEST_URI'] ?? '?') . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        require_once __DIR__ . '/../components/error-page.php';
        $db = $e instanceof PDOException || $e->getPrevious() instanceof PDOException;
        render_error_page(500, $db ? 'We cannot reach the database right now' : 'Something went wrong on our side',
            $db ? 'The page needs the database, which did not answer. Please try again in a minute. If it keeps happening, check that the database server is running.'
                : 'The page could not be shown just now. Please try again in a moment. If it keeps happening, tell the system administrator what you were doing.',
            !empty($_SESSION['user']));
    });
}

/**
 * Check if current user is an administrator
 */
function is_admin(): bool
{
    return ($_SESSION['user']['role'] ?? '') === 'admin';
}

/**
 * Require user login
 */
function require_login(): void
{
    if (!empty($_SESSION['user'])) {
        return;
    }

    if (defined('IS_API')) {
        json_out([
            'ok' => false,
            'message' => 'Please sign in again.'
        ], 401);
    }

    redirect(url('auth/login.php'));
}

/**
 * Require administrator access
 */
function require_admin(): void
{
    require_login();

    if (is_admin()) {
        return;
    }

    if (defined('IS_API')) {
        json_out([
            'ok' => false,
            'message' => 'Administrators only.'
        ], 403);
    }

    flash('danger', 'Only administrators can open that page.');

    redirect(url('pages/dashboard.php'));
}

/**
 * Validate active user session
 */
if (!empty($_SESSION['user'])) {

    $st = db()->prepare("
        SELECT id, name, email, role, status, prefs
        FROM dbo.apptrack_users
        WHERE id = ?
    " . rb_and('user'));

    $st->execute([$_SESSION['user']['id']]);

    $u = $st->fetch();

    $reason = null;

    if (time() - ($_SESSION['last'] ?? time()) > IDLE_LIMIT) {

        $idleMin = (int)round(IDLE_LIMIT / 60);   // follows IDLE_LIMIT in connection/config.php

        audit('Auto logout', "Session idle for $idleMin minutes");

        $reason = "You were signed out after $idleMin minutes of inactivity.";

    } elseif (
        time() - ($_SESSION['started'] ?? time())
        > SESSION_MAX_HOURS * 3600
    ) {

        audit(
            'Auto logout',
            'Session reached its ' . SESSION_MAX_HOURS . ' hour limit'
        );

        $reason = 'For your security, please sign in again.';

    } elseif (!$u || $u['status'] !== 'active') {

        $reason = 'Your account is no longer active.';
    }

    if ($reason !== null) {

        session_unset();

        session_regenerate_id(true);

        if (defined('IS_API')) {
            json_out([
                'ok' => false,
                'message' => $reason
            ], 401);
        }

        flash('warning', $reason);

        redirect(url('auth/login.php'));
    }

    $_SESSION['user'] = [
        'id' => $u['id'],
        'name' => $u['name'],
        'email' => $u['email'],
        'role' => $u['role'],
        'prefs' => prefs_clean(
            json_decode((string) $u['prefs'], true)
        )
    ];

    $_SESSION['last'] = time();
}
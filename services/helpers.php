<?php
// Contact numbers are Philippine mobile numbers: 11 digits starting with 09 (for example 09171234567).
// phone_normalize() also turns +63 917 123 4567, 63-917-123-4567 or 0917 123 4567 into 09171234567.
const PHONE_RULE_TEXT = '11 digits starting with 09, for example 09171234567';
function phone_normalize(string $p): string {
    $d = preg_replace('/\D/', '', $p);
    if (strlen($d) === 12 && str_starts_with($d, '639')) $d = '0' . substr($d, 2);   // +63 917... -> 0917...
    elseif (strlen($d) === 10 && str_starts_with($d, '9')) $d = '0' . $d;              // 917... -> 0917...
    return $d;
}
function phone_ok(string $p): bool { return (bool)preg_match('/^09\d{9}$/', $p); }
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function url(string $path = ''): string { return BASE_URL . '/' . ltrim($path, '/'); }
function redirect(string $to) { header('Location: ' . $to); exit; }
function flash(string $type, string $msg): void { $_SESSION['flash'] = [$type, $msg]; }
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_ok(): bool { return hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? ''); }
// ---------------------------------------------------------------- dates
// One date style across the whole system: "4 Dec 2026", "4 Dec 2026, 9:55 AM" and "9:55 AM".
// Accepts a database value ("2026-12-04 09:55:00"), a timestamp, or null (gives '').
function fmt_ts($v): ?int {
    if ($v === null || $v === '') return null;
    $t = is_int($v) ? $v : strtotime((string)$v);
    return $t ?: null;
}
function fmt_date($v): string     { $t = fmt_ts($v); return $t ? date('j M Y', $t) : ''; }
function fmt_datetime($v): string { $t = fmt_ts($v); return $t ? date('j M Y, g:i A', $t) : ''; }
function fmt_time($v): string     { $t = fmt_ts($v); return $t ? date('g:i A', $t) : ''; }

function json_out(array $data, int $code = 200) {
    // Never answer while a transaction is still open: whatever it started is undone, so nothing is half-saved.
    if (!empty($GLOBALS['db_tx_open'])) { try { $p = db(); if ($p->inTransaction()) $p->rollBack(); } catch (Throwable $e) {} $GLOBALS['db_tx_open'] = false; }
    // Drop anything printed before the answer (see auth/session.php), so the reply is always valid JSON.
    while (ob_get_level() > 0) {
        $junk = (string)ob_get_clean();
        if (trim($junk) !== '') error_log('json_out: discarded output before JSON: ' . mb_substr(trim(strip_tags($junk)), 0, 800));
    }
    // IIS (the company server) swaps PHP's 4xx replies for its own HTML error page, so the browser never sees the
    // message ("error 422" instead of "Please enter a mobile number that starts with 09"). There, a refused request is
    // answered as 200 with ok:false, which every page already checks. 401 (signed out) keeps its code: pages use it to
    // go to the sign-in page. The real code is still sent in the X-App-Status header for debugging.
    if ($code >= 400 && $code < 500 && $code !== 401 && stripos((string)($_SERVER['SERVER_SOFTWARE'] ?? ''), 'iis') !== false) {
        header('X-App-Status: ' . $code);
        $data += ['status' => $code];
        $code = 200;
    }
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ---------------------------------------------------------------- transactions
// Runs $fn inside one database transaction: either every write in it is saved, or none of them is.
// If a transaction is already open, $fn simply joins it (so these calls can be nested safely).
function db_tx(callable $fn) {
    $pdo = db();
    if ($pdo->inTransaction()) return $fn($pdo);
    $pdo->beginTransaction();
    $GLOBALS['db_tx_open'] = true;
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        $GLOBALS['db_tx_open'] = false;
    }
}

// True when a database error means a unique index refused the row (SQL Server errors 2601 and 2627).
function is_unique_violation(Throwable $e): bool {
    for ($x = $e; $x; $x = $x->getPrevious()) {
        if ($x instanceof PDOException) {
            $native = (int)($x->errorInfo[1] ?? 0);
            if (in_array($native, [2601, 2627], true)) return true;
            if (stripos($x->getMessage(), 'duplicate key') !== false) return true;
        }
    }
    return false;
}

// The same message wherever the unique "one active public application per email and role" index refuses a row.
const DUPLICATE_APPLICATION_MSG = 'This email address already has an application for this role that is still being looked at, so it cannot be saved twice. Open the existing application instead.';

// "#1, #2, #3 … and 40 more": keeps long ID lists in the audit log readable and inside the column.
function id_list(array $ids, int $show = 25): string {
    $ids = array_values($ids);
    $head = '#' . implode(', #', array_slice($ids, 0, $show));
    return count($ids) > $show ? $head . ' … and ' . (count($ids) - $show) . ' more' : $head;
}
// Display settings each signed-in person can change in the Customize panel: text size, brightness and accent colour.
// Everything else (lettering, spacing, corners, contrast, movement) is fixed by the design. Those keys are still
// returned with their standard values, so older saved settings and the page attributes keep working.
const PREF_ACCENTS = ['Blush' => '#f4b6cc', 'Rose' => '#9f1239', 'Indigo' => '#4338ca', 'Emerald' => '#047857', 'Ocean' => '#0369a1'];
// Accent colours that were offered before, and the closest colour that is kept.
const PREF_ACCENTS_RETIRED = ['#a16207' => '#9f1239', '#0f766e' => '#047857', '#7e22ce' => '#4338ca', '#475569' => '#0369a1'];
const PREF_CHOICES = ['theme' => ['light', 'dark', 'auto'], 'size' => ['100', '115', '130']];
const PREF_FIXED = ['font' => 'inter', 'space' => 'cozy', 'corners' => 'round', 'contrast' => '0', 'motion' => '0'];
// Only listed values are ever accepted, so a saved setting can never inject anything into a page.
function prefs_clean($in): array {
    $o = ['theme' => 'dark', 'size' => '100', 'accent' => '#f4b6cc'] + PREF_FIXED;
    if (!is_array($in)) return $o;
    if (isset($in['size']) && (string)$in['size'] === '150') $in['size'] = '130';   // "Largest" was removed: use the largest size kept
    foreach (PREF_CHOICES as $k => $ok) if (isset($in[$k]) && in_array((string)$in[$k], $ok, true)) $o[$k] = (string)$in[$k];
    $acc = isset($in['accent']) ? (string)$in['accent'] : '';
    $acc = PREF_ACCENTS_RETIRED[$acc] ?? $acc;
    if (in_array($acc, PREF_ACCENTS, true)) $o['accent'] = $acc;
    return $o;
}
// Text color that stays readable on top of the accent color (light accents need dark text).
function pref_on(string $accent): string { return $accent === '#f4b6cc' ? '#1a0a10' : '#ffffff'; }
// CSS-friendly name for a status: "Scheduled for Interview" -> "scheduled-for-interview" (used for the st-... colour classes).
function status_slug(string $status): string { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($status)), '-'); }
function badge(string $status): string {
    $c = ['Pending' => 'secondary', 'Reviewed' => 'info', 'Shortlisted' => 'primary', 'Scheduled for Interview' => 'warning', 'Interviewed' => 'primary', 'Accepted' => 'success', 'Rejected' => 'danger', 'Withdrawn' => 'secondary',
          'active' => 'success', 'disabled' => 'secondary', 'pending' => 'warning', 'admin' => 'dark', 'staff' => 'light', 'hr_manager' => 'primary', 'hr_supervisor' => 'info', 'hr_officer' => 'secondary'];
    $i = ['Pending' => 'hourglass-split', 'Reviewed' => 'clipboard-check', 'Shortlisted' => 'star', 'Scheduled for Interview' => 'calendar-event', 'Interviewed' => 'chat-dots', 'Accepted' => 'check-circle', 'Rejected' => 'x-circle', 'Withdrawn' => 'box-arrow-left',
          'active' => 'check-circle', 'disabled' => 'slash-circle', 'pending' => 'hourglass-split', 'admin' => 'shield-check', 'staff' => 'person', 'hr_manager' => 'briefcase', 'hr_supervisor' => 'person-lines-fill', 'hr_officer' => 'person-check']; // icon + word, so color is never the only clue
    // Application stages also get their own colour class (bs-pending, bs-accepted, ...), set in styles/admin.css.
    $stage = in_array($status, STATUSES, true) ? ' bs-' . status_slug($status) : '';
    return '<span class="badge text-bg-' . ($c[$status] ?? 'secondary') . $stage . '"><i class="bi bi-' . ($i[$status] ?? 'circle') . ' me-1" aria-hidden="true"></i>' . e(isset(ROLES[$status]) ? role_label($status) : ucfirst($status)) . '</span>';
}

// ---------------------------------------------------------------- security helpers
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? ''; } // never trust X-Forwarded-For unless you run behind your own proxy

function nonce(): string { return $GLOBALS['csp_nonce'] ??= base64_encode(random_bytes(16)); }

// Browser-side protections: no framing, no MIME sniffing, only known script/style sources.
function security_headers(): void {
    if (headers_sent()) return;
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net 'nonce-" . nonce() . "'; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com; "
        . "img-src 'self' data: blob:; frame-src 'self' blob:; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') header('Strict-Transport-Security: max-age=15552000');
    if (!defined('IS_API')) { header('Cache-Control: no-store'); } // pages with private data are never cached
}

function hash_pw(string $pw): string { return password_hash($pw, PASSWORD_DEFAULT, ['cost' => 12]); }

// Returns a list of friendly problems (empty = password is acceptable).
// Length is what makes passwords strong, so there are no "must contain a symbol" rules; a short sentence works well.
function password_problems(string $pw, string $email = '', string $name = ''): array {
    $p = [];
    if (mb_strlen($pw) < MIN_PASSWORD) $p[] = 'Use at least ' . MIN_PASSWORD . ' characters. A short sentence is easy to remember and hard to guess.';
    if (strlen($pw) > 72) $p[] = 'That password is too long. Please use 72 characters or fewer.';
    $low = mb_strtolower($pw);
    $common = ['password', 'password1', 'password123', '1234567890', '123456789', 'qwertyuiop', 'qwerty123', 'iloveyou', 'welcome123', 'admin12345',
               'letmein123', 'abc1234567', 'larosenoire', 'rosenoire1', '0123456789', 'passw0rd12', 'password12', 'password!23', 'qwertyuiop1', '1q2w3e4r5t', 'iloveyou123', 'welcome1234', 'changeme123', 'administrator', 'letmein1234', 'monkey12345', 'football123', 'sunshine123'];
    if (str_contains($low, 'rosenoire') || str_contains($low, 'password')) $p[] = 'Please do not use the word "password" or the restaurant name in your password.';
    if (in_array($low, $common, true) || preg_match('/^(.)\1+$/u', $pw) || str_contains('01234567890123456789', $low) || str_contains('abcdefghijklmnopqrstuvwxyz', $low))
        $p[] = 'That password is too easy to guess. Try a few unrelated words instead.';
    $local = mb_strtolower(explode('@', $email)[0] ?? '');
    if (mb_strlen($local) >= 4 && str_contains($low, $local)) $p[] = 'Please do not use your email address inside your password.';
    foreach (preg_split('/\s+/', mb_strtolower(trim($name))) ?: [] as $part)
        if (mb_strlen($part) >= 4 && str_contains($low, $part)) { $p[] = 'Please do not use your name inside your password.'; break; }
    return $p;
}

// ---- Rate limiting (stored in the database so it survives new sessions and cookie clearing) ----
function throttle_hit(string $kind, string $ident): void {
    db()->prepare('INSERT INTO dbo.apptrack_login_attempts (kind, ident) VALUES (?, ?)')->execute([$kind, mb_substr($ident, 0, 190)]);
    if (random_int(1, 50) === 1) db()->exec('DELETE FROM dbo.apptrack_login_attempts WHERE created_at < DATEADD(DAY, -2, GETDATE())');
}
// Seconds until the limit lifts (0 = not limited): $max hits inside the last $minutes minutes.
function throttle_wait(string $kind, string $ident, int $max, int $minutes): int {
    // SQL Server: DATEADD/DATEDIFF replace INTERVAL/UNIX_TIMESTAMP, and OFFSET ... FETCH replaces LIMIT ... OFFSET.
    // The two numbers are cast to int and written into the SQL (not bound), so DATEADD always gets a real integer.
    $secs = (int)($minutes * 60);
    $mins = (int)$minutes;
    $st = db()->prepare('SELECT DATEDIFF(SECOND, GETDATE(), DATEADD(SECOND, ' . $secs . ', created_at)) AS wait_s FROM dbo.apptrack_login_attempts
                         WHERE kind = ? AND ident = ? AND created_at > DATEADD(MINUTE, -' . $mins . ', GETDATE())
                         ORDER BY id DESC OFFSET ' . max(0, (int)$max - 1) . ' ROWS FETCH NEXT 1 ROWS ONLY');
    $st->execute([$kind, mb_substr($ident, 0, 190)]);
    $r = $st->fetchColumn();
    return $r === false ? 0 : max(1, (int)$r);
}
function throttle_count(string $kind, string $ident, int $minutes): int {
    $st = db()->prepare('SELECT COUNT(*) FROM dbo.apptrack_login_attempts WHERE kind = ? AND ident = ? AND created_at > DATEADD(MINUTE, -' . (int)$minutes . ', GETDATE())');
    $st->execute([$kind, mb_substr($ident, 0, 190)]);
    return (int)$st->fetchColumn();
}
function throttle_clear(string $kind, string $ident): void {
    db()->prepare('DELETE FROM dbo.apptrack_login_attempts WHERE kind = ? AND ident = ?')->execute([$kind, mb_substr($ident, 0, 190)]);
}
function wait_text(int $s): string { return $s >= 90 ? ceil($s / 60) . ' minutes' : $s . ' seconds'; }

// "7 days ago" -> "1 week ago", for the careers page.
function ago(int $days): string {
    if ($days < 1) return 'today';
    if ($days === 1) return '1 day ago';
    if ($days < 7) return "$days days ago";
    if ($days < 30) { $w = intdiv($days, 7); return $w . ($w === 1 ? ' week' : ' weeks') . ' ago'; }
    $m = intdiv($days, 30); return $m . ($m === 1 ? ' month' : ' months') . ' ago';
}
<?php
// Sending email (Gmail through PHPMailer, settings in connection/mail_config.php).
//   mail_send()       sends one email and writes it to dbo.apptrack_email_log (when that table exists)
//   interview_mail()  tells the applicant their interview was booked, moved or cancelled
// An email that cannot be sent never stops the change that triggered it: the change is saved, and the
// person who made it sees a short note that the applicant could not be emailed.
require_once __DIR__ . '/../lib/PHPMailer/Exception.php';
require_once __DIR__ . '/../lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../lib/PHPMailer/SMTP.php';
if (is_file(__DIR__ . '/../connection/mail_config.php')) require_once __DIR__ . '/../connection/mail_config.php';

use PHPMailer\PHPMailer\PHPMailer;

// 'off' (not set up), 'test' (log only) or 'live'.
function mail_mode(): string {
    if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) return 'off';
    if (defined('MAIL_TEST_MODE') && MAIL_TEST_MODE) return 'test';
    return (MAIL_USER !== '' && MAIL_PASS !== '' && MAIL_FROM !== '') ? 'live' : 'off';
}

// Returns [true, ''] when sent (or logged in test mode), [false, reason] otherwise.
function mail_send(string $to, string $toName, string $subject, string $text, string $html, ?int $appId = null, string $code = ''): array {
    $mode = mail_mode();
    if ($mode === 'off') return [false, 'email is not set up'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return [false, 'the email address is not valid'];

    $logId = null;
    if (function_exists('tbl_ready') && tbl_ready('apptrack_email_log')) {
        try {
            db()->prepare('INSERT INTO dbo.apptrack_email_log (application_id, to_email, template_code, subject, body, [status]) VALUES (?,?,?,?,?,\'queued\')')
                ->execute([$appId, mb_substr($to, 0, 150), $code !== '' ? mb_substr($code, 0, 40) : null, mb_substr($subject, 0, 200), $text]);
            $logId = (int)db()->lastInsertId();
        } catch (Throwable $e) { error_log('mail log: ' . $e->getMessage()); }
    }
    $mark = function (string $status, ?string $err = null) use ($logId) {
        if (!$logId) return;
        try {
            db()->prepare('UPDATE dbo.apptrack_email_log SET [status] = ?, error = ?, sent_at = CASE WHEN ? = \'sent\' THEN SYSDATETIME() ELSE NULL END WHERE id = ?')
                ->execute([$status, $err !== null ? mb_substr($err, 0, 500) : null, $status, $logId]);
        } catch (Throwable $e) { error_log('mail log: ' . $e->getMessage()); }
    };
    if ($mode === 'test') { $mark('queued', 'Test mode: logged, not sent (MAIL_TEST_MODE in connection/mail_config.php)'); return [true, 'test']; }

    $m = new PHPMailer(true);
    try {
        $m->isSMTP();
        $m->Host = MAIL_HOST; $m->Port = (int)MAIL_PORT;
        $m->SMTPAuth = true; $m->Username = MAIL_USER; $m->Password = MAIL_PASS;
        $m->SMTPSecure = (int)MAIL_PORT === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $m->Timeout = 15;
        $m->CharSet = 'UTF-8';
        $m->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $m->addReplyTo(MAIL_REPLY_TO !== '' ? MAIL_REPLY_TO : MAIL_FROM, MAIL_FROM_NAME);
        $m->addAddress($to, $toName);
        $m->Subject = $subject;
        $m->isHTML(true);
        $m->Body = $html;
        $m->AltBody = $text;
        $m->send();
        $mark('sent');
        return [true, ''];
    } catch (Throwable $e) {
        $why = $m->ErrorInfo ?: $e->getMessage();
        error_log('mail_send to ' . $to . ': ' . $why);
        $mark('failed', $why);
        return [false, 'the email server did not accept it'];
    }
}

// ---- Interview emails to the applicant ----
// $current: the interview before the change (or null); $iv: the interview as saved (or null); $newStatus: the application's status now.
// Returns a short sentence for the message after saving ('' when no email was needed or email is off).
// Staff reasons and status notes are internal, so they are never put in the applicant's email.
function interview_mail(int $appId, ?array $current, ?array $iv, string $newStatus): string {
    if (mail_mode() === 'off') return '';
    if ($newStatus === 'Withdrawn') return '';   // the applicant withdrew; withdraw_mail() confirms it instead
    // Which kind of email, if any
    $kind = '';
    if ($newStatus === STATUS_SCHEDULED && $iv) {
        if (!$current) $kind = 'booked';
        elseif (substr((string)$current['scheduled_at'], 0, 16) !== substr(str_replace('T', ' ', (string)$iv['at']), 0, 16)
            || (int)$current['duration_minutes'] !== (int)$iv['duration'] || (string)$current['mode'] !== (string)$iv['mode']
            || trim((string)($current['location_or_link'] ?? '')) !== trim((string)($iv['where'] ?? ''))) $kind = 'moved';
    } elseif ($current && $newStatus !== STATUS_SCHEDULED && $newStatus !== 'Interviewed') {
        $kind = 'cancelled';
    }
    if ($kind === '') return '';

    $st = db()->prepare('SELECT applicant_name, first_name, email, position FROM dbo.apptrack_applications WHERE id = ?');
    $st->execute([$appId]);
    $a = $st->fetch();
    if (!$a || !$a['email']) return '';
    $first = trim((string)($a['first_name'] ?: explode(' ', trim((string)$a['applicant_name']))[0]));
    $role = (string)$a['position'];

    $when = fn(string $at) => date('l, F j, Y \a\t g:i A', strtotime(str_replace('T', ' ', $at)));
    $how = function (string $mode, ?string $where): array {   // [label, line]
        $where = trim((string)$where);
        if ($mode === 'video') return ['Video call', $where !== '' ? 'Join here: ' . $where : 'We will send you the meeting link.'];
        if ($mode === 'phone') return ['Phone call', $where !== '' ? 'Phone number: ' . $where : 'We will call you on the number you gave us.'];
        return ['In person', 'Place: ' . ($where !== '' ? $where . ', ' : '') . 'La Rose Noire, Clark Freeport Zone, Pampanga'];
    };

    $lines = []; $subject = '';
    if ($kind === 'cancelled') {
        $subject = 'Your interview for ' . $role . ' has been cancelled';
        $lines[] = 'Your interview for the ' . $role . ' role on ' . $when((string)$current['scheduled_at']) . ' has been cancelled.';
        $lines[] = 'Your application is still open, and we will contact you about the next steps. We are sorry for any inconvenience.';
    } else {
        [$label, $place] = $how((string)$iv['mode'], $iv['where'] ?? null);
        $subject = ($kind === 'booked' ? 'Interview invitation: ' : 'Your interview has moved: ') . $role;
        $lines[] = $kind === 'booked'
            ? 'Thank you for applying for the ' . $role . ' role. We would like to invite you to an interview.'
            : 'The details of your interview for the ' . $role . ' role have changed. Here are the new details.';
        $lines[] = "When: " . $when((string)$iv['at']) . ' (about ' . (int)$iv['duration'] . ' minutes)';
        $lines[] = 'How: ' . $label;
        $lines[] = $place;
        $lines[] = 'If this time does not work for you, please reply to this email.';
    }
    $lines[] = 'You can check your application at any time on our careers page with your secret key.';

    $text = 'Dear ' . $first . ",\n\n" . implode("\n\n", $lines) . "\n\nLa Rose Noire Recruitment";
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#2a1f23;max-width:560px">'
          . '<p>Dear ' . e($first) . ',</p>'
          . implode('', array_map(fn($l) => '<p style="margin:0 0 12px">' . nl2br(e($l)) . '</p>', $lines))
          . '<p style="margin-top:20px">La Rose Noire Recruitment</p></div>';

    [$ok, $why] = mail_send((string)$a['email'], (string)$a['applicant_name'], $subject, $text, $html, $appId, 'interview_' . $kind);
    if ($ok) return $why === 'test' ? 'Test mode: the email to the applicant was logged, not sent.' : 'The applicant was emailed.';
    return 'The applicant could not be emailed (' . $why . '), so please contact them yourself.';
}

// ---- Withdrawal confirmation to the applicant ----
// Sent after the applicant withdraws on the careers page. Says nothing internal (no notes, no reasons from staff).
function withdraw_mail(int $appId): void {
    if (mail_mode() === 'off') return;
    $st = db()->prepare('SELECT applicant_name, first_name, email, position FROM dbo.apptrack_applications WHERE id = ?');
    $st->execute([$appId]);
    $a = $st->fetch();
    if (!$a || !$a['email']) return;
    $first = trim((string)($a['first_name'] ?: explode(' ', trim((string)$a['applicant_name']))[0]));
    $role = (string)$a['position'];
    $lines = [
        'We have received your request, and your application for the ' . $role . ' role has been withdrawn. We have stopped reviewing it, and any interview booked for you has been cancelled.',
        'Thank you for your interest in La Rose Noire. You are welcome to apply again for this or any other role on our careers page.',
        'If you did not ask for this, please reply to this email.',
    ];
    $text = 'Dear ' . $first . ",\n\n" . implode("\n\n", $lines) . "\n\nLa Rose Noire Recruitment";
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#2a1f23;max-width:560px">'
          . '<p>Dear ' . e($first) . ',</p>'
          . implode('', array_map(fn($l) => '<p style="margin:0 0 12px">' . e($l) . '</p>', $lines))
          . '<p style="margin-top:20px">La Rose Noire Recruitment</p></div>';
    mail_send((string)$a['email'], (string)$a['applicant_name'], 'Your application for ' . $role . ' has been withdrawn', $text, $html, $appId, 'application_withdrawn');
}

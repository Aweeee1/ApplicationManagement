<?php
// Ready-made emails for the three most common messages: interview invitation, acceptance and rejection.
// Staff pick one in the applicant's details window, check the wording, then open it in their own email app or copy it.
// (The system does not send mail itself, so nothing goes out until a person presses Send in their email app.)
//
// Placeholders: {name} {first_name} {position} {company} {interview_details} {sender} {sender_role}
// To change the wording: edit the text below, OR add rows to dbo.apptrack_email_templates (columns code, subject, body, is_active)
// using the codes interview_invite, application_accepted, application_rejected. A row there replaces the built-in text.

const EMAIL_TEMPLATES = [
    'interview_invite' => [
        'name'    => 'Interview invitation',
        'needs'   => null,                      // permission needed to use it (null = anyone signed in)
        'subject' => 'Interview invitation: {position} at {company}',
        'body'    => "Dear {first_name},\n\nThank you for applying for the {position} position at {company}. We enjoyed reviewing your application and would like to invite you to an interview.\n\n{interview_details}\n\nPlease reply to this email to confirm that you can make it. If the time does not work for you, let us know and we will do our best to find another one.\n\nWe look forward to meeting you.\n\nBest regards,\n{sender}\n{sender_role}, {company}",
    ],
    'application_accepted' => [
        'name'    => 'Acceptance',
        'needs'   => 'applications.decide',
        'subject' => 'Congratulations! Your application for {position} at {company}',
        'body'    => "Dear {first_name},\n\nWe are delighted to let you know that your application for the {position} position at {company} has been successful. Congratulations!\n\nWe will contact you shortly with the next steps, including your start date and the documents we need from you. If you have any questions in the meantime, simply reply to this email.\n\nThank you for your interest in {company}. We are excited to welcome you to the team.\n\nBest regards,\n{sender}\n{sender_role}, {company}",
    ],
    'application_rejected' => [
        'name'    => 'Rejection',
        'needs'   => 'applications.decide',
        'subject' => 'Your application for {position} at {company}',
        'body'    => "Dear {first_name},\n\nThank you for taking the time to apply for the {position} position at {company} and for your interest in joining us.\n\nAfter careful consideration, we have decided not to move forward with your application at this time. This was not an easy decision, as we received many applications from talented people.\n\nWe will keep your details on file and encourage you to apply again when a role that suits your experience opens up. We wish you every success in your search.\n\nBest regards,\n{sender}\n{sender_role}, {company}",
    ],
];

// Templates the signed-in person may use: [code => name].
function email_template_list(): array {
    $out = [];
    foreach (EMAIL_TEMPLATES as $code => $t) if ($t['needs'] === null || can($t['needs'])) $out[$code] = $t['name'];
    return $out;
}

// The subject and body for a code, preferring an active row in dbo.apptrack_email_templates when one exists.
function email_template_text(string $code): ?array {
    if (!isset(EMAIL_TEMPLATES[$code])) return null;
    $t = EMAIL_TEMPLATES[$code];
    if (function_exists('tbl_ready') && tbl_ready('apptrack_email_templates')) {
        try {
            $st = db()->prepare('SELECT subject, body FROM dbo.apptrack_email_templates WHERE code = ? AND is_active = 1');
            $st->execute([$code]);
            if ($r = $st->fetch()) return ['subject' => (string)$r['subject'], 'body' => str_replace("\r\n", "\n", (string)$r['body'])];
        } catch (Throwable $e) { error_log('email_template_text: ' . $e->getMessage()); }
    }
    return ['subject' => $t['subject'], 'body' => $t['body']];
}

// Fills a template for one application. Anything unknown stays as "[to be confirmed]" so it is easy to spot before sending.
// Returns ['subject' =>, 'body' =>, 'missing' => true when some [brackets] are left to fill in].
function email_template_fill(string $code, array $app, ?array $iv): ?array {
    $tpl = email_template_text($code);
    if (!$tpl) return null;
    $tbc = '[to be confirmed]';
    $name = trim((string)$app['applicant_name']);
    $first = trim((string)($app['first_name'] ?? '')) ?: (explode(' ', $name)[0] ?: 'there');

    $lines = [];
    if ($iv) {
        $ts = strtotime((string)$iv['scheduled_at']);
        $whereLabel = ['in_person' => 'Location', 'phone' => 'We will call you on', 'video' => 'Meeting link'][$iv['mode']] ?? 'Location';
        $dur = (int)$iv['duration_minutes'];
        $lines = [
            'Date: ' . date('l, F j, Y', $ts),
            'Time: ' . date('g:i A', $ts),
            'Length: ' . ($dur >= 60 ? ($dur / 60) . ($dur === 60 ? ' hour' : ' hours') : $dur . ' minutes'),
            'Format: ' . (INTERVIEW_MODES[$iv['mode']] ?? 'In person'),
            $whereLabel . ': ' . (trim((string)$iv['location_or_link']) !== '' ? $iv['location_or_link'] : $tbc),
            'Interviewer: ' . (trim((string)$iv['interviewer_name']) !== '' ? $iv['interviewer_name'] : $tbc),
        ];
    } else {
        $lines = ['Date: ' . $tbc, 'Time: ' . $tbc, 'Location: ' . $tbc];
    }
    $map = [
        '{name}' => $name, '{first_name}' => $first, '{position}' => (string)$app['position'], '{company}' => APP_NAME,
        '{interview_details}' => implode("\n", $lines),
        '{sender}' => (string)($_SESSION['user']['name'] ?? ''), '{sender_role}' => role_label($_SESSION['user']['role'] ?? ''),
    ];
    $subject = strtr($tpl['subject'], $map);
    $body = strtr($tpl['body'], $map);
    return ['subject' => $subject, 'body' => $body, 'missing' => str_contains($body, '[to be confirmed]')];
}

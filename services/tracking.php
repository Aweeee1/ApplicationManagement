<?php
// Status history and interview scheduling.
//   status_log()      writes one row to apptrack_status_history every time an application's status is set.
//   interview_*()     one scheduled interview per application, kept in apptrack_interviews.
// Every function quietly does nothing if its table has not been created yet (run connection/features_update.sql once),
// so the rest of the system keeps working.

const INTERVIEW_MODES = ['in_person' => 'In person', 'phone' => 'Phone call', 'video' => 'Video call'];
const INTERVIEW_DURATIONS = [15, 30, 45, 60, 90, 120];
// Places for in-person interviews, shown as a dropdown (edit this list to add or remove rooms).
// "Another location" is always offered too, so an unusual place can still be typed.
const INTERVIEW_ROOMS = ['Passion Building', 'Meeting Room A', 'Meeting Room B'];

// The dropdown that goes with an interview location box (scripts/app.js shows it only for in-person interviews).
function interview_room_select(string $forId): string {
    $o = '<select class="form-select js-room" id="' . e($forId) . '_room" data-for="' . e($forId) . '" hidden>'
       . '<option value="">Choose a room…</option>';
    foreach (INTERVIEW_ROOMS as $r) $o .= '<option value="' . e($r) . '">' . e($r) . '</option>';
    return $o . '<option value="__other__">Another location</option></select>';
}
const STATUS_SCHEDULED = 'Scheduled for Interview';

// ---- status pipeline ----
// Which statuses an application may move to from each status. Keeping the current status is always allowed
// (for example to change an interview time). Edit this list to change the rules; the Edit window and the
// bulk "Change status" both follow it. Adding a new application may start at any status (for back-filled records).
const STATUS_FLOW = [
    'Pending'                 => ['Reviewed', 'Scheduled for Interview', 'Rejected', 'Withdrawn'],
    'Reviewed'                => ['Pending', 'Scheduled for Interview', 'Shortlisted', 'Rejected', 'Withdrawn'],
    'Scheduled for Interview' => ['Reviewed', 'Interviewed', 'Rejected', 'Withdrawn'],          // Reviewed = interview called off
    'Interviewed'             => ['Scheduled for Interview', 'Shortlisted', 'Accepted', 'Rejected', 'Withdrawn'], // another interview round
    'Shortlisted'             => ['Scheduled for Interview', 'Accepted', 'Rejected', 'Withdrawn'],
    'Accepted'                => ['Shortlisted', 'Rejected', 'Withdrawn'],                      // offer withdrawn, or declined by the applicant
    'Rejected'                => ['Reviewed'],                                                  // reopen for another look
    'Withdrawn'               => ['Reviewed'],                                                  // the applicant asked to come back
];
const STATUS_WITHDRAWN = 'Withdrawn';
// Reasons the applicant can pick when withdrawing (optional). Shown on the careers page and kept in the status history.
const WITHDRAW_REASONS = ['I accepted another job offer', 'The role is no longer a good fit for me', 'The schedule or location does not work for me', 'Personal reasons'];

// Withdrawn needs connection/withdraw_update.sql (the new status, and withdrawn_at). Until then it is never offered.
function withdraw_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (int)db()->query("SELECT CASE WHEN COL_LENGTH('dbo.apptrack_applications', 'withdrawn_at') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}
// The statuses that can be used right now (Withdrawn only once the database allows it).
function status_list(): array {
    return withdraw_ready() ? STATUSES : array_values(array_diff(STATUSES, [STATUS_WITHDRAWN]));
}
// STATUS_FLOW as it applies right now (the Edit window reads this).
function status_flow(): array {
    if (withdraw_ready()) return STATUS_FLOW;
    $f = STATUS_FLOW; unset($f[STATUS_WITHDRAWN]);
    return array_map(fn($to) => array_values(array_diff($to, [STATUS_WITHDRAWN])), $f);
}
// Keeps withdrawn_at in step when staff set or clear Withdrawn (for example after a phone call from the applicant).
function withdraw_stamp(PDO $pdo, int $appId, string $status): void {
    if (!withdraw_ready()) return;
    $pdo->prepare($status === STATUS_WITHDRAWN
        ? 'UPDATE dbo.apptrack_applications SET withdrawn_at = ISNULL(withdrawn_at, GETDATE()) WHERE id = ?'
        : 'UPDATE dbo.apptrack_applications SET withdrawn_at = NULL WHERE id = ? AND withdrawn_at IS NOT NULL')->execute([$appId]);
}
// Whether the applicant can still withdraw (not when it is already closed).
function applicant_can_withdraw(array $app): bool {
    return withdraw_ready() && !in_array((string)($app['status'] ?? ''), ['Rejected', STATUS_WITHDRAWN], true);
}

// The statuses an application can be given next (its current status first). An old status that is not in
// STATUS_FLOW is not blocked, so legacy records can always be moved on.
function status_next(string $from): array {
    $flow = status_flow();
    if (!isset($flow[$from])) return status_list();
    return array_values(array_unique(array_merge([$from], $flow[$from])));
}
function status_can_move(string $from, string $to): bool {
    return in_array($to, status_next($from), true);
}
// "Pending can only move to Reviewed, Scheduled for Interview or Rejected."
function status_move_error(string $from, string $to): string {
    $next = array_values(array_diff(status_next($from), [$from]));
    $list = count($next) > 1 ? implode(', ', array_slice($next, 0, -1)) . ' or ' . end($next) : ($next[0] ?? 'no other status');
    return "An application that is $from cannot go straight to $to. It can move to $list.";
}

function tbl_ready(string $table): bool {
    static $cache = [];
    if (!isset($cache[$table])) {
        try {
            $st = db()->prepare("SELECT OBJECT_ID(?, 'U')");
            $st->execute(['dbo.' . $table]);
            $v = $st->fetchColumn();
            $cache[$table] = $v !== false && $v !== null;
        } catch (Throwable $e) { $cache[$table] = false; }
    }
    return $cache[$table];
}

// ---- status history ----
function status_log(int $appId, ?string $from, string $to, ?string $note = null, ?array $user = null): void {
    if (!tbl_ready('apptrack_status_history')) return;
    $u = $user ?? ($_SESSION['user'] ?? null);
    $note = $note !== null ? trim($note) : '';
    try {
        db()->prepare('INSERT INTO dbo.apptrack_status_history (application_id, from_status, to_status, changed_by, changed_by_name, note) VALUES (?,?,?,?,?,?)')
            ->execute([$appId, $from, $to, $u['id'] ?? null, mb_substr((string)($u['name'] ?? 'System'), 0, 120), $note !== '' ? mb_substr($note, 0, 500) : null]);
    } catch (Throwable $e) {
        error_log('status_log: ' . $e->getMessage());
        if (db()->inTransaction()) throw $e;   // inside a transaction: undo the whole change rather than save it without its history
    }
}

// ---- interviews ----
function interview_current(int $appId): ?array {
    if (!tbl_ready('apptrack_interviews') || $appId <= 0) return null;
    $st = db()->prepare("SELECT TOP 1 id, scheduled_at, duration_minutes, mode, location_or_link, interviewer_id, interviewer_name FROM dbo.apptrack_interviews WHERE application_id = ? AND [status] = 'scheduled' ORDER BY scheduled_at DESC, id DESC");
    $st->execute([$appId]);
    return $st->fetch() ?: null;
}

// Checks the interview part of the form. Returns [interview data or null, list of problems].
function clean_interview(array $in, ?array $current, int $appId): array {
    $raw = trim((string)($in['interview_at'] ?? ''));
    $dt = $raw !== '' ? DateTime::createFromFormat('Y-m-d\TH:i', $raw) : false;
    if (!$dt || $dt->format('Y-m-d\TH:i') !== $raw) return [null, ['Choose the interview date and time.']];
    $err = [];
    $at = $dt->format('Y-m-d H:i:00');

    $dur = (int)($in['interview_duration'] ?? 30);
    if (!in_array($dur, INTERVIEW_DURATIONS, true)) { $err[] = 'Choose how long the interview will take.'; $dur = 30; }
    $mode = (string)($in['interview_mode'] ?? 'in_person');
    if (!isset(INTERVIEW_MODES[$mode])) { $err[] = 'Choose how the interview will be held.'; $mode = 'in_person'; }
    $where = trim((string)($in['interview_where'] ?? ''));
    if (mb_strlen($where) > 300) $err[] = 'The interview location or link is too long (300 characters max).';

    $iid = (int)($in['interviewer_id'] ?? 0) ?: null;
    $iname = null;
    if ($iid) {
        $u = db()->prepare("SELECT name FROM dbo.apptrack_users WHERE id = ? AND status = 'active'" . rb_and('user'));
        $u->execute([$iid]);
        $iname = $u->fetchColumn() ?: null;
        if ($iname === null) { $err[] = 'Choose an interviewer from the list.'; $iid = null; }
    }

    // A date in the past is only accepted when it is the date already saved for this interview.
    $changed = !$current || substr(str_replace(' ', 'T', (string)$current['scheduled_at']), 0, 16) !== $raw;
    if ($changed && $dt->getTimestamp() < time() - 300) $err[] = 'The interview date and time has already passed. Choose a future time.';

    // The same interviewer cannot be in two interviews at once.
    if ($iid && !$err) {
        $end = (clone $dt)->modify("+$dur minutes")->format('Y-m-d H:i:s');
        $c = db()->prepare("SELECT TOP 1 a.applicant_name, i.scheduled_at FROM dbo.apptrack_interviews i JOIN dbo.apptrack_applications a ON a.id = i.application_id WHERE i.interviewer_id = ? AND i.[status] = 'scheduled' AND i.application_id <> ? AND i.scheduled_at < ? AND DATEADD(MINUTE, i.duration_minutes, i.scheduled_at) > ?");
        $c->execute([$iid, $appId, $end, $at]);
        if ($x = $c->fetch()) $err[] = $iname . ' already has an interview with ' . $x['applicant_name'] . ' at ' . fmt_datetime($x['scheduled_at']) . ' that overlaps this time. Choose another time or interviewer.';
    }
    return [['at' => $at, 'duration' => $dur, 'mode' => $mode, 'where' => $where !== '' ? $where : null, 'interviewer_id' => $iid, 'interviewer_name' => $iname], $err];
}

// Keeps the interviews table in step with the application's status.
//   Scheduled for Interview  -> create or update the scheduled interview
//   anything else            -> an open interview is marked completed (status Interviewed) or cancelled
function interview_apply(int $appId, string $status, ?array $iv, ?array $current): void {
    if (!tbl_ready('apptrack_interviews')) return;
    try {
        $pdo = db();
        if ($status === STATUS_SCHEDULED && $iv) {
            $vals = [$iv['at'], $iv['duration'], $iv['mode'], $iv['where'], $iv['interviewer_id'], $iv['interviewer_name']];
            if ($current) $pdo->prepare('UPDATE dbo.apptrack_interviews SET scheduled_at=?, duration_minutes=?, mode=?, location_or_link=?, interviewer_id=?, interviewer_name=? WHERE id=?')->execute([...$vals, $current['id']]);
            else $pdo->prepare('INSERT INTO dbo.apptrack_interviews (application_id, scheduled_at, duration_minutes, mode, location_or_link, interviewer_id, interviewer_name, created_by) VALUES (?,?,?,?,?,?,?,?)')->execute([$appId, ...$vals, $_SESSION['user']['id'] ?? null]);
        } elseif ($current) {
            $pdo->prepare("UPDATE dbo.apptrack_interviews SET [status] = ? WHERE application_id = ? AND [status] = 'scheduled'")->execute([$status === 'Interviewed' ? 'completed' : 'cancelled', $appId]);
        }
    } catch (Throwable $e) {
        error_log('interview_apply: ' . $e->getMessage());
        if (db()->inTransaction()) throw $e;   // inside a transaction: undo the whole change rather than leave the interview out of step
    }
}

// ---- Interview notifications ----
// Tells interviewers about changes to their interviews, in the bell:
//   assigned to someone      -> "Interview assigned to you" for them
//   moved to someone else    -> "Interview reassigned" for the person who had it
//   new time, length or place-> "Interview changed" for the interviewer
//   called off               -> "Interview cancelled" for the interviewer (not when it is marked Interviewed)
// $current is the interview as it was before the save (or null), $iv the interview details saved (or null).
// Call it after the change is saved. Nobody is notified about their own change (see notify_user()).
function interview_notify(int $appId, string $applicant, string $position, ?array $current, ?array $iv, string $newStatus, bool $tellInCharge = true): void {
    require_once __DIR__ . '/notifications.php';
    // The person in charge of the application also hears about it (unless they are the interviewer, who is told already,
    // or the caller sends them one combined message instead).
    $inCharge = function (string $title, string $msg) use ($appId, $tellInCharge, $current, $iv, $newStatus) {
        if (!$tellInCharge || $newStatus === 'Withdrawn') return;
        notify_in_charge($appId, 'interview_update', $title, $msg, [(int)($current['interviewer_id'] ?? 0), (int)($iv['interviewer_id'] ?? 0)]);
    };
    $when = function (?string $at, ?string $mode = null, ?string $where = null, ?int $minutes = null): string {
        if (!$at) return 'a time not yet set';
        $t = strtotime($at);
        $s = date('D j M Y', $t) . ' at ' . date('g:i A', $t);
        if ($minutes) $s .= ' (' . $minutes . ' min)';
        if ($mode && isset(INTERVIEW_MODES[$mode])) $s .= ', ' . strtolower(INTERVIEW_MODES[$mode]);
        if ($where) $s .= ', ' . $where;
        return $s;
    };
    $who = $applicant . ($position !== '' ? ' (' . $position . ')' : '');
    $oldId = (int)($current['interviewer_id'] ?? 0);
    $oldWhen = $current ? $when($current['scheduled_at'], $current['mode'], $current['location_or_link'], (int)$current['duration_minutes']) : '';

    if ($newStatus === STATUS_SCHEDULED && $iv) {
        $newId = (int)($iv['interviewer_id'] ?? 0);
        $newWhen = $when($iv['at'], $iv['mode'], $iv['where'], (int)$iv['duration']);
        if ($newId && $newId !== $oldId) {
            notify_user($newId, $appId, 'interview_assigned', 'Interview assigned to you', "$who on $newWhen.");
        }
        $by = notify_actor();
        if (!$current) $inCharge('Interview booked', "$by booked an interview for $who on $newWhen" . (!empty($iv['interviewer_name']) ? ' with ' . $iv['interviewer_name'] : '') . '.');
        elseif ($newId !== $oldId) $inCharge('Interviewer changed', "$by gave the interview for $who to " . (!empty($iv['interviewer_name']) ? $iv['interviewer_name'] : 'nobody yet') . '.');
        if ($oldId && $oldId !== $newId) {
            notify_user($oldId, $appId, 'interview_reassigned', 'Interview reassigned',
                "$who on $oldWhen is now " . ($iv['interviewer_name'] ? 'with ' . $iv['interviewer_name'] : 'without an interviewer') . '. You no longer need to attend.');
        }
        if ($newId && $newId === $oldId) {
            $changed = substr((string)$current['scheduled_at'], 0, 16) !== substr((string)$iv['at'], 0, 16)
                || (int)$current['duration_minutes'] !== (int)$iv['duration']
                || (string)$current['mode'] !== (string)$iv['mode']
                || (string)($current['location_or_link'] ?? '') !== (string)($iv['where'] ?? '');
            if ($changed) notify_user($newId, $appId, 'interview_changed', 'Interview changed', "$who is now on $newWhen (was " . $when($current['scheduled_at']) . ').');
            if ($changed) $inCharge('Interview moved', notify_actor() . " moved the interview for $who to $newWhen (was " . $when($current['scheduled_at']) . ').');
        }
        return;
    }
    // The application left "Scheduled for Interview": the open interview was cancelled, unless it took place.
    if ($current && $oldId && $newStatus !== STATUS_SCHEDULED && $newStatus !== 'Interviewed') {
        notify_user($oldId, $appId, 'interview_cancelled', 'Interview cancelled', "$who on $oldWhen was called off. The application is now $newStatus.");
    }
    if ($current && $newStatus !== STATUS_SCHEDULED && $newStatus !== 'Interviewed') {
        $inCharge('Interview cancelled', notify_actor() . " called off the interview for $who on $oldWhen. The application is now $newStatus.");
    }
}

// ---- applicant-facing progress ----
// What the applicant sees when they check their application with their secret key. Internal statuses are
// turned into four plain steps, and internal details (notes, who changed what) are never included.
// Each step: ['key', 'title', 'state' => done|current|upcoming|skipped, 'date' => 'March 4, 2026' or '', 'text'].
function applicant_progress(array $app): array {
    $status = (string)($app['status'] ?? 'Pending');
    $fmt = fn($d) => fmt_date($d);

    // First time the application reached each status (and first time it left Pending).
    $first = []; $reviewedAt = null; $everScheduled = false;
    if (tbl_ready('apptrack_status_history')) {
        try {
            $st = db()->prepare('SELECT to_status, MIN(changed_at) AS at FROM dbo.apptrack_status_history WHERE application_id = ? GROUP BY to_status');
            $st->execute([(int)$app['id']]);
            foreach ($st->fetchAll() as $r) {
                $first[$r['to_status']] = $r['at'];
                if ($r['to_status'] !== 'Pending' && ($reviewedAt === null || $r['at'] < $reviewedAt)) $reviewedAt = $r['at'];
            }
            $everScheduled = isset($first[STATUS_SCHEDULED]) || isset($first['Interviewed']);
        } catch (Throwable $e) { error_log('applicant_progress: ' . $e->getMessage()); }
    }

    if ($status === STATUS_WITHDRAWN) {   // what they had reached before withdrawing, then "Withdrawn"
        $steps = [['key' => 'received', 'title' => 'Application received', 'state' => 'done', 'date' => $fmt($app['created_at'] ?? null), 'text' => 'We had your details and CV.']];
        $steps[] = $reviewedAt && array_diff(array_keys($first), ['Pending', STATUS_WITHDRAWN])
            ? ['key' => 'reviewed', 'title' => 'Reviewed by our team', 'state' => 'done', 'date' => $fmt($reviewedAt), 'text' => '']
            : ['key' => 'reviewed', 'title' => 'Review', 'state' => 'skipped', 'date' => '', 'text' => ''];
        $steps[] = isset($first['Interviewed'])
            ? ['key' => 'interview', 'title' => 'Interview', 'state' => 'done', 'date' => $fmt($first['Interviewed']), 'text' => '']
            : ['key' => 'interview', 'title' => 'Interview', 'state' => 'skipped', 'date' => '', 'text' => $everScheduled ? 'Your booked interview was cancelled.' : ''];
        $steps[] = ['key' => 'decision', 'title' => 'Withdrawn', 'state' => 'done', 'date' => $fmt($app['withdrawn_at'] ?? ($first[STATUS_WITHDRAWN] ?? null)),
            'text' => 'You withdrew this application, so we have stopped reviewing it. Thank you for your interest in La Rose Noire. You are welcome to apply again at any time.'];
        return ['summary' => 'Withdrawn', 'final' => true, 'steps' => $steps];
    }

    $rank = ['Pending' => 0, 'Reviewed' => 1, STATUS_SCHEDULED => 2, 'Interviewed' => 3, 'Shortlisted' => 4, 'Accepted' => 5, 'Rejected' => 5];
    $r = $rank[$status] ?? 0;
    $steps = [];

    $steps[] = ['key' => 'received', 'title' => 'Application received', 'state' => 'done',
        'date' => $fmt($app['created_at'] ?? null), 'text' => 'We have your details and CV.'];

    $steps[] = $r >= 1
        ? ['key' => 'reviewed', 'title' => 'Reviewed by our team', 'state' => 'done', 'date' => $fmt($reviewedAt), 'text' => 'A recruiter has looked at your application.']
        : ['key' => 'reviewed', 'title' => 'Review', 'state' => 'current', 'date' => '', 'text' => 'Your application is waiting to be reviewed. This usually takes a few working days.'];

    if ($status === STATUS_SCHEDULED) {
        $iv = interview_current((int)$app['id']);
        $text = 'We will email you the details.';
        if ($iv) {
            $text = 'Your interview is on ' . date('l, F j, Y \a\t g:i A', strtotime((string)$iv['scheduled_at']))
                . ' (' . strtolower(INTERVIEW_MODES[$iv['mode']] ?? 'In person') . ', about ' . (int)$iv['duration_minutes'] . ' minutes)';
            $text .= $iv['location_or_link'] ? '. Where: ' . $iv['location_or_link'] . '.' : '.';
        }
        $steps[] = ['key' => 'interview', 'title' => 'Interview', 'state' => 'current', 'date' => $fmt($first[STATUS_SCHEDULED] ?? null), 'text' => $text];
    } elseif ($r >= 3 && $status !== 'Rejected' || ($status === 'Rejected' && $everScheduled && isset($first['Interviewed']))) {
        $steps[] = ['key' => 'interview', 'title' => 'Interview', 'state' => 'done', 'date' => $fmt($first['Interviewed'] ?? null), 'text' => 'Thank you for meeting with us.'];
    } elseif ($r >= 4 || $status === 'Rejected') {
        $steps[] = ['key' => 'interview', 'title' => 'Interview', 'state' => 'skipped', 'date' => '', 'text' => ''];
    } else {
        $steps[] = ['key' => 'interview', 'title' => 'Interview', 'state' => 'upcoming', 'date' => '', 'text' => 'If your application fits the role, we will invite you to an interview.'];
    }

    if ($status === 'Accepted') {
        $steps[] = ['key' => 'decision', 'title' => 'Job offer', 'state' => 'done', 'date' => $fmt($first['Accepted'] ?? null), 'text' => 'Good news: we would like to offer you the role. We will contact you by email about the next steps.'];
    } elseif ($status === 'Rejected') {
        $steps[] = ['key' => 'decision', 'title' => 'Decision', 'state' => 'done', 'date' => $fmt($first['Rejected'] ?? null), 'text' => 'We have decided not to move forward with your application this time. Thank you for your interest in La Rose Noire. You are welcome to apply for other roles.'];
    } elseif ($status === 'Shortlisted') {
        $steps[] = ['key' => 'decision', 'title' => 'Final decision', 'state' => 'current', 'date' => $fmt($first['Shortlisted'] ?? null), 'text' => 'You are on our shortlist. We will let you know our decision soon.'];
    } else {
        $steps[] = ['key' => 'decision', 'title' => 'Decision', 'state' => 'upcoming', 'date' => '', 'text' => 'We will let you know our decision by email.'];
    }

    $summary = [
        'Pending' => 'Received, waiting for review', 'Reviewed' => 'Being reviewed', STATUS_SCHEDULED => 'Interview booked',
        'Interviewed' => 'Interview done, waiting for a decision', 'Shortlisted' => 'Shortlisted', 'Accepted' => 'Offer made', 'Rejected' => 'Closed',
    ][$status] ?? 'In progress';
    return ['summary' => $summary, 'final' => in_array($status, ['Accepted', 'Rejected'], true), 'steps' => $steps];
}

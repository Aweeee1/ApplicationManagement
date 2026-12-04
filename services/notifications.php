<?php
// Creates one notification for every active, non-deleted user whose role has the 'notifications' permission
// (PERMS in services/roles.php: HR Supervisor and above by default). The name notify_admins() is kept so existing calls still work.
require_once __DIR__ . '/recycle.php';

function notify_admins(
    int $applicationId,
    string $type,
    string $title,
    string $message,
    array $except = []      // user ids that are told separately (or made the change), so they are not told twice
): void {

    if (!in_array(
        $type,
        ['new_application', 'applicant_updated', 'application_withdrawn', 'assignment_changed'],
        true
    )) {
        return;
    }
    $except = array_values(array_filter(array_map('intval', $except)));

    try {

        $pdo = db();

        $stmt = $pdo->prepare("
            INSERT INTO dbo.apptrack_notifications
                (user_id, application_id, type, title, message)

            SELECT
                id, ?, ?, ?, ?

            FROM dbo.apptrack_users

            WHERE role IN ('" . implode("','", roles_with('notifications')) . "')
            AND status = 'active'
        " . rb_and('user') . ($except ? ' AND id NOT IN (' . implode(',', $except) . ')' : ''));

        $stmt->execute([
            $applicationId,
            $type,
            mb_substr($title, 0, 150),
            mb_substr($message, 0, 500)
        ]);

    } catch (Throwable $e) {

        // A notification failure must not prevent an application
        // from being successfully submitted or updated.
        error_log(
            'La Rose Noire notification error: ' . $e->getMessage()
        );

    }
}

// Personal notifications: one person, about one application (for example "Interview assigned to you").
// Everyone who signs in has the bell, so any role can receive these. The person who made the change is
// never notified about it, because they already know. A failure is logged and never stops the change.
const PERSONAL_NOTIFICATION_TYPES = ['interview_assigned', 'interview_changed', 'interview_reassigned', 'interview_cancelled', 'application_assigned', 'application_withdrawn',
    'application_unassigned', 'status_changed', 'note_added', 'interview_update', 'applicant_updated'];

function notify_user(int $userId, int $applicationId, string $type, string $title, string $message): void {
    if ($userId <= 0 || !in_array($type, PERSONAL_NOTIFICATION_TYPES, true)) return;
    if ($userId === (int)($_SESSION['user']['id'] ?? 0)) return;
    try {
        db()->prepare('INSERT INTO dbo.apptrack_notifications (user_id, application_id, type, title, message)
                       SELECT id, ?, ?, ?, ? FROM dbo.apptrack_users WHERE id = ? AND status = \'active\'' . rb_and('user'))
            ->execute([$applicationId, $type, mb_substr($title, 0, 150), mb_substr($message, 0, 500), $userId]);
    } catch (Throwable $e) {
        error_log('La Rose Noire notification error (' . $type . '): ' . $e->getMessage());
    }
}

// Icon and link for each kind of notification in the bell.
function notification_icon(string $type): string {
    return ['applicant_updated' => 'pencil-square', 'new_application' => 'person-plus', 'interview_assigned' => 'calendar-plus',
            'interview_changed' => 'calendar-event', 'interview_reassigned' => 'calendar-x', 'interview_cancelled' => 'calendar-x', 'application_assigned' => 'person-check', 'application_withdrawn' => 'box-arrow-left',
            'application_unassigned' => 'person-dash', 'assignment_changed' => 'people', 'status_changed' => 'arrow-right-circle', 'note_added' => 'chat-left-text', 'interview_update' => 'calendar-week'][$type] ?? 'bell';
}

// Which group a notification belongs to in the bell's filter (All / Unread / Assignments / Interviews / Updates).
function notification_group(string $type): string {
    if (in_array($type, ['application_assigned', 'application_unassigned', 'assignment_changed'], true)) return 'assign';
    if (str_starts_with($type, 'interview')) return 'interview';
    return 'update';
}

// The name of the person making the change, for messages ("Maria put you in charge of …").
function notify_actor(): string {
    return (string)($_SESSION['user']['name'] ?? 'Someone');
}

// The person in charge of an application (0 when nobody is, or the column does not exist yet).
function in_charge_of(int $appId): int {
    static $cache = [];
    if (isset($cache[$appId])) return $cache[$appId];
    $id = 0;
    try {
        if (db()->query("SELECT COL_LENGTH('dbo.apptrack_applications', 'assigned_to')")->fetchColumn() !== null) {
            $st = db()->prepare('SELECT assigned_to FROM dbo.apptrack_applications WHERE id = ?');
            $st->execute([$appId]);
            $id = (int)$st->fetchColumn();
        }
    } catch (Throwable $e) { $id = 0; }
    return $cache[$appId] = $id;
}

// Tells the person in charge of an application about a change someone else made to it.
// $skip: people already told about the same thing (for example the interviewer), so nobody gets it twice.
function notify_in_charge(int $appId, string $type, string $title, string $message, array $skip = []): void {
    $who = in_charge_of($appId);
    if ($who && !in_array($who, array_map('intval', $skip), true)) notify_user($who, $appId, $type, $title, $message);
}

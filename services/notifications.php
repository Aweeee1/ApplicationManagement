<?php
// Creates one notification for every active, non-deleted user whose role has the 'notifications' permission
// (PERMS in services/roles.php: HR Supervisor and above by default). The name notify_admins() is kept so existing calls still work.
require_once __DIR__ . '/recycle.php';

function notify_admins(
    int $applicationId,
    string $type,
    string $title,
    string $message
): void {

    if (!in_array(
        $type,
        ['new_application', 'applicant_updated', 'application_withdrawn'],
        true
    )) {
        return;
    }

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
        " . rb_and('user'));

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
const PERSONAL_NOTIFICATION_TYPES = ['interview_assigned', 'interview_changed', 'interview_reassigned', 'interview_cancelled', 'application_assigned', 'application_withdrawn'];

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
            'interview_changed' => 'calendar-event', 'interview_reassigned' => 'calendar-x', 'interview_cancelled' => 'calendar-x', 'application_assigned' => 'person-check', 'application_withdrawn' => 'box-arrow-left'][$type] ?? 'bell';
}

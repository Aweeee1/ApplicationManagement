<?php
// Application owner: the recruiter looking after an application (apptrack_applications.assigned_to).
// Used by the "Owner" field in the Edit window, "Assign to" in the bulk bar, and the "My applications" view.
// Everything here quietly does nothing until the column exists (connection/assignments_update.sql adds it).
require_once __DIR__ . '/notifications.php';

function owner_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (int)db()->query("SELECT CASE WHEN COL_LENGTH('dbo.apptrack_applications', 'assigned_to') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Active staff who can own applications: [id => name], sorted by name.
function owner_choices(): array {
    static $list = null;
    if ($list === null) {
        $list = [];
        try {
            foreach (db()->query("SELECT id, name FROM dbo.apptrack_users WHERE status = 'active'" . rb_and('user') . ' ORDER BY name') as $u) $list[(int)$u['id']] = (string)$u['name'];
        } catch (Throwable $e) { error_log('owner_choices: ' . $e->getMessage()); }
    }
    return $list;
}

// Reads an owner from a form value. '' or 0 means nobody. Returns [user id or null, problem or null].
// The current owner is always accepted, even if their account has since been switched off.
function owner_clean($raw, ?int $current = null): array {
    $id = (int)$raw;
    if ($id <= 0) return [null, null];
    if ($id === (int)$current || isset(owner_choices()[$id])) return [$id, null];
    return [null, 'Choose who is in charge from the list (only active accounts can be chosen).'];
}

function owner_name(?int $id): string {
    if (!$id) return '';
    return owner_choices()[$id] ?? 'A former user';
}

// Tells everyone involved when the person in charge changes (nobody is told about their own change; see notify_user):
//   the person now in charge, the person taken off it, and HR (the 'notifications' permission) so they can follow who handles what.
function owner_notify(int $appId, ?int $old, ?int $new, string $applicant, string $position): void {
    if ((int)$new === (int)$old) return;
    require_once __DIR__ . '/notifications.php';
    $who = $applicant . ($position !== '' ? ' (' . $position . ')' : '');
    $by = notify_actor();
    $me = (int)($_SESSION['user']['id'] ?? 0);
    if ($new) notify_user($new, $appId, 'application_assigned', 'You are now in charge',
        $by . ' put you in charge of ' . $who . '.' . ($old ? ' ' . owner_name($old) . ' was in charge before.' : ''));
    if ($old) notify_user($old, $appId, 'application_unassigned', 'Taken off an application',
        $by . ' took you off ' . $who . '.' . ($new ? ' ' . owner_name($new) . ' is now in charge.' : ' Nobody is in charge of it now.'));
    notify_admins($appId, 'assignment_changed', 'Person in charge changed',
        $by . ($new ? ' put ' . ($new === $me ? 'themselves' : owner_name($new)) . ' in charge of ' . $who : ' removed the person in charge of ' . $who)
        . ($old ? ' (was ' . owner_name($old) . ').' : '.'), [$me, (int)$new, (int)$old]);
}

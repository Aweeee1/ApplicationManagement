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

// Tells the new owner (not the person who made the change; see notify_user).
function owner_notify(int $appId, ?int $old, ?int $new, string $applicant, string $position): void {
    if (!$new || $new === $old) return;
    notify_user($new, $appId, 'application_assigned', 'Application assigned to you',
        $applicant . ($position !== '' ? ' (' . $position . ')' : '') . ' is now yours to follow up.');
}

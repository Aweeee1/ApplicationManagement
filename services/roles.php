<?php
// User roles, based on an HR department's chain of command (highest first):
//   Admin  >  HR Manager  >  HR Supervisor  >  HR Officer  >  HR Assistant
// The stored values 'admin' and 'staff' are kept as they were, so existing accounts keep working:
// 'admin' is now shown as Admin and 'staff' as HR Assistant. Three new values sit in between.
// Every permission below is "the lowest rank that may do it"; a higher rank can always do it too.
// (Do not confuse these user roles with the job roles on the careers page.)
const ROLES = [
    'staff'         => ['rank' => 1, 'label' => 'HR Assistant',  'icon' => 'person',          'color' => 'light',
                        'desc' => 'Entry level. Adds and edits application details. Cannot shortlist, accept or reject.'],
    'hr_officer'    => ['rank' => 2, 'label' => 'HR Officer',    'icon' => 'person-check',    'color' => 'secondary',
                        'desc' => 'Recruiter. Adds and edits applications and moves them through screening and interviews.'],
    'hr_supervisor' => ['rank' => 3, 'label' => 'HR Supervisor', 'icon' => 'person-lines-fill', 'color' => 'info',
                        'desc' => 'Leads the team. Can also shortlist, accept or reject applications and receives notifications.'],
    'hr_manager'    => ['rank' => 4, 'label' => 'HR Manager',    'icon' => 'briefcase',       'color' => 'primary',
                        'desc' => 'Runs recruitment. Also manages job openings, archive/restore, audit logs and user accounts below this level.'],
    'admin'         => ['rank' => 5, 'label' => 'Admin',         'icon' => 'shield-check',    'color' => 'dark',
                        'desc' => 'Full control. Also manages every account, including other admins, and is the only role that can look up an applicant\'s secret key.'],
];

// permission => lowest rank allowed
const PERMS = [
    'applications.decide' => 3,   // set a status to Shortlisted, Accepted or Rejected
    'notifications'       => 3,   // the bell: new and updated applications
    'applications.export' => 2,   // download the applications list as a CSV file
    'applications.delete' => 4,   // archive an application (it is kept, and can be restored)
    'jobs.manage'         => 4,   // the Jobs page
    'users.manage'        => 4,   // the Users page (only accounts below your own level, unless you are the Admin)
    'audit.view'          => 4,   // the Audit logs page
    'recycle.view'        => 4,   // open the Archive and restore items
    'documents.view_id'   => 2,   // open and upload applicants' ID documents (sensitive personal data)
    'calendar.view'       => 1,   // the interview Calendar page
    'analytics.view'      => 2,
    'secrets.view'        => 5,   // look up or reissue an applicant's secret key (Admin only; every look-up is in the audit log)   // the Analytics page (hiring figures for the whole team)
];

function role_rank(?string $role): int { return ROLES[$role ?? '']['rank'] ?? 0; }
function role_label(?string $role): string { return ROLES[$role ?? '']['label'] ?? ucfirst((string)$role); }
function role_top_rank(): int { return max(array_column(ROLES, 'rank')); }
function my_role(): string { return (string)($_SESSION['user']['role'] ?? ''); }

function can(string $perm): bool {
    $r = role_rank(my_role());
    return $r > 0 && $r >= (PERMS[$perm] ?? 99);
}
// Name of the lowest role that has a permission, for friendly messages ("needs an HR Supervisor or above").
function perm_role_label(string $perm): string {
    foreach (ROLES as $k => $d) if ($d['rank'] === (PERMS[$perm] ?? 99)) return $d['label'];
    return role_label('admin');
}
function roles_with(string $perm): array {
    return array_keys(array_filter(ROLES, fn($d) => $d['rank'] >= (PERMS[$perm] ?? 99)));
}

function require_perm(string $perm): void {
    require_login();
    if (can($perm)) return;
    if (defined('IS_API')) json_out(['ok' => false, 'message' => 'You do not have permission to do that. It needs ' . perm_role_label($perm) . ' or above.'], 403);
    flash('warning', 'That page needs ' . perm_role_label($perm) . ' or above, and your role is ' . role_label(my_role()) . '. Ask an HR Manager if you need access.');
    redirect(url('pages/dashboard.php'));
}

// True once connection/roles.sql has been run (the users table accepts the new role values).
function roles_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (int)db()->query("SELECT CASE
                WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID('dbo.apptrack_users') AND definition LIKE '%role%' AND definition NOT LIKE '%hr_manager%') THEN 0
                WHEN ISNULL((SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'apptrack_users' AND COLUMN_NAME = 'role'), 0) BETWEEN 1 AND 19 THEN 0
                ELSE 1 END")->fetchColumn() === 1;
        } catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Can the signed-in person edit, approve or delete an account that has this role?
// Admins can manage everyone; everyone else only accounts strictly below their own level.
function can_manage_role(string $target): bool {
    $me = role_rank(my_role());
    if (!can('users.manage')) return false;
    return $me >= role_top_rank() || role_rank($target) < $me;
}
// Roles the signed-in person may give to others, lowest first (the first one is the default for a new account).
function assignable_roles(): array {
    $me = role_rank(my_role());
    $out = [];
    foreach (ROLES as $k => $d) {
        if (!can('users.manage')) continue;
        if ($me < role_top_rank() && $d['rank'] >= $me) continue;
        if (!roles_ready() && !in_array($k, ['admin', 'staff'], true)) continue;   // new values need connection/roles.sql
        $out[] = $k;
    }
    return $out;
}

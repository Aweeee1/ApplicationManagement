<?php
// User management (HR Manager and above): create, update (role/status/password), delete.
// Everyone below the HR Director can only manage accounts strictly below their own level, and can only hand out lower roles.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/avatar.php';
require_perm('users.manage');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);

$pdo = db();
$me = (int)$_SESSION['user']['id'];
$action = $_POST['action'] ?? '';
$id = (int)($_POST['id'] ?? 0);

function fail(string $m, int $c = 422) { json_out(['ok' => false, 'message' => $m], $c); }
function other_active_admins(PDO $pdo, int $exceptId): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.apptrack_users WHERE role='admin' AND status='active' AND id <> ?" . rb_and('user'));
    $st->execute([$exceptId]);
    return (int)$st->fetchColumn();
}
function find_user(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM dbo.apptrack_users WHERE id = ?' . rb_and('user'));
    $st->execute([$id]);
    return $st->fetch() ?: fail('User not found.', 404);
}

if ($action === 'delete') {
    if ($id === $me) fail('You cannot delete your own account.');
    if (!recycle_ready('user')) fail('Deleting is switched off until the Recycle Bin is set up. Run connection/recycle_bin.sql in SSMS once.', 500);
    $u = find_user($pdo, $id);
    if (!can_manage_role($u['role'])) fail('You can only manage accounts below your own level (' . role_label(my_role()) . ').', 403);
    if ($u['role'] === 'admin' && $u['status'] === 'active' && other_active_admins($pdo, $id) === 0) fail('At least one active HR Director is required.');
    // Nothing is erased: the account is only marked as deleted (it can no longer sign in) and can be restored from the Recycle Bin.
    $pdo->prepare('UPDATE dbo.apptrack_users SET deleted_at = SYSDATETIME(), deleted_by = ? WHERE id = ?')->execute([$me, $id]);
    audit('Deleted user', "#$id {$u['email']} (moved to the Recycle Bin)");
    recycle_purge_expired($pdo);
    flash('success', 'User moved to the Recycle Bin. You can restore them from there' . (recycle_days() > 0 ? ' for ' . recycle_days() . ' days.' : '.'));
    json_out(['ok' => true]);
}

if (!in_array($action, ['create', 'update'], true)) fail('Unknown action.', 400);

$name = trim($_POST['name'] ?? '');
$email = strtolower(trim($_POST['email'] ?? ''));
$role = $_POST['role'] ?? 'staff';
$status = $_POST['status'] ?? 'active';
$pw = $_POST['password'] ?? '';
$err = [];
if ($name === '' || mb_strlen($name) > 100) $err[] = 'Enter a name (up to 100 characters).';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err[] = 'Enter a valid email address.';
if (!isset(ROLES[$role])) $err[] = 'Choose a valid role.';
elseif (!roles_ready() && !in_array($role, ['admin', 'staff'], true)) $err[] = 'The new HR roles are not switched on yet. Run connection/roles.sql in SSMS once.';
elseif (!in_array($role, assignable_roles(), true)) $err[] = 'You can only give roles below your own level (' . role_label(my_role()) . ').';
if (!in_array($status, ['active', 'disabled', 'pending'], true)) $err[] = 'Choose a valid status.';
if ($action === 'create' || $pw !== '') $err = array_merge($err, password_problems($pw, $email, $name));
if ($err) fail(implode(' ', $err));

$inBin = recycle_ready('user') ? 'CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END' : '0';
$dup = $pdo->prepare("SELECT $inBin AS in_bin FROM dbo.apptrack_users WHERE email = ? AND id <> ?");
$dup->execute([$email, $action === 'update' ? $id : 0]);
if ($d = $dup->fetch()) fail($d['in_bin'] ? 'A deleted account in the Recycle Bin uses this email. Restore that account, or delete it for good there, before using this email again.' : 'Another account already uses this email.');

if ($action === 'create') {
    $pdo->prepare('INSERT INTO dbo.apptrack_users (name,email,password_hash,role,status) VALUES (?,?,?,?,?)')
        ->execute([$name, $email, hash_pw($pw), $role, $status]);
    audit('Created user', '#' . $pdo->lastInsertId() . " $email (" . role_label($role) . ')');
    flash('success', 'User created.');
} else {
    $u = find_user($pdo, $id);
    if (!can_manage_role($u['role'])) fail('You can only manage accounts below your own level (' . role_label(my_role()) . ').', 403);
    if ($id === $me && ($role !== $u['role'] || $status !== 'active')) fail('You cannot change your own role or disable yourself.');
    $losesAdmin = $u['role'] === 'admin' && $u['status'] === 'active' && ($role !== 'admin' || $status !== 'active');
    if ($losesAdmin && other_active_admins($pdo, $id) === 0) fail('At least one active HR Director is required.');
    if ($pw !== '') {
        $pdo->prepare('UPDATE dbo.apptrack_users SET name=?, email=?, role=?, status=?, password_hash=? WHERE id=?')
            ->execute([$name, $email, $role, $status, hash_pw($pw), $id]);
    } else {
        $pdo->prepare('UPDATE dbo.apptrack_users SET name=?, email=?, role=?, status=? WHERE id=?')->execute([$name, $email, $role, $status, $id]);
    }
    audit('Updated user', "#$id $email (" . ($u['role'] !== $role ? role_label($u['role']) . ' to ' . role_label($role) : role_label($role)) . ", $status)" . ($pw !== '' ? ' + password reset' : ''));
    flash('success', 'User updated.');
}
json_out(['ok' => true]);
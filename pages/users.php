<?php
// User management page. The page renders HTML; all changes are handled by api/users.php.
require __DIR__ . '/../auth/session.php';
require_admin();

$pdo = db();
$q = trim($_GET['q'] ?? '');
$status = trim($_GET['status'] ?? '');
$allowedStatuses = ['active', 'disabled', 'pending'];
if (!in_array($status, $allowedStatuses, true)) $status = '';

$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(name LIKE ? OR email LIKE ? OR role LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%");
}
if ($status !== '') {
    $where[] = 'status = ?';
    $params[] = $status;
}
$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$count = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_users' . $sqlWhere);
$count->execute($params);
$total = (int)$count->fetchColumn();

$perPage = 15;
$totalPages = max(1, (int)ceil($total / $perPage));
$currentPage = min(max(1, (int)($_GET['p'] ?? 1)), $totalPages);
$offset = ($currentPage - 1) * $perPage;

$stmt = $pdo->prepare(
    'SELECT id, name, email, role, status, avatar, created_at
     FROM dbo.apptrack_users' . $sqlWhere . '
     ORDER BY CASE status WHEN \'pending\' THEN 0 WHEN \'active\' THEN 1 ELSE 2 END,
              created_at DESC, id DESC
     OFFSET ' . $offset . ' ROWS FETCH NEXT ' . $perPage . ' ROWS ONLY'
);
$stmt->execute($params);
$users = $stmt->fetchAll();

$stats = [
    'all' => (int)$pdo->query('SELECT COUNT(*) FROM dbo.apptrack_users')->fetchColumn(),
    'active' => (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_users WHERE status='active'")->fetchColumn(),
    'pending' => (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_users WHERE status='pending'")->fetchColumn(),
    'disabled' => (int)$pdo->query("SELECT COUNT(*) FROM dbo.apptrack_users WHERE status='disabled'")->fetchColumn()
];
$qs = fn(int $n) => url('pages/users.php?' . http_build_query(['q' => $q, 'status' => $status, 'p' => $n]));
$me = (int)$_SESSION['user']['id'];
$title = 'Users';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">

<div class="dash">
  <header class="hero-card slim anim-up">
    <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
    <div class="hero-text">
      <span class="hero-date">Administration</span>
      <h1>User management</h1>
      <p>Manage staff accounts, administrator access and account approvals.</p>
    </div>
    <button class="dash-btn primary" id="addBtn" type="button" data-bs-toggle="modal" data-bs-target="#userModal">
      <i class="bi bi-person-plus"></i> Add user
    </button>
  </header>

  <section class="kpi-strip" style="--tiles:4" aria-label="User totals">
    <a class="kpi total anim-up" href="<?= url('pages/users.php') ?>"><span class="kpi-ico"><i class="bi bi-people"></i></span><span class="kpi-num"><?= $stats['all'] ?></span><span class="kpi-label">All users</span></a>
    <a class="kpi st-approved anim-up" href="<?= url('pages/users.php?status=active') ?>"><span class="kpi-ico"><i class="bi bi-check-circle"></i></span><span class="kpi-num"><?= $stats['active'] ?></span><span class="kpi-label">Active</span></a>
    <a class="kpi st-interview anim-up" href="<?= url('pages/users.php?status=pending') ?>"><span class="kpi-ico"><i class="bi bi-hourglass-split"></i></span><span class="kpi-num"><?= $stats['pending'] ?></span><span class="kpi-label">Pending approval</span></a>
    <a class="kpi st-rejected anim-up" href="<?= url('pages/users.php?status=disabled') ?>"><span class="kpi-ico"><i class="bi bi-slash-circle"></i></span><span class="kpi-num"><?= $stats['disabled'] ?></span><span class="kpi-label">Disabled</span></a>
  </section>

  <form class="toolbar anim-up" method="get">
    <div class="search">
      <i class="bi bi-search" aria-hidden="true"></i>
      <input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, email or role" aria-label="Search users">
    </div>
    <select class="form-select" name="status" aria-label="Filter by status">
      <option value="">All statuses</option>
      <?php foreach ($allowedStatuses as $s): ?>
        <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="tb-actions">
      <button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
      <a class="btn btn-outline-secondary" href="<?= url('pages/users.php') ?>">Reset</a>
    </div>
  </form>

  <section class="panel anim-up">
    <div class="panel-head">
      <h2>System users</h2>
      <p class="text-body-secondary mb-0"><?= $total ?> <?= $total === 1 ? 'account' : 'accounts' ?> found</p>
    </div>
    <div class="table-responsive">
      <table class="table table-hover align-middle dtable">
        <thead>
          <tr><th>User</th><th class="d-none d-md-table-cell">Email</th><th>Role</th><th>Status</th><th class="d-none d-lg-table-cell">Created</th><th class="text-end">Actions</th></tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr id="row-<?= (int)$u['id'] ?>">
            <td>
              <div class="cell-who">
                <?= avatar_html($u, 40) ?>
                <div class="min-w-0">
                  <span class="name"><?= e($u['name']) ?></span>
                  <small class="d-md-none"><?= e($u['email']) ?></small>
                </div>
              </div>
            </td>
            <td class="d-none d-md-table-cell"><?= e($u['email']) ?></td>
            <td><?= badge($u['role']) ?></td>
            <td><?= badge($u['status']) ?></td>
            <td class="d-none d-lg-table-cell num small text-body-secondary"><?= e(substr((string)$u['created_at'], 0, 10)) ?></td>
            <td class="text-end text-nowrap">
              <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#userModal" data-json="<?= e(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">
                <i class="bi bi-pencil"></i> Edit
              </button>
              <?php if ((int)$u['id'] !== $me): ?>
              <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#delUserModal" data-id="<?= (int)$u['id'] ?>" data-name="<?= e($u['name']) ?>">
                <i class="bi bi-trash3"></i> Delete
              </button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$users): ?>
          <tr><td colspan="6"><div class="empty-state"><i class="bi bi-people"></i><h2>No users found</h2><p>Try changing your search or status filter.</p></div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages > 1): ?>
      <nav class="d-flex justify-content-between align-items-center p-3" aria-label="User pages">
        <span class="small text-body-secondary">Page <?= $currentPage ?> of <?= $totalPages ?></span>
        <div class="btn-group">
          <a class="btn btn-sm btn-outline-secondary <?= $currentPage <= 1 ? 'disabled' : '' ?>" href="<?= e($qs(max(1, $currentPage - 1))) ?>">Previous</a>
          <a class="btn btn-sm btn-outline-secondary <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" href="<?= e($qs(min($totalPages, $currentPage + 1))) ?>">Next</a>
        </div>
      </nav>
    <?php endif; ?>
  </section>
</div>

<div class="modal fade" id="userModal" data-crud="form" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" data-api="<?= url('api/users.php') ?>">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="create">
      <input type="hidden" name="id" value="">
      <div class="modal-header">
        <h2 class="modal-title h5" data-new="Add user" data-edit="Edit user"></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label" for="user-name">Full name</label><input class="form-control" id="user-name" name="name" maxlength="100" required></div>
        <div class="mb-3"><label class="form-label" for="user-email">Email</label><input class="form-control" type="email" id="user-email" name="email" maxlength="150" required></div>
        <div class="mb-3"><label class="form-label" for="user-role">Role</label><select class="form-select" id="user-role" name="role"><option value="staff">Staff</option><option value="admin">Administrator</option></select></div>
        <div class="mb-3"><label class="form-label" for="user-status">Status</label><select class="form-select" id="user-status" name="status"><option value="active">Active</option><option value="pending">Pending</option><option value="disabled">Disabled</option></select></div>
        <div class="mb-3"><label class="form-label" for="user-password">Password</label><input class="form-control" type="password" id="user-password" name="password" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password"><div class="form-text js-pw-hint" data-new="Required for a new account." data-edit="Leave blank to keep the current password."></div></div>
        <div class="alert alert-danger form-msg d-none mb-0"></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save user</button></div>
    </form>
  </div>
</div>

<div class="modal fade" id="delUserModal" data-crud="delete" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" data-api="<?= url('api/users.php') ?>">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="">
      <div class="modal-header"><h2 class="modal-title h5">Delete user</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">Are you sure you want to delete <strong class="js-name"></strong>? This cannot be undone.<div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Delete user</button></div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../components/footer.php'; ?>

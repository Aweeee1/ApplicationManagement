<?php
// Recycle Bin (HR Manager and above): deleted applications, users and roles. Restore them, or delete them for good.
require __DIR__ . '/../auth/session.php';
require_perm('recycle.view');
$pdo = db();
$days = recycle_days();
recycle_purge_expired($pdo);   // clears anything older than RECYCLE_DAYS before the page is drawn

$tabs = [
    'applications' => ['application', 'Applications', 'journal-text'],
    'users'        => ['user',        'Users',        'people'],
    'jobs'         => ['job',         'Jobs',         'briefcase'],
];
$ready = []; $counts = [];
foreach ($tabs as $k => [$type]) { $ready[$k] = recycle_ready($type); $counts[$k] = recycle_count($type); }
$notReady = array_keys(array_filter($ready, fn($r) => !$r));

$tab = $_GET['tab'] ?? '';
if (!isset($tabs[$tab])) {
    $tab = 'applications';
    foreach ($tabs as $k => $_) if ($counts[$k] > 0) { $tab = $k; break; }
}
[$type, $tabLabel] = $tabs[$tab];

// How long is left before an item is removed for good (null = kept until someone deletes it).
$left = $days > 0 ? "DATEDIFF(DAY, SYSDATETIME(), DATEADD(DAY, $days, x.deleted_at))" : 'NULL';
$rows = []; $per = 25; $tabTotal = 0; $pages = 1; $p = 1; $offset = 0;
if ($ready[$tab]) {
    $by = 'LEFT JOIN dbo.apptrack_users du ON du.id = x.deleted_by';
    $sql = [
        'applications' => "SELECT x.id, x.applicant_name AS name, x.email, x.position, x.status, x.source, x.cv_file, x.deleted_at, du.name AS deleted_by_name, $left AS days_left
                             FROM dbo.apptrack_applications x $by WHERE x.deleted_at IS NOT NULL",
        'users'        => "SELECT x.id, x.name, x.email, x.role, x.status, x.avatar, x.deleted_at, du.name AS deleted_by_name, $left AS days_left
                             FROM dbo.apptrack_users x $by WHERE x.deleted_at IS NOT NULL",
        'jobs'         => "SELECT x.id, x.title AS name, x.department, x.[status], x.deleted_at, du.name AS deleted_by_name, NULL AS days_left
                             FROM dbo.apptrack_jobs x $by WHERE x.deleted_at IS NOT NULL",
    ][$tab];
    $per = 25;
    $tabTotal = (int)$counts[$tab];
    $pages = max(1, (int)ceil($tabTotal / $per));
    $p = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
    $offset = ($p - 1) * $per;
    $rows = $pdo->query($sql . ' ORDER BY x.deleted_at DESC, x.id DESC OFFSET ' . $offset . ' ROWS FETCH NEXT ' . $per . ' ROWS ONLY')->fetchAll();
}
$total = array_sum($counts);
$day = fn($d) => $d ? date('j M Y, g:i A', strtotime((string)$d)) : '';
$kind = ['applications' => 'application', 'users' => 'user', 'jobs' => 'role'][$tab];
$api = url('api/recycle.php');
$title = 'Recycle bin';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <div class="hero-text"><h1>Recycle bin</h1>
    <p><?= $total ?> <?= $total === 1 ? 'item' : 'items' ?> in the bin.
      <?= $days > 0 ? "Applications and users are removed for good after $days days." : 'Items stay here until you delete them for good.' ?></p></div>
</header>

<?php if ($notReady): ?>
  <div class="dash-alert warn flash-in" role="status"><i class="bi bi-trash3"></i><span><strong>The Recycle Bin needs a one-time setup.</strong> Run <strong>connection/recycle_bin.sql</strong> in SSMS. Until then, deleting applications and users is switched off, so nothing is lost by accident.</span></div>
<?php endif; ?>

<nav class="chips anim-up mb-3" style="--i:1" aria-label="Recycle bin sections">
  <?php foreach ($tabs as $k => [$t, $label, $ico]): ?>
    <a class="chip <?= $tab === $k ? 'on' : '' ?>" href="<?= e(url('pages/recycle-bin.php?tab=' . $k)) ?>"><i class="bi bi-<?= $ico ?>" aria-hidden="true"></i> <?= e($label) ?> <b><?= $counts[$k] ?></b></a>
  <?php endforeach; ?>
</nav>

<section class="panel anim-up" style="--i:2">
  <div class="panel-head">
    <h2><?= e($tabLabel) ?> in the bin</h2>
    <?php if ($rows && $tab !== 'jobs' && can('recycle.purge')): ?>
      <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rbEmptyModal" data-type="<?= $type ?>" data-kind="<?= e($kind) ?>" data-count="<?= $counts[$tab] ?>"><i class="bi bi-trash3"></i> Empty <?= e(strtolower($tabLabel)) ?></button>
    <?php endif; ?>
  </div>
  <div class="table-responsive">
  <table class="table table-hover align-middle dtable">
    <thead><tr>
      <th><?= e(rtrim($tabLabel, 's')) ?></th>
      <th class="d-none d-md-table-cell">Details</th>
      <th class="d-none d-lg-table-cell">Deleted</th>
      <th>Time left</th>
      <th class="text-end">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr id="row-<?= (int)$r['id'] ?>">
        <td><div class="cell-who">
          <?php if ($tab === 'users'): ?><?= avatar_html($r, 40) ?>
          <?php elseif ($tab === 'applications'): ?><span class="av st-<?= status_slug($r['status']) ?>"><?= e(strtoupper(mb_substr(trim($r['name']) ?: '?', 0, 1))) ?></span>
          <?php else: ?><span class="av"><i class="bi bi-briefcase" aria-hidden="true"></i></span><?php endif; ?>
          <div class="min-w-0"><span class="name"><?= e($r['name']) ?></span>
            <small class="d-md-none"><?= e($tab === 'applications' ? $r['position'] : ($tab === 'users' ? $r['email'] : $r['department'])) ?></small></div>
        </div></td>
        <td class="d-none d-md-table-cell">
          <?php if ($tab === 'applications'): ?><?= e($r['position']) ?><small><?= e($r['email']) ?></small>
          <?php elseif ($tab === 'users'): ?><?= e($r['email']) ?><small><?= e(ucfirst($r['role'])) ?> · <?= e(ucfirst($r['status'])) ?></small>
          <?php else: ?><?= e($r['department']) ?><small><?= e(ucfirst($r['status'])) ?> when deleted</small><?php endif; ?>
        </td>
        <td class="d-none d-lg-table-cell small"><?= e($day($r['deleted_at'])) ?><small>by <?= e($r['deleted_by_name'] ?: 'an administrator') ?></small></td>
        <td>
          <?php if ($r['days_left'] === null): ?><span class="badge text-bg-secondary"><i class="bi bi-infinity me-1" aria-hidden="true"></i>Kept</span>
          <?php else: $dl = max(0, (int)$r['days_left']); ?>
            <span class="badge text-bg-<?= $dl <= 3 ? 'warning' : 'secondary' ?>"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i><?= $dl === 0 ? 'Today' : $dl . ($dl === 1 ? ' day' : ' days') ?></span>
          <?php endif; ?>
        </td>
        <td class="text-end text-nowrap">
          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#rbRestoreModal" data-type="<?= $type ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-kind="<?= e($kind) ?>"><i class="bi bi-arrow-counterclockwise"></i> Restore</button>
          <?php if ($tab !== 'jobs' && can('recycle.purge')): ?>
          <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rbPurgeModal" data-type="<?= $type ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-kind="<?= e($kind) ?>"><i class="bi bi-x-octagon"></i> Delete forever</button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="5"><div class="empty-state"><i class="bi bi-recycle"></i><h2>Nothing here</h2><p><?= $ready[$tab] ? 'Deleted ' . e(strtolower($tabLabel)) . ' will show up here, so you can bring them back.' : 'Run connection/recycle_bin.sql to switch the Recycle Bin on.' ?></p></div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?php if ($tab === 'jobs' && $rows): ?><p class="small text-body-secondary p-3 mb-0">Roles are never deleted for good, so their applications always keep a role to point to.</p><?php endif; ?>
  <?php require_once __DIR__ . '/../components/pager.php'; page_box($p, $pages, url('pages/recycle-bin.php'), ['tab' => $tab], 'Recycle bin pages', 'Showing ' . ($offset + 1) . '–' . min($tabTotal, $offset + $per) . ' of ' . $tabTotal); ?>
</section>

</div>

<!-- Restore -->
<div class="modal fade js-rb-modal" id="rbRestoreModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="restore"><input type="hidden" name="type" value=""><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title h5">Restore <span class="js-kind"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Bring <strong class="js-name"></strong> back? It returns to its page exactly as it was.<div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Restore</button></div>
  </form></div></div>

<!-- Delete one for good -->
<div class="modal fade js-rb-modal" id="rbPurgeModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="purge"><input type="hidden" name="type" value=""><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title h5">Delete <span class="js-kind"></span> for good</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Delete <strong class="js-name"></strong> for good? It is erased from the database, together with any files that belong to it (such as a CV). <strong>This cannot be undone.</strong><div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button><button type="submit" class="btn btn-danger">Delete for good</button></div>
  </form></div></div>

<!-- Empty a tab -->
<div class="modal fade js-rb-modal" id="rbEmptyModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="empty"><input type="hidden" name="type" value="">
    <div class="modal-header"><h2 class="modal-title h5">Empty this list</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Delete all <strong class="js-count"></strong> <span class="js-kind"></span> item(s) in the bin for good? <strong>This cannot be undone.</strong><div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep them</button><button type="submit" class="btn btn-danger">Delete all for good</button></div>
  </form></div></div>

<?php include __DIR__ . '/../components/footer.php'; ?>
<script src="<?= url('scripts/recycle-bin.js') ?>?v=1"></script>

<?php
// Archive (HR Manager and above): deleted applications, users and roles. They are kept in the database for good
// and can be restored at any time. Nothing can be erased from here.
require __DIR__ . '/../auth/session.php';
require_perm('recycle.view');
$pdo = db();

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

$rows = []; $per = 25; $tabTotal = 0; $pages = 1; $p = 1; $offset = 0;
if ($ready[$tab]) {
    $by = 'LEFT JOIN dbo.apptrack_users du ON du.id = x.deleted_by';
    $sql = [
        'applications' => "SELECT x.id, x.applicant_name AS name, x.email, x.position, x.status, x.source, x.cv_file, x.deleted_at, du.name AS deleted_by_name
                             FROM dbo.apptrack_applications x $by WHERE x.deleted_at IS NOT NULL",
        'users'        => "SELECT x.id, x.name, x.email, x.role, x.status, x.avatar, x.deleted_at, du.name AS deleted_by_name
                             FROM dbo.apptrack_users x $by WHERE x.deleted_at IS NOT NULL",
        'jobs'         => "SELECT x.id, x.title AS name, x.department, x.[status], x.deleted_at, du.name AS deleted_by_name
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
$title = 'Archive';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <div class="hero-text"><h1>Archive</h1>
    <p><?= $total ?> archived <?= $total === 1 ? 'item' : 'items' ?>. Deleted items are kept in the database for good, with their files and history, and can be restored at any time.</p></div>
</header>

<?php if ($notReady): ?>
  <div class="dash-alert warn flash-in" role="status"><i class="bi bi-trash3"></i><span><strong>The Archive needs a one-time setup.</strong> Run <strong>connection/recycle_bin.sql</strong> in SSMS. Until then, deleting applications and users is switched off, so nothing is lost by accident.</span></div>
<?php endif; ?>

<nav class="chips anim-up mb-3" style="--i:1" aria-label="Archive sections">
  <?php foreach ($tabs as $k => [$t, $label, $ico]): ?>
    <a class="chip <?= $tab === $k ? 'on' : '' ?>" href="<?= e(url('pages/recycle-bin.php?tab=' . $k)) ?>"><i class="bi bi-<?= $ico ?>" aria-hidden="true"></i> <?= e($label) ?> <b><?= $counts[$k] ?></b></a>
  <?php endforeach; ?>
</nav>

<section class="panel anim-up" style="--i:2">
  <div class="panel-head">
    <h2>Archived <?= e(strtolower($tabLabel)) ?></h2>
  </div>
  <div class="table-responsive">
  <table class="table table-hover align-middle dtable stack-sm">
    <thead><tr>
      <th><?= e(rtrim($tabLabel, 's')) ?></th>
      <th class="d-none d-md-table-cell">Details</th>
      <th class="d-none d-lg-table-cell">Archived</th>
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
        <td class="text-end text-nowrap">
          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#rbRestoreModal" data-type="<?= $type ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-kind="<?= e($kind) ?>"><i class="bi bi-arrow-counterclockwise"></i> Restore</button>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="4"><div class="empty-state"><i class="bi bi-archive"></i><h2>Nothing archived</h2><p><?= $ready[$tab] ? 'Deleted ' . e(strtolower($tabLabel)) . ' are archived here, so you can bring them back.' : 'Run connection/recycle_bin.sql to switch the Archive on.' ?></p></div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?php require_once __DIR__ . '/../components/pager.php'; page_box($p, $pages, url('pages/recycle-bin.php'), ['tab' => $tab], 'Archive pages', 'Showing ' . ($offset + 1) . '–' . min($tabTotal, $offset + $per) . ' of ' . $tabTotal); ?>
</section>

</div>

<!-- Restore -->
<div class="modal fade js-rb-modal" id="rbRestoreModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="restore"><input type="hidden" name="type" value=""><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title h5">Restore <span class="js-kind"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Bring <strong class="js-name"></strong> back from the archive? It returns to its page exactly as it was.<div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Restore</button></div>
  </form></div></div>

<?php include __DIR__ . '/../components/footer.php'; ?>
<script src="<?= url('scripts/recycle-bin.js') ?>?v=1"></script>

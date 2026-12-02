<?php
require __DIR__ . '/../auth/session.php';
require_login();
require_once __DIR__ . '/../connection/jobs.php';
// Safety net: if connection/jobs.php is an older copy without this helper, build the grouped list here instead of crashing.
if (!function_exists('job_titles_by_dept')) {
    function job_titles_by_dept(): array {
        $out = [];
        foreach (jobs() as $j) $out[$j['dept'] ?? 'Open roles'][] = $j['title'];
        return $out;
    }
}
$q = trim($_GET['q'] ?? '');
$status = in_array($_GET['status'] ?? '', STATUSES, true) ? $_GET['status'] : '';
$source = in_array($_GET['source'] ?? '', ['staff', 'public'], true) ? $_GET['source'] : '';
// Role filter: only roles that appear on at least one application can be chosen.
$posList = db()->query("SELECT DISTINCT position FROM dbo.apptrack_applications WHERE position <> '' ORDER BY position")->fetchAll(PDO::FETCH_COLUMN);
$position = trim($_GET['position'] ?? '');
if ($position !== '' && !in_array($position, $posList, true)) $position = '';
$where = []; $params = [];
if ($q !== '') { $where[] = '(applicant_name LIKE ? OR email LIKE ? OR position LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
if ($status) { $where[] = 'status = ?'; $params[] = $status; }
if ($source) { $where[] = 'source = ?'; $params[] = $source; }
if ($position !== '') { $where[] = 'position = ?'; $params[] = $position; }
$st = db()->prepare('SELECT id, applicant_name, email, phone, position, status, notes, source, cv_file, cv_name, self_updated_at, secret_expires_at, created_by, created_at, updated_at FROM dbo.apptrack_applications' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY created_at DESC, id DESC OFFSET 0 ROWS FETCH NEXT 500 ROWS ONLY');
$st->execute($params);
$rows = $st->fetchAll();
$cnt = array_fill_keys(STATUSES, 0);
foreach (db()->query('SELECT status, COUNT(*) c FROM dbo.apptrack_applications GROUP BY status') as $r0) $cnt[$r0['status']] = (int)$r0['c'];
$allCount = array_sum($cnt);
$title = 'Applications';
$bodyClass = 'admin-page';
$withCvPreview = true;
$jobGroups = job_titles_by_dept();
include __DIR__ . '/../components/header.php';
$api = url('api/applications.php');
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
  <div class="hero-text"><span class="hero-date">Recruitment</span><h1>Applications</h1><p><?= count($rows) ?> <?= count($rows) === 1 ? 'record' : 'records' ?><?= ($q !== '' || $status || $source || $position !== '') ? ' match your filters' : ' in total' ?></p></div>
  <div class="hero-actions"><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#appModal" id="addBtn"><i class="bi bi-plus-lg"></i> New application</button></div>
</header>

<form class="toolbar anim-up" style="--i:1" method="get">
  <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
  <div class="search"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, email or position" aria-label="Search"></div>
  <select class="form-select" name="source" aria-label="Source"><option value="">All sources</option>
    <option value="public" <?= $source === 'public' ? 'selected' : '' ?>>Public page</option><option value="staff" <?= $source === 'staff' ? 'selected' : '' ?>>Added by staff</option></select>
    <select class="form-select" name="position" aria-label="Filter by role"><option value="">All roles</option><?php foreach ($posList as $p0): ?><option value="<?= e($p0) ?>" <?= $position === $p0 ? 'selected' : '' ?>><?= e($p0) ?></option><?php endforeach; ?></select>
  <div class="tb-actions"><button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button><a class="btn btn-outline-secondary" href="<?= url('pages/applications.php') ?>">Reset</a></div>
  <nav class="chips" aria-label="Filter by status">
    <?php
      $qs0 = fn(string $s) => url('pages/applications.php') . (($x = http_build_query(array_filter(['q' => $q, 'source' => $source, 'position' => $position, 'status' => $s]))) !== '' ? '?' . $x : '');
    ?>
    <a class="chip <?= $status === '' ? 'on' : '' ?>" href="<?= $qs0('') ?>"><span class="dot"></span>All <b><?= $allCount ?></b></a>
    <?php foreach (STATUSES as $s): ?><a class="chip st-<?= strtolower($s) ?> <?= $status === $s ? 'on' : '' ?>" href="<?= $qs0($s) ?>"><span class="dot"></span><?= e($s) ?> <b><?= $cnt[$s] ?></b></a><?php endforeach; ?>
  </nav>
</form>

<section class="panel anim-up" style="--i:2"><div class="table-responsive">
<table class="table table-hover align-middle dtable">
  <thead><tr><th>Applicant</th><th class="d-none d-md-table-cell">Position</th><th class="d-none d-lg-table-cell">Contact</th><th>Status</th><th class="d-none d-lg-table-cell">Added</th><th class="text-end">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr id="row-<?= $r['id'] ?>">
      <td><div class="cell-who"><span class="av st-<?= strtolower($r['status']) ?>"><?= e(strtoupper(mb_substr(trim($r['applicant_name']) ?: '?', 0, 1))) ?></span><div class="min-w-0"><span class="name"><?= e($r['applicant_name']) ?></span><?= $r['source'] === 'public' ? ' <span class="badge text-bg-light">Web</span>' : '' ?><?= !empty($r['self_updated_at']) ? ' <span class="badge text-bg-info" title="The applicant updated their own details on ' . e($r['self_updated_at']) . '"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edited by applicant</span>' : '' ?><small class="d-md-none"><?= e($r['position']) ?></small></div></div></td>
      <td class="d-none d-md-table-cell"><?= e($r['position']) ?></td>
      <td class="d-none d-lg-table-cell"><?= e($r['email']) ?><small><?= e($r['phone']) ?></small></td>
      <td><?= badge($r['status']) ?></td>
      <td class="d-none d-lg-table-cell num small text-body-secondary"><?= e(substr($r['created_at'], 0, 10)) ?></td>
      <td class="text-end text-nowrap">
        <?php if (!empty($r['cv_file'])): ?><span class="btn-group" role="group" aria-label="CV for <?= e($r['applicant_name']) ?>"><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#cvModal" data-id="<?= $r['id'] ?>" data-name="<?= e($r['applicant_name']) ?>" data-file="<?= e($r['cv_name'] ?: 'resume') ?>" data-ext="<?= e(strtolower(pathinfo((string)$r['cv_file'], PATHINFO_EXTENSION))) ?>" data-view="<?= url('api/cv.php?id=' . $r['id'] . '&view=1') ?>" data-download="<?= url('api/cv.php?id=' . $r['id']) ?>" title="Preview CV or resume"><i class="bi bi-eye"></i> CV</button><a class="btn btn-sm btn-outline-secondary" href="<?= url('api/cv.php?id=' . $r['id']) ?>" title="Download CV or resume" aria-label="Download CV for <?= e($r['applicant_name']) ?>"><i class="bi bi-download"></i></a></span><?php endif; ?>
        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#appModal" data-json="<?= e(json_encode($r)) ?>"><i class="bi bi-pencil"></i> Edit</button>
        <?php if (is_admin()): ?><button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#delModal" data-id="<?= $r['id'] ?>" data-name="<?= e($r['applicant_name']) ?>"><i class="bi bi-trash3"></i> Delete</button><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6"><div class="empty-state"><i class="bi bi-inbox"></i><h2>No applications match</h2><p>Try a different search or add a new application.</p></div></td></tr><?php endif; ?>
  </tbody>
</table></div></section>

</div>

<div class="modal fade" id="appModal" data-crud="form" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title h5" data-new="New application" data-edit="Edit application"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="app-applicant_name">Applicant name <span class="req">*</span></label><input class="form-control" id="app-applicant_name" name="applicant_name" required maxlength="120"></div>
      <div class="col-md-6"><label class="form-label" for="app-position">Position <span class="req">*</span></label><select class="form-select" id="app-position" name="position" required><option value="" disabled selected>Choose a position…</option>
        <?php foreach ($jobGroups as $dept => $titles): ?><optgroup label="<?= e($dept) ?>"><?php foreach ($titles as $t): ?><option value="<?= e($t) ?>"><?= e($t) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="form-label" for="app-email">Email <span class="req">*</span></label><input class="form-control" type="email" id="app-email" name="email" required></div>
      <div class="col-md-6"><label class="form-label" for="app-phone">Phone</label><input class="form-control" id="app-phone" name="phone" maxlength="40"></div>
      <div class="col-md-6"><label class="form-label" for="app-status">Status</label><select class="form-select" id="app-status" name="status"><?php foreach (STATUSES as $s): ?><option><?= $s ?></option><?php endforeach; ?></select></div>
      <div class="col-12"><label class="form-label" for="app-notes">Notes</label><textarea class="form-control" id="app-notes" name="notes" rows="3" maxlength="2000"></textarea></div>
      <div class="col-12"><div class="alert alert-danger form-msg d-none mb-0"></div></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit">Save application</button></div>
  </form></div></div>

<div class="modal fade" id="cvModal" tabindex="-1" aria-labelledby="cvTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl modal-fullscreen-lg-down">
  <div class="modal-content cv-modal">
    <div class="modal-header">
      <div class="min-w-0"><span class="eyebrow">CV preview</span><h2 class="modal-title h5 text-truncate" id="cvTitle"></h2><div class="small text-body-secondary text-truncate" id="cvFile"></div></div>
      <div class="cv-actions"><a class="btn btn-sm btn-outline-secondary d-none" id="cvOpen" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> <span class="cv-btn-label">Open in new tab</span></a><a class="btn btn-sm btn-primary" id="cvDownload" href="#"><i class="bi bi-download"></i> <span class="cv-btn-label">Download</span></a><button type="button" class="btn-close ms-1" data-bs-dismiss="modal" aria-label="Close"></button></div>
    </div>
    <div class="modal-body p-0">
      <div class="cv-state" id="cvLoading" role="status"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Loading preview…</div>
      <div class="cv-state d-none" id="cvFallback"><i class="bi bi-file-earmark-text" aria-hidden="true"></i><p class="mb-0" id="cvFallbackMsg"></p></div>
      <iframe class="cv-frame d-none" id="cvFrame" title="CV preview"></iframe>
      <div class="cv-doc d-none" id="cvDoc"></div>
    </div>
  </div></div></div>

<?php if (is_admin()): ?>
<div class="modal fade" id="delModal" data-crud="delete" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title h5">Delete application</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Delete the application from <strong class="js-name"></strong>? This can't be undone.<div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button><button class="btn btn-danger" type="submit">Delete application</button></div>
  </form></div></div>
<?php endif; ?>
<?php include __DIR__ . '/../components/footer.php'; ?>
<script src="<?= url('scripts/applications-cv.js') ?>?v=1"></script>
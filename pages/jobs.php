<?php
// Jobs page (administrators only): the roles shown on the public careers page.
// The page renders HTML; every change is handled by api/jobs.php.
require __DIR__ . '/../auth/session.php';
require_admin();
require_once __DIR__ . '/../connection/jobs.php';

$pdo = db();
$ready  = jobs_table_exists();
$linked = jobs_linked();
$soft   = jobs_soft_deletes();   // true once connection/jobs_soft_delete.sql has been run

$q = trim($_GET['q'] ?? '');
$status = in_array($_GET['status'] ?? '', ['open', 'draft', 'closed', 'expired', 'deleted'], true) ? $_GET['status'] : '';
if (!$soft && $status === 'deleted') $status = '';

$jobs = [];
$depts = [];
$stats = ['all' => 0, 'open' => 0, 'draft' => 0, 'closed' => 0, 'expired' => 0, 'deleted' => 0];
$total = 0;
$perPage = 20;
$totalPages = 1;
$currentPage = 1;

if ($ready) {
    $nd = $soft ? ' AND j.deleted_at IS NULL' : '';   // deleted roles are not counted in the other totals
    $s = $pdo->query("SELECT
            SUM(CASE WHEN 1 = 1$nd THEN 1 ELSE 0 END) AS n_all,
            SUM(CASE WHEN j.[status] = 'open' AND (j.closes_at IS NULL OR j.closes_at > SYSDATETIME())$nd THEN 1 ELSE 0 END) AS n_open,
            SUM(CASE WHEN j.[status] = 'open' AND j.closes_at IS NOT NULL AND j.closes_at <= SYSDATETIME()$nd THEN 1 ELSE 0 END) AS n_expired,
            SUM(CASE WHEN j.[status] = 'draft'$nd THEN 1 ELSE 0 END) AS n_draft,
            SUM(CASE WHEN j.[status] = 'closed'$nd THEN 1 ELSE 0 END) AS n_closed,
            " . ($soft ? 'SUM(CASE WHEN j.deleted_at IS NOT NULL THEN 1 ELSE 0 END)' : '0') . " AS n_deleted
        FROM dbo.apptrack_jobs j")->fetch();
    $stats = ['all' => (int)$s['n_all'], 'open' => (int)$s['n_open'], 'draft' => (int)$s['n_draft'], 'closed' => (int)$s['n_closed'],
              'expired' => (int)$s['n_expired'], 'deleted' => (int)$s['n_deleted']];

    // Deleted roles only appear under the "Deleted" filter.
    $where = [$status === 'deleted' ? 'j.deleted_at IS NOT NULL' : ($soft ? 'j.deleted_at IS NULL' : '1 = 1')];
    $params = [];
    if ($q !== '') {
        $where[] = '(j.title LIKE ? OR j.department LIKE ? OR j.location LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    if ($status === 'open') {
        $where[] = "j.[status] = 'open' AND (j.closes_at IS NULL OR j.closes_at > SYSDATETIME())";
    } elseif ($status === 'expired') {
        $where[] = "j.[status] = 'open' AND j.closes_at IS NOT NULL AND j.closes_at <= SYSDATETIME()";
    } elseif ($status === 'draft' || $status === 'closed') {
        $where[] = 'j.[status] = ?';
        $params[] = $status;
    }
    $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    $count = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs j' . $sqlWhere);
    $count->execute($params);
    $total = (int)$count->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));
    $currentPage = min(max(1, (int)($_GET['p'] ?? 1)), $totalPages);
    $offset = ($currentPage - 1) * $perPage;

    // Applicants per role: by the saved link, plus older records that only have the title.
    $appCount = $linked
        ? '(SELECT COUNT(*) FROM dbo.apptrack_applications a WHERE a.job_id = j.id OR (a.job_id IS NULL AND a.position = j.title))'
        : '(SELECT COUNT(*) FROM dbo.apptrack_applications a WHERE a.position = j.title)';

    $delCol = $soft ? 'j.deleted_at' : 'NULL';
    $st = $pdo->prepare("SELECT j.id, j.slug, j.title, j.department, j.employment_type, j.location, j.shift, j.education, j.summary, j.about,
            j.responsibilities, j.qualifications, j.[status], j.posted_at, j.closes_at, j.created_at, $delCol AS deleted_at,
            CASE WHEN j.[status] = 'open' AND j.closes_at IS NOT NULL AND j.closes_at <= SYSDATETIME() THEN 1 ELSE 0 END AS is_expired,
            $appCount AS applicants
        FROM dbo.apptrack_jobs j" . $sqlWhere . "
        ORDER BY CASE j.[status] WHEN 'open' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END, COALESCE(j.posted_at, j.created_at) DESC, j.id DESC
        OFFSET $offset ROWS FETCH NEXT $perPage ROWS ONLY");
    $st->execute($params);
    $jobs = $st->fetchAll();

    $depts = $pdo->query('SELECT DISTINCT department FROM dbo.apptrack_jobs' . ($soft ? ' WHERE deleted_at IS NULL' : '') . ' ORDER BY department')->fetchAll(PDO::FETCH_COLUMN);
}
if (!$depts) $depts = ['Engineering', 'Quality Control', 'Supply Chain'];

// Choices for the dropdowns in the role form: a starter list plus whatever is already saved on other roles.
$choices = function (array $starter, string $col) use ($pdo, $ready, $soft): array {
    $saved = $ready
        ? $pdo->query("SELECT DISTINCT $col FROM dbo.apptrack_jobs WHERE $col IS NOT NULL AND $col <> ''" . ($soft ? ' AND deleted_at IS NULL' : '') . " ORDER BY $col")->fetchAll(PDO::FETCH_COLUMN)
        : [];
    return array_values(array_unique(array_merge($starter, $saved)));
};
$deptChoices  = $choices(['Engineering', 'Quality Control', 'Supply Chain', 'Production', 'Maintenance', 'Human Resources', 'Administration'], 'department');
$locChoices   = $choices(['Clark Freeport Zone, Pampanga'], 'location');
$shiftChoices = $choices(['Day shift', 'Night shift', 'Mid shift', 'Rotating shift', 'Flexible'], 'shift');
$eduChoices   = $choices(['No formal requirement', 'High School graduate', 'Vocational / TESDA graduate', 'College level', "Bachelor's degree"], 'education');

// A dropdown with an "Other" choice that reveals a text box (scripts/jobs.js shows and hides it).
function job_dropdown(string $name, string $label, array $choices, string $none, int $max, string $hint): void { ?>
  <label class="form-label" for="job-<?= $name ?>"><?= e($label) ?></label>
  <select class="form-select js-other" id="job-<?= $name ?>" name="<?= $name ?>" data-other="job-<?= $name ?>-other">
    <option value=""><?= e($none) ?></option>
    <?php foreach ($choices as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?>
    <option value="__other__">Other (type your own)…</option>
  </select>
  <input class="form-control mt-2" id="job-<?= $name ?>-other" name="<?= $name ?>_other" maxlength="<?= $max ?>" placeholder="<?= e($hint) ?>" aria-label="<?= e($label) ?> (other)" hidden>
<?php }

$chipUrl = fn(string $s) => url('pages/jobs.php') . (($x = http_build_query(array_filter(['q' => $q, 'status' => $s]))) !== '' ? '?' . $x : '');
$pageUrl = fn(int $n) => url('pages/jobs.php?' . http_build_query(array_filter(['q' => $q, 'status' => $status, 'p' => $n])));
$badges = [
    'open'    => ['success',   'check-circle',  'Open'],
    'draft'   => ['secondary', 'pencil',        'Draft'],
    'closed'  => ['dark',      'slash-circle',  'Closed'],
    'expired' => ['warning',   'clock-history', 'Expired'],
    'deleted' => ['light',     'trash3',        'Deleted'],
];
$day = fn($v) => $v ? date('j M Y', strtotime((string)$v)) : '';

$title = 'Jobs';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
$api = url('api/jobs.php');
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">

<div class="dash">

  <header class="hero-card slim anim-up">
    <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
    <div class="hero-text">
      <span class="hero-date">Recruitment</span>
      <h1>Jobs</h1>
      <p>Manage the roles shown on your public careers page. Open a role to publish it, close it to take it down.</p>
    </div>
    <?php if ($ready): ?>
    <button class="dash-btn primary" id="addBtn" type="button" data-bs-toggle="modal" data-bs-target="#jobModal"><i class="bi bi-plus-lg"></i> Add role</button>
    <?php endif; ?>
  </header>

<?php if (!$ready): ?>
  <section class="panel anim-up"><div class="empty-state">
    <i class="bi bi-database-exclamation"></i>
    <h2>The jobs table has not been created yet</h2>
    <p>Open <strong>connection/jobs_upgrade.sql</strong> in SSMS, run it once, then refresh this page.</p>
  </div></section>
<?php else: ?>

  <?php if (!$linked): ?>
  <div class="dash-alert warn flash-in" role="status"><i class="bi bi-link-45deg"></i><span><strong>Applications are not linked to roles yet.</strong> Run <strong>connection/jobs_upgrade.sql</strong> once to add the link. Until then, applicant counts are matched by title.</span></div>
  <?php endif; ?>
  <?php if (!$soft): ?>
  <div class="dash-alert warn flash-in" role="status"><i class="bi bi-trash3"></i><span><strong>Deleting roles is switched off.</strong> Run <strong>connection/jobs_soft_delete.sql</strong> once. Roles are never removed from the database: Delete only hides a role, and it can be restored.</span></div>
  <?php endif; ?>
  <?php if ($stats['all'] === 0 && $stats['deleted'] === 0): ?>
  <div class="dash-alert warn flash-in" role="status"><i class="bi bi-info-circle"></i><span><strong>No roles are saved here yet.</strong> The careers page is showing the built-in starter list. Add your first role, or run <strong>connection/jobs_upgrade.sql</strong> to import the current ones.</span></div>
  <?php endif; ?>

  <form class="toolbar anim-up" method="get">
    <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <div class="search"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search title, department or location" aria-label="Search roles"></div>
    <div class="tb-actions"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel"></i> Search</button><a class="btn btn-outline-secondary" href="<?= url('pages/jobs.php') ?>">Reset</a></div>
    <nav class="chips" aria-label="Filter by status">
      <a class="chip <?= $status === '' ? 'on' : '' ?>" href="<?= e($chipUrl('')) ?>"><span class="dot"></span>All <b><?= $stats['all'] ?></b></a>
      <a class="chip st-approved <?= $status === 'open' ? 'on' : '' ?>" href="<?= e($chipUrl('open')) ?>"><span class="dot"></span>Open <b><?= $stats['open'] ?></b></a>
      <a class="chip st-pending <?= $status === 'draft' ? 'on' : '' ?>" href="<?= e($chipUrl('draft')) ?>"><span class="dot"></span>Draft <b><?= $stats['draft'] ?></b></a>
      <a class="chip st-rejected <?= $status === 'closed' ? 'on' : '' ?>" href="<?= e($chipUrl('closed')) ?>"><span class="dot"></span>Closed <b><?= $stats['closed'] ?></b></a>
      <?php if ($stats['expired'] > 0 || $status === 'expired'): ?>
      <a class="chip st-interview <?= $status === 'expired' ? 'on' : '' ?>" href="<?= e($chipUrl('expired')) ?>"><span class="dot"></span>Expired <b><?= $stats['expired'] ?></b></a>
      <?php endif; ?>
      <?php if ($soft && ($stats['deleted'] > 0 || $status === 'deleted')): ?>
      <a class="chip <?= $status === 'deleted' ? 'on' : '' ?>" href="<?= e($chipUrl('deleted')) ?>"><span class="dot"></span>Deleted <b><?= $stats['deleted'] ?></b></a>
      <?php endif; ?>
    </nav>
  </form>

  <section class="panel anim-up">
    <div class="panel-head">
      <h2>Roles</h2>
      <p class="text-body-secondary mb-0"><?= $total ?> <?= $total === 1 ? 'role' : 'roles' ?><?= ($q !== '' || $status) ? ' match your filters' : ' in total' ?></p>
    </div>
    <div class="table-responsive">
      <table class="table table-hover align-middle dtable">
        <thead>
          <tr><th>Role</th><th class="d-none d-lg-table-cell">Type</th><th>Status</th><th class="d-none d-md-table-cell">Posted</th><th class="d-none d-md-table-cell">Closes</th><th class="d-none d-sm-table-cell text-end">Applicants</th><th class="text-end">Actions</th></tr>
        </thead>
        <tbody>
        <?php foreach ($jobs as $r):
            $isDeleted = !empty($r['deleted_at']);
            $state = $isDeleted ? 'deleted' : ($r['status'] === 'open' ? ((int)$r['is_expired'] ? 'expired' : 'open') : $r['status']);
            [$bc, $bi, $bl] = $badges[$state] ?? $badges['draft'];
            $n = (int)$r['applicants'];
            $quick = $state === 'open' ? ['closed', 'Close', 'x-circle'] : ($state === 'draft' ? ['open', 'Publish', 'box-arrow-up'] : ['open', 'Reopen', 'arrow-counterclockwise']);
            $edit = [
                'id' => (int)$r['id'], 'slug' => $r['slug'], 'title' => $r['title'], 'department' => $r['department'],
                'employment_type' => $r['employment_type'], 'location' => (string)$r['location'], 'shift' => (string)$r['shift'],
                'education' => (string)$r['education'], 'summary' => (string)$r['summary'], 'about' => (string)$r['about'],
                'responsibilities' => implode("\n", job_json_list($r['responsibilities'])),
                'qualifications' => implode("\n", job_json_list($r['qualifications'])),
                'status' => $r['status'], 'closes_at' => $r['closes_at'] ? substr((string)$r['closes_at'], 0, 10) : '',
            ];
            $pub = url('index.php') . '#job-' . $r['slug'];
        ?>
          <tr id="row-<?= (int)$r['id'] ?>">
            <td>
              <div class="min-w-0">
                <span class="name fw-bold"><?= e($r['title']) ?></span>
                <small><?= e($r['department']) ?><?= $r['location'] ? ' · ' . e($r['location']) : '' ?></small>
                <?php if ($isDeleted): ?><small>Deleted <?= e($day($r['deleted_at'])) ?> · applications are kept</small><?php endif; ?>
              </div>
            </td>
            <td class="d-none d-lg-table-cell"><?= e($r['employment_type']) ?></td>
            <td><span class="badge text-bg-<?= $bc ?>"><i class="bi bi-<?= $bi ?> me-1" aria-hidden="true"></i><?= $bl ?></span></td>
            <td class="d-none d-md-table-cell num small text-body-secondary"><?= $r['posted_at'] ? e($day($r['posted_at'])) : '—' ?></td>
            <td class="d-none d-md-table-cell num small text-body-secondary"><?= $r['closes_at'] ? e($day($r['closes_at'])) : '—' ?></td>
            <td class="d-none d-sm-table-cell text-end num">
              <?php if ($n > 0): ?><a href="<?= url('pages/applications.php?position=' . urlencode($r['title'])) ?>" title="See the applications for this role"><?= $n ?></a><?php else: ?>0<?php endif; ?>
            </td>
            <td class="text-end text-nowrap">
              <?php if ($isDeleted): ?>
              <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#restoreJobModal" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['title']) ?>"><i class="bi bi-arrow-counterclockwise"></i> Restore</button>
              <?php else: ?>
              <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#jobModal" data-json="<?= e(json_encode($edit, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>"><i class="bi bi-pencil"></i> Edit</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#jobStatusModal" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['title']) ?>" data-status="<?= $quick[0] ?>"><i class="bi bi-<?= $quick[2] ?>"></i> <?= $quick[1] ?></button>
              <?php if ($state === 'open'): ?>
              <a class="btn btn-sm btn-outline-secondary" href="<?= e($pub) ?>" target="_blank" rel="noopener" title="View on the careers page" aria-label="View <?= e($r['title']) ?> on the careers page"><i class="bi bi-box-arrow-up-right"></i></a>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-copy-link="<?= e($pub) ?>" title="Copy link to this role" aria-label="Copy link to <?= e($r['title']) ?>"><i class="bi bi-link-45deg"></i></button>
              <?php endif; ?>
              <?php if ($soft): ?>
              <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#delJobModal" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['title']) ?>" title="Delete role" aria-label="Delete <?= e($r['title']) ?>"><i class="bi bi-trash3"></i></button>
              <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$jobs): ?>
          <tr><td colspan="7"><div class="empty-state"><i class="bi bi-briefcase"></i><h2>No roles found</h2><p><?= ($q !== '' || $status) ? 'Try a different search or status filter.' : 'Add your first role to get started.' ?></p></div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages > 1): ?>
      <nav class="d-flex justify-content-between align-items-center p-3" aria-label="Role pages">
        <span class="small text-body-secondary">Page <?= $currentPage ?> of <?= $totalPages ?></span>
        <div class="btn-group">
          <a class="btn btn-sm btn-outline-secondary <?= $currentPage <= 1 ? 'disabled' : '' ?>" href="<?= e($pageUrl(max(1, $currentPage - 1))) ?>">Previous</a>
          <a class="btn btn-sm btn-outline-secondary <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" href="<?= e($pageUrl(min($totalPages, $currentPage + 1))) ?>">Next</a>
        </div>
      </nav>
    <?php endif; ?>
  </section>

<?php endif; ?>
</div>

<?php if ($ready): ?>
<!-- Add / edit a role -->
<div class="modal fade" id="jobModal" data-crud="form" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
    <form class="modal-content" data-api="<?= $api ?>">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="create">
      <input type="hidden" name="id" value="">
      <div class="modal-header">
        <h2 class="modal-title h5" data-new="Add role" data-edit="Edit role"></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-8"><label class="form-label" for="job-title">Role title <span class="req">*</span></label><input class="form-control" id="job-title" name="title" required maxlength="120"></div>
          <div class="col-md-4"><?php job_dropdown('department', 'Department', $deptChoices, 'Choose a department', 80, 'Type the department'); ?></div>
          <div class="col-md-4"><label class="form-label" for="job-employment_type">Job type</label><select class="form-select" id="job-employment_type" name="employment_type"><?php foreach (JOB_TYPES as $t): ?><option><?= e($t) ?></option><?php endforeach; ?></select></div>
          <div class="col-md-4"><label class="form-label" for="job-status">Status</label><select class="form-select" id="job-status" name="status"><option value="draft" selected>Draft (not public)</option><option value="open">Open (on the careers page)</option><option value="closed">Closed</option></select></div>
          <div class="col-md-4"><label class="form-label" for="job-closes_at">Closing date</label>
            <div class="input-group">
              <input class="form-control" type="date" id="job-closes_at" name="closes_at">
              <button type="button" class="btn btn-outline-secondary" data-pick-date="job-closes_at" title="Pick from the calendar" aria-label="Pick the closing date from a calendar"><i class="bi bi-calendar3"></i></button>
              <button type="button" class="btn btn-outline-secondary" data-clear-date="job-closes_at" title="Clear the date" aria-label="Clear the closing date"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="form-text">Optional. After this day the role comes down by itself.</div></div>
          <div class="col-md-6"><?php job_dropdown('location', 'Location', $locChoices, 'No location', 120, 'Type the location'); ?></div>
          <div class="col-md-6"><?php job_dropdown('shift', 'Shift', $shiftChoices, 'No shift', 40, 'Type the shift'); ?></div>
          <div class="col-12"><?php job_dropdown('education', 'Education', $eduChoices, 'No requirement shown', 200, 'Type the education requirement'); ?></div>
          <div class="col-12"><label class="form-label" for="job-summary">Summary</label><textarea class="form-control" id="job-summary" name="summary" rows="2" maxlength="1000"></textarea><div class="form-text">The short text on the role card. Required before a role can be opened.</div></div>
          <div class="col-12"><label class="form-label" for="job-about">About the role</label><textarea class="form-control" id="job-about" name="about" rows="4" maxlength="8000"></textarea></div>
          <div class="col-md-6"><label class="form-label" for="job-responsibilities">Responsibilities</label><textarea class="form-control" id="job-responsibilities" name="responsibilities" rows="6"></textarea><div class="form-text">One item per line.</div></div>
          <div class="col-md-6"><label class="form-label" for="job-qualifications">Qualifications</label><textarea class="form-control" id="job-qualifications" name="qualifications" rows="6"></textarea><div class="form-text">One item per line.</div></div>
          <div class="col-12"><label class="form-label" for="job-slug">Link name</label><input class="form-control" id="job-slug" name="slug" maxlength="80" autocomplete="off" placeholder="Leave blank to build it from the title"><div class="form-text">Used in the shareable link (careers page address, then #job-link-name). Changing it breaks links that were already shared.</div></div>
          <div class="col-12"><div class="alert alert-danger form-msg d-none mb-0"></div></div>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save role</button></div>
    </form>
  </div>
</div>

<!-- Open / close a role -->
<div class="modal fade" id="jobStatusModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" data-api="<?= $api ?>">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="set_status">
      <input type="hidden" name="id" value="">
      <input type="hidden" name="status" value="">
      <div class="modal-header"><h2 class="modal-title h5 js-title">Change role</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body"><strong class="js-name"></strong> <span class="js-text"></span><div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary js-btn">Confirm</button></div>
    </form>
  </div>
</div>

<!-- Delete a role -->
<div class="modal fade" id="delJobModal" data-crud="delete" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" data-api="<?= $api ?>">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="">
      <div class="modal-header"><h2 class="modal-title h5">Delete role</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">Delete the role <strong class="js-name"></strong>? It will be hidden from this list and from the careers page. Nothing is erased from the database: its applications are kept, and you can restore the role later from the <strong>Deleted</strong> filter.<div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button><button type="submit" class="btn btn-danger">Delete role</button></div>
    </form>
  </div>
</div>

<!-- Restore a deleted role -->
<div class="modal fade" id="restoreJobModal" data-crud="delete" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" data-api="<?= $api ?>">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="restore">
      <input type="hidden" name="id" value="">
      <div class="modal-header"><h2 class="modal-title h5">Restore role</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">Restore the role <strong class="js-name"></strong>? It comes back to the Jobs list with the status it had (closed, if it was open). It is not shown on the careers page until you open it again.<div class="alert alert-danger form-msg d-none mt-3 mb-0"></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Restore role</button></div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../components/footer.php'; ?>
<script src="<?= url('scripts/jobs.js') ?>?v=2"></script>

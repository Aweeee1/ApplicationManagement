<?php
require __DIR__ . '/../auth/session.php';
require_login();
require_once __DIR__ . '/../connection/jobs.php';
require_once __DIR__ . '/../services/tracking.php';
require_once __DIR__ . '/../services/duplicates.php';
require_once __DIR__ . '/../services/email_templates.php';
require_once __DIR__ . '/../services/owners.php';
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
$posList = db()->query("SELECT DISTINCT position FROM dbo.apptrack_applications WHERE position <> ''" . rb_and('application') . " ORDER BY position")->fetchAll(PDO::FETCH_COLUMN);
$position = trim($_GET['position'] ?? '');
if ($position !== '' && !in_array($position, $posList, true)) $position = '';
$where = []; $params = [];
if (recycle_ready('application')) $where[] = 'deleted_at IS NULL';   // deleted applications live in the Archive
$binCount = can('recycle.view') ? recycle_count('application') : 0;
// Search: name, email, position, notes, phone number (digits, so 0917-123 finds 0917123...) and #ID.
if ($q !== '') {
    $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q) . '%';   // typed % and _ are searched for, not wildcards
    $or = ['applicant_name LIKE ?', 'email LIKE ?', 'position LIKE ?', 'notes LIKE ?'];
    array_push($params, $like, $like, $like, $like);
    $digits = preg_replace('/\D/', '', $q);
    if (strlen($digits) >= 3) { $or[] = sql_digits('phone') . ' LIKE ?'; $params[] = '%' . $digits . '%'; }
    if (preg_match('/^#?(\d{1,9})$/', $q, $m0)) { $or[] = 'id = ?'; $params[] = (int)$m0[1]; }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
// Date applied (from / to, both included).
$okDate = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) ? $v : '';
$from = $okDate($_GET['from'] ?? ''); $to = $okDate($_GET['to'] ?? '');
if ($from && $to && $from > $to) [$from, $to] = [$to, $from];
if ($from) { $where[] = 'created_at >= ?'; $params[] = $from; }
if ($to) { $where[] = 'created_at < DATEADD(DAY, 1, CAST(? AS date))'; $params[] = $to; }
// Owner: me, nobody, or one person.
$ownerOn = owner_ready();
$owners = $ownerOn ? owner_choices() : [];
$ownerIn = (string)($_GET['owner'] ?? '');
$owner = !$ownerOn ? '' : (in_array($ownerIn, ['me', 'none'], true) ? $ownerIn : (isset($owners[(int)$ownerIn]) ? (string)(int)$ownerIn : ''));
$myId = (int)($_SESSION['user']['id'] ?? 0);
if ($owner === 'me') { $where[] = 'assigned_to = ?'; $params[] = $myId; }
elseif ($owner === 'none') $where[] = 'assigned_to IS NULL';
elseif ($owner !== '') { $where[] = 'assigned_to = ?'; $params[] = (int)$owner; }
if ($status) { $where[] = 'status = ?'; $params[] = $status; }
if ($source) { $where[] = 'source = ?'; $params[] = $source; }
if ($position !== '') { $where[] = 'position = ?'; $params[] = $position; }
// Quick view: applicants with an interview in the next 7 days (needs the interviews table).
$iv = (in_array($_GET['iv'] ?? '', ['week', 'past'], true) && tbl_ready('apptrack_interviews')) ? $_GET['iv'] : '';
if ($iv === 'week') $where[] = "id IN (SELECT application_id FROM dbo.apptrack_interviews WHERE [status] = 'scheduled' AND scheduled_at >= CAST(SYSDATETIME() AS date) AND scheduled_at < DATEADD(DAY, 7, CAST(SYSDATETIME() AS date)))";
// Quick view: an interview time has passed but nobody has recorded how it went (still "scheduled").
if ($iv === 'past') $where[] = "id IN (SELECT application_id FROM dbo.apptrack_interviews WHERE [status] = 'scheduled' AND DATEADD(MINUTE, duration_minutes, scheduled_at) < SYSDATETIME())";
// Quick view: applications that share an email or phone number with another one for the same position.
$dup = ($_GET['dup'] ?? '') === '1' ? '1' : '';
if ($dup) $where[] = "id IN (SELECT a2.id FROM dbo.apptrack_applications a2 JOIN dbo.apptrack_applications b2 ON b2.id <> a2.id AND b2.position = a2.position"
    . " AND (LOWER(LTRIM(RTRIM(b2.email))) = LOWER(LTRIM(RTRIM(a2.email))) OR (a2.phone IS NOT NULL AND a2.phone <> '' AND " . sql_digits('b2.phone') . ' = ' . sql_digits('a2.phone') . '))'
    . rb_and('application', 'b2') . rb_and('application', 'a2') . ')';
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
// Filters that live under "More filters" (the panel opens by itself when one of them is set).
$moreCount = ($position !== '' ? 1 : 0) + ($source ? 1 : 0) + ($owner !== '' && $owner !== 'me' ? 1 : 0) + ($from || $to ? 1 : 0);
$filtered = $q !== '' || $status || $source || $position !== '' || $iv || $dup || $from || $to || $owner !== '';

// Sorting (column headers) and paging. Only known columns are ever put into the SQL.
$sortCols = ['name' => 'applicant_name', 'position' => 'position', 'status' => 'status', 'added' => 'created_at'];
$sortKey = (is_string($_GET['sort'] ?? null) && isset($sortCols[$_GET['sort']])) ? $_GET['sort'] : 'added';
$dirIn = $_GET['dir'] ?? '';
$dir = in_array($dirIn, ['asc', 'desc'], true) ? $dirIn : ($sortKey === 'added' ? 'desc' : 'asc');
if ($sortKey === 'status') {   // pipeline order (Pending -> ... -> Rejected), not alphabetical
    $orderCol = 'CASE status';
    foreach (STATUSES as $i0 => $s0) $orderCol .= " WHEN '" . str_replace("'", "''", $s0) . "' THEN $i0";
    $orderCol .= ' ELSE 99 END';
} else $orderCol = $sortCols[$sortKey];
$orderSql = $orderCol . ' ' . strtoupper($dir) . ', id ' . ($sortKey === 'added' ? strtoupper($dir) : 'DESC');
$perOpts = [25, 50, 100];
$perIn = (int)($_GET['per'] ?? 25);
$per = in_array($perIn, $perOpts, true) ? $perIn : 25;
$pageNo = max(1, (int)($_GET['page'] ?? 1));

// CSV export of everything the current filters match (not just this page).
if (($_GET['export'] ?? '') === 'csv') {
    if (!can('applications.export')) { flash('danger', 'Exporting applications needs ' . perm_role_label('applications.export') . ' or above.'); redirect(url('pages/applications.php')); }
    $ivSel = tbl_ready('apptrack_interviews')
        ? ", (SELECT TOP 1 LEFT(CONVERT(varchar(19), i.scheduled_at, 126), 16) FROM dbo.apptrack_interviews i WHERE i.application_id = a.id AND i.[status] = 'scheduled' ORDER BY i.scheduled_at DESC) AS interview_at"
        : ', NULL AS interview_at';
    $ex = db()->prepare('SELECT TOP 10000 a.id, a.applicant_name, a.email, a.phone, a.position, a.status, a.source, a.notes, a.created_at' . $ivSel . ' FROM dbo.apptrack_applications a' . $whereSql . ' ORDER BY ' . $orderSql);
    $ex->execute($params);
    // Applicants type these values themselves, so a cell that starts with = + - or @ is neutralised (spreadsheet formula injection).
    $cell = function ($v): string { $v = str_replace(["\r\n", "\r"], "\n", (string)$v); return preg_match('/^[=+\-@\t]/', $v) ? "'" . $v : $v; };
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="applications-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // lets Excel read accents and Filipino characters correctly
    fputcsv($out, ['ID', 'Applicant', 'Email', 'Phone', 'Position', 'Status', 'Source', 'Interview (date and time)', 'Notes', 'Added'], ',', '"', '\\');
    $n = 0;
    foreach ($ex as $r0) {
        fputcsv($out, array_map($cell, [$r0['id'], $r0['applicant_name'], $r0['email'], $r0['phone'], $r0['position'], $r0['status'], $r0['source'] === 'public' ? 'Public page' : 'Walk-in (added by staff)',
            $r0['interview_at'] ? str_replace('T', ' ', $r0['interview_at']) : '', $r0['notes'], substr((string)$r0['created_at'], 0, 16)]), ',', '"', '\\');
        $n++;
    }
    fclose($out);
    audit('Exported applications', $n . ' row(s) to CSV' . ($q !== '' ? ", search \"$q\"" : '') . ($status ? ", status $status" : '') . ($position !== '' ? ", role $position" : '') . ($source ? ", source $source" : '') . ($iv ? ', interviews this week' : '') . ($from || $to ? ', added ' . ($from ?: 'any') . ' to ' . ($to ?: 'today') : '') . ($owner !== '' ? ', in charge ' . $owner : ''));
    exit;
}

$cs = db()->prepare('SELECT COUNT(*) FROM dbo.apptrack_applications' . $whereSql);
$cs->execute($params);
$total = (int)$cs->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$pageNo = min($pageNo, $pages);
$offset = ($pageNo - 1) * $per;
$st = db()->prepare('SELECT id, applicant_name, last_name, first_name, middle_initial, email, phone, position, status, notes, source, cv_file, cv_name, self_updated_at, secret_expires_at, created_by, created_at, updated_at' . ($ownerOn ? ', assigned_to' : '') . ' FROM dbo.apptrack_applications' . $whereSql . ' ORDER BY ' . $orderSql . " OFFSET $offset ROWS FETCH NEXT $per ROWS ONLY");
$st->execute($params);
$rows = $st->fetchAll();
$canDecide = can('applications.decide');   // Shortlisted, Accepted and Rejected (quick status menu)
$dupMap = dup_counts(array_map(fn($r0) => (int)$r0['id'], $rows));
$creatorIds = array_values(array_unique(array_filter(array_map(fn($r0) => (int)$r0['created_by'], $rows))));
$creators = [];
if ($creatorIds) {
    $cs = db()->query('SELECT id, name, role FROM dbo.apptrack_users WHERE id IN (' . implode(',', $creatorIds) . ')');
    foreach ($cs as $c0) $creators[(int)$c0['id']] = ['name' => $c0['name'], 'role' => role_label($c0['role'])];
}
foreach ($rows as $i0 => $r0) {
    $rows[$i0]['created_by_name'] = $creators[(int)$r0['created_by']]['name'] ?? null;
    $rows[$i0]['created_by_role'] = $creators[(int)$r0['created_by']]['role'] ?? null;
    if ($ownerOn) { $rows[$i0]['assigned_to'] = $r0['assigned_to'] !== null ? (int)$r0['assigned_to'] : ''; $rows[$i0]['owner_name'] = owner_name($r0['assigned_to'] !== null ? (int)$r0['assigned_to'] : null); }
}
$myCount = 0;
if ($ownerOn) { $mc = db()->prepare('SELECT COUNT(*) FROM dbo.apptrack_applications WHERE assigned_to = ?' . rb_and('application')); $mc->execute([$myId]); $myCount = (int)$mc->fetchColumn(); }
// Scheduled interviews for the listed applications (shown under the status, in the popup and filled into the Edit form).
$ivReady = tbl_ready('apptrack_interviews');
$interviewers = [];
if ($ivReady) {
    if ($rows) {
        $ivs = db()->query("SELECT application_id, scheduled_at, LEFT(CONVERT(varchar(19), scheduled_at, 126), 16) AS at_local, duration_minutes, mode, location_or_link, interviewer_id, interviewer_name FROM dbo.apptrack_interviews WHERE [status] = 'scheduled' AND application_id IN (" . implode(',', array_map(fn($r0) => (int)$r0['id'], $rows)) . ') ORDER BY scheduled_at DESC');
        $ivMap = [];
        foreach ($ivs as $v0) $ivMap[(int)$v0['application_id']] ??= $v0;
        foreach ($rows as $i0 => $r0) {
            $v0 = $ivMap[(int)$r0['id']] ?? null;
            $rows[$i0] += ['interview_at' => $v0['at_local'] ?? null, 'interview_duration' => $v0['duration_minutes'] ?? null, 'interview_mode' => $v0['mode'] ?? null,
                           'interview_where' => $v0['location_or_link'] ?? null, 'interviewer_id' => $v0['interviewer_id'] ?? null, 'interviewer_name' => $v0['interviewer_name'] ?? null];
        }
    }
    $interviewers = db()->query("SELECT id, name FROM dbo.apptrack_users WHERE status = 'active'" . rb_and('user') . ' ORDER BY name')->fetchAll();
}
$cnt = array_fill_keys(STATUSES, 0);
foreach (db()->query('SELECT status, COUNT(*) c FROM dbo.apptrack_applications' . rb_where('application') . ' GROUP BY status') as $r0) $cnt[$r0['status']] = (int)$r0['c'];
$allCount = array_sum($cnt);
$title = 'Applications';
$bodyClass = 'admin-page';
$withCvPreview = true;
$jobGroups = job_titles_by_dept();
// Builds a link to this page that keeps the current filters, sort and page size; $over changes some of them (null removes one).
$link = function (array $over = []) use ($q, $source, $position, $status, $iv, $dup, $from, $to, $owner, $sortKey, $dir, $per, $pageNo): string {
    $cur = ['q' => $q, 'source' => $source, 'position' => $position, 'status' => $status, 'iv' => $iv, 'dup' => $dup, 'from' => $from, 'to' => $to, 'owner' => $owner,
            'sort' => ($sortKey !== 'added' || $dir !== 'desc') ? $sortKey : '', 'dir' => ($sortKey !== 'added' || $dir !== 'desc') ? $dir : '',
            'per' => $per !== 25 ? $per : '', 'page' => $pageNo > 1 ? $pageNo : ''];
    $x = http_build_query(array_filter(array_merge($cur, $over), fn($v) => $v !== '' && $v !== null));
    return url('pages/applications.php') . ($x !== '' ? '?' . $x : '');
};
$sortLink = fn(string $k) => $link(['sort' => $k, 'dir' => ($sortKey === $k) ? ($dir === 'asc' ? 'desc' : 'asc') : ($k === 'added' ? 'desc' : 'asc'), 'page' => null]);
include __DIR__ . '/../components/header.php';
$api = url('api/applications.php');
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <div class="hero-text"><h1>Applications</h1><p id="resultCount" role="status" aria-live="polite"><?= $total ?> <?= $total === 1 ? 'record' : 'records' ?><?= $filtered ? ' match your filters' : ' in total' ?></p></div>
  <div class="hero-actions"><?php if (can('recycle.view')): ?><a class="btn btn-outline-secondary" href="<?= url('pages/recycle-bin.php?tab=applications') ?>"><i class="bi bi-archive"></i> Archive<?= $binCount ? ' <span class="badge text-bg-secondary">' . $binCount . '</span>' : '' ?></a> <?php endif; ?><?php if (can('applications.export') && $total > 0): ?><a class="btn btn-outline-secondary" href="<?= e($link(['export' => 'csv', 'page' => null])) ?>" title="Download the <?= $total ?> matching application<?= $total === 1 ? '' : 's' ?> as a CSV file for Excel"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export</a> <?php endif; ?><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#appModal" id="addBtn"><i class="bi bi-plus-lg"></i> New application</button></div>
</header>

<?php if (can('applications.delete') && !recycle_ready('application')): ?>
<div class="dash-alert warn flash-in" role="status"><i class="bi bi-archive"></i><span><strong>Deleting applications is switched off.</strong> Run <strong>connection/recycle_bin.sql</strong> once to turn on the Archive. Nothing is ever erased: deleting moves an item to the Archive, where it can be restored.</span></div>
<?php endif; ?>

<form class="toolbar af anim-up" style="--i:1" method="get" id="filterForm">
  <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
  <?php if ($iv): ?><input type="hidden" name="iv" value="<?= e($iv) ?>"><?php endif; ?>
  <?php if ($dup): ?><input type="hidden" name="dup" value="1"><?php endif; ?>
  <?php if ($owner === 'me'): ?><input type="hidden" name="owner" value="me"><?php endif; ?>
  <?php if ($sortKey !== 'added' || $dir !== 'desc'): ?><input type="hidden" name="sort" value="<?= e($sortKey) ?>"><input type="hidden" name="dir" value="<?= e($dir) ?>"><?php endif; ?>

  <div class="af-row">
    <div class="search"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, email, phone, role or notes" aria-label="Search applications" aria-describedby="searchHelp"></div>
    <button class="btn btn-primary af-go" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span> Search</span></button>
    <button class="btn btn-outline-secondary af-more<?= $moreCount ? ' has-on' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#moreFilters" aria-expanded="<?= $moreCount ? 'true' : 'false' ?>" aria-controls="moreFilters">
      <i class="bi bi-sliders" aria-hidden="true"></i> More filters<?php if ($moreCount): ?> <span class="badge rounded-pill text-bg-primary"><?= $moreCount ?></span><?php endif; ?>
    </button>
    <div class="dropdown" id="viewsMenu">
      <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="bi bi-bookmark-star" aria-hidden="true"></i><span class="d-none d-sm-inline"> Saved views</span></button>
      <div class="dropdown-menu dropdown-menu-end p-2 views-menu">
        <ul class="list-unstyled mb-2" id="viewsList"></ul>
        <p class="small text-body-secondary mb-2" id="viewsEmpty">No saved views yet. Set your filters, then name and save them here.</p>
        <div class="input-group input-group-sm"><input type="text" class="form-control" id="viewName" maxlength="40" placeholder="Name this view" aria-label="Name for this view" autocomplete="off"><button type="button" class="btn btn-primary" id="viewSave">Save</button></div>
        <p class="form-text mb-0">Saved on this browser only.</p>
      </div>
    </div>
  </div>
  <p class="visually-hidden" id="searchHelp">Results update as you type. Searches names, email addresses, phone numbers, roles and notes. Type a number like #42 to find an application by its ID.</p>

  <div class="collapse<?= $moreCount ? ' show' : '' ?>" id="moreFilters">
    <div class="af-more-grid">
      <div><label class="form-label" for="f-position">Role</label><select class="form-select" id="f-position" name="position"><option value="">All roles</option><?php foreach ($posList as $p0): ?><option value="<?= e($p0) ?>" <?= $position === $p0 ? 'selected' : '' ?>><?= e($p0) ?></option><?php endforeach; ?></select></div>
      <div><label class="form-label" for="f-source">Came from</label><select class="form-select" id="f-source" name="source"><option value="">Anywhere</option><option value="public" <?= $source === 'public' ? 'selected' : '' ?>>Careers page</option><option value="staff" <?= $source === 'staff' ? 'selected' : '' ?>>Walk-in (added by staff)</option></select></div>
      <?php if ($ownerOn): ?>
      <div><label class="form-label" for="f-owner">In charge</label><select class="form-select" id="f-owner" name="owner" <?= $owner === 'me' ? 'disabled title="Showing your applications. Turn off My applications to choose someone else."' : '' ?>><option value="">Anyone</option><option value="none" <?= $owner === 'none' ? 'selected' : '' ?>>Nobody yet</option><?php foreach ($owners as $oid => $on0): ?><option value="<?= $oid ?>" <?= $owner === (string)$oid ? 'selected' : '' ?>><?= e($on0) ?><?= $oid === $myId ? ' (you)' : '' ?></option><?php endforeach; ?></select></div>
      <?php endif; ?>
      <fieldset class="af-dates"><legend class="form-label">Applied between</legend>
        <div class="af-dates-in"><input class="form-control" type="date" name="from" value="<?= e($from) ?>" max="<?= date('Y-m-d') ?>" aria-label="From date"><span aria-hidden="true">and</span><input class="form-control" type="date" name="to" value="<?= e($to) ?>" max="<?= date('Y-m-d') ?>" aria-label="To date"></div>
      </fieldset>
      <div><label class="form-label" for="f-per">Rows per page</label><select class="form-select" id="f-per" name="per"><?php foreach ($perOpts as $o0): ?><option value="<?= $o0 ?>" <?= $per === $o0 ? 'selected' : '' ?>><?= $o0 ?></option><?php endforeach; ?></select></div>
      <div class="af-more-actions"><button class="btn btn-primary" type="submit">Apply filters</button></div>
    </div>
  </div>

  <nav class="chips" aria-label="Filter by status">
    <?php $qs0 = fn(string $s) => $link(['status' => $s, 'page' => null]); ?>
    <a class="chip <?= $status === '' ? 'on' : '' ?>" href="<?= e($qs0('')) ?>" <?= $status === '' ? 'aria-current="true"' : '' ?>><span class="dot"></span>All <b><?= $allCount ?></b></a>
    <?php foreach (status_list() as $s): ?><a class="chip st-<?= status_slug($s) ?> <?= $status === $s ? 'on' : '' ?>" href="<?= e($qs0($s)) ?>" <?= $status === $s ? 'aria-current="true"' : '' ?>><span class="dot"></span><?= e($s) ?> <b><?= $cnt[$s] ?></b></a><?php endforeach; ?>
  </nav>
  <div class="quick-views" aria-label="Quick views">
    <?php if ($ownerOn): ?><a class="chip <?= $owner === 'me' ? 'on' : '' ?>" href="<?= e($link(['owner' => $owner === 'me' ? null : 'me', 'page' => null])) ?>" <?= $owner === 'me' ? 'aria-current="true"' : '' ?>><i class="bi bi-person-check" aria-hidden="true"></i> My applications <b><?= $myCount ?></b></a><?php endif; ?>
    <?php if (tbl_ready('apptrack_interviews')): ?><a class="chip <?= $iv === 'week' ? 'on' : '' ?>" href="<?= e($link(['iv' => $iv === 'week' ? null : 'week', 'page' => null])) ?>" <?= $iv === 'week' ? 'aria-current="true"' : '' ?>><i class="bi bi-calendar-week" aria-hidden="true"></i> Interviews in the next 7 days</a><a class="chip <?= $iv === 'past' ? 'on' : '' ?>" href="<?= e($link(['iv' => $iv === 'past' ? null : 'past', 'page' => null])) ?>" <?= $iv === 'past' ? 'aria-current="true"' : '' ?>><i class="bi bi-calendar-x" aria-hidden="true"></i> Interviews with no result yet</a><?php endif; ?>
    <a class="chip <?= $dup ? 'on' : '' ?>" href="<?= e($link(['dup' => $dup ? null : '1', 'page' => null])) ?>" <?= $dup ? 'aria-current="true"' : '' ?>><i class="bi bi-people" aria-hidden="true"></i> Possible duplicates</a>
  </div>

  <?php
    // What is being filtered, each with its own remove button.
    $pills = [];
    if ($q !== '') $pills[] = ['Search: "' . $q . '"', ['q' => null]];
    if ($position !== '') $pills[] = ['Role: ' . $position, ['position' => null]];
    if ($source) $pills[] = [$source === 'public' ? 'From the careers page' : 'Walk-in (added by staff)', ['source' => null]];
    if ($owner === 'none') $pills[] = ['No one in charge yet', ['owner' => null]];
    elseif ($owner !== '' && $owner !== 'me') $pills[] = ['In charge: ' . ($owners[(int)$owner] ?? ''), ['owner' => null]];
    if ($from || $to) $pills[] = ['Applied ' . ($from && $to ? fmt_date($from) . ' to ' . fmt_date($to) : ($from ? 'since ' . fmt_date($from) : 'up to ' . fmt_date($to))), ['from' => null, 'to' => null]];
  ?>
  <?php if ($pills): ?>
  <div class="af-pills" aria-label="Active filters">
    <?php foreach ($pills as [$pl, $off]): ?><a class="af-pill" href="<?= e($link($off + ['page' => null])) ?>"><span><?= e($pl) ?></span><i class="bi bi-x" aria-hidden="true"></i><span class="visually-hidden"> (remove this filter)</span></a><?php endforeach; ?>
    <?php if ($filtered): ?><a class="af-clear" href="<?= e(url('pages/applications.php')) ?>">Clear all filters</a><?php endif; ?>
  </div>
  <?php endif; ?>
</form>

<div class="bulk-bar d-none" id="bulkBar" role="region" aria-label="Bulk actions" data-api="<?= $api ?>" data-csrf="<?= csrf() ?>" data-me="<?= $myId ?>">
  <strong id="bulkCount" role="status" aria-live="polite">0 selected</strong>
  <label class="visually-hidden" for="bulkStatus">Change the status of the selected applications to</label>
  <select class="form-select form-select-sm" id="bulkStatus"><option value="">Change status to…</option><?php foreach (status_list() as $s0): if ($s0 === STATUS_SCHEDULED) continue; if (in_array($s0, ['Shortlisted', 'Accepted', 'Rejected'], true) && !can('applications.decide')) continue; ?><option value="<?= e($s0) ?>"><?= e($s0) ?></option><?php endforeach; ?></select>
  <button type="button" class="btn btn-sm btn-primary" id="bulkApply" disabled>Apply</button>
  <?php if ($ownerOn): ?>
  <label class="visually-hidden" for="bulkOwner">Assign the selected applications to</label>
  <select class="form-select form-select-sm" id="bulkOwner"><option value="">Assign to…</option><option value="<?= $myId ?>">Me</option><?php foreach ($owners as $oid => $on0): if ($oid === $myId) continue; ?><option value="<?= $oid ?>"><?= e($on0) ?></option><?php endforeach; ?><option value="0">Nobody (remove person in charge)</option></select>
  <?php endif; ?>
  <?php if (can('applications.delete') && recycle_ready('application')): ?><button type="button" class="btn btn-sm btn-outline-danger" id="bulkDelete"><i class="bi bi-archive" aria-hidden="true"></i> Archive</button><?php endif; ?>
  <button type="button" class="btn btn-sm btn-link" id="bulkClear">Clear selection</button>
  <small class="text-body-secondary bulk-hint">To schedule an interview, use Edit so you can pick a date.</small>
</div>

<section class="panel anim-up" style="--i:2"><div class="table-responsive">
<table class="table table-hover align-middle dtable stack-sm">
  <caption class="visually-hidden">Applications with their position, contact details, status and available actions</caption>
  <thead><tr><th scope="col" class="sel-cell"><input class="form-check-input" type="checkbox" id="selAll" aria-label="Select all applications on this page"></th><?php $thSort = function (string $k, string $label, string $cls = '') use ($sortKey, $dir, $sortLink) { $on = $sortKey === $k; ?><th scope="col" class="<?= $cls ?>"<?= $on ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '' ?>><a class="th-sort<?= $on ? ' on' : '' ?>" href="<?= e($sortLink($k)) ?>"><?= e($label) ?><i class="bi bi-<?= $on ? ($dir === 'asc' ? 'caret-up-fill' : 'caret-down-fill') : 'chevron-expand' ?>" aria-hidden="true"></i></a></th><?php }; ?><?php $thSort('name', 'Applicant'); $thSort('position', 'Position', 'd-none d-md-table-cell'); ?><th scope="col" class="d-none d-lg-table-cell">Contact</th><?php $thSort('status', 'Status'); $thSort('added', 'Added', 'd-none d-lg-table-cell'); ?><th scope="col" class="text-end">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr id="row-<?= $r['id'] ?>" data-detail="1">
      <td class="sel-cell"><input class="form-check-input row-sel" type="checkbox" value="<?= (int)$r['id'] ?>" aria-label="Select <?= e($r['applicant_name']) ?>"></td>
      <td><div class="cell-who"><span class="av st-<?= status_slug($r['status']) ?>"><?= e(strtoupper(mb_substr(trim($r['applicant_name']) ?: '?', 0, 1))) ?></span><div class="min-w-0"><button type="button" class="name name-link" data-bs-toggle="modal" data-bs-target="#detailModal" title="View all details" aria-label="View details for <?= e($r['applicant_name']) ?>"><?= e($r['applicant_name']) ?></button><?php if ($r['source'] === 'public'): ?> <span class="badge src-badge src-web" title="Applied online on the careers page"><i class="bi bi-globe2 me-1" aria-hidden="true"></i>Web</span><?php else: $wkBy = $r['created_by_name'] ? $r['created_by_name'] . ($r['created_by_role'] ? ' (' . $r['created_by_role'] . ')' : '') : ''; ?> <span class="badge src-badge src-walkin" title="Walk-in applicant, entered by <?= e($wkBy ?: 'a staff member') ?>"><i class="bi bi-person-walking me-1" aria-hidden="true"></i>Walk-in<?= $r['created_by_role'] ? ' · ' . e($r['created_by_role']) : '' ?></span><span class="visually-hidden">, entered by <?= e($wkBy ?: 'a staff member') ?></span><?php endif; ?><?php if (!empty($dupMap[(int)$r['id']])): ?> <a class="badge text-bg-warning text-decoration-none" href="<?= e($link(['q' => $r['email'], 'status' => null, 'source' => null, 'position' => $r['position'], 'iv' => null, 'dup' => null, 'page' => null])) ?>" title="<?= (int)$dupMap[(int)$r['id']] ?> other application<?= $dupMap[(int)$r['id']] === 1 ? '' : 's' ?> for this position with the same email or phone. Click to see them."><i class="bi bi-people-fill me-1" aria-hidden="true"></i>Possible duplicate</a><?php endif; ?><?= !empty($r['self_updated_at']) ? ' <span class="badge text-bg-info" title="The applicant updated their own details on ' . e($r['self_updated_at']) . '"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edited by applicant</span>' : '' ?><small class="d-md-none"><?= e($r['position']) ?></small></div></div></td>
      <td class="d-none d-md-table-cell"><?= e($r['position']) ?><?php if ($ownerOn): ?><small class="owner-line<?= !empty($r['assigned_to']) && (int)$r['assigned_to'] === $myId ? ' is-me' : '' ?>"><i class="bi bi-person" aria-hidden="true"></i> <?= !empty($r['assigned_to']) ? ((int)$r['assigned_to'] === $myId ? 'You' : e($r['owner_name'])) : '<span class="text-body-secondary">No one in charge</span>' ?></small><?php endif; ?></td>
      <td class="d-none d-lg-table-cell"><?= e($r['email']) ?><small><?= e($r['phone']) ?></small></td>
      <td><?php $qs = array_values(array_filter(status_next($r['status']), fn($to) => $to !== $r['status'] && ($canDecide || !in_array($to, ['Shortlisted', 'Accepted', 'Rejected'], true)))); ?>
        <?php if ($qs): ?><div class="dropdown d-inline-block qs"><button type="button" class="qs-btn" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Status: <?= e($r['status']) ?>. Change status of <?= e($r['applicant_name']) ?>" title="Change status"><?= badge($r['status']) ?><i class="bi bi-chevron-down qs-caret" aria-hidden="true"></i></button>
          <ul class="dropdown-menu qs-menu"><li><h3 class="dropdown-header">Move to</h3></li>
            <?php foreach ($qs as $to): $needsEdit = $to === STATUS_SCHEDULED; ?><li><button type="button" class="dropdown-item js-quick-status" data-id="<?= (int)$r['id'] ?>" data-to="<?= e($to) ?>"<?= $needsEdit ? ' data-edit="1"' : '' ?>><span class="dot st-<?= status_slug($to) ?>" aria-hidden="true"></span><?= e($to) ?><?= $needsEdit ? '<span class="hint">Pick a date…</span>' : '' ?></button></li><?php endforeach; ?>
          </ul></div>
        <?php else: ?><?= badge($r['status']) ?><?php endif; ?><?php if (!empty($r['interview_at'])): ?><small class="iv-when" title="Interview date and time"><i class="bi bi-calendar-event" aria-hidden="true"></i> <?= e(fmt_datetime($r['interview_at'])) ?></small><?php endif; ?></td>
      <td class="d-none d-lg-table-cell num small text-body-secondary"><?= e(fmt_date($r['created_at'])) ?></td>
      <td class="text-end text-nowrap row-actions">
        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#appModal" data-json="<?= e(json_encode($r)) ?>" aria-label="Edit <?= e($r['applicant_name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i><span class="d-none d-xl-inline"> Edit</span></button>
        <div class="dropdown d-inline-block">
          <button type="button" class="btn btn-sm btn-outline-secondary row-more" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="More actions for <?= e($r['applicant_name']) ?>"><i class="bi bi-three-dots" aria-hidden="true"></i></button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#detailModal"><i class="bi bi-person-vcard" aria-hidden="true"></i> View details</button></li>
            <?php if (!empty($r['cv_file'])): ?>
            <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#cvModal" data-id="<?= $r['id'] ?>" data-name="<?= e($r['applicant_name']) ?>" data-file="<?= e($r['cv_name'] ?: 'resume') ?>" data-ext="<?= e(strtolower(pathinfo((string)$r['cv_file'], PATHINFO_EXTENSION))) ?>" data-view="<?= url('api/cv.php?id=' . $r['id'] . '&view=1') ?>" data-download="<?= url('api/cv.php?id=' . $r['id']) ?>"><i class="bi bi-eye" aria-hidden="true"></i> Preview CV</button></li>
            <li><a class="dropdown-item" href="<?= url('api/cv.php?id=' . $r['id']) ?>"><i class="bi bi-download" aria-hidden="true"></i> Download CV</a></li>
            <?php endif; ?>
            <?php if ($ownerOn && (int)($r['assigned_to'] ?: 0) !== $myId): ?>
            <li><button type="button" class="dropdown-item js-assign-me" data-id="<?= (int)$r['id'] ?>"><i class="bi bi-person-check" aria-hidden="true"></i> Assign to me</button></li>
            <?php endif; ?>
            <?php if (can('applications.delete') && recycle_ready('application')): ?>
            <li><hr class="dropdown-divider"></li>
            <li><button type="button" class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#delModal" data-id="<?= $r['id'] ?>" data-name="<?= e($r['applicant_name']) ?>"><i class="bi bi-archive" aria-hidden="true"></i> Archive</button></li>
            <?php endif; ?>
          </ul>
        </div>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7"><div class="empty-state">
    <?php if ($filtered): ?><i class="bi bi-search" aria-hidden="true"></i><h2>No applications match these filters</h2><p><?= $owner === 'me' && !$myCount ? 'Nothing is assigned to you yet. Use <strong>Assign to me</strong> in a row\'s menu, or Assign to in the bulk bar.' : 'Try fewer words, a wider date range, or another status.' ?></p><a class="btn btn-outline-primary" href="<?= e(url('pages/applications.php')) ?>">Clear all filters</a>
    <?php else: ?><i class="bi bi-inbox" aria-hidden="true"></i><h2>No applications yet</h2><p>Applications sent from the careers page appear here. You can also add one yourself.</p><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#appModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> New application</button><?php endif; ?>
  </div></td></tr><?php endif; ?>
  </tbody>
</table></div>
<div id="pagerWrap"><?php if ($total > 0): $from0 = $offset + 1; $to0 = min($total, $offset + $per); ?>
<div class="pager-bar">
  <p class="mb-0 small text-body-secondary" role="status">Showing <b><?= $from0 ?>–<?= $to0 ?></b> of <b><?= $total ?></b></p>
  <?php if ($pages > 1): parse_str((string)parse_url($link(['page' => null]), PHP_URL_QUERY), $keep0); ?>
  <form class="page-jump" method="get" action="<?= e(url('pages/applications.php')) ?>">
    <?php foreach ($keep0 as $k0 => $v0): if (is_scalar($v0)): ?><input type="hidden" name="<?= e($k0) ?>" value="<?= e($v0) ?>"><?php endif; endforeach; ?>
    <a class="btn btn-sm btn-outline-secondary <?= $pageNo <= 1 ? 'disabled' : '' ?>" href="<?= $pageNo > 1 ? e($link(['page' => $pageNo - 1 > 1 ? $pageNo - 1 : null])) : '#' ?>" <?= $pageNo <= 1 ? 'tabindex="-1" aria-disabled="true"' : '' ?> aria-label="Previous page"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <label class="mb-0 small" for="pageNo">Page</label>
    <input class="form-control form-control-sm" type="number" id="pageNo" name="page" value="<?= $pageNo ?>" min="1" max="<?= $pages ?>" step="1" inputmode="numeric" required aria-label="Go to page number">
    <span class="small text-body-secondary">of <?= $pages ?></span>
    <button class="btn btn-sm btn-primary" type="submit">Go</button>
    <a class="btn btn-sm btn-outline-secondary <?= $pageNo >= $pages ? 'disabled' : '' ?>" href="<?= $pageNo < $pages ? e($link(['page' => $pageNo + 1])) : '#' ?>" <?= $pageNo >= $pages ? 'tabindex="-1" aria-disabled="true"' : '' ?> aria-label="Next page"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?></div>
</section>

</div>

<div class="modal fade" id="appModal" data-crud="form" tabindex="-1" aria-labelledby="appModalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
  <form class="modal-content" data-api="<?= $api ?>" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="id" value="">
    <div class="modal-header"><div><h2 class="modal-title h5" id="appModalTitle" data-new="New application" data-edit="Edit application"></h2><p class="mb-0 small text-body-secondary">Same details the applicant gives on the careers page.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <p class="text-body-secondary small">Fields marked <span class="req" aria-hidden="true">*</span> are required.</p>
      <div class="row g-3">
        <div class="col-md-5"><label class="form-label" for="app-last_name">Last name <span class="req" aria-hidden="true">*</span></label><input class="form-control" id="app-last_name" placeholder="Dela Cruz" name="last_name" required maxlength="40" autocomplete="off"></div>
        <div class="col-8 col-md-5"><label class="form-label" for="app-first_name">First name <span class="req" aria-hidden="true">*</span></label><input class="form-control" id="app-first_name" placeholder="Juan" name="first_name" required maxlength="40" autocomplete="off"></div>
        <div class="col-4 col-md-2"><label class="form-label" for="app-middle_initial">M.I.<span class="visually-hidden"> (middle initial, optional)</span></label><input class="form-control text-center" id="app-middle_initial" placeholder="P" name="middle_initial" maxlength="1" autocomplete="off"></div>

        <div class="col-md-6"><label class="form-label" for="app-email">Email <span class="req" aria-hidden="true">*</span></label><input class="form-control" type="email" id="app-email" placeholder="juan.delacruz@gmail.com" name="email" required maxlength="150" autocomplete="off"></div>
        <div class="col-md-6"><label class="form-label" for="app-phone">Phone number</label><input class="form-control" type="tel" id="app-phone" name="phone" inputmode="numeric" pattern="09[0-9]{9}" minlength="11" maxlength="11" data-ph-mobile title="11 digits starting with 09" placeholder="09171234567" autocomplete="off" aria-describedby="app-phoneHelp"><div id="app-phoneHelp" class="form-text">Mobile number: 11 digits starting with 09.</div></div>

        <div class="col-md-6"><label class="form-label" for="app-position">Position <span class="req" aria-hidden="true">*</span></label><select class="form-select" id="app-position" name="position" required><option value="" disabled selected>Choose a position…</option>
          <?php foreach ($jobGroups as $dept => $titles): ?><optgroup label="<?= e($dept) ?>"><?php foreach ($titles as $t): ?><option value="<?= e($t) ?>"><?= e($t) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div>
        <div class="col-md-6"><label class="form-label" for="app-status">Status</label><select class="form-select" id="app-status" name="status" data-flow="<?= e(json_encode(status_flow())) ?>" aria-describedby="app-statusFlowHelp"><?php foreach (status_list() as $s): ?><option><?= $s ?></option><?php endforeach; ?></select><div id="app-statusFlowHelp" class="form-text d-none">Only the next steps for this application can be chosen.</div><?php if (!can('applications.decide')): ?><div class="form-text">Shortlisting, accepting or rejecting needs <?= e(perm_role_label('applications.decide')) ?> or above.</div><?php endif; ?></div>

        <?php if ($ownerOn): ?>
        <div class="col-md-6"><label class="form-label" for="app-assigned_to">In charge</label><select class="form-select" id="app-assigned_to" name="assigned_to" aria-describedby="app-ownerHelp"><option value="">Nobody yet</option><option value="<?= $myId ?>" selected>Me (<?= e($owners[$myId] ?? ($_SESSION['user']['name'] ?? '')) ?>)</option><?php foreach ($owners as $oid => $on0): if ($oid === $myId) continue; ?><option value="<?= $oid ?>"><?= e($on0) ?></option><?php endforeach; ?></select><div id="app-ownerHelp" class="form-text">The recruiter who follows this application up. If you choose someone else, they get a notification.</div></div>
        <?php endif; ?>
        <div class="col-12 d-none" id="dupWarn" role="alert" data-api="<?= url('api/duplicates.php') ?>"></div>
        <div class="col-12 d-none" id="interviewBox"><div class="iv-box">
          <div class="iv-title"><i class="bi bi-calendar-event" aria-hidden="true"></i> Interview details</div>
          <?php if (!$ivReady): ?><p class="small text-body-secondary mb-0">Interview scheduling is not set up yet. Run <strong>connection/features_update.sql</strong> once to turn it on. The status can still be saved.</p><?php else: ?>
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="app-interview_at">Date and time <span class="req" aria-hidden="true">*</span></label><input class="form-control" type="text" id="app-interview_at" name="interview_at" autocomplete="off" placeholder="Pick a date and time"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="app-interview_duration">Length</label><select class="form-select" id="app-interview_duration" name="interview_duration"><?php foreach (INTERVIEW_DURATIONS as $m0): ?><option value="<?= $m0 ?>"<?= $m0 === 30 ? ' selected' : '' ?>><?= $m0 >= 60 ? ($m0 / 60) . ($m0 === 60 ? ' hour' : ' hours') : $m0 . ' min' ?></option><?php endforeach; ?></select></div>
            <div class="col-6 col-md-3"><label class="form-label" for="app-interview_mode">Held</label><select class="form-select" id="app-interview_mode" name="interview_mode"><?php foreach (INTERVIEW_MODES as $k0 => $l0): ?><option value="<?= $k0 ?>"><?= e($l0) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label" for="app-interview_where" id="app-whereLabel">Location</label><?= interview_room_select('app-interview_where') ?><input class="form-control" id="app-interview_where" placeholder="HR office, ground floor" name="interview_where" maxlength="300" autocomplete="off"></div>
            <div class="col-md-6"><label class="form-label" for="app-interviewer_id">Interviewer</label><select class="form-select" id="app-interviewer_id" name="interviewer_id"><option value="">Not assigned yet</option><?php foreach ($interviewers as $u0): ?><option value="<?= (int)$u0['id'] ?>"><?= e($u0['name']) ?></option><?php endforeach; ?></select></div>
          </div>
          <?php endif; ?>
        </div></div>

        <div class="col-12 d-none" id="statusNoteBox"><label class="form-label" for="app-status_note">Note for the status history <span class="text-body-secondary fw-normal">(optional)</span></label><input class="form-control" id="app-status_note" name="status_note" maxlength="500" autocomplete="off" placeholder="Why is the status changing? Saved only if you change it."></div>

        <div class="col-12">
          <div class="form-label" id="app-cvLabel">CV or resume <span class="req js-cv-req"<?= CV_REQUIRED ? '' : ' hidden' ?>>*</span><span class="js-cv-opt text-body-secondary fw-normal"<?= CV_REQUIRED ? ' hidden' : '' ?>> (optional)</span></div>
          <div class="cv-current d-none" id="appCvCurrent"><i class="bi bi-paperclip" aria-hidden="true"></i><span>On file: <strong class="js-cv-current-name"></strong>. Choose a new file below only if you want to replace it.</span></div>
          <input class="visually-hidden" type="file" id="app-cv" name="cv" accept=".pdf,.doc,.docx" aria-labelledby="app-cvLabel" data-max="<?= MAX_CV_MB ?>" data-required="<?= CV_REQUIRED ? '1' : '0' ?>">
          <label class="file-drop" for="app-cv"><i class="bi bi-cloud-arrow-up" aria-hidden="true"></i><span><strong>Choose a file</strong><small>PDF or Word, up to <?= MAX_CV_MB ?> MB</small></span></label>
          <div class="file-error bad-note mt-2" role="alert" hidden></div>
        </div>

        <div class="col-12"><label class="form-label" for="app-notes">About the applicant / notes</label><textarea class="form-control" id="app-notes" placeholder="Experience, strengths, or anything the team should know" name="notes" rows="4" maxlength="2000"></textarea></div>
        <div class="col-12"><div class="alert alert-danger form-msg d-none mb-0" aria-live="polite"></div></div>
      </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><i class="bi bi-check2"></i> Save application</button></div>
  </form></div></div>

<div class="modal fade dp-drawer" id="detailModal" tabindex="-1" aria-labelledby="detailTitle" aria-hidden="true" data-notes-api="<?= url('api/notes.php') ?>" data-docs-api="<?= url('api/documents.php') ?>"<?= can('secrets.view') ? ' data-secret-api="' . e(url('api/secret-key.php')) . '"' : '' ?> data-csrf="<?= csrf() ?>"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
  <div class="modal-content dp">
    <div class="modal-header dp-hero">
      <div class="dp-who"><span class="av dp-av" id="dAv" aria-hidden="true"></span>
        <div class="min-w-0"><span class="eyebrow">Applicant details</span><h2 class="modal-title h4 text-truncate" id="detailTitle"></h2><div class="dp-sub text-truncate" id="dSub"></div></div></div>
      <div class="dp-nav">
        <button type="button" class="dp-nav-btn" id="dPrev" aria-label="Previous applicant" title="Previous applicant (↑)"><i class="bi bi-chevron-up" aria-hidden="true"></i></button>
        <span class="dp-pos" id="dPos" aria-live="polite"></span>
        <button type="button" class="dp-nav-btn" id="dNext" aria-label="Next applicant" title="Next applicant (↓)"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
    </div>
    <div class="modal-body">
      <div class="dp-badges" id="dBadges"></div>
      <ol class="dp-steps" id="dSteps" aria-label="Application progress"></ol>
      <div class="dp-actions" id="dActions"></div>
      <div class="dp-grid" id="dGrid"></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><?php if (email_template_list()): ?><button type="button" class="btn btn-outline-primary" id="dEmail"><i class="bi bi-envelope" aria-hidden="true"></i> Email</button><?php endif; ?><button type="button" class="btn btn-primary" id="dEdit"><i class="bi bi-pencil"></i> Edit</button></div>
  </div></div></div>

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

<?php if (can('applications.delete')): ?>
<div class="modal fade" id="delModal" data-crud="delete" tabindex="-1" aria-labelledby="delModalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <form class="modal-content" data-api="<?= $api ?>">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title h5" id="delModalTitle">Archive application</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Archive the application from <strong class="js-name"></strong>? It disappears from this list but stays in the database, with its CV and history. You can restore it from the Archive at any time.<div class="alert alert-danger form-msg d-none mt-3 mb-0" role="alert"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button><button class="btn btn-danger" type="submit">Archive</button></div>
  </form></div></div>
<?php endif; ?>
<?php if (email_template_list()): ?>
<div class="modal fade" id="emailModal" tabindex="-1" aria-labelledby="emailModalTitle" aria-hidden="true" data-api="<?= url('api/email-template.php') ?>" data-csrf="<?= csrf() ?>"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg"><div class="modal-content">
  <div class="modal-header"><div><h2 class="modal-title h5" id="emailModalTitle">Email applicant</h2><p class="mb-0 small text-body-secondary">Check the wording, then open it in your email app. Nothing is sent from here.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-md-5"><label class="form-label" for="emTemplate">Template</label><select class="form-select" id="emTemplate"><?php foreach (email_template_list() as $c0 => $n0): ?><option value="<?= e($c0) ?>"><?= e($n0) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-7"><label class="form-label" for="emTo">To</label><input class="form-control" id="emTo" readonly></div>
    <div class="col-12"><label class="form-label" for="emSubject">Subject</label><input class="form-control" id="emSubject" placeholder="Subject line" maxlength="200"></div>
    <div class="col-12"><label class="form-label" for="emBody">Message</label><textarea class="form-control" id="emBody" placeholder="Write your message to the applicant" rows="14"></textarea></div>
    <div class="col-12"><div class="alert alert-warning mb-0 d-none" id="emWarn" role="alert"></div><div class="alert alert-danger mb-0 d-none" id="emErr" role="alert"></div></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-outline-primary" id="emCopy"><i class="bi bi-clipboard" aria-hidden="true"></i> Copy</button><button type="button" class="btn btn-primary" id="emOpen"><i class="bi bi-envelope-arrow-up" aria-hidden="true"></i> Open in email app</button></div>
</div></div></div>
<?php endif; ?>
<div class="modal fade" id="bulkModal" tabindex="-1" aria-labelledby="bulkModalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title h5" id="bulkModalTitle">Confirm</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><p class="mb-0" id="bulkModalText"></p><div class="alert alert-danger d-none mt-3 mb-0" id="bulkModalErr" role="alert"></div></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="bulkConfirm">Confirm</button></div>
</div></div></div>
<?php include __DIR__ . '/../components/reschedule-modal.php'; ?>
<?php include __DIR__ . '/../components/footer.php'; ?>
<script src="<?= url('scripts/applications-cv.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/applications-cv.js') ?>"></script>
<script src="<?= url('scripts/apply-extras.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/apply-extras.js') ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
<script src="<?= url('scripts/application-form.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/application-form.js') ?>"></script>
<script src="<?= url('scripts/applicant-details.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/applicant-details.js') ?>"></script>
<script src="<?= url('scripts/applications-list.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/applications-list.js') ?>"></script>
<script src="<?= url('scripts/duplicate-warning.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/duplicate-warning.js') ?>"></script>
<script src="<?= url('scripts/email-compose.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/email-compose.js') ?>"></script>

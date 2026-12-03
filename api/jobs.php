<?php
// Job management (administrators only): create, update, change status (open / close), delete and restore.
// Nothing here ever removes a row: delete is a soft delete (deleted_at), so roles and their applications are kept.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../connection/jobs.php';
require_perm('jobs.manage');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);
if (!jobs_table_exists()) json_out(['ok' => false, 'message' => 'The jobs table is missing. Run connection/jobs_upgrade.sql in SSMS first.'], 500);

$pdo = db();
$action = $_POST['action'] ?? '';
$id = (int)($_POST['id'] ?? 0);

function fail(string $m, int $c = 422) { json_out(['ok' => false, 'message' => $m], $c); }
function find_job(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM dbo.apptrack_jobs WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: fail('That role was not found. It may have been deleted.', 404);
}

// ---------------------------------------------------------------- delete (soft) and restore
// Roles are never removed from the database. "Delete" hides a role (deleted_at is set); "Restore" brings it back.
if ($action === 'delete' || $action === 'restore') {
    if (!jobs_soft_deletes()) fail('Run connection/jobs_soft_delete.sql in SSMS first. Roles are never deleted for good, so this needs the deleted_at column.', 500);
    $j = find_job($pdo, $id);

    if ($action === 'delete') {
        if ($j['deleted_at'] !== null) fail('This role is already deleted.');
        // A role that was open is closed on the way out, so restoring it never puts it back on the careers page by surprise.
        $pdo->prepare("UPDATE dbo.apptrack_jobs
                          SET deleted_at = SYSDATETIME(), deleted_by = ?,
                              [status] = CASE WHEN [status] = 'open' THEN 'closed' ELSE [status] END
                        WHERE id = ?")->execute([$_SESSION['user']['id'], $id]);
        audit('Deleted job', "#$id {$j['title']} (kept in the database, can be restored)");
        flash('success', 'Role deleted. It is hidden everywhere, and you can restore it from the Deleted filter.');
        json_out(['ok' => true]);
    }

    if ($j['deleted_at'] === null) fail('This role is not deleted.');
    $dup = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE title = ? AND id <> ? AND deleted_at IS NULL');
    $dup->execute([$j['title'], $id]);
    if ((int)$dup->fetchColumn() > 0) fail('A role with this title already exists. Rename that role first, then restore this one.');
    $pdo->prepare('UPDATE dbo.apptrack_jobs SET deleted_at = NULL, deleted_by = NULL WHERE id = ?')->execute([$id]);
    audit('Restored job', "#$id {$j['title']}");
    flash('success', 'Role restored as ' . $j['status'] . '.' . ($j['status'] === 'closed' ? ' Reopen it when you want it on the careers page.' : ''));
    json_out(['ok' => true]);
}

// ---------------------------------------------------------------- open / close
if ($action === 'set_status') {
    $j = find_job($pdo, $id);
    if (!empty($j['deleted_at'])) fail('This role is deleted. Restore it first.');
    $to = $_POST['status'] ?? '';
    if (!in_array($to, JOB_STATUSES, true)) fail('Choose a valid status.');
    if ($to === 'open' && trim((string)$j['summary']) === '') fail('Add a short summary to this role before opening it. Use Edit to add one.');
    if ($to === 'open') {
        // Opening (or reopening) counts as posting it again. A closing date that has already passed is cleared.
        $pdo->prepare("UPDATE dbo.apptrack_jobs
                          SET [status] = 'open',
                              posted_at = CASE WHEN [status] = 'open' THEN posted_at ELSE SYSDATETIME() END,
                              closes_at = CASE WHEN closes_at IS NOT NULL AND closes_at <= SYSDATETIME() THEN NULL ELSE closes_at END
                        WHERE id = ?")->execute([$id]);
    } else {
        $pdo->prepare('UPDATE dbo.apptrack_jobs SET [status] = ? WHERE id = ?')->execute([$to, $id]);
    }
    audit('Changed job status', "#$id {$j['title']}: {$j['status']} to $to");
    flash('success', $to === 'open' ? 'Role opened. It is now on the careers page.' : ($to === 'closed' ? 'Role closed. It was removed from the careers page.' : 'Role moved to drafts.'));
    json_out(['ok' => true]);
}

if (!in_array($action, ['create', 'update'], true)) fail('Unknown action.', 400);

// ---------------------------------------------------------------- create / update
// A dropdown set to "Other" sends the typed text in <field>_other.
foreach (['department', 'location', 'shift', 'education'] as $field) {
    if (($_POST[$field] ?? '') === '__other__') $_POST[$field] = $_POST[$field . '_other'] ?? '';
}

$tidy = fn($v): string => trim((string)preg_replace('/\s+/u', ' ', (string)$v));   // trims and collapses repeated spaces
$nul  = fn(string $v): ?string => $v === '' ? null : $v;

$title      = $tidy($_POST['title'] ?? '');
$department = $tidy($_POST['department'] ?? '');
$type       = $_POST['employment_type'] ?? 'Full-time';
$location   = $tidy($_POST['location'] ?? '');
$shift      = $tidy($_POST['shift'] ?? '');
$education  = $tidy($_POST['education'] ?? '');
$summary    = $tidy($_POST['summary'] ?? '');
$about      = trim(str_replace("\r\n", "\n", (string)($_POST['about'] ?? '')));
$status     = $_POST['status'] ?? 'draft';
$closesIn   = trim((string)($_POST['closes_at'] ?? ''));
$slugIn     = strtolower(trim((string)($_POST['slug'] ?? '')));

$err = [];
if ($title === '' || mb_strlen($title) > 120) $err[] = 'Enter the role title (up to 120 characters).';
if ($department === '') $department = 'General';
if (mb_strlen($department) > 80) $err[] = 'The department is too long (80 characters max).';
if (!in_array($type, JOB_TYPES, true)) $err[] = 'Choose a valid job type.';
if (mb_strlen($location) > 120) $err[] = 'The location is too long (120 characters max).';
if (mb_strlen($shift) > 40) $err[] = 'The shift is too long (40 characters max).';
if (mb_strlen($education) > 200) $err[] = 'The education line is too long (200 characters max).';
if (mb_strlen($summary) > 1000) $err[] = 'The summary is too long (1000 characters max).';
if (mb_strlen($about) > 8000) $err[] = 'The "About the role" text is too long (8000 characters max).';
if (!in_array($status, JOB_STATUSES, true)) $err[] = 'Choose a valid status.';

[$resp, $e1] = job_parse_lines((string)($_POST['responsibilities'] ?? ''), 'Responsibilities');
[$qual, $e2] = job_parse_lines((string)($_POST['qualifications'] ?? ''), 'Qualifications');
if ($e1) $err[] = $e1;
if ($e2) $err[] = $e2;

if ($status === 'open' && $summary === '') $err[] = 'Add a short summary before opening a role. It is the text on the role card.';

// Closing date: optional. Stored as the end of that day.
$closes = null;
if ($closesIn !== '') {
    $d = DateTime::createFromFormat('!Y-m-d', $closesIn);
    if (!$d || $d->format('Y-m-d') !== $closesIn) {
        $err[] = 'Enter the closing date as a valid date.';
    } else {
        $closes = $d->format('Y-m-d') . ' 23:59:59';
        if ($status === 'open' && $d->format('Y-m-d') < date('Y-m-d')) $err[] = 'The closing date has already passed. Choose a later date, or clear it.';
    }
}

// Titles must be unique: applications store the title, and the application forms offer roles by title.
if ($title !== '') {
    $dup = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE title = ? AND id <> ?' . job_not_deleted_sql());
    $dup->execute([$title, $action === 'update' ? $id : 0]);
    if ((int)$dup->fetchColumn() > 0) $err[] = 'Another role already has this title. Use a different title.';
}

$old = null;
if ($action === 'update') {
    $old = find_job($pdo, $id);
    if (!empty($old['deleted_at'])) fail('This role is deleted. Restore it first.');
}

// Link name (slug): blank = keep the current one (edit) or build it from the title (new).
if ($slugIn === '') {
    $slug = $old ? $old['slug'] : job_unique_slug($pdo, job_slugify($title));
} else {
    $slug = $slugIn;
    if (strlen($slug) > 80 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        $err[] = 'The link name may only use lowercase letters, numbers and single hyphens (80 characters max).';
    } else {
        $su = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE slug = ? AND id <> ?');
        $su->execute([$slug, $action === 'update' ? $id : 0]);
        if ((int)$su->fetchColumn() > 0) $err[] = 'Another role already uses that link name.';
    }
}
if ($err) fail(implode(' ', $err));

$respJson = $resp ? json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
$qualJson = $qual ? json_encode($qual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

if ($action === 'create') {
    $pdo->prepare('INSERT INTO dbo.apptrack_jobs
            (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at, closes_at, created_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,' . ($status === 'open' ? 'SYSDATETIME()' : 'NULL') . ',?,?)')
        ->execute([$slug, $title, $department, $type, $nul($location), $nul($shift), $nul($education), $nul($summary), $nul($about),
                   $respJson, $qualJson, $status, $closes, $_SESSION['user']['id']]);
    $newId = (int)$pdo->lastInsertId();
    audit('Created job', "#$newId $title ($status)");
    flash('success', 'Role added' . ($status === 'open' ? ' and opened on the careers page.' : ' as a ' . $status . '.'));
    json_out(['ok' => true]);
}

// update
$postedSql = ($status === 'open' && $old['status'] !== 'open') ? 'SYSDATETIME()' : 'posted_at';   // opening a role counts as posting it
$renamed = 0;
try {
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE dbo.apptrack_jobs
                      SET slug = ?, title = ?, department = ?, employment_type = ?, location = ?, shift = ?, education = ?, summary = ?, about = ?,
                          responsibilities = ?, qualifications = ?, [status] = ?, closes_at = ?, posted_at = $postedSql
                    WHERE id = ?")
        ->execute([$slug, $title, $department, $type, $nul($location), $nul($shift), $nul($education), $nul($summary), $nul($about),
                   $respJson, $qualJson, $status, $closes, $id]);
    if ($title !== $old['title']) {
        // Applications keep the role title as text, so a renamed role is renamed on its applications too.
        if (jobs_linked()) {
            $r = $pdo->prepare('UPDATE dbo.apptrack_applications SET position = ? WHERE job_id = ? OR (job_id IS NULL AND position = ?)');
            $r->execute([$title, $id, $old['title']]);
        } else {
            $r = $pdo->prepare('UPDATE dbo.apptrack_applications SET position = ? WHERE position = ?');
            $r->execute([$title, $old['title']]);
        }
        $renamed = $r->rowCount();
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
audit('Updated job', "#$id $title ($status)" . ($renamed ? ", renamed on $renamed application" . ($renamed === 1 ? '' : 's') : ''));
flash('success', 'Role updated.');
json_out(['ok' => true]);

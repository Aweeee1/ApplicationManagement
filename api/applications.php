<?php
// Staff CRUD for applications. Create/update: any signed-in user (deciding: Shortlisted, Accepted or Rejected needs HR Supervisor and above). Delete: HR Manager and above.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/applications.php';
require_once __DIR__ . '/../services/tracking.php';
require_once __DIR__ . '/../services/documents.php';
require_once __DIR__ . '/../services/owners.php';
require_once __DIR__ . '/../services/mailer.php';
require_once __DIR__ . '/../connection/jobs.php';
// Safety net for an older connection/jobs.php that has no job_titles().
if (!function_exists('job_titles')) {
    function job_titles(): array { return array_values(array_unique(array_column(jobs(), 'title'))); }
}
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
// A file bigger than PHP allows arrives as an empty request.
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) json_out(['ok' => false, 'message' => 'That file is too big. Please send a file under ' . MAX_CV_MB . ' MB.'], 413);
if (!csrf_ok()) json_out(['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 419);

$pdo = db();
$action = $_POST['action'] ?? '';
$id = (int)($_POST['id'] ?? 0);

if ($action === 'delete') {
    if (!can('applications.delete')) json_out(['ok' => false, 'message' => 'Deleting applications needs ' . perm_role_label('applications.delete') . ' or above.'], 403);
    // Nothing is erased: the row is only marked as deleted, so it can be restored from the Archive.
    if (!recycle_ready('application')) json_out(['ok' => false, 'message' => 'Deleting is switched off until the Archive is set up. Run connection/recycle_bin.sql in SSMS once.'], 500);
    $st = $pdo->prepare('SELECT applicant_name FROM dbo.apptrack_applications WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) json_out(['ok' => false, 'message' => 'Application not found.'], 404);
    $pdo->prepare('UPDATE dbo.apptrack_applications SET deleted_at = SYSDATETIME(), deleted_by = ? WHERE id = ?')->execute([$_SESSION['user']['id'], $id]);
    audit('Deleted application', "#$id {$row['applicant_name']} (archived, kept in the database)");
    $_SESSION['undo_archive'] = ['ids' => [$id], 'at' => time()];   // the message after the reload offers Undo
    flash('success', 'Application archived. It stays in the database and can be restored from the Archive at any time.');
    json_out(['ok' => true]);
}

// ---- Undo: put back what this person just archived (the Undo button in the message after archiving) ----
// Only the applications archived in this session's last archive action, by this person, in the last 2 minutes.
if ($action === 'undo_delete') {
    if (!can('applications.delete')) json_out(['ok' => false, 'message' => 'Restoring applications needs ' . perm_role_label('applications.delete') . ' or above.'], 403);
    $undo = $_SESSION['undo_archive'] ?? null;
    unset($_SESSION['undo_archive']);
    if (!$undo || time() - (int)$undo['at'] > 120 || empty($undo['ids'])) json_out(['ok' => false, 'message' => 'It is too late to undo here. You can still restore it from the Archive.'], 410);
    $ids = array_values(array_map('intval', $undo['ids']));
    $in = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = $pdo->prepare("UPDATE dbo.apptrack_applications SET deleted_at = NULL, deleted_by = NULL WHERE deleted_at IS NOT NULL AND deleted_by = ? AND id IN ($in)");
        $st->execute(array_merge([(int)$_SESSION['user']['id']], $ids));
    } catch (Throwable $e) {
        if (is_unique_violation($e)) json_out(['ok' => false, 'message' => 'This applicant has applied again for the same role since, so the old application cannot come back as well. You can find it in the Archive.'], 409);
        throw $e;
    }
    $n = $st->rowCount();
    if ($n) audit('Restored application (undo)', $n . ' put back right after archiving: ' . id_list($ids));
    flash($n ? 'success' : 'warning', $n ? ($n === 1 ? 'Application restored.' : $n . ' applications restored.') : 'Nothing to put back: it may already have been restored.');
    json_out(['ok' => true, 'count' => $n]);
}

// ---- Bulk actions (several applications at once, from the checkboxes on the list) ----
if (in_array($action, ['bulk_status', 'bulk_delete', 'bulk_assign'], true)) {
    $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[,\s]+/', (string)($_POST['ids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)), fn($n) => $n > 0)));
    if (!$ids) json_out(['ok' => false, 'message' => 'Select at least one application first.'], 422);
    if (count($ids) > 100) json_out(['ok' => false, 'message' => 'Select 100 applications or fewer at a time.'], 422);
    $in = implode(',', array_fill(0, count($ids), '?'));

    if ($action === 'bulk_assign') {
        if (!owner_ready()) json_out(['ok' => false, 'message' => 'Choosing who is in charge is switched off until connection/assignments_update.sql has been run in SSMS.'], 500);
        [$owner, $problem] = owner_clean($_POST['owner'] ?? '');
        if ($problem) json_out(['ok' => false, 'message' => $problem], 422);
        $st = $pdo->prepare("SELECT id, applicant_name, position, assigned_to FROM dbo.apptrack_applications WHERE id IN ($in)" . rb_and('application'));
        $st->execute($ids);
        $found = $st->fetchAll();
        if (!$found) json_out(['ok' => false, 'message' => 'Those applications were not found. Refresh the page and try again.'], 404);
        $move = array_values(array_filter($found, fn($r0) => (int)$r0['assigned_to'] !== (int)$owner));
        if ($move) {
            $mids = array_map(fn($r0) => (int)$r0['id'], $move);
            $pdo->prepare('UPDATE dbo.apptrack_applications SET assigned_to = ? WHERE id IN (' . implode(',', array_fill(0, count($mids), '?')) . ')')
                ->execute(array_merge([$owner], $mids));
            audit('Assigned applications (bulk)', count($mids) . ' to ' . ($owner ? owner_name($owner) . " (#$owner)" : 'nobody') . ': ' . id_list($mids));
            // Who is told: the person now in charge, each person taken off, and HR. One message each, however many applications.
            $by = notify_actor();
            $me = (int)($_SESSION['user']['id'] ?? 0);
            $names = fn(array $rows) => implode(', ', array_slice(array_map(fn($r0) => $r0['applicant_name'], $rows), 0, 3)) . (count($rows) > 3 ? ' and ' . (count($rows) - 3) . ' more' : '');
            $one = fn(array $r0) => $r0['applicant_name'] . ($r0['position'] ? ' (' . $r0['position'] . ')' : '');
            if ($owner) {
                $n0 = count($move);
                notify_user($owner, (int)$move[0]['id'], 'application_assigned', $n0 === 1 ? 'You are now in charge' : 'You are now in charge of ' . $n0 . ' applications',
                    $n0 === 1 ? $by . ' put you in charge of ' . $one($move[0]) . '.' : $by . ' put you in charge of ' . $names($move) . '. Open "My applications" to see them.');
            }
            $byOld = [];
            foreach ($move as $r0) if ((int)$r0['assigned_to']) $byOld[(int)$r0['assigned_to']][] = $r0;
            foreach ($byOld as $oldId => $rows) {
                notify_user($oldId, (int)$rows[0]['id'], 'application_unassigned', count($rows) === 1 ? 'Taken off an application' : 'Taken off ' . count($rows) . ' applications',
                    $by . ' took you off ' . (count($rows) === 1 ? $one($rows[0]) : $names($rows)) . '.' . ($owner ? ' ' . owner_name($owner) . ' is now in charge.' : ''));
            }
            notify_admins((int)$move[0]['id'], 'assignment_changed', 'Person in charge changed',
                $by . ($owner ? ' put ' . ($owner === $me ? 'themselves' : owner_name($owner)) . ' in charge of ' : ' removed the person in charge of ')
                . (count($move) === 1 ? $one($move[0]) : count($move) . ' applications: ' . $names($move)) . '.',
                array_merge([$me, (int)$owner], array_keys($byOld)));
        }
        $n = count($move);
        $who = $owner ? (($owner === (int)($_SESSION['user']['id'] ?? 0)) ? 'you' : owner_name($owner)) : 'nobody';
        flash($n ? 'success' : 'info', $n ? $n . ($n === 1 ? ' application is' : ' applications are') . ' now assigned to ' . $who . '.' : 'Nothing to change: the selected applications are already assigned to ' . $who . '.');
        json_out(['ok' => true, 'count' => $n]);
    }

    if ($action === 'bulk_delete') {
        if (!can('applications.delete')) json_out(['ok' => false, 'message' => 'Deleting applications needs ' . perm_role_label('applications.delete') . ' or above.'], 403);
        if (!recycle_ready('application')) json_out(['ok' => false, 'message' => 'Deleting is switched off until the Archive is set up. Run connection/recycle_bin.sql in SSMS once.'], 500);
        $st = $pdo->prepare("SELECT id, applicant_name FROM dbo.apptrack_applications WHERE deleted_at IS NULL AND id IN ($in)");
        $st->execute($ids);
        $found = $st->fetchAll();
        if (!$found) json_out(['ok' => false, 'message' => 'Those applications were not found. Refresh the page and try again.'], 404);
        $fids = array_map(fn($r0) => (int)$r0['id'], $found);
        $pdo->prepare('UPDATE dbo.apptrack_applications SET deleted_at = SYSDATETIME(), deleted_by = ? WHERE deleted_at IS NULL AND id IN (' . implode(',', array_fill(0, count($fids), '?')) . ')')
            ->execute(array_merge([$_SESSION['user']['id']], $fids));
        audit('Deleted applications (bulk)', count($fids) . ' archived, kept in the database: ' . id_list($fids));
        $_SESSION['undo_archive'] = ['ids' => $fids, 'at' => time()];
        $n = count($fids);
        flash('success', $n . ($n === 1 ? ' application was' : ' applications were') . ' archived. ' . ($n === 1 ? 'It stays' : 'They stay') . ' in the database and can be restored from the Archive at any time.');
        json_out(['ok' => true, 'count' => $n]);
    }

    // bulk_status
    $newStatus = (string)($_POST['status'] ?? '');
    if (!in_array($newStatus, STATUSES, true)) json_out(['ok' => false, 'message' => 'Choose a status.'], 422);
    if ($newStatus === STATUS_SCHEDULED) json_out(['ok' => false, 'message' => 'An interview needs a date and time, so open each application with Edit to schedule it.'], 422);
    $decision = in_array($newStatus, ['Shortlisted', 'Accepted', 'Rejected'], true);
    if ($decision && !can('applications.decide')) json_out(['ok' => false, 'message' => 'Shortlisting, accepting or rejecting an application needs ' . perm_role_label('applications.decide') . ' or above. Choose another status, or ask a supervisor.'], 403);
    $note = trim((string)($_POST['status_note'] ?? '')) ?: 'Changed in bulk from the applications list';
    $st = $pdo->prepare("SELECT id, applicant_name, position, status" . (owner_ready() ? ', assigned_to' : '') . " FROM dbo.apptrack_applications WHERE id IN ($in)" . rb_and('application'));
    $st->execute($ids);
    $found = $st->fetchAll();
    if (!$found) json_out(['ok' => false, 'message' => 'Those applications were not found. Refresh the page and try again.'], 404);
    // Applications already at this status are left alone, and so are those the pipeline does not allow to move
    // straight to it (see STATUS_FLOW in services/tracking.php). Everything else changes together, or not at all.
    $same = 0; $blocked = []; $ivBefore = [];
    try {
        $changed = db_tx(function (PDO $pdo) use ($found, $newStatus, $note, &$same, &$blocked, &$ivBefore) {
            $changed = [];
            foreach ($found as $r0) {
                if ($r0['status'] === $newStatus) { $same++; continue; }
                if (!status_can_move($r0['status'], $newStatus)) { $blocked[] = $r0; continue; }
                $aid = (int)$r0['id'];
                $curIv = tbl_ready('apptrack_interviews') ? interview_current($aid) : null;
                $pdo->prepare('UPDATE dbo.apptrack_applications SET status = ? WHERE id = ?')->execute([$newStatus, $aid]);
                status_log($aid, $r0['status'], $newStatus, $note);
                withdraw_stamp($pdo, $aid, $newStatus);
                interview_apply($aid, $newStatus, null, $curIv);   // an open interview is completed or cancelled, same as when editing one by one
                if ($curIv) $ivBefore[] = [$aid, $r0['applicant_name'], (string)$r0['position'], $curIv];
                $changed[] = $aid;
            }
            return $changed;
        });
    } catch (Throwable $e) {
        if (is_unique_violation($e)) json_out(['ok' => false, 'message' => 'Nothing was changed: one of the selected applicants has applied again for the same role, so reopening the old application would make a duplicate. Open them one by one instead.'], 409);
        throw $e;
    }
    if ($changed) audit('Changed status (bulk)', count($changed) . " application(s) set to $newStatus: " . id_list($changed));
    $mailFail = 0; $mailed = 0;
    foreach ($ivBefore as [$aid, $aname, $apos, $curIv]) {
        interview_notify($aid, $aname, $apos, $curIv, null, $newStatus, false);   // the person in charge gets the status message below instead
        $mn = interview_mail($aid, $curIv, null, $newStatus);   // applicants whose interview was called off are emailed
        if ($mn !== '') { if (str_contains($mn, 'could not')) $mailFail++; else $mailed++; }
    }   // tell interviewers whose interviews were called off
    // Tell each person in charge (one message each) that someone else changed the status of their applications.
    if ($changed) {
        $by = notify_actor();
        $byOwner = [];
        foreach ($found as $r0) if (in_array((int)$r0['id'], $changed, true) && (int)($r0['assigned_to'] ?? 0)) $byOwner[(int)$r0['assigned_to']][] = $r0;
        foreach ($byOwner as $ownerId => $rows) {
            $first = $rows[0];
            notify_user($ownerId, (int)$first['id'], 'status_changed', count($rows) === 1 ? 'Status changed' : count($rows) . ' of your applications changed',
                count($rows) === 1
                    ? $by . ' moved ' . $first['applicant_name'] . ($first['position'] ? ' (' . $first['position'] . ')' : '') . ' from ' . $first['status'] . ' to ' . $newStatus . '.'
                    : $by . ' moved ' . implode(', ', array_slice(array_column($rows, 'applicant_name'), 0, 3)) . (count($rows) > 3 ? ' and ' . (count($rows) - 3) . ' more' : '') . ' to ' . $newStatus . '.');
        }
    }
    $n = count($changed);
    $parts = [];
    if ($same) $parts[] = "$same already had that status.";
    if ($blocked) {
        $froms = array_values(array_unique(array_column($blocked, 'status')));
        $parts[] = count($blocked) . ' could not move straight to ' . $newStatus . ' from ' . implode(' / ', $froms) . ' and were left as they were.';
    }
    if ($n === 0 && !$blocked) $msg = 'Nothing to change: the selected applications already have that status.';
    elseif ($n === 0) $msg = 'Nothing was changed. ' . implode(' ', $parts);
    else $msg = $n . ($n === 1 ? ' application' : ' applications') . ' set to ' . $newStatus . '.' . ($parts ? ' ' . implode(' ', $parts) : '');
    if ($mailed) $msg .= ' ' . $mailed . ' applicant' . ($mailed === 1 ? ' was' : 's were') . ' emailed that their interview was cancelled.';
    if ($mailFail) $msg .= ' ' . $mailFail . ' applicant' . ($mailFail === 1 ? '' : 's') . ' could not be emailed about the cancelled interview, so please contact them yourself.';
    // quiet=1: the list updates itself and shows the message (quick status menu), so nothing waits for the next page.
    if (($_POST['quiet'] ?? '') === '1') {
        $extra = trim(($mailed ? 'The applicant was emailed that their interview was cancelled.' : '') . ($mailFail ? ' The applicant could not be emailed about the cancelled interview, so please contact them yourself.' : ''));
        json_out(['ok' => true, 'count' => $n, 'blocked' => count($blocked), 'message' => $msg, 'extra' => $extra, 'warn' => $mailFail > 0]);
    }
    flash($n === 0 && $blocked || $mailFail ? 'warning' : 'success', $msg);
    json_out(['ok' => true, 'count' => $n, 'blocked' => count($blocked)]);
}

if (!in_array($action, ['create', 'update'], true)) json_out(['ok' => false, 'message' => 'Unknown action.'], 400);
// Same rules as the public form: last name, first name and middle initial are separate, and the phone number is digits only.
[$f, $err] = clean_application($_POST, true);

// The position must be one of the open roles. When editing, the application's current position is also accepted,
// so records from an older role list can still be saved without being forced to change.
$roles = job_titles();
$existing = null;
if ($action === 'update') {
    $cur = $pdo->prepare('SELECT position, status, source, cv_file, cv_name' . (owner_ready() ? ', assigned_to' : '') . ' FROM dbo.apptrack_applications WHERE id = ?' . rb_and('application'));
    $cur->execute([$id]);
    $existing = $cur->fetch();
    if (!$existing) json_out(['ok' => false, 'message' => 'Application not found.'], 404);
    $roles[] = $existing['position'];
}
if ($f['position'] !== '' && !in_array($f['position'], $roles, true)) $err[] = 'Choose one of the open positions from the list.';

// A CV is required for a new application when the public form requires one. When editing, an existing CV is kept unless a new file is chosen.
$up = $_FILES['cv'] ?? null;
$hasUpload = $up && $up['error'] !== UPLOAD_ERR_NO_FILE;
if ($action === 'create' && !$hasUpload && CV_REQUIRED) $err[] = 'Please attach the applicant\'s CV or resume.';

// Interview details are needed when the status is Scheduled for Interview.
$iv = null; $curIv = null;
if (tbl_ready('apptrack_interviews')) {
    if ($action === 'update') $curIv = interview_current($id);
    // An application that was already scheduled before dates were recorded can still be edited without one.
    $legacy = $action === 'update' && !$curIv && ($existing['status'] ?? '') === STATUS_SCHEDULED && trim((string)($_POST['interview_at'] ?? '')) === '';
    if ($f['status'] === STATUS_SCHEDULED && !$legacy) {
        [$iv, $ivErr] = clean_interview($_POST, $curIv, $action === 'update' ? $id : 0);
        $err = array_merge($err, $ivErr);
    }
}
// Owner (the recruiter looking after it). Left as it is when the form does not send the field.
$ownerOn = owner_ready() && array_key_exists('assigned_to', $_POST);
$oldOwner = isset($existing['assigned_to']) ? (int)$existing['assigned_to'] : null;
$owner = $oldOwner;
if ($ownerOn) { [$owner, $ownerErr] = owner_clean($_POST['assigned_to'], $oldOwner); if ($ownerErr) $err[] = $ownerErr; }
if ($err) json_out(['ok' => false, 'message' => implode(' ', $err)], 422);
$statusNote = trim((string)($_POST['status_note'] ?? ''));
if (mb_strlen($statusNote) > 500) json_out(['ok' => false, 'message' => 'The status note is too long (500 characters max).'], 422);

// Final decisions are for supervisors and above. Anyone may keep an application at the status it already has.
if (in_array($f['status'], ['Shortlisted', 'Accepted', 'Rejected'], true) && !can('applications.decide')) {
    $was = $existing['status'] ?? '';
    if ($was !== $f['status']) json_out(['ok' => false, 'message' => 'Shortlisting, accepting or rejecting an application needs ' . perm_role_label('applications.decide') . ' or above. Choose another status, or ask a supervisor.'], 403);
}

// When editing, the status must follow the pipeline (STATUS_FLOW in services/tracking.php).
if ($action === 'update' && !status_can_move((string)$existing['status'], $f['status']))
    json_out(['ok' => false, 'message' => status_move_error((string)$existing['status'], $f['status'])], 422);

// Everything else is valid, so the file is stored last (a rejected form never leaves an orphan file behind).
$cvFile = $existing['cv_file'] ?? null;
$cvName = $existing['cv_name'] ?? null;
$newCv = false;
if ($hasUpload) {
    [$stored, $orig, $problem] = store_cv($up);
    if ($problem) json_out(['ok' => false, 'message' => $problem], 422);
    $cvFile = $stored; $cvName = $orig; $newCv = true;
}

// The application row, its role link, its status history and its interview are saved in one transaction:
// if any step fails, none of them is saved (and a newly uploaded CV is removed again).
try {
    if ($action === 'create') {
        $newId = db_tx(function (PDO $pdo) use ($f, $cvFile, $cvName, $statusNote, $iv, $newCv, $ownerOn, $owner) {
            $pdo->prepare("INSERT INTO dbo.apptrack_applications (applicant_name,last_name,first_name,middle_initial,email,phone,position,status,notes,source,cv_file,cv_name,created_by) VALUES (?,?,?,?,?,?,?,?,?,'staff',?,?,?)")
                ->execute([$f['applicant_name'], $f['last_name'], $f['first_name'], $f['middle_initial'], $f['email'], $f['phone'], $f['position'], $f['status'], $f['notes'], $cvFile, $cvName, $_SESSION['user']['id']]);
            $newId = (int)$pdo->lastInsertId();
            if ($ownerOn && $owner) $pdo->prepare('UPDATE dbo.apptrack_applications SET assigned_to = ? WHERE id = ?')->execute([$owner, $newId]);
            job_link_application($newId, $f['position']);
            status_log($newId, null, $f['status'], $statusNote !== '' ? $statusNote : 'Added by staff');
            interview_apply($newId, $f['status'], $iv, null);
            if ($newCv) doc_record($pdo, $newId, 'cv', $cvFile, (string)$cvName, 'staff');
            return $newId;
        });
    } else {
        db_tx(function (PDO $pdo) use ($f, $cvFile, $cvName, $statusNote, $iv, $curIv, $existing, $id, $newCv, $ownerOn, $owner) {
            $pdo->prepare('UPDATE dbo.apptrack_applications SET applicant_name=?, last_name=?, first_name=?, middle_initial=?, email=?, phone=?, position=?, status=?, notes=?, cv_file=?, cv_name=? WHERE id=?')
                ->execute([$f['applicant_name'], $f['last_name'], $f['first_name'], $f['middle_initial'], $f['email'], $f['phone'], $f['position'], $f['status'], $f['notes'], $cvFile, $cvName, $id]);
            if ($ownerOn) $pdo->prepare('UPDATE dbo.apptrack_applications SET assigned_to = ? WHERE id = ?')->execute([$owner, $id]);
            job_link_application($id, $f['position']);
            if (($existing['status'] ?? '') !== $f['status']) status_log($id, $existing['status'] ?? null, $f['status'], $statusNote);
            if (($existing['status'] ?? '') !== $f['status']) withdraw_stamp($pdo, $id, $f['status']);
            interview_apply($id, $f['status'], $iv, $curIv);
            // A new CV becomes the current one; the replaced CV stays listed as an older version.
            if ($newCv) doc_record($pdo, $id, 'cv', $cvFile, (string)$cvName, 'staff',
                ['stored' => $existing['cv_file'] ?? null, 'orig' => $existing['cv_name'] ?? null, 'by' => ($existing['source'] ?? '') === 'public' ? 'applicant' : 'staff']);
        });
    }
} catch (Throwable $e) {
    if ($newCv) @unlink(cv_path($cvFile));
    if (is_unique_violation($e)) json_out(['ok' => false, 'message' => DUPLICATE_APPLICATION_MSG], 409);
    throw $e;
}

// Saved. Files and the audit log are handled only after the database change is final.
// Interviewers hear about interviews assigned to them, changed, moved to someone else, or called off.
$statusMoved = $action !== 'create' && ($existing['status'] ?? '') !== $f['status'];
interview_notify($action === 'create' ? $newId : $id, $f['applicant_name'], (string)$f['position'], $curIv, $iv, $f['status'], !$statusMoved);
$mailNote = interview_mail($action === 'create' ? $newId : $id, $curIv, $iv, $f['status']);   // tells the applicant (services/mailer.php)
if ($ownerOn) owner_notify($action === 'create' ? $newId : $id, $action === 'create' ? null : $oldOwner, $owner, $f['applicant_name'], (string)$f['position']);
// The person in charge hears when someone else moves their application to another status (one message, with the interview time if one was booked).
if ($statusMoved && $owner && (int)$owner === (int)$oldOwner) {
    notify_user((int)$owner, $id, 'status_changed', 'Status changed', notify_actor() . ' moved ' . $f['applicant_name'] . ($f['position'] ? ' (' . $f['position'] . ')' : '')
        . ' from ' . $existing['status'] . ' to ' . $f['status'] . ($f['status'] === STATUS_SCHEDULED && $iv && !empty($iv['at']) ? ', interview on ' . fmt_datetime($iv['at']) : '') . '.');
}

if ($action === 'create') {
    audit('Created application', "#$newId {$f['applicant_name']} ({$f['position']})" . ($newCv ? ' + CV' : ''));
    flash($mailNote !== '' && str_contains($mailNote, 'could not') ? 'warning' : 'success', 'Application added' . ($newCv ? ' with its CV.' : '.') . ($mailNote !== '' ? ' ' . $mailNote : ''));
} else {
    if ($newCv) doc_after_cv_replaced($existing['cv_file'] ?? null);   // kept as an older version when the documents table exists
    audit('Updated application', "#$id {$f['applicant_name']} (status: {$f['status']})" . ($newCv ? ' + new CV' : '')
        . ($ownerOn && $owner !== $oldOwner ? '; in charge: ' . ($owner ? owner_name($owner) : 'nobody') : ''));
    flash($mailNote !== '' && str_contains($mailNote, 'could not') ? 'warning' : 'success', 'Application updated' . ($newCv ? ' and the CV replaced.' : '.') . ($mailNote !== '' ? ' ' . $mailNote : ''));
}
json_out(['ok' => true]);
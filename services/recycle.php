<?php
// Recycle Bin helpers. Deleting an application or a user only sets deleted_at; the row stays in the database
// until an administrator deletes it for good from the Recycle Bin (or it is older than RECYCLE_DAYS).
// Everything below is a no-op until connection/recycle_bin.sql has been run, so old databases keep working.
const RECYCLE_TABLES = ['application' => 'dbo.apptrack_applications', 'user' => 'dbo.apptrack_users', 'job' => 'dbo.apptrack_jobs'];

function recycle_days(): int { return defined('RECYCLE_DAYS') ? max(0, (int)RECYCLE_DAYS) : 30; }

// True once the table has the deleted_at and deleted_by columns.
function recycle_ready(string $type): bool {
    static $cache = [];
    if (!isset($cache[$type])) {
        $ok = false;
        if (isset(RECYCLE_TABLES[$type])) {
            $t = RECYCLE_TABLES[$type];
            try {
                $ok = (int)db()->query("SELECT CASE WHEN COL_LENGTH('$t', 'deleted_at') IS NOT NULL AND COL_LENGTH('$t', 'deleted_by') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn() === 1;
            } catch (Throwable $e) { $ok = false; }
        }
        $cache[$type] = $ok;
    }
    return $cache[$type];
}

// SQL fragments that leave deleted rows out ('' until the columns exist).
function rb_and(string $type, string $alias = ''): string {
    return recycle_ready($type) ? ' AND ' . ($alias !== '' ? $alias . '.' : '') . 'deleted_at IS NULL' : '';
}
function rb_where(string $type, string $alias = ''): string {
    return recycle_ready($type) ? ' WHERE ' . ($alias !== '' ? $alias . '.' : '') . 'deleted_at IS NULL' : '';
}

function recycle_count(string $type): int {
    if (!recycle_ready($type)) return 0;
    try { return (int)db()->query('SELECT COUNT(*) FROM ' . RECYCLE_TABLES[$type] . ' WHERE deleted_at IS NOT NULL')->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}

// ---- Deleting for good (only ever called on rows that are already in the bin) ----
// Each returns a short label for the audit log, or null when the row is not in the bin.
function recycle_purge_application(PDO $pdo, int $id): ?string {
    require_once __DIR__ . '/applications.php';   // cv_path()
    require_once __DIR__ . '/documents.php';      // doc_all_files()
    $st = $pdo->prepare('SELECT applicant_name, cv_file FROM dbo.apptrack_applications WHERE id = ? AND deleted_at IS NOT NULL');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) return null;
    // Every file of the application: the current CV, older CV versions and all other documents.
    // Listed before the row goes, because deleting it also removes its document rows (ON DELETE CASCADE).
    $files = doc_all_files($pdo, $id, $r['cv_file'] ?: null);
    $pdo->prepare('DELETE FROM dbo.apptrack_applications WHERE id = ? AND deleted_at IS NOT NULL')->execute([$id]);
    foreach ($files as $f) @unlink(cv_path($f));   // only after the row is gone for good
    $n = count($files);
    return "#$id {$r['applicant_name']}" . ($n > 1 ? " ($n files)" : '');
}
function recycle_purge_user(PDO $pdo, int $id): ?string {
    $st = $pdo->prepare('SELECT email, avatar FROM dbo.apptrack_users WHERE id = ? AND deleted_at IS NOT NULL');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) return null;
    $pdo->prepare('DELETE FROM dbo.apptrack_users WHERE id = ? AND deleted_at IS NOT NULL')->execute([$id]);
    avatar_delete($r['avatar'] ?: null);
    return "#$id {$r['email']}";
}

// Removes rows that have been in the bin longer than RECYCLE_DAYS (0 = keep forever). Small batches, so it stays quick.
function recycle_purge_expired(PDO $pdo): int {
    $days = recycle_days();
    if ($days < 1) return 0;
    $n = 0;
    foreach (['application' => 'recycle_purge_application', 'user' => 'recycle_purge_user'] as $type => $fn) {
        if (!recycle_ready($type)) continue;
        try {
            $ids = $pdo->query('SELECT TOP 50 id FROM ' . RECYCLE_TABLES[$type] . ' WHERE deleted_at IS NOT NULL AND deleted_at < DATEADD(DAY, -' . $days . ', SYSDATETIME())')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                if ($label = $fn($pdo, (int)$id)) { audit('Auto-purged ' . $type, "$label (in the Recycle Bin over $days days)"); $n++; }
            }
        } catch (Throwable $e) { error_log('recycle_purge_expired: ' . $e->getMessage()); }
    }
    return $n;
}

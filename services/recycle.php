<?php
// Archive helpers. "Deleting" an application, user, role or staff note only archives it: deleted_at and deleted_by
// are set, it disappears from the normal lists, and it can be restored from the Archive page. The row itself,
// with its files, history and notes, always stays in the database. Nothing in the system erases it.
// Everything below is a no-op until connection/recycle_bin.sql has been run, so old databases keep working.
const RECYCLE_TABLES = ['application' => 'dbo.apptrack_applications', 'user' => 'dbo.apptrack_users', 'job' => 'dbo.apptrack_jobs', 'note' => 'dbo.apptrack_notes'];

function recycle_days(): int { return 0; }   // archived items are kept for good (0 = no time limit)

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

// ---- Nothing is ever erased ----
// Archived rows stay in the database for good. There is no "delete forever", no emptying and no automatic clean-up.
// recycle_purge_expired() is kept (it is called after every delete) but does nothing, so older code keeps working.
function recycle_purge_expired(PDO $pdo): int { return 0; }

<?php
// Writes one row to audit_logs. $user overrides the signed-in user (e.g. at login/register).
// The audit log must never undo or block the action it records: if writing the row fails, the problem is
// written to the PHP error log instead and the request carries on.
function audit(string $action, string $details = '', ?array $user = null): void {
    $u = $user ?? ($_SESSION['user'] ?? null);
    try {
        db()->prepare('INSERT INTO dbo.apptrack_audit_logs (user_id, user_name, action, details, ip) VALUES (?,?,?,?,?)')
            ->execute([$u['id'] ?? null, $u['name'] ?? 'Guest', $action, audit_fit($details), $_SERVER['REMOTE_ADDR'] ?? '']);
    } catch (Throwable $e) {
        error_log('audit failed (' . $e->getMessage() . '): ' . $action . ' | ' . $details);
    }
}

// How many characters the details column holds. Read once from the database, so it follows the column:
// 255 on older databases, and much more once schema_mssql.sql has widened it to NVARCHAR(MAX).
function audit_details_max(): int {
    static $max = null;
    if ($max === null) {
        $max = 255;
        try {
            $st = db()->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'apptrack_audit_logs' AND COLUMN_NAME = 'details'");
            $n = $st->fetchColumn();
            if ($n !== false && $n !== null) $max = (int)$n === -1 ? 4000 : max(20, (int)$n);   // -1 = MAX; 4000 keeps one entry readable
        } catch (Throwable $e) { /* keep 255 */ }
    }
    return $max;
}

// Cuts text that is too long for the column and marks the cut with "…", instead of losing the end silently.
function audit_fit(string $details): string {
    $max = audit_details_max();
    return mb_strlen($details) <= $max ? $details : mb_substr($details, 0, $max - 1) . '…';
}

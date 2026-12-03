<?php
// Staff form helper: "is there already an application with this email or phone for this position?"
// Read-only and only for signed-in staff. The form shows the answer as a warning; it never blocks saving.
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/duplicates.php';
require_login();
$rows = find_duplicates((string)($_GET['email'] ?? ''), (string)($_GET['phone'] ?? ''), (string)($_GET['position'] ?? ''), (int)($_GET['exclude_id'] ?? 0));
json_out(['ok' => true, 'matches' => array_map(fn($r) => [
    'id'     => (int)$r['id'],
    'name'   => $r['applicant_name'],
    'status' => $r['status'],
    'match'  => $r['match'],
    'source' => $r['source'] === 'public' ? 'the careers page' : 'staff',
    'added'  => date('M j, Y', strtotime((string)$r['created_at'])),
], $rows)]);

<?php
// Duplicate detection: the same email or phone number applying twice for the same position.
//   find_duplicates()  other applications that match one being typed or sent
//   dup_counts()       how many matches each application in a list has (for the "Possible duplicate" badge)
// Deleted applications (in the Recycle bin) never count.

// true  = the public careers form refuses a second application for the same role from the same email address
//         (unless the earlier one was Rejected). Phone-only matches are accepted and flagged for staff instead,
//         because family members and housemates can share a phone.
// false = never refuse; duplicates are only flagged for staff.
const DUPLICATE_BLOCK_PUBLIC = true;

// SQL that strips spaces, dashes, brackets, dots and + from a phone column so "0917 123-4567" equals "09171234567".
function sql_digits(string $col): string {
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($col, ' ', ''), '-', ''), '(', ''), ')', ''), '+', ''), '.', '')";
}

// Returns up to 5 other applications for the same position that share the email or the phone number.
// Each row has 'match' = 'email', 'phone' or 'email and phone'.
function find_duplicates(string $email, string $phone, string $position, int $excludeId = 0): array {
    $email = mb_strtolower(trim($email));
    $digits = preg_replace('/\D+/', '', $phone);
    $position = trim($position);
    $useMail = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);
    $usePhone = strlen($digits) >= 7;
    if ($position === '' || (!$useMail && !$usePhone)) return [];
    $conds = []; $params = [$position];
    if ($useMail)  { $conds[] = 'LOWER(LTRIM(RTRIM(email))) = ?'; $params[] = $email; }
    if ($usePhone) { $conds[] = sql_digits('phone') . ' = ?';     $params[] = $digits; }
    try {
        $st = db()->prepare('SELECT TOP 5 id, applicant_name, email, phone, status, source, created_at FROM dbo.apptrack_applications WHERE position = ? AND (' . implode(' OR ', $conds) . ')'
            . ($excludeId > 0 ? ' AND id <> ' . (int)$excludeId : '') . rb_and('application') . ' ORDER BY created_at DESC, id DESC');
        $st->execute($params);
        $rows = $st->fetchAll();
    } catch (Throwable $e) { error_log('find_duplicates: ' . $e->getMessage()); return []; }
    foreach ($rows as $i => $r) {
        $m = [];
        if ($useMail && mb_strtolower(trim((string)$r['email'])) === $email) $m[] = 'email';
        if ($usePhone && preg_replace('/\D+/', '', (string)$r['phone']) === $digits) $m[] = 'phone';
        $rows[$i]['match'] = implode(' and ', $m);
    }
    return $rows;
}

// [application id => number of other active applications for the same position with the same email or phone].
function dup_counts(array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids), fn($n) => $n > 0));
    if (!$ids) return [];
    try {
        $sql = 'SELECT a.id, COUNT(*) AS c FROM dbo.apptrack_applications a JOIN dbo.apptrack_applications b ON b.id <> a.id AND b.position = a.position'
            . ' AND (LOWER(LTRIM(RTRIM(b.email))) = LOWER(LTRIM(RTRIM(a.email))) OR (a.phone IS NOT NULL AND a.phone <> \'\' AND ' . sql_digits('b.phone') . ' = ' . sql_digits('a.phone') . '))'
            . rb_and('application', 'b') . ' WHERE a.id IN (' . implode(',', $ids) . ') GROUP BY a.id';
        $out = [];
        foreach (db()->query($sql) as $r) $out[(int)$r['id']] = (int)$r['c'];
        return $out;
    } catch (Throwable $e) { error_log('dup_counts: ' . $e->getMessage()); return []; }
}

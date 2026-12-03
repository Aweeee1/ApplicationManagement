<?php
// Applicant documents (table dbo.apptrack_documents).
//   Every uploaded file gets one row: its kind, original name, size, type, a SHA-256 fingerprint, and whether the
//   applicant or a staff member uploaded it. Files live in storage/cvs/ under random names, like CVs always have.
//   - CV versions: uploading a new CV marks the older CV rows is_current = 0 and keeps their files, so staff can
//     see what was sent before. applications.cv_file / cv_name still point at the newest CV, so every page that
//     shows "the CV" keeps working.
//   - ID documents are personal data, so seeing them needs the 'documents.view_id' permission (services/roles.php).
//   - Everything here is skipped quietly until the table exists (connection/documents_update.sql), so older
//     databases keep working exactly as before.
require_once __DIR__ . '/applications.php';   // store_upload(), cv_path()
require_once __DIR__ . '/tracking.php';       // tbl_ready()

const DOC_KINDS = [
    'cv'           => ['label' => 'CV / resume',  'icon' => 'file-earmark-person'],
    'cover_letter' => ['label' => 'Cover letter', 'icon' => 'envelope-paper'],
    'certificate'  => ['label' => 'Certificate',  'icon' => 'award'],
    'id'           => ['label' => 'ID document',  'icon' => 'person-vcard'],
    'other'        => ['label' => 'Other',        'icon' => 'file-earmark'],
];
const DOC_EXTS_TEXT = ['pdf', 'doc', 'docx'];                            // CVs and cover letters
const DOC_EXTS_ANY  = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];      // certificates, IDs and other files may also be photos
const DOC_MIME = [
    'pdf'  => 'application/pdf',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'jpg'  => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
];
const DOC_MAX_PER_APPLICATION = 30;   // stops one application from collecting an endless pile of files

function docs_ready(): bool { return tbl_ready('apptrack_documents'); }
function doc_kind_label(string $kind): string { return DOC_KINDS[$kind]['label'] ?? 'Document'; }
function doc_exts(string $kind): array { return in_array($kind, ['cv', 'cover_letter'], true) ? DOC_EXTS_TEXT : DOC_EXTS_ANY; }
function doc_ext(string $stored): string { return strtolower(pathinfo($stored, PATHINFO_EXTENSION)); }

// ID documents (passport, driver's licence, UMID ...) are sensitive personal information.
function doc_can_view(string $kind): bool { return $kind !== 'id' || can('documents.view_id'); }

// The kinds the signed-in staff member may upload: every kind they are also allowed to open.
function doc_staff_kinds(): array { return array_values(array_filter(array_keys(DOC_KINDS), 'doc_can_view')); }

// Size, MIME type and SHA-256 of a stored file (null values if the file is missing).
function doc_file_meta(string $stored): array {
    $path = cv_path($stored);
    $ok = is_file($path);
    return [
        'mime' => DOC_MIME[doc_ext($stored)] ?? null,
        'size' => $ok ? (int)filesize($path) : null,
        'sha'  => $ok ? hash_file('sha256', $path) : null,
    ];
}

// Adds one document row. For a CV, older CV rows of the application stop being current first.
// $previous = the CV that is being replaced (['stored' => ..., 'orig' => ..., 'by' => 'applicant'|'staff']):
// if it has no row yet (for example it was uploaded before this table existed), one is added for it, so the
// file stays listed as an older version instead of being forgotten on disk.
// Call it inside the same db_tx() as the change to the application, so both are saved or neither is.
function doc_record(PDO $pdo, int $appId, string $kind, string $stored, string $orig, string $by, ?array $previous = null): void {
    if (!docs_ready()) return;
    if (!isset(DOC_KINDS[$kind])) throw new InvalidArgumentException("Unknown document kind: $kind");
    $by = $by === 'applicant' ? 'applicant' : 'staff';

    if ($kind === 'cv') {
        if ($previous && !empty($previous['stored']) && $previous['stored'] !== $stored) {
            $has = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_documents WHERE application_id = ? AND stored_name = ?');
            $has->execute([$appId, $previous['stored']]);
            if ((int)$has->fetchColumn() === 0) {
                $m = doc_file_meta($previous['stored']);
                $pdo->prepare('INSERT INTO dbo.apptrack_documents (application_id, kind, stored_name, original_name, mime_type, size_bytes, sha256, uploaded_by_type, is_current) VALUES (?,?,?,?,?,?,?,?,0)')
                    ->execute([$appId, 'cv', $previous['stored'], mb_substr((string)($previous['orig'] ?: 'resume'), 0, 150), $m['mime'], $m['size'], $m['sha'], ($previous['by'] ?? '') === 'applicant' ? 'applicant' : 'staff']);
            }
        }
        $pdo->prepare("UPDATE dbo.apptrack_documents SET is_current = 0 WHERE application_id = ? AND kind = 'cv' AND is_current = 1")->execute([$appId]);
    }

    $m = doc_file_meta($stored);
    $pdo->prepare('INSERT INTO dbo.apptrack_documents (application_id, kind, stored_name, original_name, mime_type, size_bytes, sha256, uploaded_by_type, is_current) VALUES (?,?,?,?,?,?,?,?,1)')
        ->execute([$appId, $kind, $stored, mb_substr($orig !== '' ? $orig : 'document', 0, 150), $m['mime'], $m['size'], $m['sha'], $by]);
}

// After a CV is replaced: the old file is kept when the documents table lists it as an older version,
// and deleted (as before this feature) when there is no documents table to keep track of it.
function doc_after_cv_replaced(?string $oldStored): void {
    if ($oldStored && !docs_ready()) @unlink(cv_path($oldStored));
}

// Every stored file name that belongs to an application (current CV plus every document row).
// Used when an application is deleted for good, so no file is left behind on disk.
function doc_all_files(PDO $pdo, int $appId, ?string $cvFile = null): array {
    $files = $cvFile ? [$cvFile] : [];
    if (docs_ready()) {
        $st = $pdo->prepare('SELECT stored_name FROM dbo.apptrack_documents WHERE application_id = ?');
        $st->execute([$appId]);
        $files = array_merge($files, $st->fetchAll(PDO::FETCH_COLUMN));
    }
    return array_values(array_unique(array_filter($files)));
}

// The documents of one application for the applicant popup: current files first (CV, cover letter, certificates,
// IDs, other), newest first within each kind, then older CV versions.
// ID documents the viewer may not open are listed as locked, without links, so staff still know one exists.
function doc_list(int $appId): array {
    if (!docs_ready()) return [];
    $st = db()->prepare("SELECT id, kind, original_name, stored_name, mime_type, size_bytes, uploaded_by_type, is_current, uploaded_at
                         FROM dbo.apptrack_documents WHERE application_id = ?
                         ORDER BY is_current DESC,
                                  CASE kind WHEN 'cv' THEN 1 WHEN 'cover_letter' THEN 2 WHEN 'certificate' THEN 3 WHEN 'id' THEN 4 ELSE 5 END,
                                  uploaded_at DESC, id DESC");
    $st->execute([$appId]);
    $out = [];
    foreach ($st->fetchAll() as $d) {
        $open = doc_can_view($d['kind']);
        $out[] = [
            'id'           => (int)$d['id'],
            'kind'         => $d['kind'],
            'kind_label'   => doc_kind_label($d['kind']),
            'icon'         => DOC_KINDS[$d['kind']]['icon'] ?? 'file-earmark',
            'name'         => $open ? $d['original_name'] : doc_kind_label($d['kind']),
            'ext'          => doc_ext($d['stored_name']),
            'size'         => $d['size_bytes'] !== null ? (int)$d['size_bytes'] : null,
            'by'           => $d['uploaded_by_type'],
            'current'      => (bool)$d['is_current'],
            'uploaded_at'  => $d['uploaded_at'],
            'locked'       => !$open,
            'view_url'     => $open ? url('api/cv.php?doc=' . (int)$d['id'] . '&view=1') : null,
            'download_url' => $open ? url('api/cv.php?doc=' . (int)$d['id']) : null,
        ];
    }
    return $out;
}

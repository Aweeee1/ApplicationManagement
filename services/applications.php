<?php
// Shared validation for staff CRUD and the public application form.
// $strict = false (staff screens): one free-text "applicant_name", phone up to 40 characters.
// $strict = true  (public form and "Request help"): last name, first name and middle initial are sent separately,
//                  the phone number must be digits only (7-15), and applicant_name is built from the three name parts.
// Returns [cleaned fields, list of friendly problems]. The cleaned fields always include applicant_name, last_name,
// first_name and middle_initial (the last three are null when not used).
function clean_application(array $in, bool $strict = false): array {
    $tidy = fn($v): string => trim((string)preg_replace('/\s+/u', ' ', (string)$v));   // trims and collapses repeated spaces
    $f = [
        'applicant_name' => $tidy($in['applicant_name'] ?? ''),
        'last_name'      => null,
        'first_name'     => null,
        'middle_initial' => null,
        'email'          => trim((string)($in['email'] ?? '')),
        'phone'          => trim((string)($in['phone'] ?? '')),
        'position'       => trim((string)($in['position'] ?? '')),
        'status'         => $in['status'] ?? 'Pending',
        'notes'          => trim((string)($in['notes'] ?? '')),
    ];
    $err = [];

    if ($strict) {
        $last  = $tidy($in['last_name'] ?? '');
        $first = $tidy($in['first_name'] ?? '');
        $mi    = mb_strtoupper(rtrim($tidy($in['middle_initial'] ?? ''), '.'));   // "j." and "J" both become "J"
        $part  = '/^\p{L}[\p{L}\p{M} .\'’-]*$/u';                                  // letters, plus spaces, hyphens, apostrophes and periods inside
        if ($last === '' || mb_strlen($last) > 40 || !preg_match($part, $last))    $err[] = 'Please enter your last name (letters only, up to 40 characters).';
        if ($first === '' || mb_strlen($first) > 40 || !preg_match($part, $first)) $err[] = 'Please enter your first name (letters only, up to 40 characters).';
        if ($mi !== '' && !preg_match('/^\p{L}$/u', $mi))                           $err[] = 'The middle initial must be a single letter. Leave it empty if you do not have one.';
        $f['last_name']      = $last;
        $f['first_name']     = $first;
        $f['middle_initial'] = $mi !== '' ? $mi : null;
        $f['applicant_name'] = $first . ($mi !== '' ? " $mi." : '') . ' ' . $last;   // same format as account sign-up
        if ($f['phone'] !== '' && (!ctype_digit($f['phone']) || strlen($f['phone']) < 7 || strlen($f['phone']) > 15))
            $err[] = 'Please enter your phone number using digits only (0-9), 7 to 15 digits long. Do not use spaces, dashes or a + sign.';
    } else {
        if ($f['applicant_name'] === '' || mb_strlen($f['applicant_name']) > 120) $err[] = 'Enter the applicant name (up to 120 characters).';
        if (mb_strlen($f['phone']) > 40) $err[] = 'Phone number is too long.';
    }

    if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL) || strlen($f['email']) > 150) $err[] = 'Enter a valid email address.';
    if ($f['position'] === '' || mb_strlen($f['position']) > 120) $err[] = 'Enter the position (up to 120 characters).';
    if (mb_strlen($f['notes']) > 2000) $err[] = 'Notes are too long (2000 characters max).';
    if (!in_array($f['status'], STATUSES, true)) $err[] = 'Choose a valid status.';
    return [$f, $err];
}

// ---- CV / resume uploads ----
function cv_path(string $file): string { return dirname(__DIR__) . '/storage/cvs/' . basename($file); }

// Checks an uploaded file and moves it into storage/cvs under a random name.
// Returns [stored name, original name, error message or null].
function store_cv(array $up): array {
    return store_upload($up, ['pdf', 'doc', 'docx']);
}

// What each allowed file type must start with, whatever its name says.
function upload_looks_real(string $ext, string $head): bool {
    return match ($ext) {
        'pdf'         => str_contains($head, '%PDF'),
        'docx'        => str_starts_with($head, "PK\x03\x04"),
        'doc'         => str_starts_with($head, "\xD0\xCF\x11\xE0"),
        'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
        'png'         => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
        default       => false,
    };
}

// Shared by CVs and the other applicant documents: checks size, type and the file's real contents,
// then moves it into storage/cvs under a random name. $exts lists the extensions allowed for this upload.
// Returns [stored name, original name, error message or null].
function store_upload(array $up, array $exts): array {
    $big = 'That file is too big. Please send a file under ' . MAX_CV_MB . ' MB.';
    if (in_array($up['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $up['size'] > MAX_CV_MB * 1048576) return [null, null, $big];
    if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) return [null, null, 'The file did not upload. Please try again.'];
    $orig = trim(mb_substr(preg_replace('/[^\p{L}\p{N}._ -]/u', '', basename($up['name'])), 0, 120)) ?: 'document';
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, $exts, true)) return [null, null, upload_types_message($exts)];
    $head = (string)file_get_contents($up['tmp_name'], false, null, 0, 1024);   // the file's first bytes must match its type, whatever its name says
    $kindName = ['pdf' => 'PDF', 'doc' => 'Word document', 'docx' => 'Word document', 'jpg' => 'JPG photo', 'jpeg' => 'JPG photo', 'png' => 'PNG image'][$ext] ?? 'file';
    if (!upload_looks_real($ext, $head)) return [null, null, 'That file does not look like a real ' . $kindName . '.'];
    $dir = dirname(__DIR__) . '/storage/cvs';
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) return [null, null, 'We could not save your file. Please try again later.'];
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($up['tmp_name'], $dir . '/' . $name)) return [null, null, 'We could not save your file. Please try again later.'];
    return [$name, $orig, null];
}

// "Please send a PDF or Word file (.pdf, .doc or .docx)." / "... or an image (.jpg or .png)."
function upload_types_message(array $exts): string {
    $word = array_intersect($exts, ['doc', 'docx']);
    $img = array_intersect($exts, ['jpg', 'jpeg', 'png']);
    $list = '.' . implode(', .', array_slice($exts, 0, -1)) . ' or .' . end($exts);
    if ($img) return 'Please send a PDF, Word file or photo (' . $list . ').';
    return 'Please send a PDF' . ($word ? ' or Word file' : '') . ' (' . $list . ').';
}

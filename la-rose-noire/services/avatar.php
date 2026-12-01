<?php
// Profile pictures. Files live in storage/avatars (the web server refuses to serve that folder directly);
// they are shown to signed-in people through api/avatar.php.
const AVATAR_TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

function avatar_max_mb(): int { return defined('MAX_AVATAR_MB') ? (int)MAX_AVATAR_MB : 2; }
function avatar_dir(): string { return dirname(__DIR__) . '/storage/avatars'; }

// Returns the full path for a stored name, or '' when the name is not one we created.
function avatar_path(?string $name): string {
    if (!$name || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $name)) return '';
    return avatar_dir() . '/' . $name;
}

function avatar_delete(?string $name): void {
    $p = avatar_path($name);
    if ($p !== '' && is_file($p)) @unlink($p);
}

// HTML for a person's picture: their photo when they have one, otherwise a round badge with their initials.
// $u needs 'id', 'name' and 'avatar' (the stored file name or null). $size is the width/height in pixels.
function avatar_html(array $u, int $size = 36): string {
    $size = max(16, min(400, $size));
    $file = $u['avatar'] ?? null;
    if ($file && avatar_path((string)$file) !== '') {
        // ?v=<hash> changes whenever the picture changes, so the browser fetches a new one straight away
        $src = url('api/avatar.php') . '?id=' . (int)($u['id'] ?? 0) . '&v=' . substr(md5((string)$file), 0, 10);
        return '<img class="avatar" style="--av:' . $size . 'px" alt="" width="' . $size . '" height="' . $size . '" loading="lazy" src="' . e($src) . '">';
    }
    $parts = preg_split('/\s+/u', trim((string)($u['name'] ?? ''))) ?: [];
    $parts = array_values(array_filter($parts, fn($p) => $p !== ''));
    $ini = $parts ? mb_strtoupper(mb_substr($parts[0], 0, 1)) . (count($parts) > 1 ? mb_strtoupper(mb_substr(end($parts), 0, 1)) : '') : '?';
    return '<span class="avatar avatar-initials" style="--av:' . $size . 'px" aria-hidden="true">' . e($ini) . '</span>';
}

// Checks an uploaded picture, trims it to a square and stores it under a random name.
// Returns [stored name or null, error message or null].
function avatar_save(array $f): array {
    $max = avatar_max_mb() * 1024 * 1024;
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return [null, 'That picture is too big. Please choose one under ' . avatar_max_mb() . ' MB.'];
    if ($err !== UPLOAD_ERR_OK) return [null, 'The picture did not upload. Please try again.'];
    $tmp = (string)($f['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) return [null, 'The picture did not upload. Please try again.'];
    if (($f['size'] ?? 0) > $max) return [null, 'That picture is too big. Please choose one under ' . avatar_max_mb() . ' MB.'];

    $info = @getimagesize($tmp);
    $kinds = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($kinds[$info[2]])) return [null, 'Please choose a JPG, PNG or WebP picture.'];
    [$w, $h] = $info;
    if ($w < 64 || $h < 64) return [null, 'That picture is too small. Please use one at least 64 pixels wide.'];
    if ($w * $h > 40000000) return [null, 'That picture has too many pixels. Please choose a smaller one.'];

    if (!is_dir(avatar_dir()) && !@mkdir(avatar_dir(), 0755, true)) return [null, 'The server could not save the picture (storage folder is missing).'];
    $base = bin2hex(random_bytes(16));
    $ext = $kinds[$info[2]];

    // Preferred path: re-draw the picture as a clean 512 px square JPEG (also removes hidden data such as GPS tags).
    $load = ['jpg' => 'imagecreatefromjpeg', 'png' => 'imagecreatefrompng', 'webp' => 'imagecreatefromwebp'][$ext];
    if (function_exists('imagecreatetruecolor') && function_exists($load)) {
        $src = @$load($tmp);
        if ($src) {
            if ($ext === 'jpg' && function_exists('exif_read_data') && function_exists('imagerotate')) {
                $ex = @exif_read_data($tmp);
                $o = (int)($ex['Orientation'] ?? 1);
                $deg = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
                if ($deg) { $r = @imagerotate($src, $deg, 0); if ($r) { $src = $r; } }
            }
            $sw = imagesx($src); $sh = imagesy($src);
            $side = min($sw, $sh);
            $size = min($side, 512);
            $dst = imagecreatetruecolor($size, $size);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // see-through areas become white
            imagecopyresampled($dst, $src, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), $size, $size, $side, $side);
            $name = $base . '.jpg';
            $ok = @imagejpeg($dst, avatar_dir() . '/' . $name, 88);
            imagedestroy($src); imagedestroy($dst);
            if ($ok) return [$name, null];
        }
    }
    // Fallback when the GD extension is not enabled: keep the verified file as it is.
    $name = $base . '.' . $ext;
    if (!@move_uploaded_file($tmp, avatar_dir() . '/' . $name)) return [null, 'The server could not save the picture.'];
    return [$name, null];
}

<?php
// Applicant secret keys. After applying, the applicant is shown a key once. The key works for SECRET_KEY_DAYS days.
// Two things are stored:
//   secret_hash      SHA-256 of the key, used to check a key when the applicant types it (cannot be turned back into the key)
//   secret_key_enc   the key itself, encrypted (AES-256-GCM with SECRET_ENC_KEY from connection/config.php), so the
//                    Admin can look it up for an applicant who lost it. Needs connection/secret_keys_update.sql.
// A copy of the database alone still cannot reveal anyone's key: the encryption key lives in config.php, not in the database.
const SECRET_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O or 1/I, so a handwritten key is easy to read back

function secret_new(): string {   // 16 characters = 80 bits of randomness, shown as ABCD-EFGH-JKLM-NPQR
    $s = '';
    for ($i = 0; $i < 16; $i++) $s .= SECRET_ALPHABET[random_int(0, 31)];
    return implode('-', str_split($s, 4));
}
function secret_normalize(string $k): string { return preg_replace('/[^A-Z2-9]/', '', strtoupper($k)); }   // ignores dashes, spaces and letter case
function secret_hash(string $k): string { return hash('sha256', secret_normalize($k)); }

// ---- stored (encrypted) keys ----
function secret_store_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = defined('SECRET_ENC_KEY') && strlen(SECRET_ENC_KEY) >= 32 && function_exists('openssl_encrypt')
                && (int)db()->query("SELECT CASE WHEN COL_LENGTH('dbo.apptrack_applications', 'secret_key_enc') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}
function secret_cipher_key(): string { return hash('sha256', SECRET_ENC_KEY, true); }
// "v1:" + base64(12-byte IV + 16-byte tag + ciphertext)
function secret_encrypt(string $key): ?string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($key, 'aes-256-gcm', secret_cipher_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $ct === false ? null : 'v1:' . base64_encode($iv . $tag . $ct);
}
function secret_decrypt(?string $stored): ?string {
    if (!$stored || !str_starts_with($stored, 'v1:')) return null;
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', secret_cipher_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}
// Saves the encrypted copy of a key (does nothing until the column exists).
function secret_store(PDO $pdo, int $appId, string $key): void {
    if (!secret_store_ready()) return;
    $pdo->prepare('UPDATE dbo.apptrack_applications SET secret_key_enc = ? WHERE id = ?')->execute([secret_encrypt($key), $appId]);
}

// Returns [application row or null, 'ok' | 'expired' | 'invalid'].
function secret_find(string $key): array {
    $n = secret_normalize($key);
    if (strlen($n) !== 16) return [null, 'invalid'];
    $st = db()->prepare("SELECT *, CASE WHEN secret_expires_at > GETDATE() THEN 1 ELSE 0 END AS key_valid, FORMAT(secret_expires_at, 'MMMM d, yyyy, h:mm tt', 'en-US') AS key_expires FROM dbo.apptrack_applications WHERE secret_hash = ?" . rb_and('application'));
    $st->execute([hash('sha256', $n)]);
    $a = $st->fetch();
    if (!$a) return [null, 'invalid'];
    return [$a, (int)$a['key_valid'] === 1 ? 'ok' : 'expired'];
}

// For the public APIs: returns the application the key belongs to, or stops with a friendly error.
// Wrong guesses are counted per device, so the key cannot be guessed by trying many.
// With $allowExpired, an expired key still opens the application (used for read-only status checks):
// the returned row then has key_valid = 0.
function secret_require(string $key, bool $allowExpired = false): array {
    if ($w = throttle_wait('key-ip', client_ip(), 10, 15))
        json_out(['ok' => false, 'message' => 'Too many wrong keys. For safety, please try again in ' . wait_text($w) . '.'], 429);
    [$app, $state] = secret_find($key);
    if ($state === 'ok' || ($state === 'expired' && $allowExpired)) return $app;
    throttle_hit('key-ip', client_ip());
    if ($state === 'expired') json_out(['ok' => false, 'message' => 'This secret key expired on ' . $app['key_expires'] . '. Keys work for ' . SECRET_KEY_DAYS . ' days after applying. Please contact us if you still need to change something.'], 403);
    json_out(['ok' => false, 'message' => 'That secret key is not right. Check it and try again. A key looks like ABCD-EFGH-JKLM-NPQR.'], 403);
}

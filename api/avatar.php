<?php
// Shows a person's profile picture to anyone who is signed in. Files live in storage/avatars (never served directly).
define('IS_API', true);
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/avatar.php';
require_login();
$st = db()->prepare('SELECT avatar FROM dbo.apptrack_users WHERE id = ?');
$st->execute([(int)($_GET['id'] ?? 0)]);
$path = avatar_path($st->fetchColumn() ?: null);
if ($path === '' || !is_file($path)) { http_response_code(404); exit; }
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
header('Content-Type: ' . (AVATAR_TYPES[$ext] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400'); // the page adds ?v=<hash>, so a new picture is fetched straight away
header('X-Content-Type-Options: nosniff');
readfile($path);

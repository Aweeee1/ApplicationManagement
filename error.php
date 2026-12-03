<?php
// Friendly "page not found" page. The .htaccess file in this folder sends any address that does not exist here.
require __DIR__ . '/auth/session.php';
require_once __DIR__ . '/components/error-page.php';
$code = (int)($_GET['code'] ?? 404);
if ($code === 500) render_error_page(500, 'Something went wrong on our side', 'The page could not be shown just now. Please try again in a moment. If it keeps happening, tell the system administrator what you were doing.', !empty($_SESSION['user']));
render_error_page(404, 'We could not find that page', 'The link may be old, or the page may have moved. Check the address, or use the button below.', !empty($_SESSION['user']));

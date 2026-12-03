<?php
// A friendly full page for "not found" and "something went wrong". It does not touch the database,
// so it still works when the database is the thing that failed.
function render_error_page(int $code, string $heading, string $text, bool $signedIn = false): void {
    if (!headers_sent()) { http_response_code($code); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); }
    while (ob_get_level() > 0) ob_end_clean();   // drop anything a failed page had started to print
    $home = $signedIn ? url('pages/dashboard.php') : url('index.php');
    $homeLabel = $signedIn ? 'Go to the dashboard' : 'See open roles';
    // "Back" only for a page on this same site, and never back to the page that just failed.
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $back = ($ref !== '' && $host !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('http://' . $host, PHP_URL_HOST)
             && parse_url($ref, PHP_URL_PATH) !== parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)) ? $ref : '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($heading) ?> | <?= e(APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700&display=swap">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
  :root { --bg: #140e11; --panel: #1c1418; --ink: #f4ecef; --mist: #b8a9b0; --blush: #f4b6cc; --line: #3a2a32; }
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 2rem 1.25rem; background: var(--bg); color: var(--ink);
         font: 400 1.05rem/1.6 'Plus Jakarta Sans', system-ui, 'Segoe UI', Roboto, Arial, sans-serif; }
  main { width: 100%; max-width: 34rem; }
  .brand { display: inline-flex; align-items: center; gap: .55rem; color: var(--mist); text-decoration: none; font-weight: 600; margin-bottom: 2.5rem; }
  .code { font-size: .95rem; font-weight: 600; color: var(--blush); margin: 0 0 .6rem; }
  h1 { font-size: clamp(1.9rem, 6vw, 2.6rem); line-height: 1.1; letter-spacing: -.03em; margin: 0 0 1rem; }
  p { color: var(--mist); margin: 0 0 2rem; }
  .actions { display: flex; flex-wrap: wrap; gap: .75rem; }
  .btn { display: inline-flex; align-items: center; gap: .5rem; min-height: 2.9rem; padding: .55rem 1.25rem; border-radius: 10px; font-weight: 600; text-decoration: none; font-size: 1rem; cursor: pointer; font-family: inherit; }
  .btn-main { background: var(--blush); color: #1a0a10; border: 1px solid var(--blush); }
  .btn-main:hover { filter: brightness(1.05); }
  .btn-alt { background: transparent; color: var(--ink); border: 1px solid var(--line); }
  .btn-alt:hover { border-color: var(--mist); }
  .btn:focus-visible { outline: 3px solid var(--blush); outline-offset: 3px; }
</style>
</head>
<body>
<main>
  <a class="brand" href="<?= e(url('index.php')) ?>"><i class="bi bi-flower1" aria-hidden="true"></i> <?= e(APP_NAME) ?></a>
  <p class="code">Error <?= (int)$code ?></p>
  <h1><?= e($heading) ?></h1>
  <p><?= e($text) ?></p>
  <div class="actions">
    <a class="btn btn-main" href="<?= e($home) ?>"><?= e($homeLabel) ?></a>
    <?php if ($back): ?><a class="btn btn-alt" href="<?= e($back) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to the last page</a><?php endif; ?>
  </div>
</main>
</body>
</html>
<?php
    exit;
}

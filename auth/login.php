<?php
require __DIR__ . '/session.php';
if (!empty($_SESSION['user'])) redirect(url('pages/dashboard.php'));
$error = '';
$locked = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $ip = client_ip();
    // Limits: MAX_ATTEMPTS wrong tries per email, and a wider limit per device address.
    $locked = max(throttle_wait('login-email', $email, MAX_ATTEMPTS, LOCK_MINUTES), throttle_wait('login-ip', $ip, MAX_ATTEMPTS * 4, LOCK_MINUTES));
    if (!csrf_ok()) {
        $error = 'This page was open for too long. Please try again.';
    } elseif ($locked) {
        audit('Blocked login', "Too many attempts: $email", ['id' => null, 'name' => 'Guest']);
        $error = 'Too many wrong attempts. For your safety, sign-in is paused. Please try again in ' . wait_text($locked) . '.';
    } else {
        $st = db()->prepare('SELECT * FROM dbo.apptrack_users WHERE email = ?');
        $st->execute([$email]);
        $u = $st->fetch();
        if ($u && !empty($u['deleted_at'])) $u = false;   // an account in the Recycle Bin cannot sign in (same answer as an unknown email)
        // Always run one password check, even for unknown emails, so response time does not reveal which emails exist.
        $dummy = '$2y$12$aBh8ZiDXQxv.ZRk9IUieieKULxUR.e.REDQXi5MkPBoBGT2dLTQXO';
        $ok = password_verify($_POST['password'] ?? '', $u['password_hash'] ?? $dummy) && $u;
        if ($ok && $u['status'] === 'pending') {
            $error = 'Your account is waiting for approval. An administrator will activate it soon.';
        } elseif ($ok && $u['status'] !== 'active') {
            audit('Failed login', "Disabled account: $email", $u);
            $error = 'This account is turned off. Please contact an administrator.';
        } elseif ($ok) {
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT, ['cost' => 12]))
                db()->prepare('UPDATE dbo.apptrack_users SET password_hash = ? WHERE id = ?')->execute([hash_pw($_POST['password']), $u['id']]);
            throttle_clear('login-email', $email);
            session_regenerate_id(true);               // new session id after sign-in (stops session fixation)
            unset($_SESSION['csrf']);                  // fresh form token for the new session
            $_SESSION['user'] = ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role']];
            $_SESSION['last'] = $_SESSION['started'] = time();
            audit('Login', 'Signed in');
            redirect(url('pages/dashboard.php'));
        } else {
            throttle_hit('login-email', $email);
            throttle_hit('login-ip', $ip);
            audit('Failed login', "Email: $email", ['id' => $u['id'] ?? null, 'name' => $u['name'] ?? 'Guest']);
            $error = 'The email or password is not right. Please check them and try again.';
            $w = throttle_wait('login-email', $email, MAX_ATTEMPTS, LOCK_MINUTES);
            if ($w) $error = 'Too many wrong attempts. For your safety, sign-in is paused. Please try again in ' . wait_text($w) . '.';
            elseif (($left = MAX_ATTEMPTS - throttle_count('login-email', $email, LOCK_MINUTES)) <= 2 && $left > 0)
                $error .= " You have $left " . ($left === 1 ? 'try' : 'tries') . ' left before a ' . LOCK_MINUTES . '-minute safety pause.';
        }
    }
}
$title = 'Sign in';
$bodyClass = 'auth-page'; $forceDark = true;
$extraCss = ['styles/public.css', 'styles/auth.css'];
include __DIR__ . '/../components/header.php';
?>
<div class="container-xl auth-layout">

  <section class="auth-intro">
    <h1 class="auth-title">Staff sign in</h1>
    <p class="auth-lede">For La Rose Noire HR staff, to review applications and manage open roles.</p>
  </section>

  <aside class="auth-note">
    <i class="bi bi-briefcase" aria-hidden="true"></i>
    <div>
      <strong>Applying for a job?</strong>
      You do not need an account. <a href="<?= url('index.php') ?>">See the open roles</a> and apply from there.
    </div>
  </aside>

  <div class="auth-panel card <?= $error ? 'shake' : '' ?>">
    <div class="card-body">
      <?php if ($error): ?><div class="alert alert-danger d-flex gap-2" role="alert"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i><div><?= e($error) ?></div></div><?php endif; ?>
      <form method="post" class="js-auth" novalidate>
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
        <div class="mb-3"><label class="form-label" for="email">Email address</label>
          <input class="form-control form-control-lg" type="email" id="email" placeholder="name@larosenoire.com" name="email" required autofocus autocomplete="username" inputmode="email" autocapitalize="none" spellcheck="false" value="<?= e($_POST['email'] ?? '') ?>"></div>
        <div class="mb-2"><label class="form-label" for="password">Password</label>
          <div class="pw-field"><input class="form-control form-control-lg" type="password" id="password" placeholder="Your password" name="password" required autocomplete="current-password">
            <button type="button" class="pw-toggle" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye" aria-hidden="true"></i><span>Show</span></button></div>
          <div class="caps-note d-none" role="status"><i class="bi bi-capslock-fill" aria-hidden="true"></i> Caps Lock is on</div></div>
        <button class="btn btn-blush btn-lg w-100 mt-4 js-submit"><span class="label">Sign in</span></button>
      </form>
      <p class="auth-small">Forgot your password? Ask an administrator to reset it for you.</p>
      <?php if (SIGNUP_OPEN): ?><p class="auth-switch">New to the team? <a href="<?= url('auth/register.php') ?>">Ask for a staff account</a></p><?php endif; ?>
    </div>
  </div>

</div>
<?php include __DIR__ . '/../components/footer.php'; ?>

<?php
require __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../services/avatar.php';
require_login();
$me = (int)$_SESSION['user']['id'];
$st = db()->prepare('SELECT id, name, email, contact_number, role, status, avatar, created_at FROM dbo.apptrack_users WHERE id = ?');
$st->execute([$me]);
$u = $st->fetch();
if (!$u) redirect(url('auth/logout.php'));
$title = 'My profile';
$bodyClass = 'admin-page';
include __DIR__ . '/../components/header.php';
?>
<link rel="stylesheet" href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>">
<div class="dash">

<header class="hero-card slim anim-up">
  <i class="bi bi-flower2 hero-flower" aria-hidden="true"></i>
  <div class="hero-text"><span class="hero-date">Account</span><h1>My profile</h1><p>Add a photo so your team can recognise you. It shows in the top bar and on the Users page.</p></div>
</header>

<div class="profile-grid">
  <section class="panel anim-up" style="--i:1" id="avatarCard" data-api="<?= url('api/profile.php') ?>" data-max="<?= avatar_max_mb() ?>">
    <div class="panel-head"><h2>Profile picture</h2><span class="panel-hint">JPG, PNG or WebP · up to <?= avatar_max_mb() ?> MB</span></div>
    <div class="panel-body avatar-card">
      <label class="avatar-drop" id="avatarDrop" for="avatarFile">
        <span class="avatar-big" id="avatarPreview"><?= avatar_html($u, 168) ?></span>
        <span class="drop-cta"><i class="bi bi-camera" aria-hidden="true"></i><strong><?= $u['avatar'] ? 'Choose a new photo' : 'Choose a photo' ?></strong><small>or drag one here</small></span>
      </label>
      <input class="visually-hidden" type="file" id="avatarFile" accept="image/jpeg,image/png,image/webp">
      <div class="avatar-actions">
        <button type="button" class="btn btn-primary" id="avatarSave" hidden><i class="bi bi-check2"></i> Save photo</button>
        <button type="button" class="btn btn-outline-secondary" id="avatarCancel" hidden>Cancel</button>
        <?php if ($u['avatar']): ?><button type="button" class="btn btn-outline-danger" id="avatarRemove" data-bs-toggle="modal" data-bs-target="#rmModal"><i class="bi bi-trash3"></i> Remove photo</button><?php endif; ?>
      </div>
      <p class="avatar-msg" id="avatarMsg" role="status" aria-live="polite"></p>
      <ul class="avatar-tips">
        <li><i class="bi bi-crop" aria-hidden="true"></i> Pictures are trimmed to a square from the middle.</li>
        <li><i class="bi bi-person-bounding-box" aria-hidden="true"></i> A clear, well-lit face works best.</li>
      </ul>
    </div>
  </section>

  <section class="panel anim-up" style="--i:2">
    <div class="panel-head"><h2>Account details</h2><span class="panel-hint">Read only</span></div>
    <div class="panel-body">
      <dl class="detail-list">
        <div><dt>Name</dt><dd><?= e($u['name']) ?></dd></div>
        <div><dt>Email</dt><dd><?= e($u['email']) ?></dd></div>
        <div><dt>Phone</dt><dd><?= $u['contact_number'] ? e($u['contact_number']) : '<span class="text-body-secondary">Not added</span>' ?></dd></div>
        <div><dt>Role</dt><dd><?= badge($u['role']) ?></dd></div>
        <div><dt>Status</dt><dd><?= badge($u['status']) ?></dd></div>
        <div><dt>Member since</dt><dd><?= e(date('j F Y', strtotime($u['created_at']))) ?></dd></div>
      </dl>
      <p class="detail-note"><i class="bi bi-info-circle" aria-hidden="true"></i> Need to change your name or email? Ask an administrator.</p>
    </div>
  </section>
</div>

</div>

<?php if ($u['avatar']): ?>
<div class="modal fade" id="rmModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered">
  <div class="modal-content">
    <div class="modal-header"><h2 class="modal-title h5">Remove profile picture</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">Remove your photo? Your initials will show instead.<div class="alert alert-danger d-none mt-3 mb-0" id="rmMsg"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button><button type="button" class="btn btn-danger" id="rmConfirm">Remove photo</button></div>
  </div></div></div>
<?php endif; ?>
<script src="<?= url('scripts/profile.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/profile.js') ?>" defer></script>
<?php include __DIR__ . '/../components/footer.php'; ?>

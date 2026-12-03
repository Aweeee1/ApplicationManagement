<?php
// Public careers page: search and filter open roles, read details, and apply without login.
require __DIR__ . '/auth/session.php';
require __DIR__ . '/connection/jobs.php';
require_once __DIR__ . '/services/tracking.php';   // WITHDRAW_REASONS for the withdraw option

$jobs = jobs();
$deptCounts = array_count_values(array_column($jobs, 'dept'));
$depts = array_keys($deptCounts);
$n = count($jobs);

// "You might also like": up to 3 other open roles, same department first.
$similar = [];
foreach ($jobs as $j0) {
    $same = array_filter($jobs, fn($o) => $o['id'] !== $j0['id'] && $o['dept'] === $j0['dept']);
    $other = array_filter($jobs, fn($o) => $o['id'] !== $j0['id'] && $o['dept'] !== $j0['dept']);
    $similar[$j0['id']] = array_slice(array_merge(array_values($same), array_values($other)), 0, 3);
}
// Full address of this page, for the share links (each role adds #job-<id>).
$pageUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://'
    . preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) . url('index.php');

$title = 'Careers';
$fullWidth = true;
$bodyClass = 'careers-page';
$forceDark = empty($_SESSION['user']);
$extraCss = ['styles/public.css', 'styles/careers.css'];   // shared public look + this page's layout (see components/header.php)

include __DIR__ . '/components/header.php';
?>

<div class="careers">

  <!-- INTRODUCTION: who we are, and how applying works -->
  <section class="cr-intro" aria-labelledby="heroTitle">
    <div class="container-xl cr-intro-grid">

      <div class="cr-intro-text">
        <h1 class="cr-title" id="heroTitle">Careers at <span class="cr-nowrap">La Rose Noire</span></h1>

        <p class="cr-lede">
          We make breads, pastries and confectionery in Clark Freeport Zone, Pampanga.
          Browse the roles we are hiring for and apply online. You do not need an account.
        </p>

        <div class="cr-actions">
          <?php if ($n > 0): ?>
            <a class="btn btn-blush btn-lg" href="#roles">
              See <?= $n ?> open <?= $n === 1 ? 'role' : 'roles' ?>
            </a>
          <?php endif; ?>

          <button type="button"
            class="btn btn-quiet btn-lg"
            data-bs-toggle="modal"
            data-bs-target="#helpModal">
            <i class="bi bi-signpost-split" aria-hidden="true"></i>
            Check my application
          </button>
        </div>
      </div>

      <div class="cr-steps-wrap">
        <h2 class="cr-steps-title">How applying works</h2>

        <ol class="cr-steps">
          <li>
            <strong>Choose a role</strong>
            <span>Read what the job involves and who we are looking for.</span>
          </li>
          <li>
            <strong>Send your details and CV</strong>
            <span>Your CV can be a PDF or Word file, up to <?= MAX_CV_MB ?> MB.</span>
          </li>
          <li>
            <strong>Save your secret key</strong>
            <span>It is shown once. Use it to check your progress, and to change your details within <?= SECRET_KEY_DAYS ?> days.</span>
          </li>
          <li>
            <strong>Follow your progress</strong>
            <span>Check your application with your key, and watch for our email about the next steps.</span>
          </li>
        </ol>
      </div>

    </div>
  </section>


  <div class="container-xl" id="roles">

    <!-- SEARCH AND DEPARTMENT FILTER -->
    <div class="cr-tools">

      <div class="cr-search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <label class="visually-hidden" for="jobSearch">Search roles</label>
        <input
          id="jobSearch"
          type="search"
          placeholder="Search roles, for example technician"
          autocomplete="off">
      </div>

      <div class="cr-filter" role="group" aria-label="Filter by department">
        <button type="button" class="chip active" data-dept="All" aria-pressed="true">
          All roles <span class="cr-count"><?= $n ?></span>
        </button>
        <?php foreach ($deptCounts as $d => $c): ?>
          <button type="button" class="chip" data-dept="<?= e($d) ?>" aria-pressed="false">
            <?= e($d) ?> <span class="cr-count"><?= $c ?></span>
          </button>
        <?php endforeach; ?>
      </div>

      <span id="showing" class="cr-showing" role="status" aria-live="polite"></span>
    </div>


    <!-- ROLE LIST AND DETAILS -->
    <div class="cr-grid">

      <ul class="cr-list" aria-label="Open roles">

        <?php foreach ($jobs as $i => $j): $new = (int)$j['days'] < 7; ?>
          <li>
            <a
              class="job-card <?= $i === 0 ? 'active' : '' ?>"
              href="#job-<?= e($j['id']) ?>"
              data-job="<?= e($j['id']) ?>"
              data-dept="<?= e($j['dept']) ?>"
              data-search="<?= e(mb_strtolower($j['title'] . ' ' . $j['dept'] . ' ' . $j['type'] . ' ' . $j['loc'] . ' ' . $j['summary'])) ?>"
              <?= $i === 0 ? 'aria-current="true"' : '' ?>>

              <span class="cr-card-top">
                <span class="cr-dept"><?= e($j['dept']) ?></span>
                <?php if ($new): ?><span class="cr-new">New</span><?php endif; ?>
              </span>

              <span class="cr-card-title"><?= e($j['title']) ?></span>

              <span class="cr-facts">
                <span><i class="bi bi-geo-alt" aria-hidden="true"></i><?= e($j['loc']) ?></span>
                <span><i class="bi bi-briefcase" aria-hidden="true"></i><?= e($j['type']) ?></span>
                <span><i class="bi bi-sun" aria-hidden="true"></i><?= e($j['shift']) ?></span>
              </span>

              <span class="cr-sum"><?= e($j['summary']) ?></span>

              <span class="cr-posted">Posted <?= ago((int)$j['days']) ?></span>
            </a>
          </li>
        <?php endforeach; ?>

        <li id="noJobs" class="cr-empty" <?= $n === 0 ? '' : 'hidden' ?>>
          <?php if ($n === 0): ?>
            <strong>We are not hiring right now.</strong>
            New roles are posted on this page, so please check back soon.
          <?php else: ?>
            <strong>No roles match your search.</strong>
            Try another word, or choose <em>All roles</em>.
          <?php endif; ?>
        </li>

      </ul>


      <!-- ROLE DETAILS -->
      <aside class="job-panel" aria-label="Role details" tabindex="-1" <?= $n === 0 ? 'hidden' : '' ?>>

        <button type="button" class="panel-back btn btn-quiet">
          <i class="bi bi-arrow-left" aria-hidden="true"></i>
          All roles
        </button>

        <?php foreach ($jobs as $i => $j): ?>
          <article class="job-detail" id="detail-<?= e($j['id']) ?>" aria-labelledby="dt-<?= e($j['id']) ?>" <?= $i === 0 ? '' : 'hidden' ?>>

            <header class="cr-d-head">
              <p class="cr-dept"><?= e($j['dept']) ?></p>
              <h2 class="cr-d-title" id="dt-<?= e($j['id']) ?>"><?= e($j['title']) ?></h2>

              <dl class="cr-d-facts">
                <div><dt>Location</dt><dd><?= e($j['loc']) ?></dd></div>
                <div><dt>Employment</dt><dd><?= e($j['type']) ?></dd></div>
                <div><dt>Schedule</dt><dd><?= e($j['shift']) ?></dd></div>
                <?php if (!empty($j['edu'])): ?>
                  <div class="cr-d-wide"><dt>Education</dt><dd><?= e($j['edu']) ?></dd></div>
                <?php endif; ?>
              </dl>
            </header>

            <div class="cr-d-body">
              <h3>About the role</h3>
              <p><?= nl2br(e($j['about'])) ?></p>

              <?php if (!empty($j['resp'])): ?>
                <h3>What you will do</h3>
                <ul>
                  <?php foreach ($j['resp'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?>
                </ul>
              <?php endif; ?>

              <?php if (!empty($j['qual'])): ?>
                <h3>What we are looking for</h3>
                <ul>
                  <?php foreach ($j['qual'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?>
                </ul>
              <?php endif; ?>

              <?php $roleUrl = $pageUrl . '#job-' . rawurlencode((string)$j['id']); $shareText = $j['title'] . ' at La Rose Noire'; ?>
              <div class="cr-share" aria-label="Share this role">
                <span class="cr-share-label">Share this role</span>
                <button type="button" class="btn btn-quiet btn-sm js-native-share" data-url="<?= e($roleUrl) ?>" data-title="<?= e($shareText) ?>" hidden>
                  <i class="bi bi-share" aria-hidden="true"></i> Share
                </button>
                <button type="button" class="btn btn-quiet btn-sm js-copy-role-link" data-slug="<?= e($j['id']) ?>">
                  <i class="bi bi-link-45deg" aria-hidden="true"></i> <span>Copy link</span>
                </button>
                <a class="btn btn-quiet btn-sm" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=<?= e(rawurlencode($roleUrl)) ?>">
                  <i class="bi bi-facebook" aria-hidden="true"></i> Facebook<span class="visually-hidden"> (opens in a new tab)</span>
                </a>
                <a class="btn btn-quiet btn-sm" target="_blank" rel="noopener" href="https://www.linkedin.com/sharing/share-offsite/?url=<?= e(rawurlencode($roleUrl)) ?>">
                  <i class="bi bi-linkedin" aria-hidden="true"></i> LinkedIn<span class="visually-hidden"> (opens in a new tab)</span>
                </a>
                <a class="btn btn-quiet btn-sm" href="mailto:?subject=<?= e(rawurlencode($shareText)) ?>&amp;body=<?= e(rawurlencode("I saw this role and thought of you:\n" . $roleUrl)) ?>">
                  <i class="bi bi-envelope" aria-hidden="true"></i> Email
                </a>
              </div>

              <?php if (!empty($similar[$j['id']])): ?>
                <section class="cr-similar" aria-labelledby="sim-<?= e($j['id']) ?>">
                  <h3 id="sim-<?= e($j['id']) ?>">Other roles you might like</h3>
                  <ul>
                    <?php foreach ($similar[$j['id']] as $o): ?>
                      <li>
                        <a href="#job-<?= e($o['id']) ?>" class="js-goto-role" data-job="<?= e($o['id']) ?>">
                          <strong><?= e($o['title']) ?></strong>
                          <span><?= e($o['dept']) ?>, <?= e(mb_strtolower($o['type'])) ?></span>
                        </a>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </section>
              <?php endif; ?>
            </div>

            <!-- stays on screen while the description scrolls -->
            <div class="cr-d-cta">
              <div class="cr-d-when">
                <?php if (!empty($j['closes'])): ?>
                  Applications close <strong><?= e($j['closes']) ?></strong>
                <?php else: ?>
                  Posted <?= ago((int)$j['days']) ?>
                <?php endif; ?>
              </div>
              <button
                type="button"
                class="btn btn-blush btn-lg"
                data-bs-toggle="modal"
                data-bs-target="#applyModal"
                data-title="<?= e($j['title']) ?>">
                Apply for this role
              </button>
            </div>

          </article>
        <?php endforeach; ?>

      </aside>

    </div>
  </div>
</div>


<!-- =====================================================
     APPLICATION MODAL
===================================================== -->

<div
  class="modal fade"
  id="applyModal"
  data-bs-backdrop="static"
  data-bs-keyboard="false"
  tabindex="-1"
  aria-labelledby="applyTitle"
  aria-hidden="true">

  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">

    <form
      class="modal-content"
      data-api="<?= url('api/apply.php') ?>"
      data-reload="0">

      <input
        type="hidden"
        name="csrf"
        value="<?= csrf() ?>">

      <input
        type="hidden"
        name="position"
        value="">

      <div class="d-none" aria-hidden="true">
        <input
          name="website"
          tabindex="-1"
          autocomplete="off">
      </div>


      <!-- APPLICATION HEADER -->
      <div class="modal-header">

        <div>
          <h2
            class="modal-title h4 brand-title"
            id="applyTitle">
            Apply to La Rose Noire
          </h2>

          <p class="mb-0 text-body-secondary">
            You are applying for
            <strong class="js-job-title"></strong>
          </p>
        </div>

        <button
          type="button"
          class="btn-close"
          data-bs-dismiss="modal"
          aria-label="Close">
        </button>

      </div>


      <!-- APPLICATION FORM FIELDS -->
      <div class="modal-body">

        <p class="text-body-secondary small mb-1">
          Three short parts. Fields marked <span class="req">*</span> are required.
        </p>

        <div class="row g-3">
          <div class="col-12 ap-sec" data-sec="1">
            <span class="ap-sec-num" aria-hidden="true">1</span>
            <div><h3 class="ap-sec-title">About you</h3><p class="ap-sec-hint">How we can reach you about this application.</p></div>
          </div>

          <div class="col-md-5">

            <label
              class="form-label"
              for="pub-last_name">
              Last name <span class="req">*</span>
            </label>

            <input
              class="form-control"
              id="pub-last_name" placeholder="Dela Cruz"
              name="last_name"
              required
              maxlength="40"
              autocomplete="family-name">

          </div>


          <div class="col-8 col-md-5">

            <label
              class="form-label"
              for="pub-first_name">
              First name <span class="req">*</span>
            </label>

            <input
              class="form-control"
              id="pub-first_name" placeholder="Juan"
              name="first_name"
              required
              maxlength="40"
              autocomplete="given-name">

          </div>


          <div class="col-4 col-md-2">

            <label
              class="form-label"
              for="pub-middle_initial">
              M.I.<span class="visually-hidden"> (middle initial, optional)</span>
            </label>

            <input
              class="form-control text-center"
              id="pub-middle_initial" placeholder="P"
              name="middle_initial"
              maxlength="1"
              autocomplete="off">

          </div>


          <div class="col-md-6">

            <label
              class="form-label"
              for="pub-email">
              Email <span class="req">*</span>
            </label>

            <input
              class="form-control"
              type="email"
              id="pub-email" placeholder="juan.delacruz@gmail.com"
              name="email"
              required
              autocomplete="email">

          </div>


          <div class="col-md-6">

            <label
              class="form-label"
              for="pub-phone">
              Phone number
            </label>

            <input
              class="form-control"
              type="tel"
              id="pub-phone"
              name="phone"
              inputmode="numeric"
              pattern="09[0-9]{9}"
              title="11 digits starting with 09"
              minlength="11"
              maxlength="11"
              placeholder="09171234567"
              data-ph-mobile
              autocomplete="tel-national"
              aria-describedby="pub-phoneHelp">

            <div id="pub-phoneHelp" class="form-text">
              Mobile number: 11 digits starting with 09.
            </div>

          </div>


          <div class="col-12 ap-sec" data-sec="2">
            <span class="ap-sec-num" aria-hidden="true">2</span>
            <div><h3 class="ap-sec-title">Your CV or resume</h3><p class="ap-sec-hint">Your most recent one, so we can see your experience.</p></div>
          </div>
          <!-- CV UPLOAD -->
          <div class="col-12">

            <div class="form-label" id="cvLabel">
              Your CV or resume
              <?= CV_REQUIRED
                ? ' <span class="req">*</span>'
                : ' (optional)' ?>
            </div>

            <input
              class="visually-hidden"
              type="file"
              id="pub-cv"
              name="cv"
              accept=".pdf,.doc,.docx"
              aria-labelledby="cvLabel"
              data-max="<?= MAX_CV_MB ?>"
              <?= CV_REQUIRED ? 'required' : '' ?>>

            <label class="file-drop" for="pub-cv">

              <i
                class="bi bi-cloud-arrow-up"
                aria-hidden="true">
              </i>

              <span>
                <strong>Choose a file</strong>

                <small>
                  PDF or Word, up to <?= MAX_CV_MB ?> MB
                </small>
              </span>

            </label>

            <div
              class="file-error bad-note mt-2"
              role="alert"
              hidden>
            </div>

          </div>


          <div class="col-12 ap-sec" data-sec="3">
            <span class="ap-sec-num" aria-hidden="true">3</span>
            <div><h3 class="ap-sec-title">Anything else</h3><p class="ap-sec-hint">Optional. A few lines about your experience or when you can start.</p></div>
          </div>
          <!-- ADDITIONAL INFORMATION -->
          <div class="col-12">

            <label
              class="form-label"
              for="pub-notes">
              Tell us about yourself
            </label>

            <textarea
              class="form-control"
              id="pub-notes" placeholder="A few lines about your experience, skills and when you can start"
              name="notes"
              rows="4"
              maxlength="2000"></textarea>

          </div>


          <!-- SUBMISSION MESSAGE -->
          <div class="col-12">

            <div
              class="alert form-msg d-none mb-0"
              aria-live="polite">
            </div>

          </div>

        </div>

      </div>


      <!-- APPLICATION BUTTONS -->
      <div class="modal-footer">

        <button
          type="button"
          class="btn btn-outline-secondary"
          data-bs-dismiss="modal">
          Close
        </button>

        <button
          class="btn btn-primary"
          type="submit">
          <i class="bi bi-send"></i>
          Send application
        </button>

      </div>


      <!-- =================================================
           SECRET KEY SUCCESS PANEL
      ================================================== -->

      <div class="key-panel" hidden>

        <div class="modal-header">

          <h2 class="modal-title h4 brand-title">
            Application received
          </h2>

        </div>


        <div class="modal-body text-center">

          <i
            class="bi bi-check-circle-fill check-pop display-4"
            aria-hidden="true"
            style="color:#15803d">
          </i>

          <p class="mt-2 mb-3">
            Thank you! We received your application for
            <strong class="js-key-role"></strong>.
          </p>


          <!-- SECRET KEY -->
          <p class="mb-2 fw-semibold">
            Your secret key
          </p>

          <div
            class="secret-key is-hashed"
            id="secretKey"
            tabindex="0"
            aria-live="polite"
            aria-label="Your secret key is hidden">
          </div>

          <p class="small text-secondary mt-2 mb-0" id="keyHint">
            Your key is hidden. Press <strong>Reveal key</strong> to see it.
          </p>


          <!-- REVEAL, COPY AND DOWNLOAD -->
          <div class="d-flex flex-wrap justify-content-center gap-2 mt-3">

            <button
              type="button"
              class="btn btn-primary"
              id="keyReveal"
              aria-pressed="false"
              aria-controls="secretKey">
              <i class="bi bi-eye"></i>
              <span>Reveal key</span>
            </button>

            <button
              type="button"
              class="btn btn-outline-primary"
              id="keyCopy">
              <i class="bi bi-clipboard"></i>
              <span>Copy key</span>
            </button>

            <button
              type="button"
              class="btn btn-outline-primary"
              id="keyDownload">
              <i class="bi bi-download"></i>
              Save as a file
            </button>

          </div>


          <!-- IMPORTANT SECURITY MESSAGE -->
          <div
            class="alert alert-warning text-start mt-4 mb-3"
            role="alert">

            <i
              class="bi bi-exclamation-triangle-fill me-2"
              aria-hidden="true">
            </i>

            <strong>Save this key now.</strong>

            It is shown only once, and we cannot show it again
            or send it to you.

            You will need it to change anything in your application.

            It stops working on
            <strong class="js-key-expires"></strong>

            (<?= SECRET_KEY_DAYS ?> days from now).

          </div>


          <!-- WHAT HAPPENS NEXT -->
          <div class="ap-next text-start">
            <h3 class="ap-next-title">What happens next</h3>
            <ol class="ap-next-list">
              <li>Our team reviews your application, usually within a few working days.</li>
              <li>If it fits the role, we email you to book an interview.</li>
              <li>You can check where your application is at any time with <strong>Check my application</strong> and your key.</li>
            </ol>
          </div>

          <!-- APPLICANT CONFIRMATION -->
          <div class="form-check d-inline-block text-start">

            <input
              class="form-check-input"
              type="checkbox"
              id="keySaved">

            <label
              class="form-check-label"
              for="keySaved">
              I have saved my secret key
            </label>

          </div>

        </div>


        <!-- DONE BUTTON -->
        <div class="modal-footer">

          <button
            type="button"
            class="btn btn-primary"
            id="keyDone"
            data-bs-dismiss="modal"
            disabled>
            Done
          </button>

        </div>

      </div>

    </form>

  </div>

</div>



<!-- =====================================================
     REQUEST HELP MODAL
===================================================== -->

<div
  class="modal fade"
  id="helpModal"
  tabindex="-1"
  aria-labelledby="helpTitle"
  aria-hidden="true">

  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">


    <!-- SECRET KEY VALIDATION FORM -->
    <form
      class="modal-content"
      id="keyForm"
      data-endpoint="<?= url('api/help.php') ?>"
      novalidate>

      <input
        type="hidden"
        name="csrf"
        value="<?= csrf() ?>">

      <div class="d-none" aria-hidden="true">
        <input
          name="website"
          tabindex="-1"
          autocomplete="off">
      </div>


      <div class="modal-header">

        <div>

          <h2
            class="modal-title h4 brand-title"
            id="helpTitle">
            Check your application
          </h2>

          <p class="mb-0 text-body-secondary">
            See where your application is, or change your details.
          </p>

        </div>

        <button
          type="button"
          class="btn-close"
          data-bs-dismiss="modal"
          aria-label="Close">
        </button>

      </div>


      <div class="modal-body">

        <p class="text-body-secondary">

          When you applied, we gave you a
          <strong>secret key</strong>.

          Enter it here to see where your application is.

          For <?= SECRET_KEY_DAYS ?> days after you apply, you can also change your details with it.

        </p>


        <label
          class="form-label"
          for="help-key">
          Your secret key <span class="req">*</span>
        </label>

        <input
          class="form-control form-control-lg key-input"
          id="help-key"
          name="secret_key"
          required
          maxlength="40"
          placeholder="ABCD-EFGH-JKLM-NPQR"
          autocomplete="off"
          autocapitalize="characters"
          spellcheck="false">


        <div
          class="alert form-msg d-none mt-3 mb-0"
          aria-live="polite">
        </div>


        <p class="small text-body-secondary mt-3 mb-0">

          <i class="bi bi-info-circle" aria-hidden="true"></i>

          We cannot look up or resend a lost key,
          so keep it somewhere safe.

        </p>

      </div>


      <div class="modal-footer">

        <button
          type="button"
          class="btn btn-outline-secondary"
          data-bs-dismiss="modal">
          Close
        </button>

        <button
          class="btn btn-primary"
          type="submit">
          <i class="bi bi-unlock" aria-hidden="true"></i>
          Open my application
        </button>

      </div>

    </form>



    <!-- APPLICANT EDIT FORM -->
    <form
      class="modal-content"
      id="editForm"
      data-endpoint="<?= url('api/applicant-update.php') ?>"
      novalidate
      hidden>

      <input
        type="hidden"
        name="csrf"
        value="<?= csrf() ?>">

      <input
        type="hidden"
        name="secret_key"
        value="">


      <div class="modal-header">

        <div>

          <h2
            class="modal-title h4 brand-title"
            id="helpEditTitle"
            tabindex="-1">
            Your application
          </h2>

          <p class="mb-0 text-body-secondary js-key-note">
            <span class="js-position"></span>
          </p>

        </div>

        <button
          type="button"
          class="btn-close"
          data-bs-dismiss="modal"
          aria-label="Close">
        </button>

      </div>


      <div class="modal-body">

        <section class="ap-track" aria-labelledby="apTrackTitle">
          <div class="ap-track-head">
            <h3 class="ap-track-title" id="apTrackTitle">Where your application is</h3>
            <span class="ap-track-now js-track-summary"></span>
          </div>
          <ol class="ap-steps js-track-steps"></ol>
        </section>

        <div class="ap-edit-head js-edit-head">
          <h3 class="ap-edit-title">Change your details</h3>
          <p class="small text-body-secondary mb-0">Your key lets you make changes until <strong class="js-expires"></strong>.</p>
        </div>
        <p class="ap-readonly small text-body-secondary js-readonly" hidden>
          <i class="bi bi-lock" aria-hidden="true"></i>
          Your key can no longer change your details (it expired on <strong class="js-expired-on"></strong>), but you can still check your progress here.
          If something needs correcting, please reply to any email from us.
        </p>
        <p class="ap-readonly small text-body-secondary js-closed" hidden>
          <i class="bi bi-lock" aria-hidden="true"></i>
          <span class="js-closed-text">This application is closed, so its details can no longer be changed.</span>
          You are welcome to apply again for any open role.
        </p>

        <div class="row g-3 js-edit-fields">


          <div class="col-md-5">

            <label
              class="form-label"
              for="he-last_name">
              Last name <span class="req">*</span>
            </label>

            <input
              class="form-control"
              id="he-last_name" placeholder="Dela Cruz"
              name="last_name"
              required
              maxlength="40"
              autocomplete="family-name">

          </div>


          <div class="col-8 col-md-5">

            <label
              class="form-label"
              for="he-first_name">
              First name <span class="req">*</span>
            </label>

            <input
              class="form-control"
              id="he-first_name" placeholder="Juan"
              name="first_name"
              required
              maxlength="40"
              autocomplete="given-name">

          </div>


          <div class="col-4 col-md-2">

            <label
              class="form-label"
              for="he-middle_initial">
              M.I.<span class="visually-hidden"> (middle initial, optional)</span>
            </label>

            <input
              class="form-control text-center"
              id="he-middle_initial" placeholder="P"
              name="middle_initial"
              maxlength="1"
              autocomplete="off">

          </div>


          <div class="col-md-6">

            <label
              class="form-label"
              for="he-email">
              Email <span class="req">*</span>
            </label>

            <input
              class="form-control"
              type="email"
              id="he-email" placeholder="juan.delacruz@gmail.com"
              name="email"
              required
              autocomplete="email">

          </div>


          <div class="col-md-6">

            <label
              class="form-label"
              for="he-phone">
              Phone number
            </label>

            <input
              class="form-control"
              type="tel"
              id="he-phone"
              name="phone"
              inputmode="numeric"
              pattern="09[0-9]{9}"
              title="11 digits starting with 09"
              minlength="11"
              maxlength="11"
              placeholder="09171234567"
              data-ph-mobile
              autocomplete="tel-national"
              aria-describedby="he-phoneHelp">

            <div id="he-phoneHelp" class="form-text">
              Mobile number: 11 digits starting with 09.
            </div>

          </div>


          <div class="col-md-6">

            <label
              class="form-label"
              for="he-position">
              Role you are applying for <span class="req">*</span>
            </label>

            <select
              class="form-select"
              id="he-position"
              name="position"
              required>

              <?php foreach (array_column($jobs, 'title') as $t): ?>
                <option><?= e($t) ?></option>
              <?php endforeach; ?>

            </select>

          </div>


          <!-- CURRENT CV AND NEW CV -->
          <div class="col-12">

            <div class="form-label" id="heCvLabel">
              Your CV or resume
            </div>

            <p class="mb-2 text-body-secondary js-cv-current" hidden>

              <i
                class="bi bi-file-earmark-person"
                aria-hidden="true">
              </i>

              Current file:
              <strong></strong>.

              Choose a new file only if you want to replace it.

            </p>


            <input
              class="visually-hidden"
              type="file"
              id="he-cv"
              name="cv"
              accept=".pdf,.doc,.docx"
              aria-labelledby="heCvLabel"
              data-max="<?= MAX_CV_MB ?>">


            <label class="file-drop" for="he-cv">

              <i
                class="bi bi-cloud-arrow-up"
                aria-hidden="true">
              </i>

              <span>
                <strong>Choose a new file</strong>

                <small>
                  PDF or Word, up to <?= MAX_CV_MB ?> MB
                </small>
              </span>

            </label>


            <div
              class="file-error bad-note mt-2"
              role="alert"
              hidden>
            </div>

          </div>


          <!-- NOTES -->
          <div class="col-12">

            <label
              class="form-label"
              for="he-notes">
              Tell us about yourself
            </label>

            <textarea
              class="form-control"
              id="he-notes" placeholder="A few lines about your experience, skills and when you can start"
              name="notes"
              rows="4"
              maxlength="2000"></textarea>

          </div>


          <div class="col-12">

            <div
              class="alert form-msg d-none mb-0"
              aria-live="polite">
            </div>

          </div>

        </div>


        <!-- WITHDRAW (applicant pulls out; api/withdraw.php) -->
        <section class="ap-withdraw js-withdraw" data-endpoint="<?= url('api/withdraw.php') ?>" aria-labelledby="apWithdrawTitle" hidden>
          <h3 class="ap-edit-title" id="apWithdrawTitle">No longer interested?</h3>
          <p class="small text-body-secondary mb-2">
            You can withdraw your application. We will stop reviewing it and cancel any interview booked for you.
            You can still apply again later.
          </p>
          <button type="button" class="btn btn-outline-danger btn-sm js-withdraw-open" aria-expanded="false" aria-controls="apWithdrawConfirm">
            <i class="bi bi-box-arrow-left" aria-hidden="true"></i>
            Withdraw my application
          </button>

          <div class="ap-withdraw-confirm js-withdraw-confirm" id="apWithdrawConfirm" hidden>
            <label class="form-label" for="he-withdraw-reason">Why are you withdrawing? <span class="text-body-secondary">(optional)</span></label>
            <select class="form-select" id="he-withdraw-reason">
              <option value="">Prefer not to say</option>
              <?php foreach (WITHDRAW_REASONS as $wr): ?><option value="<?= e($wr) ?>"><?= e($wr) ?></option><?php endforeach; ?>
            </select>
            <p class="small mt-2 mb-3">
              <strong>Withdrawing closes your application for <span class="js-withdraw-role">this role</span>.</strong>
              You cannot undo this here. To be considered again, send a new application.
            </p>
            <div class="d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-danger btn-sm js-withdraw-yes">
                <i class="bi bi-box-arrow-left" aria-hidden="true"></i>
                Yes, withdraw my application
              </button>
              <button type="button" class="btn btn-outline-secondary btn-sm js-withdraw-no">Keep my application</button>
            </div>
          </div>
        </section>

        <div class="alert d-none mt-3 mb-0 js-withdraw-msg" aria-live="polite"></div>

      </div>


      <div class="modal-footer">

        <button
          type="button"
          class="btn btn-outline-secondary"
          data-bs-dismiss="modal">
          Close
        </button>

        <button
          class="btn btn-primary js-save"
          type="submit">
          <i class="bi bi-check2-circle"></i>
          Save changes
        </button>

      </div>

    </form>

  </div>

</div>


<!-- PAGE JAVASCRIPT -->
<script src="<?= url('scripts/careers.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/scripts/careers.js') ?>"></script>
<script src="<?= url('scripts/help.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/scripts/help.js') ?>"></script>
<script src="<?= url('scripts/apply-extras.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/scripts/apply-extras.js') ?>"></script>


<?php include __DIR__ . '/components/footer.php'; ?>
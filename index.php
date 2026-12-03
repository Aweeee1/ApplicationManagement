<?php
// Public careers page: search and filter open roles, read details, and apply without login.
require __DIR__ . '/auth/session.php';
require __DIR__ . '/connection/jobs.php';

$jobs = jobs();
$deptCounts = array_count_values(array_column($jobs, 'dept'));
$depts = array_keys($deptCounts);
$n = count($jobs);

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
            <i class="bi bi-pencil-square" aria-hidden="true"></i>
            Update my application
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
            <span>It is shown once. Use it within <?= SECRET_KEY_DAYS ?> days to change your application.</span>
          </li>
          <li>
            <strong>Hear from us</strong>
            <span>We reply by email about the next steps.</span>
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

              <p class="cr-d-share">
                <button type="button" class="btn btn-link js-copy-role-link" data-slug="<?= e($j['id']) ?>">
                  <i class="bi bi-link-45deg" aria-hidden="true"></i>
                  <span>Copy a link to this role</span>
                </button>
              </p>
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

        <p class="text-body-secondary">
          Fields marked <span class="req">*</span> are required.
          We will reply to your email.
        </p>

        <div class="row g-3">

          <div class="col-md-5">

            <label
              class="form-label"
              for="pub-last_name">
              Last name <span class="req">*</span>
            </label>

            <input
              class="form-control"
              id="pub-last_name"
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
              id="pub-first_name"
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
              id="pub-middle_initial"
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
              id="pub-email"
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
              pattern="[0-9]{7,15}"
              title="Numbers only (0-9), 7 to 15 digits"
              maxlength="15"
              autocomplete="tel-national"
              aria-describedby="pub-phoneHelp">

            <div id="pub-phoneHelp" class="form-text">
              Numbers only (0-9). No spaces, dashes or + sign.
            </div>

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


          <!-- ADDITIONAL INFORMATION -->
          <div class="col-12">

            <label
              class="form-label"
              for="pub-notes">
              Tell us about yourself
            </label>

            <textarea
              class="form-control"
              id="pub-notes"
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
            Request help
          </h2>

          <p class="mb-0 text-body-secondary">
            Need to change something in your application?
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

          Enter it here to open your application and change your details.

          Keys work for <?= SECRET_KEY_DAYS ?> days after you apply.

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
          <i class="bi bi-unlock"></i>
          Continue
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
            Change your application
          </h2>

          <p class="mb-0 text-body-secondary">
            Your key is valid until
            <strong class="js-expires"></strong>.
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

        <div class="row g-3">


          <div class="col-md-5">

            <label
              class="form-label"
              for="he-last_name">
              Last name <span class="req">*</span>
            </label>

            <input
              class="form-control"
              id="he-last_name"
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
              id="he-first_name"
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
              id="he-middle_initial"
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
              id="he-email"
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
              pattern="[0-9]{7,15}"
              title="Numbers only (0-9), 7 to 15 digits"
              maxlength="15"
              autocomplete="tel-national"
              aria-describedby="he-phoneHelp">

            <div id="he-phoneHelp" class="form-text">
              Numbers only (0-9). No spaces, dashes or + sign.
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
              id="he-notes"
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
          <i class="bi bi-check2-circle"></i>
          Save changes
        </button>

      </div>

    </form>

  </div>

</div>


<!-- PAGE JAVASCRIPT -->
<script src="<?= url('scripts/careers.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/scripts/careers.js') ?>"></script>
<script src="<?= url('scripts/help.js') ?>"></script>
<script src="<?= url('scripts/apply-extras.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/scripts/apply-extras.js') ?>"></script>


<?php include __DIR__ . '/components/footer.php'; ?>
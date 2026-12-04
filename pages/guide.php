<?php
// User guide for staff: how the system works, written for each part of it. Every signed-in person can read
// all of it; sections for higher roles say who can use them, and "Your role" lists what the reader can do.
require __DIR__ . '/../auth/session.php';
require_login();
require_once __DIR__ . '/../services/tracking.php';

$me = $_SESSION['user'];
$who = fn(string $perm) => perm_role_label($perm) === role_label('admin') ? 'Admin only' : perm_role_label($perm) . ' and above';
$mins = (int)round(IDLE_LIMIT / 60);

// What each permission lets you do, in plain words (for "Your role").
$abilities = [
    'applications.export' => 'Export the applications list to Excel (CSV)',
    'documents.view_id'   => 'Open and upload applicants\' ID documents',
    'analytics.view'      => 'See Analytics',
    'applications.decide' => 'Shortlist, accept or reject applications',
    'notifications'       => 'Get a notification for every new or updated application',
    'applications.delete' => 'Archive applications',
    'jobs.manage'         => 'Manage job openings (Jobs page)',
    'users.manage'        => 'Manage user accounts below your level',
    'audit.view'          => 'Read the Audit logs',
    'recycle.view'        => 'Open the Archive and restore items',
    'secrets.view'        => 'Look up or reissue an applicant\'s secret key',
];

// Sections: [id, title, icon, permission needed or null, HTML body]. Bodies are written here, not taken from users.
ob_start(); ?>
<p>This system keeps every job application in one place: the public careers page where people apply, and these staff pages where the HR team reviews them, books interviews and makes decisions.</p>
<ol>
  <li><strong>Sign in</strong> with your work email and password. New staff can ask for an account with <em>Create an account</em>; a manager approves it before it works.</li>
  <li>You land on the <strong>Dashboard</strong>: anything that <strong>needs your attention</strong>, how many applications are at each stage, your own upcoming interviews, and the newest applications.</li>
  <li>Use the <strong>sidebar</strong> on the left to move between pages. It is grouped into Overview, Recruiting and Administration, and shows small counts: applications still <em>Pending</em>, and interviews <em>today</em>. <em>Collapse menu</em> at the bottom shrinks it to icons (hover an icon to see its name). On a phone or small tablet, open it with the <i class="bi bi-list" aria-hidden="true"></i> button.</li>
  <li>The top bar shows where you are (for example <em>Recruiting › Applications</em>; click the first part to go to that section), the date and time, your <i class="bi bi-bell" aria-hidden="true"></i> notifications and your account menu.</li>
</ol>
<h3>Good to know</h3>
<ul>
  <li>For safety you are signed out after <?= $mins ?> minutes without activity (a warning appears a minute before), and after <?= (int)SESSION_MAX_HOURS ?> hours in any case.</li>
  <li>After <?= (int)MAX_ATTEMPTS ?> wrong passwords, the account is locked for <?= (int)LOCK_MINUTES ?> minutes.</li>
  <li><strong>Customize</strong> in your profile menu changes the theme (light or dark), text size and accent colour, for you only.</li>
  <li>Messages after an action (for example "Application updated.") appear in the bottom corner. Green ones close by themselves; warnings stay until you close them.</li>
  <li>Dates are always written the same way: <em>4 Dec 2026</em>, or <em>4 Dec 2026, 9:55 AM</em> with a time.</li>
</ul>
<?php $sGetting = ob_get_clean();

ob_start(); ?>
<p>The system has five roles. Each role can do everything the roles below it can do, plus more.</p>
<div class="table-responsive"><table class="table gd-table">
  <thead><tr><th>Role</th><th>What it is for</th></tr></thead>
  <tbody>
  <?php foreach (array_reverse(ROLES, true) as $k => $r): ?>
    <tr<?= $k === my_role() ? ' class="gd-me"' : '' ?>><td><?= badge($k) ?><?= $k === my_role() ? ' <span class="small text-body-secondary">(you)</span>' : '' ?></td><td><?= e($r['desc']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<h3>What your role can do</h3>
<p>You are <strong><?= e(role_label(my_role())) ?></strong>. Everyone can add, view and edit applications, move them through the early stages, book interviews and use the Calendar. You can also:</p>
<ul class="gd-checks">
  <?php foreach ($abilities as $p => $text): $ok = can($p); ?>
    <li class="<?= $ok ? 'is-yes' : 'is-no' ?>"><i class="bi bi-<?= $ok ? 'check-circle-fill' : 'dash-circle' ?>" aria-hidden="true"></i> <?= e($text) ?><?= $ok ? '' : ' <span class="text-body-secondary small">(' . e($who($p)) . ')</span>' ?><span class="visually-hidden"><?= $ok ? ' (yes)' : ' (not with your role)' ?></span></li>
  <?php endforeach; ?>
</ul>
<?php $sRoles = ob_get_clean();

ob_start(); ?>
<p>The <strong>Applications</strong> page lists everyone who applied. Click a name to see all their details in a panel on the right.</p>
<p>Each name has a small badge saying where it came from: <strong>Web</strong> (applied on the careers page) or <strong>Walk-in</strong> (entered by a staff member, with their role, for example <em>Walk-in · HR Officer</em>; hover the badge to see who).</p>
<h3>Finding an application</h3>
<ul>
  <li><strong>Search</strong> as you type: name, email, phone number (dashes do not matter), role, notes, or <code>#42</code> for application number 42.</li>
  <li><strong>Status chips</strong> (Pending, Reviewed, …) show one stage at a time, with how many are in each.</li>
  <li><strong>More filters</strong>: role, where it came from (careers page or added by staff), who is in charge, the dates it was received, and rows per page. Each active filter shows as a pill; press its <i class="bi bi-x" aria-hidden="true"></i> to remove it, or <em>Clear all filters</em>.</li>
  <li><strong>Quick views</strong>: <em>My applications</em> (the ones you are in charge of), <em>Interviews in the next 7 days</em>, <em>Interviews with no result yet</em> (the time has passed but nobody recorded how it went), and <em>Possible duplicates</em> (same email or phone for the same role).</li>
  <li><strong>Previous / Next / Go</strong> under the list change page without reloading the screen. While the list refreshes, its rows show as grey bars for a moment.</li>
  <li><strong>Saved views</strong> remember a set of filters on this browser, so you can open them again in one click.</li>
</ul>
<h3>Adding an application</h3>
<ol>
  <li>Press <strong>New application</strong>.</li>
  <li>Fill in the name (last, first, middle initial), email, mobile number (11 digits starting with 09), position and status, and attach the CV (PDF or Word, up to <?= (int)MAX_CV_MB ?> MB).</li>
  <li>Choose who is <strong>In charge</strong>: the recruiter who will follow it up (you, by default).</li>
  <li>Press <strong>Save application</strong>. If the same person already applied for the same role, you are warned before saving.</li>
</ol>
<h3>Changing a status from the list</h3>
<p>Click a status badge (it has a small <i class="bi bi-chevron-down" aria-hidden="true"></i>) to see only the moves that are allowed from that status, and pick one. It is saved at once and a message confirms it. <em>Scheduled for Interview</em> needs a date, so it opens the Edit window with that status chosen.</p>
<h3>The row menu</h3>
<p><strong>Edit</strong> opens the application. The <i class="bi bi-three-dots" aria-hidden="true"></i> menu has: view details, preview or download the CV, <em>Assign to me</em>, and <em>Archive</em> (<?= e($who('applications.delete')) ?>).</p>
<h3>Working on many at once</h3>
<p>Tick the boxes on the left, then use the bar that appears: change status, assign to someone, or archive. To book interviews, open each application with Edit, because each needs its own date.</p>
<h3>Undo</h3>
<p>Right after you archive one or more applications, the message in the corner has an <strong>Undo</strong> button for a few seconds. It puts back exactly what you just archived. After that, use the <a href="#archive">Archive</a> page.</p>
<h3>Export</h3>
<p><strong>Export</strong> (<?= e($who('applications.export')) ?>) downloads everything that matches your current filters as a CSV file that opens in Excel.</p>
<?php $sApps = ob_get_clean();

ob_start(); ?>
<p>Every application moves through these stages. The Edit window only offers the next steps that make sense, so an application cannot jump, for example, from Pending straight to Accepted.</p>
<div class="table-responsive"><table class="table gd-table">
  <thead><tr><th>From</th><th>Can move to</th></tr></thead>
  <tbody>
  <?php foreach (status_flow() as $from => $to): ?>
    <tr><td><?= badge($from) ?></td><td><?= implode(' ', array_map('badge', $to)) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<ul>
  <li><strong>Shortlisted, Accepted and Rejected</strong> are decisions: <?= e($who('applications.decide')) ?>.</li>
  <li>When you change a status you can add a short <strong>note</strong>; it is kept in the status history with your name and the time.</li>
  <?php if (withdraw_ready()): ?><li><strong>Withdrawn</strong> means the applicant pulled out. Applicants can do this themselves on the careers page (Check my application, with their secret key); their booked interview is cancelled and you get a bell notification with their reason, if they gave one. If an applicant tells you by phone or email instead, set the status to Withdrawn yourself. A withdrawn applicant can apply again, and Withdrawn can be moved back to Reviewed if they change their mind.</li><?php endif; ?>
  <li>Moving an application away from <em>Scheduled for Interview</em> closes its interview: it is marked completed if the status becomes Interviewed, otherwise cancelled (and the interviewer is told).</li>
</ul>
<?php $sStatus = ob_get_clean();

ob_start(); ?>
<p>Clicking an applicant opens their details in a panel on the right: contact information, the application, their progress through the stages, and these tools. The list stays in view, and the applicant you are looking at is highlighted.</p>
<p>Use the <i class="bi bi-chevron-up" aria-hidden="true"></i> / <i class="bi bi-chevron-down" aria-hidden="true"></i> buttons at the top of the panel, or the <kbd>↑</kbd> and <kbd>↓</kbd> keys, to move to the previous or next applicant in the list (in the list's current order and filters). The counter shows where you are, for example <em>3 of 11</em>.</p>
<ul>
  <li><strong>Email</strong> opens a ready-made message (interview invitation, acceptance or rejection) in your own email app. Check it, then send it from there. Nothing is sent by the system itself.</li>
  <li><strong>Call</strong> opens your phone app with their number (on a phone or a computer with calling).</li>
  <li><strong>Documents</strong>: the current CV and older versions, plus other files such as certificates. ID documents can only be opened by <?= e($who('documents.view_id')) ?>.</li>
  <li><strong>Staff notes</strong>: a private thread for the team. Applicants never see it. You can remove your own notes (you are asked to confirm in the panel); they are archived, not erased.</li>
  <li><strong>Status history</strong>: every change, who made it, when, and any note.</li>
  <?php if (can('secrets.view')): ?><li><strong>Secret key</strong> (Admin only): see <a href="#keys">Applicants and secret keys</a>.</li><?php endif; ?>
</ul>
<?php $sDetails = ob_get_clean();

ob_start(); ?>
<h3>Booking an interview</h3>
<ol>
  <li>Open the application with <strong>Edit</strong> and set the status to <strong>Scheduled for Interview</strong>.</li>
  <li>Pick the <strong>date and time</strong> on the calendar, the length, and how it is held: in person, phone call or video call.</li>
  <li>For in person, choose the place: <?= e(implode(', ', INTERVIEW_ROOMS)) ?>, or <em>Another location</em> to type one. For a phone call, type the number; for a video call, paste the meeting link.</li>
  <li>Choose the <strong>interviewer</strong> and save. They get a notification in the <i class="bi bi-bell" aria-hidden="true"></i> bell, and the interview appears on the Calendar and on their Dashboard.</li>
</ol>
<p>Times in the past, and times when the interviewer already has another interview, are refused with a message.</p>
<h3>Emails to the applicant</h3>
<p>When email is set up, the applicant is emailed automatically when their interview is <strong>booked</strong>, <strong>moved</strong> (new time, length, place or way it is held) or <strong>cancelled</strong>. The message after saving says whether the email went out. If it says the applicant could not be emailed, contact them yourself. Your notes and reasons are never put in these emails.</p>
<h3>The Calendar</h3>
<p>Switch between <strong>Month</strong> and <strong>Week</strong> beside the arrows. The week view shows the hours down the side, with each interview at its time (interviews at the same time sit side by side) and a red line at the current time. On phones both views show as a list by day. Filter by interviewer, or turn on <em>Show cancelled</em>.</p>
<p><strong>Drag to move</strong> (on a computer): drag a scheduled interview to another day in the month view, or to a new time in the week view (in 15-minute steps). Dropping does not save anything yet: the Reschedule window opens with the new time filled in, so you can check it, add a reason and save. Days and times in the past cannot be chosen.</p>
<p>Click an interview to see its details and to:</p>
<ul>
  <li><strong>Reschedule</strong>: choose a new day and time (and, if needed, a new place or interviewer), with an optional reason. The interviewer is told.</li>
  <li><strong>Cancel interview</strong>: calls it off with an optional reason. The application goes back to <em>Reviewed</em>, and the interviewer is told.</li>
  <li><strong>Add to my calendar</strong>: downloads the interview for Outlook, Google Calendar or your phone.</li>
  <li><strong>Open application</strong>.</li>
</ul>
<?php $sInterviews = ob_get_clean();

ob_start(); ?>
<p>Each application can have a person <strong>in charge</strong>: the recruiter who follows it up.</p>
<ul>
  <li>Set it in the Edit window (<em>In charge</em>), with <em>Assign to me</em> in a row's menu, or for many at once with <em>Assign to…</em> in the bar that appears when rows are ticked.</li>
  <li>The person newly put in charge gets a notification (unless they assigned it to themselves).</li>
  <li><strong>My applications</strong> on the Applications page shows only yours.</li>
</ul>
<h3>Notifications</h3>
<p>The <i class="bi bi-bell" aria-hidden="true"></i> bell shows a number when something needs your attention. You are never notified about your own changes. You get one when:</p>
<ul>
  <li><strong>Who is in charge changes:</strong> you are put in charge of an application, or taken off one (and who took over).</li>
  <li><strong>Your interviews:</strong> one is assigned to you, moved, given to someone else or cancelled.</li>
  <li><strong>Applications you are in charge of:</strong> someone else changes the status, books, moves or cancels its interview, or adds a note; the applicant changes their details or withdraws.</li>
  <?php if (can('notifications')): ?><li><strong>For HR (<?= e($who('notifications')) ?>):</strong> every new application, every change an applicant makes, every withdrawal, and whenever someone changes who is in charge of an application.</li><?php endif; ?>
</ul>
<p>Use the tabs at the top of the bell (<em>All</em>, <em>Unread</em>, <em>In charge</em>, <em>Interviews</em>, <em>Updates</em>) to see one kind at a time. Notifications are grouped by day. Click one to open the application, or <i class="bi bi-check2" aria-hidden="true"></i> to mark it read.</p>
<?php $sOwners = ob_get_clean();

ob_start(); ?>
<p>The careers page is the public website where people apply. They do not need an account.</p>
<ol>
  <li>The applicant chooses a role, reads about it, and presses <strong>Apply for this role</strong>.</li>
  <li>They fill in three short parts (about you, CV, anything else) and send it. It appears on the Applications page as <em>Pending</em>, marked <em>Web</em>.</li>
  <li>They are shown a <strong>secret key</strong> once, such as <code>ABCD-EFGH-JKLM-NPQR</code>, and are asked to save it.</li>
  <li>With <strong>Check my application</strong> and the key, they can see where their application is at any time (received, reviewed, interview with the date and place, decision). For <?= (int)SECRET_KEY_DAYS ?> days they can also correct their details and CV; changes they make are marked <em>Edited by applicant</em> on the list.</li>
</ol>
<h3 id="keys">If an applicant lost their key</h3>
<p>Only the <strong>Admin</strong> can help. In the applicant's details, the <em>Secret key</em> row has <strong>Show key</strong>, which shows their key so you can give it to them by email or phone. Applications sent before keys were saved have no stored key; there the Admin can <strong>Issue a new key</strong> (the old one stops working). Every look-up is recorded in the Audit logs.</p>
<?php $sCareers = ob_get_clean();

ob_start(); ?>
<p>The <strong>Jobs</strong> page manages the roles shown on the careers page.</p>
<ol>
  <li>Press <strong>Add role</strong> and fill in the title, department, type, location, shift, education, a short summary for the role card, what the job involves, and responsibilities and qualifications (one per line).</li>
  <li>Save it as a <strong>Draft</strong> while you are working on it; it is not public yet.</li>
  <li>Set it to <strong>Open</strong> to publish it on the careers page. Give it a <strong>closing date</strong> if you like; it comes down by itself after that day.</li>
  <li><strong>Close</strong> a role to take it down without losing it. The link and copy buttons let you share an open role.</li>
</ol>
<p>Archiving a role keeps it (and the applications that point to it); it can be restored from the Archive.</p>
<?php $sJobs = ob_get_clean();

ob_start(); ?>
<p>The <strong>Users</strong> page manages staff accounts. You can only add, edit or archive accounts <em>below your own level</em>, and only give out roles below your own (the Admin can manage everyone).</p>
<ul>
  <li><strong>Add user</strong> creates an account with a role and a first password (at least <?= (int)MIN_PASSWORD ?> characters).</li>
  <li>People who used <em>Create an account</em> wait as <strong>Pending approval</strong> until you approve them.</li>
  <li>Set an account's status to <strong>Disabled</strong> (with Edit) to stop someone signing in for now, or <strong>Archive</strong> it to take it off the list (it can be restored).</li>
  <li>Nobody can change their own role or disable themselves, and there must always be at least one active Admin.</li>
</ul>
<?php $sUsers = ob_get_clean();

ob_start(); ?>
<p>Nothing in this system is ever erased. <strong>Archive</strong> (the old "Delete") hides an application, user or role from the normal lists, but it stays in the database with its CV, documents, history and notes.</p>
<ul>
  <li>The <strong>Archive</strong> page (in the sidebar, under Administration) lists archived items by type, with who archived them and when.</li>
  <li>Just archived something by mistake? Press <strong>Undo</strong> in the message that appears.</li>
  <li><strong>Restore</strong> brings an item back exactly as it was.</li>
  <li>An archived user cannot sign in. An archived application does not count in the lists, duplicates or Analytics.</li>
</ul>
<?php $sArchive = ob_get_clean();

ob_start(); ?>
<h3>Needs your attention (Dashboard)</h3>
<p>Shows only what is waiting on someone, each with a link to the matching list: applications still Pending after more than 3 days, interviews that have passed with no result recorded, and open applications with no one in charge. When nothing is waiting, it says so.</p>
<h3>Analytics</h3>
<p>Hiring figures for a period you choose (last 30 days, 90 days, 12 months or all time): applications received, how many were accepted, how long hiring and the first review took, applications per week, where they came from, and how far applications get through the stages.</p>
<h3>Audit logs</h3>
<p>A record of every important action: who did it, when, and from which computer. For example sign-ins, added or changed applications, status changes, exports, archives and restores, and secret key look-ups. Filter by action or search by name. It cannot be edited.</p>
<?php $sReports = ob_get_clean();

ob_start(); ?>
<dl class="gd-faq">
  <dt>"Your session expired. Refresh the page and try again."</dt>
  <dd>The page was open for a long time. Refresh it (F5), sign in if asked, and do the step again.</dd>
  <dt>"An application that is Pending cannot go straight to …"</dt>
  <dd>Stages follow an order (see <a href="#status">Statuses</a>). Move it through the step in between first.</dd>
  <dt>I cannot choose Shortlisted, Accepted or Rejected.</dt>
  <dd>Decisions need <?= e($who('applications.decide')) ?>. Ask a supervisor.</dd>
  <dt>The phone number is not accepted.</dt>
  <dd>Use a mobile number: 11 digits starting with 09, for example 09171234567. Pasting +63 917 123 4567 converts it for you.</dd>
  <dt>A page, button or field mentioned here is missing.</dt>
  <dd>Either your role does not include it (see <a href="#roles">Roles</a>), or a one-time database update has not been run yet. Ask the Admin.</dd>
  <dt>"We cannot reach the database right now."</dt>
  <dd>The database server did not answer. Wait a minute and try again; if it continues, tell the system administrator.</dd>
  <dt>An applicant says their key does not work.</dt>
  <dd>Check they typed it exactly (dashes and letter case do not matter). Keys always work for checking progress, but only change details for <?= (int)SECRET_KEY_DAYS ?> days. The Admin can look the key up or issue a new one.</dd>
</dl>
<?php $sFaq = ob_get_clean();

$sections = [
    ['start',      'Getting started',              'signpost',          null,                   $sGetting],
    ['roles',      'Roles and what you can do',    'person-badge',      null,                   $sRoles],
    ['apps',       'Applications',                 'journal-text',      null,                   $sApps],
    ['status',     'Statuses and the hiring steps','diagram-3',         null,                   $sStatus],
    ['details',    'Applicant details',            'person-vcard',      null,                   $sDetails],
    ['interviews', 'Interviews and the Calendar',  'calendar-event',    null,                   $sInterviews],
    ['owners',     'Person in charge and notifications',     'bell',              null,                   $sOwners],
    ['careers',    'Applicants and secret keys',   'globe2',            null,                   $sCareers],
    ['jobs',       'Job openings',                 'briefcase',         'jobs.manage',          $sJobs],
    ['users',      'User accounts',                'people',            'users.manage',         $sUsers],
    ['archive',    'The Archive',                  'archive',           'recycle.view',         $sArchive],
    ['reports',    'Analytics and Audit logs',     'bar-chart-line',    'analytics.view',       $sReports],
    ['faq',        'Problems and questions',       'question-circle',   null,                   $sFaq],
];

$title = 'User guide';
$bodyClass = 'admin-page';
$extraCss = ['styles/dashboard.css', 'styles/guide.css'];
include __DIR__ . '/../components/header.php';
?>
<div class="db gd">

<header class="db-head">
  <div>
    <h1 class="db-title">User guide</h1>
    <p class="db-summary">How the system works, step by step. Parts that need a higher role say so; you are signed in as <strong><?= e(role_label(my_role())) ?></strong>.</p>
  </div>
  <div class="gd-search">
    <i class="bi bi-search" aria-hidden="true"></i>
    <input class="form-control" type="search" id="gdSearch" placeholder="Search the guide, for example interview" aria-label="Search the guide" autocomplete="off">
  </div>
</header>

<div class="gd-layout">
  <nav class="gd-toc db-card" aria-label="Guide contents">
    <p class="gd-toc-title">Contents</p>
    <ol>
      <?php foreach ($sections as [$id, $t, $ic, $perm]): ?>
        <li><a href="#<?= $id ?>" data-gd="<?= $id ?>"><i class="bi bi-<?= $ic ?>" aria-hidden="true"></i><span><?= e($t) ?></span><?php if ($perm && !can($perm)): ?><i class="bi bi-lock gd-lock" title="<?= e($who($perm)) ?>" aria-label="(<?= e($who($perm)) ?>)"></i><?php endif; ?></a></li>
      <?php endforeach; ?>
    </ol>
  </nav>

  <div class="gd-body">
    <p class="gd-none db-card" id="gdNone" hidden>Nothing in the guide matches that. Try a shorter word.</p>
    <?php foreach ($sections as [$id, $t, $ic, $perm, $html]): ?>
      <section class="db-card gd-sec" id="<?= $id ?>" aria-labelledby="gd-h-<?= $id ?>">
        <header class="gd-sec-head">
          <h2 id="gd-h-<?= $id ?>"><i class="bi bi-<?= $ic ?>" aria-hidden="true"></i> <?= e($t) ?></h2>
          <?php if ($perm): ?><span class="gd-who<?= can($perm) ? '' : ' is-locked' ?>"><?= e($who($perm)) ?></span><?php endif; ?>
        </header>
        <div class="gd-text"><?= $html ?></div>
      </section>
    <?php endforeach; ?>
    <p class="gd-foot">Something unclear or missing? Tell the Admin, so the guide can be improved.</p>
  </div>
</div>

</div>
<script src="<?= url('scripts/guide.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/guide.js') ?>"></script>
<?php include __DIR__ . '/../components/footer.php'; ?>

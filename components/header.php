<?php
$user = $_SESSION['user'] ?? null;

// The signed-in person's picture (the session only keeps name, email and role).
$myAvatar = null;
if ($user) {
    try {
        $avStmt = db()->prepare('SELECT avatar FROM dbo.apptrack_users WHERE id = ?');
        $avStmt->execute([$user['id']]);
        $myAvatar = $avStmt->fetchColumn() ?: null;
    } catch (Throwable $e) { $myAvatar = null; }
}
$page = basename($_SERVER['SCRIPT_NAME']);

$nav = [];

$prefs = $user
    ? ($user['prefs'] ?? prefs_clean(null))
    : null;

$unreadNotifications = 0;
$notifItems = [];

// "5 minutes ago", "3 hours ago", or a date for anything older than a week.
if (!function_exists('notif_when')) {
    function notif_when($ts): string {
        $t = strtotime((string)$ts);
        if (!$t) return '';
        $s = max(0, time() - $t);
        if ($s < 60) return 'just now';
        if ($s < 3600) { $m = intdiv($s, 60); return $m . ($m === 1 ? ' minute ago' : ' minutes ago'); }
        if ($s < 86400) { $h = intdiv($s, 3600); return $h . ($h === 1 ? ' hour ago' : ' hours ago'); }
        if ($s < 604800) { $d = intdiv($s, 86400); return $d . ($d === 1 ? ' day ago' : ' days ago'); }
        return fmt_date($t);
    }
}

if ($user) {

    $nav = [
        'pages/dashboard.php' => ['Dashboard', 'speedometer2'],
        'pages/applications.php' => ['Applications', 'journal-text']
    ];

    // Everyone signed in has the bell for their own notifications (for example "Interview assigned to you").
    // The 'notifications' permission only decides who also receives the new-application alerts.
    require_once __DIR__ . '/../services/notifications.php';
    {

        // Count unread notifications for this person.
        $countStmt = db()->prepare("
            SELECT COUNT(*)
            FROM dbo.apptrack_notifications
            WHERE user_id = ?
            AND is_read = 0
        ");

        $countStmt->execute([$user['id']]);

        $unreadNotifications = (int)$countStmt->fetchColumn();

        // The latest notifications, shown in the bell dropdown.
        try {
            $listStmt = db()->prepare("
                SELECT TOP 30 n.id, n.application_id, n.type, n.title, n.message, n.is_read, n.created_at, a.applicant_name
                FROM dbo.apptrack_notifications n
                LEFT JOIN dbo.apptrack_applications a ON a.id = n.application_id
                WHERE n.user_id = ?
                ORDER BY n.id DESC
            ");
            $listStmt->execute([$user['id']]);
            $notifItems = $listStmt->fetchAll();
        } catch (Throwable $e) { $notifItems = []; }

    }

    if (can('calendar.view'))  $nav['pages/calendar.php'] = ['Calendar', 'calendar3'];
    if (can('analytics.view')) $nav['pages/analytics.php'] = ['Analytics', 'bar-chart-line'];
    if (can('jobs.manage'))  $nav['pages/jobs.php'] = ['Jobs', 'briefcase'];
    if (can('users.manage')) $nav['pages/users.php'] = ['Users', 'people'];
    if (can('audit.view'))   $nav['pages/audit-logs.php'] = ['Audit logs', 'clipboard-data'];
}

// Staff looking at the public careers page see it as applicants do: no staff menu, just a way back to the dashboard
// (and their bell and account menu). The full staff menu did not fit the careers page's narrower layout.
$staffOnPublic = $user && ($bodyClass ?? '') === 'careers-page';
if ($staffOnPublic) $nav = [];

// Staff pages use a sidebar instead of a menu across the top. The links are grouped by what they are for.
$staffSide = $user && !$staffOnPublic;
$sideGroups = [];
if ($staffSide) {
    $groupOf = ['pages/dashboard.php' => 'Overview', 'pages/analytics.php' => 'Overview',
                'pages/applications.php' => 'Recruiting', 'pages/calendar.php' => 'Recruiting', 'pages/jobs.php' => 'Recruiting',
                'pages/users.php' => 'Administration', 'pages/audit-logs.php' => 'Administration'];
    foreach (['Overview', 'Recruiting', 'Administration'] as $g) $sideGroups[$g] = [];
    foreach ($nav as $f => $item) $sideGroups[$groupOf[$f] ?? 'Recruiting'][$f] = $item;
    if (can('recycle.view')) $sideGroups['Administration']['pages/recycle-bin.php'] = ['Archive', 'archive'];
    $sideGroups = array_filter($sideGroups);

    // Small counts beside the links: applications waiting for a first look, and interviews today.
    // (tbl_ready() lives in services/tracking.php, which not every page loads.)
    require_once __DIR__ . '/../services/tracking.php';
    $sideCounts = [];
    try {
        $sideCounts['pages/applications.php'] = (int)db()->query("SELECT COUNT(*) FROM dbo.apptrack_applications WHERE [status] = 'Pending'" . rb_and('application'))->fetchColumn();
        if (isset($nav['pages/calendar.php']) && tbl_ready('apptrack_interviews'))
            $sideCounts['pages/calendar.php'] = (int)db()->query("SELECT COUNT(*) FROM dbo.apptrack_interviews WHERE [status] = 'scheduled' AND CAST(scheduled_at AS date) = CAST(GETDATE() AS date)")->fetchColumn();
    } catch (Throwable $e) { $sideCounts = []; }
    $sideHint = ['pages/applications.php' => 'pending', 'pages/calendar.php' => 'today'];

    // Where this page sits, for the top bar ("Recruiting / Applications").
    $crumbGroup = ''; $crumbHref = '';
    foreach ($sideGroups as $g => $links) foreach ($links as $f => $item) if ($page === basename($f)) { $crumbGroup = $g; $crumbHref = url(array_key_first($links)); }
}
?>

<!DOCTYPE html>
<html lang="en"
<?php if ($prefs): ?>
data-pref-theme="<?= e($prefs['theme']) ?>"
data-font="<?= e($prefs['font']) ?>"
data-space="<?= e($prefs['space']) ?>"
data-corners="<?= e($prefs['corners']) ?>"
data-contrast="<?= e($prefs['contrast']) ?>"
data-motion="<?= e($prefs['motion']) ?>"
style="
--accent:<?= e($prefs['accent']) ?>;
--on-accent:<?= e(pref_on($prefs['accent'])) ?>;
font-size:<?= e($prefs['size']) ?>%"
<?php endif; ?>
>

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<meta name="color-scheme" content="light dark">

<title>
<?= e($title ?? APP_NAME) ?> · <?= APP_NAME ?>
</title>

<link
    rel="icon"
    href="<?= url('assets/img/logo.jpg') ?>"
    type="image/svg+xml">

<link rel="preconnect" href="https://fonts.googleapis.com">

<link
    href="https://fonts.googleapis.com/css2?family=Atkinson+Hyperlegible:ital,wght@0,400;0,700;1,400&family=Cormorant+Garamond:wght@600;700&family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
    rel="stylesheet">

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
    rel="stylesheet">

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    rel="stylesheet">

<link
    href="<?= url('styles/style.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/style.css') ?>"
    rel="stylesheet">

<?php foreach (($extraCss ?? []) as $__css): // page-specific stylesheets, e.g. styles/careers.css on the careers page ?>
<link
    href="<?= url($__css) ?>?v=<?= (int)@filemtime(__DIR__ . '/../' . $__css) ?>"
    rel="stylesheet">
<?php endforeach; ?>

<?php if ($user): ?>
<link
    href="<?= url('styles/admin.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../styles/admin.css') ?>"
    rel="stylesheet">
<?php endif; ?>

<script nonce="<?= nonce() ?>">
(function(){

    var d = document.documentElement;

    var p = d.dataset.prefTheme || '<?= !empty($forceDark) ? 'dark' : 'auto' ?>';

    d.setAttribute(
        'data-bs-theme',
        p === 'dark' ||
        (p === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches)
            ? 'dark'
            : 'light'
    );

    d.classList.add('js');
    try { if (localStorage.getItem('apptrack.sideMini') === '1') d.classList.add('side-mini'); } catch (e) {}

    // After the first page of a visit, skip the slide-in animations so changing pages does not look like a full refresh.
    try { if (sessionStorage.getItem('apptrack.seen')) d.classList.add('seen'); sessionStorage.setItem('apptrack.seen', '1'); } catch (e) {}

})();
</script>

</head>

<body
    class="<?= e(trim((($bodyClass ?? '') ?: ($user ? 'admin-page' : '')) . ($staffSide ? ' has-side' : ''))) ?>"
    data-base="<?= e(BASE_URL) ?>"
    data-csrf="<?= $user ? csrf() : '' ?>"
    <?= $user ? 'data-auth="1"' : '' ?>
>

<a class="skip-link" href="#main">
    Skip to main content
</a>


<?php if ($staffSide): ?>
<!-- SIDEBAR (staff pages). On phones and small tablets it slides in from the left (menu button in the top bar). -->
<aside class="app-side offcanvas offcanvas-start" id="sideNav" tabindex="-1" aria-labelledby="sideNavTitle">

    <div class="side-head">
        <a class="side-brand" href="<?= url('pages/dashboard.php') ?>" id="sideNavTitle">
            <img src="<?= url('assets/img/logo.jpg') ?>" alt="" width="36" height="36">
            <span class="side-label"><?= APP_NAME ?></span>
        </a>
        <button type="button" class="btn-close side-close" data-bs-dismiss="offcanvas" data-bs-target="#sideNav" aria-label="Close menu"></button>
    </div>

    <nav class="side-body" aria-label="Main">
        <?php foreach ($sideGroups as $g => $links): ?>
        <p class="side-group"><span class="side-label"><?= e($g) ?></span></p>
        <ul class="side-nav">
            <?php foreach ($links as $f => [$l, $ic]): $cur = $page === basename($f); ?>
            <li>
                <a class="side-link<?= $cur ? ' active' : '' ?>" href="<?= url($f) ?>"<?= $cur ? ' aria-current="page"' : '' ?> title="<?= e($l) ?>">
                    <i class="bi bi-<?= $ic ?>" aria-hidden="true"></i>
                    <span class="side-label"><?= e($l) ?></span>
                    <?php if (!empty($sideCounts[$f])): ?><span class="side-count" title="<?= (int)$sideCounts[$f] ?> <?= e($sideHint[$f] ?? '') ?>"><?= $sideCounts[$f] > 99 ? '99+' : (int)$sideCounts[$f] ?><span class="visually-hidden"> <?= e($sideHint[$f] ?? '') ?></span></span><?php endif; ?>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endforeach; ?>
    </nav>

    <div class="side-foot">
        <a class="side-link<?= $page === 'guide.php' ? ' active' : '' ?>" href="<?= url('pages/guide.php') ?>" title="User guide"<?= $page === 'guide.php' ? ' aria-current="page"' : '' ?>>
            <i class="bi bi-question-circle" aria-hidden="true"></i><span class="side-label">User guide</span>
        </a>
        <a class="side-link" href="<?= url('index.php') ?>" title="View careers page">
            <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i><span class="side-label">View careers page</span>
        </a>
        <button type="button" class="side-link side-mini-btn" id="sideMiniBtn" aria-pressed="false" title="Collapse menu">
            <i class="bi bi-layout-sidebar-inset" aria-hidden="true"></i><span class="side-label">Collapse menu</span>
        </button>
    </div>

</aside>
<?php endif; ?>

<!-- MAIN NAVIGATION -->

<<?= $staffSide ? 'header' : 'nav' ?> class="navbar navbar-expand-lg app-nav sticky-top<?= $staffSide ? ' app-top' : '' ?>"<?= $staffSide ? '' : ' aria-label="Main"' ?>>

    <div class="container-xl">

        <a
            class="navbar-brand brand-title d-flex align-items-center gap-2<?= $staffSide ? ' d-lg-none' : '' ?>"
            href="<?= $user && !$staffOnPublic ? url('pages/dashboard.php') : url('index.php') ?>">

            <img
                src="<?= url('assets/img/logo.jpg') ?>"
                alt=""
                width="34"
                height="34">

            <span class="brand-text"><?= APP_NAME ?></span>

        </a>

        <?php if ($staffSide): ?>
        <button type="button" class="side-toggle d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#sideNav" aria-controls="sideNav" aria-label="Open menu">
            <i class="bi bi-list" aria-hidden="true"></i>
        </button>
        <nav class="top-crumb d-none d-lg-flex" aria-label="You are here">
            <?php if ($crumbGroup !== ''): ?><a class="top-crumb-group" href="<?= e($crumbHref) ?>"><?= e($crumbGroup) ?></a><i class="bi bi-chevron-right" aria-hidden="true"></i><?php endif; ?>
            <span class="top-crumb-page" aria-current="page"><?= e($title ?? APP_NAME) ?></span>
        </nav>
        <?php endif; ?>


        <div class="d-flex align-items-center gap-2 ms-auto order-lg-2">

            <?php if ($user): ?>

                <?php if ($staffOnPublic): ?>
                <a class="public-link" href="<?= url('pages/dashboard.php') ?>">
                    <i class="bi bi-speedometer2" aria-hidden="true"></i>
                    Back to dashboard
                </a>
                <?php else: ?>
                <!-- Clock: today's date and the time, updated every second by scripts/app.js (computer's own time) -->
                <time class="nav-clock" id="navClock" datetime="<?= date('c') ?>">
                    <span class="nav-clock-time"><?= date('g:i:s A') ?></span>
                    <span class="nav-clock-date"><?= date('D, j M Y') ?></span>
                </time>
                <?php endif; ?>

                <?php if ($user): // the bell is shown to everyone signed in ?>

                    <div class="dropdown bell">

                        <button
                            type="button"
                            class="bell-btn"
                            id="bellBtn"
                            data-bs-toggle="dropdown"
                            data-bs-auto-close="outside"
                            aria-expanded="false"
                            aria-haspopup="true"
                            aria-label="Notifications<?= $unreadNotifications > 0 ? ', ' . $unreadNotifications . ' unread' : '' ?>">

                            <i class="bi bi-bell<?= $unreadNotifications > 0 ? '-fill' : '' ?>" aria-hidden="true"></i>

                            <span class="bell-badge" aria-hidden="true" <?= $unreadNotifications > 0 ? '' : 'hidden' ?>><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications ?></span>

                        </button>

                        <div class="dropdown-menu dropdown-menu-end bell-menu" aria-labelledby="bellBtn">

                            <div class="bell-top">
                                <strong>Notifications</strong>
                                <button type="button" class="bell-readall" <?= $unreadNotifications > 0 ? '' : 'hidden' ?>>
                                    <i class="bi bi-check2-all" aria-hidden="true"></i> Mark all as read
                                </button>
                            </div>

                            <!-- Show only one kind (in the browser, no reload) -->
                            <div class="bell-tabs" role="group" aria-label="Show notifications">
                                <button type="button" class="bell-tab on" data-filter="all" aria-pressed="true">All</button>
                                <button type="button" class="bell-tab" data-filter="unread" aria-pressed="false">Unread</button>
                                <button type="button" class="bell-tab" data-filter="assign" aria-pressed="false">In charge</button>
                                <button type="button" class="bell-tab" data-filter="interview" aria-pressed="false">Interviews</button>
                                <button type="button" class="bell-tab" data-filter="update" aria-pressed="false">Updates</button>
                            </div>

                            <div class="bell-list">

                                <?php $lastDay = ''; foreach ($notifItems as $n):

                                    $isNew = !(int)$n['is_read'];
                                    // Day heading: Today, Yesterday, or the date
                                    $nd = date('Y-m-d', strtotime((string)$n['created_at']));
                                    $dayLabel = $nd === date('Y-m-d') ? 'Today' : ($nd === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : fmt_date($nd));
                                    if ($dayLabel !== $lastDay) { echo '<div class="bell-day">' . e($dayLabel) . '</div>'; $lastDay = $dayLabel; }

                                    // Opens the application the notification is about (its details pop-up), or the list.
                                    $href = !empty($n['application_id']) && !empty($n['applicant_name'])
                                        ? url('pages/applications.php?open=' . (int)$n['application_id'])
                                        : url('pages/applications.php');

                                ?>

                                    <div class="bell-item <?= $isNew ? 'unread' : '' ?> g-<?= e(notification_group((string)$n['type'])) ?>" data-id="<?= (int)$n['id'] ?>" data-group="<?= e(notification_group((string)$n['type'])) ?>">

                                        <a class="bell-link" href="<?= e($href) ?>">

                                            <span class="bell-ico" aria-hidden="true">
                                                <i class="bi bi-<?= e(notification_icon((string)$n['type'])) ?>"></i>
                                            </span>

                                            <span class="bell-text">
                                                <strong><?= e($n['title']) ?></strong>
                                                <span class="bell-msg"><?= e($n['message']) ?></span>
                                                <small><?= e(notif_when($n['created_at'])) ?></small>
                                            </span>

                                        </a>

                                        <button type="button" class="bell-mark" title="Mark as read" aria-label="Mark as read" <?= $isNew ? '' : 'hidden' ?>>
                                            <i class="bi bi-check2" aria-hidden="true"></i>
                                        </button>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                            <div class="bell-empty" <?= $notifItems ? 'hidden' : '' ?>>
                                <i class="bi bi-bell" aria-hidden="true"></i>
                                <span>No notifications yet</span>
                            </div>
                            <div class="bell-empty bell-none" hidden>
                                <i class="bi bi-funnel" aria-hidden="true"></i>
                                <span>Nothing of this kind right now.</span>
                            </div>

                        </div>

                    </div>

                <?php endif; ?>

                <div class="dropdown acct">

                    <button
                        type="button"
                        class="acct-btn"
                        id="acctBtn"
                        data-bs-toggle="dropdown"
                        data-bs-auto-close="true"
                        aria-expanded="false"
                        aria-haspopup="true"
                        aria-label="Account menu for <?= e($user['name']) ?>">

                        <?= avatar_html(['id' => $user['id'], 'name' => $user['name'], 'avatar' => $myAvatar], 42) ?>

                        <span class="acct-text d-none d-sm-flex">
                            <span class="acct-name"><?= e($user['name']) ?></span>
                            <span class="acct-role"><?= e(role_label($user['role'])) ?></span>
                        </span>

                        <i class="bi bi-chevron-down acct-caret" aria-hidden="true"></i>

                    </button>

                    <div class="dropdown-menu dropdown-menu-end acct-menu" aria-labelledby="acctBtn">

                        <div class="acct-head">

                            <?= avatar_html(['id' => $user['id'], 'name' => $user['name'], 'avatar' => $myAvatar], 54) ?>

                            <div class="acct-who">
                                <strong><?= e($user['name']) ?></strong>
                                <span class="acct-mail"><?= e($user['email'] ?? '') ?></span>
                                <?= badge($user['role']) ?>
                            </div>

                        </div>

                        <hr class="acct-sep">

                        <a
                            class="dropdown-item"
                            href="<?= url('pages/profile.php') ?>">

                            <i class="bi bi-person" aria-hidden="true"></i>
                            My profile
                            <span class="hint">Photo</span>

                        </a>

                        <?php if (can('recycle.view')): ?>

                        <a
                            class="dropdown-item <?= $page === 'recycle-bin.php' ? 'active' : '' ?>"
                            href="<?= url('pages/recycle-bin.php') ?>">

                            <i class="bi bi-archive" aria-hidden="true"></i>
                            Archive
                            <span class="hint">Restore deleted</span>

                        </a>

                        <?php endif; ?>

                        <a
                            class="dropdown-item <?= $page === 'guide.php' ? 'active' : '' ?>"
                            href="<?= url('pages/guide.php') ?>">

                            <i class="bi bi-question-circle" aria-hidden="true"></i>
                            User guide
                            <span class="hint">How it works</span>

                        </a>

                        <button
                            type="button"
                            class="dropdown-item"
                            data-bs-toggle="offcanvas"
                            data-bs-target="#prefsPanel"
                            aria-controls="prefsPanel">

                            <i class="bi bi-palette" aria-hidden="true"></i>
                            Customize
                            <span class="hint">Theme &amp; text</span>

                        </button>

                        <hr class="acct-sep">

                        <a
                            class="dropdown-item danger"
                            href="<?= url('auth/logout.php') ?>">

                            <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                            Sign out

                        </a>

                    </div>

                </div>

            <?php endif; ?>


            <?php if (!$staffSide): ?>
            <button
                class="navbar-toggler"
                data-bs-toggle="collapse"
                data-bs-target="#nav"
                aria-controls="nav"
                aria-label="Open menu">

                <span class="navbar-toggler-icon"></span>

            </button>
            <?php endif; ?>

        </div>


        <?php if (!$staffSide): ?>
        <div
            class="collapse navbar-collapse order-lg-1"
            id="nav">

            <ul class="navbar-nav me-auto">

                <?php foreach ($nav as $f => [$l, $ic]):

                    $cur = $page === basename($f);

                ?>

                    <li class="nav-item">

                        <a
                            class="nav-link <?= $cur ? 'active' : '' ?>"
                            <?= $cur ? 'aria-current="page"' : '' ?>
                            href="<?= url($f) ?>">

                            <i class="bi bi-<?= $ic ?>"></i>

                            <?= $l ?>

                        </a>

                    </li>

                <?php endforeach; ?>

            </ul>


            <div class="d-flex align-items-center gap-2 py-2 py-lg-0">

                <?php if (!$user && ($bodyClass ?? '') === 'careers-page'): ?>

                    <!-- Applicants never need an account, so the careers page only offers a quiet link for staff. -->
                    <a class="public-link" href="<?= url('auth/login.php') ?>">
                        <i class="bi bi-person-lock" aria-hidden="true"></i>
                        Staff sign in
                    </a>

                <?php elseif (!$user && ($bodyClass ?? '') === 'auth-page'): ?>

                    <!-- Sign-in and sign-up pages: a way back for applicants who arrived here by mistake. -->
                    <a class="public-link" href="<?= url('index.php') ?>">
                        <i class="bi bi-briefcase" aria-hidden="true"></i>
                        Open roles
                    </a>

                <?php elseif (!$user): ?>

                    <a
                        class="btn btn-outline-primary"
                        href="<?= url('auth/login.php') ?>">

                        Login

                    </a>

                    <?php if (SIGNUP_OPEN): ?>

                        <a
                            class="btn btn-primary"
                            href="<?= url('auth/register.php') ?>">

                            Sign Up

                        </a>

                    <?php endif; ?>

                <?php endif; ?>

            </div>

        </div>

        <?php endif; ?>

    </div>

</<?= $staffSide ? 'header' : 'nav' ?>>


<!-- USER CUSTOMIZATION PANEL -->

<?php if ($user):

    $def = prefs_clean(null);

    $group = function (
        string $key,
        string $label,
        array $opts
    ) use ($prefs, $def) {

        echo '<fieldset class="pref-group">';

        echo '<legend>' . $label . '</legend>';

        echo '<div class="pref-opts">';

        foreach ($opts as $val => $text) {

            $val = (string)$val;

            $id = 'pf-' . $key . '-' . substr(md5($val), 0, 6);

            echo '<input type="radio"
                class="btn-check"
                name="pf-' . $key . '"
                id="' . $id . '"
                data-pref="' . $key . '"
                value="' . e($val) . '"'
                . ($prefs[$key] === $val ? ' checked' : '')
                . ($def[$key] === $val ? ' data-default' : '')
                . '>';

            echo '<label class="btn btn-outline-secondary"
                for="' . $id . '">'
                . $text .
                '</label>';

        }

        echo '</div></fieldset>';

    };

?>

<div
    class="offcanvas offcanvas-end"
    tabindex="-1"
    id="prefsPanel"
    aria-labelledby="prefsTitle">

    <div class="offcanvas-header">

        <h2
            class="offcanvas-title h4 brand-title"
            id="prefsTitle">

            Display settings

        </h2>

        <button
            type="button"
            class="btn-close"
            data-bs-dismiss="offcanvas"
            aria-label="Close">
        </button>

    </div>


    <div class="offcanvas-body">

        <p class="text-body-secondary">

            Choose the text size, brightness and accent colour that suit you.
            Changes show straight away and follow you to any device.

        </p>


        <?php

        $group(
            'size',
            '<i class="bi bi-fonts"></i> Text size',
            [
                '100' => 'Normal',
                '115' => 'Large',
                '130' => 'Larger'
            ]
        );

        $group(
            'theme',
            '<i class="bi bi-brightness-high"></i> Brightness',
            [
                'light' => 'Light',
                'dark' => 'Dark',
                'auto' => 'Match device'
            ]
        );

        ?>


        <!-- ACCENT COLOR -->

        <fieldset class="pref-group">

            <legend>
                <i class="bi bi-palette"></i>
                Accent colour
            </legend>

            <div class="pref-opts swatches">

                <?php foreach (PREF_ACCENTS as $n => $c):

                    $id = 'pf-accent-' . strtolower($n);

                ?>

                    <input
                        type="radio"
                        class="btn-check"
                        name="pf-accent"
                        id="<?= $id ?>"
                        data-pref="accent"
                        data-on="<?= pref_on($c) ?>"
                        value="<?= $c ?>"
                        <?= $prefs['accent'] === $c ? 'checked' : '' ?>
                        <?= $def['accent'] === $c ? 'data-default' : '' ?>>

                    <label
                        class="swatch"
                        for="<?= $id ?>"
                        style="background:<?= $c ?>"
                        title="<?= $n ?>">

                        <span class="visually-hidden">
                            <?= $n ?>
                        </span>

                    </label>

                <?php endforeach; ?>

            </div>

        </fieldset>


        <div class="d-flex align-items-center flex-wrap gap-3 mt-4">

            <button
                type="button"
                class="btn btn-outline-secondary"
                id="prefReset">

                <i class="bi bi-arrow-counterclockwise"></i>

                Reset to default

            </button>

            <span
                id="prefStatus"
                class="small text-body-secondary"
                role="status"
                aria-live="polite">
            </span>

        </div>

    </div>

</div>

<?php endif; ?>


<!-- MAIN CONTENT -->

<main
    id="main"
    tabindex="-1"
    class="<?= !empty($fullWidth) ? '' : 'container-xl py-4' ?>">

    <?php if (!empty($_SESSION['flash']) && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch'):   // a list refreshing in the background never uses up the message
        [$ft, $fm] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        // Just archived something: offer Undo in this message (once, for up to a minute).
        $undoNow = $user && !empty($_SESSION['undo_archive']) && empty($_SESSION['undo_archive']['shown']) && time() - (int)$_SESSION['undo_archive']['at'] < 60;
        if ($undoNow) $_SESSION['undo_archive']['shown'] = true;
    ?>
        <?php if ($user): // signed in: the result of an action shows as a message in the corner ?>
            <div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="false">
                <div class="app-toast is-<?= e($ft) ?> flash-in" role="<?= in_array($ft, ['danger', 'warning'], true) ? 'alert' : 'status' ?>" data-auto="<?= in_array($ft, ['danger', 'warning'], true) ? '0' : '1' ?>"<?= $undoNow ? ' data-ms="12000"' : '' ?>>
                    <i class="bi bi-<?= ['success' => 'check-circle-fill', 'danger' => 'exclamation-octagon-fill', 'warning' => 'exclamation-triangle-fill'][$ft] ?? 'info-circle-fill' ?>" aria-hidden="true"></i>
                    <span class="app-toast-text"><?= e($fm) ?></span>
                    <?php if ($undoNow): ?><button type="button" class="app-toast-undo js-undo-archive" data-api="<?= e(url('api/applications.php')) ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Undo</button><?php endif; ?>
                    <button type="button" class="btn-close" aria-label="Close message"></button>
                </div>
            </div>
        <?php else: ?>
        <div class="<?= !empty($fullWidth) ? 'container-xl pt-3' : '' ?>">
            <div class="alert alert-<?= e($ft) ?> alert-dismissible fade show flash-in" role="alert">
                <?= e($fm) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close message"></button>
            </div>
        </div>
        <?php endif; ?>
    <?php elseif ($user): ?>
        <div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="false"></div>
    <?php endif; ?>
<?php
// Notifications now live in the bell dropdown in the navbar. Old bookmarks land on the dashboard.
require __DIR__ . '/../auth/session.php';
redirect(url('pages/dashboard.php'));

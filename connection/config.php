<?php
// ---- Edit these for your server ----
const DB_HOST = '10.2.0.167';
const DB_NAME = 'LRNPH_OJT';
const DB_USER = 'lrnph_ojt';
const DB_PASS = 'Trainee@2026';

const APP_NAME   = 'La Rose Noire';
const IDLE_LIMIT = 900; // 15 minutes (seconds)
// ---- Security settings ----
const SIGNUP_OPEN       = true; // true = anyone can ask for an account (an admin must approve it). false = admins create accounts.
const MAX_ATTEMPTS      = 5;    // wrong sign-ins for one email before it is locked for a while
const LOCK_MINUTES      = 15;   // how long the lock lasts
const SESSION_MAX_HOURS = 8;    // after this long everyone signs in again, even if active
const SETUP_KEY         = '';   // optional: if you type a secret here, the very first (administrator) sign-up must enter it. Stops strangers claiming a new install.
const MAX_CV_MB         = 2;    // biggest CV a visitor can upload (PHP's own default limit is 2 MB; raise upload_max_filesize in php.ini to allow more)
const CV_REQUIRED       = true; // false = the CV is optional on the public form
const MIN_PASSWORD      = 10;   // minimum password length (length matters more than symbols)
const RECYCLE_DAYS      = 0;    // not used any more: deleted items are archived and kept in the database for good (see services/recycle.php)

// ---- Applicant secret key ----
// Applicants' secret keys are also kept, encrypted with this value, so the Admin can look one up for an applicant who
// lost theirs (services/secret.php). Keep it private, never change it once keys are stored (old keys could no longer
// be read), and never put it in the database.
const SECRET_ENC_KEY  = 'dfa9e0f13202f1132c253abbc946d5d95108e7e1190cc26ae2bc80ea73ce1627';
const SECRET_KEY_DAYS = 7;      // after applying, the applicant gets a secret key that lets them change their application for this many days

const STATUSES   = ['Pending', 'Reviewed', 'Scheduled for Interview', 'Interviewed', 'Shortlisted', 'Accepted', 'Rejected', 'Withdrawn'];   // pipeline order; Shortlisted, Accepted and Rejected are decisions (HR Supervisor and above); Withdrawn = the applicant pulled out
const POSITIONS  = ['Front of House', 'Kitchen Team', 'Events Coordinator', 'Marketing Associate']; // shown on the public page

// URL path of this project, so links work in any sub-folder (e.g. /la-rose-noire)
$__doc  = str_replace('\\', '/', (string)realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
$__root = str_replace('\\', '/', (string)realpath(dirname(__DIR__)));
define('BASE_URL', $__doc !== '' && str_starts_with($__root, $__doc) ? rtrim(substr($__root, strlen($__doc)), '/') : '');

# La Rose Noire – Application Management System


## Run it

**Stack:** PHP 8+ with the `sqlsrv` / `pdo_sqlsrv` drivers, Microsoft SQL Server 2016+ (database `LRNPH_OJT`), Bootstrap 5.3, vanilla JavaScript. Runs on XAMPP (Apache, uses `.htaccess`) or IIS (uses `web.config`).

1. Copy the folder into `htdocs` (XAMPP) or the IIS site folder.
2. **Private settings:** copy `connection/secrets.example.php` to `connection/secrets.php` and fill in the database login and `SECRET_ENC_KEY` (see *Private settings* below).
3. Create the database tables by running the SQL scripts in SSMS, in the order below.
4. Optional: fill in `connection/mail_config.php` to send interview emails (see *Interview emails to applicants*).
5. On IIS, give the IIS accounts permission to change files in `storage` only (uploaded CVs, documents and pictures):
   `icacls "<site folder>\storage" /grant "IIS_IUSRS:(OI)(CI)M" /grant "IUSR:(OI)(CI)M" /T`
6. Open the folder address in a browser (it lands on the careers page). Staff sign in from *Staff sign in*.

### SQL scripts: install order
Every script is safe to run again. On an existing database, run only the ones not run yet; `reports_update.sql` at the end lists anything still missing.

| # | Script | Adds |
|---|---|---|
| 1 | `schema_mssql.sql` | Core tables (applications, users, audit logs, jobs and more) |
| 2 | `roles.sql` | The five staff roles |
| 3 | `jobs_upgrade.sql` | Job details shown on the careers page |
| 4 | `jobs_soft_delete.sql` | Archiving roles |
| 5 | `recycle_bin.sql` | Archiving applications and users |
| 6 | `features_update.sql` | Interviews, staff notes, status history |
| 7 | `status_update.sql` | The status list and hiring steps |
| 8 | `integrity_update.sql` | One open application per email and role |
| 9 | `documents_update.sql` | Applicant documents (CV versions, certificates) |
| 10 | `notifications_update.sql` | Bell notifications |
| 11 | `assignments_update.sql` | Application owners |
| 12 | `archive_update.sql` | Safety lock: rows can only be archived, never erased |
| 13 | `secret_keys_update.sql` | Stored (encrypted) applicant secret keys |
| 14 | `withdraw_update.sql` | Applicants can withdraw |
| 14a | `notifications_more_update.sql` | More notification kinds (in charge changes, status, notes, interviews) |
| 14b | `email_log_update.sql` | Email history (only needed if the database was not built from `schema_mssql.sql`) |
| 15 | `reports_update.sql` | Faster reports; shows a checklist of what is installed |
| – | `structure_check.sql` | Read-only check: lists anything missing and the script that adds it |
| – | `drop_unused_tables.sql` | Optional: removes three tables the system never used (see *Unused tables*) |

### Private settings (`connection/secrets.php`)
The database login (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`) and `SECRET_ENC_KEY` live in `connection/secrets.php`, which is in `.gitignore` and never goes to GitHub. `connection/mail_config.php` (email login) is private in the same way. Each computer or server keeps its own copy; copy them by hand, not through Git.

- If `secrets.php` is missing, every page shows a short "not set up yet" message instead of an error.
- `SECRET_ENC_KEY` must be the **same** on every copy that uses the same database, and must not change once applicants' keys are stored (they could no longer be read).
- These values used to be in `connection/config.php`, which is in Git. If the repository has ever been public, change the SQL password, and ask for a script to change `SECRET_ENC_KEY` safely (it re-encrypts the stored keys).

## Folder structure
| Folder | Purpose |
|---|---|
| `index.php` | Public page (open roles + public application form) |
| `auth/` | `login.php`, `register.php`, `logout.php`, `session.php` (session, idle timeout, access guards) |
| `pages/` | `dashboard.php`, `applications.php`, `users.php`, `audit-logs.php` |
| `api/` | JSON endpoints: `applications.php`, `users.php`, `apply.php` (public), `ping.php` |
| `components/` | `header.php`, `footer.php` |
| `connection/` | `config.php` (settings), `secrets.php` (private: database login and encryption key, not in Git), `db.php` (PDO connection), `*.sql` (database scripts) |
| `services/` | `helpers.php`, `audit.php`, `applications.php` (validation) |
| `scripts/` | `app.js` (theme + idle logout), `crud.js` (modals, fetch, deep links) |
| `styles/` | `style.css` |
| `assets/` | `img/logo.svg` |

## System requirements → where they live
| Requirement | Files |
|---|---|
| Public page | `index.php`, `api/apply.php` |
| Login / Signup | `auth/login.php`, `auth/register.php`, `auth/logout.php` |
| Dashboard | `pages/dashboard.php` (clickable cards, bars, lists) |
| CRUD | `pages/applications.php`, `api/applications.php` |
| Audit logs | `services/audit.php`, `pages/audit-logs.php` |
| User management | `pages/users.php`, `api/users.php` |

## Roles
- **Admin:** everything, including Users, Audit logs, and deleting applications.
- **Staff:** dashboard, create/edit applications.

## Security (sign in and sign up)
| Protection | How it works |
|---|---|
| Lockout | 5 wrong passwords for one email pauses sign-in for 15 minutes (a wider limit applies per device). Stored in the database, so clearing cookies does not reset it. Change `MAX_ATTEMPTS` / `LOCK_MINUTES` in `connection/config.php`. |
| Account approval | After the first administrator, new sign-ups are **pending** until an admin approves them on the Users page. Set `SIGNUP_OPEN` to `false` to turn public sign-up off. |
| Passwords | At least 10 characters (`MIN_PASSWORD`), common and guessable passwords refused, no name or email inside the password, bcrypt cost 12, old hashes upgraded at sign-in. A show/hide button and strength meter help people type them correctly. |
| No clues for attackers | Same error for a wrong email or a wrong password, same thank-you message at sign-up whether or not the email exists, and the same response time. |
| Sessions | New session id after sign-in, `HttpOnly` + `SameSite` + `Secure` (on HTTPS) cookies, 15-minute idle limit, 8-hour absolute limit (`SESSION_MAX_HOURS`). |
| Setup key (optional) | Set `SETUP_KEY` in `connection/config.php` so only you can create the first administrator account on a new install. |
| Warnings | The sign-in page says how many tries are left before a pause. The dashboard shows your last sign-in time and warns if wrong passwords were tried on your account. |
| Bot protection | Hidden trap field, a minimum fill-in time, and a per-device limit on sign-up requests and public applications. |
| Browser headers | Content-Security-Policy with a per-page nonce, no framing, no MIME sniffing, no-store caching on private pages, HSTS on HTTPS. |

**Before going live:** serve the site over HTTPS, change the MySQL root password in `connection/config.php`, and give the database user only the rights it needs.

## Easy-to-use design
Larger text (with an A / A / A size switch), big buttons and fields, strong contrast, labels on every field, a skip link, visible focus outlines, and icons next to words. Animations are gentle and switch off automatically for people who ask their device for reduced motion.


## Round 2 changes
- Status badges now show an icon and a word, so color is never the only clue.
- Floating petals on the public page, sections that fade in as you scroll, an animated tick on success messages, and a live checklist under the new-password field.
- Cookie `SameSite` is now `Strict`; the password blocklist is larger.
- The display button is now labelled **Text size**, which is easier to find.

## Round 3 changes
- **Fixed:** the create/edit pop-ups froze because of a page fade-in animation added in round 2. It is removed, and pop-ups now sit directly under `<body>` so nothing can cover them.
- **Customize panel (signed-in users only):** text size (4 steps), light/dark/match device, high contrast, lettering, spacing, corner style, fewer animations, and 8 accent colors. Settings are saved to the user's account (`users.prefs`, added automatically) and follow them to any device. Visitors and the sign-in/sign-up pages always use the default design.
- **Spacing:** more room in cards, tables, forms, pop-ups and the menu bar, with an Extra roomy option.

## Round 4: careers page
The public page now shows a dark careers banner, search, department filters, a job list and a detail panel, with **Apply now** opening the application form for that role. Edit the roles in `connection/jobs.php` (the Quality Control and Supply Chain roles are placeholders). On phones, choosing a role opens its details full-screen with a Back button.

## Round 5: admin look
The dashboard, applications, users and audit pages now use the same dark panels, blush-pink accent and small uppercase labels as the careers page. The default font is **Inter** (a clean, highly legible interface font); **Easy-read** (Atkinson Hyperlegible) is still available in Customize. New default: dark theme with the Blush accent. Sign-in and sign-up pages are dark too. Anyone who already saved their own settings keeps them, except that a saved font choice resets to Clean.

## Round 6: CV / resume upload
- The public application form asks for a **CV or resume** (PDF, .doc or .docx, up to `MAX_CV_MB`, default 2 MB). Set `CV_REQUIRED` to `false` to make it optional.
- Each file is checked by size, name and its real file contents, then saved under a random name in `storage/cvs/`. `storage/.htaccess` blocks direct web access (on Nginx, add a rule denying `/storage/`). Staff download files through **api/cv.php**, which needs sign-in and is recorded in the audit log.
- Staff see a **CV** button on each application. Deleting an application deletes its file.
- To allow bigger files, raise `upload_max_filesize` and `post_max_size` in `php.ini`, then `MAX_CV_MB`.

## Round 7: secret key + Request help
- When someone applies on the careers page, they are shown a **secret key** (like `ABCD-EFGH-JKLM-NPQR`) **once**, with a warning to save it. They can copy it or save it as a text file, and must tick "I have saved my secret key" before closing the window.
- The careers page has a **Request help** button. The applicant enters their key, sees their application, and can change their name, email, phone, role, notes and CV. Changes are saved to the `applications` table, so they show on the admin Applications page straight away with an **Edited by applicant** badge, and an **Applicant updated details** entry is added to the audit log. Applicants can never change their status.
- The key is valid for `SECRET_KEY_DAYS` (7) days after applying, and can be used as many times as needed until then. After that it is refused with a clear message.
- Authentication: the database stores only a SHA-256 hash of the key (`applications.secret_hash`) and its expiry (`secret_expires_at`); the key itself is never stored, so it cannot be shown again or recovered by anyone, including admins. Wrong keys are limited to 10 per device per 15 minutes. The hash is never loaded into the admin pages.
- Only applications made through the public form get a key. Applications added by staff, or made before this update, have none.
- Existing databases upgrade themselves on the next page load (two new columns on `applications`). If you tried the earlier email-link version, you can remove its leftover table with `DROP TABLE IF EXISTS application_tokens;`.

## Jobs (roles managed in the database)

Roles used to be a fixed list in `connection/jobs.php`. They now live in the `apptrack_jobs` table and administrators
manage them from **Jobs** in the menu (`pages/jobs.php`, saved through `api/jobs.php`).

**Set up once:** open `connection/jobs_upgrade.sql` in SSMS (connected to `LRNPH_OJT`) and run it. It creates the table if it
is missing, adds `apptrack_applications.job_id`, imports the current roles with their full text, and links existing
applications to their roles. The three placeholder roles are imported as drafts.

What you get:

- **Jobs page (admins):** add, edit, publish, close, reopen and delete roles; search and filter by status; see how many
  applicants each role has (click the number to open those applications).
- **Live careers page:** only roles that are *open* are shown. A draft or closed role disappears at once.
- **Real "Posted X days ago":** worked out from the date the role was opened, so it updates by itself.
- **Closing date:** optional. After that day the role leaves the careers page and the application form refuses it.
- **Shareable links:** each role has a link name (slug). `index.php#job-ac-technician` opens that role. Use the
  *Copy link* button on the careers page or on the Jobs page.
- **Roles on applications:** applications are linked to their role by `job_id`. Renaming a role renames it on its
  applications too. The Applications page has a role filter, and the dashboard's "By position" links use it.
- **Safe to deploy early:** until the table exists and has at least one role, the built-in list at the bottom of
  `connection/jobs.php` is used, and the new code skips `job_id` until that column exists.

**Soft delete:** roles are never removed from the database. Run `connection/jobs_soft_delete.sql` once (it is also part of
`jobs_upgrade.sql`). After that, *Delete* on the Jobs page only sets `deleted_at`: the role is closed and hidden from the
list and the careers page, its applications are kept, and it can be brought back from the **Deleted** filter with
*Restore*. Until the script has been run, the Delete button is hidden rather than removing anything.

Notes: a deleted role keeps its applications, and a deleted role's title can be used again by a new role. A role needs a summary before it can be opened.
Role titles must be unique, because applications store the title.

## Recycle Bin (fail-safe for deleted data)

Deleting an **application** or a **user** no longer erases anything. It only sets `deleted_at`, hides the record everywhere
(lists, dashboard totals, role counts, sign-in, the applicant's secret key, CV download) and moves it to the **Recycle bin**
(`pages/recycle-bin.php`, administrators only, also linked from the Applications and Users pages). Roles already worked this way
and now also appear in the bin.

**Set up once:** run `connection/recycle_bin.sql` in SSMS (connected to `LRNPH_OJT`). It adds `deleted_at` / `deleted_by` to
applications and users (and to jobs, if missing). Until it has been run, the Delete buttons for applications and users are hidden
and the API refuses to delete, so nothing can be removed for good by accident.

| In the bin you can | Notes |
|---|---|
| **Restore** | Brings the record back exactly as it was (a user keeps their old role and status). Roles come back closed if they were open. |
| **Delete forever** | Applications and users only. Erases the row and its files (CV, avatar). Always asks first. |
| **Empty** | Deletes everything of that type in the bin for good. |
| **Auto-clean** | Applications and users older than `RECYCLE_DAYS` (default 30, in `connection/config.php`) are removed for good when an administrator opens the bin or deletes something. Set `RECYCLE_DAYS = 0` to keep items until someone deletes them. |

Details worth knowing:
- A user in the bin cannot sign in, and a signed-in user who is deleted is signed out on their next click.
- The email of a deleted user stays reserved, so it cannot be reused until that account is restored or deleted for good.
- CV files are kept while an application is in the bin and only erased when it is deleted for good.
- Every delete, restore, permanent delete and auto-clean is written to the audit log.
- Roles are never deleted for good (their applications need them), so the bin only offers **Restore** for roles.

## User roles (HR hierarchy)

Accounts now have one of five roles, modelled on an HR department's chain of command. Each level can do everything the levels below it can.

| Level | Role (stored as) | What it can do |
|---|---|---|
| 5 | **Admin** (`admin`) | Everything. Manages every account (including other admins), and is the only role that can **delete from the Recycle bin for good**. |
| 4 | **HR Manager** (`hr_manager`) | Manages **Jobs**, **Users** below their own level, **Audit logs**; can **delete applications** (to the bin) and **restore** items from the Recycle bin. |
| 3 | **HR Supervisor** (`hr_supervisor`) | Can **shortlist, accept or reject** applications and receives **notifications** (the bell). |
| 2 | **HR Officer** (`hr_officer`) | Recruiter: adds and edits applications and moves them through Pending, Reviewed, Scheduled for Interview and Interviewed. |
| 1 | **HR Assistant** (`staff`) | Entry level: adds and edits application details. Cannot shortlist, accept or reject. New sign-ups start here. |

**Set up once:** run `connection/roles.sql` in SSMS. It lets the users table store the three new roles. Existing accounts are untouched: your current administrators become Admins and your current staff become HR Assistants. Until it has been run, only Admin and HR Assistant can be given out, and the Users page says so.

Rules for managing people (Users page):
- You can only edit, approve or delete accounts **below your own level**, and only give out roles **below your own level**. Admins can manage everyone.
- Nobody can change their own role or disable themselves, and at least one active Admin must always exist.
- Shortlisting, accepting or rejecting an application needs HR Supervisor or above. Lower roles can still save an application that already has one of those decisions, as long as they leave the status alone.
- Every permission is one line in `PERMS` in `services/roles.php` (the lowest level allowed). Change a number there to move a permission up or down; names and descriptions are in `ROLES` in the same file.

## Interviews, staff notes and status history
Run `connection/features_update.sql` once (after `connection/status_update.sql`).

- **Interviews:** choosing the status *Scheduled for Interview* asks for the date and time, length, how it is held (in person, phone or video), the place or link, and the interviewer. A time that has passed is refused, and an interviewer cannot be booked for two overlapping interviews. The date shows under the status in the list, in the applicant popup, and in *Upcoming interviews* on the dashboard. Moving the applicant to *Interviewed* marks the interview completed; moving them anywhere else cancels it.
- **Staff notes:** a private thread in the applicant popup (author, time, text). Only signed-in staff can see it; applicants never do. Authors can delete their own notes, and HR Managers and above can delete any. The applicant's own text stays separate under *About the applicant*.
- **Status history:** every status change is recorded with who made it, when, and an optional note typed in the Edit window. Applications received from the careers page start with a "Pending" entry. Existing applications get one starting entry when the SQL runs.
- Each feature switches itself off with a short message if the SQL has not been run, so nothing else breaks.


## Integrity and robustness update
Run `connection/integrity_update.sql` once in SSMS (after `recycle_bin.sql`). If it finds open duplicate applications from the careers page, it lists them and stops; reject or delete the extra copies, then run it again.

- **All-or-nothing saves:** adding or editing an application, applying on the careers page, an applicant's own update, and bulk status changes each run in one database transaction (`db_tx()` in `services/helpers.php`). If any step fails (row, role link, status history, interview), nothing is saved and a newly uploaded CV is removed.
- **Duplicates blocked by the database:** the unique index `UX_apptrack_apps_public_email_role` allows only one open careers-page application per email and role, even when two copies arrive at the same moment. Staff-added applications are still only flagged.
- **Status pipeline:** `STATUS_FLOW` in `services/tracking.php` lists where each status may go next. The Edit window only offers those choices, the server refuses others, and bulk changes skip applications that cannot make the move (the message says how many). New applications may start at any status.
- **Audit log never blocks an action:** if writing an audit row fails, the error goes to the PHP error log and the action still completes. Long details (for example bulk changes) are shortened with "…" to fit the column, and ID lists show the first 25 and a count.

## Applicant documents
Run `connection/documents_update.sql` once in SSMS. It creates `apptrack_documents` if needed, lists every existing CV in it, and shows a check in the Results tab (the first two numbers should match).

- **Every upload is recorded:** the careers form, the staff New/Edit window, the applicant's "Request help" edit and the popup's upload button each add a row with the file's kind, original name, size, type, SHA-256 fingerprint and who uploaded it (applicant or staff). This happens in the same transaction as the change to the application.
- **CV versions:** a new CV becomes the current one and the replaced CV is kept as an *Older version* (its file is no longer deleted). `apptrack_applications.cv_file` still points at the newest CV, so the CV button, dashboard and preview work as before.
- **Documents section (applicant popup):** lists every file with its kind, date, size and uploader, with Preview and Download. Staff can upload a CV, cover letter, certificate, ID document or other file (CVs and cover letters: PDF or Word; the others may also be JPG or PNG; up to `MAX_CV_MB`, at most 30 files per application). Uploading a CV there also makes it the current CV.
- **ID documents** are sensitive personal data: opening or uploading them needs HR Officer or above (`documents.view_id` in `services/roles.php`). Lower roles see that one exists, without a link, and a blocked attempt is written to the audit log.
- **Downloads** go through `api/cv.php` (`?doc=ID` for a document, `?id=ID` for the current CV): sign-in required, every preview and download is audited.
- **Delete for good** in the Recycle bin erases every file of the application: all CV versions and all other documents.
- Until the SQL has been run, the section shows a short message and everything else works as before (replaced CVs are then still deleted).

## Analytics and interview calendar
Both appear in the top menu. No database changes are needed; they read the applications, the status history and the interviews.

- **Analytics** (`pages/analytics.php`, HR Officer and above): choose a period (30 days, 90 days, 12 months, all time) to see applications received, accepted, typical days to hire and to first review, applications per week or month (with a table view), how far applications got, where they come from, interview outcomes, and a table by role. Applications in the Recycle bin are left out.
- **Calendar** (`pages/calendar.php`, everyone): a month grid of interviews (a day-by-day list on phones). Filter by interviewer or "My interviews", and show or hide cancelled ones. Selecting an interview opens its details with **Open application** and **Add to my calendar** (an .ics file for Outlook, Google Calendar or a phone). Interviews are still booked from an application's Edit window.
- Who can open them is set by `calendar.view` and `analytics.view` in `PERMS` (`services/roles.php`).
- **Optional:** run `connection/reports_update.sql` once in SSMS. It adds two indexes that keep both pages fast as data grows, and shows a checklist of every table and index today's features rely on, with the script to run for anything missing. No new tables are needed.

## Interview notifications
Run `connection/notifications_update.sql` once in SSMS. It lets the notifications table store the new interview alerts (and creates the table on a new installation).

- **Everyone signed in has the bell** for their own notifications. The `notifications` permission now only decides who also gets the new-application and applicant-updated alerts (HR Supervisor and above by default).
- **Interviewers are told** when an interview is *assigned to them*, *changed* (new date, time, length, mode or place), *reassigned* to someone else, or *cancelled* (the application left Scheduled for Interview without being marked Interviewed). Bulk status changes count too.
- The person who makes a change is not notified about it. Disabled or deleted accounts are skipped.
- Selecting a notification opens that applicant's details. The rules are in `interview_notify()` (`services/tracking.php`).

## Rescheduling interviews
- **Reschedule** appears in the Calendar's interview pop-up and in the Interview card of the applicant details pop-up (older applications without a date get **Set a date**). It opens one window with the current details filled in: new date and time, length, how it is held, place or link, interviewer, and an optional reason.
- Saving (`api/interviews.php`) uses the same checks as booking (a future time, and no interviewer booked twice at once), refuses a save that changes nothing, keeps the application at Scheduled for Interview, and records "Interview moved from … to …" (with the reason) in the status history and the audit log.
- The interviewer is notified ("Interview changed"); if it goes to someone else, the new interviewer gets "Interview assigned to you" and the previous one "Interview reassigned".
- Shared pieces: `components/reschedule-modal.php` and `scripts/reschedule.js`. No database changes.

## Applicant tracking, filters, owners and feedback

**Check my application (careers page).** The "Check my application" button opens the applicant's application with their secret key and shows four steps: Application received, Reviewed, Interview (with the date, time and place once booked) and Decision. Internal notes and who changed what are never shown. For `SECRET_KEY_DAYS` days the key also lets them change their details, as before; after that the check still works but is read-only. (`services/tracking.php` → `applicant_progress()`, `api/help.php`, `scripts/help.js`.)

**Careers page extras.** Each role can be shared (the device's own share sheet where available, copy link, Facebook, LinkedIn, email) and lists up to three other roles, same department first. The apply form is split into three numbered parts that tick off as they are completed, and the screen after applying explains what happens next.

**Search and filters (Applications).** Search now also covers phone numbers (digits only, so dashes do not matter), notes, and `#ID`. "More filters" holds role, where it came from, owner, an "applied between" date range and rows per page; each active filter shows as a pill that can be removed on its own.

**Owners.** Run `connection/assignments_update.sql` once. Each application can then have an owner (the recruiter following it up): set it in the Edit window, with "Assign to" in the bulk bar, or "Assign to me" in a row's menu. "My applications" shows your own. A new owner gets a bell notification (`application_assigned`). Until the script is run these controls are hidden. (`services/owners.php`.)

**Applications list.** Each row now has Edit plus a "⋯" menu (view details, preview or download CV, assign to me, move to Recycle bin). Status chips scroll sideways on phones. Empty results offer "Clear all filters", or "New application" when there are none yet.

**Loading and feedback.** After an action, the message appears in the bottom corner. Success messages close by themselves; warnings and errors stay until closed. Buttons say what they are doing ("Saving…", "Moving…"), and a thin bar at the top shows while the next page loads. Unknown addresses show a friendly "page not found" page (`.htaccess` → `error.php`; needs mod_rewrite, which XAMPP has on), and an unexpected error or a database outage shows a friendly page instead of a PHP error (`components/error-page.php`). "No access" messages now say which role a page needs.

## Archive (nothing is ever erased)

"Delete" on applications, users, roles and staff notes now only **archives** the item: it gets `deleted_at` and `deleted_by`, disappears from the normal lists, and stays in the database for good, with its CV, documents, status history and notes. The Recycle Bin page is now the **Archive** page (HR Manager and above), where items can be restored at any time. There is no "delete for good", no "empty", and no automatic clean-up after 30 days any more (`RECYCLE_DAYS` is no longer used).

Run `connection/archive_update.sql` once. It lets staff notes be archived (until then, removing a note is switched off so none is erased) and adds a safety lock to the main tables: a `DELETE` on them, even typed by hand in SSMS, stops with a message and removes nothing. The script explains how an administrator can switch a lock off for a deliberate erase, such as a data-privacy request.

## Stored secret keys and the Admin role

The **HR Director** role is now called **Admin** (the stored value is still `admin`, so nothing changes for existing accounts).

Run `connection/secret_keys_update.sql` once. From then on, each new application keeps its secret key **encrypted** in `secret_key_enc` (AES-256-GCM, with `SECRET_ENC_KEY` from `connection/config.php`; keep that value private and never change it, or stored keys can no longer be read). Only the Admin sees a **Show key** button in the applicant's details; each look-up is written to the audit log. Older applications only ever stored a one-way hash, so their keys cannot be recovered: the Admin can **Issue a new key** instead (the old key stops working and the 7-day change window starts again).

## Interview emails to applicants (Gmail)

The system emails applicants when their interview is **booked**, **moved** or **cancelled** (from the Edit window, the bulk status change, and the Calendar's Reschedule and Cancel). It sends through Gmail / Google Workspace with PHPMailer 6.9.3 (bundled in `lib/PHPMailer`, LGPL licence). Each email is written to `dbo.apptrack_email_log` (sent, failed, or logged only in test mode). Staff notes and reasons are never included. A failed email never stops the change; the person sees a warning to contact the applicant themselves.

**Set up:** open `connection/mail_config.php` and follow the steps at the top: create a Gmail **App Password** (needs 2-Step Verification), fill in `MAIL_USER`, `MAIL_PASS` and `MAIL_FROM`, then set `MAIL_ENABLED = true`. Keep `MAIL_TEST_MODE = true` while testing (emails are only logged), then set it to `false`. That file is in `.gitignore`, so the password never goes to GitHub.

## Applicants can withdraw their application

Run `connection/withdraw_update.sql` once in SSMS (adds `withdrawn_at`, the **Withdrawn** status, lets withdrawn applicants apply again, and the `application_withdrawn` bell notification). Until then nothing changes and the option stays hidden.

- **Careers page:** in *Check my application*, after entering their secret key, the applicant sees **Withdraw my application**. They can pick a reason (optional) and must confirm. It works even after the key has expired for editing. A Rejected or already withdrawn application cannot be withdrawn.
- **What happens:** the status becomes Withdrawn (`api/withdraw.php`), a booked interview is cancelled and the interviewer is told, the status history keeps the reason, HR and the application's owner get a bell notification, the audit log records it, and the applicant gets a confirmation email when email is on. Their details can no longer be changed.
- **Staff side:** Withdrawn has its own grey colour, filter chip, badge and dashboard tile. Staff can also set Withdrawn themselves (for an applicant who phones or emails) from any open status, and move it back to Reviewed.
- Rules live in `services/tracking.php` (`STATUS_FLOW`, `WITHDRAW_REASONS`, `withdraw_ready()`).

## December 2026 update: layout, speed and everyday tools

**Layout**
- Staff pages use a **sidebar** (Overview, Recruiting, Administration) instead of a menu across the top, with live counts (Pending applications, interviews today) and *Collapse menu* (icons only, remembered per computer). On phones it slides in from the ☰ button, and the top bar shows only the logo. Built in `components/header.php`; styles in `styles/style.css` (search "Staff sidebar").
- The top bar shows a breadcrumb (*Recruiting › Applications*; the section links to its first page), the clock, the bell and the account menu.
- Pages beside the sidebar use the full width; lists switch to stacked cards based on the list's own width (CSS container queries), so they also fit beside the sidebar and on tablets.
- Moving between pages cross-fades instead of blanking the screen (`@view-transition`), and the slide-in animations only play on the first page of a visit.
- Staff viewing the careers page while signed in see it as applicants do, plus *Back to dashboard*.

**Applications**
- **Walk-in** badge for applications entered by staff, with the role of the person who entered them (hover for the name); **Web** for the careers page.
- **Details side panel**: the applicant's details slide in from the right; ↑ / ↓ (buttons or keys) move through the list. `scripts/applicant-details.js`.
- **Change status from the list**: each status badge opens a menu of the allowed next statuses (`STATUS_FLOW`, decision permissions). Saved through `bulk_status` with `quiet=1`, and the row updates in place. *Scheduled for Interview* opens the Edit window.
- **Undo after archiving**: the message after archiving has *Undo* (12 seconds), which calls `action=undo_delete`. It only restores what this person archived in their last archive action, within 2 minutes.
- Previous / Next / Go update the list without reloading, and grey placeholder rows show while it loads.
- New quick view *Interviews with no result yet* (`?iv=past`).

**Dashboard and Calendar**
- **Needs your attention** card: Pending for more than 3 days, interviews passed with no result, open applications with no owner, each linking to the matching list.
- **Week view** on the Calendar (`?view=week&week=YYYY-MM-DD`), with overlapping interviews side by side and a current-time line.
- **Drag to reschedule** (mouse): dropping an interview on a new day or time opens the Reschedule window with that time filled in, so the usual checks, notifications and emails still apply (`window.openReschedule` in `scripts/reschedule.js`).

**Consistency and accessibility**
- One date style everywhere: `fmt_date()`, `fmt_datetime()`, `fmt_time()` in `services/helpers.php` ("4 Dec 2026, 9:55 AM"); the same in `scripts/applicant-details.js`.
- Accessibility pass (WCAG 2.1 AA): the keyboard focus ring uses a darker accent in light mode (it was 1.7:1, now about 5:1); yellow, orange and cyan badge text now reaches 4.5:1; confirmations inside the details panel replace the browser's own pop-up boxes.

**Deployment notes (IIS)**
- `web.config`: `httpErrors existingResponse="PassThrough"` so PHP's messages are not replaced by IIS error pages.
- On IIS, refused requests are answered as HTTP 200 with `ok:false` (real code in the `X-App-Status` header), and PHP warnings go to a log file (`apptrack-php-errors.log` in the system temp folder), never into a reply.

## Unused tables
`tags`, `application_tags` and `scorecards` were created for planned features (tags on applications, interview ratings) and are not used. `connection/drop_unused_tables.sql` removes them, but only if they are empty and nothing else points to them. Running it is optional.

`email_templates` **is** used: an active row there replaces the built-in wording of that email (`services/email_templates.php`), so it is kept.

## Notifications for the person in charge
Run `connection/notifications_more_update.sql` once (adds 5 notification kinds). Nobody is ever notified about their own change.
- **In charge changes** (`owner_notify()` in `services/owners.php`, and bulk *Assign to…*): the new person in charge ("Maria put you in charge of …"), the person taken off (`application_unassigned`), and HR (`assignment_changed`). Bulk changes send one message per person.
- **Applications you are in charge of** (`notify_in_charge()` in `services/notifications.php`): status changed by someone else (`status_changed`, one combined message for bulk changes), interview booked / moved / reassigned / cancelled (`interview_update`, skipped when you are the interviewer, who is told already), new note (`note_added`), applicant changed details or withdrew.
- **Bell**: tabs (All, Unread, In charge, Interviews, Updates), day headings (Today, Yesterday, date), the last 30 notifications, icon colour per kind.

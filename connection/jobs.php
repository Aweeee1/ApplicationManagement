<?php
// Roles for the careers page, the application forms and the Jobs admin page.
//
// The roles live in the apptrack_jobs table. Administrators manage them on the Jobs page (pages/jobs.php).
// Until that table exists and holds at least one role (for example, before connection/jobs_upgrade.sql has been
// run), the original built-in list at the bottom of this file is used, so the careers page never goes blank.
require_once __DIR__ . '/db.php';

const JOB_TYPES    = ['Full-time', 'Part-time', 'Contract', 'Internship'];
const JOB_STATUSES = ['draft', 'open', 'closed'];

// A role is public while its status is "open" and its closing date (if it has one) has not passed.
const JOB_OPEN_SQL = "[status] = 'open' AND (closes_at IS NULL OR closes_at > SYSDATETIME())";

// ---------------------------------------------------------------- what exists in the database
function jobs_table_exists(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (int)db()->query("SELECT CASE WHEN OBJECT_ID('dbo.apptrack_jobs', 'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}
// True once the jobs table holds at least one role. Before that, the built-in list below is used.
function jobs_in_db(): bool {
    static $has = null;
    if ($has === null) {
        try { $has = jobs_table_exists() && (int)db()->query('SELECT COUNT(*) FROM dbo.apptrack_jobs')->fetchColumn() > 0; }
        catch (Throwable $e) { $has = false; }
    }
    return $has;
}
// True once apptrack_jobs has the deleted_at column (connection/jobs_soft_delete.sql). Roles are never removed from the
// database: "deleting" a role only sets deleted_at, and it can be restored.
function jobs_soft_deletes(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (int)db()->query("SELECT CASE WHEN COL_LENGTH('dbo.apptrack_jobs', 'deleted_at') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}
// SQL to add to a WHERE clause so deleted roles are left out ('' until the deleted_at column exists).
function job_not_deleted_sql(string $alias = ''): string {
    return jobs_soft_deletes() ? ' AND ' . ($alias !== '' ? $alias . '.' : '') . 'deleted_at IS NULL' : '';
}
// True once apptrack_applications has the job_id column (added by connection/jobs_upgrade.sql).
function jobs_linked(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (int)db()->query("SELECT CASE WHEN COL_LENGTH('dbo.apptrack_applications', 'job_id') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// ---------------------------------------------------------------- public roles
// Open roles, newest first, in the shape the careers page uses:
// id (the slug), db_id, dept, type, title, loc, shift, days (days since posted), closes, edu, summary, about, resp[], qual[].
function jobs(): array {
    static $list = null;
    if ($list !== null) return $list;
    if (!jobs_in_db()) return $list = jobs_legacy();
    $rows = db()->query(
        'SELECT id, slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, closes_at,
                CASE WHEN COALESCE(posted_at, created_at) > SYSDATETIME() THEN 0
                     ELSE DATEDIFF(DAY, COALESCE(posted_at, created_at), SYSDATETIME()) END AS days_ago
           FROM dbo.apptrack_jobs
          WHERE ' . JOB_OPEN_SQL . job_not_deleted_sql() . '
          ORDER BY COALESCE(posted_at, created_at) DESC, id ASC'
    )->fetchAll();
    $list = [];
    foreach ($rows as $r) {
        $list[] = [
            'id'     => $r['slug'],
            'db_id'  => (int)$r['id'],
            'dept'   => (string)$r['department'],
            'type'   => (string)$r['employment_type'],
            'title'  => (string)$r['title'],
            'loc'    => (string)$r['location'],
            'shift'  => (string)$r['shift'],
            'days'   => (int)$r['days_ago'],
            'closes' => !empty($r['closes_at']) ? date('j M Y', strtotime((string)$r['closes_at'])) : '',
            'edu'    => (string)$r['education'],
            'summary' => (string)$r['summary'],
            'about'  => (string)$r['about'],
            'resp'   => job_json_list($r['responsibilities']),
            'qual'   => job_json_list($r['qualifications']),
        ];
    }
    return $list;
}
function job_titles(): array { return array_values(array_unique(array_column(jobs(), 'title'))); }
function job_titles_by_dept(): array {
    $out = [];
    foreach (jobs() as $j) $out[$j['dept'] ?: 'Open roles'][] = $j['title'];
    return $out;
}

// ---------------------------------------------------------------- linking applications to roles
// Saves which role an application is for (apptrack_applications.job_id). Does nothing until that column exists,
// and never stops an application from being saved.
function job_link_application(int $applicationId, string $position): void {
    if (!jobs_linked() || !jobs_table_exists()) return;
    try {
        $st = db()->prepare('SELECT TOP 1 id FROM dbo.apptrack_jobs WHERE title = ?' . job_not_deleted_sql() . " ORDER BY CASE WHEN [status] = 'open' THEN 0 ELSE 1 END, id");
        $st->execute([$position]);
        $jid = $st->fetchColumn();
        db()->prepare('UPDATE dbo.apptrack_applications SET job_id = ? WHERE id = ?')->execute([$jid === false ? null : (int)$jid, $applicationId]);
    } catch (Throwable $e) {
        error_log('job_link_application: ' . $e->getMessage());
        if (db()->inTransaction()) throw $e;   // inside a transaction: undo the whole change rather than leave the role link wrong
    }
}
// How many applications belong to a role (by link, or by title for records saved before the link existed).
function job_application_count(PDO $pdo, array $job): int {
    require_once __DIR__ . '/../services/recycle.php';
    if (jobs_linked()) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_applications WHERE (job_id = ? OR (job_id IS NULL AND position = ?))' . rb_and('application'));
        $st->execute([(int)$job['id'], $job['title']]);
    } else {
        $st = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_applications WHERE position = ?' . rb_and('application'));
        $st->execute([$job['title']]);
    }
    return (int)$st->fetchColumn();
}

// ---------------------------------------------------------------- helpers for the Jobs page
// "AC Technician" -> "ac-technician". Used in links such as index.php#job-ac-technician.
function job_slugify(string $s): string {
    $s = mb_strtolower(trim($s));
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false && $t !== '') $s = $t;
    }
    $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    $s = trim(mb_substr($s, 0, 70), '-');
    return $s !== '' ? $s : 'role';
}
// Returns $base, or $base-2, $base-3 ... until no other role uses it.
function job_unique_slug(PDO $pdo, string $base, int $exceptId = 0): string {
    $slug = $base;
    $n = 2;
    while (true) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE slug = ? AND id <> ?');
        $st->execute([$slug, $exceptId]);
        if ((int)$st->fetchColumn() === 0) return $slug;
        $slug = $base . '-' . $n++;
    }
}
// The JSON list stored in responsibilities / qualifications -> a plain PHP list of strings.
function job_json_list($json): array {
    $a = json_decode((string)$json, true);
    if (!is_array($a)) return [];
    $a = array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', $a);
    return array_values(array_filter($a, fn($s) => $s !== ''));
}
// One item per line (as typed in the form) -> [list of strings, error message or null].
function job_parse_lines(string $text, string $label): array {
    $items = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim((string)preg_replace('/^[\-\*\x{2022}\x{25E6}]\s+/u', '', trim($line)));   // drops a leading "- " or bullet
        $line = trim((string)preg_replace('/\s+/u', ' ', $line));
        if ($line === '') continue;
        if (mb_strlen($line) > 300) return [[], "Each line in $label must be 300 characters or fewer."];
        $items[] = $line;
    }
    if (count($items) > 30) return [[], "Please list no more than 30 items in $label."];
    return [$items, null];
}

// ---------------------------------------------------------------- built-in starter list
// Used only while the jobs table does not exist or is empty. Once roles are saved in the database, edit them on the
// Jobs page instead; this list is no longer read.
// 'days' = how many days ago it was posted. The Quality Control and Supply Chain roles are placeholders.
function jobs_legacy(): array {
    $loc = 'Clark Freeport Zone, Pampanga';
    return [
        ['id' => 'ac-technician', 'dept' => 'Engineering', 'type' => 'Full-time', 'title' => 'AC Technician', 'loc' => 'Clark', 'shift' => 'Day shift', 'days' => 7,
         'edu' => 'Preferably High School or Vocational School graduate',
         'summary' => 'We are seeking a reliable and safety-oriented ACU Technician to join our Engineering team in Clark. In this role, you will handle the routine maintenance, cleaning, assessment, and electrical troubleshooting of our Air-Conditioning and Air-Handling Units (ACU/AHU).',
         'about' => 'Reporting directly to the Engineering Manager, the ACU Technician ensures all cooling and air-handling systems operate efficiently and safely within our manufacturing facility. You will execute preventive maintenance SOPs, perform proper nitrogen handling and purging, conduct basic electrical troubleshooting, and immediately escalate any food safety or product integrity concerns.',
         'resp' => ['Perform preventive and corrective maintenance on Air-Conditioning Units (ACU) and Air-Handling Units (AHU).', 'Conduct thorough unit cleaning and regular equipment assessments.', 'Perform equipment and basic electrical troubleshooting.', 'Report any food and workplace safety issues promptly to higher management.', 'Perform other related duties as may be assigned from time to time.'],
         'qual' => ['Preferably a High School or Vocational School graduate.', 'At least 1 year of hands-on experience in a manufacturing industry.', 'Preferably holds a relevant TESDA certification.', 'Completed Food Safety Training (or willing to undergo training).', 'Familiar with ACU/AHU maintenance SOPs and proper nitrogen handling/purging.', 'Adaptable, safety-oriented, accountable, and able to handle complex tasks positively.']],
        ['id' => 'ac-tech-supervisor', 'dept' => 'Engineering', 'type' => 'Full-time', 'title' => 'AC-Tech Supervisor', 'loc' => $loc, 'shift' => 'Day shift', 'days' => 7,
         'summary' => 'We are seeking an experienced AC-Tech Supervisor to lead our Engineering air-conditioning team in Clark Freeport Zone. You will oversee HVAC system maintenance, troubleshoot technical issues using schematic diagrams, and supervise shift operations to ensure uninterrupted facility climate control.',
         'about' => 'You will lead a team of technicians and keep every cooling and air-handling system running safely, on schedule and within food-safety requirements.',
         'resp' => ['Plan and supervise preventive and corrective HVAC maintenance.', 'Troubleshoot faults using schematic diagrams.', 'Schedule and coach technicians on each shift.', 'Keep maintenance records and report to the Engineering Manager.'],
         'qual' => ['Technical or engineering background with HVAC experience.', 'At least 3 years in a manufacturing environment, including some supervisory work.', 'Able to read electrical and refrigeration schematics.']],
        ['id' => 'engineering-helper', 'dept' => 'Engineering', 'type' => 'Contract', 'title' => 'Engineering Helper', 'loc' => $loc, 'shift' => 'Day shift', 'days' => 7,
         'summary' => 'We are seeking a reliable Engineering Helper on a 1-month contract for a ceiling replacement project in Clark Freeport Zone, assisting with masonry, material handling, and general construction tasks.',
         'about' => 'A one-month contract role supporting our engineers on a ceiling replacement project inside the facility.',
         'resp' => ['Assist with masonry and general construction tasks.', 'Move and organise materials and tools.', 'Follow site safety and food-safety rules at all times.'],
         'qual' => ['Physically fit and able to follow instructions carefully.', 'Previous construction or maintenance helper experience is an advantage.']],
        ['id' => 'facilities-supervisor', 'dept' => 'Engineering', 'type' => 'Full-time', 'title' => 'Facilities Supervisor – Mechanical Eng’r.', 'loc' => $loc, 'shift' => 'Day shift', 'days' => 7,
         'summary' => 'We are seeking a licensed Facilities Supervisor – Mechanical Engineer to lead daily facility operations and preventive maintenance at our Clark Freeport Zone manufacturing site. You will oversee MEPF, HVAC, refrigeration, and building systems while supervising the team.',
         'about' => 'You will be responsible for the day-to-day condition of the plant: mechanical, electrical, plumbing and fire-protection systems, plus the people who maintain them.',
         'resp' => ['Lead daily facility operations and maintenance schedules.', 'Oversee MEPF, HVAC and refrigeration systems.', 'Supervise technicians and contractors.', 'Support audits and keep safety records up to date.'],
         'qual' => ['Licensed Mechanical Engineer.', 'At least 3 years of facilities or plant maintenance experience.', 'Strong leadership and communication skills.']],
        ['id' => 'qc-inspector', 'dept' => 'Quality Control', 'type' => 'Full-time', 'title' => 'QC Inspector', 'loc' => 'Clark', 'shift' => 'Day shift', 'days' => 14,
         'summary' => 'Placeholder role: inspect incoming materials and finished products against our quality standards, record results and flag anything that does not meet specification.',
         'about' => 'Placeholder text. Describe the role, who it reports to and what a typical day looks like.',
         'resp' => ['Inspect materials and products against specification.', 'Record results accurately.', 'Report non-conformities immediately.'],
         'qual' => ['Attention to detail.', 'Food safety training (or willing to undergo it).']],
        ['id' => 'qa-analyst', 'dept' => 'Quality Control', 'type' => 'Full-time', 'title' => 'Quality Assurance Analyst', 'loc' => 'Clark', 'shift' => 'Day shift', 'days' => 21,
         'summary' => 'Placeholder role: keep our quality documents, audits and corrective actions in order, and help the team meet food-safety standards.',
         'about' => 'Placeholder text. Describe the role, who it reports to and what a typical day looks like.',
         'resp' => ['Maintain quality documents and records.', 'Support internal and external audits.', 'Track corrective actions to completion.'],
         'qual' => ['Degree in food technology, chemistry or a related field.', 'Good written communication.']],
        ['id' => 'supply-chain-planner', 'dept' => 'Supply Chain', 'type' => 'Full-time', 'title' => 'Supply Chain Planner', 'loc' => 'Clark', 'shift' => 'Day shift', 'days' => 30,
         'summary' => 'Placeholder role: plan purchasing, stock levels and deliveries so production never waits for materials.',
         'about' => 'Placeholder text. Describe the role, who it reports to and what a typical day looks like.',
         'resp' => ['Plan purchases and stock levels.', 'Coordinate with suppliers and production.', 'Report on stock and delivery performance.'],
         'qual' => ['Experience in planning, purchasing or inventory.', 'Comfortable with spreadsheets.']],
    ];
}

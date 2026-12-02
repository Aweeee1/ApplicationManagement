/* ===========================================================================
   La Rose Noire - SQL Server upgrade script
   Database : LRNPH_OJT
   Run in SSMS / Azure Data Studio, connected to LRNPH_OJT.
   Safe to run more than once: everything is guarded with IF / NOT EXISTS.
   Requires SQL Server 2016+ (uses ISJSON).

   NEW TABLES
     1. apptrack_jobs               open roles, replaces connection/jobs.php
     2. apptrack_status_history     every status change, who and when
     3. apptrack_notes              staff comment thread per application
     4. apptrack_documents          CVs and other files (with history)
     5. apptrack_interviews         interview scheduling
     6. apptrack_scorecards         reviewer ratings
     7. apptrack_tags               tag list
     8. apptrack_application_tags   tags on applications
     9. apptrack_email_templates    editable email wording
    10. apptrack_email_log          outgoing email queue / log

   CHANGES TO EXISTING TABLES
     apptrack_applications : job_id, assigned_to, applicant_message,
                             rejection_reason, deleted_at, row_ver,
                             email index, unique secret_hash index
     apptrack_audit_logs   : entity_type, entity_id, wider details

   Convention note: columns that point at a user (changed_by, author_id ...)
   have NO foreign key on purpose, same as created_by and audit_logs.user_id
   today. A name snapshot is stored beside each one, so history survives a
   deleted user and api/users.php can still delete users without FK errors.
   =========================================================================== */

USE LRNPH_OJT;
GO

/* ====================================================================
   PART 1 - NEW TABLES
   ==================================================================== */

/* ---------------------------------------------------------------- 1. jobs */
IF OBJECT_ID('dbo.apptrack_jobs', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_jobs (
        id               INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_jobs PRIMARY KEY,
        slug             NVARCHAR(80)   NOT NULL,                 -- used in links, e.g. "ac-technician"
        title            NVARCHAR(120)  NOT NULL,
        department       NVARCHAR(80)   NOT NULL CONSTRAINT DF_apptrack_jobs_dept DEFAULT 'General',
        employment_type  NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_jobs_type DEFAULT 'Full-time',
        location         NVARCHAR(120)  NULL,
        shift            NVARCHAR(40)   NULL,
        education        NVARCHAR(200)  NULL,
        summary          NVARCHAR(1000) NULL,
        about            NVARCHAR(MAX)  NULL,
        responsibilities NVARCHAR(MAX)  NULL,                    -- JSON array of strings
        qualifications   NVARCHAR(MAX)  NULL,                    -- JSON array of strings
        [status]         NVARCHAR(10)   NOT NULL CONSTRAINT DF_apptrack_jobs_status DEFAULT 'draft',
        posted_at        DATETIME2(0)   NULL,                    -- set when the role is opened; drives "posted X days ago"
        closes_at        DATETIME2(0)   NULL,                    -- optional auto-close date
        created_by       INT            NULL,
        created_at       DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_jobs_created DEFAULT SYSDATETIME(),
        updated_at       DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_jobs_updated DEFAULT SYSDATETIME(),
        CONSTRAINT UQ_apptrack_jobs_slug   UNIQUE (slug),
        CONSTRAINT CK_apptrack_jobs_status CHECK ([status] IN ('draft', 'open', 'closed')),
        CONSTRAINT CK_apptrack_jobs_type   CHECK (employment_type IN ('Full-time', 'Part-time', 'Contract', 'Internship')),
        CONSTRAINT CK_apptrack_jobs_resp   CHECK (responsibilities IS NULL OR ISJSON(responsibilities) = 1),
        CONSTRAINT CK_apptrack_jobs_qual   CHECK (qualifications   IS NULL OR ISJSON(qualifications)   = 1)
    );
    CREATE INDEX IX_apptrack_jobs_status ON dbo.apptrack_jobs ([status], department);
END
GO

CREATE OR ALTER TRIGGER dbo.trg_apptrack_jobs_updated
ON dbo.apptrack_jobs
AFTER UPDATE
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE j SET updated_at = SYSDATETIME()
      FROM dbo.apptrack_jobs AS j
      JOIN inserted AS i ON i.id = j.id;
END
GO

/* ------------------------------------------------- 2. applications: new columns
   (done now because later tables and indexes depend on job_id) */
IF COL_LENGTH('dbo.apptrack_applications', 'job_id') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD job_id INT NULL;
IF COL_LENGTH('dbo.apptrack_applications', 'assigned_to') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD assigned_to INT NULL;          -- reviewer's user id (no FK, see note at top)
IF COL_LENGTH('dbo.apptrack_applications', 'applicant_message') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD applicant_message NVARCHAR(2000) NULL;   -- the applicant's own "about me"
IF COL_LENGTH('dbo.apptrack_applications', 'rejection_reason') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD rejection_reason NVARCHAR(200) NULL;
IF COL_LENGTH('dbo.apptrack_applications', 'deleted_at') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD deleted_at DATETIME2(0) NULL;  -- soft delete: NULL = active
IF COL_LENGTH('dbo.apptrack_applications', 'row_ver') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD row_ver ROWVERSION;            -- optimistic locking
GO

IF NOT EXISTS (SELECT 1 FROM sys.foreign_keys WHERE name = 'FK_apptrack_apps_job')
    ALTER TABLE dbo.apptrack_applications
        ADD CONSTRAINT FK_apptrack_apps_job FOREIGN KEY (job_id)
            REFERENCES dbo.apptrack_jobs (id);          -- NO ACTION: a role with applications cannot be deleted, only closed
GO

/* ------------------------------------------------------ 3. status_history */
IF OBJECT_ID('dbo.apptrack_status_history', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_status_history (
        id              INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_status_history PRIMARY KEY,
        application_id  INT            NOT NULL,
        from_status     NVARCHAR(20)   NULL,              -- NULL for the first entry
        to_status       NVARCHAR(20)   NOT NULL,
        changed_by      INT            NULL,              -- NULL = applicant / system
        changed_by_name NVARCHAR(120)  NOT NULL CONSTRAINT DF_apptrack_sh_by DEFAULT 'System',
        note            NVARCHAR(500)  NULL,
        changed_at      DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_sh_at DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_sh_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE
    );
    CREATE INDEX IX_apptrack_sh_app ON dbo.apptrack_status_history (application_id, changed_at, id);
    CREATE INDEX IX_apptrack_sh_to  ON dbo.apptrack_status_history (to_status, changed_at);   -- funnel / time-in-stage reports
END
GO

/* ------------------------------------------------------------- 4. notes */
IF OBJECT_ID('dbo.apptrack_notes', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_notes (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_notes PRIMARY KEY,
        application_id INT            NOT NULL,
        author_id      INT            NULL,
        author_name    NVARCHAR(120)  NOT NULL,
        body           NVARCHAR(2000) NOT NULL,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_notes_created DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_notes_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE
    );
    CREATE INDEX IX_apptrack_notes_app ON dbo.apptrack_notes (application_id, created_at DESC);
END
GO

/* ---------------------------------------------------------- 5. documents */
IF OBJECT_ID('dbo.apptrack_documents', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_documents (
        id               INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_documents PRIMARY KEY,
        application_id   INT            NOT NULL,
        kind             NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_docs_kind DEFAULT 'cv',
        stored_name      NVARCHAR(100)  NOT NULL,          -- random name inside storage/cvs/
        original_name    NVARCHAR(150)  NOT NULL,
        mime_type        NVARCHAR(100)  NULL,
        size_bytes       INT            NULL,
        sha256           CHAR(64)       NULL,
        uploaded_by_type NVARCHAR(10)   NOT NULL CONSTRAINT DF_apptrack_docs_by DEFAULT 'applicant',
        is_current       BIT            NOT NULL CONSTRAINT DF_apptrack_docs_current DEFAULT 1,   -- 0 = replaced by a newer upload
        uploaded_at      DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_docs_at DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_docs_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE,
        CONSTRAINT CK_apptrack_docs_kind CHECK (kind IN ('cv', 'cover_letter', 'certificate', 'id', 'other')),
        CONSTRAINT CK_apptrack_docs_by   CHECK (uploaded_by_type IN ('applicant', 'staff'))
    );
    CREATE INDEX IX_apptrack_docs_app ON dbo.apptrack_documents (application_id, kind, is_current);
END
GO

/* -------------------------------------------------------- 6. interviews */
IF OBJECT_ID('dbo.apptrack_interviews', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_interviews (
        id               INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_interviews PRIMARY KEY,
        application_id   INT            NOT NULL,
        scheduled_at     DATETIME2(0)   NOT NULL,
        duration_minutes SMALLINT       NOT NULL CONSTRAINT DF_apptrack_int_dur DEFAULT 30,
        mode             NVARCHAR(12)   NOT NULL CONSTRAINT DF_apptrack_int_mode DEFAULT 'in_person',
        location_or_link NVARCHAR(300)  NULL,
        interviewer_id   INT            NULL,
        interviewer_name NVARCHAR(120)  NULL,
        [status]         NVARCHAR(12)   NOT NULL CONSTRAINT DF_apptrack_int_status DEFAULT 'scheduled',
        notes            NVARCHAR(1000) NULL,
        created_by       INT            NULL,
        created_at       DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_int_created DEFAULT SYSDATETIME(),
        updated_at       DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_int_updated DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_int_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE,
        CONSTRAINT CK_apptrack_int_mode   CHECK (mode IN ('in_person', 'phone', 'video')),
        CONSTRAINT CK_apptrack_int_status CHECK ([status] IN ('scheduled', 'completed', 'cancelled', 'no_show')),
        CONSTRAINT CK_apptrack_int_dur    CHECK (duration_minutes BETWEEN 5 AND 480)
    );
    CREATE INDEX IX_apptrack_int_when ON dbo.apptrack_interviews (scheduled_at, [status]);
    CREATE INDEX IX_apptrack_int_app  ON dbo.apptrack_interviews (application_id);
END
GO

CREATE OR ALTER TRIGGER dbo.trg_apptrack_interviews_updated
ON dbo.apptrack_interviews
AFTER UPDATE
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE t SET updated_at = SYSDATETIME()
      FROM dbo.apptrack_interviews AS t
      JOIN inserted AS i ON i.id = t.id;
END
GO

/* -------------------------------------------------------- 7. scorecards */
IF OBJECT_ID('dbo.apptrack_scorecards', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_scorecards (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_scorecards PRIMARY KEY,
        application_id INT            NOT NULL,
        reviewer_id    INT            NULL,
        reviewer_name  NVARCHAR(120)  NOT NULL,
        stage          NVARCHAR(30)   NULL,               -- e.g. 'Screening', 'Interview'
        rating         TINYINT        NOT NULL,           -- 1 (poor) to 5 (excellent)
        recommendation NVARCHAR(12)   NULL,
        comments       NVARCHAR(1000) NULL,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_score_created DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_score_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE,
        CONSTRAINT CK_apptrack_score_rating CHECK (rating BETWEEN 1 AND 5),
        CONSTRAINT CK_apptrack_score_rec    CHECK (recommendation IS NULL OR recommendation IN ('strong_yes', 'yes', 'no', 'strong_no'))
    );
    CREATE INDEX IX_apptrack_score_app ON dbo.apptrack_scorecards (application_id, created_at DESC);
END
GO

/* ----------------------------------------------------------- 8. tags */
IF OBJECT_ID('dbo.apptrack_tags', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_tags (
        id    INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_tags PRIMARY KEY,
        name  NVARCHAR(40) NOT NULL,
        color NVARCHAR(7)  NULL,                          -- e.g. #f4b6cc
        CONSTRAINT UQ_apptrack_tags_name UNIQUE (name)
    );
END
GO

IF OBJECT_ID('dbo.apptrack_application_tags', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_application_tags (
        application_id INT NOT NULL,
        tag_id         INT NOT NULL,
        CONSTRAINT PK_apptrack_application_tags PRIMARY KEY (application_id, tag_id),
        CONSTRAINT FK_apptrack_apptags_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE,
        CONSTRAINT FK_apptrack_apptags_tag FOREIGN KEY (tag_id)
            REFERENCES dbo.apptrack_tags (id) ON DELETE CASCADE
    );
    CREATE INDEX IX_apptrack_apptags_tag ON dbo.apptrack_application_tags (tag_id);
END
GO

/* ------------------------------------------------------ 9. email_templates */
IF OBJECT_ID('dbo.apptrack_email_templates', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_email_templates (
        id         INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_email_templates PRIMARY KEY,
        code       NVARCHAR(40)  NOT NULL,                -- what the code asks for, e.g. 'application_received'
        name       NVARCHAR(100) NOT NULL,
        subject    NVARCHAR(200) NOT NULL,
        body       NVARCHAR(MAX) NOT NULL,                -- placeholders: {name} {position} {secret_key} {expires} {date} {location}
        is_active  BIT           NOT NULL CONSTRAINT DF_apptrack_tpl_active DEFAULT 1,
        updated_at DATETIME2(0)  NOT NULL CONSTRAINT DF_apptrack_tpl_updated DEFAULT SYSDATETIME(),
        CONSTRAINT UQ_apptrack_tpl_code UNIQUE (code)
    );
END
GO

/* ----------------------------------------------------------- 10. email_log */
IF OBJECT_ID('dbo.apptrack_email_log', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_email_log (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_email_log PRIMARY KEY,
        application_id INT            NULL,
        to_email       NVARCHAR(150)  NOT NULL,
        template_code  NVARCHAR(40)   NULL,
        subject        NVARCHAR(200)  NOT NULL,
        body           NVARCHAR(MAX)  NULL,
        [status]       NVARCHAR(10)   NOT NULL CONSTRAINT DF_apptrack_mail_status DEFAULT 'queued',
        error          NVARCHAR(500)  NULL,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_mail_created DEFAULT SYSDATETIME(),
        sent_at        DATETIME2(0)   NULL,
        CONSTRAINT FK_apptrack_mail_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE SET NULL,    -- keep the log if the application is deleted
        CONSTRAINT CK_apptrack_mail_status CHECK ([status] IN ('queued', 'sent', 'failed'))
    );
    CREATE INDEX IX_apptrack_mail_queue ON dbo.apptrack_email_log ([status], created_at);
    CREATE INDEX IX_apptrack_mail_app   ON dbo.apptrack_email_log (application_id);
END
GO

/* ====================================================================
   PART 2 - CHANGES TO EXISTING TABLES
   ==================================================================== */

/* applications: indexes */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_email' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
    CREATE INDEX IX_apptrack_apps_email ON dbo.apptrack_applications (email);          -- duplicate detection + search
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_job' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
    CREATE INDEX IX_apptrack_apps_job ON dbo.apptrack_applications (job_id, [status]);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_assigned' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
    CREATE INDEX IX_apptrack_apps_assigned ON dbo.apptrack_applications (assigned_to) WHERE assigned_to IS NOT NULL;
GO

/* applications: secret_hash must be unique (replaces the plain index) */
IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_secret_hash' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
    DROP INDEX IX_apptrack_apps_secret_hash ON dbo.apptrack_applications;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_apptrack_apps_secret_hash' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
    CREATE UNIQUE INDEX UX_apptrack_apps_secret_hash ON dbo.apptrack_applications (secret_hash) WHERE secret_hash IS NOT NULL;
GO

/* audit_logs: link entries to the record they are about, and stop truncating details */
IF COL_LENGTH('dbo.apptrack_audit_logs', 'entity_type') IS NULL
    ALTER TABLE dbo.apptrack_audit_logs ADD entity_type NVARCHAR(30) NULL;      -- 'application', 'user', 'job' ...
IF COL_LENGTH('dbo.apptrack_audit_logs', 'entity_id') IS NULL
    ALTER TABLE dbo.apptrack_audit_logs ADD entity_id INT NULL;
GO
ALTER TABLE dbo.apptrack_audit_logs ALTER COLUMN details NVARCHAR(MAX) NULL;    -- services/audit.php still cuts at 255 until you change mb_substr there
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_audit_entity' AND object_id = OBJECT_ID('dbo.apptrack_audit_logs'))
    CREATE INDEX IX_apptrack_audit_entity  ON dbo.apptrack_audit_logs (entity_type, entity_id, id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_audit_created' AND object_id = OBJECT_ID('dbo.apptrack_audit_logs'))
    CREATE INDEX IX_apptrack_audit_created ON dbo.apptrack_audit_logs (created_at DESC);
GO

/* ====================================================================
   PART 3 - STARTER DATA AND BACKFILL OF EXISTING RECORDS
   ==================================================================== */

/* 3a. The roles currently hard-coded in connection/jobs.php.
       The three placeholder roles are created as 'draft', so they stop showing publicly.
       Long text (about / responsibilities / qualifications) is NOT copied here: paste it in
       from jobs.php, or ask for a one-time PHP import script. */
;WITH seed (slug, title, department, employment_type, days_ago, [status]) AS (
    SELECT 'ac-technician',        N'AC Technician',                  N'Engineering',     'Full-time', 7,  'open'  UNION ALL
    SELECT 'ac-tech-supervisor',   N'AC-Tech Supervisor',             N'Engineering',     'Full-time', 7,  'open'  UNION ALL
    SELECT 'engineering-helper',   N'Engineering Helper',             N'Engineering',     'Contract',  7,  'open'  UNION ALL
    SELECT 'facilities-supervisor',
           N'Facilities Supervisor ' + NCHAR(8211) + N' Mechanical Eng' + NCHAR(8217) + N'r.',
                                                                       N'Engineering',     'Full-time', 7,  'open'  UNION ALL
    SELECT 'qc-inspector',         N'QC Inspector',                   N'Quality Control', 'Full-time', 14, 'draft' UNION ALL
    SELECT 'qa-analyst',           N'Quality Assurance Analyst',      N'Quality Control', 'Full-time', 21, 'draft' UNION ALL
    SELECT 'supply-chain-planner', N'Supply Chain Planner',           N'Supply Chain',    'Full-time', 30, 'draft'
)
INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, [status], posted_at)
SELECT s.slug, s.title, s.department, s.employment_type,
       N'Clark Freeport Zone, Pampanga', N'Day shift', s.[status],
       DATEADD(DAY, -s.days_ago, SYSDATETIME())
  FROM seed AS s
 WHERE NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs j WHERE j.slug = s.slug);
GO

/* 3b. Link existing applications to a job by matching the saved title */
UPDATE a
   SET a.job_id = j.id
  FROM dbo.apptrack_applications AS a
  JOIN dbo.apptrack_jobs AS j ON j.title = a.position
 WHERE a.job_id IS NULL;
GO

/* 3c. Any old position that matches no role gets its own closed role, so nothing is orphaned */
;WITH orphan AS (
    SELECT DISTINCT a.position
      FROM dbo.apptrack_applications a
     WHERE a.job_id IS NULL AND a.position <> ''
), numbered AS (
    SELECT position, ROW_NUMBER() OVER (ORDER BY position) AS n FROM orphan
)
INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, [status])
SELECT 'legacy-' + CAST(n.n + ISNULL((SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE slug LIKE 'legacy-%'), 0) AS VARCHAR(10)),
       LEFT(n.position, 120), N'Other', 'Full-time', 'closed'
  FROM numbered n;
GO
UPDATE a
   SET a.job_id = j.id
  FROM dbo.apptrack_applications AS a
  JOIN dbo.apptrack_jobs AS j ON j.title = LEFT(a.position, 120)
 WHERE a.job_id IS NULL;
GO

/* 3d. One starting history row per application, so timelines are never empty */
INSERT INTO dbo.apptrack_status_history (application_id, from_status, to_status, changed_by_name, note, changed_at)
SELECT a.id, NULL, a.[status],
       CASE a.[source] WHEN 'public' THEN N'Applicant' ELSE N'Staff' END,
       N'Imported when status history was introduced', a.created_at
  FROM dbo.apptrack_applications a
 WHERE NOT EXISTS (SELECT 1 FROM dbo.apptrack_status_history h WHERE h.application_id = a.id);
GO

/* 3e. Copy existing CVs into the documents table (cv_file / cv_name columns are kept for now) */
INSERT INTO dbo.apptrack_documents (application_id, kind, stored_name, original_name, mime_type, uploaded_by_type, is_current, uploaded_at)
SELECT a.id, 'cv', a.cv_file, ISNULL(a.cv_name, N'resume'),
       CASE CASE WHEN CHARINDEX('.', a.cv_file) > 0 THEN LOWER(RIGHT(a.cv_file, CHARINDEX('.', REVERSE(a.cv_file)) - 1)) END
            WHEN 'pdf'  THEN 'application/pdf'
            WHEN 'doc'  THEN 'application/msword'
            WHEN 'docx' THEN 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
       END,
       CASE a.[source] WHEN 'public' THEN 'applicant' ELSE 'staff' END,
       1, a.created_at
  FROM dbo.apptrack_applications a
 WHERE a.cv_file IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM dbo.apptrack_documents d WHERE d.application_id = a.id AND d.stored_name = a.cv_file);
GO

/* 3f. For public applications, the existing "notes" text is the applicant's own message */
UPDATE dbo.apptrack_applications
   SET applicant_message = notes
 WHERE [source] = 'public' AND applicant_message IS NULL AND notes IS NOT NULL AND notes <> '';
GO

/* 3g. Starter email templates (edit the wording any time) */
INSERT INTO dbo.apptrack_email_templates (code, name, subject, body)
SELECT v.code, v.name, v.subject, v.body
  FROM (VALUES
    ('application_received', N'Application received',
     N'We received your application for {position}',
     N'Hi {name},' + CHAR(10) + CHAR(10) + N'Thank you for applying for {position} at La Rose Noire. We have your application and CV.' + CHAR(10) + CHAR(10)
     + N'Your secret key is {secret_key}. You can use it to update your application until {expires}. Please keep it safe.' + CHAR(10) + CHAR(10) + N'La Rose Noire Recruitment'),
    ('status_reviewing', N'Application under review',
     N'Your application for {position} is being reviewed',
     N'Hi {name},' + CHAR(10) + CHAR(10) + N'Our team has started reviewing your application for {position}. We will be in touch with the next step.' + CHAR(10) + CHAR(10) + N'La Rose Noire Recruitment'),
    ('interview_invite', N'Interview invitation',
     N'Interview for {position}',
     N'Hi {name},' + CHAR(10) + CHAR(10) + N'We would like to invite you to an interview for {position} on {date} at {location}.' + CHAR(10)
     + N'Please reply to confirm that you can attend.' + CHAR(10) + CHAR(10) + N'La Rose Noire Recruitment'),
    ('application_approved', N'Application approved',
     N'Good news about your application for {position}',
     N'Hi {name},' + CHAR(10) + CHAR(10) + N'Congratulations! Your application for {position} has been approved. Our team will contact you with the next steps.' + CHAR(10) + CHAR(10) + N'La Rose Noire Recruitment'),
    ('application_rejected', N'Application not successful',
     N'Update on your application for {position}',
     N'Hi {name},' + CHAR(10) + CHAR(10) + N'Thank you for your interest in {position}. After careful review we will not be moving forward with your application at this time. We wish you the best.' + CHAR(10) + CHAR(10) + N'La Rose Noire Recruitment')
  ) AS v (code, name, subject, body)
 WHERE NOT EXISTS (SELECT 1 FROM dbo.apptrack_email_templates t WHERE t.code = v.code);
GO

/* ====================================================================
   OPTIONAL - run later, once you have checked the data
   ==================================================================== */

/* Make status a checked column, like users already is. First make sure nothing breaks:
     SELECT DISTINCT [status] FROM dbo.apptrack_applications;   -- must only show the 5 statuses below
   Then:
     ALTER TABLE dbo.apptrack_applications
         ADD CONSTRAINT CK_apptrack_apps_status
         CHECK ([status] IN ('Pending', 'Reviewing', 'Interview', 'Approved', 'Rejected'));
*/

/* Quick check: should list 10 new tables plus the 5 original ones (15 rows) */
SELECT name FROM sys.tables WHERE name LIKE 'apptrack[_]%' ORDER BY name;
GO
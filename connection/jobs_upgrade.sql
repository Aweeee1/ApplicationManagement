/* ===========================================================================
   La Rose Noire - Jobs feature: database setup
   Database : LRNPH_OJT
   Run ONCE in SSMS (connected to LRNPH_OJT). Safe to run again.

   What it does
     1. Creates apptrack_jobs if it does not exist yet (skipped if you already created it).
     2. Adds apptrack_applications.job_id (the link from an application to its role).
     3. Imports the roles that used to live in connection/jobs.php (full text included).
        The three placeholder roles (QC Inspector, Quality Assurance Analyst, Supply Chain
        Planner) are imported as DRAFT so they do not show on the public page.
     4. Links the existing applications to their roles by title. Any old position that matches
        no role gets its own CLOSED role so nothing is left unlinked.

   Save this file as UTF-8 (it is) and open it in SSMS with that encoding.
   =========================================================================== */

USE LRNPH_OJT;
GO

/* 1. apptrack_jobs ---------------------------------------------------------- */
IF OBJECT_ID('dbo.apptrack_jobs', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_jobs (
        id               INT IDENTITY(1,1) NOT NULL CONSTRAINT pk_apptrack_jobs PRIMARY KEY,
        slug             NVARCHAR(80)   NOT NULL,
        title            NVARCHAR(120)  NOT NULL,
        department       NVARCHAR(80)   NOT NULL CONSTRAINT df_apptrack_jobs_department DEFAULT 'General',
        employment_type  NVARCHAR(20)   NOT NULL CONSTRAINT df_apptrack_jobs_employment_type DEFAULT 'Full-time',
        location         NVARCHAR(120)  NULL,
        shift            NVARCHAR(40)   NULL,
        education        NVARCHAR(200)  NULL,
        summary          NVARCHAR(1000) NULL,
        about            NVARCHAR(MAX)  NULL,
        responsibilities NVARCHAR(MAX)  NULL,
        qualifications   NVARCHAR(MAX)  NULL,
        [status]         NVARCHAR(10)   NOT NULL CONSTRAINT df_apptrack_jobs_status DEFAULT 'draft',
        posted_at        DATETIME2(0)   NULL,
        closes_at        DATETIME2(0)   NULL,
        created_by       INT            NULL,
        created_at       DATETIME2(0)   NOT NULL CONSTRAINT df_apptrack_jobs_created_at DEFAULT SYSDATETIME(),
        updated_at       DATETIME2(0)   NOT NULL CONSTRAINT df_apptrack_jobs_updated_at DEFAULT SYSDATETIME(),
        CONSTRAINT uq_apptrack_jobs_slug UNIQUE (slug),
        CONSTRAINT ck_apptrack_jobs_status CHECK ([status] IN ('draft', 'open', 'closed')),
        CONSTRAINT ck_apptrack_jobs_employment_type CHECK (employment_type IN ('Full-time', 'Part-time', 'Contract', 'Internship')),
        CONSTRAINT ck_apptrack_jobs_responsibilities CHECK (responsibilities IS NULL OR ISJSON(responsibilities) = 1),
        CONSTRAINT ck_apptrack_jobs_qualifications CHECK (qualifications IS NULL OR ISJSON(qualifications) = 1)
    );
    CREATE INDEX ix_apptrack_jobs_status ON dbo.apptrack_jobs ([status], department);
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

/* 1b. Soft delete: roles are never removed, only hidden (see connection/jobs_soft_delete.sql) ------ */
IF COL_LENGTH('dbo.apptrack_jobs', 'deleted_at') IS NULL
    ALTER TABLE dbo.apptrack_jobs ADD deleted_at DATETIME2(0) NULL;
IF COL_LENGTH('dbo.apptrack_jobs', 'deleted_by') IS NULL
    ALTER TABLE dbo.apptrack_jobs ADD deleted_by INT NULL;
GO

/* 2. Link applications to roles ------------------------------------------- */
IF COL_LENGTH('dbo.apptrack_applications', 'job_id') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD job_id INT NULL;
GO

IF NOT EXISTS (SELECT 1 FROM sys.foreign_keys
                WHERE parent_object_id = OBJECT_ID('dbo.apptrack_applications')
                  AND referenced_object_id = OBJECT_ID('dbo.apptrack_jobs'))
    ALTER TABLE dbo.apptrack_applications
        ADD CONSTRAINT fk_apptrack_applications_job FOREIGN KEY (job_id) REFERENCES dbo.apptrack_jobs (id);
        -- no cascade: a role that has applications cannot be deleted, only closed
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.apptrack_applications')
                  AND name IN ('ix_apptrack_applications_job', 'IX_apptrack_apps_job'))
    CREATE INDEX ix_apptrack_applications_job ON dbo.apptrack_applications (job_id, [status]);
GO

/* 3. Import the current roles ---------------------------------------------- */
IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'ac-technician')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'ac-technician', N'AC Technician', N'Engineering', N'Full-time', N'Clark', N'Day shift', N'Preferably High School or Vocational School graduate',
            N'We are seeking a reliable and safety-oriented ACU Technician to join our Engineering team in Clark. In this role, you will handle the routine maintenance, cleaning, assessment, and electrical troubleshooting of our Air-Conditioning and Air-Handling Units (ACU/AHU).',
            N'Reporting directly to the Engineering Manager, the ACU Technician ensures all cooling and air-handling systems operate efficiently and safely within our manufacturing facility. You will execute preventive maintenance SOPs, perform proper nitrogen handling and purging, conduct basic electrical troubleshooting, and immediately escalate any food safety or product integrity concerns.',
            N'["Perform preventive and corrective maintenance on Air-Conditioning Units (ACU) and Air-Handling Units (AHU).", "Conduct thorough unit cleaning and regular equipment assessments.", "Perform equipment and basic electrical troubleshooting.", "Report any food and workplace safety issues promptly to higher management.", "Perform other related duties as may be assigned from time to time."]',
            N'["Preferably a High School or Vocational School graduate.", "At least 1 year of hands-on experience in a manufacturing industry.", "Preferably holds a relevant TESDA certification.", "Completed Food Safety Training (or willing to undergo training).", "Familiar with ACU/AHU maintenance SOPs and proper nitrogen handling/purging.", "Adaptable, safety-oriented, accountable, and able to handle complex tasks positively."]',
            'open', DATEADD(DAY, -7, SYSDATETIME()));

IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'ac-tech-supervisor')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'ac-tech-supervisor', N'AC-Tech Supervisor', N'Engineering', N'Full-time', N'Clark Freeport Zone, Pampanga', N'Day shift', NULL,
            N'We are seeking an experienced AC-Tech Supervisor to lead our Engineering air-conditioning team in Clark Freeport Zone. You will oversee HVAC system maintenance, troubleshoot technical issues using schematic diagrams, and supervise shift operations to ensure uninterrupted facility climate control.',
            N'You will lead a team of technicians and keep every cooling and air-handling system running safely, on schedule and within food-safety requirements.',
            N'["Plan and supervise preventive and corrective HVAC maintenance.", "Troubleshoot faults using schematic diagrams.", "Schedule and coach technicians on each shift.", "Keep maintenance records and report to the Engineering Manager."]',
            N'["Technical or engineering background with HVAC experience.", "At least 3 years in a manufacturing environment, including some supervisory work.", "Able to read electrical and refrigeration schematics."]',
            'open', DATEADD(DAY, -7, SYSDATETIME()));

IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'engineering-helper')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'engineering-helper', N'Engineering Helper', N'Engineering', N'Contract', N'Clark Freeport Zone, Pampanga', N'Day shift', NULL,
            N'We are seeking a reliable Engineering Helper on a 1-month contract for a ceiling replacement project in Clark Freeport Zone, assisting with masonry, material handling, and general construction tasks.',
            N'A one-month contract role supporting our engineers on a ceiling replacement project inside the facility.',
            N'["Assist with masonry and general construction tasks.", "Move and organise materials and tools.", "Follow site safety and food-safety rules at all times."]',
            N'["Physically fit and able to follow instructions carefully.", "Previous construction or maintenance helper experience is an advantage."]',
            'open', DATEADD(DAY, -7, SYSDATETIME()));

IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'facilities-supervisor')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'facilities-supervisor', N'Facilities Supervisor – Mechanical Eng’r.', N'Engineering', N'Full-time', N'Clark Freeport Zone, Pampanga', N'Day shift', NULL,
            N'We are seeking a licensed Facilities Supervisor – Mechanical Engineer to lead daily facility operations and preventive maintenance at our Clark Freeport Zone manufacturing site. You will oversee MEPF, HVAC, refrigeration, and building systems while supervising the team.',
            N'You will be responsible for the day-to-day condition of the plant: mechanical, electrical, plumbing and fire-protection systems, plus the people who maintain them.',
            N'["Lead daily facility operations and maintenance schedules.", "Oversee MEPF, HVAC and refrigeration systems.", "Supervise technicians and contractors.", "Support audits and keep safety records up to date."]',
            N'["Licensed Mechanical Engineer.", "At least 3 years of facilities or plant maintenance experience.", "Strong leadership and communication skills."]',
            'open', DATEADD(DAY, -7, SYSDATETIME()));

IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'qc-inspector')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'qc-inspector', N'QC Inspector', N'Quality Control', N'Full-time', N'Clark', N'Day shift', NULL,
            N'Placeholder role: inspect incoming materials and finished products against our quality standards, record results and flag anything that does not meet specification.',
            N'Placeholder text. Describe the role, who it reports to and what a typical day looks like.',
            N'["Inspect materials and products against specification.", "Record results accurately.", "Report non-conformities immediately."]',
            N'["Attention to detail.", "Food safety training (or willing to undergo it)."]',
            'draft', DATEADD(DAY, -14, SYSDATETIME()));

IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'qa-analyst')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'qa-analyst', N'Quality Assurance Analyst', N'Quality Control', N'Full-time', N'Clark', N'Day shift', NULL,
            N'Placeholder role: keep our quality documents, audits and corrective actions in order, and help the team meet food-safety standards.',
            N'Placeholder text. Describe the role, who it reports to and what a typical day looks like.',
            N'["Maintain quality documents and records.", "Support internal and external audits.", "Track corrective actions to completion."]',
            N'["Degree in food technology, chemistry or a related field.", "Good written communication."]',
            'draft', DATEADD(DAY, -21, SYSDATETIME()));

IF NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs WHERE slug = N'supply-chain-planner')
    INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, location, shift, education, summary, about, responsibilities, qualifications, [status], posted_at)
    VALUES (N'supply-chain-planner', N'Supply Chain Planner', N'Supply Chain', N'Full-time', N'Clark', N'Day shift', NULL,
            N'Placeholder role: plan purchasing, stock levels and deliveries so production never waits for materials.',
            N'Placeholder text. Describe the role, who it reports to and what a typical day looks like.',
            N'["Plan purchases and stock levels.", "Coordinate with suppliers and production.", "Report on stock and delivery performance."]',
            N'["Experience in planning, purchasing or inventory.", "Comfortable with spreadsheets."]',
            'draft', DATEADD(DAY, -30, SYSDATETIME()));

GO

/* 4. Link existing applications -------------------------------------------- */
UPDATE a
   SET a.job_id = j.id
  FROM dbo.apptrack_applications AS a
  JOIN dbo.apptrack_jobs AS j ON j.title = a.position
 WHERE a.job_id IS NULL;
GO

-- Old positions that match no role: give each its own closed role, so nothing is left unlinked.
;WITH orphan AS (
    SELECT DISTINCT LEFT(a.position, 120) AS title
      FROM dbo.apptrack_applications AS a
     WHERE a.job_id IS NULL AND a.position <> ''
), numbered AS (
    SELECT title, ROW_NUMBER() OVER (ORDER BY title) AS n FROM orphan
)
INSERT INTO dbo.apptrack_jobs (slug, title, department, employment_type, [status])
SELECT 'legacy-' + CAST(n.n + ISNULL((SELECT COUNT(*) FROM dbo.apptrack_jobs WHERE slug LIKE 'legacy-%'), 0) AS VARCHAR(10)),
       n.title, N'Other', 'Full-time', 'closed'
  FROM numbered AS n
 WHERE NOT EXISTS (SELECT 1 FROM dbo.apptrack_jobs AS j WHERE j.title = n.title);
GO

UPDATE a
   SET a.job_id = j.id
  FROM dbo.apptrack_applications AS a
  JOIN dbo.apptrack_jobs AS j ON j.title = LEFT(a.position, 120)
 WHERE a.job_id IS NULL;
GO

/* Check: every application should have a role (unlinked = 0) */
SELECT j.id, j.slug, j.title, j.[status], j.posted_at,
       (SELECT COUNT(*) FROM dbo.apptrack_applications a WHERE a.job_id = j.id) AS applications
  FROM dbo.apptrack_jobs AS j
 ORDER BY j.id;

SELECT COUNT(*) AS unlinked_applications FROM dbo.apptrack_applications WHERE job_id IS NULL;
GO

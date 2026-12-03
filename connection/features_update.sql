/* ====================================================================
   Interview scheduling, staff notes and status history
   Run this ONCE in SSMS (same database as the app). Safe to run again.
   If you already ran schema_mssql.sql these tables exist and nothing is changed
   except the status-history columns, which are widened and back-filled.
   Run connection/status_update.sql first.
   ==================================================================== */

/* 1. Status history: who changed an application's status, from what, to what, and when */
IF OBJECT_ID('dbo.apptrack_status_history', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_status_history (
        id              INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_status_history PRIMARY KEY,
        application_id  INT            NOT NULL,
        from_status     NVARCHAR(30)   NULL,
        to_status       NVARCHAR(30)   NOT NULL,
        changed_by      INT            NULL,
        changed_by_name NVARCHAR(120)  NOT NULL CONSTRAINT DF_apptrack_sh_by DEFAULT 'System',
        note            NVARCHAR(500)  NULL,
        changed_at      DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_sh_at DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_sh_app FOREIGN KEY (application_id) REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE
    );
    CREATE INDEX IX_apptrack_sh_app ON dbo.apptrack_status_history (application_id, changed_at, id);
    CREATE INDEX IX_apptrack_sh_to  ON dbo.apptrack_status_history (to_status, changed_at);
END
GO
IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID('dbo.apptrack_status_history') AND name = 'from_status' AND max_length < 60)
    ALTER TABLE dbo.apptrack_status_history ALTER COLUMN from_status NVARCHAR(30) NULL;
IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID('dbo.apptrack_status_history') AND name = 'to_status' AND max_length < 60)
    ALTER TABLE dbo.apptrack_status_history ALTER COLUMN to_status NVARCHAR(30) NOT NULL;
GO
/* Existing applications get one starting entry, so every application has a history from today on. */
INSERT INTO dbo.apptrack_status_history (application_id, from_status, to_status, changed_by_name, note, changed_at)
SELECT a.id, NULL, a.[status], 'System', N'History starts here (application existed before history was recorded)', ISNULL(a.created_at, SYSDATETIME())
FROM dbo.apptrack_applications a
WHERE NOT EXISTS (SELECT 1 FROM dbo.apptrack_status_history h WHERE h.application_id = a.id);
GO

/* 2. Staff notes: a private comment thread per application (never shown to the applicant) */
IF OBJECT_ID('dbo.apptrack_notes', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_notes (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_notes PRIMARY KEY,
        application_id INT            NOT NULL,
        author_id      INT            NULL,
        author_name    NVARCHAR(120)  NOT NULL,
        body           NVARCHAR(2000) NOT NULL,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_notes_created DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_notes_app FOREIGN KEY (application_id) REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE
    );
    CREATE INDEX IX_apptrack_notes_app ON dbo.apptrack_notes (application_id, created_at DESC);
END
GO

/* 3. Interviews: date, time, length, mode, place or link, and interviewer */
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
        CONSTRAINT FK_apptrack_int_app FOREIGN KEY (application_id) REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE,
        CONSTRAINT CK_apptrack_int_mode   CHECK (mode IN ('in_person', 'phone', 'video')),
        CONSTRAINT CK_apptrack_int_status CHECK ([status] IN ('scheduled', 'completed', 'cancelled', 'no_show')),
        CONSTRAINT CK_apptrack_int_dur    CHECK (duration_minutes BETWEEN 5 AND 480)
    );
    CREATE INDEX IX_apptrack_int_when ON dbo.apptrack_interviews (scheduled_at, [status]);
    CREATE INDEX IX_apptrack_int_app  ON dbo.apptrack_interviews (application_id);
END
GO

/* Applications that are already "Scheduled for Interview" have no date yet: staff can open Edit and add one. */
SELECT 'status_history' AS tbl, COUNT(*) AS total FROM dbo.apptrack_status_history
UNION ALL SELECT 'notes', COUNT(*) FROM dbo.apptrack_notes
UNION ALL SELECT 'interviews', COUNT(*) FROM dbo.apptrack_interviews;

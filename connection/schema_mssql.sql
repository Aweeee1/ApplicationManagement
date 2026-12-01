/* ===========================================================================
   La Rose Noire - SQL Server schema
   Database : LRNPH_OJT
   Run this ONCE in SSMS / Azure Data Studio (connected to LRNPH_OJT).
   It is safe to run again: every table is only created if it does not exist.

   Tables (all use the dbo.apptrack_ prefix, matching auth/session.php):
     apptrack_users, apptrack_applications, apptrack_audit_logs,
     apptrack_notifications, apptrack_login_attempts
   =========================================================================== */

USE LRNPH_OJT;
GO

/* ---------------------------------------------------------------- users */
IF OBJECT_ID('dbo.apptrack_users', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_users (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_users PRIMARY KEY,
        name           NVARCHAR(120)  NOT NULL,
        last_name      NVARCHAR(40)   NULL,
        first_name     NVARCHAR(40)   NULL,
        middle_initial NVARCHAR(1)    NULL,
        contact_number NVARCHAR(20)   NULL,
        email          NVARCHAR(150)  NOT NULL,
        password_hash  NVARCHAR(255)  NOT NULL,
        [role]         NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_users_role   DEFAULT 'staff',
        [status]       NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_users_status DEFAULT 'pending',
        avatar         NVARCHAR(100)  NULL,
        prefs          NVARCHAR(MAX)  NULL,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_users_created DEFAULT SYSDATETIME(),
        -- register.php relies on this: a duplicate email raises SQLSTATE 23000
        CONSTRAINT UQ_apptrack_users_email UNIQUE (email),
        CONSTRAINT CK_apptrack_users_role   CHECK ([role]   IN ('admin', 'staff')),
        CONSTRAINT CK_apptrack_users_status CHECK ([status] IN ('active', 'disabled', 'pending'))
    );
END
GO

/* --------------------------------------------------------- applications */
IF OBJECT_ID('dbo.apptrack_applications', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_applications (
        id                INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_applications PRIMARY KEY,
        applicant_name    NVARCHAR(120)  NOT NULL,
        last_name         NVARCHAR(60)   NULL,
        first_name        NVARCHAR(60)   NULL,
        middle_initial    NVARCHAR(5)    NULL,
        email             NVARCHAR(150)  NOT NULL,
        phone             NVARCHAR(40)   NULL,
        position          NVARCHAR(120)  NOT NULL,
        [status]          NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_apps_status DEFAULT 'Pending',
        notes             NVARCHAR(2000) NULL,
        [source]          NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_apps_source DEFAULT 'staff',
        cv_file           NVARCHAR(100)  NULL,
        cv_name           NVARCHAR(150)  NULL,
        secret_hash       CHAR(64)       NULL,
        secret_expires_at DATETIME2(0)   NULL,
        self_updated_at   DATETIME2(0)   NULL,
        created_by        INT            NULL,   -- id of the staff user (no FK on purpose: avoids SQL Server "multiple cascade paths")
        created_at        DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_apps_created DEFAULT SYSDATETIME(),
        updated_at        DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_apps_updated DEFAULT SYSDATETIME()
    );
    CREATE INDEX IX_apptrack_apps_status      ON dbo.apptrack_applications ([status]);
    CREATE INDEX IX_apptrack_apps_created     ON dbo.apptrack_applications (created_at DESC, id DESC);
    CREATE INDEX IX_apptrack_apps_secret_hash ON dbo.apptrack_applications (secret_hash);
END
GO

/* MySQL had "ON UPDATE CURRENT_TIMESTAMP" for updated_at; SQL Server needs a trigger for that. */
CREATE OR ALTER TRIGGER dbo.trg_apptrack_applications_updated
ON dbo.apptrack_applications
AFTER UPDATE
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE a
       SET updated_at = SYSDATETIME()
      FROM dbo.apptrack_applications AS a
      JOIN inserted AS i ON i.id = a.id;
END
GO

/* ----------------------------------------------------------- audit_logs */
IF OBJECT_ID('dbo.apptrack_audit_logs', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_audit_logs (
        id         INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_audit_logs PRIMARY KEY,
        user_id    INT            NULL,   -- NULL for guests; no FK so logs survive deleted users
        user_name  NVARCHAR(120)  NOT NULL CONSTRAINT DF_apptrack_audit_user DEFAULT 'Guest',
        [action]   NVARCHAR(100)  NOT NULL,
        details    NVARCHAR(255)  NULL,
        ip         NVARCHAR(45)   NULL,
        created_at DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_audit_created DEFAULT SYSDATETIME()
    );
    CREATE INDEX IX_apptrack_audit_user_action ON dbo.apptrack_audit_logs (user_id, [action], id);
END
GO

/* ------------------------------------------------------- notifications */
IF OBJECT_ID('dbo.apptrack_notifications', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_notifications (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_notifications PRIMARY KEY,
        user_id        INT            NOT NULL,
        application_id INT            NULL,
        [type]         NVARCHAR(40)   NOT NULL,
        title          NVARCHAR(150)  NOT NULL,
        [message]      NVARCHAR(500)  NOT NULL,
        is_read        BIT            NOT NULL CONSTRAINT DF_apptrack_notif_read DEFAULT 0,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_notif_created DEFAULT SYSDATETIME(),
        read_at        DATETIME2(0)   NULL,
        CONSTRAINT FK_apptrack_notif_user FOREIGN KEY (user_id)
            REFERENCES dbo.apptrack_users (id) ON DELETE CASCADE,
        CONSTRAINT FK_apptrack_notif_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE
    );
    CREATE INDEX IX_apptrack_notif_user ON dbo.apptrack_notifications (user_id, is_read, created_at DESC);
END
GO

/* ------------------------------------------------------- login_attempts */
IF OBJECT_ID('dbo.apptrack_login_attempts', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_login_attempts (
        id         INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_login_attempts PRIMARY KEY,
        kind       NVARCHAR(30)   NOT NULL,
        ident      NVARCHAR(190)  NOT NULL,
        created_at DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_attempts_created DEFAULT SYSDATETIME()
    );
    CREATE INDEX IX_apptrack_attempts_lookup ON dbo.apptrack_login_attempts (kind, ident, created_at);
END
GO

/* Quick check: should list 5 tables */
SELECT name FROM sys.tables WHERE name LIKE 'apptrack[_]%' ORDER BY name;
GO

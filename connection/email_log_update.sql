/* ====================================================================
   Email history table
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   Adds dbo.apptrack_email_log: one row for every email the system sends
   to an applicant (interview booked, moved, cancelled; withdrawal
   confirmed), with whether it was sent or failed and why. The system
   already writes to it whenever it exists (services/mailer.php); without
   it, emails still go out but leave no record.
   No existing data is changed.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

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
            REFERENCES dbo.apptrack_applications (id),          -- applications are only archived, never erased
        CONSTRAINT CK_apptrack_mail_status CHECK ([status] IN ('queued', 'sent', 'failed'))
    );
    CREATE INDEX IX_apptrack_mail_queue ON dbo.apptrack_email_log ([status], created_at);
    CREATE INDEX IX_apptrack_mail_app   ON dbo.apptrack_email_log (application_id);
    PRINT 'Created dbo.apptrack_email_log.';
END
ELSE
    PRINT 'dbo.apptrack_email_log already exists. Nothing to do.';
GO

SELECT COUNT(*) AS emails_logged FROM dbo.apptrack_email_log;
GO

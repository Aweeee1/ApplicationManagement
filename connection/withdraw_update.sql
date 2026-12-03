/* ====================================================================
   Applicants can withdraw their application
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   An applicant can now withdraw their application from the careers page
   ("Check my application", with their secret key). This script:
     1. adds apptrack_applications.withdrawn_at (when it was withdrawn),
     2. allows the new status "Withdrawn" on applications,
     3. lets a withdrawn applicant apply again for the same role
        (the "one open application per email and role" index now
        ignores Withdrawn as well as Rejected),
     4. lets the bell store the new "application_withdrawn" notification.
   Until it has been run, the Withdraw button does not appear and staff
   cannot pick Withdrawn. No existing data is changed or deleted.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
SET ANSI_PADDING ON;
SET ANSI_WARNINGS ON;
SET ARITHABORT ON;
SET CONCAT_NULL_YIELDS_NULL ON;
SET NUMERIC_ROUNDABORT OFF;
GO

/* 1. When the application was withdrawn */
IF COL_LENGTH('dbo.apptrack_applications', 'withdrawn_at') IS NULL
BEGIN
    ALTER TABLE dbo.apptrack_applications ADD withdrawn_at DATETIME NULL;
    PRINT 'Added apptrack_applications.withdrawn_at.';
END
GO

/* 2. Allowed statuses: the existing ones plus Withdrawn */
IF EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_apptrack_apps_status' AND parent_object_id = OBJECT_ID('dbo.apptrack_applications'))
    ALTER TABLE dbo.apptrack_applications DROP CONSTRAINT CK_apptrack_apps_status;
ALTER TABLE dbo.apptrack_applications WITH NOCHECK ADD CONSTRAINT CK_apptrack_apps_status
    CHECK ([status] IN ('Pending', 'Reviewed', 'Shortlisted', 'Scheduled for Interview', 'Interviewed', 'Accepted', 'Rejected', 'Withdrawn'));
PRINT 'Status list updated (Withdrawn added).';
GO

/* 3. One open public application per email and role: Withdrawn no longer counts as open */
IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_apptrack_apps_public_email_role' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
BEGIN
    DROP INDEX UX_apptrack_apps_public_email_role ON dbo.apptrack_applications;
    EXEC sys.sp_executesql N'
        CREATE UNIQUE INDEX UX_apptrack_apps_public_email_role
            ON dbo.apptrack_applications (email, position)
            WHERE source = ''public'' AND [status] <> ''Rejected'' AND [status] <> ''Withdrawn'' AND deleted_at IS NULL;';
    PRINT 'Index UX_apptrack_apps_public_email_role updated (Withdrawn applicants can apply again).';
END
ELSE
    PRINT 'Skipped the email/role index: it does not exist (connection/integrity_update.sql has not been run). Nothing to change.';
GO

/* 4. Notification kinds: the existing ones plus application_withdrawn */
IF OBJECT_ID('dbo.apptrack_notifications', 'U') IS NOT NULL
BEGIN
    DECLARE @sql NVARCHAR(MAX) = N'';
    SELECT @sql += N'ALTER TABLE dbo.apptrack_notifications DROP CONSTRAINT ' + QUOTENAME(cc.name) + N';'
    FROM sys.check_constraints cc
    JOIN sys.columns c ON c.object_id = cc.parent_object_id AND c.column_id = cc.parent_column_id
    WHERE cc.parent_object_id = OBJECT_ID('dbo.apptrack_notifications') AND c.name = 'type';
    EXEC sys.sp_executesql @sql;

    EXEC sys.sp_executesql N'ALTER TABLE dbo.apptrack_notifications WITH NOCHECK ADD CONSTRAINT CK_apptrack_notif_type
        CHECK (type IN (''new_application'', ''applicant_updated'', ''interview_assigned'', ''interview_changed'',
                        ''interview_reassigned'', ''interview_cancelled'', ''application_assigned'', ''application_withdrawn''));';
    PRINT 'Notification kinds updated (application_withdrawn added).';
END
ELSE
    PRINT 'Skipped notification kinds: dbo.apptrack_notifications does not exist yet. Run connection/notifications_update.sql, then this script again.';
GO

/* Check */
SELECT [status], COUNT(*) AS total FROM dbo.apptrack_applications GROUP BY [status];
GO

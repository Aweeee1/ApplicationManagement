/* ====================================================================
   Application owners ("My applications")
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   Each application can now have an owner: the recruiter who follows it
   up. The owner is kept in dbo.apptrack_applications.assigned_to (a user
   id). This script:
     1. adds the assigned_to column if it is missing,
     2. adds an index so "My applications" stays fast,
     3. lets the bell store the new "application_assigned" notification.
   Until it has been run, the Owner field, "Assign to" and
   "My applications" simply do not appear. Nothing else changes, and no
   existing data is changed or deleted.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* 1. Owner column (a user id; no foreign key, same as the other user columns) */
IF COL_LENGTH('dbo.apptrack_applications', 'assigned_to') IS NULL
BEGIN
    ALTER TABLE dbo.apptrack_applications ADD assigned_to INT NULL;
    PRINT 'Added apptrack_applications.assigned_to.';
END
GO

/* 2. Index for "My applications" and the Owner filter */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_assigned' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
BEGIN
    CREATE INDEX IX_apptrack_apps_assigned ON dbo.apptrack_applications (assigned_to, [status]);
    PRINT 'Added index IX_apptrack_apps_assigned.';
END
GO

/* 3. Notification kinds: the existing ones plus application_assigned.
      (Needs the notifications table; run connection/notifications_update.sql first if it is missing.) */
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
                        ''interview_reassigned'', ''interview_cancelled'', ''application_assigned''));';
    PRINT 'Notification kinds updated (application_assigned added).';
END
ELSE
    PRINT 'Skipped notification kinds: dbo.apptrack_notifications does not exist yet. Run connection/notifications_update.sql, then this script again.';
GO

/* Check: how many applications each person owns */
SELECT ISNULL(u.name, '(nobody)') AS owner, COUNT(*) AS applications
FROM dbo.apptrack_applications a
LEFT JOIN dbo.apptrack_users u ON u.id = a.assigned_to
GROUP BY u.name
ORDER BY applications DESC;
GO

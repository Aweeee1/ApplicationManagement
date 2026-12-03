/* ====================================================================
   Notifications: interview alerts for interviewers
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   The bell now also tells interviewers when an interview is assigned to
   them, changed, moved to someone else, or cancelled. Those alerts are
   stored in dbo.apptrack_notifications with these new kinds (type):
       interview_assigned, interview_changed,
       interview_reassigned, interview_cancelled
   This script makes sure the table accepts them:
     1. creates the table if it is missing (new installations),
     2. widens the type column if it is shorter than 30 characters,
     3. replaces any CHECK rule on type with one that lists every kind,
     4. adds an index for "my unread notifications".
   It never changes or deletes existing notifications.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* 1. Table */
IF OBJECT_ID('dbo.apptrack_notifications', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_notifications (
        id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_notifications PRIMARY KEY,
        user_id        INT            NOT NULL,           -- who sees it (no FK, same convention as other user columns)
        application_id INT            NULL,
        type           NVARCHAR(30)   NOT NULL,
        title          NVARCHAR(150)  NOT NULL,
        message        NVARCHAR(500)  NULL,
        is_read        BIT            NOT NULL CONSTRAINT DF_apptrack_notif_read DEFAULT 0,
        read_at        DATETIME2(0)   NULL,
        created_at     DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_notif_created DEFAULT SYSDATETIME()
    );
    PRINT 'Created dbo.apptrack_notifications.';
END
GO

/* 2. Type column long enough for the new kinds */
IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID('dbo.apptrack_notifications') AND name = 'type' AND max_length BETWEEN 1 AND 59)
BEGIN
    DECLARE @sqlw NVARCHAR(MAX) = N'';
    /* an index on type would block the change, so it is dropped first and listed here */
    SELECT @sqlw += N'DROP INDEX ' + QUOTENAME(i.name) + N' ON dbo.apptrack_notifications; PRINT ''Dropped index ' + i.name + N' to widen type (re-create it if you still need it).'';'
    FROM sys.indexes i JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
    JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
    WHERE i.object_id = OBJECT_ID('dbo.apptrack_notifications') AND c.name = 'type' AND i.is_primary_key = 0;
    EXEC sys.sp_executesql @sqlw;
    ALTER TABLE dbo.apptrack_notifications ALTER COLUMN type NVARCHAR(30) NOT NULL;
    PRINT 'Widened apptrack_notifications.type to 30 characters.';
END
GO

/* 3. Any CHECK rule on type is replaced by one that allows every kind */
DECLARE @sql NVARCHAR(MAX) = N'';
SELECT @sql += N'ALTER TABLE dbo.apptrack_notifications DROP CONSTRAINT ' + QUOTENAME(cc.name) + N';'
FROM sys.check_constraints cc
JOIN sys.columns c ON c.object_id = cc.parent_object_id AND c.column_id = cc.parent_column_id
WHERE cc.parent_object_id = OBJECT_ID('dbo.apptrack_notifications') AND c.name = 'type';
EXEC sys.sp_executesql @sql;
GO
ALTER TABLE dbo.apptrack_notifications WITH NOCHECK ADD CONSTRAINT CK_apptrack_notif_type
    CHECK (type IN ('new_application', 'applicant_updated', 'interview_assigned', 'interview_changed', 'interview_reassigned', 'interview_cancelled', 'application_assigned'));
PRINT 'Notification kinds updated.';
GO

/* 4. Fast lookup of one person's notifications (the bell runs this on every page) */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_notif_user' AND object_id = OBJECT_ID('dbo.apptrack_notifications'))
BEGIN
    CREATE INDEX IX_apptrack_notif_user ON dbo.apptrack_notifications (user_id, is_read, id DESC);
    PRINT 'Added index IX_apptrack_notif_user.';
END
GO

SELECT type, COUNT(*) AS notifications FROM dbo.apptrack_notifications GROUP BY type ORDER BY type;
GO

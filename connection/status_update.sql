/* ====================================================================
   New application statuses
   Pending, Reviewed, Scheduled for Interview, Interviewed, then the decisions: Shortlisted, Accepted, Rejected

   Run this ONCE in SSMS (against the same database as the app) so that
   existing applications use the new names. Safe to run again.
   ==================================================================== */

/* 1. "Scheduled for Interview" is 23 characters, so the status columns must hold at least 30.
      Any CHECK constraint on these columns is dropped first (it would still list the old names). */
DECLARE @sql NVARCHAR(MAX) = N'';
SELECT @sql += N'ALTER TABLE ' + QUOTENAME(OBJECT_SCHEMA_NAME(cc.parent_object_id)) + N'.' + QUOTENAME(OBJECT_NAME(cc.parent_object_id))
             + N' DROP CONSTRAINT ' + QUOTENAME(cc.name) + N';' + CHAR(10)
FROM sys.check_constraints cc
JOIN sys.columns c ON c.object_id = cc.parent_object_id AND c.column_id = cc.parent_column_id
WHERE OBJECT_NAME(cc.parent_object_id) = 'apptrack_applications' AND c.name = 'status';
EXEC sys.sp_executesql @sql;
GO

IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID('dbo.apptrack_applications') AND name = 'status' AND max_length < 60)
    ALTER TABLE dbo.apptrack_applications ALTER COLUMN [status] NVARCHAR(30) NOT NULL;
GO
IF OBJECT_ID('dbo.apptrack_status_history', 'U') IS NOT NULL
BEGIN
    IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID('dbo.apptrack_status_history') AND name = 'from_status' AND max_length < 60)
        ALTER TABLE dbo.apptrack_status_history ALTER COLUMN from_status NVARCHAR(30) NULL;
    IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID('dbo.apptrack_status_history') AND name = 'to_status' AND max_length < 60)
        ALTER TABLE dbo.apptrack_status_history ALTER COLUMN to_status NVARCHAR(30) NOT NULL;
END
GO

/* 2. Rename the old statuses on existing applications (Pending and Rejected keep their names). */
UPDATE dbo.apptrack_applications SET [status] = 'Reviewed'                WHERE [status] = 'Reviewing';
UPDATE dbo.apptrack_applications SET [status] = 'Scheduled for Interview' WHERE [status] = 'Interview';
UPDATE dbo.apptrack_applications SET [status] = 'Accepted'                WHERE [status] = 'Approved';
GO
IF OBJECT_ID('dbo.apptrack_status_history', 'U') IS NOT NULL
BEGIN
    UPDATE dbo.apptrack_status_history SET from_status = 'Reviewed'                WHERE from_status = 'Reviewing';
    UPDATE dbo.apptrack_status_history SET from_status = 'Scheduled for Interview' WHERE from_status = 'Interview';
    UPDATE dbo.apptrack_status_history SET from_status = 'Accepted'                WHERE from_status = 'Approved';
    UPDATE dbo.apptrack_status_history SET to_status   = 'Reviewed'                WHERE to_status   = 'Reviewing';
    UPDATE dbo.apptrack_status_history SET to_status   = 'Scheduled for Interview' WHERE to_status   = 'Interview';
    UPDATE dbo.apptrack_status_history SET to_status   = 'Accepted'                WHERE to_status   = 'Approved';
END
GO

/* 3. Optional: lock the column to the new list. */
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_apptrack_apps_status')
    ALTER TABLE dbo.apptrack_applications ADD CONSTRAINT CK_apptrack_apps_status
        CHECK ([status] IN ('Pending', 'Reviewed', 'Shortlisted', 'Scheduled for Interview', 'Interviewed', 'Accepted', 'Rejected'));
GO

SELECT [status], COUNT(*) AS total FROM dbo.apptrack_applications GROUP BY [status];

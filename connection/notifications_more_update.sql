/* ====================================================================
   More kinds of notifications
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   Lets the bell store five new kinds of notification:
     application_unassigned  you were taken off an application
     assignment_changed      HR: someone changed who is in charge of an application
     status_changed          someone else moved an application you are in charge of
     note_added              someone else added a note on an application you are in charge of
     interview_update        an interview was booked, moved, given to someone else or cancelled
                             on an application you are in charge of
   Until this has been run, these notifications are simply not saved (nothing else breaks).
   No existing notifications are changed.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

IF OBJECT_ID('dbo.apptrack_notifications', 'U') IS NULL
BEGIN
    PRINT 'dbo.apptrack_notifications does not exist yet. Run connection/notifications_update.sql first, then this script.';
    RETURN;
END

DECLARE @sql NVARCHAR(MAX) = N'';
SELECT @sql += N'ALTER TABLE dbo.apptrack_notifications DROP CONSTRAINT ' + QUOTENAME(cc.name) + N';'
FROM sys.check_constraints cc
JOIN sys.columns c ON c.object_id = cc.parent_object_id AND c.column_id = cc.parent_column_id
WHERE cc.parent_object_id = OBJECT_ID('dbo.apptrack_notifications') AND c.name = 'type';
EXEC sys.sp_executesql @sql;

EXEC sys.sp_executesql N'ALTER TABLE dbo.apptrack_notifications WITH NOCHECK ADD CONSTRAINT CK_apptrack_notif_type
    CHECK (type IN (''new_application'', ''applicant_updated'',
                    ''interview_assigned'', ''interview_changed'', ''interview_reassigned'', ''interview_cancelled'', ''interview_update'',
                    ''application_assigned'', ''application_unassigned'', ''assignment_changed'',
                    ''application_withdrawn'', ''status_changed'', ''note_added''));';
PRINT 'Notification kinds updated (5 new kinds added).';
GO

/* Check: how many notifications of each kind are stored */
SELECT type, COUNT(*) AS total FROM dbo.apptrack_notifications GROUP BY type ORDER BY type;
GO

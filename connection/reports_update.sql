/* ====================================================================
   Analytics and interview calendar: indexes + readiness check
   --------------------------------------------------------------------
   Run this in SSMS, connected to LRNPH_OJT. Safe to run again.

   The Analytics and Calendar pages need NO new tables. They read:
     apptrack_applications    - totals, sources, roles, dates
     apptrack_status_history  - how far each application got, and when
     apptrack_interviews      - the calendar and the interview counts
   This script only:
     1. adds two indexes so both pages stay fast as data grows, and
     2. lists every table and index the features added today rely on,
        with the setup script to run for anything that is missing.
   It never changes or deletes data.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* 1a. Analytics: applications by the date they arrived */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_created' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
BEGIN
    IF COL_LENGTH('dbo.apptrack_applications', 'deleted_at') IS NOT NULL
        EXEC sys.sp_executesql N'CREATE INDEX IX_apptrack_apps_created ON dbo.apptrack_applications (created_at) INCLUDE ([status], source, position, deleted_at);';
    ELSE
        EXEC sys.sp_executesql N'CREATE INDEX IX_apptrack_apps_created ON dbo.apptrack_applications (created_at) INCLUDE ([status], source, position);';
    PRINT 'Added index IX_apptrack_apps_created (Analytics).';
END
ELSE PRINT 'Index IX_apptrack_apps_created already exists.';
GO

/* 1b. Calendar: one interviewer's interviews in a month ("My interviews" and the interviewer filter) */
IF OBJECT_ID('dbo.apptrack_interviews', 'U') IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_int_interviewer' AND object_id = OBJECT_ID('dbo.apptrack_interviews'))
BEGIN
    EXEC sys.sp_executesql N'CREATE INDEX IX_apptrack_int_interviewer ON dbo.apptrack_interviews (interviewer_id, scheduled_at) INCLUDE ([status]) WHERE interviewer_id IS NOT NULL;';
    PRINT 'Added index IX_apptrack_int_interviewer (Calendar).';
END
ELSE IF OBJECT_ID('dbo.apptrack_interviews', 'U') IS NULL
    PRINT 'Skipped the Calendar index: run connection/features_update.sql first, then this file again.';
ELSE PRINT 'Index IX_apptrack_int_interviewer already exists.';
GO

/* 2. Readiness check: everything today's features rely on. "Missing" rows say which script to run. */
SELECT feature, needs, CASE WHEN present = 1 THEN 'OK' ELSE 'Missing' END AS state, CASE WHEN present = 1 THEN '' ELSE run_this END AS run_this
FROM (VALUES
    ('Analytics, Calendar',   'table apptrack_status_history',       CASE WHEN OBJECT_ID('dbo.apptrack_status_history', 'U') IS NOT NULL THEN 1 ELSE 0 END, 'connection/features_update.sql'),
    ('Calendar, interviews',  'table apptrack_interviews',           CASE WHEN OBJECT_ID('dbo.apptrack_interviews', 'U') IS NOT NULL THEN 1 ELSE 0 END,     'connection/features_update.sql'),
    ('Analytics',             'index IX_apptrack_apps_created',      CASE WHEN EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_apps_created') THEN 1 ELSE 0 END,      'connection/reports_update.sql'),
    ('Calendar',              'index IX_apptrack_int_interviewer',   CASE WHEN EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_apptrack_int_interviewer') THEN 1 ELSE 0 END,   'connection/reports_update.sql'),
    ('Applicant documents',   'table apptrack_documents',            CASE WHEN OBJECT_ID('dbo.apptrack_documents', 'U') IS NOT NULL THEN 1 ELSE 0 END,      'connection/documents_update.sql'),
    ('Duplicate protection',  'index UX_apptrack_apps_public_email_role', CASE WHEN EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_apptrack_apps_public_email_role') THEN 1 ELSE 0 END, 'connection/integrity_update.sql'),
    ('Recycle bin',           'column apptrack_applications.deleted_at', CASE WHEN COL_LENGTH('dbo.apptrack_applications', 'deleted_at') IS NOT NULL THEN 1 ELSE 0 END, 'connection/recycle_bin.sql')
) AS t(feature, needs, present, run_this)
ORDER BY present, feature;
GO

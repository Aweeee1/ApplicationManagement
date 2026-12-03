/* ====================================================================
   Integrity update: one open public application per email and role
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT, AFTER recycle_bin.sql.
   Safe to run again: it only creates what is missing.

   What it does
     Adds a filtered UNIQUE index so the database itself refuses a second
     application from the careers page for the same email and role while
     the first one is still open (not Rejected and not in the Recycle Bin).
     The PHP check in api/apply.php still gives the friendly message; the
     index closes the gap when two copies are sent at the same moment.

   What it does NOT change
     - Applications added by staff (source = 'staff') are never blocked;
       they are only flagged as "Possible duplicate", as before.
     - A Rejected applicant can still apply again for the same role.
     - Email matching follows the column's collation. The default
       (SQL_Latin1_General_CP1_CI_AS) ignores letter case, so
       Juan@Mail.com and juan@mail.com count as the same address.

   If you set DUPLICATE_BLOCK_PUBLIC = false in services/duplicates.php,
   remove the index as well:
       DROP INDEX UX_apptrack_apps_public_email_role ON dbo.apptrack_applications;
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

DECLARE @ok BIT = 1;

/* 1. The columns the index needs must exist. */
IF COL_LENGTH('dbo.apptrack_applications', 'deleted_at') IS NULL
BEGIN
    PRINT 'STOPPED: apptrack_applications has no deleted_at column. Run connection/recycle_bin.sql first, then this file again.';
    SET @ok = 0;
END
IF COL_LENGTH('dbo.apptrack_applications', 'source') IS NULL
BEGIN
    PRINT 'STOPPED: apptrack_applications has no source column.';
    SET @ok = 0;
END

/* 2. NVARCHAR(MAX) columns cannot be indexed. */
IF @ok = 1 AND EXISTS (
    SELECT 1 FROM sys.columns
    WHERE object_id = OBJECT_ID('dbo.apptrack_applications')
      AND name IN ('email', 'position', 'source', 'status')
      AND max_length = -1)
BEGIN
    PRINT 'STOPPED: email, position, source or status is NVARCHAR(MAX), which cannot be indexed.';
    PRINT 'Change them first, for example:';
    PRINT '  ALTER TABLE dbo.apptrack_applications ALTER COLUMN email    NVARCHAR(150) NOT NULL;';
    PRINT '  ALTER TABLE dbo.apptrack_applications ALTER COLUMN position NVARCHAR(120) NOT NULL;';
    SET @ok = 0;
END

/* 3. Existing duplicates would make the index fail, so list them instead of failing. */
IF @ok = 1
BEGIN
    DECLARE @dups INT;
    EXEC sys.sp_executesql N'
        SELECT @n = COUNT(*) FROM (
            SELECT email, position
            FROM dbo.apptrack_applications
            WHERE source = ''public'' AND [status] <> ''Rejected'' AND deleted_at IS NULL
            GROUP BY email, position
            HAVING COUNT(*) > 1) d;',
        N'@n INT OUTPUT', @n = @dups OUTPUT;

    IF @dups > 0
    BEGIN
        PRINT 'STOPPED: ' + CAST(@dups AS NVARCHAR(10)) + ' email/role pair(s) already have more than one open public application.';
        PRINT 'They are listed in the Results tab. Reject or delete the extra copies on the Applications page, then run this file again.';
        EXEC sys.sp_executesql N'
            SELECT a.id, a.applicant_name, a.email, a.position, a.[status], a.created_at
            FROM dbo.apptrack_applications a
            JOIN (
                SELECT email, position
                FROM dbo.apptrack_applications
                WHERE source = ''public'' AND [status] <> ''Rejected'' AND deleted_at IS NULL
                GROUP BY email, position
                HAVING COUNT(*) > 1) d ON d.email = a.email AND d.position = a.position
            WHERE a.source = ''public'' AND a.[status] <> ''Rejected'' AND a.deleted_at IS NULL
            ORDER BY a.email, a.position, a.created_at;';
        SET @ok = 0;
    END
END

/* 4. Create the index. */
IF @ok = 1
BEGIN
    IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_apptrack_apps_public_email_role' AND object_id = OBJECT_ID('dbo.apptrack_applications'))
        PRINT 'Already done: UX_apptrack_apps_public_email_role exists.';
    ELSE
    BEGIN
        EXEC sys.sp_executesql N'
            CREATE UNIQUE INDEX UX_apptrack_apps_public_email_role
                ON dbo.apptrack_applications (email, position)
                WHERE source = ''public'' AND [status] <> ''Rejected'' AND deleted_at IS NULL;';
        PRINT 'Done: UX_apptrack_apps_public_email_role created.';
    END
END
GO

/* ====================================================================
   Archive: deleted data is kept in the database for good
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.
   Run connection/recycle_bin.sql first if you have never run it.

   In the system, "Delete" now only archives: the row gets deleted_at and
   deleted_by, disappears from the normal lists, and can be restored from
   the Archive page. Nothing in the system erases rows any more.
   This script:
     1. lets staff notes be archived too (adds deleted_at / deleted_by),
     2. adds a safety lock to the main tables so a row cannot be erased
        with DELETE, not even by mistake in SSMS. A DELETE on them stops
        with a clear message and nothing is removed.

   To erase something on purpose (for example a data-privacy request),
   an administrator can switch one lock off for a moment:
       DISABLE TRIGGER dbo.TR_apptrack_applications_keep ON dbo.apptrack_applications;
       -- ... the DELETE ...
       ENABLE  TRIGGER dbo.TR_apptrack_applications_keep ON dbo.apptrack_applications;
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* 1. Staff notes can be archived */
IF OBJECT_ID('dbo.apptrack_notes', 'U') IS NOT NULL
BEGIN
    IF COL_LENGTH('dbo.apptrack_notes', 'deleted_at') IS NULL
    BEGIN
        ALTER TABLE dbo.apptrack_notes ADD deleted_at DATETIME2(0) NULL;
        PRINT 'Added apptrack_notes.deleted_at.';
    END
    IF COL_LENGTH('dbo.apptrack_notes', 'deleted_by') IS NULL
    BEGIN
        ALTER TABLE dbo.apptrack_notes ADD deleted_by INT NULL;
        PRINT 'Added apptrack_notes.deleted_by.';
    END
END
GO

/* 2. Safety lock: no row in these tables can be erased with DELETE */
DECLARE @t TABLE (tbl SYSNAME);
INSERT INTO @t VALUES
    ('apptrack_applications'), ('apptrack_users'), ('apptrack_jobs'), ('apptrack_notes'),
    ('apptrack_documents'), ('apptrack_status_history'), ('apptrack_interviews');

DECLARE @tbl SYSNAME, @trg SYSNAME, @sql NVARCHAR(MAX);
DECLARE c CURSOR LOCAL FAST_FORWARD FOR SELECT tbl FROM @t;
OPEN c;
FETCH NEXT FROM c INTO @tbl;
WHILE @@FETCH_STATUS = 0
BEGIN
    IF OBJECT_ID('dbo.' + @tbl, 'U') IS NOT NULL
    BEGIN
        SET @trg = 'TR_' + @tbl + '_keep';
        IF OBJECT_ID('dbo.' + @trg, 'TR') IS NOT NULL
        BEGIN
            SET @sql = N'DROP TRIGGER dbo.' + QUOTENAME(@trg) + N';';
            EXEC sys.sp_executesql @sql;
        END
        SET @sql = N'CREATE TRIGGER dbo.' + QUOTENAME(@trg) + N' ON dbo.' + QUOTENAME(@tbl) + N' AFTER DELETE AS
BEGIN
    SET NOCOUNT ON;
    IF EXISTS (SELECT 1 FROM deleted)
        THROW 51000, N''Rows in ' + @tbl + N' are archived, never erased. Nothing was deleted. Use the Archive in the system (it sets deleted_at), or see connection/archive_update.sql.'', 1;
END';
        EXEC sys.sp_executesql @sql;
        PRINT 'Safety lock on ' + @tbl + '.';
    END
    FETCH NEXT FROM c INTO @tbl;
END
CLOSE c; DEALLOCATE c;
GO

/* Check: what is archived right now */
SELECT 'applications' AS what, SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS active, SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS archived FROM dbo.apptrack_applications
UNION ALL
SELECT 'users', SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END), SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) FROM dbo.apptrack_users;
GO

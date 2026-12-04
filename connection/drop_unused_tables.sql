/* ====================================================================
   OPTIONAL clean-up: remove three tables the system never used
   --------------------------------------------------------------------
   Run in SSMS, connected to LRNPH_OJT, only if you want the database (and the ERD) to match what the
   system actually uses. Safe to run again.

   Removes, only if they exist AND are empty:
     dbo.apptrack_application_tags   (links applications to tags)
     dbo.apptrack_tags               (tags such as "Night shift OK")
     dbo.apptrack_scorecards         (interview ratings 1 to 5)
   These were created in schema_mssql.sql for features that were planned but never built.
   A table that has any rows is left alone, and the reason is printed in the Messages tab.

   Kept on purpose: dbo.apptrack_email_templates. The app reads it (services/email_templates.php):
   an active row there replaces the built-in wording of that email.

   To bring the tables back later, run the matching parts of schema_mssql.sql again.
   ==================================================================== */

SET NOCOUNT ON;
GO

/* 1. Links between applications and tags (must go before the tags table it points to) */
IF OBJECT_ID('dbo.apptrack_application_tags', 'U') IS NOT NULL
BEGIN
    IF EXISTS (SELECT 1 FROM dbo.apptrack_application_tags)
        PRINT 'Kept dbo.apptrack_application_tags: it has rows. Nothing was removed.';
    ELSE
    BEGIN
        DROP TABLE dbo.apptrack_application_tags;
        PRINT 'Removed dbo.apptrack_application_tags (it was empty).';
    END
END
ELSE PRINT 'dbo.apptrack_application_tags does not exist. Nothing to do.';
GO

/* 2. Tags (only once nothing links to them any more) */
IF OBJECT_ID('dbo.apptrack_tags', 'U') IS NOT NULL
BEGIN
    IF EXISTS (SELECT 1 FROM dbo.apptrack_tags)
        PRINT 'Kept dbo.apptrack_tags: it has rows. Nothing was removed.';
    ELSE IF OBJECT_ID('dbo.apptrack_application_tags', 'U') IS NOT NULL
        PRINT 'Kept dbo.apptrack_tags: dbo.apptrack_application_tags still points to it.';
    ELSE IF EXISTS (SELECT 1 FROM sys.foreign_keys WHERE referenced_object_id = OBJECT_ID('dbo.apptrack_tags'))
        PRINT 'Kept dbo.apptrack_tags: another table points to it.';
    ELSE
    BEGIN
        DROP TABLE dbo.apptrack_tags;
        PRINT 'Removed dbo.apptrack_tags (it was empty).';
    END
END
ELSE PRINT 'dbo.apptrack_tags does not exist. Nothing to do.';
GO

/* 3. Scorecards */
IF OBJECT_ID('dbo.apptrack_scorecards', 'U') IS NOT NULL
BEGIN
    IF EXISTS (SELECT 1 FROM dbo.apptrack_scorecards)
        PRINT 'Kept dbo.apptrack_scorecards: it has rows. Nothing was removed.';
    ELSE
    BEGIN
        DROP TABLE dbo.apptrack_scorecards;
        PRINT 'Removed dbo.apptrack_scorecards (it was empty).';
    END
END
ELSE PRINT 'dbo.apptrack_scorecards does not exist. Nothing to do.';
GO

/* Check: the tables that remain */
SELECT name AS table_name FROM sys.tables WHERE name LIKE 'apptrack[_]%' ORDER BY name;
GO

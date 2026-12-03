/* ===========================================================================
   La Rose Noire - Recycle Bin
   Database : LRNPH_OJT
   Run once in SSMS / Azure Data Studio, connected to LRNPH_OJT. Safe to run again.

   Adds two columns to the tables whose rows can be deleted:
     deleted_at  when the row was moved to the Recycle Bin (NULL = not deleted)
     deleted_by  the id of the administrator who deleted it (no foreign key, same as created_by)

   Until this script has been run, the Delete buttons for applications and users stay switched off,
   so nothing is ever removed for good by accident. (Jobs already have these columns; see jobs_soft_delete.sql.)
   =========================================================================== */

USE LRNPH_OJT;
GO

IF COL_LENGTH('dbo.apptrack_applications', 'deleted_at') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD deleted_at DATETIME2(0) NULL;
IF COL_LENGTH('dbo.apptrack_applications', 'deleted_by') IS NULL
    ALTER TABLE dbo.apptrack_applications ADD deleted_by INT NULL;

IF COL_LENGTH('dbo.apptrack_users', 'deleted_at') IS NULL
    ALTER TABLE dbo.apptrack_users ADD deleted_at DATETIME2(0) NULL;
IF COL_LENGTH('dbo.apptrack_users', 'deleted_by') IS NULL
    ALTER TABLE dbo.apptrack_users ADD deleted_by INT NULL;

IF COL_LENGTH('dbo.apptrack_jobs', 'deleted_at') IS NULL
    ALTER TABLE dbo.apptrack_jobs ADD deleted_at DATETIME2(0) NULL;
IF COL_LENGTH('dbo.apptrack_jobs', 'deleted_by') IS NULL
    ALTER TABLE dbo.apptrack_jobs ADD deleted_by INT NULL;
GO

/* Check: every table should list deleted_at and deleted_by, and nothing should be deleted yet */
SELECT TABLE_NAME, COLUMN_NAME
  FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_NAME IN ('apptrack_applications', 'apptrack_users', 'apptrack_jobs')
   AND COLUMN_NAME IN ('deleted_at', 'deleted_by')
 ORDER BY TABLE_NAME, COLUMN_NAME;
GO

/* ===========================================================================
   La Rose Noire - Jobs: soft delete
   Database : LRNPH_OJT
   Run ONCE in SSMS (connected to LRNPH_OJT). Safe to run again.

   Adds two columns to apptrack_jobs so a role is never removed from the database:
     deleted_at  when the role was deleted (NULL = not deleted)
     deleted_by  the id of the administrator who deleted it

   After this, "Delete" on the Jobs page only hides the role (it is closed and left out of every list, including
   the careers page). Its applications are untouched, and the role can be brought back from the Deleted filter.
   =========================================================================== */

USE LRNPH_OJT;
GO

IF OBJECT_ID('dbo.apptrack_jobs', 'U') IS NULL
    RAISERROR('apptrack_jobs does not exist yet. Run connection/jobs_upgrade.sql first.', 16, 1);
GO

IF COL_LENGTH('dbo.apptrack_jobs', 'deleted_at') IS NULL
    ALTER TABLE dbo.apptrack_jobs ADD deleted_at DATETIME2(0) NULL;
IF COL_LENGTH('dbo.apptrack_jobs', 'deleted_by') IS NULL
    ALTER TABLE dbo.apptrack_jobs ADD deleted_by INT NULL;      -- user id, no foreign key (same as created_by)
GO

/* Check: both columns should be listed, and every role should have deleted_at = NULL for now */
SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE
  FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_NAME = 'apptrack_jobs' AND COLUMN_NAME IN ('deleted_at', 'deleted_by');

SELECT COUNT(*) AS roles, SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS not_deleted FROM dbo.apptrack_jobs;
GO

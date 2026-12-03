/* ===========================================================================
   La Rose Noire - HR user roles
   Database : LRNPH_OJT
   Run once in SSMS / Azure Data Studio, connected to LRNPH_OJT. Safe to run again.

   The users table stores a role per account. Until now it only allowed 'admin' and 'staff'. This script lets it store
   the full HR chain of command (highest first):

       admin          HR Director     (your existing administrators; nothing changes for them)
       hr_manager     HR Manager
       hr_supervisor  HR Supervisor
       hr_officer     HR Officer
       staff          HR Assistant    (your existing staff; nothing changes for them)

   Existing accounts are not touched. Until this script is run, the Users page only offers Director and Assistant.
   =========================================================================== */

USE LRNPH_OJT;
GO

/* 1. Drop the old "role IN ('admin','staff')" rule (whatever it is called), and make the column long enough */
DECLARE @sql  NVARCHAR(MAX) = N'';
DECLARE @type NVARCHAR(20), @len INT, @null NVARCHAR(10);

SELECT @sql += N'ALTER TABLE dbo.apptrack_users DROP CONSTRAINT ' + QUOTENAME(name) + N'; '
  FROM sys.check_constraints
 WHERE parent_object_id = OBJECT_ID('dbo.apptrack_users')
   AND definition LIKE '%role%'
   AND definition NOT LIKE '%hr_manager%';
IF @sql <> N'' EXEC sp_executesql @sql;

SELECT @type = DATA_TYPE, @len = CHARACTER_MAXIMUM_LENGTH,
       @null = CASE IS_NULLABLE WHEN 'YES' THEN 'NULL' ELSE 'NOT NULL' END
  FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'apptrack_users' AND COLUMN_NAME = 'role';

IF @len BETWEEN 1 AND 19 AND @type IN ('varchar', 'nvarchar')
BEGIN
    SET @sql = N'ALTER TABLE dbo.apptrack_users ALTER COLUMN [role] ' + @type + N'(30) ' + @null;
    EXEC sp_executesql @sql;
END
GO

/* 2. Allow the five HR roles */
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_apptrack_users_role' AND parent_object_id = OBJECT_ID('dbo.apptrack_users'))
    ALTER TABLE dbo.apptrack_users
        ADD CONSTRAINT CK_apptrack_users_role
        CHECK ([role] IN ('admin', 'hr_manager', 'hr_supervisor', 'hr_officer', 'staff'));
GO

/* Check: your accounts, by role */
SELECT [role], COUNT(*) AS accounts FROM dbo.apptrack_users GROUP BY [role] ORDER BY [role];
GO

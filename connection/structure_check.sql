/* ====================================================================
   Database structure check (read-only: changes nothing)
   --------------------------------------------------------------------
   Run in SSMS, connected to LRNPH_OJT. It lists everything the system
   expects and whether this database has it, with the script that adds
   anything missing. Send a screenshot of the Results tab.
   ==================================================================== */

SET NOCOUNT ON;

DECLARE @need TABLE (area NVARCHAR(40), item NVARCHAR(160), present BIT, run_this NVARCHAR(60));

/* ---- Tables ---- */
INSERT @need SELECT 'Table', t.name, CASE WHEN OBJECT_ID('dbo.' + t.name, 'U') IS NULL THEN 0 ELSE 1 END, t.script
FROM (VALUES
  ('apptrack_applications',  'schema_mssql.sql'),
  ('apptrack_users',         'schema_mssql.sql'),
  ('apptrack_audit_logs',    'schema_mssql.sql'),
  ('apptrack_login_attempts','schema_mssql.sql'),
  ('apptrack_jobs',          'jobs_upgrade.sql'),
  ('apptrack_status_history','features_update.sql'),
  ('apptrack_notes',         'features_update.sql'),
  ('apptrack_interviews',    'features_update.sql'),
  ('apptrack_documents',     'documents_update.sql'),
  ('apptrack_notifications', 'notifications_update.sql'),
  ('apptrack_email_templates','schema_mssql.sql'),
  ('apptrack_email_log',     'email_log_update.sql')
) AS t(name, script);

/* ---- Columns added by the update scripts ---- */
INSERT @need SELECT 'Column', c.tbl + '.' + c.col, CASE WHEN COL_LENGTH('dbo.' + c.tbl, c.col) IS NULL THEN 0 ELSE 1 END, c.script
FROM (VALUES
  ('apptrack_applications', 'source',            'schema_mssql.sql'),
  ('apptrack_applications', 'job_id',            'jobs_upgrade.sql'),
  ('apptrack_applications', 'deleted_at',        'recycle_bin.sql'),
  ('apptrack_applications', 'deleted_by',        'recycle_bin.sql'),
  ('apptrack_applications', 'assigned_to',       'assignments_update.sql'),
  ('apptrack_applications', 'secret_key_enc',    'secret_keys_update.sql'),
  ('apptrack_applications', 'withdrawn_at',      'withdraw_update.sql'),
  ('apptrack_users',        'deleted_at',        'recycle_bin.sql'),
  ('apptrack_users',        'deleted_by',        'recycle_bin.sql'),
  ('apptrack_jobs',         'deleted_at',        'jobs_soft_delete.sql'),
  ('apptrack_jobs',         'deleted_by',        'jobs_soft_delete.sql'),
  ('apptrack_notes',        'deleted_at',        'archive_update.sql'),
  ('apptrack_notes',        'deleted_by',        'archive_update.sql')
) AS c(tbl, col, script);

/* ---- Rules (constraints and indexes) ---- */
INSERT @need SELECT 'Rule', 'Status list includes Withdrawn',
  CASE WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_apptrack_apps_status' AND definition LIKE '%Withdrawn%') THEN 1 ELSE 0 END, 'withdraw_update.sql';
INSERT @need SELECT 'Rule', 'One open application per email and role (index)',
  CASE WHEN EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_apptrack_apps_public_email_role') THEN 1 ELSE 0 END, 'integrity_update.sql';
INSERT @need SELECT 'Rule', 'Withdrawn applicants can apply again (index ignores Withdrawn)',
  CASE WHEN EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_apptrack_apps_public_email_role' AND filter_definition LIKE '%Withdrawn%') THEN 1 ELSE 0 END, 'withdraw_update.sql';
INSERT @need SELECT 'Rule', 'Notification kinds include application_withdrawn',
  CASE WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID('dbo.apptrack_notifications') AND definition LIKE '%application_withdrawn%') THEN 1 ELSE 0 END, 'withdraw_update.sql';
INSERT @need SELECT 'Rule', 'Notification kinds include application_assigned',
  CASE WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID('dbo.apptrack_notifications') AND definition LIKE '%application_assigned%') THEN 1 ELSE 0 END, 'assignments_update.sql';
INSERT @need SELECT 'Rule', 'Notification kinds include status_changed, note_added and more',
  CASE WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID('dbo.apptrack_notifications') AND definition LIKE '%status_changed%') THEN 1 ELSE 0 END, 'notifications_more_update.sql';
INSERT @need SELECT 'Rule', 'Role list uses the five HR roles',
  CASE WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_apptrack_users_role' AND definition LIKE '%hr_supervisor%') THEN 1 ELSE 0 END, 'roles.sql';

/* ---- Safety lock: rows can only be archived, never erased ---- */
INSERT @need SELECT 'Safety lock', 'TR_' + t.name + '_keep',
  CASE WHEN OBJECT_ID('dbo.TR_' + t.name + '_keep', 'TR') IS NULL THEN 0 ELSE 1 END, 'archive_update.sql'
FROM (VALUES ('apptrack_applications'), ('apptrack_users'), ('apptrack_jobs'), ('apptrack_notes'),
             ('apptrack_documents'), ('apptrack_status_history'), ('apptrack_interviews')) AS t(name)
WHERE OBJECT_ID('dbo.' + t.name, 'U') IS NOT NULL;

/* 1. The checklist: anything "Missing" shows the script to run */
SELECT area, item, CASE WHEN present = 1 THEN 'OK' ELSE 'Missing' END AS state, CASE WHEN present = 1 THEN '' ELSE run_this END AS run_this
FROM @need
ORDER BY present, area, item;

/* 2. Every table with its row count, size and links */
SELECT t.name AS table_name,
       SUM(CASE WHEN p.index_id IN (0, 1) THEN p.rows ELSE 0 END) AS rows,
       (SELECT COUNT(*) FROM sys.columns c WHERE c.object_id = t.object_id) AS columns,
       (SELECT COUNT(*) FROM sys.foreign_keys f WHERE f.parent_object_id = t.object_id) AS links_out,
       (SELECT COUNT(*) FROM sys.foreign_keys f WHERE f.referenced_object_id = t.object_id) AS links_in,
       (SELECT COUNT(*) FROM sys.triggers g WHERE g.parent_id = t.object_id) AS triggers
FROM sys.tables t
JOIN sys.partitions p ON p.object_id = t.object_id
WHERE t.name LIKE 'apptrack[_]%'
GROUP BY t.name, t.object_id
ORDER BY t.name;

/* 3. Every link (foreign key) between the tables */
SELECT f.name AS link, OBJECT_NAME(f.parent_object_id) AS from_table, COL_NAME(fc.parent_object_id, fc.parent_column_id) AS from_column,
       OBJECT_NAME(f.referenced_object_id) AS to_table, f.delete_referential_action_desc AS on_delete
FROM sys.foreign_keys f
JOIN sys.foreign_key_columns fc ON fc.constraint_object_id = f.object_id
WHERE OBJECT_NAME(f.parent_object_id) LIKE 'apptrack[_]%'
ORDER BY from_table, link;

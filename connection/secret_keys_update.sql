/* ====================================================================
   Stored secret keys (the Admin can look up an applicant's key)
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   Adds dbo.apptrack_applications.secret_key_enc. From now on, every new
   application keeps its secret key there, ENCRYPTED with SECRET_ENC_KEY
   from connection/config.php (the database alone cannot reveal a key).
   Only the Admin role can show a key, in the applicant's details, and
   every look-up is written to the audit log.

   Applications sent before this have no stored key (only a one-way hash
   was kept, which cannot be turned back into the key). For those, the
   Admin can issue a new key instead.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

IF COL_LENGTH('dbo.apptrack_applications', 'secret_key_enc') IS NULL
BEGIN
    ALTER TABLE dbo.apptrack_applications ADD secret_key_enc NVARCHAR(200) NULL;
    PRINT 'Added apptrack_applications.secret_key_enc.';
END
ELSE
    PRINT 'apptrack_applications.secret_key_enc already exists.';
GO

/* Check: applications with a stored key */
SELECT COUNT(*) AS applications, SUM(CASE WHEN secret_key_enc IS NOT NULL THEN 1 ELSE 0 END) AS with_stored_key
FROM dbo.apptrack_applications;
GO

/* ====================================================================
   Applicant documents
   --------------------------------------------------------------------
   Run this ONCE in SSMS, connected to LRNPH_OJT. Safe to run again.

   1. Creates dbo.apptrack_documents if it is missing (same design as in
      schema_mssql.sql).
   2. Copies every CV that is not listed yet into the table, so the
      Documents section shows CVs uploaded before this update.
   3. Makes sure exactly the CV in apptrack_applications.cv_file is
      marked as the current CV of each application.
   4. Shows a short check in the Results tab: applications with a CV,
      how many of them are listed, and how many files are listed in total.
   ==================================================================== */

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* 1. Table */
IF OBJECT_ID('dbo.apptrack_documents', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.apptrack_documents (
        id               INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_apptrack_documents PRIMARY KEY,
        application_id   INT            NOT NULL,
        kind             NVARCHAR(20)   NOT NULL CONSTRAINT DF_apptrack_docs_kind DEFAULT 'cv',
        stored_name      NVARCHAR(100)  NOT NULL,          -- random name inside storage/cvs/
        original_name    NVARCHAR(150)  NOT NULL,
        mime_type        NVARCHAR(100)  NULL,
        size_bytes       INT            NULL,
        sha256           CHAR(64)       NULL,
        uploaded_by_type NVARCHAR(10)   NOT NULL CONSTRAINT DF_apptrack_docs_by DEFAULT 'applicant',
        is_current       BIT            NOT NULL CONSTRAINT DF_apptrack_docs_current DEFAULT 1,   -- 0 = replaced by a newer upload
        uploaded_at      DATETIME2(0)   NOT NULL CONSTRAINT DF_apptrack_docs_at DEFAULT SYSDATETIME(),
        CONSTRAINT FK_apptrack_docs_app FOREIGN KEY (application_id)
            REFERENCES dbo.apptrack_applications (id) ON DELETE CASCADE,
        CONSTRAINT CK_apptrack_docs_kind CHECK (kind IN ('cv', 'cover_letter', 'certificate', 'id', 'other')),
        CONSTRAINT CK_apptrack_docs_by   CHECK (uploaded_by_type IN ('applicant', 'staff'))
    );
    CREATE INDEX IX_apptrack_docs_app ON dbo.apptrack_documents (application_id, kind, is_current);
    PRINT 'Created dbo.apptrack_documents.';
END
ELSE
    PRINT 'dbo.apptrack_documents already exists.';
GO

/* 2. List every CV that is not listed yet (size and fingerprint are filled in for new uploads only) */
INSERT INTO dbo.apptrack_documents (application_id, kind, stored_name, original_name, mime_type, uploaded_by_type, is_current, uploaded_at)
SELECT a.id, 'cv', a.cv_file, LEFT(ISNULL(NULLIF(a.cv_name, N''), N'resume'), 150),
       CASE LOWER(RIGHT(a.cv_file, CHARINDEX('.', REVERSE(a.cv_file)) - 1))
            WHEN 'pdf'  THEN 'application/pdf'
            WHEN 'doc'  THEN 'application/msword'
            WHEN 'docx' THEN 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
       END,
       CASE a.[source] WHEN 'public' THEN 'applicant' ELSE 'staff' END,
       1, a.created_at
  FROM dbo.apptrack_applications a
 WHERE a.cv_file IS NOT NULL AND a.cv_file <> '' AND CHARINDEX('.', a.cv_file) > 0
   AND NOT EXISTS (SELECT 1 FROM dbo.apptrack_documents d WHERE d.application_id = a.id AND d.stored_name = a.cv_file);
PRINT CAST(@@ROWCOUNT AS NVARCHAR(10)) + ' CV(s) added to the documents list.';
GO

/* 3. The CV named in cv_file is the current one; any other CV row of that application is an older version */
UPDATE d
   SET is_current = CASE WHEN d.stored_name = a.cv_file THEN 1 ELSE 0 END
  FROM dbo.apptrack_documents d
  JOIN dbo.apptrack_applications a ON a.id = d.application_id
 WHERE d.kind = 'cv'
   AND d.is_current <> CASE WHEN d.stored_name = a.cv_file THEN 1 ELSE 0 END;
PRINT CAST(@@ROWCOUNT AS NVARCHAR(10)) + ' CV row(s) had their current / older flag corrected.';
GO

/* 4. Check: the first two numbers should be equal */
SELECT
    (SELECT COUNT(*) FROM dbo.apptrack_applications WHERE cv_file IS NOT NULL AND cv_file <> '')          AS applications_with_cv,
    (SELECT COUNT(DISTINCT d.application_id) FROM dbo.apptrack_documents d
       JOIN dbo.apptrack_applications a ON a.id = d.application_id AND d.stored_name = a.cv_file)        AS cvs_listed_as_documents,
    (SELECT COUNT(*) FROM dbo.apptrack_documents)                                                          AS documents_in_total;
GO

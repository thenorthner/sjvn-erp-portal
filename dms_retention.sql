-- Retention and legal hold
--   legal hold: a Dept Admin marks a live document; it cannot be
--               deleted, purged or overwritten by a new version until the hold is lifted. Reason is required.
--   retention : org-wide rules per document type ("keep Contracts 10 years from the document date"). A document
--               under retention cannot be moved to the recycle bin. Nothing is deleted automatically when it ends;
--               dms/cli/retention.php tells the Dept Admins which documents are due for review.
ALTER TABLE dms_documents
  ADD COLUMN IF NOT EXISTS legal_hold TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS legal_hold_reason VARCHAR(500) NULL,
  ADD COLUMN IF NOT EXISTS legal_hold_by INT NULL,
  ADD COLUMN IF NOT EXISTS legal_hold_at DATETIME NULL;
ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_hold (workspace_id, legal_hold);
ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_type (doc_type);

CREATE TABLE IF NOT EXISTS dms_retention_rules (
  id INT AUTO_INCREMENT PRIMARY KEY,
  doc_type VARCHAR(60) NOT NULL,
  keep_years SMALLINT UNSIGNED NOT NULL,
  note VARCHAR(250) NULL,
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ret_type (doc_type),
  CONSTRAINT fk_ret_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

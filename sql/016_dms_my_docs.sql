-- "My documents" (DMS): files a person starred. The other two lists need no table: "Recent" is read from the
-- person's own rows in dms_audit_log (index ix_user_action), and "Checked out by me" from dms_documents.locked_by.
-- Both lists are re-checked against permissions every time they are shown, so a star never
-- shows a file the person can no longer see. Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_stars (
  user_id INT NOT NULL,
  document_id CHAR(36) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, document_id),
  KEY ix_star_doc (document_id),
  CONSTRAINT fk_star_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_star_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_locked_by (locked_by);

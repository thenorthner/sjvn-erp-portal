-- Search inside documents. Plain text extracted from PUBLIC and INTERNAL documents only (Confidential and
-- Restricted files are never put in plain text in the database). Filled by dms/cli/textindex.php.
CREATE TABLE IF NOT EXISTS dms_doc_text (
  document_id CHAR(36) NOT NULL PRIMARY KEY,
  workspace_id CHAR(36) NOT NULL,
  version_id CHAR(36) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  method VARCHAR(20) NOT NULL,
  extracted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_text_ws (workspace_id),
  FULLTEXT KEY ft_doc_text (body),
  CONSTRAINT fk_text_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- files that gave no text (or failed) are remembered per version so they are not retried every run
CREATE TABLE IF NOT EXISTS dms_doc_text_skip (
  version_id CHAR(36) NOT NULL PRIMARY KEY,
  reason VARCHAR(200) NOT NULL,
  at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

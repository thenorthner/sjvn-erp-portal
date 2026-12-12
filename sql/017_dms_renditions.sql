-- Preview copies (renditions) of Office and text files (DMS). The first time someone previews a DOCX, XLSX, PPTX,
-- TXT or CSV version, the server converts it to PDF with LibreOffice (dms/lib/rendition.php) and keeps that PDF
-- encrypted exactly like the original (own data key, wrapped with the master key). Later previews, and the
-- watermarked viewer for Restricted files, use the stored PDF. A rendition belongs to one version and goes with it
-- (its blob is shredded when the document is purged). A failed conversion is remembered for a day so a broken file
-- is not converted again on every click. Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_renditions (
  version_id CHAR(36) PRIMARY KEY,
  document_id CHAR(36) NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  status ENUM('ready','failed') NOT NULL,
  storage_key CHAR(64) NULL,
  wrapped_dek VARBINARY(128) NULL,
  sha256 CHAR(64) NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  pages INT UNSIGNED NULL,
  error VARCHAR(200) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_rend_doc (document_id),
  CONSTRAINT fk_rend_version FOREIGN KEY (version_id) REFERENCES dms_versions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DMS at organisation scale (all projects, all departments, up to about 1 TB):
--   chunked, resumable browser uploads and a full-text index for document search.
-- Run once after dms_setup.sql:  mysql -uroot sjvn < dms_bulk.sql   (MariaDB 10.6+)
USE sjvn;

-- One row per browser upload in progress. The bytes received so far are in <storage_dir>/uploads/<id>.part
-- (outside the web root, 0600). A finished upload goes through dms_ingest() like any other and the row is removed;
-- an abandoned one expires after 24 hours (removed by the next upload_start, or dms/cli/import.php --reap).
CREATE TABLE IF NOT EXISTS dms_upload_sessions (
  id CHAR(36) PRIMARY KEY,
  user_id INT NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  folder_id CHAR(36) NOT NULL,
  document_id CHAR(36) NULL,                 -- set: the upload becomes a new version of this document
  name VARCHAR(200) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL,
  received_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  title VARCHAR(250) NULL,
  classification VARCHAR(20) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  KEY ix_user (user_id),
  KEY ix_expires (expires_at),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_us_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Search over name, title, document number, type and tags without a full table scan (dms_search uses
-- MATCH ... AGAINST in boolean mode; words shorter than innodb_ft_min_token_size fall back to LIKE).
ALTER TABLE dms_documents ADD FULLTEXT INDEX IF NOT EXISTS ft_doc_meta (name, title, doc_number, doc_type, tags);

-- Bulk import bookkeeping: lets dms/cli/import.php resume a run and skip what it already stored.
CREATE TABLE IF NOT EXISTS dms_import_runs (
  id CHAR(36) PRIMARY KEY,
  source VARCHAR(500) NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  owner_id INT NOT NULL,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  imported INT NOT NULL DEFAULT 0,
  skipped INT NOT NULL DEFAULT 0,
  failed INT NOT NULL DEFAULT 0,
  bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  KEY ix_ws (workspace_id)
) ENGINE=InnoDB;

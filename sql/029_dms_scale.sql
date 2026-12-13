-- DMS at scale (docs/dms-operations.md): what thousands of people and a few lakh files need.
--   1. indexes for the newest-first lists and the year filter of search
--   2. per-person limits on heavy actions (search, ZIP, downloads): one row per person, action and minute
-- Safe to run again. Run cli/db_user.php --refresh afterwards (new table).
-- On a large dms_documents the two indexes are built online (ALGORITHM=INPLACE, LOCK=NONE): files stay usable.
USE sjvn;
SET NAMES utf8mb4;

-- 1. "newest first" in a department, and the document date for the year filter
ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_ws_updated (workspace_id, updated_at), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_ws_date (workspace_id, doc_date), ALGORITHM=INPLACE, LOCK=NONE;

-- 2. rate limits: how many times a person did an action in one minute (rows older than a day are removed by
--    dms/cli/purge.php); a counter only, never what was searched
CREATE TABLE IF NOT EXISTS dms_rate_limits (
  user_id   INT          NOT NULL,
  action    VARCHAR(32)  NOT NULL,
  minute    INT UNSIGNED NOT NULL,   -- UNIX time / 60
  hits      INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, action, minute),
  KEY ix_dms_rate_minute (minute),
  CONSTRAINT fk_dms_rate_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

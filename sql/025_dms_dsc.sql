-- DMS digital signature check (docs/dms-design.md 6.20): the result of checking a PDF version's DSC / eSign
-- signatures, kept per version (a version never changes) and redone when the trusted CA file changes.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_dsc_checks (
  version_id  CHAR(36)    NOT NULL PRIMARY KEY,
  result      MEDIUMTEXT  NOT NULL,              -- JSON: signatures, changed_after, ca
  ca_tag      VARCHAR(16) NOT NULL DEFAULT '',   -- which CA file it was checked against ('' = none)
  checked_at  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_dms_dsc_version FOREIGN KEY (version_id) REFERENCES dms_versions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

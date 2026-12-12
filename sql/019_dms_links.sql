-- Related documents (DMS, dms/lib/links.php): a link from one file to another, with what the link means
-- ("replaces", "amends", ...). A link is shown only to someone who can see both files; it goes when either file is
-- purged (ON DELETE CASCADE) and is hidden while either is in the recycle bin. Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_doc_links (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  from_id CHAR(36) NOT NULL,
  to_id CHAR(36) NOT NULL,
  kind ENUM('related','supersedes','amends','replies_to','attachment_of') NOT NULL DEFAULT 'related',
  note VARCHAR(200) NULL,
  created_by INT NULL,
  created_at DATETIME(6) NOT NULL,          -- UTC
  -- one link per pair whichever way round: the smaller id and the larger, set by dms/lib/links.php (MariaDB
  -- does not allow a generated column over columns with ON DELETE CASCADE)
  pair_a CHAR(36) NOT NULL,
  pair_b CHAR(36) NOT NULL,
  UNIQUE KEY ux_link_pair (pair_a, pair_b),
  KEY ix_link_from (from_id),
  KEY ix_link_to (to_id),
  CONSTRAINT fk_link_from FOREIGN KEY (from_id) REFERENCES dms_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_link_to FOREIGN KEY (to_id) REFERENCES dms_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_link_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_link_self CHECK (from_id <> to_id),
  CONSTRAINT ck_link_pair CHECK (pair_a < pair_b AND ((pair_a = from_id AND pair_b = to_id) OR (pair_a = to_id AND pair_b = from_id)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

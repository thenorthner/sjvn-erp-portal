-- Sharing one file with a named SJVN employee outside its department (DMS, dms/lib/shares.php, docs/dms-design.md 6.10).
-- Only the Dept Admin shares; every share has a reason and an end date (at most 90 days) and can be ended early.
-- It gives read access to that one file only: details and preview, and download only if chosen (never for
-- Confidential files). Restricted files are never shared; a share stops working if the file becomes Restricted.
-- Ended shares keep their row (who ended it, when). Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_shares (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  document_id CHAR(36) NOT NULL,
  user_id INT NOT NULL,                     -- the person it is shared with
  can_download TINYINT(1) NOT NULL DEFAULT 0,
  reason VARCHAR(300) NOT NULL,
  shared_by INT NULL,
  created_at DATETIME(6) NOT NULL,          -- UTC
  expires_at DATETIME(6) NOT NULL,          -- UTC
  revoked_at DATETIME(6) NULL,
  revoked_by INT NULL,
  KEY ix_share_user (user_id, expires_at),
  KEY ix_share_doc (document_id),
  CONSTRAINT fk_share_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_share_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_share_by FOREIGN KEY (shared_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_share_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comments on documents, with @mentions (DMS, dms/lib/comments.php). Only people who can open a file's content
-- see and write its comments; only such people can be mentioned, and each mention is a notification that opens
-- the file. A removed comment keeps its row (who removed it and when) and is shown as removed. Comments go with
-- the document when it is purged (ON DELETE CASCADE). Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_comments (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  document_id CHAR(36) NOT NULL,
  user_id INT NOT NULL,
  version_no INT NULL,                      -- the version that was current when the comment was written
  body TEXT NOT NULL,
  created_at DATETIME(6) NOT NULL,          -- UTC
  deleted_at DATETIME(6) NULL,
  deleted_by INT NULL,
  KEY ix_comment_doc (document_id, id),
  CONSTRAINT fk_comment_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_comment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dms_comment_mentions (
  comment_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  PRIMARY KEY (comment_id, user_id),
  KEY ix_mention_user (user_id),
  CONSTRAINT fk_mention_comment FOREIGN KEY (comment_id) REFERENCES dms_comments(id) ON DELETE CASCADE,
  CONSTRAINT fk_mention_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a notification can point at a file (mentions and comments open it from the Notifications list)
ALTER TABLE dms_notifications ADD COLUMN IF NOT EXISTS document_id CHAR(36) NULL;

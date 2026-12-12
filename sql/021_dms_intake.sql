-- Documents that arrive by email or from a network scanner (DMS, dms/lib/intake.php, dms/cli/intake.php,
-- docs/dms-design.md 6.13). The Dept Admin sets up an intake channel: an email address or a scanner drop folder,
-- each with a random token and a target folder. dms/cli/intake.php (cron, every minute) picks up what arrived and
-- stores it through dms_ingest(), the same checks as a browser upload. The log keeps every file taken or refused.
-- Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_intake_channels (
  id CHAR(36) PRIMARY KEY,
  workspace_id CHAR(36) NOT NULL,
  kind ENUM('email','scanner') NOT NULL,
  name VARCHAR(80) NOT NULL,                      -- "Finance mailbox", "Ricoh, 3rd floor"
  token CHAR(20) NOT NULL,                        -- random, lower-case letters and digits: in the address or the folder name
  folder_id CHAR(36) NOT NULL,                    -- where the files go
  classification ENUM('public','internal','confidential') NOT NULL DEFAULT 'internal',
  status ENUM('active','paused') NOT NULL DEFAULT 'active',
  created_by INT NULL,                            -- a scanner's files are owned by this Dept Admin
  created_at DATETIME(6) NOT NULL,                -- UTC
  last_used_at DATETIME(6) NULL,
  removed_at DATETIME(6) NULL,
  UNIQUE KEY uq_intake_token (token),
  KEY ix_intake_ws (workspace_id, removed_at),
  CONSTRAINT fk_intake_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE RESTRICT,
  CONSTRAINT fk_intake_folder FOREIGN KEY (folder_id) REFERENCES dms_folders(id) ON DELETE RESTRICT,
  CONSTRAINT fk_intake_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dms_intake_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  channel_id CHAR(36) NULL,                       -- NULL: an email to an address that is not (or no longer) a channel
  workspace_id CHAR(36) NULL,
  received_at DATETIME(6) NOT NULL,               -- UTC
  sender VARCHAR(255) NULL,                       -- the From address of an email
  subject VARCHAR(250) NULL,
  message_id VARCHAR(255) NULL,                   -- an email delivered twice is taken once
  file_name VARCHAR(200) NULL,
  result ENUM('imported','refused') NOT NULL,
  reason VARCHAR(300) NULL,
  document_id CHAR(36) NULL,
  user_id INT NULL,                               -- whose name the file was stored under
  KEY ix_ilog_ws (workspace_id, received_at),
  KEY ix_ilog_msg (channel_id, message_id),
  CONSTRAINT fk_ilog_channel FOREIGN KEY (channel_id) REFERENCES dms_intake_channels(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

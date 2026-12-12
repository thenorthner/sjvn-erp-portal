-- SJVN DMS module schema (MariaDB 10.6+ / MySQL 8). Run after setup.sql:  mysql -uroot sjvn < dms_setup.sql
-- Isolation unit = workspace (project + department). Every content table carries workspace_id.
USE sjvn;

CREATE TABLE IF NOT EXISTS dms_settings (
  k VARCHAR(64) PRIMARY KEY,
  v VARCHAR(255) NOT NULL
) ENGINE=InnoDB;
INSERT IGNORE INTO dms_settings (k, v) VALUES ('org_quota_bytes', '1099511627776'); -- 1 TiB org pool

CREATE TABLE IF NOT EXISTS dms_projects (
  id CHAR(36) PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  quota_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  project_admin_reads_content TINYINT(1) NOT NULL DEFAULT 0,  -- policy decision, off by default
  status ENUM('active','closed') NOT NULL DEFAULT 'active',   -- closed = every workspace read-only
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dms_workspaces (
  id CHAR(36) PRIMARY KEY,
  project_id CHAR(36) NOT NULL,
  department VARCHAR(100) NOT NULL,
  quota_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  used_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,       -- every version + recycle bin, until purged
  reserved_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- uploads in flight
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ws (project_id, department),
  CONSTRAINT fk_ws_project FOREIGN KEY (project_id) REFERENCES dms_projects(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Super Admin = users.role 'admin' (IT). Everything else is assigned here.
CREATE TABLE IF NOT EXISTS dms_role_assignments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  role ENUM('project_admin','dept_admin','contributor','viewer','auditor') NOT NULL,
  project_id CHAR(36) NULL,
  workspace_id CHAR(36) NULL,
  scope_key VARCHAR(80) NOT NULL,          -- "<project_id|->:<workspace_id|->", set by the app (MariaDB refuses a generated column over FK columns)
  granted_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_assign (user_id, role, scope_key),
  KEY ix_ws (workspace_id),
  CONSTRAINT fk_ra_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ra_project FOREIGN KEY (project_id) REFERENCES dms_projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_ra_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Folder tree: adjacency list (parent_id) + materialized path of ids ("/rootid/childid/") for subtree moves,
-- ancestor walks and deny inheritance in one indexed query. Depth is bounded (config max_folder_depth).
CREATE TABLE IF NOT EXISTS dms_folders (
  id CHAR(36) PRIMARY KEY,
  workspace_id CHAR(36) NOT NULL,
  parent_id VARCHAR(36) NULL,              -- NULL only for the workspace root
  name VARCHAR(120) NOT NULL,
  path VARCHAR(400) NOT NULL,              -- "/<root>/<...>/<self>/"
  depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
  inherit_perms TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by INT NULL,
  name_lc VARCHAR(120) AS (LOWER(name)) PERSISTENT,
  parent_key VARCHAR(36) AS (IFNULL(parent_id, '')) PERSISTENT,
  alive TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) PERSISTENT,
  UNIQUE KEY uq_folder_name (workspace_id, parent_key, name_lc, alive),
  KEY ix_path (workspace_id, path),
  KEY ix_parent (parent_id),
  CONSTRAINT fk_f_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dms_documents (
  id CHAR(36) PRIMARY KEY,
  workspace_id CHAR(36) NOT NULL,
  folder_id CHAR(36) NOT NULL,
  name VARCHAR(200) NOT NULL,
  title VARCHAR(250) NULL,
  doc_number VARCHAR(80) NULL,
  doc_type VARCHAR(60) NULL,
  doc_date DATE NULL,
  tags VARCHAR(500) NULL,
  classification ENUM('public','internal','confidential','restricted') NOT NULL DEFAULT 'internal',
  owner_id INT NULL,
  current_version_id CHAR(36) NULL,
  status ENUM('scanning','available','quarantined') NOT NULL DEFAULT 'scanning',
  locked_by INT NULL,
  locked_at DATETIME NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,      -- current version
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by INT NULL,
  name_lc VARCHAR(200) AS (LOWER(name)) PERSISTENT,
  alive TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) PERSISTENT,
  UNIQUE KEY uq_doc_name (folder_id, name_lc, alive),
  KEY ix_ws_folder (workspace_id, folder_id, deleted_at),
  KEY ix_ws_name (workspace_id, name_lc),
  CONSTRAINT fk_d_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE RESTRICT,
  CONSTRAINT fk_d_folder FOREIGN KEY (folder_id) REFERENCES dms_folders(id) ON DELETE RESTRICT,
  CONSTRAINT fk_d_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_d_lock FOREIGN KEY (locked_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dms_versions (
  id CHAR(36) PRIMARY KEY,
  document_id CHAR(36) NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  version_no INT UNSIGNED NOT NULL,
  storage_key CHAR(64) NOT NULL UNIQUE,     -- random; the original filename is never on disk
  size_bytes BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,                 -- of the plaintext
  mime VARCHAR(120) NOT NULL,
  ext VARCHAR(10) NOT NULL,
  wrapped_dek VARBINARY(128) NOT NULL,      -- per-file key, wrapped by the master key (envelope encryption)
  scan_status ENUM('pending','clean','infected','not_scanned') NOT NULL DEFAULT 'pending',
  uploaded_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ver (document_id, version_no),
  KEY ix_sha (workspace_id, sha256),
  CONSTRAINT fk_v_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_v_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Folder ACL entries. principal_type 'role' uses a workspace role name; 'user' a users.id.
-- Explicit DENY always beats ALLOW; denies inherit down the tree even through inherit_perms=0.
CREATE TABLE IF NOT EXISTS dms_acl (
  id INT AUTO_INCREMENT PRIMARY KEY,
  folder_id CHAR(36) NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  principal_type ENUM('user','role') NOT NULL,
  principal VARCHAR(40) NOT NULL,
  perms INT UNSIGNED NOT NULL,
  effect ENUM('allow','deny') NOT NULL,
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_acl (folder_id, principal_type, principal, effect),
  KEY ix_ws (workspace_id),
  CONSTRAINT fk_acl_folder FOREIGN KEY (folder_id) REFERENCES dms_folders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dms_break_glass (
  id CHAR(36) PRIMARY KEY,
  requester_id INT NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  reason TEXT NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  approver_id INT NULL,
  decided_at DATETIME NULL,
  expires_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_req (requester_id, workspace_id, status),
  CONSTRAINT fk_bg_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dms_notifications (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  kind VARCHAR(40) NOT NULL,
  message VARCHAR(500) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_user (user_id, is_read),
  CONSTRAINT fk_n_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Append-only, hash-chained audit log. hash = sha256(prev_hash || canonical row). Triggers refuse UPDATE/DELETE.
CREATE TABLE IF NOT EXISTS dms_audit_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  ts DATETIME(6) NOT NULL,
  user_id INT NULL,
  user_role VARCHAR(40) NULL,
  action VARCHAR(40) NOT NULL,
  object_type VARCHAR(20) NULL,
  object_id VARCHAR(64) NULL,
  workspace_id CHAR(36) NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  result ENUM('success','denied','error') NOT NULL,
  detail VARCHAR(1000) NULL,
  prev_hash CHAR(64) NOT NULL,
  hash CHAR(64) NOT NULL,
  KEY ix_user_action (user_id, action, ts),
  KEY ix_ws_ts (workspace_id, ts),
  KEY ix_obj (object_id),
  KEY ix_ts (ts)
) ENGINE=InnoDB;

DELIMITER //
DROP TRIGGER IF EXISTS dms_audit_no_update //
CREATE TRIGGER dms_audit_no_update BEFORE UPDATE ON dms_audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'dms_audit_log is append-only' //
DROP TRIGGER IF EXISTS dms_audit_no_delete //
CREATE TRIGGER dms_audit_no_delete BEFORE DELETE ON dms_audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'dms_audit_log is append-only' //
DELIMITER ;

-- When a portal role last changed (break-glass approvers must have held admin for a while: two-person rule).
ALTER TABLE users ADD COLUMN IF NOT EXISTS role_changed_at DATETIME NULL;

-- Audit rows from alg=2 on are HMAC-SHA256 under a key derived from the master key (alg=1 = legacy plain SHA-256).
ALTER TABLE dms_audit_log ADD COLUMN IF NOT EXISTS alg TINYINT NOT NULL DEFAULT 1 AFTER detail;

-- Who created / last promoted a portal account (a Super Admin may not grant content roles to, or have break-glass
-- approved by, an account they made or promoted themselves).
ALTER TABLE users ADD COLUMN IF NOT EXISTS created_by INT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS role_changed_by INT NULL;

-- Second-factor brute-force limit and one-time use of TOTP codes.
ALTER TABLE users ADD COLUMN IF NOT EXISTS otp_failures INT NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN IF NOT EXISTS otp_locked_until DATETIME NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS otp_last_step BIGINT NULL;

-- One row per in-flight quota reservation, so a reservation left by a killed worker can be reaped
-- (dms/cli/purge.php) instead of blocking uploads for ever.
CREATE TABLE IF NOT EXISTS dms_quota_reservations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  workspace_id CHAR(36) NOT NULL,
  bytes BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_ws (workspace_id),
  KEY ix_created (created_at)
) ENGINE=InnoDB;

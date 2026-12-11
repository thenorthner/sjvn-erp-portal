-- Users are deactivated, not deleted: the account, its audit history and its DMS records stay; sign-in is refused and
-- every open session ends. An admin can reactivate it. Delete stays possible only for a deactivated account.
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  ADD COLUMN IF NOT EXISTS deactivated_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS deactivated_by INT NULL,
  ADD COLUMN IF NOT EXISTS deactivation_reason VARCHAR(300) NULL,
  ADD COLUMN IF NOT EXISTS import_batch VARCHAR(40) NULL;
ALTER TABLE users ADD INDEX IF NOT EXISTS idx_users_status (status);

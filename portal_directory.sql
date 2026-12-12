-- Employee directory: each person decides whether colleagues see their mobile number (default: shown).
ALTER TABLE users ADD COLUMN IF NOT EXISTS phone_in_directory TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE users ADD INDEX IF NOT EXISTS ix_users_dir (status, department, name);

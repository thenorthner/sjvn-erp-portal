-- Forgot password: one-time reset links (only the SHA-256 of the token is stored) and password-change time
CREATE TABLE IF NOT EXISTS password_resets (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  email_tried VARCHAR(150) NOT NULL,
  token_hash CHAR(64) NULL,
  ip VARCHAR(45) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NULL,
  used_at DATETIME NULL,
  UNIQUE KEY uq_pr_token (token_hash),
  KEY idx_pr_email (email_tried, created_at),
  KEY idx_pr_ip (ip, created_at),
  KEY idx_pr_user (user_id),
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE users ADD COLUMN IF NOT EXISTS pw_changed_at DATETIME(6) NULL;   -- microseconds: a session started in the same second as a change is still told apart

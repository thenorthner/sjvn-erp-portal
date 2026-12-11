-- Password attempt limits for login.php
-- per account: 5 wrong passwords in a row pause password sign-in for 15 minutes
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS pw_failures INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS pw_locked_until DATETIME NULL;
-- per network address: 40 wrong passwords in 15 minutes (any accounts) pause sign-in from that address
CREATE TABLE IF NOT EXISTS login_ip_failures (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  ts DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_lif_ip_ts (ip, ts),
  KEY idx_lif_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

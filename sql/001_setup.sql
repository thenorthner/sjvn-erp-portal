-- Local dev setup for sjvn (schema inferred from the PHP code)
-- Local dev test logins only: admin@sjvn.test and user@sjvn.test, password 123456. Never load this seed on a real server.
-- (To make a hash: php -r "echo password_hash('your-password', PASSWORD_DEFAULT);")
CREATE DATABASE IF NOT EXISTS sjvn CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE sjvn;
CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  employee_id VARCHAR(50) NOT NULL,
  phone VARCHAR(20),
  email VARCHAR(150) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  department VARCHAR(100),
  role ENUM('admin','user') NOT NULL DEFAULT 'user',
  totp_secret VARCHAR(64) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
INSERT IGNORE INTO users (name, employee_id, phone, email, password, department, role) VALUES
('Test Admin','ADM001','9999999999','admin@sjvn.test','$2y$12$rE4QrARPDga.zVFVikPbW.DhiELKeNz0WfU8vkSJKurMFgj3Dx45q','ALL','admin'),
('Test User','EMP001','8888888888','user@sjvn.test','$2y$12$rE4QrARPDga.zVFVikPbW.DhiELKeNz0WfU8vkSJKurMFgj3Dx45q','Finance','user');

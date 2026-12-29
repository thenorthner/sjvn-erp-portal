-- Feedback form (feedback.php): messages are kept on the portal and answered by the ERP & IT Applications Division
-- (feedback_admin.php). Before this, the form only opened the visitor's own email program.
-- Safe to run again. Run cli/db_user.php --refresh afterwards (new table).
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS portal_feedback (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT           NULL,               -- the signed-in sender; NULL when sent without signing in
  name        VARCHAR(120)  NOT NULL,
  email       VARCHAR(160)  NOT NULL,
  category    VARCHAR(60)   NOT NULL,
  message     VARCHAR(3000) NOT NULL,
  page        VARCHAR(200)  NULL,               -- the portal page the sender came from (path only)
  ip          VARCHAR(45)   NOT NULL,           -- only to limit how many messages one address can send
  created_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handled_at  DATETIME      NULL,
  handled_by  INT           NULL,
  KEY ix_feedback_ip (ip, created_at),
  KEY ix_feedback_open (handled_at, id),
  CONSTRAINT fk_feedback_user    FOREIGN KEY (user_id)    REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_feedback_handler FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

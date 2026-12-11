-- User manuals: each signed-in user's saved manuals, and "Was this helpful?" answers (one per user per manual,
-- changeable; an optional comment says what was missing). manual_key is the key in partials/manuals_data.php.
CREATE TABLE IF NOT EXISTS manual_favourites (
  user_id    INT NOT NULL,
  manual_key VARCHAR(80) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, manual_key),
  KEY idx_mf_key (manual_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS manual_feedback (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  manual_key VARCHAR(80) NOT NULL,
  user_id    INT NOT NULL,
  helpful    TINYINT(1) NOT NULL,
  comment    VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mfb_user (user_id, manual_key),
  KEY idx_mfb_key (manual_key, helpful)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

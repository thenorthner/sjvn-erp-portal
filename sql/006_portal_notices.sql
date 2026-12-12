-- Notice board: circulars, ERP downtime, new manuals and general notices, posted by ERP admins.
-- audience 'public' shows to everyone, 'staff' only to signed-in users. A notice shows from publish_at
-- until expires_at (NULL = no end) unless archived.
CREATE TABLE IF NOT EXISTS notices (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title        VARCHAR(160)  NOT NULL,
  body         TEXT          NOT NULL,
  category     ENUM('circular','downtime','manual','general') NOT NULL DEFAULT 'general',
  audience     ENUM('public','staff') NOT NULL DEFAULT 'staff',
  link_url     VARCHAR(300)  NULL,
  pinned       TINYINT(1)    NOT NULL DEFAULT 0,
  publish_at   DATETIME      NOT NULL,
  expires_at   DATETIME      NULL,
  archived_at  DATETIME      NULL,
  created_by   INT           NULL,
  created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by   INT           NULL,
  updated_at   DATETIME      NULL,
  KEY idx_live (archived_at, publish_at, expires_at),
  KEY idx_cat (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

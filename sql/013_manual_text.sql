-- Search inside the SAP user manuals: the text of every page of every manual, filled by `php cli/manuals_index.php`.
-- One row per manual file (not per library entry: two entries may share one file) and one row per page, so a search
-- result can open the manual at the page it was found on. Safe to run again.
USE sjvn;

CREATE TABLE IF NOT EXISTS manual_files (
  path VARCHAR(255) COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,          -- as in partials/manuals_data.php, e.g. 'pdf/Asset create'
  sig VARCHAR(80) NOT NULL,                        -- size|mtime of the file when indexed: a changed file is indexed again
  pages SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  method ENUM('text','ocr','none') NOT NULL,       -- none: no text could be read (the file is still listed by name)
  chars INT UNSIGNED NOT NULL DEFAULT 0,
  indexed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS manual_pages (
  path VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
  page SMALLINT UNSIGNED NOT NULL,                 -- 1-based, as the PDF viewer counts (#page=N)
  is_toc TINYINT(1) NOT NULL DEFAULT 0,            -- a contents page: ranked below the page the contents point to
  body MEDIUMTEXT NOT NULL,
  PRIMARY KEY (path, page),
  FULLTEXT KEY ft_manual_body (body),
  CONSTRAINT fk_manual_pages_file FOREIGN KEY (path) REFERENCES manual_files(path) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

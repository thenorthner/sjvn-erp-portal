-- DMS findability (docs/dms-design.md 6.4b): what makes plant files quick to find and to complete.
--   1. type field values (MDCC number, supplier, PO reference, ...) in the full-text index, through a generated column
--   2. saved searches, per person
--   3. the document types each folder should hold (a checklist that shows what is missing)
--   4. a folder template per project, chosen by kind of plant
-- Safe to run again. Run cli/db_user.php --refresh afterwards (new tables).
USE sjvn;
SET NAMES utf8mb4;

-- 1. the values of dms_documents.type_fields (JSON) as plain words: keys, quotes, braces and commas taken out
ALTER TABLE dms_documents ADD COLUMN IF NOT EXISTS fields_text VARCHAR(2000)
  AS (TRIM(REGEXP_REPLACE(REGEXP_REPLACE(COALESCE(type_fields, ''), '"[A-Za-z0-9_]+"\\s*:', ' '), '[{}\\[\\]",]+', ' '))) STORED;
-- the search's full-text index gets the new column (the code checks which columns the index has)
SET @has := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'dms_documents'
             AND index_name = 'ft_doc_meta' AND column_name = 'fields_text');
SET @sql := IF(@has = 0, 'ALTER TABLE dms_documents DROP INDEX IF EXISTS ft_doc_meta, ADD FULLTEXT INDEX ft_doc_meta (name, title, doc_number, doc_type, tags, fields_text)', 'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. saved searches: the words and filters of a search, under a name the person chose
CREATE TABLE IF NOT EXISTS dms_saved_searches (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT          NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  params      VARCHAR(1000) NOT NULL,   -- JSON: q, type, expiring, year, field, value, scope
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dms_saved_search (user_id, name),
  CONSTRAINT fk_dms_saved_search_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. the checklist: document types a folder (and the folders inside it) should hold; set by the Dept Admin
CREATE TABLE IF NOT EXISTS dms_folder_requirements (
  folder_id   CHAR(36)    NOT NULL,
  type_code   VARCHAR(8)  NOT NULL,
  created_by  INT         NULL,
  created_at  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (folder_id, type_code),
  CONSTRAINT fk_dms_req_folder FOREIGN KEY (folder_id) REFERENCES dms_folders (id) ON DELETE CASCADE,
  CONSTRAINT fk_dms_req_type FOREIGN KEY (type_code) REFERENCES dms_doc_types (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. which folder template new departments of a project start with (dms/config.php folder_templates)
ALTER TABLE dms_projects ADD COLUMN IF NOT EXISTS folder_template VARCHAR(20) NOT NULL DEFAULT 'standard';

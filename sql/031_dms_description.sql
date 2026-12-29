-- DMS: a description on every document, next to its title, and in the search's full-text index.
-- Safe to run again. Update the portal's code first: older code does not know the new index and its search stops.
-- Rebuilding the index on a large dms_documents takes a while: run it outside office hours.
USE sjvn;
SET NAMES utf8mb4;

ALTER TABLE dms_documents ADD COLUMN IF NOT EXISTS description VARCHAR(1000) NULL AFTER title;
-- the code checks which columns the index has
SET @has := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'dms_documents'
             AND index_name = 'ft_doc_meta' AND column_name = 'description');
SET @sql := IF(@has = 0, 'ALTER TABLE dms_documents DROP INDEX IF EXISTS ft_doc_meta, ADD FULLTEXT INDEX ft_doc_meta (name, title, doc_number, doc_type, tags, fields_text, description)', 'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

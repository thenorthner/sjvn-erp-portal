-- DMS search-text progress (docs/dms-design.md 6.4a): how far dms/cli/textindex.php has got with the version it is
-- reading now, so the file's details can show "Reading scanned pages: 37 of 120" with a progress bar.
-- One row per version while it is being read; the row is removed when the reading ends (text stored, no text found,
-- or failed). A row not updated for 15 minutes is treated as a stopped run and shown as waiting.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_ocr_progress (
  version_id   CHAR(36)  NOT NULL PRIMARY KEY,
  document_id  CHAR(36)  NOT NULL,
  pages_done   INT       NOT NULL DEFAULT 0,   -- scanned pages read so far
  pages_total  INT       NOT NULL DEFAULT 0,   -- scanned pages to read (0: not known yet, or not a scanned PDF)
  started_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_dms_ocr_progress_doc (document_id),
  CONSTRAINT fk_dms_ocr_progress_version FOREIGN KEY (version_id) REFERENCES dms_versions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

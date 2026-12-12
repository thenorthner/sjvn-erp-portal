-- Document types, automatic document numbers and type-specific fields (DMS).
-- A document type (Drawing, Contract, ...) has a short code and its own fields. When a document is given a type,
-- it gets the next number of its series, for example SJVN/NJHPS/CIV/DRG/2026/0042:
--   SJVN / project code / department code / type code / year (IST, when the number is given) / running number.
-- The running number counts per project, department code, type and year, so numbers never repeat. A number,
-- once given, never changes: it stays with the document even if a Dept Admin later corrects its type.
-- A date field marked "expiry" (contract end, bank guarantee validity, ...) is copied into dms_documents.expires_on,
-- which the "Expiring" filter and dms/cli/expiry_reminders.php use. Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;   -- the type labels contain ₹

CREATE TABLE IF NOT EXISTS dms_doc_types (
  code VARCHAR(8) PRIMARY KEY,                 -- in the document number: DRG, CON, ...
  label VARCHAR(60) NOT NULL,                  -- stored in dms_documents.doc_type (retention rules match on it)
  fields TEXT NOT NULL,                        -- JSON list: [{key, label, kind: text|number|money|date|select, options?, required?, expiry?}]
  sort SMALLINT NOT NULL DEFAULT 100,
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_type_label (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO dms_doc_types (code, label, sort, fields) VALUES
 ('DRG', 'Drawing', 10, '[{"key":"revision","label":"Revision","kind":"text","required":true},{"key":"sheet_no","label":"Sheet number","kind":"text"},{"key":"discipline","label":"Discipline","kind":"select","options":["Civil","Electrical","Mechanical","Hydro-mechanical","Instrumentation","Other"]},{"key":"drawing_status","label":"Drawing status","kind":"select","options":["For approval","Approved for construction","As built","Superseded"]}]'),
 ('CON', 'Contract', 20, '[{"key":"vendor","label":"Vendor or contractor","kind":"text","required":true},{"key":"contract_ref","label":"Contract or LoA reference","kind":"text"},{"key":"contract_value","label":"Contract value (₹)","kind":"money"},{"key":"start_date","label":"Start date","kind":"date"},{"key":"end_date","label":"End date","kind":"date","expiry":true}]'),
 ('BG',  'Bank guarantee', 30, '[{"key":"bg_no","label":"Guarantee number","kind":"text","required":true},{"key":"bank","label":"Issuing bank","kind":"text","required":true},{"key":"amount","label":"Amount (₹)","kind":"money"},{"key":"in_favour_of","label":"Against contract","kind":"text"},{"key":"valid_until","label":"Valid until","kind":"date","required":true,"expiry":true},{"key":"claim_until","label":"Claim period ends","kind":"date"}]'),
 ('MOM', 'Minutes of meeting', 40, '[{"key":"meeting_date","label":"Meeting date","kind":"date","required":true},{"key":"chaired_by","label":"Chaired by","kind":"text"},{"key":"venue","label":"Venue","kind":"text"}]'),
 ('LTR', 'Letter', 50, '[{"key":"direction","label":"Incoming or outgoing","kind":"select","options":["Incoming","Outgoing"],"required":true},{"key":"reference_no","label":"Their reference number","kind":"text"},{"key":"party","label":"From or to","kind":"text"}]'),
 ('NOTE','Office note', 60, '[{"key":"file_no","label":"File number","kind":"text"},{"key":"subject","label":"Subject","kind":"text"}]'),
 ('RPT', 'Report', 70, '[{"key":"period","label":"Period covered","kind":"text"},{"key":"prepared_by","label":"Prepared by","kind":"text"}]'),
 ('CERT','Certificate or licence', 80, '[{"key":"issued_by","label":"Issued by","kind":"text","required":true},{"key":"cert_no","label":"Certificate number","kind":"text"},{"key":"valid_until","label":"Valid until","kind":"date","expiry":true}]');

-- the running number of each series: per project, department code, type and year (not per workspace, so two
-- departments that happen to share a code still never get the same number)
CREATE TABLE IF NOT EXISTS dms_doc_counters (
  project_id CHAR(36) NOT NULL,
  dept_code VARCHAR(8) NOT NULL,
  type_code VARCHAR(8) NOT NULL,
  year SMALLINT UNSIGNED NOT NULL,
  last_no INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (project_id, dept_code, type_code, year),
  CONSTRAINT fk_cnt_project FOREIGN KEY (project_id) REFERENCES dms_projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_cnt_type FOREIGN KEY (type_code) REFERENCES dms_doc_types(code) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- short department code used in numbers (CIV, FIN, ...). Filled below for known names; dms/lib/doctypes.php derives
-- one for any other department the first time a number is given, and stores it.
ALTER TABLE dms_workspaces ADD COLUMN IF NOT EXISTS dept_code VARCHAR(8) NULL;
UPDATE dms_workspaces SET dept_code = CASE LOWER(department)
    WHEN 'finance' THEN 'FIN' WHEN 'finance and accounts' THEN 'FIN' WHEN 'human resource' THEN 'HR' WHEN 'human resources' THEN 'HR'
    WHEN 'civil' THEN 'CIV' WHEN 'electrical' THEN 'ELE' WHEN 'mechanical' THEN 'MEC' WHEN 'contracts' THEN 'CNT'
    WHEN 'contracts and materials' THEN 'C&M' WHEN 'materials' THEN 'MM' WHEN 'information technology' THEN 'IT' WHEN 'it' THEN 'IT'
    WHEN 'legal' THEN 'LAW' WHEN 'planning' THEN 'PLG' WHEN 'environment' THEN 'ENV' WHEN 'safety' THEN 'SAF'
    WHEN 'operation and maintenance' THEN 'O&M' WHEN 'o&m' THEN 'O&M' WHEN 'design' THEN 'DES' WHEN 'geology' THEN 'GEO'
    WHEN 'vigilance' THEN 'VIG' WHEN 'corporate communication' THEN 'CC' WHEN 'company secretariat' THEN 'CS'
    ELSE dept_code END
WHERE dept_code IS NULL;

ALTER TABLE dms_documents
  ADD COLUMN IF NOT EXISTS type_fields TEXT NULL,          -- JSON object {field key: value} of the type's fields
  ADD COLUMN IF NOT EXISTS expires_on DATE NULL,           -- copied from the type's expiry field
  ADD COLUMN IF NOT EXISTS numbered_at DATETIME NULL;      -- when the automatic number was given (UTC)
ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_expiry (workspace_id, expires_on);
ALTER TABLE dms_documents ADD INDEX IF NOT EXISTS ix_doc_type_ws (workspace_id, doc_type);
-- a given number belongs to one document only
ALTER TABLE dms_documents ADD COLUMN IF NOT EXISTS auto_number VARCHAR(80) AS (IF(numbered_at IS NULL, NULL, doc_number)) PERSISTENT;
ALTER TABLE dms_documents ADD UNIQUE INDEX IF NOT EXISTS uq_doc_auto_number (auto_number);

-- reminders already sent, so each threshold is told once per expiry date (a changed date is told again)
CREATE TABLE IF NOT EXISTS dms_expiry_notices (
  document_id CHAR(36) NOT NULL,
  expires_on DATE NOT NULL,
  threshold SMALLINT NOT NULL,                 -- days before expiry: 30, 7, 0 (= expired)
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (document_id, expires_on, threshold),
  CONSTRAINT fk_exp_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

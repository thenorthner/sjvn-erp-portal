-- DMS document types for plant and project files (docs/dms-design.md 6.4): the Material Dispatch Clearance
-- Certificate (MDCC) and the acceptance letter, which every plant (hydro, solar, wind) keeps by the hundred.
-- Plant areas such as the CHP are folders, not types: one area holds many kinds of document.
-- Safe to run again (INSERT IGNORE): a type that is already there is left as it is.
USE sjvn;
SET NAMES utf8mb4;

INSERT IGNORE INTO dms_doc_types (code, label, sort, fields) VALUES
 ('MDCC', 'Material dispatch clearance (MDCC)', 82, '[{"key":"mdcc_no","label":"MDCC number","kind":"text","required":true},{"key":"supplier","label":"Supplier","kind":"text","required":true},{"key":"po_ref","label":"Purchase order or contract reference","kind":"text"},{"key":"material","label":"Material or equipment","kind":"text"},{"key":"issued_on","label":"Issued on","kind":"date"}]'),
 ('ACPT', 'Acceptance letter', 84, '[{"key":"letter_no","label":"Letter number","kind":"text","required":true},{"key":"issued_to","label":"Issued to","kind":"text","required":true},{"key":"contract_ref","label":"Contract or LoA reference","kind":"text"},{"key":"accepted_on","label":"Date of acceptance","kind":"date","required":true}]');

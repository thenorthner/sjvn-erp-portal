-- DMS signing key id (docs/dms-design.md 6.19): the audit chain, the audit anchors and the review seals record which
-- local key signed them, so the signing key can move off k1 (php dms/cli/keys.php new-signing-key).
USE sjvn;
SET NAMES utf8mb4;

-- alg 3 rows: HMAC with the key named here (alg 1 and 2 rows keep NULL: they are k1)
ALTER TABLE dms_audit_log ADD COLUMN IF NOT EXISTS key_id VARCHAR(8) NULL AFTER alg;
-- a seal signed by another key than k1 is stored as "<key id>:<hex>"
ALTER TABLE dms_reviews MODIFY seal VARCHAR(80) NULL;

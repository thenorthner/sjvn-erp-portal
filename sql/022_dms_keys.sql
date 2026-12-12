-- Key management (DMS, dms/lib/keys.php, dms/cli/keys.php, docs/dms-design.md 6.14).
-- A wrapped file key now names the key that wrapped it ("DMSK" | format | id length | id | wrapped key), so several
-- keys can be in use at once: a new key, or a key held in a KMS/HSM (HashiCorp Vault Transit), takes over new files
-- while `php dms/cli/keys.php rewrap` moves the old ones across. A Vault ciphertext is longer than a local one, so
-- the columns grow. Older rows (60 bytes, no header) were wrapped by the original master key, "k1".
-- Safe to run more than once.
USE sjvn;
SET NAMES utf8mb4;

ALTER TABLE dms_versions MODIFY wrapped_dek VARBINARY(512) NOT NULL;
ALTER TABLE dms_renditions MODIFY wrapped_dek VARBINARY(512) NULL;

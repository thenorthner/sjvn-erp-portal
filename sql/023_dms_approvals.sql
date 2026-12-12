-- DMS two-person approval (docs/dms-design.md 6.18): a Super Admin's grant of the Project Admin or Auditor role,
-- and turning on "Project Admins may read department documents", wait for a second, independent Super Admin.
USE sjvn;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS dms_approvals (
  id            CHAR(36)     NOT NULL PRIMARY KEY,
  kind          ENUM('role_grant','project_reads') NOT NULL,
  user_id       INT          NULL,               -- role_grant: who gets the role
  role          VARCHAR(20)  NULL,               -- role_grant: project_admin | auditor
  project_id    CHAR(36)     NULL,               -- the project (NULL for an organisation-wide auditor)
  summary       VARCHAR(500) NOT NULL,
  status        ENUM('pending','approved','rejected','withdrawn','expired') NOT NULL DEFAULT 'pending',
  pending_key   VARCHAR(120) NULL,               -- set while pending: one open request per change
  requested_by  INT          NOT NULL,
  requested_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by    INT          NULL,
  decided_at    TIMESTAMP    NULL DEFAULT NULL,
  note          VARCHAR(500) NULL,
  UNIQUE KEY uq_dms_approvals_pending (pending_key),
  KEY ix_dms_approvals_status (status, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

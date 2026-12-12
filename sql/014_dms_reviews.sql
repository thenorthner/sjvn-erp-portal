-- Document review and approval workflow (DMS).
-- A review sends ONE version of a document to 1–10 reviewers, one after another (sequential) or all at once
-- (parallel). Every reviewer must approve; one rejection or one "return for changes" closes it.
-- Decisions are bound to the content: the review keeps the SHA-256 of the version it was started on, and a
-- decision is refused once the document's current content no longer has that hash (a new version was uploaded).
-- Names and employee IDs are copied in when the review starts, so the record still reads correctly after an
-- account is renamed or removed. All times are UTC. Every change is also written to the hash-chained audit log.
-- Safe to run more than once.
USE sjvn;

CREATE TABLE IF NOT EXISTS dms_reviews (
  id CHAR(36) PRIMARY KEY,
  document_id CHAR(36) NOT NULL,
  workspace_id CHAR(36) NOT NULL,
  version_id CHAR(36) NOT NULL,                 -- the version that was sent for review
  version_no INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,                     -- its content hash: decisions apply to this content only
  mode ENUM('sequential','parallel') NOT NULL,
  status ENUM('in_review','approved','rejected','returned','withdrawn','outdated') NOT NULL DEFAULT 'in_review',
  note VARCHAR(1000) NULL,                      -- the sender's message to the reviewers
  due_on DATE NULL,
  initiator_id INT NULL,
  initiator_name VARCHAR(120) NOT NULL,
  initiator_emp VARCHAR(50) NULL,
  created_at DATETIME(6) NOT NULL,
  closed_at DATETIME(6) NULL,
  closed_by INT NULL,
  closed_note VARCHAR(1000) NULL,               -- why it was withdrawn or became outdated
  seal CHAR(64) NULL,                           -- HMAC of the closed record (see dms/lib/review.php)
  open_flag TINYINT AS (IF(status = 'in_review', 1, NULL)) PERSISTENT,
  UNIQUE KEY uq_review_open (document_id, open_flag),   -- at most one open review per document
  KEY ix_review_doc (document_id, created_at),
  KEY ix_review_ws (workspace_id, status),
  KEY ix_review_init (initiator_id, status, created_at),
  CONSTRAINT fk_rv_doc FOREIGN KEY (document_id) REFERENCES dms_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_rv_ws FOREIGN KEY (workspace_id) REFERENCES dms_workspaces(id) ON DELETE CASCADE,
  CONSTRAINT fk_rv_init FOREIGN KEY (initiator_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_rv_closer FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dms_review_steps (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  review_id CHAR(36) NOT NULL,
  seq TINYINT UNSIGNED NOT NULL,                -- order in which reviewers act (sequential); display order (parallel)
  reviewer_id INT NULL,
  reviewer_name VARCHAR(120) NOT NULL,
  reviewer_emp VARCHAR(50) NULL,
  -- waiting: not their turn yet · pending: their decision is needed · approved / rejected / returned: decided ·
  -- skipped: the review closed before they acted
  state ENUM('waiting','pending','approved','rejected','returned','skipped') NOT NULL,
  remark VARCHAR(1000) NULL,
  acted_at DATETIME(6) NULL,
  turn_at DATETIME(6) NULL,                     -- when it became their turn (for "waiting since")
  reassigned_note VARCHAR(400) NULL,            -- "Reassigned from <name> by <name>: <reason>"
  UNIQUE KEY uq_step_seq (review_id, seq),
  UNIQUE KEY uq_step_user (review_id, reviewer_id),
  KEY ix_step_inbox (reviewer_id, state),
  CONSTRAINT fk_rs_review FOREIGN KEY (review_id) REFERENCES dms_reviews(id) ON DELETE CASCADE,
  CONSTRAINT fk_rs_user FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

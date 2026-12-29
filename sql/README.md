# Database migrations

Run each file once, in file-name order. Every file is idempotent (`IF NOT EXISTS` / `INSERT IGNORE`), so a re-run is safe.

```bash
mysql -uroot < sql/001_setup.sql          # creates the sjvn database
for f in sql/0[0-9][0-9]_*.sql; do [ "$f" = sql/001_setup.sql ] || mysql -uroot sjvn < "$f"; done
```

On a server, run them as the DBA, then give the portal's own account any new tables: `php cli/db_user.php --user=sjvn_app --refresh` (see `docs/deploy-web-server.md`, "Database account").

| File | What it adds | Was |
|---|---|---|
| `001_setup.sql` | Database, base `users` table, **two local test logins** (password `123456`: remove on a real server) | `setup.sql` |
| `002_dms_setup.sql` | Document Management System schema, audit-log triggers, extra `users` columns | `dms_setup.sql` |
| `003_portal_2fa.sql` | Two-factor (2FA) backup codes | `portal_2fa.sql` |
| `004_portal_login_limits.sql` | Failed sign-in throttling | `portal_login_limits.sql` |
| `005_portal_password_reset.sql` | Password reset tokens | `portal_password_reset.sql` |
| `006_portal_notices.sql` | Notice board | `portal_notices.sql` |
| `007_portal_manuals.sql` | Saved manuals and manual feedback | `portal_manuals.sql` |
| `008_portal_user_status.sql` | Account deactivation | `portal_user_status.sql` |
| `009_portal_directory.sql` | Employee directory fields | `portal_directory.sql` |
| `010_dms_bulk.sql` | DMS bulk import runs, resumable uploads, full-text index on document metadata | `dms_bulk.sql` |
| `011_dms_retention.sql` | DMS retention rules | `dms_retention.sql` |
| `012_dms_text.sql` | Text extracted from documents, for search inside files | `dms_text.sql` |
| `013_manual_text.sql` | Text of every user manual page, for search inside manuals (filled by `php cli/manuals_index.php`) | new |
| `014_dms_reviews.sql` | DMS review and approval workflow: reviews, review steps (see `docs/dms-design.md` 6.3) | new |
| `015_dms_doc_types.sql` | DMS document types with their own fields, automatic document numbers (`SJVN/<project>/<dept>/<type>/<year>/<nnnn>`), department codes, expiry dates and the reminder log (see `docs/dms-design.md` 6.4) | new |
| `016_dms_my_docs.sql` | DMS My documents: stars per person, index for "checked out by me" (see `docs/dms-design.md` 6.5) | new |
| `017_dms_renditions.sql` | DMS Office and text previews: encrypted PDF copies made with LibreOffice (see `docs/dms-design.md` 6.6) | new |
| `018_dms_comments.sql` | DMS comments and @mentions; `dms_notifications.document_id` (see `docs/dms-design.md` 6.8) | new |
| `019_dms_links.sql` | DMS related files: links between documents (see `docs/dms-design.md` 6.9) | new |
| `020_dms_shares.sql` | DMS sharing of one file with a named employee outside the department (see `docs/dms-design.md` 6.10) | new |
| `021_dms_intake.sql` | DMS email and scanner intake: intake channels and the intake log (see `docs/dms-design.md` 6.13) | new |
| `022_dms_keys.sql` | DMS encryption keys: `wrapped_dek` widened to 512 bytes for the key id header and Vault ciphertext (see `docs/dms-design.md` 6.14) | changes |
| `023_dms_approvals.sql` | DMS two-person approval: requests a second Super Admin approves (see `docs/dms-design.md` 6.18) | new |
| `024_dms_signing_key.sql` | DMS signing key id: `dms_audit_log.key_id` for alg 3 rows, `dms_reviews.seal` widened for `kN:` seals (see `docs/dms-design.md` 6.19) | changes |
| `025_dms_dsc.sql` | DMS digital signature check: per-version results of checking a PDF's DSC / eSign signatures (see `docs/dms-design.md` 6.20) | new |
| `026_dms_doc_types_plant.sql` | DMS document types for plant files: MDCC and acceptance letter (see `docs/dms-design.md` 6.4) | new |
| `027_dms_ocr_progress.sql` | DMS search-text progress: how far the text index has read the file it is reading now, for the progress bar in the file's details (see `docs/dms-design.md` 6.4a). Run `cli/db_user.php --refresh` afterwards so the portal account gets the new table | new |
| `028_dms_findability.sql` | DMS findability: type field values in the search index (`fields_text`), saved searches, the folder checklist (`dms_folder_requirements`) and the project's folder template (see `docs/dms-design.md` 6.4b). Run `cli/db_user.php --refresh` afterwards so the portal account gets the new tables | new |
| `029_dms_scale.sql` | DMS at scale: indexes for newest-first lists and the year filter (built online), and `dms_rate_limits` for the per-person limits on heavy actions (see `docs/dms-operations.md`). Run `cli/db_user.php --refresh` afterwards so the portal account gets the new table | new |
| `030_portal_feedback.sql` | Feedback form messages, read in `feedback_admin.php`. Run `cli/db_user.php --refresh` afterwards so the portal account gets the new table | new |
| `031_dms_description.sql` | DMS: a description on every document, also in the search index. Update the code first; rebuilding the index on a large table takes a while, so run it outside office hours (see `docs/dms-design.md` 6.4) | changes |

Comments inside some files still name the old file names (for example "Run after setup.sql"); the table above maps them.

`php dms/cli/setup.php` applies `002_dms_setup.sql` itself, along with the DMS storage and key folders.

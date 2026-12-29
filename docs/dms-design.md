# SJVN Document Management System (DMS): Design and Security Document

For: PSU IT Committee, Information Security (CISO office), internal and external auditors.
Status: Phase 1 build, after the first and second security review rounds (section 1.5 lists the round-2 fixes). Date of this document: 11.12.2026.
Scope: the DMS module added to the existing SJVN ERP portal (PHP 8.5 + MariaDB, on-premises), and the portal files it touches (session, sign-in, user administration).

This document describes the code **as it is today**. Where something is planned but not built, it is marked **[Phase 2]** or **[Phase 3]**. Where a decision rests on something we have assumed and not confirmed with the organisation, it is marked **[ASSUMPTION]**. Where a legal or regulatory reference must be checked against the current version before sign-off, it is marked **[verify]**.

Source files referred to (paths are relative to the project root):

| File | What it is |
|---|---|
| `sql/002_dms_setup.sql` | Database schema (12 tables incl. `dms_quota_reservations`, 2 triggers) plus additive columns: `users.role_changed_at`, `users.created_by`, `users.role_changed_by`, `users.otp_failures`, `users.otp_locked_until`, `users.otp_last_step`, `dms_audit_log.alg` |
| `dms/config.php` | Settings; every value can come from an environment variable |
| `dms/config.local.php` | Developer-machine override (turns the antivirus requirement off). Must not exist on a server |
| `partials/session.php` | The **one** place a session is started, for portal pages and the DMS: cookie flags, strict mode, shared CSRF token (`portal_csrf_token`, `portal_csrf_ok`) |
| `db.php` | Portal DB connection (`$conn`) and `portal_require_admin()` for the admin-only portal endpoints |
| `dms/bootstrap.php` | Loaded by every DMS web entry point: output buffer, session, config, DB, user and roles (fresh from the DB), idle timeout, CSRF, security headers |
| `dms/portal_audit.php` | Lets legacy portal pages (login, logout, save_user, update, delete) write to the DMS audit log without the DMS bootstrap |
| `dms/lib/util.php` | UUIDs, JSON responses, 404 helper, client IP, name validation, notifications |
| `dms/lib/audit.php` | HMAC-chained audit log, chain verification, repeated-denial alert |
| `dms/lib/authz.php` | Permission bits (`DMS_P_*`), role baselines, `dms_folder_perms`, `dms_doc_perms`, `dms_grant_refusal`, account lineage (`dms_account_lineage`, `dms_accounts_linked`, `dms_bg_approver_refusal`), `dms_admin_too_new`, `dms_move_lifts_restrictions` |
| `dms/lib/quota.php` | Quota reservation (counter + `dms_quota_reservations` row), commit, release, `dms_quota_reap`, `dms_quota_reconcile`, threshold alerts |
| `dms/lib/storage.php` | Envelope encryption (DMS2 chunked format), blob storage, upload validation, antivirus |
| `dms/lib/repo.php` | The only way pages and APIs read folders and documents (permission-checked); purge (`dms_purge_document`, `dms_purge_folder`, both re-checking under row locks) |
| `dms_api.php` | Content JSON API (`?action=…`) |
| `dms_admin_api.php` | Administration and audit JSON API (`?action=…`) |
| `dms.php`, `dms_admin.php`, `dms_audit.php` + `assets/dms*.js`, `assets/dms*.css` | User interface pages (content, administration, audit) |
| `dms/cli/setup.php` | One-time setup from a terminal (`--new-key`, `--keys-only`; see 11.1) |
| `dms/cli/purge.php`, `rescan.php`, `verify_audit.php`, `erp_sync.php` | Scheduled jobs (CLI only; see 11.3). `purge.php` also reaps stale quota reservations and can reconcile quota counters |
| `sql/014_dms_reviews.sql`, `dms/lib/review.php`, `dms_review_api.php`, `dms_review_record.php`, `assets/dms-review.js`, `assets/dms-review.css` | Review and approval workflow: schema, rules, JSON API, printable sealed approval record, and the UI that plugs into `assets/dms.js` (section 6.3) |
| `sql/015_dms_doc_types.sql`, `dms/lib/doctypes.php`, `dms/cli/expiry_reminders.php` | Document types and their fields, automatic document numbers, expiry dates, type and expiry search filters, expiry reminders (section 6.4) |
| `sql/016_dms_my_docs.sql`, `dms/lib/mydocs.php` | My documents: checked out by me, starred, recently opened (section 6.5) |
| `sql/017_dms_renditions.sql`, `dms/lib/rendition.php` | Office and text previews: DOCX, XLSX, PPTX, TXT and CSV converted to an encrypted PDF copy with LibreOffice on first preview; also feeds the watermarked viewer (section 6.6) |
| `dms/lib/bulk.php` | Several files at once: classification per file and ZIP download (section 6.7). Moving and deleting several files reuse `move_doc` / `delete_doc` per file |
| `sql/018_dms_comments.sql`, `dms/lib/comments.php` | Comments on documents with @mentions; notifications that open the file (section 6.8) |
| `sql/019_dms_links.sql`, `dms/lib/links.php` | Related files: links between documents and what they mean (section 6.9) |
| `sql/020_dms_shares.sql`, `dms/lib/shares.php` | Sharing one file with a named employee outside the department, for a fixed time (section 6.10); `dms_doc_perms` asks `dms_share_bits` only when the person has no workspace rights |
| `dms/lib/compare.php` | Comparing the text of two versions, line by line with word marks (section 6.11); no table: nothing is stored |
| `dms/lib/reports.php` | The Reports view: a department's figures for its Dept Admin (section 6.12); no table: counted afresh from existing tables |
| `sql/025_dms_dsc.sql`, `dms/lib/dsc.php` | Digital signatures in PDFs (section 6.20): DSC / eSign signatures checked per version, signer and CA shown, changes after signing flagged |
| `sql/024_dms_signing_key.sql`, `dms/lib/keys.php` (signing), `dms/lib/audit.php` (alg 3) | Signing key id (section 6.19): audit rows, anchors, review seals and archive manifests name the key that signed them, so the signing key can move off k1 (`keys.php sign-with`) |
| `sql/023_dms_approvals.sql`, `dms/lib/approvals.php` | Two-person approval (section 6.18): a Super Admin's Project Admin / Auditor grant and turning on Project Admin reading wait for a second, independent Super Admin |
| `sql/022_dms_keys.sql`, `dms/lib/keys.php`, `dms/cli/keys.php` | Encryption keys (section 6.14): key ids in wrapped file keys, local keys and Vault Transit / HSM keys, rotation by rewrap, and the read-only key status for IT |
| `sql/021_dms_intake.sql`, `dms/lib/intake.php`, `dms/cli/intake.php` | Files that arrive by email or from a network scanner (section 6.13): intake channels, the intake log, the MIME reader and the cron job that stores what arrived |
| `dms/tests/run.php`, `call.php`, `reserve.php` | Main CLI test suite (22 tests, see section 10) |
| `dms/tests/regress_api.php`, `regress_repo.php`, `regress_ooxml.php`, `regress_portal.php` | Standalone regression suites for the review fixes (section 10) |
| `login.php`, `logout.php`, `load.php`, `save_user.php`, `update.php`, `delete.php`, `partials/signout.php` | Hardened portal files: OTP lockout and replay protection, POST + CSRF sign-out, admin-only user directory, account lineage columns, last-admin guards |

---

## 1. Decisions, assumptions and open questions

### 1.1 Decisions already taken

| # | Decision | Where it is enforced in code |
|---|---|---|
| D1 | **Stack:** reuse the existing PHP + MariaDB portal, on SJVN's own servers. No new runtime, no cloud service. Sign-in is the portal's existing password + TOTP two-factor login (`login.php`). | Whole module |
| D2 | **Isolation unit = workspace** = one project + one department (for example "NJHPS / Civil"). Every content table carries `workspace_id`. Nothing (folder move, document move, ACL entry, search) crosses a workspace. | `dms_setup.sql`; `move_folder` / `move_doc` refuse a target in another workspace; `dms_search` queries only workspaces the user can read |
| D3 | **Super Admin** = portal user with `users.role = 'admin'` (IT). Manages projects, quotas and roles, but **reads no content**. The only route to content is **break-glass**: a written reason (30+ characters), approval by a **second** Super Admin who has held the admin role for **at least 7 days**, valid for **2 hours**, read-only, every file opened is told to the workspace's Dept Admins. The requester must also have held the admin role for 7+ days, and requester and approver must not be linked by account lineage (11.1). A Super Admin can **never** hold a workspace or Project Admin role (only the auditor role, from a different, independent Super Admin), **cannot appoint a Dept Admin and cannot add workspace members**: content roles come only from a real Project Admin of the project (Dept Admins) or a Dept Admin (Contributors, Viewers). Nobody can grant any DMS role to themselves or to an account in their own account lineage. | `dms_ws_role` / `dms_ws_baseline` give a Super Admin bits only through `dms_break_glass_active`; `dms_grant_refusal`; `assign_role` (`dept_admin` needs `dms_is_project_admin`); `member_add` (no Super Admin path); `bg_request` / `bg_decide` / `bg_end` in `dms_admin_api.php` |
| D4 | **Project Admin** reads content **only** if the project flag `project_admin_reads_content = 1`. Default is 0 (off). When on, access is read-only. The flag never gives content to a Super Admin who also holds a Project Admin role. Changing the flag notifies the project's Dept Admins. | `dms_projects.project_admin_reads_content DEFAULT 0`; `dms_ws_baseline`; `update_project` |
| D5 | **Cross-workspace sharing through roles and ACLs is OFF.** The `SHARE` permission exists in the bit set but is removed from every role and every ACL entry. The one exception is a narrow, separate grant: the Dept Admin may share **one file** with a named employee for a fixed time (section 6.10). It never opens a folder. | `DMS_WS_ROLE_BASE` (`dept_admin` = `DMS_P_ALL & ~DMS_P_SHARE`); `acl_set` strips `DMS_P_SHARE`; `$allowMask` in `dms_folder_perms` |
| D6 | **Upload limit 50 MB** (env `DMS_MAX_UPLOAD_MB`) and an **allowlist** of types: pdf, docx, xlsx, pptx, dwg, jpg, jpeg, png, txt, csv. Macro-enabled Office files, ActiveX, embedded OLE packages / programs and external template / OLE / frame links are refused. | `dms/config.php` `allowed_types`; `dms_validate_upload`, `dms_check_ooxml` |
| D7 | **Quota counts every version and everything in the recycle bin** until it is purged. Hierarchy: org pool (default 1 TiB) > project > workspace. | `dms_quota_*` in `dms/lib/quota.php`; `used_bytes` is only reduced by `dms_purge_document` |
| D8 | **Antivirus (ClamAV) is required in production.** With `av_required = true` a file that could not be scanned stays in status `scanning` and can never be previewed or downloaded until `dms/cli/rescan.php` clears it. | `dms_av_scan`; upload action; `rescan.php`; `dms_doc_perms` removes PREVIEW/DOWNLOAD unless status is `available` |
| D9 | **Encryption at rest:** AES-256-GCM, random per-file key (DEK), file encrypted in 1 MiB authenticated chunks (DMS2 format, 7.1); the DEK is wrapped by a master key (KEK) with the blob's storage key as associated data. The KEK comes from env `DMS_MASTER_KEY` or a key file **outside the storage directory** (default `../sjvn_dms_keys/master.key`), never from code or the database. Each wrapped DEK names its KEK, which can be a newer local key or a key in Vault Transit / an HSM (6.14). | `dms/lib/storage.php`, `dms/lib/keys.php`, `dms/config.php` |
| D10 | **Anything unauthorised returns 404**, the same answer as "does not exist", so ids cannot be probed. The refusal is written to the audit log. A `403` is used only where the caller can already see the object and the refusal is a business rule (for example "you can rename only folders you created", "you cannot give yourself access"). | `dms_not_found`, `dms_deny` |
| D11 | **Restricted documents are metadata-only** for everyone except the workspace's Dept Admin: they can be listed, found in search and their details read, but **not previewed and not downloaded**. A browser "preview" delivers the full original file to the browser (which can save or print it), so "view but not download" cannot be honoured honestly with an inline preview. The Phase 2 answer is a server-rendered, watermarked page-image viewer. | `dms_doc_perms` |
| D12 | **Audit log is append-only and HMAC-chained** (HMAC-SHA256 keyed from the signing key the row names, k1 unless rotated: 6.19). Database triggers refuse UPDATE and DELETE on `dms_audit_log`. The chain head is printed and sent to syslog by `dms/cli/verify_audit.php` so it can be anchored outside the database. | `dms_setup.sql`, `dms/lib/audit.php`, `dms/cli/verify_audit.php` |

### 1.2 Assumptions (to be confirmed by the organisation)

| # | Assumption |
|---|---|
| A1 | [ASSUMPTION] The DMS runs on SJVN's own servers in an SJVN data centre in India; no MeitY-empanelled cloud is needed for Phase 1. |
| A2 | [ASSUMPTION] Departments are a fixed list. The admin API offers: HR, Finance, Commercial, PM, PO, ESS, Civil, Electrical, Mechanical, Contracts, Environment, Safety (`overview` action). The schema accepts any name. |
| A3 | [ASSUMPTION] Every new workspace gets the folders Contracts, Drawings, Approvals, Correspondence, MoMs (`folder_template`). |
| A4 | [ASSUMPTION] Classification levels are Public, Internal (default), Confidential, Restricted, mapped from the organisation's existing information classification policy. Only the Dept Admin may lower a classification. |
| A5 | [ASSUMPTION] There are at least **two** Super Admins at all times, both of whom have held the role for 7+ days and whose accounts were **not** created or promoted by the same administrator (account lineage rule, 11.1). Otherwise break-glass cannot be approved and Project Admins / auditors cannot be appointed (by design). |
| A6 | [ASSUMPTION] A recycle bin retention of 30 days (`DMS_RECYCLE_DAYS`) is acceptable. `dms/cli/purge.php` enforces it once it is scheduled (11.3). |
| A7 | [ASSUMPTION] Idle timeout of 15 minutes (`DMS_IDLE_TIMEOUT_MIN`) is acceptable to users. The other portal pages have the same limit (`PORTAL_IDLE_TIMEOUT_MIN`, default as the DMS; `partials/session.php`); work in the DMS counts for the portal, not the other way round. Requests a page sends by itself (`summary`, `text_status`) do not extend either clock. On every signed-in page `assets/session-timeout.js` tells `session_ping.php` (`active=1`, at most once a minute) when a key, the pointer or scrolling was used, asks "Are you still there?" two minutes before the limit, and after a sign-out leaves the page and what was typed on it in place. |
| A8 | [ASSUMPTION] Download rate limit of 60 previews + downloads per 10 minutes per user (`DMS_DOWNLOAD_LIMIT`, `DMS_DOWNLOAD_WINDOW_S`) will not block normal work. |
| A9 | [ASSUMPTION] Document sizes and volumes fit a single MariaDB server and a local or SAN file system (a 1 TiB default org pool). No sizing exercise has been done. |

### 1.3 Open questions for the organisation

1. **Existing licences.** Does SJVN already hold licences or a running instance of **SAP DMS** (if SJVN's ERP is SAP) [verify], **OpenText** (Documentum / Content Server / Extended ECM), or **NIC eOffice** (e-File, KMS)? If yes, the IT Committee should record why a custom module is still justified. The justification case for this build, to be tested against the answer:
   - workspace isolation per project + department with a no-content Super Admin and two-person break-glass, which generic tools may not provide without customisation;
   - engineering file types (DWG) and per-project quotas;
   - no per-user licence cost; runs inside the existing portal and its sign-in;
   - against it: SJVN carries the maintenance, security patching and audit burden of custom code. eOffice is the Government standard for **file noting and movement**; this DMS is a document repository and does **not** replace e-File workflow.
2. Who approves the `project_admin_reads_content` flag for a project, and must that approval be recorded outside the system? (Today one Super Admin can switch it; the Dept Admins are notified and the change is audited.)
3. Which records retention schedule applies (Public Records Act 1993 / DoPT and Central Secretariat Manual of Office Procedure / SJVN's own record retention schedule) [verify]? Purge is by hand (Dept Admin) or automatic after 30 days in the bin (`purge.php`).
4. Is a watermark ("viewed by <name>, <employee ID>, <time>") required on previews and downloads of Confidential documents, and is the Phase 2 page-image viewer for Restricted documents approved?
5. Which KMS/HSM will hold the master key in production (existing HSM used for DSC / payment systems, or a new one)?
6. Who is the data fiduciary contact for personal data held in the DMS (HR and Finance workspaces) under the DPDP Act 2023 [verify]?
7. Must audit logs and the daily audit head hash be forwarded to an existing SIEM / SOC (for example the CSIRT-Power arrangement) [verify]?
8. Is cross-workspace sharing needed at all? If yes, what approval should it need (D5 currently keeps it off)?

### 1.4 Gaps from the first review: what was fixed and what remains

These were found by reading the code before the security fixes. Each row says how it is now handled and what is still open, so reviewers do not rely on a control that is weaker than described.

| # | Gap (as found) | Now in the code | What remains |
|---|---|---|---|
| **G1** | A Super Admin or Project Admin could give themselves a workspace role and read content without break-glass. | `dms_grant_refusal()` is called by `member_add` and by `assign_role` (every role): nobody grants a role to themselves, and a user with `users.role = 'admin'` can never hold a workspace or Project Admin role (`dms_ws_role` also ignores any leftover rows for a Super Admin, and `update.php` deletes them on promotion). Round 2 closed the sock-puppet route: a Super Admin can no longer appoint a Dept Admin (`403`) or add a member (`404`); and the **account lineage rule** refuses any grant to an account the granter created or promoted (or that created or promoted the granter, up to 5 levels through `users.created_by` / `users.role_changed_by`), and for a Super Admin also to an account that shares a creator or role-changer. A Super Admin under 7 days old cannot grant at all. Grants made by a Super Admin notify the project's Project Admins and Dept Admins. Every refusal is audited (`denied`). Main suite tests 17, 18, 20; `regress_api.php`. | (a) Lineage is only as good as `created_by` / `role_changed_by`: accounts created before these columns existed have `NULL` there and look independent. (b) Switching `project_admin_reads_content` on is a one-person action (audited, Dept Admins notified). (c) Two colluding, independent Super Admins (or a Super Admin plus a colluding Project Admin) can still read. (d) A DBA can edit the lineage columns. Fix [Phase 2]: accounts only from the HRMS feed, and two-person approval for the project flag. |
| **G2** | The hash chain was unkeyed SHA-256 and not anchored outside the database. | New rows use `alg = 2`: `hash = HMAC-SHA256(k, prev_hash | canonical row)`, `k = HMAC-SHA256(master key, "sjvn-dms-audit-chain-v2")`. A DBA without the master key cannot recompute a valid chain after editing rows. Legacy `alg = 1` rows (plain SHA-256) are accepted only before the first `alg = 2` row. `dms/cli/verify_audit.php` recomputes the chain, prints the head hash and row count and sends `audit head rows=<n> hash=<h>` to syslog (`LOG_AUTH`, ident `sjvn-dms`). Deleting the newest rows changes the head, so comparing with the last shipped head exposes it. | Anchoring only works if `verify_audit.php` runs on a schedule, syslog is forwarded **off the server** and someone compares heads (not automated). Anyone holding the master key **and** DB write (for example root on the app server) can still rewrite the chain. A DBA can still drop the triggers (detected by the HMAC, not prevented). The audit key is derived from the master key, so key rotation needs a per-row key id first (11.4). |
| G3 | `dms_audit` ignored the result of `GET_LOCK`. | `GET_LOCK('dms_audit_chain', 10)` must return 1, otherwise `dms_audit` throws and the request fails closed (500). | One global lock serialises all audit writes. Where an action writes before auditing (for example `mkdir`), a lock timeout can leave the change stored without its audit row; for uploads the post-commit audit failure is only logged to the PHP error log. |
| G4 | Session cookie flags depended on `php.ini`; `login.php` started the session with PHP defaults. | `partials/session.php` is the single session start for the portal and the DMS: `HttpOnly`, `SameSite=Lax`, `Secure` when PHP sees HTTPS, `session.use_strict_mode=1` (an unknown session id is never adopted), `session.use_only_cookies=1`. `login.php` regenerates the id after sign-in. One shared CSRF token for portal forms and the DMS. | `Secure` is set only when `$_SERVER['HTTPS']` is on: behind a TLS-terminating proxy set `session.cookie_secure=1` in `php.ini` (or pass HTTPS to PHP). `SameSite=Lax`, not Strict, so links into the portal from mail keep the session; POST is still protected by the CSRF token. |
| G5 | No scheduled jobs. | Built (CLI only, never from the web): `purge.php` (recycle bin after `DMS_RECYCLE_DAYS`), `rescan.php` (versions in `pending`; infected → quarantine), `verify_audit.php` (chain + head), `erp_sync.php` (leavers / movers, **stub** reading a CSV). Upload and `restore_version` release the quota reservation through a shutdown hook, so a PHP fatal error (memory, timeout) no longer leaves `reserved_bytes` behind. Round 2: every reservation is also a `dms_quota_reservations` row, so `purge.php` reaps reservations left by a killed worker or crash (`dms_quota_reap`) and `purge.php --reconcile [--apply]` recomputes the counters (11.3). | The jobs are **not scheduled yet** (cron entries to be installed by operations, 11.3). `erp_sync.php` needs the real ERP feed. |
| G6 | `restore_version` wrote the decrypted file to a temp file. | `restore_version` uses `dms_copy_version_blob`: decrypt and re-encrypt chunk by chunk in memory; no plaintext touches the disk. | `rescan.php` must hand a file to ClamAV, so it writes plaintext to a 0600 temp file in `<storage_dir>/tmp` (0700), overwrites and deletes it in `finally`. PHP's own upload temp file holds plaintext until the request ends. |

Other residual risks are listed in section 8 (R1–R10).

### 1.5 Second review round: what changed

Each row was checked against the code on 11.12.2026. "Test" names the suite that covers it (section 10).

| # | Area | Now in the code | Test |
|---|---|---|---|
| F1 | Super Admin content-role lockout | A Super Admin cannot appoint a Dept Admin (`assign_role` `dept_admin` needs a real Project Admin assignment for that project: `403` "Only a Project Admin of this project can appoint a Dept Admin.", audited `role_grant` denied) and cannot add workspace members (`member_add` has no Super Admin path: `404`, audited). `dms_ws_role` returns null for a Super Admin whatever rows exist, and `update.php` removes workspace / Project Admin roles and user ACL **allow** entries on promotion to admin (deny entries are kept). A Super Admin may still **remove** members (`member_remove`). | run.php 17, 20; regress_api; regress_portal |
| F2 | Account lineage rule | `dms_grant_refusal` (member_add, assign_role) and `dms_bg_approver_refusal` (bg_decide) refuse when the two accounts are linked through `users.created_by` / `users.role_changed_by` (5 levels): "direct" (one created or promoted the other) for everyone; "shared" (same creator or role-changer) when the granter is a Super Admin, and always for break-glass. `save_user.php` writes `created_by`, `update.php` writes `role_changed_by`. A Super Admin under 7 days old cannot grant, request break-glass or approve; the requester must be 7+ days old too. Refusal texts say why and whom to ask. Operational note and recovery path: 11.1. | run.php 20; regress_api V1–V4, V1b2, V2b2, V2c2 |
| F3 | Permission-structure actions are Dept-Admin-only | Role-principal ACL entries (`acl_set` / `acl_remove` with `principal_type = role`), `set_inherit` and `move_folder` need the Dept Admin role in the workspace; delegated MANAGE_PERMISSIONS is no longer enough (`403`, audited). `move_doc` by anyone but the Dept Admin is refused if the caller would gain rights at the target, or if a deny or inheritance break that protects the file now would not apply at the target (`dms_move_lifts_restrictions`). The UI hides these controls for others. | run.php 19, 20; regress_api 3, V3 |
| F4 | sha256 hidden without DOWNLOAD | `doc` returns each version's `sha256` only when the caller has DOWNLOAD on the document, or is the workspace's Dept Admin (who reviews scanning and quarantined files). `duplicate_of` after upload names only a document the uploader may DOWNLOAD. A hash would otherwise confirm the content of a Restricted file. | regress_api 5, V4 |
| F5 | Audit times | Stored in UTC (`ts DATETIME(6)` from `UTC_TIMESTAMP(6)`). The `audit` API returns ISO-8601 with `Z`; the audit page shows India time (IST) with an "IST" suffix and says so above the table. The `from` / `to` filters are **whole IST calendar days**, converted to UTC bounds on the server. The CSV export keeps UTC in a column named `ts_utc` with microseconds. | regress_api 7 |
| F6 | Global error handling | The outer `catch` in `dms_api.php` and `dms_admin_api.php` rolls back any open transaction before writing the `error` audit row, so that row is not lost with the rolled-back work. | regress_api |
| F7 | OOXML checks parser-based | `dms_check_ooxml`: a strict zip layout check first (`dms_ooxml_layout_ok`: exactly one end-of-central-directory record ending the file, central directory directly before it, local entries covering the file with no gaps, so a second hidden package cannot be appended or prepended); `ZipArchive::CHECKCONS`; entries read **by index**; **duplicate entries** refused after name canonicalisation (`dms_ooxml_canon_name`); encrypted entries, control characters, `..`, absolute and backslash paths refused; `.rels` and `[Content_Types].xml` parsed with `XMLReader` (no DTD, no entities, no network; 5 MB cap) and attributes read after XML decoding; Excel 4.0 **XLM macro sheets** (`macrosheets/`, relationship and content types containing `macrosheet`) and VBA refused; a wider list of external relationship types and dangerous target schemes refused (7). | regress_ooxml (69 cases); run.php 9 |
| F8 | Purge re-checks under lock | `dms_purge_document` locks the document (and, for folder purges, its folder chain) `FOR UPDATE` and purges only if it is still in the bin. `dms_purge_folder` locks the top folder, the subtree and its documents in one transaction and returns `-1` if the folder was restored. The API answers `409` "no longer in the recycle bin"; `purge.php` skips and audits `auto_purge` `denied` "skipped". Blobs are shredded only after commit. | regress_repo 11; regress_api |
| F9 | Restore-vs-purge race | `restore` (folder and document) runs in a transaction: `SELECT … FOR UPDATE`, re-checks the row is still deleted and the parent is not in the bin, conditional `UPDATE … AND deleted_at IS NOT NULL` with `affected_rows = 1`. If a purge won: rollback, `409` "This item is no longer in the recycle bin.", no `restore` success row. | regress_api R1–R8 |
| F10 | rescan latest-version lock | `rescan.php` decides "latest version" inside the transaction with the document row locked and updates conditionally, so a version uploaded during the run is never replaced by an older one. `--workspace=UUID` added. | regress_repo 12 |
| F11 | Quota reservation rows | See G5. Commit and release delete the reservation row first and change the counter only if they removed it, so a reaped reservation is never subtracted twice. | regress_repo 13; run.php 10 |
| F12 | `setup.php` key handling | A key at the old place (`<storage_dir>/master.key`) is **moved** to the key file, never replaced. A new key is created only when no stored versions or `alg = 2` audit rows exist, or with `--new-key` (with a warning). Keys are written atomically (`umask 0077`, `fopen 'xb'`, 0600; key folder 0700). `--keys-only` skips the SQL. | regress_repo 14 |
| F13 | OTP lockout and replay | `login.php`: 5 wrong codes lock sign-in for 15 minutes (`users.otp_failures`, `otp_locked_until`; audited `login_otp_locked`, `login_locked`); the password must be entered again after every wrong code; a TOTP time step already used is never accepted again (`otp_last_step`); the same rules apply to first-time TOTP setup; unknown emails take the same time (dummy bcrypt). | regress_portal |
| F14 | Sign-out | `logout.php` ends the session only on a POST carrying the CSRF token; a GET shows a "Sign out?" page with a POST button. Every page's sign-out is a POST form (`partials/signout.php`, `data-signout`). R9 closed. | regress_portal |
| F15 | `load.php` | The user directory needs a signed-in admin (role read from the database) and never loads the TOTP secret or password hash. | regress_portal |
| F16 | Last-admin guards | `update.php` and `delete.php` each run in one transaction that locks all admin rows `FOR UPDATE`, re-checks the caller is still an admin and refuses to demote or delete the last admin. Refusals are audited `denied`. | regress_portal |

---

## 2. Architecture and components

```mermaid
flowchart LR
  subgraph Client["User's browser (SJVN network)"]
    UI["DMS pages: dms.php, dms_admin.php, dms_audit.php (assets/dms*.js)"]
  end

  subgraph Web["Web server: Apache or Nginx + PHP-FPM 8.5, TLS"]
    SESS["partials/session.php: one session start, cookie flags, CSRF token"]
    LOGIN["login.php: password + TOTP, session_regenerate_id, audited"]
    API["dms_api.php: content JSON API"]
    ADM["dms_admin_api.php: admin and audit JSON API"]
    BOOT["dms/bootstrap.php: ob_start, idle timeout, fresh roles, CSRF, headers"]
    LIB["dms/lib: authz, repo, storage, quota, audit, util"]
    CLI["dms/cli: purge, rescan, verify_audit, erp_sync (cron)"]
  end

  subgraph Data["SJVN data centre"]
    DB[("MariaDB: sjvn schema, dms_* tables, audit log with triggers")]
    FS[("../sjvn_dms_storage: objects/ab/cd/<64-hex> DMS2 encrypted blobs")]
    KEY["../sjvn_dms_keys/master.key or DMS_MASTER_KEY. Production: KMS / HSM"]
    AV["ClamAV clamd"]
    LOG["syslog → SIEM: audit head hash"]
  end

  UI -->|"HTTPS, session cookie, X-CSRF-Token"| API
  UI --> ADM
  UI --> LOGIN
  LOGIN --> SESS
  API --> BOOT
  ADM --> BOOT
  BOOT --> SESS
  BOOT --> LIB
  CLI --> LIB
  LIB -->|"prepared statements"| DB
  LIB -->|"AES-256-GCM, 1 MiB chunks, per-file key"| FS
  LIB -->|"unwrap DEK, derive audit HMAC key"| KEY
  LIB -->|"clamdscan --fdpass"| AV
  CLI -->|"verify_audit.php"| LOG
```

| Component | Responsibility |
|---|---|
| `partials/session.php` | Starts the session once for every portal page and the DMS (cookie flags, strict mode, see G4). Defines `portal_csrf_token()` / `portal_csrf_ok()` (header `X-CSRF-Token` or field `_csrf`, `hash_equals`). |
| Portal login (`login.php`) | Email + password (`password_verify`), then TOTP (mandatory; set up on first sign-in). `session_regenerate_id(true)` then `$_SESSION['user_id']` and `dms_last_seen`. Successful sign-ins, failed passwords and failed OTPs are written to the DMS audit log (`login`, `login_failed`, `login_otp_failed`). 5 wrong codes lock sign-in for 15 minutes; a used code is never accepted again (F13). |
| Portal administration (`save_user.php`, `update.php`, `delete.php`, `edit.php`, `load.php`) | `portal_require_admin($conn, true)`: the role is read from the database on every request (never from the session) and the CSRF token is required; `delete.php` is POST only; an admin cannot change their own role or delete their own account; `update.php` and `delete.php` refuse to remove the last admin, under row locks (F16); prepared statements; every change audited (`user_create`, `user_update`, `user_delete`). `save_user.php` records `users.created_by`; a role change sets `users.role_changed_at` and `users.role_changed_by` (the lineage rule reads both). The password is no longer emailed. `load.php` (user directory) is admin-only (F15). |
| `logout.php` | Only a POST with the CSRF token signs out (F14): audits `logout`, clears the session array, expires the session cookie, destroys the session. A GET shows a confirmation form. |
| `dms/bootstrap.php` | `ob_start()` (no stray output before headers); session via `partials/session.php`; config and DB; **reloads the user and all DMS role assignments from the database on every request** (a revoked role or deleted user loses access on the next request); 15-minute idle timeout (logged as `session_timeout`); CSRF check (`dms_check_csrf`, refusal audited as `csrf_rejected`); headers `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: same-origin`, `Cache-Control: no-store, private`, `Permissions-Policy`. |
| `dms/lib/authz.php` | Permission bits, role baselines, workspace baseline (role / project-admin policy / break-glass), folder and document effective permissions, `dms_grant_refusal`. |
| `dms/lib/repo.php` | `dms_folder_for` / `dms_doc_for`: fetch + recycle-bin check + permission check; denial = audit row + repeated-denial watch + 404. Folder listing and search filter every row by permission. `dms_purge_document`. |
| `dms/lib/storage.php` | KEK loading, `DmsBlobWriter` (DMS2), `dms_stream_file`, `dms_copy_version_blob`, blob paths from a random 64-hex key (original filename never touches disk), upload validation, ClamAV call. |
| `dms/lib/quota.php` | Atomic reservation (`UPDATE … WHERE used + reserved + n <= quota`) plus a `dms_quota_reservations` row in the same transaction; commit, release, free; reaper and reconciliation; 80/95/100 % notifications. |
| `dms/lib/audit.php` | HMAC-chained append under `GET_LOCK`, verification, alert to Super Admins after 10 refusals in 10 minutes. |
| MariaDB | All metadata, ACLs, roles, audit. The DMS uses the portal's `$conn` from `db.php`. All time-window SQL uses the database clock (`UTC_TIMESTAMP(6)` for audit rows, `NOW()` for break-glass and recycle-bin dates). |
| Storage directory | Default `../sjvn_dms_storage` (one level above the project, outside the web root). Mode 0700 for directories, 0600 for blobs. `tmp/` inside it is used only by `rescan.php`. |
| Key directory | Default `../sjvn_dms_keys/master.key` (0600 in a 0700 directory), **separate from the storage directory** so a storage backup does not carry the key. |
| ClamAV | `clamdscan --fdpass` (default) or `clamscan`. Scan runs on the uploaded temp file **before** encryption. Not installed on the developer machine. |

---

## 3. Data model

### 3.1 Tables

| Table | Purpose | Key points |
|---|---|---|
| `dms_settings` | Key/value | `org_quota_bytes` (default 1 TiB) |
| `dms_projects` | Project | `code` unique, `quota_bytes`, `project_admin_reads_content` (default 0), `status` active/closed (closed = all its workspaces read-only, and no new workspace) |
| `dms_workspaces` | Project + department | Unique (project, department); `quota_bytes`, `used_bytes` (all versions + bin), `reserved_bytes` (uploads in flight), `status` active/archived |
| `dms_role_assignments` | Who holds which DMS role where | Roles `project_admin`, `dept_admin`, `contributor`, `viewer`, `auditor`; `scope_key` = `"<project_id or ->:<workspace_id or ->"` set by the app, unique with (user, role) |
| `dms_folders` | Folder tree | `parent_id` (adjacency) + `path` "/root/…/self/" (materialized path of UUIDs) + `depth`; `inherit_perms`; `created_by`; soft delete (`deleted_at`, `deleted_by`); case-insensitive unique name per parent among live folders (generated columns `name_lc`, `parent_key`, `alive`) |
| `dms_documents` | Document (logical) | Metadata (title, number, type, date, tags), `classification`, `owner_id`, `current_version_id`, `status` scanning/available/quarantined, checkout lock, soft delete (`deleted_at`, `deleted_by`); unique live name per folder |
| `dms_versions` | Each stored version | `storage_key` (random), `size_bytes`, `sha256` of plaintext, `mime`, `ext`, `wrapped_dek`, `scan_status` pending/clean/infected/not_scanned |
| `dms_acl` | Folder ACL entries | `principal_type` user/role, `perms` bitmask, `effect` allow/deny |
| `dms_break_glass` | Super Admin emergency access | requester, workspace, reason, status, approver, `expires_at` |
| `dms_notifications` | In-app notices | quota, access, break-glass, security alerts |
| `dms_audit_log` | Audit trail | `ts DATETIME(6)` (UTC, from the DB; shown in IST by the audit page, F5), `user_role` (≤ 40 chars), `alg` (1 = legacy SHA-256, 2 = HMAC-SHA256 with k1, 3 = HMAC-SHA256 with the key in `key_id`, 6.19), `prev_hash`, `hash`; triggers refuse UPDATE and DELETE |
| `dms_quota_reservations` | One row per upload or `restore_version` in flight | `workspace_id`, `bytes`, `created_at`; written with the `reserved_bytes` change; removed on commit or release; rows older than the reap age are reaped by `purge.php` |
| `users` (portal, extended) | Portal accounts | Added: `role_changed_at` (7-day rule, 6.2), `created_by` and `role_changed_by` (account lineage rule, 11.1), `otp_failures`, `otp_locked_until`, `otp_last_step` (OTP lockout and replay protection, F13) |

Notes for reviewers:
- `dms_folders.parent_id` has no foreign key (the root has NULL and MariaDB generated-column limits applied). Integrity of `parent_id`/`path` is kept by the application (`mkdir`, `move_folder`, `purge`).
- `dms_versions` cascade-deletes with their document; blobs on disk are deleted by the application after the transaction commits (`dms_purge_document`).
- `dms_audit_log` has no foreign keys on purpose: audit rows must survive the deletion of users and workspaces.
- `quarantined` is set by `rescan.php` when a pending version turns out infected. Infected uploads caught at upload time are refused and never stored.

### 3.2 Why adjacency list + materialized path, and not a closure table

The folder tree stores both `parent_id` and `path` (ids from the root, for example `/r/a/b/`) plus `depth`.

| Need | Adjacency + path (chosen) | Closure table |
|---|---|---|
| List children of a folder | `WHERE parent_id = ?` | Join on depth = 1 |
| All ancestors (permission walk, breadcrumb) | Ids are already in `path`: one `WHERE id IN (…)` query | One join |
| Whole subtree (delete count, purge, move) | `WHERE workspace_id = ? AND path LIKE '/r/a/%'` on index `(workspace_id, path)` | One join |
| Move a subtree | One `UPDATE … SET path = CONCAT(new_prefix, SUBSTRING(path, n))` inside a transaction | Delete and re-insert O(subtree × depth) rows |
| Storage | One row per folder | O(n × depth) rows |
| Risk | Path can drift from `parent_id` if code is wrong | Closure rows can drift from the tree |

Depth is capped at 8 (`DMS_MAX_FOLDER_DEPTH`), so a path is at most 9 × 37 = 333 characters, inside `VARCHAR(400)`. With a bounded depth and frequent "walk to the root" checks (every permission decision), a materialized path gives the ancestor list without an extra table, and moves stay a single statement. The path uses ids, not names, so renaming a folder never rewrites paths.

---

## 4. Permission algorithm

### 4.1 Bits and role baselines (`dms/lib/authz.php`)

The constants are named `DMS_P_*` (the earlier `P_*` names clashed with constants of PHP's `pcntl` extension).

```
DMS_P_VIEW=1 PREVIEW=2 DOWNLOAD=4 UPLOAD=8 CREATE_FOLDER=16 RENAME=32 MOVE=64 EDIT_METADATA=128
NEW_VERSION=256 DELETE=512 RESTORE=1024 SHARE=2048 MANAGE_PERMISSIONS=4096   DMS_P_ALL=8191
DMS_P_READ  = VIEW | PREVIEW | DOWNLOAD

Workspace role baselines:
  dept_admin  = ALL minus SHARE
  contributor = READ | UPLOAD | CREATE_FOLDER | RENAME | MOVE | EDIT_METADATA | NEW_VERSION | DELETE
  viewer      = READ
Rank (when a user holds more than one workspace role): viewer 1 < contributor 2 < dept_admin 3
```

### 4.2 Workspace baseline: `dms_ws_baseline(u, ws)`

```
role = highest of u's workspace roles in ws (dept_admin > contributor > viewer), or none
if role:                                                   return (BASE[role], role)
if u is NOT a Super Admin and u is project_admin of ws.project
   and ws.project_admin_reads_content = 1:                 return (READ, 'project_admin')
if u is Super Admin and has an approved, unexpired break-glass row
   (requester = u, workspace = ws, expires_at > NOW()):    return (READ, 'break_glass')
return (0, none)
```

Auditors get nothing here: the auditor role has no content access at all. A Super Admin never reaches the first line, because `dms_grant_refusal` stops any workspace role being given to a `users.role = 'admin'` account.

### 4.3 Folder: `dms_folder_perms(u, folder)` (cached per request)

```
ws = workspace(folder.workspace_id);           if missing → 0
(base, kind) = dms_ws_baseline(u, ws);         if base = 0 → 0
wsRole = dms_ws_role(u, ws)                    -- null for project-admin policy and break-glass

ids   = folder ids taken from folder.path (root … self)
chain = SELECT id, depth, inherit_perms FROM dms_folders
        WHERE workspace_id = ws AND id IN ids ORDER BY depth
acl   = dms_acl entries on those folders (same workspace) that apply to u:
          principal_type='user' and principal = u.id
          OR principal_type='role' and wsRole is not null and principal = wsRole

allowMask = (wsRole is not null) ? ALL minus SHARE : READ
            -- an ALLOW can widen a member's rights, but can never turn read-only
            -- access (policy / break-glass) into write access, and never grants SHARE
if count(chain) ≠ count(ids) → 0               -- broken or cross-workspace path = unreachable

bits = base; deny = 0
for f in chain (root first):
    if f.inherit_perms = 0 and wsRole ≠ 'dept_admin': bits = 0     -- inheritance break
    for e in acl[f]:
        if e.effect = 'allow': bits |= (e.perms & allowMask)
        else:                  deny |= e.perms                      -- denies accumulate through breaks
if wsRole ≠ 'dept_admin': bits &= ~deny        -- deny beats allow; Dept Admin is never locked out
if not (bits & VIEW): bits = 0                 -- VIEW gates everything
if ws.status ≠ 'active' or project.status ≠ 'active': bits &= READ   -- archived / closed = read-only
return bits
```

Consequences reviewers should know:
- An inheritance break (`inherit_perms = 0`) also removes project-admin-policy and break-glass access below that folder, unless a user-specific ALLOW entry exists. Break-glass therefore may not reach every folder.
- An ALLOW entry can grant `MANAGE_PERMISSIONS` to a Viewer or Contributor on one folder. That person can then edit **user** entries on that folder, but not entries that name themselves (`acl_set` / `acl_remove` refuse self-targeted entries for anyone but a Dept Admin), cannot affect the Dept Admin, and cannot grant SHARE. Entries for a whole role, the inheritance switch (`set_inherit`) and folder moves are Dept Admin only (F3), because they change what everyone in the subtree gets.
- Role-principal entries only apply to the three workspace roles; `acl_set` only accepts users who already hold a role in the workspace. User entries are deleted when the person's membership is replaced (`member_add`), removed (`member_remove`) or their last workspace role is revoked (`revoke_role`), so stale rules cannot come back with a later membership.

### 4.4 Document: `dms_doc_perms(u, doc, folder)`

```
bits = dms_folder_perms(u, folder);  if 0 → 0
wsRole = dms_ws_role(u, doc.workspace_id)
if doc.classification = 'restricted' and wsRole ≠ 'dept_admin':  bits &= ~(PREVIEW | DOWNLOAD)      -- metadata only
if doc.status = 'quarantined'  and wsRole ≠ 'dept_admin':        bits &= ~(NEW_VERSION | EDIT_METADATA | MOVE | RENAME)
if wsRole = 'contributor' and doc.owner_id ≠ u.id:              bits &= ~(DELETE | RENAME | MOVE)
if doc.status ≠ 'available':                                    bits &= ~(PREVIEW | DOWNLOAD)
if doc.locked_by set and ≠ u.id and wsRole ≠ 'dept_admin':      bits &= ~(NEW_VERSION | EDIT_METADATA)
return bits
```

A quarantined document is frozen for everyone but the Dept Admin (its owner can still move it to the recycle bin, where only the Dept Admin can restore or purge). A new version uploaded by the Dept Admin does **not** release the quarantine (`status` stays `quarantined` until reviewed in **Blocked files**, 6.15).

### 4.5 Repository gate (`dms_folder_for`, `dms_doc_for`)

```
fetch object by id (must be a v4 UUID)         -- missing → audit 'denied' + 404
if not allowDeleted and (object or any ancestor folder is in the recycle bin) → 404
(for documents: folder must exist and be in the same workspace as the document, else 404)
bits = perms(...);  if (bits & need) ≠ need → audit 'denied' + repeated-denial watch + 404
```

---

## 5. Role × action matrix

Legend: **Y** = allowed; **–** = refused (404 or 403); **own** = only on documents they own / folders they created; **R** = read-only; **pol** = only when `project_admin_reads_content = 1`; **bg** = only during an approved break-glass window. Defaults shown; folder ACLs can narrow (deny) or widen (allow, members only) these. Archived workspaces and closed projects are read-only for everyone.

| Action | Super Admin | Super Admin + break-glass | Project Admin | Dept Admin | Contributor | Viewer | Auditor |
|---|---|---|---|---|---|---|---|
| See workspace in browse list | – | Y (R) | pol | Y | Y | Y | – |
| List folder, view document metadata (incl. Restricted) | – | Y | pol | Y | Y | Y | – |
| Preview (PDF, JPG, PNG), not Restricted | – | Y | pol | Y | Y | Y | – |
| Download, not Restricted | – | Y | pol | Y | Y | Y | – |
| Preview or download Restricted | – | – | – | Y | – | – | – |
| Search (permission-filtered) | – | Y | pol | Y | Y | Y | – |
| Upload / new version / check out | – | – | – | Y | Y | – | – |
| Act on a quarantined document (metadata, rename, move, new version) | – | – | – | Y | – | – | – |
| Check in | – | – | – | Y (incl. force release) | own lock | – | – |
| Create folder | – | – | – | Y | Y | – | – |
| Rename folder | – | – | – | Y | own (created by them) | – | – |
| Move folder | – | – | – | Y | – (Dept Admin only, F3) | – | – |
| Delete folder | – | – | – | Y | own, empty, no subfolders | – | – |
| Rename / move / delete document | – | – | – | Y | own (a move may not gain rights or leave a deny / inheritance break behind) | – | – |
| Edit metadata, raise classification | – | – | – | Y | Y | – | – |
| Lower classification | – | – | – | Y | – | – | – |
| Recycle bin: see | – | own deletions only (none) | pol: own deletions only (none) | whole bin | own deletions | own deletions (none) | – |
| Restore from bin | – | – | – | Y | – (no RESTORE bit) | – | – |
| Purge for good | – | – | – | Y | – | – | – |
| Edit user entries in a folder ACL | – | – | – | Y | – (unless granted MANAGE_PERMISSIONS; never on own entries) | same as Contributor | – |
| Edit role entries / break or restore inheritance | – | – | – | Y | – | – | – |
| Document access history | – | – | – | Y | – | – | – |
| Add Contributor, Viewer (never self, never a Super Admin account, never own lineage) | – | – | Y | Y | – | – | – |
| Remove Contributor, Viewer | Y | Y | Y | Y | – | – | – |
| Appoint / change a Dept Admin (never self, never a Super Admin account, never own lineage) | – (F1) | – | Y | – | – | – | – |
| Remove a Dept Admin | Y | Y | Y | – | – | – | – |
| Transfer file ownership in workspace | – | – | – | Y | – | – | – |
| Workspace quota numbers | Y | Y | Y | Y (+ largest files) | Y | – | – |
| Create project, set org / project quota, project flags | Y | Y | – | – | – | – | – |
| Create workspace (project active), set workspace quota / archive | Y | Y | own projects | – | – | – | – |
| Assign Project Admin, Auditor (never self, never own lineage, admin 7+ days) / revoke | Y | Y | – | – | – | – | – |
| Request break-glass (one open request per workspace; admin 7+ days) | Y | Y | – | – | – | – | – |
| Approve / reject break-glass | Y: not own request; approve only if approver and requester are admins ≥ 7 days and not linked by account lineage | same | – | – | – | – | – |
| End break-glass early | Y (any active) | Y | – | – | – | – | – |
| Read / filter audit log, export CSV | – | – | – | – | – | – | Y (org-wide or own project) |
| Verify audit chain | Y | Y | – | – | – | – | Y |

Notes:
1. The "–" for Super Admin content cells holds against self-assignment and, since round 2, against a second account: a Super Admin cannot hand out content roles at all, and nobody can grant to an account in their own lineage (F1, F2). It does not hold against collusion between independent people (G1 remaining).
4. A Super Admin can be given the **auditor** role (audit log only, no content) by a different, independent Super Admin; the Auditor column then applies to them.
2. Restricted = metadata only for everyone but the Dept Admin (D11). The UI hides Preview and Download for those users and says why.
3. Project-scope Auditors see only audit rows whose `workspace_id` is in their project; rows with no workspace (sign-ins, portal user administration, admin actions on projects, CSRF refusals) are visible to org-wide Auditors only.

---

## 6. API reference

Common rules for both endpoints:
- Every call needs a signed-in session (`401` JSON if not). Roles are re-read from the database on every call.
- POST actions need header `X-CSRF-Token: <portal_csrf_token()>` (or form field `_csrf`); wrong method → `405`; unknown action → `400`.
- Bodies may be `application/json` (max 1 MB read) or form-encoded / multipart.
- Anything the caller may not see → `404 {"error":"Not found."}` plus an audit row with result `denied`.
- Server errors → `500` with a plain message; any open transaction is rolled back first (F6), then the detail goes to the PHP error log and an audit row with result `error`.
- Ids are v4 UUIDs, checked with `dms_is_uuid` before any query. All SQL uses prepared statements (a few internal queries interpolate integer-cast or `real_escape_string`-escaped values).

### 6.1 Content API: `dms_api.php?action=…`

| Action | Method | Permission required | Validations and behaviour |
|---|---|---|---|
| `workspaces` | GET | any signed-in user | Lists workspaces where the baseline includes VIEW, with root folder id, role or access kind, read-only flag; quota only for Dept Admin / Contributor |
| `list` | GET | VIEW on `folder_id` | `page`, `sort` (name/date/size), `dir`, `filter` (≤100 chars, LIKE-escaped); 100 per page; each subfolder and document re-checked. Breadcrumb: ancestors the user cannot VIEW are shown as `{id: null, name: "…"}`. `total`/`pages` count only documents the user may view, and pages are cut after that check (R8 closed). Audited `list` |
| `doc` | GET | VIEW on document | Metadata, owner, lock, permissions, previewable flag, all versions with scan status; `sha256` per version only with DOWNLOAD on the document or for the Dept Admin (F4); audited `view` |
| `search` | GET | per result VIEW | `q` 2–100 chars over name, title, number, tags, type; optional `workspace_id`; only readable workspaces queried; max 100 results after filtering 300; audited with query and hit count |
| `download` | GET | DOWNLOAD on document (so never Restricted unless Dept Admin) | Optional `version_id` (must belong to the document; `pending`/`infected` versions → 404). Rate limit (60 per 10 min, counted from `success` audit rows using `UTC_TIMESTAMP`; on hitting it Super Admins are notified, `429`). Streamed with `dms_stream_file`; **headers are sent only after the first chunk has been decrypted and authenticated**, so a missing or tampered blob gives a clean `500`, an `error` audit row and a Super Admin alert, and no plaintext byte. A later chunk failing stops the stream short of `Content-Length`. Headers: `application/octet-stream`, `attachment`, RFC 5987 filename, `CSP: default-src 'none'; sandbox`, `nosniff`, `no-store`. Break-glass reads notify the Dept Admins |
| `preview` | GET | PREVIEW on document (never Restricted unless Dept Admin) | pdf/jpg/jpeg/png directly; docx/xlsx/pptx/txt/csv through their PDF copy when LibreOffice is installed (6.6; `422` if the copy cannot be made); `415` for anything else. Inline with the fixed MIME type, `CSP: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; frame-ancestors 'self'`, `X-Frame-Options: SAMEORIGIN`. Same rate limit, streaming and audit as download |
| `recycle` | GET | VIEW on workspace root | Dept Admin: whole bin; others: items they deleted (`deleted_by`). Returns `can_restore` (RESTORE on root), `can_purge` (Dept Admin), `retention_days` |
| `quota` | GET | Dept Admin, Contributor, Project Admin of the project, or Super Admin | Used, reserved, total, remaining, max upload; "largest files" names only for the Dept Admin |
| `notifications` | GET | self | Last 50 of the caller's own |
| `acl` | GET | MANAGE_PERMISSIONS on folder | Entries with permission names, roles list |
| `members` | GET | Dept Admin of workspace, Project Admin of project, or Super Admin | Members with role, employee id, email, department; `can_assign_dept_admin` is true only for a Project Admin of the project |
| `doc_history` | GET | Dept Admin of the document's workspace (and VIEW) | Last 200 audit events for the document id |
| `upload_check` | GET (POST tolerated, read-only) | UPLOAD on `folder_id` | Pre-flight: name, extension allowlist, size ≤ limit, size ≤ quota remaining, name already in folder |
| `upload` | POST multipart (`file`) | UPLOAD on `folder_id`; or, with `document_id`, VIEW + NEW_VERSION on the document | See section 7. New version must keep the same extension; same name in folder → `409` with the existing id; quota → `413`; validation → `422`; infected → `422` + Dept Admins notified; read-only workspace → `409`; document purged or deleted meanwhile → `404`. `duplicate_of` is returned only for a same-hash document the uploader can DOWNLOAD (not in the bin) |
| `mkdir` | POST | CREATE_FOLDER on `parent_id` | Name rules (`dms_clean_name`, ≤120); depth ≤ 8; duplicate → `409` |
| `rename_folder` | POST | RENAME, and (Dept Admin or the folder's creator) | Root cannot be renamed; otherwise `403`; name rules; duplicate → `409` |
| `move_folder` | POST | MOVE on folder, CREATE_FOLDER on `target_id`, and Dept Admin of the workspace | A move changes inherited permissions, so it is Dept Admin only; delegated MANAGE_PERMISSIONS is not enough (`403`, audited `move` denied). Same workspace only (else 404); root cannot be moved; not into itself or a descendant; resulting depth ≤ 8; path rewrite in one transaction |
| `delete_folder` | POST | DELETE | Root refused. Non-Dept-Admin: only a folder they created, with no subfolders and no live documents. Any checked-out file in the subtree → `409`. Soft delete of the folder only (contents hidden by ancestry) |
| `set_inherit` | POST | MANAGE_PERMISSIONS and Dept Admin | `inherit` boolean; others `403` (audited `permission_change` denied); audited `permission_change` |
| `acl_set` | POST | MANAGE_PERMISSIONS (role entries: Dept Admin) | `principal_type` user/role, `principal`, `effect` allow/deny, `perms[]` names; SHARE stripped; user must already be a member; a role entry by anyone but the Dept Admin → `403` (audited); an entry naming the caller → `403` unless Dept Admin; upsert on (folder, principal, effect) |
| `acl_remove` | POST | MANAGE_PERMISSIONS (role entries: Dept Admin) | Entry `id` must belong to the folder and workspace; removing a role entry, or an entry that names the caller, → `403` unless Dept Admin |
| `update_meta` | POST | EDIT_METADATA | Field length caps, real calendar date, classification enum; lowering only by Dept Admin (`403`); classification change audited. With `type_code`: document type, its fields and the automatic number (6.4) |
| `intake` | GET | Dept Admin | `workspace_id`: the workspace's email addresses and scanners, and the last 50 files received (6.13) |
| `intake_add` | POST | Dept Admin | `workspace_id`, `kind` (email, scanner), `name`, `folder` (top-level, made if missing), `classification` (not Restricted) |
| `intake_change` | POST | Dept Admin | `id`, `op`: pause, resume (a scanner then belongs to whoever turned it on), new_token, remove |
| `report` | GET | Dept Admin, project admin or Super Admin | `workspace_id`, `days` (30, 91 or 364): the department's figures (6.12); audited as `report` |
| `compare` | GET | PREVIEW | `id`, `from`, `to` (version ids, either order): both versions' text compared; counts against the download rate limit (6.11) |
| `shares` | GET | Dept Admin | `id`: active shares, then the last 20 that ended; `blocked` says why the file cannot be shared now (6.10) |
| `share_add` | POST | Dept Admin | `id`, `who` (employee ID or email), `days` (1–90), `download`, `reason` (5–300): to an active non-member, not IT, not linked by account lineage |
| `share_revoke` | POST | Dept Admin, or the person it is shared with | `id`, `share_id`: ends it at once; the row stays |
| `shared_with_me` | GET | signed in | files shared with the caller that are still open to them |
| `links` | GET | VIEW | `id`: the file's links that the person can see (both files), newest first; `can_add` (6.9) |
| `link_add` | POST | EDIT_METADATA here, VIEW there | `id`, `target_id`, `kind` (`related`, `supersedes`, `amends`, `replies_to`, `attachment_of`), `note` (≤ 200) |
| `link_remove` | POST | sees both, EDIT_METADATA on either | `id`, `link_id` |
| `comments` | GET | open the content | `id`: the file's comments, oldest first; a removed one has no text (6.8) |
| `comment_people` | GET | open the content | `id`: members who can open this file, for @mentions |
| `comment_add` | POST | open the content | `id`, `body` (≤ 2,000 characters), `mentions` (≤ 10 user ids): kept only for people who can open the file and are named in the text |
| `comment_delete` | POST | writer or Dept Admin | `id`, `comment_id`: the row stays, marked removed |
| `bulk_classify` | POST | EDIT_METADATA on each file | `ids` (≤ 100), `classification`: one result per file; the same rules as `update_meta` (6.7) |
| `download_zip` | POST | DOWNLOAD on every file | `ids` (≤ 50, ≤ 200 MB): one ZIP, checked before sending, rate-limited and audited per file (6.7) |
| `my_docs` | GET | signed in | `kind=recent|starred|checkouts`: one of the My documents lists, at most 50 rows, each permission-checked; `counts` for the badge (6.5) |
| `star` | POST | VIEW | `on=1|0`: star or unstar a file for yourself (6.5) |
| `doc_types` | GET | signed in | The standard types with their fields; with `workspace_id` of a workspace the user works in, the number pattern of each series (6.4) |
| `rename_doc` | POST | RENAME | Name rules (≤200); extension cannot change; duplicate → `409` |
| `move_doc` | POST | MOVE on document, UPLOAD on target folder | Same workspace only. For anyone but the Dept Admin: refused (`403`, audited) if the caller would have more rights on the file at the target, or if a deny entry or inheritance break on the current folder chain is not also in force on the target chain (`dms_move_lifts_restrictions`) |
| `delete_doc` | POST | DELETE | Refused if checked out by someone else; soft delete (`deleted_by` recorded), releases own lock |
| `restore` | POST | RESTORE (`type` folder or document) | Parent / folder must not be in the bin; name clash → `409`. Runs in a transaction with the row locked (`SELECT … FOR UPDATE`): if a purge won the race the answer is `409` "This item is no longer in the recycle bin." and no `restore` success row is audited |
| `purge` | POST | Dept Admin of the workspace (VIEW + role check) | Only items already in the bin; workspace must be active. Document: `dms_purge_document` locks the row `FOR UPDATE`, re-checks it is still in the bin and reads its versions inside the transaction (a racing upload either commits first and is purged and counted, or finds the document gone). Folder: `dms_purge_folder` locks the folder, re-checks it is still in the bin, locks the subtree and its documents, purges every document and deletes the folders deepest first, all in one transaction. If a restore won the race: `409` "no longer in the recycle bin" (F8). Blobs overwritten then unlinked after commit; quota freed |
| `checkout` | POST | NEW_VERSION | Atomic `UPDATE … WHERE locked_by IS NULL`; `409` if taken |
| `checkin` | POST | VIEW + (own lock or Dept Admin) | Dept Admin force-release is recorded in the audit detail |
| `restore_version` | POST | NEW_VERSION | Version must be `clean` or `not_scanned`; reserves quota (released exactly once, shutdown hook); `dms_copy_version_blob` re-encrypts into a new blob with a new DEK **without writing plaintext to disk**; document row locked `FOR UPDATE` and checked alive; new version row, quota commit, commit. Quarantine status is kept |
| `member_add` | POST | Dept Admin (Contributor/Viewer only) or Project Admin of the project (any workspace role). **Not** a Super Admin (`404`, audited) | `who` = employee id or email, must match exactly one user. `dms_grant_refusal`: not the caller, not a `users.role = 'admin'` account, not an account in the caller's lineage (`403`, audited `denied`). A Dept Admin cannot change a fellow Dept Admin's role (`403`). In one transaction: replaces the person's workspace role and **deletes their old user ACL entries** in the workspace |
| `member_remove` | POST | Dept Admin (not a Dept Admin row), Project Admin of the project, or Super Admin | Releases their locks, deletes their user ACL entries in the workspace |
| `transfer_ownership` | POST | Dept Admin | New owner must be Contributor or Dept Admin of the workspace; `from_user = 0` hands over unowned files |
| `notif_read` | POST | self | Marks all own notifications read |

### 6.2 Admin and audit API: `dms_admin_api.php?action=…`

This file has **no content action**: it never returns document names, except the audit log `detail` column (see R6).

| Action | Method | Permission | Validations and behaviour |
|---|---|---|---|
| `overview` | GET | Super Admin, Project Admin, or Auditor | Projects (managed ones for a Project Admin), workspaces with quota/used/file count/member count, admins; org pool and auditors for Super Admin. An Auditor who manages no project gets an empty project list |
| `roles` | GET | any signed-in user | Caller's own assignments and flags |
| `users_lookup` | GET | Super Admin, Project Admin or any Dept Admin | `q` 2–60 chars; max 15 users (id, name, employee id, department) |
| `set_org_quota` | POST | Super Admin | `quota_gb` ≥ already allocated to projects |
| `create_project` | POST | Super Admin | `code` `^[A-Z0-9][A-Z0-9-]{1,29}$`, name; quota within org pool; duplicate code → `409` |
| `update_project` | POST | Super Admin | Quota ≥ allocated to its workspaces and within org pool; `project_admin_reads_content`; `status` active/closed; changes listed in the audit detail. A change of the content flag notifies every Dept Admin of the project |
| `create_workspace` | POST | Super Admin or Project Admin of the project | Project must be active (`409` if closed); department name rules; quota within project; creates root + template folders in one transaction |
| `update_workspace` | POST | Super Admin or Project Admin of the project | Quota ≥ used + reserved and within project; `status` active/archived |
| `assign_role` | POST | `project_admin`, `auditor`: Super Admin. `dept_admin`: Project Admin of the project only (a Super Admin gets `403` "Only a Project Admin of this project can appoint a Dept Admin.", audited) | Target must exist and must not be the caller (`403`, every role). Every role goes through `dms_grant_refusal`: no `users.role = 'admin'` target (except for `auditor`), no account in the granter's lineage, and for a Super Admin no account sharing a creator or role-changer and no grant while the admin account is under 7 days old (`403`, audited `role_grant` denied). `dept_admin`: workspace not read-only, removes the person's Contributor/Viewer row there. `INSERT IGNORE`. A `project_admin` grant by a Super Admin notifies the project's Project Admins and Dept Admins |
| `revoke_role` | POST | Project Admin / Auditor rows: Super Admin. Workspace rows: Super Admin or Project Admin | Releases the person's locks in that workspace; if it was their last role there, deletes their user ACL entries |
| `bg_request` | POST | Super Admin | Workspace id; reason ≥ 30 characters; requester admin for 7+ days (else `403`, audited `BREAK_GLASS_REQUEST` denied); refused (`409`) if the caller already has a pending or active request for that workspace; all other Super Admins notified; audited `BREAK_GLASS_REQUEST` with the reason |
| `bg_list` | GET | Super Admin | Last 100 requests with status and active flag |
| `bg_decide` | POST | Super Admin, **not** the requester | Only `pending` requests. **Approval** additionally needs: approver and requester not linked by account lineage in either direction or through a shared creator / role-changer (`dms_bg_approver_refusal`); the approver **and** the requester to have held the admin role for 7+ days: `COALESCE(users.role_changed_at, users.created_at) ≤ NOW() - 7 days` (if neither is set, approval is refused); otherwise `403` with a message that says why and whom to ask, and audit `BREAK_GLASS_APPROVE_REFUSED`. Approve sets `expires_at = NOW() + 2 h`; requester and the workspace's Dept Admins notified with the reason; audited `BREAK_GLASS_APPROVED` / `_REJECTED` |
| `bg_end` | POST | Super Admin | Ends an active window now; audited `BREAK_GLASS_ENDED` with the request id and its workspace id (so project Auditors see it) |
| `audit` | GET | Auditor | Filters: `user` (employee id, email or name), `act`, `result`, `workspace_id`, `object_id`, `from`/`to` (YYYY-MM-DD, whole **IST** calendar days, converted to UTC bounds on the server), `page` (100 rows). `ts` in each row is ISO-8601 UTC with `Z` (the page shows it in IST, F5). Returns `rows`, `page`, `total`, `pages`, `actions` (distinct actions within the Auditor's own scope) and `org_wide`. Project auditors limited to their projects' workspaces. Reading is itself audited (`audit_read`) |
| `audit_export` | GET | Auditor | Same filters, every matching row as CSV (read and sent 5,000 at a time; if it stops part-way the last line says `EXPORT INCOMPLETE`); time column `ts_utc` (UTC, microseconds); cells starting with `= + - @ tab CR` are prefixed with `'` (CSV injection); audited `audit_export` |
| `audit_verify` | GET | Auditor or Super Admin | Recomputes the whole chain: `{ok, checked, broken_at, head}`; audited |

### 6.3 Review and approval API: `dms_review_api.php?action=…`

Rules live in `dms/lib/review.php`; tables in `sql/014_dms_reviews.sql` (`dms_reviews`, `dms_review_steps`). Same pipeline as the content API: signed-in user with roles read fresh from the DB, CSRF on every POST (`405` on the wrong method), the document fetched through the repository layer (`404` for anything the user cannot see), work in one transaction, an audit row whose object is the **document** (so the Dept Admin's "Who accessed this" shows review events too), then notifications (`kind = 'review'`).

What a review is: **one version** of a document sent to **1–10 reviewers**, either one after another (`sequential`, each is asked when the one before has approved) or all at once (`parallel`). Every reviewer must approve; one **reject** or one **return for changes** (remark of 10+ characters) closes it at once. At most one open review per document (enforced by the unique key `uq_review_open` too).

Rules checked on the server for every request:

| Rule | How |
|---|---|
| Who may send | The file's owner (a Contributor) or the workspace's Dept Admin; the file's virus scan must be clean and the workspace not read-only |
| Separation of duties | Neither the sender nor the file's owner can be a reviewer, nor an account in the sender's account lineage (the same lineage rule as role grants, 1.4 G1). Super Admins are never offered and are refused |
| Reviewer must be able to read | Candidates are workspace members who can read the file (folder rules and classification included). Re-checked when they decide: lost access = `403`, and the sender can give the step to someone else |
| Decisions bound to content | The review stores the SHA-256 of the version it was sent with. Once the document's current content differs (a new version was uploaded), no decision is accepted: the review closes as `outdated`, the sender is told, and the panel says to send the new version |
| Turn order | In sequential mode only the reviewer whose step is `pending` may decide; others get `409` "It is not your turn yet: … decides first" |
| Sealed record | When a review closes, an HMAC (key derived from the DMS master key, `dms_review_seal_key`) over every field the printed record shows is stored in `dms_reviews.seal`. `dms_review_seal_ok()` recomputes it on every view: a direct database edit shows as "Seal does not match" |
| Names frozen | Sender and reviewer names and employee IDs are copied in when the review starts, so the record reads correctly after an account is renamed or removed |

| Action | Method | Who | Notes |
|---|---|---|---|
| `doc` | GET | Anyone who can see the document | The review panel: current/last review with steps, progress, `can_start`, what *this* user may do (`me.can_decide`, `me.can_manage`), earlier reviews, seal state. The content hash is returned only to users with DOWNLOAD |
| `candidates` | GET | Whoever may send the file (owner or Dept Admin) | Members who may review this file, and how many were left out. Also used by the "change a reviewer" dialog |
| `tasks` | GET | Any member | "Waiting for me", "Sent by me", "Decided by me" (the Reviews view) |
| `summary` | GET | Any member | Counts for the nav badge (`waiting`, `overdue`) |
| `states` | GET | Any member | Review chips for a folder page; only for documents the user can see |
| `start` | POST | Owner or Dept Admin | `mode`, `reviewers` (ids, in order), optional `due_on` (today to one year ahead) and `note` (≤ 1 000 chars). Audited `review_start`; the reviewers whose turn it is are notified |
| `decide` | POST | The reviewer whose turn it is | `decision` = `approve` / `return` / `reject`, `remark` (required, 10+ chars, for return and reject). Audited `review_approve` / `review_return` / `review_reject`, and `review_approved` when the last approval closes it (with the seal) |
| `withdraw` | POST | Sender or Dept Admin | Reason of 5+ characters; reviewers who were waiting are told. Audited `review_withdraw` |
| `reassign` | POST | Sender or Dept Admin | Gives an undecided step to another eligible member, with a reason; both people are told. Audited `review_reassign` |

Every refusal is audited with result `denied`. The printable **approval record** (`dms_review_record.php?id=`) is shown to anyone who can see the document (others get the same `404` as a missing record, and the attempt is audited); opening it is audited `review_record`. It lists the version, content fingerprint (DOWNLOAD only), every decision with remark and time (IST), and the seal check. The UI is `assets/dms-review.js`, which plugs into `assets/dms.js` only through `window.DMS` and the events `dms:doc`, `dms:list` and `dms:view`. Hindi: server-rendered text in `lang/hi_pages.php`, script text in `assets/i18n/hi-live.js`.

### 6.4 Document types, automatic numbers and expiry

Code in `dms/lib/doctypes.php`; tables in `sql/015_dms_doc_types.sql`. `sql/026_dms_doc_types_plant.sql` adds the plant types MDCC (material dispatch clearance) and ACPT (acceptance letter); plant areas such as the CHP are folders, not types.

| Item | Rule |
|---|---|
| Types | `dms_doc_types`: code (used in the number), label (stored in `dms_documents.doc_type`, so retention rules keep matching by type name), and a JSON list of fields. Each field has a kind (`text`, `number`, `money`, `date`, `select`), and may be required or marked as the expiry date. Shipped types: Drawing (DRG), Contract (CON), Bank guarantee (BG), Minutes of meeting (MOM), Letter (LTR), Office note (NOTE), Report (RPT), Certificate or licence (CERT). No admin screen yet: change them in the table |
| Number | `SJVN/<project code>/<department code>/<type code>/<year>/<nnnn>`, for example `SJVN/NJHPS/CIV/DRG/2026/0042`. The year is the calendar year in IST when the number is given. The running number counts per project, department code, type and year (`dms_doc_counters`) and is taken with one atomic `INSERT … ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1)` inside the save transaction, under a `FOR UPDATE` lock on the document. A unique key on the generated column `dms_documents.auto_number` is the second guard. Numbers are audited (`doc_number`) |
| Department code | `dms_workspaces.dept_code`. The migration fills known department names (Finance → FIN, Civil → CIV …). For any other name, the code is made on first use from its initials (or its first three letters) and stored. Two departments with the same code share one series, so their numbers still never repeat |
| When | A document gets its number the first time it is saved with a standard type. The number never changes afterwards: a typed-in `doc_number` is ignored, and the type cannot be removed (`409`). Only the Dept Admin may change the type of a numbered document (`403` for others); the number stays. A number typed in before the type was chosen is kept in the fields as `earlier_number` |
| Fields | Validated on the server: required fields, real dates (1950–2100), amounts in rupees (commas and ₹ removed), select values from the list, text ≤ 200 characters without control characters, end date not before start date, BG claim date not before validity. Errors come back as `422` with `fields: {key: message}`. The values are stored in `dms_documents.type_fields` (JSON). The date field marked as expiry is copied into `expires_on` |
| Old clients | A save without `type_code` (bulk import, older scripts) keeps the free-text `doc_type` and `doc_number` as before. The UI shows such a type as "(old free-text type)" until someone picks a standard type |
| Description | `dms_documents.description` (`sql/031_dms_description.sql`): free text up to 1 000 characters with line breaks, edited with the details by anyone who may edit them, and part of the full-text index. A save that does not send it leaves the stored one |
| Filters | `search` takes `type=<code>` and `expiring=30|90|expired`, alone or with words. The same permission filter as every other search result applies. The folder list and search results carry `days_left`, and the UI shows a chip from 30 days before the expiry date |
| Reminders | `php dms/cli/expiry_reminders.php [--dry-run] [--quiet] [--workspace=UUID]`, daily. It notifies the owner and the workspace's Dept Admins (`kind = 'expiry'`) at 30 days, at 7 days and on or after the date. Each step is sent once per expiry date (`dms_expiry_notices`), and a changed date starts again. A first run that finds a document already inside a later step sends only that step. Files in the recycle bin are skipped. Each reminder is audited (`expiry_reminder`) |



### 6.4a Search inside files: OCR and its progress

Code in `dms/lib/textract.php` (reading), `dms/cli/textindex.php` (the run, every 10 minutes from cron), `dms/lib/searchtext.php` (the state shown); table `dms_ocr_progress` in `sql/027_dms_ocr_progress.sql`.

| Item | Rule |
|---|---|
| What is read | Public and Internal files only. Confidential and Restricted files are never put in plain text, and raising a file's classification removes its text at once |
| PDF | Read page by page: the text layer where a page has one, OCR (pdftoppm at 200 dpi + tesseract, English) for every page with under 40 characters, up to 2,000 pages, scanned pages rendered 20 at a time. A typed cover page does not stop the scanned pages after it. OCR stops after one hour per file (`-partial`); up to 2,000,000 characters are kept per file |
| Images | JPG and PNG are read with OCR |
| State in the details | `not_indexed`, `unsupported`, `waiting`, `reading` (scanned pages read / to read), `ready` (with `ocr`, `partial`), `no_text`, `failed`. Shown under "Search inside the file" with a bar that fills page by page; the panel asks `text_status` every 3 s while reading and every 10 s while waiting. `text_status` needs VIEW, gives the state and page counts only (never text) and is not audited (opening the details already was) |
| Progress rows | One row per version while it is read, written after each scanned page and removed when the file is done. A run clears rows left by a stopped run; a row not updated for 15 minutes is shown as waiting |
### 6.4b Findability: finding plant files and seeing what is missing

Code in `dms/lib/findability.php`, `dms/lib/repo.php` (`dms_search`, `dms_create_workspace`), `dms/config.php` (`folder_templates`) and `assets/dms.js`; tables and columns in `sql/028_dms_findability.sql`. Everything answers only from what the person may already open: each result goes through `dms_doc_perms`, and words from inside a file are shown only to people who may preview or download it.

| Feature | How it works | Who |
|---|---|---|
| **Search the type's fields** | `dms_documents.fields_text` is a generated column holding the values of `type_fields` (MDCC number, supplier, PO reference…) as plain words, and it is part of the full-text index `ft_doc_meta`. A result shows up to four filled fields. | Anyone with view rights |
| **Year and field filters** | Year matches the document date (or the upload date when there is none). "Field contains" works once a type is chosen; the field key must be one of that type's fields, so it is safe inside the JSON path. Both are written to the audit row of the search. | Anyone with view rights |
| **Open at the page** | The text index keeps a form feed between PDF pages, so a word found inside a file gives its page ("Page 2: …"). "Open at page N" opens the browser's PDF viewer at `#page=N` and asks it to mark the words. A scanned page has no text layer for the viewer to mark, so the found text is shown above the preview instead. Files indexed before this change get page numbers after `php dms/cli/textindex.php --rebuild`. | Those who may preview |
| **Saved searches** | `dms_saved_searches` keeps the words and filters under a name, at most 30 per person; the same name replaces the old one. Shown as chips under the search form. | Each person, their own only |
| **Fill the type form from the text** | "Fill from the file's text" in the type form reads the current version's searchable text: the value after a cue such as "MDCC No:", "Supplier:", "P.O. No." or the field's own label, dates in the usual Indian forms. It fills only empty fields and marks them; nothing is saved until the person presses Save. Confidential and Restricted files are never read, so they get no suggestions. | Those who may edit details |
| **Folder checklist** | The Dept Admin ticks the document types a folder should hold (`dms_folder_requirements`). Everyone who opens the folder sees each type as present (with how many) or missing, counting files in the folder and the folders below that the viewer may see. On the top folder the Dept Admin also sees every folder with gaps. Setting it is audited (`checklist_set`). | Set: Dept Admin; seen: everyone with view rights |
| **Folder templates by kind of plant** | A project has a kind (`dms_projects.folder_template`): standard office, hydro power plant, solar, wind or transmission line. A new department of the project starts with that kind's folders (for hydro: Contracts and LoAs, MDCC, Acceptance letters, Drawings, Bank guarantees, Inspection and test reports, Statutory clearances, Correspondence, MoMs), each with its checklist already set. Changing the kind affects departments added afterwards only. | Super Admin (project form) |
| **Related files by reference** | Under "Related files", files that carry one of this file's references (a field ending in `_ref` or `_no`, or the document number) in their number, fields, name, title or text are offered with the reason ("PO reference: …"), up to eight. One click links them; a linked file is no longer offered. | Seen: view rights; link: edit details |
| **Scan with the phone camera** | In the upload dialog, "Scan paper with the phone camera" takes page photos (`capture=environment`), lets the person turn, reorder or remove pages, optionally cleans them to look like a scan (grey, levels stretched), and builds one A4 PDF in the browser (JPEG pages, no library). The PDF then goes up like any file and is read by OCR in the next text-index run. Nothing leaves the phone until Upload is pressed. | Those who may upload |

Tests: `regress_bulk.php` section F (F0–F32).

### 6.5 My documents

Code in `dms/lib/mydocs.php`; one table in `sql/016_dms_my_docs.sql` (`dms_stars`). The view brings together, from every workspace the person can read:

| List | Source | Rule |
|---|---|---|
| Checked out by you | `dms_documents.locked_by` | Oldest first, with a Check in button. The count shows as a badge on the My documents button |
| Starred | `dms_stars` | Newest star first. Starring needs VIEW on the file; at most 500 stars per person. Stars are personal and not audited. A star stays when access is lost (it reappears if access returns) and goes when the file is purged |
| Recently opened | `dms_audit_log` | The person's own successful document actions (open, preview, download, watermarked read, upload, new version, edit, rename, check out/in, restore) in the last 90 days, newest first, with the last action. No table is written on each open; the list matches the audit trail exactly and uses the index `ix_user_action` |

Every row goes through `dms_doc_perms` like a search result, and files in the recycle bin are left out, so a list never shows a file the person can no longer see.

### 6.6 Office and text previews

Code in `dms/lib/rendition.php`; table in `sql/017_dms_renditions.sql` (`dms_renditions`). Needs LibreOffice on the server (`soffice`; found in the usual places or set with `DMS_SOFFICE`, `none` switches the feature off). Without it these types have no preview, as before.

| Item | Rule |
|---|---|
| Which files | DOCX, XLSX, PPTX, TXT, CSV. DWG is not converted: LibreOffice cannot draw it reliably. Files over `DMS_CONVERT_MAX_MB` (50) are not converted |
| When | The first preview of a version (or the first watermarked view of a Restricted one). The PDF copy is kept, so later previews are as fast as a PDF (about 0.1 s against about 2–3 s for the conversion here). A new version gets its own copy |
| Storage | The copy is encrypted like any version (`dms_store_file`: own data key wrapped with the master key, SHA-256 checked on every read). Plaintext exists only in a private 0700 folder under `storage/tmp` during the conversion, deleted afterwards whatever happens. Purging the document shreds its copies with its versions |
| Converter safety | Only versions that passed the upload checks (macro formats refused, OOXML with external targets refused, zip-bomb guard) and the antivirus scan. LibreOffice runs headless with a fresh profile per conversion (`-env:UserInstallation`), `--norestore --nodefault --nolockcheck`, under a time limit (`DMS_CONVERT_TIMEOUT_S`, 120). One conversion per version at a time (`GET_LOCK`). In production run PHP-FPM, and so LibreOffice, as a user with no network access beyond the database |
| Failure | A file LibreOffice cannot load is answered `422` "Download it instead", recorded as `failed` and not converted again for 24 hours. Every attempt is audited (`preview`, result `error`, with the reason) |
| Permissions and audit | Exactly as for any preview: PREVIEW on the document, the same download rate limit, audit `preview` with "(PDF copy)". Restricted files: people without DOWNLOAD get watermarked page images made from the copy, never the copy itself. The browser shows the copy with a note that the layout can differ slightly from Microsoft Office; Download still gives the original |

### 6.7 Several files at once

The file list has a checkbox on every file and one in the Name heading for the whole page. With files chosen, a bar offers Download as ZIP, Move, Change classification and Delete. Each action works on the chosen files that allow it, and says how many it left out.

| Action | How | Rule |
|---|---|---|
| Move, Delete | The browser calls `move_doc` / `delete_doc` once per file, one after another, and then reports what was done and what was not, with the reason for each | Exactly the single-file checks and audit: nothing new on the server to get wrong |
| Change classification | `bulk_classify` | EDIT_METADATA on each file; lowering only by the Dept Admin; plain text dropped for Confidential and Restricted; audited per file (`edit_metadata`, "(bulk)"). A file the person cannot see is answered "not found" without its name, and the refusal is audited |
| Download as ZIP | `download_zip` (POST with CSRF, so another site cannot start one) | DOWNLOAD on **every** file, or nothing is sent (so a Restricted file stops it for anyone but the Dept Admin). At most 50 files and `DMS_ZIP_MAX_MB` (200). Every file counts against the download rate limit and gets its own `download` audit row ("in a ZIP of N"); break-glass downloads notify the Dept Admins as usual. First pass: each file is decrypted and checked against its stored SHA-256 (and its CRC-32 taken) **before any byte is sent**, so a tampered file gives a clean `500` and an alert. Second pass: the ZIP is written on the fly ("stored", UTF-8 names, exact `Content-Length`, no data descriptors, so Windows and macOS open it); plain text never touches the disk. Repeated names get " (2)" |

### 6.8 Comments and @mentions

The file panel has a Comments section: who wrote what, when and on which version, oldest first. Typing `@` and a name offers the people who can be mentioned (keyboard: arrows, Enter or Tab to pick, Escape to close); Ctrl/⌘+Enter sends.

- **Who sees and writes comments:** whoever can open the file's content (preview, download, or the watermarked page viewer for Restricted files). Someone who sees only a file's details does not see the section, and the API answers `403`. Another department gets `404` as for the file itself. No comments can be added in a read-only workspace.
- **Who can be mentioned:** active members of the workspace who can open this file, not IT Super Admins and not oneself. A mention is kept only if the person is such a member and "@Their Name" is still in the text. Any other mention is dropped and only counted ("1 mention was not sent"), so a comment never tells its writer who exists elsewhere or what others may open.
- **Notifications:** each mentioned person gets a `mention` notification, and the file's owner a `comment` notification (not both). The notification carries the file (`dms_notifications.document_id`), so the Notifications list shows "Open file". Opening it still goes through the normal permission check.
- **Text:** plain text only, shown with `textContent` and `white-space: pre-wrap`. Control and direction-override characters are removed. At most 2,000 characters and 10 mentions. The Hindi layer never translates comment text or names.
- **Removal:** by the writer or the Dept Admin. The row stays (`deleted_at`, `deleted_by`) and the text is no longer sent. The section shows "Comment removed by … on …".
- **Audit:** `comment` (with who was mentioned) and `comment_delete` (success or denied). Comments go with the file when it is purged.
- Comments are stored in the database in plain text, like file names and details. Unlike file content, they are not encrypted at rest.

### 6.9 Related files

The file panel has a Related files section. Each link says what it means, read from this file: Related to, Replaces / Replaced by, Amends / Amended by, Reply to / Replied to by, Attachment of / Has attachment. It also shows the other file's number, its classification, its workspace when that is another one, and an optional note. Clicking the name opens that file. "Link a related file" opens a small dialog: choose what this file is to the other one, find the other file with the normal search, add a note if needed.

- **Who sees a link:** only someone who can see **both** files. The other file is checked quietly: no "denied" audit rows and no alerts, because the person did not ask for it. A link to a file they cannot see is left out and not counted, so it never reveals that the file exists. A link to a file in the recycle bin is hidden until the file is restored.
- **Who adds one:** someone who can edit this file's details and can see the other file, in a workspace that is not read-only. The other file may be in another department the person can see. Its own members see the link only if they can also see this file. Trying to link to a file one cannot see gets "not found" and is audited as denied.
- **One link per pair,** whichever way round (`pair_a`/`pair_b`, the smaller id first). To change what a link means, remove it and add it again. At most 50 links per file. A file cannot be linked to itself.
- **Who removes one:** someone who sees both files and can edit the details of either. Both files stay as they are.
- **Audit:** `link` and `unlink`, on both files. Links go with a file when it is purged (`ON DELETE CASCADE`).

### 6.10 Sharing one file outside the department

Decision D5 stands for roles and ACLs. This is a separate, narrow grant on **one document**, made by the Dept Admin in the file panel ("Shared outside the department").

| Rule | Detail |
|---|---|
| Who shares | Only the Dept Admin of the file's workspace, in a workspace that is not read-only, once the file's scan is clean. Others get `403` (audited). The person it was shared with cannot share it on. |
| With whom | One active employee, found by employee ID or email. Not a member of that workspace (members get folder permissions instead), not an IT Super Admin, not oneself, and not an account linked to the Dept Admin's by account lineage (as for role grants, F2). |
| What it gives | VIEW and PREVIEW on that file only, plus DOWNLOAD if chosen. Never for Confidential files: view only. Never anything that changes the file, and never its folder: the folder, the other files and search stay closed. `dms_doc_perms` asks `dms_share_bits` only when the person has **no** rights through the workspace; the usual rules apply on top (scanning, quarantine, recycle bin, download rate limit). |
| Restricted | Restricted files cannot be shared. If a shared file becomes Restricted, every share stops working while it stays Restricted. |
| Removal | When someone's role in the file's department is taken away (member removal, role revoke, HR transfer or separation, promotion to Super Admin), their shares on that department's files end too, whenever they were made (`dms_shares_end_for`); each is audited as `unshare` |
| Time and reason | 1 to 90 days, and a reason (5–300 characters). The person sees the reason and the end date. At most 25 active shares per file; one active share per person. |
| Ending | At the end date; or earlier by the Dept Admin (the person is told) or by the person ("Remove from my list"). Ended shares keep their row and stay listed for the Dept Admin. |
| Where the person finds it | "Shared with you" in My documents, or on the page itself for someone with no workspace. Opening it shows a notice with who shared it, until when and why. |
| Notifications and audit | The person and the file's owner are told (`share`). Audit: `share` (who, how long, view or download, reason; refusals as `denied`) and `unshare`. Previews and downloads through a share are audited with `[shared]`. |

### 6.11 Comparing versions

A file with two or more clean versions has "Compare versions" above its version list. The dialog opens on the latest version against the one before; any two can be chosen. It shows how many lines were added and removed, then the changes with three unchanged lines around each. Long unchanged stretches are folded ("12 unchanged lines"). A removed line and the line that replaced it come as a pair, with the changed words underlined.

- **What is compared:** the text, the way search reads it (`dms/lib/textract.php`): PDF text layer (`pdftotext -layout`), Word, Excel and PowerPoint text, TXT and CSV. Empty lines and spacing inside a line are ignored. Pictures, layout and formatting are not compared. If only those changed, the answer says "same text". Two versions with the same SHA-256 are reported as the same file without being opened.
- **No OCR here:** it can take minutes, so a scanned PDF or a picture has "no text to compare" (`422`) and the person is told to preview both versions instead.
- **Nothing is kept:** each version is decrypted and checked into a private temporary file (`0600`), the text is read, and the file is removed at once (also on failure). The text exists only in memory for that request. A version that fails its integrity check stops the comparison with a clean `500` and the same alert to IT as a download.
- **Limits:** each version at most 50 MB. Myers' diff with at most 1,000 lines added plus removed (worst case about 0.05 s and 60 MB). Beyond that the versions are "too different to show line by line". At most 3,000 rows are sent. Words are marked only within a changed line that has a partner.
- **Who:** someone with PREVIEW. For a Restricted file that is the Dept Admin only: the watermarked page viewer shows pictures of pages, never text. A version being scanned or blocked cannot be compared (`409`).
- **Rate limit and audit:** one comparison counts as two files against the download limit (`429` and a `denied` row when over). Audited as `compare` ("v1 with v2: +2 -2 lines", "identical files", "too different", or why there was no text). The diff text goes through `textContent` only and is never translated by the Hindi layer.

### 6.12 Reports

The Dept Admin has "Reports" in the side menu. It shows the figures of one department workspace for the last 30 days (a bar per day), the last 13 weeks or the last 52 weeks (a bar per week). Bars are rolling: the last bar always ends today.

- **At a glance:** files, folders and versions now; storage used against the quota (warning at 90%); uploads (new files and new versions); opens (downloads, previews and views of Restricted files) and by how many people; reviews in progress and how many are overdue; refused attempts (audit rows with result `denied` in this workspace).
- **Activity:** uploads per day or week, and opens per day or week. They are two charts, not one with two scales, because opens usually run far higher than uploads. The tallest bar carries its number; hovering gives each bar's dates and count, and "Show as a table" lists every bar.
- **What the files are:** files by document type (the eight largest, then "Other types" and "No type given") and by classification, in the fixed order Public, Internal, Confidential, Restricted.
- **Reviews:** how many were approved, rejected and returned in the period, the median time to decide, and the overdue reviews with a link to each file.
- **Most opened files** and **who uploaded** (top ten each), and **needs attention:** files blocked by the virus scan or still being scanned, storage over 90%, files in the recycle bin, files shared outside the department, and files checked out for more than 14 days.
- **Download as CSV:** the same figures, built in the browser. A cell starting with `=`, `+`, `-` or `@` gets a leading `'` so a spreadsheet does not run a file name as a formula.

Who: the workspace's Dept Admin, the project admin and the Super Admin, the same as the member list. The figures are counts and names of files and people the Dept Admin can already see; no file content, hash or storage key is sent. Nothing is stored: every request counts afresh from documents, versions, reviews, shares and the audit log. Viewing the report is audited as `report` with the period. Charts use one hue (`#3a5ca8`, a lighter step of the navy that keeps 3:1 against white), text stays in the text inks, and under forced colours the bars take the system text colour.

### 6.13 Email and scanner intake

The Dept Admin has "Email and scanner" in the side menu. It sets up ways for files to arrive without uploading them one by one: an **email address** (members send files as attachments) or a **scanner** (the scanner saves into a network folder). Each has a name, a top-level folder (made if missing, "Inbox" or "Scans" by default) and a classification (Public, Internal or Confidential; a file is made Restricted by hand after it arrives). At most 10 per workspace.

- **Tokens:** each address or drop folder carries a random 20-character token (`dms+<token>@sjvn.nic.in`, `<intake_dir>/scan/<token>/`), so it cannot be guessed. "New address" / "New folder name" replaces the token; the old one stops at once.
- **One way in:** `dms/cli/intake.php` (cron, every minute, one run at a time by a lock file) stores every file through `dms_ingest()`, exactly like a browser upload: type allowlist and content sniffing, Office/PDF/DWG structure checks, quota, antivirus, AES-256-GCM encryption, audit row `upload` with "email intake …" or "scanner intake …". A name already in the folder gets " (2)". Characters the DMS does not allow in names become "_".
- **Who may send email:** the From header must hold exactly one address, belonging to an active portal user who is a contributor or Dept Admin of the workspace and may upload into the folder. The sender must be confirmed by our own receiving mail server: only the topmost `Authentication-Results` header with our authserv-id (`DMS_INTAKE_AUTHSERV`) counts, and it must say `dmarc=pass`, or `dkim=pass` with `header.d` equal to the sender's domain, or `spf=pass` with `smtp.mailfrom` in the sender's domain. Headers from other servers are ignored. With no authserv-id set every email is refused, and the page says so. The mail server must strip incoming `Authentication-Results` headers that carry our authserv-id (RFC 8601).
- **Email limits:** at most 25 MB per message (`DMS_INTAKE_MAIL_MAX_MB`) and 20 attachments. Inline pictures with a Content-ID (signature logos) are skipped. A message delivered twice (same Message-ID) is taken once. Files are stored under the sender's name, with the subject as title and the tag `email`; the sender gets a DMS notification listing what was added and what was refused.
- **Scanner:** files are taken once untouched for `DMS_INTAKE_SETTLE_S` (30 s), so a half-written scan is never read. Each is copied into a private temp file before the checks, so the scanner cannot change it meanwhile. Hidden and temporary files are left alone. Files are stored under the Dept Admin who set the scanner up, tagged `scan`. If that person is no longer Dept Admin, or the folder was deleted, the scanner pauses, the Dept Admins are told and the files wait; another Dept Admin can turn it back on and becomes its owner. When the quota is full the file waits and is tried again (logged once an hour).
- **Nothing stays on disk:** each message is deleted after it is read, whatever the result; a taken or refused scan is deleted from the drop folder; temp copies are removed at once.
- **Log:** every file added or refused is written to `dms_intake_log` with the reason, and the last 50 are shown to the Dept Admin with a link to each file. Setting up, pausing, new tokens and removal are audited (`intake_add`, `intake_pause`, `intake_resume`, `intake_new_token`, `intake_remove`).
- **For IT:** the mail server delivers mail for `dms+*@sjvn.nic.in` (or `DMS_INTAKE_ADDRESS`) into the Maildir `<intake_dir>/mail/new`. Each scanner's drop folder is shared to that scanner alone (SMB or FTP, write only). `intake_dir` defaults to `<storage_dir>/intake`, outside the web root.
---

### 6.14 Encryption keys (KMS / HSM)

Every file version and preview copy has its own random AES-256 key (DEK). The DEK is stored only wrapped by a key-encryption key (KEK). `dms/lib/keys.php` decides which KEK wraps new DEKs and reads which one wrapped an old one.

- **Key id in every wrapped key:** `"DMSK" | 0x01 | id length | id | wrapped DEK`. Rows from before this (60 bytes, no header) are `k1`. The AAD is `dek:<storage key>|<key id>`, so a wrapped key opens only its own file, and only with the key it names. `sql/022_dms_keys.sql` widens `wrapped_dek` to 512 bytes for the header and Vault's ciphertext.
- **Local keys:** `k1` is the existing master key (`DMS_MASTER_KEY` or the key file). `k2`, `k3`, … are `master-kN.key` (base64, 0600) in the same key folder, made by `new-local-key`.
- **Vault Transit / HSM:** a key id `v:<name>` sends the DEK to HashiCorp Vault's Transit engine (`DMS_VAULT_ADDR`, `DMS_VAULT_TOKEN_FILE`, `DMS_VAULT_MOUNT`, `DMS_VAULT_NAMESPACE`, `DMS_VAULT_CA_FILE`) with the AAD as `associated_data`. The KEK never leaves Vault, which can keep it on an HSM (Vault Enterprise managed keys / seal). Only `https://`, except a Vault agent on this machine. Vault's own key versions (`vault:v2:`) are handled by Vault: rotating there needs nothing here, and old files still read.
- **Active key:** `DMS_KEY_ACTIVE` if set, else `keyring.json` in the key folder, else `k1`. A key is made active only after a wrap-and-unwrap check passes.
- **Fails closed:** the DEK is wrapped before the encrypted file is given its final name, so if Vault is down or refuses, the upload fails and leaves no file and no row. Reads of Vault-wrapped files fail with a server error; nothing falls back to another key.
- **Rotation:** `new-local-key` (or `use --key=v:<name>`), then `rewrap --all` (or `--workspace=UUID`), in batches with `--limit`. Only the wrapped DEKs change, by a conditional update (`WHERE wrapped_dek = <old>`), so a file changed meanwhile is left for the next run; the encrypted files are not rewritten. A rewrap with no scope, or with an option the command does not know, is refused. **Back up the key folder before every rewrap**: a DEK moved to a key that is then lost cannot be recovered. An old key may be retired only when `status` shows 0 files on it and a full backup cycle has passed.
- **k1 stays the HMAC root:** the audit chain, anchors and review seals are signed by the signing key, k1 unless moved with `keys.php sign-with` (6.19); rotating the file keys does not change it. With `protect-master`, `k1` is kept wrapped by Vault (`DMS_MASTER_KEY_WRAPPED_FILE`) and no plain copy needs to stay on disk; keep an offline copy in the safe (11.2).
- **Separation of duties:** keys are changed only with `php dms/cli/keys.php` on the server. The DMS administration page shows the Super Admin a read-only view (**Encryption keys**): the active key, where it is held, a live check, and how many files each key wraps. Changes are audited `key_new`, `key_use`, `key_rewrap`, `key_protect_master`; viewing is audited `key_status`.

### 6.15 Blocked files (quarantine review)

`rescan.php` only ever blocks a file; it never releases one. The Dept Admin reviews blocked files under **Blocked files** (`dms/lib/quarantine.php`; actions `quarantine`, `quarantine_rescan`, `quarantine_release`, Dept Admin of the workspace only, anyone else gets 404).

- **The list:** every live file of the workspace that is `quarantined` or has a version `pending` or `infected`, with each version's scan result, who added it and when (up to 200, blocked first). Opening the list is audited `quarantine_view`.
- **Scan again:** each blocked or waiting version is decrypted to a private 0600 temp file, scanned, and the temp file overwritten and deleted. Results are written under a lock on the document, only if the version was not changed meanwhile. A blocked version is cleared only by a scan that finds it `clean`: "not scanned" (no scanner while `av_required` is off) is accepted for a waiting version, as at upload, but never for a blocked one. If no version is left `infected`, the file opens again at its latest version (a false positive cleared by fixed signatures). If the scanner cannot be reached, or is not set up while `av_required` is on, nothing changes (503). Audited `av_review_rescan` with each version's old and new result.
- **Release:** only when the file is `quarantined` and its latest version is `clean` or `not_scanned`, that is after the Dept Admin restored an older clean version (`restore_version` refuses blocked versions) or added a clean one. A reason of at least 10 characters is required. The file opens at its latest version; the `infected` version stays blocked for good: it can never be downloaded, previewed, compared or restored, not even by the Dept Admin. Audited `av_release` with the reason.
- **Otherwise:** move the file to the recycle bin (the normal delete); purging it removes the blocked content.
- The other Dept Admins of the workspace get a `security_alert` notification when a file is released or cleared by a new scan.

### 6.16 Audit head anchors

The hash chain (D12) shows a row edited or removed in the middle, but not rows cut from the end, nor a chain rebuilt by someone with the key and database rights. So `php dms/cli/verify_audit.php` (`dms/lib/anchor.php`) also anchors the head **outside the database**:

- After a good check it appends `{ts, id, rows, head, prev, mac}` to `DMS_AUDIT_ANCHOR_FILE` (default `../sjvn_dms_anchors/audit-heads.log`, 0600). Each line is chained to the one before by an HMAC keyed from k1 (`sjvn-dms-audit-anchor-v1`). Put the file on another machine or a write-once share, and ship it to the SIEM with the syslog head line.
- The next run first checks every anchor line (an edited, removed or re-ordered line is seen), then compares the log with the last anchor: its row must still exist, with the same hash, and the log may only have grown. Otherwise: exit 3, a `LOG_ALERT` syslog line, a `security_alert` to every Super Admin, and **no new anchor** (so the evidence is not overwritten). A broken chain (exit 1) raises the same alarm.
- **Audit log → Check integrity** also shows whether the log matches the last anchor, or that none has been written yet. The web only reads the anchor file, never writes it.
- `--no-anchor` skips the anchor (for a restore drill on a copy). Unknown options are refused.

### 6.17 Weekly review for the CISO

`php dms/cli/weekly_review.php` (cron, Monday morning) lists what the most powerful people did in the last `--days` (default 7), for a second pair of eyes:

- **Break-glass:** every window approved: who asked, who approved, the reason, until when, and what the requester opened in that workspace during the window (list, search, view, preview, download, compare, by count). Break-glass times (server local time) are converted to UTC before they are matched with the audit log.
- **Accounts:** every account made, imported, changed (with the role change), switched off or on, deleted, or 2FA reset (only Super Admins can do these), with a count of accounts made Super Admin.
- **Roles:** every workspace or project role a Super Admin gave or took away.

It is mailed to `DMS_CISO_EMAIL` (comma separated; invalid addresses dropped) through the portal mailer. Without that setting, or with `--dry-run`, it is printed. `--csv=FILE` writes the same rows to a new 0600 file (never overwrites; cells that a spreadsheet would run as a formula are prefixed with `'`). Each real run is audited `weekly_review` (who it went to, failures). Exit 1 if a mail could not be sent.

### 6.18 Two-person approval

One Super Admin can only **ask** for two changes; a second Super Admin approves them under **DMS administration → Approvals** (`dms/lib/approvals.php`, table `dms_approvals`, `sql/023_dms_approvals.sql`):

- giving the **Project Admin** role (a project's structure and Dept Admins) or the **Auditor** role (the audit log);
- turning **on** "Project Admins may read department documents" for a project. The project's other changes in the same save are applied at once.

Rules: the approver is not the requester; their admin account is at least 7 days old; they are independent of the requester (neither created or promoted the other, directly or through a chain, and no shared creator: the break-glass rule); for a role, they must themselves be allowed to give it to that person (`dms_grant_refusal`). At approval every check runs again: the requester must still be an active Super Admin allowed to give the role, the project must still exist. One open request per change (asking again returns the open one). The requester may withdraw; a rejection needs a reason; a request lapses after 7 days. The role is recorded as given by the requester; the audit has `approval_request`, `approval_approve` / `_reject` / `_withdraw`, and the resulting `role_grant` / `update_project` row naming both people. Super Admins are told of new requests (`approval` notifications) and the requester of the decision; the nav item shows how many wait.

Taking a role away and turning the flag off stay immediate: they only reduce access. Dept Admins are still appointed by a Project Admin alone (not a Super Admin act). `DMS_TWO_PERSON=false` switches the rule off, only while the organisation has a single Super Admin (11.1); the Approvals page then says so.

### 6.19 Signing key id

The audit chain, its anchors (6.16), the review seals and the audit archive manifests are HMACs. They used to be keyed from k1 only, so k1 could never be retired. Now each names the local key that signed it, and the **signing key** can move on while older records keep checking against theirs (`sql/024_dms_signing_key.sql`):

- **Audit rows, alg 3:** `hash = HMAC(K, prev_hash | key_id | canonical row)`, K derived from the local key in the new `key_id` column. The check accepts alg 1, then 2, then 3 and never an older algorithm after a newer one (no downgrade); an old-format row cannot carry a key id. A row signed by a key that is not in the key folder stops the check there and names the key (`missing_key`; `verify_audit.php` exits 1 and alarms, the Audit page says which key to restore).
- **Anchors** carry `"k"`; **review seals** are stored as `kN:<hex>` (column widened to 80); **archive manifests** are v2 with `"k"`. Anchors, seals and manifests from before have no key id and check with k1 as before. A seal by a missing key does not pass.
- **Which key:** `DMS_SIGNING_KEY`, else `"signing"` in `keyring.json`, else k1. Only a local key (k1, k2, …): an HMAC needs the key bytes, which a Vault key never gives out.
- **Rotation:** `php dms/cli/keys.php sign-with --new` (or `--key=kN`): makes the next local key if asked, writes `keyring.json` (the active wrapping key is kept), and audits the change once with the old key and once with the new. `keys.php status` shows the signing key and the audit rows per key, with a PROBLEM line for a key that is missing; the Encryption keys panel shows it too.
- **Keep every key that ever signed**, and back up the key folder after a change: without it the records it signed can no longer be shown unchanged. Retiring k1 for signing does not retire it for file keys (6.14), and an attacker who steals an old key can still forge rows from that key's period: the anchors shipped off the box (6.16) are what catch that.

### 6.20 Digital signatures in PDFs (DSC / eSign)

In a PDF's details, **Check signatures** (anyone who may preview it) checks every signature in that version (`dms/lib/dsc.php`, action `signatures`):

- **Intact:** for each `/ByteRange` + `/Contents` pair (CMS / PKCS#7 detached: `adbe.pkcs7.detached`, `ETSI.CAdES.detached`, what Indian DSC tokens and eSign produce), OpenSSL checks the signature over exactly the bytes it covers. The value must sit exactly in the gap the byte range leaves, or the signature is "unreadable".
- **Signer:** name and organisation, issuer, serial, certificate end date; the signing time, reason and place written in the PDF (the time is the signer's claim, not a trusted timestamp).
- **Trusted:** the certificate chains (with the certificates the signature carries as intermediates) to a root in `DMS_DSC_CA_FILE`: a PEM bundle of the CCA India roots and the licensed CAs, kept by IT. Without it, an intact signature shows as "Signer not confirmed" and the page says why.
- **States:** Valid, Signer not confirmed, Certificate expired (intact, but the certificate has ended since; it may have been valid at signing), Broken (the covered bytes changed), Not supported (`adbe.x509.rsa_sha1`, `adbe.pkcs7.sha1`, timestamp-only), Unreadable.
- **Changed after signing:** each signature says whether it covers the whole file. If the last one does not, something was added after it (an incremental update) and the page warns. A countersigned file (signed, changed, signed again over everything) is not flagged.
- **Not checked:** revocation (CRL / OCSP): the server does not reach the internet. A later version can fetch CRLs through the proxy.
- Results are kept per version in `dms_dsc_checks` (`sql/025_dms_dsc.sql`; a version never changes) and redone when the CA file changes; the first check of a version is audited (`dsc_check`). Files over `DMS_DSC_MAX_MB` (50) are not checked; at most 20 signatures per file. The check runs on a decrypted copy in a 0600 temp folder that is removed afterwards.

## 7. Upload pipeline

```mermaid
sequenceDiagram
  autonumber
  actor U as User (browser)
  participant API as dms_api.php
  participant B as bootstrap + repo/authz
  participant V as dms_validate_upload
  participant Q as quota
  participant AV as ClamAV
  participant S as storage (DMS2)
  participant DB as MariaDB
  participant A as audit log

  U->>API: GET upload_check (folder_id, name, size)
  API->>B: session, fresh roles, UPLOAD on folder
  API-->>U: ok / not allowed type / too large / quota / name exists
  U->>API: POST upload (multipart file, X-CSRF-Token)
  API->>B: user, CSRF, dms_folder_for(UPLOAD) or dms_doc_for(NEW_VERSION)
  B-->>API: 404 if not visible (denial audited)
  API->>API: workspace and project active? else 409
  API->>V: size, name, allowlist, inner extension, finfo MIME, magic bytes, OOXML checks, text has no NUL
  V-->>API: 422 on failure (audited)
  API->>DB: same name live in folder? (new documents) → 409
  API->>Q: reserve: UPDATE used+reserved+n ≤ quota (atomic) + dms_quota_reservations row; register shutdown hook to release
  Q-->>API: 413 if full (audited)
  API->>AV: scan temp file
  alt infected
    API->>Q: release
    API->>A: denied, antivirus
    API-->>U: 422, Dept Admins notified
  end
  API->>S: DmsBlobWriter: random DEK, 1 MiB GCM chunks to .part, rename, sha256 while writing, wrap DEK (AAD = storage key)
  API->>DB: BEGIN; new: insert document / version: lock document FOR UPDATE, must be alive, next version_no FOR UPDATE; insert version; set current version (quarantine kept); quota commit; COMMIT; reservation closed
  API->>A: upload / new_version with name, version, size, sha256, av result (after commit; failure only logged)
  API->>Q: 80/95/100 % threshold notices (after commit)
  API->>DB: same sha256 in workspace and VIEWable by the uploader? → duplicate_of (after commit)
  API-->>U: document_id, version, status (available or scanning), duplicate_of
  Note over API,DB: Before commit, any exception: rollback, delete the stored blob, release the reservation once (500, or 404 if the document vanished). After commit nothing undoes the stored file.
```

Validation detail (`dms_validate_upload`, `dms_check_ooxml`):
- size 1 B .. 50 MB; `dms_clean_name` (≤200); extension in the allowlist; no executable-looking inner extension (`x.php.pdf`, `.docm.` …); `finfo` MIME must match the extension; magic bytes for PDF (`%PDF-`) and DWG (`AC10…`); TXT/CSV must not contain NUL in the first 64 KiB.
- Office (docx/xlsx/pptx), in this order (round 2, F7):
  1. **Zip layout** (`dms_ooxml_layout_ok`, before libzip opens the file): exactly one end-of-central-directory (EOCD) record, ending the file after its comment; the central directory directly before it (or before the Zip64 records); the first local header at offset 0; local entries in offset order covering every byte up to the central directory with no gaps. libzip trusts the last EOCD, so this stops a second package (or hidden entries) that another reader would see instead.
  2. `ZipArchive::CHECKCONS` (central directory must agree with the local headers); 1 to 20 000 entries.
  3. Names, read **by index**: no empty or over-long names, control characters, invalid UTF-8, backslashes, absolute paths, `//`, `.` or `..` segments, or encrypted entries; **duplicate entries** are refused after canonicalisation (`dms_ooxml_canon_name`: names Office would resolve to the same part).
  4. Entry names with `vbaProject`, `vbaData`, `activeX`, `macrosheets/` (Excel 4.0 **XLM** macro sheets), `/embeddings/oleObject*`, `/embeddings/package*`, or an executable extension (`.exe .dll .js .vbs .bat .cmd .ps1 .hta .lnk .scr .msi .jar .com .pif .cpl .wsf .wsh .vbe .jse`) refused.
  5. **Real inflated bytes** counted while reading every entry (the sizes in the zip directory are attacker-controlled; a mismatch with the declared size is refused): total ≤ 300 MB and, for entries over 1 MiB, ratio ≤ 200:1.
  6. `[Content_Types].xml` must exist; it and every `.rels` part (≤ 5 MB each) are **parsed with `XMLReader`**, no DTD, no entity declarations, no network; attribute values are read after XML decoding, so quoting and character references do not matter. A content type naming `macroEnabled`, `vbaProject`, `activeX`, `oleObject`, `ms-office.vba` or `macrosheet` is refused. A relationship whose type is a macro sheet or VBA project is refused wherever it points; a non-internal relationship of type `attachedTemplate`, `oleObject`, `frame`, `subDocument`, `externalLinkPath`, `package`, `aFChunk`, `control`, ActiveX, `externalLink` and similar (`DMS_OOXML_EXTERNAL_BAD_TYPES`) is refused (remote template / Follina class); targets starting `mhtml:`, `ms-`, `file:`, `javascript:`, `vbscript:`, `data:`, `smb:`, `search-ms:` and similar, or a UNC path, are refused whatever the target mode.

### 7.1 Encrypted blob format (DMS2)

```
blob   = "DMS2" | prefix (4 random bytes) | chunk* (last chunk marked final)
chunk  = u32 BE ciphertext length | 16-byte GCM tag | ciphertext   (≤ 1 MiB plaintext per chunk)
nonce  = prefix || u64 BE chunk counter                              (12 bytes; fresh DEK per file)
AAD    = "DMS2" || prefix || u64 counter || final flag (0x00 / 0x01)
wrapped_dek = GCM(KEK, DEK, AAD = "dek:" || storage_key)             (stored in dms_versions)
```

- Reordering, dropping, duplicating or truncating chunks fails authentication; a missing final chunk and any data after the final chunk are detected; the SHA-256 of the whole plaintext is checked at the end against `dms_versions.sha256`.
- Memory is constant (one chunk at a time) for upload, download, preview and `restore_version`.
- The AAD on the wrapped DEK binds it to its blob: copying a `wrapped_dek` onto another version row does not decrypt. `dms_unwrap_dek` falls back to a no-AAD unwrap only for legacy DMS1-era rows.
- Legacy `DMS1` blobs (one GCM message for the whole file) are still readable; all new writes are DMS2.
- `dms_delete_blob` overwrites the first 1 MiB with zeros before unlinking (best effort; crypto-shredding by deleting the DEK row is the real control).

Status after upload:

| Scan result | `av_required = true` (production) | `av_required = false` (developer machine only) |
|---|---|---|
| clean | available | available |
| infected | refused, not stored | refused, not stored |
| scanner missing (`not_scanned`) | stored, status `scanning`, version `pending`, cannot be opened until `rescan.php` clears it | available, version marked `not_scanned` |
| scanner error | stored, status `scanning`, version `pending` | stored, status `scanning`, version `pending` |

PHP must allow the upload size: `upload_max_filesize ≥ 50M`, `post_max_size ≥ 51M` (the developer machine has 2M / 8M today, so larger uploads fail before reaching the code, with the message "No file was received").

---

## 8. Threat model (STRIDE)

| # | STRIDE | Threat | Mitigations in the code | Residual risk / to do |
|---|---|---|---|---|
| T1 | Spoofing | Stolen password | Portal sign-in needs TOTP; 5 wrong codes lock sign-in for 15 minutes, the password must be re-entered after each wrong code, a used code is never accepted again (F13); session id regenerated at sign-in; 15-minute DMS idle timeout; failed passwords, OTPs and locks audited | TOTP secrets are stored in plaintext in `users.totp_secret`; no lockout on wrong passwords alone (only on wrong codes) |
| T2 | Spoofing | Session theft / CSRF / fixation | One hardened session start (HttpOnly, SameSite=Lax, strict mode, cookies only); CSRF token on every DMS POST, on portal `save_user` / `update` / `delete`, and on sign-out (POST only, F14); `Cache-Control: no-store` | `Secure` flag depends on PHP seeing HTTPS (G4); TLS must be enforced at the web server |
| T3 | Spoofing | Super Admin acts alone on content | Break-glass needs a second, independent Super Admin (account lineage), both of 7+ days' standing, 2 h, reason, Dept Admins notified; no self-grant; no workspace role for admin accounts; a Super Admin cannot appoint Dept Admins or add members; no grant to an account in the granter's lineage (F1, F2) | **R2:** two colluding, independent Super Admins, or a Super Admin and a colluding Project Admin, can still read. Lineage relies on `created_by` / `role_changed_by`, which are `NULL` for accounts created before round 2 and can be edited by a DBA |
| T4 | Tampering | File swapped or edited on disk | Per-chunk GCM tags + final-chunk flag + sha256 of plaintext checked on every read; DEK wrap bound to the storage key; random names; 0700/0600; headers withheld until the first chunk authenticates | An attacker with the master key and DB write can still replace content (R4) |
| T5 | Tampering | Audit rows edited or deleted | Triggers refuse UPDATE/DELETE; HMAC-SHA256 chain keyed from the signing key (6.19); `audit_verify`; head hash to syslog via `verify_audit.php` | **Triggers can be dropped by a DBA** (detected, not prevented); deleting the newest rows is detected only if the head is shipped off-box and compared (R3). **R5:** `db.php` connects as **MariaDB `root` with no password**: replace with a least-privilege account with only `SELECT, INSERT` on `dms_audit_log` (no UPDATE, DELETE, DROP, ALTER, TRIGGER) and `SELECT, INSERT, UPDATE, DELETE` on the other `dms_*` tables and `users` |
| T6 | Tampering | Path traversal / malicious names | `dms_clean_name` (no separators, control chars, reserved names, leading/trailing dots); blob path built only from a 64-hex key; OOXML entries with `../`, `/` or `\` refused | — |
| T7 | Tampering | Malicious upload (malware, polyglot, macro, ActiveX, OLE, remote template, zip bomb, script) | Allowlist + finfo MIME + magic bytes + OOXML checks (7) + real inflated-size and ratio caps + ClamAV; downloads are `octet-stream` + `attachment` + `CSP sandbox` + `nosniff`; preview only for PDF/JPG/PNG with a fixed MIME and a restrictive CSP | Malicious PDFs that exploit the browser's PDF viewer are not caught unless ClamAV signatures do; DWG and images are checked only by magic bytes; no CDR (content disarm) [Phase 3]. **R10: ClamAV is not installed on the developer machine** (`config.local.php` turns `av_required` off there) |
| T8 | Repudiation | User denies an action | Every read (list, view, preview, download, search) and change is audited with user, role in that workspace, IP, user agent, result, detail; portal sign-in, sign-out and user administration audited too; timestamps from the DB clock in UTC | Behind a reverse proxy, list it in `SJVN_TRUSTED_PROXIES` (`partials/client_ip.php`): only then is its `X-Forwarded-For` read, from the right, so rows show the real client and a client cannot choose its own address (test 36). A lock timeout can leave an action without its audit row (G3 remaining) |
| T9 | Information disclosure | IDOR / guessing ids | UUIDs; every object goes through `dms_folder_for`/`dms_doc_for`; 404 for missing and forbidden alike; search and listings filter per row; breadcrumb masks unviewable ancestors; `duplicate_of` only for viewable documents | Closed (R8): `list` counts and pages only the documents the user may view |
| T10 | Information disclosure | Admin or Project Admin reads content | No content action in the admin API; Project Admin policy off by default and never for Super Admins; Super Admin only via break-glass; no self-grant | R2. File names and search terms appear in audit `detail` and are visible to Auditors (R6) |
| T11 | Information disclosure | Restricted document leaves the system | Restricted = metadata only (no preview, no download) for all but the Dept Admin | Confidential documents can still be previewed and downloaded by members; the Dept Admin's own copy is unprotected; screenshots of metadata are always possible. **No watermark yet** [Phase 2] (R1) |
| T12 | Information disclosure | Bulk exfiltration by an insider | Rate limit 60 per 10 min; Super Admins alerted; repeated-denial alert (10 in 10 min) | A patient insider stays under the limit; no DLP; the alert repeats on every refused attempt while the count sits at the limit (noisy) |
| T13 | Information disclosure | Backup or disk theft | Blobs encrypted; DEKs wrapped; key in `../sjvn_dms_keys`, outside the storage directory and the database | **R4:** the key is still a file on the same server until KMS/HSM. Back up the key separately (11.2). Database dumps hold metadata (names, titles, tags) in clear |
| T14 | Information disclosure | Plaintext left on disk | No plaintext temp file in `restore_version` (streamed re-encryption); blob overwrite before unlink; crypto-shredding | PHP upload temp file holds plaintext until the request ends; `rescan.php` writes a 0600 temp file in `<storage_dir>/tmp` (deleted in `finally`); on SSD/SAN overwrite is not reliable (crypto-shredding is the real control only once DEK rows are gone from all DB backups too) |
| T15 | Denial of service | Disk filled | Quota reservation is atomic; 50 MB cap; 80/95/100 % alerts; reservation released exactly once (shutdown hook); reservation rows reaped by `purge.php` after a killed worker or crash; `--reconcile` reports counter drift | **R7:** reaping and reconciliation only happen once `purge.php` is scheduled (11.3); until then a crash still leaves `reserved_bytes` |
| T16 | Denial of service | Large / many requests | Page size 100; search limited to 300 candidate rows; constant-memory streaming | Every request writes an audit row under one global lock (`GET_LOCK`), which serialises all DMS requests; lock not obtained in 10 s → request fails (G3); `list` runs 2 queries per subfolder |
| T17 | Elevation of privilege | Contributor or member widens own rights | Role baselines fixed in code; only MANAGE_PERMISSIONS holders edit user ACL entries and never entries naming themselves; role entries, inheritance and folder moves are Dept Admin only; a document move may not gain rights or lift a deny / inheritance break; SHARE never grantable; Dept Admin cannot assign or demote a Dept Admin; folder rename only own folders; stale user ACLs removed on membership change | A Dept Admin can grant MANAGE_PERMISSIONS on a folder to a Viewer via ACL |
| T18 | Elevation of privilege | Stale role after transfer / separation; stale portal admin | DMS roles and the portal role re-read every request (`dms_current_user`, `portal_require_admin`); deleted user → session cleared; removal releases locks and user ACLs; ownership transfer action; `erp_sync.php` (stub) removes leavers' and movers' roles | Depends on HR/IT; `erp_sync.php` reads a CSV until the real ERP feed exists and is not scheduled yet |
| T19 | Environment | Dev server and dev config on a server | `config.local.php` documented as developer-only; setup warns if storage is inside the web root; every CLI script refuses web requests | **R5b:** the project has been run with **`php -S`** (single-threaded, no TLS, so the Secure cookie flag is off): developer laptop only. `config.local.php` (AV off) must not be deployed. `dms/cli/setup.php` and the test suite connect as `root` without a password |
| T20 | Information disclosure | A file shared outside its department reaches the wrong person, or is kept open too long | Dept Admin only, one named active employee, reason and end date (≤ 90 days) required, Restricted never and Confidential view only, a share stops when a file becomes Restricted, account lineage check, person and owner notified, every share, ending and access audited (`[shared]`), Dept Admin sees all shares and can end them at once (6.10) | A Dept Admin can still share an Internal or Confidential file (view) with any employee for up to 90 days without a second approval; a viewer can photograph the screen |

Residual risks summary for sign-off:

| # | Risk | Owner action |
|---|---|---|
| R1 | No watermark; Confidential previews/downloads and the Dept Admin's Restricted copy leave the system unmarked | Phase 2: watermark, server-rendered page images |
| R2 | Collusion between independent people (two Super Admins, or a Super Admin and a Project Admin); lineage depends on `created_by` / `role_changed_by` (`NULL` for older accounts, editable by a DBA); project flag is one-person. Side effect of the lineage rule: a single-root-admin deployment cannot appoint Project Admins or auditors or approve break-glass until an independent Super Admin exists (11.1) | Phase 2: accounts only from HRMS, two-person approval of the flag and of Super Admin grants (built, 6.18); review `user_create` + `role_grant` pairs weekly; go-live check in 11.1 |
| R3 | Audit anchors (6.16) need `verify_audit.php` scheduled and the anchor file kept off this server (another host or write-once share, and the SIEM); triggers can be dropped by a DBA | Schedule it daily; mount the anchor file from another host; forward syslog to SIEM |
| R4 | Master key is a file on the application server unless file keys are wrapped by Vault / HSM and k1 is kept wrapped (6.14); key holder + DB write can forge content and audit | Vault Transit / HSM (6.14); audit key id [Phase 2] |
| R5 | The developer machine runs as MariaDB `root` with an **empty password** (`config/database.local.php`) | **Built:** credentials come from `SJVN_DB_*` / `SJVN_DB_PASS_FILE` (`config/database.php`); `cli/db_user.php` makes the least-privilege account (DML per table, audit log insert-only, no DDL); a real web server refuses `root` or an empty password (test 43). Left for go-live: make the account on the server and set the pool variables (`docs/deploy-web-server.md`) |
| R5b | `php -S` used in development | Production on Apache/Nginx + PHP-FPM with TLS only |
| R6 | Audit `detail` contains file names and search terms, visible to Auditors | Accept or redact [decision] |
| R7 | Reaper and reconciliation are built into `purge.php` but no job is scheduled yet | Install the cron entries (11.3) |
| R8 | Closed: `list` `total`/`pages` are counted after the permission check (test 35) | None |
| R9 | Closed in round 2: sign-out is POST + CSRF token (F14) | None |
| R10 | ClamAV not installed on the developer machine (`av_required` off there) | Install ClamAV on every shared server; EICAR test before go-live |

---

## 9. User interface per role

The UI pages (`dms.php` for content, `dms_admin.php` for administration, `dms_audit.php` for audit, with `assets/dms.js`, `dms-admin.js`, `dms-audit.js` and `dms*.css`) are built on top of the APIs above, in the portal's DBIM / GIGW accessible style. All screens: labelled form fields, keyboard operable, visible focus, plain English messages, data written with `textContent` / `htmlspecialchars` only. The pages decide which buttons to show from the `perms` list the API returns; the API enforces the same rules again. For a Restricted document without DOWNLOAD the details panel says the document is metadata-only instead of offering Preview or Download. The folder Move menu item, the inheritance switch and the "A role" rule option (and Remove on role rules) are shown only to the Dept Admin; others see a read-only note on the inheritance state, and an API refusal is shown with the API's own message. The sign-out button is a POST form and is never hidden by the DMS scripts. The audit page shows times in IST, labels its date filters "From date (India time, IST)" / "To date (India time, IST)", and says the CSV stays in UTC (`ts_utc`). Unread notification counts carry screen-reader text. Layout was measured in headless Chrome at 1440, 1280, 1100, 1024, 768 and 375 px wide: the page does not scroll sideways (on phones the file table scrolls inside its panel and the More menu opens as a bottom sheet). A screen reader and keyboard pass is still a go-live check (10).

| Role | Screens | API actions used |
|---|---|---|
| Viewer | Workspace list; folder browser with breadcrumb, sort, filter, pages; document details with versions; preview; download (not Restricted); search; notifications | `workspaces`, `list`, `doc`, `preview`, `download`, `search`, `notifications`, `notif_read` |
| Contributor | Viewer screens + upload (with pre-flight, conflict → "upload as new version"), new folder, rename own folders, rename/move/delete own documents (no folder moves), metadata form, check out / check in, restore an old version, own recycle bin items, quota bar | + `upload_check`, `upload`, `mkdir`, `rename_*`, `move_*`, `delete_*`, `update_meta`, `checkout`, `checkin`, `restore_version`, `recycle`, `quota` |
| Dept Admin | Contributor screens + full recycle bin (restore, purge), folder permissions (ACL editor incl. role rules, break inheritance), move folders (Dept Admin only), members (add/remove Contributor and Viewer), transfer ownership, document access history, largest files, Restricted preview/download, quarantined documents and the Blocked files review (6.15) | + `restore`, `purge`, `acl`, `acl_set`, `acl_remove`, `set_inherit`, `members`, `member_add`, `member_remove`, `transfer_ownership`, `doc_history` |
| Project Admin | Admin page: own projects, workspaces with usage, create workspace, set workspace quota / archive, assign Dept Admins (the only role that can), add and remove members, members list. Content only when the project flag is on (read-only) | `overview`, `roles`, `users_lookup`, `create_workspace`, `update_workspace`, `assign_role`, `revoke_role`, `members`, `member_add`, `member_remove` |
| Super Admin | Admin page: org pool, all projects, create/update project (quota, flag, close), workspaces, Project Admins and Auditors (subject to the lineage and 7-day rules), members list and member removal (no member add, no Dept Admin appointment); break-glass page (request with reason, approve/reject others' requests, end early, list); audit chain check | all admin actions except `audit`/`audit_export`; `bg_*`; `audit_verify` |
| Auditor | Audit page: filters (person, action, result, workspace, object, IST dates), times shown in IST, 100 rows per page with total and page count, CSV export, chain verification. No content | `audit`, `audit_export`, `audit_verify`, `overview`, `roles` |

---

## 10. Test plan

Tests live in `dms/tests/` and run from the command line; **no web server is started**. `dms/tests/run.php` builds an isolated fixture (users `@dms-test.local`, projects `DMST-*`, a private temporary storage directory under the system temp dir, `DMS_AV_REQUIRED=false`), then calls the real `dms_api.php` / `dms_admin_api.php` through `dms/tests/call.php`, one PHP CLI process per request (session id, CSRF token, files and last-seen time given as JSON on stdin; body to stdout, HTTP status to a meta file). `call.php` refuses to run outside the CLI. The storage layer accepts a non-uploaded temp file only when `PHP_SAPI === 'cli'` and the runner has defined `DMS_TEST`, never on a web request. The runner prints PASS/FAIL per test and a summary, removes the fixture, and exits non-zero on any failure. Audit rows written during the run stay (the log is append-only) and are HMAC-chained with the configured master key.

How to run (developer machine, MariaDB running, schema applied, master key present in `../sjvn_dms_keys/master.key` or `DMS_MASTER_KEY`):

```
php -l dms_api.php dms_admin_api.php dms/bootstrap.php dms/lib/*.php     # syntax
php dms/tests/run.php            # all 52 tests (45 needs Chrome and Node 20+)
php dms/tests/run.php 5 9        # only tests 5 and 9 (the fixture is always built)
DMS_TEST_KEEP=1 php dms/tests/run.php   # keep the fixture for inspection
```

Current result (28.12.2026): **52 / 52 tests pass, 1,141 checks, 0 failed** (without LibreOffice; with Chrome and Node 20 installed; without LibreOffice test 26 checks only the switched-off behaviour, without Chrome test 45 checks only the HTTP headers). The runner connects as `root` without a password to database `sjvn` (developer machine only; test 43 checks the least-privilege account the server uses, R5).

The fixture follows the round-2 rules: `sa1` is aged to 30 days with `created_by` / `role_changed_by` set to `NULL` (an independent Super Admin); `sa1` appoints the Project Admins `pa` (P1) and `pa2` (P2); the Project Admins appoint the Dept Admins; members are added by a Dept Admin or Project Admin, never by the Super Admin. `sa2` stays new so test 5 still checks the 7-day rule.

**Do not run two copies of `run.php` at the same time** against one database: its cleanup removes every `@dms-test.local` user and `DMST-` project, so a second run wipes the first run's fixture and the first run then fails with `401` "Your session has ended".

| # | Test | What it proves |
|---|---|---|
| 1 | P1/HR member cannot reach a P1/Finance document | 404 on every action + `denied` audit row |
| 2 | P2/Finance members cannot see P1/Finance | Isolation is by workspace, not department name |
| 3 | Search and folder listing never leak another workspace | Permission-filtered search / list |
| 4 | Viewer cannot write; contributor cannot touch others' files or purge | Role baselines, ownership rule |
| 5 | Super Admin reads content only through approved, time-bound break-glass | No self-approval; expiry |
| 6 | Project Admin: no content by default; read-only when policy is on | D4 |
| 7 | Explicit DENY beats allow; `inherit_perms = 0`; moving under a denied folder | Folder algorithm (4.3) |
| 8 | Restricted: only the Dept Admin can preview or download | D11 |
| 9 | Upload validation: type sniffing, macros, names, size, zip bomb | 7 |
| 10 | Quota: atomic reservation, 413 over quota, recycle bin counts, purge frees | D7 (`dms/tests/reserve.php` races reservations) |
| 11 | CSRF and HTTP method enforcement | 403 without token, 405 on wrong method |
| 12 | Removing a member / deleting a user takes effect on the next request | Fresh roles per request |
| 13 | Audit chain verifies and the log is append-only | Triggers refuse UPDATE/DELETE; chain intact |
| 14 | Blobs are encrypted; a tampered blob fails closed | DMS2 authentication; no plaintext sent |
| 15 | Same name → 409; new version; `restore_version`; checkout blocks others | Versioning and locks |
| 16 | Folder depth limit, no move into own subtree, no cross-workspace move | Tree integrity |
| 17 | Super Admin / Project Admin cannot self-grant a workspace role | G1 regression |
| 18 | Dept Admin cannot remove or demote a fellow Dept Admin (`member_add` replace path) | G1 regression |
| 19 | Contributor cannot move a folder out from under a deny, or rename others' folders | `move_folder` / `rename_folder` rules |
| 20 | Super Admin cannot appoint Dept Admins (`403`) or add members (`404`); lineage blocks grants (Project Admin to an account he created, Super Admin to an auditor he created, shared creator); a Contributor cannot move even his own folder, set inheritance or set a whole-role rule (database checked unchanged); a Dept Admin can move a folder (17 checks) | F1, F2, F3 |
| 21 | Review, sequential: owner sends to two reviewers; a non-owner Contributor and a Viewer cannot send (`403`); another department cannot see the panel; sender, other departments and Super Admins are refused as reviewers (owner too, even when the Dept Admin sends); duplicate reviewer, past due date, unknown mode, missing CSRF, GET → refused with nothing created; review bound to the version's SHA-256; only the reviewer whose turn it is is notified; second open review `409`; turn order; short remark refused; sealed record; a database edit breaks the seal; audit rows (44 checks) | 6.3 |
| 22 | Review: a new version outdates an open review (no decision recorded); reassign; parallel review closed by one rejection; withdraw; a reviewer who loses access cannot decide (31 checks) | 6.3 |
| 23 | Doc types: the number pattern (none for an outsider's workspace); a missing required field, an unknown type or a select value outside the list → `422` with nothing numbered; first and next numbers in sequence; a re-save or a typed number does not change the number; the database refuses a duplicate number; a contributor cannot retype a numbered file (`403`) or remove its type (`409`), while the Dept Admin can and the number stays; an old-style save keeps free text, which later becomes `earlier_number`; contract date and amount checks; `expires_on`; the doc API fields; a viewer cannot edit; each number audited once (31 checks) | 6.4 |
| 24 | Doc types: type and expiry filters, with and without words, permission-filtered across departments; `days_left` in the folder list; reminders: a dry run sends nothing; owner and Dept Admin only; the same day twice → once; the 7-day and expired steps for a moved date; the recycle bin is skipped; a bad `--workspace` is refused (21 checks) | 6.4 |
| 25 | My documents: a star needs access (`404` for another department, nothing stored), is personal, idempotent, POST and CSRF only; recent is per person, newest first, with UTC time, and a refused open does not count; a deny rule hides a file from recent and starred but keeps the star; checkouts list, count and check-in; the recycle bin hides a file and a purge removes its star (30 checks) | 6.5 |
| 26 | Office previews: with the converter off a docx is not previewable (`415`); with LibreOffice the first preview converts, the PDF holds the text, the stored copy is encrypted with size and hash recorded, the second preview reuses it, both are audited as a PDF copy; another department `404`; download still gives the original; a Restricted docx: the viewer cannot preview it but gets a page count and a watermarked PNG; a file LibreOffice cannot load → `422`, recorded, not converted again; a new version gets its own copy; purge shreds every copy (27 checks) | 6.6 |
| 27 | Bulk: classification per file (another department refused without its name and audited; a contributor cannot lower; unchanged reported; a viewer changes nothing; over 100 files, unknown value, missing CSRF refused); ZIP: valid, original contents, repeated names get (2), one audit row per file; a file of another department or a Restricted file for a viewer → nothing sent, the Dept Admin may; GET, missing CSRF, over 50 files, over the size cap and over the rate limit refused with no download rows; a tampered file → clean `500` with no ZIP bytes (29 checks) | 6.7 |
| 28 | Comments: a viewer reads and writes, another department gets 404; the people to mention leave out oneself, other departments and IT; a mention is kept only for such people named in the text, with a notification carrying the file; the owner is told once; text stored plain and cleaned; empty, over 2,000 characters, over 10 mentions, missing CSRF and GET refused; removal by someone else refused and audited, by the writer or the Dept Admin allowed, the row kept and its text no longer sent; Restricted: readable with the watermarked viewer, `403` and not mentionable with details only (32 checks) | 6.8 |
| 29 | Related files: a link is seen from both files and the way round; a viewer cannot add or remove; the same pair the other way, a file to itself, an unknown kind, a long note, missing CSRF and GET are refused; another department cannot list; linking to a file one cannot see is 404 and audited; across departments each side sees the link only if it sees both files, with no "denied" rows; the recycle bin hides a link and restoring brings it back; removal by someone who can edit either file; audited on both files; links go with a purged file (29 checks) | 6.9 |
| 30 | Sharing: a contributor cannot share (audited) or list shares; the Dept Admin shares with an HR member, who gets read rights on that file only (preview, download audited `[shared]`), not the folder, other files or search, cannot edit, delete or share on; person and owner told; duplicate, oneself, a member, IT, unknown, 0 or 91 days, short reason, missing CSRF, GET and a lineage-linked account refused; Confidential view only; Restricted stops it and blocks new shares, and Internal brings it back; someone with no workspace sees a view-only share; ending by the Dept Admin (told), by the person and by date; ended shares listed; audited (52 checks) | 6.10 |
| 31 | Compare: a viewer compares two text versions (given in either order), two lines out and two in, the changed word marked, line numbers, audited, no decrypted copy left; the same version twice, a version of another file and another department refused; identical files said so; Word paragraphs compared; a PDF with no text layer gets "no text"; a version being scanned `409`; rate limit `429` audited; a tampered version gives a clean `500` with no copy left; Restricted: the viewer cannot, the Dept Admin can (23 checks) | 6.11 |
| 32 | Reports: a contributor, a viewer, another department and another project's Dept Admin refused (audited), the project admin and IT allowed; 30 daily, 13 and 52 weekly bars; an unknown period falls back to 30 days; files, types, classifications and open reviews match the tables; bars add up to the totals; a new upload, two opens by two people, a refusal and a 20-day check-out show up; no storage details; viewing audited; HR figures stay apart from Finance (30 checks) | 6.12 |
| 33 | Intake: only the Dept Admin sees and sets up intake (another department refused); Restricted, empty names and other kinds refused; tokens, folder and drop folder made, address shown, setup audited. Email: two attachments stored under the sender with the subject as title, a .exe refused, the signature logo skipped, upload audited, sender notified, message and temp copies removed; the same Message-ID taken once; a name clash gets "(2)"; refused: another server's pass, our server's fail (with a forged pass below it), a viewer, another department, a stranger, no attachments; paused and old addresses refused. Scanner: stored under the Dept Admin as Confidential, a .exe refused and logged, hidden files left, a clash gets "(2)"; when the owner is no longer Dept Admin it pauses and the file waits until another Dept Admin turns it on; removal keeps the log, which shows no tokens (44 checks) | 6.13 |
| 34 | Keys: wrapped file keys name their key; a new local key and a Vault (HSM) key take over new files; rewrap moves old ones without touching the files; Vault down or a wrong token fails closed; key bound to its file; k1 kept wrapped by Vault; IT sees status, a missing key flagged | 6.14 |
| 35 | Folder list: the total and the pages count only files the user may view; pages do not overlap or skip; the order holds across pages | R8 |
| 36 | Client address: headers believed only from a listed proxy; a spoofed X-Forwarded-For ignored; chains read from the right; HTTPS from the proxy; audit rows carry the real client | T8 |
| 37 | Blocked files: only a Dept Admin reviews them; scan again (threat again, false positive, scanner down); release only when the latest version is clean, with a reason; the blocked version stays blocked; audited, other Dept Admins told | 6.15 |
| 38 | Audit anchors: each verify run anchors the head outside the database; the next run sees a log cut short, a rewritten row or an altered anchor file: exit 3, Super Admins told, no new anchor | 6.16 |
| 39 | Weekly CISO review: approved break-glass (who, why, what was opened), Super Admin account and role actions; CSV with formula guard; mail only to `DMS_CISO_EMAIL`; audited | 6.17 |
| 40 | Two-person approval: a Super Admin only asks for a Project Admin or Auditor grant and for turning on Project Admin reading; a second, independent, not-new Super Admin approves; withdraw, reject with a reason, expiry, checks again at approval; turning off stays immediate (27 checks) | 6.18 |
| 41 | Signing key: new audit rows are alg 3 and name their key; the chain checks across a change of key; a swapped key id, a downgrade or a missing key is caught; anchors and review seals name their key; old unkeyed ones still check; `sign-with` keeps the keyring (23 checks) | 6.19 |
| 42 | DSC: a signed PDF valid against the CA file, signer and issuer shown; a changed byte → broken; additions after signing flagged; two signatures; an expired certificate; no CA file or another CA → not confirmed; kept per version, redone when the CA file changes; PDFs only, preview right needed (20 checks) | 6.20 |
| 43 | DB account: `db_user.php` makes the account with a random password in a 0600 file (never printed); the DMS works through it; it cannot change the audit log, create, alter or drop anything, or read other databases; `--refresh` adds new tables; a real web server refuses `root` or an empty password (15 checks) | R5 |
| 44 | Gaps from this list: the breadcrumb shows "…" (no name, no id) for a folder above that one cannot see; a quarantined file is frozen for all but the Dept Admin and stays quarantined on a new version; the audit CSV neutralises formulas; `erp_sync.php` dry run changes nothing, a leaver loses every role, a mover the old department, an unknown employee is reported (exit 1) | 4, 6.15, F5 |
| 45 | In a real browser (headless Chrome driven by `dms/tests/ui_smoke.mjs`, Node's own WebSocket, against `php -S`): file list, selection bar and Clear, details panel (type form, versions, review panel, star), My documents, search with the type and expiry filters, the signature check, Hindi page and panel, nothing wider than a 375 px phone, Approvals for a Super Admin, audit verify for an Auditor, no JavaScript error and no PHP warning. Over HTTP: download headers (attachment, UTF-8 name, octet-stream, nosniff, no-store, sandbox), preview headers (inline, locked CSP, same-origin framing), 401 without a session. Skipped with a note when Chrome is missing (`DMS_TEST_CHROME`) | 9, 6.1 |
| 46 | Removal closes shares | Shared while an outsider, then a member: member removal, role revoke and HR separation each close the file (404) and end the share; audited |
| 47 | Idle sign-out | `summary` and `text_status` leave the idle clock alone, ordinary requests restart it, nothing revives a session past the limit; audited once (`session_ping.php`: `regress_portal.php`; the "Are you still there?" question: test 45) |
| 48 | Same moment | Break-glass approve and reject sent together: one decision, one audit row; a misspelt decision 422; six departments at once never exceed the project quota; odd quotas 422, huge page numbers answered; no role for a deactivated account |
| 49 | Search, dates, names | Hindi words with vowel signs inside files; a number inside a longer one next to a whole match; impossible dates 422 and the old date kept; invisible characters dropped from names |
| 50 | Audit export | Every row once, newest first; the audit row records the number |

Standalone regression suites (each builds and removes its own fixture; run them one at a time):

| Suite | Covers | Current result |
|---|---|---|
| `php dms/tests/regress_api.php` | Super Admin content-role lockout and grant notifications; promoted admin keeps no workspace role; role ACL entries and `set_inherit` Dept Admin only, `acl_remove` scope; sha256 and `duplicate_of` need DOWNLOAD; audit API UTC `Z` times, IST day filters, CSV `ts_utc`; purge through `dms_purge_folder` / `dms_purge_document`; restore-vs-purge race with a real `FOR UPDATE` lock (R1–R8); lineage on grants and break-glass, refusal texts (V1–V4, V1b2, V2b2, V2c2); moves cannot lift a deny | 106 passed, 0 failed |
| `php dms/tests/regress_repo.php` | 11 purge re-checks under lock (API and `purge.php`); 12 `rescan.php` latest-version lock; 13 reservation rows, `dms_quota_reap`, `purge.php --reconcile [--apply]`; 14 `setup.php` key migration, refusal without `--new-key`, atomic 0600 key, 0700 key folder | 39 passed, 0 failed |
| `php dms/tests/regress_ooxml.php` | `dms_check_ooxml` on hand-built zips: duplicate entries, EOCD / layout tricks, XLM macro sheets, external relationships, entity / DTD refusal, real inflated size and ratio caps (no database rows) | 69 / 69 passed |
| `php dms/tests/regress_bulk.php` | Organisation scale: chunked resumable upload, the bulk import CLI, CSV workspace setup and the full-text search (a 14-page scan and a typed page followed by scans are read to the last page; the search-text state and its progress; findability: type fields, year and field filters, the page of a hit, saved searches, fields from text, folder checklist, related files by reference, folder templates; a hit in a 400-page text found without loading the whole text; a Viewer's file found behind 320 matches they may not see; at scale: per-person limits, one ZIP at a time, year filter as date ranges, parallel OCR workers and claims, the OCR queue in the overview, health.php, purge of orphan uploads, a project kind in the setup CSV) | 190 passed, 0 failed |
| `php dms/tests/regress_portal.php` | `load.php` admin-only; OTP limit, 15-minute lock, password re-entry, no replay, same rules in first-time setup; POST + CSRF sign-out; `update.php` `role_changed_by`, role cleanup on promotion (deny entries kept), last-admin guard; `delete.php` POST, CSRF, demoted admin refused, self-delete refused, last-admin guard; `save_user.php` `created_by`; array-valued POST fields | 64 passed, 0 failed |

The review fixture re-adds the user `rev` to Finance before tests 21–22, because test 12 removes that member (before 12.12.2026 tests 21–22 passed only when run on their own).

Not covered by an automated test: the Office preview dialog (needs LibreOffice in the browser run), the printed approval record page, the `syslog` line of `verify_audit.php` (its run, exit codes and anchors are test 38), screen reader and keyboard use, and Chrome only (no Firefox or Safari run). The restore `409` and the lineage message texts are covered in `regress_api.php`. The items listed here before (selection bar and bulk actions, My documents and the star, type form, search filters, review panel, Hindi, phone width, quarantine freeze and new version, breadcrumb masking, download headers, CSV formulas, `erp_sync.php`) are tests 44 and 45.

Manual checks before go-live: screen reader and keyboard pass on the three UI pages; ClamAV EICAR test file refused on the production server; `verify_audit.php` OK after a restore drill.

---

## 11. Operations

### 11.1 Setup

1. PHP 8.5 with `openssl`, `sodium`, `fileinfo`, `zip`, `mysqli`, `mbstring`. `php.ini`: `upload_max_filesize = 50M`, `post_max_size = 51M`, `session.cookie_secure = 1`, `SJVN_TRUSTED_PROXIES` = the address(es) of the reverse proxy or load balancer, if TLS ends there (the real client IP for audit and rate limits, and HTTPS from `X-Forwarded-Proto` for the Secure cookie and HSTS), `expose_php = Off`. HttpOnly, SameSite and strict mode are set in code (`partials/session.php`).
2. Web server: Apache or Nginx with PHP-FPM, TLS only (HSTS). **Not `php -S`.**
3. Make the portal's MariaDB account with `php cli/db_user.php --user=sjvn_app --pass-file=/etc/sjvn/db.pass --owner=www-data` and set `SJVN_DB_USER` / `SJVN_DB_PASS_FILE` in the PHP-FPM pool and for cron (`docs/deploy-web-server.md`, R5). Keep a separate DBA account for migrations, and run `--refresh` after each one that adds a table.
4. Set `DMS_STORAGE_DIR` (outside the web root, on an encrypted volume if possible), and either `DMS_MASTER_KEY` or `DMS_KEY_FILE`. The default key file is `../sjvn_dms_keys/master.key`, deliberately **not** inside the storage directory; keep it readable only by the PHP-FPM user.
5. Run `php dms/cli/setup.php` from a terminal (`--help` lists the options). It creates the storage directory (0700) and the key directory (0700, re-applied if it exists), warns if storage is inside the web root, and applies `sql/002_dms_setup.sql` (it calls `mysql -uroot sjvn`; on a server run the SQL with the DBA account instead, and use `--keys-only` so the script only handles the folders and the key). Master key handling (F12):
   - `DMS_MASTER_KEY` set: used, no file is written.
   - Key file present: kept, permissions tightened to 0600.
   - Key file missing but a key at the old place `<storage_dir>/master.key`: **moved** to the key file, never replaced.
   - Neither: a new key is created only when no stored file versions and no `alg = 2` audit rows exist (a fresh installation). Otherwise the script refuses and asks for the key to be restored from backup. `--new-key` forces a new key and warns how many rows become unreadable; use it only when that data is to be abandoned.
   - New keys are written atomically (`umask 0077`, `fopen 'xb'`, 0600). Exit code 1 on any refusal.
   The SQL is additive (`IF NOT EXISTS`) and adds `users.role_changed_at`, `created_by`, `role_changed_by`, `otp_failures`, `otp_locked_until`, `otp_last_step`, `dms_audit_log.alg` and the `dms_quota_reservations` table.
6. Deny direct web access to `dms/` (lib, cli, tests, config) in the web server configuration. Each file already refuses to run without the `DMS` constant or outside the CLI; the server rule is a second layer.
7. Install ClamAV (`clamd` + `freshclam`), keep `DMS_AV_REQUIRED=true`, and **delete `dms/config.local.php`**. For Office previews install LibreOffice (headless is enough, for example the `libreoffice-core`, `libreoffice-writer`, `libreoffice-calc` and `libreoffice-impress` packages) and `poppler-utils`; see 6.6.
8. Create at least two Super Admins that are **independent** under the account lineage rule below (not created or promoted by the same administrator, and neither created or promoted the other), both 7+ days old before they grant roles or take part in break-glass. Then projects and quotas; Super Admins appoint Project Admins; Super Admins or Project Admins create workspaces; Project Admins appoint Dept Admins; Dept Admins add members. Set `role_changed_at` for existing admins if their `created_at` does not reflect when they became admin.
9. Install the cron entries in 11.3 and forward syslog (`LOG_AUTH`, ident `sjvn-dms`) to the SIEM.

**Operational note: the account lineage rule.** `dms_grant_refusal` (member_add, assign_role) and `dms_bg_approver_refusal` (bg_decide) refuse a grant or a break-glass approval when the two accounts are linked through `users.created_by` / `users.role_changed_by` (up to 5 levels): one created or promoted the other, or, for a Super Admin, both were created or promoted by the same administrator. The rule is deliberate (a second account set up by the same person is not an independent second person) and is **not** relaxed by configuration.

- Consequence: in a deployment where one root administrator created every admin account, no Super Admin can appoint a Project Admin or an auditor, and no break-glass request can be approved. The API answers `403` with a message that names the reason and says to ask a different Super Admin whose account was set up by someone else; the refusal is audited (`role_grant` / `member_add` denied, `BREAK_GLASS_APPROVE_REFUSED`).
- Recovery path, either of:
  1. A Super Admin account created **independently**: by a different existing administrator outside the chain, or through the HRMS / identity process once that exists (Phase 2). After 7 days it can make the grants and approve break-glass for accounts outside its own lineage.
  2. A documented, dual-controlled **DB-level setup step** by the organisation (DBA plus CISO, change ticket): create the independent admin account directly in `users` with `created_by` and `role_changed_by` set to `NULL`, and record the change outside the portal. Do not clear `created_by` on existing accounts to get around the rule: that removes the evidence the rule relies on.
- Check at go-live: at least two Super Admins with no common creator or role-changer, neither created or promoted by the other, both 7+ days old. Query: `SELECT id, name, created_by, role_changed_by, COALESCE(role_changed_at, created_at) AS admin_since FROM users WHERE role = 'admin'`.
- Related rules that also block a new deployment until time passes: a Super Admin under 7 days old cannot grant, request or approve break-glass; a Super Admin can never appoint a Dept Admin (only a Project Admin can), so the first Project Admin of each project must be appointed before any department can be staffed.

### 11.2 Backups (three separate items)

| Item | How | Notes |
|---|---|---|
| Database | Daily `mariadb-dump --single-transaction` of `sjvn` (all `dms_*` tables plus `users`) | Contains wrapped DEKs and metadata. Encrypt the dump. |
| Storage directory | Daily file-level copy of `objects/` (blobs are already encrypted) | The key is no longer inside it; still exclude `tmp/`. Back up after the DB dump so every DB row has its blob. |
| Master key (`../sjvn_dms_keys/`) | Offline, separately (sealed envelope in a safe / HSM backup), two custodians | Without it nothing can be decrypted and the audit chain cannot be verified (nor rows signed by any later signing key, kept in the same folder); with it plus the other two, everything can. Never in the same backup set. |

Restore drill at least twice a year: restore all three to an isolated server, open sample files, run `php dms/cli/verify_audit.php` and compare the head with the last head in the SIEM.

### 11.3 Scheduled jobs

Built (CLI only, each refuses a web request and takes a `GET_LOCK` so only one copy runs across servers sharing the database; `--dry-run` where it changes data), **not yet installed in cron**. Operations must install these:

| Job | Script | Suggested frequency | What |
|---|---|---|---|
| Recycle bin purge + reservation reaper | `php dms/cli/purge.php [--dry-run] [--days=N] [--workspace=UUID] [--reap-age=SECONDS]` | Daily (02:00) | Purges documents and folders deleted more than `DMS_RECYCLE_DAYS` (30) ago (DB clock) through `dms_purge_document` / `dms_purge_folder`, each re-checked under row locks (an item restored during the run is skipped and audited `auto_purge` `denied` "skipped"); audit `auto_purge` per object (user NULL = system). Then reaps `dms_quota_reservations` rows older than `--reap-age` (default and minimum 7200 s, or twice `max_execution_time` if longer) and gives their bytes back to `reserved_bytes` (audit `quota_reap`). Exit 1 if any object failed, 2 on bad arguments |
| Quota reconciliation report | `php dms/cli/purge.php --reconcile` | Weekly | Recomputes `used_bytes` (every stored version, recycle bin included) and `reserved_bytes` (open reservation rows) per workspace and prints differences. Report only: implies `--dry-run` (nothing purged, reaped or written) |
| Quota reconciliation fix | `php dms/cli/purge.php --reconcile --apply [--workspace=UUID]` | By hand, after reviewing the weekly report | Runs the normal purge and reaping, then writes the recomputed counters (audit `quota_reconcile` per changed workspace). `--apply` without `--reconcile`, or with `--dry-run`, is refused |
| AV re-scan | `php dms/cli/rescan.php [--dry-run] [--limit=N] [--workspace=UUID]` | Every 15 min | Decrypts each `pending` version to a 0600 temp file, scans, deletes it. Clean → document available only if it is still the latest version, decided under a `FOR UPDATE` lock with a conditional update (F10; a quarantined document is not released automatically). Infected → version `infected`, document `quarantined`, Dept Admins notified, audit `av_quarantine`. Scanner error → stays pending, exit 1 |
| Audit verify + anchor | `php dms/cli/verify_audit.php --quiet` | Daily (or hourly) | Recomputes the chain; on success writes `audit head rows=<n> hash=<h>` to syslog, compares with the last anchor in `DMS_AUDIT_ANCHOR_FILE` and appends the new one (6.16); on a break prints the row id to stderr, exit 1; on an anchor mismatch exit 3; both alert the Super Admins (cron mails on failure) |
| HR/ERP sync | `php dms/cli/erp_sync.php [--dry-run] <hr_export.csv>` | Nightly | **Stub** reading a CSV (`employee_id,status,department,project_code`). Leavers: all DMS roles, user ACLs and locks removed (`erp_separation`). Movers: workspace roles that no longer match removed (`erp_transfer`); new access never granted automatically, Dept Admins of the new workspace notified |
| Email and scanner intake | `php dms/cli/intake.php [--quiet]` | Every minute | Reads the intake Maildir and the active scanners' drop folders and stores what arrived through `dms_ingest()` (6.13). Exit 2 if another run is still working |
| Key check | `php dms/cli/keys.php status` | Daily | Shows the active key and how many files each key wraps, and wraps and unwraps a test key with the active key. Exit 1 if the active key does not work (cron mails on failure), so a Vault outage is seen before uploads fail (6.14) |
| Weekly review | `php dms/cli/weekly_review.php --quiet [--csv=FILE]` | Weekly (Monday 08:00 IST) | Mails the CISO (`DMS_CISO_EMAIL`) every approved break-glass window with what was opened in it, and every account and role action by a Super Admin (6.17) |
| Expiry reminders | `php dms/cli/expiry_reminders.php [--dry-run] [--quiet] [--workspace=UUID]` | Daily (06:30 IST) | Notifies owners and Dept Admins at 30 days, 7 days and on expiry of contracts, bank guarantees and certificates, once per step per date (6.4) |
| Text index (search inside files) | `php dms/cli/textindex.php --quiet` (as many runs at once as `DMS_TEXT_WORKERS`) | Every 5 min | Reads the text of new Public and Internal files, OCR for scans, newest first; each run takes a free worker slot and claims each file with its own lock (6.4a; `docs/dms-operations.md` 3) |
| Health | `php dms/cli/health.php [--json]` | Every 5 min | Database, a key wrap and unwrap, Vault sealed or not, antivirus on a clean file, disk use, OCR queue, abandoned uploads. Exit 0 OK, 1 warning, 2 critical (for Nagios or Zabbix, or cron mail) |
| ClamAV signatures | `freshclam` | Hourly | — |

Example crontab for the PHP-FPM user (replace `/srv/sjvn` with the install folder and the HR feed path with the real one; cron mails any output to the operator, and `--quiet` keeps `verify_audit.php` silent unless the chain is broken):

```
0 2 * * *    cd /srv/sjvn && php dms/cli/purge.php
30 6 * * 1   cd /srv/sjvn && php dms/cli/purge.php --reconcile
*/15 * * * * cd /srv/sjvn && php dms/cli/rescan.php
15 1 * * *   cd /srv/sjvn && php dms/cli/verify_audit.php --quiet
0 23 * * *   cd /srv/sjvn && php dms/cli/erp_sync.php /srv/hr-feed/hr_export.csv
30 6 * * *   cd /srv/sjvn && php dms/cli/expiry_reminders.php --quiet
* * * * *    cd /srv/sjvn && php dms/cli/intake.php --quiet
*/5 * * * *  cd /srv/sjvn && for i in 1 2 3 4; do php dms/cli/textindex.php --quiet & done; wait
*/5 * * * *  cd /srv/sjvn && php dms/cli/health.php > /tmp/dms-health.txt || cat /tmp/dms-health.txt
0 8 * * 1    cd /srv/sjvn && php dms/cli/weekly_review.php --quiet
```

### 11.4 Key rotation plan

Each wrapped DEK names its key (6.14), so file keys can rotate; the audit HMAC key stays `k1`.
1. File keys: `php dms/cli/keys.php new-local-key` (or `use --key=v:<name>`), back up the key folder, then `rewrap --all` until `status` shows 0 on the old key; retire it after the next full backup cycle. Blobs are not touched.
2. [Phase 2] The audit HMAC key: a key id in audit rows (`alg = 3`). Until then `k1` must not be replaced (a new `k1` would make every `alg = 2` audit row fail verification); it can be moved into Vault with `protect-master`.
3. Compromise of one file key: re-encrypt that version (as `restore_version` does, with `dms_copy_version_blob`) and purge the old one.
4. Rotate yearly and on custodian change or suspected compromise. Move to KMS/HSM wrap/unwrap calls so the master key never sits in PHP memory or on disk.

### 11.5 Regulatory notes [verify current versions before sign-off]

- **CERT-In Directions of 28 April 2022** under section 70B of the IT Act [verify]: keep ICT system logs for a rolling **180 days within India**; report listed incidents to CERT-In within **6 hours**; synchronise clocks to NIC / NPL NTP servers. The DMS audit log is never pruned (append-only), which exceeds 180 days; audit `ts` comes from the database clock in UTC, so the **database server** must use NTP. Archive older audit rows only through a documented, dual-controlled DBA procedure (the triggers block deletion, and archiving breaks the chain unless the archived head is recorded).
- **CEA (Cyber Security in Power Sector) Guidelines, 2021**, and any regulations issued under them since [verify]: CISO responsibility, ISMS (ISO/IEC 27001), audits by CERT-In empanelled auditors, incident reporting to CERT-In and CSIRT-Power, supply-chain controls. The DMS is an IT (not OT) system and must stay off any OT network.
- **Digital Personal Data Protection Act, 2023** and the DPDP Rules [verify]: HR and Finance workspaces will hold employee personal data. Needs: notice/purpose for processing, reasonable security safeguards (this design), breach notification to the Data Protection Board and affected persons, and a retention / erasure rule. Erasure duties must be reconciled with public-records retention (open question 3). Audit rows store user ids, IPs, user agents and failed sign-in email addresses: these are personal data too.
- **GIGW 3.0 / DBIM** for the UI (accessibility), as for the rest of the portal (`docs/dbim-gigw-checklist.md`).
- **Public Records Act, 1993** and the organisation's record retention schedule [verify] for what may be purged and when (relevant to `purge.php`).

---

## 12. Phase plan

Effort is for one experienced PHP developer unless stated; estimates are rough (± 30 %) and exclude procurement and approvals.

| Phase | Item | Effort |
|---|---|---|
| **1 (built)** | Schema, workspace isolation, roles, folder ACLs with deny/inheritance, upload validation (incl. OOXML hardening), DMS2 chunked envelope encryption, ClamAV hook, quotas, versions, check-out, recycle bin, search on metadata, break-glass (two-person, 7-day approver), HMAC-chained audit with verify, head anchoring and CSV export, admin APIs, UI pages, hardened portal session/CSRF and audited user administration, CLI jobs (purge, rescan, verify_audit, erp_sync stub), the first test suite. Round 2: Super Admin content-role lockout and account lineage rule, Dept-Admin-only permission-structure actions, sha256 behind DOWNLOAD, IST audit display, parser-based OOXML checks, lock-checked purge / restore / rescan, quota reservation rows with reaper and reconciliation, safe key setup, OTP lockout and replay protection, POST sign-out, admin-only user directory, last-admin guards, four regression suites | done |
| **1, round 3 (built, 12.12.2026)** | Review and approval with sealed records; document types, automatic numbers and expiry reminders; My documents; Office previews; several files at once; comments and @mentions; related files; sharing one file outside the department; comparing versions; reports; email and scanner intake; watermarked page images for Restricted files; full-text search with OCR; retention rules and legal hold; file keys that name their key, rotation and Vault / HSM (6.14); blocked-file review (6.15); audit anchors outside the database (6.16); weekly CISO review (6.17); two-person approval of Super Admin grants and Project Admin reading (6.18); signing key id, audit alg 3 (6.19); PDF signature check (6.20); least-privilege DB account (R5); real client address behind a trusted proxy; folder list counted on viewable files (R8); 45 tests, 1,000+ checks, with a headless-browser run (10) | done |
| **1.1 (before go-live)** | Apply `sql/` up to 031 and make the DB account with `cli/db_user.php` (R5); `DMS_DSC_CA_FILE` with the CCA India roots; delete `demo_login.php` and `config.local.php`; production web server with TLS (no `php -S`); ClamAV installed + EICAR test; cron entries (verify_audit, weekly_review, textindex, purge, retention, expiry reminders) and syslog forwarding to SIEM; `session.cookie_secure=1` behind the proxy (`SJVN_TRUSTED_PROXIES`); two independent Super Admins and the lineage go-live check (11.1), then `DMS_TWO_PERSON` on; `created_by` for accounts that existed before round 2 reviewed; key folder backed up with two custodians; restore drill; screen reader and keyboard pass | 2–3 weeks |
| **2** | HSM procurement and switching the active key to Vault (`keys.php use --key=v:…`, code built); dynamic watermark (name, employee id, time) on previews and downloads of Confidential files; a real HRMS/ERP feed for `erp_sync.php` and accounts only from HRMS; certificate revocation (CRL / OCSP through the proxy) for the PDF signature check | 6–8 weeks + HSM procurement |
| **3** | NIC eOffice integration (link a DMS document to an e-File); eSign signing from the DMS; content disarm and reconstruction for Office/PDF; DLP integration; mobile-friendly read-only view; browser runs on Firefox and Safari | 3–5 months, 2 developers |

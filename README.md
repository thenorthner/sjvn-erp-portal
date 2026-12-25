<div align="center">

<img src="picture/logo.png" alt="SJVN Limited logo" width="64">

# SJVN ERP Portal

**The intranet portal for SJVN Limited's SAP ERP users:** step-by-step user manuals, a secure Document Management System, and everyday portal services, in English and हिन्दी.

![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)
![MariaDB](https://img.shields.io/badge/MariaDB-10.6%2B-003545?logo=mariadb&logoColor=white)
![No framework](https://img.shields.io/badge/dependencies-none-2ea44f)
![Tests](https://img.shields.io/badge/DMS%20tests-45%20%2F%201%2C020%20checks-2ea44f)
![GIGW 3.0](https://img.shields.io/badge/GIGW%203.0%20%2B%20DBIM-aligned-1f3a7a)
![Languages](https://img.shields.io/badge/UI-English%20%7C%20%E0%A4%B9%E0%A4%BF%E0%A4%A8%E0%A5%8D%E0%A4%A6%E0%A5%80-ff9933)

[Features](#what-it-does) · [Screenshots](#screenshots) · [Run it locally](#run-it-locally) · [Security](#security-model) · [Tests](#tests) · [Docs](#documentation)

<br>

<img src="docs/screenshots/dms-files.webp" alt="The DMS file list of the Finance department workspace" width="880">

</div>

---

## What it does

<table>
<tr>
<td width="33%" valign="top">

### 📘 User manuals
A library of **102 SAP step-by-step manuals across 20 modules**, read in the browser. Search finds a manual by name, module, T-code or any word inside it, and opens it **at the page** where the words appear. Scanned manuals are searchable through OCR.

</td>
<td width="33%" valign="top">

### 🗂️ Document Management System
Department workspaces for project documents: **encrypted storage**, folder permissions with deny and inheritance, versions, check-out, review and approval with sealed records, retention and legal hold, and an **append-only, keyed audit log**.

</td>
<td width="33%" valign="top">

### 🏛️ Portal services
Sign-in with **two-factor authentication**, notice board, employee directory, holiday calendar (with `.ics` export) and portal-wide search. Follows the Government of India web guidelines (**GIGW 3.0, DBIM**).

</td>
</tr>
</table>

### DMS at a glance

| Area | What is there |
|---|---|
| **Files** | Chunked, resumable upload; versions and restore; check-out; recycle bin; several files at once (zip, move, classify, delete); related files; version compare |
| **Finding** | Metadata and full-text search (pdftotext, OCR for scans, Office XML), filters by type and expiry, *My documents* with stars and recent files |
| **Working together** | Sequential or parallel review with a sealed approval record, comments with @mentions, notifications that open the file, sharing one file outside the department |
| **Document types** | Automatic document numbers (`SJVN/TEST01/FIN/CON/2026/0001`), required fields, expiry reminders |
| **Previews** | PDF, images, Office files (through LibreOffice) and text; **watermarked page images** for Restricted files, so they can be read but never downloaded |
| **Trust** | DSC / eSign signature check on PDFs (signer, CA, changes after signing); antivirus scan with a quarantine review; two-person approval of sensitive admin grants |
| **Intake** | Email and scanner drop folders, bulk import of existing archives, HR / ERP sync for leavers and movers |
| **Records** | Retention rules, legal hold, reports, a weekly review for the CISO, signed audit archives |

## Screenshots

<table>
<tr>
<td width="50%"><img src="docs/screenshots/dms-details.webp" alt="Details panel of a PDF: actions, review history and digital signatures"><br><sub><b>Details panel:</b> actions, review history with remarks, signature check</sub></td>
<td width="50%"><img src="docs/screenshots/dms-hindi.webp" alt="The DMS in Hindi"><br><sub><b>हिन्दी:</b> the whole interface, server and client text alike</sub></td>
</tr>
<tr>
<td width="50%"><img src="docs/screenshots/admin.webp" alt="DMS administration overview for a Super Admin"><br><sub><b>Administration:</b> projects, storage pool, roles, keys and approvals</sub></td>
<td width="50%"><img src="docs/screenshots/home.webp" alt="Portal home page"><br><sub><b>Portal home:</b> manuals, portals and the next holiday</sub></td>
</tr>
</table>

<p align="center">
<img src="docs/screenshots/dms-phone.webp" alt="The DMS file list on a phone, one card per file" width="300"><br>
<sub><b>On a phone:</b> each file becomes a card, with nothing wider than the screen</sub>
</p>

> Screenshots come from the local development data: the `*.sjvn.test` demo accounts and demo files, no real people or documents.

## How it fits together

```mermaid
flowchart LR
    B["Browser<br/>(English / हिन्दी)"] -->|HTTPS| P["Pages<br/>*.php"]
    B -->|JSON + CSRF| A["DMS APIs<br/>dms_api · dms_admin_api · dms_review_api"]
    P --> S["partials/<br/>session · CSP · i18n"]
    A --> Z["dms/lib/authz<br/>workspace · role · folder ACL"]
    Z --> R[("MariaDB<br/>least-privilege account")]
    A --> E["dms/lib/storage<br/>envelope encryption"]
    E --> F[("Encrypted files<br/>outside the web root")]
    E -.->|wraps file keys| K["Keys: local keyring<br/>or Vault / HSM"]
    A --> L["Audit log<br/>HMAC chain + key id"]
    L -.->|head anchored| X["Anchor file / syslog"]
    C["cron: dms/cli/*"] --> R
    C --> F
```

## Stack

- **PHP 8.5**, no framework and no Composer dependencies
- **MariaDB 10.6+** (or MySQL 8)
- Plain HTML, CSS and JavaScript, fonts hosted locally
- Optional tools for the DMS: `pdftotext`, `pdftoppm` and `tesseract` (search, OCR, watermarked pages), LibreOffice (Office previews), ClamAV (virus scanning), HashiCorp Vault (HSM-backed keys)

## Run it locally

```bash
# 1. Database: 001 creates the "sjvn" database, the rest run inside it
mysql -uroot < sql/001_setup.sql
for f in sql/0[0-9][0-9]_*.sql; do [ "$f" = sql/001_setup.sql ] || mysql -uroot sjvn < "$f"; done

# 2. Database settings (git-ignored file; production uses SJVN_DB_* environment variables)
cp config/database.example.php config/database.local.php

# 3. DMS storage folders and encryption key (outside the web root)
php dms/cli/setup.php --keys-only

# 4. Start the dev server
php -d upload_max_filesize=50M -d post_max_size=55M -S localhost:8000 -t .
```

Open <http://localhost:8000>. Test logins from `sql/001_setup.sql`: `admin@sjvn.test` and `user@sjvn.test`, password `123456`. The first sign-in asks you to set up an authenticator app.

To make searching inside manuals and documents work locally, run the two indexers once (on a server, cron runs them):

```bash
php cli/manuals_index.php      # every page of every user manual; OCR for scanned ones
php dms/cli/textindex.php      # DMS documents
```

## Security model

| | |
|---|---|
| 🔐 **Sign-in** | Password plus TOTP two-factor authentication, backup codes, throttling and lockout, OTP replay protection, account recovery by email token |
| 🍪 **Sessions** | One session start point (`partials/session.php`), strict cookie flags, a CSRF token on every change, idle timeout, a Content Security Policy with nonces |
| 🧱 **Isolation** | A workspace is one project plus one department, and nothing crosses workspaces. Super Admins manage structure and quotas but cannot read documents |
| 🚨 **Break-glass** | Emergency access needs a second Super Admin to approve it and expires after two hours; the CISO gets a weekly review of it |
| ⚖️ **Separation of duties** | Only a Project Admin appoints a Dept Admin; nobody grants themselves a role; admin accounts younger than seven days cannot grant access; sensitive grants need **two Super Admins** |
| 🗄️ **Storage** | Envelope encryption at rest (each file key wrapped by a named key, rotatable, Vault / HSM ready), files outside the web root, virus scan with quarantine |
| 🧾 **Audit** | Append-only, HMAC-chained log naming its signing key. Database triggers refuse UPDATE and DELETE, `verify_audit.php` checks the chain and anchors its head outside the database |
| 🛢️ **Database** | The portal runs as a least-privilege account (`cli/db_user.php`) that cannot change the audit log; a real web server refuses `root` or an empty password |

The full threat model and design decisions are in [docs/dms-design.md](docs/dms-design.md).

## Tests

```bash
php dms/tests/run.php            # 50 tests, 1,114 checks
php dms/tests/run.php 21 45      # only some of them
```

The DMS suite builds an isolated fixture, calls the real JSON APIs, prints PASS or FAIL for each test and exits non-zero if any fails. Test 45 drives **headless Chrome** through `dms/tests/ui_smoke.mjs` (Node 20's own WebSocket, nothing to install) against a real `php -S` server, and checks the download headers over HTTP.

| Suite | Covers | Result |
|---|---|---|
| `dms/tests/run.php` | DMS security and features, browser run | 50 / 50, 1,114 checks |
| `dms/tests/regress_api.php` | API edge cases and messages | 106 passed |
| `dms/tests/regress_bulk.php` | Chunked upload, bulk import, CSV setup, full-text search | 190 passed |
| `dms/tests/regress_repo.php` | Repository layer, key setup | all passed |
| `dms/tests/regress_ooxml.php` | Office file hardening | 69 / 69 |
| `dms/tests/regress_portal.php` | Portal sign-in, sessions, admin | all passed |

## Project layout

| Path | What it holds |
|---|---|
| `*.php` (root) | Pages and endpoints; each file is one URL |
| `partials/` | Shared code included by pages: session and CSRF, header, footer, i18n, manuals data |
| `config/` | Database settings loader (`database.php`) and the example file |
| `cli/` | Portal jobs: `manuals_index.php` (manual search index), `db_user.php` (least-privilege DB account) |
| `dms/lib/` | DMS core: authorisation, storage encryption, keys, audit, quota, review, signatures, previews… |
| `dms/cli/` | Scheduled and admin jobs: verify_audit, weekly_review, textindex, retention, purge, keys, import, erp_sync… |
| `dms/tests/` | The test suites above |
| `dms_api.php`, `dms_admin_api.php`, `dms_review_api.php` | DMS JSON APIs for content, administration and review |
| `assets/` | CSS, JavaScript (`i18n/hi-live.js` for client-side Hindi), icons and self-hosted fonts |
| `lang/` | Hindi translations |
| `pdf/` | The SAP user manuals |
| `sql/` | Database migrations `001`–`029`, in run order (see [sql/README.md](sql/README.md)) |
| `docs/` | Design, security, deployment and compliance documents |

`.htaccess` (and the matching Nginx rules in the deployment guide) blocks web access to `partials/`, `config/`, `sql/`, `cli/`, `dms/`, `docs/` and to `.sql` and `.md` files.

## Documentation

- [docs/dms-design.md](docs/dms-design.md): DMS design and security document, test list and phase plan
- [docs/deploy-web-server.md](docs/deploy-web-server.md): Apache and Nginx deployment, database account, production checklist
- [docs/dms-bulk-import.md](docs/dms-bulk-import.md): bulk import of existing documents
- [docs/dbim-gigw-checklist.md](docs/dbim-gigw-checklist.md), [docs/dbim-gigw-gap-report.md](docs/dbim-gigw-gap-report.md): government guideline compliance
- [docs/glossary-hi.md](docs/glossary-hi.md): Hindi terminology

## Before deploying

> [!WARNING]
> `demo_login.php` (a one-click sign-in for local testing) and `dms/config.local.php` must **not** exist on a server. Both are git-ignored.

On the server: apply `sql/` up to `029`, create the database account with `php cli/db_user.php`, set `DMS_DSC_CA_FILE` to the CCA India roots, put the web server behind TLS (never `php -S`), install ClamAV, add the cron jobs and set up two independent Super Admins. The full checklist is in [docs/deploy-web-server.md](docs/deploy-web-server.md) and in section 11 of [docs/dms-design.md](docs/dms-design.md).

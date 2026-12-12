# SJVN ERP Portal

The intranet portal for SJVN Limited's SAP ERP users. It does three jobs:

1. **User manuals:** a library of 102 SAP step-by-step manuals across 20 modules, viewed in the browser. Search finds a manual by name, module, T-code or any words inside it, and opens it at the page where they appear.
2. **Document Management System (DMS):** department workspaces for project documents, with encrypted storage, per-folder permissions, versioning, retention and an append-only audit log.
3. **Portal services:** sign-in with two-factor authentication, notice board, employee directory, holiday calendar and portal-wide search, in English and Hindi.

It follows the Government of India web guidelines (GIGW 3.0 and DBIM). The status and remaining gaps are in [docs/dbim-gigw-gap-report.md](docs/dbim-gigw-gap-report.md).

## Stack

- PHP 8.5, no framework and no Composer dependencies
- MariaDB 10.6+ (or MySQL 8)
- Plain HTML, CSS and JavaScript, fonts hosted locally
- Optional tools for the DMS: `pdftotext` and `tesseract` for searching inside files, ClamAV for virus scanning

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

Open http://localhost:8000. Test logins from `sql/001_setup.sql`: `admin@sjvn.test` and `user@sjvn.test`, password `123456`. The first sign-in asks you to set up an authenticator app.

To make searching inside manuals and documents work locally, run the two indexers once (on a server, cron runs them):

```bash
php cli/manuals_index.php      # every page of every user manual; OCR for scanned ones
php dms/cli/textindex.php      # DMS documents
```

## Tests

```bash
php dms/tests/run.php
```

These are DMS security and functional tests. They build an isolated fixture, call the real JSON APIs, print PASS or FAIL for each test and exit non-zero if any test fails. The other `dms/tests/regress_*.php` scripts cover the portal, the repository layer, bulk import and Office file handling.

## Project layout

| Path | What it holds |
|---|---|
| `*.php` (root) | Pages and endpoints. Each file is one URL |
| `partials/` | Shared code included by pages: session and CSRF, header, footer, i18n, manuals data |
| `config/` | Database settings loader (`database.php`) and the example file |
| `cli/` | Portal jobs run from a terminal or cron: `manuals_index.php` builds the search index of the manuals |
| `dms/` | DMS core: `lib/` (authorisation, storage encryption, audit, quota, repository), `cli/` (scheduled jobs), `tests/` |
| `dms_api.php`, `dms_admin_api.php` | DMS JSON APIs for content and for administration |
| `assets/` | CSS, JavaScript, icons and self-hosted fonts |
| `lang/` | Hindi translations |
| `pdf/` | The SAP user manuals |
| `sql/` | Database migrations in run order (see [sql/README.md](sql/README.md)) |
| `docs/` | Design, security and deployment documents |

`.htaccess` (and the matching Nginx rules in the deployment guide) blocks web access to `partials/`, `config/`, `sql/`, `cli/`, `dms/`, `docs/` and to `.sql` and `.md` files.

## Security model, in brief

- **Sign-in:** password plus TOTP two-factor authentication, with backup codes, throttling after repeated failures, and account recovery by email token.
- **Sessions:** a single session start point (`partials/session.php`), strict cookie flags, a CSRF token on every state change, an idle timeout and a Content Security Policy with nonces.
- **DMS isolation:** a workspace is one project plus one department, and nothing crosses workspaces. Super Admins manage structure and quotas but cannot read documents. Emergency access (break-glass) needs a second Super Admin to approve it and expires after two hours.
- **Separation of duties:** only a Project Admin can appoint a Department Admin, nobody can grant themselves a role, and admin accounts younger than seven days cannot grant access.
- **Storage:** files are encrypted at rest with envelope encryption, kept outside the web root and scanned for viruses on upload.
- **Audit:** an append-only, HMAC-chained log. Database triggers refuse UPDATE and DELETE, and `dms/cli/verify_audit.php` checks the chain.

The full threat model and design decisions are in [docs/dms-design.md](docs/dms-design.md).

## Documentation

- [docs/dms-design.md](docs/dms-design.md): DMS design and security document
- [docs/deploy-web-server.md](docs/deploy-web-server.md): Apache and Nginx deployment, production checklist
- [docs/dms-bulk-import.md](docs/dms-bulk-import.md): bulk import of existing documents
- [docs/dbim-gigw-checklist.md](docs/dbim-gigw-checklist.md), [docs/dbim-gigw-gap-report.md](docs/dbim-gigw-gap-report.md): government guideline compliance
- [docs/glossary-hi.md](docs/glossary-hi.md): Hindi terminology

## Before deploying

`demo_login.php` (a one-click sign-in for local testing) and `dms/config.local.php` must not exist on a server. Both are git-ignored. See the checklist in [docs/deploy-web-server.md](docs/deploy-web-server.md).

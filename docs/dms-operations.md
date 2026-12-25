# Running the DMS at scale

What to set up so the DMS stays quick and safe when thousands of people use it every day and the plants load
lakhs of scanned pages. Read this with `docs/deploy-web-server.md` (web server, PHP, cron) and section 11 of
`docs/dms-design.md` (go-live, keys, regulation).

Every number below is a starting point. Measure with the load test (section 9) and adjust.

## 1. What can go wrong, and what is in place

| # | Risk | What the code does | What operations must do |
|---|---|---|---|
| 1 | A scanned archive (lakhs of pages) keeps the OCR queue busy for days, and new files wait behind it | Several text index workers can run at once (`DMS_TEXT_WORKERS`); each file is claimed with its own lock. Newest files are read first. The Super Admin overview shows how many files wait ("Waiting for search text") | Start the workers from cron (section 3). Load an old archive at night. Give OCR its own CPU cores, or its own machine |
| 2 | Someone with a few folders in a big department searches and gets "nothing found" | Search reads on in batches past files the person may not see, until it has 100 results (up to 3,000 matches checked per part) | Nothing. If a load test shows people whose files sit behind more than 3,000 others they cannot see, the permission check has to move into SQL |
| 3 | The database slows down as files and OCR text grow | Indexes for newest-first lists and the year filter (`sql/029`). Search reads only the words around a hit, never a whole OCR text | MariaDB settings (section 5). Archive the audit log yearly |
| 4 | Large uploads and downloads hold every PHP worker, so the portal stops for everyone | One ZIP at a time per person. Downloads and previews have a per-person limit (`DMS_DOWNLOAD_LIMIT` per `DMS_DOWNLOAD_WINDOW_S`) | A separate PHP-FPM pool for downloads (section 4). Enough clamd threads (section 6) |
| 5 | One person, a script or a stuck browser repeats heavy requests | A per-person limit per minute on search, "Fill from the file's text", "Maybe related" and upload starts (`rate_limits` in `dms/config.php`, table in `sql/029`). Over the limit: HTTP 429, audited once a minute as `rate_limited` | `limit_req` in nginx as a second line (section 4) |
| 6 | Vault is sealed or unreachable, so no file opens | `dms/cli/health.php` checks Vault and makes a real wrap and unwrap with the active key | Vault in HA with auto-unseal. Back up the key folder, with two custodians, and test a restore every quarter (section 7) |
| 7 | The disk fills, so uploads fail | `health.php` warns at `DMS_HEALTH_DISK_PCT` (80%) and is critical 10 points higher. `purge.php` removes expired uploads, part files with no upload, and scratch left by killed OCR workers | Monitor `health.php`. Size the disk (section 8) |
| 8 | A phone runs out of memory while it makes a long camera scan | A camera scan takes up to 30 pages; the person is told when photos are left out (HEIC, or past 30 pages) | Tell users to scan longer files in parts |

## 2. Settings (environment of the PHP-FPM pool and of cron)

| Variable | Default | Meaning |
|---|---|---|
| `DMS_TEXT_WORKERS` | 1 | Text index workers that may run at once. One per CPU core given to OCR, for example 4 |
| `DMS_RATE_SEARCH` | 60 | Searches per person per minute (0 = no limit) |
| `DMS_RATE_SUGGEST` | 30 | "Fill from the file's text" per person per minute |
| `DMS_RATE_RELATED` | 60 | "Maybe related" lookups per person per minute (each opens a file's details) |
| `DMS_RATE_UPLOAD` | 120 | Files started per person per minute (a folder of 200 scans takes two minutes) |
| `DMS_DOWNLOAD_LIMIT`, `DMS_DOWNLOAD_WINDOW_S` | 60 per 600 s | Files downloaded or previewed per person, each file in a ZIP counted (already in place before this guide) |
| `DMS_HEALTH_DISK_PCT` | 80 | Disk use at which `health.php` warns |
| `DMS_HEALTH_BACKLOG` | 500 | Files waiting for their text at which `health.php` warns (critical at 4 times this) |

## 3. Cron for scale

Add these to the cron table of `docs/deploy-web-server.md` (the other jobs stay as they are):

```
# text index: up to DMS_TEXT_WORKERS runs at once; a run with no free slot ends at once
*/5 * * * *  for i in 1 2 3 4; do php /var/www/sjvn/dms/cli/textindex.php --quiet & done; wait
# health: mails cron's owner when anything is not OK (exit code 1 or 2); or call it from Nagios or Zabbix
*/5 * * * *  php /var/www/sjvn/dms/cli/health.php > /tmp/dms-health.txt || cat /tmp/dms-health.txt
```

- Use as many runs in the `for` loop as `DMS_TEXT_WORKERS`.
- A separate OCR machine needs the same code and config, the database, the storage folder (it reads the files and writes only its own temporary copies to the `tmp` folder inside it) and the keys or Vault. Run only the text index there.
- `--rebuild` (to give old PDFs their page numbers after `sql/028`) needs every worker stopped. Run it once at night, with cron paused: `php dms/cli/textindex.php --rebuild --limit=100000`. Afterwards start the workers again; they carry on where it stopped.
- How long OCR takes: about 3 to 6 seconds a page on one core at 200 dpi. One lakh scanned pages take about 4 days on one worker and about one day on four.

## 4. Web server and PHP-FPM

Two pools, so downloads cannot take every worker the pages need:

```ini
; /etc/php/8.x/fpm/pool.d/sjvn.conf: pages and the API
[sjvn]
listen = /run/php/sjvn.sock
pm = dynamic
pm.max_children = 60          ; RAM for PHP / about 80 MB per worker; measure with the load test
pm.start_servers = 10
pm.min_spare_servers = 10
pm.max_spare_servers = 20
pm.max_requests = 500
request_terminate_timeout = 120s

; /etc/php/8.x/fpm/pool.d/sjvn-files.conf: downloads, previews, ZIPs (long, streaming)
[sjvn-files]
listen = /run/php/sjvn-files.sock
pm = dynamic
pm.max_children = 30
pm.start_servers = 4
pm.min_spare_servers = 4
pm.max_spare_servers = 10
request_terminate_timeout = 900s   ; a 200 MB ZIP to a slow plant link
```

Nginx (inside the `http` block, and in the portal's `server` block):

```nginx
upstream sjvn_app   { server unix:/run/php/sjvn.sock; }
upstream sjvn_files { server unix:/run/php/sjvn-files.sock; }
map $arg_action $dms_pool {
    default                                          sjvn_app;
    ~^(download|download_zip|preview|view_page)$     sjvn_files;
}
# a second line behind the DMS's own per-person limits; keyed by session, not by address, because a whole plant
# office reaches the portal from one address
limit_req_zone $cookie_PHPSESSID zone=dms_api:20m rate=10r/s;

location = /dms_api.php {
    limit_req zone=dms_api burst=40 nodelay;
    limit_req_status 429;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/dms_api.php;
    fastcgi_read_timeout 900s;
    fastcgi_buffering off;            # stream downloads as they are decrypted
    fastcgi_pass $dms_pool;
}
```

Test this on staging: one download of a large file while 50 people use the portal must not slow the pages.

## 5. MariaDB

```ini
[mysqld]
innodb_buffer_pool_size = 16G        ; about 60-70% of the database server's RAM
innodb_log_file_size = 2G
innodb_ft_cache_size = 64M           ; full-text index changes are kept here before they are written
innodb_ft_total_cache_size = 1G
innodb_ft_min_token_size = 3         ; as the search expects (shorter words use the substring search)
max_connections = 400                ; both PHP-FPM pools, cron and the OCR workers
slow_query_log = 1
long_query_time = 1
```

- After a large import or `--rebuild`: `SET GLOBAL innodb_optimize_fulltext_only = ON; OPTIMIZE TABLE dms_doc_text; OPTIMIZE TABLE dms_documents; SET GLOBAL innodb_optimize_fulltext_only = OFF;` at night. This tidies the full-text indexes without rebuilding the tables.
- `sql/029` adds its two indexes online (`ALGORITHM=INPLACE, LOCK=NONE`); files stay usable while it runs.
- The audit log only grows (triggers block deletion). Export each past year with `dms/cli/audit_archive.php` (see `docs/deploy-web-server.md`), and plan the dual-controlled archive procedure of `docs/dms-design.md` 11.5 once it passes a few crore rows.
- Read the slow query log weekly for the first months.

## 6. Antivirus

Every upload is scanned before it is stored, so the scanner limits how many uploads can be finished at once.
- `clamd.conf`: `MaxThreads 12` (about the CPU cores of the scanning machine), `StreamMaxLength 600M` and `MaxFileSize 600M` (above `DMS_MAX_UPLOAD_MB`), `MaxScanSize 1200M`.
- `freshclam` hourly. `health.php` scans a small clean file and is critical when that fails; with `DMS_AV_REQUIRED=true` uploads stay unopenable until the scanner works.

## 7. Vault and keys

- Vault in HA (3 nodes) with auto-unseal (cloud KMS or HSM), so a restart of one machine does not seal it.
- `health.php` (every 5 minutes) and `dms/cli/keys.php status` (daily) both prove that the active key wraps and unwraps.
- Back up the key folder (`DMS_KEY_FILE`'s folder and `keyring.json`) with two custodians, separately from the storage backup. Every quarter, restore a backup on a test machine and open a few files with it. The 9 TEST01 files that can no longer be opened (lost local key `k2`) show why.

## 8. Disk and backups

- Storage: documents, all their versions and a small encryption overhead. Plan at least 1.5 times today's documents for the first year, on a disk or NAS of its own.
- OCR scratch (`pdftoppm` pages at 200 dpi) uses up to about 100 MB per worker in the system temp folder.
- `health.php` warns at 80% use. `purge.php` (daily) removes the recycle bin after 30 days, expired uploads, part files with no upload, and scratch older than a day.
- Back up the database and the storage folder every night, and the key folder separately. A backup counts only once a restore of it has been tested.

## 9. Before go-live: load test and pilot

1. **Load test** on a copy of the production setup with realistic data: about 5 lakh documents in 50 departments, 20% scanned PDFs with OCR text, folder permissions like the real ones. Simulate 200 people at once for 30 minutes: open folders, search (common words and numbers), preview, download, upload 5 to 50 MB files. Pass when 95% of searches answer within 2 seconds, there are no errors, and no PHP pool stays full.

   The kit in `dms/tests/load/` does the reading part (folders, search, file details, checklists, related files):

   ```
   # on the staging server, as the web server's user (so the session files are readable by PHP-FPM)
   DMS_LOAD_TEST=1 php dms/tests/load/seed.php --as=<IT admin email> --tag=L1 --docs=500000 --depts=50 --text=20 --users=250 --sessions
   # copy dms-load-L1.json to the machine with k6, then within 15 minutes:
   k6 run -e BASE=https://<staging host> -e SPEC=dms-load-L1.json -e VUS=200 -e DURATION=30m dms/tests/load/k6-dms.js
   # sessions end after 15 idle minutes; sign the same people in again with:
   DMS_LOAD_TEST=1 php dms/tests/load/seed.php --sessions-only --tag=L1
   # afterwards: removes the project, its files and folders, the test people and their sessions, and the json file
   DMS_LOAD_TEST=1 php dms/tests/load/seed.php --cleanup --tag=L1
   ```

   The seeded files have database rows but no stored file, so test previews, downloads and uploads with real files
   alongside (a few people uploading and downloading by hand during the k6 run is enough to see the second PHP pool
   at work). Give `--users` at least as many as `VUS`: people who share a session wait for each other's requests.
   The json file holds working sessions: keep it on the test machines only and delete it with `--cleanup`.

   Measured on a laptop (one PHP process, MariaDB with a 128 MB buffer pool) with 1 lakh documents in 10
   departments, 17,000 with OCR text, a third of the folders closed to Viewers:

   | Search, as a Viewer | Time |
   |---|---|
   | one common word ("turbine"), a vendor name, a type filter | 30 to 90 ms |
   | two common words | 100 to 150 ms |
   | a document number or a rare word | 50 to 150 ms |
   | type and year, type and a field | 5 to 45 ms |
   | a common word and a year, where most matches are in other years | about 550 ms |
   | someone in every department: a document number, or a word found nowhere (60,000 documents, 25.12.2026) | 170 to 460 ms |
   | someone in every department: three common words (the same 60,000) | about 340 ms |

   Opening a folder of 250 files took 12 ms, the folder checklists 190 ms, "Maybe related" 75 ms. The slowest case
   reads up to 3,000 matches in batches of 200, each a new full-text search; on a server with a buffer pool large
   enough for the indexes it should be quicker, and the load test will show it.
2. **OCR rehearsal:** load 10,000 scanned pages and measure pages per hour with the planned number of workers.
3. **Failure drill:** stop Vault, fill a test disk, stop clamd; check that `health.php` reports each one and that the portal says what is wrong.
4. **Pilot:** one plant (for example Dhaulasidh) for 2 to 4 weeks, then the rest. Load each plant's old archive at night, a few thousand files at a time.

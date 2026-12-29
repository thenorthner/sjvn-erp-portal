# Web server settings for the SJVN ERP Portal

The PHP code already sends the security headers (`partials/security_headers.php`) and never shows PHP error
details (`partials/error_handler.php`). The web server adds three things the code cannot do on its own:
its own error pages, refusing internal files, and HTTPS.

## Apache 2.4

`.htaccess` in the site root has the rules. The site's `<Directory>` needs `AllowOverride All` (or copy the rules
into the virtual host). If the portal is not at the site root, change `/404.php` and `/500.html` and the
`RedirectMatch` paths to include the folder.

`mod_alias`, `mod_env` and `mod_rewrite` must be on (`a2enmod env rewrite`). With PHP-FPM, Apache hands every `.php` address to PHP,
which answers a page that does not exist with a bare "File not found."; the rewrite rule in `.htaccess` shows our 404 page
instead.

`SetEnv ap_trust_cgilike_cl 1` for `dms_api.php` must stay. Since 2.4.59 Apache drops the `Content-Length` that PHP-FPM
sends. Without it a download that stops half-way (a damaged stored file) looks complete to the browser. To check:
`curl -sI` is not enough (it sends HEAD); download a file while signed in and look for `Content-Length` in the answer.

## Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name erp.example.sjvn;          # the portal's own name
    root /var/www/sjvn;
    index index.php;
    server_tokens off;

    error_page 403 404 /404.php;
    error_page 500 502 503 504 /500.html;

    # internal folders and files are never served
    location ~ ^/(partials|lang|dms|docs|config|sql|cli|shots|\.taste-skill|\.git|\.claude)(/|$) { return 404; }
    location ~ \.(sql|md|lock|log|ini|sh|bak|dist|env)$                          { return 404; }
    location ~ ^/(db|hash|totp|header|footer|demo_login)\.php$                     { return 404; }
    location ~ /\.                                                                  { return 404; }
    location ~ \.php/                                                               { return 404; }   # /db.php/x

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_intercept_errors on;      # 5xx from PHP use /500.html
    }
}
server { listen 80; server_name erp.example.sjvn; return 301 https://$host$request_uri; }
```

## php.ini (production)

```ini
display_errors = Off
display_startup_errors = Off
log_errors = On
expose_php = Off
session.cookie_secure = 1
; large documents arrive in chunks of up to 4 MB (dms_chunk_size), so these need not be huge
upload_max_filesize = 8M
post_max_size = 10M
```

Nginx: `client_max_body_size 10m;` in the server block (one chunk plus form fields).

## Before go-live

- Remove `demo_login.php`, `hash.php` and `dms/config.local.php` from the server (the rules above also hide them).
- The DMS storage and master key folders (`../sjvn_dms_storage`, `../sjvn_dms_keys`) stay outside the web root.
- HTTPS only: the portal sends HSTS when it is reached over HTTPS.
- The portal's own database account, never `root` (see the next section). On a real web server the portal refuses to start as `root` or with an empty password.

## Database account (least privilege)

Migrations run as the DBA. The portal and its cron jobs use their own account, made once by the DBA:

```bash
sudo php cli/db_user.php --user=sjvn_app --pass-file=/etc/sjvn/db.pass --owner=www-data
```

- The password is random, written to the new file (0600, owned by `--owner`) and never shown.
- Rights, table by table in `sjvn`: SELECT, INSERT, UPDATE, DELETE. The audit log (`dms_audit_log`) gets SELECT and INSERT only, so its rows cannot be changed even if someone drops the protecting triggers. No CREATE, ALTER, DROP, GRANT, FILE, and nothing outside `sjvn`.
- The DBA connection comes from `SJVN_DBA_USER` / `SJVN_DBA_PASS` / `SJVN_DBA_HOST` (default: `root` through the unix socket). `--dry-run` prints the statements.
- **After every migration that adds a table**, give the account the new list: `php cli/db_user.php --user=sjvn_app --refresh`.

Point the portal at it in the PHP-FPM pool (`env[...]`) or the Apache vhost (`SetEnv`), and set the same for the cron user:

```
SJVN_DB_HOST=localhost  SJVN_DB_NAME=sjvn  SJVN_DB_USER=sjvn_app  SJVN_DB_PASS_FILE=/etc/sjvn/db.pass
```

`SJVN_DB_PASS_FILE` keeps the password out of the process environment (`SJVN_DB_PASS` also works). The portal stops with "The service is not configured yet." and logs why if the file cannot be read, or if a real web server (not `php -S`, not a CLI job) is set to `root` or an empty password. `SJVN_DB_INSECURE_OK=1` lifts that check, for a developer's local Apache only.

## Behind a load balancer or reverse proxy

If TLS ends at a load balancer, WAF or reverse proxy in front of this server, set `SJVN_TRUSTED_PROXIES` (same way as
the variables below) to that device's address, or a range: `10.20.0.5` or `10.20.0.0/24`, several separated by commas.
Then, for requests that come from it, the portal takes the client's address from `X-Forwarded-For` (read from the
right) and HTTPS from `X-Forwarded-Proto`, so audit rows, sign-in limits and the Secure cookie are right. The proxy
must set these headers itself and overwrite what the client sent. Leave the variable empty when nothing sits in
front: the headers are then ignored, so a client can never choose its own address.

## E-mail and links (forgot password)

Set two environment variables for PHP (Apache `SetEnv`, Nginx/PHP-FPM `env[...]` in the pool file):

- `PORTAL_BASE_URL`: the portal's public address, for example `https://erp.sjvn.nic.in`. Reset links are built
  only from this, never from the request's Host header. If it is not set, no reset link is sent (an error is logged).
- `PORTAL_MAIL_FROM`: the sender address, default `erp-noreply@sjvn.nic.in`.

PHP's `mail()` must reach SJVN's mail relay (sendmail/postfix on the server, or `sendmail_path` in php.ini).
On the local `php -S` dev server mail is not sent; each message is written to `../sjvn_dev_mail/`.

Run the migrations in `sql/` once on the production database, in file-name order (see `sql/README.md`). `001_setup.sql` also inserts two test logins with a known password: delete those rows (or leave out its INSERT) on a real server. Notice times are India time: keep the database server on IST (Asia/Kolkata).

## Documents at organisation scale

PHP-FPM pools, nginx limits, MariaDB settings, clamd, Vault and the load test for thousands of users: `docs/dms-operations.md`.

- Storage: about 1 TB of documents, plus versions and encryption overhead, so plan for about 1.5 TB on a separate disk or NAS mounted at `DMS_STORAGE_DIR`. Back it up daily to another place, and back up the master key (`DMS_KEY_FILE`) separately.
- Projects and departments in bulk: `php dms/cli/workspaces.php --csv=workspaces.csv --as=<it admin email> --dry-run`, then without `--dry-run`.
- Existing documents: see `docs/dms-bulk-import.md`.
- Cron (nightly): `php dms/cli/import.php --reap` clears browser uploads abandoned for more than 24 hours and stale quota reservations.


## Scheduled jobs (cron)

Run these as the web server's user, not root. Each one is safe to run again if a run is missed.

```
*/5 * * * *   for i in 1 2 3 4; do php /var/www/sjvn/dms/cli/textindex.php --quiet & done; wait   # file text for content search (Public and Internal only); as many runs as DMS_TEXT_WORKERS
*/5 * * * *   php /var/www/sjvn/dms/cli/health.php > /tmp/dms-health.txt || cat /tmp/dms-health.txt   # Vault, keys, antivirus, disk, OCR queue, abandoned uploads
15 1 * * *    php /var/www/sjvn/cli/manuals_index.php --quiet  # text of every user manual page, for search inside manuals; re-reads only changed files
30 2 * * *    php /var/www/sjvn/dms/cli/import.php --reap      # clears unfinished chunked uploads
0 6 1 * *     php /var/www/sjvn/dms/cli/retention.php          # tells Dept Admins which files have passed their retention period; never deletes
0 3 2 1 *     php /var/www/sjvn/dms/cli/audit_archive.php --export --from=<last year start> --to=<last year end> --out=/backup/audit/
```

- `textindex.php` needs `pdftotext`, `pdftoppm` and `tesseract` (with the `eng` data; add `hin` for Hindi scans).
- `cli/manuals_index.php` needs `pdftotext` (and `pdftoppm`, `pdfinfo` and `tesseract` for the scanned manuals). Run it once by hand after deploying and after copying new manuals into `pdf/`; the first run reads all ~2,200 pages (about 80 seconds, most of it OCR of three scanned manuals). Without it the library still searches manual names.
- The Restricted watermarked viewer needs `pdftoppm`, `pdfinfo` and PHP GD with FreeType. Set `DMS_WATERMARK_FONT` to a TTF file if DejaVu Sans is not installed.
- `audit_archive.php` only copies the audit log into a sealed, gzipped file; it never deletes rows. Check an archive with `php dms/cli/audit_archive.php --verify --in=<file> --against-db`. Keep archives with the backups, away from the database server.

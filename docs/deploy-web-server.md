# Web server settings for the SJVN ERP Portal

The PHP code already sends the security headers (`partials/security_headers.php`) and never shows PHP error
details (`partials/error_handler.php`). The web server adds three things the code cannot do on its own:
its own error pages, refusing internal files, and HTTPS.

## Apache 2.4

`.htaccess` in the site root has the rules. The site's `<Directory>` needs `AllowOverride All` (or copy the rules
into the virtual host). If the portal is not at the site root, change `/404.php` and `/500.html` and the
`RedirectMatch` paths to include the folder.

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
    location ~ ^/(partials|lang|dms|docs|shots|\.taste-skill|\.git|\.claude)(/|$) { return 404; }
    location ~ \.(sql|md|lock|log|ini|sh|bak|dist|env)$                          { return 404; }
    location ~ ^/(db|hash|totp|header|footer|demo_login)\.php$                     { return 404; }
    location ~ /\.                                                                  { return 404; }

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
```

## Before go-live

- Remove `demo_login.php`, `hash.php` and `dms/config.local.php` from the server (the rules above also hide them).
- The DMS storage and master key folders (`../sjvn_dms_storage`, `../sjvn_dms_keys`) stay outside the web root.
- HTTPS only: the portal sends HSTS when it is reached over HTTPS.

## E-mail and links (forgot password)

Set two environment variables for PHP (Apache `SetEnv`, Nginx/PHP-FPM `env[...]` in the pool file):

- `PORTAL_BASE_URL`: the portal's public address, for example `https://erp.sjvn.nic.in`. Reset links are built
  only from this, never from the request's Host header. If it is not set, no reset link is sent (an error is logged).
- `PORTAL_MAIL_FROM`: the sender address, default `erp-noreply@sjvn.nic.in`.

PHP's `mail()` must reach SJVN's mail relay (sendmail/postfix on the server, or `sendmail_path` in php.ini).
On the local `php -S` dev server mail is not sent; each message is written to `../sjvn_dev_mail/`.

Run `portal_2fa.sql`, `portal_login_limits.sql`, `portal_password_reset.sql` and `portal_notices.sql` once on the production database. Notice times are India time: keep the database server on IST (Asia/Kolkata).

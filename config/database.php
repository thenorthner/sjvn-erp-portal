<?php
/* Database settings for the portal. No credentials live in source control.

   Order, first match wins:
     1. Environment variables SJVN_DB_HOST, SJVN_DB_USER, SJVN_DB_PASS, SJVN_DB_NAME (production: set them in the
        PHP-FPM pool or the Apache vhost).
     2. config/database.local.php, a git-ignored copy of config/database.example.php (local development).
   With neither, the page stops with a generic error and the reason goes to the PHP error log.
   The password can instead come from a file: SJVN_DB_PASS_FILE (0600, readable by the PHP user only), so it is not
   in the process environment. Make the account with `php dms/cli/db_user.php` (least privilege, docs/deploy-web-server.md).
   On a real web server (not `php -S`, not a CLI job) the portal refuses to run as `root` or with an empty password:
   that is the developer setup (R5). SJVN_DB_INSECURE_OK=1 allows it, for a local Apache only. */

function portal_db_config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;

    $local = is_file(__DIR__ . '/database.local.php') ? (array) require __DIR__ . '/database.local.php' : [];
    $pick = static function (string $env, string $key) use ($local): ?string {
        $v = getenv($env);
        if ($v !== false) return $v;
        return array_key_exists($key, $local) ? (string) $local[$key] : null;
    };

    $cfg = [
        'host' => $pick('SJVN_DB_HOST', 'host'),
        'user' => $pick('SJVN_DB_USER', 'user'),
        'pass' => $pick('SJVN_DB_PASS', 'pass') ?? '',
        'pass_file' => getenv('SJVN_DB_PASS_FILE') !== false ? (string) getenv('SJVN_DB_PASS_FILE') : '',
        'name' => $pick('SJVN_DB_NAME', 'name'),
    ];
    if ($cfg['pass_file'] !== '') {
        $p = is_file($cfg['pass_file']) && is_readable($cfg['pass_file']) ? file_get_contents($cfg['pass_file']) : false;
        if ($p === false) {
            error_log('[db] SJVN_DB_PASS_FILE is set but cannot be read: ' . $cfg['pass_file']);
            http_response_code(500);
            exit('The service is not configured yet.');
        }
        $cfg['pass'] = rtrim($p, "\r\n");
    }
    unset($cfg['pass_file']);
    if ($cfg['host'] === null || $cfg['user'] === null || $cfg['name'] === null) {
        error_log('[db] No database settings: set SJVN_DB_* or copy config/database.example.php to config/database.local.php');
        http_response_code(500);
        exit('The service is not configured yet.');
    }
    if ($why = portal_db_refusal($cfg, PHP_SAPI, getenv('SJVN_DB_INSECURE_OK') === '1')) {
        error_log("[db] Refused: $why");
        http_response_code(500);
        exit('The service is not configured yet.');
    }
    return $cfg;
}

/** Why these settings must not run on a real web server, or null. CLI jobs and `php -S` (development) are allowed. */
function portal_db_refusal(array $cfg, string $sapi, bool $insecureOk = false): ?string
{
    if ($insecureOk || $sapi === 'cli' || $sapi === 'cli-server') return null;
    if (strtolower((string) $cfg['user']) === 'root') return 'the portal connects as root. Use a least-privilege account (php dms/cli/db_user.php).';
    if ((string) $cfg['pass'] === '') return 'the database password is empty. Set SJVN_DB_PASS_FILE or SJVN_DB_PASS.';
    return null;
}

function portal_db_connect(): mysqli|false
{
    $c = portal_db_config();
    return mysqli_connect($c['host'], $c['user'], $c['pass'], $c['name']);
}

<?php
/* Database settings for the portal. No credentials live in source control.

   Order, first match wins:
     1. Environment variables SJVN_DB_HOST, SJVN_DB_USER, SJVN_DB_PASS, SJVN_DB_NAME (production: set them in the
        PHP-FPM pool or the Apache vhost).
     2. config/database.local.php, a git-ignored copy of config/database.example.php (local development).
   With neither, the page stops with a generic error and the reason goes to the PHP error log. */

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
        'name' => $pick('SJVN_DB_NAME', 'name'),
    ];
    if ($cfg['host'] === null || $cfg['user'] === null || $cfg['name'] === null) {
        error_log('[db] No database settings: set SJVN_DB_* or copy config/database.example.php to config/database.local.php');
        http_response_code(500);
        exit('The service is not configured yet.');
    }
    return $cfg;
}

function portal_db_connect(): mysqli|false
{
    $c = portal_db_config();
    return mysqli_connect($c['host'], $c['user'], $c['pass'], $c['name']);
}

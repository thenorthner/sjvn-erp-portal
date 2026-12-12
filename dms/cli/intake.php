<?php
/* Email and scanner intake (dms/lib/intake.php, docs/dms-design.md 6.13). Run from cron every minute:

     * * * * *  www-data  php /var/www/sjvn/dms/cli/intake.php --quiet

   1. Every message in <intake_dir>/mail/new (a Maildir the mail server delivers to) is read, checked and removed.
   2. Every active scanner's drop folder <intake_dir>/scan/<token>/ is emptied of files that have settled.
   Each file goes through dms_ingest() like a browser upload. One run at a time (a lock file); a run that finds
   another still working exits at once. Exit code: 0 = done (refusals are normal and logged), 2 = already running. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/intake';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ini_set('memory_limit', '512M');

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'ingest', 'intake'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$quiet = in_array('--quiet', $argv, true);
$say = static function (string $m) use ($quiet) { if (!$quiet) echo $m, "\n"; };
if (!dms_intake_available()) { fwrite(STDERR, "The intake tables are missing: run sql/021_dms_intake.sql\n"); exit(1); }

$dir = dms_intake_dir();
foreach (["$dir/mail/new", "$dir/mail/cur", "$dir/mail/tmp", "$dir/scan"] as $d) if (!is_dir($d)) @mkdir($d, 0770, true);
$lock = fopen("$dir/.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { $say('Another intake run is still working.'); exit(2); }

/* 1. email */
$n = 0;
foreach (scandir("$dir/mail/new") ?: [] as $f) {
    $p = "$dir/mail/new/$f";
    if ($f[0] === '.' || is_link($p) || !is_file($p)) continue;
    try {
        $say("mail $f: " . dms_intake_mail($p));
    } catch (Throwable $e) {
        error_log('[dms] intake mail ' . $f . ': ' . $e->getMessage());
        @unlink($p);   // never leave a message to fail again every minute
        $say("mail $f: error");
    }
    if (++$n >= 500) break;
}

/* 2. scanners */
$res = $conn->query("SELECT * FROM dms_intake_channels WHERE kind = 'scanner' AND status = 'active' AND removed_at IS NULL");
foreach ($res->fetch_all(MYSQLI_ASSOC) as $ch) {
    try {
        [$t, $r, $w] = dms_intake_scanner($ch);
        if ($t || $r || $w) $say("scanner {$ch['name']}: imported $t, refused $r, waiting $w");
    } catch (Throwable $e) {
        error_log('[dms] intake scanner ' . $ch['id'] . ': ' . $e->getMessage());
    }
}
flock($lock, LOCK_UN);
exit(0);

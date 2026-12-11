<?php
/* Audit-log integrity check. CLI only.

     php dms/cli/verify_audit.php [--quiet]

   Recomputes the whole hash chain of dms_audit_log (dms_audit_verify). Any edited, removed or re-ordered row
   breaks the chain. Exit code: 0 = chain intact, 1 = chain broken (row id printed on stderr), 2 = could not run.
   --quiet prints nothing when the chain is intact (for cron, so mail is sent only on failure).
   This check only reads; it never writes to the audit log. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/verify_audit';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $ROOT = dirname(__DIR__, 2);
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit', 'authz'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

    $quiet = in_array('--quiet', array_slice($argv, 1), true);
    $t = microtime(true);
    $r = dms_audit_verify();
} catch (Throwable $e) {
    fwrite(STDERR, 'Audit verification could not run: ' . $e->getMessage() . "\n");
    exit(2);
}

$secs = number_format(microtime(true) - $t, 2);
if ($r['ok']) {
    if (!$quiet) echo "Audit log intact: {$r['checked']} row(s) checked in {$secs}s.\n";
    // Ship this line off the box (syslog/SIEM) on every run: deleting the newest rows cannot be seen from inside
    // the chain, but it changes the head, so comparing with the last shipped head exposes it.
    if (function_exists('syslog')) { openlog('sjvn-dms', LOG_PID, LOG_AUTH); syslog(LOG_NOTICE, "audit head rows={$r['checked']} hash={$r['head']}"); }
    if (!$quiet) echo "Head: {$r['head']} (send to syslog/SIEM)\n";
    exit(0);
}
fwrite(STDERR, "AUDIT LOG BROKEN at row id {$r['broken_at']} (after {$r['checked']} row(s) checked). "
             . "Rows from this id on cannot be trusted. Preserve the database and investigate.\n");
exit(1);

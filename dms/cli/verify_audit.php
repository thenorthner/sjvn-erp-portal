<?php
/* Audit-log integrity check. CLI only.

     php dms/cli/verify_audit.php [--quiet] [--no-anchor]

   Recomputes the whole hash chain of dms_audit_log (dms_audit_verify). Any edited, removed or re-ordered row
   breaks the chain. Then compares with the last head anchored outside the database and anchors the new one
   (dms/lib/anchor.php), which shows rows cut from the end or a rebuilt chain.
   Exit code: 0 = intact, 1 = chain broken (row id printed on stderr), 2 = could not run,
   3 = the chain is intact but does not match the last anchor (or the anchor file was altered).
   On 1 and 3 every Super Admin is notified and syslog gets an alert.
   --quiet prints nothing when the chain is intact (for cron, so mail is sent only on failure).
   This check never writes to the audit log; it only appends to the anchor file. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/verify_audit';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $ROOT = dirname(__DIR__, 2);
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit', 'authz', 'storage', 'anchor'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

    $args = array_slice($argv, 1);
    foreach ($args as $a) if (!in_array($a, ['--quiet', '--no-anchor'], true)) throw new InvalidArgumentException("unknown option $a");
    $quiet = in_array('--quiet', $args, true);
    $anchorFile = in_array('--no-anchor', $args, true) ? '' : dms_anchor_file();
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
    if ($anchorFile === '') exit(0);
    try {
        [$last, $problem] = dms_anchor_read($anchorFile);
        $problem ??= $last ? dms_anchor_compare($last, $r) : null;
        if ($problem !== null) {
            fwrite(STDERR, "AUDIT LOG DOES NOT MATCH ITS ANCHOR: $problem. Preserve the database and the anchor file, and investigate. No new anchor written.\n");
            dms_anchor_alarm($problem);
            exit(3);
        }
        dms_anchor_append($anchorFile, $r, $last);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Audit anchor could not be written: ' . $e->getMessage() . "\n");
        exit(2);
    }
    if (!$quiet) echo $last ? "Matches the anchor of {$last['ts']}; new head anchored in $anchorFile.\n" : "First anchor written to $anchorFile.\n";
    exit(0);
}
if (isset($r['missing_key'])) {
    $k = preg_replace('/[^A-Za-z0-9]/', '', (string) $r['missing_key']);
    try { dms_anchor_alarm("audit rows from id {$r['broken_at']} are signed by key $k, which is not in the key folder"); } catch (Throwable $e) {}
    fwrite(STDERR, "AUDIT LOG CANNOT BE CHECKED from row id {$r['broken_at']}: it is signed by key $k, which is not in the key folder. "
                 . "Restore $k from the key backup and run this again.\n");
    exit(1);
}
try { dms_anchor_alarm("the hash chain is broken at row id {$r['broken_at']}"); } catch (Throwable $e) {}
fwrite(STDERR, "AUDIT LOG BROKEN at row id {$r['broken_at']} (after {$r['checked']} row(s) checked). "
             . "Rows from this id on cannot be trusted. Preserve the database and investigate.\n");
exit(1);

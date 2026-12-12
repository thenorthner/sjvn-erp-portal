<?php
/* Expiry reminders. Run once a day from cron, never from the web.

     php dms/cli/expiry_reminders.php [--dry-run] [--quiet] [--workspace=<id>]

   Finds live documents whose expiry date (the type field marked "expiry": a contract's end date, a bank guarantee's
   "valid until", a certificate's validity; stored in dms_documents.expires_on) is 30 days away, 7 days away, or
   has passed, and tells the document's owner and the workspace's Dept Admins. Each step (30, 7, expired) is told
   once per expiry date (dms_expiry_notices); if the date is changed, the new date is told again. When a run finds a
   document already inside a later step (for example 5 days left on its first run), only that step is told and the
   earlier ones are recorded as done. Files in the recycle bin are skipped. Nothing is changed in the documents.
   --dry-run prints what would be sent and records nothing. --workspace limits the run to one workspace. Exit code: 0 = ok, 2 = could not run.

   cron example (06:30 IST every day):  30 6 * * *  php /var/www/sjvn/dms/cli/expiry_reminders.php --quiet */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/expiry';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const DMS_EXPIRY_STEPS = [30, 7, 0];   // 0 = on or after the expiry date

try {
    $ROOT = dirname(__DIR__, 2);
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'doctypes'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";
    $args = array_slice($argv, 1);
    $dry = in_array('--dry-run', $args, true);
    $quiet = in_array('--quiet', $args, true);
    $only = null;
    foreach ($args as $a) if (str_starts_with($a, '--workspace=')) $only = substr($a, 12);
    if ($only !== null && !dms_is_uuid($only)) { fwrite(STDERR, "--workspace needs a workspace id.\n"); exit(2); }
    // one copy at a time, across servers sharing the database (two copies would tell the same step twice)
    if ((int) $conn->query("SELECT GET_LOCK('dms_cli_expiry', 0)")->fetch_row()[0] !== 1) { fwrite(STDERR, "Another copy is running.\n"); exit(2); }
    if (!dms_doc_types_available()) { fwrite(STDERR, "sql/015_dms_doc_types.sql has not been applied.\n"); exit(2); }

    $tz = new DateTimeZone('Asia/Kolkata');
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $horizon = (new DateTimeImmutable('today', $tz))->modify('+' . DMS_EXPIRY_STEPS[0] . ' days')->format('Y-m-d');
    $st = $conn->prepare("SELECT d.id, d.workspace_id, d.name, d.doc_number, d.doc_type, d.expires_on, d.owner_id, f.path, f.workspace_id AS fws
                          FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                          WHERE d.deleted_at IS NULL AND f.deleted_at IS NULL AND d.expires_on IS NOT NULL AND d.expires_on <= ?
                            AND (? IS NULL OR d.workspace_id = ?)
                          ORDER BY d.expires_on");
    $st->bind_param('sss', $horizon, $only, $only);
    $st->execute();
    $docs = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    $sent = 0;
    $admins = [];
    foreach ($docs as $d) {
        if (dms_folder_in_bin(['id' => '', 'workspace_id' => $d['fws'], 'path' => $d['path']])) continue;
        $left = dms_days_left($d['expires_on']);
        // the latest step the document has reached
        $step = null;
        foreach (DMS_EXPIRY_STEPS as $s) if ($left <= $s) $step = $s;
        if ($step === null) continue;
        $q = $conn->prepare('SELECT threshold FROM dms_expiry_notices WHERE document_id = ? AND expires_on = ?');
        $q->bind_param('ss', $d['id'], $d['expires_on']);
        $q->execute();
        $done = array_map('intval', array_column($q->get_result()->fetch_all(), 0));
        if (in_array($step, $done, true)) continue;

        $what = ($d['doc_type'] ? $d['doc_type'] . ' ' : '') . '"' . $d['name'] . '"' . ($d['doc_number'] ? ' (' . $d['doc_number'] . ')' : '');
        $on = date('d.m.Y', strtotime($d['expires_on']));
        $msg = $left < 0 ? "$what expired on $on, " . (-$left) . ' day' . (-$left === 1 ? '' : 's') . ' ago.'
             : ($left === 0 ? "$what expires today ($on)." : "$what expires on $on, in $left day" . ($left === 1 ? '' : 's') . '.');
        if (!$quiet) echo $msg, "\n";
        if ($dry) continue;

        if (!isset($admins[$d['workspace_id']])) {
            $a = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
            $a->bind_param('s', $d['workspace_id']);
            $a->execute();
            $admins[$d['workspace_id']] = array_map('intval', array_column($a->get_result()->fetch_all(), 0));
        }
        $to = $admins[$d['workspace_id']];
        if ($d['owner_id'] !== null) $to[] = (int) $d['owner_id'];
        foreach (array_unique($to) as $uid) dms_notify($uid, 'expiry', $msg);
        // this step and every earlier one are done for this date
        $ins = $conn->prepare('INSERT IGNORE INTO dms_expiry_notices (document_id, expires_on, threshold) VALUES (?, ?, ?)');
        foreach (DMS_EXPIRY_STEPS as $s) {
            if ($s < $step) continue;
            $ins->bind_param('ssi', $d['id'], $d['expires_on'], $s);
            $ins->execute();
        }
        dms_audit('expiry_reminder', 'document', $d['id'], $d['workspace_id'], 'success', ($left < 0 ? 'expired' : "$left days left") . ', told ' . count(array_unique($to)), null);
        $sent++;
    }
    if (!$quiet) echo $sent ? "$sent reminder(s) sent.\n" : ($dry ? "Dry run: nothing sent or recorded.\n" : "No reminders were due.\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Expiry reminders could not run: ' . $e->getMessage() . "\n");
    exit(2);
}

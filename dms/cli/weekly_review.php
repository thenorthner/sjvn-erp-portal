<?php
/* Weekly review for the CISO (docs/dms-design.md 6.17). Run by cron, never from the web.

     php dms/cli/weekly_review.php [--days=7] [--csv=FILE] [--dry-run] [--quiet]

   Lists what the most powerful people did in the period, for a second pair of eyes:
     1. every approved break-glass window: who asked, who approved, why, when, and what was opened in it
     2. every account action by a Super Admin: accounts made, imported, changed (role), switched off or on,
        deleted, 2FA reset
     3. every workspace or project role a Super Admin gave or took away
   The report goes by e-mail to DMS_CISO_EMAIL (comma separated). Without it, or with --dry-run, it is printed.
   --csv writes the same rows to a new file (0600) for the record. Each real run is audited `weekly_review`.
   Exit 0 = done, 1 = the mail could not be sent, 2 = bad arguments or could not run. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/weekly_review';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$usage = "Usage: php dms/cli/weekly_review.php [--days=7] [--csv=FILE] [--dry-run] [--quiet]\n";
$opts = ['days' => 7, 'csv' => '', 'dry-run' => false, 'quiet' => false];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--days=([1-9][0-9]?|[1-3][0-9]{2})$/', $a, $m) && (int) $m[1] <= 366) $opts['days'] = (int) $m[1];
    elseif (preg_match('/^--csv=(.+)$/', $a, $m)) $opts['csv'] = $m[1];
    elseif ($a === '--dry-run' || $a === '--quiet') $opts[substr($a, 2)] = true;
    else { fwrite(STDERR, "ERROR: unknown or bad option $a\n$usage"); exit(2); }
}
if ($opts['csv'] !== '' && file_exists($opts['csv'])) { fwrite(STDERR, "ERROR: --csv must be a new file\n"); exit(2); }

$ROOT = dirname(__DIR__, 2);
try {
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";
    require_once $ROOT . '/partials/mailer.php';
} catch (Throwable $e) {
    fwrite(STDERR, 'Weekly review could not run: ' . $e->getMessage() . "\n");
    exit(2);
}

$days = $opts['days'];
$ist = new DateTimeZone('Asia/Kolkata');
$fmt = static fn(?string $utc) => $utc ? (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($ist)->format('j M Y, g:i a') : '-';
$who = static function (?int $id) use ($conn): string {
    static $c = [];
    if (!$id) return 'system';
    if (!isset($c[$id])) {
        $st = $conn->prepare('SELECT name, employee_id, email FROM users WHERE id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $u = $st->get_result()->fetch_assoc();
        $c[$id] = $u ? $u['name'] . ($u['employee_id'] ? " ({$u['employee_id']})" : '') : "user #$id (deleted)";
    }
    return $c[$id];
};
$wsName = static function (?string $id) use ($conn): string {
    if (!$id) return '-';
    $st = $conn->prepare('SELECT p.code, w.department FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id WHERE w.id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    $w = $st->get_result()->fetch_assoc();
    return $w ? "{$w['code']} / {$w['department']}" : $id;
};

$rows = [];   // [section, when (UTC), actor, what, about, detail]

// 1. break-glass windows approved in the period. dms_break_glass keeps the DB server's local time (NOW()); the audit
// log keeps UTC: convert the windows to UTC first
$off = (int) $conn->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetch_row()[0];
$st = $conn->prepare("SELECT id, requester_id, approver_id, workspace_id, reason,
                             decided_at - INTERVAL ? SECOND AS decided_at, expires_at - INTERVAL ? SECOND AS expires_at
                      FROM dms_break_glass WHERE status = 'approved' AND decided_at >= NOW() - INTERVAL ? DAY ORDER BY decided_at");
$st->bind_param('iii', $off, $off, $days);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
    // windows are kept to the second, audit rows to the microsecond: the window's last second counts
    $c = $conn->prepare("SELECT action, COUNT(*) n FROM dms_audit_log WHERE user_id = ? AND workspace_id = ? AND result = 'success'
                         AND ts >= ? AND ts < LEAST(? + INTERVAL 1 SECOND, UTC_TIMESTAMP(6)) AND action IN ('list','doc','search','download','preview','view_page','compare','download_zip')
                         GROUP BY action ORDER BY n DESC");
    $req = (int) $b['requester_id'];
    $c->bind_param('isss', $req, $b['workspace_id'], $b['decided_at'], $b['expires_at']);
    $c->execute();
    $used = array_map(static fn($r) => "{$r['action']} {$r['n']}", $c->get_result()->fetch_all(MYSQLI_ASSOC));
    $rows[] = ['Break-glass', $b['decided_at'], $who((int) $b['approver_id']), 'approved emergency read access for ' . $who($req),
               $wsName($b['workspace_id']), 'until ' . $fmt($b['expires_at']) . ' IST. Reason: ' . preg_replace('/\s+/', ' ', (string) $b['reason'])
               . '. Used: ' . ($used ? implode(', ', $used) : 'nothing opened')];
}

// 2. account actions (only Super Admins can do them) and 3. roles given or taken by a Super Admin
$st = $conn->prepare("SELECT ts, user_id, action, object_id, workspace_id, detail, user_role FROM dms_audit_log
                      WHERE result = 'success' AND ts >= UTC_TIMESTAMP() - INTERVAL ? DAY
                        AND (action IN ('user_create','user_import','user_update','user_deactivate','user_reactivate','user_delete','user_2fa_reset')
                             OR (action IN ('role_grant','role_revoke') AND user_role = 'super_admin'))
                      ORDER BY id");
$st->bind_param('i', $days);
$st->execute();
$label = ['user_create' => 'made the account of', 'user_import' => 'imported accounts', 'user_update' => 'changed the account of',
          'user_deactivate' => 'switched off the account of', 'user_reactivate' => 'switched on again the account of',
          'user_delete' => 'deleted the account of', 'user_2fa_reset' => 'reset two-step sign-in of',
          'role_grant' => 'gave a role to', 'role_revoke' => 'took a role from'];
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $isRole = str_starts_with($r['action'], 'role_');
    $about = $r['action'] === 'user_import' ? '' : ($r['object_id'] !== null && ctype_digit((string) $r['object_id']) ? $who((int) $r['object_id']) : (string) $r['object_id']);
    $rows[] = [$isRole ? 'Roles' : 'Accounts', $r['ts'], $who($r['user_id'] !== null ? (int) $r['user_id'] : null), $label[$r['action']] . ($about !== '' ? " $about" : ''),
               $isRole && $r['workspace_id'] ? $wsName($r['workspace_id']) : '', (string) $r['detail']];
}

// the report
$count = static fn(string $s) => count(array_filter($rows, static fn($r) => $r[0] === $s));
$period = $fmt(gmdate('Y-m-d H:i:s', time() - $days * 86400)) . ' to ' . $fmt(gmdate('Y-m-d H:i:s')) . ' IST';
$promoted = count(array_filter($rows, static fn($r) => $r[0] === 'Accounts' && preg_match('/role=admin\b|role \w+→admin\b/u', $r[5])));
$out = "SJVN DMS: weekly review of Super Admin actions\nPeriod: $period\n\n"
     . sprintf("Break-glass windows approved: %d\nAccount actions by Super Admins: %d (of which accounts made Super Admin: %d)\nRoles given or taken by Super Admins: %d\n",
               $count('Break-glass'), $count('Accounts'), $promoted, $count('Roles'));
foreach (['Break-glass' => 'Break-glass windows', 'Accounts' => 'Account actions', 'Roles' => 'Roles given or taken'] as $sec => $title) {
    $out .= "\n== $title ==\n";
    $mine = array_values(array_filter($rows, static fn($r) => $r[0] === $sec));
    if (!$mine) { $out .= "None.\n"; continue; }
    foreach ($mine as $r) $out .= '- ' . $fmt($r[1]) . " IST: {$r[2]} {$r[3]}" . ($r[4] !== '' ? " in {$r[4]}" : '') . ($r[5] !== '' ? ". {$r[5]}" : '') . "\n";
}
$out .= "\nCheck each line against an approved request. Anything you cannot account for: ask the person, and tell the IT security team.\n"
      . "The full record is in the DMS audit log (Audit log page, or the CSV export).\n";

if ($opts['csv'] !== '') {
    $old = umask(0077);
    $fh = fopen($opts['csv'], 'xb');
    umask($old);
    if (!$fh) { fwrite(STDERR, "ERROR: cannot create {$opts['csv']}\n"); exit(2); }
    fputcsv($fh, ['section', 'when_utc', 'by', 'what', 'where', 'detail'], ',', '"', '');
    // a cell starting with = + - @ would be run as a formula by a spreadsheet: prefix it
    foreach ($rows as $r) fputcsv($fh, array_map(static fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v, $r), ',', '"', '');
    fclose($fh);
}

$to = array_values(array_filter(array_map('trim', explode(',', (string) getenv('DMS_CISO_EMAIL'))), static fn($x) => filter_var($x, FILTER_VALIDATE_EMAIL)));
$subject = sprintf('SJVN DMS weekly review: %d break-glass, %d account, %d role actions', $count('Break-glass'), $count('Accounts'), $count('Roles'));
if (!$to || $opts['dry-run']) {
    if (!$opts['quiet']) echo ($to ? 'Would send to ' . implode(', ', $to) . ":\n" : "DMS_CISO_EMAIL is not set; the report is printed here.\n") . "Subject: $subject\n\n$out";
    if (!$opts['dry-run']) dms_audit('weekly_review', null, null, null, 'success', "$days days; not mailed (no DMS_CISO_EMAIL); " . count($rows) . ' rows', null);
    exit(0);
}
$failed = [];
foreach ($to as $addr) if (!portal_send_mail($addr, $subject, $out)) $failed[] = $addr;
dms_audit('weekly_review', null, null, null, $failed ? 'error' : 'success', "$days days; sent to " . implode(', ', array_diff($to, $failed))
          . ($failed ? '; FAILED for ' . implode(', ', $failed) : '') . '; ' . count($rows) . ' rows', null);
if (!$opts['quiet']) echo $failed ? 'Could not send to ' . implode(', ', $failed) . "\n" : 'Sent to ' . implode(', ', $to) . "\n";
exit($failed ? 1 : 0);

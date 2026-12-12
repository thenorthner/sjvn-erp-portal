<?php
/* Retention review. Run monthly from cron, never from the web.

     php dms/cli/retention.php [--dry-run] [--quiet]

   Finds live documents whose retention period (dms_retention_rules: keep N years from the document date, else from
   the upload date) has ended and that are not under legal hold, and tells each department's Dept Admins how many
   are due for review, with the oldest few names. NOTHING IS DELETED: the Dept Admin decides, and deleting still
   goes through the recycle bin and its 30 days. Also reports how many files are under legal hold per department.
   --dry-run prints the report and sends no notifications. Exit code: 0 = ok, 2 = could not run. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/retention';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $ROOT = dirname(__DIR__, 2);
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";
    $args = array_slice($argv, 1);
    $dry = in_array('--dry-run', $args, true);
    $quiet = in_array('--quiet', $args, true);

    $today = date('Y-m-d');
    $sql = "SELECT d.id, d.workspace_id, d.name, d.doc_type, d.doc_date, d.created_at, p.code, w.department,
                   DATE_ADD(COALESCE(d.doc_date, DATE(d.created_at)), INTERVAL r.keep_years YEAR) AS until_d
            FROM dms_documents d
            JOIN dms_retention_rules r ON LOWER(r.doc_type) = LOWER(d.doc_type)
            JOIN dms_workspaces w ON w.id = d.workspace_id JOIN dms_projects p ON p.id = w.project_id
            WHERE d.deleted_at IS NULL AND d.legal_hold = 0
              AND DATE_ADD(COALESCE(d.doc_date, DATE(d.created_at)), INTERVAL r.keep_years YEAR) <= ?
            ORDER BY d.workspace_id, until_d";
    $st = $conn->prepare($sql);
    $st->bind_param('s', $today);
    $st->execute();
    $due = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $due[$r['workspace_id']][] = $r;
    $held = $conn->query("SELECT p.code, w.department, COUNT(*) FROM dms_documents d JOIN dms_workspaces w ON w.id = d.workspace_id
                          JOIN dms_projects p ON p.id = w.project_id WHERE d.legal_hold = 1 AND d.deleted_at IS NULL GROUP BY d.workspace_id")->fetch_all();

    $total = 0;
    foreach ($due as $ws => $rows) {
        $n = count($rows);
        $total += $n;
        $label = $rows[0]['code'] . ' / ' . $rows[0]['department'];
        $names = implode(', ', array_map(static fn($r) => $r['name'], array_slice($rows, 0, 3)));
        if (!$quiet) echo "$label: $n file(s) past retention, e.g. $names\n";
        if ($dry) continue;
        $msg = "$n file(s) in $label have passed their retention period and can be reviewed (for example $names). Nothing has been deleted.";
        $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
        $st->bind_param('s', $ws);
        $st->execute();
        foreach ($st->get_result()->fetch_all() as [$uid]) dms_notify((int) $uid, 'retention', $msg);
        dms_audit('retention_review', 'workspace', $ws, $ws, 'success', "$n due", null);
    }
    if (!$quiet) {
        echo $total ? "$total file(s) due for review" . ($dry ? ' (dry run: nobody notified)' : '') . ".\n" : "No files are past their retention period.\n";
        foreach ($held as [$c, $dpt, $n]) echo "Legal hold: $c / $dpt, $n file(s).\n";
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Retention review could not run: ' . $e->getMessage() . "\n");
    exit(2);
}

<?php
/* HR/ERP sync (stub). Applies leaver and mover events from an HR export to DMS access. CLI only.

     php dms/cli/erp_sync.php [--dry-run] /path/to/hr_export.csv

   CSV format (UTF-8, header row required, columns in any order):
     employee_id,status,department,project_code
       employee_id   matches users.employee_id (users not found are reported and skipped)
       status        active | separated | inactive   (anything else is reported and skipped)
       department    the employee's current department as in dms_workspaces.department (case-insensitive)
       project_code  the employee's current project (dms_projects.code); empty = do not check the project

   What it does
     separated / inactive (leaver):
       - removes ALL of the user's DMS role assignments (workspace, project admin and auditor roles),
       - removes their user-specific folder ACL entries,
       - releases every document they have checked out,
       - ends every file share they were given (dms/lib/shares.php),
       - audit 'erp_separation' (user_id NULL = system).
       The portal login itself (users table) is owned by the ERP/HR process, not by this script.
     active (mover check):
       - every WORKSPACE role (dept_admin / contributor / viewer) in a workspace whose department, or project
         when project_code is given, no longer matches the CSV is removed, with that workspace's user ACL entries
         checked-out files and file shares; audit 'erp_transfer'.
       - New access is NEVER granted automatically. If the user lost a role and a workspace exists for the new
         project + department, its Dept Admins are notified so they can decide.
       - Project Admin and Auditor roles are not changed for movers (they are granted by the Super Admin).
   --dry-run prints every change and writes nothing (no audit rows, no notifications).

   This is a stub until the real ERP feed is available: in production replace the CSV reader with the ERP API /
   SFTP drop and run it nightly. Exit code: 0 = ok, 1 = some rows skipped or failed, 2 = bad arguments/file. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/erp_sync';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'shares'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$args = array_slice($argv, 1);
$dry  = in_array('--dry-run', $args, true);
$files = array_values(array_filter($args, static fn($a) => !str_starts_with($a, '--')));
if (in_array('--help', $args, true) || count($files) !== 1) {
    fwrite(STDERR, "Usage: php dms/cli/erp_sync.php [--dry-run] /path/to/hr_export.csv\n");
    exit(in_array('--help', $args, true) ? 0 : 2);
}
$csvPath = $files[0];
if (!is_file($csvPath) || !is_readable($csvPath)) { fwrite(STDERR, "Cannot read $csvPath\n"); exit(2); }
$tag = $dry ? '[dry-run] ' : '';

if ((int) $conn->query("SELECT GET_LOCK('dms_cli_erp_sync', 0)")->fetch_row()[0] !== 1) {
    echo "Another ERP sync is running. Nothing done.\n";
    exit(0);
}

/* ── read the CSV ── */
$fh = fopen($csvPath, 'r');
$header = fgetcsv($fh, 0, ',', '"', '');
if (!$header) { fwrite(STDERR, "Empty file\n"); exit(2); }
$header = array_map(static fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
$need = ['employee_id', 'status', 'department', 'project_code'];
if (array_diff($need, $header)) { fwrite(STDERR, 'Missing column(s): ' . implode(', ', array_diff($need, $header)) . "\n"); exit(2); }
$col = array_flip($header);

$norm = static fn($s) => mb_strtolower(trim((string) $s));

/* workspace roles held by a user, with each workspace's department and project code */
function erp_ws_roles(int $uid): array
{
    global $conn;
    $st = $conn->prepare("SELECT a.id, a.role, a.workspace_id, a.scope_key, w.department, p.code AS project_code
                          FROM dms_role_assignments a JOIN dms_workspaces w ON w.id = a.workspace_id JOIN dms_projects p ON p.id = w.project_id
                          WHERE a.user_id = ? AND a.workspace_id IS NOT NULL");
    $st->bind_param('i', $uid);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

$stats = ['rows' => 0, 'leavers' => 0, 'movers' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
$line = 1;
while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $line++;
    if ($r === [null] || $r === ['']) continue;   // blank line
    $stats['rows']++;
    $empId  = trim((string) ($r[$col['employee_id']] ?? ''));
    $status = $norm($r[$col['status']] ?? '');
    $dept   = trim((string) ($r[$col['department']] ?? ''));
    $proj   = trim((string) ($r[$col['project_code']] ?? ''));

    if ($empId === '' || mb_strlen($empId) > 50) { $stats['skipped']++; fwrite(STDERR, "line $line: bad employee_id\n"); continue; }
    $st = $conn->prepare('SELECT id, name, department FROM users WHERE employee_id = ?');
    $st->bind_param('s', $empId);
    $st->execute();
    $user = $st->get_result()->fetch_assoc();
    if (!$user) { $stats['skipped']++; fwrite(STDERR, "line $line: employee $empId not found in users\n"); continue; }
    $uid = (int) $user['id'];

    try {
        if ($status === 'separated' || $status === 'inactive') {
            $st = $conn->prepare('SELECT role, scope_key, workspace_id FROM dms_role_assignments WHERE user_id = ?');
            $st->bind_param('i', $uid);
            $st->execute();
            $roles = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st = $conn->prepare('SELECT COUNT(*) FROM dms_documents WHERE locked_by = ?');
            $st->bind_param('i', $uid);
            $st->execute();
            $locks = (int) $st->get_result()->fetch_row()[0];
            $p = (string) $uid;
            $st = $conn->prepare("SELECT COUNT(*) FROM dms_acl WHERE principal_type = 'user' AND principal = ?");
            $st->bind_param('s', $p);
            $st->execute();
            $acls = (int) $st->get_result()->fetch_row()[0];

            $shares = dms_shares_open_count($uid, null);   // files shared with them on their own (dms/lib/shares.php)

            if (!$roles && !$locks && !$acls && !$shares) { $stats['unchanged']++; continue; }
            $summary = implode(', ', array_map(static fn($a) => $a['role'] . ' ' . $a['scope_key'], $roles));
            $detail = "employee $empId $status: removed " . count($roles) . " role(s) [$summary], $acls ACL entr(ies), released $locks lock(s)" . ($shares ? ", ended $shares share(s)" : '');
            if ($dry) { echo "{$tag}user #$uid $detail\n"; $stats['leavers']++; continue; }

            $conn->begin_transaction();
            try {
                $st = $conn->prepare('DELETE FROM dms_role_assignments WHERE user_id = ?');
                $st->bind_param('i', $uid);
                $st->execute();
                $st = $conn->prepare("DELETE FROM dms_acl WHERE principal_type = 'user' AND principal = ?");
                $st->bind_param('s', $p);
                $st->execute();
                $st = $conn->prepare('UPDATE dms_documents SET locked_by = NULL, locked_at = NULL WHERE locked_by = ?');
                $st->bind_param('i', $uid);
                $st->execute();
                $ended = dms_shares_end_for($uid, null, null);
                $conn->commit();
            } catch (Throwable $e) { $conn->rollback(); throw $e; }
            dms_audit('erp_separation', 'user', (string) $uid, null, 'success', $detail, null);
            dms_shares_ended_audit($ended, $uid, "employee $status");
            echo "user #$uid $detail\n";
            $stats['leavers']++;

        } elseif ($status === 'active') {
            if ($dept === '') { $stats['skipped']++; fwrite(STDERR, "line $line: active row without department\n"); continue; }
            $stale = [];
            foreach (erp_ws_roles($uid) as $a) {
                $deptOk = $norm($a['department']) === $norm($dept);
                $projOk = $proj === '' || $norm($a['project_code']) === $norm($proj);
                if (!$deptOk || !$projOk) $stale[] = $a;
            }
            if (!$stale) { $stats['unchanged']++; continue; }

            // the workspace they moved into, if it exists (for the Dept Admin notice only; nothing is granted)
            $newWs = null;
            if ($proj !== '') {
                $st = $conn->prepare('SELECT w.id, w.department, p.code FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id
                                      WHERE LOWER(p.code) = LOWER(?) AND LOWER(w.department) = LOWER(?) LIMIT 1');
                $st->bind_param('ss', $proj, $dept);
                $st->execute();
                $newWs = $st->get_result()->fetch_assoc() ?: null;
            }

            $byWs = [];
            foreach ($stale as $a) $byWs[$a['workspace_id']][] = $a;
            foreach ($byWs as $wsId => $list) {
                $detail = "employee $empId moved to " . ($proj !== '' ? "$proj / " : '') . "$dept: removed "
                        . implode(', ', array_map(static fn($a) => $a['role'], $list)) . " in {$list[0]['project_code']} / {$list[0]['department']}";
                if ($shares = dms_shares_open_count($uid, (string) $wsId)) $detail .= ", ended $shares share(s)";
                if ($dry) { echo "{$tag}user #$uid $detail\n"; continue; }
                $conn->begin_transaction();
                try {
                    $del = $conn->prepare('DELETE FROM dms_role_assignments WHERE id = ?');
                    foreach ($list as $a) { $id = (int) $a['id']; $del->bind_param('i', $id); $del->execute(); }
                    $p = (string) $uid;
                    $st = $conn->prepare("DELETE FROM dms_acl WHERE workspace_id = ? AND principal_type = 'user' AND principal = ?");
                    $st->bind_param('ss', $wsId, $p);
                    $st->execute();
                    $st = $conn->prepare('UPDATE dms_documents SET locked_by = NULL, locked_at = NULL WHERE workspace_id = ? AND locked_by = ?');
                    $st->bind_param('si', $wsId, $uid);
                    $st->execute();
                    $ended = dms_shares_end_for($uid, (string) $wsId, null);
                    $conn->commit();
                } catch (Throwable $e) { $conn->rollback(); throw $e; }
                dms_audit('erp_transfer', 'user', (string) $uid, $wsId, 'success', $detail, null);
                dms_shares_ended_audit($ended, $uid, 'transferred to another department');
                dms_notify($uid, 'access', "Your DMS access to {$list[0]['project_code']} / {$list[0]['department']} was removed after your transfer.");
                echo "user #$uid $detail\n";
            }
            if ($newWs) {
                $st = $conn->prepare("SELECT DISTINCT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
                $st->bind_param('s', $newWs['id']);
                $st->execute();
                $admins = array_map('intval', array_column($st->get_result()->fetch_all(), 0));
                if ($dry) {
                    echo "{$tag}would notify " . count($admins) . " Dept Admin(s) of {$newWs['code']} / {$newWs['department']}\n";
                } else {
                    foreach ($admins as $adminId) {
                        dms_notify($adminId, 'access', "{$user['name']} ($empId) has moved to {$newWs['code']} / {$newWs['department']}. "
                                 . 'No DMS access was granted automatically. Add them as a member if they need it.');
                    }
                }
            }
            $stats['movers']++;
        } else {
            $stats['skipped']++;
            fwrite(STDERR, "line $line: unknown status '" . mb_substr($status, 0, 30) . "' for $empId\n");
        }
    } catch (Throwable $e) {
        $stats['failed']++;
        fwrite(STDERR, "line $line ($empId): " . $e->getMessage() . "\n");
    }
}
fclose($fh);
$conn->query("SELECT RELEASE_LOCK('dms_cli_erp_sync')");

echo $tag . "rows {$stats['rows']}, leavers {$stats['leavers']}, movers {$stats['movers']}, unchanged {$stats['unchanged']}, "
   . "skipped {$stats['skipped']}, failed {$stats['failed']}\n";
exit(($stats['skipped'] + $stats['failed']) > 0 ? 1 : 0);

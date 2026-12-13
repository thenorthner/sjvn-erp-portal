<?php
/* Sets up many projects and departments at once from a CSV file. Run from a terminal on the server.

     php dms/cli/workspaces.php --csv=workspaces.csv --as=it.admin@sjvn.nic.in [--dry-run]

   CSV (UTF-8, header row required; column order does not matter):
     project_code,project_name,project_quota_gb,department,department_quota_gb[,project_kind]
     NJHPS,Nathpa Jhakri Hydro Power Station,200,Finance,20,hydro
     NJHPS,Nathpa Jhakri Hydro Power Station,200,HR,10,hydro
     RHPS,Rampur Hydro Power Station,150,Finance,15,hydro

   - A project that does not exist yet is created with project_name and project_quota_gb (from its first row).
     An existing project keeps its name and quota; the file cannot change them (use Document administration).
   - project_kind (optional: standard, hydro, solar, wind or transmission; empty = standard) is used when the project
     is created: its departments start with that kind of plant's folders and checklists (dms/config.php
     folder_templates). An existing project keeps its kind; change it in Document administration.
   - Each row adds one department (workspace) with its quota and the project's folder template.
     A department that already exists in that project is left as it is ("exists").
   - Space is checked like the admin screen does: department quotas cannot add up to more than the project quota,
     and project quotas not to more than the organisation pool. A row that does not fit is refused, the others go on.
   - --as must be an active IT administrator (users.role = admin): only they create projects. Every project and
     department created is written to the audit log in their name.
   - --dry-run checks the whole file and prints what would happen, writing nothing.
   Exit code: 0 = every row created or already there, 1 = some rows refused, 2 = bad arguments or file. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/workspaces';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'setup_csv'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$opts = getopt('', ['csv:', 'as:', 'dry-run', 'help']);
$usage = "Usage: php dms/cli/workspaces.php --csv=FILE --as=ADMIN_EMAIL [--dry-run]\n";
if (isset($opts['help'])) { echo $usage; exit(0); }
$bad = static function (string $m) use ($usage) { fwrite(STDERR, "ERROR: $m\n$usage"); exit(2); };
$dry = isset($opts['dry-run']);
$tag = $dry ? '[dry-run] ' : '';

$email = (string) ($opts['as'] ?? '');
$st = $conn->prepare("SELECT id, name, email, role FROM users WHERE email = ? AND status = 'active'");
$st->bind_param('s', $email);
$st->execute();
$admin = $st->get_result()->fetch_assoc();
if (!$admin || $admin['role'] !== 'admin') $bad('--as must be the email of an active IT administrator');
$admin['id'] = (int) $admin['id'];
$admin['is_super'] = true;

$path = (string) ($opts['csv'] ?? '');
if ($path === '' || !is_file($path) || !is_readable($path)) $bad('--csv must be a readable file');
$r = dms_csv_setup($admin, (string) file_get_contents($path), $dry);
if (!$r['ok']) $bad($r['error']);
$counts = $r['counts'];
foreach ($r['rows'] as $row) {
    if ($row['result'] === 'project') { echo $tag . 'project  ' . $row['message'] . "\n"; continue; }
    echo str_pad('row ' . $row['row'], 9) . str_pad($row['result'], 9) . ' ' . $row['project'] . ' / ' . $row['department'] . ': ' . $row['message'] . "\n";
}
echo "{$tag}{$counts['projects']} project(s) and {$counts['created']} department(s) " . ($dry ? 'would be created' : 'created')
   . "; {$counts['exists']} already there; {$counts['refused']} refused.\n";
if ($counts['created'] && !$dry) echo "Next: give each department its Dept Admin in Document administration → Roles and people.\n";
exit($counts['refused'] > 0 ? 1 : 0);

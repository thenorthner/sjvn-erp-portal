<?php
/* The portal's own MariaDB account, with least privilege (R5). Run once by the DBA, and again with --refresh after
   every migration (sql/) that adds a table:

     php cli/db_user.php --user=sjvn_app --pass-file=/etc/sjvn/db.pass [--host=localhost] [--db=sjvn] [--owner=www-data]
     php cli/db_user.php --user=sjvn_app --refresh [--host=localhost] [--db=sjvn]
     add --dry-run to print the statements and change nothing

   The DBA connection comes from SJVN_DBA_USER (default root), SJVN_DBA_PASS (default empty: unix-socket login as the
   OS root) and SJVN_DBA_HOST (default localhost).
   A new account gets a random password that is never printed: it is written to --pass-file (a new file, 0600,
   given to --owner if set). Point the portal at it with SJVN_DB_USER and SJVN_DB_PASS_FILE (config/database.php).
   Rights, table by table in the portal's database: SELECT, INSERT, UPDATE, DELETE, except dms_audit_log, which
   gets SELECT and INSERT only (the database triggers stop changes too; this stops them even if a trigger is
   dropped). No CREATE, ALTER, DROP, GRANT, FILE or any right outside this database: schema changes stay with the
   DBA account. --refresh takes every right away and gives the list again (new tables included).
   Exit code: 0 = done, 1 = failed, 2 = bad arguments. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$usage = "Usage: php cli/db_user.php --user=NAME (--pass-file=FILE | --refresh) [--host=HOST] [--db=NAME] [--owner=OSUSER] [--dry-run]\n";
$bad = static function (string $m) use ($usage) { fwrite(STDERR, "ERROR: $m\n$usage"); exit(2); };
$o = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(user|pass-file|host|db|owner)=(.+)$/', $a, $m)) $o[$m[1]] = $m[2];
    elseif (preg_match('/^--(refresh|dry-run|help)$/', $a, $m)) $o[$m[1]] = true;
    else $bad("unknown option $a");
}
if (isset($o['help'])) { echo $usage; exit(0); }
$user = (string) ($o['user'] ?? '');
$host = (string) ($o['host'] ?? 'localhost');
$dbn  = (string) ($o['db'] ?? 'sjvn');
$refresh = isset($o['refresh']);
$dry = isset($o['dry-run']);
$passFile = (string) ($o['pass-file'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $user)) $bad('--user must be letters, digits or _ (at most 32)');
if (strtolower($user) === 'root') $bad('the portal account must not be root');
if (!preg_match('/^[A-Za-z0-9.%_:-]{1,60}$/', $host)) $bad('--host is not valid');
if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbn)) $bad('--db is not valid');
if ($refresh === ($passFile !== '')) $bad('give --pass-file for a new account, or --refresh for an existing one');
if ($passFile !== '' && file_exists($passFile)) $bad("--pass-file $passFile exists: it is never overwritten");
if (isset($o['owner']) && !preg_match('/^[A-Za-z0-9_.-]{1,32}$/', (string) $o['owner'])) $bad('--owner is not valid');

try {
    $dba = new mysqli(getenv('SJVN_DBA_HOST') ?: 'localhost', getenv('SJVN_DBA_USER') ?: 'root', (string) (getenv('SJVN_DBA_PASS') ?: ''), $dbn);
} catch (mysqli_sql_exception $e) {
    fwrite(STDERR, 'Cannot connect as the DBA: ' . $e->getMessage() . "\n");
    exit(1);
}
$acct = "'$user'@'$host'";
$st = $dba->prepare('SELECT COUNT(*) FROM mysql.user WHERE User = ? AND Host = ?');
$st->bind_param('ss', $user, $host);
$st->execute();
$exists = (int) $st->get_result()->fetch_row()[0] > 0;
if ($refresh && !$exists) { fwrite(STDERR, "$acct does not exist. Create it with --pass-file.\n"); exit(1); }
if (!$refresh && $exists) { fwrite(STDERR, "$acct exists already. Use --refresh to give it the current table list.\n"); exit(1); }

$tables = array_column($dba->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetch_all(), 0);
if (!$tables) { fwrite(STDERR, "The database $dbn has no tables. Run the migrations first.\n"); exit(1); }
$sql = [];
if ($refresh) $sql[] = "REVOKE ALL PRIVILEGES, GRANT OPTION FROM $acct";
foreach ($tables as $t) {
    $rights = $t === 'dms_audit_log' ? 'SELECT, INSERT' : 'SELECT, INSERT, UPDATE, DELETE';
    $sql[] = "GRANT $rights ON `$dbn`.`$t` TO $acct";
}

if ($dry) {
    if (!$refresh) echo "CREATE USER $acct IDENTIFIED BY '<random, written to $passFile>'\n";
    echo implode(";\n", $sql), ";\n";
    exit(0);
}

$pass = rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
if (!$refresh) {
    $old = umask(0077);
    $fh = @fopen($passFile, 'xb');
    umask($old);
    if (!$fh) { fwrite(STDERR, "Cannot create $passFile\n"); exit(1); }
    $ok = fwrite($fh, $pass . "\n") === strlen($pass) + 1 && fflush($fh);
    fclose($fh);
    if (!$ok) { @unlink($passFile); fwrite(STDERR, "Cannot write $passFile\n"); exit(1); }
    @chmod($passFile, 0600);
    if (isset($o['owner']) && !@chown($passFile, (string) $o['owner'])) fwrite(STDERR, "WARNING: could not give $passFile to {$o['owner']}: do it by hand (the PHP user must read it).\n");
    try {
        $dba->query("CREATE USER $acct IDENTIFIED BY '" . $dba->real_escape_string($pass) . "'");   // base64url: nothing to escape
    } catch (mysqli_sql_exception $e) {
        @unlink($passFile);
        fwrite(STDERR, 'Cannot create the account: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
try {
    foreach ($sql as $q) $dba->query($q);
} catch (mysqli_sql_exception $e) {
    fwrite(STDERR, 'Granting failed: ' . $e->getMessage() . "\nThe account may have fewer rights than listed; run again with --refresh.\n");
    exit(1);
}
echo ($refresh ? "Rights given again to $acct" : "Created $acct") . ': ' . count($tables) . " tables (dms_audit_log: SELECT, INSERT only).\n";
if (!$refresh) echo "Password written to $passFile (not shown). Set in the PHP-FPM pool: SJVN_DB_USER=$user SJVN_DB_PASS_FILE=$passFile\n";
exit(0);

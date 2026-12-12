<?php
/* One-time setup, run from a terminal:  php dms/cli/setup.php [--new-key] [--keys-only]
   - creates the storage folder outside the web root (0700)
   - creates the key folder (0700, also re-applied when it already exists)
   - master key, unless DMS_MASTER_KEY is set:
       * key file present: kept (permissions tightened to 0600)
       * key file missing but a key at the legacy place (<storage_dir>/master.key): moved to the key file
       * neither: a new key is created ONLY when no stored file versions (and no keyed audit rows) exist, or with
         --new-key. A new key makes every stored file unreadable, so this is refused by default.
       New keys are written atomically with umask 0077 and fopen 'xb' (never visible with wider permissions).
   - applies sql/002_dms_setup.sql (skipped with --keys-only)
   - refuses to run from a web request
   Exit code: 0 = ok, 1 = refused or failed. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$cfg = require dirname(__DIR__) . '/config.php';

$opts = getopt('', ['new-key', 'keys-only', 'help']);
if (isset($opts['help'])) { echo "Usage: php dms/cli/setup.php [--new-key] [--keys-only]\n"; exit(0); }
$newKey = isset($opts['new-key']);
$keysOnly = isset($opts['keys-only']);

function setup_fail(string $msg): void
{
    fwrite(STDERR, "ERROR: $msg\n");
    exit(1);
}

$dir = $cfg['storage_dir'];
$keyFile = $cfg['key_file'];
$keyDir = dirname($keyFile);
$old = umask(0077);
if (!is_dir($dir . '/objects') && !mkdir($dir . '/objects', 0700, true) && !is_dir($dir . '/objects')) setup_fail("cannot create $dir/objects");
if (!is_dir($keyDir) && !mkdir($keyDir, 0700, true) && !is_dir($keyDir)) setup_fail("cannot create key folder $keyDir");
umask($old);
if (!chmod($dir, 0700)) setup_fail("cannot set permissions on $dir");
if (!chmod($keyDir, 0700)) setup_fail("cannot set permissions on $keyDir");
echo "storage: $dir\n";

/** Number of rows that depend on the current master key, or null when the database cannot be read. */
function setup_keyed_rows(): ?int
{
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        require_once dirname(__DIR__, 2) . '/config/database.php';   // the portal's own settings, not root (R5)
        $c = portal_db_config();
        $db = new mysqli($c['host'], $c['user'], $c['pass'], $c['name']);
        $n = 0;
        foreach (['dms_versions' => 'SELECT COUNT(*) FROM dms_versions', 'dms_audit_log' => 'SELECT COUNT(*) FROM dms_audit_log WHERE alg >= 2'] as $t => $sql) {
            $exists = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'")->fetch_row()[0];
            if ((int) $exists === 0) continue;
            if ($t === 'dms_audit_log') {
                $col = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_audit_log' AND column_name = 'alg'")->fetch_row()[0];
                if ((int) $col === 0) continue;
            }
            $n += (int) $db->query($sql)->fetch_row()[0];
        }
        $db->close();
        return $n;
    } catch (Throwable $e) {
        return null;
    }
}

$legacy = rtrim($dir, '/') . '/master.key';
if ($cfg['master_key_b64'] !== '') {
    echo "master key: from DMS_MASTER_KEY\n";
} elseif (is_file($keyFile)) {
    @chmod($keyFile, 0600);
    echo "master key: $keyFile exists\n";
    if (is_file($legacy) && realpath($legacy) !== realpath($keyFile)) {
        fwrite(STDERR, "WARNING: an older key file is still at $legacy. Check which key the stored files use, then remove the other one.\n");
    }
} elseif (is_file($legacy)) {
    // the key used to live inside storage_dir: move it, never replace it
    if (!@rename($legacy, $keyFile)) setup_fail("cannot move the existing key $legacy to $keyFile. Move it by hand; no new key was created.");
    @chmod($keyFile, 0600);
    echo "master key: moved $legacy to $keyFile\n";
} else {
    $rows = setup_keyed_rows();
    if (!$newKey) {
        if ($rows === null) setup_fail("no master key at $keyFile and the database could not be checked. If this is a new installation, run again with --new-key.");
        if ($rows > 0) setup_fail("no master key at $keyFile, but $rows stored file version(s) or audit row(s) need the existing key. "
                                . "Restore the key file from backup (or set DMS_MASTER_KEY). Use --new-key only if that data is to be abandoned.");
    }
    $old = umask(0077);
    $fh = @fopen($keyFile, 'xb');
    if ($fh === false) { umask($old); setup_fail("cannot create $keyFile (it may have been created meanwhile)"); }
    $b64 = base64_encode(random_bytes(32)) . "\n";
    $ok = fwrite($fh, $b64) === strlen($b64) && fflush($fh);
    fclose($fh);
    umask($old);
    if (!$ok) { @unlink($keyFile); setup_fail("cannot write $keyFile"); }
    chmod($keyFile, 0600);
    echo "master key: created $keyFile (back it up separately: without it no file can be decrypted)\n";
    if ($rows) fwrite(STDERR, "WARNING: --new-key used while $rows row(s) depend on the old key. Those files and audit rows cannot be verified or read with the new key.\n");
}

$root = dirname(__DIR__, 2);
if (str_starts_with(realpath($dir) ?: $dir, realpath($root) . '/')) {
    fwrite(STDERR, "WARNING: storage_dir is inside the web root. Move it (DMS_STORAGE_DIR).\n");
}
if (str_starts_with(realpath($keyDir) ?: $keyDir, realpath($root) . '/')) {
    fwrite(STDERR, "WARNING: the key folder is inside the web root. Move it (DMS_KEY_FILE).\n");
}

if ($keysOnly) { echo "schema: skipped (--keys-only)\n"; exit(0); }
$sql = escapeshellarg($root . '/sql/002_dms_setup.sql');
passthru("mysql -uroot sjvn < $sql", $code);
echo $code === 0 ? "schema: applied\n" : "schema: FAILED (exit $code)\n";
exit($code === 0 ? 0 : 1);

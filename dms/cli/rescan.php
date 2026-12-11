<?php
/* Antivirus re-scan of versions still waiting for a scan (scan_status 'pending'). Run from cron, never from the web.

     php dms/cli/rescan.php [--dry-run] [--limit=N] [--workspace=UUID]

   A version is 'pending' when it was uploaded while the scanner was unreachable and av_required is on: the
   document stays 'scanning' and cannot be previewed or downloaded. For each pending version this script:
     1. decrypts it (dms_read_file, which also checks the SHA-256) into a 0600 temp file in a 0700 directory,
     2. runs dms_av_scan on it,
     3. clean (or not_scanned while av_required is off, the same rule as upload):
          version -> scan_status 'clean' / 'not_scanned'; if it is the document's latest version the document
          becomes 'available' with current_version_id and size_bytes set to it. "Latest" is decided inside the
          transaction with the document row locked (FOR UPDATE), and the update is conditional on no newer version
          existing, so a version uploaded while this run was busy is never replaced by an older one; such a skip
          is printed and noted in the audit row.
          A document already 'quarantined' is NOT released automatically: a Dept Admin has to review it.
        infected:
          version -> 'infected', document -> 'quarantined', every Dept Admin of the workspace is notified,
          audit 'av_quarantine'.
        error / scanner missing: left 'pending' for the next run (reported on stderr, exit 1).
     4. always overwrites and deletes the temp file, and wipes the plaintext from memory.
   --dry-run decrypts and scans but writes nothing to the database and no audit rows.
   --workspace=UUID limits the run to one workspace.
   Exit code: 0 = all pending versions resolved (or none), 1 = some still pending or failed. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/rescan';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$opts = getopt('', ['dry-run', 'limit:', 'workspace:', 'help']);
if (isset($opts['help'])) { echo "Usage: php dms/cli/rescan.php [--dry-run] [--limit=N] [--workspace=UUID]\n"; exit(0); }
$onlyWs = isset($opts['workspace']) ? (string) $opts['workspace'] : null;
if ($onlyWs !== null && !dms_is_uuid($onlyWs)) { fwrite(STDERR, "--workspace must be a workspace id\n"); exit(2); }
$dry   = isset($opts['dry-run']);
$limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : 500;
$tag   = $dry ? '[dry-run] ' : '';

if ((int) $conn->query("SELECT GET_LOCK('dms_cli_rescan', 0)")->fetch_row()[0] !== 1) {
    echo "Another rescan is running. Nothing done.\n";
    exit(0);
}

/* Private scratch directory: inside the (non-web) storage dir, 0700, so no other local user can read plaintext. */
$tmpDir = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
    fwrite(STDERR, "Cannot create temp directory $tmpDir\n");
    exit(1);
}
@chmod($tmpDir, 0700);

function rescan_shred(?string $path): void
{
    if ($path === null || !is_file($path)) return;
    $n = (int) filesize($path);
    $fh = @fopen($path, 'r+');
    if ($fh) {
        $chunk = str_repeat("\0", 65536);
        for ($left = $n; $left > 0; $left -= 65536) fwrite($fh, $left >= 65536 ? $chunk : substr($chunk, 0, $left));
        fflush($fh);
        fclose($fh);
    }
    @unlink($path);
}

function rescan_dept_admins(string $wsId): array
{
    global $conn;
    $st = $conn->prepare("SELECT DISTINCT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
    $st->bind_param('s', $wsId);
    $st->execute();
    return array_map('intval', array_column($st->get_result()->fetch_all(), 0));
}

$st = $conn->prepare("SELECT v.*, d.name AS doc_name, d.status AS doc_status,
                             (SELECT MAX(v2.version_no) FROM dms_versions v2 WHERE v2.document_id = v.document_id) AS latest_no
                      FROM dms_versions v JOIN dms_documents d ON d.id = v.document_id
                      WHERE v.scan_status = 'pending'" . ($onlyWs !== null ? ' AND v.workspace_id = ?' : '') . "
                      ORDER BY v.created_at ASC LIMIT ?");
if ($onlyWs !== null) $st->bind_param('si', $onlyWs, $limit); else $st->bind_param('i', $limit);
$st->execute();
$pending = $st->get_result()->fetch_all(MYSQLI_ASSOC);
echo "{$tag}" . count($pending) . " pending version(s). Engine: {$DMS_CFG['av_engine']}, av_required: " . ($DMS_CFG['av_required'] ? 'yes' : 'no') . "\n";

$stats = ['clean' => 0, 'not_scanned' => 0, 'infected' => 0, 'left_pending' => 0, 'failed' => 0];

foreach ($pending as $v) {
    $label = "version {$v['id']} (doc {$v['document_id']} v{$v['version_no']})";
    $tmp = null;
    $plain = null;
    try {
        try {
            $plain = dms_read_file($v);
        } catch (Throwable $e) {
            // missing blob, wrong key or tampering: a security event, never mark it scanned
            $stats['failed']++;
            fwrite(STDERR, "$label: cannot decrypt: " . $e->getMessage() . "\n");
            if (!$dry) dms_audit('av_rescan', 'document', $v['document_id'], $v['workspace_id'], 'error',
                                 'v' . $v['version_no'] . ' decrypt failed: ' . $e->getMessage(), null);
            continue;
        }
        $old = umask(0077);
        $tmp = tempnam($tmpDir, 'scan');
        umask($old);
        if ($tmp === false) { $tmp = null; throw new RuntimeException('temp file not created'); }
        chmod($tmp, 0600);
        if (file_put_contents($tmp, $plain) !== strlen($plain)) throw new RuntimeException('temp file write failed');
        sodium_memzero($plain);
        $plain = null;

        $scan = dms_av_scan($tmp);
        rescan_shred($tmp);
        $tmp = null;

        if ($scan === 'not_scanned' && !$DMS_CFG['av_required']) {
            $result = 'not_scanned';
        } elseif ($scan === 'clean' || $scan === 'infected') {
            $result = $scan;
        } else {
            $stats['left_pending']++;
            fwrite(STDERR, "$label: scanner result '$scan', left pending\n");
            continue;
        }
        $vno = (int) $v['version_no'];

        if ($dry) {
            // report only; the real run decides again under the row lock
            $s = $conn->prepare('SELECT COALESCE(MAX(version_no),0) FROM dms_versions WHERE document_id = ?');
            $s->bind_param('s', $v['document_id']);
            $s->execute();
            $isLatest = $vno === (int) $s->get_result()->fetch_row()[0];
            printf("%s%s: %s%s\n", $tag, $label, $result, $isLatest ? ' (latest version)' : '');
            $stats[$result]++;
            continue;
        }

        $isLatest = false;
        $superseded = false;   // was the latest when the run started, but a newer version arrived meanwhile
        $docStatus = $v['doc_status'];
        $conn->begin_transaction();
        try {
            // lock the document first: upload and restore_version lock it before adding a version, so they serialize
            $s = $conn->prepare('SELECT status FROM dms_documents WHERE id = ? FOR UPDATE');
            $s->bind_param('s', $v['document_id']);
            $s->execute();
            $docRow = $s->get_result()->fetch_assoc();
            if (!$docRow) { $conn->rollback(); continue; }   // purged meanwhile
            $docStatus = $docRow['status'];

            $u = $conn->prepare("UPDATE dms_versions SET scan_status = ? WHERE id = ? AND scan_status = 'pending'");
            $u->bind_param('ss', $result, $v['id']);
            $u->execute();
            if ($u->affected_rows !== 1) { $conn->rollback(); continue; }   // resolved by someone else meanwhile

            $s = $conn->prepare('SELECT COALESCE(MAX(version_no),0) FROM dms_versions WHERE document_id = ?');
            $s->bind_param('s', $v['document_id']);
            $s->execute();
            $isLatest = $vno === (int) $s->get_result()->fetch_row()[0];
            $superseded = !$isLatest && $vno === (int) $v['latest_no'];

            if ($result === 'infected') {
                $u = $conn->prepare("UPDATE dms_documents SET status = 'quarantined' WHERE id = ?");
                $u->bind_param('s', $v['document_id']);
                $u->execute();
            } elseif ($isLatest) {
                // conditional: never un-quarantine automatically, never replace a newer version
                $u = $conn->prepare("UPDATE dms_documents SET status = 'available', current_version_id = ?, size_bytes = ?
                                     WHERE id = ? AND status <> 'quarantined'
                                       AND NOT EXISTS (SELECT 1 FROM dms_versions v WHERE v.document_id = ? AND v.version_no > ?)");
                $size = (int) $v['size_bytes'];
                $u->bind_param('sissi', $v['id'], $size, $v['document_id'], $v['document_id'], $vno);
                $u->execute();
                if ($u->affected_rows === 0 && $docStatus !== 'quarantined') {
                    // a newer version appeared between the check and the update (should not happen under the lock)
                    $isLatest = false;
                    $superseded = true;
                }
            }
            $conn->commit();
        } catch (Throwable $e) { $conn->rollback(); throw $e; }
        if ($superseded) {
            fwrite(STDERR, "$label: a newer version was added during this run; the document keeps its current version\n");
        }

        if ($result === 'infected') {
            foreach (rescan_dept_admins($v['workspace_id']) as $adminId) {
                dms_notify($adminId, 'security_alert',
                    "Antivirus found a threat in \"{$v['doc_name']}\" (version {$v['version_no']}). The file has been quarantined and cannot be opened.");
            }
            dms_audit('av_quarantine', 'document', $v['document_id'], $v['workspace_id'], 'success',
                      $v['doc_name'] . ' v' . $v['version_no'] . ' infected; document quarantined', null);
        } else {
            $note = $isLatest ? ($docStatus === 'quarantined' ? '; document stays quarantined' : '; document available')
                  : ($superseded ? '; newer version exists, current version left unchanged' : '');
            dms_audit('av_rescan', 'document', $v['document_id'], $v['workspace_id'], 'success',
                      $v['doc_name'] . ' v' . $v['version_no'] . ' ' . $result . $note, null);
        }
        printf("%s: %s%s\n", $label, $result, $isLatest ? ' (latest version)' : '');
        $stats[$result]++;
    } catch (Throwable $e) {
        $stats['failed']++;
        fwrite(STDERR, "$label: " . $e->getMessage() . "\n");
    } finally {
        if (is_string($plain)) sodium_memzero($plain);
        rescan_shred($tmp);
    }
}

$conn->query("SELECT RELEASE_LOCK('dms_cli_rescan')");
echo $tag . 'clean ' . $stats['clean'] . ', not scanned ' . $stats['not_scanned'] . ', infected ' . $stats['infected']
   . ', still pending ' . $stats['left_pending'] . ', failed ' . $stats['failed'] . "\n";
exit(($stats['left_pending'] + $stats['failed']) > 0 ? 1 : 0);

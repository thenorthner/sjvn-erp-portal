<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Regression tests for the repo group fixes (CLI only):
 *   11 purge re-checks deletion state under the row lock (dms_purge_document / dms_purge_folder / cli/purge.php)
 *   12 rescan.php decides "latest version" under the lock and never rolls a document back
 *   13 quota reservations are rows; dms_quota_reap; purge.php --reconcile [--apply]
 *   14 setup.php key migration, refusal without --new-key, atomic 0600 key, 0700 key folder
 * Builds its own fixture (project DMSRR-<random>, one workspace, one user), runs the CLIs scoped to that workspace,
 * removes the fixture (audit rows stay: the log is append-only) and exits non-zero on any failure.
 *   php dms/tests/regress_repo.php
 */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ini_set('memory_limit', '256M');

$ROOT = dirname(__DIR__, 2);
$RUN  = strtoupper(bin2hex(random_bytes(3)));
$TMP  = sys_get_temp_dir() . '/dms-regress-repo-' . strtolower($RUN);
foreach (['storage/objects', 'files', 'setup'] as $d) mkdir("$TMP/$d", 0700, true);
putenv("DMS_STORAGE_DIR=$TMP/storage");
putenv('DMS_AV_REQUIRED=false');
putenv('DMS_AV_ENGINE=none');
$ENV = array_merge(getenv(), ['DMS_STORAGE_DIR' => "$TMP/storage", 'DMS_AV_REQUIRED' => 'false', 'DMS_AV_ENGINE' => 'none']);

define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/regress-repo';
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$db2 = new mysqli('localhost', 'root', '', 'sjvn');   // second session, plays the concurrent user
$db2->set_charset('utf8mb4');

$FAILS = 0;
function ok(bool $c, string $msg, $detail = null): void
{
    global $FAILS;
    if ($c) { echo "PASS  $msg\n"; return; }
    $FAILS++;
    echo "FAIL  $msg" . ($detail !== null ? '  [' . (is_string($detail) ? $detail : json_encode($detail)) . ']' : '') . "\n";
}
function q1(string $sql, array $a = [])
{
    global $conn;
    $st = $conn->prepare($sql);
    if ($a) $st->bind_param(str_repeat('s', count($a)), ...array_map(static fn($x) => $x === null ? null : (string) $x, $a));
    $st->execute();
    $r = $st->get_result();
    if ($r === false) return null;
    $row = $r->fetch_row();
    return $row ? $row[0] : null;
}
function ex(string $sql, array $a = []): void
{
    global $conn;
    $st = $conn->prepare($sql);
    if ($a) $st->bind_param(str_repeat('s', count($a)), ...array_map(static fn($x) => $x === null ? null : (string) $x, $a));
    $st->execute();
}
function cli(string $script, array $args, array $env = [], bool $background = false)
{
    global $ROOT, $ENV;
    $p = proc_open(array_merge([PHP_BINARY, "$ROOT/dms/cli/$script"], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT, array_merge($ENV, $env));
    fclose($pipes[0]);
    $h = ['p' => $p, 'pipes' => $pipes];
    return $background ? $h : cli_wait($h);
}
function cli_wait(array $h): array
{
    $out = stream_get_contents($h['pipes'][1]);
    $err = stream_get_contents($h['pipes'][2]);
    fclose($h['pipes'][1]); fclose($h['pipes'][2]);
    $code = proc_close($h['p']);
    return ['code' => $code, 'out' => (string) $out, 'err' => (string) $err];
}
/** Waits until some transaction is blocked on a row lock (the CLI reached the lock), at most ~10 s. */
function wait_lock_wait(): bool
{
    global $db2;
    for ($i = 0; $i < 100; $i++) {
        usleep(100000);
        $n = (int) $db2->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetch_row()[0];
        if ($n > 0) return true;
    }
    return false;
}

/* ── fixture ── */
$UID = null; $PID = dms_uuid4(); $WS = dms_uuid4(); $ROOTF = dms_uuid4();
function cleanup(): void
{
    global $conn, $WS, $PID, $UID, $TMP;
    try {
        ex('DELETE FROM dms_documents WHERE workspace_id = ?', [$WS]);
        ex('DELETE FROM dms_folders WHERE workspace_id = ? ORDER BY depth DESC', [$WS]);
        ex('DELETE FROM dms_quota_reservations WHERE workspace_id = ?', [$WS]);
        ex('DELETE FROM dms_workspaces WHERE id = ?', [$WS]);
        ex('DELETE FROM dms_projects WHERE id = ?', [$PID]);
        if ($UID) ex('DELETE FROM users WHERE id = ?', [$UID]);
    } catch (Throwable $e) { echo "cleanup: " . $e->getMessage() . "\n"; }
    if ($TMP && is_dir($TMP)) exec('chmod -R u+rwx ' . escapeshellarg($TMP) . ' 2>/dev/null; rm -rf ' . escapeshellarg($TMP));
}
register_shutdown_function('cleanup');

ex('INSERT INTO users (name, employee_id, email, password, department, role) VALUES (?,?,?,?,?,?)',
   ['DMS Regress Repo', "DMSRR$RUN", "repo.$RUN@dms-regress.local", password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'Test', 'user']);
$UID = (int) $conn->insert_id;
ex('INSERT INTO dms_projects (id, code, name, quota_bytes) VALUES (?,?,?,?)', [$PID, "DMSRR-$RUN", 'Repo regress', 1 << 30]);
ex('INSERT INTO dms_workspaces (id, project_id, department, quota_bytes) VALUES (?,?,?,?)', [$WS, $PID, 'RegressRepo', 1 << 20]);
ex('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,NULL,?,?,0,?)', [$ROOTF, $WS, 'Root', "/$ROOTF/", $UID]);

function mkfolder(string $parentId, string $name, ?string $deletedAgo = null): string
{
    global $WS, $UID;
    $p = q1('SELECT path FROM dms_folders WHERE id = ?', [$parentId]);
    $dep = (int) q1('SELECT depth FROM dms_folders WHERE id = ?', [$parentId]) + 1;
    $id = dms_uuid4();
    ex('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by, deleted_at) VALUES (?,?,?,?,?,?,?,'
       . ($deletedAgo === null ? 'NULL' : "NOW() - INTERVAL $deletedAgo") . ')', [$id, $WS, $parentId, $name, "$p$id/", $dep, $UID]);
    return $id;
}
/** Document with one stored version; used_bytes counted like an upload. Returns [docId, versionId, storageKey]. */
function mkdoc(string $folderId, string $name, ?string $deletedAgo = null, string $scan = 'clean'): array
{
    global $WS, $UID, $TMP;
    $plain = "$TMP/files/" . bin2hex(random_bytes(6));
    file_put_contents($plain, "regress $name " . bin2hex(random_bytes(8)) . "\n");
    $s = dms_store_file($plain);
    $id = dms_uuid4(); $vid = dms_uuid4();
    ex('INSERT INTO dms_documents (id, workspace_id, folder_id, name, owner_id, status, deleted_at) VALUES (?,?,?,?,?,?,'
       . ($deletedAgo === null ? 'NULL' : "NOW() - INTERVAL $deletedAgo") . ')', [$id, $WS, $folderId, $name, $UID, $scan === 'pending' ? 'scanning' : 'available']);
    addver($id, $vid, 1, $s, $scan);
    if ($scan !== 'pending') ex('UPDATE dms_documents SET current_version_id = ?, size_bytes = ? WHERE id = ?', [$vid, $s[3], $id]);
    return [$id, $vid, $s[0]];
}
function addver(string $docId, string $vid, int $no, array $s, string $scan): void
{
    global $WS, $UID;
    ex('INSERT INTO dms_versions (id, document_id, workspace_id, version_no, storage_key, size_bytes, sha256, mime, ext, wrapped_dek, scan_status, uploaded_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [$vid, $docId, $WS, $no, $s[0], $s[3], $s[2], 'text/plain', 'txt', $s[1], $scan, $UID]);
    ex('UPDATE dms_workspaces SET used_bytes = used_bytes + ? WHERE id = ?', [$s[3], $WS]);
}
$used = static fn(): int => (int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$WS]);
$reserved = static fn(): int => (int) q1('SELECT reserved_bytes FROM dms_workspaces WHERE id = ?', [$WS]);
$docExists = static fn(string $id): bool => q1('SELECT COUNT(*) FROM dms_documents WHERE id = ?', [$id]) == 1;
$blobExists = static fn(string $key): bool => is_file(dms_blob_path($key));

echo "repo regress run $RUN (temp $TMP)\n";

/* ── 11. purge under the lock ── */
$F = mkfolder($ROOTF, 'Contracts');
[$dDel, , $kDel] = mkdoc($F, 'deleted.txt', '1 HOUR');
$u0 = $used();
$freed = dms_purge_document($conn, $dDel);
ok($freed > 0 && !$docExists($dDel) && !$blobExists($kDel) && $used() < $u0, '11a document in the bin is purged (rows, blob, quota)');

[$dLive, , $kLive] = mkdoc($F, 'restored.txt');   // in the bin earlier, restored before the purge reached it
ok(dms_purge_document($conn, $dLive) === 0 && $docExists($dLive) && $blobExists($kLive), '11b restored document is not purged (returns 0)');
ok(dms_purge_document(['id' => $dLive, 'workspace_id' => $WS]) === 0 && $docExists($dLive), '11c legacy array call also refuses a live document');

[$dNew] = mkdoc($F, 'recent.txt', '1 HOUR');
$cut = (string) q1('SELECT NOW() - INTERVAL 1 DAY');
ok(dms_purge_document($conn, $dNew, false, $cut) === 0 && $docExists($dNew), '11d document deleted after the cut-off is not purged');

$FD = mkfolder($ROOTF, 'Binned', '2 HOUR');
[$dIn, , $kIn] = mkdoc($FD, 'inside.txt');
ok(dms_purge_document($conn, $dIn) === 0 && $docExists($dIn), '11e live document in a binned folder is not purged without viaFolder');
ok(dms_purge_document($conn, $dIn, true) > 0 && !$docExists($dIn) && !$blobExists($kIn), '11f viaFolder purges it while the folder is in the bin');
ok(dms_purge_document($conn, $dLive, true) === 0 && $docExists($dLive), '11g viaFolder refuses a document whose folder chain is live');

$FR = mkfolder($ROOTF, 'RestoredFolder');
[$dFR] = mkdoc($FR, 'keep.txt');
ok(dms_purge_folder($conn, $FR) === -1 && $docExists($dFR) && q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$FR]) == 1,
   '11h folder no longer in the bin: dms_purge_folder returns -1 and changes nothing');
ok(dms_purge_folder($conn, $FD, $cut) === -1 && q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$FD]) == 1,
   '11i folder deleted after the cut-off: -1');

$FT = mkfolder($ROOTF, 'Tree', '3 HOUR');
$FT2 = mkfolder($FT, 'Sub');
[$t1, , $kt1] = mkdoc($FT, 'a.txt');
[$t2, , $kt2] = mkdoc($FT2, 'b.txt', '4 HOUR');
$u0 = $used();
$n = dms_purge_folder($conn, $FT);
$stats = dms_purge_last_stats();
ok($n === 2 && $stats['folders'] === 2 && !$docExists($t1) && !$docExists($t2) && !$blobExists($kt1) && !$blobExists($kt2)
   && q1('SELECT COUNT(*) FROM dms_folders WHERE id IN (?,?)', [$FT, $FT2]) == 0 && $used() === $u0 - $stats['freed'] && $stats['freed'] > 0,
   '11j folder tree purged: documents, blobs, folders, quota', ['n' => $n, 'stats' => $stats]);
ok(dms_purge_folder($conn, $FT) === 0, '11k purging a folder that is already gone returns 0');

// CLI race, folder: the folder is expired when the run takes its snapshot, then restored while the run waits for the lock
$FX = mkfolder($ROOTF, 'RaceFolder', '40 DAY');
[$dFX, , $kFX] = mkdoc($FX, 'race.txt');
$FY = mkfolder($ROOTF, 'PlainExpired', '35 DAY');
[$dFY, , $kFY] = mkdoc($FY, 'gone.txt');
$db2->begin_transaction();
$db2->query("SELECT id FROM dms_folders WHERE id = '" . $db2->real_escape_string($FX) . "' FOR UPDATE");
$h = cli('purge.php', ['--workspace=' . $WS, '--days=30'], [], true);
$blocked = wait_lock_wait();
$db2->query("UPDATE dms_folders SET deleted_at = NULL, deleted_by = NULL WHERE id = '" . $db2->real_escape_string($FX) . "'");
$db2->commit();
$r = cli_wait($h);
ok($blocked, '11l purge CLI waited on the folder lock', $r['out'] . $r['err']);
ok($r['code'] === 0 && $docExists($dFX) && $blobExists($kFX) && q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$FX]) == 1
   && str_contains($r['out'], "skipped folder $FX"), '11m CLI skips a folder restored during the run', $r['out'] . $r['err']);
ok(!$docExists($dFY) && !$blobExists($kFY) && q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$FY]) == 0, '11n CLI still purges the other expired folder', $r['out'] . $r['err']);

// CLI race, document
[$dX, , $kX] = mkdoc($F, 'race-doc.txt', '40 DAY');
[$dY, , $kY] = mkdoc($F, 'old-doc.txt', '41 DAY');
$db2->begin_transaction();
$db2->query("SELECT id FROM dms_documents WHERE id = '" . $db2->real_escape_string($dX) . "' FOR UPDATE");
$h = cli('purge.php', ['--workspace=' . $WS, '--days=30'], [], true);
$blocked = wait_lock_wait();
$db2->query("UPDATE dms_documents SET deleted_at = NULL, deleted_by = NULL WHERE id = '" . $db2->real_escape_string($dX) . "'");
$db2->commit();
$r = cli_wait($h);
ok($blocked && $r['code'] === 0 && $docExists($dX) && $blobExists($kX) && str_contains($r['out'], "skipped document $dX"),
   '11o CLI skips a document restored during the run', $r['out'] . $r['err']);
ok(!$docExists($dY) && !$blobExists($kY), '11p CLI purges the other expired document', $r['out'] . $r['err']);

// dry-run changes nothing
[$dZ, , $kZ] = mkdoc($F, 'dry.txt', '50 DAY');
$r = cli('purge.php', ['--workspace=' . $WS, '--days=30', '--dry-run']);
ok($r['code'] === 0 && $docExists($dZ) && $blobExists($kZ) && str_contains($r['out'], '[dry-run]'), '11q --dry-run changes nothing', $r['out'] . $r['err']);
ex('UPDATE dms_documents SET deleted_at = NULL WHERE id = ?', [$dZ]);

/* ── 12. rescan: a newer version arriving during the run is never replaced ── */
[$rd, $rv1] = mkdoc($F, 'scanme.txt', null, 'pending');
$plain = "$TMP/files/v2";
file_put_contents($plain, "second version\n");
$s2 = dms_store_file($plain);
$rv2 = dms_uuid4();
$db2->begin_transaction();
$db2->query("SELECT id FROM dms_documents WHERE id = '" . $db2->real_escape_string($rd) . "' FOR UPDATE");   // the upload holds the lock
$h = cli('rescan.php', ['--workspace=' . $WS], [], true);
$blocked = wait_lock_wait();
// the upload adds v2 (clean) and makes it current, then commits
$st = $db2->prepare('INSERT INTO dms_versions (id, document_id, workspace_id, version_no, storage_key, size_bytes, sha256, mime, ext, wrapped_dek, scan_status, uploaded_by)
                     VALUES (?,?,?,2,?,?,?,?,?,?,?,?)');
$mime = 'text/plain'; $ext = 'txt'; $clean = 'clean';
$st->bind_param('ssssisssssi', $rv2, $rd, $WS, $s2[0], $s2[3], $s2[2], $mime, $ext, $s2[1], $clean, $UID);
$st->execute();
$st = $db2->prepare("UPDATE dms_documents SET current_version_id = ?, size_bytes = ?, status = 'available' WHERE id = ?");
$st->bind_param('sis', $rv2, $s2[3], $rd);
$st->execute();
$db2->commit();
$r = cli_wait($h);
$cur = q1('SELECT current_version_id FROM dms_documents WHERE id = ?', [$rd]);
ok($blocked, '12a rescan waited on the document lock', $r['out'] . $r['err']);
ok($cur === $rv2 && q1('SELECT scan_status FROM dms_versions WHERE id = ?', [$rv1]) === 'not_scanned',
   '12b rescan resolved v1 but kept v2 as the current version', ['cur' => $cur, 'out' => $r['out'], 'err' => $r['err']]);
ok(str_contains($r['err'], 'newer version'), '12c the skip is reported', $r['err']);
ok((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'av_rescan' AND object_id = ? AND detail LIKE '%newer version exists%'", [$rd]) === 1,
   '12d the skip is in the audit log');
// the plain case still works
[$rd2, $rv3] = mkdoc($F, 'scanme2.txt', null, 'pending');
$r = cli('rescan.php', ['--workspace=' . $WS]);
ok($r['code'] === 0 && q1('SELECT current_version_id FROM dms_documents WHERE id = ?', [$rd2]) === $rv3
   && q1('SELECT status FROM dms_documents WHERE id = ?', [$rd2]) === 'available', '12e pending latest version becomes current', $r['out'] . $r['err']);

/* ── 13. quota reservations ── */
ex('UPDATE dms_workspaces SET reserved_bytes = 0 WHERE id = ?', [$WS]);
$rows = static fn(): int => (int) q1('SELECT COUNT(*) FROM dms_quota_reservations WHERE workspace_id = ?', [$WS]);
ok(dms_quota_reserve($WS, 1000) && $reserved() === 1000 && $rows() === 1, '13a reserve writes a row and the counter');
dms_quota_release($WS, 1000);
ok($reserved() === 0 && $rows() === 0, '13b release removes both');
$u0 = $used();
dms_quota_reserve($WS, 700);
dms_quota_commit($WS, 700);
ok($reserved() === 0 && $rows() === 0 && $used() === $u0 + 700, '13c commit turns it into used space');
ok(!dms_quota_reserve($WS, 1 << 21) && $rows() === 0, '13d refused reservation leaves no row');
dms_quota_reserve($WS, 500);
ex('UPDATE dms_quota_reservations SET created_at = NOW() - INTERVAL 3 HOUR WHERE workspace_id = ?', [$WS]);
ok(dms_quota_reap($conn, 7200, $WS) === 1 && $reserved() === 0 && $rows() === 0, '13e reap removes a stale row and its bytes');
dms_quota_release($WS, 500);   // the killed worker's late release must not subtract again
dms_quota_reserve($WS, 300);
ok($reserved() === 300, '13f release after reap does not subtract twice');
dms_quota_release($WS, 300);
dms_quota_reserve($WS, 200);
ok(dms_quota_reap($conn, 7200, $WS) === 0 && $reserved() === 200, '13g reap leaves fresh reservations alone');
dms_quota_release($WS, 200);
// CLI reap (dry-run then real)
ex('INSERT INTO dms_quota_reservations (workspace_id, bytes, created_at) VALUES (?, 900, NOW() - INTERVAL 5 HOUR)', [$WS]);
ex('UPDATE dms_workspaces SET reserved_bytes = reserved_bytes + 900 WHERE id = ?', [$WS]);
$r = cli('purge.php', ['--workspace=' . $WS, '--dry-run']);
ok($r['code'] === 0 && $reserved() === 900 && $rows() === 1 && str_contains($r['out'], 'Would reap 1'), '13h purge --dry-run only reports stale reservations', $r['out'] . $r['err']);
$r = cli('purge.php', ['--workspace=' . $WS]);
ok($r['code'] === 0 && $reserved() === 0 && $rows() === 0, '13i purge reaps stale reservations', $r['out'] . $r['err']);
$r = cli('purge.php', ['--workspace=' . $WS, '--reap-age=60']);
ok($r['code'] === 2, '13j reap age below 2 hours is refused');
// reconcile alone is a report: an expired bin item and a stale reservation must survive it
[$dRc, , $kRc] = mkdoc($F, 'reconcile-only.txt', '60 DAY');
ex('INSERT INTO dms_quota_reservations (workspace_id, bytes, created_at) VALUES (?, 77, NOW() - INTERVAL 5 HOUR)', [$WS]);
// reconcile
$truth = (int) q1('SELECT COALESCE(SUM(v.size_bytes),0) FROM dms_versions v JOIN dms_documents d ON d.id = v.document_id WHERE d.workspace_id = ?', [$WS]);
ex('UPDATE dms_workspaces SET used_bytes = 999999, reserved_bytes = 4242 WHERE id = ?', [$WS]);
$r = cli('purge.php', ['--workspace=' . $WS, '--reconcile']);
ok($r['code'] === 0 && $used() === 999999 && str_contains($r['out'], "used 999999 -> $truth") && str_contains($r['out'], 'not applied'),
   '13k --reconcile prints the difference and changes nothing', $r['out'] . $r['err']);
ok($docExists($dRc) && $blobExists($kRc) && $rows() === 1 && str_contains($r['out'], '[dry-run]') && !str_contains($r['out'], 'Reaped'),
   '13k2 --reconcile alone does not purge or reap', $r['out'] . $r['err']);
ex('UPDATE dms_documents SET deleted_at = NULL WHERE id = ?', [$dRc]);
ex('DELETE FROM dms_quota_reservations WHERE workspace_id = ? AND bytes = 77', [$WS]);
$r = cli('purge.php', ['--workspace=' . $WS, '--reconcile', '--apply']);
ok($r['code'] === 0 && $used() === $truth && $reserved() === 0, '13l --reconcile --apply fixes the counters', $r['out'] . $r['err']);

/* ── 14. setup.php master key handling ── */
$sd = "$TMP/setup";
$senv = ['DMS_STORAGE_DIR' => "$sd/storage", 'DMS_KEY_FILE' => "$sd/keys/master.key", 'DMS_MASTER_KEY' => ''];
mkdir("$sd/storage", 0755, true);
$legacyKey = base64_encode(random_bytes(32)) . "\n";
file_put_contents("$sd/storage/master.key", $legacyKey);
$r = cli('setup.php', ['--keys-only'], $senv);
clearstatcache();
ok($r['code'] === 0 && !is_file("$sd/storage/master.key") && @file_get_contents("$sd/keys/master.key") === $legacyKey
   && (fileperms("$sd/keys/master.key") & 0777) === 0600 && (fileperms("$sd/keys") & 0777) === 0700,
   '14a legacy key is moved, not replaced (0600 file, 0700 folder)', $r['out'] . $r['err']);
chmod("$sd/keys", 0755);
$r = cli('setup.php', ['--keys-only'], $senv);
clearstatcache();
ok($r['code'] === 0 && (fileperms("$sd/keys") & 0777) === 0700 && file_get_contents("$sd/keys/master.key") === $legacyKey,
   '14b existing key kept and key folder set back to 0700', $r['out'] . $r['err']);
unlink("$sd/keys/master.key");
$keyed = (int) q1('SELECT COUNT(*) FROM dms_versions') + (int) q1('SELECT COUNT(*) FROM dms_audit_log WHERE alg = 2');
$r = cli('setup.php', ['--keys-only'], $senv);
clearstatcache();
if ($keyed > 0) {
    ok($r['code'] === 1 && !is_file("$sd/keys/master.key") && str_contains($r['err'], '--new-key'), '14c no new key while stored data needs the old one', $r['out'] . $r['err']);
} else {
    ok($r['code'] === 0 && is_file("$sd/keys/master.key"), '14c new key created on an empty installation', $r['out'] . $r['err']);
    unlink("$sd/keys/master.key");
}
$r = cli('setup.php', ['--keys-only', '--new-key'], $senv);
clearstatcache();
$k = is_file("$sd/keys/master.key") ? trim((string) file_get_contents("$sd/keys/master.key")) : '';
ok($r['code'] === 0 && strlen((string) base64_decode($k, true)) === 32 && (fileperms("$sd/keys/master.key") & 0777) === 0600,
   '14d --new-key creates a 32-byte key with mode 0600', $r['out'] . $r['err']);

echo $FAILS ? "$FAILS check(s) FAILED\n" : "All checks passed\n";
exit($FAILS ? 1 : 0);

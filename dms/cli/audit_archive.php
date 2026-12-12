<?php
/* Audit log archive: a sealed, self-checking copy of the audit log for offsite storage, and the check for such a copy.
   CLI only; it only reads the audit log and never changes or deletes a row.

     php dms/cli/audit_archive.php --export --from=2026-01-01 --to=2027-01-01 --out=/backup/audit-2026.jsonl.gz
     php dms/cli/audit_archive.php --verify=/backup/audit-2026.jsonl.gz [--against-db]

   Export: every row with from <= ts (UTC) < to, in id order, one JSON object per line (all columns, including
   alg, prev_hash and hash), gzip-compressed. The last line is a manifest: first and last id, row count, the
   prev_hash of the first row and the hash of the last row, the SHA-256 of all row lines, and an HMAC of the
   manifest with the signing key, which the manifest names ("k", 6.19; older copies have none: k1). A copy cannot be edited without the master key, and a missing, changed or
   re-ordered row breaks the chain inside the file.
   Verify: re-computes the chain of every row in the file (HMAC with the audit key, so it needs the same master
   key), the manifest seal and the row digest. --against-db also checks that the database still holds the same
   hashes for those ids (it does until the rows are removed under the retention policy).

   Why rows are not deleted here: the audit table is append-only (database triggers refuse UPDATE and DELETE)
   and CERT-In directions require at least 180 days of logs. At this portal's scale (tens of millions of rows,
   a few GB) keeping them online is fine; when a year's rows must leave the database, the DBA removes them under
   a written change, AFTER this export has been verified and stored offsite, and records the manifest.
   Exit code: 0 = done / copy intact, 1 = copy broken or does not match, 2 = bad arguments or could not run. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/audit_archive';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'storage', 'keys'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$opts = getopt('', ['export', 'from:', 'to:', 'out:', 'verify:', 'against-db', 'help']);
$usage = "Usage: php dms/cli/audit_archive.php --export --from=YYYY-MM-DD --to=YYYY-MM-DD --out=FILE.jsonl.gz\n"
       . "       php dms/cli/audit_archive.php --verify=FILE.jsonl.gz [--against-db]\n";
if (isset($opts['help']) || (!isset($opts['export']) && !isset($opts['verify']))) { echo $usage; exit(isset($opts['help']) ? 0 : 2); }
$bad = static function (string $m) use ($usage) { fwrite(STDERR, "ERROR: $m\n$usage"); exit(2); };

$cols = ['id', 'ts', 'user_id', 'user_role', 'action', 'object_type', 'object_id', 'workspace_id', 'ip', 'user_agent', 'result', 'detail', 'alg', 'key_id', 'prev_hash', 'hash'];
// v1 manifests (no "k") are sealed with the k1 audit key; v2 with the signing key they name
$seal = static fn(array $m): string => isset($m['k'])
    ? hash_hmac('sha256', 'sjvn-dms-audit-archive-v2|' . json_encode($m, JSON_UNESCAPED_SLASHES), dms_sign_key('sjvn-dms-audit-archive-v2', (string) $m['k']))
    : hash_hmac('sha256', 'sjvn-dms-audit-archive-v1|' . json_encode($m, JSON_UNESCAPED_SLASHES), dms_audit_key());

if (isset($opts['export'])) {
    $day = static function (string $k) use ($opts, $bad): string {
        $v = (string) ($opts[$k] ?? '');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
        if (!$d || $d->format('Y-m-d') !== $v) $bad("--$k must be a date like 2026-01-01");
        return $d->format('Y-m-d 00:00:00');
    };
    $from = $day('from');
    $to = $day('to');
    if ($to <= $from) $bad('--to must be after --from');
    $out = (string) ($opts['out'] ?? '');
    if ($out === '' || file_exists($out)) $bad('--out must be a new file');
    $fh = @fopen($out, 'xb');               // claim the name first: never overwrite an existing archive
    if (!$fh) $bad("cannot create $out");
    fclose($fh);
    @chmod($out, 0600);
    $gz = @gzopen($out, 'wb9');
    if (!$gz) $bad("cannot write $out");

    $digest = hash_init('sha256');
    $first = null; $last = null; $n = 0; $firstPrev = null; $lastHash = null;
    $st = $conn->prepare('SELECT ' . implode(', ', $cols) . ' FROM dms_audit_log WHERE ts >= ? AND ts < ? ORDER BY id ASC');
    $st->bind_param('ss', $from, $to);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) {
        $r['ts'] = (new DateTimeImmutable($r['ts']))->format('Y-m-d H:i:s.u');
        $line = json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        gzwrite($gz, $line);
        hash_update($digest, $line);
        if ($first === null) { $first = (int) $r['id']; $firstPrev = $r['prev_hash']; }
        $last = (int) $r['id'];
        $lastHash = $r['hash'];
        $n++;
    }
    $m = ['manifest' => 'sjvn-dms-audit-archive-v2', 'k' => dms_sign_key_id(), 'from_utc' => $from, 'to_utc' => $to, 'rows' => $n, 'first_id' => $first, 'last_id' => $last,
          'first_prev_hash' => $firstPrev, 'last_hash' => $lastHash, 'rows_sha256' => hash_final($digest),
          'exported_at_utc' => gmdate('Y-m-d H:i:s')];
    $m['seal'] = $seal($m);
    gzwrite($gz, json_encode($m, JSON_UNESCAPED_SLASHES) . "\n");
    gzclose($gz);
    echo "Exported $n row(s)" . ($n ? " (ids $first to $last)" : '') . " to $out\n";
    echo "Last hash: " . ($lastHash ?? '-') . "\nKeep the file offsite, and the master key separately. Check it with --verify.\n";
    exit(0);
}

/* ── verify ── */
$file = (string) $opts['verify'];
$gz = @gzopen($file, 'rb');
if (!$gz) $bad("cannot read $file");
$digest = hash_init('sha256');
$prev = null; $n = 0; $firstId = null; $lastId = null; $firstPrev = null; $lastHash = null; $manifest = null; $broken = null; $ids = [];
while (($line = gzgets($gz, 1 << 20)) !== false) {
    if ($manifest !== null) { $broken = 'data after the manifest'; break; }
    $r = json_decode($line, true);
    if (!is_array($r)) { $broken = 'unreadable line ' . ($n + 1); break; }
    if (isset($r['manifest'])) { $manifest = $r; continue; }
    hash_update($digest, $line);
    $n++;
    if ($prev !== null && $r['prev_hash'] !== $prev) { $broken = 'chain broken before id ' . $r['id'] . ' (a row is missing or out of order)'; break; }
    try {
        $ok = in_array((int) $r['alg'], [1, 2, 3], true) && hash_equals(dms_audit_hash((int) $r['alg'], (string) $r['prev_hash'], $r), (string) $r['hash']);
    } catch (RuntimeException $e) {
        $broken = 'row id ' . $r['id'] . ' was signed by key ' . preg_replace('/[^A-Za-z0-9]/', '', (string) ($r['key_id'] ?? '')) . ', which is not in the key folder'; break;
    }
    if (!$ok) { $broken = 'row id ' . $r['id'] . ' was changed'; break; }
    if ($firstId === null) { $firstId = (int) $r['id']; $firstPrev = $r['prev_hash']; }
    $lastId = (int) $r['id'];
    $lastHash = $r['hash'];
    $prev = $r['hash'];
    if (isset($opts['against-db'])) $ids[$lastId] = $lastHash;
}
gzclose($gz);
if ($broken === null && $manifest === null) $broken = 'the manifest (last line) is missing: the file is cut short';
if ($broken === null) {
    $sealGot = (string) ($manifest['seal'] ?? '');
    unset($manifest['seal']);
    try { $sealWant = $seal($manifest); } catch (RuntimeException $e) { $sealWant = ''; }
    if ($sealWant === '' || !hash_equals($sealWant, $sealGot)) $broken = 'the manifest seal does not match (manifest edited, or a different master key)';
    elseif ((int) $manifest['rows'] !== $n || $manifest['first_id'] !== $firstId || $manifest['last_id'] !== $lastId
         || $manifest['first_prev_hash'] !== $firstPrev || $manifest['last_hash'] !== $lastHash) $broken = 'the rows do not match the manifest';
    elseif (!hash_equals((string) $manifest['rows_sha256'], hash_final($digest))) $broken = 'the row digest does not match the manifest';
}
if ($broken === null && $ids) {
    foreach (array_chunk($ids, 1000, true) as $chunk) {
        $in = implode(',', array_map('intval', array_keys($chunk)));
        foreach ($conn->query("SELECT id, hash FROM dms_audit_log WHERE id IN ($in)")->fetch_all() as [$id, $h]) {
            if (!hash_equals($chunk[(int) $id], $h)) { $broken = "row id $id differs from the database"; break 2; }
            unset($chunk[(int) $id]);
        }
        if ($chunk && $broken === null) { $broken = count($chunk) . ' row(s) of the copy are no longer in the database (from id ' . array_key_first($chunk) . ')'; break; }
    }
}
if ($broken !== null) { fwrite(STDERR, "ARCHIVE NOT INTACT: $broken\n"); exit(1); }
echo "Archive intact: $n row(s), ids " . ($firstId ?? '-') . ' to ' . ($lastId ?? '-') . ", {$manifest['from_utc']} to {$manifest['to_utc']} UTC"
   . (isset($opts['against-db']) ? ', matches the database' : '') . ".\n";
exit(0);

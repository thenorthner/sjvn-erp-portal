<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Checks for organisation-scale DMS: chunked resumable upload (C), bulk import CLI (B), CSV workspace setup (W)
 * and the full-text search (S).
 *   php dms/tests/regress_bulk.php
 * Builds its own fixture (users @dms-regress.local, projects DMSB-<run>), uses a temporary storage folder,
 * prints PASS/FAIL, removes its non-audit rows and exits non-zero on failure.
 */
ini_set('memory_limit', '512M');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$TMP = sys_get_temp_dir() . '/dms-regress-bulk-' . bin2hex(random_bytes(4));
foreach (['sess', 'storage/objects', 'files', 'meta', 'src'] as $d) mkdir("$TMP/$d", 0700, true);
$ENV = array_merge(getenv(), ['DMS_STORAGE_DIR' => "$TMP/storage", 'DMS_AV_REQUIRED' => 'false', 'DMS_MAX_UPLOAD_MB' => '500', 'DMS_TWO_PERSON' => 'false']);
$RUN = strtoupper(bin2hex(random_bytes(3)));
$db = new mysqli('localhost', 'root', '', 'sjvn');
$db->set_charset('utf8mb4');

function q(string $sql, array $args = []): mysqli_result|bool
{
    global $db;
    if (!$args) return $db->query($sql);
    $st = $db->prepare($sql);
    $st->bind_param(str_repeat('s', count($args)), ...array_map(static fn($a) => $a === null ? null : (string) $a, $args));
    $st->execute();
    $r = $st->get_result();
    return $r === false ? true : $r;
}
function q1(string $sql, array $args = []) { $r = q($sql, $args); $row = $r instanceof mysqli_result ? $r->fetch_row() : null; return $row ? $row[0] : null; }

$USERS = []; $TOKENS = [];
function api($user, string $action, array $get = [], ?array $post = null, array $files = [], array $opt = []): array
{
    global $ROOT, $TMP, $ENV, $USERS, $TOKENS, $RUN;
    $uid = $user === null ? null : $USERS[$user];
    if ($uid !== null && !isset($TOKENS[$uid])) $TOKENS[$uid] = bin2hex(random_bytes(32));
    $method = $post === null ? 'GET' : 'POST';
    $meta = "$TMP/meta/" . bin2hex(random_bytes(6)) . '.json';
    $req = [
        'api' => $opt['api'] ?? 'dms', 'method' => $method, 'get' => ['action' => $action] + $get, 'post' => $post ?? [],
        'files' => $files, 'user_id' => $uid, 'sid' => 'dmsbulk' . ($uid ?? 'anon') . strtolower($RUN),
        'csrf_session' => $uid !== null ? $TOKENS[$uid] : null, 'csrf_header' => $uid !== null && $method === 'POST' ? $TOKENS[$uid] : null,
        'last_seen' => time(), 'session_dir' => "$TMP/sess", 'meta_file' => $meta, 'error_log' => "$TMP/php-errors.log", 'app_root' => $ROOT,
    ];
    $p = proc_open([PHP_BINARY, "$ROOT/dms/tests/call.php"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT, $ENV);
    fwrite($pipes[0], json_encode($req));
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    $m = is_file($meta) ? json_decode((string) file_get_contents($meta), true) : null;
    @unlink($meta);
    return ['status' => (int) ($m['status'] ?? 0), 'body' => (string) $body, 'json' => json_decode((string) $body, true), 'stderr' => $err];
}
function post($user, string $action, array $data, array $files = []): array { return api($user, $action, [], $data, $files); }
function admin($user, string $action, ?array $data = null): array { return api($user, $action, [], $data, [], ['api' => 'admin']); }
function chunk($user, string $id, int $offset, string $bytes): array
{
    global $TMP;
    $path = "$TMP/files/" . bin2hex(random_bytes(8));
    file_put_contents($path, $bytes);
    return post($user, 'upload_chunk', ['upload_id' => $id, 'offset' => (string) $offset],
                ['chunk' => ['name' => 'chunk', 'type' => 'application/octet-stream', 'tmp_name' => $path, 'error' => 0, 'size' => strlen($bytes)]]);
}
function cli(string $script, array $args): array
{
    global $ROOT, $ENV;
    $p = proc_open(array_merge([PHP_BINARY, "$ROOT/dms/cli/$script"], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT, $ENV);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return ['code' => proc_close($p), 'out' => $out];
}
function pdf(string $marker): string { return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% $marker\n" . str_repeat("% pad\n", 10) . "%%EOF\n"; }

$FAILS = 0; $PASSES = 0;
function check(bool $cond, string $msg, $detail = null): bool
{
    global $FAILS, $PASSES;
    if ($cond) { $PASSES++; echo "PASS  $msg\n"; return true; }
    $FAILS++;
    if (is_array($detail) && isset($detail['status'], $detail['body'])) $detail = 'HTTP ' . $detail['status'] . ' ' . mb_substr($detail['body'], 0, 300);
    elseif (is_array($detail) && isset($detail['out'])) $detail = 'exit ' . $detail['code'] . ' ' . mb_substr($detail['out'], -600);
    elseif ($detail !== null && !is_string($detail)) $detail = json_encode($detail);
    echo "FAIL  $msg" . ($detail ? "  [got: $detail]" : '') . "\n";
    return false;
}

$PCODE = "DMSB-$RUN";
function cleanup(): void
{
    global $TMP, $PCODE, $RUN;
    try {
        foreach (array_column(q('SELECT id FROM dms_projects WHERE code LIKE ?', ["%$RUN%"])->fetch_all(), 0) as $pid) {
            foreach (array_column(q('SELECT id FROM dms_workspaces WHERE project_id = ?', [$pid])->fetch_all(), 0) as $ws) {
                q('DELETE FROM dms_upload_sessions WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_import_runs WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_doc_text WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_documents WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_acl WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_folders WHERE workspace_id = ? ORDER BY depth DESC', [$ws]);
                q('DELETE FROM dms_role_assignments WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_quota_reservations WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_workspaces WHERE id = ?', [$ws]);
            }
            q('DELETE FROM dms_role_assignments WHERE project_id = ?', [$pid]);
            q('DELETE FROM dms_projects WHERE id = ?', [$pid]);
        }
        q('DELETE FROM dms_retention_rules WHERE doc_type LIKE ?', ["%$RUN"]);
        $uids = array_map('intval', array_column(q("SELECT id FROM users WHERE email LIKE ?", ["%.$RUN@dms-regress.local"])->fetch_all(), 0));
        if ($uids) {
            $in = implode(',', $uids);
            q("DELETE FROM dms_upload_sessions WHERE user_id IN ($in)");
            q("DELETE FROM dms_role_assignments WHERE user_id IN ($in)");
            q("DELETE FROM dms_notifications WHERE user_id IN ($in)");
            q("DELETE FROM users WHERE id IN ($in)");
        }
    } catch (Throwable $e) {
        echo "cleanup error: " . $e->getMessage() . "\n";
    }
    if (is_dir($TMP)) exec('rm -rf ' . escapeshellarg($TMP));
}

try {
    /* ── fixture ── */
    $mk = static function (string $k, string $role, array $extra = []) use (&$USERS, $RUN, $db): int {
        q('INSERT INTO users (name, employee_id, email, password, department, role) VALUES (?,?,?,?,?,?)',
          ["Bulk $RUN $k", "DMSB$RUN" . $k, "$k.$RUN@dms-regress.local", password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'Test', $role]);
        $id = (int) $db->insert_id;
        foreach ($extra as $col => $v) q("UPDATE users SET $col = ? WHERE id = ?", [$v, $id]);
        return $USERS[$k] = $id;
    };
    $old = date('Y-m-d H:i:s', time() - 30 * 86400);
    $mk('sa', 'admin', ['created_at' => $old]);
    $mk('da', 'user'); $mk('con', 'user'); $mk('view', 'user'); $mk('hr', 'user'); $mk('off', 'user', ['status' => 'inactive']);
    $email = static fn(string $k): string => "$k.$RUN@dms-regress.local";

    $r = admin('sa', 'create_project', ['code' => $PCODE, 'name' => "Bulk $RUN", 'quota_gb' => '1']);
    if (!check($r['status'] === 200, 'fixture: create project', $r)) throw new RuntimeException('fixture');
    $P = $r['json']['id'];
    $r = admin('sa', 'create_workspace', ['project_id' => $P, 'department' => 'Finance', 'quota_gb' => '0.25']);
    if (!check($r['status'] === 200, 'fixture: create Finance', $r)) throw new RuntimeException('fixture');
    $W = $r['json']['id'];
    $r = admin('sa', 'create_workspace', ['project_id' => $P, 'department' => 'HR', 'quota_gb' => '0.25']);
    $WH = $r['json']['id'];
    $ROOTF = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL', [$W]);
    $ROOTH = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL', [$WH]);
    $assign = static function (string $k, string $role, string $ws) use ($USERS, $P): void {
        q('INSERT INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key) VALUES (?,?,?,?,?)', [$USERS[$k], $role, $P, $ws, "$P:$ws"]);
    };
    $assign('da', 'dept_admin', $W);
    $assign('con', 'contributor', $W);
    $assign('view', 'viewer', $W);
    $assign('hr', 'dept_admin', $WH);

    /* ── C. chunked, resumable upload ── */
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'x.exe', 'size' => '100']);
    check($r['status'] === 422, 'C1 upload_start refuses a type outside the allowlist', $r);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'big.pdf', 'size' => (string) (501 * 1024 * 1024)]);
    check($r['status'] === 422, 'C2 upload_start refuses more than 500 MB', $r);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'q.pdf', 'size' => (string) (300 * 1024 * 1024)]);
    check($r['status'] === 413 && !empty($r['json']['quota']), 'C3 upload_start refuses more than the free quota', $r);
    $r = post('view', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'v.pdf', 'size' => '100']);
    check($r['status'] === 404, 'C4 a Viewer cannot start an upload (404)', $r);
    $r = post('hr', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'h.pdf', 'size' => '100']);
    check($r['status'] === 404, 'C5 another department cannot start an upload into Finance (404)', $r);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => '', 'size' => '100']);
    check($r['status'] === 422, 'C6 empty name refused', $r);

    $body = pdf('chunked ' . str_repeat('turbine maintenance ', 2000));
    $size = strlen($body);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'Turbine AMC report.pdf', 'size' => (string) $size, 'title' => 'Turbine AMC 2026', 'classification' => 'confidential']);
    check($r['status'] === 200 && dms_uuid_ok($r['json']['upload_id'] ?? '') && ($r['json']['chunk_size'] ?? 0) >= 262144, 'C7 upload_start returns an id and a chunk size', $r);
    $UP = $r['json']['upload_id'] ?? '';
    $part = "$TMP/storage/uploads/$UP.part";
    check(is_file($part) && (fileperms($part) & 0077) === 0, 'C8 the part file is private (0600) in the storage folder');
    $third = intdiv($size, 3);
    $r = chunk('con', $UP, 100, substr($body, 0, 10));
    check($r['status'] === 409 && ($r['json']['received'] ?? -1) === 0, 'C9 a chunk at the wrong offset gets 409 with the offset the server has', $r);
    $r = chunk('con', $UP, 0, substr($body, 0, $third));
    check($r['status'] === 200 && $r['json']['received'] === $third, 'C10 first chunk stored', $r);
    $r = chunk('con', $UP, 0, substr($body, 0, $third));
    check($r['status'] === 409 && $r['json']['received'] === $third, 'C11 a repeated chunk (retry) is not appended twice', $r);
    $r = post('con', 'upload_status', ['upload_id' => $UP]);
    check($r['status'] === 200 && $r['json']['received'] === $third && $r['json']['size'] === $size, 'C12 upload_status reports what arrived (resume point)', $r);
    $r = post('da', 'upload_status', ['upload_id' => $UP]);
    check($r['status'] === 404, 'C13 someone else (even the Dept Admin) cannot see the upload', $r);
    $r = chunk('da', $UP, $third, substr($body, $third, 10));
    check($r['status'] === 404, 'C14 someone else cannot add bytes to it', $r);
    $r = post('con', 'upload_finish', ['upload_id' => $UP]);
    check($r['status'] === 409, 'C15 finish before all bytes arrived is refused', $r);
    $r = chunk('con', $UP, $third, substr($body, $third) . 'EXTRA');
    check($r['status'] === 422, 'C16 more bytes than the declared size are refused', $r);
    $r = chunk('con', $UP, $third, substr($body, $third, $third));
    $r = chunk('con', $UP, 2 * $third, substr($body, 2 * $third));
    check($r['status'] === 200 && $r['json']['received'] === $size, 'C17 remaining chunks stored', $r);
    $r = post('con', 'upload_finish', ['upload_id' => $UP]);
    check($r['status'] === 200 && ($r['json']['version'] ?? 0) === 1, 'C18 finish stores the document', $r);
    $DOC = $r['json']['document_id'] ?? '';
    check(!is_file($part), 'C19 the part file is removed after finish');
    check((int) q1('SELECT COUNT(*) FROM dms_upload_sessions WHERE id = ?', [$UP]) === 0, 'C20 the upload row is removed');
    $d = q('SELECT title, classification, owner_id, size_bytes FROM dms_documents WHERE id = ?', [$DOC])->fetch_assoc();
    check($d && $d['title'] === 'Turbine AMC 2026' && $d['classification'] === 'confidential' && (int) $d['owner_id'] === $USERS['con'] && (int) $d['size_bytes'] === $size, 'C21 title, classification, owner and size kept', $d);
    $r = api('con', 'download', ['id' => $DOC]);
    check($r['status'] === 200 && hash('sha256', $r['body']) === hash('sha256', $body), 'C22 the stored file decrypts to exactly the uploaded bytes', ['status' => $r['status'], 'body' => strlen($r['body']) . ' bytes']);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'upload' AND object_id = ? AND detail LIKE '%chunked%'", [$DOC]) === 1, 'C23 audit row for the chunked upload');
    $r = post('con', 'upload_finish', ['upload_id' => $UP]);
    check($r['status'] === 404, 'C24 finishing twice gives 404', $r);

    // the content is checked at finish: a .pdf that is not a PDF is refused and nothing is stored
    $bad = str_repeat('not a pdf ', 50);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'fake.pdf', 'size' => (string) strlen($bad)]);
    $U2 = $r['json']['upload_id'];
    chunk('con', $U2, 0, $bad);
    $r = post('con', 'upload_finish', ['upload_id' => $U2]);
    check($r['status'] === 422, 'C25 content validation runs at finish (fake PDF refused)', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND name = 'fake.pdf'", [$W]) === 0 && !is_file("$TMP/storage/uploads/$U2.part"), 'C26 nothing stored, part removed');

    // permission revoked while uploading: finish is refused and the bytes are gone
    $b3 = pdf('revoked');
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'revoked.pdf', 'size' => (string) strlen($b3)]);
    $U3 = $r['json']['upload_id'];
    chunk('con', $U3, 0, $b3);
    q("DELETE FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ?", [$USERS['con'], $W]);
    $r = post('con', 'upload_finish', ['upload_id' => $U3]);
    check($r['status'] === 404, 'C27 finish after the role was removed is refused (404)', $r);
    check(!is_file("$TMP/storage/uploads/$U3.part") && (int) q1("SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND name = 'revoked.pdf'", [$W]) === 0, 'C28 nothing stored and the part file removed');
    $assign('con', 'contributor', $W);

    // abort, conflict, open-upload limit, expiry
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'abort.pdf', 'size' => '1000']);
    $U4 = $r['json']['upload_id'];
    $r = post('con', 'upload_abort', ['upload_id' => $U4]);
    check($r['status'] === 200 && !is_file("$TMP/storage/uploads/$U4.part") && (int) q1('SELECT COUNT(*) FROM dms_upload_sessions WHERE id = ?', [$U4]) === 0, 'C29 abort removes the row and the bytes', $r);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'turbine amc report.PDF', 'size' => '1000']);
    check($r['status'] === 409 && ($r['json']['document_id'] ?? '') === $DOC, 'C30 a name already in the folder gets 409 conflict with the document id', $r);
    $ids = [];
    for ($i = 0; $i < 6; $i++) $ids[] = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => "open$i.pdf", 'size' => '1000'])['json']['upload_id'] ?? null;
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'open7.pdf', 'size' => '1000']);
    check($r['status'] === 429, 'C31 at most 6 uploads in progress per person', $r);
    q('UPDATE dms_upload_sessions SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE user_id = ?', [$USERS['con']]);
    $r = post('con', 'upload_status', ['upload_id' => $ids[0]]);
    check($r['status'] === 404, 'C32 an expired upload is gone', $r);
    $r = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'after.pdf', 'size' => '1000']);
    check($r['status'] === 200 && (int) q1('SELECT COUNT(*) FROM dms_upload_sessions WHERE user_id = ?', [$USERS['con']]) === 1, 'C33 the next start reaps expired uploads (rows and files)', $r);
    check(!is_file("$TMP/storage/uploads/{$ids[0]}.part"), 'C34 expired part files removed');
    // new version through chunks
    $b5 = pdf('version two');
    $r = post('con', 'upload_start', ['document_id' => $DOC, 'name' => 'Turbine AMC report.pdf', 'size' => (string) strlen($b5)]);
    $U5 = $r['json']['upload_id'] ?? '';
    chunk('con', $U5, 0, $b5);
    $r = post('con', 'upload_finish', ['upload_id' => $U5]);
    check($r['status'] === 200 && $r['json']['version'] === 2 && $r['json']['document_id'] === $DOC, 'C35 a chunked upload can be a new version', $r);
    $r = post('con', 'upload_start', ['document_id' => $DOC, 'name' => 'x.docx', 'size' => '100']);
    check($r['status'] === 422, 'C36 a new version must keep the file type', $r);
    $r = post('con', 'upload_chunk', ['upload_id' => 'not-a-uuid', 'offset' => '0']);
    check($r['status'] === 404, 'C37 a malformed upload id is 404', $r);

    /* ── B. bulk import CLI ── */
    $S = "$TMP/src";
    mkdir("$S/Contracts/2019", 0700, true);
    mkdir("$S/Drawings", 0700, true);
    mkdir("$S/a/b/c/d/e/f/g/h/i", 0700, true);
    file_put_contents("$S/Contracts/2019/Turbine supply contract.pdf", pdf('contract 2019'));
    file_put_contents("$S/Contracts/2019/notes.txt", "Kickoff meeting notes\nGenerator overhaul schedule\n");
    file_put_contents("$S/Contracts/rates.csv", "item,rate\nbolt,4\n");
    file_put_contents("$S/Drawings/Penstock: rev?.pdf", pdf('penstock'));
    file_put_contents("$S/Drawings/setup.exe", "MZ\x90\x00binary");
    file_put_contents("$S/Drawings/empty.pdf", '');
    file_put_contents("$S/Drawings/fake.pdf", 'this is not a pdf');
    file_put_contents("$S/.DS_Store", 'junk');
    file_put_contents("$S/Contracts/~\$lock.docx", 'lock');
    file_put_contents("$S/a/b/c/d/e/f/g/h/i/deep.pdf", pdf('deep'));
    symlink("$S/Contracts/rates.csv", "$S/link.csv");
    $rep = "$TMP/rep-dry.csv";
    $r = cli('import.php', ["--source=$S", "--project=$PCODE", '--department=Finance', '--owner=' . $email('da'), '--into=Legacy', '--dry-run', "--report=$rep"]);
    $docs0 = (int) q1('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ?', [$W]);
    $fold0 = (int) q1('SELECT COUNT(*) FROM dms_folders WHERE workspace_id = ?', [$W]);
    check(str_contains($r['out'], 'would import 4 file(s)'), 'B1 dry run counts the importable files', $r);
    check($docs0 === (int) q1('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ?', [$W]) && (int) q1("SELECT COUNT(*) FROM dms_folders WHERE workspace_id = ? AND name = 'Legacy'", [$W]) === 0, 'B2 dry run writes nothing');
    check(is_file($rep) && str_contains((string) file_get_contents($rep), 'setup.exe'), 'B3 dry run writes the report');

    $rep = "$TMP/rep-1.csv";
    $r = cli('import.php', ["--source=$S", "--project=$PCODE", '--department=Finance', '--owner=' . $email('da'), '--into=Legacy', "--report=$rep"]);
    check($r['code'] === 1 && str_contains($r['out'], 'Imported 4 file(s)'), 'B4 real run imports the 4 valid files (exit 1: some skipped)', $r);
    $csv = (string) file_get_contents($rep);
    $legacy = q1("SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id = ? AND name = 'Legacy'", [$W, $ROOTF]);
    $c19 = q1("SELECT f2.id FROM dms_folders f1 JOIN dms_folders f2 ON f2.parent_id = f1.id WHERE f1.parent_id = ? AND f1.name = 'Contracts' AND f2.name = '2019'", [$legacy]);
    check($legacy && $c19, 'B5 the folder structure is recreated under --into');
    $contract = q("SELECT * FROM dms_documents WHERE folder_id = ? AND name = 'Turbine supply contract.pdf'", [$c19])->fetch_assoc();
    check($contract && (int) $contract['owner_id'] === $USERS['da'] && $contract['status'] === 'available', 'B6 documents owned by --owner and available', $contract);
    check((int) q1("SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND name = 'Penstock_ rev_.pdf'", [$W]) === 1 && str_contains($csv, 'renamed from'), 'B7 a name with refused characters is cleaned and reported');
    check(str_contains($csv, 'skipped,Drawings/setup.exe') && str_contains($csv, 'type .exe is not allowed'), 'B8 a refused type is skipped and reported');
    check(str_contains($csv, 'Drawings/empty.pdf') && str_contains($csv, 'empty file'), 'B9 an empty file is skipped');
    check((bool) preg_match('~^skipped,Drawings/fake\.pdf,.*does not match~m', $csv), 'B10 content validation runs (fake PDF skipped)');
    check(str_contains($csv, 'deep.pdf') && str_contains($csv, 'deeper than'), 'B11 folders deeper than the limit are skipped');
    check(str_contains($csv, 'link.csv') && str_contains($csv, 'symbolic link'), 'B12 symbolic links are not followed');
    check(!str_contains($csv, 'DS_Store') && !str_contains($csv, '~$lock'), 'B13 hidden and Office lock files are ignored');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'upload' AND result = 'success' AND workspace_id = ? AND user_id = ? AND detail LIKE '%bulk import%'", [$W, $USERS['da']]) === 4, 'B14 one audit row per imported file, in the owner\'s name');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action IN ('bulk_import_start','bulk_import_end') AND workspace_id = ?", [$W]) === 2, 'B15 start and end of the run are audited');
    check((int) q1('SELECT imported FROM dms_import_runs WHERE workspace_id = ? ORDER BY started_at DESC LIMIT 1', [$W]) === 4, 'B16 the run is recorded');
    $used = (int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$W]);
    check((int) q1('SELECT reserved_bytes FROM dms_workspaces WHERE id = ?', [$W]) === 0, 'B17 no quota reservation left behind');

    $r = cli('import.php', ["--source=$S", "--project=$PCODE", '--department=Finance', '--owner=' . $email('da'), '--into=Legacy', "--report=$TMP/rep-2.csv"]);
    check(str_contains($r['out'], 'Imported 0 file(s)') && str_contains($r['out'], '4 were already there'), 'B18 running it again imports nothing (resume)', $r);
    check((int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$W]) === $used, 'B19 and uses no more space');

    file_put_contents("$S/Contracts/2019/notes.txt", "Kickoff meeting notes, revised\n");
    $r = cli('import.php', ["--source=$S", "--project=$PCODE", '--department=Finance', '--owner=' . $email('da'), '--into=Legacy', "--report=$TMP/rep-3.csv"]);
    check(str_contains((string) file_get_contents("$TMP/rep-3.csv"), 'different file with this name'), 'B20 a changed file with the same name is skipped and reported', $r);
    $r = cli('import.php', ["--source=$S", "--project=$PCODE", '--department=Finance', '--owner=' . $email('da'), '--into=Legacy', '--on-conflict=version', "--report=$TMP/rep-4.csv"]);
    check((int) q1("SELECT MAX(v.version_no) FROM dms_versions v JOIN dms_documents d ON d.id = v.document_id WHERE d.workspace_id = ? AND d.name = 'notes.txt'", [$W]) === 2, 'B21 --on-conflict=version stores it as version 2', $r);

    $r = cli('import.php', ["--source=$S", "--workspace=$W", '--owner=' . $email('off'), "--report=$TMP/rep-5.csv"]);
    check($r['code'] === 2 && str_contains($r['out'], 'active portal user'), 'B22 an inactive owner is refused', $r);
    $r = cli('import.php', ["--source=$TMP/storage", "--workspace=$W", '--owner=' . $email('da'), "--report=$TMP/rep-6.csv"]);
    check($r['code'] === 2, 'B23 importing from inside the DMS storage folder is refused', $r);
    $r = cli('import.php', ["--source=$S", "--project=$PCODE", '--department=Nope', '--owner=' . $email('da'), "--report=$TMP/rep-7.csv"]);
    check($r['code'] === 2 && str_contains($r['out'], 'no department'), 'B24 an unknown department is refused', $r);

    // quota runs out: the run stops, says so, and leaves no reservation
    q('UPDATE dms_workspaces SET quota_bytes = used_bytes + 100 WHERE id = ?', [$WH]);
    $r = cli('import.php', ["--source=$S/Contracts", "--workspace=$WH", '--owner=' . $email('hr'), "--report=$TMP/rep-8.csv"]);
    check($r['code'] === 1 && str_contains($r['out'], 'STOPPED') && str_contains($r['out'], 'quota'), 'B25 the run stops when the quota is full', $r);
    check((int) q1('SELECT reserved_bytes FROM dms_workspaces WHERE id = ?', [$WH]) === 0 && (int) q1('SELECT used_bytes <= quota_bytes FROM dms_workspaces WHERE id = ?', [$WH]) === 1, 'B26 quota never exceeded, nothing left reserved');
    q('UPDATE dms_workspaces SET quota_bytes = 268435456 WHERE id = ?', [$WH]);

    /* ── S. search ── */
    $r = api('con', 'search', ['q' => 'turbine']);
    $names = array_column($r['json']['results'] ?? $r['json'] ?? [], 'name');
    check(in_array('Turbine AMC report.pdf', $names, true) && in_array('Turbine supply contract.pdf', $names, true), 'S1 full-text search finds documents by word', $r);
    $r = api('con', 'search', ['q' => 'turb contract']);
    $names = array_column($r['json']['results'] ?? $r['json'] ?? [], 'name');
    check($names === ['Turbine supply contract.pdf'], 'S2 every word must match, as a prefix', $r);
    $r = api('con', 'search', ['q' => 'urbin']);
    $names = array_column($r['json']['results'] ?? $r['json'] ?? [], 'name');
    check(in_array('Turbine supply contract.pdf', $names, true), 'S3 part of a word still found (substring fallback)', $r);
    $r = api('hr', 'search', ['q' => 'turbine']);
    $wss = array_unique(array_column($r['json']['results'] ?? [], 'workspace_id'));
    check($r['status'] === 200 && !in_array($W, $wss, true), 'S4 another department never sees Finance documents in search', $r);
    $r = api('sa', 'search', ['q' => 'turbine']);
    $names = array_column($r['json']['results'] ?? $r['json'] ?? [], 'name');
    check(!$names, 'S5 the Super Admin finds no document content (no break-glass)', $r);

    /* ── W. CSV workspace setup ── */
    $csvp = "$TMP/ws.csv";
    file_put_contents($csvp, "project_code,project_name,project_quota_gb,department,department_quota_gb\n"
        . "WSA-$RUN,Alpha $RUN,0.5,Finance,0.2\n"
        . "WSA-$RUN,Alpha $RUN,0.5,HR,0.2\n"
        . "WSA-$RUN,,,Civil,0.2\n"            // over the project's space
        . "WSA-$RUN,,,finance,0.1\n"          // duplicate (case-insensitive)
        . "bad code,X,1,Finance,1\n"
        . "WSB-$RUN,Beta $RUN,0.3,Electrical,0.1\n"
        . "WSC-$RUN,,,Ops,0.1\n");            // new project without name and quota
    $r = cli('workspaces.php', ["--csv=$csvp", '--as=' . $email('sa'), '--dry-run']);
    check(str_contains($r['out'], '2 project(s) and 3 department(s) would be created') && str_contains($r['out'], '3 refused'), 'W1 dry run plans 2 projects and 3 departments, refuses 3', $r);
    check((int) q1('SELECT COUNT(*) FROM dms_projects WHERE code IN (?, ?)', ["WSA-$RUN", "WSB-$RUN"]) === 0, 'W2 dry run writes nothing');
    $r = cli('workspaces.php', ["--csv=$csvp", '--as=' . $email('sa')]);
    check($r['code'] === 1 && str_contains($r['out'], '2 project(s) and 3 department(s) created'), 'W3 real run creates them', $r);
    $wsa = q1('SELECT id FROM dms_projects WHERE code = ?', ["WSA-$RUN"]);
    check((int) q1('SELECT COUNT(*) FROM dms_workspaces WHERE project_id = ?', [$wsa]) === 2, 'W4 Alpha has Finance and HR, not Civil');
    $wf = q1('SELECT id FROM dms_workspaces WHERE project_id = ? AND department = ?', [$wsa, 'Finance']);
    check((int) q1('SELECT COUNT(*) FROM dms_folders WHERE workspace_id = ?', [$wf]) === 6, 'W5 each department gets its root and the folder template');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'create_workspace' AND user_id = ? AND detail LIKE '%CSV setup%'", [$USERS['sa']]) === 3, 'W6 audited in the admin\'s name');
    $r = cli('workspaces.php', ["--csv=$csvp", '--as=' . $email('sa')]);
    check(str_contains($r['out'], '0 project(s) and 0 department(s) created') && str_contains($r['out'], '4 already there'), 'W7 running it again changes nothing', $r);
    $r = cli('workspaces.php', ["--csv=$csvp", '--as=' . $email('da')]);
    check($r['code'] === 2, 'W8 only an IT administrator may run it', $r);

    /* ── A. bulk setup screen (admin API) ── */
    $csv = "project_code,project_name,project_quota_gb,department,department_quota_gb\nWSD-$RUN,Delta $RUN,0.3,Finance,0.1\nWSD-$RUN,,,Stores,0.5\n";
    $r = admin('da', 'csv_setup', ['csv' => $csv, 'dry' => 1]);
    check($r['status'] === 404, 'A1 only a Super Admin can use the bulk setup screen', $r);
    $r = admin('sa', 'csv_setup', ['csv' => $csv, 'dry' => 1]);
    check($r['status'] === 200 && ($r['json']['counts']['projects'] ?? 0) === 1 && ($r['json']['counts']['refused'] ?? 0) === 1
        && (int) q1('SELECT COUNT(*) FROM dms_projects WHERE code = ?', ["WSD-$RUN"]) === 0, 'A2 check run plans 1 project, refuses the oversized row, writes nothing', $r);
    $r = admin('sa', 'csv_setup', ['csv' => $csv, 'dry' => 0]);
    check($r['status'] === 200 && (int) q1('SELECT COUNT(*) FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id WHERE p.code = ?', ["WSD-$RUN"]) === 1, 'A3 create run makes the project and one department', $r);
    $r = admin('sa', 'csv_setup', ['csv' => "a,b\n1,2\n", 'dry' => 1]);
    check($r['status'] === 422, 'A4 a file without the right columns is refused', $r);
    $r = admin('da', 'import_runs');
    check($r['status'] === 404, 'A5 import history needs Super Admin or Project Admin', $r);
    $r = admin('sa', 'import_runs');
    check($r['status'] === 200 && count($r['json']['runs'] ?? []) >= 1, 'A6 Super Admin sees the import runs', $r);

    /* ── R. retention rules and legal hold ── */
    $hb = pdf('hold-' . $RUN);
    $up = post('con', 'upload_start', ['folder_id' => $ROOTF, 'name' => 'Hold test.pdf', 'size' => (string) strlen($hb)]);
    $uid0 = $up['json']['upload_id'] ?? '';
    chunk('con', $uid0, 0, $hb);
    $hold = post('con', 'upload_finish', ['upload_id' => $uid0])['json']['document_id'] ?? null;
    check((bool) $hold, 'R0 fixture: a Contributor-owned file to work on');
    $r = post('con', 'legal_hold', ['id' => $hold, 'on' => 1, 'reason' => 'Arbitration case 12/2026']);
    check($r['status'] === 404, 'R1 a Contributor cannot put a hold', $r);
    $r = post('da', 'legal_hold', ['id' => $hold, 'on' => 1, 'reason' => 'short']);
    check($r['status'] === 422, 'R2 a hold needs a proper reason', $r);
    $r = post('da', 'legal_hold', ['id' => $hold, 'on' => 1, 'reason' => 'Arbitration case 12/2026']);
    check($r['status'] === 200, 'R3 the Dept Admin puts the file under legal hold', $r);
    $r = post('da', 'delete_doc', ['id' => $hold]);
    check($r['status'] === 409 && str_contains($r['body'], 'legal hold'), 'R4 a held file cannot be deleted, even by the Dept Admin', $r);
    $fid = q1('SELECT folder_id FROM dms_documents WHERE id = ?', [$hold]);
    if ($fid !== $ROOTF) { $r = post('da', 'delete_folder', ['id' => $fid]); check($r['status'] === 409, 'R5 its folder cannot be deleted', $r); }
    else check(true, 'R5 (file is in the root, which can never be deleted)');
    $r = api('da', 'doc', ['id' => $hold]);
    check(($r['json']['document']['legal_hold']['reason'] ?? '') === 'Arbitration case 12/2026' && ($r['json']['document']['can_hold'] ?? false) === true, 'R6 the details show the hold and its reason', $r);
    q("UPDATE dms_documents SET deleted_at = NOW() - INTERVAL 40 DAY WHERE id = ?", [$hold]);   // simulate a held file in the bin
    cli('purge.php', ['--workspace=' . $W]);
    check(q1('SELECT COUNT(*) FROM dms_documents WHERE id = ?', [$hold]) == 1, 'R7 the automatic purge never removes a held file');
    q("UPDATE dms_documents SET deleted_at = NULL WHERE id = ?", [$hold]);
    $r = post('da', 'legal_hold', ['id' => $hold, 'on' => 0, 'reason' => 'Case closed']);
    check($r['status'] === 200 && q1('SELECT legal_hold FROM dms_documents WHERE id = ?', [$hold]) == 0, 'R8 the Dept Admin lifts the hold', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE object_id = ? AND action IN ('legal_hold_set','legal_hold_lift') AND result = 'success'", [$hold]) === 2, 'R9 setting and lifting are audited');

    $rtype = "Contract$RUN";
    $r = admin('da', 'retention_set', ['doc_type' => $rtype, 'keep_years' => 10]);
    check($r['status'] === 404, 'R10 only a Super Admin sets retention rules', $r);
    $r = admin('sa', 'retention_set', ['doc_type' => $rtype, 'keep_years' => 0]);
    check($r['status'] === 422, 'R11 years must be 1 to 100', $r);
    $r = admin('sa', 'retention_set', ['doc_type' => $rtype, 'keep_years' => 10, 'note' => 'test rule']);
    check($r['status'] === 200, 'R12 Super Admin adds a rule', $r);
    q('UPDATE dms_documents SET doc_type = ?, doc_date = CURDATE() WHERE id = ?', [strtolower($rtype), $hold]);
    $r = post('con', 'delete_doc', ['id' => $hold]);
    check($r['status'] === 409 && str_contains($r['body'], 'retention'), 'R13 a file inside its retention period cannot be deleted (type matched ignoring case)', $r);
    $r = post('con', 'update_meta', ['id' => $hold, 'doc_type' => 'Other', 'classification' => 'internal']);
    check($r['status'] === 403, 'R14 a Contributor cannot change the type to escape the rule', $r);
    q('UPDATE dms_documents SET doc_date = CURDATE() - INTERVAL 11 YEAR WHERE id = ?', [$hold]);
    $r = cli('retention.php', ['--dry-run']);
    check(str_contains($r['out'], "$PCODE / Finance: 1 file(s) past retention"), 'R15 the review lists the file whose period has ended', $r);
    $r = cli('retention.php', []);
    check((int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'retention'", [$USERS['da']]) >= 1
        && q1('SELECT COUNT(*) FROM dms_documents WHERE id = ? AND deleted_at IS NULL', [$hold]) == 1, 'R16 the Dept Admin is told, and nothing is deleted', $r);
    $r = post('con', 'delete_doc', ['id' => $hold]);
    check($r['status'] === 200, 'R17 after the period the file can be deleted normally', $r);
    $rid = q1('SELECT id FROM dms_retention_rules WHERE doc_type = ?', [$rtype]);
    $r = admin('sa', 'retention_remove', ['id' => $rid]);
    check($r['status'] === 200 && q1('SELECT COUNT(*) FROM dms_retention_rules WHERE doc_type = ?', [$rtype]) == 0, 'R18 a rule can be removed', $r);

    /* ── T. search inside files ── */
    $textpdf = static function (string $t): string {
        $c = "BT /F1 18 Tf 50 700 Td (" . addcslashes($t, '()\\') . ") Tj ET";
        $objs = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
          "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
          "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>", "<< /Length " . strlen($c) . " >>\nstream\n$c\nendstream"];
        $out = "%PDF-1.4\n"; $off = [];
        foreach ($objs as $i => $o) { $off[] = strlen($out); $out .= ($i + 1) . " 0 obj\n$o\nendobj\n"; }
        $x = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($off as $o) $out .= sprintf("%010d 00000 n \n", $o);
        return $out . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF\n";
    };
    $upload = static function (string $user, string $name, string $bytes, string $cls) use ($ROOTF) {
        $r = post($user, 'upload_start', ['folder_id' => $ROOTF, 'name' => $name, 'size' => (string) strlen($bytes), 'classification' => $cls]);
        $id = $r['json']['upload_id'] ?? '';
        chunk($user, $id, 0, $bytes);
        return post($user, 'upload_finish', ['upload_id' => $id])['json']['document_id'] ?? null;
    };
    $w1 = 'zq' . strtolower($RUN) . 'erosion';
    $tIn = $upload('con', 'Runner study.pdf', $textpdf("Hydro turbine runner $w1 report"), 'internal');
    $tConf = $upload('con', 'Board note.pdf', $textpdf("Secret tariff $w1 figures"), 'confidential');
    $scanOk = false;
    $font = '/System/Library/Fonts/Supplemental/Arial.ttf';
    $magick = is_executable('/opt/homebrew/bin/magick') ? '/opt/homebrew/bin/magick' : null;
    if ($magick && is_file($font)) {
        exec(escapeshellarg($magick) . ' -size 900x220 xc:white -fill black -font ' . escapeshellarg($font) . ' -pointsize 56 -annotate +30+120 ' . escapeshellarg('Penstock inspection Kotla') . ' ' . escapeshellarg("$TMP/scan.pdf") . ' 2>/dev/null', $o, $rc);
        if ($rc === 0) { $tScan = $upload('con', 'Scanned letter.pdf', (string) file_get_contents("$TMP/scan.pdf"), 'internal'); $scanOk = (bool) $tScan; }
        // a long scan (14 pages, the words to find on the last one) and a typed cover page followed by scanned pages:
        // every scanned page is read, not only the first ten, and a typed page does not stop the scans after it
        $pageCmd = static fn(string $words, string $out): string => escapeshellarg($magick) . ' -size 900x220 xc:white -fill black -font ' . escapeshellarg($font)
            . ' -pointsize 48 -annotate +30+120 ' . escapeshellarg($words) . ' ' . escapeshellarg($out) . ' 2>/dev/null';
        $imgs = [];
        for ($n = 1; $n <= 14; $n++) { exec($pageCmd($n === 14 ? 'Dispatch clearance Nathpa' : "Annexure page $n", "$TMP/pg$n.png")); $imgs[] = escapeshellarg("$TMP/pg$n.png"); }
        exec(escapeshellarg($magick) . ' ' . implode(' ', $imgs) . ' ' . escapeshellarg("$TMP/long.pdf") . ' 2>/dev/null', $o, $rc1);
        $mixed = null;
        if (is_executable('/opt/homebrew/bin/pdfunite') && $rc1 === 0) {
            file_put_contents("$TMP/cover.pdf", $textpdf('Covering letter for the acceptance of the transformer at site'));
            exec('/opt/homebrew/bin/pdfunite ' . escapeshellarg("$TMP/cover.pdf") . ' ' . escapeshellarg("$TMP/long.pdf") . ' ' . escapeshellarg("$TMP/mixed.pdf") . ' 2>/dev/null', $o, $rc2);
            if ($rc2 === 0) $mixed = $upload('con', 'Acceptance with annexures.pdf', (string) file_get_contents("$TMP/mixed.pdf"), 'internal');
        }
        $tLong = $rc1 === 0 ? $upload('con', 'Long scan.pdf', (string) file_get_contents("$TMP/long.pdf"), 'internal') : null;
    }
    check($tIn && $tConf, 'T0 fixture: files uploaded');
    $r = api('view', 'doc', ['id' => $tIn]);
    check(($r['json']['document']['search_text']['state'] ?? '') === 'waiting', 'T0b before the reading, the details say the file waits to be read', $r);
    $r = cli('textindex.php', ['--workspace=' . $W]);
    check($r['code'] === 0 && q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ?', [$tIn]) == 1, 'T1 the indexer stores the text of an Internal PDF', $r);
    check(q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ?', [$tConf]) == 0, 'T2 a Confidential file is never put in plain text');
    if ($scanOk) check(q1("SELECT method FROM dms_doc_text WHERE document_id = ?", [$tScan]) === 'ocr'
        && stripos((string) q1('SELECT body FROM dms_doc_text WHERE document_id = ?', [$tScan]), 'penstock') !== false, 'T3 a scanned PDF is read with OCR');
    else check(true, 'T3 (skipped: ImageMagick or the font is not on this machine)');
    if (!empty($tLong)) check(stripos((string) q1('SELECT body FROM dms_doc_text WHERE document_id = ?', [$tLong]), 'nathpa') !== false
        && q1('SELECT method FROM dms_doc_text WHERE document_id = ?', [$tLong]) === 'ocr', 'T3b every page of a long scan is read (page 14 of 14)');
    else check(true, 'T3b (skipped: ImageMagick or the font is not on this machine)');
    if (!empty($mixed)) { $body = (string) q1('SELECT body FROM dms_doc_text WHERE document_id = ?', [$mixed]);
        check(stripos($body, 'transformer') !== false && stripos($body, 'nathpa') !== false
            && q1('SELECT method FROM dms_doc_text WHERE document_id = ?', [$mixed]) === 'pdf+ocr', 'T3c a typed page and the scanned pages after it are both read'); }
    else check(true, 'T3c (skipped: pdfunite is not on this machine)');
    $r = api('view', 'search', ['q' => $w1]);
    $hit = array_values(array_filter($r['json']['results'] ?? [], static fn($x) => $x['id'] === $tIn));
    check($hit && $hit[0]['match'] === 'content' && str_contains((string) $hit[0]['snippet'], $w1), 'T4 a word inside the file finds it, with a snippet', $r);
    check(!array_filter($r['json']['results'] ?? [], static fn($x) => $x['id'] === $tConf), 'T5 the Confidential file is not found by its words');
    $r = api('hr', 'search', ['q' => $w1]);
    check(!($r['json']['results'] ?? []), 'T6 another department finds nothing', $r);
    $r = api('sa', 'search', ['q' => $w1]);
    check(!($r['json']['results'] ?? []), 'T7 the Super Admin finds nothing (no content access)', $r);
    if ($scanOk) { $r = api('view', 'search', ['q' => 'penstock kotla']); check((bool) array_filter($r['json']['results'] ?? [], static fn($x) => $x['id'] === $tScan), 'T8 words from the scan are found', $r); }
    else check(true, 'T8 (skipped)');
    $r = post('da', 'update_meta', ['id' => $tIn, 'classification' => 'confidential']);
    check($r['status'] === 200 && q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ?', [$tIn]) == 0, 'T9 raising the classification removes its text at once', $r);
    $r = cli('textindex.php', ['--workspace=' . $W]);
    check(q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ?', [$tIn]) == 0, 'T10 and it is not indexed again', $r);
    check(!glob(rtrim(sys_get_temp_dir(), '/') . '/dms-ocr-*') && !glob("$TMP/storage/tmp/txt-*"), 'T11 no plain-text temporary files are left behind');
    /* search-text status in the details panel (dms/lib/searchtext.php) */
    $r = api('view', 'doc', ['id' => $tScan ?? $tIn]);
    $stt = $r['json']['document']['search_text'] ?? [];
    check(($stt['state'] ?? '') === 'ready' && (!$scanOk || $stt['ocr'] === true) && $stt['partial'] === false, 'T12 an indexed file shows as searchable (and read with OCR for a scan)', $r);
    $r = api('view', 'text_status', ['id' => $tConf]);
    check(($r['json']['search_text']['state'] ?? '') === 'not_indexed' && !isset($r['json']['search_text']['text']), 'T13 a Confidential file says it is never searched inside', $r);
    check(q1('SELECT COUNT(*) FROM dms_ocr_progress') == 0, 'T14 the reading leaves no progress rows behind');
    $tProg = $upload('con', 'Being read.pdf', $textpdf('Progress fixture'), 'internal');
    $pv = q1('SELECT current_version_id FROM dms_documents WHERE id = ?', [$tProg]);
    q('INSERT INTO dms_ocr_progress (version_id, document_id, pages_done, pages_total) VALUES (?,?,37,120)', [$pv, $tProg]);
    $r = api('view', 'text_status', ['id' => $tProg]);
    $stt = $r['json']['search_text'] ?? [];
    check(($stt['state'] ?? '') === 'reading' && $stt['done'] === 37 && $stt['total'] === 120, 'T15 while it is read, the poll gives the pages read and the pages to read', $r);
    q('UPDATE dms_ocr_progress SET updated_at = NOW() - INTERVAL 20 MINUTE WHERE version_id = ?', [$pv]);
    $r = api('view', 'text_status', ['id' => $tProg]);
    check(($r['json']['search_text']['state'] ?? '') === 'waiting', 'T16 progress from a run that stopped 20 minutes ago shows as waiting again', $r);
    $r = api('hr', 'text_status', ['id' => $tProg]);
    check($r['status'] === 404, 'T17 another department cannot ask about the file', $r);
    $audits = q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'view' AND object_id = ?", [$tProg]);
    check((int) $audits === 0, 'T18 polling the status writes nothing to the audit log');
    $r = cli('textindex.php', ['--workspace=' . $W]);
    check(q1('SELECT COUNT(*) FROM dms_ocr_progress') == 0 && ($tProg && q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ?', [$tProg]) == 1), 'T19 the next run clears the stale row and reads the file', $r);

    /* ── V. Restricted: watermarked view only ── */
    $tRes = $upload('con', 'Vigilance report.pdf', $textpdf('Vigilance findings page one'), 'restricted');
    check((bool) $tRes, 'V0 fixture: a Restricted PDF');
    $r = api('view', 'doc', ['id' => $tRes]);
    $perms = $r['json']['document']['perms'] ?? [];
    check(($r['json']['document']['view_pages'] ?? false) === true && !in_array('DOWNLOAD', $perms, true) && !in_array('PREVIEW', $perms, true),
          'V1 a Viewer gets the watermarked view, not preview or download', $r);
    $r = api('view', 'preview', ['id' => $tRes]);
    check($r['status'] === 404 && !str_contains($r['body'], '%PDF'), 'V2 the file itself is still refused', $r);
    $r = api('view', 'view_info', ['id' => $tRes]);
    check($r['status'] === 200 && ($r['json']['pages'] ?? 0) === 1, 'V3 the page count is given', $r);
    $r = api('view', 'view_page', ['id' => $tRes, 'page' => 1]);
    $img = @imagecreatefromstring($r['body']);
    check($r['status'] === 200 && str_starts_with($r['body'], "\x89PNG") && $img && imagesx($img) <= 1400 && !str_contains($r['body'], 'Vigilance findings'),
          'V4 a page comes back as a PNG image, not as the PDF', ['status' => $r['status'], 'body' => substr($r['body'], 0, 20)]);
    $bar = $img ? imagecolorsforindex($img, imagecolorat($img, 3, imagesy($img) - 3)) : null;
    $top = $img ? imagecolorsforindex($img, imagecolorat($img, 3, 3)) : null;
    $tinted = 0;
    if ($img) for ($x = 0; $x < imagesx($img); $x += 7) for ($y = 0; $y < imagesy($img) - 40; $y += 7) { $c = imagecolorsforindex($img, imagecolorat($img, $x, $y)); if ($c['red'] > $c['green'] + 8) $tinted++; }
    check($img && $tinted > 200, 'V5 the page is covered by the reddish watermark text', ['tinted' => $tinted]);
    $r = api('view', 'view_page', ['id' => $tRes, 'page' => 7]);
    check($r['status'] === 404, 'V6 a page past the end gives 404', $r);
    $r = api('hr', 'view_page', ['id' => $tRes, 'page' => 1]);
    check($r['status'] === 404, 'V7 another department gets nothing', $r);
    $r = api('sa', 'view_info', ['id' => $tRes]);
    check($r['status'] === 404, 'V8 the Super Admin gets nothing without break-glass', $r);
    $r = api('da', 'doc', ['id' => $tRes]);
    check(($r['json']['document']['view_pages'] ?? true) === false && in_array('DOWNLOAD', $r['json']['document']['perms'] ?? [], true), 'V9 the Dept Admin opens the real file instead', $r);
    $r = api('view', 'doc', ['id' => $DOC]);
    check(($r['json']['document']['view_pages'] ?? true) === false, 'V10 non-Restricted files do not use the page view', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE object_id = ? AND action IN ('view_restricted','view_page') AND result = 'success' AND user_id = ?", [$tRes, $USERS['view']]) === 2, 'V11 opening and each page are audited');
    check(!glob("$TMP/storage/tmp/view-*"), 'V12 no decrypted temporary file is left behind');

    /* ── F. findability: type fields in search, filters, pages, saved searches, fields from text, checklist,
          related files by reference, folder templates (sql/028, dms/lib/findability.php) ── */
    $pdfPages = static function (array $pages): string {   // a typed PDF: each page a list of lines
        $objs = ["<< /Type /Catalog /Pages 2 0 R >>", '', "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"];
        $kids = [];
        foreach ($pages as $lines) {
            $c = 'BT /F1 14 Tf 50 740 Td 18 TL';
            foreach ($lines as $l) $c .= ' (' . addcslashes($l, '()\\') . ') Tj T*';
            $c .= ' ET';
            $n = count($objs) + 1;
            $objs[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents " . ($n + 1) . " 0 R >>";
            $objs[] = "<< /Length " . strlen($c) . " >>\nstream\n$c\nendstream";
            $kids[] = "$n 0 R";
        }
        $objs[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $out = "%PDF-1.4\n"; $off = [];
        foreach ($objs as $i => $o) { $off[] = strlen($out); $out .= ($i + 1) . " 0 obj\n$o\nendobj\n"; }
        $x = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($off as $o) $out .= sprintf("%010d 00000 n \n", $o);
        return $out . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF\n";
    };
    $sup = 'Vendrix' . strtolower($RUN);
    $po = 'PO-' . substr(preg_replace('/\D/', '', md5($RUN)) . '4500123', 0, 7);
    $fMdcc = $upload('con', 'MDCC stator bars.pdf', $pdfPages([
        ['SJVN LIMITED', 'MATERIAL DISPATCH CLEARANCE CERTIFICATE'],
        ['MDCC No: SJVN/DLS/MDCC/0457', "Supplier: M/s $sup Heavy Works, Haridwar", "P.O. No. $po dated 12.03.2025",
         'Material: Generator stator bars', 'Date of Issue: 18 March 2026'],
    ]), 'internal');
    $fAcpt = $upload('con', 'Acceptance letter.pdf', $pdfPages([['Letter No. SJVN/DLS/ACC/112', 'Subject: acceptance of supply']]), 'internal');
    $fConf = $upload('con', 'MDCC confidential.pdf', $pdfPages([['MDCC No: SJVN/DLS/MDCC/0999', "Supplier: $sup"]]), 'confidential');
    check($fMdcc && $fAcpt && $fConf, 'F0 fixture: an MDCC (two pages), an acceptance letter and a Confidential MDCC');
    q("UPDATE dms_documents SET doc_type = 'Material dispatch clearance (MDCC)', doc_date = '2019-05-04', type_fields = ? WHERE id = ?",
      [json_encode(['mdcc_no' => 'SJVN/DLS/MDCC/0457', 'supplier' => "$sup Heavy Works, Haridwar", 'po_ref' => $po, 'material' => 'Stator bars']), $fMdcc]);
    q("UPDATE dms_documents SET doc_type = 'Acceptance letter', doc_date = '2021-01-10', type_fields = ? WHERE id = ?",
      [json_encode(['letter_no' => 'SJVN/DLS/ACC/112', 'issued_to' => 'Larsen', 'contract_ref' => $po]), $fAcpt]);
    cli('textindex.php', ['--workspace=' . $W]);

    $r = api('view', 'search', ['q' => $sup]);
    $hit = array_values(array_filter($r['json']['results'] ?? [], static fn($x) => $x['id'] === $fMdcc))[0] ?? null;
    check($hit && in_array(['Supplier', "$sup Heavy Works, Haridwar"], $hit['fields'] ?? [], true), 'F1 a supplier typed in the MDCC fields is found by search, and the result shows the fields', $r);
    $r = api('view', 'search', ['type' => 'MDCC', 'field' => 'supplier', 'value' => substr($sup, 0, 6)]);
    $ids = array_column($r['json']['results'] ?? [], 'id');
    check(in_array($fMdcc, $ids, true) && !in_array($fAcpt, $ids, true), 'F2 type MDCC + "Supplier contains" finds it', $r);
    $r = api('view', 'search', ['type' => 'MDCC', 'field' => 'supplier', 'value' => 'Nobodyhere']);
    check(!in_array($fMdcc, array_column($r['json']['results'] ?? [], 'id'), true), 'F3 a supplier that does not match finds nothing', $r);
    $r = api('view', 'search', ['type' => 'MDCC', 'field' => 'password', 'value' => 'x\' OR 1=1']);
    check($r['status'] === 200 && in_array($fMdcc, array_column($r['json']['results'] ?? [], 'id'), true), 'F4 a field the type does not have is ignored (no error, type filter still applies)', $r);
    $r1 = api('view', 'search', ['q' => $sup, 'year' => '2019']);
    $r2 = api('view', 'search', ['q' => $sup, 'year' => '2020']);
    check(in_array($fMdcc, array_column($r1['json']['results'] ?? [], 'id'), true) && !in_array($fMdcc, array_column($r2['json']['results'] ?? [], 'id'), true),
          'F5 the year filter uses the document date', [$r1, $r2]);
    $r = api('hr', 'search', ['q' => $sup]);
    check(!in_array($fMdcc, array_column($r['json']['results'] ?? [], 'id'), true), 'F6 another department does not find it', $r);
    $r = api('view', 'search', ['q' => 'stator bars']);
    $hit = array_values(array_filter($r['json']['results'] ?? [], static fn($x) => $x['id'] === $fMdcc))[0] ?? null;
    $r2 = api('view', 'search', ['q' => 'Generator stator']);
    $hit2 = array_values(array_filter($r2['json']['results'] ?? [], static fn($x) => $x['id'] === $fMdcc))[0] ?? null;
    check(($hit2['page'] ?? null) === 2, 'F7 words inside the file give the page they are on (page 2)', $r2);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'search' AND user_id = ? AND detail LIKE '%year=2019%'", [$USERS['view']]) === 1, 'F8 the year filter is recorded with the search');

    // saved searches
    $r = post('view', 'saved_search_add', ['name' => 'Vendor MDCCs', 'q' => '', 'type' => 'MDCC', 'field' => 'supplier', 'value' => $sup]);
    check($r['status'] === 200 && count($r['json']['searches'] ?? []) === 1 && ($r['json']['searches'][0]['params']['field'] ?? '') === 'supplier', 'F9 a search is saved with its filters', $r);
    $r = post('view', 'saved_search_add', ['name' => 'Vendor MDCCs', 'type' => 'MDCC', 'year' => '2019']);
    check($r['status'] === 200 && count($r['json']['searches']) === 1 && ($r['json']['searches'][0]['params']['year'] ?? '') === '2019', 'F10 saving under the same name replaces it', $r);
    $r = post('view', 'saved_search_add', ['name' => 'Empty']);
    check($r['status'] === 422, 'F11 a search with nothing in it is not saved', $r);
    $sid = $r['json']['searches'][0]['id'] ?? (int) q1('SELECT id FROM dms_saved_searches WHERE user_id = ?', [$USERS['view']]);
    $r = api('hr', 'saved_searches');
    check(($r['json']['searches'] ?? null) === [], 'F12 others do not see it', $r);
    $r = post('hr', 'saved_search_remove', ['id' => $sid]);
    check($r['status'] === 404 && q1('SELECT COUNT(*) FROM dms_saved_searches WHERE id = ?', [$sid]) == 1, 'F13 others cannot remove it', $r);
    $r = post('view', 'saved_search_remove', ['id' => $sid]);
    check($r['status'] === 200 && q1('SELECT COUNT(*) FROM dms_saved_searches WHERE id = ?', [$sid]) == 0, 'F14 the owner removes it', $r);
    // at the limit of 30: a name already kept is replaced, a new name is refused
    for ($i = 1; $i <= 30; $i++) q('INSERT INTO dms_saved_searches (user_id, name, params) VALUES (?,?,?)', [$USERS['view'], "Limit $i", '{"q":"x"}']);
    $r1 = post('view', 'saved_search_add', ['name' => 'Limit 7', 'type' => 'MDCC']);
    $r2 = post('view', 'saved_search_add', ['name' => 'Limit 31', 'type' => 'MDCC']);
    check($r1['status'] === 200 && $r2['status'] === 422 && q1("SELECT params FROM dms_saved_searches WHERE user_id = ? AND name = 'Limit 7'", [$USERS['view']]) === '{"type":"MDCC"}',
          'F33 with 30 saved searches, saving under a name already kept replaces it; a new name is refused', [$r1, $r2]);
    q('DELETE FROM dms_saved_searches WHERE user_id = ?', [$USERS['view']]);

    // a long scanned file: the hit and its page come from the database, not from the whole text
    $verM = (string) q1('SELECT current_version_id FROM dms_documents WHERE id = ?', [$fMdcc]);
    $oldBody = (string) q1('SELECT body FROM dms_doc_text WHERE document_id = ? AND version_id = ?', [$fMdcc, $verM]);
    $pagesL = [];
    for ($i = 1; $i <= 400; $i++) $pagesL[] = "Sheet $i. " . str_repeat('Erection of penstock liner segments as per drawing. ', 40) . ($i === 333 ? " Quillfeather{$RUN} inspection " : '');
    q('UPDATE dms_doc_text SET body = ? WHERE document_id = ? AND version_id = ?', [implode("\f", $pagesL), $fMdcc, $verM]);
    $r = api('view', 'search', ['q' => "quillfeather{$RUN}"]);
    $hitL = array_values(array_filter($r['json']['results'] ?? [], static fn($x) => $x['id'] === $fMdcc))[0] ?? null;
    check(($hitL['page'] ?? null) === 333 && str_starts_with($hitL['snippet'] ?? '', '…') && str_contains($hitL['snippet'] ?? '', "Quillfeather{$RUN} inspection"),
          'F34 in a 400-page text the words are found on page 333, with the words around them', $r);
    q('UPDATE dms_doc_text SET body = ? WHERE document_id = ? AND version_id = ?', [$oldBody, $fMdcc, $verM]);

    // references read from text need a digit; a short cue ("No.") counts only at the start of a line
    if (!defined('DMS')) define('DMS', true);
    require_once $ROOT . '/dms/lib/findability.php';
    $tMd = ['fields' => [['key' => 'mdcc_no', 'label' => 'MDCC number', 'kind' => 'text']]];
    $tLt = ['fields' => [['key' => 'letter_no', 'label' => 'Letter number', 'kind' => 'text']]];
    $sx1 = dms_fields_from_text("MATERIAL DISPATCH CLEARANCE (MDCC)\nMDCC for 220 kV transformer\nDate: 12.03.2026", $tMd);
    $sx2 = dms_fields_from_text("Subject: supply\nPO No. 4500012345 dated 2.1.2026", $tLt);
    $sx3 = dms_fields_from_text("No. SJVN/CC/2026/118\nTo\nM/s BHEL", $tLt);
    $sx4 = dms_fields_from_text("MDCC No: SJVN/DLS/MDCC/0457 dated 18.03.2026", $tMd);
    check($sx1 === [] && $sx2 === [] && ($sx3['letter_no'] ?? '') === 'SJVN/CC/2026/118' && ($sx4['mdcc_no'] ?? '') === 'SJVN/DLS/MDCC/0457',
          'F35 "MDCC for …" gives no MDCC number, "PO No." is not a letter number, real numbers are still read', [$sx1, $sx2, $sx3, $sx4]);

    // a Viewer's file found behind 320 newer matches in a folder closed to them (the permission check is per row,
    // so the search must read on past the first batch)
    $r = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Closed $RUN"]);
    $closed = (string) ($r['json']['id'] ?? '');
    q('UPDATE dms_folders SET inherit_perms = 0 WHERE id = ?', [$closed]);
    $cols = array_column(q("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_documents'
                             AND extra NOT LIKE '%GENERATED%' ORDER BY ordinal_position")->fetch_all(), 0);
    $clone = static function (string $folder, string $name, string $when) use ($cols, $fMdcc): string {
        $id = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $set = ['id' => $id, 'name' => $name, 'folder_id' => $folder, 'updated_at' => $when];   // bound in column order
        $null = ['doc_number', 'numbered_at', 'type_fields'];
        $sel = [];
        $args = [];
        foreach ($cols as $c) {
            if (array_key_exists($c, $set)) { $sel[] = '?'; $args[] = $set[$c]; }
            else $sel[] = in_array($c, $null, true) ? 'NULL' : "`$c`";
        }
        $args[] = $fMdcc;
        q('INSERT INTO dms_documents (`' . implode('`, `', $cols) . '`) SELECT ' . implode(', ', $sel) . ' FROM dms_documents WHERE id = ?', $args);
        return $id;
    };
    $mine = $clone($ROOTF, "Penstockzz$RUN visible.pdf", '2020-01-01 10:00:00');
    for ($i = 1; $i <= 320; $i++) $clone($closed, "Penstockzz$RUN hidden $i.pdf", date('Y-m-d H:i:s', time() - $i));
    $r = api('view', 'search', ['q' => "penstockzz$RUN"]);
    $ids = array_column($r['json']['results'] ?? [], 'id');
    check($r['status'] === 200 && $ids === [$mine], 'F36 a Viewer finds their file behind 320 newer matches they may not see, and sees none of those', $r);
    $r = api('da', 'search', ['q' => "penstockzz$RUN"]);
    check(count($r['json']['results'] ?? []) === 100, 'F37 the Dept Admin, who sees them all, still gets at most 100 results', count($r['json']['results'] ?? []));
    q("DELETE FROM dms_documents WHERE folder_id IN (?, ?) AND name LIKE ?", [$closed, $ROOTF, "Penstockzz$RUN %"]);
    q('DELETE FROM dms_folders WHERE id = ?', [$closed]);

    // fields from the file's text
    $r = api('con', 'type_suggest', ['id' => $fMdcc, 'type' => 'MDCC']);
    $sg = $r['json']['fields'] ?? [];
    check(($sg['mdcc_no'] ?? '') === 'SJVN/DLS/MDCC/0457' && ($sg['po_ref'] ?? '') === $po && ($sg['issued_on'] ?? '') === '2026-03-18'
          && str_starts_with($sg['supplier'] ?? '', "$sup Heavy Works"), 'F15 the MDCC number, supplier, PO and date are read from the text', $r);
    $r = api('con', 'type_suggest', ['id' => $fConf, 'type' => 'MDCC']);
    check($r['status'] === 200 && ($r['json']['fields'] ?? null) == [], 'F16 a Confidential file gives no suggestions (its text is never read)', $r);
    $r = api('view', 'type_suggest', ['id' => $fMdcc, 'type' => 'MDCC']);
    check($r['status'] === 404, 'F17 a Viewer (no right to edit details) cannot ask', $r);
    $r = api('con', 'type_suggest', ['id' => $fMdcc, 'type' => 'NOPE']);
    check($r['status'] === 422, 'F18 an unknown type is refused', $r);

    // related files by a shared reference
    $r = api('view', 'link_suggest', ['id' => $fMdcc]);
    $sgs = $r['json']['suggestions'] ?? [];
    check(count($sgs) === 1 && $sgs[0]['doc']['id'] === $fAcpt && str_contains($sgs[0]['because'], $po) && ($r['json']['can_add'] ?? true) === false,
          'F19 the acceptance letter with the same PO is suggested (a Viewer may not link it)', $r);
    $r = api('hr', 'link_suggest', ['id' => $fAcpt]);
    check($r['status'] === 404, 'F20 another department cannot ask', $r);
    $r = post('con', 'link_add', ['id' => $fMdcc, 'target_id' => $fAcpt, 'kind' => 'related']);
    $r = api('con', 'link_suggest', ['id' => $fMdcc]);
    check(($r['json']['suggestions'] ?? null) === [], 'F21 once linked it is no longer suggested', $r);

    // the folder checklist
    $r = post('con', 'checklist_set', ['folder_id' => $ROOTF, 'types' => ['MDCC', 'ACPT']]);
    check($r['status'] === 404 || $r['status'] === 403, 'F22 only the Dept Admin sets a checklist', $r);
    $r = post('da', 'checklist_set', ['folder_id' => $ROOTF, 'types' => ['MDCC', 'ACPT', 'BG', 'BOGUS']]);
    $items = array_column($r['json']['items'] ?? [], 'count', 'code');
    check($r['status'] === 200 && count($items) === 3 && ($items['MDCC'] ?? -1) === 1 && ($items['ACPT'] ?? -1) === 1 && ($items['BG'] ?? -1) === 0,
          'F23 the Dept Admin sets MDCC, acceptance letter and bank guarantee: two present, BG missing, unknown types dropped', $r);
    $r = api('view', 'checklist', ['folder_id' => $ROOTF]);
    check(count($r['json']['items'] ?? []) === 3 && ($r['json']['can_edit'] ?? true) === false, 'F24 a Viewer sees the checklist but cannot change it', $r);
    $r = api('da', 'checklist_gaps', ['workspace_id' => $W]);
    $g = array_values(array_filter($r['json']['folders'] ?? [], static fn($x) => $x['folder_id'] === $ROOTF))[0] ?? null;
    check($g && $g['missing'] === ['Bank guarantee'], 'F25 the list of folders with gaps names what is missing', $r);
    $r = api('view', 'checklist_gaps', ['workspace_id' => $W]);
    check($r['status'] === 404, 'F26 only the Dept Admin gets the list of gaps', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'checklist_set' AND object_id = ? AND result = 'success'", [$ROOTF]) === 1, 'F27 setting a checklist is audited');
    $r = post('da', 'checklist_set', ['folder_id' => $ROOTF, 'types' => []]);
    check(($r['json']['items'] ?? null) === [], 'F28 the checklist can be cleared', $r);

    // folder templates
    $r = admin('sa', 'create_project', ['code' => "HYD-$RUN", 'name' => "Hydro $RUN", 'quota_gb' => '0.1', 'folder_template' => 'hydro']);
    $HP = $r['json']['id'] ?? '';
    check($r['status'] === 200 && q1('SELECT folder_template FROM dms_projects WHERE id = ?', [$HP]) === 'hydro', 'F29 a project is created with the hydro template', $r);
    $r = admin('sa', 'create_workspace', ['project_id' => $HP, 'department' => 'Electrical', 'quota_gb' => '0.05']);
    $HW = $r['json']['id'] ?? '';
    $names = array_column(q('SELECT name FROM dms_folders WHERE workspace_id = ? AND depth = 1', [$HW])->fetch_all(), 0);
    $req = q1("SELECT r.type_code FROM dms_folder_requirements r JOIN dms_folders f ON f.id = r.folder_id WHERE f.workspace_id = ? AND f.name = 'MDCC'", [$HW]);
    check(in_array('MDCC', $names, true) && in_array('Acceptance letters', $names, true) && $req === 'MDCC', 'F30 its new department gets the plant folders, each with its checklist', ['names' => $names, 'req' => $req]);
    $r = admin('sa', 'create_project', ['code' => "STD-$RUN", 'name' => "Std $RUN", 'quota_gb' => '0.1', 'folder_template' => 'castle']);
    check($r['status'] === 200 && q1('SELECT folder_template FROM dms_projects WHERE id = ?', [$r['json']['id'] ?? '']) === 'standard', 'F31 an unknown template leaves the standard one', $r);
    $r = admin('sa', 'update_project', ['id' => $HP, 'folder_template' => 'solar']);
    check($r['status'] === 200 && q1('SELECT folder_template FROM dms_projects WHERE id = ?', [$HP]) === 'solar', 'F32 the template can be changed for departments added later', $r);

    /* ── G. at scale: OCR workers, limits, health (docs/dms-operations.md) ── */
    // per-person limit: a person already at 60 searches this minute is refused, and that is audited
    if ((int) date('s') >= 57) sleep(4);   // stay inside one minute
    q('INSERT INTO dms_rate_limits (user_id, action, minute, hits) VALUES (?, ?, ?, 60) ON DUPLICATE KEY UPDATE hits = 60', [$USERS['view'], 'search', intdiv(time(), 60)]);
    $r = api('view', 'search', ['q' => 'stator']);
    $r2 = api('hr', 'search', ['q' => 'stator']);
    check($r['status'] === 429 && $r2['status'] === 200 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'rate_limited' AND user_id = ?", [$USERS['view']]) === 1,
          'G1 a person past 60 searches in a minute gets 429 (audited); someone else is not affected', [$r, $r2]);
    q('DELETE FROM dms_rate_limits WHERE user_id = ?', [$USERS['view']]);
    $r = api('view', 'search', ['q' => 'stator']);
    check($r['status'] === 200, 'G2 the next minute (counter gone) the search works again', $r);

    // one ZIP at a time: while one is being made for a person, a second is refused
    q("SELECT GET_LOCK(?, 0)", ['dms_zip_u' . $USERS['con']]);
    $r = post('con', 'download_zip', ['ids' => [$fMdcc]]);
    q("SELECT RELEASE_LOCK(?)", ['dms_zip_u' . $USERS['con']]);
    $r2 = post('con', 'download_zip', ['ids' => [$fMdcc]]);
    check($r['status'] === 429 && $r2['status'] === 200 && str_starts_with($r2['body'], "PK"), 'G3 a second ZIP while one is being made is refused; afterwards it works', [$r['status'], $r2['status']]);

    // the year filter as date ranges: a document date in 2019 is found, another year is not
    $r1 = api('view', 'search', ['q' => '', 'type' => 'MDCC', 'year' => (string) q1('SELECT YEAR(COALESCE(doc_date, created_at)) FROM dms_documents WHERE id = ?', [$fMdcc])]);
    $r2 = api('view', 'search', ['q' => '', 'type' => 'MDCC', 'year' => '2001']);
    check(in_array($fMdcc, array_column($r1['json']['results'] ?? [], 'id'), true) && !in_array($fMdcc, array_column($r2['json']['results'] ?? [], 'id'), true),
          'G4 the year filter (now date ranges for the index) finds the file in its year only', [$r1, $r2]);

    // OCR workers: a busy slot stops a run; a second slot lets it go; a file claimed by another worker is left alone
    $gW = $upload('con', 'Worker claim.pdf', $pdfPages([['Worker claim test page', 'Erection of the draft tube cone']]), 'internal');
    $gV = (string) q1('SELECT current_version_id FROM dms_documents WHERE id = ?', [$gW]);
    q("SELECT GET_LOCK('dms_textindex_1', 0)");
    $r1 = cli('textindex.php', ['--workspace=' . $W]);
    $saveEnv = $ENV;
    $ENV['DMS_TEXT_WORKERS'] = '2';
    q('SELECT GET_LOCK(?, 0)', ["dms_ti_$gV"]);
    $r2 = cli('textindex.php', ['--workspace=' . $W]);
    $claimedSkipped = (int) q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ?', [$gW]) === 0;
    q('SELECT RELEASE_LOCK(?)', ["dms_ti_$gV"]);
    $r3 = cli('textindex.php', ['--workspace=' . $W]);
    $ENV = $saveEnv;
    q("SELECT RELEASE_LOCK('dms_textindex_1')");
    check(str_contains($r1['out'], 'workers are busy') && $claimedSkipped && $r3['code'] === 0 && (int) q1('SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ? AND version_id = ?', [$gW, $gV]) === 1,
          'G5 one worker allowed and busy: the run stops; with two, a file another worker holds is skipped, then read once free', [$r1, $r2, $r3]);

    // the overview shows the queue to the Super Admin only
    $r = admin('sa', 'overview');
    $r2 = admin('da', 'overview');
    check(isset($r['json']['text_backlog']['waiting'], $r['json']['text_backlog']['reading']) && !isset($r2['json']['text_backlog']),
          'G6 the Super Admin overview shows how many files wait for their text; others do not get it', [$r['json']['text_backlog'] ?? null, array_keys($r2['json'] ?? [])]);

    // health check: every check reported, as JSON, with an exit code that matches the worst one
    $r = cli('health.php', ['--json']);
    $h = json_decode($r['out'], true);
    $names = array_column($h['checks'] ?? [], 'check');
    $worst = max(array_column($h['checks'] ?? [], 'level') ?: [9]);
    check(!array_diff(['database', 'keys', 'disk', 'text_queue', 'uploads'], $names) && $r['code'] === $worst && ($h['checks'][array_search('keys', $names)]['state'] ?? '') === 'OK',
          'G7 health.php reports database, keys (a real wrap and unwrap), disk, OCR queue and uploads, exit code = worst state', $r);

    // purge: a part file left without its upload for more than a day is removed; a fresh one is kept
    $ud = "$TMP/storage/uploads";
    if (!is_dir($ud)) mkdir($ud, 0700, true);
    file_put_contents("$ud/" . sprintf('%08x-0000-4000-a000-%012x', random_int(0, 0xffffff), random_int(0, 0xffffff)) . '.part', 'old');
    $old = glob("$ud/*.part")[0];
    touch($old, time() - 2 * 86400);
    $fresh = "$ud/" . sprintf('%08x-1111-4000-a000-%012x', random_int(0, 0xffffff), random_int(0, 0xffffff)) . '.part';
    file_put_contents($fresh, 'new');
    $r = cli('purge.php', ['--workspace=' . $W]);
    check(!is_file($old) && is_file($fresh), 'G8 purge removes a part file a day old with no upload, keeps a fresh one', $r);
    @unlink($fresh);

    // bulk setup: the optional project_kind column gives a new project its plant folders
    $csv = "project_code,project_name,project_quota_gb,department,department_quota_gb,project_kind\n"
         . "SOL-$RUN,Solar $RUN,0.1,Electrical,0.05,Solar\nBAD-$RUN,Bad $RUN,0.1,Finance,0.05,castle\n";
    $r = admin('sa', 'csv_setup', ['csv' => $csv, 'dry' => 0]);
    $sp = (string) q1('SELECT id FROM dms_projects WHERE code = ?', ["SOL-$RUN"]);
    $sNames = array_column(q('SELECT f.name FROM dms_folders f JOIN dms_workspaces w ON w.id = f.workspace_id WHERE w.project_id = ? AND f.depth = 1', [$sp])->fetch_all(), 0);
    $bad = array_values(array_filter($r['json']['rows'] ?? [], static fn($x) => $x['project'] === "BAD-$RUN"))[0] ?? [];
    check(q1('SELECT folder_template FROM dms_projects WHERE id = ?', [$sp]) === 'solar' && in_array('Drawings and layouts', $sNames, true)
          && ($bad['result'] ?? '') === 'refused' && str_contains($bad['message'] ?? '', 'project_kind') && (int) q1('SELECT COUNT(*) FROM dms_projects WHERE code = ?', ["BAD-$RUN"]) === 0,
          'G9 bulk setup with project_kind=Solar makes a solar project with its folders; an unknown kind is refused', ['r' => $r, 'names' => $sNames]);

    /* ── X. audit archive ── */
    $arc = "$TMP/audit.jsonl.gz";
    $r = cli('audit_archive.php', ['--export', '--from=' . gmdate('Y-m-d'), '--to=' . gmdate('Y-m-d', time() + 86400), "--out=$arc"]);
    check($r['code'] === 0 && is_file($arc), 'X1 today\'s audit rows export to a sealed file', $r);
    $r = cli('audit_archive.php', ["--verify=$arc", '--against-db']);
    check($r['code'] === 0 && str_contains($r['out'], 'Archive intact'), 'X2 the copy verifies and matches the database', $r);
    $lines = explode("\n", rtrim(gzdecode((string) file_get_contents($arc))));
    $row = json_decode($lines[0], true); $row['action'] = 'tampered'; $lines[0] = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    file_put_contents("$TMP/bad.jsonl.gz", gzencode(implode("\n", $lines) . "\n"));
    $r = cli('audit_archive.php', ["--verify=$TMP/bad.jsonl.gz"]);
    check($r['code'] === 1, 'X3 an edited row is caught', $r);
    $r = cli('audit_archive.php', ['--export', '--from=' . gmdate('Y-m-d'), '--to=' . gmdate('Y-m-d', time() + 86400), "--out=$arc"]);
    check($r['code'] === 2, 'X4 it never overwrites an existing archive', $r);
} catch (Throwable $e) {
    check(false, 'unexpected error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    cleanup();
}
echo "\n$PASSES passed, $FAILS failed.\n";
exit($FAILS ? 1 : 0);

function dms_uuid_ok(string $s): bool { return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $s); }

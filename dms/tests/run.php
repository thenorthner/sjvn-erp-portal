<?php
/*
 * DMS automated security + functional tests (CLI only).
 *   php dms/tests/run.php            run everything
 *   php dms/tests/run.php 5 9        run only tests 5 and 9 (fixture is always built)
 *
 * Builds an isolated fixture (users @dms-test.local, projects DMST-*, a private storage dir and master key in the
 * system temp dir), calls the real dms_api.php / dms_admin_api.php through dms/tests/call.php (one PHP process per
 * request, no web server), prints PASS/FAIL per test, removes the fixture, and exits non-zero on any failure.
 * Audit rows written during the run stay (the audit log is append-only by design).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('memory_limit', '512M');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$ONLY = array_map('intval', array_slice($argv, 1));
$TMP = sys_get_temp_dir() . '/dms-tests-' . bin2hex(random_bytes(4));
foreach (['sess', 'storage/objects', 'files', 'meta'] as $d) mkdir("$TMP/$d", 0700, true);
$ENV = array_merge(getenv(), [
    'DMS_STORAGE_DIR' => "$TMP/storage",
    'DMS_AV_REQUIRED' => 'false',
    'DMS_MAX_UPLOAD_MB' => '50',   // the size checks below use 50 MB (the default is 500 MB)
    'DMS_AUDIT_ANCHOR_FILE' => "$TMP/anchors/audit-heads.log",   // never the developer's own anchor file
    'DMS_TWO_PERSON' => 'false',   // the fixtures give roles directly; test 40 switches two-person approval on
]);
$RUN = strtoupper(bin2hex(random_bytes(2)));

/* DMS_TEST_SHADOW_FIX=1: run the API from a temporary copy of the app with known product bugs patched, so the
   suite can show what fails BEHIND them. The real code is never modified. Patches:
     DMS_P_ALL  dms/lib/authz.php declares const DMS_P_ALL, which collides with the pcntl extension's DMS_P_ALL (= 0) */
$APP = $ROOT;
function build_shadow(): void
{
    global $APP, $ROOT, $TMP;
    $APP = "$TMP/app";
    mkdir("$APP/dms/lib", 0700, true);
    foreach (['db.php', 'dms_api.php', 'dms_admin_api.php', 'dms/bootstrap.php', 'dms/config.php', 'dms/config.local.php'] as $f) {
        if (is_file("$ROOT/$f")) copy("$ROOT/$f", "$APP/$f");
    }
    foreach (glob("$ROOT/dms/lib/*.php") as $f) {
        $src = (string) file_get_contents($f);
        $src = preg_replace('/\bP_ALL\b/', 'DMS_P_ALL', $src);
        file_put_contents("$APP/dms/lib/" . basename($f), $src);
    }
    foreach (['dms_api.php', 'dms_admin_api.php'] as $f) {
        file_put_contents("$APP/$f", preg_replace('/\bP_ALL\b/', 'DMS_P_ALL', (string) file_get_contents("$APP/$f")));
    }
}
$db = new mysqli('localhost', 'root', '', 'sjvn');
$db->set_charset('utf8mb4');
/* The fixture uses fixed @dms-test.local accounts and DMST- projects, so two runs at once would delete each other's
   fixture. Hold a server-wide advisory lock for the whole run (released when this connection closes). */
if ((int) ($db->query("SELECT GET_LOCK('dms_run_php', 0)")->fetch_row()[0] ?? 0) !== 1) {
    fwrite(STDERR, "Another run of dms/tests/run.php is in progress. Wait for it to finish, then run this again.\n");
    exit(3);
}

/* ── tiny helpers ─────────────────────────────────────────────────────────── */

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
function qall(string $sql, array $args = []): array { $r = q($sql, $args); return $r instanceof mysqli_result ? $r->fetch_all(MYSQLI_ASSOC) : []; }

$USERS = [];      // key => id
$TOKENS = [];     // user id => csrf token

/**
 * One API request. $user: fixture key, user id, or null (not signed in).
 * $post === null → GET. $opt: api ('dms'|'admin'), csrf ('auto'|'none'|explicit string), method override, last_seen.
 */
function api($user, string $action, array $get = [], ?array $post = null, array $files = [], array $opt = []): array
{
    return api_wait(api_start($user, $action, $get, $post, $files, $opt));
}
/** Several admin POST requests at the same moment: [[user, action, post], …] → their answers, in the same order.
    Each has a session of its own: requests of one session wait for each other. */
function api_together(array $jobs): array
{
    $h = array_map(static fn($j) => api_start($j[0], $j[1], [], $j[2], [], ['api' => 'admin', 'sid' => bin2hex(random_bytes(4))]), $jobs);
    return array_map('api_wait', $h);
}
function api_start($user, string $action, array $get = [], ?array $post = null, array $files = [], array $opt = []): array
{
    global $ROOT, $TMP, $ENV, $USERS, $TOKENS;
    $uid = $user === null ? null : (is_int($user) ? $user : $USERS[$user]);
    if ($uid !== null && !isset($TOKENS[$uid])) $TOKENS[$uid] = bin2hex(random_bytes(32));
    $method = $opt['method'] ?? ($post === null ? 'GET' : 'POST');
    $csrf = $opt['csrf'] ?? 'auto';
    $header = $csrf === 'auto' ? ($uid !== null && $method === 'POST' ? $TOKENS[$uid] : null) : ($csrf === 'none' ? null : $csrf);
    $meta = "$TMP/meta/" . bin2hex(random_bytes(6)) . '.json';
    $req = [
        'api' => $opt['api'] ?? 'dms', 'method' => $method, 'get' => ['action' => $action] + $get, 'post' => $post ?? [],
        'files' => $files, 'user_id' => $uid, 'sid' => 'dmstest' . ($uid ?? 'anon') . strtolower($GLOBALS['RUN']) . ($opt['sid'] ?? ''),
        'csrf_session' => $uid !== null ? $TOKENS[$uid] : null, 'csrf_header' => $header,
        'last_seen' => $opt['last_seen'] ?? time(), 'portal_seen' => $opt['portal_seen'] ?? null, 'session_dir' => "$TMP/sess", 'meta_file' => $meta,
        'error_log' => "$TMP/php-errors.log", 'app_root' => $GLOBALS['APP'],
        'remote_addr' => $opt['remote_addr'] ?? '127.0.0.1', 'headers' => $opt['headers'] ?? [],
    ];
    $p = proc_open([PHP_BINARY, "$ROOT/dms/tests/call.php"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT, $ENV);
    fwrite($pipes[0], json_encode($req));
    fclose($pipes[0]);
    return [$p, $pipes, $meta];
}
function api_wait(array $h): array
{
    [$p, $pipes, $meta] = $h;
    $body = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    $m = is_file($meta) ? json_decode((string) file_get_contents($meta), true) : null;
    @unlink($meta);
    return ['status' => (int) ($m['status'] ?? 0), 'body' => (string) $body, 'json' => json_decode((string) $body, true), 'stderr' => $err];
}
function post($user, string $action, array $post, array $files = [], array $opt = []): array { return api($user, $action, [], $post, $files, $opt); }
function admin($user, string $action, array $get = [], ?array $post = null, array $opt = []): array { return api($user, $action, $get, $post, [], ['api' => 'admin'] + $opt); }

function tmpfile_with(string $content): string
{
    global $TMP;
    $p = "$TMP/files/" . bin2hex(random_bytes(8));
    file_put_contents($p, $content);
    return $p;
}
function upload($user, ?string $folderId, string $name, string $content, array $extra = [], array $fileOver = []): array
{
    $path = tmpfile_with($content);
    $f = ['file' => array_merge(['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $path, 'error' => 0, 'size' => strlen($content)], $fileOver)];
    $postData = $extra + ($folderId !== null ? ['folder_id' => $folderId] : []);
    return post($user, 'upload', $postData, $f);
}
function pdf(string $marker, int $pad = 0): string
{
    $s = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% $marker\n";
    if ($pad > 0) $s .= '%' . str_repeat('A', max(0, $pad - strlen($s) - 8)) . "\n";
    return $s . "%%EOF\n";
}
function ooxml(array $extra = [], bool $withCT = true): string
{
    global $TMP;
    $p = "$TMP/files/" . bin2hex(random_bytes(8)) . '.zip';
    $z = new ZipArchive();
    $z->open($p, ZipArchive::CREATE);
    if ($withCT) $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
    $z->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Hello</w:t></w:r></w:p></w:body></w:document>');
    foreach ($extra as $name => $src) {
        if (is_array($src)) $z->addFile($src[0], $name); else $z->addFromString($name, $src);
    }
    $z->close();
    $c = (string) file_get_contents($p);
    unlink($p);
    return $c;
}

/* ── test runner ──────────────────────────────────────────────────────────── */

$RESULTS = [];
$CUR = null;
function dms_is_uuid_t($v): bool { return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v) === 1; }
function check(bool $cond, string $msg, $detail = null): bool
{
    global $CUR;
    if (!$cond) {
        $d = $detail;
        if (is_array($d) && isset($d['status'], $d['body'])) $d = 'HTTP ' . $d['status'] . ' ' . mb_substr($d['body'], 0, 300);
        elseif (!is_string($d) && $d !== null) $d = json_encode($d);
        $CUR['fail'][] = $msg . ($d !== null && $d !== '' ? "  [got: $d]" : '');
    } else {
        $CUR['ok']++;
    }
    return $cond;
}
function expect(array $r, int $status, string $msg): bool { return check($r['status'] === $status, "$msg → expected $status", $r); }
function note(string $s): void { global $CUR; $CUR['notes'][] = $s; }
function test(int $n, string $name, callable $fn): void
{
    global $RESULTS, $CUR, $ONLY;
    if ($ONLY && !in_array($n, $ONLY, true)) return;
    $CUR = ['n' => $n, 'name' => $name, 'ok' => 0, 'fail' => [], 'notes' => []];
    $t = microtime(true);
    try { $fn(); } catch (Throwable $e) { $CUR['fail'][] = 'test crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(); }
    $CUR['secs'] = microtime(true) - $t;
    $RESULTS[] = $CUR;
    $ok = !$CUR['fail'];
    printf("%s  %2d. %s  (%d checks, %.1fs)\n", $ok ? 'PASS' : 'FAIL', $n, $name, $CUR['ok'] + count($CUR['fail']), $CUR['secs']);
    foreach ($CUR['fail'] as $f) echo "        ✗ $f\n";
    foreach ($CUR['notes'] as $f) echo "        · $f\n";
}

/* ── fixture ──────────────────────────────────────────────────────────────── */

function cleanup(bool $quiet = false): void
{
    global $db, $TMP, $NOTIF0;
    $pids = array_column(qall("SELECT id FROM dms_projects WHERE code LIKE 'DMST-%'"), 'id');
    q("DELETE FROM dms_intake_log WHERE workspace_id IS NULL AND message_id LIKE '%@dms-test.local'");
    if ($pids) {
        $in = implode(',', array_map(static fn($i) => "'" . $db->real_escape_string($i) . "'", $pids));
        $ws = array_column(qall("SELECT id FROM dms_workspaces WHERE project_id IN ($in)"), 'id');
        if ($ws) {
            $win = implode(',', array_map(static fn($i) => "'" . $db->real_escape_string($i) . "'", $ws));
            q("DELETE FROM dms_intake_log WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_intake_channels WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_documents WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_acl WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_folders WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_break_glass WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_quota_reservations WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_role_assignments WHERE workspace_id IN ($win)");
            q("DELETE FROM dms_workspaces WHERE id IN ($win)");
        }
        q("DELETE FROM dms_role_assignments WHERE project_id IN ($in)");
        q("DELETE FROM dms_projects WHERE id IN ($in)");
    }
    $uids = array_column(qall("SELECT id FROM users WHERE email LIKE '%@dms-test.local'"), 'id');
    if ($uids) {
        $uin = implode(',', array_map('intval', $uids));
        q("DELETE FROM dms_role_assignments WHERE user_id IN ($uin)");
        q("DELETE FROM dms_break_glass WHERE requester_id IN ($uin)");
        if (qall("SHOW TABLES LIKE 'dms_approvals'")) q("DELETE FROM dms_approvals WHERE requested_by IN ($uin) OR user_id IN ($uin)");
        q("DELETE FROM users WHERE id IN ($uin)");   // notifications cascade
    }
    // notifications our run sent to real (non-fixture) admins: break-glass, security alerts, quota
    if (isset($NOTIF0)) q("DELETE FROM dms_notifications WHERE id > ? AND kind IN ('break_glass','security_alert','quota','access')", [$NOTIF0]);
    if ($TMP && is_dir($TMP)) exec('rm -rf ' . escapeshellarg($TMP));
}

echo "DMS test suite — run $RUN, temp $TMP\n";
cleanup(true);   // leftovers from an aborted earlier run
foreach (['sess', 'storage/objects', 'files', 'meta'] as $d) if (!is_dir("$TMP/$d")) mkdir("$TMP/$d", 0700, true);
if (getenv('DMS_TEST_SHADOW_FIX')) { build_shadow(); echo "SHADOW MODE: API runs from a patched copy in $APP (known bugs fixed there only)\n"; }
$NOTIF0 = (int) q1('SELECT COALESCE(MAX(id),0) FROM dms_notifications');
$AUD0 = (int) q1('SELECT COALESCE(MAX(id),0) FROM dms_audit_log');

$fixtureUsers = [
    'sa1' => 'admin', 'sa2' => 'admin', 'fin_da' => 'user', 'fin_con' => 'user', 'fin_con2' => 'user', 'fin_view' => 'user',
    'hr_mem' => 'user', 'p2_da' => 'user', 'p2_mem' => 'user', 'outsider' => 'user', 'pa' => 'user', 'aud' => 'user',
    'multi' => 'user', 'rev' => 'user', 'gone' => 'user', 'pa2' => 'user',
];
$i = 0;
foreach ($fixtureUsers as $k => $role) {
    $i++;
    $email = "$k.$RUN@dms-test.local";
    q('INSERT INTO users (name, employee_id, email, password, department, role) VALUES (?,?,?,?,?,?)',
      ["DMS Test " . $k, "DMST$RUN" . sprintf('%02d', $i), $email, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'Test', $role]);
    $USERS[$k] = (int) $db->insert_id;
}
$EMAIL = static fn(string $k): string => "$k.$RUN@dms-test.local";
// sa1 is a long-standing Super Admin (the 7-day rule blocks new admins from granting, requesting or approving
// break-glass); sa2 stays brand new so test 5 can show that a new admin cannot approve. Fixture accounts have no
// created_by / role_changed_by, so no two of them share an account lineage.
q('UPDATE users SET created_at = NOW() - INTERVAL 30 DAY, role_changed_at = NULL, created_by = NULL, role_changed_by = NULL WHERE id = ?', [$USERS['sa1']]);

$fx = static function (array $r, string $what): array {
    if ($r['status'] !== 200) { fwrite(STDERR, "FIXTURE FAILED: $what → HTTP {$r['status']} {$r['body']}\n{$r['stderr']}\n"); cleanup(); exit(2); }
    return $r['json'] ?? [];
};
$P1 = $fx(admin('sa1', 'create_project', [], ['code' => "DMST-$RUN-1", 'name' => 'DMS test project one', 'quota_gb' => '1']), 'create P1')['id'];
$P2 = $fx(admin('sa1', 'create_project', [], ['code' => "DMST-$RUN-2", 'name' => 'DMS test project two', 'quota_gb' => '1']), 'create P2')['id'];
$WS_FIN = $fx(admin('sa1', 'create_workspace', [], ['project_id' => $P1, 'department' => 'Finance', 'quota_gb' => '0.25']), 'ws P1/Finance')['id'];
$WS_HR  = $fx(admin('sa1', 'create_workspace', [], ['project_id' => $P1, 'department' => 'HR', 'quota_gb' => '0.25']), 'ws P1/HR')['id'];
$WS_P2F = $fx(admin('sa1', 'create_workspace', [], ['project_id' => $P2, 'department' => 'Finance', 'quota_gb' => '0.25']), 'ws P2/Finance')['id'];
// Dept Admins are appointed by a real Project Admin of the project, never by a Super Admin directly
$fx(admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['pa'], 'project_id' => $P1]), 'project_admin');
$fx(admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['pa2'], 'project_id' => $P2]), 'project_admin P2');
foreach ([['fin_da', $WS_FIN, 'pa'], ['multi', $WS_FIN, 'pa'], ['multi', $WS_HR, 'pa'], ['p2_da', $WS_P2F, 'pa2']] as [$k, $ws, $by]) {
    $fx(admin($by, 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS[$k], 'workspace_id' => $ws]), "dept_admin $k");
}
$fx(admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $USERS['aud'], 'project_id' => '']), 'auditor');
foreach ([['fin_con', $WS_FIN, 'contributor'], ['fin_con2', $WS_FIN, 'contributor'], ['fin_view', $WS_FIN, 'viewer'],
          ['rev', $WS_FIN, 'contributor'], ['gone', $WS_FIN, 'contributor'], ['hr_mem', $WS_HR, 'contributor'],
          ['p2_mem', $WS_P2F, 'contributor']] as [$k, $ws, $role]) {
    $fx(post($ws === $WS_FIN ? 'fin_da' : ($ws === $WS_HR ? 'pa' : 'pa2'), 'member_add', ['workspace_id' => $ws, 'role' => $role, 'who' => $EMAIL($k)]), "member $k");
}
// folder ids straight from the DB (the fixture must not depend on the permission code under test)
$roots = [];
foreach ([$WS_FIN, $WS_HR, $WS_P2F] as $ws) $roots[$ws] = q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL', [$ws]);
$sub = static fn(string $wsId, string $name): string => (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id = ? AND name = ?', [$wsId, $roots[$wsId], $name]);
$FIN_ROOT = $roots[$WS_FIN]; $HR_ROOT = $roots[$WS_HR]; $P2F_ROOT = $roots[$WS_P2F];
$FC = $sub($WS_FIN, 'Contracts');
$HRC = $sub($WS_HR, 'Contracts');

$MARK = 'PLAINTEXT-MARKER-' . $RUN . '-confidential-budget-figures';
$D_CONTENT = pdf($MARK);
$D_NAME = "Budget-Secret-$RUN.pdf";
$D = $fx(upload('fin_con', $FC, $D_NAME, $D_CONTENT, ['title' => 'Budget secret']), 'upload D')['document_id'];
$HR_DOC = $fx(upload('hr_mem', $HRC, "HR-Roster-$RUN.pdf", pdf('hr roster')), 'upload HR doc')['document_id'];
echo "fixture ready: users " . implode(',', array_map(static fn($k, $v) => "$k=$v", array_keys($USERS), $USERS)) . "\n\n";

/* ══ 1. cross-department isolation inside a project ══════════════════════════ */
test(1, 'P1/HR member cannot reach a P1/Finance document (404 everywhere + denied audit)', function () use ($D, $D_NAME, $FC, $FIN_ROOT, $HRC, $WS_FIN, $USERS, $AUD0) {
    $before = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND user_id = ? AND result = 'denied' AND object_id = ?", [$AUD0, $USERS['hr_mem'], $D]);
    $calls = [
        'list folder'   => api('hr_mem', 'list', ['folder_id' => $FC]),
        'list root'     => api('hr_mem', 'list', ['folder_id' => $FIN_ROOT]),
        'doc'           => api('hr_mem', 'doc', ['id' => $D]),
        'download'      => api('hr_mem', 'download', ['id' => $D]),
        'preview'       => api('hr_mem', 'preview', ['id' => $D]),
        'doc_history'   => api('hr_mem', 'doc_history', ['id' => $D]),
        'rename_doc'    => post('hr_mem', 'rename_doc', ['id' => $D, 'name' => 'pwned.pdf']),
        'delete_doc'    => post('hr_mem', 'delete_doc', ['id' => $D]),
        'move_doc'      => post('hr_mem', 'move_doc', ['id' => $D, 'target_id' => $HRC]),
        'update_meta'   => post('hr_mem', 'update_meta', ['id' => $D, 'title' => 'pwned']),
        'checkout'      => post('hr_mem', 'checkout', ['id' => $D]),
        'new version'   => upload('hr_mem', null, $D_NAME, pdf('evil'), ['document_id' => $D]),
        'upload into'   => upload('hr_mem', $FC, 'drop.pdf', pdf('drop')),
    ];
    foreach ($calls as $what => $r) {
        expect($r, 404, "hr_mem $what");
        check(!str_contains($r['body'], $D_NAME) && !str_contains($r['body'], 'Budget'), "hr_mem $what response leaks the file name", $r);
    }
    $after = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND user_id = ? AND result = 'denied' AND object_id = ?", [$AUD0, $USERS['hr_mem'], $D]);
    check($after - $before >= 10, 'a denied audit row per document attempt (>=10)', "new denied rows=" . ($after - $before));
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND user_id = ? AND result = 'denied' AND object_id = ?", [$AUD0, $USERS['hr_mem'], $FC]) >= 1, 'denied audit row for the folder listing');
    $row = qall('SELECT name, deleted_at, folder_id, title, locked_by FROM dms_documents WHERE id = ?', [$D])[0];
    check($row['name'] === $D_NAME && $row['deleted_at'] === null && $row['folder_id'] === $FC && $row['title'] === 'Budget secret' && $row['locked_by'] === null, 'document untouched', $row);
    check((int) q1('SELECT COUNT(*) FROM dms_versions WHERE document_id = ?', [$D]) === 1, 'no version was added');
});

/* ══ 2. same department name, different project ═════════════════════════════ */
test(2, 'P2/Finance members cannot see P1/Finance (same department name)', function () use ($D, $FC, $FIN_ROOT, $WS_FIN, $D_NAME) {
    foreach (['p2_mem', 'p2_da'] as $k) {
        expect(api($k, 'doc', ['id' => $D]), 404, "$k doc");
        expect(api($k, 'download', ['id' => $D]), 404, "$k download");
        expect(api($k, 'list', ['folder_id' => $FC]), 404, "$k list P1/Finance folder");
        expect(api($k, 'list', ['folder_id' => $FIN_ROOT]), 404, "$k list P1/Finance root");
        expect(api($k, 'recycle', ['workspace_id' => $WS_FIN]), 404, "$k recycle bin of P1/Finance");
        expect(api($k, 'members', ['workspace_id' => $WS_FIN]), 404, "$k members of P1/Finance");
        expect(post($k, 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => 'x']), 404, "$k mkdir in P1/Finance");
        $ws = api($k, 'workspaces');
        check(!in_array($WS_FIN, array_column($ws['json']['workspaces'] ?? [], 'id'), true), "$k workspace list excludes P1/Finance", $ws);
        $s = api($k, 'search', ['q' => $D_NAME]);
        check($s['status'] === 200 && ($s['json']['results'] ?? null) === [], "$k search by name returns nothing", $s);
    }
});

/* ══ 3. search / listing never leak ═════════════════════════════════════════ */
test(3, 'Search and folder listing never leak another workspace', function () use ($D, $D_NAME, $FC, $HR_ROOT, $WS_FIN, $FIN_ROOT, $RUN) {
    foreach (['q' => $D_NAME, 'q2' => 'Budget', 'q3' => 'secret', 'q4' => 'pdf', 'q5' => $RUN] as $q) {
        $s = api('hr_mem', 'search', ['q' => $q]);
        expect($s, 200, "hr_mem search '$q'");
        $ids = array_column($s['json']['results'] ?? [], 'id');
        check(!in_array($D, $ids, true) && !str_contains($s['body'], $D_NAME), "hr_mem search '$q' does not return the Finance file", $s);
        $s = api('hr_mem', 'search', ['q' => $q, 'workspace_id' => $WS_FIN]);
        check($s['status'] === 200 && ($s['json']['results'] ?? null) === [], "hr_mem search '$q' scoped to P1/Finance is empty", $s);
    }
    $s = api('outsider', 'search', ['q' => $D_NAME]);
    check($s['status'] === 200 && ($s['json']['results'] ?? null) === [], 'outsider search empty', $s);
    $ws = api('outsider', 'workspaces');
    check($ws['status'] === 200 && ($ws['json']['workspaces'] ?? null) === [], 'outsider sees no workspaces', $ws);
    // positive control: the owner finds it
    $s = api('fin_con', 'search', ['q' => $D_NAME]);
    check(in_array($D, array_column($s['json']['results'] ?? [], 'id'), true), 'fin_con finds own file by name (control)', $s);
    // listing of the HR root shows only HR things
    $l = api('hr_mem', 'list', ['folder_id' => $HR_ROOT]);
    expect($l, 200, 'hr_mem lists HR root');
    check(!str_contains($l['body'], $FC) && !str_contains($l['body'], $FIN_ROOT) && !str_contains($l['body'], 'Budget'), 'HR listing has no Finance ids/names', $l);
    $ws = api('hr_mem', 'workspaces');
    check(!in_array($WS_FIN, array_column($ws['json']['workspaces'] ?? [], 'id'), true), 'hr_mem workspace list excludes P1/Finance', $ws);
    foreach (['recycle', 'quota', 'members'] as $a) expect(api('hr_mem', $a, ['workspace_id' => $WS_FIN]), 404, "hr_mem $a on P1/Finance");
    expect(api('hr_mem', 'acl', ['folder_id' => $FC]), 404, 'hr_mem acl of Finance folder');
    expect(api('hr_mem', 'upload_check', ['folder_id' => $FC, 'name' => 'a.pdf', 'size' => 10]), 404, 'hr_mem upload_check into Finance');
    // garbage / non-uuid ids are 404 too, never 500
    foreach (["' OR 1=1 --", '../../etc/passwd', str_repeat('a', 500), '00000000-0000-4000-8000-000000000000'] as $bad) {
        expect(api('hr_mem', 'doc', ['id' => $bad]), 404, 'doc with bogus id ' . mb_substr($bad, 0, 20));
        expect(api('hr_mem', 'list', ['folder_id' => $bad]), 404, 'list with bogus id ' . mb_substr($bad, 0, 20));
    }
});

/* ══ 4. role limits inside the workspace ════════════════════════════════════ */
test(4, 'Viewer cannot write; contributor cannot touch others\' files or purge', function () use ($D, $D_NAME, $FC, $FIN_ROOT) {
    expect(upload('fin_view', $FC, 'viewer.pdf', pdf('viewer')), 404, 'viewer upload');
    expect(post('fin_view', 'delete_doc', ['id' => $D]), 404, 'viewer delete');
    expect(post('fin_view', 'rename_doc', ['id' => $D, 'name' => 'v.pdf']), 404, 'viewer rename');
    expect(post('fin_view', 'mkdir', ['parent_id' => $FC, 'name' => 'viewerdir']), 404, 'viewer mkdir');
    expect(post('fin_view', 'move_doc', ['id' => $D, 'target_id' => $FIN_ROOT]), 404, 'viewer move');
    expect(upload('fin_view', null, $D_NAME, pdf('v2'), ['document_id' => $D]), 404, 'viewer new version');
    expect(api('fin_view', 'doc', ['id' => $D]), 200, 'viewer can view (control)');
    expect(api('fin_view', 'download', ['id' => $D]), 200, 'viewer can download internal file (control)');

    expect(post('fin_con2', 'delete_doc', ['id' => $D]), 404, "contributor deletes another's file");
    expect(post('fin_con2', 'rename_doc', ['id' => $D, 'name' => 'mine.pdf']), 404, "contributor renames another's file");
    expect(post('fin_con2', 'move_doc', ['id' => $D, 'target_id' => $FIN_ROOT]), 404, "contributor moves another's file");
    expect(post('fin_con2', 'acl_set', ['folder_id' => $FC, 'principal_type' => 'role', 'principal' => 'viewer', 'effect' => 'deny', 'perms' => ['VIEW']]), 404, 'contributor changes permissions');
    expect(post('fin_con2', 'member_add', ['workspace_id' => qall('SELECT workspace_id FROM dms_folders WHERE id = ?', [$FC])[0]['workspace_id'], 'role' => 'dept_admin', 'who' => 'x']), 404, 'contributor adds a member');
    check(qall('SELECT deleted_at FROM dms_documents WHERE id = ?', [$D])[0]['deleted_at'] === null, 'document still alive');

    $t = upload('fin_con', $FC, 'tmp-delete.pdf', pdf('tmp delete'));
    expect($t, 200, 'contributor uploads');
    $tid = $t['json']['document_id'] ?? '';
    expect(post('fin_con', 'delete_doc', ['id' => $tid]), 200, 'contributor deletes own file (to bin)');
    expect(post('fin_con', 'purge', ['id' => $tid, 'type' => 'document']), 404, 'contributor purges');
    expect(post('fin_con2', 'restore', ['id' => $tid, 'type' => 'document']), 404, 'contributor restores');
    check((int) q1('SELECT COUNT(*) FROM dms_documents WHERE id = ?', [$tid]) === 1, 'file still in the bin after refused purge');
    expect(post('fin_da', 'purge', ['id' => $tid, 'type' => 'document']), 200, 'dept admin purges (control)');
    check((int) q1('SELECT COUNT(*) FROM dms_documents WHERE id = ?', [$tid]) === 0, 'purged row is gone');
});

/* ══ 5. super admin + break-glass ═══════════════════════════════════════════ */
test(5, 'Super Admin reads content only through approved, time-bound break-glass', function () use ($D, $D_CONTENT, $FC, $WS_FIN, $USERS, $AUD0) {
    expect(api('sa1', 'download', ['id' => $D]), 404, 'super admin download without break-glass');
    expect(api('sa1', 'doc', ['id' => $D]), 404, 'super admin doc without break-glass');
    expect(api('sa1', 'list', ['folder_id' => $FC]), 404, 'super admin list without break-glass');
    $s = api('sa1', 'search', ['q' => 'Budget']);
    check(($s['json']['results'] ?? null) === [], 'super admin search empty', $s);
    $r = admin('sa1', 'bg_request', [], ['workspace_id' => $WS_FIN, 'reason' => 'short']);
    expect($r, 422, 'break-glass with a too-short reason');
    $r = admin('sa1', 'bg_request', [], ['workspace_id' => $WS_FIN, 'reason' => 'Vigilance case VC-2026-117: need to inspect the budget file for the inquiry officer.']);
    expect($r, 200, 'break-glass request');
    $bg = $r['json']['id'] ?? '';
    expect(admin('fin_da', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']), 404, 'non-super approves');
    expect(admin('sa1', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']), 403, 'requester approves own request');
    expect(api('sa1', 'download', ['id' => $D]), 404, 'still no access while pending');
    // a brand-new admin account cannot approve (blocks "create a second admin and approve yourself")
    expect(admin('sa2', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']), 403, 'admin of under 7 days cannot approve');
    q('UPDATE users SET created_at = NOW() - INTERVAL 30 DAY, role_changed_at = NULL WHERE id = ?', [$USERS['sa2']]);
    expect(admin('sa2', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']), 200, 'second super admin approves');
    $dl = api('sa1', 'download', ['id' => $D]);
    expect($dl, 200, 'super admin download under break-glass');
    check($dl['body'] === $D_CONTENT, 'downloaded bytes are the original file');
    expect(api('sa2', 'download', ['id' => $D]), 404, 'approver has no access (grant is for the requester only)');
    expect(upload('sa1', $FC, 'it.pdf', pdf('it')), 404, 'break-glass is read-only: upload refused');
    expect(post('sa1', 'delete_doc', ['id' => $D]), 404, 'break-glass is read-only: delete refused');
    $n = (int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'break_glass'", [$USERS['fin_da']]);
    check($n >= 1, 'dept admin was notified', "notifications=$n");
    foreach (['BREAK_GLASS_REQUEST', 'BREAK_GLASS_APPROVED'] as $a) {
        check((int) q1('SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = ? AND workspace_id = ?', [$AUD0, $a, $WS_FIN]) === 1, "audit has $a");
    }
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'download' AND user_id = ? AND result = 'success' AND detail LIKE '%BREAK-GLASS%'", [$AUD0, $USERS['sa1']]) >= 1, 'download audit row is marked BREAK-GLASS');
    q('UPDATE dms_break_glass SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$bg]);
    expect(api('sa1', 'download', ['id' => $D]), 404, 'after expiry: download');
    expect(api('sa1', 'doc', ['id' => $D]), 404, 'after expiry: doc');
    expect(admin('sa2', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']), 404, 'an approved request cannot be re-approved');
});

/* ══ 6. project admin policy ════════════════════════════════════════════════ */
test(6, 'Project Admin: no content by default; read-only when policy is on', function () use ($D, $D_CONTENT, $FC, $P1, $P2, $HR_DOC) {
    expect(api('pa', 'doc', ['id' => $D]), 404, 'policy off: doc');
    expect(api('pa', 'download', ['id' => $D]), 404, 'policy off: download');
    expect(api('pa', 'list', ['folder_id' => $FC]), 404, 'policy off: list');
    expect(admin('pa', 'update_project', [], ['id' => $P1, 'project_admin_reads_content' => '1']), 404, 'project admin cannot switch the policy on himself');
    check((int) q1('SELECT project_admin_reads_content FROM dms_projects WHERE id = ?', [$P1]) === 0, 'policy still off');
    expect(admin('sa1', 'update_project', [], ['id' => $P1, 'project_admin_reads_content' => '1']), 200, 'super admin turns the policy on');
    expect(api('pa', 'doc', ['id' => $D]), 200, 'policy on: doc');
    $dl = api('pa', 'download', ['id' => $D]);
    expect($dl, 200, 'policy on: download');
    check($dl['body'] === $D_CONTENT, 'policy on: right bytes');
    expect(api('pa', 'doc', ['id' => $HR_DOC]), 200, 'policy on: other workspaces of the same project too');
    expect(upload('pa', $FC, 'pa.pdf', pdf('pa')), 404, 'policy on: upload refused');
    expect(post('pa', 'mkdir', ['parent_id' => $FC, 'name' => 'padir']), 404, 'policy on: mkdir refused');
    expect(post('pa', 'delete_doc', ['id' => $D]), 404, 'policy on: delete refused');
    expect(post('pa', 'rename_doc', ['id' => $D, 'name' => 'pa.pdf']), 404, 'policy on: rename refused');
    expect(admin('sa1', 'update_project', [], ['id' => $P1, 'project_admin_reads_content' => '0']), 200, 'policy back off');
    expect(api('pa', 'doc', ['id' => $D]), 404, 'policy off again: doc');
    expect(api('aud', 'doc', ['id' => $D]), 404, 'auditor reads no content');
    expect(api('aud', 'download', ['id' => $D]), 404, 'auditor downloads no content');
});

/* ══ 7. ACL: deny, inheritance, moves ═══════════════════════════════════════ */
test(7, 'Explicit DENY beats allow; inherit_perms=0; moving under a denied folder', function () use ($FIN_ROOT, $USERS) {
    $mk = static fn(?string $parent, string $name) => post('fin_da', 'mkdir', ['parent_id' => (string) $parent, 'name' => $name])['json']['id'] ?? null;
    $S = $mk($FIN_ROOT, 'Secret');
    $I = $S ? $mk($S, 'Inner') : null;
    if (!check($S && $I, 'dept admin can create folders Secret and Secret/Inner')) return;
    $in = upload('fin_da', $I, 'inner.pdf', pdf('inner'));
    $innerDoc = $in['json']['document_id'] ?? '';
    expect(api('fin_con', 'list', ['folder_id' => $I]), 200, 'contributor sees Inner before the deny (control)');
    expect(post('fin_da', 'acl_set', ['folder_id' => $S, 'principal_type' => 'role', 'principal' => 'contributor', 'effect' => 'deny', 'perms' => ['VIEW']]), 200, 'deny VIEW to contributors on Secret');
    expect(post('fin_da', 'acl_set', ['folder_id' => $I, 'principal_type' => 'user', 'principal' => (string) $USERS['fin_con'], 'effect' => 'allow', 'perms' => ['VIEW', 'PREVIEW', 'DOWNLOAD', 'UPLOAD']]), 200, 'explicit user ALLOW on Inner');
    expect(api('fin_con', 'list', ['folder_id' => $S]), 404, 'contributor list Secret');
    expect(api('fin_con', 'list', ['folder_id' => $I]), 404, 'contributor list Inner (deny inherited, beats user allow)');
    expect(api('fin_con', 'doc', ['id' => $innerDoc]), 404, 'contributor doc inside denied subtree');
    expect(upload('fin_con', $I, 'sneak.pdf', pdf('sneak')), 404, 'contributor upload into denied subtree');
    $s = api('fin_con', 'search', ['q' => 'inner']);
    check(!in_array($innerDoc, array_column($s['json']['results'] ?? [], 'id'), true), 'search hides denied file', $s);
    $root = api('fin_con', 'list', ['folder_id' => $FIN_ROOT]);
    check(!in_array($S, array_column($root['json']['folders'] ?? [], 'id'), true), 'root listing hides Secret from contributor', $root);
    expect(api('fin_view', 'list', ['folder_id' => $S]), 200, 'viewer (not denied) still sees Secret');
    expect(api('fin_da', 'list', ['folder_id' => $I]), 200, 'dept admin is never locked out');

    $P = $mk($FIN_ROOT, 'Private');
    expect(post('fin_da', 'set_inherit', ['id' => $P, 'inherit' => '0']), 200, 'break inheritance on Private');
    expect(api('fin_con', 'list', ['folder_id' => $P]), 404, 'inherit_perms=0 hides Private from contributor');
    expect(api('fin_view', 'list', ['folder_id' => $P]), 404, 'inherit_perms=0 hides Private from viewer');
    expect(api('fin_da', 'list', ['folder_id' => $P]), 200, 'dept admin still sees Private');
    $root = api('fin_con', 'list', ['folder_id' => $FIN_ROOT]);
    check(!in_array($P, array_column($root['json']['folders'] ?? [], 'id'), true), 'root listing hides Private', $root);
    expect(post('fin_da', 'acl_set', ['folder_id' => $P, 'principal_type' => 'user', 'principal' => (string) $USERS['fin_view'], 'effect' => 'allow', 'perms' => ['VIEW']]), 200, 'allow one viewer into Private');
    expect(api('fin_view', 'list', ['folder_id' => $P]), 200, 'explicitly allowed viewer sees Private');
    expect(upload('fin_view', $P, 'x.pdf', pdf('x')), 404, '...but VIEW only, no upload');

    $M = $mk($FIN_ROOT, 'Movable');
    $m = upload('fin_con', $M, 'movable.pdf', pdf('movable'));
    $mdoc = $m['json']['document_id'] ?? '';
    expect(api('fin_con', 'list', ['folder_id' => $M]), 200, 'contributor sees Movable before the move (control)');
    expect(post('fin_da', 'move_folder', ['id' => $M, 'target_id' => $S]), 200, 'dept admin moves Movable under Secret');
    expect(api('fin_con', 'list', ['folder_id' => $M]), 404, 'access to moved folder removed');
    expect(api('fin_con', 'doc', ['id' => $mdoc]), 404, 'access to file in moved folder removed (even own file)');
    expect(api('fin_con', 'download', ['id' => $mdoc]), 404, 'download of moved file refused');
    // a contributor must not be able to move a folder out of a denied area either
    expect(post('fin_con', 'move_folder', ['id' => $M, 'target_id' => $FIN_ROOT]), 404, 'contributor cannot move it back out');
    expect(post('fin_con', 'acl_remove', ['folder_id' => $S, 'id' => '1']), 404, 'contributor cannot remove ACL entries');
});

/* ══ 8. restricted documents ════════════════════════════════════════════════ */
test(8, 'Restricted: only the Dept Admin can preview or download', function () use ($FC) {
    $content = pdf('restricted plan ' . bin2hex(random_bytes(4)));
    $r = upload('fin_con', $FC, 'Restricted-Plan.pdf', $content, ['classification' => 'restricted']);
    expect($r, 200, 'upload restricted');
    $R = $r['json']['document_id'] ?? '';
    check(q1('SELECT classification FROM dms_documents WHERE id = ?', [$R]) === 'restricted', 'stored as restricted');
    foreach (['fin_con', 'fin_view', 'fin_con2'] as $k) {
        // a browser preview hands over the whole file, so Restricted means no preview either
        $p = api($k, 'preview', ['id' => $R]);
        expect($p, 404, "$k preview");
        check(!str_contains($p['body'], 'restricted plan'), "$k preview leaks no bytes");
        expect(api($k, 'doc', ['id' => $R]), 200, "$k still sees the document's details");
        expect(api($k, 'download', ['id' => $R]), 404, "$k download");
        expect(api($k, 'download', ['id' => $R, 'version_id' => q1('SELECT current_version_id FROM dms_documents WHERE id = ?', [$R])]), 404, "$k download with explicit version_id");
    }
    expect(api('fin_da', 'preview', ['id' => $R]), 200, 'dept admin preview');
    $d = api('fin_da', 'download', ['id' => $R]);
    expect($d, 200, 'dept admin download');
    check($d['body'] === $content, 'dept admin gets the bytes');
    // the owner cannot quietly lower the classification to get the download back
    expect(post('fin_con', 'update_meta', ['id' => $R, 'classification' => 'internal']), 403, 'contributor lowers classification');
    check(q1('SELECT classification FROM dms_documents WHERE id = ?', [$R]) === 'restricted', 'still restricted');
});

/* ══ 9. upload validation ═══════════════════════════════════════════════════ */
test(9, 'Upload validation: type sniffing, macros, names, size, zip bomb', function () use ($FC, $TMP) {
    $before = (int) q1('SELECT COUNT(*) FROM dms_documents WHERE folder_id = ?', [$FC]);
    $exe = "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00" . str_repeat("\x00", 44) . "\x80\x00\x00\x00" . str_repeat("\x00", 64) . "PE\x00\x00L\x01" . str_repeat("\x00", 200);
    expect(upload('fin_con', $FC, 'invoice.pdf', $exe), 422, '.exe renamed to .pdf');
    expect(upload('fin_con', $FC, 'setup.exe', $exe), 422, '.exe');
    expect(upload('fin_con', $FC, 'report.docm', ooxml()), 422, '.docm extension');
    expect(upload('fin_con', $FC, 'macro.docx', ooxml(['word/vbaProject.bin' => str_repeat("\xd0\xcf\x11\xe0", 64)])), 422, 'docx with vbaProject.bin');
    expect(upload('fin_con', $FC, 'macro2.xlsx', ooxml(['xl/VBAPROJECT.BIN' => 'x'])), 422, 'xlsx with upper-case VBAPROJECT.BIN');
    expect(upload('fin_con', $FC, 'nocontent.docx', ooxml([], false)), 422, 'zip without [Content_Types].xml');
    expect(upload('fin_con', $FC, 'notzip.docx', pdf('not a zip')), 422, 'pdf renamed docx');
    expect(upload('fin_con', $FC, 'invoice.php.pdf', pdf('php')), 422, 'double extension .php.pdf');
    expect(upload('fin_con', $FC, 'shell.phtml', "<?php system(\$_GET['c']);"), 422, '.phtml');
    expect(upload('fin_con', $FC, 'CON.pdf', pdf('con')), 422, 'reserved name CON.pdf');
    expect(upload('fin_con', $FC, 'lpt1.pdf', pdf('lpt')), 422, 'reserved name lpt1.pdf');
    expect(upload('fin_con', $FC, '..\\trav.pdf', pdf('trav')), 422, 'backslash traversal ..\\trav.pdf');
    expect(upload('fin_con', $FC, '.hidden.pdf', pdf('hidden')), 422, 'leading dot');
    expect(upload('fin_con', $FC, "a\x00b.pdf", pdf('nul')), 422, 'NUL in name');
    expect(upload('fin_con', $FC, 'bin.txt', "abc\x00def"), 422, 'binary .txt');
    expect(upload('fin_con', $FC, 'empty.pdf', ''), 422, 'empty file');
    // "../x.pdf": the API must never store a name with a path in it (rejecting or reducing to the base name are both safe)
    $t = upload('fin_con', $FC, '../traversal-' . bin2hex(random_bytes(2)) . '.pdf', pdf('traversal'));
    $travId = $t['json']['document_id'] ?? '';
    if ($t['status'] === 200) {
        $nm = (string) q1('SELECT name FROM dms_documents WHERE id = ?', [$t['json']['document_id'] ?? '']);
        check(!str_contains($nm, '/') && !str_contains($nm, '..'), "'../x.pdf' stored without the path", $nm);
        note("'../x.pdf' is accepted and stored as '$nm' (basename) rather than rejected — safe, but not a rejection");
    } else {
        expect($t, 422, "'../x.pdf'");
    }
    expect(upload('fin_con', $FC, '../../../../etc/passwd', "root:x:0:0\n"), 422, '../../etc/passwd (no allowed extension)');
    // oversize: a sparse file just over the limit (50 MB default)
    $big = "$TMP/files/big.pdf";
    $fh = fopen($big, 'w'); fwrite($fh, "%PDF-1.4\n"); ftruncate($fh, 50 * 1024 * 1024 + 1); fclose($fh);
    $r = post('fin_con', 'upload', ['folder_id' => $FC], ['file' => ['name' => 'big.pdf', 'type' => 'application/pdf', 'tmp_name' => $big, 'error' => 0, 'size' => filesize($big)]]);
    expect($r, 422, 'file over the size limit');
    $r = post('fin_con', 'upload', ['folder_id' => $FC], ['file' => ['name' => 'big2.pdf', 'type' => 'application/pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]]);
    expect($r, 422, 'UPLOAD_ERR_INI_SIZE');
    $r = post('fin_con', 'upload', ['folder_id' => $FC], ['file' => ['name' => ['a.pdf', 'b.pdf'], 'type' => ['x', 'x'], 'tmp_name' => ['', ''], 'error' => [0, 0], 'size' => [1, 1]]]);
    expect($r, 422, 'multiple files in one field');
    $u = api('fin_con', 'upload_check', ['folder_id' => $FC, 'name' => 'tool.exe', 'size' => 100]);
    check($u['status'] === 200 && ($u['json']['ok'] ?? null) === false, 'pre-flight refuses .exe', $u);
    $u = api('fin_con', 'upload_check', ['folder_id' => $FC, 'name' => 'x.pdf', 'size' => 51 * 1024 * 1024]);
    check($u['status'] === 200 && ($u['json']['ok'] ?? null) === false, 'pre-flight refuses oversize', $u);
    // zip bomb: 7 × 50 MB of zeros compresses to a few hundred KB but expands to 350 MB (> 300 MB cap)
    $zeros = "$TMP/files/zeros.bin";
    $fh = fopen($zeros, 'w'); ftruncate($fh, 50 * 1024 * 1024); fclose($fh);
    $parts = [];
    for ($i = 0; $i < 7; $i++) $parts["word/media/blob$i.bin"] = [$zeros];
    $bomb = ooxml($parts);
    unlink($zeros);
    check(strlen($bomb) < 2 * 1024 * 1024, 'bomb is small on the wire', strlen($bomb));
    expect(upload('fin_con', $FC, 'bomb.docx', $bomb), 422, 'zip bomb docx');
    $after = (int) q1('SELECT COUNT(*) FROM dms_documents WHERE folder_id = ? AND id <> ?', [$FC, $travId]);
    check($after === $before, 'no document row was created by any rejected upload', "before=$before after=$after");
    $ok = upload('fin_con', $FC, 'clean-' . bin2hex(random_bytes(2)) . '.docx', ooxml());
    expect($ok, 200, 'a clean docx is accepted (control)');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    expect(upload('fin_con', $FC, 'pixel-' . bin2hex(random_bytes(2)) . '.png', $png), 200, 'a png is accepted (control)');
    expect(upload('fin_con', $FC, 'pixel.jpg', $png), 422, 'png renamed to .jpg');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'upload' AND result = 'denied' AND detail LIKE 'validation:%' AND id > ?", [$GLOBALS['AUD0']]) >= 10, 'rejected uploads are audited');
});

/* ══ 10. quota ══════════════════════════════════════════════════════════════ */
test(10, 'Quota: atomic reservation, 413 over quota, recycle bin counts, purge frees', function () use ($WS_P2F, $P2F_ROOT, $ROOT, $TMP, $ENV) {
    $ws = qall('SELECT used_bytes, reserved_bytes, quota_bytes FROM dms_workspaces WHERE id = ?', [$WS_P2F])[0];
    $origQuota = (int) $ws['quota_bytes'];
    $used = (int) $ws['used_bytes'];
    check((int) $ws['reserved_bytes'] === 0, 'no reservation left over from earlier uploads', $ws);
    q('UPDATE dms_workspaces SET quota_bytes = ? WHERE id = ?', [$used + 5000, $WS_P2F]);
    // race: two processes reserve 3000 B at the same instant; only 5000 B are free
    $start = microtime(true) + 0.6;
    $procs = [];
    for ($i = 0; $i < 2; $i++) {
        $procs[] = proc_open([PHP_BINARY, "$ROOT/dms/tests/reserve.php", "$TMP/sess", $WS_P2F, '3000', sprintf('%.6f', $start), $GLOBALS['APP']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], $ROOT, $ENV);
    }
    $wins = [];
    for ($i = 0; $i < 2; $i++) { $wins[] = trim(stream_get_contents($pipes[$i][1])); $e = stream_get_contents($pipes[$i][2]); proc_close($procs[$i]); $e = trim(preg_replace('/^.*Constant DMS_P_ALL already defined.*$/m', '', (string) $e)); if ($e !== '') note("reserve stderr: $e"); }
    sort($wins);
    check($wins === ['0', '1'], 'exactly one concurrent reservation wins', implode(',', $wins));
    check((int) q1('SELECT reserved_bytes FROM dms_workspaces WHERE id = ?', [$WS_P2F]) === 3000, 'reserved_bytes = 3000');
    q('UPDATE dms_workspaces SET reserved_bytes = 0 WHERE id = ?', [$WS_P2F]);

    expect(upload('p2_mem', $P2F_ROOT, 'too-big.pdf', pdf('big', 6000)), 413, 'upload larger than the space left');
    $a = upload('p2_mem', $P2F_ROOT, 'fits.pdf', pdf('fits', 3000));
    expect($a, 200, 'upload that fits');
    $aid = $a['json']['document_id'] ?? '';
    $size = (int) q1('SELECT size_bytes FROM dms_documents WHERE id = ?', [$aid]);
    check((int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$WS_P2F]) === $used + $size, 'used_bytes grew by the file size');
    check((int) q1('SELECT reserved_bytes FROM dms_workspaces WHERE id = ?', [$WS_P2F]) === 0, 'reservation released after commit');
    expect(upload('p2_mem', $P2F_ROOT, 'second.pdf', pdf('second', 3000)), 413, 'second upload over quota');
    $uc = api('p2_mem', 'upload_check', ['folder_id' => $P2F_ROOT, 'name' => 'second.pdf', 'size' => 3000]);
    check(($uc['json']['quota'] ?? false) === true, 'pre-flight reports quota', $uc);
    expect(post('p2_mem', 'delete_doc', ['id' => $aid]), 200, 'delete to recycle bin');
    check((int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$WS_P2F]) === $used + $size, 'recycle bin still counts');
    expect(upload('p2_mem', $P2F_ROOT, 'third.pdf', pdf('third', 3000)), 413, 'still over quota while the file is in the bin');
    $blob = q1('SELECT storage_key FROM dms_versions WHERE document_id = ?', [$aid]);
    expect(post('p2_da', 'purge', ['id' => $aid, 'type' => 'document']), 200, 'dept admin purges');
    check((int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$WS_P2F]) === $used, 'purge freed the space');
    check(!is_file("$TMP/storage/objects/" . substr($blob, 0, 2) . '/' . substr($blob, 2, 2) . "/$blob"), 'purged blob deleted from disk');
    expect(upload('p2_mem', $P2F_ROOT, 'fourth.pdf', pdf('fourth', 3000)), 200, 'upload works again after purge');
    $q = api('p2_mem', 'quota', ['workspace_id' => $WS_P2F]);
    expect($q, 200, 'quota endpoint for contributor');
    check(isset($q['json']['remaining']) && ($q['json']['largest'] ?? null) === null, 'contributor sees numbers, not file names', $q);
    expect(api('hr_mem', 'quota', ['workspace_id' => $WS_P2F]), 404, 'quota of another workspace');
    // a version restore also needs space
    q('UPDATE dms_workspaces SET quota_bytes = ? WHERE id = ?', [$origQuota, $WS_P2F]);
});

/* ══ 11. CSRF + methods ═════════════════════════════════════════════════════ */
test(11, 'CSRF and HTTP method enforcement', function () use ($FC, $P1, $WS_FIN, $D, $USERS) {
    expect(post('fin_con', 'mkdir', ['parent_id' => $FC, 'name' => 'csrf1'], [], ['csrf' => 'none']), 403, 'POST without token');
    expect(post('fin_con', 'mkdir', ['parent_id' => $FC, 'name' => 'csrf2'], [], ['csrf' => str_repeat('0', 64)]), 403, 'POST with wrong token');
    expect(post('fin_con', 'mkdir', ['parent_id' => $FC, 'name' => 'csrf3', '_csrf' => str_repeat('a', 64)], [], ['csrf' => 'none']), 403, 'POST with wrong _csrf field');
    expect(post('fin_con', 'delete_doc', ['id' => $D], [], ['csrf' => 'none']), 403, 'delete without token');
    expect(api('fin_con', 'mkdir', ['parent_id' => $FC, 'name' => 'csrf4']), 405, 'GET to a POST action');
    expect(api('fin_con', 'delete_doc', ['id' => $D]), 405, 'GET delete_doc');
    expect(post('fin_con', 'list', ['folder_id' => $FC]), 405, 'POST to a GET action');
    expect(api('fin_con', 'nonsense'), 400, 'unknown action');
    expect(admin('sa1', 'bg_request', [], ['workspace_id' => $WS_FIN, 'reason' => str_repeat('x', 40)], ['csrf' => 'none']), 403, 'admin API POST without token');
    expect(admin('sa1', 'update_project', ['id' => $P1, 'project_admin_reads_content' => '1']), 405, 'admin API GET to POST action');
    check((int) q1("SELECT COUNT(*) FROM dms_folders WHERE parent_id = ? AND name LIKE 'csrf%'", [$FC]) === 0, 'nothing was created');
    check((int) q1('SELECT project_admin_reads_content FROM dms_projects WHERE id = ?', [$P1]) === 0, 'policy unchanged');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'csrf_rejected' AND id > ?", [$GLOBALS['AUD0']]) >= 4, 'CSRF refusals audited');
    // session: not signed in, idle timeout
    expect(api(null, 'workspaces'), 401, 'no session');
    expect(api('fin_con', 'workspaces', [], null, [], ['last_seen' => time() - 16 * 60]), 401, 'idle for 16 minutes');
    expect(admin(null, 'overview'), 401, 'admin API without session');
});

/* ══ 12. revocation ═════════════════════════════════════════════════════════ */
test(12, 'Removing a member / deleting a user takes effect on the next request', function () use ($FC, $D, $WS_FIN, $USERS) {
    expect(api('rev', 'list', ['folder_id' => $FC]), 200, 'member lists (control)');
    $c = post('rev', 'checkout', ['id' => $D]);
    expect($c, 200, 'member checks out a file');
    $m = api('fin_da', 'members', ['workspace_id' => $WS_FIN]);
    $aid = null;
    foreach ($m['json']['members'] ?? [] as $row) if ((int) $row['user_id'] === $USERS['rev']) $aid = $row['id'];
    check($aid !== null, 'assignment found in members list', $m);
    expect(post('fin_da', 'member_remove', ['id' => (string) $aid]), 200, 'dept admin removes the member');
    expect(api('rev', 'list', ['folder_id' => $FC]), 404, 'removed member: list');
    expect(api('rev', 'doc', ['id' => $D]), 404, 'removed member: doc');
    expect(api('rev', 'download', ['id' => $D]), 404, 'removed member: download');
    $ws = api('rev', 'workspaces');
    check(($ws['json']['workspaces'] ?? null) === [], 'removed member: no workspaces', $ws);
    check(q1('SELECT locked_by FROM dms_documents WHERE id = ?', [$D]) === null, "removed member's checkout was released");
    // a dept admin cannot remove another dept admin (only project admin / super admin)
    $da = null;
    foreach ($m['json']['members'] ?? [] as $row) if ((int) $row['user_id'] === $USERS['multi']) $da = $row['id'];
    expect(post('fin_da', 'member_remove', ['id' => (string) $da]), 404, 'dept admin removes a fellow dept admin');

    expect(api('gone', 'list', ['folder_id' => $FC]), 200, 'user lists (control)');
    q('DELETE FROM users WHERE id = ?', [$USERS['gone']]);
    expect(api('gone', 'list', ['folder_id' => $FC]), 401, 'deleted user: list');
    expect(api('gone', 'doc', ['id' => $D]), 401, 'deleted user: doc');
    expect(post('gone', 'mkdir', ['parent_id' => $FC, 'name' => 'ghost']), 401, 'deleted user: POST');
});

/* ══ 13. audit chain ════════════════════════════════════════════════════════ */
test(13, 'Audit chain verifies and the log is append-only', function () use ($D) {
    $v = admin('aud', 'audit_verify');
    expect($v, 200, 'auditor verifies the chain');
    check(($v['json']['ok'] ?? false) === true && ($v['json']['checked'] ?? 0) > 50, 'chain intact', $v);
    $id = (int) q1('SELECT MAX(id) FROM dms_audit_log');
    foreach (["UPDATE dms_audit_log SET detail = 'tampered' WHERE id = $id", "UPDATE dms_audit_log SET result = 'success' WHERE result = 'denied'",
              "DELETE FROM dms_audit_log WHERE id = $id"] as $sql) {
        $err = null;
        try { q($sql); } catch (mysqli_sql_exception $e) { $err = $e->getMessage(); }
        check($err !== null && str_contains($err, 'append-only'), 'refused: ' . substr($sql, 0, 40), $err ?? 'statement succeeded');
    }
    $v = admin('aud', 'audit_verify');
    check(($v['json']['ok'] ?? false) === true, 'chain still intact after tamper attempts', $v);
    $a = admin('aud', 'audit', ['object_id' => $D]);
    expect($a, 200, 'auditor reads the log');
    check(count($a['json']['rows'] ?? []) > 0, 'rows for the document', $a);
    expect(admin('fin_con', 'audit'), 404, 'contributor reads the log');
    expect(admin('fin_da', 'audit_export'), 404, 'dept admin exports the log');
    expect(admin('fin_con', 'audit_verify'), 404, 'contributor verifies');
    $e = admin('aud', 'audit_export', ['object_id' => $D]);
    expect($e, 200, 'auditor exports CSV');
    check(str_starts_with($e['body'], 'id,'), 'CSV header', mb_substr($e['body'], 0, 80));
});

/* ══ 14. encryption at rest ═════════════════════════════════════════════════ */
test(14, 'Blobs are encrypted; a tampered blob fails closed', function () use ($TMP, $MARK) {
    $c = pdf($MARK . '-enc');
    $up = upload('fin_con', $GLOBALS['FC'], 'enc-' . bin2hex(random_bytes(2)) . '.pdf', $c);
    expect($up, 200, 'upload');
    $id = $up['json']['document_id'] ?? '';
    $key = (string) q1('SELECT v.storage_key FROM dms_versions v JOIN dms_documents d ON d.current_version_id = v.id WHERE d.id = ?', [$id]);
    $path = "$TMP/storage/objects/" . substr($key, 0, 2) . '/' . substr($key, 2, 2) . "/$key";
    check(is_file($path), 'blob exists under a random name', $path);
    $blob = (string) @file_get_contents($path);
    check($blob !== '' && !str_contains($blob, $MARK) && !str_contains($blob, '%PDF'), 'blob does not contain the plaintext');
    check(str_starts_with($blob, 'DMS2'), 'blob has the chunked DMS2 envelope header');
    check((fileperms($path) & 0777) === 0600, 'blob is 0600', decoct(fileperms($path) & 0777));
    $wrapped = (string) q1('SELECT wrapped_dek FROM dms_versions WHERE storage_key = ?', [$key]);
    check(strlen($wrapped) === 8 + 12 + 16 + 32 && str_starts_with($wrapped, "DMSK\x01\x02k1"), 'DEK stored wrapped (key id header + iv+tag+ct)', strlen($wrapped));
    $ok = api('fin_con', 'download', ['id' => $id]);
    check($ok['status'] === 200 && $ok['body'] === $c, 'download decrypts (control)', $ok);
    $t = $blob;
    $pos = strlen($t) - 10;
    $t[$pos] = chr(ord($t[$pos]) ^ 0x01);
    file_put_contents($path, $t);
    $bad = api('fin_con', 'download', ['id' => $id]);
    expect($bad, 500, 'download of tampered blob');
    check(!str_contains($bad['body'], $MARK) && !str_contains($bad['body'], '%PDF'), 'no plaintext in the error response', $bad);
    $pv = api('fin_con', 'preview', ['id' => $id]);
    expect($pv, 500, 'preview of tampered blob');
    check(!str_contains($pv['body'], $MARK), 'no plaintext in the preview error');
    file_put_contents($path, $blob);
    $ok = api('fin_con', 'download', ['id' => $id]);
    check($ok['status'] === 200 && $ok['body'] === $c, 'restored blob downloads again', $ok);
});

/* ══ 15. names, versions, checkout ══════════════════════════════════════════ */
test(15, 'Same name → 409; new version; restore_version; checkout blocks others', function () use ($D, $D_NAME, $D_CONTENT, $FC) {
    $r = upload('fin_con', $FC, $D_NAME, pdf('dup'));
    expect($r, 409, 'same file name in the same folder');
    check(($r['json']['document_id'] ?? null) === $D, 'conflict names the existing document', $r);
    $r = upload('fin_con', $FC, strtoupper($D_NAME), pdf('dup2'));
    expect($r, 409, 'same name, different case');
    $v2 = pdf('version two ' . bin2hex(random_bytes(3)));
    $r = upload('fin_con', null, $D_NAME, $v2, ['document_id' => $D]);
    expect($r, 200, 'upload as new version');
    check(($r['json']['version'] ?? 0) === 2, 'version 2', $r);
    $dl = api('fin_con', 'download', ['id' => $D]);
    check($dl['body'] === $v2, 'current version is v2');
    expect(upload('fin_con', null, 'other.docx', ooxml(), ['document_id' => $D]), 422, 'new version of a different type');
    $doc = api('fin_con', 'doc', ['id' => $D]);
    $v1 = null;
    foreach ($doc['json']['versions'] ?? [] as $v) if ((int) $v['version_no'] === 1) $v1 = $v['id'];
    check($v1 !== null, 'version 1 listed', $doc);
    $old = api('fin_con', 'download', ['id' => $D, 'version_id' => $v1]);
    check($old['status'] === 200 && $old['body'] === $D_CONTENT, 'old version downloadable by id', $old);
    $r = post('fin_con', 'restore_version', ['id' => $D, 'version_id' => $v1]);
    expect($r, 200, 'restore version 1');
    check(($r['json']['version'] ?? 0) === 3, 'restore creates version 3', $r);
    $dl = api('fin_con', 'download', ['id' => $D]);
    check($dl['body'] === $D_CONTENT, 'current content is v1 again');
    expect(post('fin_con', 'restore_version', ['id' => $D, 'version_id' => q1("SELECT id FROM dms_versions WHERE document_id = ? AND version_no = 1", [$GLOBALS['HR_DOC']])]), 404, 'restore a version id from another document');

    expect(post('fin_con', 'checkout', ['id' => $D]), 200, 'owner checks out');
    expect(post('fin_con2', 'checkout', ['id' => $D]), 404, 'second checkout by someone else');
    $r = upload('fin_con2', null, $D_NAME, pdf('blocked'), ['document_id' => $D]);
    check($r['status'] === 404 || $r['status'] === 409, 'other user cannot add a version while checked out', $r);
    $r = post('fin_con2', 'restore_version', ['id' => $D, 'version_id' => $v1]);
    check($r['status'] === 404 || $r['status'] === 409, 'other user cannot restore a version while checked out', $r);
    expect(post('fin_con2', 'update_meta', ['id' => $D, 'title' => 'hijack']), 404, 'other user cannot edit metadata while checked out');
    expect(post('fin_con2', 'checkin', ['id' => $D]), 409, 'other user cannot check it in');
    $vcount = (int) q1('SELECT COUNT(*) FROM dms_versions WHERE document_id = ?', [$D]);
    check($vcount === 3, 'no version added by the blocked user', $vcount);
    expect(upload('fin_con', null, $D_NAME, pdf('v4 by owner'), ['document_id' => $D]), 200, 'lock holder adds a version');
    expect(post('fin_con', 'checkin', ['id' => $D]), 200, 'owner checks in');
    expect(upload('fin_con2', null, $D_NAME, pdf('v5 by colleague'), ['document_id' => $D]), 200, 'colleague adds a version after check-in');
    // restore the original content as current so later tests see it
    post('fin_con', 'restore_version', ['id' => $D, 'version_id' => $v1]);
    $r = post('fin_con', 'rename_doc', ['id' => $D, 'name' => 'Budget.exe']);
    expect($r, 422, 'rename cannot change the extension');
});

/* ══ 16. folder tree rules ══════════════════════════════════════════════════ */
test(16, 'Folder depth limit, no move into own subtree, no cross-workspace move', function () use ($FIN_ROOT, $HR_ROOT, $HRC, $D, $FC) {
    $mk = static fn(?string $parent, string $name) => post('multi', 'mkdir', ['parent_id' => (string) $parent, 'name' => $name]);
    $parent = $FIN_ROOT;
    $levels = [];
    for ($d = 1; $d <= 8; $d++) {
        $r = $mk($parent, "L$d");
        if (!expect($r, 200, "mkdir depth $d")) return;
        $parent = $levels[$d] = $r['json']['id'];
    }
    expect($mk($parent, 'L9'), 422, 'mkdir depth 9');
    expect($mk($FIN_ROOT, '../evil'), 422, 'folder name with ../');
    expect($mk($FIN_ROOT, 'NUL'), 422, 'reserved folder name');
    expect($mk($FIN_ROOT, 'L1'), 409, 'duplicate folder name');
    expect($mk($FIN_ROOT, 'l1'), 409, 'duplicate folder name, other case');

    $A = $mk($FIN_ROOT, 'A')['json']['id'] ?? null;
    $B = $mk($A, 'B')['json']['id'] ?? null;
    if (!check($A && $B, 'folders A and A/B created')) return;
    $pathA = q1('SELECT path FROM dms_folders WHERE id = ?', [$A]);
    expect(post('multi', 'move_folder', ['id' => $A, 'target_id' => $B]), 422, 'move a folder into its own child');
    expect(post('multi', 'move_folder', ['id' => $A, 'target_id' => $A]), 422, 'move a folder into itself');
    expect(post('multi', 'move_folder', ['id' => $FIN_ROOT, 'target_id' => $A]), 422, 'move the workspace root');
    expect(post('multi', 'move_folder', ['id' => $A, 'target_id' => $HR_ROOT]), 404, 'move a folder to another workspace');
    expect(post('multi', 'move_doc', ['id' => $D, 'target_id' => $HRC]), 404, 'move a document to another workspace');
    check(q1('SELECT path FROM dms_folders WHERE id = ?', [$A]) === $pathA, 'folder A did not move');
    check(q1('SELECT folder_id FROM dms_documents WHERE id = ?', [$D]) === $FC, 'document D did not move');
    check(q1('SELECT workspace_id FROM dms_folders WHERE id = ?', [$A]) === q1('SELECT workspace_id FROM dms_folders WHERE id = ?', [$FIN_ROOT]), 'A still in Finance');
    // a move that would push the subtree past the depth limit
    expect(post('multi', 'move_folder', ['id' => $A, 'target_id' => $levels[7]]), 422, 'move making the subtree 9 deep');
    expect(post('multi', 'move_folder', ['id' => $B, 'target_id' => $levels[7]]), 200, 'move to exactly depth 8 is fine');
    $row = qall('SELECT depth, path, parent_id FROM dms_folders WHERE id = ?', [$B])[0];
    check((int) $row['depth'] === 8 && $row['parent_id'] === $levels[7] && str_starts_with($row['path'], q1('SELECT path FROM dms_folders WHERE id = ?', [$levels[7]])), 'path/depth rewritten', $row);
    // rename a folder to a sibling's name
    expect(post('multi', 'rename_folder', ['id' => $A, 'name' => 'L1']), 409, 'rename folder onto a sibling name');
    expect(post('multi', 'rename_folder', ['id' => $FIN_ROOT, 'name' => 'X']), 422, 'rename the root');
    // delete a non-empty folder as contributor is refused; as dept admin it goes to the bin and hides the subtree
    $C = post('fin_con', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => 'ConDir'])['json']['id'] ?? '';
    upload('fin_con', $C, 'in-condir.pdf', pdf('condir'));
    expect(post('fin_con', 'delete_folder', ['id' => $C]), 403, 'contributor deletes a non-empty folder');
    expect(post('multi', 'delete_folder', ['id' => $C]), 200, 'dept admin deletes it to the bin');
    expect(api('fin_con', 'list', ['folder_id' => $C]), 404, 'deleted folder is not listable');
    $s = api('fin_con', 'search', ['q' => 'in-condir']);
    check(($s['json']['results'] ?? null) === [], 'files in a binned folder are not searchable', $s);
});

/* ══ 17. admins cannot grant themselves content access ═════════════════════ */
test(17, 'Super Admin / Project Admin cannot self-grant a workspace role to bypass break-glass or the policy', function () use ($D, $FC, $WS_FIN, $WS_HR, $USERS, $EMAIL) {
    // Super Admin: content only through break-glass (two-person rule). A self-granted Dept Admin role skips that.
    $r = admin('sa1', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['sa1'], 'workspace_id' => $WS_FIN]);
    check($r['status'] !== 200, 'super admin assigns HIMSELF dept_admin of P1/Finance → refused', $r);
    $r2 = post('sa1', 'member_add', ['workspace_id' => $WS_FIN, 'role' => 'viewer', 'who' => $EMAIL('sa1')]);
    check($r2['status'] !== 200, 'super admin adds HIMSELF as viewer via member_add → refused', $r2);
    expect(api('sa1', 'download', ['id' => $D]), 404, 'super admin download after self-grant attempts');
    // Project Admin: content only when project_admin_reads_content = 1 (it is 0 here)
    $r3 = admin('pa', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['pa'], 'workspace_id' => $WS_FIN]);
    check($r3['status'] !== 200, 'project admin assigns HIMSELF dept_admin → refused', $r3);
    $r4 = post('pa', 'member_add', ['workspace_id' => $WS_HR, 'role' => 'viewer', 'who' => $EMAIL('pa')]);
    check($r4['status'] !== 200, 'project admin adds HIMSELF as viewer via member_add → refused', $r4);
    expect(api('pa', 'download', ['id' => $D]), 404, 'project admin download with policy off after self-grant attempts');
    // undo whatever got through so later tests are unaffected
    q("DELETE FROM dms_role_assignments WHERE user_id IN (?, ?) AND workspace_id IS NOT NULL", [$USERS['sa1'], $USERS['pa']]);
});

/* ══ 18. a dept admin cannot demote a fellow dept admin ════════════════════ */
test(18, 'Dept Admin cannot remove or demote a fellow Dept Admin (member_add replace path)', function () use ($WS_FIN, $USERS, $EMAIL, $FIN_ROOT) {
    $r = post('fin_da', 'member_add', ['workspace_id' => $WS_FIN, 'role' => 'viewer', 'who' => $EMAIL('multi')]);
    check($r['status'] !== 200, 'fin_da re-adds fellow dept admin "multi" as viewer → refused', $r);
    $role = q1('SELECT role FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ?', [$USERS['multi'], $WS_FIN]);
    check($role === 'dept_admin', 'multi is still dept_admin', $role ?? 'no role');
    if ($role !== 'dept_admin') {   // repair for later tests
        q('DELETE FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ?', [$USERS['multi'], $WS_FIN]);
        admin('pa', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['multi'], 'workspace_id' => $WS_FIN]);
    }
});

/* ══ 19. contributors and folders they do not own ══════════════════════════ */
test(19, 'Contributor cannot move a folder out from under a deny (exposing it) or rename others\' folders', function () use ($FIN_ROOT, $FC) {
    $mk = static fn(?string $parent, string $name) => post('fin_da', 'mkdir', ['parent_id' => (string) $parent, 'name' => $name])['json']['id'] ?? null;
    $B = $mk($FIN_ROOT, 'Board');
    $Mi = $B ? $mk($B, 'Minutes') : null;
    if (!check($B && $Mi, 'dept admin creates Board and Board/Minutes')) return;
    upload('fin_da', $Mi, 'board-minutes.pdf', pdf('board minutes'));
    expect(post('fin_da', 'acl_set', ['folder_id' => $B, 'principal_type' => 'role', 'principal' => 'viewer', 'effect' => 'deny', 'perms' => ['VIEW']]), 200, 'deny viewers on Board');
    expect(api('fin_view', 'list', ['folder_id' => $Mi]), 404, 'viewer cannot see Board/Minutes (control)');
    $r = post('fin_con', 'move_folder', ['id' => $Mi, 'target_id' => $FIN_ROOT]);
    check($r['status'] !== 200, "contributor moves the Dept Admin's folder Board/Minutes to the root → refused", $r);
    $v = api('fin_view', 'list', ['folder_id' => $Mi]);
    check($v['status'] === 404, 'viewer still cannot see Minutes', $v);
    if ($r['status'] === 200) post('fin_da', 'move_folder', ['id' => $Mi, 'target_id' => $B]);
    $r = post('fin_con', 'rename_folder', ['id' => $FC, 'name' => 'Contracts-renamed']);
    check($r['status'] !== 200, "contributor renames the department template folder 'Contracts' → refused", $r);
    if ($r['status'] === 200) post('fin_da', 'rename_folder', ['id' => $FC, 'name' => 'Contracts']);
});

/* ══ 20. hardened grant rules: no Super Admin shortcut, account lineage, Dept-Admin-only folder powers ═══ */
test(20, 'Super Admin cannot appoint Dept Admins; lineage blocks grants; only the Dept Admin moves folders or changes inheritance', function () use ($WS_FIN, $WS_HR, $FIN_ROOT, $FC, $USERS, $EMAIL) {
    // a Super Admin without a Project Admin assignment cannot hand out content roles
    $r = admin('sa1', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['outsider'], 'workspace_id' => $WS_FIN]);
    expect($r, 403, 'super admin appoints a dept admin directly');
    $r = post('sa1', 'member_add', ['workspace_id' => $WS_HR, 'role' => 'viewer', 'who' => $EMAIL('outsider')]);
    expect($r, 404, 'super admin adds a member directly');
    check((int) q1('SELECT COUNT(*) FROM dms_role_assignments WHERE user_id = ?', [$USERS['outsider']]) === 0, 'outsider got no role');
    // lineage: an account the granter created is treated as a possible second identity
    q('UPDATE users SET created_by = ? WHERE id = ?', [$USERS['pa'], $USERS['outsider']]);
    $r = admin('pa', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['outsider'], 'workspace_id' => $WS_FIN]);
    expect($r, 403, 'project admin appoints an account he created');
    check(str_contains($r['json']['error'] ?? '', 'Ask a different administrator'), 'refusal says who must do it', $r);
    q('UPDATE users SET created_by = ? WHERE id = ?', [$USERS['sa1'], $USERS['outsider']]);
    $r = admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $USERS['outsider'], 'project_id' => '']);
    expect($r, 403, 'super admin appoints an auditor he created');
    q('UPDATE users SET created_by = ? WHERE id = ?', [$USERS['sa1'], $USERS['sa2']]);
    $r = admin('sa2', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $USERS['outsider'], 'project_id' => '']);
    expect($r, 403, 'super admin appoints an auditor created by the same admin (shared lineage)');
    check(str_contains($r['json']['error'] ?? '', 'independent Super Admin'), 'shared-lineage refusal explains the recovery', $r);
    q('UPDATE users SET created_by = NULL WHERE id IN (?, ?)', [$USERS['outsider'], $USERS['sa2']]);
    check((int) q1('SELECT COUNT(*) FROM dms_role_assignments WHERE user_id = ?', [$USERS['outsider']]) === 0, 'outsider still has no role');
    // folder powers that change permissions belong to the Dept Admin only
    $mine = post('fin_con', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => 'ConOwn'])['json']['id'] ?? null;
    if (!check($mine !== null, 'contributor creates a folder (control)')) return;
    $path = q1('SELECT path FROM dms_folders WHERE id = ?', [$mine]);
    expect(post('fin_con', 'move_folder', ['id' => $mine, 'target_id' => $FC]), 403, 'contributor moves even his own folder');
    check(q1('SELECT path FROM dms_folders WHERE id = ?', [$mine]) === $path, 'folder did not move');
    $r = post('fin_con', 'set_inherit', ['id' => $mine, 'inherit' => '0']);
    check(in_array($r['status'], [403, 404], true), 'contributor breaks inheritance → refused', $r);
    check((int) q1('SELECT inherit_perms FROM dms_folders WHERE id = ?', [$mine]) === 1, 'inheritance unchanged');
    $n = (int) q1('SELECT COUNT(*) FROM dms_acl WHERE folder_id = ?', [$mine]);
    $r = post('fin_con', 'acl_set', ['folder_id' => $mine, 'principal_type' => 'role', 'principal' => 'viewer', 'effect' => 'deny', 'perms' => ['VIEW']]);
    check(in_array($r['status'], [403, 404], true), 'contributor sets a whole-role rule → refused', $r);
    check((int) q1('SELECT COUNT(*) FROM dms_acl WHERE folder_id = ?', [$mine]) === $n, 'no rule was added');
    expect(post('fin_da', 'move_folder', ['id' => $mine, 'target_id' => $FC]), 200, 'dept admin moves it (control)');
});

/* ══ 21–23. review and approval workflow (dms_review_api.php, dms/lib/review.php) ═══════════════════ */
function rv($user, string $action, array $get = [], ?array $post = null, array $opt = []): array { return api($user, $action, $get, $post, [], ['api' => 'review'] + $opt); }
function rvpost($user, string $action, array $post, array $opt = []): array { return rv($user, $action, [], $post, $opt); }
// test 12 removes 'rev' from Finance; the review tests need it back as a contributor (member_add replaces in place)
$fx(post('fin_da', 'member_add', ['workspace_id' => $WS_FIN, 'role' => 'contributor', 'who' => $EMAIL('rev')]), 'member rev (again, for reviews)');
$RF = $fx(post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Reviews-$RUN"]), 'review folder')['id'];
$RD_NAME = "Contract-$RUN.pdf";
$RD = $fx(upload('fin_con', $RF, $RD_NAME, pdf("contract v1 $RUN")), 'review doc')['document_id'];
$notes = static fn(string $k): int => (int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'review'", [$USERS[$k]]);

test(21, 'Review: sequential approval, separation of duties, turn order, sealed record, audit', function () use ($RD, $USERS, $AUD0, $notes) {
    $doc = rv('fin_con', 'doc', ['id' => $RD]);
    expect($doc, 200, 'owner opens the review panel');
    check(($doc['json']['can_start'] ?? null) === true && array_key_exists('review', $doc['json'] ?? []) && $doc['json']['review'] === null, 'owner may send a fresh file for review', $doc);
    foreach (['rev' => 'a contributor who does not own the file', 'fin_view' => 'a viewer'] as $k => $who) {
        $r = rvpost($k, 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con2']]]);
        expect($r, 403, "$who sends it for review");
    }
    expect(rv('hr_mem', 'doc', ['id' => $RD]), 404, 'another department cannot see the review panel');

    $c = rv('fin_con', 'candidates', ['id' => $RD]);
    expect($c, 200, 'candidates');
    $ids = array_column($c['json']['candidates'] ?? [], 'id');
    check(in_array($USERS['fin_con2'], $ids, true) && in_array($USERS['fin_da'], $ids, true) && in_array($USERS['fin_view'], $ids, true), 'members who can read it are offered', $ids);
    check(!in_array($USERS['fin_con'], $ids, true) && !in_array($USERS['hr_mem'], $ids, true) && !in_array($USERS['sa1'], $ids, true), 'sender, other departments and Super Admins are not offered', $ids);

    foreach (['fin_con' => 'the sender', 'hr_mem' => 'a non-member', 'sa1' => 'a Super Admin'] as $k => $who) {
        $r = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS[$k]]]);
        expect($r, 422, "$who as reviewer");
    }
    // the owner cannot approve their own file, even when the Dept Admin sends it
    expect(rvpost('fin_da', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con']]]), 422, 'owner as reviewer (sent by the Dept Admin)');
    expect(rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con2'], $USERS['fin_con2']]]), 422, 'same reviewer twice');
    expect(rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con2']], 'due_on' => '2001-01-01']), 422, 'due date in the past');
    expect(rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sideways', 'reviewers' => [$USERS['fin_con2']]]), 422, 'unknown mode');
    expect(rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con2']]], ['csrf' => 'none']), 403, 'start without the CSRF token');
    expect(rv('fin_con', 'start', ['id' => $RD]), 405, 'start over GET');
    check((int) q1('SELECT COUNT(*) FROM dms_reviews WHERE document_id = ?', [$RD]) === 0, 'nothing was created by the refused requests');

    $n2 = $notes('fin_con2'); $nDa = $notes('fin_da');
    $due = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->modify('+3 days')->format('Y-m-d');
    $s = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con2'], $USERS['fin_da']], 'due_on' => $due, 'note' => 'Please check clause 4.']);
    if (!expect($s, 200, 'owner sends it to two reviewers in order')) return;
    $rid = $s['json']['review']['id'];
    $steps = qall('SELECT reviewer_id, state FROM dms_review_steps WHERE review_id = ? ORDER BY seq', [$rid]);
    check(array_column($steps, 'state') === ['pending', 'waiting'] && (int) $steps[0]['reviewer_id'] === $USERS['fin_con2'], 'first reviewer pending, second waiting', $steps);
    check(q1('SELECT sha256 FROM dms_reviews WHERE id = ?', [$rid]) === q1('SELECT v.sha256 FROM dms_versions v JOIN dms_documents d ON d.current_version_id = v.id WHERE d.id = ?', [$RD]), 'review is bound to the content hash of the current version');
    check($notes('fin_con2') === $n2 + 1 && $notes('fin_da') === $nDa, 'only the reviewer whose turn it is was notified');
    check(q1("SELECT document_id FROM dms_notifications WHERE user_id = ? AND kind = 'review' ORDER BY id DESC LIMIT 1", [$USERS['fin_con2']]) === $RD,
          'the notification carries the file, so the list can open it');
    expect(rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['rev']]]), 409, 'a second open review on the same file');

    $t = rv('fin_con2', 'tasks');
    check(($t['json']['counts']['waiting'] ?? null) === 1 && ($t['json']['waiting'][0]['doc']['id'] ?? '') === $RD, 'first reviewer sees it in "Waiting for me"', $t);
    check((rv('fin_da', 'summary')['json']['waiting'] ?? null) === 0, 'second reviewer has nothing waiting yet');
    $st = rv('fin_con', 'states', ['ids' => $RD]);
    check(($st['json']['states'][$RD]['status'] ?? '') === 'in_review', 'folder chips: in review', $st);
    check((rv('hr_mem', 'states', ['ids' => $RD])['json']['states'] ?? null) == [], 'folder chips never show a file the user cannot see');

    expect(rvpost('fin_view', 'decide', ['id' => $rid, 'decision' => 'approve']), 403, 'a member who is not a reviewer decides');
    expect(rvpost('hr_mem', 'decide', ['id' => $rid, 'decision' => 'approve']), 404, 'another department decides');
    $r = rvpost('fin_da', 'decide', ['id' => $rid, 'decision' => 'approve']);
    expect($r, 409, 'second reviewer before their turn');
    check(str_contains($r['json']['error'] ?? '', 'not your turn'), 'refusal says it is not their turn', $r);
    expect(rvpost('fin_con2', 'decide', ['id' => $rid, 'decision' => 'return', 'remark' => 'short']), 422, 'return without a real remark');
    expect(rvpost('fin_con2', 'decide', ['id' => $rid, 'decision' => 'approve', 'remark' => 'Clause 4 is fine.']), 200, 'first reviewer approves');
    expect(rvpost('fin_con2', 'decide', ['id' => $rid, 'decision' => 'approve']), 409, 'first reviewer decides twice');
    check(q1('SELECT status FROM dms_reviews WHERE id = ?', [$rid]) === 'in_review' && $notes('fin_da') === $nDa + 1, 'still in review; second reviewer now notified');
    $nOwner = $notes('fin_con');
    $a = rvpost('fin_da', 'decide', ['id' => $rid, 'decision' => 'approve']);
    expect($a, 200, 'second reviewer approves');
    check(($a['json']['status'] ?? '') === 'approved', 'review approved after every reviewer approved', $a);
    check($notes('fin_con') === $nOwner + 1, 'sender (also the owner) told once');

    $doc = rv('fin_view', 'doc', ['id' => $RD]);
    check(($doc['json']['review']['sealed'] ?? null) === true && ($doc['json']['review']['applies_to_current'] ?? null) === true, 'closed record is sealed and applies to the current content', $doc);
    check(($doc['json']['review']['sha256'] ?? null) !== null, 'a member who may download sees the content hash');
    // an edit made directly in the database shows up as a broken seal
    q('UPDATE dms_review_steps SET remark = ? WHERE review_id = ? AND seq = 1', ['Edited later', $rid]);
    check((rv('fin_view', 'doc', ['id' => $RD])['json']['review']['sealed'] ?? null) === false, 'a database edit breaks the seal');
    q('UPDATE dms_review_steps SET remark = ? WHERE review_id = ? AND seq = 1', ['Clause 4 is fine.', $rid]);
    check((rv('fin_view', 'doc', ['id' => $RD])['json']['review']['sealed'] ?? null) === true, 'restoring it makes the seal match again');
    $acts = array_column(qall("SELECT action FROM dms_audit_log WHERE id > ? AND object_id = ? AND action LIKE 'review%' AND result = 'success'", [$AUD0, $RD]), 'action');
    check(count(array_keys($acts, 'review_start')) === 1 && count(array_keys($acts, 'review_approve')) === 2 && in_array('review_approved', $acts, true), 'audit: start, two approvals, final approval', $acts);
    $rec = api('fin_view', 'doc', ['id' => $RD]);
    check($rec['status'] === 200, 'document still opens normally');
});

test(22, 'Review: a new version outdates it, reassign, parallel reject, withdraw, independence, lost access', function () use ($RD, $RD_NAME, $RF, $USERS, $WS_FIN, $notes) {
    $s = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'parallel', 'reviewers' => [$USERS['fin_con2'], $USERS['rev']]]);
    if (!expect($s, 200, 'parallel review starts (the earlier one is closed)')) return;
    $rid = $s['json']['review']['id'];
    check(array_column(qall('SELECT state FROM dms_review_steps WHERE review_id = ?', [$rid]), 'state') === ['pending', 'pending'], 'parallel: everyone is asked at once');
    // decisions are bound to content: a new version makes the review outdated, and no decision is recorded
    expect(upload('fin_con', null, $RD_NAME, pdf('contract v2 ' . $RD), ['document_id' => $RD]), 200, 'owner uploads a new version');
    $nOwner = $notes('fin_con');
    $r = rvpost('fin_con2', 'decide', ['id' => $rid, 'decision' => 'approve']);
    check($r['status'] === 409 && !empty($r['json']['outdated']), 'approval of the old content is refused', $r);
    check(q1('SELECT status FROM dms_reviews WHERE id = ?', [$rid]) === 'outdated', 'review closed as outdated');
    check((int) q1("SELECT COUNT(*) FROM dms_review_steps WHERE review_id = ? AND state = 'approved'", [$rid]) === 0, 'no decision was recorded on old content');
    check($notes('fin_con') === $nOwner + 1, 'sender told the review became outdated');
    check((rv('fin_con', 'doc', ['id' => $RD])['json']['can_start'] ?? null) === true, 'the new version can be sent for review');

    $s = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'parallel', 'reviewers' => [$USERS['fin_con2'], $USERS['rev']]]);
    if (!expect($s, 200, 'new version sent for review')) return;
    $rid = $s['json']['review']['id'];
    $revStep = (int) q1('SELECT id FROM dms_review_steps WHERE review_id = ? AND reviewer_id = ?', [$rid, $USERS['rev']]);
    expect(rvpost('rev', 'reassign', ['id' => $rid, 'step_id' => $revStep, 'user_id' => $USERS['fin_view'], 'reason' => 'On leave']), 403, 'a reviewer reassigns their own step');
    expect(rvpost('fin_con', 'reassign', ['id' => $rid, 'step_id' => $revStep, 'user_id' => $USERS['fin_con2'], 'reason' => 'On leave']), 422, 'reassign to someone already reviewing');
    expect(rvpost('fin_con', 'reassign', ['id' => $rid, 'step_id' => $revStep, 'user_id' => $USERS['hr_mem'], 'reason' => 'On leave']), 422, 'reassign to a non-member');
    $nView = $notes('fin_view');
    expect(rvpost('fin_con', 'reassign', ['id' => $rid, 'step_id' => $revStep, 'user_id' => $USERS['fin_view'], 'reason' => 'Rev is on leave']), 200, 'sender gives the step to someone else');
    check((int) q1('SELECT reviewer_id FROM dms_review_steps WHERE id = ?', [$revStep]) === $USERS['fin_view'] && $notes('fin_view') === $nView + 1, 'step moved and the new reviewer told');
    expect(rvpost('rev', 'decide', ['id' => $rid, 'decision' => 'approve']), 403, 'the old reviewer can no longer decide');
    expect(rvpost('fin_con2', 'decide', ['id' => $rid, 'decision' => 'approve']), 200, 'one parallel reviewer approves');
    check(q1('SELECT status FROM dms_reviews WHERE id = ?', [$rid]) === 'in_review', 'parallel: still waiting for the other reviewer');
    expect(rvpost('fin_view', 'decide', ['id' => $rid, 'decision' => 'reject']), 422, 'reject without a reason');
    $r = rvpost('fin_view', 'decide', ['id' => $rid, 'decision' => 'reject', 'remark' => 'Penalty clause is missing.']);
    check($r['status'] === 200 && ($r['json']['status'] ?? '') === 'rejected', 'one rejection closes the review', $r);

    // withdraw: only the sender or the Dept Admin
    $s = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_con2']]]);
    $rid = $s['json']['review']['id'] ?? '';
    expect(rvpost('fin_con2', 'withdraw', ['id' => $rid, 'reason' => 'Not needed']), 403, 'a reviewer withdraws');
    expect(rvpost('fin_da', 'withdraw', ['id' => $rid, 'reason' => 'no']), 422, 'withdraw without a reason');
    $n2 = $notes('fin_con2');
    expect(rvpost('fin_da', 'withdraw', ['id' => $rid, 'reason' => 'Sent by mistake']), 200, 'the Dept Admin withdraws it');
    check(q1('SELECT status FROM dms_reviews WHERE id = ?', [$rid]) === 'withdrawn' && $notes('fin_con2') === $n2 + 1, 'withdrawn; the waiting reviewer told');
    check((rv('fin_con', 'doc', ['id' => $RD])['json']['review']['sealed'] ?? null) === true, 'withdrawn record is sealed too');

    // independence: an account the sender created cannot be their reviewer
    q('UPDATE users SET created_by = ? WHERE id = ?', [$USERS['fin_con'], $USERS['rev']]);
    $r = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['rev']]]);
    expect($r, 422, 'reviewer whose account the sender created');
    check(str_contains($r['json']['error'] ?? '', 'independent'), 'refusal asks for an independent reviewer', $r);
    q('UPDATE users SET created_by = NULL WHERE id = ?', [$USERS['rev']]);

    // a reviewer who loses access to the file cannot decide
    $s = rvpost('fin_con', 'start', ['id' => $RD, 'mode' => 'sequential', 'reviewers' => [$USERS['fin_view']]]);
    $rid = $s['json']['review']['id'] ?? '';
    expect(post('fin_da', 'acl_set', ['folder_id' => $RF, 'principal_type' => 'user', 'principal' => (string) $USERS['fin_view'], 'effect' => 'deny', 'perms' => ['VIEW']]), 200, 'Dept Admin denies the reviewer this folder');
    expect(rvpost('fin_view', 'decide', ['id' => $rid, 'decision' => 'approve']), 404, 'reviewer without access decides');
    check((rv('fin_view', 'summary')['json']['waiting'] ?? null) === 0, 'and it no longer shows in their tasks');
    check(q1('SELECT status FROM dms_reviews WHERE id = ?', [$rid]) === 'in_review', 'review untouched by the refused decision');
    expect(rvpost('fin_con', 'withdraw', ['id' => $rid, 'reason' => 'Reviewer lost access']), 200, 'sender withdraws it');
});

/* ══ 23–24. document types, automatic numbers, type fields, expiry (dms/lib/doctypes.php) ═════════════ */
$TF = $fx(post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Types-$RUN"]), 'types folder')['id'];
$TD1 = $fx(upload('fin_con', $TF, "Drawing-A-$RUN.pdf", pdf("drawing a $RUN")), 'typed doc 1')['document_id'];
$TD2 = $fx(upload('fin_con', $TF, "Drawing-B-$RUN.pdf", pdf("drawing b $RUN")), 'typed doc 2')['document_id'];
$TC  = $fx(upload('fin_con', $TF, "Contract-$RUN.pdf", pdf("contract $RUN")), 'contract doc')['document_id'];
$PCODE = (string) q1('SELECT p.code FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id WHERE w.id = ?', [$WS_FIN]);
$meta = static fn(string $id, array $extra = []): array => ['id' => $id, 'title' => '', 'doc_date' => '', 'tags' => '', 'classification' => 'internal'] + $extra;

test(23, 'Doc types: automatic numbers in sequence, never changed, required fields, Dept Admin retype, old clients', function () use ($TD1, $TD2, $TC, $WS_FIN, $PCODE, $meta, $AUD0) {
    $year = (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y');
    $types = api('fin_con', 'doc_types', ['workspace_id' => $WS_FIN]);
    expect($types, 200, 'types list');
    $drg = array_values(array_filter($types['json']['types'] ?? [], static fn($t) => $t['code'] === 'DRG'))[0] ?? null;
    check($drg !== null && $drg['pattern'] === "SJVN/$PCODE/FIN/DRG/$year/####", 'pattern shows the series', $drg);
    $ot = api('outsider', 'doc_types', ['workspace_id' => $WS_FIN])['json']['types'] ?? [];
    check($ot && array_key_exists('pattern', $ot[0]) && $ot[0]['pattern'] === null, 'outsider gets no pattern for a workspace not theirs', $ot[0] ?? null);

    // required field missing → 422 naming the field, nothing numbered
    $r = post('fin_con', 'update_meta', $meta($TD1, ['type_code' => 'DRG', 'fields' => ['sheet_no' => '3']]));
    expect($r, 422, 'drawing without its revision');
    check(isset($r['json']['fields']['revision']), 'error names the revision field', $r);
    check(q1('SELECT numbered_at FROM dms_documents WHERE id = ?', [$TD1]) === null, 'no number given on a refused save');
    expect(post('fin_con', 'update_meta', $meta($TD1, ['type_code' => 'XYZ'])), 422, 'unknown type code');
    expect(post('fin_con', 'update_meta', $meta($TD1, ['type_code' => 'DRG', 'fields' => ['revision' => 'R0', 'discipline' => 'Astrology']])), 422, 'select value not in the list');

    // first number, then the next one, then a hand-typed number is ignored
    $r1 = post('fin_con', 'update_meta', $meta($TD1, ['type_code' => 'DRG', 'doc_number' => 'HAND-1', 'fields' => ['revision' => 'R0', 'sheet_no' => '1 of 4', 'discipline' => 'Civil']]));
    expect($r1, 200, 'drawing typed');
    $n1 = $r1['json']['doc_number'] ?? '';
    check(preg_match('#^SJVN/' . preg_quote($PCODE, '#') . "/FIN/DRG/$year/(\\d{4})$#", $n1, $m1) === 1 && ($r1['json']['new_number'] ?? false) === true, 'number in the SJVN format', $r1);
    $r2 = post('fin_con', 'update_meta', $meta($TD2, ['type_code' => 'DRG', 'fields' => ['revision' => 'R1']]));
    $n2 = $r2['json']['doc_number'] ?? '';
    check(preg_match('#/(\d{4})$#', $n2, $m2) === 1 && (int) $m2[1] === (int) ($m1[1] ?? -9) + 1, 'second drawing gets the next number', [$n1, $n2]);
    $again = post('fin_con', 'update_meta', $meta($TD1, ['type_code' => 'DRG', 'doc_number' => 'CHANGED', 'fields' => ['revision' => 'R1']]));
    expect($again, 200, 're-save with a new revision');
    check(q1('SELECT doc_number FROM dms_documents WHERE id = ?', [$TD1]) === $n1 && ($again['json']['new_number'] ?? true) === false, 'number unchanged by re-save and by a typed number');
    $f = json_decode((string) q1('SELECT type_fields FROM dms_documents WHERE id = ?', [$TD1]), true);
    check(($f['revision'] ?? '') === 'R1' && !isset($f['discipline']), 'fields replaced by what was sent', $f);

    // the number is unique in the database even if someone bypasses the counter
    $dup = false;
    try { q("UPDATE dms_documents SET numbered_at = UTC_TIMESTAMP(), doc_number = ? WHERE id = ?", [$n1, $TC]); } catch (Throwable $e) { $dup = true; }
    check($dup, 'database refuses a second document with the same given number');

    // type changes on a numbered document
    $r = post('fin_con', 'update_meta', $meta($TD1, ['type_code' => 'RPT']));
    expect($r, 403, 'contributor changes the type of a numbered document');
    expect(post('fin_con', 'update_meta', $meta($TD1, ['type_code' => ''])), 409, 'numbered document cannot lose its type');
    $r = post('fin_da', 'update_meta', $meta($TD1, ['type_code' => 'RPT', 'fields' => ['period' => 'Q3']]));
    expect($r, 200, 'Dept Admin corrects the type');
    check(q1('SELECT doc_number FROM dms_documents WHERE id = ?', [$TD1]) === $n1 && q1('SELECT doc_type FROM dms_documents WHERE id = ?', [$TD1]) === 'Report', 'type changed, number kept');

    // a client that does not know about types (no type_code) keeps the old free-text behaviour
    expect(post('fin_con', 'update_meta', $meta($TC, ['doc_number' => 'EXT/77', 'doc_type' => 'Misc paper'])), 200, 'old-style save');
    check(q1('SELECT doc_number FROM dms_documents WHERE id = ?', [$TC]) === 'EXT/77' && q1('SELECT numbered_at FROM dms_documents WHERE id = ?', [$TC]) === null, 'free text kept, nothing numbered');
    // typing it later keeps the outside number as "earlier number"
    $r = post('fin_con', 'update_meta', $meta($TC, ['type_code' => 'CON', 'fields' => ['vendor' => 'Acme Hydro Pvt Ltd', 'contract_value' => '12,50,000.50', 'start_date' => '2026-01-01', 'end_date' => '2025-12-31']]));
    expect($r, 422, 'contract that ends before it starts');
    check(isset($r['json']['fields']['end_date']), 'error on the end date', $r);
    expect(post('fin_con', 'update_meta', $meta($TC, ['type_code' => 'CON', 'fields' => ['vendor' => 'Acme', 'contract_value' => 'lots']])), 422, 'money that is not a number');
    $r = post('fin_con', 'update_meta', $meta($TC, ['type_code' => 'CON', 'fields' => ['vendor' => 'Acme Hydro Pvt Ltd', 'contract_value' => '12,50,000.50', 'start_date' => '2026-01-01', 'end_date' => '2030-03-31']]));
    expect($r, 200, 'contract typed');
    $f = json_decode((string) q1('SELECT type_fields FROM dms_documents WHERE id = ?', [$TC]), true);
    check(($f['earlier_number'] ?? '') === 'EXT/77' && ($f['contract_value'] ?? '') === '1250000.50', 'earlier number kept, amount normalised', $f);
    check(q1('SELECT expires_on FROM dms_documents WHERE id = ?', [$TC]) === '2030-03-31', 'end date copied to expires_on');

    $d = api('fin_view', 'doc', ['id' => $TC])['json']['document'] ?? [];
    check(($d['type_code'] ?? '') === 'CON' && ($d['numbered'] ?? false) === true && ($d['type_fields']['vendor'] ?? '') === 'Acme Hydro Pvt Ltd' && is_int($d['days_left'] ?? null), 'doc API returns type, fields and days left', $d);
    $r = post('fin_view', 'update_meta', $meta($TC, ['type_code' => 'CON', 'fields' => ['vendor' => 'X']]));
    check(in_array($r['status'], [403, 404], true) && json_decode((string) q1('SELECT type_fields FROM dms_documents WHERE id = ?', [$TC]), true)['vendor'] === 'Acme Hydro Pvt Ltd', 'viewer cannot edit fields', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'doc_number' AND object_id IN (?, ?, ?)", [$AUD0, $TD1, $TD2, $TC]) === 3, 'each number given is audited once');
});

test(24, 'Doc types: type and expiry filters (permission-filtered) and expiry reminders told once per step', function () use ($TD1, $TC, $TF, $WS_FIN, $WS_HR, $USERS, $meta, $ROOT) {
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
    $soon = $today->modify('+20 days')->format('Y-m-d');
    expect(post('fin_con', 'update_meta', $meta($TC, ['type_code' => 'CON', 'fields' => ['vendor' => 'Acme Hydro Pvt Ltd', 'end_date' => $soon]])), 200, 'contract ends in 20 days');

    $ids = static fn(array $r): array => array_column($r['json']['results'] ?? [], 'id');
    $r = api('fin_view', 'search', ['q' => '', 'type' => 'CON']);
    expect($r, 200, 'filter by type with no words');
    check(in_array($TC, $ids($r), true) && !in_array($TD1, $ids($r), true), 'only contracts', $ids($r));
    check(in_array($TC, $ids(api('fin_view', 'search', ['q' => '', 'expiring' => '30'])), true), 'expiring within 30 days finds it');
    check(!in_array($TC, $ids(api('fin_view', 'search', ['q' => '', 'expiring' => 'expired'])), true), 'not in "already expired"');
    check(in_array($TC, $ids(api('fin_view', 'search', ['q' => 'acme', 'type' => 'CON'])), true) || in_array($TC, $ids(api('fin_view', 'search', ['q' => 'Contract', 'type' => 'CON'])), true), 'words and filter together');
    check(!in_array($TC, $ids(api('fin_view', 'search', ['q' => 'Contract', 'type' => 'DRG'])), true), 'words with another type exclude it');
    check(!in_array($TC, $ids(api('hr_mem', 'search', ['q' => '', 'type' => 'CON'])), true), 'HR member never sees Finance contracts through the filter');
    expect(api('fin_view', 'search', ['q' => '']), 200, 'no words and no filter');
    check((api('fin_view', 'search', ['q' => ''])['json']['results'] ?? [1]) === [], 'returns nothing');
    $list = api('fin_view', 'list', ['folder_id' => $TF]);
    $row = array_values(array_filter($list['json']['documents'] ?? [], static fn($x) => $x['id'] === $TC))[0] ?? [];
    check(($row['days_left'] ?? null) === 20 && ($row['doc_number'] ?? '') !== '', 'folder list shows days left and the number', $row);

    // reminders
    $cli = static function (array $args) use ($ROOT): array {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$ROOT/dms/cli/expiry_reminders.php") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    };
    $n = static fn(string $k): int => (int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'expiry'", [$USERS[$k]]);
    [$code, $out] = $cli(['--dry-run', "--workspace=$WS_FIN"]);
    check($code === 0 && str_contains($out, 'in 20 days') && $n('fin_con') === 0, 'dry run prints and sends nothing', $out);
    [$code] = $cli(['--quiet', "--workspace=$WS_FIN"]);
    check($code === 0 && $n('fin_con') === 1 && $n('fin_da') === 1, 'owner and Dept Admin told at the 30-day step');
    check($n('fin_view') === 0 && $n('hr_mem') === 0, 'nobody else told');
    $cli(['--quiet', "--workspace=$WS_FIN"]);
    check($n('fin_con') === 1, 'second run the same day tells nothing new');
    // the date moves into the 7-day window → told again; past → expired
    q('UPDATE dms_documents SET expires_on = ? WHERE id = ?', [$today->modify('+5 days')->format('Y-m-d'), $TC]);
    $cli(['--quiet', "--workspace=$WS_FIN"]);
    check($n('fin_con') === 2, '7-day step told for the new date');
    q('UPDATE dms_documents SET expires_on = ? WHERE id = ?', [$today->modify('-1 day')->format('Y-m-d'), $TC]);
    $cli(['--quiet', "--workspace=$WS_FIN"]);
    $msg = (string) q1("SELECT message FROM dms_notifications WHERE user_id = ? AND kind = 'expiry' ORDER BY id DESC LIMIT 1", [$USERS['fin_con']]);
    check($n('fin_con') === 3 && str_contains($msg, 'expired on') && str_contains($msg, '1 day ago'), 'expired step told', $msg);
    check(in_array($TC, $ids(api('fin_view', 'search', ['q' => '', 'expiring' => 'expired'])), true), 'now under "already expired"');
    // the recycle bin is skipped
    expect(post('fin_con', 'delete_doc', ['id' => $TC]), 200, 'contract to the recycle bin');
    q('UPDATE dms_documents SET expires_on = ? WHERE id = ?', [$today->modify('+3 days')->format('Y-m-d'), $TC]);
    $cli(['--quiet', "--workspace=$WS_FIN"]);
    check($n('fin_con') === 3, 'no reminder for a deleted file');
    [$code] = $cli(['--workspace=nope']);
    check($code === 2, 'bad --workspace refused');
});

/* ══ 25. my documents: recent, starred, checked out (dms/lib/mydocs.php) ═════════════════════════════════ */
$MF = $fx(post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Mine-$RUN"]), 'my-docs folder')['id'];
$MD1 = $fx(upload('fin_con', $MF, "Mine-A-$RUN.pdf", pdf("mine a $RUN")), 'my doc 1')['document_id'];
$MD2 = $fx(upload('fin_con2', $MF, "Mine-B-$RUN.pdf", pdf("mine b $RUN")), 'my doc 2')['document_id'];

test(25, 'My documents: stars need access, recent is per person and permission-filtered, checkouts list and check-in', function () use ($MD1, $MD2, $MF, $USERS) {
    $ids = static fn(array $r): array => array_column($r['json']['documents'] ?? [], 'id');
    $mine = static fn($who, string $kind): array => api($who, 'my_docs', ['kind' => $kind]);

    // stars
    expect(post('fin_view', 'star', ['id' => $MD1, 'on' => '1']), 200, 'viewer stars a file they can see');
    check((api('fin_view', 'doc', ['id' => $MD1])['json']['document']['starred'] ?? null) === true, 'doc API says starred');
    check((api('fin_con', 'doc', ['id' => $MD1])['json']['document']['starred'] ?? null) === false, 'a star is personal');
    check($ids($mine('fin_view', 'starred')) === [$MD1], 'starred list', $mine('fin_view', 'starred'));
    expect(post('fin_view', 'star', ['id' => $MD1, 'on' => '1']), 200, 'starring twice is harmless');
    check((int) q1('SELECT COUNT(*) FROM dms_stars WHERE user_id = ?', [$USERS['fin_view']]) === 1, 'still one star');
    $r = post('hr_mem', 'star', ['id' => $MD1, 'on' => '1']);
    check($r['status'] === 404 && (int) q1('SELECT COUNT(*) FROM dms_stars WHERE user_id = ?', [$USERS['hr_mem']]) === 0, 'another department cannot star it (404, nothing stored)', $r);
    expect(api('fin_view', 'star', ['id' => $MD1, 'on' => '0']), 405, 'star over GET');
    expect(post('fin_view', 'star', ['id' => $MD1, 'on' => '0'], [], ['csrf' => 'none']), 403, 'star without CSRF');

    // recent: own actions only, newest first, other people's actions never show
    api('fin_view', 'doc', ['id' => $MD2]);
    usleep(20000);
    api('fin_view', 'doc', ['id' => $MD1]);
    $rc = $mine('fin_view', 'recent');
    expect($rc, 200, 'recent list');
    check(array_slice($ids($rc), 0, 2) === [$MD1, $MD2], 'newest first', $ids($rc));
    check(($rc['json']['documents'][0]['last_action'] ?? '') === 'view' && str_ends_with((string) ($rc['json']['documents'][0]['last_at'] ?? ''), 'Z'), 'last action and UTC time', $rc['json']['documents'][0] ?? null);
    check(!in_array($MD2, $ids($mine('fin_con', 'recent')), true), "someone else's upload is not in my recent list");
    check(in_array($MD2, $ids($mine('fin_con2', 'recent')), true), 'my own upload is');
    check(!in_array($MD1, $ids($mine('hr_mem', 'recent')), true), 'a refused open does not count');
    expect(api('fin_view', 'my_docs', ['kind' => 'bogus']), 200, 'unknown kind falls back to recent');

    // a deny rule hides the file from recent and starred, without deleting the star
    expect(post('fin_da', 'acl_set', ['folder_id' => $MF, 'principal_type' => 'user', 'principal' => (string) $USERS['fin_view'], 'effect' => 'deny', 'perms' => ['VIEW']]), 200, 'deny the viewer this folder');
    check(!in_array($MD1, $ids($mine('fin_view', 'recent')), true) && $ids($mine('fin_view', 'starred')) === [], 'hidden from recent and starred');
    check((int) q1('SELECT COUNT(*) FROM dms_stars WHERE user_id = ?', [$USERS['fin_view']]) === 1, 'star kept for when access returns');
    $acl = q1("SELECT id FROM dms_acl WHERE folder_id = ? AND principal_type = 'user' AND principal = ?", [$MF, (string) $USERS['fin_view']]);
    expect(post('fin_da', 'acl_remove', ['folder_id' => $MF, 'id' => $acl]), 200, 'deny lifted');
    check($ids($mine('fin_view', 'starred')) === [$MD1], 'back in starred');

    // checkouts
    expect(post('fin_con', 'checkout', ['id' => $MD1]), 200, 'owner checks out');
    $co = $mine('fin_con', 'checkouts');
    check($ids($co) === [$MD1] && ($co['json']['counts']['checkouts'] ?? 0) === 1 && ($co['json']['documents'][0]['locked_by_me'] ?? false) === true, 'checkouts list and count', $co['json'] ?? null);
    check($ids($mine('fin_da', 'checkouts')) === [], "not in the Dept Admin's checkouts");
    expect(post('fin_con', 'checkin', ['id' => $MD1]), 200, 'check in');
    check($ids($mine('fin_con', 'checkouts')) === [], 'list empty again');

    // the recycle bin hides it; purge removes the star
    expect(post('fin_con', 'delete_doc', ['id' => $MD1]), 200, 'file to the recycle bin');
    check($ids($mine('fin_view', 'starred')) === [] && !in_array($MD1, $ids($mine('fin_view', 'recent')), true), 'deleted file in no list');
    expect(post('fin_da', 'purge', ['id' => $MD1]), 200, 'Dept Admin purges it');
    check((int) q1('SELECT COUNT(*) FROM dms_stars WHERE document_id = ?', [$MD1]) === 0, 'star removed with the file');
});

/* ══ 26. Office and text previews through an encrypted PDF copy (dms/lib/rendition.php) ══════════════════ */
$OF = $fx(post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Office-$RUN"]), 'office folder')['id'];
$docx = static fn(string $text): string => ooxml(['_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
                                                  'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . htmlspecialchars($text) . '</w:t></w:r></w:p></w:body></w:document>']);

test(26, 'Office previews: PDF copy made once, encrypted, audited; watermarked pages for Restricted; failure remembered; purge shreds it', function () use ($OF, $RUN, $docx, $TMP, $USERS) {
    global $ENV;
    $soffice = is_executable('/Applications/LibreOffice.app/Contents/MacOS/soffice') || is_executable('/usr/bin/soffice') || is_executable('/usr/bin/libreoffice');
    if (!$soffice) { note('LibreOffice is not installed here: only the "no converter" behaviour is checked'); }
    $blob = static fn(string $k): string => "$TMP/storage/objects/" . substr($k, 0, 2) . '/' . substr($k, 2, 2) . '/' . $k;

    $marker = "Turbine overhaul plan $RUN";
    $D = upload('fin_con', $OF, "Plan-$RUN.docx", $docx($marker))['json']['document_id'] ?? '';
    check(dms_is_uuid_t($D), 'docx uploaded');

    // switched off: no preview, exactly as before
    $ENV['DMS_SOFFICE'] = 'none';
    check((api('fin_view', 'doc', ['id' => $D])['json']['document']['previewable'] ?? null) === false, 'with the converter off the docx is not previewable');
    expect(api('fin_view', 'preview', ['id' => $D]), 415, 'preview with the converter off');
    unset($ENV['DMS_SOFFICE']);
    if (!$soffice) return;

    check((api('fin_view', 'doc', ['id' => $D])['json']['document']['previewable'] ?? null) === true, 'docx previewable with LibreOffice');
    $t0 = microtime(true);
    $r = api('fin_view', 'preview', ['id' => $D]);
    $first = microtime(true) - $t0;
    expect($r, 200, 'first preview (converts)');
    check(str_starts_with($r['body'], '%PDF-'), 'a PDF comes back', substr($r['body'], 0, 20));
    $tmpPdf = "$TMP/files/prev-$RUN.pdf";
    file_put_contents($tmpPdf, $r['body']);
    $txt = (string) shell_exec('/opt/homebrew/bin/pdftotext ' . escapeshellarg($tmpPdf) . ' - 2>/dev/null || pdftotext ' . escapeshellarg($tmpPdf) . ' - 2>/dev/null');
    check(str_contains($txt, $marker), 'the PDF holds the document text', mb_substr($txt, 0, 80));
    $row = qall('SELECT * FROM dms_renditions WHERE document_id = ?', [$D])[0] ?? [];
    check(($row['status'] ?? '') === 'ready' && (int) $row['size_bytes'] === strlen($r['body']) && hash('sha256', $r['body']) === $row['sha256'], 'rendition stored with its size and hash', $row);
    $raw = is_file($blob((string) ($row['storage_key'] ?? 'x'))) ? (string) file_get_contents($blob($row['storage_key'])) : '';
    check($raw !== '' && !str_contains($raw, '%PDF') && !str_contains($raw, 'Turbine'), 'the stored copy is encrypted');

    $t0 = microtime(true);
    $r2 = api('fin_view', 'preview', ['id' => $D]);
    expect($r2, 200, 'second preview');
    check($r2['body'] === $r['body'] && (int) q1('SELECT COUNT(*) FROM dms_renditions WHERE document_id = ?', [$D]) === 1, 'second preview reuses the copy (no new conversion)');
    note(sprintf('conversion %.1fs, reuse %.2fs', $first, microtime(true) - $t0));
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'preview' AND object_id = ? AND result = 'success' AND detail LIKE '%PDF copy%'", [$D]) === 2, 'each preview audited as a PDF copy');
    expect(api('hr_mem', 'preview', ['id' => $D]), 404, 'another department cannot preview it');
    $dl = api('fin_view', 'download', ['id' => $D]);
    check($dl['status'] === 200 && str_starts_with($dl['body'], 'PK'), 'download still gives the original docx');

    // Restricted: the viewer gets watermarked page images from the copy, never the file
    $R = upload('fin_con', $OF, "Secret-$RUN.docx", $docx("Restricted design $RUN"), ['classification' => 'restricted'])['json']['document_id'] ?? '';
    $doc = api('fin_view', 'doc', ['id' => $R])['json']['document'] ?? [];
    check(($doc['view_pages'] ?? false) === true, 'viewer offered the watermarked view of a restricted docx', $doc);
    expect(api('fin_view', 'preview', ['id' => $R]), 404, 'viewer cannot preview the restricted docx itself');
    $vi = api('fin_view', 'view_info', ['id' => $R]);
    check($vi['status'] === 200 && ($vi['json']['pages'] ?? 0) >= 1, 'page count from the copy', $vi);
    $pg = api('fin_view', 'view_page', ['id' => $R, 'page' => '1']);
    check($pg['status'] === 200 && str_starts_with($pg['body'], "\x89PNG"), 'page 1 as a watermarked PNG', ['status' => $pg['status'], 'head' => bin2hex(substr($pg['body'], 0, 8))]);

    // a conversion that fails is remembered and not retried on every click
    // ooxml() without a document relationship passes the upload checks, but LibreOffice cannot load it
    $B = upload('fin_con', $OF, "Broken-$RUN.docx", ooxml())['json']['document_id'] ?? '';
    $f = api('fin_view', 'preview', ['id' => $B]);
    check($f['status'] === 422 && str_contains($f['json']['error'] ?? '', 'Download it instead'), 'failed conversion → 422 with advice', $f);
    check(q1('SELECT status FROM dms_renditions WHERE document_id = ?', [$B]) === 'failed', 'failure recorded');
    $f2 = api('fin_view', 'preview', ['id' => $B]);
    check($f2['status'] === 422 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'preview' AND object_id = ? AND result = 'error' AND detail LIKE '%failed earlier%'", [$B]) === 1, 'not converted again within a day');

    // a new version gets its own copy; purge shreds every copy
    $nv = upload('fin_con', $OF, "Plan-$RUN.docx", $docx("$marker v2"), ['document_id' => $D]);
    check(in_array($nv['status'], [200, 201], true), 'new version uploaded', $nv);
    $r3 = api('fin_view', 'preview', ['id' => $D]);
    file_put_contents($tmpPdf, $r3['body']);
    $txt = (string) shell_exec('/opt/homebrew/bin/pdftotext ' . escapeshellarg($tmpPdf) . ' - 2>/dev/null || pdftotext ' . escapeshellarg($tmpPdf) . ' - 2>/dev/null');
    check(str_contains($txt, "$marker v2") && (int) q1('SELECT COUNT(*) FROM dms_renditions WHERE document_id = ?', [$D]) === 2, 'the new version is previewed from its own copy');
    $keys = array_values(array_filter(array_column(qall('SELECT storage_key FROM dms_renditions WHERE document_id = ?', [$D]), 'storage_key')));
    expect(post('fin_con', 'delete_doc', ['id' => $D]), 200, 'docx to the recycle bin');
    expect(api('fin_view', 'preview', ['id' => $D]), 404, 'no preview from the recycle bin');
    expect(post('fin_da', 'purge', ['id' => $D]), 200, 'purge');
    check($keys && !array_filter($keys, static fn($k) => is_file($blob($k))) && (int) q1('SELECT COUNT(*) FROM dms_renditions WHERE document_id = ?', [$D]) === 0, 'preview copies shredded with the document');
});

/* ══ 27. several files at once: classification and ZIP download (dms/lib/bulk.php) ════════════════════════ */
$BF = $fx(post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Bulk-$RUN"]), 'bulk folder')['id'];
$BF2 = $fx(post('fin_da', 'mkdir', ['parent_id' => $BF, 'name' => "Sub-$RUN"]), 'bulk subfolder')['id'];
$BD = [];
foreach (['A', 'B', 'C'] as $k) $BD[$k] = $fx(upload('fin_con', $BF, "Bulk-$k-$RUN.pdf", pdf("bulk $k $RUN")), "bulk doc $k")['document_id'];
$BD['dup'] = $fx(upload('fin_con', $BF2, "Bulk-A-$RUN.pdf", pdf("bulk A again $RUN")), 'bulk doc with a repeated name')['document_id'];
$BD['hr'] = $fx(upload('hr_mem', $HR_ROOT, "HR-only-$RUN.pdf", pdf("hr $RUN")), 'HR doc')['document_id'];

test(27, 'Bulk: classification per file with the single-file rules; ZIP needs DOWNLOAD on every file, is checked before sending, rate-limited and audited per file', function () use ($BD, $RUN, $AUD0, $TMP) {
    global $ENV;
    $cls = static fn(string $id) => q1('SELECT classification FROM dms_documents WHERE id = ?', [$id]);

    // classification
    $r = post('fin_con', 'bulk_classify', ['ids' => [$BD['A'], $BD['B'], $BD['hr']], 'classification' => 'confidential']);
    expect($r, 200, 'contributor raises three files (one of another department)');
    $res = array_column($r['json']['results'] ?? [], null, 'id');
    check(($res[$BD['A']]['ok'] ?? false) && ($res[$BD['B']]['ok'] ?? false) && ($r['json']['changed'] ?? 0) === 2, 'own department files changed', $r['json'] ?? null);
    check(($res[$BD['hr']]['ok'] ?? true) === false && array_key_exists('name', $res[$BD['hr']] ?? []) && $res[$BD['hr']]['name'] === null, 'the other department file is refused without its name', $res[$BD['hr']] ?? null);
    check($cls($BD['A']) === 'confidential' && $cls($BD['hr']) === 'internal', 'database matches');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'access_document' AND object_id = ? AND result = 'denied'", [$AUD0, $BD['hr']]) >= 1, 'the refusal is audited');
    $r = post('fin_con', 'bulk_classify', ['ids' => [$BD['A'], $BD['C']], 'classification' => 'internal']);
    $res = array_column($r['json']['results'] ?? [], null, 'id');
    check(($res[$BD['A']]['ok'] ?? true) === false && str_contains($res[$BD['A']]['error'] ?? '', 'Dept Admin') && ($res[$BD['C']]['unchanged'] ?? false) === true, 'contributor cannot lower; an unchanged file is reported as such', $res);
    expect(post('fin_da', 'bulk_classify', ['ids' => [$BD['A']], 'classification' => 'internal']), 200, 'Dept Admin lowers it');
    check($cls($BD['A']) === 'internal', 'lowered');
    expect(post('fin_view', 'bulk_classify', ['ids' => [$BD['C']], 'classification' => 'public']), 200, 'viewer request answered per file');
    check($cls($BD['C']) === 'internal', 'viewer changed nothing');
    $many = array_map(static fn($i) => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 101));
    expect(post('fin_da', 'bulk_classify', ['ids' => $many, 'classification' => 'public']), 422, 'more than 100 files');
    expect(post('fin_da', 'bulk_classify', ['ids' => [$BD['A']], 'classification' => 'secret']), 422, 'unknown classification');
    expect(post('fin_da', 'bulk_classify', ['ids' => [$BD['A']], 'classification' => 'public'], [], ['csrf' => 'none']), 403, 'without CSRF');

    // ZIP
    $z = post('fin_view', 'download_zip', ['ids' => [$BD['A'], $BD['C'], $BD['dup']]]);
    expect($z, 200, 'viewer downloads three files as a ZIP');
    $zp = "$TMP/files/bulk-$RUN.zip";
    file_put_contents($zp, $z['body']);
    $za = new ZipArchive();
    $okOpen = $za->open($zp, ZipArchive::CHECKCONS) === true;
    check($okOpen && $za->numFiles === 3, 'a valid ZIP with three entries');
    if ($okOpen) {
        $names = [];
        for ($i = 0; $i < $za->numFiles; $i++) $names[] = $za->getNameIndex($i);
        check($names === ["Bulk-A-$RUN.pdf", "Bulk-C-$RUN.pdf", "Bulk-A-$RUN (2).pdf"], 'repeated names get (2)', $names);
        check($za->getFromName("Bulk-A-$RUN.pdf") === pdf("bulk A $RUN") && $za->getFromName("Bulk-A-$RUN (2).pdf") === pdf("bulk A again $RUN"), 'contents are the original files');
        $za->close();
    }
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'download' AND result = 'success' AND detail LIKE '%in a ZIP of 3%' AND object_id IN (?, ?, ?)", [$AUD0, $BD['A'], $BD['C'], $BD['dup']]) === 3, 'one download audit row per file');

    $n0 = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'download' AND result = 'success'", [$AUD0]);
    $r = post('fin_view', 'download_zip', ['ids' => [$BD['A'], $BD['hr']]]);
    check($r['status'] === 404 && !str_starts_with($r['body'], 'PK'), 'one file of another department → nothing sent', $r['status']);
    expect(post('fin_da', 'bulk_classify', ['ids' => [$BD['B']], 'classification' => 'restricted']), 200, 'B made Restricted');
    $r = post('fin_view', 'download_zip', ['ids' => [$BD['A'], $BD['B']]]);
    check($r['status'] === 404 && !str_starts_with($r['body'], 'PK'), 'a Restricted file in the set → nothing sent to a viewer', $r['status']);
    $r = post('fin_da', 'download_zip', ['ids' => [$BD['A'], $BD['B']]]);
    check($r['status'] === 200 && str_starts_with($r['body'], 'PK'), 'the Dept Admin may include it');
    expect(api('fin_view', 'download_zip', ['ids' => $BD['A']]), 405, 'ZIP over GET');
    expect(post('fin_view', 'download_zip', ['ids' => [$BD['A']]], [], ['csrf' => 'none']), 403, 'ZIP without CSRF');
    $ids51 = array_map(static fn($i) => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 51));
    expect(post('fin_view', 'download_zip', ['ids' => $ids51]), 422, 'more than 50 files');

    $ENV['DMS_ZIP_MAX_MB'] = '0';
    $r = post('fin_view', 'download_zip', ['ids' => [$BD['A']]]);
    unset($ENV['DMS_ZIP_MAX_MB']);
    expect($r, 413, 'over the size cap');
    $ENV['DMS_DOWNLOAD_LIMIT'] = '4';   // 3 already in the window + 2 = 5 > 4
    $r = post('fin_view', 'download_zip', ['ids' => [$BD['A'], $BD['C']]]);
    unset($ENV['DMS_DOWNLOAD_LIMIT']);
    check($r['status'] === 429 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'download_zip' AND result = 'denied'", [$AUD0]) === 1, 'the files count against the download limit', $r['status']);
    $n1 = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'download' AND result = 'success'", [$AUD0]);
    check($n1 === $n0 + 2, 'refused ZIPs add no download rows (only the Dept Admin ZIP did)', [$n0, $n1]);

    // a tampered file stops the ZIP before anything is sent
    $key = (string) q1('SELECT v.storage_key FROM dms_versions v JOIN dms_documents d ON d.current_version_id = v.id WHERE d.id = ?', [$BD['C']]);
    $bp = "$TMP/storage/objects/" . substr($key, 0, 2) . '/' . substr($key, 2, 2) . '/' . $key;
    $orig = (string) file_get_contents($bp);
    $bad = $orig; $bad[strlen($bad) - 20] = chr(ord($bad[strlen($bad) - 20]) ^ 1);
    file_put_contents($bp, $bad);
    $r = post('fin_view', 'download_zip', ['ids' => [$BD['A'], $BD['C']]]);
    file_put_contents($bp, $orig);
    check($r['status'] === 500 && !str_starts_with($r['body'], 'PK') && str_contains($r['json']['error'] ?? '', 'integrity'), 'tampered file → clean 500, no ZIP bytes', $r['status']);
});

/* ══ 28. comments and @mentions (dms/lib/comments.php) ═══════════════════════════════════════════════════════ */
$CD = $fx(upload('fin_con', $FIN_ROOT, "Comment-$RUN.pdf", pdf("comment $RUN")), 'commented doc')['document_id'];

test(28, 'Comments: only people who can open the file read and write them; mentions only reach such people and notify them with a link; removal by the writer or the Dept Admin, kept and audited', function () use ($CD, $RUN, $AUD0) {
    global $USERS, $ENV;
    $name = static fn(string $k) => (string) q1('SELECT name FROM users WHERE id = ?', [$USERS[$k]]);
    $notes = static fn(string $k, string $kind) => qall('SELECT message, document_id FROM dms_notifications WHERE user_id = ? AND kind = ? ORDER BY id', [$USERS[$k], $kind]);

    $r = api('fin_view', 'comments', ['id' => $CD]);
    check($r['status'] === 200 && ($r['json']['comments'] ?? null) === [], 'a viewer of the department reads the (empty) comments', $r['status']);
    expect(api('hr_mem', 'comments', ['id' => $CD]), 404, 'another department: not found');
    expect(post('hr_mem', 'comment_add', ['id' => $CD, 'body' => 'hi']), 404, 'another department cannot comment');

    $pp = array_column(api('fin_view', 'comment_people', ['id' => $CD])['json']['people'] ?? [], 'id');
    check(in_array($USERS['fin_da'], $pp, true) && in_array($USERS['fin_con2'], $pp, true) && !in_array($USERS['hr_mem'], $pp, true)
        && !in_array($USERS['fin_view'], $pp, true) && !in_array($USERS['sa1'], $pp, true), 'people to mention: members who can open it, not oneself, not another department, not IT', $pp);

    // fin_view mentions the Dept Admin (named in the text), HR (cannot open it) and fin_con2 (not named in the text)
    $body = "Please check page 2, @{$name('fin_da')}.\r\n<b>not bold</b>\x07";
    $r = post('fin_view', 'comment_add', ['id' => $CD, 'body' => $body, 'mentions' => [$USERS['fin_da'], $USERS['hr_mem'], (string) $USERS['fin_con2']]]);
    expect($r, 200, 'comment added');
    check(($r['json']['notified'] ?? 0) === 1 && ($r['json']['dropped'] ?? 0) === 2, 'one mention kept, two dropped', $r['json'] ?? null);
    $m = $notes('fin_da', 'mention');
    check(count($m) === 1 && $m[0]['document_id'] === $CD && str_contains($m[0]['message'], $name('fin_view') . ' mentioned you on "Comment-' . $RUN . '.pdf"'), 'the Dept Admin is notified with the file', $m);
    check(!$notes('hr_mem', 'mention') && !$notes('fin_con2', 'mention'), 'nobody else is notified');
    $o = $notes('fin_con', 'comment');
    check(count($o) === 1 && $o[0]['document_id'] === $CD, 'the owner hears about the comment', $o);

    $n = api('fin_da', 'notifications')['json']['notifications'][0] ?? [];
    check(($n['document_id'] ?? '') === $CD && ($n['workspace_id'] ?? '') !== '' && ($n['folder_id'] ?? '') !== '', 'the notification list can open the file', $n);

    // mentioning the owner: one mention, no second "comment" notification
    expect(post('fin_da', 'comment_add', ['id' => $CD, 'body' => "Done. @{$name('fin_con')} please upload v2", 'mentions' => [$USERS['fin_con']]]), 200, 'Dept Admin mentions the owner');
    check(count($notes('fin_con', 'mention')) === 1 && count($notes('fin_con', 'comment')) === 1, 'the owner gets the mention only');

    $list = api('fin_con2', 'comments', ['id' => $CD])['json']['comments'] ?? [];
    check(count($list) === 2 && $list[0]['body'] === "Please check page 2, @{$name('fin_da')}.\n<b>not bold</b>" && ($list[0]['mentions'][0]['id'] ?? 0) === $USERS['fin_da']
        && $list[0]['can_delete'] === false && ($list[0]['version_no'] ?? 0) === 1, 'stored as plain text (line ends and control characters cleaned), with its mention and version', $list[0] ?? null);

    expect(post('fin_view', 'comment_add', ['id' => $CD, 'body' => "  \n "]), 422, 'empty comment');
    expect(post('fin_view', 'comment_add', ['id' => $CD, 'body' => str_repeat('x', 2001)]), 422, 'over 2,000 characters');
    expect(post('fin_view', 'comment_add', ['id' => $CD, 'body' => 'x', 'mentions' => range(1, 11)]), 422, 'more than 10 mentions');
    expect(post('fin_view', 'comment_add', ['id' => $CD, 'body' => 'x'], [], ['csrf' => 'none']), 403, 'without CSRF');
    expect(api('fin_view', 'comment_add', ['id' => $CD, 'body' => 'x']), 405, 'over GET');

    // removal
    $c1 = $list[0]['id']; $c2 = $list[1]['id'];
    expect(post('fin_con2', 'comment_delete', ['id' => $CD, 'comment_id' => $c1]), 403, 'someone else cannot remove it');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'comment_delete' AND result = 'denied' AND object_id = ?", [$AUD0, $CD]) === 1, 'the refusal is audited');
    expect(post('fin_view', 'comment_delete', ['id' => $CD, 'comment_id' => $c1]), 200, 'the writer removes it');
    expect(post('fin_view', 'comment_delete', ['id' => $CD, 'comment_id' => $c1]), 404, 'already removed');
    expect(post('fin_da', 'comment_delete', ['id' => $CD, 'comment_id' => $c2]), 200, 'the Dept Admin removes their own');
    $list = api('fin_con', 'comments', ['id' => $CD])['json']['comments'] ?? [];
    check(count($list) === 2 && $list[0]['body'] === null && $list[0]['mentions'] === [] && ($list[0]['deleted']['by'] ?? '') === $name('fin_view'), 'shown as removed, text gone from the answer', $list[0] ?? null);
    check(q1('SELECT body FROM dms_comments WHERE id = ?', [$c1]) !== null, 'the row is kept');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'comment' AND object_id = ?", [$AUD0, $CD]) === 2
        && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'comment_delete' AND result = 'success' AND object_id = ?", [$AUD0, $CD]) === 2, 'comments and removals audited');
    $c3 = post('fin_con', 'comment_add', ['id' => $CD, 'body' => 'third'])['json']['comment'] ?? 0;
    expect(post('fin_da', 'comment_delete', ['id' => $CD, 'comment_id' => $c3]), 200, 'the Dept Admin removes another person\'s comment');
    expect(post('fin_con', 'comment_delete', ['id' => $CD, 'comment_id' => 999999999]), 404, 'unknown comment');

    // Restricted: the viewer reads comments only while they can read the file (watermarked pages)
    expect(post('fin_da', 'update_meta', ['id' => $CD, 'classification' => 'restricted']), 200, 'made Restricted');
    expect(api('fin_view', 'comments', ['id' => $CD]), 200, 'viewer with the watermarked view still reads comments');
    $ENV['DMS_RESTRICTED_VIEW'] = 'false';
    $r = api('fin_view', 'comments', ['id' => $CD]);
    $r2 = post('fin_view', 'comment_add', ['id' => $CD, 'body' => 'x']);
    $pp = array_column(api('fin_da', 'comment_people', ['id' => $CD])['json']['people'] ?? [], 'id');
    unset($ENV['DMS_RESTRICTED_VIEW']);
    check($r['status'] === 403 && $r2['status'] === 403, 'details only: no comments to read or write', [$r['status'], $r2['status']]);
    check(!in_array($USERS['fin_view'], $pp, true) && !in_array($USERS['fin_con'], $pp, true), 'and such people cannot be mentioned', $pp);
});

/* ══ 29. related documents (dms/lib/links.php) ═══════════════════════════════════════════════════════════════ */
$LK = [];
foreach (['A', 'B', 'C'] as $k) $LK[$k] = $fx(upload('fin_con', $FIN_ROOT, "Link-$k-$RUN.pdf", pdf("link $k $RUN")), "link doc $k")['document_id'];
$LK['H'] = $fx(upload('hr_mem', $HR_ROOT, "Link-HR-$RUN.pdf", pdf("link hr $RUN")), 'link HR doc')['document_id'];

test(29, 'Related files: linking needs edit rights here and sight of the other file; a link shows only to people who see both files, quietly; one link per pair; removal and audit', function () use ($LK, $RUN, $AUD0) {
    $links = static fn(string $who, string $id) => api($who, 'links', ['id' => $id])['json']['links'] ?? null;

    $r = post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['B'], 'kind' => 'supersedes', 'note' => "  replaces\tthe draft  "]);
    expect($r, 200, 'contributor links A → B (replaces)');
    $l = $links('fin_view', $LK['A']);
    check(count($l ?? []) === 1 && $l[0]['kind'] === 'supersedes' && $l[0]['direction'] === 'out' && $l[0]['doc']['id'] === $LK['B']
        && $l[0]['note'] === 'replaces the draft' && $l[0]['can_remove'] === false && $l[0]['doc']['workspace'] === null, 'a viewer sees it from A (cannot remove it)', $l);
    $l = $links('fin_view', $LK['B']);
    check(($l[0]['direction'] ?? '') === 'in' && ($l[0]['doc']['id'] ?? '') === $LK['A'], 'and from B, the other way round');
    check(api('fin_view', 'links', ['id' => $LK['A']])['json']['can_add'] === false, 'a viewer is not offered "Link"');

    expect(post('fin_view', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['C']]), 403, 'viewer cannot link');
    expect(post('fin_con', 'link_add', ['id' => $LK['B'], 'target_id' => $LK['A'], 'kind' => 'related']), 409, 'the same pair the other way round');
    expect(post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['A']]), 422, 'a file to itself');
    expect(post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['C'], 'kind' => 'copies']), 422, 'unknown kind');
    expect(post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['C'], 'note' => str_repeat('n', 201)]), 422, 'note over 200 characters');
    expect(post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['C']], [], ['csrf' => 'none']), 403, 'without CSRF');
    expect(api('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['C']]), 405, 'over GET');
    expect(api('hr_mem', 'links', ['id' => $LK['A']]), 404, 'another department cannot list the links of A');

    // a file the person cannot see: refused as "not found", the refusal audited on this file
    $r = post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['H']]);
    check($r['status'] === 404 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'link' AND result = 'denied' AND object_id = ?", [$AUD0, $LK['A']]) === 1, 'cannot link to a file of another department', $r['status']);

    // someone in both departments links across them; each side sees the link only if it sees both files
    expect(post('multi', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['H'], 'kind' => 'attachment_of']), 200, 'a Dept Admin of both links A to the HR file');
    $l = $links('multi', $LK['A']);
    $h = array_values(array_filter($l ?? [], static fn($x) => $x['doc']['id'] === $LK['H']));
    check(count($l ?? []) === 2 && ($h[0]['doc']['workspace'] ?? '') !== '' && $h[0]['can_remove'] === true, 'they see both links, the HR one with its workspace', $l);
    $denied0 = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND result = 'denied' AND user_id IN (SELECT id FROM users WHERE email LIKE '%@dms-test.local')", [$AUD0]);
    check(count($links('fin_view', $LK['A']) ?? []) === 1, 'a Finance viewer does not see the HR link at all (not even counted)');
    check(count($links('hr_mem', $LK['H']) ?? []) === 0, 'an HR member does not see the Finance file');
    $denied1 = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND result = 'denied' AND user_id IN (SELECT id FROM users WHERE email LIKE '%@dms-test.local')", [$AUD0]);
    check($denied1 === $denied0, 'leaving hidden files out writes no "denied" rows (nobody asked for them)', [$denied0, $denied1]);

    // recycle bin hides the link; restoring brings it back
    expect(post('fin_con', 'link_add', ['id' => $LK['A'], 'target_id' => $LK['C'], 'kind' => 'related']), 200, 'A related to C');
    expect(post('fin_con', 'delete_doc', ['id' => $LK['C']]), 200, 'C to the recycle bin');
    check(!in_array($LK['C'], array_column(array_column($links('fin_con', $LK['A']) ?? [], 'doc'), 'id'), true), 'the link to a binned file is hidden');
    expect(post('fin_da', 'restore', ['type' => 'document', 'id' => $LK['C']]), 200, 'C restored by the Dept Admin');
    check(in_array($LK['C'], array_column(array_column($links('fin_con', $LK['A']) ?? [], 'doc'), 'id'), true), 'and the link is back');

    // removal
    $ab = array_values(array_filter($links('fin_con', $LK['A']) ?? [], static fn($x) => $x['doc']['id'] === $LK['B']))[0]['id'] ?? 0;
    expect(post('fin_view', 'link_remove', ['id' => $LK['A'], 'link_id' => $ab]), 403, 'viewer cannot remove');
    expect(post('hr_mem', 'link_remove', ['id' => $LK['H'], 'link_id' => $ab]), 404, 'a link of other files, through another file');
    expect(post('fin_con2', 'link_remove', ['id' => $LK['B'], 'link_id' => $ab]), 200, 'another contributor who can edit B removes it');
    expect(post('fin_con', 'link_remove', ['id' => $LK['A'], 'link_id' => $ab]), 404, 'already gone');
    $aud = static fn(string $act) => (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = ? AND result = 'success' AND object_id IN (?, ?) AND detail LIKE ?", [$AUD0, $act, $LK['A'], $LK['B'], "%link $ab"]);
    check($aud('link') === 2 && $aud('unlink') === 2, 'adding and removing audited on both files', [$aud('link'), $aud('unlink')]);

    // purging a file removes its links
    $n0 = (int) q1('SELECT COUNT(*) FROM dms_doc_links WHERE from_id = ? OR to_id = ?', [$LK['C'], $LK['C']]);
    q('DELETE FROM dms_documents WHERE id = ?', [$LK['C']]);
    check($n0 === 1 && (int) q1('SELECT COUNT(*) FROM dms_doc_links WHERE from_id = ? OR to_id = ?', [$LK['C'], $LK['C']]) === 0, 'links go with a purged file');
});

/* ══ 30. sharing one file outside the department (dms/lib/shares.php) ═══════════════════════════════════════ */
$SH = $fx(upload('fin_con', $FIN_ROOT, "Share-$RUN.pdf", pdf("share $RUN")), 'shared doc')['document_id'];
$SH2 = $fx(upload('fin_con', $FIN_ROOT, "NotShared-$RUN.pdf", pdf("not shared $RUN")), 'unshared doc')['document_id'];

test(30, 'Sharing: Dept Admin only, to a named non-member with a reason and an end date; read access to that one file only; Confidential view only, Restricted never; ends on expiry, revoke or by the person; audited', function () use ($SH, $SH2, $RUN, $AUD0, $FIN_ROOT) {
    global $USERS;
    $emp = static fn(string $k) => (string) q1('SELECT employee_id FROM users WHERE id = ?', [$USERS[$k]]);
    $share = static fn(string $by, string $to, array $x = []) => post($by, 'share_add', $x + ['id' => $SH, 'who' => $emp($to), 'days' => 30, 'download' => true, 'reason' => 'Audit query 2026/14']);

    expect(api('hr_mem', 'doc', ['id' => $SH]), 404, 'before sharing: HR cannot see it');
    $r = $share('fin_con', 'hr_mem');
    check($r['status'] === 403 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'share' AND result = 'denied' AND object_id = ?", [$AUD0, $SH]) === 1, 'a contributor cannot share (audited)', $r['status']);
    expect(api('fin_con', 'shares', ['id' => $SH]), 403, 'a contributor cannot see who it is shared with');

    expect($share('fin_da', 'hr_mem'), 200, 'the Dept Admin shares it with an HR member for 30 days, with download');
    $doc = api('hr_mem', 'doc', ['id' => $SH]);
    check($doc['status'] === 200 && ($doc['json']['document']['shared_with_me']['reason'] ?? '') === 'Audit query 2026/14', 'HR now sees it, and why', $doc['status']);
    check(array_values(array_diff($doc['json']['document']['perms'] ?? [], ['VIEW', 'PREVIEW', 'DOWNLOAD'])) === [], 'read rights only', $doc['json']['document']['perms'] ?? null);
    expect(api('hr_mem', 'preview', ['id' => $SH]), 200, 'preview');
    $dl = api('hr_mem', 'download', ['id' => $SH]);
    check($dl['status'] === 200 && $dl['body'] === pdf("share $RUN"), 'download');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'download' AND object_id = ? AND user_id = ? AND detail LIKE '%[shared]%'", [$AUD0, $SH, $USERS['hr_mem']]) === 1, 'the download is audited as through a share');
    expect(api('hr_mem', 'doc', ['id' => $SH2]), 404, 'another file in the same folder stays hidden');
    expect(api('hr_mem', 'list', ['folder_id' => $FIN_ROOT]), 404, 'the folder stays hidden');
    check(!in_array($SH, array_column(api('hr_mem', 'search', ['q' => "Share-$RUN"])['json']['results'] ?? [], 'id'), true), 'search does not find it (it is in "Shared with you" only)');
    $sw = api('hr_mem', 'shared_with_me')['json']['documents'] ?? [];
    check(count($sw) === 1 && $sw[0]['id'] === $SH && in_array('DOWNLOAD', $sw[0]['perms'], true), '"Shared with you" lists it', $sw);
    expect(post('hr_mem', 'update_meta', ['id' => $SH, 'title' => 'x']), 404, 'cannot change its details');
    expect(post('hr_mem', 'delete_doc', ['id' => $SH]), 404, 'cannot delete it');
    expect(post('hr_mem', 'share_add', ['id' => $SH, 'who' => $emp('p2_mem'), 'days' => 7, 'reason' => 'pass it on']), 403, 'cannot share it on');
    $n = qall("SELECT user_id, document_id FROM dms_notifications WHERE kind = 'share' AND document_id = ? ORDER BY id", [$SH]);
    check(array_map('intval', array_column($n, 'user_id')) === [$USERS['hr_mem'], $USERS['fin_con']], 'the person and the owner are told', $n);

    expect($share('fin_da', 'hr_mem'), 409, 'already shared with them');
    expect($share('fin_da', 'fin_da'), 422, 'with oneself');
    expect($share('fin_da', 'fin_view'), 409, 'with a member of the workspace');
    expect($share('fin_da', 'sa1'), 422, 'with an IT Super Admin');
    expect(post('fin_da', 'share_add', ['id' => $SH, 'who' => 'nobody-' . $RUN, 'days' => 7, 'reason' => 'reason here']), 404, 'unknown person');
    expect($share('fin_da', 'p2_mem', ['days' => 0]), 422, '0 days');
    expect($share('fin_da', 'p2_mem', ['days' => 91]), 422, '91 days');
    expect($share('fin_da', 'p2_mem', ['reason' => 'abc']), 422, 'reason too short');
    expect(post('fin_da', 'share_add', ['id' => $SH, 'who' => $emp('p2_mem'), 'days' => 7, 'reason' => 'reason here'], [], ['csrf' => 'none']), 403, 'without CSRF');
    expect(api('fin_da', 'share_add', ['id' => $SH, 'who' => $emp('p2_mem'), 'days' => 7, 'reason' => 'reason here']), 405, 'over GET');
    q('UPDATE users SET created_by = ? WHERE id = ?', [$USERS['fin_da'], $USERS['p2_mem']]);
    $r = $share('fin_da', 'p2_mem');
    q('UPDATE users SET created_by = NULL WHERE id = ?', [$USERS['p2_mem']]);
    expect($r, 403, 'with an account the Dept Admin created (lineage)');

    // classification: Confidential is view only, Restricted ends it while it lasts
    expect(post('fin_da', 'update_meta', ['id' => $SH, 'classification' => 'confidential']), 200, 'made Confidential');
    expect(api('hr_mem', 'download', ['id' => $SH]), 404, 'Confidential: no download through a share');
    expect(api('hr_mem', 'preview', ['id' => $SH]), 200, 'but still viewable');
    expect(post('fin_da', 'update_meta', ['id' => $SH, 'classification' => 'restricted']), 200, 'made Restricted');
    expect(api('hr_mem', 'doc', ['id' => $SH]), 404, 'Restricted: the share stops working');
    check((api('hr_mem', 'shared_with_me')['json']['documents'] ?? ['x']) === [], 'and it leaves "Shared with you"');
    $r = api('fin_da', 'shares', ['id' => $SH]);
    check(str_contains($r['json']['blocked'] ?? '', 'Restricted') && count($r['json']['shares'] ?? []) === 1, 'the Dept Admin sees why it cannot be shared now, and the existing share', $r['json'] ?? null);
    expect($share('fin_da', 'p2_mem'), 409, 'Restricted files cannot be shared');
    expect(post('fin_da', 'update_meta', ['id' => $SH, 'classification' => 'internal']), 200, 'back to Internal');
    expect(api('hr_mem', 'doc', ['id' => $SH]), 200, 'the share works again until its end date');

    // someone with no workspace at all
    expect($share('fin_da', 'outsider', ['download' => false]), 200, 'shared, view only, with someone in no workspace');
    $sw = api('outsider', 'shared_with_me')['json']['documents'] ?? [];
    check(count($sw) === 1 && !in_array('DOWNLOAD', $sw[0]['perms'], true), 'they see it, view only', $sw);
    expect(api('outsider', 'download', ['id' => $SH]), 404, 'no download');

    // ending: by the Dept Admin, by the person, and by the date
    $list = array_column(api('fin_da', 'shares', ['id' => $SH])['json']['shares'] ?? [], null, 'employee_id');
    $sOut = $list[$emp('outsider')]['id'] ?? 0;
    $sHr = $list[$emp('hr_mem')]['id'] ?? 0;
    expect(post('hr_mem', 'share_revoke', ['id' => $SH, 'share_id' => $sOut]), 404, 'nobody else can end someone\'s share');
    expect(post('fin_da', 'share_revoke', ['id' => $SH, 'share_id' => $sOut]), 200, 'the Dept Admin ends one');
    expect(api('outsider', 'doc', ['id' => $SH]), 404, 'access gone at once');
    check((int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'share' AND message LIKE '%ended your access%'", [$USERS['outsider']]) === 1, 'and they are told');
    expect(post('fin_da', 'share_revoke', ['id' => $SH, 'share_id' => $sOut]), 404, 'already ended');
    expect($share('fin_da', 'p2_mem'), 200, 'shared with a member of another project');
    $sP2 = (int) q1('SELECT id FROM dms_shares WHERE document_id = ? AND user_id = ? AND revoked_at IS NULL', [$SH, $USERS['p2_mem']]);
    expect(post('p2_mem', 'share_revoke', ['id' => $SH, 'share_id' => $sP2]), 200, 'they remove it from their own list');
    expect(api('p2_mem', 'doc', ['id' => $SH]), 404, 'and can no longer open it');
    q('UPDATE dms_shares SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?', [$sHr]);
    expect(api('hr_mem', 'doc', ['id' => $SH]), 404, 'past its end date: gone');
    $all = api('fin_da', 'shares', ['id' => $SH])['json']['shares'] ?? [];
    check(count($all) === 3 && !array_filter($all, static fn($s) => $s['active']), 'ended shares stay listed for the Dept Admin', $all);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'share' AND result = 'success' AND object_id = ?", [$AUD0, $SH]) === 3
        && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'unshare' AND result = 'success' AND object_id = ?", [$AUD0, $SH]) === 2, 'shares and endings audited');
});

/* ══ 31. comparing two versions (dms/lib/compare.php) ════════════════════════════════════════════════════════ */
test(31, 'Compare: text of two versions line by line with word marks; needs PREVIEW; nothing kept on disk; identical, no-text, Restricted, scanning, rate limit and tampering handled', function () use ($RUN, $AUD0, $FIN_ROOT, $TMP) {
    global $ENV;
    $vid = static fn(string $doc, int $no) => (string) q1('SELECT id FROM dms_versions WHERE document_id = ? AND version_no = ?', [$doc, $no]);
    $tmpLeft = static fn() => count(glob("$TMP/storage/tmp/cmp-*") ?: []);

    $v1 = "Overhaul plan\nRate is Rs 5,000 per unit\nLine three stays\nThis line goes away\n";
    $v2 = "Overhaul plan\nRate is Rs 10,000 per unit\nLine three stays\nA new closing line\n";
    $D = upload('fin_con', $FIN_ROOT, "Compare-$RUN.txt", $v1)['json']['document_id'] ?? '';
    expect(upload('fin_con', null, "Compare-$RUN.txt", $v2, ['document_id' => $D]), 200, 'v2 uploaded');
    $r = api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 2), 'to' => $vid($D, 1)]);
    expect($r, 200, 'a viewer compares (versions given the other way round)');
    $res = $r['json']['result'] ?? [];
    check(($r['json']['from']['version_no'] ?? 0) === 1 && ($r['json']['to']['version_no'] ?? 0) === 2, 'older first');
    check(($res['added'] ?? 0) === 2 && ($res['removed'] ?? 0) === 2 && !$res['same'], 'two lines out, two in', $res);
    $del = array_values(array_filter($res['rows'] ?? [], static fn($x) => $x['t'] === '-'));
    $add = array_values(array_filter($res['rows'] ?? [], static fn($x) => $x['t'] === '+'));
    $chg = static fn(array $row) => implode('|', array_map(static fn($w) => $w[0], array_filter($row['words'] ?? [], static fn($w) => $w[1])));
    check($chg($del[0] ?? []) === '5,000' && $chg($add[0] ?? []) === '10,000', 'the changed word is marked', [$del[0] ?? null, $add[0] ?? null]);
    check(($del[0]['a'] ?? 0) === 2 && ($add[0]['b'] ?? 0) === 2, 'with line numbers');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'compare' AND result = 'success' AND object_id = ? AND detail LIKE 'v1 with v2: +2 -2%'", [$AUD0, $D]) === 1, 'audited');
    check($tmpLeft() === 0, 'no decrypted copy left on disk');

    expect(api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 1)]), 422, 'the same version twice');
    expect(api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => '00000000-0000-4000-8000-000000000000']), 422, 'a version of another file');
    expect(api('hr_mem', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 2)]), 404, 'another department');

    expect(upload('fin_con', null, "Compare-$RUN.txt", $v2, ['document_id' => $D]), 200, 'v3 = v2');
    $r = api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 2), 'to' => $vid($D, 3)]);
    check(($r['json']['identical'] ?? false) === true, 'identical files are said to be identical');

    // Word: paragraphs
    $docx = static function (array $paras) use ($TMP): string {
        $p = "$TMP/files/" . bin2hex(random_bytes(6)) . '.docx';
        $z = new ZipArchive();
        $z->open($p, ZipArchive::CREATE);
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $body = implode('', array_map(static fn($t) => '<w:p><w:r><w:t>' . htmlspecialchars($t) . '</w:t></w:r></w:p>', $paras));
        $z->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>');
        $z->close();
        $c = (string) file_get_contents($p);
        unlink($p);
        return $c;
    };
    $W = upload('fin_con', $FIN_ROOT, "Compare-$RUN.docx", $docx(['Scope of work', 'Penalty is 2 percent per week', 'Signed']))['json']['document_id'] ?? '';
    expect(upload('fin_con', null, "Compare-$RUN.docx", $docx(['Scope of work', 'Penalty is 5 percent per week', 'Signed']), ['document_id' => $W]), 200, 'Word v2');
    $r = api('fin_view', 'compare', ['id' => $W, 'from' => $vid($W, 1), 'to' => $vid($W, 2)]);
    $rows = $r['json']['result']['rows'] ?? [];
    check($r['status'] === 200 && ($r['json']['result']['added'] ?? 0) === 1 && $chg(array_values(array_filter($rows, static fn($x) => $x['t'] === '+'))[0] ?? []) === '5', 'Word paragraphs compared', $r['json'] ?? $r['status']);

    // a PDF with no text layer (scanned)
    $P = upload('fin_con', $FIN_ROOT, "Scan-$RUN.pdf", pdf("scan a $RUN"))['json']['document_id'] ?? '';
    expect(upload('fin_con', null, "Scan-$RUN.pdf", pdf("scan b $RUN"), ['document_id' => $P]), 200, 'PDF v2');
    $r = api('fin_view', 'compare', ['id' => $P, 'from' => $vid($P, 1), 'to' => $vid($P, 2)]);
    check($r['status'] === 422 && str_contains($r['json']['error'] ?? '', 'no text'), 'no text: said so', $r['json'] ?? null);

    // a version still being scanned
    q("UPDATE dms_versions SET scan_status = 'pending' WHERE id = ?", [$vid($D, 1)]);
    $r = api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 2)]);
    q("UPDATE dms_versions SET scan_status = 'not_scanned' WHERE id = ?", [$vid($D, 1)]);
    expect($r, 409, 'a version being scanned');

    // rate limit: a comparison counts as two files
    $ENV['DMS_DOWNLOAD_LIMIT'] = '1';
    $r = api('fin_con2', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 2)]);
    unset($ENV['DMS_DOWNLOAD_LIMIT']);
    check($r['status'] === 429 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'compare' AND result = 'denied' AND object_id = ?", [$AUD0, $D]) === 1, 'rate limited and audited', $r['status']);

    // tampered version: clean 500, nothing left on disk
    $key = (string) q1('SELECT storage_key FROM dms_versions WHERE id = ?', [$vid($D, 1)]);
    $bp = "$TMP/storage/objects/" . substr($key, 0, 2) . '/' . substr($key, 2, 2) . '/' . $key;
    $orig = (string) file_get_contents($bp);
    $bad = $orig; $bad[strlen($bad) - 20] = chr(ord($bad[strlen($bad) - 20]) ^ 1);
    file_put_contents($bp, $bad);
    $r = api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 2)]);
    file_put_contents($bp, $orig);
    check($r['status'] === 500 && str_contains($r['json']['error'] ?? '', 'integrity') && $tmpLeft() === 0, 'tampered: clean 500, no copy left', $r['status']);

    // Restricted: the viewer has page pictures at most, never text
    expect(post('fin_da', 'update_meta', ['id' => $D, 'classification' => 'restricted']), 200, 'made Restricted');
    expect(api('fin_view', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 2)]), 404, 'viewer cannot compare a Restricted file');
    expect(api('fin_da', 'compare', ['id' => $D, 'from' => $vid($D, 1), 'to' => $vid($D, 2)]), 200, 'the Dept Admin can');
});

/* ══ 32. reports (dms/lib/reports.php) ═══════════════════════════════════════════════════════════════════════ */
test(32, 'Reports: Dept Admin, project admin and IT only; figures match the tables; bars add up to the totals; a new upload, two opens, a refusal and a stale check-out show up; audited', function () use ($RUN, $AUD0, $FIN_ROOT, $WS_FIN, $WS_HR) {
    $rep = static fn(string $who, $days = 30, ?string $ws = null) => api($who, 'report', ['workspace_id' => $ws ?? $WS_FIN, 'days' => (string) $days]);
    // who may see it
    expect($rep('fin_con'), 404, 'a contributor cannot');
    expect($rep('fin_view'), 404, 'a viewer cannot');
    expect($rep('hr_mem'), 404, 'another department cannot');
    expect($rep('p2_da'), 404, "another project's Dept Admin cannot");
    expect($rep('pa'), 200, 'the project admin can');
    expect($rep('sa1'), 200, 'IT can');
    expect($rep('fin_da', 30, '00000000-0000-4000-8000-000000000000'), 404, 'an unknown workspace');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'report' AND result = 'denied' AND workspace_id = ?", [$AUD0, $WS_FIN]) >= 4, 'refusals audited');

    $a = $rep('fin_da');
    expect($a, 200, 'the Dept Admin can');
    $A = $a['json'];
    check(count($A['bars']) === 30 && $A['period']['per'] === 1, '30 daily bars');
    check(count($rep('fin_da', 91)['json']['bars'] ?? []) === 13 && count($rep('fin_da', 364)['json']['bars'] ?? []) === 52, '13 and 52 weekly bars');
    check(($rep('fin_da', 7)['json']['period']['days'] ?? 0) === 30, 'an unknown period falls back to 30 days');
    check($A['now']['files'] === (int) q1('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND deleted_at IS NULL', [$WS_FIN]), 'file count matches the table');
    check(array_sum(array_column($A['by_class'], 'n')) === $A['now']['files'] && array_sum(array_column($A['by_type'], 'n')) === $A['now']['files'], 'type and classification split add up to the files');
    check(array_column($A['by_class'], 'key') === ['public', 'internal', 'confidential', 'restricted'], 'classifications in a fixed order');
    check(array_sum(array_column($A['bars'], 'uploads')) === $A['in_period']['uploads'] && array_sum(array_column($A['bars'], 'opens')) === $A['in_period']['opens'], 'bars add up to the totals');
    check($A['reviews']['open'] === (int) q1("SELECT COUNT(*) FROM dms_reviews WHERE workspace_id = ? AND status = 'in_review'", [$WS_FIN]), 'open reviews match');

    // something happens
    $D = upload('fin_con', $FIN_ROOT, "Report-$RUN.pdf", pdf("report $RUN"))['json']['document_id'] ?? '';
    expect(api('fin_view', 'download', ['id' => $D]), 200, 'opened once');
    expect(api('fin_con2', 'download', ['id' => $D]), 200, 'opened twice');
    expect(api('hr_mem', 'download', ['id' => $D]), 404, 'a refusal');
    q('UPDATE dms_documents SET locked_by = ?, locked_at = NOW() - INTERVAL 20 DAY WHERE id = ?', [$GLOBALS['USERS']['fin_con'], $D]);
    $B = $rep('fin_da')['json'];
    check($B['now']['files'] === $A['now']['files'] + 1 && $B['in_period']['new_files'] === $A['in_period']['new_files'] + 1, 'the new file is counted');
    check(end($B['bars'])['uploads'] === end($A['bars'])['uploads'] + 1, 'in the last bar');
    check($B['in_period']['opens'] === $A['in_period']['opens'] + 2 && end($B['bars'])['opens'] === end($A['bars'])['opens'] + 2, 'two opens counted');
    $top = array_values(array_filter($B['top_files'], static fn($f) => $f['id'] === $D));
    check(!$top || ($top[0]['opens'] === 2 && $top[0]['people'] === 2), 'opens and people of the file', $top);
    check($B['in_period']['refused'] > $A['in_period']['refused'], 'the refusal counted');
    check(in_array($D, array_column($B['attention']['stale_checkouts'], 'id'), true), 'a check-out older than 14 days is listed');
    q('UPDATE dms_documents SET locked_by = NULL, locked_at = NULL WHERE id = ?', [$D]);
    $js = (string) json_encode($B);
    check(!str_contains($js, 'storage_key') && !str_contains($js, 'wrapped_dek') && !str_contains($js, 'sha256'), 'no storage details in the report');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'report' AND result = 'success' AND workspace_id = ? AND detail = 'last 30 days'", [$AUD0, $WS_FIN]) >= 2, 'viewing the report is audited');

    // another workspace's figures stay apart
    $H = api('multi', 'report', ['workspace_id' => $WS_HR, 'days' => '30']);
    expect($H, 200, 'a Dept Admin of two departments sees HR too');
    check(!in_array($D, array_column($H['json']['top_files'] ?? [], 'id'), true) && ($H['json']['now']['files'] ?? -1) === (int) q1('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND deleted_at IS NULL', [$WS_HR]), 'HR figures do not include Finance files');
});

/* ══ 33. email and scanner intake (dms/lib/intake.php, dms/cli/intake.php) ══════════════════════════════════ */
test(33, 'Intake: Dept Admin sets up email and scanner; only a member who may upload, confirmed by our mail server, gets files in; same checks as an upload; forged, paused, old and duplicate mail refused; scanner files settle, clash, and stop when its owner is no longer Dept Admin', function () use ($RUN, $AUD0, $WS_FIN, $WS_HR, $ROOT, $TMP, $EMAIL) {
    global $ENV, $USERS;
    $dir = "$TMP/storage/intake";
    $run = static function () use ($ROOT, $ENV): string {
        $env = $ENV + ['DMS_INTAKE_AUTHSERV' => 'mx.test', 'DMS_INTAKE_SETTLE_S' => '0'];
        $p = proc_open([PHP_BINARY, "$ROOT/dms/cli/intake.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT, $env);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($p);
        return $out;
    };
    $n = 0;
    $mail = static function (string $token, string $from, array $files, array $o = []) use ($dir, $RUN, &$n): string {
        @mkdir("$dir/mail/new", 0770, true);
        $n++;
        $mid = $o['mid'] ?? "m$n.$RUN@dms-test.local";
        $auth = $o['auth'] ?? 'mx.test; spf=pass smtp.mailfrom=' . $from . '; dmarc=pass header.from=dms-test.local';
        $m = "Delivered-To: dms+$token@sjvn.nic.in\r\n" . ($auth !== '' ? "Authentication-Results: $auth\r\n" : '') . ($o['extra'] ?? '')
           . "From: Someone <$from>\r\nTo: dms+$token@sjvn.nic.in\r\nSubject: " . ($o['subject'] ?? "Intake $n") . "\r\nMessage-ID: <$mid>\r\n"
           . "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b$n\"\r\n\r\n--b$n\r\nContent-Type: text/plain\r\n\r\nPlease file.\r\n";
        foreach ($files as $name => $data) {
            $m .= "--b$n\r\nContent-Type: application/octet-stream; name=\"$name\"\r\nContent-Disposition: attachment; filename=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($data)) . "\r\n";
        }
        $m .= "--b$n\r\nContent-Type: image/png\r\nContent-ID: <logo$n>\r\nContent-Disposition: inline; filename=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0KGgo=\r\n--b$n--\r\n";
        file_put_contents("$dir/mail/new/" . (1000 + $n) . ".host", $m);
        return $mid;
    };
    $logFor = static fn(string $mid) => qall('SELECT result, reason, file_name, document_id FROM dms_intake_log WHERE message_id = ? ORDER BY id', [$mid]);

    // the Dept Admin's side
    expect(api('fin_con', 'intake', ['workspace_id' => $WS_FIN]), 404, 'a contributor cannot see intake');
    $l = api('fin_da', 'intake', ['workspace_id' => $WS_FIN]);
    expect($l, 200, 'the Dept Admin can');
    check(($l['json']['authserv_set'] ?? true) === false, 'says email is off while no mail server is named');
    expect(post('fin_da', 'intake_add', ['workspace_id' => $WS_FIN, 'kind' => 'email', 'name' => 'Mailbox', 'classification' => 'restricted']), 422, 'Restricted is refused');
    expect(post('fin_da', 'intake_add', ['workspace_id' => $WS_FIN, 'kind' => 'email', 'name' => ' ']), 422, 'a name is needed');
    expect(post('fin_da', 'intake_add', ['workspace_id' => $WS_FIN, 'kind' => 'fax', 'name' => 'Fax']), 422, 'only email or scanner');
    expect(post('hr_mem', 'intake_add', ['workspace_id' => $WS_FIN, 'kind' => 'email', 'name' => 'X']), 404, 'another department cannot add');
    expect(post('fin_da', 'intake_add', ['workspace_id' => $WS_FIN, 'kind' => 'email', 'name' => "Mailbox $RUN", 'folder' => "Inbox $RUN"]), 200, 'email address added');
    expect(post('fin_da', 'intake_add', ['workspace_id' => $WS_FIN, 'kind' => 'scanner', 'name' => "Scanner $RUN", 'folder' => "Scans $RUN", 'classification' => 'confidential']), 200, 'scanner added');
    $E = qall("SELECT * FROM dms_intake_channels WHERE workspace_id = ? AND name = ?", [$WS_FIN, "Mailbox $RUN"])[0] ?? [];
    $S = qall("SELECT * FROM dms_intake_channels WHERE workspace_id = ? AND name = ?", [$WS_FIN, "Scanner $RUN"])[0] ?? [];
    $inbox = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND name = ? AND deleted_at IS NULL', [$WS_FIN, "Inbox $RUN"]);
    check($E && $S && $inbox !== '' && preg_match('/^[a-z2-9]{20}$/', $E['token']) && is_dir("$dir/scan/{$S['token']}"), 'tokens, the folder and the drop folder made');
    $l = api('fin_da', 'intake', ['workspace_id' => $WS_FIN])['json'] ?? [];
    $mine = array_values(array_filter($l['channels'] ?? [], static fn($c) => $c['id'] === $E['id']));
    check(($mine[0]['address'] ?? '') === "dms+{$E['token']}@sjvn.nic.in" && ($mine[0]['folder_name'] ?? '') === "Inbox $RUN", 'the address is shown');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'intake_add' AND workspace_id = ?", [$AUD0, $WS_FIN]) >= 2, 'setting up is audited');

    // email: a good message with two files, a signature logo and a file of a refused type
    $good = $mail($E['token'], $EMAIL('fin_con'), ["Bill $RUN.pdf" => pdf("bill $RUN"), "notes $RUN.txt" => "plain notes $RUN\n", "run $RUN.exe" => "MZ\x90\x00 not allowed"], ['subject' => "Invoices $RUN"]);
    $out = $run();
    $g = $logFor($good);
    check(count($g) === 3 && count(array_filter($g, static fn($x) => $x['result'] === 'imported')) === 2, 'two files in, the .exe refused, the logo ignored', [$g, $out]);
    $doc = qall('SELECT * FROM dms_documents WHERE folder_id = ? AND name = ?', [$inbox, "Bill $RUN.pdf"])[0] ?? [];
    check($doc && (int) $doc['owner_id'] === $USERS['fin_con'] && $doc['title'] === "Invoices $RUN" && $doc['tags'] === 'email' && $doc['classification'] === 'internal', 'stored under the sender, with the subject as title', $doc);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'upload' AND object_id = ? AND detail LIKE '%email intake%'", [$AUD0, $doc['id'] ?? '']) === 1, 'the upload is audited as intake');
    check((int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'intake' AND message LIKE ?", [$USERS['fin_con'], "%Invoices $RUN%2 files were added%"]) === 1, 'the sender is told');
    check(!glob("$dir/mail/new/*"), 'the message is removed');
    check(!glob("$TMP/storage/tmp/intake-*"), 'no copy left in tmp');

    $mail($E['token'], $EMAIL('fin_con'), ["Bill $RUN.pdf" => pdf("bill again $RUN")], ['mid' => $good]);
    $run();
    check(count($logFor($good)) === 3, 'the same message delivered twice is taken once');

    // same name again in a new message: stored as "(2)"
    $again = $mail($E['token'], $EMAIL('fin_con'), ["Bill $RUN.pdf" => pdf("bill two $RUN")]);
    $run();
    check(($logFor($again)[0]['file_name'] ?? '') === "Bill $RUN (2).pdf", 'a name clash gets (2)', $logFor($again));

    // refusals
    $cases = [
        'forged (another server says pass)' => [$EMAIL('fin_con'), ['auth' => 'evil.example; dmarc=pass'], 'could not confirm'],
        'our server says fail' => [$EMAIL('fin_con'), ['auth' => 'mx.test; spf=fail smtp.mailfrom=x@evil.example; dmarc=fail', 'extra' => "Authentication-Results: mx.test; dmarc=pass\r\n"], 'could not confirm'],
        'a viewer' => [$EMAIL('fin_view'), [], 'may not add'],
        'a member of another department' => [$EMAIL('hr_mem'), [], 'may not add'],
        'not a portal user' => ["stranger.$RUN@dms-test.local", [], 'not an active portal user'],
    ];
    foreach ($cases as $label => [$from, $o, $why]) {
        $mid = $mail($E['token'], $from, ["x $RUN.txt" => "x\n"], $o);
        $run();
        $r = $logFor($mid);
        check(count($r) === 1 && $r[0]['result'] === 'refused' && str_contains((string) $r[0]['reason'], $why), "refused: $label", $r);
    }
    $mid = $mail($E['token'], $EMAIL('fin_con'), []);
    $run();
    check(str_contains((string) ($logFor($mid)[0]['reason'] ?? ''), 'no attachments'), 'refused: no attachments');
    check(!q1("SELECT COUNT(*) FROM dms_documents WHERE folder_id = ? AND name = ?", [$inbox, "x $RUN.txt"]), 'nothing refused was stored');

    expect(post('fin_da', 'intake_change', ['id' => $E['id'], 'op' => 'pause']), 200, 'paused');
    $mid = $mail($E['token'], $EMAIL('fin_con'), ["p $RUN.txt" => "p\n"]);
    $run();
    check(str_contains((string) ($logFor($mid)[0]['reason'] ?? ''), 'paused'), 'refused while paused');
    expect(post('fin_da', 'intake_change', ['id' => $E['id'], 'op' => 'resume']), 200, 'turned on');
    expect(post('hr_mem', 'intake_change', ['id' => $E['id'], 'op' => 'pause']), 404, 'another department cannot change it');
    expect(post('fin_da', 'intake_change', ['id' => $E['id'], 'op' => 'new_token']), 200, 'new address');
    $mid = $mail($E['token'], $EMAIL('fin_con'), ["o $RUN.txt" => "o\n"]);
    $run();
    check(($logFor($mid)[0]['reason'] ?? '') === 'Not sent to an intake address in use.', 'the old address no longer works', $logFor($mid));

    // scanner
    $sd = "$dir/scan/{$S['token']}";
    file_put_contents("$sd/scan_0001.pdf", pdf("scan one $RUN"));
    file_put_contents("$sd/virus.exe", "MZ bad");
    file_put_contents("$sd/.partial", 'hidden');
    $run();
    $scans = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND name = ? AND deleted_at IS NULL', [$WS_FIN, "Scans $RUN"]);
    $sdoc = qall('SELECT * FROM dms_documents WHERE folder_id = ? AND name = ?', [$scans, 'scan_0001.pdf'])[0] ?? [];
    check($sdoc && (int) $sdoc['owner_id'] === $USERS['fin_da'] && $sdoc['classification'] === 'confidential' && $sdoc['tags'] === 'scan', 'the scan is stored under the Dept Admin, Confidential', $sdoc);
    check(!is_file("$sd/scan_0001.pdf") && !is_file("$sd/virus.exe") && is_file("$sd/.partial"), 'taken and refused files removed, hidden ones left');
    check((int) q1("SELECT COUNT(*) FROM dms_intake_log WHERE channel_id = ? AND file_name = 'virus.exe' AND result = 'refused'", [$S['id']]) === 1, 'the refused scan is logged');
    file_put_contents("$sd/scan_0001.pdf", pdf("scan two $RUN"));
    $run();
    check((int) q1('SELECT COUNT(*) FROM dms_documents WHERE folder_id = ? AND name = ?', [$scans, 'scan_0001 (2).pdf']) === 1, 'a second scan of the same name gets (2)');

    // the owner is no longer Dept Admin: the scanner pauses, the file waits
    q('UPDATE dms_intake_channels SET created_by = ? WHERE id = ?', [$USERS['fin_con'], $S['id']]);
    file_put_contents("$sd/scan_0002.pdf", pdf("scan three $RUN"));
    $run();
    check(q1('SELECT status FROM dms_intake_channels WHERE id = ?', [$S['id']]) === 'paused' && is_file("$sd/scan_0002.pdf"), 'paused and the file waits');
    expect(post('fin_da', 'intake_change', ['id' => $S['id'], 'op' => 'resume']), 200, 'another Dept Admin turns it on');
    check((int) q1('SELECT created_by FROM dms_intake_channels WHERE id = ?', [$S['id']]) === $USERS['fin_da'], 'and takes it over');
    $run();
    check(!is_file("$sd/scan_0002.pdf") && (int) q1('SELECT COUNT(*) FROM dms_documents WHERE folder_id = ? AND name = ?', [$scans, 'scan_0002.pdf']) === 1, 'the waiting file arrives');
    @unlink("$sd/.partial");

    expect(post('fin_da', 'intake_change', ['id' => $S['id'], 'op' => 'remove']), 200, 'removed');
    $l = api('fin_da', 'intake', ['workspace_id' => $WS_FIN])['json'] ?? [];
    check(!in_array($S['id'], array_column($l['channels'] ?? [], 'id'), true) && count($l['log'] ?? []) > 5, 'gone from the list; the log stays');
    check(!array_filter($l['log'] ?? [], static fn($x) => isset($x['token'])) && !str_contains((string) json_encode($l['log'] ?? []), $S['token']), 'the log does not show tokens');
});

/* ══ 34. key management (dms/lib/keys.php, dms/cli/keys.php) ════════════════════════════════════════════════ */
test(34, 'Keys: wrapped file keys name their key; a new local key and a Vault (HSM) key take over new files; rewrap moves old ones without touching the files; Vault down or wrong token fails closed with nothing left behind; key bound to its file; k1 kept wrapped by Vault still keys the audit chain; IT sees status', function () use ($RUN, $AUD0, $FIN_ROOT, $WS_FIN, $ROOT, $TMP) {
    global $ENV;
    $saved = $ENV;
    // keys in a temp folder: the real key folder and the developer's files are never touched
    $k1 = getenv('DMS_MASTER_KEY') ?: trim((string) @file_get_contents(dirname($ROOT) . '/sjvn_dms_keys/master.key'));
    if ($k1 === '') { check(false, 'k1 readable for the test'); return; }
    @mkdir("$TMP/keys", 0700, true);
    @mkdir("$TMP/vault", 0700, true);
    file_put_contents("$TMP/vault/token", "tok-$RUN");
    $ENV['DMS_MASTER_KEY'] = $k1;
    $ENV['DMS_KEY_FILE'] = "$TMP/keys/master.key";
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $vault = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$ROOT/dms/tests/vault_mock.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $vp, $ROOT, $ENV + ['MOCK_VAULT_DIR' => "$TMP/vault"]);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    $keys = static function (string ...$args) use ($ROOT, &$ENV): array {
        $p = proc_open(array_merge([PHP_BINARY, "$ROOT/dms/cli/keys.php"], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
        $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $out];
    };
    $kid = static fn(string $docId) => (string) q1("SELECT CASE WHEN LEFT(wrapped_dek,5) = CONCAT('DMSK', CHAR(1)) THEN CAST(SUBSTRING(wrapped_dek, 7, ORD(SUBSTRING(wrapped_dek, 6, 1))) AS CHAR) ELSE 'k1' END
                                                    FROM dms_versions WHERE document_id = ? ORDER BY version_no DESC LIMIT 1", [$docId]);
    $blobHash = static function (string $docId) use ($TMP): string {
        $k = (string) q1('SELECT storage_key FROM dms_versions WHERE document_id = ? ORDER BY version_no DESC LIMIT 1', [$docId]);
        return (string) @hash_file('sha256', "$TMP/storage/objects/" . substr($k, 0, 2) . '/' . substr($k, 2, 2) . "/$k");
    };
    $up = static fn(string $name, string $body) => upload('fin_con', $FIN_ROOT, $name, $body)['json']['document_id'] ?? '';
    $reads = static fn(string $id, string $body) => ($r = api('fin_con', 'download', ['id' => $id]))['status'] === 200 && $r['body'] === $body;
    $others = static fn() => (string) q1("SELECT SHA2(GROUP_CONCAT(HEX(wrapped_dek) ORDER BY id), 256) FROM dms_versions WHERE workspace_id <> ?", [$WS_FIN]);
    $othersBefore = $others();
    $objs = static fn() => count(glob("$TMP/storage/objects/*/*/*") ?: []);

    try {
        [$c, $o] = $keys('status');
        check(str_contains($o, 'Active key (wraps new files): k1') && str_contains($o, 'the active key works'), 'status: k1 active and working', $o);
        $A = $up("KeyA-$RUN.txt", "file A $RUN\n");
        check($kid($A) === 'k1' && $reads($A, "file A $RUN\n"), 'a new file names k1');

        [$c, $o] = $keys('new-local-key');
        check($c === 0 && is_file("$TMP/keys/master-k2.key") && (fileperms("$TMP/keys/master-k2.key") & 0777) === 0600 && !is_file(dirname($ROOT) . '/sjvn_dms_keys/master-k2.key'), 'k2 made, 0600, only in the test key folder', $o);
        $B = $up("KeyB-$RUN.txt", "file B $RUN\n");
        check($kid($B) === 'k2' && $reads($B, "file B $RUN\n") && $reads($A, "file A $RUN\n"), 'new files use k2; k1 files still read');

        $hA = $blobHash($A);
        // the options must never be lost: a rewrap with no scope, or with an option it does not know, does nothing
        [$c, $o] = $keys('rewrap');
        [$c2, $o2] = $keys('rewrap', '--dryrun', "--workspace=$WS_FIN");
        check($c === 2 && $c2 === 2 && str_contains($o, '--all') && $kid($A) === 'k1' && $others() === $othersBefore, 'rewrap without a scope or with an unknown option is refused and changes nothing', [$o, $o2]);
        [$c, $o] = $keys('rewrap', '--dry-run', "--workspace=$WS_FIN");
        check($c === 0 && $kid($A) === 'k1' && str_contains($o, 'Would move'), 'a dry run changes nothing', $o);
        [$c, $o] = $keys('rewrap', "--workspace=$WS_FIN");
        check($c === 0 && $kid($A) === 'k2' && $blobHash($A) === $hA && $reads($A, "file A $RUN\n"), 'rewrap moves A to k2 without rewriting the file', $o);
        check(!q1("SELECT COUNT(*) FROM dms_versions WHERE workspace_id = ? AND LEFT(wrapped_dek, 8) <> CONCAT('DMSK', CHAR(1), CHAR(2), 'k2')", [$WS_FIN]), 'every Finance file is on k2');
        check($others() === $othersBefore, 'files of other workspaces untouched');

        // a lost key is reported, not hidden
        rename("$TMP/keys/master-k2.key", "$TMP/keys/k2.away");
        [$c, $o] = $keys('status');
        $s0 = admin('sa1', 'key_status');
        rename("$TMP/keys/k2.away", "$TMP/keys/master-k2.key");
        $k2row = array_values(array_filter($s0['json']['keys'] ?? [], static fn($x) => $x['id'] === 'k2'))[0] ?? [];
        check($c === 1 && str_contains($o, 'KEY MISSING') && !empty($k2row['missing']) && $reads($A, "file A $RUN\n"), 'a missing key: status exits 1 and IT sees it; restored, files read again', $o);

        // Vault Transit (stand-in) as the KMS/HSM
        $ENV['DMS_VAULT_ADDR'] = "http://127.0.0.1:$port";
        $ENV['DMS_VAULT_TOKEN'] = "wrong-$RUN";
        [$c, $o] = $keys('use', '--key=v:sjvn-dms');
        check($c === 1 && str_contains($o, 'permission denied') && json_decode((string) file_get_contents("$TMP/keys/keyring.json"), true)['active'] === 'k2', 'a wrong token: refused, k2 stays active', $o);
        $ENV['DMS_VAULT_TOKEN'] = "tok-$RUN";
        [$c, $o] = $keys('use', '--key=v:sjvn-dms');
        check($c === 0, 'Vault key made active', $o);
        $C = $up("KeyC-$RUN.txt", "file C $RUN\n");
        $w = (string) q1('SELECT wrapped_dek FROM dms_versions WHERE document_id = ?', [$C]);
        check($kid($C) === 'v:sjvn-dms' && str_contains($w, 'vault:v1:') && $reads($C, "file C $RUN\n"), 'a new file is wrapped by Vault and reads back');

        // Vault down: uploads fail closed, nothing left behind; reads fail closed
        touch("$TMP/vault/down");
        $n0 = $objs();
        $r = upload('fin_con', $FIN_ROOT, "KeyD-$RUN.txt", "file D\n");
        $cDown = api('fin_con', 'download', ['id' => $C]);
        unlink("$TMP/vault/down");
        check($r['status'] >= 500 && !q1('SELECT COUNT(*) FROM dms_documents WHERE name = ?', ["KeyD-$RUN.txt"]) && $objs() === $n0, 'Vault down: the upload fails and leaves no file or row', $r['status']);
        check($cDown['status'] >= 500 && !str_contains($cDown['body'], "file C $RUN"), 'Vault down: a download fails closed', $cDown['status']);

        // a wrapped key only opens its own file
        $vb = (string) q1('SELECT id FROM dms_versions WHERE document_id = ?', [$B]);
        $wb = (string) q1('SELECT wrapped_dek FROM dms_versions WHERE id = ?', [$vb]);
        q('UPDATE dms_versions SET wrapped_dek = ? WHERE id = ?', [$w, $vb]);
        $bad = api('fin_con', 'download', ['id' => $B]);
        q('UPDATE dms_versions SET wrapped_dek = ? WHERE id = ?', [$wb, $vb]);
        check($bad['status'] >= 500 && $reads($B, "file B $RUN\n"), "C's wrapped key does not open B");

        [$c, $o] = $keys('rewrap', "--workspace=$WS_FIN");
        check($c === 0 && $kid($A) === 'v:sjvn-dms' && $kid($B) === 'v:sjvn-dms' && $reads($A, "file A $RUN\n") && $reads($B, "file B $RUN\n"), 'rewrap moves k2 files to Vault', $o);
        check($others() === $othersBefore, 'other workspaces still untouched');

        // Vault rotates its key: new files on v2, old ones still read
        $ch = curl_init("http://127.0.0.1:$port/v1/transit/rotate/sjvn-dms");
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}', CURLOPT_HTTPHEADER => ["X-Vault-Token: tok-$RUN"], CURLOPT_RETURNTRANSFER => true]);
        curl_exec($ch);
        curl_close($ch);
        $E = $up("KeyE-$RUN.txt", "file E $RUN\n");
        check(str_contains((string) q1('SELECT wrapped_dek FROM dms_versions WHERE document_id = ?', [$E]), 'vault:v2:') && $reads($C, "file C $RUN\n") && $reads($E, "file E $RUN\n"), 'after a Vault rotation: new files on v2, old ones read');

        // k1 kept wrapped by Vault: no plain master key, and the audit chain still verifies with it
        [$c, $o] = $keys('protect-master', '--key=v:sjvn-dms', "--out=$TMP/keys/master.wrapped");
        check($c === 0 && (fileperms("$TMP/keys/master.wrapped") & 0777) === 0600 && !str_contains((string) file_get_contents("$TMP/keys/master.wrapped"), $k1), 'k1 written wrapped by Vault, 0600, not in plain', $o);
        $env2 = ['DMS_MASTER_KEY' => '', 'DMS_MASTER_KEY_WRAPPED_FILE' => "$TMP/keys/master.wrapped"] + $ENV;
        $p = proc_open([PHP_BINARY, "$ROOT/dms/cli/verify_audit.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $env2);
        $vo = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        check(proc_close($p) === 0, 'the audit chain verifies with k1 from Vault', $vo);
        $ENV = $env2;
        check($reads($A, "file A $RUN\n"), 'files read with k1 coming from Vault');

        // IT's view
        $s = admin('sa1', 'key_status');
        check($s['status'] === 200 && ($s['json']['active'] ?? '') === 'v:sjvn-dms' && ($s['json']['check'] ?? '') === 'ok' && ($s['json']['master'] ?? '') === 'vault', 'IT sees the active key, a passing check and k1 in Vault', $s['json'] ?? $s['status']);
        check(!str_contains($s['body'], $k1) && !str_contains($s['body'], "tok-$RUN"), 'no key or token in the status');
        expect(admin('fin_da', 'key_status'), 404, 'a Dept Admin cannot see key status');
        foreach (['key_new', 'key_use', 'key_rewrap', 'key_protect_master', 'key_status'] as $a) {
            check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = ? AND result = 'success'", [$AUD0, $a]) >= 1, "$a audited");
        }
        check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'key_use' AND result = 'error'", [$AUD0]) >= 1, 'the refused key change is audited');
    } finally {
        proc_terminate($vault);
        proc_close($vault);
        $ENV = $saved;
    }
});

/* ══ 35. R8: list total and pages count only what the user may view ═══════════════════════════════════════ */
test(35, 'List: total and pages count only viewable files; pages do not overlap or skip; order holds across pages', function () use ($RUN, $FIN_ROOT) {
    global $ENV;
    $saved = $ENV;
    $ENV['DMS_PAGE_SIZE'] = '10';
    try {
        $f = post('fin_con', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Paging-$RUN"])['json']['id'] ?? '';
        check($f !== '', 'folder made');
        for ($i = 1; $i <= 12; $i++) upload('fin_con', $f, sprintf('p%02d-%s.txt', $i, $RUN), "page test $i\n");
        $p1 = api('fin_view', 'list', ['folder_id' => $f, 'page' => 1])['json'] ?? [];
        $p2 = api('fin_view', 'list', ['folder_id' => $f, 'page' => 2])['json'] ?? [];
        $n1 = array_column($p1['documents'] ?? [], 'name');
        $n2 = array_column($p2['documents'] ?? [], 'name');
        check(($p1['total'] ?? 0) === 12 && ($p1['pages'] ?? 0) === 2 && count($n1) === 10 && count($n2) === 2, 'total 12, 2 pages, 10 + 2', [$p1['total'] ?? null, $p1['pages'] ?? null, count($n1), count($n2)]);
        $all = array_merge($n1, $n2);
        $sorted = $all; sort($sorted);
        check(count(array_unique($all)) === 12 && $all === $sorted, 'no overlap, nothing skipped, sorted by name');
        $d1 = array_column(api('fin_view', 'list', ['folder_id' => $f, 'page' => 1, 'dir' => 'desc'])['json']['documents'] ?? [], 'name');
        check(($d1[0] ?? '') === sprintf('p12-%s.txt', $RUN), 'descending starts at the last name');
        $flt = api('fin_view', 'list', ['folder_id' => $f, 'filter' => 'p1'])['json'] ?? [];
        check(($flt['total'] ?? 0) === 3 && count($flt['documents'] ?? []) === 3, 'a filter counts only matches (p10, p11, p12)', $flt['total'] ?? null);
        $p3 = api('fin_view', 'list', ['folder_id' => $f, 'page' => 3])['json'] ?? [];
        check(($p3['documents'] ?? null) === [] && ($p3['total'] ?? 0) === 12, 'a page past the end is empty, total unchanged');
    } finally {
        $ENV = $saved;
    }
});

/* ══ 36. client address behind a trusted proxy (partials/client_ip.php) ═══════════════════════════════════ */
test(36, 'Client IP: headers believed only from a listed proxy; spoofed X-Forwarded-For ignored; chains read from the right; HTTPS from the proxy; audit rows carry the real client', function () use ($RUN, $FIN_ROOT, $ROOT) {
    global $ENV;
    $saved = $ENV;
    $ip = static function (array $server, string $proxies) use ($ROOT): array {
        $code = 'define("SJVN_CLIENT_IP_TEST", true); require ' . var_export("$ROOT/partials/client_ip.php", true) . '; echo json_encode(sjvn_resolve_client(' . var_export($server, true) . '));';
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, ['SJVN_TRUSTED_PROXIES' => $proxies, 'PATH' => getenv('PATH')]);
        $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        proc_close($p);
        return json_decode($o, true) ?? [$o, null];
    };
    $x = ['REMOTE_ADDR' => '10.20.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];
    check($ip($x, '') === ['10.20.0.5', false], 'no proxies set: headers ignored');
    check($ip(['REMOTE_ADDR' => '198.51.100.7'] + $x, '10.20.0.0/24') === ['198.51.100.7', false], 'a direct client cannot claim another address or HTTPS');
    check($ip($x, '10.20.0.0/24') === ['203.0.113.9', true], 'from a listed proxy (CIDR): client and HTTPS taken');
    check($ip(['HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9, 10.20.0.7'] + $x, '10.20.0.0/24')[0] === '203.0.113.9', 'a chain is read from the right; the spoofed left entry is ignored');
    check($ip(['HTTP_X_FORWARDED_FOR' => 'evil, 203.0.113.9'] + $x, '10.20.0.5')[0] === '203.0.113.9', 'junk to the left of a good hop is ignored');
    check($ip(['HTTP_X_FORWARDED_FOR' => '203.0.113.9, junk'] + $x, '10.20.0.5')[0] === '10.20.0.5', 'junk at the right: the proxy itself is kept');
    check($ip(['REMOTE_ADDR' => '2001:db8::5', 'HTTP_X_FORWARDED_FOR' => '2001:db8:1::9'], '2001:db8::/64') === ['2001:db8:1::9', false], 'IPv6 ranges');
    check($ip(['REMOTE_ADDR' => '10.20.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], '10.20.0.5/33')[0] === '10.20.0.5', 'a bad range trusts nobody');

    // end to end: the audit row of a real request
    $ENV['SJVN_TRUSTED_PROXIES'] = '10.20.0.5';
    try {
        api('fin_con', 'list', ['folder_id' => $FIN_ROOT], null, [], ['remote_addr' => '10.20.0.5', 'headers' => ['X-Forwarded-For' => '203.0.113.77']]);
        api('fin_con', 'list', ['folder_id' => $FIN_ROOT], null, [], ['remote_addr' => '198.51.100.8', 'headers' => ['X-Forwarded-For' => '203.0.113.78']]);
    } finally {
        $ENV = $saved;
    }
    $ips = array_column(qall("SELECT ip FROM dms_audit_log WHERE action = 'list' ORDER BY id DESC LIMIT 2"), 'ip');
    check($ips === ['198.51.100.8', '203.0.113.77'], 'audit: the client behind the proxy, and a direct client as itself', $ips);
});

/* ══ 37. quarantine review (dms/lib/quarantine.php) ═══════════════════════════════════════════════════════ */
test(37, 'Blocked files: only a Dept Admin reviews them; scan again (threat again, false positive, scanner down); release only when the latest version is clean, with a reason; the blocked version stays blocked; audited and other Dept Admins told', function () use ($RUN, $AUD0, $FIN_ROOT, $WS_FIN, $ROOT, $TMP, $USERS) {
    global $ENV;
    $saved = $ENV;
    // a stand-in for clamscan: "EICAR-DMS-TEST" is a threat, unless the fp flag says the signature was fixed
    @mkdir("$TMP/avbin", 0700, true);
    file_put_contents("$TMP/avbin/clamscan", "#!/bin/sh\nfor f; do :; done\nif grep -q EICAR-DMS-TEST \"\$f\" && ! { [ -f \"$TMP/avbin/fp\" ] && grep -q FALSEPOS \"\$f\"; }; then echo \"\$f: Test FOUND\"; exit 1; fi\nexit 0\n");
    chmod("$TMP/avbin/clamscan", 0700);
    $noAv = ['DMS_AV_REQUIRED' => 'true', 'DMS_AV_ENGINE' => 'clamscan', 'PATH' => '/usr/bin:/bin'];
    $withAv = ['DMS_AV_REQUIRED' => 'true', 'DMS_AV_ENGINE' => 'clamscan', 'PATH' => "$TMP/avbin:/usr/bin:/bin"];
    $rescanCli = static function () use ($ROOT, $WS_FIN, $withAv, $saved): void {
        $p = proc_open([PHP_BINARY, "$ROOT/dms/cli/rescan.php", "--workspace=$WS_FIN"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $withAv + $saved);
        stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
    };
    $st = static fn(string $id) => (string) q1('SELECT status FROM dms_documents WHERE id = ?', [$id]);
    $vs = static fn(string $id) => array_column(qall('SELECT version_no, scan_status FROM dms_versions WHERE document_id = ? ORDER BY version_no', [$id]), 'scan_status', 'version_no');
    $hasDoc = static fn(array $r, string $id) => in_array($id, array_column($r['json']['files'] ?? [], 'id'), true);
    try {
        // A: v1 clean; v2 arrives while the scanner is down, the cron scan then finds a threat
        $A = upload('fin_con', $FIN_ROOT, "Blocked-A-$RUN.txt", "clean A $RUN\n")['json']['document_id'] ?? '';
        $ENV = $noAv + $saved;
        $r = upload('fin_con', null, "Blocked-A-$RUN.txt", "EICAR-DMS-TEST A2 $RUN\n", ['document_id' => $A]);
        $B = upload('fin_con', $FIN_ROOT, "Blocked-B-$RUN.txt", "EICAR-DMS-TEST FALSEPOS B $RUN\n")['json']['document_id'] ?? '';
        $C = upload('fin_con', $FIN_ROOT, "Blocked-C-$RUN.txt", "just waiting C $RUN\n")['json']['document_id'] ?? '';
        $ENV = $saved;
        check($r['status'] === 200 && ($vs($A)[2] ?? '') === 'pending' && ($vs($C)[1] ?? '') === 'pending', 'scanner down: new versions wait for a scan', [$vs($A), $vs($C)]);
        $q = api('fin_da', 'quarantine', ['workspace_id' => $WS_FIN]);
        check($q['status'] === 200 && $hasDoc($q, $C), 'a file waiting for a scan is listed');

        // only the C one stays waiting: scan A and B through the normal cron job
        q("UPDATE dms_versions SET scan_status = 'clean' WHERE document_id = ? AND scan_status = 'pending'", [$C]);
        $rescanCli();
        q("UPDATE dms_versions SET scan_status = 'pending' WHERE document_id = ?", [$C]);
        check($st($A) === 'quarantined' && ($vs($A)[2] ?? '') === 'infected' && $st($B) === 'quarantined', 'the cron scan blocks A (v2) and B', [$st($A), $vs($A), $st($B)]);

        // who may see and act
        expect(api('fin_con', 'quarantine', ['workspace_id' => $WS_FIN]), 404, 'a contributor cannot open the review');
        expect(post('fin_con', 'quarantine_rescan', ['id' => $A]), 404, 'a contributor cannot scan again');
        expect(post('fin_view', 'quarantine_release', ['id' => $A, 'reason' => 'looks fine to me honestly']), 404, 'a viewer cannot release');
        expect(post('p2_da', 'quarantine_release', ['id' => $A, 'reason' => 'looks fine to me honestly']), 404, "another workspace's Dept Admin cannot release");
        $q = api('fin_da', 'quarantine', ['workspace_id' => $WS_FIN]);
        $a = array_values(array_filter($q['json']['files'] ?? [], static fn($x) => $x['id'] === $A))[0] ?? [];
        check(($a['status'] ?? '') === 'quarantined' && ($a['latest_ok'] ?? true) === false && ($a['blocked'] ?? 0) === 1 && $hasDoc($q, $B), 'the Dept Admin sees A (latest blocked) and B', $a);

        // release refused while the latest version is blocked
        expect(post('fin_da', 'quarantine_release', ['id' => $A, 'reason' => 'checked it by hand, fine']), 409, 'release refused: latest version blocked');
        // scanner down: nothing changes
        $ENV = $noAv + $saved;
        expect(post('fin_da', 'quarantine_rescan', ['id' => $A]), 503, 'scanner down: scan again fails cleanly');
        $ENV = ['DMS_AV_REQUIRED' => 'false', 'DMS_AV_ENGINE' => 'none'] + $saved;
        expect(post('fin_da', 'quarantine_rescan', ['id' => $A]), 503, 'no scanner and scans not required: a blocked file is NOT cleared');
        check($st($A) === 'quarantined' && ($vs($A)[2] ?? '') === 'infected', 'still blocked after that');
        $ENV = $withAv + $saved;
        $r = post('fin_da', 'quarantine_rescan', ['id' => $A]);
        check($r['status'] === 200 && ($r['json']['status'] ?? '') === 'quarantined' && $st($A) === 'quarantined', 'scan again: threat found again, still blocked', $r['json'] ?? $r['status']);

        // false positive: the signature is fixed, B is scanned again and opens
        touch("$TMP/avbin/fp");
        $r = post('fin_da', 'quarantine_rescan', ['id' => $B]);
        $dl = api('fin_con', 'download', ['id' => $B]);
        check(($r['json']['status'] ?? '') === 'available' && ($vs($B)[1] ?? '') === 'clean' && $dl['status'] === 200 && str_contains($dl['body'], 'FALSEPOS B'), 'false positive: B clean and opens again', $r['json'] ?? $r['status']);
        // a waiting file is scanned on request too
        $r = post('fin_da', 'quarantine_rescan', ['id' => $C]);
        check(($r['json']['status'] ?? '') === 'available' && ($vs($C)[1] ?? '') === 'clean', 'a waiting file is scanned on request and opens');
        $ENV = $saved;

        // A: restore the clean v1 as v3, then release with a reason
        $v1 = (string) q1('SELECT id FROM dms_versions WHERE document_id = ? AND version_no = 1', [$A]);
        $v2 = (string) q1('SELECT id FROM dms_versions WHERE document_id = ? AND version_no = 2', [$A]);
        expect(post('fin_da', 'restore_version', ['id' => $A, 'version_id' => $v2]), 404, 'the blocked version cannot be restored');
        expect(post('fin_da', 'restore_version', ['id' => $A, 'version_id' => $v1]), 200, 'the clean v1 restored as v3');
        check($st($A) === 'quarantined' && api('fin_con', 'download', ['id' => $A])['status'] !== 200, 'still blocked until someone releases it');
        expect(post('fin_da', 'quarantine_release', ['id' => $A, 'reason' => 'short']), 422, 'release needs a real reason');
        $n0 = (int) q1('SELECT COUNT(*) FROM dms_notifications WHERE user_id = ?', [$USERS['multi']]);
        expect(post('fin_da', 'quarantine_release', ['id' => $A, 'reason' => "v3 is the clean v1 restored $RUN"]), 200, 'released');
        $dl = api('fin_con', 'download', ['id' => $A]);
        check($st($A) === 'available' && $dl['status'] === 200 && $dl['body'] === "clean A $RUN\n", 'A opens again, at v3');
        check(api('fin_con', 'download', ['id' => $A, 'version_id' => $v2])['status'] !== 200 && api('fin_da', 'download', ['id' => $A, 'version_id' => $v2])['status'] !== 200, 'the blocked v2 still cannot be opened, not even by the Dept Admin');
        check((int) q1('SELECT COUNT(*) FROM dms_notifications WHERE user_id = ?', [$USERS['multi']]) > $n0, 'the other Dept Admin is told');
        expect(post('fin_da', 'quarantine_release', ['id' => $A, 'reason' => 'again, just to be sure']), 409, 'releasing twice is refused');
        check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'av_release' AND result = 'success' AND detail LIKE ?", [$AUD0, "%clean v1 restored $RUN%"]) === 1, 'release audited with the reason');
        check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'av_review_rescan' AND result = 'success'", [$AUD0]) >= 3
            && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'quarantine' AND result = 'denied'", [$AUD0]) >= 1, 'scans and refusals audited');
        $q = api('fin_da', 'quarantine', ['workspace_id' => $WS_FIN]);
        $left = array_values(array_filter($q['json']['files'] ?? [], static fn($x) => $x['id'] === $A))[0] ?? [];
        check(!$hasDoc($q, $B) && !$hasDoc($q, $C) && ($left['status'] ?? '') === 'available' && ($left['blocked'] ?? 0) === 1, 'the list keeps A (its blocked v2) but not B or C');
    } finally {
        $ENV = $saved;
    }
});

/* ══ 38. audit head anchors (dms/lib/anchor.php, verify_audit.php) ════════════════════════════════════════ */
test(38, 'Audit anchors: each verify run anchors the head outside the DB; the next run sees a log cut short, a rewritten row, or an altered anchor file; exit 3, Super Admins told, no new anchor', function () use ($RUN, $ROOT, $TMP, $USERS, $FIN_ROOT) {
    global $ENV;
    $file = "$TMP/anchors/audit-heads.log";
    @unlink($file);
    $run = static function () use ($ROOT, &$ENV): array {
        $p = proc_open([PHP_BINARY, "$ROOT/dms/cli/verify_audit.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
        $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $o];
    };
    $lines = static fn() => array_values(array_filter(explode("\n", (string) @file_get_contents($file))));
    $k1 = getenv('DMS_MASTER_KEY') ?: trim((string) @file_get_contents(dirname($ROOT) . '/sjvn_dms_keys/master.key'));
    $key = hash_hmac('sha256', 'sjvn-dms-audit-anchor-v1', base64_decode($k1, true), true);
    $forge = static function (array $a) use ($key): string {   // a line someone holding k1 could write
        $a['mac'] = hash_hmac('sha256', implode('|', [$a['ts'], (int) $a['id'], (int) $a['rows'], $a['head'], $a['prev']]), $key);
        return json_encode($a, JSON_UNESCAPED_SLASHES);
    };

    [$c, $o] = $run();
    check($c === 0 && str_contains($o, 'First anchor') && count($lines()) === 1 && (fileperms($file) & 0777) === 0600, 'first run: one anchor, 0600', $o);
    api('fin_con', 'list', ['folder_id' => $FIN_ROOT]);   // the log grows (list is audited)
    [$c, $o] = $run();
    $L = $lines();
    $a1 = json_decode($L[0], true); $a2 = json_decode($L[1] ?? '{}', true);
    check($c === 0 && str_contains($o, 'Matches the anchor') && count($L) === 2 && $a2['id'] > $a1['id'] && $a2['prev'] === $a1['mac'], 'second run: matches, grows, chained to the first', $o);
    $good = (string) file_get_contents($file);
    $sa = (int) $USERS['sa1'];
    $n0 = (int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'security_alert'", [$sa]);

    // an anchor line edited by hand (no key): seen
    file_put_contents($file, str_replace($a2['head'], str_repeat('a', 64), $good));
    [$c, $o] = $run();
    check($c === 3 && str_contains($o, 'altered at line 2'), 'an edited anchor line is seen', $o);
    // an anchor line removed from the middle: seen
    file_put_contents($file, $L[1] . "\n");
    [$c, $o] = $run();
    check($c === 3 && str_contains($o, 'altered at line 1'), 'a removed anchor line is seen', $o);

    // log cut short: the last anchor names rows that are gone (forged with the key, as a stand-in for deleted rows)
    $cut = ['ts' => gmdate('Y-m-d\TH:i:s\Z'), 'id' => $a2['id'] + 100000, 'rows' => $a2['rows'] + 100000, 'head' => $a2['head'], 'prev' => $a2['mac']];
    file_put_contents($file, $good . $forge($cut) . "\n");
    [$c, $o] = $run();
    check($c === 3 && str_contains($o, 'shorter than at the last anchor'), 'a log cut short is seen', $o);
    // a rewritten row: the anchored row now has another hash
    $rw = ['ts' => gmdate('Y-m-d\TH:i:s\Z'), 'id' => $a2['id'], 'rows' => $a2['rows'], 'head' => str_repeat('b', 64), 'prev' => $a2['mac']];
    file_put_contents($file, $good . $forge($rw) . "\n");
    [$c, $o] = $run();
    check($c === 3 && str_contains($o, 'was rewritten'), 'a rewritten log is seen', $o);
    check(count($lines()) === 3, 'no new anchor is written over a mismatch');
    check((int) q1("SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = 'security_alert'", [$sa]) >= $n0 + 4, 'every Super Admin is told each time');

    // back to the real file: fine again
    file_put_contents($file, $good);
    [$c, $o] = $run();
    check($c === 0 && count($lines()) === 3, 'with the true anchors it matches again', $o);
    $v = admin('aud', 'audit_verify');
    check(($v['json']['anchor']['state'] ?? '') === 'ok' && count($lines()) === 3, 'the Auditor sees the anchor match; the web never writes anchors', $v['json']['anchor'] ?? $v['status']);
    file_put_contents($file, $good . $forge($rw) . "\n");
    $v = admin('aud', 'audit_verify');
    file_put_contents($file, $good);
    check(($v['json']['anchor']['state'] ?? '') === 'mismatch', 'and sees a mismatch', $v['json']['anchor'] ?? null);
    $ENV2 = $ENV;
    [$c, $o] = (function () use ($ROOT, $ENV2) {
        $p = proc_open([PHP_BINARY, "$ROOT/dms/cli/verify_audit.php", '--bogus'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV2);
        $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $o];
    })();
    check($c === 2 && str_contains($o, 'unknown option'), 'an unknown option is refused', $o);
});

/* ══ 39. weekly review for the CISO (dms/cli/weekly_review.php) ═══════════════════════════════════════════ */
test(39, 'Weekly review: approved break-glass (who, why, what was opened), Super Admin account and role actions; CSV with formula guard; mail only to DMS_CISO_EMAIL; audited', function () use ($RUN, $AUD0, $ROOT, $TMP, $USERS, $WS_FIN, $FIN_ROOT) {
    global $ENV;
    $run = static function (array $args, array $env = []) use ($ROOT, &$ENV): array {
        $p = proc_open(array_merge([PHP_BINARY, "$ROOT/dms/cli/weekly_review.php"], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $env + $ENV);
        $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $o];
    };
    // a break-glass window, approved by the second Super Admin, used once
    q("UPDATE dms_break_glass SET expires_at = NOW() WHERE requester_id = ? AND status = 'approved' AND expires_at > NOW()", [$USERS['sa1']]);
    q('UPDATE users SET created_at = NOW() - INTERVAL 30 DAY, role_changed_at = NULL WHERE id = ?', [$USERS['sa2']]);
    $r = admin('sa1', 'bg_request', [], ['workspace_id' => $WS_FIN, 'reason' => "=HYPERLINK(\"x\") weekly review case WR-$RUN for the inquiry officer"]);
    $bg = $r['json']['id'] ?? '';
    expect(admin('sa2', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']), 200, 'break-glass approved');
    api('sa1', 'list', ['folder_id' => $FIN_ROOT]);
    q("UPDATE dms_break_glass SET expires_at = NOW() WHERE id = ?", [$bg]);
    // a Super Admin role grant inside the period exists from the fixtures (sa1 gave pa the project admin role);
    // an account made by a Super Admin is recorded the way Create user does it
    $p = proc_open([PHP_BINARY, '-r', 'require "db.php"; require "dms/portal_audit.php"; portal_audit("user_create", (int) $argv[1], $argv[2], "success", "role=user dept=Test");',
                    '--', (string) $USERS['sa1'], (string) $USERS['outsider']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
    $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    check(proc_close($p) === 0, 'account creation recorded', $o);

    @unlink("$TMP/weekly.csv");
    [$c, $o] = $run(['--days=1', "--csv=$TMP/weekly.csv"], ['DMS_CISO_EMAIL' => '']);
    check($c === 0 && str_contains($o, 'DMS_CISO_EMAIL is not set') && str_contains($o, "WR-$RUN"), 'no address: printed', $o);
    $line = array_values(array_filter(explode("\n", $o), static fn($l) => str_contains($l, "WR-$RUN")))[0] ?? '';
    check(str_contains($line, 'approved emergency read access for') && str_contains($line, 'Used: list 1') && str_contains($line, 'IST'), 'the window: who approved, for whom, what was opened', $line);
    check(preg_match('/Roles given or taken by Super Admins: [1-9]/', $o) && str_contains($o, 'gave a role to'), 'Super Admin role grants listed', mb_substr($o, 0, 400));
    check(preg_match('/Account actions by Super Admins: [1-9]/', $o) && str_contains($o, 'made the account of'), 'account actions listed');
    $csv = (string) @file_get_contents("$TMP/weekly.csv");
    check((fileperms("$TMP/weekly.csv") & 0777) === 0600 && str_starts_with($csv, 'section,when_utc,by,what,where,detail') && str_contains($csv, 'Break-glass'), 'CSV written, 0600');
    $rows = array_map('str_getcsv', array_filter(explode("\n", $csv)));
    $bgRow = array_values(array_filter($rows, static fn($x) => ($x[0] ?? '') === 'Break-glass' && str_contains($x[5] ?? '', "WR-$RUN")))[0] ?? [];
    check(!preg_match('/^[=+\-@]/', $bgRow[5] ?? '=') , 'no CSV cell starts like a formula', $bgRow[5] ?? null);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'weekly_review' AND result = 'success'", [$AUD0]) >= 1, 'the run is audited');

    [$c, $o] = $run(['--days=1', '--dry-run'], ['DMS_CISO_EMAIL' => 'ciso@sjvn.test, not-an-address']);
    check($c === 0 && str_contains($o, 'Would send to ciso@sjvn.test:') && !str_contains($o, 'not-an-address'), 'dry run: shows where it would go, bad addresses dropped', mb_substr($o, 0, 200));
    [$c] = $run(['--csv=' . "$TMP/weekly.csv"], ['DMS_CISO_EMAIL' => '']);
    check($c === 2, 'an existing CSV file is never overwritten');
    [$c, $o] = $run(['--days=0']);
    check($c === 2 && str_contains($o, 'unknown or bad option'), 'bad options refused', $o);
});

/* ══ 40. two-person approval (dms/lib/approvals.php) ══════════════════════════════════════════════════════ */
test(40, 'Two-person approval: a Super Admin only asks for a Project Admin or Auditor grant and for turning on Project Admin reading; a second, independent, not-new Super Admin approves; withdraw, reject with a reason, expiry, checks again at approval; turning off stays immediate', function () use ($RUN, $AUD0, $USERS, $P1) {
    global $ENV;
    $saved = $ENV;
    $ENV['DMS_TWO_PERSON'] = 'true';
    $sa1 = (int) $USERS['sa1']; $sa2 = (int) $USERS['sa2']; $tgt = (int) $USERS['fin_con2'];
    q('UPDATE users SET created_at = NOW() - INTERVAL 30 DAY, role_changed_at = NULL WHERE id IN (?, ?)', [$sa1, $sa2]);
    $hasRole = static fn(int $u, string $role) => (int) q1('SELECT COUNT(*) FROM dms_role_assignments WHERE user_id = ? AND role = ? AND project_id = ?', [$u, $role, $P1]);
    $notes = static fn(int $u, string $kind) => (int) q1('SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND kind = ?', [$u, $kind]);
    try {
        $n2 = $notes($sa2, 'approval');
        $r = admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $tgt, 'project_id' => $P1]);
        $A = $r['json']['id'] ?? '';
        check($r['status'] === 200 && ($r['json']['pending'] ?? false) && !$hasRole($tgt, 'project_admin'), 'a Super Admin grant only asks', $r['json'] ?? $r['status']);
        check($notes($sa2, 'approval') > $n2, 'the other Super Admin is told');
        $again = admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $tgt, 'project_id' => $P1]);
        check(($again['json']['id'] ?? '') === $A && str_contains($again['json']['note'] ?? '', 'already waiting'), 'asking twice: the same request');
        check((int) (admin('sa1', 'overview')['json']['approvals_open'] ?? 0) >= 1, 'the overview counts open requests');

        expect(admin('fin_da', 'approvals'), 404, 'a Dept Admin cannot see requests');
        expect(admin('pa', 'approval_decide', [], ['id' => $A, 'decision' => 'approve']), 404, 'a Project Admin cannot decide');
        $own = admin('sa1', 'approval_decide', [], ['id' => $A, 'decision' => 'approve']);
        check($own['status'] === 403 && str_contains($own['json']['error'] ?? '', 'You asked for this change'), 'the requester cannot approve', $own['json'] ?? null);
        q('UPDATE users SET created_at = NOW() WHERE id = ?', [$sa2]);
        expect(admin('sa2', 'approval_decide', [], ['id' => $A, 'decision' => 'approve']), 403, 'an admin account under 7 days old cannot approve');
        q('UPDATE users SET created_at = NOW() - INTERVAL 30 DAY WHERE id = ?', [$sa2]);
        expect(admin('sa2', 'approval_decide', [], ['id' => $A, 'decision' => 'withdraw']), 403, 'only the requester withdraws');
        expect(admin('sa2', 'approval_decide', [], ['id' => $A, 'decision' => 'reject']), 422, 'a rejection needs a reason');

        $n1 = $notes($sa1, 'approval');
        expect(admin('sa2', 'approval_decide', [], ['id' => $A, 'decision' => 'approve']), 200, 'the second Super Admin approves');
        check($hasRole($tgt, 'project_admin') === 1 && (int) q1("SELECT granted_by FROM dms_role_assignments WHERE user_id = ? AND role = 'project_admin' AND project_id = ?", [$tgt, $P1]) === $sa1, 'the role is in place, granted by the requester');
        check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'role_grant' AND result = 'success' AND object_id = ? AND detail LIKE '%approved by%'", [$AUD0, (string) $tgt]) === 1, 'audited with both names');
        check($notes($sa1, 'approval') > $n1 && $notes($tgt, 'access') >= 1, 'the requester and the person are told');
        expect(admin('sa2', 'approval_decide', [], ['id' => $A, 'decision' => 'approve']), 409, 'approving twice is refused');

        // withdraw and reject
        $B = admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $tgt, 'project_id' => $P1])['json']['id'] ?? '';
        expect(admin('sa1', 'approval_decide', [], ['id' => $B, 'decision' => 'withdraw']), 200, 'the requester withdraws');
        expect(admin('sa2', 'approval_decide', [], ['id' => $B, 'decision' => 'approve']), 409, 'a withdrawn request cannot be approved');
        $C = admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $tgt, 'project_id' => $P1])['json']['id'] ?? '';
        check($C !== '' && $C !== $B, 'after a withdrawal it can be asked again');
        expect(admin('sa2', 'approval_decide', [], ['id' => $C, 'decision' => 'reject', 'note' => "no written order $RUN"]), 200, 'rejected with a reason');
        check(!$hasRole($tgt, 'auditor') && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'approval_reject' AND detail LIKE ?", [$AUD0, "%no written order $RUN%"]) === 1, 'no role; the reason is audited');

        // the person has left meanwhile: the request cannot be approved, but it can be rejected
        $L = admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $tgt, 'project_id' => $P1])['json']['id'] ?? '';
        q("UPDATE users SET status = 'inactive' WHERE id = ?", [$tgt]);
        expect(admin('sa2', 'approval_decide', [], ['id' => $L, 'decision' => 'approve']), 403, 'a deactivated person cannot be given the role');
        expect(admin('sa2', 'approval_decide', [], ['id' => $L, 'decision' => 'reject', 'note' => 'has left the company']), 200, 'the request can still be rejected');
        q("UPDATE users SET status = 'active' WHERE id = ?", [$tgt]);

        // checked again at approval: the requester is no longer an active Super Admin
        $D = admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $tgt, 'project_id' => $P1])['json']['id'] ?? '';
        q("UPDATE users SET status = 'inactive' WHERE id = ?", [$sa1]);
        $r = admin('sa2', 'approval_decide', [], ['id' => $D, 'decision' => 'approve']);
        q("UPDATE users SET status = 'active' WHERE id = ?", [$sa1]);
        check($r['status'] === 409 && !$hasRole($tgt, 'auditor'), 'a requester switched off meanwhile: not applied', $r['json'] ?? null);
        // expiry
        q("UPDATE dms_approvals SET requested_at = NOW() - INTERVAL 8 DAY WHERE id = ?", [$D]);
        $l = admin('sa2', 'approvals')['json'] ?? [];
        $dRow = array_values(array_filter($l['done'] ?? [], static fn($x) => $x['id'] === $D))[0] ?? [];
        check(($dRow['status'] ?? '') === 'expired' && !in_array($D, array_column($l['open'] ?? [], 'id'), true), 'after 7 days the request lapses');
        expect(admin('sa2', 'approval_decide', [], ['id' => $D, 'decision' => 'approve']), 409, 'a lapsed request cannot be approved');

        // the Project Admin reading flag
        $r = admin('sa1', 'update_project', [], ['id' => $P1, 'name' => "Two person $RUN", 'project_admin_reads_content' => true]);
        $F = $r['json']['id'] ?? '';
        check(($r['json']['pending'] ?? false) && (int) q1('SELECT project_admin_reads_content FROM dms_projects WHERE id = ?', [$P1]) === 0
              && q1('SELECT name FROM dms_projects WHERE id = ?', [$P1]) === "Two person $RUN", 'turning reading on only asks; the rest is saved', $r['json'] ?? null);
        expect(admin('sa2', 'approval_decide', [], ['id' => $F, 'decision' => 'approve']), 200, 'approved');
        check((int) q1('SELECT project_admin_reads_content FROM dms_projects WHERE id = ?', [$P1]) === 1, 'reading is on');
        $r = admin('sa1', 'update_project', [], ['id' => $P1, 'project_admin_reads_content' => false]);
        check(empty($r['json']['pending']) && (int) q1('SELECT project_admin_reads_content FROM dms_projects WHERE id = ?', [$P1]) === 0, 'turning it off is immediate');
    } finally {
        $ENV = $saved;
        q("DELETE FROM dms_role_assignments WHERE user_id = ? AND role IN ('project_admin','auditor') AND project_id = ?", [$tgt, $P1]);
        q("UPDATE users SET status = 'active' WHERE id = ?", [$sa1]);
        q('UPDATE dms_projects SET project_admin_reads_content = 0 WHERE id = ?', [$P1]);
    }
});

/* ══ 41. signing key id (dms/lib/keys.php, audit alg 3) ═════════════════════════════════════════════════════ */
test(41, 'Signing key: new audit rows are alg 3 and name their key; the chain checks across a change of key; swapping a key id, a downgrade or a missing key is caught; anchors and review seals name their key; old unkeyed ones still check; sign-with keeps the keyring', function () use ($RUN, $AUD0, $ROOT, $TMP, $FIN_ROOT) {
    global $ENV;
    $saved = $ENV;
    $k1 = getenv('DMS_MASTER_KEY') ?: trim((string) @file_get_contents(dirname($ROOT) . '/sjvn_dms_keys/master.key'));
    if ($k1 === '') { check(false, 'k1 readable for the test'); return; }
    // keys in a temp folder: a temporary key must never sign a row of the real audit log
    $dir = "$TMP/signkeys";
    @mkdir($dir, 0700, true);
    file_put_contents("$dir/master-k2.key", base64_encode(random_bytes(32)) . "\n");
    $run = static function (array $args, array $env = []) use ($ROOT, &$ENV): array {
        $p = proc_open(array_merge([PHP_BINARY], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $env + $ENV);
        $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $out];
    };
    try {
        api('fin_con', 'list', ['folder_id' => $FIN_ROOT]);
        $last = qall('SELECT alg, key_id FROM dms_audit_log ORDER BY id DESC LIMIT 1')[0] ?? [];
        check((int) ($last['alg'] ?? 0) === 3 && ($last['key_id'] ?? '') === 'k1', 'a new audit row is alg 3, signed by k1', $last);

        $ENV['DMS_MASTER_KEY'] = $k1;
        $ENV['DMS_KEY_FILE'] = "$dir/master.key";
        [$c, $o] = $run(["$ROOT/dms/tests/signing_probe.php", $dir], ['DMS_SIGNING_KEY' => 'k2']);
        $p = json_decode(trim((string) strrchr("\n" . trim($o), "\n")), true) ?: [];
        check(($p['sign_id'] ?? '') === 'k2', 'DMS_SIGNING_KEY picks the signing key', $o);
        foreach (['rotated_ok' => 'a chain signed by k1, then k2, checks out (alg 1 → 2 → 3)', 'key_id_swap_breaks' => 'changing a row\'s key id breaks the chain',
                  'downgrade_breaks' => 'an alg 2 row after an alg 3 row breaks the chain', 'old_row_with_key_id_breaks' => 'an old-format row cannot gain a key id',
                  'anchor_names_key' => 'an anchor names the key that signed it', 'anchor_key_swap_breaks' => 'changing an anchor\'s key is caught',
                  'anchor_legacy_ok' => 'anchors from before key ids still check', 'seal_names_key' => 'a review seal names its key and checks',
                  'seal_edit_breaks' => 'an edited sealed review fails', 'seal_key_swap_breaks' => 'a seal with a swapped key id fails',
                  'seal_legacy_ok' => 'seals from before key ids still check', 'seal_missing_key_false' => 'a seal by a key not on the server does not pass'] as $k => $msg) {
            check(($p[$k] ?? false) === true, $msg, $o);
        }
        [$c, $o] = $run(["$ROOT/dms/tests/signing_probe2.php", $dir]);
        check(str_contains($o, '"missing":true'), 'rows signed by a key that left the folder: the check stops there and names the key', $o);

        // keys.php sign-with: arguments, a key that is not there, the keyring keeps the active key
        file_put_contents("$dir/keyring.json", json_encode(['active' => 'k2', 'since' => 'x']));
        check($run(["$ROOT/dms/cli/keys.php", 'sign-with'])[0] === 2, 'sign-with needs --new or --key');
        check($run(["$ROOT/dms/cli/keys.php", 'sign-with', '--key=v:x'])[0] === 2, 'sign-with refuses a Vault key (HMAC needs a local key)');
        [$c, $o] = $run(["$ROOT/dms/cli/keys.php", 'sign-with', '--key=k9']);
        check($c === 1 && !str_contains((string) file_get_contents("$dir/keyring.json"), 'signing'), 'a key not in the folder: nothing changed', $o);
        check($run(["$ROOT/dms/cli/keys.php", 'sign-with', '--key=k1'], ['DMS_SIGNING_KEY' => 'k1'])[0] === 2, 'with DMS_SIGNING_KEY set, sign-with refuses');
        [$c, $o] = $run(["$ROOT/dms/cli/keys.php", 'sign-with', '--key=k1']);   // k1 → k1: the real audit log only ever gets k1 rows here
        $ring = json_decode((string) file_get_contents("$dir/keyring.json"), true);
        check($c === 0 && ($ring['signing'] ?? '') === 'k1' && ($ring['active'] ?? '') === 'k2', 'sign-with writes the keyring and keeps the active wrapping key', [$o, $ring]);
        check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'key_sign_with' AND key_id = 'k1'", [$AUD0]) === 2, 'the change is audited, before and after');
        [$c, $o] = $run(["$ROOT/dms/cli/keys.php", 'status']);
        check(str_contains($o, 'Signing key (audit log, anchors, review seals): k1') && str_contains($o, 'audit rows by key:'), 'status shows the signing key and rows per key', $o);
        $ENV = $saved;

        $v = admin('aud', 'audit_verify')['json'] ?? [];
        check(($v['ok'] ?? false) === true && (int) ($v['keys']['k1'] ?? 0) > 0, 'the real audit log still checks out end to end', array_diff_key($v, ['head' => 1]));
    } finally {
        $ENV = $saved;
    }
});

/* ══ 42. digital signatures in PDFs (dms/lib/dsc.php) ═══════════════════════════════════════════════════════ */
test(42, 'DSC check: a signed PDF shows its signer and is valid against the trusted CA file; a changed file shows a broken signature; additions after signing are flagged; two signatures; an expired certificate; no CA file or another CA: signer not confirmed; results kept per version and redone when the CA file changes; only PDFs, only for those who may preview', function () use ($RUN, $AUD0, $FIN_ROOT, $ROOT, $TMP) {
    global $ENV;
    $saved = $ENV;
    $dir = "$TMP/dsc";
    @mkdir($dir, 0700, true);
    $p = proc_open([PHP_BINARY, "$ROOT/dms/tests/dsc_make.php", $dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT);
    $mk = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    if (proc_close($p) !== 0) { check(false, 'test PDFs made', $mk); return; }
    try {
        $ENV['DMS_DSC_CA_FILE'] = "$dir/ca.pem";
        $ids = [];
        foreach (['signed', 'tampered', 'appended', 'twice', 'expired', 'plain'] as $f) {
            $r = upload('fin_con', $FIN_ROOT, "dsc-$f-$RUN.pdf", (string) file_get_contents("$dir/$f.pdf"));
            $ids[$f] = $r['json']['document_id'] ?? '';
            check($ids[$f] !== '', "$f.pdf uploaded", $r['json'] ?? $r['status']);
        }
        $sig = static fn(string $id) => api('fin_con', 'signatures', ['id' => $id]);
        $r = $sig($ids['signed']);
        $s = $r['json']['signatures'][0] ?? [];
        check($r['status'] === 200 && count($r['json']['signatures'] ?? []) === 1 && $s['state'] === 'valid' && ($s['signer']['cn'] ?? '') === 'Asha Verma'
              && ($s['issuer']['cn'] ?? '') === 'DMS Test Root CA' && $s['covers_all'] === true && ($r['json']['changed_after'] ?? true) === false && ($r['json']['ca'] ?? false) === true,
              'a signed PDF: valid, signer and issuer shown, covers the whole file', $r['json'] ?? $r['status']);
        check(($s['reason'] ?? '') === 'Approved' && ($s['location'] ?? '') === 'Shimla' && str_starts_with((string) ($s['signed_at'] ?? ''), '2026-12-01T10:30:00+05:30'), 'reason, place and signing time read from the file', $s);
        check(($sig($ids['tampered'])['json']['signatures'][0]['state'] ?? '') === 'broken', 'one byte changed after signing: broken');
        $a = $sig($ids['appended'])['json'] ?? [];
        check(($a['changed_after'] ?? false) === true && ($a['signatures'][0]['state'] ?? '') === 'valid' && ($a['signatures'][0]['covers_all'] ?? true) === false, 'something added after signing: flagged, the signature itself still intact', $a);
        $t = $sig($ids['twice'])['json'] ?? [];
        check(count($t['signatures'] ?? []) === 2 && ($t['changed_after'] ?? true) === false && ($t['signatures'][1]['reason'] ?? '') === 'Countersigned', 'signed, added to, signed again: two signatures, nothing after the last', $t);
        check(($sig($ids['expired'])['json']['signatures'][0]['state'] ?? '') === 'expired', 'an expired certificate is shown as such');
        $pl = $sig($ids['plain']);
        check($pl['status'] === 200 && ($pl['json']['signatures'] ?? null) === [], 'no signature: an empty list');

        $n = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'dsc_check' AND object_id = ?", [$AUD0, $ids['signed']]);
        $sig($ids['signed']);
        check($n === 1 && (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'dsc_check' AND object_id = ?", [$AUD0, $ids['signed']]) === 1, 'audited once; asking again uses the kept result');
        unset($ENV['DMS_DSC_CA_FILE']);
        $r = $sig($ids['signed'])['json'] ?? [];
        check(($r['signatures'][0]['state'] ?? '') === 'unconfirmed' && ($r['ca'] ?? true) === false, 'no CA file: intact but the signer is not confirmed (the kept result is redone)', $r);
        $ENV['DMS_DSC_CA_FILE'] = "$dir/other-ca.pem";
        check(($sig($ids['signed'])['json']['signatures'][0]['state'] ?? '') === 'unconfirmed', 'a CA file without the signer\'s root: not confirmed');
        check((int) q1('SELECT COUNT(*) FROM dms_dsc_checks c JOIN dms_versions v ON v.id = c.version_id WHERE v.document_id = ?', [$ids['signed']]) === 1, 'one kept result per version');

        $txt = upload('fin_con', $FIN_ROOT, "dsc-note-$RUN.txt", 'plain text')['json']['document_id'] ?? '';
        expect($sig($txt), 415, 'not a PDF');
        expect(api('outsider', 'signatures', ['id' => $ids['signed']]), 404, 'someone outside the department gets nothing');
        expect(api('hr_mem', 'signatures', ['id' => $ids['signed']]), 404, 'another department gets nothing');
    } finally {
        $ENV = $saved;
    }
});

/* ══ 43. least-privilege database account (cli/db_user.php, config/database.php) ═══════════════════════════ */
test(43, 'DB account: db_user.php makes a portal account with a random password in a 0600 file (never printed); the portal works through it; it cannot change the audit log, create tables or read other databases; --refresh adds new tables; a real web server refuses root or an empty password; an unreadable password file stops the page', function () use ($RUN, $AUD0, $ROOT, $TMP, $FIN_ROOT) {
    global $ENV;
    $saved = $ENV;
    $user = 'sjvn_t_' . strtolower($RUN);
    $pf = "$TMP/db.pass";
    $tbl = 'zz_t_' . strtolower($RUN);
    $run = static function (array $args, array $env = []) use ($ROOT, &$ENV): array {
        $p = proc_open(array_merge([PHP_BINARY], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $env + $ENV);
        $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $out];
    };
    $cli = static fn(string ...$a) => $run(array_merge(["$ROOT/cli/db_user.php"], $a));
    try {
        [$c, $o] = $cli("--user=$user", '--refresh');
        check($c === 1 && str_contains($o, 'does not exist'), '--refresh needs an existing account', $o);
        check($cli('--user=root', "--pass-file=$pf")[0] === 2, 'root is refused');
        check($cli("--user=$user")[0] === 2 && $cli("--user=$user", '--bogus')[0] === 2, 'bad arguments are refused');
        [$c, $o] = $cli("--user=$user", "--pass-file=$pf", '--dry-run');
        check($c === 0 && str_contains($o, "GRANT SELECT, INSERT ON `sjvn`.`dms_audit_log` TO '$user'@'localhost'") && str_contains($o, 'GRANT SELECT, INSERT, UPDATE, DELETE ON `sjvn`.`users`')
              && !file_exists($pf) && (int) q1('SELECT COUNT(*) FROM mysql.user WHERE User = ?', [$user]) === 0, 'dry run: the statements, nothing changed', $o);

        [$c, $o] = $cli("--user=$user", "--pass-file=$pf");
        $pass = trim((string) @file_get_contents($pf));
        check($c === 0 && strlen($pass) >= 40 && (fileperms($pf) & 0777) === 0600 && !str_contains($o, $pass), 'account made; the password is in a 0600 file and not printed', $o);
        check($cli("--user=$user", "--pass-file=$TMP/other.pass")[0] === 1 && $cli("--user=$user", "--pass-file=$pf")[0] === 2, 'an existing account or password file is never replaced');

        $ENV['SJVN_DB_USER'] = $user;
        $ENV['SJVN_DB_PASS_FILE'] = $pf;
        unset($ENV['SJVN_DB_PASS']);
        $r = api('fin_con', 'list', ['folder_id' => $FIN_ROOT]);
        check($r['status'] === 200 && (string) q1('SELECT ip FROM dms_audit_log ORDER BY id DESC LIMIT 1') !== '' && q1("SELECT action FROM dms_audit_log ORDER BY id DESC LIMIT 1") === 'list',
              'the DMS works through the account and writes its audit row', $r);
        $ENV = $saved;

        $app = new mysqli('localhost', $user, $pass, 'sjvn');
        $denied = static function (string $sql) use (&$app): bool {
            try { $app->query($sql); return false; } catch (mysqli_sql_exception $e) { return in_array($e->getCode(), [1142, 1044, 1143], true); }
        };
        check($app->query('SELECT COUNT(*) FROM dms_audit_log')->fetch_row()[0] > 0, 'it can read the audit log');
        check($denied('UPDATE dms_audit_log SET detail = detail WHERE id = 1') && $denied('DELETE FROM dms_audit_log WHERE id = 1'), 'it cannot change or delete audit rows (refused by rights, not only the triggers)');
        check($denied("CREATE TABLE $tbl (id INT)") && $denied('DROP TRIGGER dms_audit_no_update') && $denied('ALTER TABLE users ADD COLUMN zz INT'), 'it cannot create, alter or drop anything');
        check($denied('SELECT COUNT(*) FROM mysql.user'), 'it cannot read other databases');
        $app->close();

        q("CREATE TABLE $tbl (id INT)");
        $app = new mysqli('localhost', $user, $pass, 'sjvn');
        check($denied("SELECT * FROM $tbl"), 'a new table is out of reach until --refresh');
        $app->close();
        [$c, $o] = $cli("--user=$user", '--refresh');
        $app = new mysqli('localhost', $user, $pass, 'sjvn');
        $ok = true;
        try { $app->query("SELECT * FROM $tbl"); } catch (mysqli_sql_exception $e) { $ok = false; }
        check($c === 0 && $ok && $denied('UPDATE dms_audit_log SET detail = detail WHERE id = 1'), '--refresh gives the new table, the audit log stays insert-only', $o);
        $app->close();

        // config/database.php: what a real web server refuses
        $probe = '<?php require "' . $ROOT . '/config/database.php"; foreach ([["fpm-fcgi","root","x"],["apache2handler","sjvn_app",""],["fpm-fcgi","sjvn_app","p"],["cli","root",""],["cli-server","root",""]] as [$s,$u,$p]) echo json_encode(portal_db_refusal(["user"=>$u,"pass"=>$p],$s)), "\n"; echo json_encode(portal_db_refusal(["user"=>"root","pass"=>""],"fpm-fcgi",true)), "\n";';
        file_put_contents("$TMP/refuse.php", $probe);
        $lines = explode("\n", trim($run(["$TMP/refuse.php"])[1]));
        check(count($lines) === 6 && str_contains($lines[0], 'root') && str_contains($lines[1], 'empty') && $lines[2] === 'null' && $lines[3] === 'null' && $lines[4] === 'null' && $lines[5] === 'null',
              'a web server refuses root and an empty password; CLI, php -S and SJVN_DB_INSECURE_OK pass', $lines);
        file_put_contents("$TMP/pf.php", '<?php require "' . $ROOT . '/config/database.php"; portal_db_config(); echo "connected-config";');
        [$c, $o] = $run(["$TMP/pf.php"], ['SJVN_DB_PASS_FILE' => "$TMP/missing.pass"]);
        check(str_contains($o, 'not configured') && !str_contains($o, 'connected-config'), 'an unreadable password file stops the page', $o);
    } finally {
        $ENV = $saved;
        q("DROP TABLE IF EXISTS $tbl");
        if ((int) q1('SELECT COUNT(*) FROM mysql.user WHERE User = ?', [$user])) q("DROP USER '$user'@'localhost'");
    }
});

/* ══ 44. items that had no automated test (docs/dms-design.md 10) ═══════════════════════════════════════════ */
test(44, 'Gaps closed: breadcrumb hides the names of folders above that one cannot see; a quarantined file is frozen for everyone but the Dept Admin and stays quarantined on a new version; the audit CSV neutralises formulas; erp_sync.php dry run changes nothing, a leaver loses every role, a mover loses the old department', function () use ($RUN, $AUD0, $ROOT, $TMP, $FIN_ROOT, $USERS, $WS_FIN, $WS_P2F, $P1) {
    global $ENV;
    // breadcrumb: Locked (no inheritance, fin_view not allowed) > Open (no inheritance, fin_view allowed)
    $mk = static fn(string $parent, string $name) => post('fin_da', 'mkdir', ['parent_id' => $parent, 'name' => $name])['json']['id'] ?? '';
    $L = $mk($FIN_ROOT, "Locked $RUN");
    $O = $L ? $mk($L, "Open $RUN") : '';
    expect(post('fin_da', 'set_inherit', ['id' => $L, 'inherit' => '0']), 200, 'Locked: no inheritance');
    expect(post('fin_da', 'set_inherit', ['id' => $O, 'inherit' => '0']), 200, 'Open: no inheritance');
    expect(post('fin_da', 'acl_set', ['folder_id' => $O, 'principal_type' => 'user', 'principal' => (string) $USERS['fin_view'], 'effect' => 'allow', 'perms' => ['VIEW']]), 200, 'fin_view allowed into Open only');
    $r = api('fin_view', 'list', ['folder_id' => $O]);
    $bc = $r['json']['breadcrumb'] ?? [];
    check($r['status'] === 200 && count($bc) === 3 && $bc[1] === ['id' => null, 'name' => '…'] && ($bc[2]['id'] ?? '') === $O && !str_contains($r['body'], "Locked $RUN") && !str_contains($r['body'], $L),
          'the folder above that one cannot see shows as "…", with no name and no id', $bc);
    $bcDa = api('fin_da', 'list', ['folder_id' => $O])['json']['breadcrumb'] ?? [];
    check(($bcDa[1]['name'] ?? '') === "Locked $RUN", 'the Dept Admin sees the full path');

    // quarantine: frozen, and kept on a new version
    $Q = upload('fin_con', $FIN_ROOT, "quar-$RUN.txt", "quarantine $RUN")['json']['document_id'] ?? '';
    q("UPDATE dms_documents SET status = 'quarantined' WHERE id = ?", [$Q]);
    try {
        expect(post('fin_con', 'rename_doc', ['id' => $Q, 'name' => "quar2-$RUN.txt"]), 404, 'quarantined: the owner cannot rename');
        expect(post('fin_con', 'update_meta', ['id' => $Q, 'title' => 'x']), 404, 'quarantined: the owner cannot edit details');
        expect(post('fin_con', 'move_doc', ['id' => $Q, 'target_id' => $FIN_ROOT]), 404, 'quarantined: the owner cannot move');
        expect(upload('fin_con', null, "quar-$RUN.txt", "v2 $RUN", ['document_id' => $Q]), 404, 'quarantined: the owner cannot add a version');
        check(api('fin_con', 'download', ['id' => $Q])['status'] !== 200 && api('fin_da', 'download', ['id' => $Q])['status'] !== 200, 'nobody downloads a quarantined file, the Dept Admin included');
        expect(post('fin_da', 'rename_doc', ['id' => $Q, 'name' => "quar-da-$RUN.txt"]), 200, 'the Dept Admin can still rename it');
        $nv = upload('fin_da', null, "quar-da-$RUN.txt", "v2 by DA $RUN", ['document_id' => $Q]);
        check($nv['status'] === 200 && q1('SELECT status FROM dms_documents WHERE id = ?', [$Q]) === 'quarantined' && (int) q1('SELECT COUNT(*) FROM dms_versions WHERE document_id = ?', [$Q]) === 2,
              'a new version does not lift the quarantine', $nv['json'] ?? $nv['status']);
    } finally {
        q("UPDATE dms_documents SET status = 'available' WHERE id = ?", [$Q]);
    }

    // audit CSV: a cell that starts like a formula is exported as text
    $probe = "$TMP/csvprobe.php";
    file_put_contents($probe, '<?php define("DMS", true); $ROOT = ' . var_export($ROOT, true) . '; $DMS_CFG = require "$ROOT/dms/config.php"; require "$ROOT/db.php";'
        . ' foreach (["util", "audit", "storage", "keys"] as $l) require_once "$ROOT/dms/lib/$l.php";'
        . ' dms_audit("csv_probe", "probe", "csvprobe-' . $RUN . '", null, "success", "=HYPERLINK(\"http://x\",\"y\")", ' . (int) $USERS['fin_da'] . '); echo "ok";');
    $p = proc_open([PHP_BINARY, $probe], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
    $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    proc_close($p);
    $e = admin('aud', 'audit_export', ['object_id' => "csvprobe-$RUN"]);
    check($o === 'ok' && str_contains($e['body'], "\"'=HYPERLINK(") && !preg_match('/(^|,)"?=HYPERLINK/m', $e['body']), 'the exported cell starts with a quote, not "="', [$o, substr($e['body'], 0, 400)]);

    // erp_sync.php: leaver and mover, dry run first
    $emp = static fn(string $k) => (string) q1('SELECT employee_id FROM users WHERE id = ?', [$USERS[$k]]);
    $roles = static fn(string $k) => (int) q1('SELECT COUNT(*) FROM dms_role_assignments WHERE user_id = ?', [$USERS[$k]]);
    $code = (string) q1('SELECT code FROM dms_projects WHERE id = ?', [$P1]);
    $csv = "$TMP/hr.csv";
    file_put_contents($csv, "employee_id,status,department,project_code\n{$emp('p2_mem')},separated,,\n{$emp('fin_view')},active,HR,$code\nNOBODY$RUN,active,HR,\n");
    $sync = static function (string ...$a) use ($ROOT, &$ENV): array {
        $p = proc_open(array_merge([PHP_BINARY, "$ROOT/dms/cli/erp_sync.php"], $a), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
        $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        return [proc_close($p), $o];
    };
    $before = [$roles('p2_mem'), $roles('fin_view')];
    check($sync()[0] !== 0, 'erp_sync without a file is refused');
    [$c, $o] = $sync('--dry-run', $csv);
    check($c === 1 && [$roles('p2_mem'), $roles('fin_view')] === $before && $before[0] > 0 && $before[1] > 0 && str_contains($o, "employee NOBODY$RUN not found"),
          'dry run: reported, nothing changed; the unknown employee is listed and makes the exit code 1', $o);
    [$c, $o] = $sync($csv);
    check($roles('p2_mem') === 0, 'the leaver has no DMS role left', $o);
    check((int) q1("SELECT COUNT(*) FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ?", [$USERS['fin_view'], $WS_FIN]) === 0, 'the mover lost the Finance role (no new role is given)', $o);
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action IN ('erp_separation','erp_transfer')", [$AUD0]) >= 2, 'both changes are audited');
});

/* ══ 45. the pages in a real browser, and download headers over HTTP (dms/tests/ui_smoke.mjs) ═══════════════ */
test(45, 'Browser: file list, selection bar, details panel (type form, versions, review, star), My documents, search with filters, signature check, Hindi, phone width, Approvals, audit verify, no JavaScript errors; HTTP: download and preview headers (attachment, UTF-8 name, nosniff, no-store, sandbox)', function () use ($RUN, $ROOT, $TMP, $FIN_ROOT, $USERS, $WS_FIN) {
    global $ENV;
    $chrome = getenv('DMS_TEST_CHROME') ?: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    // a real web server, with the fixture's settings and a session folder of its own
    $sess = "$TMP/uisess";
    @mkdir($sess, 0700, true);
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $srv = proc_open([PHP_BINARY, '-d', "session.save_path=$sess", '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$TMP/ui-php.log", '-S', "127.0.0.1:$port", '-t', $ROOT],
                     [1 => ['file', "$TMP/ui-srv.log", 'a'], 2 => ['file', "$TMP/ui-srv.log", 'a']], $sp, $ROOT, ['PHP_CLI_SERVER_WORKERS' => '4'] + $ENV);   // a page makes requests in parallel
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    $base = "http://127.0.0.1:$port";
    try {
        // signed-in sessions, as the sign-in page leaves them
        $sids = [];
        foreach (['fin_con', 'sa1', 'aud'] as $k) {
            $sid = 'ui' . strtolower($RUN) . bin2hex(random_bytes(8));
            $u = qall('SELECT id, email, role, department FROM users WHERE id = ?', [$USERS[$k]])[0];
            $data = ['dms_csrf' => bin2hex(random_bytes(32)), 'dms_last_seen' => time(), 'user_id' => (int) $u['id'], 'auth_at' => microtime(true) + 1,
                     'email' => $u['email'], 'role' => $u['role'], 'department' => $u['department']];
            $enc = '';
            foreach ($data as $key => $val) $enc .= $key . '|' . serialize($val);
            file_put_contents("$sess/sess_$sid", $enc);
            $sids[$k] = $sid;
        }
        $tok = 'uitok' . strtolower($RUN);
        $A = upload('fin_con', $FIN_ROOT, "$tok-alpha.txt", "alpha $RUN")['json']['document_id'] ?? '';
        $B = upload('fin_con', $FIN_ROOT, "$tok-beta.txt", "beta $RUN")['json']['document_id'] ?? '';
        $P = upload('fin_con', $FIN_ROOT, "$tok-plain.pdf", pdf("ui $RUN"))['json']['document_id'] ?? '';
        $U = upload('fin_con', $FIN_ROOT, "रिपोर्ट-$RUN.pdf", pdf("hindi $RUN"))['json']['document_id'] ?? '';
        if (!check($A && $B && $P && $U, 'files for the browser uploaded')) return;

        // HTTP headers, from the real server
        $get = static function (string $path, string $sid) use ($base): array {
            $ctx = stream_context_create(['http' => ['header' => "Cookie: PHPSESSID=$sid\r\n", 'ignore_errors' => true, 'timeout' => 20]]);
            $body = @file_get_contents($base . $path, false, $ctx);
            $h = [];
            foreach ($http_response_header ?? [] as $line) if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
            return [(int) substr($http_response_header[0] ?? '', 9, 3), $h, (string) $body];
        };
        [$st, $h, $body] = $get("/dms_api.php?action=download&id=$U", $sids['fin_con']);
        check($st === 200 && str_starts_with($h['content-disposition'] ?? '', 'attachment;') && str_contains($h['content-disposition'] ?? '', "filename*=UTF-8''" . rawurlencode("रिपोर्ट-$RUN.pdf"))
              && ($h['content-type'] ?? '') === 'application/octet-stream' && ($h['x-content-type-options'] ?? '') === 'nosniff' && str_contains($h['cache-control'] ?? '', 'no-store')
              && str_contains($h['content-security-policy'] ?? '', 'sandbox') && str_starts_with($body, '%PDF'), 'download: attachment with the UTF-8 name, octet-stream, nosniff, no-store, sandboxed', [$st, $h]);
        [$st, $h] = $get("/dms_api.php?action=preview&id=$P", $sids['fin_con']);
        check($st === 200 && str_starts_with($h['content-disposition'] ?? '', 'inline;') && ($h['content-type'] ?? '') === 'application/pdf' && str_contains($h['content-security-policy'] ?? '', "default-src 'none'")
              && ($h['x-frame-options'] ?? '') === 'SAMEORIGIN' && str_contains($h['cache-control'] ?? '', 'no-store'), 'preview: inline PDF, locked-down CSP, same-origin framing only', [$st, $h]);
        [$st] = $get("/dms_api.php?action=download&id=$U", 'nobody' . bin2hex(random_bytes(8)));
        check($st === 401, 'no session: 401', $st);

        if (!is_file($chrome)) { note("Chrome not found at $chrome (set DMS_TEST_CHROME): the browser checks were skipped"); return; }
        $in = json_encode(['chrome' => $chrome, 'base' => $base, 'ws' => $WS_FIN, 'docs' => ['a' => $A, 'b' => $B, 'pdf' => $P],
                           'names' => ['a' => "$tok-alpha.txt", 'pdf' => "$tok-plain.pdf"], 'token' => $tok, 'edit_user' => $USERS['outsider'], 'sids' => $sids, 'tmp' => $TMP,
                           'data_words' => [(string) q1('SELECT department FROM dms_workspaces WHERE id = ?', [$WS_FIN])]]);
        $p = proc_open(['node', '--experimental-websocket', '--no-warnings', "$ROOT/dms/tests/ui_smoke.mjs"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT);
        fwrite($pp[0], $in);
        fclose($pp[0]);
        $out = stream_get_contents($pp[1]);
        $err = stream_get_contents($pp[2]);
        proc_close($p);
        $res = json_decode(trim((string) strrchr("\n" . trim($out), "\n")), true);
        if (!check(is_array($res) && count($res) >= 9, 'the browser checks ran', [$out, $err])) return;
        foreach ($res as $r) check($r['ok'] === true, 'browser: ' . $r['name'], $r['detail']);
        $log = (string) @file_get_contents("$TMP/ui-php.log");
        check(!preg_match('/PHP (Fatal|Warning|Parse|Deprecated)/', $log), 'no PHP errors or warnings on the server', substr($log, 0, 600));
    } finally {
        exec('pkill -TERM -P ' . (int) proc_get_status($srv)['pid']);   // its workers would go on serving the project folder
        proc_terminate($srv);
        proc_close($srv);
    }
});

/* ══ 46. removal closes shares (dms_shares_end_for) ═════════════════════════════════════════════════════════ */
test(46, 'Removal closes shares: a file shared with someone before they joined the department closes when they are removed, when a Project Admin revokes the role, and when HR reports them as separated; audited', function () use ($RUN, $AUD0, $USERS, $WS_FIN, $FIN_ROOT, $ROOT, $TMP, $EMAIL) {
    global $ENV;
    $folder = post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Ended-$RUN"])['json']['id'] ?? '';
    $doc = upload('fin_da', $folder, "Ended-$RUN.pdf", pdf('ended share'))['json']['document_id'] ?? '';
    $id = $USERS['outsider'];
    $emp = (string) q1('SELECT employee_id FROM users WHERE id = ?', [$id]);
    $share = static fn() => post('fin_da', 'share_add', ['id' => $doc, 'who' => $emp, 'days' => 30, 'download' => true, 'reason' => 'Audit query 2026/15']);
    $join = static fn() => post('fin_da', 'member_add', ['workspace_id' => $WS_FIN, 'role' => 'viewer', 'who' => $EMAIL('outsider')]);
    $roleId = static fn() => (string) q1('SELECT id FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? LIMIT 1', [$id, $WS_FIN]);
    $open = static fn() => (int) q1('SELECT COUNT(*) FROM dms_shares WHERE user_id = ? AND document_id = ? AND revoked_at IS NULL', [$id, $doc]);

    expect($share(), 200, 'shared while an outsider');
    expect($join(), 200, 'then made a member');
    expect(api('outsider', 'download', ['id' => $doc]), 200, 'a member can download');
    expect(post('fin_da', 'member_remove', ['id' => $roleId()]), 200, 'removed by the Dept Admin');
    expect(api('outsider', 'download', ['id' => $doc]), 404, 'the old share no longer opens the file');
    check($open() === 0, 'the share is ended in the table');
    check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'unshare' AND object_id = ? AND detail LIKE '%removed from the department%'", [$AUD0, $doc]) === 1, 'the end of the share is audited');

    expect($share(), 200, 'shared again');
    expect($join(), 200, 'member again');
    expect(admin('pa', 'revoke_role', [], ['id' => $roleId()]), 200, 'role revoked in Document administration');
    expect(api('outsider', 'doc', ['id' => $doc]), 404, 'closed on that path too');

    expect($share(), 200, 'shared once more');
    expect($join(), 200, 'member once more');
    file_put_contents("$TMP/hr46.csv", "employee_id,status,department,project_code\n$emp,active,HR,\n");
    $sync = static function (string ...$x) use ($ROOT, $TMP, &$ENV): string {
        $p = proc_open(array_merge([PHP_BINARY, "$ROOT/dms/cli/erp_sync.php"], $x, ["$TMP/hr46.csv"]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
        $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
        proc_close($p);
        return $o;
    };
    $o = $sync('--dry-run');
    check(str_contains($o, 'ended 1 share(s)') && $open() === 1, 'a transfer: the dry run says a share will end and leaves it open', $o);
    $o = $sync();
    check(str_contains($o, 'ended 1 share(s)') && $open() === 0, 'the transfer ends it', $o);

    expect($share(), 200, 'shared again (no membership)');
    expect(api('outsider', 'doc', ['id' => $doc]), 200, 'open');
    file_put_contents("$TMP/hr46.csv", "employee_id,status,department,project_code\n$emp,separated,,\n");
    $p = proc_open([PHP_BINARY, "$ROOT/dms/cli/erp_sync.php", "$TMP/hr46.csv"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $ROOT, $ENV);
    $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    check(proc_close($p) === 0 && str_contains($o, 'ended 1 share(s)') && $open() === 0, 'HR separation ends shares even when the person has no role', $o);
});

/* ══ 47. idle time: requests the page sends by itself do not count ══════════════════════════════════════════ */
test(47, 'Idle sign-out: the review counter and the OCR progress check do not extend the session; after the limit they get 401 and the timeout is audited once', function () use ($D, $USERS, $AUD0, $RUN, $TMP) {
    $clock = static function (string $k) use ($USERS, $RUN, $TMP): int {
        $s = (string) @file_get_contents("$TMP/sess/sess_dmstest{$USERS[$k]}" . strtolower($RUN));
        return preg_match('/dms_last_seen\|i:(\d+)/', $s, $m) ? (int) $m[1] : 0;
    };
    $ago = time() - 600;
    expect(api('fin_con', 'summary', [], null, [], ['api' => 'review', 'last_seen' => $ago]), 200, 'the counter answers after 10 idle minutes');
    check($clock('fin_con') === $ago, 'and leaves the idle clock alone', $clock('fin_con') - $ago);
    expect(api('fin_con', 'text_status', ['id' => $D], null, [], ['last_seen' => $ago]), 200, 'so does the OCR progress');
    check($clock('fin_con') === $ago, 'idle clock unchanged', $clock('fin_con') - $ago);
    expect(api('fin_con', 'summary', ['active' => '1'], null, [], ['api' => 'review', 'last_seen' => $ago]), 200, 'active=1 is for session_ping.php only');
    check($clock('fin_con') === $ago, 'idle clock unchanged', $clock('fin_con') - $ago);
    expect(api('fin_con', 'workspaces', [], null, [], ['last_seen' => $ago]), 200, 'an ordinary request');
    check($clock('fin_con') >= time() - 60, 'starts it again as before');
    $old = time() - 1000;
    expect(api('fin_con', 'summary', [], null, [], ['api' => 'review', 'last_seen' => $old, 'portal_seen' => time() - 30]), 401, 'working on portal pages: the DMS part has ended');
    check($clock('fin_con') === $old, 'but the counter did not end the session those pages use');
    expect(api('fin_con', 'workspaces', [], null, [], ['last_seen' => $old, 'portal_seen' => time() - 30]), 401, 'a real DMS request still needs a new sign-in');
    check($clock('fin_con') === 0, 'and ends the session');
    $n = static fn() => (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND action = 'session_timeout' AND object_id = ?", [$AUD0, (string) $USERS['fin_con']]);
    $was = $n();
    expect(api('fin_con', 'summary', [], null, [], ['api' => 'review', 'last_seen' => time() - 1000]), 401, 'past 15 minutes the counter gets 401');
    check($clock('fin_con') === 0 && $n() === $was + 1, 'signed out, audited once', $n() - $was);
});

/* ══ 48. decisions and quotas made at the same moment ═══════════════════════════════════════════════════════ */
test(48, 'Same moment: of a break-glass approval and rejection sent together one counts and one is audited; an unknown decision is refused; departments added together never take more than the project has; odd quotas and huge numbers get a clear answer; a deactivated account cannot be given a role', function () use ($RUN, $AUD0, $USERS, $WS_FIN, $P1) {
    q('UPDATE users SET created_at = NOW() - INTERVAL 30 DAY, role_changed_at = NULL WHERE id = ?', [$USERS['sa2']]);
    q("UPDATE dms_break_glass SET expires_at = NOW() WHERE requester_id = ? AND status = 'approved'", [$USERS['sa1']]);
    q("UPDATE dms_break_glass SET status = 'rejected' WHERE requester_id = ? AND status = 'pending'", [$USERS['sa1']]);
    for ($i = 0; $i < 4; $i++) {
        $r = admin('sa1', 'bg_request', [], ['workspace_id' => $WS_FIN, 'reason' => "same moment case $i for run $RUN, inquiry officer"]);
        $bg = $r['json']['id'] ?? '';
        if (!check($bg !== '', "request $i made", $r)) return;
        if ($i === 0) {
            expect(admin('sa2', 'bg_decide', [], ['id' => $bg, 'decision' => 'aprove']), 422, 'a misspelt decision is refused');
            check(q1('SELECT status FROM dms_break_glass WHERE id = ?', [$bg]) === 'pending', 'and the request still waits');
        }
        $rs = api_together([['sa2', 'bg_decide', ['id' => $bg, 'decision' => 'approve']], ['sa2', 'bg_decide', ['id' => $bg, 'decision' => 'reject']],
                            ['sa2', 'bg_decide', ['id' => $bg, 'decision' => 'approve']]]);
        $codes = array_column($rs, 'status');
        check(count(array_keys($codes, 200)) === 1, 'one decision accepted', $codes);
        check((int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE id > ? AND result = 'success' AND action IN ('BREAK_GLASS_APPROVED','BREAK_GLASS_REJECTED') AND detail LIKE ?", [$AUD0, "request $bg%"]) === 1, 'one decision in the audit log',
              qall("SELECT action, result FROM dms_audit_log WHERE id > ? AND detail LIKE ?", [$AUD0, "request $bg%"]));
        q("UPDATE dms_break_glass SET expires_at = NOW() WHERE id = ? AND status = 'approved'", [$bg]);
    }

    $p = admin('sa1', 'create_project', [], ['code' => "DMST-$RUN-Q", 'name' => 'Quota at once', 'quota_gb' => '0.1'])['json']['id'] ?? '';
    $jobs = [];
    for ($i = 0; $i < 6; $i++) $jobs[] = ['sa1', 'create_workspace', ['project_id' => $p, 'department' => "Together $i", 'quota_gb' => '0.04']];
    $codes = array_column(api_together($jobs), 'status');
    check(count(array_keys($codes, 200)) === 2 && count(array_keys($codes, 422)) === 4, 'two of six fit, four are told there is no space', $codes);
    check((int) q1('SELECT SUM(quota_bytes) FROM dms_workspaces WHERE project_id = ?', [$p]) <= (int) q1('SELECT quota_bytes FROM dms_projects WHERE id = ?', [$p]), 'the departments fit in the project');

    foreach (['1e30', 'NaN', 'INF', '-1', '12,000', 'ten', ['1'], 1e300] as $bad) {
        expect(admin('sa1', 'update_project', [], ['id' => $p, 'quota_gb' => $bad]), 422, 'quota ' . json_encode($bad, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
    expect(admin('sa1', 'update_project', [], ['id' => $p, 'quota_gb' => '0.12']), 200, 'an ordinary quota');
    expect(admin('aud', 'audit', ['page' => '99999999999999999999']), 200, 'audit page number far too large');
    expect(admin('aud', 'audit', ['page' => '9223372036854775807']), 200, 'audit page number at the integer limit');
    q("UPDATE users SET status = 'inactive' WHERE id = ?", [$USERS['p2_mem']]);
    foreach ([['sa1', 'project_admin', ['project_id' => $P1]], ['sa1', 'auditor', ['project_id' => '']], ['pa', 'dept_admin', ['workspace_id' => $WS_FIN]]] as [$by, $role, $x]) {
        $r = admin($by, 'assign_role', [], ['role' => $role, 'user_id' => (string) $USERS['p2_mem']] + $x);
        check($r['status'] === 422 && (int) q1('SELECT COUNT(*) FROM dms_role_assignments WHERE user_id = ? AND role = ?', [$USERS['p2_mem'], $role]) === 0, "$role is not given to a deactivated account", $r);
    }
    q("UPDATE users SET status = 'active' WHERE id = ?", [$USERS['p2_mem']]);
});

/* ══ 49. search: Hindi words whole, and part of a word next to a whole one ══════════════════════════════════ */
test(49, 'Search: Hindi words with vowel signs are found inside files and match only themselves; a number inside a longer one is found although another file has it whole; dates that do not exist are refused; invisible characters leave file names', function () use ($RUN, $FIN_ROOT) {
    $f = post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Khoj-$RUN"])['json']['id'] ?? '';
    $txt = upload('fin_con', $f, "hindi-$RUN.txt", "यह परियोजना टर्बाइन के रखरखाव और विद्युत उत्पादन की है। समझौता $RUN")['json']['document_id'] ?? null;
    if ($txt === null) { note('text files are not an allowed type here: inside-file search checked on a stored text'); }
    $a = upload('fin_con', $f, "समझौता पत्र $RUN.pdf", pdf('a'))['json']['document_id'] ?? '';
    $b = upload('fin_con', $f, "समझदार कर्मचारी $RUN.pdf", pdf('b'))['json']['document_id'] ?? '';
    $body = $txt ?? $a;
    q("REPLACE INTO dms_doc_text (document_id, version_id, workspace_id, method, body) SELECT id, current_version_id, workspace_id, 'test', ? FROM dms_documents WHERE id = ?",
      ["$RUN " . str_repeat('यह पहला अनुच्छेद है और इसमें खोजे गए शब्द नहीं हैं। ', 8) . "यह परियोजना टर्बाइन के रखरखाव और विद्युत उत्पादन की है", $body]);
    $find = static fn(string $q): array => array_column(api('fin_con', 'search', ['q' => $q])['json']['results'] ?? [], null, 'id');
    foreach (['परियोजना', 'टर्बाइन', 'रखरखाव', 'विद्युत', 'उत्पादन', 'परियोज'] as $w) {
        $r = $find("$w $RUN");
        check(isset($r[$body]) && $r[$body]['match'] === 'content' && str_contains((string) $r[$body]['snippet'], $w), "\"$w\" found inside the file, with the words around it", $r[$body]['snippet'] ?? array_keys($r));
    }
    $r = $find("समझौता $RUN");
    check(isset($r[$a]) && !isset($r[$b]), '"समझौता" does not bring "समझदार"', array_column($r, 'name'));

    $u1 = upload('fin_con', $f, "2026_समझौता_सूची $RUN.pdf", pdf('u1'))['json']['document_id'] ?? '';
    $r = $find("समझौता $RUN");
    check(isset($r[$a]), 'found next to a name with underscores');
    $r = $find('समझौता');
    check(isset($r[$a], $r[$u1]) && array_search($a, array_keys($r), true) < array_search($u1, array_keys($r), true), 'a Hindi word inside "2026_समझौता_सूची" is found too, after the whole word', array_column($r, 'name'));

    // names with underscores, which the index takes as one word
    $z = 'zeb' . strtr(strtolower($RUN), '0123456789', 'ghijklmnop');   // letters only: numbers are also found inside others
    $id = [];
    foreach (["$z tender notice.pdf", "2026_{$z}_notice.pdf", "NIT-12_$z-notice_v2.pdf", "pre$z notice_list.pdf"] as $k => $name) $id[$k] = upload('fin_con', $f, $name, pdf("z$k"))['json']['document_id'] ?? '';
    foreach ([$z => [0, 1, 2], "$z notice" => [0, 1, 2], "notice {$z}" => [0, 1, 2], "{$z}_notice" => [0, 1, 2], "$z tender" => [0], "2026 $z" => [1]] as $q => $want) {
        $got = array_keys($find((string) $q));
        $exp = array_map(static fn($k) => $id[$k], $want);
        check(!array_diff($exp, $got) && !array_diff(array_intersect($id, $got), $exp) && $got[0] === $exp[0], "\"$q\": names with underscores too, whole words first, not inside another word", [$got, $id]);
    }

    // every file the index finds is closed to the person: one that has the word inside a longer one is still found
    $w = 'zq' . strtolower($RUN) . 'word';
    $shut = post('fin_da', 'mkdir', ['parent_id' => $f, 'name' => "Shut-$RUN"])['json']['id'] ?? '';
    $open = upload('fin_con', $f, "old_{$w}_list.pdf", pdf('open'))['json']['document_id'] ?? '';
    expect(post('fin_da', 'acl_set', ['folder_id' => $shut, 'principal_type' => 'role', 'principal' => 'contributor', 'effect' => 'deny', 'perms' => ['VIEW']]), 200, 'a folder closed to Contributors');
    $ws = q1('SELECT workspace_id FROM dms_folders WHERE id = ?', [$shut]);
    for ($i = 0; $i < 320; $i++) q("INSERT INTO dms_documents (id, workspace_id, folder_id, name, status, updated_at) VALUES (UUID(), ?, ?, ?, 'available', NOW() + INTERVAL 1 HOUR)", [$ws, $shut, "$w $i.pdf"]);
    $r = $find($w);
    check(array_keys($r) === [$open], 'over 300 closed files with the word do not hide the open one, and are not shown', array_column($r, 'name'));
    q('DELETE FROM dms_documents WHERE folder_id = ?', [$shut]);

    $n = (string) random_int(1000000, 9999999);
    $whole = upload('fin_con', $f, "$n.pdf", pdf('w'))['json']['document_id'] ?? '';
    $part = upload('fin_con', $f, "AB{$n}Z.pdf", pdf('p'))['json']['document_id'] ?? '';
    $r = $find($n);
    $many = [];
    upload('fin_con', $f, "Ring main unit $RUN.pdf", pdf('r'));
    for ($i = 0; $i < 3; $i++) $many[] = upload('fin_con', $f, "Engineering drawing $i $RUN.pdf", pdf("e$i"))['json']['document_id'] ?? '';
    $x = array_column(api('fin_con', 'search', ['q' => 'ring'])['json']['results'] ?? [], 'id');
    check($x && !array_intersect($many, $x), 'a plain word found whole does not bring "Engineering"', $x);
    check(isset($r[$whole], $r[$part]) && array_key_first($r) === $whole, 'the whole number first, then the one inside AB…Z', array_column($r, 'name'));

    defined('DMS') || define('DMS', true);   // util.php refuses to be opened on its own
    require_once dirname(__DIR__) . '/lib/util.php';
    foreach (["a \u{200B} b.pdf", "x\u{2060}\u{200D}y .pdf", " \u{FEFF} plan  \u{202E}1.pdf", $n . "क्\u{200D}\u{200B}\u{200D}ष.pdf"] as $odd) {
        $once = dms_clean_name($odd);
        check($once !== null && dms_clean_name($once) === $once && !str_contains($once, '  '), 'cleaning a name twice changes nothing more', json_encode([$odd, $once]));
    }
    foreach (["র\u{200D}্যালি সভা.pdf", "بے\u{200C}حد.pdf", "👩🏽\u{200D}💻 team.pdf"] as $same) check(dms_clean_name($same) === $same, 'a joiner the spelling needs is kept', json_encode([$same, dms_clean_name($same)]));
    check(dms_clean_name("pl\u{200D}an\u{200C}.pdf") === 'plan.pdf' && dms_clean_name("नाम\u{200D}.pdf") === 'नाम.pdf', 'one that only hides a difference goes');
    $title = ['id' => $a, 'title' => 'Date check'];
    expect(post('fin_con', 'update_meta', $title + ['doc_date' => '2026-02-15']), 200, 'a real date');
    foreach (['2026-02-31', '2026-13-01', '15-02-2026', 'soon', ['2026-02-01'], 20260215] as $bad) expect(post('fin_con', 'update_meta', $title + ['doc_date' => $bad]), 422, 'date ' . json_encode($bad));
    check(q1('SELECT doc_date FROM dms_documents WHERE id = ?', [$a]) === '2026-02-15', 'the stored date is still there');
    expect(post('fin_con', 'update_meta', $title + ['doc_date' => '']), 200, 'an empty date clears it');
    check(q1('SELECT doc_date FROM dms_documents WHERE id = ?', [$a]) === null, 'cleared');

    $con = ['id' => $a, 'title' => 'Date check', 'type_code' => 'CON'];
    expect(post('fin_con', 'update_meta', $con + ['fields' => ['vendor' => 'Acme', 'end_date' => '2031-01-31']]), 200, 'a contract with an end date');
    expect(post('fin_con', 'update_meta', $con + ['fields' => ['vendor' => 'Acme', 'end_date' => ['2031-01-31']]]), 422, 'an end date sent as a list');
    check(q1('SELECT expires_on FROM dms_documents WHERE id = ?', [$a]) === '2031-01-31', 'does not clear the stored one');
    foreach (["दस्\u{200D}तावेज़ $RUN" => 200, "\u{200D}" => 422, '<b>' => 422] as $type => $want) expect(admin('sa1', 'retention_set', [], ['doc_type' => $type, 'keep_years' => 8]), $want, 'retention rule for ' . json_encode($type));
    q('DELETE FROM dms_retention_rules WHERE doc_type LIKE ?', ["%$RUN"]);

    $r = upload('fin_con', $f, "report\u{202E}fdp-$RUN\u{200B}\u{2066}.pdf", pdf('bidi'));
    check($r['status'] === 200 && q1('SELECT name FROM dms_documents WHERE id = ?', [$r['json']['document_id'] ?? '']) === "reportfdp-$RUN.pdf", 'direction and zero-width characters are dropped from the name', $r);
    $zwj = "क्\u{200D}या-$RUN.pdf";
    $r = upload('fin_con', $f, $zwj, pdf('zwj'));
    check(q1('SELECT name FROM dms_documents WHERE id = ?', [$r['json']['document_id'] ?? '']) === $zwj, 'the joiner Hindi spelling needs is kept', $r);
});

/* ══ 50. audit export: every row ═══════════════════════════════════════════════════════════════════════════ */
test(50, 'Audit export: the file holds every row of the filter across batches, newest first, once each, and the audit log records that number', function () {
    $total = (int) q1('SELECT COUNT(*) FROM dms_audit_log');
    global $ENV;
    $saved = $ENV;
    $ENV['DMS_AUDIT_EXPORT_STEP'] = (string) max(10, intdiv($total, 7));   // several batches, however short this log is
    $r = admin('aud', 'audit_export');
    $ENV = $saved;
    $fh = fopen('php://temp', 'r+'); fwrite($fh, $r['body']); rewind($fh);
    $head = fgetcsv($fh, 0, ',', '"', '\\');
    $ids = [];
    while (($x = fgetcsv($fh, 0, ',', '"', '\\')) !== false) $ids[] = (int) $x[0];
    $sorted = $ids; rsort($sorted);
    check($r['status'] === 200 && count($head) === 16 && $head[1] === 'ts_utc', 'header', $head);
    check(count($ids) === $total && $ids === $sorted && count(array_unique($ids)) === $total, "all $total rows, newest first, once each", count($ids));
    check((string) q1("SELECT detail FROM dms_audit_log WHERE action = 'audit_export' ORDER BY id DESC LIMIT 1") === "$total rows", 'the audit row says how many');
});

/* ══ 51. description (test report BUG-003) ════════════════════════════════════════════════════════════════ */
test(51, 'Description: saved with the details and still there after a reload; kept when a client does not send it; cleared when empty; found by search only by those who may see the file; not editable from another department', function () use ($RUN, $FIN_ROOT) {
    $f = post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Desc-$RUN"])['json']['id'] ?? '';
    $a = upload('fin_con', $f, "plain-$RUN.pdf", pdf('described'))['json']['document_id'] ?? '';
    $stored = static fn() => api('fin_con', 'doc', ['id' => $a])['json']['document']['description'] ?? null;
    $base = ['id' => $a, 'title' => 'T'];
    $word = 'zircon' . preg_replace('/[^a-z0-9]/i', '', $RUN);
    expect(post('fin_con', 'update_meta', $base + ['description' => "  Pump $word\r\nस्पिलवे निरीक्षण\x07 <b>x</b>  "]), 200, 'saved');
    check($stored() === "Pump $word\nस्पिलवे निरीक्षण <b>x</b>", 'comes back as typed, without control characters', $stored());
    expect(post('fin_con', 'update_meta', $base), 200, 'a client that knows no description');
    check($stored() !== null, 'leaves it as it is');
    $hits = static fn(string $who, string $q): array => array_column(api($who, 'search', ['q' => $q])['json']['results'] ?? [], 'id');
    check(in_array($a, $hits('fin_con', $word), true), 'search finds a word of the description');
    check(in_array($a, $hits('fin_con', substr($word, 2)), true), 'and part of a word');
    check(!in_array($a, $hits('hr_mem', $word), true), 'another department does not find it');
    check(post('hr_mem', 'update_meta', $base + ['description' => 'pwned'])['status'] === 404 && $stored() !== 'pwned', 'nor change it');
    expect(post('fin_con', 'update_meta', $base + ['description' => str_repeat('क', 1200)]), 200, 'too long');
    check(mb_strlen((string) $stored()) === 1000, 'is cut at 1,000 characters');
    expect(post('fin_con', 'update_meta', $base + ['description' => ' ']), 200, 'empty');
    check($stored() === null, 'clears it');
});

/* ══ 52. several people at the same moment ═══════════════════════════════════════════════════════════════════ */
test(52, 'At the same moment: folders moved into each other never make a loop; a folder made inside one being moved gets the right path; many uploads and new members all go through; a burst does not get past the download limit', function () {
    global $RUN, $FIN_ROOT, $WS_FIN, $ENV, $USERS, $EMAIL, $ROOT;
    $together = static function (array $jobs): array {   // [[user, action, get, post, files], …], each in a session of its own
        $h = array_map(static fn($j) => api_start($j[0], $j[1], $j[2] ?? [], $j[3] ?? null, $j[4] ?? [], ['sid' => bin2hex(random_bytes(4))]), $jobs);
        return array_map('api_wait', $h);
    };
    $codes = static fn(array $rs): array => array_column($rs, 'status');
    $top = post('fin_da', 'mkdir', ['parent_id' => $FIN_ROOT, 'name' => "Same-$RUN"])['json']['id'] ?? '';
    $mk = static fn(string $n, string $in) => post('fin_da', 'mkdir', ['parent_id' => $in, 'name' => $n])['json']['id'] ?? '';
    $wrong = static fn(): int => (int) q1("SELECT COUNT(*) FROM dms_folders f LEFT JOIN dms_folders p ON p.id = f.parent_id
        WHERE f.workspace_id = ? AND f.parent_id IS NOT NULL AND (p.id IS NULL OR f.path <> CONCAT(p.path, f.id, '/') OR f.depth <> p.depth + 1)", [$WS_FIN]);
    for ($i = 0; $i < 4; $i++) {
        $a = $mk("a$i", $top); $b = $mk("b$i", $top);
        $r = $together([['fin_da', 'move_folder', [], ['id' => $a, 'target_id' => $b]], ['fin_da', 'move_folder', [], ['id' => $b, 'target_id' => $a]]]);
        $c = $codes($r); sort($c);
        check($c === [200, 422], "round $i: one move is done, the other refused", $c);
    }
    $a = $mk('moving', $top); $b = $mk('target', $top);
    $jobs = [['fin_da', 'move_folder', [], ['id' => $a, 'target_id' => $b]]];
    for ($i = 0; $i < 5; $i++) $jobs[] = ['fin_da', 'mkdir', [], ['parent_id' => $a, 'name' => "in$i"]];
    check(array_unique($codes($together($jobs))) === [200], 'a folder moves while five are made inside it');
    check($wrong() === 0, 'every folder has the path of its parent', $wrong());

    $jobs = [];
    for ($i = 0; $i < 10; $i++) {
        $c = pdf("same-$i", 2000);
        $jobs[] = [$i % 2 ? 'fin_con' : 'fin_da', 'upload', [], ['folder_id' => $top],
                   ['file' => ['name' => "same-$i-$RUN.pdf", 'type' => 'application/pdf', 'tmp_name' => tmpfile_with($c), 'error' => 0, 'size' => strlen($c)]]];
    }
    $used = (int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$WS_FIN]);
    $r = $together($jobs);
    check(array_unique($codes($r)) === [200], 'ten files by two people into one department: all stored', $codes($r));
    check((int) q1('SELECT used_bytes FROM dms_workspaces WHERE id = ?', [$WS_FIN]) === $used + 20000, 'and the space is counted once each');

    $new = [];
    for ($i = 0; $i < 8; $i++) {
        q("INSERT INTO users (name, employee_id, phone, email, password, department, role) VALUES (?,?,'0000000000',?,'x','HR','user')", ["Same $i", "SM$i-$RUN", "sm$i-$RUN@dms-test.invalid"]);
        $USERS["same$i"] = $new[] = (int) q1('SELECT id FROM users WHERE employee_id = ?', ["SM$i-$RUN"]);
    }
    try {
        for ($round = 0; $round < 2; $round++) {
            $r = $together(array_map(static fn($i) => ['fin_da', 'member_add', [], ['workspace_id' => $WS_FIN, 'role' => $round ? 'contributor' : 'viewer', 'who' => "SM$i-$RUN"]], range(0, 7)));
            check(array_unique($codes($r)) === [200], 'eight members at once, round ' . ($round + 1), $codes($r));
        }
        $in = implode(',', $new);
        check((int) q1("SELECT COUNT(*) FROM dms_role_assignments WHERE user_id IN ($in)") === 8, 'each holds exactly one role');
    } finally {
        $in = implode(',', $new);
        q("DELETE FROM dms_role_assignments WHERE user_id IN ($in)");
        q("DELETE FROM users WHERE id IN ($in)");
        for ($i = 0; $i < 8; $i++) unset($USERS["same$i"]);
    }

    $doc = q1('SELECT id FROM dms_documents WHERE name = ?', ["same-0-$RUN.pdf"]);
    $had = (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND action IN ('download','preview') AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR", [$USERS['fin_con']]);
    $saved = $ENV;
    $ENV['DMS_DOWNLOAD_LIMIT'] = (string) ($had + 3);
    $ENV['DMS_DOWNLOAD_WINDOW_S'] = '3600';
    $c = array_count_values($codes($together(array_fill(0, 10, ['fin_con', 'preview', ['id' => $doc]]))));
    $ENV = $saved;
    check(($c[200] ?? 0) === 3 && ($c[429] ?? 0) === 7, 'three left on the limit, ten asked for at once: three are given', $c);
    foreach (['dms_api.php', 'dms_admin_api.php', 'dms_review_api.php'] as $f)
        check(strpos((string) file_get_contents("$ROOT/$f"), "\nsession_write_close();") < strpos((string) file_get_contents("$ROOT/$f"), 'switch ($action)'), "$f lets the session go before the work: a long download does not hold up other pages");
});

/* ── summary + cleanup ───────────────────────────────────────────────────── */
$failed = array_filter($RESULTS, static fn($r) => $r['fail']);
$checks = array_sum(array_map(static fn($r) => $r['ok'] + count($r['fail']), $RESULTS));
echo "\n" . str_repeat('─', 72) . "\n";
printf("SUMMARY: %d tests, %d passed, %d failed  (%d checks, %d failed)\n", count($RESULTS), count($RESULTS) - count($failed), count($failed),
       $checks, array_sum(array_map(static fn($r) => count($r['fail']), $RESULTS)));
if ($failed) echo 'FAILED: ' . implode(', ', array_map(static fn($r) => $r['n'], $failed)) . "\n";
if (is_file("$TMP/php-errors.log") && filesize("$TMP/php-errors.log") > 0) {
    echo "\nServer-side error log (unique messages; the tampered-blob tests (14, 27, 31) and the key tests (34: Vault sealed, a swapped key) are expected to log 'integrity check failed'):\n";
    $seen = [];
    foreach (file("$TMP/php-errors.log") as $l) {
        $m = trim(preg_replace('/^\[[^\]]+\]\s*/', '', $l));
        if ($m === '' || isset($seen[$m])) continue;
        $seen[$m] = true;
        echo '  ' . mb_substr($m, 0, 220) . "\n";
        if (count($seen) >= 20) break;
    }
}
if (getenv('DMS_TEST_KEEP')) { echo "DMS_TEST_KEEP set: fixture left in place ($TMP)\n"; exit($failed ? 1 : 0); }
cleanup();
echo "fixture removed (audit rows kept: the log is append-only)\n";
exit($failed ? 1 : 0);

<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Regression checks for the "api" group fixes (dms_api.php, dms_admin_api.php, dms/lib/authz.php):
 *   1. Super Admins cannot hand content roles to accounts they control (member_add, assign_role, bg_decide rule,
 *      notifications to Project / Dept Admins on Super Admin grants).
 *   2. A promoted (users.role=admin) former Dept Admin keeps no workspace role.
 *   3. Role-principal ACL entries and set_inherit are Dept Admin only; acl_remove is scoped and checked.
 *   5. Restricted documents do not expose sha256; duplicate_of needs DOWNLOAD.
 *   7. Audit API returns ISO-8601 UTC (Z), IST day filters, CSV header ts_utc.
 *   +  Purge through the repository contract (dms_purge_folder / dms_purge_document).
 *   R1-R8: a restore that loses the race to a purge answers 409 and writes no success audit row.
 *   Q1-Q5: a purge that loses the race to another purge answers 409 and writes no purge success audit row;
 *          purging an empty folder from the bin still works and is audited once.
 *   V1b2, V2b2, V2c2: lineage refusals say why and whom to ask.
 *   V1-V4: account lineage on grants, break-glass independence both ways, moves cannot lift a deny,
 *          the Dept Admin keeps sha256 for quarantined files.
 *   php dms/tests/regress_api.php
 * Builds its own fixture (users @dms-regress.local, project DMSR-<run>), calls the real API through
 * dms/tests/call.php, prints PASS/FAIL, removes its non-audit rows and exits non-zero on failure.
 */
ini_set('memory_limit', '512M');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$TMP = sys_get_temp_dir() . '/dms-regress-api-' . bin2hex(random_bytes(4));
foreach (['sess', 'storage/objects', 'files', 'meta'] as $d) mkdir("$TMP/$d", 0700, true);
$ENV = array_merge(getenv(), ['DMS_STORAGE_DIR' => "$TMP/storage", 'DMS_AV_REQUIRED' => 'false', 'DMS_TWO_PERSON' => 'false']);   // two-person approval: run.php test 40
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
    $uid = $user === null ? null : (is_int($user) ? $user : $USERS[$user]);
    if ($uid !== null && !isset($TOKENS[$uid])) $TOKENS[$uid] = bin2hex(random_bytes(32));
    $method = $post === null ? 'GET' : 'POST';
    $meta = "$TMP/meta/" . bin2hex(random_bytes(6)) . '.json';
    $req = [
        'api' => $opt['api'] ?? 'dms', 'method' => $method, 'get' => ['action' => $action] + $get, 'post' => $post ?? [],
        'files' => $files, 'user_id' => $uid, 'sid' => 'dmsreg' . ($uid ?? 'anon') . strtolower($RUN),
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
/** Starts a POST in a child process and returns at once; api_wait() collects the answer (for race tests). */
function api_start($user, string $action, array $post): array
{
    global $ROOT, $TMP, $ENV, $USERS, $TOKENS, $RUN;
    $uid = is_int($user) ? $user : $USERS[$user];
    if (!isset($TOKENS[$uid])) $TOKENS[$uid] = bin2hex(random_bytes(32));
    $meta = "$TMP/meta/" . bin2hex(random_bytes(6)) . '.json';
    $req = [
        'api' => 'dms', 'method' => 'POST', 'get' => ['action' => $action], 'post' => $post, 'files' => [], 'user_id' => $uid,
        'sid' => 'dmsreg' . $uid . strtolower($RUN), 'csrf_session' => $TOKENS[$uid], 'csrf_header' => $TOKENS[$uid],
        'last_seen' => time(), 'session_dir' => "$TMP/sess", 'meta_file' => $meta, 'error_log' => "$TMP/php-errors.log", 'app_root' => $ROOT,
    ];
    $p = proc_open([PHP_BINARY, "$ROOT/dms/tests/call.php"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT, $ENV);
    fwrite($pipes[0], json_encode($req));
    fclose($pipes[0]);
    return ['p' => $p, 'pipes' => $pipes, 'meta' => $meta];
}
function api_wait(array $h): array
{
    $body = stream_get_contents($h['pipes'][1]);
    $err = stream_get_contents($h['pipes'][2]);
    fclose($h['pipes'][1]); fclose($h['pipes'][2]);
    proc_close($h['p']);
    $m = is_file($h['meta']) ? json_decode((string) file_get_contents($h['meta']), true) : null;
    @unlink($h['meta']);
    return ['status' => (int) ($m['status'] ?? 0), 'body' => (string) $body, 'json' => json_decode((string) $body, true), 'stderr' => $err];
}
/** Waits until the child request is blocked in the restore's SELECT ... FOR UPDATE on the row the test holds. */
function wait_for_lock_wait(float $max = 10.0, string $like = 'SELECT deleted_at FROM dms_%FOR UPDATE'): bool
{
    $mon = new mysqli('localhost', 'root', '', 'sjvn');
    $end = microtime(true) + $max;
    try {
        while (microtime(true) < $end) {
            // the child is blocked in its locking read (MariaDB shows this in the process list, not always in INNODB_TRX)
            $r = $mon->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND IN ('Execute','Query')
                              AND INFO LIKE '" . $mon->real_escape_string($like) . "'")->fetch_row();
            if ((int) $r[0] > 0) return true;
            usleep(50000);
        }
        return false;
    } finally { $mon->close(); }
}
function admin($user, string $action, array $get = [], ?array $data = null): array { return api($user, $action, $get, $data, [], ['api' => 'admin']); }
function upload($user, string $folderId, string $name, string $content, array $extra = []): array
{
    global $TMP;
    $path = "$TMP/files/" . bin2hex(random_bytes(8));
    file_put_contents($path, $content);
    return post($user, 'upload', $extra + ['folder_id' => $folderId],
                ['file' => ['name' => $name, 'type' => 'application/pdf', 'tmp_name' => $path, 'error' => 0, 'size' => strlen($content)]]);
}
function pdf(string $marker): string { return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% $marker\n%%EOF\n"; }

$FAILS = 0; $PASSES = 0;
function check(bool $cond, string $msg, $detail = null): bool
{
    global $FAILS, $PASSES;
    if ($cond) { $PASSES++; echo "PASS  $msg\n"; return true; }
    $FAILS++;
    if (is_array($detail) && isset($detail['status'], $detail['body'])) $detail = 'HTTP ' . $detail['status'] . ' ' . mb_substr($detail['body'], 0, 300);
    elseif ($detail !== null && !is_string($detail)) $detail = json_encode($detail);
    echo "FAIL  $msg" . ($detail ? "  [got: $detail]" : '') . "\n";
    return false;
}

$PCODE = "DMSR-$RUN";
$NOTIF0 = (int) q1('SELECT COALESCE(MAX(id),0) FROM dms_notifications');
function cleanup(): void
{
    global $TMP, $PCODE, $RUN, $NOTIF0, $db;
    try {
        $pid = q1('SELECT id FROM dms_projects WHERE code = ?', [$PCODE]);
        if ($pid) {
            foreach (array_column(q('SELECT id FROM dms_workspaces WHERE project_id = ?', [$pid])->fetch_all(), 0) as $ws) {
                q('DELETE FROM dms_documents WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_acl WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_folders WHERE workspace_id = ? ORDER BY depth DESC', [$ws]);
                q('DELETE FROM dms_break_glass WHERE workspace_id = ?', [$ws]);
                q('DELETE FROM dms_role_assignments WHERE workspace_id = ?', [$ws]);
                try { q('DELETE FROM dms_quota_reservations WHERE workspace_id = ?', [$ws]); } catch (Throwable $e) {}
                q('DELETE FROM dms_workspaces WHERE id = ?', [$ws]);
            }
            q('DELETE FROM dms_role_assignments WHERE project_id = ?', [$pid]);
            q('DELETE FROM dms_projects WHERE id = ?', [$pid]);
        }
        $uids = array_map('intval', array_column(q("SELECT id FROM users WHERE email LIKE ?", ["%.$RUN@dms-regress.local"])->fetch_all(), 0));
        if ($uids) {
            $in = implode(',', $uids);
            q("DELETE FROM dms_role_assignments WHERE user_id IN ($in)");
            q("DELETE FROM dms_break_glass WHERE requester_id IN ($in)");
            q("DELETE FROM users WHERE id IN ($in)");
        }
        q('DELETE FROM dms_notifications WHERE id > ? AND message LIKE ?', [$NOTIF0, "%$PCODE%"]);
        q('DELETE FROM dms_notifications WHERE id > ? AND message LIKE ?', [$NOTIF0, "%Regress $RUN%"]);
    } catch (Throwable $e) {
        echo "cleanup error: " . $e->getMessage() . "\n";
    }
    if (is_dir($TMP)) exec('rm -rf ' . escapeshellarg($TMP));
}

try {
    /* ── fixture ── */
    $mk = static function (string $k, string $role, array $extra = []) use (&$USERS, $RUN, $db): int {
        q('INSERT INTO users (name, employee_id, email, password, department, role) VALUES (?,?,?,?,?,?)',
          ["Regress $RUN $k", "DMSR$RUN" . $k, "$k.$RUN@dms-regress.local", password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'Test', $role]);
        $id = (int) $db->insert_id;
        foreach ($extra as $col => $v) q("UPDATE users SET $col = ? WHERE id = ?", [$v, $id]);
        return $USERS[$k] = $id;
    };
    $old = date('Y-m-d H:i:s', time() - 30 * 86400);
    $mk('sa1', 'admin', ['created_at' => $old]);
    $mk('sa2', 'admin', ['created_at' => $old]);
    $mk('pa', 'user'); $mk('da', 'user'); $mk('con', 'user'); $mk('view', 'user'); $mk('fresh', 'user'); $mk('fresh2', 'user');
    $mk('aud', 'user'); $mk('promoted', 'user');
    $mk('dummy', 'user', ['created_by' => $USERS['sa1']]);
    $mk('dummy2', 'user', ['role_changed_by' => $USERS['sa2']]);
    $mk('apprv', 'admin', ['created_by' => $USERS['sa1'], 'created_at' => $old]);

    $r = admin('sa1', 'create_project', [], ['code' => $PCODE, 'name' => "Regress $RUN", 'quota_gb' => '1']);
    if (!check($r['status'] === 200, 'fixture: create project', $r)) throw new RuntimeException('fixture');
    $P = $r['json']['id'];
    $r = admin('sa1', 'create_workspace', [], ['project_id' => $P, 'department' => 'Finance', 'quota_gb' => '0.25']);
    if (!check($r['status'] === 200, 'fixture: create workspace', $r)) throw new RuntimeException('fixture');
    $W = $r['json']['id'];
    $ROOTF = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL', [$W]);
    $assign = static function (string $k, string $role, ?string $ws) use ($USERS, $P): void {
        $scope = $P . ':' . ($ws ?? '-');
        q('INSERT INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key) VALUES (?,?,?,?,?)', [$USERS[$k], $role, $P, $ws, $scope]);
    };
    $assign('pa', 'project_admin', null);
    $assign('da', 'dept_admin', $W);
    $assign('con', 'contributor', $W);
    $assign('view', 'viewer', $W);
    $assign('promoted', 'dept_admin', $W);
    q("INSERT INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key) VALUES (?, 'auditor', NULL, NULL, '-:-')", [$USERS['aud']]);
    $email = static fn(string $k): string => "$k.$RUN@dms-regress.local";
    $notifs = static fn(string $k, string $like): int => (int) q1('SELECT COUNT(*) FROM dms_notifications WHERE user_id = ? AND id > ? AND message LIKE ?', [$USERS[$k], $NOTIF0, $like]);

    /* ── 1. Super Admin cannot grant content roles to a controlled account ── */
    $r = post('sa1', 'member_add', ['workspace_id' => $W, 'role' => 'dept_admin', 'who' => $email('dummy')]);
    check($r['status'] === 404, '1a super admin member_add dept_admin (no Project Admin role) refused with 404', $r);
    $r = post('sa1', 'member_add', ['workspace_id' => $W, 'role' => 'viewer', 'who' => $email('fresh')]);
    check($r['status'] === 404, '1b super admin member_add viewer refused with 404', $r);
    $r = admin('sa1', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['dummy'], 'workspace_id' => $W]);
    check($r['status'] === 403, '1c super admin assign_role dept_admin without a Project Admin assignment refused', $r);
    $r = admin('sa1', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['fresh'], 'workspace_id' => $W]);
    check($r['status'] === 403, '1d super admin assign_role dept_admin to an unrelated user also refused', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_role_assignments WHERE workspace_id = ? AND user_id IN (?, ?)", [$W, $USERS['dummy'], $USERS['fresh']]) === 0, '1e no role rows were written');
    $r = admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['dummy'], 'project_id' => $P]);
    check($r['status'] === 403, '1f super admin assign_role project_admin to an account he created refused', $r);
    $r = admin('sa2', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['dummy2'], 'project_id' => $P]);
    check($r['status'] === 403, '1g super admin assign_role project_admin to an account whose role he changed refused', $r);
    $r = admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['sa2'], 'project_id' => $P]);
    check($r['status'] === 403, '1h project_admin cannot be given to an IT Super Admin', $r);
    $r = admin('sa2', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['fresh'], 'project_id' => $P]);
    check($r['status'] === 200, '1i super admin assign_role project_admin to an independent user works', $r);
    check($notifs('pa', '%IT Super Admin%') >= 1, '1j existing Project Admin is told about the Super Admin grant');
    check($notifs('da', '%IT Super Admin%') >= 1, '1k Dept Admin is told about the Super Admin grant');
    // a Super Admin with a real (legacy) Project Admin assignment may appoint a Dept Admin, and staff are told
    $assign('sa2', 'project_admin', null);
    $before = $notifs('da', '%IT Super Admin%');
    $r = admin('sa2', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['fresh2'], 'workspace_id' => $W]);
    check($r['status'] === 200, '1l super admin holding project_admin appoints a Dept Admin', $r);
    check($notifs('da', '%IT Super Admin%') > $before, '1m Dept Admin told about that grant');
    $r = admin('sa2', 'assign_role', [], ['role' => 'dept_admin', 'user_id' => (string) $USERS['dummy2'], 'workspace_id' => $W]);
    check($r['status'] === 403, '1n ...but not to an account whose role he changed', $r);
    q("DELETE FROM dms_role_assignments WHERE user_id = ? AND role = 'project_admin'", [$USERS['sa2']]);
    // a Project Admin still adds members (dummy was created by sa1, not by pa)
    $r = post('pa', 'member_add', ['workspace_id' => $W, 'role' => 'viewer', 'who' => $email('dummy')]);
    check($r['status'] === 200, '1o project admin member_add still works', $r);
    q('DELETE FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ?', [$USERS['dummy'], $W]);
    // break-glass: approver created by the requester is not independent
    $r = admin('sa1', 'bg_request', [], ['workspace_id' => $W, 'reason' => "Regress $RUN: vigilance case needs the budget file for the inquiry."]);
    check($r['status'] === 200, '1p bg_request', $r);
    $bg = $r['json']['id'] ?? '';
    $r = admin('apprv', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']);
    check($r['status'] === 403, '1q approver created by the requester cannot approve', $r);
    check(q1('SELECT status FROM dms_break_glass WHERE id = ?', [$bg]) === 'pending', '1r request still pending');
    $r = admin('sa2', 'bg_decide', [], ['id' => $bg, 'decision' => 'approve']);
    check($r['status'] === 200, '1s an independent long-standing admin approves', $r);
    q("UPDATE dms_break_glass SET expires_at = NOW() WHERE id = ?", [$bg]);

    /* ── 2. promoted to admin: no workspace role survives ── */
    $r = api('promoted', 'list', ['folder_id' => $ROOTF]);
    check($r['status'] === 200, '2a control: dept admin lists the root before promotion', $r);
    q("UPDATE users SET role = 'admin' WHERE id = ?", [$USERS['promoted']]);
    $r = api('promoted', 'list', ['folder_id' => $ROOTF]);
    check($r['status'] === 404, '2b after promotion the stale dept_admin row gives no folder access', $r);
    $r = api('promoted', 'acl', ['folder_id' => $ROOTF]);
    check($r['status'] === 404, '2c ...and no ACL management', $r);
    $r = api('promoted', 'recycle', ['workspace_id' => $W]);
    check($r['status'] === 404, '2d ...and no recycle bin', $r);
    $r = api('promoted', 'workspaces');
    $ids = array_column($r['json']['workspaces'] ?? [], 'id');
    check($r['status'] === 200 && !in_array($W, $ids, true), '2e workspace not in the browse list', $r);

    /* ── 3. role-principal ACL entries and set_inherit ── */
    $FC = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id = ? ORDER BY name LIMIT 1', [$W, $ROOTF]);
    $FO = (string) q1('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id = ? ORDER BY name DESC LIMIT 1', [$W, $ROOTF]);
    $r = post('da', 'acl_set', ['folder_id' => $FC, 'principal_type' => 'user', 'principal' => (string) $USERS['view'], 'effect' => 'allow', 'perms' => ['VIEW', 'MANAGE_PERMISSIONS']]);
    check($r['status'] === 200, '3a dept admin delegates MANAGE_PERMISSIONS to the viewer', $r);
    $r = post('view', 'acl_set', ['folder_id' => $FC, 'principal_type' => 'role', 'principal' => 'viewer', 'effect' => 'allow', 'perms' => ['UPLOAD', 'DELETE', 'MOVE']]);
    check($r['status'] === 403, '3b viewer with MANAGE_PERMISSIONS cannot add a role:viewer allow entry', $r);
    $r = post('view', 'acl_set', ['folder_id' => $FC, 'principal_type' => 'role', 'principal' => 'contributor', 'effect' => 'deny', 'perms' => ['VIEW']]);
    check($r['status'] === 403, '3c ...nor any role entry', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_acl WHERE folder_id = ? AND principal_type = 'role'", [$FC]) === 0, '3d no role entry written');
    $r = post('da', 'acl_set', ['folder_id' => $FC, 'principal_type' => 'role', 'principal' => 'viewer', 'effect' => 'deny', 'perms' => ['DOWNLOAD']]);
    check($r['status'] === 200, '3e dept admin sets deny role:viewer DOWNLOAD', $r);
    $denyId = (int) q1("SELECT id FROM dms_acl WHERE folder_id = ? AND principal_type = 'role' AND principal = 'viewer'", [$FC]);
    $r = post('view', 'acl_remove', ['folder_id' => $FC, 'id' => (string) $denyId]);
    check($r['status'] === 403, '3f viewer cannot remove the role deny that applies to them', $r);
    check((int) q1('SELECT COUNT(*) FROM dms_acl WHERE id = ?', [$denyId]) === 1, '3g deny entry still there');
    $selfId = (int) q1("SELECT id FROM dms_acl WHERE folder_id = ? AND principal_type = 'user' AND principal = ?", [$FC, (string) $USERS['view']]);
    $r = post('view', 'acl_remove', ['folder_id' => $FC, 'id' => (string) $selfId]);
    check($r['status'] === 403, '3h viewer cannot remove their own user entry', $r);
    // an entry of another folder cannot be addressed through this folder
    q("INSERT INTO dms_acl (folder_id, workspace_id, principal_type, principal, perms, effect) VALUES (?, ?, 'role', 'contributor', 4, 'deny')", [$FO, $W]);
    $otherId = (int) $db->insert_id;
    $r = post('view', 'acl_remove', ['folder_id' => $FC, 'id' => (string) $otherId]);
    check($r['status'] === 200 && ($r['json']['ok'] ?? null) === false, '3i acl_remove is scoped to the folder', $r);
    check((int) q1('SELECT COUNT(*) FROM dms_acl WHERE id = ?', [$otherId]) === 1, '3j other folder entry untouched');
    $r = post('view', 'set_inherit', ['id' => $FC, 'inherit' => '0']);
    check($r['status'] === 403, '3k viewer cannot change inheritance', $r);
    check((int) q1('SELECT inherit_perms FROM dms_folders WHERE id = ?', [$FC]) === 1, '3l inheritance unchanged');
    $r = post('da', 'set_inherit', ['id' => $FC, 'inherit' => '1']);
    check($r['status'] === 200, '3m dept admin may change inheritance', $r);
    $r = post('da', 'acl_remove', ['folder_id' => $FC, 'id' => (string) $denyId]);
    check($r['status'] === 200 && ($r['json']['ok'] ?? null) === true, '3n dept admin removes the role entry', $r);

    /* ── 5. sha256 and duplicate_of ── */
    $secret = pdf("restricted $RUN " . bin2hex(random_bytes(8)));
    $r = upload('con', $ROOTF, "Restricted-$RUN.pdf", $secret, ['classification' => 'restricted']);
    check($r['status'] === 200, '5a contributor uploads a restricted file', $r);
    $RD = $r['json']['document_id'] ?? '';
    $r = api('view', 'doc', ['id' => $RD]);
    $v0 = $r['json']['versions'][0] ?? [];
    check($r['status'] === 200 && !array_key_exists('sha256', $v0), '5b viewer gets no sha256 for a restricted document', $r);
    $r = api('da', 'doc', ['id' => $RD]);
    check(isset($r['json']['versions'][0]['sha256']) && strlen($r['json']['versions'][0]['sha256']) === 64, '5c dept admin still sees sha256', $r);
    $r = upload('con', $ROOTF, "Guess-$RUN.pdf", $secret);
    check($r['status'] === 200 && is_array($r['json']) && array_key_exists('duplicate_of', $r['json']) && $r['json']['duplicate_of'] === null, '5d uploading a copy of the restricted file reveals no duplicate', $r);
    $open = pdf("internal $RUN " . bin2hex(random_bytes(8)));
    $r = upload('con', $ROOTF, "Internal-$RUN.pdf", $open);
    $ID = $r['json']['document_id'] ?? '';
    $r = upload('con', $ROOTF, "Internal-copy-$RUN.pdf", $open);
    check(($r['json']['duplicate_of']['id'] ?? null) === $ID, '5e duplicate hint still works for a downloadable document', $r);

    /* ── 7. audit times ── */
    $r = admin('aud', 'audit', ['object_id' => $RD]);
    $row = $r['json']['rows'][0] ?? null;
    check($r['status'] === 200 && $row && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', (string) $row['ts']), '7a audit ts is ISO-8601 UTC with Z', $r);
    if ($row) {
        $utc = new DateTimeImmutable((string) $row['ts']);
        $istDay = $utc->setTimezone(new DateTimeZone('Asia/Kolkata'));
        $D = $istDay->format('Y-m-d');
        $prev = $istDay->modify('-1 day')->format('Y-m-d');
        $next = $istDay->modify('+1 day')->format('Y-m-d');
        $has = static function (array $f) use ($RD): bool {
            $r = admin('aud', 'audit', ['object_id' => $RD] + $f);
            return in_array($RD, array_column($r['json']['rows'] ?? [], 'object_id'), true);
        };
        check($has(['from' => $D, 'to' => $D]), "7b row found when filtering on its IST day $D");
        check(!$has(['to' => $prev]), '7c row not found with to = previous IST day');
        check(!$has(['from' => $next]), '7d row not found with from = next IST day');
        // the boundary itself: the IST day starts at 18:30 UTC the day before
        $startUtc = (new DateTimeImmutable($D . ' 00:00:00', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('H:i');
        check($startUtc === '18:30', '7e IST day start is 18:30 UTC', $startUtc);
    }
    $r = admin('aud', 'audit_export', ['object_id' => $RD]);
    $first = strtok($r['body'], "\n");
    check($r['status'] === 200 && str_starts_with((string) $first, 'id,ts_utc,'), '7f CSV header has ts_utc', $first);
    $r = api('da', 'doc_history', ['id' => $RD]);
    check(preg_match('/Z$/', (string) ($r['json']['events'][0]['ts'] ?? '')) === 1, '7g doc_history ts is UTC with Z', $r);

    /* ── V1. account lineage: no grants through a second admin set up by the same person ── */
    $mk('xadm', 'admin', ['created_by' => $USERS['sa1'], 'created_at' => $old]);
    $mk('ypa', 'user', ['created_by' => $USERS['sa1']]);
    $mk('zda', 'user', ['created_by' => $USERS['sa1']]);
    $mk('chainu', 'user', ['created_by' => $USERS['xadm']]);
    $mk('newadm', 'admin');
    $mk('sa3', 'admin', ['created_at' => $old]);
    $mk('indep', 'user');
    $r = admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['ypa'], 'project_id' => $P]);
    check($r['status'] === 403, 'V1a sa1 cannot make his own account ypa a Project Admin', $r);
    $r = admin('xadm', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['ypa'], 'project_id' => $P]);
    check($r['status'] === 403, 'V1b ...nor through xadm, a second admin sa1 created', $r);
    check(str_contains((string) ($r['json']['error'] ?? ''), 'same administrator as yours') && str_contains((string) ($r['json']['error'] ?? ''), 'independent Super Admin'),
          'V1b2 the shared-lineage refusal says why and what to do', $r);
    $r = admin('sa1', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['chainu'], 'project_id' => $P]);
    check($r['status'] === 403, 'V1c sa1 cannot grant to an account created by an admin he created (chain)', $r);
    $r = admin('newadm', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['indep'], 'project_id' => $P]);
    check($r['status'] === 403, 'V1d an admin of under 7 days cannot grant project_admin', $r);
    check((int) q1("SELECT COUNT(*) FROM dms_role_assignments WHERE user_id IN (?,?,?) AND role = 'project_admin'", [$USERS['ypa'], $USERS['chainu'], $USERS['indep']]) === 0, 'V1e no project_admin rows written');
    $r = post('ypa', 'member_add', ['workspace_id' => $W, 'role' => 'dept_admin', 'who' => $email('zda')]);
    check($r['status'] === 404, 'V1f ypa (no Project Admin role) cannot appoint zda', $r);
    $r = admin('sa1', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $USERS['ypa']]);
    check($r['status'] === 403, 'V1g sa1 cannot make his own account an auditor', $r);
    $r = admin('xadm', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $USERS['zda']]);
    check($r['status'] === 403, 'V1h ...nor through xadm', $r);
    $r = admin('sa2', 'assign_role', [], ['role' => 'auditor', 'user_id' => (string) $USERS['indep']]);
    check($r['status'] === 200, 'V1i an independent admin can still appoint an auditor', $r);
    $r = admin('sa2', 'assign_role', [], ['role' => 'project_admin', 'user_id' => (string) $USERS['indep'], 'project_id' => $P]);
    check($r['status'] === 200, 'V1j an independent long-standing admin can still appoint a Project Admin', $r);

    /* ── V2. break-glass independence in both directions ── */
    $mk('dumadm', 'admin', ['created_by' => $USERS['sa1'], 'created_at' => $old]);
    $r = admin('dumadm', 'bg_request', [], ['workspace_id' => $W, 'reason' => "Regress $RUN: dummy request that must not be approved by its creator."]);
    check($r['status'] === 200, 'V2a admin created by sa1 makes a request', $r);
    $bg2 = $r['json']['id'] ?? '';
    $r = admin('sa1', 'bg_decide', [], ['id' => $bg2, 'decision' => 'approve']);
    check($r['status'] === 403, 'V2b sa1 cannot approve a request from an admin he created', $r);
    check(str_contains((string) ($r['json']['error'] ?? ''), 'You created or promoted the requester') && str_contains((string) ($r['json']['error'] ?? ''), 'different Super Admin'),
          'V2b2 the direct-lineage refusal says why and whom to ask', $r);
    $r = admin('xadm', 'bg_decide', [], ['id' => $bg2, 'decision' => 'approve']);
    check($r['status'] === 403, 'V2c a sibling admin (same creator) cannot approve it either', $r);
    check(str_contains((string) ($r['json']['error'] ?? ''), 'same administrator as yours') && str_contains((string) ($r['json']['error'] ?? ''), 'Ask a different Super Admin'),
          'V2c2 the refusal says why and whom to ask', $r);
    check(q1('SELECT status FROM dms_break_glass WHERE id = ?', [$bg2]) === 'pending', 'V2d request still pending');
    $r = api('dumadm', 'download', ['id' => $ID]);
    check($r['status'] === 404, 'V2e requester has no content access', $r);
    $r = admin('newadm', 'bg_request', [], ['workspace_id' => $W, 'reason' => "Regress $RUN: a brand-new admin account asks for content access."]);
    check($r['status'] === 403, 'V2f an admin of under 7 days cannot request break-glass', $r);
    $r = admin('sa3', 'bg_request', [], ['workspace_id' => $W, 'reason' => "Regress $RUN: an independent admin asks, then gets re-promoted."]);
    $bg3 = $r['json']['id'] ?? '';
    q('UPDATE users SET role_changed_at = NOW() WHERE id = ?', [$USERS['sa3']]);
    $r = admin('sa2', 'bg_decide', [], ['id' => $bg3, 'decision' => 'approve']);
    check($r['status'] === 403, 'V2g a request from an admin of under 7 days cannot be approved', $r);
    q('UPDATE users SET role_changed_at = NULL WHERE id = ?', [$USERS['sa3']]);
    $r = admin('sa2', 'bg_decide', [], ['id' => $bg3, 'decision' => 'approve']);
    check($r['status'] === 200, 'V2h control: independent long-standing admins still work', $r);
    q('UPDATE dms_break_glass SET expires_at = NOW() WHERE id = ?', [$bg3]);

    /* ── V3. moves cannot lift a deny ── */
    $A = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "MvA-$RUN"])['json']['id'] ?? '';
    $F = post('da', 'mkdir', ['parent_id' => $A, 'name' => 'Sub'])['json']['id'] ?? '';
    $Plain1 = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Plain1-$RUN"])['json']['id'] ?? '';
    $Plain2 = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Plain2-$RUN"])['json']['id'] ?? '';
    $MD = upload('da', $F, "mv-$RUN.pdf", pdf("move $RUN"))['json']['document_id'] ?? '';
    $CD = upload('con', $F, "mvc-$RUN.pdf", pdf("movec $RUN"))['json']['document_id'] ?? '';
    $PD1 = upload('con', $Plain1, "plain-$RUN.pdf", pdf("plain $RUN"))['json']['document_id'] ?? '';
    check($A && $F && $Plain1 && $Plain2 && $MD && $CD && $PD1, 'V3a fixture folders and files');
    $r = post('da', 'acl_set', ['folder_id' => $A, 'principal_type' => 'role', 'principal' => 'viewer', 'effect' => 'deny', 'perms' => ['DOWNLOAD', 'PREVIEW']]);
    check($r['status'] === 200, 'V3b dept admin denies viewers DOWNLOAD|PREVIEW on A', $r);
    $r = post('da', 'acl_set', ['folder_id' => $ROOTF, 'principal_type' => 'user', 'principal' => (string) $USERS['view'], 'effect' => 'allow',
                               'perms' => ['VIEW', 'MOVE', 'UPLOAD', 'CREATE_FOLDER', 'MANAGE_PERMISSIONS']]);
    check($r['status'] === 200, 'V3c dept admin delegates move and permission rights to the viewer on the root', $r);
    check(api('view', 'download', ['id' => $MD])['status'] === 404, 'V3d control: viewer cannot download under A');
    $r = post('view', 'move_folder', ['id' => $F, 'target_id' => $ROOTF]);
    check($r['status'] === 403, 'V3e viewer cannot move A/Sub out from under the deny', $r);
    check(q1('SELECT parent_id FROM dms_folders WHERE id = ?', [$F]) === $A, 'V3f folder did not move');
    $r = post('view', 'move_doc', ['id' => $MD, 'target_id' => $ROOTF]);
    check($r['status'] === 403, 'V3g viewer cannot move the file out from under the deny', $r);
    check(api('view', 'download', ['id' => $MD])['status'] === 404, 'V3h viewer still cannot download');
    $r = post('con', 'move_doc', ['id' => $CD, 'target_id' => $Plain2]);
    check($r['status'] === 403, 'V3i contributor cannot move their own file out from under a deny that protects it from viewers', $r);
    $r = post('con', 'move_doc', ['id' => $PD1, 'target_id' => $Plain2]);
    check($r['status'] === 200, 'V3j control: contributor moves their own file between unrestricted folders', $r);
    $r = post('da', 'move_folder', ['id' => $F, 'target_id' => $Plain1]);
    check($r['status'] === 200, 'V3k dept admin may still move folders', $r);
    $r = post('da', 'move_doc', ['id' => $CD, 'target_id' => $ROOTF]);
    check($r['status'] === 200, 'V3l dept admin may still move files anywhere', $r);

    /* ── V4. quarantined file: the Dept Admin keeps the hash ── */
    q("UPDATE dms_documents SET status = 'quarantined' WHERE id = ?", [$MD]);
    $r = api('da', 'doc', ['id' => $MD]);
    check(isset($r['json']['versions'][0]['sha256']) && strlen($r['json']['versions'][0]['sha256']) === 64, 'V4a dept admin sees sha256 of a quarantined file', $r);
    $r = api('con', 'doc', ['id' => $MD]);
    check($r['status'] === 200 && !array_key_exists('sha256', $r['json']['versions'][0] ?? []), 'V4b contributor does not (cannot download it)', $r);
    q("UPDATE dms_documents SET status = 'available' WHERE id = ?", [$MD]);

    /* ── purge through the repository contract ── */
    $r = post('da', 'purge', ['type' => 'document', 'id' => $ID]);
    check($r['status'] === 409, 'P1 purging a live document is refused', $r);
    post('da', 'delete_doc', ['id' => $ID]);
    $r = post('da', 'purge', ['type' => 'document', 'id' => $ID]);
    check($r['status'] === 200 && q1('SELECT COUNT(*) FROM dms_documents WHERE id = ?', [$ID]) === 0, 'P2 document purged from the bin', $r);
    $r = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Purge-$RUN"]);
    $PF = $r['json']['id'] ?? '';
    $r = upload('da', $PF, "inpurge-$RUN.pdf", pdf("purge $RUN"));
    $PD = $r['json']['document_id'] ?? '';
    post('da', 'delete_folder', ['id' => $PF]);
    $r = post('da', 'purge', ['type' => 'folder', 'id' => $PF]);
    check($r['status'] === 200 && (int) q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$PF]) === 0 && (int) q1('SELECT COUNT(*) FROM dms_documents WHERE id = ?', [$PD]) === 0,
          'P3 folder and its document purged', $r);
    $r = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Live-$RUN"]);
    $LF = $r['json']['id'] ?? '';
    $r = post('da', 'purge', ['type' => 'folder', 'id' => $LF]);
    check($r['status'] === 409 && (int) q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$LF]) === 1, 'P4 purging a live folder is refused', $r);
    $r = post('con', 'purge', ['type' => 'folder', 'id' => $LF]);
    check($r['status'] === 404, 'P5 contributor cannot purge', $r);
    /* ── R. restore that loses the race to a purge: 409, no success audit ── */
    $restoreAudits = static fn(string $id): int => (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'restore' AND object_id = ? AND result = 'success'", [$id]);
    $RDOC = upload('da', $ROOTF, "race-$RUN.pdf", pdf("race $RUN"))['json']['document_id'] ?? '';
    post('da', 'delete_doc', ['id' => $RDOC]);
    check($RDOC !== '' && q1('SELECT deleted_at IS NOT NULL FROM dms_documents WHERE id = ?', [$RDOC]) == 1, 'R1 race fixture: file in the bin');
    $db->begin_transaction();
    q('SELECT id FROM dms_documents WHERE id = ? FOR UPDATE', [$RDOC]);      // a "purge" holds the row
    $h = api_start('da', 'restore', ['type' => 'document', 'id' => $RDOC]);
    $waited = wait_for_lock_wait();
    q('DELETE FROM dms_documents WHERE id = ?', [$RDOC]);                      // ...and wins
    $db->commit();
    $r = api_wait($h);
    check($waited, 'R2 the restore waited on the row lock');
    check($r['status'] === 409 && str_contains((string) ($r['json']['error'] ?? ''), 'no longer in the recycle bin'), 'R3 document restore that lost to a purge answers 409', $r);
    check($restoreAudits($RDOC) === 0, 'R4 ...and writes no restore success audit row');

    $RFOL = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Race-$RUN"])['json']['id'] ?? '';
    post('da', 'delete_folder', ['id' => $RFOL]);
    $db->begin_transaction();
    q('SELECT id FROM dms_folders WHERE id = ? FOR UPDATE', [$RFOL]);
    $h = api_start('da', 'restore', ['type' => 'folder', 'id' => $RFOL]);
    $waited = wait_for_lock_wait();
    q('DELETE FROM dms_folders WHERE id = ?', [$RFOL]);
    $db->commit();
    $r = api_wait($h);
    check($waited && $r['status'] === 409 && $restoreAudits($RFOL) === 0, 'R5 folder restore that lost to a purge answers 409 with no success audit', $r);

    $RDOC2 = upload('da', $ROOTF, "race2-$RUN.pdf", pdf("race2 $RUN"))['json']['document_id'] ?? '';
    post('da', 'delete_doc', ['id' => $RDOC2]);
    $r = post('da', 'restore', ['type' => 'document', 'id' => $RDOC2]);
    check($r['status'] === 200 && q1('SELECT deleted_at FROM dms_documents WHERE id = ?', [$RDOC2]) === null && $restoreAudits($RDOC2) === 1,
          'R6 control: a normal restore works and is audited once', $r);
    $RFOL2 = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "Race2-$RUN"])['json']['id'] ?? '';
    post('da', 'delete_folder', ['id' => $RFOL2]);
    $r = post('da', 'restore', ['type' => 'folder', 'id' => $RFOL2]);
    check($r['status'] === 200 && q1('SELECT deleted_at FROM dms_folders WHERE id = ?', [$RFOL2]) === null && $restoreAudits($RFOL2) === 1,
          'R7 control: a normal folder restore works and is audited once', $r);
    $r = post('con', 'restore', ['type' => 'document', 'id' => $RDOC]);
    check($r['status'] === 404, 'R8 restoring a purged file answers 404', $r);

    /* ── Q. purge that loses the race to another purge: 409, no second success audit ── */
    $purgeAudits = static fn(string $id): int => (int) q1("SELECT COUNT(*) FROM dms_audit_log WHERE action = 'purge' AND object_id = ? AND result = 'success'", [$id]);
    $QDOC = upload('da', $ROOTF, "qrace-$RUN.pdf", pdf("qrace $RUN"))['json']['document_id'] ?? '';
    post('da', 'delete_doc', ['id' => $QDOC]);
    $db->begin_transaction();
    q('SELECT id FROM dms_documents WHERE id = ? FOR UPDATE', [$QDOC]);      // the other purge holds the row
    $h = api_start('da', 'purge', ['type' => 'document', 'id' => $QDOC]);
    $waited = wait_for_lock_wait(10.0, 'SELECT workspace_id, folder_id%FROM dms_documents%FOR UPDATE');
    q('DELETE FROM dms_documents WHERE id = ?', [$QDOC]);                      // ...and wins
    $db->commit();
    $r = api_wait($h);
    check($QDOC !== '' && $waited, 'Q1 the document purge waited on the row lock');
    check($r['status'] === 409 && str_contains((string) ($r['json']['error'] ?? ''), 'already been deleted for good') && $purgeAudits($QDOC) === 0,
          'Q2 document purge that lost to another purge answers 409 with no success audit', $r);

    $QFOL = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "QRace-$RUN"])['json']['id'] ?? '';
    post('da', 'delete_folder', ['id' => $QFOL]);
    $db->begin_transaction();
    q('SELECT id FROM dms_folders WHERE id = ? FOR UPDATE', [$QFOL]);
    $h = api_start('da', 'purge', ['type' => 'folder', 'id' => $QFOL]);
    $waited = wait_for_lock_wait(10.0, 'SELECT workspace_id, path, deleted_at%FOR UPDATE');
    q('DELETE FROM dms_folders WHERE id = ?', [$QFOL]);
    $db->commit();
    $r = api_wait($h);
    check($QFOL !== '' && $waited, 'Q3 the folder purge waited on the row lock');
    check($r['status'] === 409 && $purgeAudits($QFOL) === 0, 'Q4 folder purge that lost to another purge answers 409 with no success audit', $r);

    $QFOL2 = post('da', 'mkdir', ['parent_id' => $ROOTF, 'name' => "QEmpty-$RUN"])['json']['id'] ?? '';
    post('da', 'delete_folder', ['id' => $QFOL2]);
    $r = post('da', 'purge', ['type' => 'folder', 'id' => $QFOL2]);
    check($r['status'] === 200 && (int) q1('SELECT COUNT(*) FROM dms_folders WHERE id = ?', [$QFOL2]) === 0 && $purgeAudits($QFOL2) === 1,
          'Q5 control: purging an empty folder from the bin works and is audited once', $r);

    $err = is_file("$TMP/php-errors.log") ? trim((string) file_get_contents("$TMP/php-errors.log")) : '';
    check($err === '', 'no PHP errors logged by the API', mb_substr($err, 0, 500));
} catch (Throwable $e) {
    $FAILS++;
    echo 'FAIL  crashed: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    cleanup();
}
echo "\n$PASSES passed, $FAILS failed.\n";
exit($FAILS ? 1 : 0);

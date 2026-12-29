<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Regression tests for the portal fixes (CLI only):
 *   - load.php needs a signed-in admin and never loads the TOTP secret
 *   - login.php: OTP attempt limit + 15-minute lock, password re-entry after a wrong code, no code replay,
 *     lock state not shown for wrong passwords, same rules in the first-time setup path
 *   - logout.php: only a POST with the CSRF token signs out; GET shows a confirmation form
 *   - header.php / dashboards / DMS pages: sign out is a POST form carrying _csrf
 *   - update.php: role_changed_by, workspace roles and user ACLs removed on promotion to admin, own role locked
 *   - save_user.php: created_by
 *   - update.php keeps the user's ACL deny entries on promotion (only allow entries are removed)
 *   - login.php: array-valued POST fields are refused without PHP warnings
 *   - admin_dashboard.php: only an admin (read from the users table) sees it
 *   - sign-out buttons carry data-signout (so DMS JS can leave them alone)
 *   php dms/tests/regress_portal.php
 * Each portal page runs in a child PHP process (this same file with --page), like dms/tests/call.php does for the API.
 * Fixture users are @regress-portal.invalid with a random prefix; they are removed at the end. Audit rows stay.
 */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$ROOT = dirname(__DIR__, 2);

/* ── child mode: run one portal page with a given session and request ─────────────────────────── */
if (($argv[1] ?? '') === '--page') {
    $req = json_decode((string) stream_get_contents(STDIN), true);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', (string) $req['error_log']);
    ini_set('session.save_path', (string) $req['session_dir']);
    ini_set('session.use_strict_mode', '0');
    ini_set('session.cache_limiter', '');
    ob_start();
    session_id((string) $req['sid']);
    session_start();
    $_SESSION = is_array($req['session'] ?? null) ? $req['session'] : [];
    $_SERVER['REQUEST_METHOD'] = (string) ($req['method'] ?? 'GET');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'portal-regress';
    $_SERVER['SCRIPT_NAME'] = '/' . $req['page'];
    $_SERVER['SCRIPT_FILENAME'] = $ROOT . '/' . $req['page'];
    $_GET = $req['get'] ?? [];
    $_POST = $req['post'] ?? [];
    $_REQUEST = array_merge($_GET, $_POST);
    $meta = (string) $req['meta_file'];
    register_shutdown_function(static function () use ($meta) {
        $code = http_response_code();
        file_put_contents($meta, json_encode(['status' => $code === false ? 200 : $code,
            'session' => session_status() === PHP_SESSION_ACTIVE ? $_SESSION : []]));
    });
    chdir($ROOT);
    require $ROOT . '/' . $req['page'];
    exit;
}

/* ── parent ──────────────────────────────────────────────────────────────────────────────────── */
require_once $ROOT . '/totp.php';
$TMP = sys_get_temp_dir() . '/portal-regress-' . bin2hex(random_bytes(4));
mkdir("$TMP/sess", 0700, true);
mkdir("$TMP/meta", 0700, true);
$PFX = 'rp' . bin2hex(random_bytes(3));
$db = new mysqli('localhost', 'root', '', 'sjvn');
$db->set_charset('utf8mb4');
$fails = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  [$detail]") . "\n";
}
function row(string $sql, array $args = []): ?array
{
    global $db;
    $st = $db->prepare($sql);
    if ($args) $st->bind_param(str_repeat('s', count($args)), ...array_map('strval', $args));
    $st->execute();
    $r = $st->get_result();
    return $r ? ($r->fetch_assoc() ?: null) : null;
}
function exec_sql(string $sql, array $args = []): int
{
    global $db;
    $st = $db->prepare($sql);
    if ($args) $st->bind_param(str_repeat('s', count($args)), ...array_map(static fn($a) => $a === null ? null : (string) $a, $args));
    $st->execute();
    return $st->affected_rows;
}
/** Runs a portal page. Returns status, body and the session after the request. */
function page(string $page, array $session, string $method = 'GET', array $post = [], array $get = [], string $sendmail = '/usr/bin/true'): array
{
    global $ROOT, $TMP;
    $meta = "$TMP/meta/" . bin2hex(random_bytes(6)) . '.json';
    $req = ['page' => $page, 'session' => $session, 'method' => $method, 'post' => $post, 'get' => $get,
            'sid' => $sid = 'rp' . bin2hex(random_bytes(8)), 'session_dir' => "$TMP/sess", 'meta_file' => $meta,
            'error_log' => "$TMP/php-errors.log"];
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=' . $sendmail, __FILE__, '--page'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    file_put_contents("$TMP/page.pid", (string) proc_get_status($p)['pid']);   // for a $sendmail that stops the page half-way
    fwrite($pipes[0], json_encode($req));
    fclose($pipes[0]);
    $body = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    $m = is_file($meta) ? json_decode((string) file_get_contents($meta), true) : null;
    @unlink($meta);
    return ['status' => (int) ($m['status'] ?? 0), 'body' => $body, 'session' => $m['session'] ?? [], 'stderr' => $err,
            'saved_session' => (string) @file_get_contents("$TMP/sess/sess_$sid")];
}
function mkuser(string $key, string $role, ?string $secret, string $pw): int
{
    global $PFX;
    exec_sql("INSERT INTO users (name, employee_id, phone, email, password, department, role, totp_secret, role_changed_at)
              VALUES (?,?,?,?,?,?,?,?, NOW() - INTERVAL 30 DAY)",
        ["Regress $key", strtoupper("$PFX-$key"), '0000000000', "$PFX.$key@regress-portal.invalid",
         password_hash($pw, PASSWORD_DEFAULT), 'HR', $role, $secret]);
    return (int) $GLOBALS['db']->insert_id;
}
function u(int $id): array { return row('SELECT * FROM users WHERE id = ?', [$id]); }
function login_post(string $email, string $pw, array $session = []): array
{
    return page('login.php', $session, 'POST', ['login' => '1', 'email' => $email, 'password' => $pw]);
}
$step = static fn() => intdiv(time(), 30);
// stay clear of a 30-second boundary so "current code" means the same step in parent and child
if (time() % 30 > 24) { sleep(31 - time() % 30); }

$PW = 'Regress-' . bin2hex(random_bytes(6));
$SEC = TOTP::generateSecret();
$ids = [];
try {
    $ids['admin'] = $A = mkuser('admin', 'admin', TOTP::generateSecret(), $PW);
    $ids['user']  = $U = mkuser('user', 'user', $SEC, $PW);
    $ids['lock']  = $L = mkuser('lock', 'user', TOTP::generateSecret(), $PW);
    $ids['new']   = $N = mkuser('new', 'user', null, $PW);
    $ids['tgt']   = $T = mkuser('tgt', 'user', null, $PW);
    $emailU = "$PFX.user@regress-portal.invalid";
    $adminSess = ['user_id' => $A, 'role' => 'admin', 'email' => "$PFX.admin@regress-portal.invalid", 'department' => 'HR',
                  'dms_csrf' => str_repeat('a', 64), 'dms_last_seen' => time()];
    $userSess = ['user_id' => $U, 'role' => 'user', 'email' => $emailU, 'department' => 'HR',
                 'dms_csrf' => str_repeat('b', 64), 'dms_last_seen' => time()];

    /* ── (4) load.php ── */
    $r = page('load.php', []);
    check('load.php refuses an anonymous request', $r['status'] === 403 && !str_contains($r['body'], $PFX), "status {$r['status']}");
    $r = page('load.php', $userSess);
    check('load.php refuses a signed-in plain user', $r['status'] === 403 && !str_contains($r['body'], $PFX), "status {$r['status']}");
    $r = page('load.php', $adminSess);
    check('load.php lists users for an admin', $r['status'] === 200 && str_contains($r['body'], $emailU), "status {$r['status']}");
    check('load.php never prints a TOTP secret', !str_contains($r['body'], $SEC));
    check('load.php shows 2FA on/off', str_contains($r['body'], 'tfa--on') && str_contains($r['body'], 'tfa--off'));
    $src = (string) file_get_contents("$ROOT/load.php");
    $sel = preg_match('/SELECT(.*?)FROM users/is', $src, $mm) ? $mm[1] : '*';
    check('load.php selects no secret or password column', !str_contains($sel, '*') && !preg_match('/\bpassword\b/', $sel)
        && !preg_match('/totp_secret\s*,|totp_secret\s*$/', $sel));

    /* ── (6) login.php ── */
    $r = login_post("$PFX.nobody@regress-portal.invalid", $PW);
    check('unknown email: generic error', str_contains($r['body'], 'Invalid Email or Password') && empty($r['session']['2fa_pending_id']));

    $r = login_post($emailU, $PW);
    check('correct password: code step pending', (int) ($r['session']['2fa_pending_id'] ?? 0) === $U);
    $pend = $r['session'];
    $bad = TOTP::getCode($SEC, 0) === '000000' ? '111111' : '000000';
    $r = page('login.php', $pend, 'POST', ['verify_otp' => '1', 'otp_code' => $bad]);
    check('wrong code: refused, pending cleared (password needed again)',
        empty($r['session']['user_id']) && empty($r['session']['2fa_pending_id']) && str_contains($r['body'], 'Sign in again'));
    check('wrong code: failure counted', (int) u($U)['otp_failures'] === 1);

    $r = login_post($emailU, $PW);
    $code0 = TOTP::getCode($SEC, 0);
    $r = page('login.php', $r['session'], 'POST', ['verify_otp' => '1', 'otp_code' => $code0]);
    $row = u($U);
    check('right code: signed in', (int) ($r['session']['user_id'] ?? 0) === $U && ($r['session']['role'] ?? '') === 'user');
    check('right code: counters reset and step stored', (int) $row['otp_failures'] === 0 && $row['otp_locked_until'] === null
        && (int) $row['otp_last_step'] >= $step() - 1);

    $r = login_post($emailU, $PW);
    $r = page('login.php', $r['session'], 'POST', ['verify_otp' => '1', 'otp_code' => $code0]);
    check('replay of a used code is refused', empty($r['session']['user_id']) && empty($r['session']['2fa_pending_id']));

    $r = login_post($emailU, $PW);
    $r = page('login.php', $r['session'], 'POST', ['verify_otp' => '1', 'otp_code' => TOTP::getCode($SEC, 1)]);
    check('a newer code (next step) is accepted', (int) ($r['session']['user_id'] ?? 0) === $U);
    $r = login_post($emailU, $PW);
    $r = page('login.php', $r['session'], 'POST', ['verify_otp' => '1', 'otp_code' => TOTP::getCode($SEC, 0)]);
    check('an older code than the last accepted one is refused', empty($r['session']['user_id']));
    exec_sql('UPDATE users SET otp_failures = 0 WHERE id = ?', [$U]);

    $old = $pend;
    $old['2fa_pending_at'] = time() - 3600;
    $old['2fa_pending_id'] = $U;
    $r = page('login.php', $old, 'POST', ['verify_otp' => '1', 'otp_code' => '123456']);
    check('an expired code step is refused', empty($r['session']['user_id']) && str_contains($r['body'], 'expired'));

    // lockout
    $emailL = "$PFX.lock@regress-portal.invalid";
    for ($i = 1; $i <= 5; $i++) {
        $r = login_post($emailL, $PW);
        $r = page('login.php', $r['session'], 'POST', ['verify_otp' => '1', 'otp_code' => '00000' . ($i % 10)]);
    }
    $lk = row('SELECT otp_locked_until AS t, (otp_locked_until > NOW() + INTERVAL 13 MINUTE AND otp_locked_until <= NOW() + INTERVAL 16 MINUTE) AS ok
               FROM users WHERE id = ?', [$L]);
    check('5 wrong codes lock the account for about 15 minutes', (int) $lk['ok'] === 1, (string) $lk['t']);
    check('lock message shown, with no detail on the factor', str_contains($r['body'], 'paused after too many attempts'));
    $a = row("SELECT COUNT(*) AS n FROM dms_audit_log WHERE action = 'login_otp_locked' AND object_id = ?", [(string) $L]);
    check('lockout is audited', (int) ($a['n'] ?? 0) >= 1);
    $r = login_post($emailL, 'wrong-' . $PW);
    check('locked account + wrong password: same answer as any wrong password',
        str_contains($r['body'], 'Invalid Email or Password') && !str_contains($r['body'], 'paused'));
    $r = login_post($emailL, $PW);
    check('locked account + right password: no code step, lock message', empty($r['session']['2fa_pending_id'])
        && str_contains($r['body'], 'paused after too many attempts'));
    $secL = u($L)['totp_secret'];
    $forged = ['2fa_pending_id' => $L, '2fa_pending_at' => time(), '2fa_pending_role' => 'user',
               '2fa_pending_dept' => 'HR', '2fa_pending_email' => $emailL];
    $r = page('login.php', $forged, 'POST', ['verify_otp' => '1', 'otp_code' => TOTP::getCode($secL, 0)]);
    check('while locked even the right code is refused', empty($r['session']['user_id']));

    // first-time setup path
    $emailN = "$PFX.new@regress-portal.invalid";
    $r = login_post($emailN, $PW);
    $s1 = (string) ($r['session']['2fa_setup_secret'] ?? '');
    check('first sign-in shows the setup step', $s1 !== '' && (int) ($r['session']['2fa_setup_id'] ?? 0) === $N);
    $r = page('login.php', $r['session'], 'POST', ['confirm_setup' => '1', 'otp_code' => TOTP::getCode($s1, 0) === '000000' ? '111111' : '000000']);
    check('setup: wrong code clears the step and counts', empty($r['session']['2fa_setup_id']) && (int) u($N)['otp_failures'] === 1
        && (string) u($N)['totp_secret'] === '');
    $r = login_post($emailN, $PW, $r['session']);
    check('setup: same secret after signing in again', ($r['session']['2fa_setup_secret'] ?? '') === $s1);
    $r = page('login.php', $r['session'], 'POST', ['confirm_setup' => '1', 'otp_code' => TOTP::getCode($s1, 0)]);
    $row = u($N);
    check('setup: right code saves the secret and signs in', (int) ($r['session']['user_id'] ?? 0) === $N
        && $row['totp_secret'] === $s1 && $row['otp_last_step'] !== null && (int) $row['otp_failures'] === 0);
    $other = TOTP::generateSecret();
    $r = page('login.php', ['2fa_setup_id' => $U, '2fa_setup_email' => $emailU, '2fa_setup_secret' => $other,
        '2fa_setup_secret_for' => $U, '2fa_setup_at' => time()], 'POST', ['confirm_setup' => '1', 'otp_code' => TOTP::getCode($other, 0)]);
    check('setup never overwrites an enrolled secret', empty($r['session']['user_id']) && u($U)['totp_secret'] === $SEC);
    exec_sql('UPDATE users SET otp_failures = 0, otp_locked_until = NULL WHERE id IN (?, ?)', [$U, $N]);
    for ($i = 1; $i <= 5; $i++) {
        $r = page('login.php', ['2fa_setup_id' => $T, '2fa_setup_email' => "$PFX.tgt@regress-portal.invalid", '2fa_setup_secret' => $other,
            '2fa_setup_secret_for' => $T, '2fa_setup_at' => time()], 'POST', ['confirm_setup' => '1', 'otp_code' => '99999' . $i]);
    }
    check('setup path locks after 5 wrong codes too', u($T)['otp_locked_until'] !== null);
    exec_sql('UPDATE users SET otp_failures = 0, otp_locked_until = NULL WHERE id = ?', [$T]);

    /* ── (9) logout ── */
    $r = page('logout.php', $userSess);
    check('GET logout does not sign out', (int) ($r['session']['user_id'] ?? 0) === $U);
    check('GET logout shows a POST form with the token', preg_match('/<form class="signout-form" method="post" action="logout.php"/', $r['body'])
        && str_contains($r['body'], 'name="_csrf" value="' . $userSess['dms_csrf'] . '"'));
    $r = page('logout.php', $userSess, 'POST', []);
    check('POST logout without token is refused', $r['status'] === 403 && (int) ($r['session']['user_id'] ?? 0) === $U);
    $r = page('logout.php', $userSess, 'POST', ['_csrf' => str_repeat('c', 64)]);
    check('POST logout with a wrong token is refused', (int) ($r['session']['user_id'] ?? 0) === $U);
    $r = page('logout.php', $userSess, 'POST', ['_csrf' => $userSess['dms_csrf']]);
    check('POST logout with the token signs out', empty($r['session']['user_id']));
    $r = page('logout.php', []);
    check('logout when not signed in goes home', $r['status'] === 303 || $r['status'] === 302 || $r['status'] === 200);

    $noTok = $userSess;
    unset($noTok['dms_csrf']);
    $r = page('header.php', $noTok);
    check('header.php: sign out is a POST form with a token (token created if missing)',
        $r['status'] === 200 && !str_contains($r['body'], 'href="logout.php"')
        && preg_match('/name="_csrf" value="[0-9a-f]{64}"/', $r['body']) && !empty($r['session']['dms_csrf']));
    $leftover = [];
    foreach (glob("$ROOT/*.php") as $f) {
        if (preg_match('/href=["\']logout\.php|location\.href\s*=\s*["\']logout\.php/', (string) file_get_contents($f))) $leftover[] = basename($f);
    }
    check('no page links to logout.php with a GET', $leftover === [], implode(',', $leftover));

    /* ── (2) update.php / save_user.php ── */
    $scope = "regress:$PFX";
    exec_sql("INSERT INTO dms_role_assignments (user_id, role, scope_key, granted_by) VALUES (?, 'dept_admin', ?, ?), (?, 'viewer', ?, ?), (?, 'auditor', ?, ?)",
        [$T, $scope, $A, $T, $scope, $A, $T, $scope, $A]);
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    exec_sql("INSERT INTO dms_acl (folder_id, workspace_id, principal_type, principal, perms, effect, created_by) VALUES (?, ?, 'user', ?, 1, 'allow', ?), (?, ?, 'user', ?, 1, 'deny', ?)",
        ["$PFX-folder", "$PFX-ws", (string) $T, $A, "$PFX-folder", "$PFX-ws", (string) $T, $A]);
    exec_sql("INSERT INTO dms_documents (id, workspace_id, folder_id, name) VALUES (?, ?, ?, 'share.pdf')", ["$PFX-doc", "$PFX-ws", "$PFX-folder"]);
    exec_sql("INSERT INTO dms_shares (document_id, user_id, reason, shared_by, created_at, expires_at) VALUES (?, ?, 'regress', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 7 DAY)", ["$PFX-doc", $T, $A]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    $upd = fn(int $id, string $role, array $sess) => page('update.php', $sess, 'POST', ['id' => $id, 'name' => "Regress $id",
        'employee_id' => strtoupper("$PFX-$id"), 'phone' => '0000000000', 'email' => (string) u($id)['email'],
        'department' => 'HR', 'role' => $role, '_csrf' => $sess['dms_csrf']]);
    $r = $upd($T, 'admin', $adminSess);
    $row = u($T);
    check('promotion succeeds', str_contains($r['body'], 'User Updated Successfully') && $row['role'] === 'admin', trim($r['body']));
    check('promotion records role_changed_by and role_changed_at', (int) $row['role_changed_by'] === $A
        && strtotime((string) $row['role_changed_at']) > time() - 120);
    $left = row("SELECT GROUP_CONCAT(role) AS r FROM dms_role_assignments WHERE user_id = ?", [$T]);
    check('promotion removes workspace/project roles, keeps auditor', ($left['r'] ?? '') === 'auditor', (string) ($left['r'] ?? ''));
    $acl = row("SELECT COUNT(*) AS n FROM dms_acl WHERE principal_type = 'user' AND principal = ? AND effect = 'allow'", [(string) $T]);
    check('promotion removes the user\'s ACL allow entries', (int) $acl['n'] === 0);
    check('promotion ends the files shared with the user', (int) row('SELECT COUNT(*) AS n FROM dms_shares WHERE user_id = ? AND revoked_at IS NULL', [$T])['n'] === 0);
    $acl = row("SELECT COUNT(*) AS n FROM dms_acl WHERE principal_type = 'user' AND principal = ? AND effect = 'deny'", [(string) $T]);
    check('promotion keeps the user\'s ACL deny entries', (int) $acl['n'] === 1);
    $a = row("SELECT COUNT(*) AS n FROM dms_audit_log WHERE action = 'role_cleanup_on_promote' AND object_id = ?", [(string) $T]);
    check('the cleanup is audited', (int) ($a['n'] ?? 0) >= 1);
    $r = $upd($A, 'user', $adminSess);
    check('an admin cannot change their own role', str_contains($r['body'], 'cannot change your own role') && u($A)['role'] === 'admin');
    $tSess = ['user_id' => $T, 'role' => 'admin', 'dms_csrf' => str_repeat('d', 64), 'dms_last_seen' => time()];
    $r = $upd($T, 'user', $adminSess);
    check('demoting another admin works while others remain', u($T)['role'] === 'user', trim($r['body']));
    $r = $upd($A, 'user', $tSess);
    check('a demoted admin can no longer change roles', u($A)['role'] === 'admin');
    $src = (string) file_get_contents("$ROOT/update.php");
    check('update.php refuses to remove the last admin (guard present)', str_contains($src, 'last admin account'));

    /* ── (2b) delete.php: POST + CSRF, caller re-checked under the admin-row lock, last admin kept ── */
    $ids['del1'] = $D1 = mkuser('del1', 'user', null, $PW);
    $ids['del2'] = $D2 = mkuser('del2', 'admin', null, $PW);
    $r = page('delete.php', $adminSess, 'GET', [], ['id' => $D1]);
    check('delete.php refuses a GET', in_array($r['status'], [403, 405], true) && row('SELECT id FROM users WHERE id = ?', [$D1]) !== null, "status {$r['status']}");
    $r = page('delete.php', $adminSess, 'POST', ['id' => $D1]);
    check('delete.php refuses a POST without the CSRF token', row('SELECT id FROM users WHERE id = ?', [$D1]) !== null, trim($r['body']));
    $r = page('delete.php', $tSess, 'POST', ['id' => $D1, '_csrf' => $tSess['dms_csrf']]);
    check('a demoted admin cannot delete users', row('SELECT id FROM users WHERE id = ?', [$D1]) !== null, trim($r['body']));
    $r = page('delete.php', $adminSess, 'POST', ['id' => $A, '_csrf' => $adminSess['dms_csrf']]);
    check('an admin cannot delete their own account', str_contains($r['body'], 'your own account') && u($A)['role'] === 'admin', trim($r['body']));
    check('the self-delete refusal is audited as denied',
        (int) (row("SELECT COUNT(*) AS n FROM dms_audit_log WHERE action = 'user_delete' AND object_id = ? AND result = 'denied' AND detail = 'self-delete refused'", [(string) $A])['n'] ?? 0) >= 1);
    $ghost = (int) (row('SELECT COALESCE(MAX(id), 0) + 100000 AS n FROM users')['n'] ?? 0);
    $r = page('delete.php', $adminSess, 'POST', ['id' => $ghost, '_csrf' => $adminSess['dms_csrf']]);
    check('deleting an unknown user id is refused and audited as denied', str_contains($r['body'], 'User not found')
        && (int) (row("SELECT COUNT(*) AS n FROM dms_audit_log WHERE action = 'user_delete' AND object_id = ? AND result = 'denied'", [(string) $ghost])['n'] ?? 0) === 1, trim($r['body']));
    $r = page('delete.php', $adminSess, 'POST', ['id' => $D1, '_csrf' => $adminSess['dms_csrf']]);
    check('an active account cannot be deleted (deactivate first)', str_contains($r['body'], 'Deactivate this account first') && row('SELECT id FROM users WHERE id = ?', [$D1]) !== null, trim($r['body']));
    exec_sql("UPDATE users SET status = 'inactive' WHERE id IN (?, ?)", [$D1, $D2]);
    $r = page('delete.php', $adminSess, 'POST', ['id' => $D2, '_csrf' => $adminSess['dms_csrf']]);
    check('deleting another admin works while others remain', str_contains($r['body'], 'deleted successfully') && row('SELECT id FROM users WHERE id = ?', [$D2]) === null, trim($r['body']));
    $r = page('delete.php', $adminSess, 'POST', ['id' => $D1, '_csrf' => $adminSess['dms_csrf']]);
    check('deleting a user works and is audited', str_contains($r['body'], 'deleted successfully')
        && (int) (row("SELECT COUNT(*) AS n FROM dms_audit_log WHERE action = 'user_delete' AND object_id = ? AND result = 'success'", [(string) $D1])['n'] ?? 0) === 1, trim($r['body']));
    $src = (string) file_get_contents("$ROOT/delete.php");
    check('delete.php locks the admin rows and refuses to delete the last admin (guard present)',
        str_contains($src, "role = 'admin' FOR UPDATE") && str_contains($src, 'last admin account'));

    $newEmail = "$PFX.created@regress-portal.invalid";
    $r = page('save_user.php', $adminSess, 'POST', ['name' => 'Regress created', 'employee_id' => strtoupper("$PFX-c"),
        'phone' => '0000000000', 'email' => $newEmail, 'password' => 'Regress-' . bin2hex(random_bytes(6)),
        'department' => 'HR', 'role' => 'user', '_csrf' => $adminSess['dms_csrf']]);
    $c = row('SELECT id, created_by FROM users WHERE email = ?', [$newEmail]);
    if ($c) $ids['created'] = (int) $c['id'];
    check('save_user.php sets created_by', $c !== null && (int) $c['created_by'] === $A, trim($r['body']));

    /* ── Create / Edit user: phone, password and employee ID rules (partials/account_rules.php) ── */
    $new = static fn(array $x) => page('save_user.php', $adminSess, 'POST', $x + ['name' => 'Regress rules', 'employee_id' => strtoupper("$PFX-r"),
        'phone' => '+91 98765 43210', 'email' => "$PFX.rules@regress-portal.invalid", 'password' => 'Regress-' . bin2hex(random_bytes(6)),
        'department' => 'HR', 'role' => 'user', '_csrf' => $adminSess['dms_csrf']]);
    foreach ([['phone' => 'abc'], ['phone' => ''], ['phone' => '12345'], ['phone' => '1 2 3 4 5 6 7'], ['password' => '12345678'], ['password' => 'Short1!'],
              ['employee_id' => strtolower("$PFX-c")], ['employee_id' => ' ' . strtoupper("$PFX-C") . ' '],
              ['name' => '<script>x</script>'], ['name' => "A\nB"], ['name' => 'A'], ['name' => str_repeat('N', 101)], ['name' => ['x']],
              ['employee_id' => '<img src=x>'], ['employee_id' => str_repeat('9', 51)]] as $bad) {
        $r = $new($bad);
        check('save_user.php refuses ' . json_encode($bad), str_starts_with(trim($r['body']), 'Error:')
            && row('SELECT id FROM users WHERE email = ?', ["$PFX.rules@regress-portal.invalid"]) === null, trim($r['body']));
    }
    check('save_user.php takes a complete, valid account', str_contains($new([])['body'], 'created successfully'));
    exec_sql("UPDATE users SET phone = 'ext 12' WHERE id = ?", [$N]);   // an old account with an odd phone
    $edit = static fn(array $x) => page('update.php', $adminSess, 'POST', $x + ['id' => $N, 'name' => 'Regress edited', 'employee_id' => (string) u($N)['employee_id'],
        'phone' => (string) u($N)['phone'], 'email' => (string) u($N)['email'], 'department' => 'HR', 'role' => 'user', '_csrf' => $adminSess['dms_csrf']]);
    check('update.php: an old odd phone does not block other changes', str_contains($edit([])['body'], 'User Updated Successfully') && u($N)['name'] === 'Regress edited');
    foreach ([['phone' => 'abc'], ['password' => '12345678'], ['employee_id' => strtoupper("$PFX-c")], ['name' => '<b>x</b>'], ['employee_id' => 'a b<c'], ['name' => ['x']]] as $bad) {
        $was = u($N); $r = $edit($bad);
        check('update.php refuses ' . json_encode($bad), str_starts_with(trim($r['body']), 'Error:') && u($N) === $was, trim($r['body']));
    }

    exec_sql("UPDATE users SET name = 'Old <odd> name' WHERE id = ?", [$N]);
    check('update.php: an old odd name does not block other changes', str_contains($edit(['name' => 'Old <odd> name', 'phone' => '+91 98765 43211'])['body'], 'User Updated Successfully'));

    /* ── backup codes made by several people at the same moment: everyone gets a set ── */
    $many = [];
    for ($i = 0; $i < 8; $i++) $many[] = $ids["codes$i"] = mkuser("codes$i", 'user', TOTP::generateSecret(), $PW);
    $procs = array_map(static fn(int $id) => proc_open([PHP_BINARY, '-r', 'chdir($argv[1]); require "db.php"; require_once "partials/twofa.php"; echo count(twofa_backup_generate($conn, (int) $argv[2]));', $ROOT, (string) $id],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $none, $ROOT), $many);
    foreach ($procs as $p) proc_close($p);
    $have = array_map(static fn(int $id) => (int) row('SELECT COUNT(*) AS n FROM user_backup_codes WHERE user_id = ?', [$id])['n'], $many);
    check('backup codes: eight people at once all get ten', $have === array_fill(0, 8, 10), json_encode($have));

    /* ── feedback: messages sent at the same moment do not get past the hourly limit ── */
    $ip = '192.0.2.' . random_int(1, 254);
    exec_sql('DELETE FROM portal_feedback WHERE ip = ?', [$ip]);
    $procs = [];
    for ($i = 0; $i < 16; $i++) $procs[] = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', '-r', 'chdir($argv[1]); $_SERVER["REMOTE_ADDR"] = $argv[2]; require "partials/feedback.php"; echo feedback_save(["name" => "Burst", "email" => "burst@regress-portal.invalid", "category" => "Suggestion", "message" => "x", "page" => null]);', $ROOT, $ip],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $none, $ROOT);
    foreach ($procs as $p) proc_close($p);
    $kept = (int) row('SELECT COUNT(*) AS n FROM portal_feedback WHERE ip = ?', [$ip])['n'];
    check('feedback: sixteen at once from one address, ten are kept', $kept === 10, (string) $kept);
    exec_sql('DELETE FROM portal_feedback WHERE ip = ?', [$ip]);

    /* ── holiday lists (partials/holidays.php): dates as printed, right order, every name translated ── */
    $lists = (static function () use ($ROOT) { require "$ROOT/partials/holidays.php"; return $HOLIDAYS_BY_YEAR; })();
    $en = require "$ROOT/lang/en.php"; $hiL = require "$ROOT/lang/hi.php"; $terms = (require "$ROOT/lang/hi_pages.php")['terms'];
    $bad = [];
    foreach ($lists as $y => $days) {
        $keys = array_keys($days); $sorted = $keys; sort($sorted);
        if ($keys !== $sorted) $bad[] = "$y order";
        foreach ($days as $d => [$name, $for]) {
            $t = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if (!$t || $t->format('Y-m-d') !== $d || (int) substr($d, 0, 4) !== $y) $bad[] = "date $d";
            if (!isset($en["holiday.$name"], $hiL["holiday.$name"], $terms[$name])) $bad[] = "no translation: $name";
            if ($for !== null && !isset(HOLIDAY_SCOPES[$for])) $bad[] = "scope $for";
        }
    }
    check('holidays: every date exists, in order, with English and Hindi names', $bad === [], json_encode($bad));
    $wd = implode(' ', array_map(static fn($d) => date('D', strtotime($d)), array_keys($lists[2027] ?? [])));
    check('holidays: the 2027 list falls on the weekdays of the printed calendar', $wd === 'Tue Tue Fri Thu Mon Mon Thu Wed Sat Fri Sat', $wd);
    $r = page('holidays_ics.php', [], 'GET', [], ['d' => '2027-03-26']);
    check('holidays: a Corporate Office holiday says so in the calendar file', str_contains($r['body'], 'SUMMARY:Good Friday (SJVN holiday\\, Corporate Office)'), mb_substr($r['body'], 0, 200));

    /* ── idle sign-out on portal pages (partials/session.php) ── */
    $idle = ['dms_last_seen' => time() - 1000, 'portal_last_seen' => time() - 1000];
    $r = page('load.php', $idle + $adminSess);
    check('16 idle minutes: a portal page is refused and the session is empty', $r['status'] === 403 && empty($r['session']['user_id']) && str_contains($r['body'], 'Sign in again'), "status {$r['status']} {$r['body']}");
    $r = page('load.php', ['portal_last_seen' => time() - 60, 'dms_last_seen' => time() - 1000] + $adminSess);
    check('portal work a minute ago keeps the portal session', $r['status'] === 200 && (int) $r['session']['portal_last_seen'] >= time() - 5);
    check('and does not start the DMS clock again', (int) $r['session']['dms_last_seen'] <= time() - 990);
    $r = page('load.php', ['dms_last_seen' => time() - 60] + $adminSess);
    check('work in the DMS a minute ago counts for the portal', $r['status'] === 200);
    $a = row("SELECT COUNT(*) AS n FROM dms_audit_log WHERE action = 'session_timeout' AND object_id = ?", [(string) $A]);
    check('the timeout is audited once', (int) $a['n'] === 1, (string) $a['n']);

    /* ── session_ping.php: asking does not count as use, typing does (assets/session-timeout.js) ── */
    $ping = static function (array $ago, array $get) use ($adminSess): array {
        $s = $adminSess;
        foreach ($ago as $k => $sec) $s[$k . '_last_seen'] = time() - $sec;
        $r = page('session_ping.php', $s, 'GET', [], $get);
        return [$r['status'], json_decode($r['body'], true)['idle_left'] ?? null, isset($r['session']['portal_last_seen']) ? time() - $r['session']['portal_last_seen'] : null,
                isset($r['session']['dms_last_seen']) ? time() - $r['session']['dms_last_seen'] : null];
    };
    $near = static fn($v, int $want): bool => is_int($v) && abs($v - $want) <= 4;
    $p = $ping(['portal' => 600, 'dms' => 700], []);
    check('ping: 5 minutes left, and both clocks stay', $p[0] === 200 && $near($p[1], 300) && $near($p[2], 600) && $near($p[3], 700), json_encode($p));
    $p = $ping(['portal' => 600, 'dms' => 700], ['active' => '1']);
    check('ping with active=1: the portal clock starts again, the DMS clock does not', $near($p[1], 900) && $near($p[2], 0) && $near($p[3], 700), json_encode($p));
    $p = $ping(['portal' => 0, 'dms' => 700], ['dms' => '1']);
    check('ping from a DMS page: the time left in the DMS', $near($p[1], 200) && $near($p[3], 700), json_encode($p));
    $p = $ping(['portal' => 600, 'dms' => 700], ['dms' => '1', 'active' => '1']);
    check('and with active=1 the DMS clock starts again too', $near($p[1], 900) && $near($p[3], 0), json_encode($p));
    $p = $ping(['portal' => 0, 'dms' => 1000], ['dms' => '1', 'active' => '1']);
    check('it does not bring an ended DMS session back, and leaves the portal session', $p[0] === 401 && $near($p[3], 1000), json_encode($p));
    check('past the limit: 401 even with active=1', $ping(['portal' => 1000, 'dms' => 1000], ['active' => '1'])[0] === 401);
    check('not signed in: 401', page('session_ping.php', [], 'GET', [], ['active' => '1'])['status'] === 401);
    putenv('PORTAL_IDLE_TIMEOUT_MIN=10');
    check('a shorter portal limit is the one that counts', $near($ping(['portal' => 500, 'dms' => 500], ['dms' => '1'])[1], 100));
    putenv('PORTAL_IDLE_TIMEOUT_MIN');
    $r = page('profile.php', $userSess);
    check('signed-in pages load the warning script, others do not', str_contains($r['body'], 'assets/session-timeout.js" data-limit="900" defer') && !str_contains(page('login.php', [])['body'], 'session-timeout.js'));

    require_once "$ROOT/partials/manuals_search.php";
    check('manuals search keeps Hindi words whole', manuals_tokens('परियोजना की लागत') === ['परियोजना', 'की', 'लागत'], json_encode(manuals_tokens('परियोजना की लागत'), JSON_UNESCAPED_UNICODE));

    /* ── CSV import: one quick transaction, Hindi names (users_import.php) ── */
    $rows = [];
    for ($i = 0; $i < 300; $i++) $rows[] = ['line' => $i + 2, 'why' => null, 'row' => ['name' => 'नेहा शर्मा', 'employee_id' => strtoupper("$PFX-I$i"),
        'email' => "$PFX.i$i@regress-portal.invalid", 'phone' => '', 'department' => 'HR']];
    $rows[7]['row']['employee_id'] = strtoupper("$PFX-c");   // taken since the check
    $imp = ['user_import' => ['by' => $A, 'at' => time(), 'file' => 'regress.csv', 'rows' => $rows, 'token' => str_repeat('c', 32)]] + $adminSess;
    $t0 = microtime(true);
    $r = page('users_import.php', $imp, 'POST', ['confirm' => '1', 'token' => str_repeat('c', 32), '_csrf' => $adminSess['dms_csrf']]);
    $secs = microtime(true) - $t0;
    $n = (int) row("SELECT COUNT(*) AS n FROM users WHERE email LIKE ?", ["$PFX.i%@regress-portal.invalid"])['n'];
    check('300 people import in one go, without the one whose employee ID was taken', $n === 299 && ($r['session']['user_import_done']['made'] ?? 0) === 299, "$n made, status {$r['status']}");
    check('well inside the time limit', $secs < 15, round($secs, 1) . ' s');
    check('the same file cannot be confirmed twice', empty($r['session']['user_import']));
    check('each account is audited', (int) row("SELECT COUNT(*) AS n FROM dms_audit_log a JOIN users u ON u.id = a.object_id WHERE a.action = 'user_create' AND u.email LIKE ?", ["$PFX.i%@regress-portal.invalid"])['n'] === 299);
    /* the mail server refuses one address: the others still get their link, and the page says how many */
    $post = ['confirm' => '1', 'token' => str_repeat('d', 32), 'send_links' => '1', '_csrf' => $adminSess['dms_csrf']];
    $few = static function (string $k) use ($PFX, $A, $adminSess): array {
        $rows = [];
        for ($i = 0; $i < 6; $i++) $rows[] = ['line' => $i + 2, 'why' => null, 'row' => ['name' => 'Mail Person', 'employee_id' => strtoupper("$PFX-$k$i"),
            'email' => "$PFX.$k$i@regress-portal.invalid", 'phone' => '', 'department' => 'HR']];
        return ['user_import' => ['by' => $A, 'at' => time(), 'file' => 'mail.csv', 'rows' => $rows, 'token' => str_repeat('d', 32)]] + $adminSess;
    };
    $made = static fn(string $k): int => (int) row('SELECT COUNT(*) AS n FROM users WHERE email LIKE ?', ["$PFX.$k%@regress-portal.invalid"])['n'];
    putenv('PORTAL_BASE_URL=http://portal.invalid');
    file_put_contents("$TMP/mail1.sh", "#!/bin/sh\nif grep -q '^To: .*\\.m2@'; then exit 1; fi\nexit 0\n");
    chmod("$TMP/mail1.sh", 0700);
    $r = page('users_import.php', $few('m'), 'POST', $post, [], "$TMP/mail1.sh");
    $d = $r['session']['user_import_done'] ?? [];
    check('one refused email does not stop the others', $made('m') === 6 && ($d['made'] ?? 0) === 6 && ($d['mailed'] ?? 0) === 5, json_encode($d));
    $r = page('users_import.php', $r['session']);
    check('the page says how many got an email', str_contains($r['body'], '5 set-password emails sent') && str_contains($r['body'], 'The others got no email'));

    /* the server stops while the emails go out: the accounts are there, and the same file cannot be confirmed again */
    file_put_contents("$TMP/mail2.sh", "#!/bin/sh\nif grep -q '^To: .*\\.k3@'; then kill -9 `cat $TMP/page.pid`; fi\nexit 0\n");
    chmod("$TMP/mail2.sh", 0700);
    $r = page('users_import.php', $few('k'), 'POST', $post, [], "$TMP/mail2.sh");
    check('stopped during the emails: all accounts exist, the saved session has no file left to confirm',
        $r['status'] === 0 && $made('k') === 6 && str_contains($r['saved_session'], 'user_import_done|') && !str_contains($r['saved_session'], 'user_import|'),
        "status {$r['status']}, " . $made('k') . " made, {$r['saved_session']}");
    check('each account is audited even so', (int) row("SELECT COUNT(*) AS n FROM dms_audit_log a JOIN users u ON u.id = a.object_id WHERE a.action = 'user_create' AND u.email LIKE ?", ["$PFX.k%@regress-portal.invalid"])['n'] === 6);
    putenv('PORTAL_BASE_URL');
    $note = ['made' => 6, 'skipped' => 0, 'mailed' => null, 'at' => time(), 'token' => str_repeat('d', 32), 'links' => true, 'base' => true, 'batch' => 'b'];
    $r = page('users_import.php', ['user_import_done' => $note] + $adminSess, 'POST', $post);
    check('Import pressed twice: the emails are going out, no false "0 sent" or "expired"', str_contains($r['body'], 'are going out now') && !str_contains($r['body'], 'has expired')
        && !str_contains($r['body'], 'got no email') && isset($r['session']['user_import_done']));
    $r = page('users_import.php', ['user_import_done' => $note] + $adminSess, 'POST', ['token' => str_repeat('e', 32)] + $post);
    check('confirming a cancelled file says so', str_contains($r['body'], 'has expired'));
    $b = (string) row("SELECT detail FROM dms_audit_log WHERE user_id = ? AND action = 'user_import' AND detail LIKE '% mailed=5' ORDER BY id DESC LIMIT 1", [$A])['detail'];
    $r = page('users_import.php', ['user_import_done' => ['batch' => substr(explode(' ', $b)[0], 6), 'at' => time() - 3600] + $note] + $adminSess);
    check('signed in again during the import: the count comes from the audit log', str_contains($r['body'], '5 set-password emails sent') && !isset($r['session']['user_import_done']));
    $r = page('users_import.php', ['user_import_done' => ['at' => time() - 3600] + $note] + $adminSess);
    check('emails that never finished are reported once', str_contains($r['body'], 'did not all go out') && !isset($r['session']['user_import_done']));

    preg_match("/preg_match\\('(\\/\\^.*?\\/u)', \\\$c\\['name'\\]\\)/", (string) file_get_contents("$ROOT/users_import.php"), $mm);
    $rx = str_replace("\\'", "'", $mm[1] ?? '/(?!)/');
    check('the name rule takes Hindi and refuses digits and markup', preg_match($rx, 'नेहा शर्मा') && preg_match($rx, "O'Neil J.") && !preg_match($rx, 'Asha2') && !preg_match($rx, '<b>x</b>'), $rx);

    /* ── verifier follow-ups ── */
    $logFile = "$TMP/php-errors.log";
    $logBefore = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $r = page('login.php', [], 'POST', ['login' => '1', 'email' => ['a'], 'password' => ['b']]);
    check('array email/password: generic error', str_contains($r['body'], 'Invalid Email or Password') && empty($r['session']['2fa_pending_id']));
    $r = login_post($emailU, $PW);
    $r = page('login.php', $r['session'], 'POST', ['verify_otp' => '1', 'otp_code' => ['1']]);
    check('array otp_code: refused', empty($r['session']['user_id']) && empty($r['session']['2fa_pending_id']));
    exec_sql('UPDATE users SET otp_failures = 0, otp_locked_until = NULL WHERE id = ?', [$U]);
    $logAfter = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    check('array POST fields log no PHP warning', !str_contains(substr($logAfter, strlen($logBefore)), 'Array to string'));

    $r = page('admin_dashboard.php', $userSess);
    check('admin_dashboard.php sends a plain user to their dashboard', $r['status'] === 302 && !str_contains($r['body'], 'Create'), "status {$r['status']}");
    $stale = $userSess; $stale['role'] = 'admin';   // session says admin, users table says user
    $r = page('admin_dashboard.php', $stale);
    check('admin_dashboard.php reads the role from the users table', $r['status'] === 302 && ($r['session']['role'] ?? '') === 'user', "status {$r['status']}");
    $r = page('admin_dashboard.php', []);
    check('admin_dashboard.php sends a signed-out visitor to sign in', $r['status'] === 302);
    $r = page('admin_dashboard.php', $adminSess);
    check('admin_dashboard.php opens for an admin', $r['status'] === 200 && str_contains($r['body'], 'data-signout'), "status {$r['status']}");

    /* ── the Feedback form is stored on the portal and answered (test report BUG-001) ── */
    $tok = str_repeat('a', 64);
    $good = ['_csrf' => $tok, 'name' => "Regress $PFX", 'email' => "$PFX.fb@regress-portal.invalid", 'category' => 'Suggestion',
             'message' => "First line\r\n<b>second</b> line", 'page' => '/pdf.php'];
    $fbCount = static fn(): int => (int) row('SELECT COUNT(*) AS n FROM portal_feedback WHERE email = ?', ["$PFX.fb@regress-portal.invalid"])['n'];
    $r = page('feedback.php', []);
    check('feedback: the form posts to the portal, not to an email program', $r['status'] === 200 && str_contains($r['body'], 'action="feedback.php') && !str_contains($r['body'], 'action="mailto:') && !str_contains($r['body'], 'id="fb-sent"'));
    $r = page('feedback.php', ['dms_csrf' => $tok], 'POST', ['_csrf' => $tok, 'name' => '', 'email' => 'x', 'category' => 'Nope', 'message' => ['a']]);
    check('feedback: every wrong field is named and nothing is stored', $r['status'] === 200 && substr_count($r['body'], 'aria-invalid="true"') === 4 && str_contains($r['body'], '4 fields need') && $fbCount() === 0);
    $r = page('feedback.php', ['dms_csrf' => $tok], 'POST', ['_csrf' => 'wrong'] + $good);
    check('feedback: without the token nothing is stored and the text stays in the form', $fbCount() === 0 && str_contains($r['body'], '&lt;b&gt;second&lt;/b&gt; line') && !str_contains($r['body'], '<b>second'));
    $mailBox = "$TMP/meta/feedback-mail";
    file_put_contents("$TMP/meta/sendmail", "#!/bin/sh\ncat >> '$mailBox'\n"); chmod("$TMP/meta/sendmail", 0700);
    $r = page('feedback.php', ['dms_csrf' => $tok], 'POST', $good, [], "$TMP/meta/sendmail");
    $fbRow = row('SELECT * FROM portal_feedback WHERE email = ?', ["$PFX.fb@regress-portal.invalid"]);
    $ref = (string) ($r['session']['feedback_sent'] ?? '');
    check('feedback: a full form is stored once, then the page is opened again', $r['status'] === 303 && $fbCount() === 1 && $fbRow['message'] === "First line\n<b>second</b> line" && $fbRow['page'] === '/pdf.php' && $fbRow['user_id'] === null, "status {$r['status']}");
    $mailed = (string) @file_get_contents($mailBox);
    check('feedback: the division gets it by email', str_contains($mailed, 'cs.sjvn@sjvn.nic.in') && str_contains($mailed, 'second') && $ref !== '' && str_contains($mailed, $ref), mb_substr($mailed, 0, 200));
    @unlink($mailBox); @unlink("$TMP/meta/sendmail");
    $r = page('feedback.php', $r['session']);
    check('feedback: a thank-you with the reference, shown once', str_contains($r['body'], 'Thank you.') && str_contains($r['body'], $ref) && !isset($r['session']['feedback_sent']));
    $r = page('feedback.php', ['dms_csrf' => $tok, 'feedback_sent' => $ref], 'GET', [], ['lang' => 'hi']);
    check('feedback: the thank-you is in Hindi too', str_contains($r['body'], 'धन्यवाद') && !str_contains($r['body'], 'Thank you.'));
    $r = page('feedback.php', $userSess, 'POST', ['_csrf' => $userSess['dms_csrf'] ?? ''] + $good);
    check('feedback: a signed-in sender is recorded', $r['status'] === 303 && (int) (row('SELECT user_id FROM portal_feedback WHERE email = ? ORDER BY id DESC LIMIT 1', ["$PFX.fb@regress-portal.invalid"])['user_id'] ?? 0) === $U, "status {$r['status']}");
    exec_sql("INSERT INTO portal_feedback (user_id, name, email, category, message, ip) SELECT $U, name, email, category, message, ip FROM portal_feedback, (SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) x WHERE email = ?", ["$PFX.fb@regress-portal.invalid"]);
    $before = $fbCount();
    $r = page('feedback.php', $userSess, 'POST', ['_csrf' => $userSess['dms_csrf'] ?? ''] + $good);
    check('feedback: one person cannot send without end', $r['status'] === 200 && str_contains($r['body'], 'Try again in an hour') && $fbCount() === $before, "status {$r['status']}");
    check('feedback_admin.php is for admins', page('feedback_admin.php', $userSess)['status'] === 403 && page('feedback_admin.php', [])['status'] === 302);
    $r = page('feedback_admin.php', $adminSess);
    check('feedback_admin.php shows the message as text', $r['status'] === 200 && str_contains($r['body'], $ref) && str_contains($r['body'], '&lt;b&gt;second') && !str_contains($r['body'], '<b>second'));
    $act = static fn(string $csrf, string $a) => page('feedback_admin.php', $adminSess, 'POST', ['_csrf' => $csrf, 'id' => (string) $fbRow['id'], 'act' => $a]);
    $act('wrong', 'handled');
    check('feedback_admin.php: no change without the token', row('SELECT handled_at FROM portal_feedback WHERE id = ?', [$fbRow['id']])['handled_at'] === null);
    $act($tok, 'handled');
    $h = row('SELECT handled_at, handled_by FROM portal_feedback WHERE id = ?', [$fbRow['id']]);
    check('feedback_admin.php: marked as handled, audited', $h['handled_at'] !== null && (int) $h['handled_by'] === $A && row("SELECT id FROM dms_audit_log WHERE action = 'feedback_handled' AND detail = ?", [$ref]) !== null);
    $act($tok, 'reopen');
    check('feedback_admin.php: moved back to open', row('SELECT handled_at FROM portal_feedback WHERE id = ?', [$fbRow['id']])['handled_at'] === null);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @' . $e->getLine());
} finally {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    exec_sql("DELETE FROM dms_acl WHERE folder_id = ?", ["$PFX-folder"]);
    exec_sql("DELETE FROM dms_shares WHERE document_id = ?", ["$PFX-doc"]);
    exec_sql("DELETE FROM dms_documents WHERE id = ?", ["$PFX-doc"]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    exec_sql("DELETE FROM dms_role_assignments WHERE scope_key = ?", ["regress:$PFX"]);
    exec_sql("DELETE FROM portal_feedback WHERE email = ?", ["$PFX.fb@regress-portal.invalid"]);
    exec_sql("DELETE FROM users WHERE email LIKE ?", ["$PFX.%@regress-portal.invalid"]);
    foreach (glob("$TMP/sess/*") ?: [] as $f) @unlink($f);
    if (is_file("$TMP/php-errors.log")) {
        $log = trim((string) file_get_contents("$TMP/php-errors.log"));
        if ($log !== '') echo "--- PHP errors ---\n" . mb_substr($log, 0, 3000) . "\n";
        @unlink("$TMP/php-errors.log");
    }
    @rmdir("$TMP/sess"); @rmdir("$TMP/meta"); @rmdir($TMP);
}
echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

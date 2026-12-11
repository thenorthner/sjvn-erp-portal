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
function page(string $page, array $session, string $method = 'GET', array $post = [], array $get = []): array
{
    global $ROOT, $TMP;
    $meta = "$TMP/meta/" . bin2hex(random_bytes(6)) . '.json';
    $req = ['page' => $page, 'session' => $session, 'method' => $method, 'post' => $post, 'get' => $get,
            'sid' => 'rp' . bin2hex(random_bytes(8)), 'session_dir' => "$TMP/sess", 'meta_file' => $meta,
            'error_log' => "$TMP/php-errors.log"];
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', __FILE__, '--page'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    fwrite($pipes[0], json_encode($req));
    fclose($pipes[0]);
    $body = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    $m = is_file($meta) ? json_decode((string) file_get_contents($meta), true) : null;
    @unlink($meta);
    return ['status' => (int) ($m['status'] ?? 0), 'body' => $body, 'session' => $m['session'] ?? [], 'stderr' => $err];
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
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @' . $e->getLine());
} finally {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    exec_sql("DELETE FROM dms_acl WHERE folder_id = ?", ["$PFX-folder"]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    exec_sql("DELETE FROM dms_role_assignments WHERE scope_key = ?", ["regress:$PFX"]);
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

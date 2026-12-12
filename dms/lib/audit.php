<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Append-only, hash-chained audit log.
 *   alg 2 (current): hash = HMAC-SHA256(key, prev_hash . "|" . canonical row), key derived from the master key.
 *                    Without the key nobody (not even a DBA) can rewrite rows and recompute a valid chain.
 *   alg 1 (legacy) : plain SHA-256; accepted only before the first alg-2 row.
 * Timestamps come from the database clock (UTC_TIMESTAMP(6)) so every comparison in SQL uses one clock.
 * Deleting the newest rows cannot be seen from inside the chain: dms/cli/verify_audit.php prints the head hash,
 * which operations must ship off the box (syslog/SIEM) — see docs/dms-design.md.
 */

function dms_audit_key(): string
{
    static $k = null;
    if ($k === null) {
        require_once __DIR__ . '/storage.php';
        $k = hash_hmac('sha256', 'sjvn-dms-audit-chain-v2', dms_kek(), true);
    }
    return $k;
}

function dms_audit_hash(int $alg, string $prev, array $row): string
{
    $msg = $prev . '|' . dms_audit_canon($row);
    return $alg === 2 ? hash_hmac('sha256', $msg, dms_audit_key()) : hash('sha256', $msg);
}

function dms_audit(string $action, ?string $objType = null, ?string $objId = null, ?string $wsId = null,
                   string $result = 'success', ?string $detail = null, ?int $userId = null): void
{
    global $conn;
    $u = $userId === null && function_exists('dms_current_user') ? dms_peek_user() : null;
    $uid  = $userId ?? ($u['id'] ?? null);
    $role = null;
    if ($u) {
        // the role that applies HERE, not every role the person holds anywhere
        if ($u['is_super']) $role = 'super_admin';
        elseif ($wsId !== null && function_exists('dms_ws_role') && ($r = dms_ws_role($u, $wsId))) $role = $r;
        else $role = dms_role_summary($u);
        $role = mb_substr($role, 0, 40);
    }

    $row = [
        'ts'          => null,
        'user_id'     => $uid,
        'user_role'   => $role,
        'action'      => mb_substr($action, 0, 40),
        'object_type' => $objType === null ? null : mb_substr($objType, 0, 20),
        'object_id'   => $objId === null ? null : mb_substr($objId, 0, 64),
        'workspace_id'=> $wsId,
        'ip'          => dms_client_ip(),
        'user_agent'  => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? (PHP_SAPI === 'cli' ? 'cli' : '')), 0, 255),
        'result'      => $result,
        'detail'      => $detail === null ? null : mb_substr($detail, 0, 1000),
    ];

    $got = $conn->query("SELECT GET_LOCK('dms_audit_chain', 10)")->fetch_row()[0] ?? null;
    if ((string) $got !== '1') throw new RuntimeException('audit chain lock unavailable');
    try {
        $row['ts'] = $conn->query('SELECT UTC_TIMESTAMP(6)')->fetch_row()[0];
        $r = $conn->query('SELECT hash FROM dms_audit_log ORDER BY id DESC LIMIT 1')->fetch_row();
        $prev = $r ? $r[0] : str_repeat('0', 64);
        $hash = dms_audit_hash(2, $prev, $row);
        $st = $conn->prepare('INSERT INTO dms_audit_log (ts, user_id, user_role, action, object_type, object_id, workspace_id, ip, user_agent, result, detail, alg, prev_hash, hash)
                              VALUES (?,?,?,?,?,?,?,?,?,?,?,2,?,?)');
        $st->bind_param('sisssssssssss', $row['ts'], $row['user_id'], $row['user_role'], $row['action'], $row['object_type'],
            $row['object_id'], $row['workspace_id'], $row['ip'], $row['user_agent'], $row['result'], $row['detail'], $prev, $hash);
        $st->execute();
    } finally {
        $conn->query("SELECT RELEASE_LOCK('dms_audit_chain')");
    }
}

function dms_audit_canon(array $row): string
{
    $keys = ['ts', 'user_id', 'user_role', 'action', 'object_type', 'object_id', 'workspace_id', 'ip', 'user_agent', 'result', 'detail'];
    $o = [];
    foreach ($keys as $k) { $o[$k] = $row[$k] === null ? null : (string) $row[$k]; }
    return json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Returns ['ok' => bool, 'checked' => n, 'broken_at' => id|null, 'head' => last hash]. */
function dms_audit_verify(): array
{
    global $conn;
    $prev = str_repeat('0', 64);
    $n = 0;
    $lastId = 0;
    $seenV2 = false;
    $res = $conn->query('SELECT * FROM dms_audit_log ORDER BY id ASC', MYSQLI_USE_RESULT);
    while ($r = $res->fetch_assoc()) {
        $n++;
        $r['ts'] = (new DateTimeImmutable($r['ts']))->format('Y-m-d H:i:s.u');
        $alg = (int) $r['alg'];
        if ($alg === 2) $seenV2 = true;
        $bad = $r['prev_hash'] !== $prev || ($alg === 1 && $seenV2) || !in_array($alg, [1, 2], true)
            || !hash_equals(dms_audit_hash($alg, $prev, $r), $r['hash']);
        if ($bad) {
            $res->free();
            return ['ok' => false, 'checked' => $n, 'broken_at' => (int) $r['id'], 'head' => $prev];
        }
        $prev = $r['hash'];
        $lastId = (int) $r['id'];
    }
    $res->free();
    return ['ok' => true, 'checked' => $n, 'broken_at' => null, 'head' => $prev, 'last_id' => $lastId];
}

/** The current user without forcing a load (audit may run before or during login checks). */
function dms_peek_user(): ?array
{
    static $busy = false;
    if ($busy || empty($_SESSION['user_id'])) return null;
    $busy = true;
    try { return dms_current_user(); } finally { $busy = false; }
}

/** Raises an alert notification to every Super Admin when a user keeps getting refused. */
function dms_denied_watch(int $userId): void
{
    global $conn, $DMS_CFG;
    $w = (int) $DMS_CFG['dl_window_s'];
    $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND result = 'denied' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? SECOND");
    $st->bind_param('ii', $userId, $w);
    $st->execute();
    $n = (int) $st->get_result()->fetch_row()[0];
    if ($n === (int) $DMS_CFG['denied_alert']) {
        $admins = $conn->query("SELECT id FROM users WHERE role = 'admin'");
        while ($a = $admins->fetch_row()) {
            dms_notify((int) $a[0], 'security_alert', "User #$userId was refused access $n times in the last " . intdiv($w, 60) . ' minutes.');
        }
        dms_audit('anomaly_alert', 'user', (string) $userId, null, 'success', "repeated access denied ($n)");
    }
}

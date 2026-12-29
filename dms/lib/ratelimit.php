<?php
if (!defined('DMS')) { http_response_code(404); exit; }
/*
 * Per-person limits on heavy actions (config rate_limits, per minute; table sql/029_dms_scale.sql), so one person,
 * a script or a stuck browser retrying cannot slow the DMS down for everyone else. A counter per person, action and
 * minute: never what was searched or opened. Until sql/029 is applied, or with a limit of 0, nothing is limited.
 * Downloads, previews and ZIPs keep their own limit (dl_limit files per dl_window_s, counted from the audit log),
 * and a person gets one ZIP at a time.
 */

function dms_rate_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_rate_limits' LIMIT 1")->fetch_row();
    return $ok;
}

/** Counts one $action by $u; false once the person is over the limit for this minute (the first time is audited). */
function dms_rate_hit(array $u, string $action): bool
{
    global $conn, $DMS_CFG;
    $limit = (int) ($DMS_CFG['rate_limits'][$action] ?? 0);
    if ($limit <= 0 || !dms_rate_available()) return true;
    $minute = intdiv(time(), 60);
    $st = $conn->prepare('INSERT INTO dms_rate_limits (user_id, action, minute, hits) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE hits = hits + 1');
    $st->bind_param('isi', $u['id'], $action, $minute);
    $st->execute();
    $st = $conn->prepare('SELECT hits FROM dms_rate_limits WHERE user_id = ? AND action = ? AND minute = ?');
    $st->bind_param('isi', $u['id'], $action, $minute);
    $st->execute();
    $hits = (int) ($st->get_result()->fetch_row()[0] ?? 0);
    if ($hits <= $limit) return true;
    if ($hits === $limit + 1) dms_audit('rate_limited', null, null, null, 'denied', "$action: more than $limit in a minute");
    return false;
}

/**
 * Last look at a "so many files in so many minutes" limit, right before the audit row that counts. One person's requests
 * run side by side, so a count made at the start of each lets a burst past the limit; this one is made under a lock
 * that is kept until dms_open_unlock(), which the caller calls after writing the row. True when there is no room for
 * $adding more (nothing is locked then).
 */
function dms_open_limit_hit(array $u, array $actions, int $adding, int $limit): bool
{
    global $conn, $DMS_CFG;
    if ((int) $conn->query("SELECT GET_LOCK('dms_open_u" . (int) $u['id'] . "', 10)")->fetch_row()[0] !== 1) return true;
    $w = (int) $DMS_CFG['dl_window_s'];
    $in = implode(',', array_fill(0, count($actions), '?'));
    $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND action IN ($in) AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? SECOND");
    $st->bind_param('i' . str_repeat('s', count($actions)) . 'i', $u['id'], ...[...$actions, $w]);
    $st->execute();
    if ((int) $st->get_result()->fetch_row()[0] + $adding <= $limit) return false;
    dms_open_unlock($u);
    return true;
}
function dms_open_unlock(array $u): void
{
    global $conn;
    $conn->query("SELECT RELEASE_LOCK('dms_open_u" . (int) $u['id'] . "')");
}

/** Counters older than a day (dms/cli/purge.php). @return int rows removed */
function dms_rate_prune(): int
{
    global $conn;
    if (!dms_rate_available()) return 0;
    $old = intdiv(time(), 60) - 1440;
    $st = $conn->prepare('DELETE FROM dms_rate_limits WHERE minute < ?');
    $st->bind_param('i', $old);
    $st->execute();
    return $st->affected_rows;
}

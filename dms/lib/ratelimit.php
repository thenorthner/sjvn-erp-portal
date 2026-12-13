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

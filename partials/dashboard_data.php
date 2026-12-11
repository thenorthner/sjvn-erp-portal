<?php
/* Data for the user dashboard's overview: live notices, the user's most recently changed DMS documents (only ones they
   may open, through the same per-document permission check as the DMS), backup codes left and the sign-in before this
   one. Needs dms/bootstrap.php loaded first. The DMS part is skipped while the DMS session has timed out, so the
   dashboard never ends a session. */
require_once __DIR__ . '/notices.php';
require_once __DIR__ . '/twofa.php';

function dash_recent_docs(array $u, int $limit = 5): array
{
    global $conn;
    $wsIds = array_column(dms_content_workspaces($u), 'id');
    if (!$wsIds) return [];
    $in = implode(',', array_fill(0, count($wsIds), '?'));
    $st = $conn->prepare("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms
                          FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                          WHERE d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL AND d.status = 'available'
                          ORDER BY d.updated_at DESC LIMIT 60");
    $st->bind_param(str_repeat('s', count($wsIds)), ...$wsIds);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $folder = ['id' => $d['folder_id'], 'workspace_id' => $d['workspace_id'], 'path' => $d['path'], 'inherit_perms' => $d['inherit_perms']];
        if (dms_folder_in_bin($folder)) continue;
        if (!(dms_doc_perms($u, $d, $folder) & DMS_P_VIEW)) continue;
        $ws = dms_workspace($d['workspace_id']);
        $out[] = ['id' => $d['id'], 'workspace_id' => $d['workspace_id'], 'folder_id' => $d['folder_id'], 'name' => $d['name'],
                  'title' => $d['title'], 'classification' => $d['classification'], 'updated_at' => $d['updated_at'],
                  'folder_name' => $d['folder_name'], 'workspace' => $ws ? $ws['project_code'] . ' / ' . $ws['department'] : ''];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** ['state' => ok|expired|none, 'docs' => [...], 'workspaces' => n] */
function dash_documents(): array
{
    global $DMS_CFG;
    if (time() - (int) ($_SESSION['dms_last_seen'] ?? 0) > $DMS_CFG['idle_timeout_s']) return ['state' => 'expired', 'docs' => [], 'workspaces' => 0];
    $u = dms_current_user();
    if (!$u) return ['state' => 'expired', 'docs' => [], 'workspaces' => 0];
    $n = count(dms_content_workspaces($u));
    if ($n === 0) return ['state' => 'none', 'docs' => [], 'workspaces' => 0];
    return ['state' => 'ok', 'docs' => dash_recent_docs($u), 'workspaces' => $n];
}

/** The successful sign-in before the current one: ['ts' (UTC), 'ip', 'user_agent'] or null. */
function dash_prev_signin(int $uid): ?array
{
    global $conn;
    $st = $conn->prepare("SELECT ts, ip, user_agent FROM dms_audit_log WHERE user_id = ? AND action IN ('login', 'login_backup_code', 'demo_login') AND result = 'success' ORDER BY ts DESC LIMIT 1 OFFSET 1");
    $st->bind_param('i', $uid);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** Failed second-factor or locked sign-in attempts on this account since the previous successful sign-in. */
function dash_failed_since(int $uid, ?string $sinceUtc): int
{
    global $conn;
    if ($sinceUtc === null) return 0;
    $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND ts > ? AND action IN ('login_otp_failed', 'login_otp_locked', 'login_pw_locked', 'login_locked')");
    $st->bind_param('is', $uid, $sinceUtc);
    $st->execute();
    return (int) $st->get_result()->fetch_row()[0];
}

function dash_device(?string $ua): string
{
    $ua = (string) $ua;
    if ($ua === '') return 'an unknown device';
    $b = match (true) {
        str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'Firefox/') => 'Firefox', str_contains($ua, 'Chrome/') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari', str_contains($ua, 'curl/') => 'a command-line tool', default => 'a browser',
    };
    $o = match (true) {
        str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iPhone or iPad',
        str_contains($ua, 'Android') => 'Android', str_contains($ua, 'Mac OS X') => 'Mac', str_contains($ua, 'Linux') => 'Linux', default => '',
    };
    return $o !== '' ? "$b on $o" : $b;
}

/** "3 hours ago" for a unix time. Audit times are UTC (dash_utc_ts), document times India time (notices_ts). */
function dash_utc_ts(string $utc): int { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); }
function dash_ago(int $ts): string
{
    $s = time() - $ts;
    if ($s < 90) return 'just now';
    if ($s < 3600) return intdiv($s, 60) . ' minutes ago';
    if ($s < 86400) { $h = intdiv($s, 3600); return $h . ($h === 1 ? ' hour ago' : ' hours ago'); }
    $d = intdiv($s, 86400);
    return $d === 1 ? 'yesterday' : $d . ' days ago';
}

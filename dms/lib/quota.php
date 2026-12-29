<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Quota = Org pool → Project allocation → Workspace allocation; children never sum above the parent
 * (checked when allocations change). Uploads use an atomic reservation:
 *   UPDATE … SET reserved = reserved + n WHERE used + reserved + n <= quota
 * Only one of two concurrent uploads near the limit can win; the loser is refused before anything is stored.
 * Counted: every version + everything in the recycle bin, until it is purged.
 */

/*
 * Every reservation is also a dms_quota_reservations row, written in the same transaction as the counter. A worker
 * that is killed before it commits or releases leaves its row behind; dms_quota_reap() (run by dms/cli/purge.php)
 * deletes rows older than any request can live and gives their bytes back. Commit and release remove the row first
 * and touch the counter only if they removed it, so a reaped reservation is never subtracted twice.
 * The row ids are remembered per process, keyed by workspace and size, so the public signatures stay unchanged.
 */
function dms_quota_resv_ids(string $op, string $wsId, int $bytes, ?int $id = null): ?int
{
    static $open = [], $done = [];
    $k = $wsId . '|' . $bytes;
    switch ($op) {
        case 'push':   $open[$k][] = $id; return $id;
        case 'commit': // moved aside, not forgotten: if the caller's transaction rolls back, release needs it
            $v = isset($open[$k]) && $open[$k] ? array_pop($open[$k]) : null;
            if ($v !== null) $done[$k][] = $v;
            return $v;
        case 'release':
            if (!empty($open[$k])) return array_pop($open[$k]);
            if (!empty($done[$k])) return array_pop($done[$k]);
            return null;
    }
    return null;
}

/** Runs $fn in a transaction unless the caller already has one open (then it is part of the caller's). */
function dms_quota_tx(mysqli $conn, callable $fn)
{
    $inTx = (int) $conn->query('SELECT @@in_transaction')->fetch_row()[0] === 1;
    if ($inTx) return $fn();
    $conn->begin_transaction();
    try {
        $r = $fn();
        $conn->commit();
        return $r;
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
}

function dms_quota_reserve(string $wsId, int $bytes): bool
{
    global $conn;
    if ($bytes < 0) return false;
    // row first, then the counter: the same lock order as commit, release and reap
    $id = dms_quota_tx($conn, static function () use ($conn, $wsId, $bytes) {
        $st = $conn->prepare('INSERT INTO dms_quota_reservations (workspace_id, bytes) VALUES (?, ?)');
        $st->bind_param('si', $wsId, $bytes);
        $st->execute();
        $id = (int) $conn->insert_id;
        $st = $conn->prepare('UPDATE dms_workspaces SET reserved_bytes = reserved_bytes + ?
                              WHERE id = ? AND status = \'active\' AND used_bytes + reserved_bytes + ? <= quota_bytes');
        $st->bind_param('isi', $bytes, $wsId, $bytes);
        $st->execute();
        if ($st->affected_rows === 1) return $id;
        $st = $conn->prepare('DELETE FROM dms_quota_reservations WHERE id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        return 0;
    });
    if ($id <= 0) return false;
    dms_quota_resv_ids('push', $wsId, $bytes, $id);
    return true;
}

/** Removes the reservation row; true when this call removed it (so the counter must be adjusted). */
function dms_quota_drop_row(mysqli $conn, string $wsId, int $bytes, ?int $id): bool
{
    if ($id !== null) {
        $st = $conn->prepare('DELETE FROM dms_quota_reservations WHERE id = ? AND workspace_id = ?');
        $st->bind_param('is', $id, $wsId);
    } else {
        // reserved by another process (no id known here): take one matching row
        $st = $conn->prepare('DELETE FROM dms_quota_reservations WHERE workspace_id = ? AND bytes = ? ORDER BY id DESC LIMIT 1');
        $st->bind_param('si', $wsId, $bytes);
    }
    $st->execute();
    return $st->affected_rows === 1;
}

function dms_quota_release(string $wsId, int $bytes): void
{
    global $conn;
    $id = dms_quota_resv_ids('release', $wsId, $bytes);
    dms_quota_tx($conn, static function () use ($conn, $wsId, $bytes, $id) {
        if (!dms_quota_drop_row($conn, $wsId, $bytes, $id)) return;   // already reaped (bytes given back then) or committed
        $st = $conn->prepare('UPDATE dms_workspaces SET reserved_bytes = IF(reserved_bytes >= ?, reserved_bytes - ?, 0) WHERE id = ?');
        $st->bind_param('iis', $bytes, $bytes, $wsId);
        $st->execute();
    });
}

/**
 * Locks the workspace row for the rest of the caller's transaction. Call it before inserting a document or version that
 * dms_quota_commit() will count: the insert's foreign key takes a shared lock on this row, and several uploads that
 * all hold it and then all want to change the row end in a deadlock (most of them failed). A document that is locked
 * too comes first, as in dms_purge_document().
 */
function dms_quota_row_lock(string $wsId): void
{
    global $conn;
    $st = $conn->prepare('SELECT id FROM dms_workspaces WHERE id = ? FOR UPDATE');
    $st->bind_param('s', $wsId);
    $st->execute();
    $st->get_result()->free();
}

/** Turns a reservation into used space (call inside the transaction that writes the version row). */
function dms_quota_commit(string $wsId, int $bytes): void
{
    global $conn;
    $id = dms_quota_resv_ids('commit', $wsId, $bytes);
    dms_quota_tx($conn, static function () use ($conn, $wsId, $bytes, $id) {
        if (dms_quota_drop_row($conn, $wsId, $bytes, $id)) {
            $st = $conn->prepare('UPDATE dms_workspaces SET reserved_bytes = IF(reserved_bytes >= ?, reserved_bytes - ?, 0), used_bytes = used_bytes + ? WHERE id = ?');
            $st->bind_param('iiis', $bytes, $bytes, $bytes, $wsId);
        } else {
            // the reservation was reaped meanwhile (its bytes already left reserved_bytes): only count the space
            $st = $conn->prepare('UPDATE dms_workspaces SET used_bytes = used_bytes + ? WHERE id = ?');
            $st->bind_param('is', $bytes, $wsId);
        }
        $st->execute();
    });
}

/**
 * Deletes reservation rows older than $olderThanSeconds (left by killed workers) and subtracts their bytes from
 * reserved_bytes, atomically. Optional $wsId limits it to one workspace. Returns the number of rows removed.
 */
function dms_quota_reap(mysqli $conn, int $olderThanSeconds = 3600, ?string $wsId = null): int
{
    $olderThanSeconds = max(60, $olderThanSeconds);
    $conn->begin_transaction();
    try {
        $sql = 'SELECT id, workspace_id, bytes FROM dms_quota_reservations WHERE created_at < NOW() - INTERVAL ? SECOND'
             . ($wsId !== null ? ' AND workspace_id = ?' : '') . ' ORDER BY id FOR UPDATE';
        $st = $conn->prepare($sql);
        if ($wsId !== null) $st->bind_param('is', $olderThanSeconds, $wsId); else $st->bind_param('i', $olderThanSeconds);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $per = [];
        $del = $conn->prepare('DELETE FROM dms_quota_reservations WHERE id = ?');
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $del->bind_param('i', $id);
            $del->execute();
            if ($del->affected_rows === 1) $per[$r['workspace_id']] = ($per[$r['workspace_id']] ?? 0) + (int) $r['bytes'];
        }
        $up = $conn->prepare('UPDATE dms_workspaces SET reserved_bytes = IF(reserved_bytes >= ?, reserved_bytes - ?, 0) WHERE id = ?');
        foreach ($per as $ws => $b) { $up->bind_param('iis', $b, $b, $ws); $up->execute(); }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    return count($rows);
}

/**
 * Recomputes a workspace's counters from the rows: used = every version of every document still stored (recycle
 * bin included, as the quota rules count it), reserved = open reservation rows. Returns
 * ['used_before','used_after','reserved_before','reserved_after']; writes only when $apply.
 */
function dms_quota_reconcile(mysqli $conn, string $wsId, bool $apply): ?array
{
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('SELECT used_bytes, reserved_bytes FROM dms_workspaces WHERE id = ? FOR UPDATE');
        $st->bind_param('s', $wsId);
        $st->execute();
        $w = $st->get_result()->fetch_assoc();
        if (!$w) { $conn->rollback(); return null; }
        $st = $conn->prepare('SELECT COALESCE(SUM(v.size_bytes),0) FROM dms_versions v JOIN dms_documents d ON d.id = v.document_id WHERE d.workspace_id = ?');
        $st->bind_param('s', $wsId);
        $st->execute();
        $used = (int) $st->get_result()->fetch_row()[0];
        $st = $conn->prepare('SELECT COALESCE(SUM(bytes),0) FROM dms_quota_reservations WHERE workspace_id = ?');
        $st->bind_param('s', $wsId);
        $st->execute();
        $resv = (int) $st->get_result()->fetch_row()[0];
        $out = ['used_before' => (int) $w['used_bytes'], 'used_after' => $used, 'reserved_before' => (int) $w['reserved_bytes'], 'reserved_after' => $resv];
        if ($apply && ($out['used_before'] !== $used || $out['reserved_before'] !== $resv)) {
            $st = $conn->prepare('UPDATE dms_workspaces SET used_bytes = ?, reserved_bytes = ? WHERE id = ?');
            $st->bind_param('iis', $used, $resv, $wsId);
            $st->execute();
        }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    return $out;
}

function dms_quota_free(string $wsId, int $bytes): void
{
    global $conn;
    $st = $conn->prepare('UPDATE dms_workspaces SET used_bytes = IF(used_bytes >= ?, used_bytes - ?, 0) WHERE id = ?');
    $st->bind_param('iis', $bytes, $bytes, $wsId);
    $st->execute();
}

/** Remaining bytes a new upload may use right now. */
function dms_quota_remaining(array $ws): int
{
    return max(0, (int) $ws['quota_bytes'] - (int) $ws['used_bytes'] - (int) $ws['reserved_bytes']);
}

/** Warn the Dept Admins (and at 95% the Project Admins) when a workspace crosses 80 / 95 / 100 %. */
function dms_quota_thresholds(string $wsId, int $beforeUsed): void
{
    global $conn;
    $ws = $conn->query("SELECT w.*, p.code FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id WHERE w.id = '" . $conn->real_escape_string($wsId) . "'")->fetch_assoc();
    if (!$ws || (int) $ws['quota_bytes'] === 0) return;
    $q = (int) $ws['quota_bytes'];
    foreach ([100, 95, 80] as $pct) {
        $line = intdiv($q * $pct, 100);
        if ($beforeUsed < $line && (int) $ws['used_bytes'] >= $line) {
            $msg = "Storage for {$ws['code']} / {$ws['department']} has reached $pct% (" . dms_bytes((int) $ws['used_bytes']) . ' of ' . dms_bytes($q) . ').'
                 . ($pct === 100 ? ' Uploads are blocked until space is freed or the quota is raised.' : '');
            $roles = $pct >= 95 ? "('dept_admin','project_admin')" : "('dept_admin')";
            $st = $conn->prepare("SELECT DISTINCT user_id FROM dms_role_assignments WHERE role IN $roles AND (workspace_id = ? OR (workspace_id IS NULL AND project_id = ?))");
            $st->bind_param('ss', $wsId, $ws['project_id']);
            $st->execute();
            foreach ($st->get_result()->fetch_all() as $r) dms_notify((int) $r[0], 'quota', $msg);
            dms_audit('quota_threshold', 'workspace', $wsId, $wsId, 'success', "$pct%");
            break;
        }
    }
}

/**
 * One change of quotas at a time. "What is still free?" and the write that uses it are separate statements, so two
 * departments added at the same moment could both be given the last free space. A named lock, not a transaction,
 * because dms_create_workspace() runs its own. Held until dms_quota_unlock() or the end of the request; read the
 * figures again after taking it. False when it could not be had within 15 seconds.
 */
function dms_quota_lock(): bool
{
    global $conn;
    return (int) $conn->query("SELECT GET_LOCK('dms_quota_change', 15)")->fetch_row()[0] === 1;
}
function dms_quota_unlock(): void
{
    global $conn;
    $conn->query("SELECT RELEASE_LOCK('dms_quota_change')");
}

/** Sum-of-children checks used by the admin screens. */
function dms_project_allocated(string $projectId, ?string $exceptWs = null): int
{
    global $conn;
    $st = $conn->prepare('SELECT COALESCE(SUM(quota_bytes),0) FROM dms_workspaces WHERE project_id = ? AND id <> ?');
    $ex = $exceptWs ?? '';
    $st->bind_param('ss', $projectId, $ex);
    $st->execute();
    return (int) $st->get_result()->fetch_row()[0];
}

function dms_org_allocated(?string $exceptProject = null): int
{
    global $conn;
    $st = $conn->prepare('SELECT COALESCE(SUM(quota_bytes),0) FROM dms_projects WHERE id <> ?');
    $ex = $exceptProject ?? '';
    $st->bind_param('s', $ex);
    $st->execute();
    return (int) $st->get_result()->fetch_row()[0];
}

function dms_org_quota(): int
{
    global $conn;
    $r = $conn->query("SELECT v FROM dms_settings WHERE k = 'org_quota_bytes'")->fetch_row();
    return $r ? (int) $r[0] : 0;
}

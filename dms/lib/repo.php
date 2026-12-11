<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Repository layer. Pages and the API get folders and documents ONLY through these functions; each one checks
 * object-level permission before returning anything. A missing object and a forbidden object both end in
 * dms_not_found() (404), and the refusal is written to the audit log.
 */

function dms_deny(string $action, string $type, string $id, ?string $wsId = null): void
{
    $u = dms_current_user();
    dms_audit($action, $type, $id, $wsId, 'denied');
    if ($u) dms_denied_watch($u['id']);
    dms_not_found();
}

function dms_fetch_folder(string $id): ?array
{
    global $conn;
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_folders WHERE id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

function dms_fetch_doc(string $id): ?array
{
    global $conn;
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_documents WHERE id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** True when the folder or any ancestor is in the recycle bin. */
function dms_folder_in_bin(array $folder): bool
{
    global $conn;
    $ids = array_values(array_filter(explode('/', $folder['path'])));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT 1 FROM dms_folders WHERE id IN ($in) AND deleted_at IS NOT NULL LIMIT 1");
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    return (bool) $st->get_result()->fetch_row();
}

/** Folder the user may act on with $need bits; 404 otherwise. */
function dms_folder_for(array $u, $id, int $need = DMS_P_VIEW, bool $allowDeleted = false): array
{
    $f = is_string($id) ? dms_fetch_folder($id) : null;
    if (!$f) dms_deny('access_folder', 'folder', is_string($id) ? mb_substr($id, 0, 64) : '?');
    if (!$allowDeleted && dms_folder_in_bin($f)) dms_not_found();
    $bits = dms_folder_perms($u, $f);
    if (($bits & $need) !== $need) dms_deny('access_folder', 'folder', $f['id'], $f['workspace_id']);
    $f['perms'] = $bits;
    return $f;
}

/** Document (and its folder) the user may act on with $need bits; 404 otherwise. */
function dms_doc_for(array $u, $id, int $need = DMS_P_VIEW, bool $allowDeleted = false): array
{
    $d = is_string($id) ? dms_fetch_doc($id) : null;
    if (!$d) dms_deny('access_document', 'document', is_string($id) ? mb_substr($id, 0, 64) : '?');
    $f = dms_fetch_folder($d['folder_id']);
    if (!$f || $f['workspace_id'] !== $d['workspace_id']) dms_not_found();
    if (!$allowDeleted && ($d['deleted_at'] !== null || dms_folder_in_bin($f))) dms_not_found();
    $bits = dms_doc_perms($u, $d, $f);
    if (($bits & $need) !== $need) dms_deny('access_document', 'document', $d['id'], $d['workspace_id']);
    $d['perms'] = $bits;
    $d['folder'] = $f;
    return $d;
}

function dms_ws_root(string $wsId): ?array
{
    global $conn;
    $st = $conn->prepare('SELECT * FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL LIMIT 1');
    $st->bind_param('s', $wsId);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** Breadcrumb from root to this folder: [[id, name], …]. The root shows as the workspace name. */
function dms_breadcrumb(array $folder): array
{
    global $conn;
    $ids = array_values(array_filter(explode('/', $folder['path'])));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT id, name FROM dms_folders WHERE workspace_id = ? AND id IN ($in) ORDER BY depth");
    $st->bind_param('s' . str_repeat('s', count($ids)), $folder['workspace_id'], ...$ids);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/**
 * Folder listing: subfolders the user can VIEW (each checked; inheritance can be broken lower down) and documents.
 * Paginated; sorted by name, date or size.
 */
function dms_list_folder(array $u, array $folder, int $page = 1, string $sort = 'name', string $dir = 'asc', string $filter = ''): array
{
    global $conn, $DMS_CFG;
    $order = ['name' => 'name_lc', 'date' => 'updated_at', 'size' => 'size_bytes'][$sort] ?? 'name_lc';
    $dir = $dir === 'desc' ? 'DESC' : 'ASC';
    $lim = (int) $DMS_CFG['page_size'];
    $off = max(0, ($page - 1) * $lim);
    $like = '%' . addcslashes(mb_strtolower($filter), '%_\\') . '%';

    $st = $conn->prepare("SELECT id, name, created_at, inherit_perms, path, workspace_id, depth FROM dms_folders
                          WHERE workspace_id = ? AND parent_id = ? AND deleted_at IS NULL AND name_lc LIKE ? ORDER BY name_lc $dir");
    $st->bind_param('sss', $folder['workspace_id'], $folder['id'], $like);
    $st->execute();
    $folders = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $bits = dms_folder_perms($u, $c);
        if ($bits & DMS_P_VIEW) {
            $folders[] = ['id' => $c['id'], 'name' => $c['name'], 'created_at' => $c['created_at'],
                          'inherit_perms' => (int) $c['inherit_perms'], 'perms' => dms_perm_names($bits)];
        }
    }

    $st = $conn->prepare("SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND folder_id = ? AND deleted_at IS NULL AND name_lc LIKE ?");
    $st->bind_param('sss', $folder['workspace_id'], $folder['id'], $like);
    $st->execute();
    $total = (int) $st->get_result()->fetch_row()[0];

    $st = $conn->prepare("SELECT d.id, d.name, d.title, d.doc_number, d.doc_type, d.doc_date, d.tags, d.classification, d.status,
                                 d.size_bytes, d.updated_at, d.owner_id, d.locked_by, d.workspace_id, d.folder_id, d.deleted_at,
                                 u.name AS owner_name, (SELECT MAX(version_no) FROM dms_versions v WHERE v.document_id = d.id) AS version_no
                          FROM dms_documents d LEFT JOIN users u ON u.id = d.owner_id
                          WHERE d.workspace_id = ? AND d.folder_id = ? AND d.deleted_at IS NULL AND d.name_lc LIKE ?
                          ORDER BY d.$order $dir LIMIT ? OFFSET ?");
    $st->bind_param('sssii', $folder['workspace_id'], $folder['id'], $like, $lim, $off);
    $st->execute();
    $docs = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $bits = dms_doc_perms($u, $d, $folder);
        if (!($bits & DMS_P_VIEW)) continue;
        $d['perms'] = dms_perm_names($bits);
        $d['size'] = dms_bytes((int) $d['size_bytes']);
        $d['locked'] = $d['locked_by'] !== null;
        $d['locked_by_me'] = (int) $d['locked_by'] === $u['id'];
        $d['previewable'] = isset($GLOBALS['DMS_CFG']['previewable'][strtolower(pathinfo($d['name'], PATHINFO_EXTENSION))]) && in_array('PREVIEW', $d['perms'], true);
        unset($d['owner_id'], $d['locked_by'], $d['workspace_id'], $d['deleted_at']);
        $docs[] = $d;
    }
    return ['folders' => $folders, 'documents' => $docs, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $lim))];
}

/**
 * Search: name + metadata, ALWAYS permission-filtered per result. Only workspaces the user can read are queried,
 * so names from other workspaces never leave the database.
 */
function dms_search(array $u, string $q, ?string $wsId = null): array
{
    global $conn;
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $wsIds = array_column(dms_content_workspaces($u), 'id');
    if ($wsId !== null) $wsIds = in_array($wsId, $wsIds, true) ? [$wsId] : [];
    if (!$wsIds) return [];
    $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
    $in = implode(',', array_fill(0, count($wsIds), '?'));
    $st = $conn->prepare("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id
                          FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                          WHERE d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                            AND (d.name_lc LIKE ? OR LOWER(COALESCE(d.title,'')) LIKE ? OR LOWER(COALESCE(d.doc_number,'')) LIKE ?
                                 OR LOWER(COALESCE(d.tags,'')) LIKE ? OR LOWER(COALESCE(d.doc_type,'')) LIKE ?)
                          ORDER BY d.updated_at DESC LIMIT 300");
    $types = str_repeat('s', count($wsIds)) . 'sssss';
    $st->bind_param($types, ...array_merge($wsIds, [$like, $like, $like, $like, $like]));
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $folder = ['id' => $d['folder_id'], 'workspace_id' => $d['workspace_id'], 'path' => $d['path'], 'inherit_perms' => $d['inherit_perms']];
        if (dms_folder_in_bin($folder)) continue;
        $bits = dms_doc_perms($u, $d, $folder);
        if (!($bits & DMS_P_VIEW)) continue;
        $ws = dms_workspace($d['workspace_id']);
        $out[] = ['id' => $d['id'], 'workspace_id' => $d['workspace_id'], 'name' => $d['name'], 'title' => $d['title'], 'doc_number' => $d['doc_number'],
                  'classification' => $d['classification'], 'status' => $d['status'], 'size' => dms_bytes((int) $d['size_bytes']),
                  'updated_at' => $d['updated_at'], 'folder_id' => $d['folder_id'], 'folder_name' => $d['folder_name'],
                  'workspace' => $ws['project_code'] . ' / ' . $ws['department'], 'perms' => dms_perm_names($bits)];
        if (count($out) >= 100) break;
    }
    return $out;
}

/** Creates a workspace with its root folder and the department folder template. */
function dms_create_workspace(array $u, string $projectId, string $department, int $quota): string
{
    global $conn, $DMS_CFG;
    $wsId = dms_uuid4();
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('INSERT INTO dms_workspaces (id, project_id, department, quota_bytes) VALUES (?,?,?,?)');
        $st->bind_param('sssi', $wsId, $projectId, $department, $quota);
        $st->execute();
        $rootId = dms_uuid4();
        $path = '/' . $rootId . '/';
        $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,NULL,?,?,0,?)');
        $st->bind_param('ssssi', $rootId, $wsId, $department, $path, $u['id']);
        $st->execute();
        foreach ($DMS_CFG['folder_template'] as $name) {
            $fid = dms_uuid4();
            $fpath = $path . $fid . '/';
            $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,?,?,?,1,?)');
            $st->bind_param('sssssi', $fid, $wsId, $rootId, $name, $fpath, $u['id']);
            $st->execute();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $wsId;
}

/** Folder ids in the subtree (including itself). */
function dms_subtree_ids(array $folder): array
{
    global $conn;
    $like = addcslashes($folder['path'], '%_\\') . '%';
    $st = $conn->prepare('SELECT id FROM dms_folders WHERE workspace_id = ? AND path LIKE ?');
    $st->bind_param('ss', $folder['workspace_id'], $like);
    $st->execute();
    return array_column($st->get_result()->fetch_all(), 0);
}

/* ── purge (recycle bin → gone for good) ──────────────────────────────────────────────────────────────────────
 * Every purge decides under row locks, inside the transaction that deletes, whether the object is STILL in the
 * recycle bin. A restore that commits first wins (the purge changes nothing); a restore that comes later blocks on
 * the lock and then finds the rows gone. Blobs are shredded only after the commit.
 */

/** Counters of the last dms_purge_document / dms_purge_folder call in this process (for audit details). */
function dms_purge_last_stats(?array $set = null): array
{
    static $last = ['documents' => 0, 'folders' => 0, 'freed' => 0, 'folder_ids' => []];
    if ($set !== null) $last = $set;
    return $last;
}

/**
 * Inside an open transaction: locks and removes one document if the rule for $mode still holds.
 *   'self'   : the document itself is in the bin (and deleted before $olderThan when given)
 *   'folder' : its folder or an ancestor is in the bin
 *   'either' : one of the two
 * Returns null (nothing changed) or ['freed' => bytes, 'keys' => storage keys to shred after commit].
 */
function dms_purge_document_locked(mysqli $conn, string $docId, string $mode, ?string $olderThan = null): ?array
{
    // Only locking reads here: MariaDB's snapshot isolation refuses a locking read of a row changed after an earlier
    // plain read in the same transaction, and a plain read would also let us decide on stale data.
    $st = $conn->prepare('SELECT workspace_id, folder_id, (deleted_at IS NOT NULL AND (? IS NULL OR deleted_at < ?)) AS expired
                          FROM dms_documents WHERE id = ? FOR UPDATE');
    $st->bind_param('sss', $olderThan, $olderThan, $docId);
    $st->execute();
    $d = $st->get_result()->fetch_assoc();
    if (!$d) return null;

    $chainDeleted = false;
    if ($mode !== 'self') {
        // the folder and every ancestor, locked so a folder restore waits for this transaction
        $st = $conn->prepare('SELECT path FROM dms_folders WHERE id = ? FOR UPDATE');
        $st->bind_param('s', $d['folder_id']);
        $st->execute();
        $fr = $st->get_result()->fetch_row();
        if (!$fr) return null;
        $ids = array_values(array_filter(explode('/', (string) $fr[0])));
        if (!$ids) return null;
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $conn->prepare("SELECT id, deleted_at FROM dms_folders WHERE id IN ($in) FOR UPDATE");
        $st->bind_param(str_repeat('s', count($ids)), ...$ids);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $row) if ($row['deleted_at'] !== null) $chainDeleted = true;
    }
    $selfDeleted = (int) $d['expired'] === 1;
    $ok = match ($mode) { 'self' => $selfDeleted, 'folder' => $chainDeleted, default => $selfDeleted || $chainDeleted };
    if (!$ok) return null;

    $st = $conn->prepare('SELECT storage_key, size_bytes FROM dms_versions WHERE document_id = ? FOR UPDATE');
    $st->bind_param('s', $docId);
    $st->execute();
    $vers = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $freed = array_sum(array_map('intval', array_column($vers, 'size_bytes')));
    $st = $conn->prepare('DELETE FROM dms_documents WHERE id = ?');   // versions cascade
    $st->bind_param('s', $docId);
    $st->execute();
    if ($st->affected_rows !== 1) throw new RuntimeException('document row not deleted');
    $st = $conn->prepare('UPDATE dms_workspaces SET used_bytes = IF(used_bytes >= ?, used_bytes - ?, 0) WHERE id = ?');
    $st->bind_param('iis', $freed, $freed, $d['workspace_id']);
    $st->execute();
    return ['freed' => $freed, 'keys' => array_column($vers, 'storage_key')];
}

/**
 * Purges a document for good: blobs shredded, rows removed, space freed.
 * Re-checks under FOR UPDATE that the document is still in the recycle bin (or, with $viaFolder, that its folder
 * chain still is; with $olderThan, that it was deleted before that time). Otherwise returns 0 and changes nothing.
 * On success returns the bytes freed (at least 1, so 0 always means "not purged").
 * Legacy call form dms_purge_document(array $doc) is still accepted: purged if the document or its folder chain
 * is in the bin.
 */
function dms_purge_document(mysqli|array $conn, ?string $docId = null, bool $viaFolder = false, ?string $olderThan = null): int
{
    $mode = $viaFolder ? 'folder' : 'self';
    if (is_array($conn)) {
        $docId = (string) ($conn['id'] ?? '');
        $conn = $GLOBALS['conn'];
        $mode = 'either';
    }
    dms_purge_last_stats(['documents' => 0, 'folders' => 0, 'freed' => 0, 'folder_ids' => []]);
    if ($docId === null || !dms_is_uuid($docId)) return 0;
    $conn->begin_transaction();
    try {
        $r = dms_purge_document_locked($conn, $docId, $mode, $olderThan);
        if ($r === null) { $conn->rollback(); return 0; }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    foreach ($r['keys'] as $k) dms_delete_blob($k);   // crypto-shred after the rows are gone
    dms_purge_last_stats(['documents' => 1, 'folders' => 0, 'freed' => $r['freed'], 'folder_ids' => []]);
    return max(1, $r['freed']);
}

/**
 * Purges a folder in the recycle bin with its whole subtree (every document, then the folders deepest first),
 * in one transaction with the top folder locked.
 * Returns -1 and changes nothing when the folder is no longer in the bin (restored), or was deleted at or after
 * $olderThanUtc (same clock as deleted_at). Returns 0 when the folder does not exist (already purged).
 * Otherwise returns the number of documents purged; dms_purge_last_stats() has folders and bytes freed.
 */
function dms_purge_folder(mysqli $conn, string $folderId, ?string $olderThanUtc = null): int
{
    dms_purge_last_stats(['documents' => 0, 'folders' => 0, 'freed' => 0, 'folder_ids' => []]);
    if (!dms_is_uuid($folderId)) return 0;
    $keys = [];
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('SELECT workspace_id, path, deleted_at, (deleted_at IS NOT NULL AND (? IS NULL OR deleted_at < ?)) AS expired
                              FROM dms_folders WHERE id = ? FOR UPDATE');
        $st->bind_param('sss', $olderThanUtc, $olderThanUtc, $folderId);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f) { $conn->rollback(); return 0; }
        if ((int) $f['expired'] !== 1) { $conn->rollback(); return -1; }

        $like = addcslashes($f['path'], '%_\\') . '%';
        $st = $conn->prepare('SELECT id FROM dms_folders WHERE workspace_id = ? AND path LIKE ? ORDER BY depth DESC, id FOR UPDATE');
        $st->bind_param('ss', $f['workspace_id'], $like);
        $st->execute();
        $order = array_column($st->get_result()->fetch_all(), 0);

        $in = implode(',', array_fill(0, count($order), '?'));
        $st = $conn->prepare("SELECT id FROM dms_documents WHERE folder_id IN ($in) ORDER BY id FOR UPDATE");
        $st->bind_param(str_repeat('s', count($order)), ...$order);
        $st->execute();
        $docIds = array_column($st->get_result()->fetch_all(), 0);

        $freed = 0;
        foreach ($docIds as $did) {
            $r = dms_purge_document_locked($conn, $did, 'folder');
            if ($r === null) throw new RuntimeException("document $did in the folder could not be purged");
            $freed += $r['freed'];
            array_push($keys, ...$r['keys']);
        }
        $del = $conn->prepare('DELETE FROM dms_folders WHERE id = ? AND workspace_id = ?');   // ACL rows cascade
        foreach ($order as $fid) { $del->bind_param('ss', $fid, $f['workspace_id']); $del->execute(); }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    foreach ($keys as $k) dms_delete_blob($k);
    dms_purge_last_stats(['documents' => count($docIds), 'folders' => count($order), 'freed' => $freed, 'folder_ids' => $order]);
    return count($docIds);
}

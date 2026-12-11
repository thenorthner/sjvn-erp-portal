<?php
/*
 * DMS content API (JSON). One endpoint, ?action=…
 * Every action: signed-in user (fresh roles from DB) → CSRF on POST → object-level permission check through the
 * repository layer (404 for anything not visible) → work → audit row.
 */
require __DIR__ . '/dms/bootstrap.php';

$u = dms_require_user(true);
$action = (string) ($_GET['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

const DMS_GET_ACTIONS  = ['workspaces', 'list', 'doc', 'search', 'download', 'preview', 'recycle', 'quota', 'notifications',
                          'acl', 'members', 'doc_history', 'upload_check'];
const DMS_POST_ACTIONS = ['mkdir', 'rename_folder', 'move_folder', 'delete_folder', 'upload', 'update_meta', 'rename_doc',
                          'move_doc', 'delete_doc', 'restore', 'purge', 'checkout', 'checkin', 'restore_version',
                          'acl_set', 'acl_remove', 'set_inherit', 'member_add', 'member_remove', 'transfer_ownership',
                          'notif_read'];

if (in_array($action, DMS_POST_ACTIONS, true)) {
    if (!$isPost) dms_json(['error' => 'Use POST.'], 405);
    dms_check_csrf();
} elseif (in_array($action, DMS_GET_ACTIONS, true)) {
    if ($isPost && $action !== 'upload_check') dms_json(['error' => 'Use GET.'], 405);
} else {
    dms_json(['error' => 'Unknown action.'], 400);
}

$in = $isPost ? dms_input() : $_GET;
$str = static fn(string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';

/* Audit timestamps are stored in UTC (UTC_TIMESTAMP(6)); they leave the API as ISO-8601 with a Z suffix. */
$utcIso = static function ($ts): ?string {
    if (!is_string($ts) || $ts === '') return null;
    try { return (new DateTimeImmutable($ts, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'); } catch (Throwable $e) { return null; }
};
/* Tells the project's Project Admins and every Dept Admin of its workspaces about a role grant made by an IT
   Super Admin, so a grant to a second identity of the admin cannot happen unseen. */
$notifyProjectStaff = static function (string $projectId, string $msg, array $skip = []) use ($conn): void {
    $st = $conn->prepare("SELECT DISTINCT r.user_id FROM dms_role_assignments r LEFT JOIN dms_workspaces w ON w.id = r.workspace_id
                          WHERE (r.role = 'project_admin' AND r.project_id = ?) OR (r.role = 'dept_admin' AND w.project_id = ?)");
    $st->bind_param('ss', $projectId, $projectId);
    $st->execute();
    foreach ($st->get_result()->fetch_all() as $r) {
        if (!in_array((int) $r[0], $skip, true)) dms_notify((int) $r[0], 'access', $msg);
    }
};

try {
    switch ($action) {

    /* ── browse ─────────────────────────────────────────────────── */
    case 'workspaces': {
        $out = [];
        foreach (dms_content_workspaces($u) as $w) {
            $root = dms_ws_root($w['id']);
            $role = dms_ws_role($u, $w['id']);
            $out[] = ['id' => $w['id'], 'project_code' => $w['project_code'], 'project_name' => $w['project_name'],
                      'department' => $w['department'], 'root_id' => $root['id'] ?? null, 'role' => $role ?? $w['access'],
                      'read_only' => $w['status'] !== 'active' || $w['project_status'] !== 'active',
                      'quota' => $role === 'dept_admin' || $role === 'contributor' ? ['used' => (int) $w['used_bytes'], 'total' => (int) $w['quota_bytes']] : null];
        }
        dms_json(['workspaces' => $out, 'user' => ['name' => $u['name'], 'is_super' => $u['is_super']]]);
    }

    case 'list': {
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_VIEW);
        $page = max(1, (int) ($in['page'] ?? 1));
        $res = dms_list_folder($u, $f, $page, $str('sort') ?: 'name', $str('dir') ?: 'asc', mb_substr($str('filter'), 0, 100));
        $ws = dms_workspace($f['workspace_id']);
        $res['folder'] = ['id' => $f['id'], 'name' => $f['parent_id'] === null ? $ws['department'] : $f['name'], 'is_root' => $f['parent_id'] === null,
                          'inherit_perms' => (int) $f['inherit_perms'], 'perms' => dms_perm_names($f['perms']), 'depth' => (int) $f['depth']];
        // ancestors the user cannot VIEW (inheritance broken, deny) show no name and no id
        $res['breadcrumb'] = [];
        foreach (dms_breadcrumb($f) as $i => $c) {
            $full = $c['id'] === $f['id'] ? $f : dms_fetch_folder($c['id']);
            $can = $c['id'] === $f['id'] || ($full && (dms_folder_perms($u, $full) & DMS_P_VIEW));
            $res['breadcrumb'][] = $can ? ['id' => $c['id'], 'name' => $i === 0 ? $ws['department'] : $c['name']] : ['id' => null, 'name' => '…'];
        }
        $res['workspace'] = ['id' => $ws['id'], 'label' => $ws['project_code'] . ' / ' . $ws['department'], 'role' => dms_ws_role($u, $ws['id']),
                             'read_only' => $ws['status'] !== 'active' || $ws['project_status'] !== 'active'];
        dms_audit('list', 'folder', $f['id'], $f['workspace_id']);
        dms_json($res);
    }

    case 'doc': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        $st = $conn->prepare('SELECT v.id, v.version_no, v.size_bytes, v.sha256, v.scan_status, v.created_at, u.name AS uploaded_by
                              FROM dms_versions v LEFT JOIN users u ON u.id = v.uploaded_by WHERE v.document_id = ? ORDER BY v.version_no DESC');
        $st->bind_param('s', $d['id']);
        $st->execute();
        // the hash identifies the content exactly: only someone who may download the file may see it. The Dept Admin
        // always may (they review quarantined and scanning files, which nobody can download while in that state).
        $canHash = dms_ws_role($u, $d['workspace_id']) === 'dept_admin' || ($d['perms'] & DMS_P_DOWNLOAD);
        $vers = array_map(static function ($v) use ($canHash) {
            $v['size'] = dms_bytes((int) $v['size_bytes']);
            if (!$canHash) unset($v['sha256']);
            return $v;
        }, $st->get_result()->fetch_all(MYSQLI_ASSOC));
        $owner = null;
        if ($d['owner_id']) { $o = $conn->query('SELECT name, employee_id FROM users WHERE id = ' . (int) $d['owner_id'])->fetch_assoc(); $owner = $o; }
        $locker = null;
        if ($d['locked_by']) { $l = $conn->query('SELECT name FROM users WHERE id = ' . (int) $d['locked_by'])->fetch_assoc(); $locker = $l['name'] ?? null; }
        dms_audit('view', 'document', $d['id'], $d['workspace_id']);
        dms_json(['document' => [
            'id' => $d['id'], 'name' => $d['name'], 'title' => $d['title'], 'doc_number' => $d['doc_number'], 'doc_type' => $d['doc_type'],
            'doc_date' => $d['doc_date'], 'tags' => $d['tags'], 'classification' => $d['classification'], 'status' => $d['status'],
            'size' => dms_bytes((int) $d['size_bytes']), 'created_at' => $d['created_at'], 'updated_at' => $d['updated_at'],
            'owner' => $owner, 'locked_by' => $locker, 'locked_by_me' => (int) $d['locked_by'] === $u['id'],
            'folder_id' => $d['folder_id'], 'perms' => dms_perm_names($d['perms']),
            'previewable' => isset($DMS_CFG['previewable'][strtolower(pathinfo($d['name'], PATHINFO_EXTENSION))]),
        ], 'versions' => $vers]);
    }

    case 'search': {
        $ws = $str('workspace_id');
        $res = dms_search($u, mb_substr($str('q'), 0, 100), dms_is_uuid($ws) ? $ws : null);
        dms_audit('search', null, null, dms_is_uuid($ws) ? $ws : null, 'success', 'q=' . mb_substr($str('q'), 0, 100) . ' hits=' . count($res));
        dms_json(['results' => $res]);
    }

    case 'download':
    case 'preview': {
        $need = $action === 'download' ? DMS_P_DOWNLOAD : DMS_P_PREVIEW;
        $d = dms_doc_for($u, $str('id'), $need);
        $ext = strtolower(pathinfo($d['name'], PATHINFO_EXTENSION));
        if ($action === 'preview' && !isset($DMS_CFG['previewable'][$ext])) dms_json(['error' => 'This file type has no preview. Download it instead.'], 415);

        // rate limit + anomaly alert on bulk downloading
        $w = (int) $DMS_CFG['dl_window_s'];
        $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND action IN ('download','preview') AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? SECOND");
        $st->bind_param('ii', $u['id'], $w);
        $st->execute();
        $n = (int) $st->get_result()->fetch_row()[0];
        if ($n >= (int) $DMS_CFG['dl_limit']) {
            dms_audit($action, 'document', $d['id'], $d['workspace_id'], 'denied', 'rate limit');
            if ($n === (int) $DMS_CFG['dl_limit']) {
                foreach ($conn->query("SELECT id FROM users WHERE role = 'admin'")->fetch_all() as $a) {
                    dms_notify((int) $a[0], 'security_alert', "{$u['name']} ({$u['employee_id']}) hit the download limit: $n files in " . intdiv($w, 60) . ' minutes.');
                }
            }
            dms_json(['error' => 'Too many files opened in a short time. Wait a few minutes and try again.'], 429);
        }

        $vid = $str('version_id');
        $verId = $vid !== '' ? $vid : (string) $d['current_version_id'];
        $st = $conn->prepare('SELECT * FROM dms_versions WHERE id = ? AND document_id = ?');
        $st->bind_param('ss', $verId, $d['id']);
        $st->execute();
        $v = $st->get_result()->fetch_assoc();
        if (!$v || in_array($v['scan_status'], ['pending', 'infected'], true)) dms_not_found();

        dms_audit($action, 'document', $d['id'], $d['workspace_id'], 'success', 'v' . $v['version_no'] . ($d['perms'] && dms_ws_role($u, $d['workspace_id']) === null ? ' [' . (dms_break_glass_active($u, $d['workspace_id']) ? 'BREAK-GLASS' : 'policy') . ']' : ''));
        if (dms_ws_role($u, $d['workspace_id']) === null && dms_break_glass_active($u, $d['workspace_id'])) {
            // break-glass reads are told to the owning Dept Admins every time
            $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
            $st->bind_param('s', $d['workspace_id']);
            $st->execute();
            foreach ($st->get_result()->fetch_all() as $r) dms_notify((int) $r[0], 'break_glass', "{$u['name']} (IT) opened \"{$d['name']}\" under break-glass access.");
        }

        // Headers go out only once the first chunk has been decrypted and authenticated: a missing or tampered
        // blob is answered with a clean 500 and not one plaintext byte. (A later chunk failing stops the stream
        // short of Content-Length, so the browser reports the download as failed.)
        $fname = $d['name'];
        $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $fname);
        $sent = false;
        $sendHeaders = static function () use ($action, $v, $fname, $ascii, $ext, $DMS_CFG) {
            while (ob_get_level()) ob_end_clean();
            header_remove('X-Frame-Options');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store, private');
            header('Content-Length: ' . (int) $v['size_bytes']);
            if ($action === 'download') {
                header('Content-Type: application/octet-stream');
                header("Content-Disposition: attachment; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($fname));
                header("Content-Security-Policy: default-src 'none'; sandbox");
            } else {
                header('Content-Type: ' . $DMS_CFG['previewable'][$ext]);
                header("Content-Disposition: inline; filename=\"$ascii\"");
                header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; frame-ancestors 'self'");
                header('X-Frame-Options: SAMEORIGIN');
            }
        };
        try {
            dms_stream_file($v, static function (string $c) use (&$sent, $sendHeaders) {
                if (!$sent) { $sendHeaders(); $sent = true; }
                echo $c;
                flush();
            });
        } catch (Throwable $e) {
            error_log('[dms] stream ' . $d['id'] . ': ' . $e->getMessage());
            try {
                dms_audit($action, 'document', $d['id'], $d['workspace_id'], 'error', 'integrity: ' . $e->getMessage());
                foreach ($conn->query("SELECT id FROM users WHERE role = 'admin'")->fetch_all() as $a) {
                    dms_notify((int) $a[0], 'security_alert', "Stored file failed its integrity check (document {$d['id']}). Possible tampering or storage fault.");
                }
            } catch (Throwable $x) {}
            if (!$sent) dms_json(['error' => 'This file failed its integrity check and was not sent. IT has been told.'], 500);
        }
        exit;
    }

    case 'recycle': {
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws) dms_not_found();
        $root = dms_ws_root($wsId);
        $rootPerms = dms_folder_perms($u, $root);
        if (!($rootPerms & DMS_P_VIEW)) dms_deny('recycle_view', 'workspace', $wsId, $wsId);
        $isDA = dms_ws_role($u, $wsId) === 'dept_admin';
        // Dept Admin sees the whole bin; a contributor sees only what they deleted.
        $who = $isDA ? '' : ' AND deleted_by = ' . (int) $u['id'];
        $whoD = $isDA ? '' : ' AND d.deleted_by = ' . (int) $u['id'];
        $st = $conn->prepare("SELECT id, name, path, deleted_at, deleted_by FROM dms_folders WHERE workspace_id = ? AND deleted_at IS NOT NULL$who ORDER BY deleted_at DESC LIMIT 500");
        $st->bind_param('s', $wsId);
        $st->execute();
        $folders = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st = $conn->prepare("SELECT d.id, d.name, d.size_bytes, d.deleted_at, d.folder_id, f.name AS folder_name FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                              WHERE d.workspace_id = ? AND d.deleted_at IS NOT NULL$whoD ORDER BY d.deleted_at DESC LIMIT 500");
        $st->bind_param('s', $wsId);
        $st->execute();
        $docs = array_map(static function ($d) { $d['size'] = dms_bytes((int) $d['size_bytes']); return $d; }, $st->get_result()->fetch_all(MYSQLI_ASSOC));
        foreach ($folders as &$f) { unset($f['path']); } unset($f);
        dms_json(['folders' => $folders, 'documents' => $docs, 'can_restore' => (bool) ($rootPerms & DMS_P_RESTORE), 'can_purge' => $isDA,
                  'retention_days' => $DMS_CFG['recycle_days']]);
    }

    case 'quota': {
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        $role = $ws ? dms_ws_role($u, $wsId) : null;
        if (!$ws || !in_array($role, ['dept_admin', 'contributor'], true) && !dms_is_project_admin($u, $ws['project_id']) && !$u['is_super']) dms_not_found();
        $out = ['used' => (int) $ws['used_bytes'], 'reserved' => (int) $ws['reserved_bytes'], 'total' => (int) $ws['quota_bytes'],
                'remaining' => dms_quota_remaining($ws), 'max_upload' => $DMS_CFG['max_upload_bytes']];
        if ($role === 'dept_admin' || dms_is_project_admin($u, $ws['project_id']) || $u['is_super']) {
            $st = $conn->prepare('SELECT name, size_bytes FROM dms_documents WHERE workspace_id = ? ORDER BY size_bytes DESC LIMIT 10');
            $st->bind_param('s', $wsId);
            $st->execute();
            // names are content: only the Dept Admin sees them
            $out['largest'] = $role === 'dept_admin' ? array_map(static fn($r) => ['name' => $r['name'], 'size' => dms_bytes((int) $r['size_bytes'])], $st->get_result()->fetch_all(MYSQLI_ASSOC)) : null;
        }
        dms_json($out);
    }

    case 'notifications': {
        $st = $conn->prepare('SELECT id, kind, message, is_read, created_at FROM dms_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50');
        $st->bind_param('i', $u['id']);
        $st->execute();
        dms_json(['notifications' => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
    }

    case 'notif_read': {
        $st = $conn->prepare('UPDATE dms_notifications SET is_read = 1 WHERE user_id = ?');
        $st->bind_param('i', $u['id']);
        $st->execute();
        dms_json(['ok' => true]);
    }

    /* ── upload ─────────────────────────────────────────────────── */
    case 'upload_check': {
        // Pre-flight before the browser sends any bytes: permission, size, type, quota, name clash.
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_UPLOAD);
        $size = (int) ($in['size'] ?? 0);
        $name = dms_clean_name($str('name'), 200);
        $ws = dms_workspace($f['workspace_id']);
        if ($name === null) dms_json(['ok' => false, 'error' => 'The file name has characters that are not allowed.']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($DMS_CFG['allowed_types'][$ext])) dms_json(['ok' => false, 'error' => "Files of type .$ext are not allowed."]);
        if ($size <= 0 || $size > $DMS_CFG['max_upload_bytes']) dms_json(['ok' => false, 'error' => 'The file is larger than ' . dms_bytes($DMS_CFG['max_upload_bytes']) . '.']);
        if ($size > dms_quota_remaining($ws)) dms_json(['ok' => false, 'error' => 'Not enough storage left in this department (' . dms_bytes(dms_quota_remaining($ws)) . ' free).', 'quota' => true]);
        $st = $conn->prepare('SELECT id FROM dms_documents WHERE folder_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
        $st->bind_param('ss', $f['id'], $name);
        $st->execute();
        $ex = $st->get_result()->fetch_row();
        dms_json(['ok' => true, 'exists' => $ex ? $ex[0] : null]);
    }

    case 'upload': {
        $asVersionOf = $str('document_id');     // set → upload as a new version of this document
        if ($asVersionOf !== '') {
            $doc = dms_doc_for($u, $asVersionOf, DMS_P_NEW_VERSION | DMS_P_VIEW);
            $f = $doc['folder'];
            $wsBits = dms_folder_perms($u, $f);
            if (!($wsBits & DMS_P_UPLOAD) && !($doc['perms'] & DMS_P_NEW_VERSION)) dms_deny('upload', 'document', $doc['id'], $doc['workspace_id']);
        } else {
            $doc = null;
            $f = dms_folder_for($u, $str('folder_id'), DMS_P_UPLOAD);
        }
        $ws = dms_workspace($f['workspace_id']);
        if ($ws['status'] !== 'active' || $ws['project_status'] !== 'active') dms_json(['error' => 'This workspace is read-only.'], 409);
        if (empty($_FILES['file'])) dms_json(['error' => 'No file was received. The file may be larger than the server allows.'], 400);

        $val = dms_validate_upload($_FILES['file']);
        if (!$val['ok']) {
            dms_audit('upload', 'folder', $f['id'], $f['workspace_id'], 'denied', 'validation: ' . $val['error']);
            dms_json(['error' => $val['error']], 422);
        }
        if ($doc && strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION)) !== $val['ext']) {
            dms_json(['error' => 'A new version must be the same file type as the document (.' . strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION)) . ').'], 422);
        }
        if (!$doc) {
            $st = $conn->prepare('SELECT id FROM dms_documents WHERE folder_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
            $st->bind_param('ss', $f['id'], $val['name']);
            $st->execute();
            if ($ex = $st->get_result()->fetch_row()) {
                dms_json(['error' => "A file named \"{$val['name']}\" is already in this folder. Upload it as a new version or rename it first.", 'conflict' => true, 'document_id' => $ex[0]], 409);
            }
        }

        $size = $val['size'];
        if (!dms_quota_reserve($ws['id'], $size)) {
            dms_audit('upload', 'folder', $f['id'], $ws['id'], 'denied', 'quota full');
            dms_json(['error' => 'Not enough storage left in this department. Ask your Dept Admin to free space or request more.', 'quota' => true], 413);
        }
        // The reservation is released exactly once: on commit it becomes used space; on any other exit — an error,
        // an early answer, or a fatal error (memory, timeout) that skips catch blocks — the shutdown hook frees it.
        $resv = ['open' => true];
        $releaseResv = static function () use (&$resv, $ws, $size) {
            if ($resv['open']) { $resv['open'] = false; try { dms_quota_release($ws['id'], $size); } catch (Throwable $e) {} }
        };
        register_shutdown_function($releaseResv);
        $stored = null;
        $committed = false;
        try {
            $scan = dms_av_scan($_FILES['file']['tmp_name']);
            if ($scan === 'infected') {
                $releaseResv();
                dms_audit('upload', 'folder', $f['id'], $ws['id'], 'denied', 'antivirus: infected: ' . $val['name']);
                $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
                $st->bind_param('s', $ws['id']);
                $st->execute();
                foreach ($st->get_result()->fetch_all() as $r) dms_notify((int) $r[0], 'security_alert', "Antivirus blocked an upload by {$u['name']}: \"{$val['name']}\".");
                dms_json(['error' => 'The antivirus scan found a threat. The file was not stored.'], 422);
            }
            $available = $scan === 'clean' || ($scan === 'not_scanned' && !$DMS_CFG['av_required']);
            $scanStatus = $scan === 'clean' ? 'clean' : ($available ? 'not_scanned' : 'pending');

            $stored = dms_store_file($_FILES['file']['tmp_name']);   // [key, wrapped_dek, sha256, size]
            $sha = $stored[2];

            $beforeUsed = (int) $ws['used_bytes'];
            $conn->begin_transaction();
            $verId = dms_uuid4();
            if ($doc) {
                $docId = $doc['id'];
                // lock the document: it must still be alive (a purge may have raced this upload)
                $st = $conn->prepare('SELECT status, deleted_at FROM dms_documents WHERE id = ? FOR UPDATE');
                $st->bind_param('s', $docId);
                $st->execute();
                $live = $st->get_result()->fetch_assoc();
                if (!$live || $live['deleted_at'] !== null) throw new DomainException('gone');
                $st = $conn->prepare('SELECT COALESCE(MAX(version_no),0)+1 FROM dms_versions WHERE document_id = ? FOR UPDATE');
                $st->bind_param('s', $docId);
                $st->execute();
                $vno = (int) $st->get_result()->fetch_row()[0];
            } else {
                $docId = dms_uuid4();
                $vno = 1;
                $title = mb_substr(trim($str('title')), 0, 250) ?: null;
                $cls = in_array($str('classification'), ['public', 'internal', 'confidential', 'restricted'], true) ? $str('classification') : 'internal';
                $st = $conn->prepare('INSERT INTO dms_documents (id, workspace_id, folder_id, name, title, classification, owner_id, status) VALUES (?,?,?,?,?,?,?,?)');
                $status = $available ? 'available' : 'scanning';
                $st->bind_param('ssssssis', $docId, $ws['id'], $f['id'], $val['name'], $title, $cls, $u['id'], $status);
                $st->execute();
            }
            $st = $conn->prepare('INSERT INTO dms_versions (id, document_id, workspace_id, version_no, storage_key, size_bytes, sha256, mime, ext, wrapped_dek, scan_status, uploaded_by)
                                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->bind_param('sssisisssssi', $verId, $docId, $ws['id'], $vno, $stored[0], $size, $sha, $val['mime'], $val['ext'], $stored[1], $scanStatus, $u['id']);
            $st->execute();
            if ($available) {
                // a quarantined document stays quarantined until the Dept Admin reviews it
                $st = $conn->prepare("UPDATE dms_documents SET current_version_id = ?, size_bytes = ?, status = IF(status = 'quarantined', 'quarantined', 'available') WHERE id = ?");
                $st->bind_param('sis', $verId, $size, $docId);
                $st->execute();
            }
            dms_quota_commit($ws['id'], $size);
            $conn->commit();
            $committed = true;
            $resv['open'] = false;
        } catch (Throwable $e) {
            if (!$committed) {
                try { $conn->rollback(); } catch (Throwable $x) {}
                if ($stored) dms_delete_blob($stored[0]);
                $releaseResv();
            }
            if ($e instanceof DomainException) dms_not_found();
            throw $e;
        }

        // after the commit: failures here are logged, never undo the stored file
        $dupOut = null;
        try {
            dms_audit($doc ? 'new_version' : 'upload', 'document', $docId, $ws['id'], 'success',
                      $val['name'] . ' v' . $vno . ' ' . $size . 'B sha256=' . $sha . ' av=' . $scanStatus);
            dms_quota_thresholds($ws['id'], $beforeUsed);
            // duplicate hint only for a document the uploader may download anyway (no content oracle)
            $st = $conn->prepare('SELECT DISTINCT v.document_id FROM dms_versions v JOIN dms_documents d ON d.id = v.document_id
                                  WHERE v.workspace_id = ? AND v.sha256 = ? AND d.deleted_at IS NULL AND d.id <> ? LIMIT 20');
            $st->bind_param('sss', $ws['id'], $sha, $docId);
            $st->execute();
            foreach ($st->get_result()->fetch_all() as $r) {
                $dd = dms_fetch_doc($r[0]);
                $df = $dd ? dms_fetch_folder($dd['folder_id']) : null;
                if ($df && !dms_folder_in_bin($df) && (dms_doc_perms($u, $dd, $df) & DMS_P_DOWNLOAD)) { $dupOut = ['id' => $dd['id'], 'name' => $dd['name']]; break; }
            }
        } catch (Throwable $e) {
            error_log('[dms] upload post-commit: ' . $e->getMessage());
        }
        dms_json(['ok' => true, 'document_id' => $docId, 'version' => $vno, 'status' => $available ? 'available' : 'scanning',
                  'scan' => $scanStatus, 'duplicate_of' => $dupOut]);
    }

    /* ── folders ────────────────────────────────────────────────── */
    case 'mkdir': {
        $p = dms_folder_for($u, $str('parent_id'), DMS_P_CREATE_FOLDER);
        $name = dms_clean_name($str('name'));
        if ($name === null) dms_json(['error' => 'Folder names cannot be empty, longer than 120 characters, or contain / \\ : * ? " < > |.'], 422);
        if ((int) $p['depth'] + 1 > $DMS_CFG['max_folder_depth']) dms_json(['error' => 'Folders cannot be nested more than ' . $DMS_CFG['max_folder_depth'] . ' levels deep.'], 422);
        $id = dms_uuid4();
        $path = $p['path'] . $id . '/';
        $depth = (int) $p['depth'] + 1;
        try {
            $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,?,?,?,?,?)');
            $st->bind_param('sssssii', $id, $p['workspace_id'], $p['id'], $name, $path, $depth, $u['id']);
            $st->execute();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) dms_json(['error' => "A folder named \"$name\" already exists here."], 409);
            throw $e;
        }
        dms_audit('create_folder', 'folder', $id, $p['workspace_id'], 'success', $name);
        dms_json(['ok' => true, 'id' => $id]);
    }

    case 'rename_folder': {
        $f = dms_folder_for($u, $str('id'), DMS_P_RENAME);
        if ($f['parent_id'] === null) dms_json(['error' => 'The department root folder cannot be renamed.'], 422);
        if (dms_ws_role($u, $f['workspace_id']) !== 'dept_admin' && (int) $f['created_by'] !== $u['id']) {
            dms_json(['error' => 'You can rename only folders you created. Ask your Dept Admin.'], 403);
        }
        $name = dms_clean_name($str('name'));
        if ($name === null) dms_json(['error' => 'That folder name is not allowed.'], 422);
        try {
            $st = $conn->prepare('UPDATE dms_folders SET name = ? WHERE id = ?');
            $st->bind_param('ss', $name, $f['id']);
            $st->execute();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) dms_json(['error' => "A folder named \"$name\" already exists here."], 409);
            throw $e;
        }
        dms_audit('rename', 'folder', $f['id'], $f['workspace_id'], 'success', $f['name'] . ' → ' . $name);
        dms_json(['ok' => true]);
    }

    case 'move_folder': {
        $f = dms_folder_for($u, $str('id'), DMS_P_MOVE);
        $t = dms_folder_for($u, $str('target_id'), DMS_P_CREATE_FOLDER);
        if ($f['parent_id'] === null) dms_json(['error' => 'The department root folder cannot be moved.'], 422);
        if ($t['workspace_id'] !== $f['workspace_id']) dms_not_found();     // never across workspaces
        // A move changes which permissions the whole subtree inherits (it can take it out from under a role deny),
        // so it is Dept Admin only, like role entries and inheritance. Delegated MANAGE_PERMISSIONS is not enough.
        if (dms_ws_role($u, $f['workspace_id']) !== 'dept_admin') {
            dms_audit('move', 'folder', $f['id'], $f['workspace_id'], 'denied', 'not Dept Admin, to ' . $t['id']);
            dms_json(['error' => 'Moving a folder changes its permissions. Ask your Dept Admin to move it.'], 403);
        }
        if (str_starts_with($t['path'], $f['path'])) dms_json(['error' => 'A folder cannot be moved into itself.'], 422);
        if ($t['id'] === $f['parent_id']) dms_json(['ok' => true]);
        $like = addcslashes($f['path'], '%_\\') . '%';
        $st = $conn->prepare('SELECT MAX(depth) FROM dms_folders WHERE workspace_id = ? AND path LIKE ?');
        $st->bind_param('ss', $f['workspace_id'], $like);
        $st->execute();
        $maxDepth = (int) $st->get_result()->fetch_row()[0];
        $delta = ((int) $t['depth'] + 1) - (int) $f['depth'];
        if ($maxDepth + $delta > $DMS_CFG['max_folder_depth']) dms_json(['error' => 'Moving it there would nest folders more than ' . $DMS_CFG['max_folder_depth'] . ' levels deep.'], 422);
        $newPrefix = $t['path'] . $f['id'] . '/';
        $oldLen = strlen($f['path']);
        $conn->begin_transaction();
        try {
            $st = $conn->prepare('UPDATE dms_folders SET parent_id = ? WHERE id = ?');
            $st->bind_param('ss', $t['id'], $f['id']);
            $st->execute();
            $st = $conn->prepare('UPDATE dms_folders SET path = CONCAT(?, SUBSTRING(path, ?)), depth = depth + ? WHERE workspace_id = ? AND path LIKE ?');
            $from = $oldLen + 1;
            $st->bind_param('siiss', $newPrefix, $from, $delta, $f['workspace_id'], $like);
            $st->execute();
            $conn->commit();
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            if ($e->getCode() === 1062) dms_json(['error' => 'The target folder already has a folder with this name.'], 409);
            throw $e;
        }
        // permissions are evaluated from the path on every request, so inherited rights follow the new location at once
        dms_audit('move', 'folder', $f['id'], $f['workspace_id'], 'success', 'to ' . $t['id']);
        dms_json(['ok' => true]);
    }

    case 'delete_folder': {
        $f = dms_folder_for($u, $str('id'), DMS_P_DELETE);
        if ($f['parent_id'] === null) dms_json(['error' => 'The department root folder cannot be deleted.'], 422);
        $isDA = dms_ws_role($u, $f['workspace_id']) === 'dept_admin';
        $ids = dms_subtree_ids($f);
        if (!$isDA) {
            // a Contributor may delete only an empty folder they created
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $conn->prepare("SELECT COUNT(*) FROM dms_documents WHERE folder_id IN ($in) AND deleted_at IS NULL");
            $st->bind_param(str_repeat('s', count($ids)), ...$ids);
            $st->execute();
            if ((int) $f['created_by'] !== $u['id'] || count($ids) > 1 || (int) $st->get_result()->fetch_row()[0] > 0) {
                dms_json(['error' => 'You can delete only empty folders you created. Ask your Dept Admin.'], 403);
            }
        }
        // legal hold / checked-out files block deletion
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $conn->prepare("SELECT COUNT(*) FROM dms_documents WHERE folder_id IN ($in) AND deleted_at IS NULL AND locked_by IS NOT NULL");
        $st->bind_param(str_repeat('s', count($ids)), ...$ids);
        $st->execute();
        if ((int) $st->get_result()->fetch_row()[0] > 0) dms_json(['error' => 'A file in this folder is checked out. It must be checked in first.'], 409);
        $st = $conn->prepare('UPDATE dms_folders SET deleted_at = NOW(), deleted_by = ? WHERE id = ?');
        $st->bind_param('is', $u['id'], $f['id']);
        $st->execute();
        dms_audit('delete', 'folder', $f['id'], $f['workspace_id'], 'success', $f['name'] . ' (' . count($ids) . ' folders to recycle bin)');
        dms_json(['ok' => true]);
    }

    case 'set_inherit': {
        $f = dms_folder_for($u, $str('id'), DMS_P_MANAGE_PERMISSIONS);
        // breaking or restoring inheritance changes what every role gets in the subtree: Dept Admin only
        if (dms_ws_role($u, $f['workspace_id']) !== 'dept_admin') {
            dms_audit('permission_change', 'folder', $f['id'], $f['workspace_id'], 'denied', 'set_inherit needs Dept Admin');
            dms_json(['error' => 'Only the Dept Admin can change permission inheritance.'], 403);
        }
        $v = !empty($in['inherit']) && $in['inherit'] !== '0' && $in['inherit'] !== 'false' ? 1 : 0;
        $st = $conn->prepare('UPDATE dms_folders SET inherit_perms = ? WHERE id = ?');
        $st->bind_param('is', $v, $f['id']);
        $st->execute();
        dms_audit('permission_change', 'folder', $f['id'], $f['workspace_id'], 'success', 'inherit=' . $v);
        dms_json(['ok' => true]);
    }

    case 'acl': {
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_MANAGE_PERMISSIONS);
        $st = $conn->prepare('SELECT a.id, a.folder_id, a.principal_type, a.principal, a.perms, a.effect, u.name AS user_name, u.employee_id
                              FROM dms_acl a LEFT JOIN users u ON a.principal_type = \'user\' AND u.id = a.principal
                              WHERE a.workspace_id = ? AND a.folder_id = ?');
        $st->bind_param('ss', $f['workspace_id'], $f['id']);
        $st->execute();
        $rows = array_map(static function ($r) { $r['perms'] = dms_perm_names((int) $r['perms']); return $r; }, $st->get_result()->fetch_all(MYSQLI_ASSOC));
        dms_json(['folder_id' => $f['id'], 'inherit_perms' => (int) $f['inherit_perms'], 'entries' => $rows,
                  'permission_names' => array_keys(DMS_PERM_NAMES), 'roles' => array_keys(DMS_WS_ROLE_BASE)]);
    }

    case 'acl_set': {
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_MANAGE_PERMISSIONS);
        $ptype = $str('principal_type');
        $principal = $str('principal');
        $effect = $str('effect');
        if (!in_array($effect, ['allow', 'deny'], true) || !in_array($ptype, ['user', 'role'], true)) dms_json(['error' => 'Bad entry.'], 422);
        if ($ptype === 'role' && !isset(DMS_WS_ROLE_BASE[$principal])) dms_json(['error' => 'Unknown role.'], 422);
        if ($ptype === 'user') {
            $principal = (string) (int) $principal;
            $st = $conn->prepare('SELECT 1 FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? LIMIT 1');
            $st->bind_param('is', $principal, $f['workspace_id']);
            $st->execute();
            if (!$st->get_result()->fetch_row()) dms_json(['error' => 'That person is not a member of this department workspace.'], 422);
        }
        $isDA = dms_ws_role($u, $f['workspace_id']) === 'dept_admin';
        // a role entry applies to everyone holding that role, the caller included: Dept Admin only
        if ($ptype === 'role' && !$isDA) {
            dms_audit('permission_change', 'folder', $f['id'], $f['workspace_id'], 'denied', "role entry $principal needs Dept Admin");
            dms_json(['error' => 'Only the Dept Admin can set permission rules for a whole role.'], 403);
        }
        if ($ptype === 'user' && (int) $principal === $u['id'] && !$isDA) {
            dms_json(['error' => 'You cannot change permission rules that apply to yourself.'], 403);
        }
        $bits = 0;
        foreach ((array) ($in['perms'] ?? []) as $p) { if (is_string($p) && isset(DMS_PERM_NAMES[$p])) $bits |= DMS_PERM_NAMES[$p]; }
        $bits &= ~DMS_P_SHARE;
        if ($bits === 0) dms_json(['error' => 'Choose at least one permission.'], 422);
        $st = $conn->prepare('INSERT INTO dms_acl (folder_id, workspace_id, principal_type, principal, perms, effect, created_by) VALUES (?,?,?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE perms = VALUES(perms), created_by = VALUES(created_by)');
        $st->bind_param('ssssisi', $f['id'], $f['workspace_id'], $ptype, $principal, $bits, $effect, $u['id']);
        $st->execute();
        dms_audit('permission_change', 'folder', $f['id'], $f['workspace_id'], 'success', "$effect $ptype:$principal " . implode('|', dms_perm_names($bits)));
        dms_json(['ok' => true]);
    }

    case 'acl_remove': {
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_MANAGE_PERMISSIONS);
        $id = (int) ($in['id'] ?? 0);
        // load the entry from THIS folder and workspace first, then apply the same rules as acl_set
        $st = $conn->prepare('SELECT principal_type, principal, effect FROM dms_acl WHERE id = ? AND folder_id = ? AND workspace_id = ?');
        $st->bind_param('iss', $id, $f['id'], $f['workspace_id']);
        $st->execute();
        $e = $st->get_result()->fetch_assoc();
        if (!$e) dms_json(['ok' => false]);
        if (dms_ws_role($u, $f['workspace_id']) !== 'dept_admin') {
            if ($e['principal_type'] === 'role') {
                dms_audit('permission_change', 'folder', $f['id'], $f['workspace_id'], 'denied', "remove role entry #$id needs Dept Admin");
                dms_json(['error' => 'Only the Dept Admin can change permission rules for a whole role.'], 403);
            }
            if ($e['principal_type'] === 'user' && (int) $e['principal'] === $u['id']) {
                dms_json(['error' => 'You cannot change permission rules that apply to yourself.'], 403);
            }
        }
        $st = $conn->prepare('DELETE FROM dms_acl WHERE id = ? AND folder_id = ? AND workspace_id = ?');
        $st->bind_param('iss', $id, $f['id'], $f['workspace_id']);
        $st->execute();
        dms_audit('permission_change', 'folder', $f['id'], $f['workspace_id'], 'success', "removed acl #$id ({$e['effect']} {$e['principal_type']}:{$e['principal']})");
        dms_json(['ok' => $st->affected_rows === 1]);
    }

    /* ── documents ──────────────────────────────────────────────── */
    case 'update_meta': {
        $d = dms_doc_for($u, $str('id'), DMS_P_EDIT_METADATA);
        $title = mb_substr(trim($str('title')), 0, 250) ?: null;
        $num   = mb_substr(trim($str('doc_number')), 0, 80) ?: null;
        $type  = mb_substr(trim($str('doc_type')), 0, 60) ?: null;
        $tags  = mb_substr(trim($str('tags')), 0, 500) ?: null;
        $date  = $str('doc_date');
        $date  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) ? $date : null;
        $cls   = $str('classification');
        if (!in_array($cls, ['public', 'internal', 'confidential', 'restricted'], true)) $cls = $d['classification'];
        // lowering a classification is a Dept Admin decision
        $rank = ['public' => 0, 'internal' => 1, 'confidential' => 2, 'restricted' => 3];
        if ($rank[$cls] < $rank[$d['classification']] && dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') {
            dms_json(['error' => 'Only the Dept Admin can lower a classification.'], 403);
        }
        $st = $conn->prepare('UPDATE dms_documents SET title = ?, doc_number = ?, doc_type = ?, tags = ?, doc_date = ?, classification = ? WHERE id = ?');
        $st->bind_param('sssssss', $title, $num, $type, $tags, $date, $cls, $d['id']);
        $st->execute();
        dms_audit('edit_metadata', 'document', $d['id'], $d['workspace_id'], 'success', $cls !== $d['classification'] ? "classification {$d['classification']} → $cls" : null);
        dms_json(['ok' => true]);
    }

    case 'rename_doc': {
        $d = dms_doc_for($u, $str('id'), DMS_P_RENAME);
        $name = dms_clean_name($str('name'), 200);
        if ($name === null) dms_json(['error' => 'That file name is not allowed.'], 422);
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== strtolower(pathinfo($d['name'], PATHINFO_EXTENSION))) {
            dms_json(['error' => 'The file extension cannot be changed.'], 422);
        }
        try {
            $st = $conn->prepare('UPDATE dms_documents SET name = ? WHERE id = ?');
            $st->bind_param('ss', $name, $d['id']);
            $st->execute();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) dms_json(['error' => "A file named \"$name\" already exists here."], 409);
            throw $e;
        }
        dms_audit('rename', 'document', $d['id'], $d['workspace_id'], 'success', $d['name'] . ' → ' . $name);
        dms_json(['ok' => true]);
    }

    case 'move_doc': {
        $d = dms_doc_for($u, $str('id'), DMS_P_MOVE);
        $t = dms_folder_for($u, $str('target_id'), DMS_P_UPLOAD);
        if ($t['workspace_id'] !== $d['workspace_id']) dms_not_found();
        // A move must not lift restrictions: not the caller's own (more rights at the target than now), and not a
        // deny or a stop-inheritance that protects the file where it is now. The Dept Admin owns the permissions.
        if ($t['id'] !== $d['folder_id'] && dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') {
            $gain = dms_doc_perms($u, ['folder_id' => $t['id']] + $d, $t) & ~$d['perms'];
            $why = $gain ? 'You would have more rights on this file in that folder. Ask your Dept Admin to move it.'
                         : dms_move_lifts_restrictions($d['folder'], $t);
            if ($why) {
                dms_audit('move', 'document', $d['id'], $d['workspace_id'], 'denied', 'to ' . $t['id'] . ': ' . $why);
                dms_json(['error' => $why], 403);
            }
        }
        try {
            $st = $conn->prepare('UPDATE dms_documents SET folder_id = ? WHERE id = ?');
            $st->bind_param('ss', $t['id'], $d['id']);
            $st->execute();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) dms_json(['error' => 'The target folder already has a file with this name.'], 409);
            throw $e;
        }
        dms_audit('move', 'document', $d['id'], $d['workspace_id'], 'success', 'to ' . $t['id']);
        dms_json(['ok' => true]);
    }

    case 'delete_doc': {
        $d = dms_doc_for($u, $str('id'), DMS_P_DELETE);
        if ($d['locked_by'] && (int) $d['locked_by'] !== $u['id']) dms_json(['error' => 'This file is checked out by someone else.'], 409);
        $st = $conn->prepare('UPDATE dms_documents SET deleted_at = NOW(), deleted_by = ?, locked_by = NULL, locked_at = NULL WHERE id = ?');
        $st->bind_param('is', $u['id'], $d['id']);
        $st->execute();
        dms_audit('delete', 'document', $d['id'], $d['workspace_id'], 'success', $d['name']);
        dms_json(['ok' => true]);
    }

    case 'restore': {
        $type = $str('type');
        // The restore runs in a transaction with the row locked, so a purge that wins the race leaves nothing
        // to restore: the caller then gets 409 and no success audit row is written.
        $gone = 'This item is no longer in the recycle bin.';
        if ($type === 'folder') {
            $f = dms_folder_for($u, $str('id'), DMS_P_RESTORE, true);
            if ($f['deleted_at'] === null) dms_json(['ok' => true]);
            $conn->begin_transaction();
            try {
                $st = $conn->prepare('SELECT deleted_at FROM dms_folders WHERE id = ? FOR UPDATE');
                $st->bind_param('s', $f['id']);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                if (!$row || $row['deleted_at'] === null) { $conn->rollback(); dms_json(['error' => $gone], 409); }
                $parent = $f['parent_id'] ? dms_fetch_folder($f['parent_id']) : null;
                if ($f['parent_id'] && !$parent) { $conn->rollback(); dms_json(['error' => $gone], 409); }
                if ($parent && dms_folder_in_bin($parent)) { $conn->rollback(); dms_json(['error' => 'Its parent folder is in the recycle bin. Restore that first.'], 409); }
                $st = $conn->prepare('UPDATE dms_folders SET deleted_at = NULL, deleted_by = NULL WHERE id = ? AND deleted_at IS NOT NULL');
                $st->bind_param('s', $f['id']);
                $st->execute();
                if ($st->affected_rows !== 1) { $conn->rollback(); dms_json(['error' => $gone], 409); }
                $conn->commit();
            } catch (mysqli_sql_exception $e) {
                try { $conn->rollback(); } catch (Throwable $x) {}
                if ($e->getCode() === 1062) dms_json(['error' => 'A folder with the same name now exists there. Rename that one first.'], 409);
                throw $e;
            }
            dms_audit('restore', 'folder', $f['id'], $f['workspace_id']);
        } else {
            $d = dms_doc_for($u, $str('id'), DMS_P_RESTORE, true);
            if (dms_folder_in_bin($d['folder'])) dms_json(['error' => 'Its folder is in the recycle bin. Restore the folder first.'], 409);
            if ($d['deleted_at'] === null) dms_json(['ok' => true]);
            $conn->begin_transaction();
            try {
                $st = $conn->prepare('SELECT deleted_at FROM dms_documents WHERE id = ? FOR UPDATE');
                $st->bind_param('s', $d['id']);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                if (!$row || $row['deleted_at'] === null) { $conn->rollback(); dms_json(['error' => $gone], 409); }
                if (dms_folder_in_bin($d['folder'])) { $conn->rollback(); dms_json(['error' => 'Its folder is in the recycle bin. Restore the folder first.'], 409); }
                $st = $conn->prepare('UPDATE dms_documents SET deleted_at = NULL, deleted_by = NULL WHERE id = ? AND deleted_at IS NOT NULL');
                $st->bind_param('s', $d['id']);
                $st->execute();
                if ($st->affected_rows !== 1) { $conn->rollback(); dms_json(['error' => $gone], 409); }
                $conn->commit();
            } catch (mysqli_sql_exception $e) {
                try { $conn->rollback(); } catch (Throwable $x) {}
                if ($e->getCode() === 1062) dms_json(['error' => 'A file with the same name now exists in that folder. Rename that one first.'], 409);
                throw $e;
            }
            dms_audit('restore', 'document', $d['id'], $d['workspace_id']);
        }
        dms_json(['ok' => true]);
    }

    case 'purge': {
        $type = $str('type');
        if ($type === 'folder') {
            $f = dms_folder_for($u, $str('id'), DMS_P_VIEW, true);
            if (dms_ws_role($u, $f['workspace_id']) !== 'dept_admin') dms_deny('purge', 'folder', $f['id'], $f['workspace_id']);
            if ($f['deleted_at'] === null) dms_json(['error' => 'Only folders in the recycle bin can be deleted for good.'], 409);
            if (dms_ws_read_only(dms_workspace($f['workspace_id']))) dms_json(['error' => 'This workspace is read-only (archived or project closed).'], 409);
            // the repository re-checks under a row lock that the folder is still in the bin (a restore may have raced)
            $n = dms_purge_folder($conn, $f['id']);
            if ($n < 0) dms_json(['error' => 'This folder is no longer in the recycle bin.'], 409);
            $stats = dms_purge_last_stats();
            // 0 folders removed: another purge got there first, so this request changed nothing (no success row)
            if ((int) ($stats['folders'] ?? 0) === 0) dms_json(['error' => 'This folder has already been deleted for good.'], 409);
            $freed = (int) ($stats['freed'] ?? 0);
            dms_audit('purge', 'folder', $f['id'], $f['workspace_id'], 'success', $f['name'] . ' freed ' . $freed . 'B (' . $n . ' documents)');
        } else {
            $d = dms_doc_for($u, $str('id'), DMS_P_VIEW, true);
            if (dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') dms_deny('purge', 'document', $d['id'], $d['workspace_id']);
            if ($d['deleted_at'] === null) dms_json(['error' => 'Only files in the recycle bin can be deleted for good.'], 409);
            if (dms_ws_read_only(dms_workspace($d['workspace_id']))) dms_json(['error' => 'This workspace is read-only (archived or project closed).'], 409);
            $freed = dms_purge_document($conn, $d['id']);
            if ($freed === 0) {
                // nothing purged: either restored meanwhile (still there) or already purged by someone else (gone)
                $now = dms_fetch_doc($d['id']);
                if ($now) dms_json(['error' => 'This file is no longer in the recycle bin.'], 409);
                dms_json(['error' => 'This file has already been deleted for good.'], 409);
            }
            dms_audit('purge', 'document', $d['id'], $d['workspace_id'], 'success', $d['name'] . ' freed ' . $freed . 'B');
        }
        dms_json(['ok' => true]);
    }

    case 'checkout': {
        $d = dms_doc_for($u, $str('id'), DMS_P_NEW_VERSION);
        $st = $conn->prepare('UPDATE dms_documents SET locked_by = ?, locked_at = NOW() WHERE id = ? AND locked_by IS NULL');
        $st->bind_param('is', $u['id'], $d['id']);
        $st->execute();
        if ($st->affected_rows !== 1) dms_json(['error' => 'Someone else has already checked this file out.'], 409);
        dms_audit('checkout', 'document', $d['id'], $d['workspace_id']);
        dms_json(['ok' => true]);
    }

    case 'checkin': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        $isDA = dms_ws_role($u, $d['workspace_id']) === 'dept_admin';
        if (!$d['locked_by'] || ((int) $d['locked_by'] !== $u['id'] && !$isDA)) dms_json(['error' => 'This file is not checked out by you.'], 409);
        $st = $conn->prepare('UPDATE dms_documents SET locked_by = NULL, locked_at = NULL WHERE id = ?');
        $st->bind_param('s', $d['id']);
        $st->execute();
        dms_audit('checkin', 'document', $d['id'], $d['workspace_id'], 'success', (int) $d['locked_by'] !== $u['id'] ? 'lock released by Dept Admin' : null);
        dms_json(['ok' => true]);
    }

    case 'restore_version': {
        $d = dms_doc_for($u, $str('id'), DMS_P_NEW_VERSION);
        $vid = $str('version_id');
        $st = $conn->prepare("SELECT * FROM dms_versions WHERE id = ? AND document_id = ? AND scan_status IN ('clean','not_scanned')");
        $st->bind_param('ss', $vid, $d['id']);
        $st->execute();
        $v = $st->get_result()->fetch_assoc();
        if (!$v) dms_not_found();
        $size = (int) $v['size_bytes'];
        if (!dms_quota_reserve($d['workspace_id'], $size)) dms_json(['error' => 'Not enough storage left to restore this version.', 'quota' => true], 413);
        $resv = ['open' => true];
        $releaseResv = static function () use (&$resv, $d, $size) {
            if ($resv['open']) { $resv['open'] = false; try { dms_quota_release($d['workspace_id'], $size); } catch (Throwable $e) {} }
        };
        register_shutdown_function($releaseResv);
        $stored = null;
        $committed = false;
        try {
            $stored = dms_copy_version_blob($v);   // decrypt → re-encrypt chunk by chunk; no plaintext on disk
            $conn->begin_transaction();
            $st = $conn->prepare('SELECT deleted_at FROM dms_documents WHERE id = ? FOR UPDATE');
            $st->bind_param('s', $d['id']);
            $st->execute();
            $live = $st->get_result()->fetch_assoc();
            if (!$live || $live['deleted_at'] !== null) throw new DomainException('gone');
            $st = $conn->prepare('SELECT COALESCE(MAX(version_no),0)+1 FROM dms_versions WHERE document_id = ? FOR UPDATE');
            $st->bind_param('s', $d['id']);
            $st->execute();
            $vno = (int) $st->get_result()->fetch_row()[0];
            $newId = dms_uuid4();
            $st = $conn->prepare('INSERT INTO dms_versions (id, document_id, workspace_id, version_no, storage_key, size_bytes, sha256, mime, ext, wrapped_dek, scan_status, uploaded_by)
                                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->bind_param('sssisisssssi', $newId, $d['id'], $d['workspace_id'], $vno, $stored[0], $size, $v['sha256'], $v['mime'], $v['ext'], $stored[1], $v['scan_status'], $u['id']);
            $st->execute();
            $st = $conn->prepare('UPDATE dms_documents SET current_version_id = ?, size_bytes = ? WHERE id = ?');
            $st->bind_param('sis', $newId, $size, $d['id']);
            $st->execute();
            dms_quota_commit($d['workspace_id'], $size);
            $conn->commit();
            $committed = true;
            $resv['open'] = false;
        } catch (Throwable $e) {
            if (!$committed) {
                try { $conn->rollback(); } catch (Throwable $x) {}
                if ($stored) dms_delete_blob($stored[0]);
                $releaseResv();
            }
            if ($e instanceof DomainException) dms_not_found();
            throw $e;
        }
        dms_audit('restore_version', 'document', $d['id'], $d['workspace_id'], 'success', 'v' . $v['version_no'] . ' → v' . $vno);
        dms_json(['ok' => true, 'version' => $vno]);
    }

    case 'doc_history': {
        // "who accessed this document": Dept Admin of the workspace only
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW, true);
        if (dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') dms_deny('doc_history', 'document', $d['id'], $d['workspace_id']);
        $st = $conn->prepare('SELECT a.ts, a.action, a.result, a.ip, a.detail, u.name, u.employee_id FROM dms_audit_log a LEFT JOIN users u ON u.id = a.user_id
                              WHERE a.object_id = ? ORDER BY a.id DESC LIMIT 200');
        $st->bind_param('s', $d['id']);
        $st->execute();
        $ev = array_map(static function ($r) use ($utcIso) { $r['ts'] = $utcIso($r['ts']); return $r; }, $st->get_result()->fetch_all(MYSQLI_ASSOC));
        dms_json(['events' => $ev]);
    }

    /* ── members of a workspace (Dept Admin) ─────────────────────── */
    case 'members': {
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws) dms_not_found();
        $isDA = dms_ws_role($u, $wsId) === 'dept_admin';
        if (!$isDA && !dms_is_project_admin($u, $ws['project_id']) && !$u['is_super']) dms_deny('members', 'workspace', $wsId, $wsId);
        $st = $conn->prepare('SELECT r.id, r.role, u.id AS user_id, u.name, u.employee_id, u.email, u.department
                              FROM dms_role_assignments r JOIN users u ON u.id = r.user_id WHERE r.workspace_id = ? ORDER BY FIELD(r.role,\'dept_admin\',\'contributor\',\'viewer\'), u.name');
        $st->bind_param('s', $wsId);
        $st->execute();
        // only a real Project Admin appoints Dept Admins (an IT Super Admin never grants content roles by rank alone)
        dms_json(['members' => $st->get_result()->fetch_all(MYSQLI_ASSOC), 'can_assign_dept_admin' => dms_is_project_admin($u, $ws['project_id'])]);
    }

    case 'member_add': {
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws) dms_not_found();
        $isDA = dms_ws_role($u, $wsId) === 'dept_admin';
        // a real Project Admin assignment only: being an IT Super Admin does not let anyone hand out content roles
        $isPA = dms_is_project_admin($u, $ws['project_id']);
        $role = $str('role');
        if (!isset(DMS_WS_ROLE_BASE[$role])) dms_json(['error' => 'Unknown role.'], 422);
        if (!$isPA && !($isDA && $role !== 'dept_admin')) dms_deny('member_add', 'workspace', $wsId, $wsId);
        $who = trim($str('who'));   // employee ID or email
        $st = $conn->prepare('SELECT id, name FROM users WHERE status = \'active\' AND (employee_id = ? OR email = ?) LIMIT 2');
        $st->bind_param('ss', $who, $who);
        $st->execute();
        $found = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        if (count($found) !== 1) dms_json(['error' => 'No single employee matches that employee ID or email.'], 422);
        $target = $found[0];
        if ($why = dms_grant_refusal($u, (int) $target['id'], $role)) {
            dms_audit('member_add', 'user', (string) $target['id'], $wsId, 'denied', $why);
            dms_json(['error' => $why], 403);
        }
        // one workspace role per person: replace any existing one
        $conn->begin_transaction();
        try {
            $st = $conn->prepare("SELECT role FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? AND role IN ('dept_admin','contributor','viewer') FOR UPDATE");
            $st->bind_param('is', $target['id'], $wsId);
            $st->execute();
            $cur = array_column($st->get_result()->fetch_all(), 0);
            if (!$isPA && in_array('dept_admin', $cur, true)) {
                // a Dept Admin cannot demote a fellow Dept Admin (member_remove refuses it too)
                $conn->rollback();
                dms_json(['error' => 'Only the Project Admin can change another Dept Admin\'s role.'], 403);
            }
            $st = $conn->prepare("DELETE FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? AND role IN ('dept_admin','contributor','viewer')");
            $st->bind_param('is', $target['id'], $wsId);
            $st->execute();
            // stale per-person folder rules from an earlier membership must not come back
            $st = $conn->prepare("DELETE FROM dms_acl WHERE workspace_id = ? AND principal_type = 'user' AND principal = ?");
            $p = (string) $target['id'];
            $st->bind_param('ss', $wsId, $p);
            $st->execute();
            $scope = $ws['project_id'] . ':' . $wsId;
            $st = $conn->prepare('INSERT INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key, granted_by) VALUES (?,?,?,?,?,?)');
            $st->bind_param('issssi', $target['id'], $role, $ws['project_id'], $wsId, $scope, $u['id']);
            $st->execute();
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $x) {}
            throw $e;
        }
        dms_notify((int) $target['id'], 'access', "You were given $role access to {$ws['project_code']} / {$ws['department']} documents.");
        if ($u['is_super']) {
            $notifyProjectStaff($ws['project_id'], "IT Super Admin {$u['name']} gave {$target['name']} the $role role in {$ws['project_code']} / {$ws['department']}.",
                                [$u['id'], (int) $target['id']]);
        }
        dms_audit('role_grant', 'user', (string) $target['id'], $wsId, 'success', $role);
        dms_json(['ok' => true, 'name' => $target['name']]);
    }

    case 'member_remove': {
        $id = (int) ($in['id'] ?? 0);
        $st = $conn->prepare('SELECT r.*, w.project_id AS ws_project FROM dms_role_assignments r JOIN dms_workspaces w ON w.id = r.workspace_id WHERE r.id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $a = $st->get_result()->fetch_assoc();
        if (!$a) dms_not_found();
        $isDA = dms_ws_role($u, $a['workspace_id']) === 'dept_admin';
        $isPA = dms_is_project_admin($u, $a['ws_project']) || $u['is_super'];
        if (!$isPA && !($isDA && $a['role'] !== 'dept_admin')) dms_deny('member_remove', 'workspace', $a['workspace_id'], $a['workspace_id']);
        $conn->begin_transaction();
        try {
            $st = $conn->prepare('DELETE FROM dms_role_assignments WHERE id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            // their checked-out files are released so work is not blocked
            $st = $conn->prepare('UPDATE dms_documents SET locked_by = NULL, locked_at = NULL WHERE workspace_id = ? AND locked_by = ?');
            $st->bind_param('si', $a['workspace_id'], $a['user_id']);
            $st->execute();
            $st = $conn->prepare("DELETE FROM dms_acl WHERE workspace_id = ? AND principal_type = 'user' AND principal = ?");
            $p = (string) $a['user_id'];
            $st->bind_param('ss', $a['workspace_id'], $p);
            $st->execute();
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $x) {}
            throw $e;
        }
        dms_notify((int) $a['user_id'], 'access', 'Your access to a department document workspace was removed.');
        dms_audit('role_revoke', 'user', (string) $a['user_id'], $a['workspace_id'], 'success', $a['role']);
        dms_json(['ok' => true]);
    }

    case 'transfer_ownership': {
        // on transfer / separation: hand a person's files in this workspace to another member
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws || dms_ws_role($u, $wsId) !== 'dept_admin') dms_not_found();
        if (dms_ws_read_only($ws)) dms_json(['error' => 'This workspace is read-only (archived or project closed).'], 409);
        $from = (int) ($in['from_user'] ?? 0);
        $to = (int) ($in['to_user'] ?? 0);
        $st = $conn->prepare("SELECT 1 FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? AND role IN ('dept_admin','contributor')");
        $st->bind_param('is', $to, $wsId);
        $st->execute();
        if (!$st->get_result()->fetch_row()) dms_json(['error' => 'The new owner must be a Contributor or Dept Admin of this workspace.'], 422);
        $st = $conn->prepare('UPDATE dms_documents SET owner_id = ?, locked_by = IF(locked_by = ?, NULL, locked_by) WHERE workspace_id = ? AND (owner_id = ? OR (? = 0 AND owner_id IS NULL))');
        $st->bind_param('iisii', $to, $from, $wsId, $from, $from);
        $st->execute();
        dms_audit('ownership_transfer', 'workspace', $wsId, $wsId, 'success', "from user $from to $to: {$st->affected_rows} files");
        dms_json(['ok' => true, 'moved' => $st->affected_rows]);
    }
    }
} catch (Throwable $e) {
    // an open transaction would swallow the error audit row below (rolled back when the connection closes)
    try { $conn->rollback(); } catch (Throwable $x) {}
    error_log('[dms] ' . $action . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    try { dms_audit($action, null, null, null, 'error', mb_substr($e->getMessage(), 0, 200)); } catch (Throwable $x) {}
    dms_json(['error' => 'Something went wrong on the server. Nothing was changed. Try again, and tell IT if it keeps happening.'], 500);
}

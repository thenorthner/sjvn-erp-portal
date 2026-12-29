<?php
/* One way into the DMS for file content: the browser upload (single request or chunked), and the bulk import CLI
   (dms/cli/import.php) all call dms_ingest(), so every file gets the same checks in the same order:
     validate (type allowlist, sniffed content, Office/PDF/DWG structure) → name clash → reserve quota (atomic) →
     antivirus → encrypt and store → document + version rows → commit quota → audit.
   The caller has already checked the person's permission on $folder (and on $doc for a new version). */
if (!defined('DMS')) { http_response_code(404); exit; }

/**
 * @param array       $u       the acting user (dms_current_user() shape; for the CLI the owner loaded by dms_cli_user)
 * @param array       $folder  target folder row (for a new version: the document's folder)
 * @param string      $path    server-side file with the content (an upload temp file or an assembled chunk file)
 * @param string      $name    the original file name
 * @param array       $meta    title, classification, doc_number, doc_type, tags (new documents only)
 * @param array|null  $doc     store as a new version of this document
 * @param array       $opt     server_file: true when $path was made by the server (not a PHP upload);
 *                             cli: true from dms/cli/import.php (audit rows name the owner; no duplicate hint)
 *                             detail: extra audit text (e.g. "bulk import: Finance/2019/a.pdf")
 * @return array ok=true: document_id, version, status, scan, sha256, size, duplicate_of (only for the web)
 *               ok=false: code (HTTP status), error, plus conflict/document_id or quota when they apply
 */
function dms_ingest(array $u, array $folder, string $path, string $name, array $meta = [], ?array $doc = null, array $opt = []): array
{
    if ($doc !== null && (int) ($doc['legal_hold'] ?? 0) === 1) return ['ok' => false, 'code' => 409, 'error' => 'This file is under legal hold: no new version can be added until the Dept Admin lifts it.'];
    global $conn, $DMS_CFG;
    $cli = !empty($opt['cli']) && PHP_SAPI === 'cli';   // the bulk import CLI: no session, owner given on the command line
    $auditUid = $cli ? (int) $u['id'] : null;      // web: the session user (dms_audit finds the role itself)
    $extra = isset($opt['detail']) ? ' ' . $opt['detail'] : '';
    $fail = static fn(int $code, string $error, array $more = []) => ['ok' => false, 'code' => $code, 'error' => $error] + $more;

    $ws = dms_workspace($folder['workspace_id']);
    if (!$ws || $ws['status'] !== 'active' || $ws['project_status'] !== 'active') return $fail(409, 'This workspace is read-only.');

    $val = dms_validate_upload(['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK], !empty($opt['server_file']));
    if (!$val['ok']) {
        dms_audit('upload', 'folder', $folder['id'], $ws['id'], 'denied', 'validation: ' . $val['error'] . $extra, $auditUid);
        return $fail(422, $val['error']);
    }
    if ($doc && strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION)) !== $val['ext']) {
        return $fail(422, 'A new version must be the same file type as the document (.' . strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION)) . ').');
    }
    if (!$doc) {
        $st = $conn->prepare('SELECT id FROM dms_documents WHERE folder_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
        $st->bind_param('ss', $folder['id'], $val['name']);
        $st->execute();
        if ($ex = $st->get_result()->fetch_row()) {
            return $fail(409, "A file named \"{$val['name']}\" is already in this folder. Upload it as a new version or rename it first.",
                         ['conflict' => true, 'document_id' => $ex[0]]);
        }
    }

    $size = $val['size'];
    if (!dms_quota_reserve($ws['id'], $size)) {
        dms_audit('upload', 'folder', $folder['id'], $ws['id'], 'denied', 'quota full' . $extra, $auditUid);
        return $fail(413, 'Not enough storage left in this department. Ask your Dept Admin to free space or request more.', ['quota' => true]);
    }
    // The reservation is released exactly once: on commit it becomes used space; on any other exit it is freed here,
    // and on the web a fatal error (memory, timeout) that skips the catch is covered by the shutdown hook.
    $resv = ['open' => true];
    $releaseResv = static function () use (&$resv, $ws, $size) {
        if ($resv['open']) { $resv['open'] = false; try { dms_quota_release($ws['id'], $size); } catch (Throwable $e) {} }
    };
    if (!$cli) register_shutdown_function($releaseResv);
    $stored = null;
    $committed = false;
    try {
        $scan = dms_av_scan($path);
        if ($scan === 'infected') {
            $releaseResv();
            dms_audit('upload', 'folder', $folder['id'], $ws['id'], 'denied', 'antivirus: infected: ' . $val['name'] . $extra, $auditUid);
            $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
            $st->bind_param('s', $ws['id']);
            $st->execute();
            foreach ($st->get_result()->fetch_all() as $r) dms_notify((int) $r[0], 'security_alert', "Antivirus blocked an upload by {$u['name']}: \"{$val['name']}\".");
            return $fail(422, 'The antivirus scan found a threat. The file was not stored.', ['infected' => true]);
        }
        $available = $scan === 'clean' || ($scan === 'not_scanned' && !$DMS_CFG['av_required']);
        $scanStatus = $scan === 'clean' ? 'clean' : ($available ? 'not_scanned' : 'pending');

        $stored = dms_store_file($path);   // [key, wrapped_dek, sha256, size]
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
            dms_quota_row_lock($ws['id']);
            $st = $conn->prepare('SELECT COALESCE(MAX(version_no),0)+1 FROM dms_versions WHERE document_id = ? FOR UPDATE');
            $st->bind_param('s', $docId);
            $st->execute();
            $vno = (int) $st->get_result()->fetch_row()[0];
        } else {
            $docId = dms_uuid4();
            $vno = 1;
            $title = mb_substr(trim((string) ($meta['title'] ?? '')), 0, 250) ?: null;
            $cls = in_array($meta['classification'] ?? '', ['public', 'internal', 'confidential', 'restricted'], true) ? $meta['classification'] : 'internal';
            $num = mb_substr(trim((string) ($meta['doc_number'] ?? '')), 0, 80) ?: null;
            $type = mb_substr(trim((string) ($meta['doc_type'] ?? '')), 0, 60) ?: null;
            $tags = mb_substr(trim((string) ($meta['tags'] ?? '')), 0, 500) ?: null;
            $status = $available ? 'available' : 'scanning';
            dms_quota_row_lock($ws['id']);
            $st = $conn->prepare('INSERT INTO dms_documents (id, workspace_id, folder_id, name, title, doc_number, doc_type, tags, classification, owner_id, status)
                                  VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $st->bind_param('sssssssssis', $docId, $ws['id'], $folder['id'], $val['name'], $title, $num, $type, $tags, $cls, $u['id'], $status);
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
        if ($e instanceof DomainException) return $fail(404, 'Not found.', ['gone' => true]);
        if ($e instanceof mysqli_sql_exception && $e->getCode() === 1062 && !$doc) {
            return $fail(409, "A file named \"{$val['name']}\" is already in this folder.", ['conflict' => true]);
        }
        throw $e;
    }

    // after the commit: failures here are logged, never undo the stored file
    $dupOut = null;
    try {
        dms_audit($doc ? 'new_version' : 'upload', 'document', $docId, $ws['id'], 'success',
                  $val['name'] . ' v' . $vno . ' ' . $size . 'B sha256=' . $sha . ' av=' . $scanStatus . $extra, $auditUid);
        dms_quota_thresholds($ws['id'], $beforeUsed);
        if (!$cli) {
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
        }
    } catch (Throwable $e) {
        error_log('[dms] upload post-commit: ' . $e->getMessage());
    }
    return ['ok' => true, 'document_id' => $docId, 'version' => $vno, 'status' => $available ? 'available' : 'scanning',
            'scan' => $scanStatus, 'sha256' => $sha, 'size' => $size, 'duplicate_of' => $dupOut];
}

/* ── chunked, resumable browser uploads ──────────────────────────────
   upload_start → upload_chunk (repeated, in order, each at the offset the server has) → upload_finish.
   upload_status says how many bytes the server has, so a browser that lost its connection carries on from there.
   The bytes wait in <storage_dir>/uploads/<id>.part (outside the web root, 0600) and go through dms_ingest()
   only when the whole file is there. */
const DMS_UPLOAD_TTL_H = 24;
const DMS_UPLOAD_MAX_OPEN = 6;   // uploads in progress per person

/** Largest chunk the PHP limits on this server accept (multipart overhead left for the other fields), at most 4 MiB. */
function dms_chunk_size(): int
{
    $toBytes = static function ($v): int {
        $v = trim((string) $v);
        if ($v === '' || $v === '0' || $v === '-1') return PHP_INT_MAX;
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    };
    $lim = min(4 << 20, $toBytes(ini_get('upload_max_filesize')), $toBytes(ini_get('post_max_size')) - (64 << 10));
    return max(256 << 10, $lim);
}

function dms_upload_part(string $id): string
{
    global $DMS_CFG;
    $dir = rtrim($DMS_CFG['storage_dir'], '/') . '/uploads';
    if (!is_dir($dir)) { $old = umask(0077); @mkdir($dir, 0700, true); umask($old); }
    return $dir . '/' . $id . '.part';
}

/** Removes uploads that expired (abandoned in the browser): the row and the bytes on disk. Returns how many. */
function dms_upload_reap(mysqli $conn, int $limit = 50): int
{
    $rows = $conn->query('SELECT id FROM dms_upload_sessions WHERE expires_at < NOW() ORDER BY expires_at LIMIT ' . max(1, $limit))->fetch_all();
    $n = 0;
    foreach ($rows as [$id]) {
        $st = $conn->prepare('DELETE FROM dms_upload_sessions WHERE id = ? AND expires_at < NOW()');
        $st->bind_param('s', $id);
        $st->execute();
        if ($st->affected_rows === 1) { @unlink(dms_upload_part($id)); $n++; }
    }
    return $n;
}

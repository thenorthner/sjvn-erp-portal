<?php
/* Quarantine review (docs/dms-design.md 6.15).

   A file the antivirus blocked ("quarantined") is never released automatically: dms/cli/rescan.php only blocks.
   The Dept Admin of the workspace reviews it here:
     - scan again now: a clean result clears the version; when no blocked version is left the file opens again
     - release: only when the file's latest version is clean (they restored an older version or added a clean one).
       A reason is required. The blocked version itself stays blocked for good: it can never be opened, compared
       or restored.
     - or move the file to the recycle bin (the normal delete).
   Every step is audited and the other Dept Admins are told. */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_Q_BAD = ['pending', 'infected'];

/** Files of a workspace that are blocked, or have a version blocked or waiting for a scan. */
function dms_quarantine_list(string $wsId): array
{
    global $conn;
    $st = $conn->prepare("SELECT d.id, d.name, d.status, d.folder_id, f.name AS folder_name, f.parent_id IS NULL AS in_root, d.updated_at
                          FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                          WHERE d.workspace_id = ? AND d.deleted_at IS NULL
                            AND (d.status = 'quarantined' OR EXISTS (SELECT 1 FROM dms_versions v WHERE v.document_id = d.id AND v.scan_status IN ('pending','infected')))
                          ORDER BY d.status = 'quarantined' DESC, d.updated_at DESC LIMIT 200");
    $st->bind_param('s', $wsId);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $v = $conn->prepare('SELECT v.id, v.version_no, v.scan_status, v.created_at, u.name AS uploaded_by
                             FROM dms_versions v LEFT JOIN users u ON u.id = v.uploaded_by WHERE v.document_id = ? ORDER BY v.version_no DESC');
        $v->bind_param('s', $d['id']);
        $v->execute();
        $vs = $v->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($vs as &$x) $x['version_no'] = (int) $x['version_no'];
        unset($x);
        $out[] = ['id' => $d['id'], 'name' => $d['name'], 'status' => $d['status'], 'folder_id' => $d['folder_id'],
                  'folder_name' => (int) $d['in_root'] ? null : $d['folder_name'], 'versions' => $vs,
                  'latest_ok' => $vs && !in_array($vs[0]['scan_status'], DMS_Q_BAD, true),
                  'blocked' => count(array_filter($vs, static fn($x) => $x['scan_status'] === 'infected'))];
    }
    return $out;
}

function dms_quarantine_admins(string $wsId): array
{
    global $conn;
    $st = $conn->prepare("SELECT DISTINCT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
    $st->bind_param('s', $wsId);
    $st->execute();
    return array_map('intval', array_column($st->get_result()->fetch_all(), 0));
}

/** Scans one version's content in a private temp file. 'clean', 'infected', 'not_scanned' (allowed), or throws. */
function dms_quarantine_scan_version(array $v): string
{
    global $DMS_CFG;
    try {
        $plain = dms_read_file($v);
    } catch (Throwable $e) {
        // a missing blob, a missing key or tampering: a matter for IT, and never a reason to clear the version
        error_log('[dms] quarantine scan v' . $v['version_no'] . ' of ' . $v['document_id'] . ': ' . $e->getMessage());
        throw new DomainException('unreadable');
    }
    $old = umask(0077);
    $tmp = tempnam(sys_get_temp_dir(), 'dmsq');
    umask($old);
    if ($tmp === false) throw new RuntimeException('temp file not created');
    try {
        chmod($tmp, 0600);
        if (file_put_contents($tmp, $plain) !== strlen($plain)) throw new RuntimeException('temp file write failed');
        sodium_memzero($plain);
        $scan = dms_av_scan($tmp);
    } finally {
        $n = @filesize($tmp);
        if ($n) @file_put_contents($tmp, str_repeat("\0", $n));
        @unlink($tmp);
    }
    if ($scan === 'clean' || $scan === 'infected') return $scan;
    if ($scan === 'not_scanned' && !$DMS_CFG['av_required']) return 'not_scanned';
    throw new DomainException('scanner');
}

/** Puts the document's status in line with its versions, under the caller's lock. Returns the new status. */
function dms_quarantine_settle(string $docId): string
{
    global $conn;
    $st = $conn->prepare('SELECT id, scan_status, size_bytes FROM dms_versions WHERE document_id = ? ORDER BY version_no DESC');
    $st->bind_param('s', $docId);
    $st->execute();
    $vs = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$vs) return 'scanning';
    $infected = (bool) array_filter($vs, static fn($x) => $x['scan_status'] === 'infected');
    $latest = $vs[0];
    if ($infected) {
        $s = 'quarantined';
        $u = $conn->prepare("UPDATE dms_documents SET status = 'quarantined' WHERE id = ?");
        $u->bind_param('s', $docId);
    } elseif ($latest['scan_status'] === 'pending') {
        $s = 'scanning';
        $u = $conn->prepare("UPDATE dms_documents SET status = 'scanning' WHERE id = ?");
        $u->bind_param('s', $docId);
    } else {
        $s = 'available';
        $size = (int) $latest['size_bytes'];
        $u = $conn->prepare("UPDATE dms_documents SET status = 'available', current_version_id = ?, size_bytes = ? WHERE id = ?");
        $u->bind_param('sis', $latest['id'], $size, $docId);
    }
    $u->execute();
    return $s;
}

/** Scans every blocked or waiting version of the document again. @return [results by version_no, new status] */
function dms_quarantine_rescan(array $u, array $doc): array
{
    global $conn;
    $st = $conn->prepare("SELECT * FROM dms_versions WHERE document_id = ? AND scan_status IN ('pending','infected') ORDER BY version_no");
    $st->bind_param('s', $doc['id']);
    $st->execute();
    $todo = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $results = [];
    foreach ($todo as $v) {
        $new = dms_quarantine_scan_version($v);
        // a blocked version is cleared only by a real scan that finds it clean; "not scanned" (no scanner while
        // av_required is off) is enough for a waiting version, as at upload, but never for a blocked one
        if ($v['scan_status'] === 'infected' && $new !== 'clean' && $new !== 'infected') throw new DomainException('scanner');
        $results[(int) $v['version_no']] = [$v['id'], $v['scan_status'], $new];
    }

    $conn->begin_transaction();
    try {
        $s = $conn->prepare('SELECT status FROM dms_documents WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
        $s->bind_param('s', $doc['id']);
        $s->execute();
        $before = $s->get_result()->fetch_row()[0] ?? null;
        if ($before === null) { $conn->rollback(); throw new DomainException('gone'); }
        foreach ($results as [$vid, $old, $new]) {
            $up = $conn->prepare('UPDATE dms_versions SET scan_status = ? WHERE id = ? AND scan_status = ?');   // only if unchanged meanwhile
            $up->bind_param('sss', $new, $vid, $old);
            $up->execute();
        }
        $after = dms_quarantine_settle($doc['id']);
        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $x) {}
        throw $e;
    }
    $out = [];
    foreach ($results as $no => [, $old, $new]) $out[] = "v$no $old → $new";
    $detail = ($out ? implode(', ', $out) : 'nothing to scan') . "; file $before → $after";
    dms_audit('av_review_rescan', 'document', $doc['id'], $doc['workspace_id'], 'success', $detail);
    if ($before === 'quarantined' && $after !== 'quarantined') {
        foreach (dms_quarantine_admins($doc['workspace_id']) as $a) {
            if ($a !== $u['id']) dms_notify($a, 'security_alert', mb_substr("\"{$doc['name']}\" was scanned again by {$u['name']} and is no longer blocked.", 0, 500));
        }
    }
    return [array_map(static fn($r) => $r[2], $results), $after];
}

/** Releases a blocked file whose latest version is clean. The blocked versions stay blocked. */
function dms_quarantine_release(array $u, array $doc, string $reason): string
{
    global $conn;
    $conn->begin_transaction();
    try {
        $s = $conn->prepare('SELECT status FROM dms_documents WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
        $s->bind_param('s', $doc['id']);
        $s->execute();
        $status = $s->get_result()->fetch_row()[0] ?? null;
        if ($status !== 'quarantined') { $conn->rollback(); throw new DomainException('not_blocked'); }
        $s = $conn->prepare('SELECT id, version_no, scan_status, size_bytes FROM dms_versions WHERE document_id = ? ORDER BY version_no DESC LIMIT 1');
        $s->bind_param('s', $doc['id']);
        $s->execute();
        $latest = $s->get_result()->fetch_assoc();
        if (!$latest || in_array($latest['scan_status'], DMS_Q_BAD, true)) { $conn->rollback(); throw new DomainException('latest_bad'); }
        $size = (int) $latest['size_bytes'];
        $up = $conn->prepare("UPDATE dms_documents SET status = 'available', current_version_id = ?, size_bytes = ? WHERE id = ?");
        $up->bind_param('sis', $latest['id'], $size, $doc['id']);
        $up->execute();
        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $x) {}
        throw $e;
    }
    dms_audit('av_release', 'document', $doc['id'], $doc['workspace_id'], 'success', 'v' . $latest['version_no'] . ' is clean; blocked versions stay blocked. Reason: ' . $reason);
    foreach (dms_quarantine_admins($doc['workspace_id']) as $a) {
        if ($a !== $u['id']) dms_notify($a, 'security_alert', mb_substr("{$u['name']} released \"{$doc['name']}\" (version {$latest['version_no']} is clean). Reason: $reason", 0, 500));
    }
    return 'v' . $latest['version_no'];
}

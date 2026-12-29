<?php
/*
 * DMS content API (JSON). One endpoint, ?action=…
 * Every action: signed-in user (fresh roles from DB) → CSRF on POST → object-level permission check through the
 * repository layer (404 for anything not visible) → work → audit row.
 */
require __DIR__ . '/dms/bootstrap.php';

$u = dms_require_user(true);
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

const DMS_GET_ACTIONS  = ['signatures', 'quarantine', 'intake', 'report', 'compare', 'shares', 'shared_with_me', 'links', 'comments', 'comment_people', 'workspaces', 'list', 'doc', 'search', 'download', 'preview', 'recycle', 'quota', 'notifications',
                          'acl', 'members', 'doc_history', 'upload_check', 'view_info', 'view_page', 'doc_types', 'my_docs', 'text_status', 'saved_searches', 'checklist', 'checklist_gaps', 'link_suggest', 'type_suggest'];
const DMS_POST_ACTIONS = ['saved_search_add', 'saved_search_remove', 'checklist_set', 'quarantine_rescan', 'quarantine_release', 'intake_add', 'intake_change', 'share_add', 'share_revoke', 'link_add', 'link_remove', 'comment_add', 'comment_delete', 'bulk_classify', 'download_zip', 'star', 'mkdir', 'rename_folder', 'move_folder', 'delete_folder', 'upload', 'update_meta', 'rename_doc',
                          'move_doc', 'delete_doc', 'restore', 'purge', 'checkout', 'checkin', 'restore_version',
                          'acl_set', 'acl_remove', 'set_inherit', 'member_add', 'member_remove', 'transfer_ownership',
                          'notif_read', 'upload_start', 'upload_chunk', 'upload_status', 'upload_finish', 'upload_abort',
                          'legal_hold'];

if (in_array($action, DMS_POST_ACTIONS, true)) {
    if (!$isPost) dms_json(['error' => 'Use POST.'], 405);
    dms_check_csrf();
} elseif (in_array($action, DMS_GET_ACTIONS, true)) {
    if ($isPost && $action !== 'upload_check') dms_json(['error' => 'Use GET.'], 405);
} else {
    dms_json(['error' => 'Unknown action.'], 400);
}

/* Nothing below writes to the session. PHP keeps it locked until the request ends, so without this a long download or a
   ZIP held up every other page of the same person until it was finished. ($_SESSION can still be read.) */
session_write_close();

$in = $isPost ? dms_input() : $_GET;
$str = static fn(string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';

/* heavy actions have a per-person limit per minute (config rate_limits, dms/lib/ratelimit.php) */
if (!dms_rate_hit($u, $action)) {
    header('Retry-After: 60');
    dms_json(['error' => 'Too many requests in a short time. Wait a minute, then try again.'], 429);
}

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
        $page = dms_page_no($in['page'] ?? 1);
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
            'id' => $d['id'], 'name' => $d['name'], 'title' => $d['title'], 'description' => $d['description'] ?? null, 'can_describe' => dms_description_available(),
            'doc_number' => $d['doc_number'], 'doc_type' => $d['doc_type'],
            'doc_date' => $d['doc_date'], 'tags' => $d['tags'], 'classification' => $d['classification'], 'status' => $d['status'],
            'size' => dms_bytes((int) $d['size_bytes']), 'created_at' => $d['created_at'], 'updated_at' => $d['updated_at'],
            'owner' => $owner, 'locked_by' => $locker, 'locked_by_me' => (int) $d['locked_by'] === $u['id'],
            'folder_id' => $d['folder_id'], 'perms' => dms_perm_names($d['perms']),
            'previewable' => dms_previewable_ext(pathinfo($d['name'], PATHINFO_EXTENSION)),
            'preview_copy' => dms_rendition_ext(pathinfo($d['name'], PATHINFO_EXTENSION)),
            'legal_hold' => (int) $d['legal_hold'] === 1 ? ['reason' => $d['legal_hold_reason'], 'at' => $d['legal_hold_at']] : null,
            'retention_until' => dms_retention_until($d),
            'can_hold' => dms_ws_role($u, $d['workspace_id']) === 'dept_admin',
            'view_pages' => dms_view_pages_ok($u, $d, dms_folder_perms($u, dms_fetch_folder($d['folder_id']))),
            'type_code' => (dms_doc_type_for_label($d['doc_type']) ?? [])['code'] ?? null,
            'type_fields' => dms_doc_types_available() ? (object) dms_type_fields_of($d) : (object) [],
            'expires_on' => $d['expires_on'] ?? null,
            'days_left' => dms_days_left($d['expires_on'] ?? null),
            'numbered' => ($d['numbered_at'] ?? null) !== null,
            'is_dept_admin' => dms_ws_role($u, $d['workspace_id']) === 'dept_admin',
            'starred' => dms_is_starred($u, $d['id']),
            'search_text' => dms_search_text_state($d),
            'shared_with_me' => (static function () use ($u, $d) {
                if (dms_ws_role($u, $d['workspace_id']) !== null) return null;
                $s = dms_share_active($u, $d['id']);
                return $s ? ['id' => (int) $s['id'], 'by' => $s['by_name'], 'until' => dms_share_iso($s['expires_at']), 'reason' => $s['reason']] : null;
            })(),
        ], 'versions' => $vers]);
    }

    /* ── saved searches: one's own only ── */
    case 'saved_searches':
        dms_json(['searches' => dms_saved_list($u)]);
    case 'saved_search_add': {
        $err = dms_saved_add($u, $str('name'), $in);
        if ($err !== null) dms_json(['error' => $err], 422);
        dms_json(['ok' => true, 'searches' => dms_saved_list($u)]);
    }
    case 'saved_search_remove':
        if (!dms_saved_remove($u, dms_int($in['id'] ?? 0))) dms_json(['error' => 'That saved search is not there any more.'], 404);
        dms_json(['ok' => true]);

    /* ── files that carry the same reference (PO, contract, MDCC number): suggestions for "Related files" ── */
    case 'link_suggest': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        dms_json(['suggestions' => dms_link_suggest($u, $d), 'can_add' => (bool) ($d['perms'] & DMS_P_EDIT_METADATA) && dms_links_available()]);
    }

    /* ── the folder checklist: required document types, and how many of each are here ── */
    case 'checklist': {
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_VIEW);
        dms_json(dms_checklist($u, $f));
    }
    case 'checklist_set': {
        $f = dms_folder_for($u, $str('folder_id'), DMS_P_VIEW);
        if (dms_ws_role($u, $f['workspace_id']) !== 'dept_admin') dms_deny('checklist_set', 'folder', $f['id'], $f['workspace_id']);
        if (!dms_findability_table('dms_folder_requirements')) dms_json(['error' => 'The checklist is not set up yet (sql/028_dms_findability.sql).'], 503);
        $codes = is_array($in['types'] ?? null) ? array_slice($in['types'], 0, 40) : [];
        dms_checklist_set($u, $f, $codes);
        dms_json(['ok' => true] + dms_checklist($u, $f));
    }
    case 'checklist_gaps': {
        $ws = $str('workspace_id');
        if (!dms_is_uuid($ws) || dms_ws_role($u, $ws) !== 'dept_admin') dms_not_found();
        dms_json(['folders' => dms_checklist_gaps($u, $ws)]);
    }

    /* ── values for the type's fields read from the file's searchable text (suggestions: the person checks and saves) ── */
    case 'type_suggest': {
        $d = dms_doc_for($u, $str('id'), DMS_P_EDIT_METADATA);
        $code = $str('type');
        if (!isset(dms_doc_types()[$code])) dms_json(['error' => 'Choose a document type first.'], 422);
        dms_json(['fields' => (object) dms_type_suggest($d, $code)]);
    }

    /* ── whether the file's words are searchable yet, polled by its details panel while it waits or is being read.
          State and page counts only, never text; not audited (the details panel that opened it already was) ── */
    case 'text_status': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        dms_json(['search_text' => dms_search_text_state($d)]);
    }

    /* ── the standard document types, their fields, and what the next number of each series looks like ── */
    case 'doc_types': {
        $ws = $str('workspace_id');
        $mine = array_column(dms_content_workspaces($u), 'id');
        $w = dms_is_uuid($ws) && in_array($ws, $mine, true) ? dms_workspace($ws) : null;
        $out = [];
        foreach (dms_doc_types() as $t) $out[] = $t + ['pattern' => $w ? dms_number_pattern($w, $t['code']) : null];
        dms_json(['types' => $out]);
    }

    /* ── email and scanner intake (dms/lib/intake.php): the Dept Admin's side ── */
    /* ── quarantine review (dms/lib/quarantine.php): Dept Admin only ── */
    /* ── digital signatures in a PDF (dms/lib/dsc.php) ── */
    case 'signatures': {
        $d = dms_doc_for($u, $str('id'), DMS_P_PREVIEW);
        if (strtolower(pathinfo($d['name'], PATHINFO_EXTENSION)) !== 'pdf') dms_json(['error' => 'Only PDF files carry digital signatures that can be checked here.'], 415);
        $vid = $str('version_id');
        $verId = $vid !== '' ? $vid : (string) $d['current_version_id'];
        $st = $conn->prepare('SELECT * FROM dms_versions WHERE id = ? AND document_id = ?');
        $st->bind_param('ss', $verId, $d['id']);
        $st->execute();
        $v = $st->get_result()->fetch_assoc();
        if (!$v || in_array($v['scan_status'], ['pending', 'infected'], true)) dms_not_found();
        try {
            $r = dms_dsc_for_version($v);
        } catch (DomainException $e) {
            dms_json(['error' => 'This file is too large to check here (over ' . (int) $DMS_CFG['dsc_max_mb'] . ' MB).'], 422);
        } catch (RuntimeException $e) {
            error_log('DMS signature check ' . $v['id'] . ': ' . $e->getMessage());
            dms_audit('dsc_check', 'document', $d['id'], $d['workspace_id'], 'error', 'v' . $v['version_no'] . ': file unreadable');
            dms_json(['error' => 'The stored file could not be read, so its signatures were not checked. Tell IT.'], 409);
        }
        $states = array_count_values(array_column($r['signatures'], 'state'));
        if (!$r['cached']) {
            dms_audit('dsc_check', 'document', $d['id'], $d['workspace_id'], 'success',
                      'v' . $v['version_no'] . ': ' . ($states ? implode(', ', array_map(static fn($k, $n) => "$n $k", array_keys($states), $states)) : 'no signatures')
                      . ($r['changed_after'] ? '; changed after the last signature' : ''));
        }
        unset($r['cached']);
        dms_json($r + ['version_no' => (int) $v['version_no']]);
    }

    case 'quarantine': {
        $wsId = $str('workspace_id');
        if (!dms_is_uuid($wsId) || !dms_workspace($wsId)) dms_not_found();
        if (dms_ws_role($u, $wsId) !== 'dept_admin') dms_deny($action, 'workspace', $wsId, $wsId);
        $list = dms_quarantine_list($wsId);
        dms_audit('quarantine_view', 'workspace', $wsId, $wsId, 'success', count($list) . ' files');
        dms_json(['files' => $list, 'av_required' => (bool) $DMS_CFG['av_required'], 'engine' => $DMS_CFG['av_engine'] !== 'none']);
    }
    case 'quarantine_rescan':
    case 'quarantine_release': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        if (dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') dms_deny($action, 'document', $d['id'], $d['workspace_id']);
        try {
            if ($action === 'quarantine_rescan') {
                [$res, $status] = dms_quarantine_rescan($u, $d);
                dms_json(['ok' => true, 'results' => $res, 'status' => $status]);
            }
            $reason = mb_substr(trim(preg_replace('/\s+/u', ' ', $str('reason'))), 0, 300);
            if (mb_strlen($reason) < 10) dms_json(['error' => 'Say in a few words why this file is safe to release (at least 10 characters).'], 422);
            dms_json(['ok' => true, 'released' => dms_quarantine_release($u, $d, $reason)]);
        } catch (DomainException $e) {
            $msg = ['scanner' => 'The virus scanner could not be reached, so nothing was changed. Try again later or ask IT.',
                    'not_blocked' => 'This file is not blocked any more.',
                    'latest_bad' => 'The latest version is still blocked or waiting for a scan. Restore an older clean version or add a clean one first.',
                    'unreadable' => 'The stored content of this file cannot be read, so it cannot be scanned. Nothing was changed. Ask IT; you can still move it to the recycle bin.',
                    'gone' => 'This file is no longer here.'][$e->getMessage()] ?? 'Nothing was changed.';
            dms_audit($action === 'quarantine_rescan' ? 'av_review_rescan' : 'av_release', 'document', $d['id'], $d['workspace_id'], 'error', $e->getMessage());
            dms_json(['error' => $msg], $e->getMessage() === 'scanner' ? 503 : 409);
        }
    }

    case 'intake':
    case 'intake_add': {
        if (!dms_intake_available()) dms_json(['error' => 'Email and scanner intake is not set up on this server.'], 503);
        $wsId = $action === 'intake' ? $str('workspace_id') : dms_text($in['workspace_id'] ?? '');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws) dms_not_found();
        if (dms_ws_role($u, $wsId) !== 'dept_admin') dms_deny($action, 'workspace', $wsId, $wsId);
        if ($action === 'intake') {
            dms_json(dms_intake_list($wsId) + ['authserv_set' => trim((string) $DMS_CFG['intake_authserv_id']) !== '']);
        }
        if (dms_ws_read_only($ws)) dms_json(['error' => 'This workspace is read-only.'], 409);
        $r = dms_intake_add($u, $ws, dms_text($in['kind'] ?? ''), dms_text($in['name'] ?? ''), dms_text($in['folder'] ?? ''), dms_text($in['classification'] ?? 'internal', 'internal'));
        if (!$r['ok']) dms_json(['error' => $r['error']], $r['code']);
        dms_json(['ok' => true, 'id' => $r['id']]);
    }
    case 'intake_change': {
        if (!dms_intake_available()) dms_json(['error' => 'Email and scanner intake is not set up on this server.'], 503);
        $ch = dms_intake_channel(dms_text($in['id'] ?? ''));
        if (!$ch) dms_not_found();
        if (dms_ws_role($u, $ch['workspace_id']) !== 'dept_admin') dms_deny('intake_change', 'workspace', $ch['workspace_id'], $ch['workspace_id']);
        $r = dms_intake_update($u, $ch, dms_text($in['op'] ?? ''));
        if (!$r['ok']) dms_json(['error' => $r['error']], $r['code']);
        dms_json(['ok' => true]);
    }

    /* ── the department's figures (dms/lib/reports.php) ── */
    case 'report': {
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws) dms_not_found();
        if (dms_ws_role($u, $wsId) !== 'dept_admin' && !dms_is_project_admin($u, $ws['project_id']) && !$u['is_super']) dms_deny('report', 'workspace', $wsId, $wsId);
        $days = (int) $str('days');
        if (!isset(DMS_REPORT_PERIODS[$days])) $days = 30;
        $rep = dms_report($ws, $days);
        dms_audit('report', 'workspace', $wsId, $wsId, 'success', "last $days days");
        dms_json($rep);
    }

    /* ── comparing two versions (dms/lib/compare.php) ── */
    case 'compare': {
        $d = dms_doc_for($u, $str('id'), DMS_P_PREVIEW);
        $ext = strtolower(pathinfo($d['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, DMS_COMPARE_EXT, true)) dms_json(['error' => 'Versions of this file type cannot be compared. PDF, Word, Excel, PowerPoint, text and CSV files can.'], 415);
        $vs = [];
        foreach (['from', 'to'] as $k) {
            $st = $conn->prepare('SELECT v.*, x.name AS uploaded_by_name FROM dms_versions v LEFT JOIN users x ON x.id = v.uploaded_by WHERE v.id = ? AND v.document_id = ?');
            $vid = $str($k);
            $st->bind_param('ss', $vid, $d['id']);
            $st->execute();
            $vs[$k] = $st->get_result()->fetch_assoc();
            if (!$vs[$k]) dms_json(['error' => 'Choose two versions of this file.'], 422);
            if (in_array($vs[$k]['scan_status'], ['pending', 'infected'], true)) dms_json(['error' => 'Version ' . $vs[$k]['version_no'] . ' is being scanned or is blocked, so it cannot be compared.'], 409);
        }
        if ($vs['from']['id'] === $vs['to']['id']) dms_json(['error' => 'Choose two different versions.'], 422);
        if ((int) $vs['from']['version_no'] > (int) $vs['to']['version_no']) [$vs['from'], $vs['to']] = [$vs['to'], $vs['from']];
        // one comparison at a time per person (until the request ends), so a burst cannot get past the limit below
        if ((int) $conn->query("SELECT GET_LOCK('dms_cmp_u" . (int) $u['id'] . "', 15)")->fetch_row()[0] !== 1) dms_json(['error' => 'Another comparison of yours is still running. Try again in a minute.'], 429);
        // the same rate limit as previews and downloads: a comparison reads two versions
        $w = (int) $DMS_CFG['dl_window_s'];
        $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND action IN ('download','preview','compare') AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? SECOND");
        $st->bind_param('ii', $u['id'], $w);
        $st->execute();
        if ((int) $st->get_result()->fetch_row()[0] + 2 > (int) $DMS_CFG['dl_limit']) {
            dms_audit('compare', 'document', $d['id'], $d['workspace_id'], 'denied', 'rate limit');
            dms_json(['error' => 'Too many files opened in a short time. Wait a few minutes and try again.'], 429);
        }
        $meta = static fn(array $v) => ['id' => $v['id'], 'version_no' => (int) $v['version_no'], 'size' => dms_bytes((int) $v['size_bytes']),
                                         'uploaded_by' => $v['uploaded_by_name'], 'created_at' => $v['created_at']];
        $label = 'v' . $vs['from']['version_no'] . ' with v' . $vs['to']['version_no'];
        if ($vs['from']['sha256'] === $vs['to']['sha256']) {
            dms_audit('compare', 'document', $d['id'], $d['workspace_id'], 'success', "$label: identical files");
            dms_json(['from' => $meta($vs['from']), 'to' => $meta($vs['to']), 'identical' => true, 'result' => ['added' => 0, 'removed' => 0, 'same' => true, 'rows' => [], 'truncated' => false]]);
        }
        try {
            $ta = dms_compare_text($vs['from'], $ext, $whyA);
            $tb = dms_compare_text($vs['to'], $ext, $whyB);
        } catch (Throwable $e) {
            // a version that fails its integrity check: the same alert as a download
            error_log('[dms] compare ' . $d['id'] . ': ' . $e->getMessage());
            dms_audit('compare', 'document', $d['id'], $d['workspace_id'], 'error', 'integrity: ' . $e->getMessage());
            foreach ($conn->query("SELECT id FROM users WHERE role = 'admin'")->fetch_all() as $a) {
                dms_notify((int) $a[0], 'security_alert', "Stored file failed its integrity check (document {$d['id']}). Possible tampering or storage fault.");
            }
            dms_json(['error' => 'A version of this file failed its integrity check, so it was not compared. IT has been told.'], 500);
        }
        if ($ta === null || $tb === null) {
            $why = $ta === null ? $whyA : $whyB;
            $no = $ta === null ? $vs['from']['version_no'] : $vs['to']['version_no'];
            dms_audit('compare', 'document', $d['id'], $d['workspace_id'], 'error', "$label: v$no $why");
            dms_json(['error' => $why === 'too large' ? "Version $no is too large to compare here. Download both versions instead."
                : "Version $no has no text to compare (a scanned page or a picture). Preview both versions instead."], 422);
        }
        $res = dms_compare($ta, $tb);
        dms_audit('compare', 'document', $d['id'], $d['workspace_id'], 'success',
                  $label . ($res === null ? ': too different' : ($res['same'] ? ': same text' : ": +{$res['added']} -{$res['removed']} lines")));
        dms_json(['from' => $meta($vs['from']), 'to' => $meta($vs['to']), 'identical' => false, 'result' => $res]);
    }

    /* ── sharing one file with someone outside the department (dms/lib/shares.php) ── */
    case 'shared_with_me': {
        if (!dms_shares_available()) dms_json(['documents' => []]);
        dms_json(['documents' => dms_shared_with_me($u)]);
    }
    case 'shares':
    case 'share_add':
    case 'share_revoke': {
        if (!dms_shares_available()) dms_json(['error' => 'Sharing is not set up yet (run sql/020_dms_shares.sql).'], 503);
        $d = dms_doc_for($u, $action === 'shares' ? $str('id') : dms_text($in['id'] ?? ''), DMS_P_VIEW);
        if ($action === 'shares') {
            if (dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') dms_json(['error' => 'Only the Dept Admin can see who a file is shared with.'], 403);
            dms_json(['shares' => dms_share_list($d), 'blocked' => dms_share_block($u, $d), 'max_days' => DMS_SHARE_MAX_DAYS,
                      'download_allowed' => $d['classification'] !== 'confidential']);
        }
        if ($action === 'share_add') {
            [$id, $err] = dms_share_add($u, $d, dms_text($in['who'] ?? ''), dms_int($in['days'] ?? 0), !empty($in['download']), dms_text($in['reason'] ?? ''));
            if ($err) dms_json(['error' => $err[0]], $err[1]);
            dms_json(['id' => $id]);
        }
        $err = dms_share_revoke($u, $d, dms_int($in['share_id'] ?? 0));
        if ($err) dms_json(['error' => $err[0]], $err[1]);
        dms_json(['ok' => true]);
    }

    /* ── related documents (dms/lib/links.php) ── */
    case 'links':
    case 'link_add':
    case 'link_remove': {
        if (!dms_links_available()) dms_json(['error' => 'Related files are not set up yet (run sql/019_dms_links.sql).'], 503);
        $d = dms_doc_for($u, $action === 'links' ? $str('id') : dms_text($in['id'] ?? ''), DMS_P_VIEW);
        if ($action === 'links') dms_json(['links' => dms_link_list($u, $d), 'can_add' => (bool) ($d['perms'] & DMS_P_EDIT_METADATA), 'max' => DMS_LINK_MAX]);
        if ($action === 'link_add') {
            [$id, $err] = dms_link_add($u, $d, dms_text($in['target_id'] ?? ''), dms_text($in['kind'] ?? 'related', 'related'), dms_text($in['note'] ?? ''));
            if ($err) dms_json(['error' => $err[0]], $err[1]);
            dms_json(['id' => $id]);
        }
        $err = dms_link_remove($u, $d, dms_int($in['link_id'] ?? 0));
        if ($err) dms_json(['error' => $err[0]], $err[1]);
        dms_json(['ok' => true]);
    }

    /* ── comments and @mentions (dms/lib/comments.php) ── */
    case 'comments':
    case 'comment_people':
    case 'comment_add':
    case 'comment_delete': {
        if (!dms_comments_available()) dms_json(['error' => 'Comments are not set up yet (run sql/018_dms_comments.sql).'], 503);
        $d = dms_doc_for($u, $action === 'comments' || $action === 'comment_people' ? $str('id') : dms_text($in['id'] ?? ''), DMS_P_VIEW);
        if (!dms_comment_can_read($u, $d)) dms_json(['error' => 'Only people who can open this file can see and write its comments.'], 403);
        if ($action === 'comments') dms_json(['comments' => dms_comment_list($u, $d), 'max' => DMS_COMMENT_MAX]);
        if ($action === 'comment_people') dms_json(['people' => array_values(dms_comment_people($u, $d))]);
        if ($action === 'comment_add') {
            $r = dms_comment_add($u, $d, dms_text($in['body'] ?? ''), is_array($in['mentions'] ?? null) ? $in['mentions'] : []);
            if (isset($r['error'])) dms_json($r, 422);
            dms_json($r);
        }
        $why = dms_comment_delete($u, $d, dms_int($in['comment_id'] ?? 0));
        if ($why !== null) dms_json(['error' => $why], str_starts_with($why, 'Only') ? 403 : 404);
        dms_json(['ok' => true]);
    }

    /* ── several files at once (dms/lib/bulk.php); moving and deleting several use move_doc / delete_doc per file ── */
    case 'bulk_classify': {
        $ids = dms_bulk_ids($in['ids'] ?? [], DMS_BULK_MAX);
        if ($ids === null) dms_json(['error' => 'Choose at most ' . DMS_BULK_MAX . ' files at a time.'], 422);
        if (!$ids) dms_json(['error' => 'Choose at least one file.'], 422);
        $cls = $str('classification');
        if (!in_array($cls, ['public', 'internal', 'confidential', 'restricted'], true)) dms_json(['error' => 'Choose a classification.'], 422);
        $res = dms_bulk_classify($u, $ids, $cls);
        dms_json(['results' => $res, 'changed' => count(array_filter($res, static fn($r) => $r['ok'] && empty($r['unchanged'])))]);
    }

    case 'download_zip': {
        $ids = dms_bulk_ids($in['ids'] ?? [], DMS_ZIP_MAX_FILES);
        if ($ids === null) dms_json(['error' => 'A ZIP can hold at most ' . DMS_ZIP_MAX_FILES . ' files. Choose fewer.'], 422);
        if (!$ids) dms_json(['error' => 'Choose at least one file.'], 422);
        // every file must be downloadable by this person, or nothing is sent (each refusal is audited)
        $docs = [];
        foreach ($ids as $id) $docs[] = dms_doc_for($u, $id, DMS_P_DOWNLOAD);
        $files = [];
        $total = 0;
        $used = [];
        foreach ($docs as $d) {
            $st = $conn->prepare('SELECT * FROM dms_versions WHERE id = ? AND document_id = ?');
            $st->bind_param('ss', $d['current_version_id'], $d['id']);
            $st->execute();
            $v = $st->get_result()->fetch_assoc();
            if (!$v || in_array($v['scan_status'], ['pending', 'infected'], true)) dms_json(['error' => '"' . $d['name'] . '" is being scanned or is blocked, so it cannot be downloaded yet. Leave it out and try again.'], 409);
            $total += (int) $v['size_bytes'];
            $files[] = ['doc' => $d, 'version' => $v, 'name' => dms_zip_name($d['name'], $used), 'mtime' => strtotime((string) $v['created_at']) ?: time()];
        }
        if ($total > (int) $DMS_CFG['zip_max_bytes']) {
            dms_json(['error' => 'These files come to ' . dms_bytes($total) . '; one ZIP can hold at most ' . dms_bytes((int) $DMS_CFG['zip_max_bytes']) . '. Choose fewer files.'], 413);
        }
        // the same rate limit as single downloads: every file in the ZIP counts
        $w = (int) $DMS_CFG['dl_window_s'];
        $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND action IN ('download','preview') AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? SECOND");
        $st->bind_param('ii', $u['id'], $w);
        $st->execute();
        $n = (int) $st->get_result()->fetch_row()[0];
        if ($n + count($files) > (int) $DMS_CFG['dl_limit']) {
            dms_audit('download_zip', null, null, $docs[0]['workspace_id'], 'denied', 'rate limit: ' . count($files) . ' files, ' . $n . ' already in the window');
            dms_json(['error' => 'That would be more downloads than allowed in a short time (' . (int) $DMS_CFG['dl_limit'] . ' in ' . intdiv($w, 60) . ' minutes). Wait a few minutes, or choose fewer files.'], 429);
        }
        // one ZIP at a time per person: each one holds a PHP worker while it decrypts and streams up to zip_max_bytes,
        // so a person (or a stuck browser retrying) cannot take many workers at once. The lock ends with the request.
        if ((int) $conn->query("SELECT GET_LOCK('dms_zip_u" . (int) $u['id'] . "', 0)")->fetch_row()[0] !== 1) {
            dms_json(['error' => 'A ZIP of yours is still being made. Wait for it to finish, then try again.'], 429);
        }
        // first pass: decrypt and check every file before anything is sent
        try {
            foreach ($files as $i => $f) $files[$i]['crc'] = dms_zip_crc($f['version']);
        } catch (Throwable $e) {
            error_log('[dms] zip ' . ($f['doc']['id'] ?? '?') . ': ' . $e->getMessage());
            dms_audit('download_zip', 'document', $f['doc']['id'], $f['doc']['workspace_id'], 'error', 'integrity: ' . $e->getMessage());
            foreach ($conn->query("SELECT id FROM users WHERE role = 'admin'")->fetch_all() as $a) {
                dms_notify((int) $a[0], 'security_alert', "Stored file failed its integrity check (document {$f['doc']['id']}). Possible tampering or storage fault.");
            }
            dms_json(['error' => '"' . $f['doc']['name'] . '" failed its integrity check, so the ZIP was not sent. IT has been told.'], 500);
        }
        if (dms_open_limit_hit($u, ['download', 'preview'], count($files), (int) $DMS_CFG['dl_limit'])) {
            dms_audit('download_zip', null, null, $docs[0]['workspace_id'], 'denied', 'rate limit: ' . count($files) . ' files');
            dms_json(['error' => 'Too many files opened in a short time. Wait a few minutes and try again.'], 429);
        }
        foreach ($files as $f) {
            $d = $f['doc'];
            dms_audit('download', 'document', $d['id'], $d['workspace_id'], 'success', 'v' . $f['version']['version_no'] . ' in a ZIP of ' . count($files));
            if (dms_ws_role($u, $d['workspace_id']) === null && dms_break_glass_active($u, $d['workspace_id'])) {
                $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
                $st->bind_param('s', $d['workspace_id']);
                $st->execute();
                foreach ($st->get_result()->fetch_all() as $r) dms_notify((int) $r[0], 'break_glass', "{$u['name']} (IT) downloaded \"{$d['name']}\" under break-glass access.");
            }
        }
        dms_open_unlock($u);
        $zipName = 'SJVN-documents-' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d-Hi') . '.zip';
        while (ob_get_level()) ob_end_clean();
        header_remove('X-Frame-Options');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipName . '"');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        header('Content-Length: ' . dms_zip_length($files));
        try {
            dms_zip_stream($files, static function (string $c) { echo $c; flush(); });
        } catch (Throwable $e) {
            // checked a moment ago, so this is a storage fault mid-stream: the ZIP stops short of Content-Length
            error_log('[dms] zip stream: ' . $e->getMessage());
            dms_audit('download_zip', null, null, $docs[0]['workspace_id'], 'error', 'stream: ' . $e->getMessage());
        }
        exit;
    }

    /* ── my documents (dms/lib/mydocs.php): recent, starred, checked out by me ── */
    case 'my_docs': {
        $kind = $str('kind');
        if (!in_array($kind, DMS_MY_KINDS, true)) $kind = 'recent';
        $docs = array_map(static function ($r) use ($utcIso) { $r['last_at'] = $utcIso($r['last_at']); return $r; }, dms_my_docs($u, $kind));
        dms_json(['kind' => $kind, 'documents' => $docs, 'counts' => dms_my_counts($u)]);
    }

    case 'star': {
        if (!dms_stars_available()) dms_json(['error' => 'Stars are not set up yet (sql/016_dms_my_docs.sql).'], 503);
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        $on = dms_star_set($u, $d, $str('on') !== '0');
        dms_json(['ok' => true, 'starred' => $on]);
    }

    case 'view_info':
    case 'view_page': {
        // Restricted files for people with view rights: watermarked page images only (dms/lib/viewpages.php)
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        if (!dms_view_pages_ok($u, $d, dms_folder_perms($u, dms_fetch_folder($d['folder_id'])))) dms_not_found();
        $ext = strtolower(pathinfo($d['name'], PATHINFO_EXTENSION));
        $st = $conn->prepare('SELECT * FROM dms_versions WHERE id = ? AND document_id = ?');
        $st->bind_param('ss', $d['current_version_id'], $d['id']);
        $st->execute();
        $v = $st->get_result()->fetch_assoc();
        if (!$v || in_array($v['scan_status'], ['pending', 'infected'], true)) dms_not_found();
        if (!in_array($ext, DMS_VIEW_TYPES, true)) {
            // Office or text file: the pages come from its PDF preview copy
            $r = dms_rendition_for($v, $ext, $why);
            if (!$r) {
                dms_audit($action === 'view_info' ? 'view_restricted' : 'view_page', 'document', $d['id'], $d['workspace_id'], 'error', 'preview copy: ' . $why);
                dms_json(['error' => 'A view of this file could not be made.'], 422);
            }
            $v = ['storage_key' => $r['storage_key'], 'wrapped_dek' => $r['wrapped_dek'], 'sha256' => $r['sha256'], 'size_bytes' => $r['size_bytes']];
            $ext = 'pdf';
        }
        if ($action === 'view_info') {
            dms_audit('view_restricted', 'document', $d['id'], $d['workspace_id'], 'success', 'opened watermarked view');
            dms_json(['pages' => dms_view_page_count($v, $ext)]);
        }
        $page = max(1, min(DMS_VIEW_MAX_PAGES, dms_int($_GET['page'] ?? 1, 1)));
        $w = (int) $DMS_CFG['dl_window_s'];
        $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log WHERE user_id = ? AND action = 'view_page' AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? SECOND");
        $st->bind_param('ii', $u['id'], $w);
        $st->execute();
        if ((int) $st->get_result()->fetch_row()[0] >= (int) $DMS_CFG['view_page_limit']) {
            dms_audit('view_page', 'document', $d['id'], $d['workspace_id'], 'denied', 'rate limit');
            dms_json(['error' => 'Too many pages viewed in a short time. Wait a few minutes and try again.'], 429);
        }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $stamp = $u['name'] . ' · ' . ($u['employee_id'] ?? '') . ' · ' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('j M Y g:i a') . ' IST · ' . $ip;
        $png = dms_view_page_png($v, $ext, $page, $stamp);
        if ($png === null) dms_not_found();
        if (dms_open_limit_hit($u, ['view_page'], 1, (int) $DMS_CFG['view_page_limit'])) {
            dms_audit('view_page', 'document', $d['id'], $d['workspace_id'], 'denied', 'rate limit');
            dms_json(['error' => 'Too many pages viewed in a short time. Wait a few minutes and try again.'], 429);
        }
        dms_audit('view_page', 'document', $d['id'], $d['workspace_id'], 'success', 'page ' . $page);
        dms_open_unlock($u);
        while (ob_get_level()) ob_end_clean();
        header_remove('X-Frame-Options');
        header('Content-Type: image/png');
        header('Content-Length: ' . strlen($png));
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="page.png"');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        echo $png;
        exit;
    }

    case 'search': {
        $ws = $str('workspace_id');
        $type = $str('type');
        $exp = $str('expiring');
        $filters = ['type' => isset(dms_doc_types()[$type]) ? $type : null,
                    'expiring' => dms_doc_types_available() && in_array($exp, ['30', '90', 'expired'], true) ? $exp : null];
        $year = $str('year');
        $filters['year'] = preg_match('/^(19|20)\d\d$/', $year) ? (int) $year : null;
        // a field of the chosen type that must contain some words ("Supplier" contains "BHEL")
        $fkey = $str('field');
        $fval = trim(mb_substr($str('value'), 0, 100));
        $filters['field'] = null;
        if ($filters['type'] && $fkey !== '' && mb_strlen($fval) >= 2) {
            foreach (dms_doc_types()[$filters['type']]['fields'] as $f) if ($f['key'] === $fkey && preg_match('/^[a-z0-9_]{1,40}$/', $fkey)) $filters['field'] = [$fkey, $fval];
        }
        $res = dms_search($u, mb_substr($str('q'), 0, 100), dms_is_uuid($ws) ? $ws : null, $filters);
        dms_audit('search', null, null, dms_is_uuid($ws) ? $ws : null, 'success', 'q=' . mb_substr($str('q'), 0, 100)
                  . ($filters['type'] ? ' type=' . $filters['type'] : '') . ($filters['expiring'] ? ' expiring=' . $filters['expiring'] : '')
                  . ($filters['year'] ? ' year=' . $filters['year'] : '') . ($filters['field'] ? ' ' . $filters['field'][0] . '~' . $filters['field'][1] : '') . ' hits=' . count($res));
        dms_json(['results' => $res]);
    }

    case 'download':
    case 'preview': {
        $need = $action === 'download' ? DMS_P_DOWNLOAD : DMS_P_PREVIEW;
        $d = dms_doc_for($u, $str('id'), $need);
        $ext = strtolower(pathinfo($d['name'], PATHINFO_EXTENSION));
        if ($action === 'preview' && !dms_previewable_ext($ext)) dms_json(['error' => 'This file type has no preview. Download it instead.'], 415);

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
        $copy = '';
        if ($action === 'preview' && !isset($DMS_CFG['previewable'][$ext])) {
            // Office or text file: serve its PDF preview copy (dms/lib/rendition.php), made now if needed
            $r = dms_rendition_for($v, $ext, $why);
            if (!$r) {
                dms_audit('preview', 'document', $d['id'], $d['workspace_id'], 'error', 'v' . $v['version_no'] . ' preview copy: ' . $why);
                dms_json(['error' => $why === 'too large' ? 'This file is too large to preview. Download it instead.'
                                                          : 'A preview of this file could not be made. Download it instead.'], 422);
            }
            $v = ['storage_key' => $r['storage_key'], 'wrapped_dek' => $r['wrapped_dek'], 'sha256' => $r['sha256'],
                  'size_bytes' => $r['size_bytes'], 'version_no' => $v['version_no']];
            $ext = 'pdf';
            $copy = ' (PDF copy)';
        }

        if (dms_open_limit_hit($u, ['download', 'preview'], 1, (int) $DMS_CFG['dl_limit'])) {
            dms_audit($action, 'document', $d['id'], $d['workspace_id'], 'denied', 'rate limit');
            dms_json(['error' => 'Too many files opened in a short time. Wait a few minutes and try again.'], 429);
        }
        dms_audit($action, 'document', $d['id'], $d['workspace_id'], 'success', 'v' . $v['version_no'] . $copy . ($d['perms'] && dms_ws_role($u, $d['workspace_id']) === null ? ' [' . (dms_break_glass_active($u, $d['workspace_id']) ? 'BREAK-GLASS' : (dms_share_active($u, $d['id']) ? 'shared' : 'policy')) . ']' : ''));
        dms_open_unlock($u);   // before the file is sent: a slow download must not hold up the next one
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
        $fname = $copy !== '' ? $d['name'] . '.pdf' : $d['name'];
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
        // a notification about a file (mentions, comments) carries where it is, so the list can open it; the file
        // itself is still checked when it is opened
        $st = $conn->prepare(dms_comments_available()
            ? 'SELECT n.id, n.kind, n.message, n.is_read, n.created_at, n.document_id, d.workspace_id, d.folder_id
               FROM dms_notifications n LEFT JOIN dms_documents d ON d.id = n.document_id AND d.deleted_at IS NULL
               WHERE n.user_id = ? ORDER BY n.id DESC LIMIT 50'
            : 'SELECT id, kind, message, is_read, created_at FROM dms_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50');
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
        $size = dms_int($in['size'] ?? 0);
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
        if (empty($_FILES['file'])) dms_json(['error' => 'No file was received. The file may be larger than the server allows.'], 400);
        $fileIn = $_FILES['file'];
        if (!isset($fileIn['error']) || is_array($fileIn['error'])) dms_json(['error' => 'One file per field.'], 422);
        if ($fileIn['error'] !== UPLOAD_ERR_OK) {
            $why = in_array($fileIn['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The file is larger than the limit.' : 'The upload did not complete. Try again.';
            dms_audit('upload', 'folder', $f['id'], $f['workspace_id'], 'denied', 'validation: ' . $why);
            dms_json(['error' => $why], 422);
        }
        $r = dms_ingest($u, $f, (string) $fileIn['tmp_name'], (string) $fileIn['name'],
                        ['title' => $str('title'), 'classification' => $str('classification')], $doc);
        if (!$r['ok']) {
            if (!empty($r['gone'])) dms_not_found();
            dms_json(array_intersect_key($r, ['error' => 1, 'conflict' => 1, 'document_id' => 1, 'quota' => 1]), $r['code']);
        }
        dms_json(['ok' => true, 'document_id' => $r['document_id'], 'version' => $r['version'], 'status' => $r['status'],
                  'scan' => $r['scan'], 'duplicate_of' => $r['duplicate_of']]);
    }

    /* ── chunked, resumable upload (large files) ───────────────────── */
    case 'upload_start': {
        // the same permission, size, type, quota and name checks as a single upload, before any byte is sent
        $asVersionOf = $str('document_id');
        if ($asVersionOf !== '') {
            $doc = dms_doc_for($u, $asVersionOf, DMS_P_NEW_VERSION | DMS_P_VIEW);
            $f = $doc['folder'];
            if (!(dms_folder_perms($u, $f) & DMS_P_UPLOAD) && !($doc['perms'] & DMS_P_NEW_VERSION)) dms_deny('upload', 'document', $doc['id'], $doc['workspace_id']);
        } else {
            $doc = null;
            $f = dms_folder_for($u, $str('folder_id'), DMS_P_UPLOAD);
        }
        $ws = dms_workspace($f['workspace_id']);
        if ($ws['status'] !== 'active' || $ws['project_status'] !== 'active') dms_json(['error' => 'This workspace is read-only.'], 409);
        $name = dms_clean_name($str('name'), 200);
        $size = dms_int($in['size'] ?? 0);
        if ($name === null) dms_json(['error' => 'The file name has characters that are not allowed.'], 422);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($DMS_CFG['allowed_types'][$ext])) dms_json(['error' => "Files of type .$ext are not allowed."], 422);
        if ($doc && strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION)) !== $ext) dms_json(['error' => 'A new version must be the same file type as the document.'], 422);
        if ($size <= 0) dms_json(['error' => 'The file is empty.'], 422);
        if ($size > $DMS_CFG['max_upload_bytes']) dms_json(['error' => 'The file is larger than ' . dms_bytes($DMS_CFG['max_upload_bytes']) . '.'], 422);
        if ($size > dms_quota_remaining($ws)) dms_json(['error' => 'Not enough storage left in this department (' . dms_bytes(dms_quota_remaining($ws)) . ' free).', 'quota' => true], 413);
        if (!$doc) {
            $st = $conn->prepare('SELECT id FROM dms_documents WHERE folder_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
            $st->bind_param('ss', $f['id'], $name);
            $st->execute();
            if ($ex = $st->get_result()->fetch_row()) {
                dms_json(['error' => "A file named \"$name\" is already in this folder. Upload it as a new version or rename it first.", 'conflict' => true, 'document_id' => $ex[0]], 409);
            }
        }
        dms_upload_reap($conn, 20);
        // counted and added under a lock, or several started at the same moment would all pass
        if ((int) $conn->query("SELECT GET_LOCK('dms_up_u" . (int) $u['id'] . "', 10)")->fetch_row()[0] !== 1) dms_json(['error' => 'Too many uploads are starting at once. Try again in a minute.'], 429);
        $st = $conn->prepare('SELECT COUNT(*) FROM dms_upload_sessions WHERE user_id = ?');
        $st->bind_param('i', $u['id']);
        $st->execute();
        if ((int) $st->get_result()->fetch_row()[0] >= DMS_UPLOAD_MAX_OPEN) dms_json(['error' => 'You already have ' . DMS_UPLOAD_MAX_OPEN . ' uploads in progress. Let them finish, or cancel one.'], 429);
        $id = dms_uuid4();
        $title = mb_substr(trim($str('title')), 0, 250) ?: null;
        $cls = in_array($str('classification'), ['public', 'internal', 'confidential', 'restricted'], true) ? $str('classification') : 'internal';
        $docId = $doc['id'] ?? null;
        $old = umask(0077);
        $made = @file_put_contents(dms_upload_part($id), '') !== false;
        umask($old);
        if (!$made) throw new RuntimeException('upload folder not writable');
        $st = $conn->prepare('INSERT INTO dms_upload_sessions (id, user_id, workspace_id, folder_id, document_id, name, size_bytes, title, classification, expires_at)
                              VALUES (?,?,?,?,?,?,?,?,?, NOW() + INTERVAL ' . DMS_UPLOAD_TTL_H . ' HOUR)');
        $st->bind_param('sissssiss', $id, $u['id'], $ws['id'], $f['id'], $docId, $name, $size, $title, $cls);
        $st->execute();
        dms_json(['ok' => true, 'upload_id' => $id, 'chunk_size' => dms_chunk_size(), 'received' => 0]);
    }

    case 'upload_chunk':
    case 'upload_status':
    case 'upload_finish':
    case 'upload_abort': {
        // an upload belongs to the person who started it; anyone else gets 404
        $uid = $str('upload_id');
        if (!dms_is_uuid($uid)) dms_not_found();
        $st = $conn->prepare('SELECT * FROM dms_upload_sessions WHERE id = ? AND user_id = ? AND expires_at > NOW()');
        $st->bind_param('si', $uid, $u['id']);
        $st->execute();
        $up = $st->get_result()->fetch_assoc();
        if (!$up) dms_not_found();
        $part = dms_upload_part($up['id']);
        $size = (int) $up['size_bytes'];

        if ($action === 'upload_status') dms_json(['ok' => true, 'received' => (int) $up['received_bytes'], 'size' => $size]);

        if ($action === 'upload_abort') {
            $st = $conn->prepare('DELETE FROM dms_upload_sessions WHERE id = ? AND user_id = ?');
            $st->bind_param('si', $up['id'], $u['id']);
            $st->execute();
            @unlink($part);
            dms_json(['ok' => true]);
        }

        if ($action === 'upload_chunk') {
            $offset = dms_int($in['offset'] ?? -1, -1);
            $c = $_FILES['chunk'] ?? null;
            if (!$c || !isset($c['error']) || is_array($c['error']) || $c['error'] !== UPLOAD_ERR_OK) dms_json(['error' => 'The chunk did not arrive. Try again.'], 400);
            $testSeam = PHP_SAPI === 'cli' && defined('DMS_TEST');
            if (!is_uploaded_file($c['tmp_name']) && !$testSeam) dms_json(['error' => 'Invalid upload.'], 400);
            $len = (int) filesize($c['tmp_name']);
            if ($len <= 0 || $len > dms_chunk_size()) dms_json(['error' => 'Chunks must be between 1 byte and ' . dms_bytes(dms_chunk_size()) . '.'], 422);
            // the row lock serialises chunks of one upload; a chunk at the wrong offset (a retry, or a second tab)
            // is answered with the offset the server has, so the browser carries on from there
            $conn->begin_transaction();
            try {
                $st = $conn->prepare('SELECT received_bytes FROM dms_upload_sessions WHERE id = ? FOR UPDATE');
                $st->bind_param('s', $up['id']);
                $st->execute();
                $have = (int) ($st->get_result()->fetch_row()[0] ?? -1);
                if ($have < 0) { $conn->rollback(); dms_not_found(); }
                if ($offset !== $have) { $conn->rollback(); dms_json(['error' => 'Out of order.', 'received' => $have], 409); }
                if ($have + $len > $size) { $conn->rollback(); dms_json(['error' => 'More data than the file size given at the start.'], 422); }
                clearstatcache(true, $part);
                if (!is_file($part) || filesize($part) !== $have) {
                    // the bytes on disk and the row disagree (a crash mid-write): keep what the row vouches for
                    $fh = @fopen($part, 'c');
                    if (!$fh || !ftruncate($fh, $have)) throw new RuntimeException('upload part unusable');
                    fclose($fh);
                }
                $out = fopen($part, 'ab');
                $in2 = fopen($c['tmp_name'], 'rb');
                if (!$out || !$in2) throw new RuntimeException('upload part unwritable');
                $copied = stream_copy_to_stream($in2, $out);
                fflush($out);
                fclose($in2);
                fclose($out);
                if ($copied !== $len) throw new RuntimeException('short chunk write');
                $st = $conn->prepare('UPDATE dms_upload_sessions SET received_bytes = received_bytes + ? WHERE id = ?');
                $st->bind_param('is', $len, $up['id']);
                $st->execute();
                $conn->commit();
            } catch (Throwable $e) {
                try { $conn->rollback(); } catch (Throwable $x) {}
                throw $e;
            }
            dms_json(['ok' => true, 'received' => $have + $len]);
        }

        // upload_finish: claim the upload (only one request can), check the person may still upload there, ingest
        if ((int) $up['received_bytes'] !== $size) dms_json(['error' => 'The upload is not complete yet.', 'received' => (int) $up['received_bytes']], 409);
        $st = $conn->prepare('DELETE FROM dms_upload_sessions WHERE id = ? AND user_id = ? AND received_bytes = size_bytes');
        $st->bind_param('si', $up['id'], $u['id']);
        $st->execute();
        if ($st->affected_rows !== 1) dms_not_found();
        register_shutdown_function(static function () use ($part) { @unlink($part); });   // also on an early exit (404, 410)
        try {
            clearstatcache(true, $part);
            if (!is_file($part) || filesize($part) !== $size) dms_json(['error' => 'The uploaded data was lost on the server. Upload the file again.'], 410);
            if ($up['document_id'] !== null) {
                $doc = dms_doc_for($u, $up['document_id'], DMS_P_NEW_VERSION | DMS_P_VIEW);
                $f = $doc['folder'];
                if (!(dms_folder_perms($u, $f) & DMS_P_UPLOAD) && !($doc['perms'] & DMS_P_NEW_VERSION)) dms_deny('upload', 'document', $doc['id'], $doc['workspace_id']);
            } else {
                $doc = null;
                $f = dms_folder_for($u, $up['folder_id'], DMS_P_UPLOAD);
            }
            $r = dms_ingest($u, $f, $part, $up['name'], ['title' => $up['title'], 'classification' => $up['classification']], $doc,
                            ['server_file' => true, 'detail' => 'chunked']);
        } finally {
            @unlink($part);
        }
        if (!$r['ok']) {
            if (!empty($r['gone'])) dms_not_found();
            dms_json(array_intersect_key($r, ['error' => 1, 'conflict' => 1, 'document_id' => 1, 'quota' => 1]), $r['code']);
        }
        dms_json(['ok' => true, 'document_id' => $r['document_id'], 'version' => $r['version'], 'status' => $r['status'],
                  'scan' => $r['scan'], 'duplicate_of' => $r['duplicate_of']]);
    }

    /* ── folders ────────────────────────────────────────────────── */
    case 'mkdir': {
        $p = dms_folder_for($u, $str('parent_id'), DMS_P_CREATE_FOLDER);
        $name = dms_clean_name($str('name'));
        if ($name === null) dms_json(['error' => 'Folder names cannot be empty, longer than 120 characters, or contain / \\ : * ? " < > |.'], 422);
        if ((int) $p['depth'] + 1 > $DMS_CFG['max_folder_depth']) dms_json(['error' => 'Folders cannot be nested more than ' . $DMS_CFG['max_folder_depth'] . ' levels deep.'], 422);
        try {
            $id = dms_folder_insert($p, $name, $u['id']);
        } catch (DomainException $e) {   // the parent changed since it was read above
            if ($e->getMessage() === 'gone') dms_not_found();
            if ($e->getMessage() === 'depth') dms_json(['error' => 'Folders cannot be nested more than ' . $DMS_CFG['max_folder_depth'] . ' levels deep.'], 422);
            dms_json(['error' => 'Another folder is being moved. Try again in a minute.'], 503);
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
        if (!dms_tree_lock($f['workspace_id'])) dms_json(['error' => 'Another folder is being moved. Try again in a minute.'], 503);
        $f = dms_folder_for($u, $f['id'], DMS_P_MOVE);   // read again: another move may have just finished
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
        if (($why = dms_folder_delete_block($ids)) !== null) { dms_audit('delete', 'folder', $f['id'], $f['workspace_id'], 'denied', 'retention/hold'); dms_json(['error' => 'This folder cannot be deleted. ' . $why], 409); }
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
        $id = dms_int($in['id'] ?? 0);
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
        $isDA  = dms_ws_role($u, $d['workspace_id']) === 'dept_admin';
        $title = mb_substr(trim($str('title')), 0, 250) ?: null;
        // a client that sends no description (older scripts, bulk tools) leaves the stored one as it is
        $desc  = array_key_exists('description', $in) ? dms_description_clean($in['description']) : ($d['description'] ?? null);
        $num   = mb_substr(trim($str('doc_number')), 0, 80) ?: null;
        $type  = mb_substr(trim($str('doc_type')), 0, 60) ?: null;
        $tags  = mb_substr(trim($str('tags')), 0, 500) ?: null;
        $date  = $str('doc_date');
        if (isset($in['doc_date']) && !is_string($in['doc_date'])) $date = 'x';   // a number or a list is not "empty"
        // empty clears the date; a date that does not exist is refused, never saved as "no date"
        if ($date === '') $date = null;
        elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            dms_json(['error' => 'The document date does not exist. Choose a date from the calendar, or leave it empty.'], 422);
        }
        $cls   = $str('classification');
        if (!in_array($cls, ['public', 'internal', 'confidential', 'restricted'], true)) $cls = $d['classification'];
        // lowering a classification is a Dept Admin decision
        $rank = ['public' => 0, 'internal' => 1, 'confidential' => 2, 'restricted' => 3];
        if ($rank[$cls] < $rank[$d['classification']] && !$isDA) {
            dms_json(['error' => 'Only the Dept Admin can lower a classification.'], 403);
        }

        /* document types (dms/lib/doctypes.php). A client that sends type_code uses the standard types; one that does
           not (older scripts, bulk tools) keeps the free-text doc_type and doc_number exactly as before. */
        $typed = dms_doc_types_available() && array_key_exists('type_code', $in);
        $numbered = dms_doc_types_available() && $d['numbered_at'] !== null;
        $fields = dms_doc_types_available() ? dms_type_fields_of($d) : [];
        $expires = $d['expires_on'] ?? null;
        $giveNumber = null;
        if ($numbered) $num = $d['doc_number'];          // a given number never changes
        if ($typed) {
            $code = $str('type_code');
            $types = dms_doc_types();
            $t = $code === '' ? null : ($types[$code] ?? null);
            if ($code !== '' && !$t) dms_json(['error' => 'Choose a document type from the list.'], 422);
            $oldType = dms_doc_type_for_label($d['doc_type']);
            if ($numbered && !$t) dms_json(['error' => 'This document has the number ' . $d['doc_number'] . ', so it must keep a type.'], 409);
            if ($numbered && $t && (!$oldType || $oldType['code'] !== $t['code']) && !$isDA) {
                dms_json(['error' => 'This document already has the number ' . $d['doc_number'] . '. Only the Dept Admin can change its type; the number stays.'], 403);
            }
            $posted = $in['fields'] ?? [];
            if (!is_array($posted)) $posted = [];
            if ($t) {
                [$fields, $expires, $errs] = dms_type_fields_clean($t, $posted);
                if ($errs) dms_json(['error' => reset($errs), 'fields' => $errs], 422);
                $type = $t['label'];
                if (!$numbered) {
                    if ($d['doc_number'] !== null && $d['doc_number'] !== '') $fields['earlier_number'] = mb_substr($d['doc_number'], 0, 80);
                    $giveNumber = $t['code'];
                }
            } else {
                // no standard type: a free-text number may still be recorded (a number from outside, for example)
                $fields = [];
                $expires = null;
                $type = ($d['doc_type'] !== null && !dms_doc_type_for_label($d['doc_type'])) ? $d['doc_type'] : null;   // keep an old free-text type
            }
        }
        // type and date decide retention: while a file is held or under retention only the Dept Admin may change them
        $retNow = dms_delete_block($d) !== null;
        if ($retNow && (mb_strtolower((string) $type) !== mb_strtolower((string) $d['doc_type']) || $date !== $d['doc_date']) && !$isDA) {
            dms_json(['error' => 'This file is under legal hold or a retention rule: only the Dept Admin can change its type or date.'], 403);
        }

        $conn->begin_transaction();
        try {
            $numberedAt = $d['numbered_at'] ?? null;
            if ($giveNumber !== null) {
                // re-read under lock: two people saving the same file at once must not both number it
                $st = $conn->prepare('SELECT numbered_at, doc_number FROM dms_documents WHERE id = ? FOR UPDATE');
                $st->bind_param('s', $d['id']);
                $st->execute();
                $now = $st->get_result()->fetch_assoc();
                if ($now['numbered_at'] !== null) {
                    $num = $now['doc_number'];
                    $numberedAt = $now['numbered_at'];
                    $giveNumber = null;
                } else {
                    $num = dms_next_number(dms_workspace($d['workspace_id']), $giveNumber);
                    $numberedAt = gmdate('Y-m-d H:i:s');
                }
            }
            if (dms_doc_types_available()) {
                $fj = $fields ? json_encode($fields, JSON_UNESCAPED_UNICODE) : null;
                $st = $conn->prepare('UPDATE dms_documents SET title = ?, doc_number = ?, doc_type = ?, tags = ?, doc_date = ?, classification = ?,
                                             type_fields = ?, expires_on = ?, numbered_at = ? WHERE id = ?');
                $st->bind_param('ssssssssss', $title, $num, $type, $tags, $date, $cls, $fj, $expires, $numberedAt, $d['id']);
            } else {
                $st = $conn->prepare('UPDATE dms_documents SET title = ?, doc_number = ?, doc_type = ?, tags = ?, doc_date = ?, classification = ? WHERE id = ?');
                $st->bind_param('sssssss', $title, $num, $type, $tags, $date, $cls, $d['id']);
            }
            $st->execute();
            if (dms_description_available() && $desc !== ($d['description'] ?? null)) {
                $st = $conn->prepare('UPDATE dms_documents SET description = ? WHERE id = ?');
                $st->bind_param('ss', $desc, $d['id']);
                $st->execute();
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        if (in_array($cls, ['confidential', 'restricted'], true) && dms_text_index_available()) {
            $st = $conn->prepare('DELETE FROM dms_doc_text WHERE document_id = ?');   // never keep plain text of a confidential file
            $st->bind_param('s', $d['id']);
            $st->execute();
        }
        $note = [];
        if ($cls !== $d['classification']) $note[] = "classification {$d['classification']} → $cls";
        if ((string) $type !== (string) $d['doc_type']) $note[] = 'type ' . ($d['doc_type'] ?? '—') . ' → ' . ($type ?? '—');
        dms_audit('edit_metadata', 'document', $d['id'], $d['workspace_id'], 'success', $note ? implode('; ', $note) : null);
        if ($giveNumber !== null) dms_audit('doc_number', 'document', $d['id'], $d['workspace_id'], 'success', 'number ' . $num . ' given (type ' . $giveNumber . ')');
        dms_json(['ok' => true, 'doc_number' => $num, 'numbered' => $numberedAt !== null, 'new_number' => $giveNumber !== null]);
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

    case 'legal_hold': {
        // Dept Admin only: put a live file under legal hold (reason required) or lift it
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        if (dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') dms_deny('legal_hold', 'document', $d['id'], $d['workspace_id']);
        $on = !empty($in['on']) && $in['on'] !== '0' && $in['on'] !== 'false';
        $reason = mb_substr(trim($str('reason')), 0, 500);
        if ($on && mb_strlen($reason) < 10) dms_json(['error' => 'Give the reason for the hold (case, order or inquiry number): at least 10 characters.'], 422);
        if (!$on && mb_strlen($reason) < 5) dms_json(['error' => 'Say why the hold is being lifted: at least 5 characters.'], 422);
        if ($on) {
            $st = $conn->prepare('UPDATE dms_documents SET legal_hold = 1, legal_hold_reason = ?, legal_hold_by = ?, legal_hold_at = NOW() WHERE id = ? AND deleted_at IS NULL AND legal_hold = 0');
            $st->bind_param('sis', $reason, $u['id'], $d['id']);
        } else {
            $st = $conn->prepare('UPDATE dms_documents SET legal_hold = 0, legal_hold_reason = NULL, legal_hold_by = NULL, legal_hold_at = NULL WHERE id = ? AND legal_hold = 1');
            $st->bind_param('s', $d['id']);
        }
        $st->execute();
        if ($st->affected_rows !== 1) dms_json(['error' => $on ? 'This file is already under legal hold.' : 'This file is not under legal hold.'], 409);
        dms_audit($on ? 'legal_hold_set' : 'legal_hold_lift', 'document', $d['id'], $d['workspace_id'], 'success', $reason);
        dms_json(['ok' => true, 'legal_hold' => $on]);
    }

    case 'delete_doc': {
        $d = dms_doc_for($u, $str('id'), DMS_P_DELETE);
        if ($d['locked_by'] && (int) $d['locked_by'] !== $u['id']) dms_json(['error' => 'This file is checked out by someone else.'], 409);
        if (($why = dms_delete_block($d)) !== null) { dms_audit('delete', 'document', $d['id'], $d['workspace_id'], 'denied', 'retention/hold'); dms_json(['error' => $why], 409); }
        $st = $conn->prepare('UPDATE dms_documents SET deleted_at = NOW(), deleted_by = ?, locked_by = NULL, locked_at = NULL WHERE id = ? AND legal_hold = 0');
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
        if ((int) $d['legal_hold'] === 1) dms_json(['error' => 'This file is under legal hold: its versions cannot be changed until the Dept Admin lifts it.'], 409);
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
            dms_quota_row_lock($d['workspace_id']);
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
        if (!dms_grant_lock()) dms_json(['error' => 'Another person is being added right now. Try again in a minute.'], 503);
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
        $id = dms_int($in['id'] ?? 0);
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
            // files shared with them on their own (before they joined) close too: removed means removed
            $ended = dms_shares_end_for((int) $a['user_id'], $a['workspace_id'], $u['id']);
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $x) {}
            throw $e;
        }
        dms_notify((int) $a['user_id'], 'access', 'Your access to a department document workspace was removed.');
        dms_audit('role_revoke', 'user', (string) $a['user_id'], $a['workspace_id'], 'success', $a['role']);
        dms_shares_ended_audit($ended, (int) $a['user_id'], 'removed from the department');
        dms_json(['ok' => true]);
    }

    case 'transfer_ownership': {
        // on transfer / separation: hand a person's files in this workspace to another member
        $wsId = $str('workspace_id');
        $ws = dms_is_uuid($wsId) ? dms_workspace($wsId) : null;
        if (!$ws || dms_ws_role($u, $wsId) !== 'dept_admin') dms_not_found();
        if (dms_ws_read_only($ws)) dms_json(['error' => 'This workspace is read-only (archived or project closed).'], 409);
        $from = dms_int($in['from_user'] ?? 0);
        $to = dms_int($in['to_user'] ?? 0);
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

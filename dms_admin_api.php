<?php
/*
 * DMS administration API (JSON): projects, workspaces, quotas, role assignments, break-glass, audit.
 * Super Admin = users.role 'admin'. Project Admin = dms_role_assignments 'project_admin'. Auditor = 'auditor'.
 * None of these roles reads file content here: there is no content action in this file.
 */
require __DIR__ . '/dms/bootstrap.php';

$u = dms_require_user(true);
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

const ADM_GET  = ['approvals', 'key_status', 'overview', 'users_lookup', 'bg_list', 'audit', 'audit_export', 'audit_verify', 'roles', 'import_runs', 'retention_rules'];
const ADM_POST = ['approval_decide', 'create_project', 'update_project', 'create_workspace', 'update_workspace', 'assign_role', 'revoke_role',
                  'set_org_quota', 'bg_request', 'bg_decide', 'bg_end', 'csv_setup', 'retention_set', 'retention_remove'];

if (in_array($action, ADM_POST, true)) {
    if (!$isPost) dms_json(['error' => 'Use POST.'], 405);
    dms_check_csrf();
} elseif (!in_array($action, ADM_GET, true)) {
    dms_json(['error' => 'Unknown action.'], 400);
}
/* Nothing below writes to the session. PHP keeps it locked until the request ends, so without this a long download or a
   ZIP held up every other page of the same person until it was finished. ($_SESSION can still be read.) */
session_write_close();

$in = $isPost ? dms_input() : $_GET;
$str = static fn(string $k): string => is_string($in[$k] ?? null) ? trim((string) $in[$k]) : '';
$gb  = static fn($v): int => dms_gb_bytes($v)   // quotas are entered in GB
    ?? dms_json(['error' => 'The quota must be a number of GB from 0 to ' . number_format(DMS_QUOTA_MAX_GB) . '.'], 422);
$quotaLock = static function (): void {   // held until this request ends
    if (!dms_quota_lock()) dms_json(['error' => 'Another quota change is being saved. Try again in a minute.'], 503);
};

$requireSuper = static function () use ($u, $action) {
    if (!$u['is_super']) { dms_audit('admin_' . $action, null, null, null, 'denied'); dms_denied_watch($u['id']); dms_not_found(); }
};
$requireProjectManager = static function (string $projectId) use ($u, $action) {
    if (!$u['is_super'] && !dms_is_project_admin($u, $projectId)) { dms_audit('admin_' . $action, 'project', $projectId, null, 'denied'); dms_denied_watch($u['id']); dms_not_found(); }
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
/* the folder template new departments of a project start with (dms/config.php folder_templates); the key saved,
   or null when none was given, it is not known, or sql/028 is not applied */
$setTemplate = static function (string $projectId, string $key) use ($conn): ?string {
    global $DMS_CFG;
    if ($key === '' || !isset($DMS_CFG['folder_templates'][$key])) return null;
    if (!$conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_projects' AND column_name = 'folder_template' LIMIT 1")->fetch_row()) return null;
    $st = $conn->prepare('UPDATE dms_projects SET folder_template = ? WHERE id = ?');
    $st->bind_param('ss', $key, $projectId);
    $st->execute();
    return $key;
};
$project = static function (string $id) use ($conn): ?array {
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_projects WHERE id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
};

try {
    switch ($action) {

    case 'overview': {
        $managed = dms_managed_project_ids($u);
        $isAud = dms_is_auditor($u);
        if ($managed === [] && !$isAud) dms_not_found();
        $projects = $conn->query('SELECT * FROM dms_projects ORDER BY code')->fetch_all(MYSQLI_ASSOC);
        $wsRows = $conn->query('SELECT id, project_id, department, quota_bytes, used_bytes, reserved_bytes, status,
                                       (SELECT COUNT(*) FROM dms_documents d WHERE d.workspace_id = w.id) AS files,
                                       (SELECT COUNT(*) FROM dms_role_assignments r WHERE r.workspace_id = w.id) AS members
                                FROM dms_workspaces w ORDER BY department')->fetch_all(MYSQLI_ASSOC);
        $byProject = [];
        foreach ($wsRows as $w) $byProject[$w['project_id']][] = $w;
        $out = [];
        foreach ($projects as $p) {
            if ($managed !== null && !in_array($p['id'], $managed, true)) continue;
            $ws = $byProject[$p['id']] ?? [];
            $admins = $conn->query("SELECT r.id, u.name, u.employee_id FROM dms_role_assignments r JOIN users u ON u.id = r.user_id
                                    WHERE r.role = 'project_admin' AND r.project_id = '" . $conn->real_escape_string($p['id']) . "'")->fetch_all(MYSQLI_ASSOC);
            foreach ($ws as &$w) {
                $w['dept_admins'] = $conn->query("SELECT r.id, u.name, u.employee_id FROM dms_role_assignments r JOIN users u ON u.id = r.user_id
                                                  WHERE r.role = 'dept_admin' AND r.workspace_id = '" . $conn->real_escape_string($w['id']) . "'")->fetch_all(MYSQLI_ASSOC);
            }
            unset($w);
            // the same test grant_role applies to dept_admin: only a real Project Admin of this project may appoint one
            $out[] = $p + ['workspaces' => $ws, 'project_admins' => $admins, 'can_appoint' => dms_is_project_admin($u, $p['id']),
                           'allocated_bytes' => array_sum(array_map('intval', array_column($ws, 'quota_bytes'))),
                           'used_bytes' => array_sum(array_map('intval', array_column($ws, 'used_bytes')))];
        }
        $resp = ['projects' => $out, 'is_super' => $u['is_super'], 'is_auditor' => $isAud,
                 'departments' => ['HR', 'Finance', 'Commercial', 'PM', 'PO', 'ESS', 'Civil', 'Electrical', 'Mechanical', 'Contracts', 'Environment', 'Safety']];
        if ($u['is_super']) {
            $resp['org'] = ['quota' => dms_org_quota(), 'allocated' => dms_org_allocated()];
            $resp['folder_templates'] = dms_folder_template_labels();
            $resp['text_backlog'] = dms_text_backlog();   // files waiting for their searchable text (OCR queue)
            dms_approvals_expire();
            $resp['approvals_open'] = (int) $conn->query("SELECT COUNT(*) FROM dms_approvals WHERE status = 'pending'")->fetch_row()[0];
            $resp['two_person'] = dms_two_person();
            $resp['auditors'] = $conn->query("SELECT r.id, r.project_id, u.name, u.employee_id FROM dms_role_assignments r JOIN users u ON u.id = r.user_id WHERE r.role = 'auditor'")->fetch_all(MYSQLI_ASSOC);
        }
        if ($managed === []) $resp['projects'] = [];
        dms_json($resp);
    }

    case 'roles': {
        // the caller's own DMS roles (for the UI to decide which screens to show)
        dms_json(['is_super' => $u['is_super'], 'assignments' => $u['assignments'], 'is_auditor' => dms_is_auditor($u),
                  'managed_projects' => dms_managed_project_ids($u)]);
    }

    case 'users_lookup': {
        if (!$u['is_super'] && !dms_managed_project_ids($u) && !array_filter($u['assignments'], fn($a) => $a['role'] === 'dept_admin')) dms_not_found();
        $q = mb_substr($str('q'), 0, 60);
        if (mb_strlen($q) < 2) dms_json(['users' => []]);
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $st = $conn->prepare('SELECT id, name, employee_id, department FROM users WHERE status = \'active\' AND (name LIKE ? OR employee_id LIKE ? OR email LIKE ?) ORDER BY name LIMIT 15');
        $st->bind_param('sss', $like, $like, $like);
        $st->execute();
        dms_json(['users' => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
    }

    case 'set_org_quota': {
        $requireSuper();
        $q = $gb($in['quota_gb'] ?? 0);
        $quotaLock();
        if ($q < dms_org_allocated()) dms_json(['error' => 'The org pool cannot be smaller than what is already given to projects (' . dms_bytes(dms_org_allocated()) . ').'], 422);
        $st = $conn->prepare("REPLACE INTO dms_settings (k, v) VALUES ('org_quota_bytes', ?)");
        $v = (string) $q;
        $st->bind_param('s', $v);
        $st->execute();
        dms_audit('quota_change', 'org', null, null, 'success', 'org=' . $q);
        dms_json(['ok' => true]);
    }

    case 'create_project': {
        $requireSuper();
        $code = strtoupper($str('code'));
        $name = mb_substr($str('name'), 0, 150);
        $q = $gb($in['quota_gb'] ?? 0);
        if (!preg_match('/^[A-Z0-9][A-Z0-9-]{1,29}$/', $code) || $name === '') dms_json(['error' => 'Give a project code (letters, digits, dashes) and a name.'], 422);
        $quotaLock();
        if (dms_org_allocated() + $q > dms_org_quota()) dms_json(['error' => 'Not enough space left in the org pool (' . dms_bytes(dms_org_quota() - dms_org_allocated()) . ' free).'], 422);
        $id = dms_uuid4();
        try {
            $st = $conn->prepare('INSERT INTO dms_projects (id, code, name, quota_bytes, created_by) VALUES (?,?,?,?,?)');
            $st->bind_param('sssii', $id, $code, $name, $q, $u['id']);
            $st->execute();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) dms_json(['error' => "Project code $code is already used."], 409);
            throw $e;
        }
        $tpl = $setTemplate($id, $str('folder_template'));
        dms_audit('create_project', 'project', $id, null, 'success', "$code quota=$q" . ($tpl ? " template=$tpl" : ''));
        dms_json(['ok' => true, 'id' => $id]);
    }

    case 'csv_setup': {
        // many projects and departments from one CSV (same rules as one at a time); dry=1 only checks
        $requireSuper();
        $csv = is_string($in['csv'] ?? null) ? (string) $in['csv'] : '';
        $dry = !empty($in['dry']);
        if (trim($csv) === '') dms_json(['error' => 'Choose a CSV file first.'], 422);
        $r = dms_csv_setup($u, $csv, $dry, 'bulk setup screen');
        if (!$r['ok']) dms_json(['error' => $r['error']], 422);
        if (!$dry) dms_audit('csv_setup', null, null, null, 'success', "projects {$r['counts']['projects']}, departments {$r['counts']['created']}, refused {$r['counts']['refused']}");
        dms_json(['ok' => true, 'dry' => $dry, 'rows' => $r['rows'], 'counts' => $r['counts']]);
    }

    /* ── two-person approval (dms/lib/approvals.php) ── */
    case 'approvals': {
        $requireSuper();
        dms_json(dms_approval_list() + ['me' => $u['id'], 'two_person' => dms_two_person()]);
    }
    case 'approval_decide': {
        $requireSuper();
        $id = $str('id');
        $decision = $str('decision');
        $note = mb_substr(trim(preg_replace('/\s+/u', ' ', $str('note'))), 0, 500);
        if (!dms_is_uuid($id) || !in_array($decision, ['approve', 'reject', 'withdraw'], true)) dms_json(['error' => 'Choose a request and a decision.'], 422);
        dms_approvals_expire();
        $conn->begin_transaction();
        try {
            $st = $conn->prepare("SELECT * FROM dms_approvals WHERE id = ? FOR UPDATE");
            $st->bind_param('s', $id);
            $st->execute();
            $a = $st->get_result()->fetch_assoc();
            if (!$a) { $conn->rollback(); dms_not_found(); }
            if ($a['status'] !== 'pending') { $conn->rollback(); dms_json(['error' => 'This request was already ' . $a['status'] . '.'], 409); }
            $mine = (int) $a['requested_by'] === $u['id'];
            if ($decision === 'withdraw' && !$mine) { $conn->rollback(); dms_json(['error' => 'Only the person who asked can withdraw a request.'], 403); }
            if ($decision !== 'withdraw' && ($why = dms_approval_refusal($u, $a, $decision === 'approve'))) {
                $conn->rollback();
                dms_audit('approval_' . $decision, 'approval', $id, null, 'denied', mb_substr($why, 0, 300));
                dms_denied_watch($u['id']);
                dms_json(['error' => $why], 403);
            }
            if ($decision === 'reject' && mb_strlen($note) < 5) { $conn->rollback(); dms_json(['error' => 'Say briefly why you reject it.'], 422); }
            $st = $conn->prepare('SELECT id, name, role, status FROM users WHERE id = ?');
            $rq = (int) $a['requested_by'];
            $st->bind_param('i', $rq);
            $st->execute();
            $reqUser = $st->get_result()->fetch_assoc();
            $applied = '';
            if ($decision === 'approve') {
                // every check again, now: the requester must still be an active Super Admin allowed to give this
                if (!$reqUser || $reqUser['role'] !== 'admin' || $reqUser['status'] !== 'active') {
                    $conn->rollback(); dms_json(['error' => 'The person who asked is no longer an active Super Admin. Reject the request.'], 409);
                }
                $p = $a['project_id'] !== null ? $project((string) $a['project_id']) : null;
                if ($a['project_id'] !== null && !$p) { $conn->rollback(); dms_json(['error' => 'The project no longer exists. Reject the request.'], 409); }
                if ($a['kind'] === 'role_grant') {
                    $reqArr = ['id' => (int) $reqUser['id'], 'is_super' => true, 'name' => $reqUser['name']];
                    if ($why = dms_grant_refusal($reqArr, (int) $a['user_id'], (string) $a['role'])) { $conn->rollback(); dms_json(['error' => 'The person who asked may no longer give this role: ' . $why], 409); }
                    $scope = ($a['project_id'] ?? '-') . ':-';
                    $tid = (int) $a['user_id'];
                    $rid = (int) $reqUser['id'];
                    $st = $conn->prepare('INSERT IGNORE INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key, granted_by) VALUES (?,?,?,NULL,?,?)');
                    $st->bind_param('isssi', $tid, $a['role'], $a['project_id'], $scope, $rid);
                    $st->execute();
                    $applied = "{$a['role']} $scope";
                } else {
                    $st = $conn->prepare('UPDATE dms_projects SET project_admin_reads_content = 1 WHERE id = ?');
                    $st->bind_param('s', $a['project_id']);
                    $st->execute();
                    $applied = 'project_admin_reads_content=1';
                }
            }
            $status = ['approve' => 'approved', 'reject' => 'rejected', 'withdraw' => 'withdrawn'][$decision];
            $st = $conn->prepare('UPDATE dms_approvals SET status = ?, pending_key = NULL, decided_by = ?, decided_at = NOW(), note = ? WHERE id = ?');
            $st->bind_param('siss', $status, $u['id'], $note, $id);
            $st->execute();
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $x) {}
            throw $e;
        }
        dms_audit('approval_' . $decision, 'approval', $id, null, 'success', $a['summary'] . ($note !== '' ? ". Note: $note" : ''));
        if ($decision === 'approve') {
            $by = "requested by {$reqUser['name']}, approved by {$u['name']}";
            if ($a['kind'] === 'role_grant') {
                dms_audit('role_grant', 'user', (string) $a['user_id'], null, 'success', "$applied; $by");
                dms_notify((int) $a['user_id'], 'access', 'You were given the DMS role: ' . str_replace('_', ' ', (string) $a['role']) . '.');
                if ($a['role'] === 'project_admin') $notifyProjectStaff((string) $a['project_id'], "Super Admins {$reqUser['name']} and {$u['name']} gave a new Project Admin access to project {$p['code']}.", [(int) $a['user_id']]);
            } else {
                dms_audit('update_project', 'project', (string) $a['project_id'], null, 'success', "$applied; $by");
                $st = $conn->prepare("SELECT DISTINCT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND project_id = ?");
                $st->bind_param('s', $a['project_id']);
                $st->execute();
                foreach ($st->get_result()->fetch_all() as $r) {
                    dms_notify((int) $r[0], 'access', "Project Admins of {$p['code']} can now read your department's documents (asked by {$reqUser['name']}, approved by {$u['name']}).");
                }
            }
        }
        if (!$mine) dms_notify((int) $a['requested_by'], 'approval', mb_substr("{$u['name']} {$status} your request: {$a['summary']}" . ($note !== '' ? ". $note" : ''), 0, 500));
        dms_json(['ok' => true, 'status' => $status]);
    }

    /* ── encryption keys (dms/lib/keys.php): read only here; changes are made with php dms/cli/keys.php ── */
    case 'key_status': {
        $requireSuper();
        $active = dms_key_active();
        $err = dms_key_check();
        $last = $conn->query("SELECT action, ts, detail, result FROM dms_audit_log WHERE action IN ('key_new','key_use','key_rewrap','key_protect_master','key_sign_with') ORDER BY id DESC LIMIT 5")->fetch_all(MYSQLI_ASSOC);
        $usage = [];
        foreach (dms_key_usage() as $id => $n) $usage[] = ['id' => $id, 'kind' => str_starts_with($id, 'v:') ? 'vault' : 'local', 'versions' => $n['versions'], 'previews' => $n['previews'], 'active' => $id === $active, 'missing' => dms_key_present($id) === false];
        if (!array_filter($usage, static fn($x) => $x['active'])) $usage[] = ['id' => $active, 'kind' => str_starts_with($active, 'v:') ? 'vault' : 'local', 'versions' => 0, 'previews' => 0, 'active' => true, 'missing' => dms_key_present($active) === false];
        dms_audit('key_status', 'key', $active, null, $err === null ? 'success' : 'error', $err === null ? 'check passed' : 'check failed: ' . mb_substr($err, 0, 200));
        dms_json(['active' => $active, 'active_kind' => str_starts_with($active, 'v:') ? 'vault' : 'local', 'check' => $err === null ? 'ok' : 'failed',
                  'check_error' => $err === null ? null : mb_substr($err, 0, 200),
                  'master' => ($DMS_CFG['master_key_b64'] ?? '') !== '' ? 'env' : (is_file($DMS_CFG['key_file']) ? 'file' : (($DMS_CFG['master_key_wrapped_file'] ?? '') !== '' ? 'vault' : 'missing')),
                  'vault' => ($DMS_CFG['vault_addr'] ?? '') !== '' ? (string) parse_url($DMS_CFG['vault_addr'], PHP_URL_HOST) : null,
                  'signing' => dms_sign_key_id(), 'signing_missing' => dms_key_present(dms_sign_key_id()) === false,
                  'keys' => $usage, 'history' => $last]);
    }

    case 'retention_rules': {
        $rows = $conn->query('SELECT r.id, r.doc_type, r.keep_years, r.note, r.created_at, u.name AS by_name FROM dms_retention_rules r
                              LEFT JOIN users u ON u.id = r.created_by ORDER BY r.doc_type')->fetch_all(MYSQLI_ASSOC);
        $held = $u['is_super'] ? (int) $conn->query('SELECT COUNT(*) FROM dms_documents WHERE legal_hold = 1')->fetch_row()[0] : null;
        dms_json(['rules' => $rows, 'held' => $held, 'can_edit' => $u['is_super']]);
    }

    case 'retention_set': {
        // one rule per document type, org-wide; Super Admin only (the records-retention schedule is an org decision)
        $requireSuper();
        $type = mb_substr($str('doc_type'), 0, 60);
        $years = dms_int($in['keep_years'] ?? 0);
        $note = mb_substr($str('note'), 0, 250) ?: null;
        if ($type === '' || !preg_match('/^(?=.*[\p{L}\p{N}])[\p{L}\p{M}\x{200C}\x{200D}\p{N} ._&\/()-]+$/u', $type)) dms_json(['error' => 'Give the document type, as people type it on files (for example Contract).'], 422);
        if ($years < 1 || $years > 100) dms_json(['error' => 'Keep for 1 to 100 years.'], 422);
        $st = $conn->prepare('INSERT INTO dms_retention_rules (doc_type, keep_years, note, created_by) VALUES (?,?,?,?)
                              ON DUPLICATE KEY UPDATE keep_years = VALUES(keep_years), note = VALUES(note), created_by = VALUES(created_by)');
        $st->bind_param('sisi', $type, $years, $note, $u['id']);
        $st->execute();
        dms_audit('retention_rule_set', null, null, null, 'success', "$type: $years years" . ($note ? " ($note)" : ''));
        dms_json(['ok' => true]);
    }

    case 'retention_remove': {
        $requireSuper();
        $id = dms_int($in['id'] ?? 0);
        $st = $conn->prepare('SELECT doc_type, keep_years FROM dms_retention_rules WHERE id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        if (!$r) dms_not_found();
        $st = $conn->prepare('DELETE FROM dms_retention_rules WHERE id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        dms_audit('retention_rule_remove', null, null, null, 'success', "{$r['doc_type']}: {$r['keep_years']} years");
        dms_json(['ok' => true]);
    }

    case 'import_runs': {
        // bulk imports run from the server (dms/cli/import.php): who, where, how many. No file names or content here.
        $managed = dms_managed_project_ids($u);   // null = every project (Super Admin)
        if ($managed !== null && !$managed) dms_not_found();
        $sql = 'SELECT r.id, r.started_at, r.finished_at, r.imported, r.skipped, r.failed, r.bytes, p.code, w.department, us.name AS owner
                FROM dms_import_runs r JOIN dms_workspaces w ON w.id = r.workspace_id JOIN dms_projects p ON p.id = w.project_id
                LEFT JOIN users us ON us.id = r.owner_id';
        if ($managed !== null) $sql .= ' WHERE w.project_id IN (' . implode(',', array_fill(0, count($managed), '?')) . ')';
        $st = $conn->prepare($sql . ' ORDER BY r.started_at DESC LIMIT 50');
        if ($managed !== null) $st->bind_param(str_repeat('s', count($managed)), ...$managed);
        $st->execute();
        $out = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[] = ['started' => $r['started_at'], 'finished' => $r['finished_at'], 'workspace' => $r['code'] . ' / ' . $r['department'],
                      'owner' => $r['owner'], 'imported' => (int) $r['imported'], 'skipped' => (int) $r['skipped'], 'failed' => (int) $r['failed'],
                      'size' => dms_bytes((int) $r['bytes'])];
        }
        dms_json(['runs' => $out]);
    }

    case 'update_project': {
        $p = $project($str('id'));
        if (!$p) dms_not_found();
        $requireSuper();
        $asked = isset($in['quota_gb']) ? $gb($in['quota_gb']) : null;
        $quotaLock();
        $p = $project($p['id']);   // read again: another change may have just been saved
        if (!$p) dms_not_found();
        $name = mb_substr($str('name'), 0, 150) ?: $p['name'];
        $q = $asked ?? (int) $p['quota_bytes'];
        if ($q < dms_project_allocated($p['id'])) dms_json(['error' => 'The project quota cannot be smaller than what its departments already have (' . dms_bytes(dms_project_allocated($p['id'])) . ').'], 422);
        if (dms_org_allocated($p['id']) + $q > dms_org_quota()) dms_json(['error' => 'Not enough space left in the org pool.'], 422);
        $policy = isset($in['project_admin_reads_content']) ? (int) (bool) $in['project_admin_reads_content'] : (int) $p['project_admin_reads_content'];
        $askReads = $policy === 1 && (int) $p['project_admin_reads_content'] === 0 && dms_two_person();
        if ($askReads) $policy = 0;   // everything else is saved now; this one waits for a second Super Admin
        $status = in_array($str('status'), ['active', 'closed'], true) ? $str('status') : $p['status'];
        $st = $conn->prepare('UPDATE dms_projects SET name = ?, quota_bytes = ?, project_admin_reads_content = ?, status = ? WHERE id = ?');
        $st->bind_param('siiss', $name, $q, $policy, $status, $p['id']);
        $st->execute();
        $changes = [];
        if ($q !== (int) $p['quota_bytes']) $changes[] = "quota {$p['quota_bytes']}→$q";
        if ($policy !== (int) $p['project_admin_reads_content']) $changes[] = "project_admin_reads_content=$policy";
        if ($status !== $p['status']) $changes[] = "status=$status";
        if (($tpl = $setTemplate($p['id'], $str('folder_template'))) && $tpl !== ($p['folder_template'] ?? 'standard')) $changes[] = "template=$tpl (new departments only)";
        dms_audit('update_project', 'project', $p['id'], null, 'success', implode('; ', $changes) ?: 'name');
        if ($policy !== (int) $p['project_admin_reads_content']) {
            $st = $conn->prepare("SELECT DISTINCT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND project_id = ?");
            $st->bind_param('s', $p['id']);
            $st->execute();
            foreach ($st->get_result()->fetch_all() as $r) {
                dms_notify((int) $r[0], 'access', $policy ? "Project Admins of {$p['code']} can now read your department's documents (policy changed by {$u['name']})."
                                                          : "Project Admins of {$p['code']} can no longer read your department's documents.");
            }
        }
        if ($askReads) {
            [$aid, $already] = dms_approval_request($u, 'project_reads', null, null, $p['id'], "let the Project Admins of {$p['code']} read the documents of all its departments");
            dms_json(['ok' => true, 'pending' => true, 'id' => $aid,
                      'note' => $already ? 'Saved. Letting Project Admins read documents is already waiting for a second Super Admin.'
                                         : 'Saved. Letting Project Admins read documents takes effect when a second Super Admin approves it.']);
        }
        dms_json(['ok' => true]);
    }

    case 'create_workspace': {
        $p = $project($str('project_id'));
        if (!$p) dms_not_found();
        $requireProjectManager($p['id']);
        if ($p['status'] !== 'active') dms_json(['error' => 'The project is closed. Reopen it first.'], 409);
        $dept = dms_clean_name($str('department'), 100);
        $q = $gb($in['quota_gb'] ?? 0);
        if ($dept === null) dms_json(['error' => 'Give the department a name.'], 422);
        $quotaLock();
        $p = $project($p['id']);   // read again: its quota or state may have just been changed
        if (!$p || $p['status'] !== 'active') dms_json(['error' => 'The project is closed. Reopen it first.'], 409);
        if (dms_project_allocated($p['id']) + $q > (int) $p['quota_bytes']) {
            dms_json(['error' => 'Not enough space left in this project (' . dms_bytes((int) $p['quota_bytes'] - dms_project_allocated($p['id'])) . ' free).'], 422);
        }
        try {
            $id = dms_create_workspace($u, $p['id'], $dept, $q);
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) dms_json(['error' => "$dept already exists in this project."], 409);
            throw $e;
        }
        dms_audit('create_workspace', 'workspace', $id, $id, 'success', "{$p['code']}/$dept quota=$q");
        dms_json(['ok' => true, 'id' => $id]);
    }

    case 'update_workspace': {
        $ws = dms_is_uuid($str('id')) ? dms_workspace($str('id')) : null;
        if (!$ws) dms_not_found();
        $requireProjectManager($ws['project_id']);
        $asked = isset($in['quota_gb']) ? $gb($in['quota_gb']) : null;
        $quotaLock();
        $p = $project($ws['project_id']);
        // read again under a row lock: another change, or an upload taking space, may have just happened
        $conn->begin_transaction();
        $st = $conn->prepare('SELECT quota_bytes, used_bytes, reserved_bytes, status FROM dms_workspaces WHERE id = ? FOR UPDATE');
        $st->bind_param('s', $ws['id']);
        $st->execute();
        $ws = ($st->get_result()->fetch_assoc() ?? []) + $ws;
        $q = $asked ?? (int) $ws['quota_bytes'];
        if ($q < (int) $ws['used_bytes'] + (int) $ws['reserved_bytes']) dms_json(['error' => 'The quota cannot be below what is already used (' . dms_bytes((int) $ws['used_bytes']) . ').'], 422);
        if (dms_project_allocated($p['id'], $ws['id']) + $q > (int) $p['quota_bytes']) dms_json(['error' => 'Not enough space left in this project.'], 422);
        $status = in_array($str('status'), ['active', 'archived'], true) ? $str('status') : $ws['status'];
        $st = $conn->prepare('UPDATE dms_workspaces SET quota_bytes = ?, status = ? WHERE id = ?');
        $st->bind_param('iss', $q, $status, $ws['id']);
        $st->execute();
        $conn->commit();
        dms_audit('quota_change', 'workspace', $ws['id'], $ws['id'], 'success', "quota {$ws['quota_bytes']}→$q status=$status");
        dms_json(['ok' => true]);
    }

    case 'assign_role': {
        $role = $str('role');
        $userId = dms_int($in['user_id'] ?? 0);
        $st = $conn->prepare('SELECT id, name FROM users WHERE id = ? AND status = \'active\'');
        $st->bind_param('i', $userId);
        $st->execute();
        $target = $st->get_result()->fetch_assoc();
        if (!$target) dms_json(['error' => 'Choose a person.'], 422);
        $projectId = null; $wsId = null;
        if ($userId === $u['id']) dms_json(['error' => 'You cannot give yourself a DMS role. Another Super Admin has to do it.'], 403);
        if ($role === 'project_admin') {
            $requireSuper();
            $p = $project($str('project_id'));
            if (!$p) dms_not_found();
            // same rules as a workspace grant: never an IT Super Admin, never an account the granter created or promoted
            if ($why = dms_grant_refusal($u, $userId, 'project_admin')) {
                dms_audit('role_grant', 'user', (string) $userId, null, 'denied', 'project_admin: ' . $why);
                dms_json(['error' => $why], 403);
            }
            $projectId = $p['id'];
        } elseif ($role === 'auditor') {
            $requireSuper();
            $pid = $str('project_id');
            if ($pid !== '') { $p = $project($pid); if (!$p) dms_not_found(); $projectId = $p['id']; }
            // the audit log is evidence: never let an administrator appoint an auditor from their own account lineage
            if ($why = dms_grant_refusal($u, $userId, 'auditor')) {
                dms_audit('role_grant', 'user', (string) $userId, null, 'denied', 'auditor: ' . $why);
                dms_json(['error' => $why], 403);
            }
        } elseif ($role === 'dept_admin') {
            $ws = dms_is_uuid($str('workspace_id')) ? dms_workspace($str('workspace_id')) : null;
            if (!$ws) dms_not_found();
            $requireProjectManager($ws['project_id']);
            // Dept Admins are appointed by a real Project Admin of this project. Being an IT Super Admin is not enough:
            // otherwise a Super Admin could hand a second account full content access without break-glass.
            if (!dms_is_project_admin($u, $ws['project_id'])) {
                dms_audit('role_grant', 'user', (string) $userId, $ws['id'], 'denied', 'dept_admin: granter is not a Project Admin of this project');
                dms_denied_watch($u['id']);
                dms_json(['error' => 'Only a Project Admin of this project can appoint a Dept Admin.'], 403);
            }
            if ($why = dms_grant_refusal($u, $userId, 'dept_admin')) {
                dms_audit('role_grant', 'user', (string) $userId, $ws['id'], 'denied', $why);
                dms_json(['error' => $why], 403);
            }
            if (dms_ws_read_only($ws)) dms_json(['error' => 'This workspace is read-only (archived or project closed).'], 409);
            $projectId = $ws['project_id'];
            $wsId = $ws['id'];
            $st = $conn->prepare("DELETE FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? AND role IN ('contributor','viewer')");
            $st->bind_param('is', $userId, $wsId);
            $st->execute();
        } else {
            dms_json(['error' => 'Unknown role.'], 422);
        }
        $scope = ($projectId ?? '-') . ':' . ($wsId ?? '-');
        if ($u['is_super'] && ($role === 'project_admin' || $role === 'auditor') && dms_two_person()) {
            $st = $conn->prepare('SELECT 1 FROM dms_role_assignments WHERE user_id = ? AND role = ? AND scope_key = ?');
            $st->bind_param('iss', $userId, $role, $scope);
            $st->execute();
            if ($st->get_result()->fetch_row()) dms_json(['ok' => true, 'note' => 'This person already has that role.']);
            $what = $role === 'auditor' ? 'the Auditor role' . ($projectId ? ' for project ' . $p['code'] : ' for the whole organisation') : 'the Project Admin role for project ' . $p['code'];
            [$aid, $already] = dms_approval_request($u, 'role_grant', $userId, $role, $projectId, "give {$target['name']} $what");
            dms_json(['ok' => true, 'pending' => true, 'id' => $aid,
                      'note' => $already ? 'This is already waiting for a second Super Admin.' : 'Asked. It takes effect when a second Super Admin approves it.']);
        }
        $st = $conn->prepare('INSERT IGNORE INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key, granted_by) VALUES (?,?,?,?,?,?)');
        $st->bind_param('issssi', $userId, $role, $projectId, $wsId, $scope, $u['id']);
        $st->execute();
        if ($st->affected_rows === 0) dms_json(['ok' => true, 'note' => 'This person already has that role.']);
        dms_notify($userId, 'access', 'You were given the DMS role: ' . str_replace('_', ' ', $role) . '.');
        if ($u['is_super'] && $projectId !== null && $role !== 'auditor') {
            $notifyProjectStaff($projectId, "IT Super Admin {$u['name']} gave {$target['name']} the " . str_replace('_', ' ', $role) . ' role'
                                . ($wsId !== null ? ' in ' . $ws['project_code'] . ' / ' . $ws['department'] : ' for project ' . $p['code']) . '.',
                                [$u['id'], $userId]);
        }
        dms_audit('role_grant', 'user', (string) $userId, $wsId, 'success', $role . ' ' . $scope);
        dms_json(['ok' => true]);
    }

    case 'revoke_role': {
        $id = dms_int($in['id'] ?? 0);
        $st = $conn->prepare('SELECT * FROM dms_role_assignments WHERE id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $a = $st->get_result()->fetch_assoc();
        if (!$a) dms_not_found();
        if (in_array($a['role'], ['project_admin', 'auditor'], true)) $requireSuper();
        else $requireProjectManager((string) $a['project_id']);
        $ended = [];
        $conn->begin_transaction();
        try {
            $st = $conn->prepare('DELETE FROM dms_role_assignments WHERE id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            if ($a['workspace_id']) {
                $st = $conn->prepare('UPDATE dms_documents SET locked_by = NULL, locked_at = NULL WHERE workspace_id = ? AND locked_by = ?');
                $st->bind_param('si', $a['workspace_id'], $a['user_id']);
                $st->execute();
                $st = $conn->prepare('SELECT 1 FROM dms_role_assignments WHERE user_id = ? AND workspace_id = ? LIMIT 1');
                $st->bind_param('is', $a['user_id'], $a['workspace_id']);
                $st->execute();
                if (!$st->get_result()->fetch_row()) {
                    $st = $conn->prepare("DELETE FROM dms_acl WHERE workspace_id = ? AND principal_type = 'user' AND principal = ?");
                    $pid = (string) $a['user_id'];
                    $st->bind_param('ss', $a['workspace_id'], $pid);
                    $st->execute();
                    // files shared with them on their own (before they joined) close too: removed means removed
                    $ended = dms_shares_end_for((int) $a['user_id'], $a['workspace_id'], $u['id']);
                }
            }
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $x) {}
            throw $e;
        }
        dms_notify((int) $a['user_id'], 'access', 'A DMS role of yours was removed: ' . str_replace('_', ' ', $a['role']) . '.');
        dms_audit('role_revoke', 'user', (string) $a['user_id'], $a['workspace_id'], 'success', $a['role'] . ' ' . $a['scope_key']);
        dms_shares_ended_audit($ended, (int) $a['user_id'], 'removed from the department');
        dms_json(['ok' => true]);
    }

    /* ── break-glass: Super Admin content access, two-person rule, time-bound ── */
    case 'bg_request': {
        $requireSuper();
        $ws = dms_is_uuid($str('workspace_id')) ? dms_workspace($str('workspace_id')) : null;
        if (!$ws) dms_not_found();
        $reason = mb_substr($str('reason'), 0, 2000);
        if (mb_strlen($reason) < 30) dms_json(['error' => 'Write the reason in full (at least 30 characters): the case, incident or order number, and what you need to see.'], 422);
        // a freshly created or promoted admin account cannot ask either (blocks "create an admin, then approve it")
        if (dms_admin_too_new($u['id'])) {
            dms_audit('BREAK_GLASS_REQUEST', 'workspace', $ws['id'], $ws['id'], 'denied', 'requester admin for under 7 days');
            dms_json(['error' => 'Your admin account is less than 7 days old. A longer-standing Super Admin must make this request.'], 403);
        }
        $st = $conn->prepare("SELECT 1 FROM dms_break_glass WHERE requester_id = ? AND workspace_id = ? AND (status = 'pending' OR (status = 'approved' AND expires_at > NOW())) LIMIT 1");
        $st->bind_param('is', $u['id'], $ws['id']);
        $st->execute();
        if ($st->get_result()->fetch_row()) dms_json(['error' => 'You already have an open or active request for this department.'], 409);
        $id = dms_uuid4();
        $st = $conn->prepare('INSERT INTO dms_break_glass (id, requester_id, workspace_id, reason) VALUES (?,?,?,?)');
        $st->bind_param('siss', $id, $u['id'], $ws['id'], $reason);
        $st->execute();
        foreach ($conn->query("SELECT id FROM users WHERE role = 'admin' AND id <> " . (int) $u['id'])->fetch_all() as $a) {
            dms_notify((int) $a[0], 'break_glass', "{$u['name']} asks for break-glass access to {$ws['project_code']} / {$ws['department']}. A second Super Admin must approve.");
        }
        dms_audit('BREAK_GLASS_REQUEST', 'workspace', $ws['id'], $ws['id'], 'success', $reason);
        dms_json(['ok' => true, 'id' => $id]);
    }

    case 'bg_list': {
        $requireSuper();
        $rows = $conn->query("SELECT b.id, b.workspace_id, b.reason, b.status, b.created_at, b.decided_at, b.expires_at, b.requester_id,
                                     r.name AS requester, a.name AS approver, p.code AS project_code, w.department,
                                     (b.status = 'approved' AND b.expires_at > NOW()) AS active
                              FROM dms_break_glass b JOIN users r ON r.id = b.requester_id LEFT JOIN users a ON a.id = b.approver_id
                              JOIN dms_workspaces w ON w.id = b.workspace_id JOIN dms_projects p ON p.id = w.project_id
                              ORDER BY b.created_at DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as &$r) { $r['mine'] = (int) $r['requester_id'] === $u['id']; unset($r['requester_id']); }
        unset($r);
        dms_json(['requests' => $rows, 'hours' => $DMS_CFG['break_glass_hours']]);
    }

    case 'bg_decide': {
        $requireSuper();
        $id = $str('id');
        if (!in_array($str('decision'), ['approve', 'reject'], true)) dms_json(['error' => 'Choose approve or reject.'], 422);
        $approve = $str('decision') === 'approve';
        $st = $conn->prepare("SELECT * FROM dms_break_glass WHERE id = ? AND status = 'pending'");
        $st->bind_param('s', $id);
        $st->execute();
        $b = $st->get_result()->fetch_assoc();
        if (!$b) dms_not_found();
        if ((int) $b['requester_id'] === $u['id']) dms_json(['error' => 'A second Super Admin must decide. You cannot approve your own request.'], 403);
        // approver and requester must be independent in both directions (and through chains of accounts)
        if ($approve && ($why = dms_bg_approver_refusal($u['id'], (int) $b['requester_id']))) {
            dms_audit('BREAK_GLASS_APPROVE_REFUSED', 'break_glass', $id, $b['workspace_id'], 'denied', 'approver and requester accounts are linked');
            dms_json(['error' => $why], 403);
        }
        if ($approve && dms_admin_too_new($u['id'])) {
            dms_audit('BREAK_GLASS_APPROVE_REFUSED', 'break_glass', $id, $b['workspace_id'], 'denied', 'approver admin for under 7 days');
            dms_json(['error' => 'Your admin account is less than 7 days old. A longer-standing Super Admin must approve.'], 403);
        }
        if ($approve && dms_admin_too_new((int) $b['requester_id'])) {
            dms_audit('BREAK_GLASS_APPROVE_REFUSED', 'break_glass', $id, $b['workspace_id'], 'denied', 'requester admin for under 7 days');
            dms_json(['error' => 'The requester\'s admin account is less than 7 days old. This request cannot be approved.'], 403);
        }
        $hours = (int) $DMS_CFG['break_glass_hours'];
        $status = $approve ? 'approved' : 'rejected';
        $st = $conn->prepare("UPDATE dms_break_glass SET status = ?, approver_id = ?, decided_at = NOW(), expires_at = IF(? = 'approved', NOW() + INTERVAL ? HOUR, NULL) WHERE id = ? AND status = 'pending'");
        $st->bind_param('sisis', $status, $u['id'], $status, $hours, $id);
        $st->execute();
        // two Super Admins deciding at the same moment: only the one whose UPDATE changed the row decided. The other
        // stops here, before anyone is told or anything is written to the audit log.
        if ($st->affected_rows !== 1) dms_json(['error' => 'Another Super Admin has just decided this request. Reload the list.'], 409);
        $ws = dms_workspace($b['workspace_id']);
        dms_notify((int) $b['requester_id'], 'break_glass', "Your break-glass request for {$ws['project_code']} / {$ws['department']} was $status" . ($approve ? " for $hours hours." : '.'));
        if ($approve) {
            $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
            $st->bind_param('s', $b['workspace_id']);
            $st->execute();
            foreach ($st->get_result()->fetch_all() as $r) {
                dms_notify((int) $r[0], 'break_glass', "IT was given emergency read access to your department's documents for $hours hours. Reason: " . mb_substr($b['reason'], 0, 300));
            }
        }
        dms_audit($approve ? 'BREAK_GLASS_APPROVED' : 'BREAK_GLASS_REJECTED', 'workspace', $b['workspace_id'], $b['workspace_id'], 'success', 'request ' . $id . ' by user ' . $b['requester_id']);
        dms_json(['ok' => true]);
    }

    case 'bg_end': {
        $requireSuper();
        $id = $str('id');
        $st = $conn->prepare("UPDATE dms_break_glass SET expires_at = NOW() WHERE id = ? AND status = 'approved' AND expires_at > NOW()");
        $st->bind_param('s', $id);
        $st->execute();
        if ($st->affected_rows !== 1) dms_json(['error' => 'That access is not active.'], 409);
        $st = $conn->prepare('SELECT workspace_id FROM dms_break_glass WHERE id = ?');
        $st->bind_param('s', $id);
        $st->execute();
        dms_audit('BREAK_GLASS_ENDED', 'break_glass', $id, $st->get_result()->fetch_row()[0] ?? null);
        dms_json(['ok' => true]);
    }

    /* ── audit (Auditor only; org auditors see all, project auditors their project) ── */
    case 'audit':
    case 'audit_export': {
        if (!dms_is_auditor($u)) { dms_audit('audit_read', null, null, null, 'denied'); dms_denied_watch($u['id']); dms_not_found(); }
        $orgWide = false; $projects = [];
        foreach ($u['assignments'] as $a) {
            if ($a['role'] !== 'auditor') continue;
            if ($a['project_id'] === null) $orgWide = true; else $projects[] = $a['project_id'];
        }
        $where = []; $types = ''; $args = [];
        if (!$orgWide) {
            // the ids as a list, not a subquery: the export below must stay a walk down the log's primary key
            $st = $conn->prepare('SELECT id FROM dms_workspaces WHERE project_id IN (' . implode(',', array_fill(0, count($projects), '?')) . ')');
            $st->bind_param(str_repeat('s', count($projects)), ...$projects);
            $st->execute();
            $wsIds = array_column($st->get_result()->fetch_all(), 0);
            $where[] = $wsIds ? 'a.workspace_id IN (' . implode(',', array_fill(0, count($wsIds), '?')) . ')' : '1 = 0';
            $types .= str_repeat('s', count($wsIds)); $args = array_merge($args, $wsIds);
        }
        if (($v = $str('user')) !== '') { $where[] = '(u.employee_id = ? OR u.email = ? OR u.name LIKE ?)'; $types .= 'sss'; array_push($args, $v, $v, '%' . addcslashes($v, '%_\\') . '%'); }
        if (($v = $str('act')) !== '') { $where[] = 'a.action = ?'; $types .= 's'; $args[] = $v; }
        if (($v = $str('result')) !== '' && in_array($v, ['success', 'denied', 'error'], true)) { $where[] = 'a.result = ?'; $types .= 's'; $args[] = $v; }
        if (dms_is_uuid($v = $str('workspace_id'))) { $where[] = 'a.workspace_id = ?'; $types .= 's'; $args[] = $v; }
        if (($v = $str('object_id')) !== '') { $where[] = 'a.object_id = ?'; $types .= 's'; $args[] = mb_substr($v, 0, 64); }
        // the dates are calendar days in India time; rows are stored in UTC, so compare against the UTC bounds of those days
        $ist = new DateTimeZone('Asia/Kolkata');
        $utc = new DateTimeZone('UTC');
        $istDay = static function (string $v) use ($ist): ?DateTimeImmutable {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) return null;
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, $ist);
            return $d ?: null;
        };
        if ($d = $istDay($str('from'))) { $where[] = 'a.ts >= ?'; $types .= 's'; $args[] = $d->setTimezone($utc)->format('Y-m-d H:i:s'); }
        if ($d = $istDay($str('to')))   { $where[] = 'a.ts < ?';  $types .= 's'; $args[] = $d->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'); }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $limit = 100;
        $page = dms_page_no($in['page'] ?? 1);
        $off = ($page - 1) * $limit;
        $cols = "a.id, a.ts, a.user_id, u.name, u.employee_id, a.user_role, a.action, a.object_type, a.object_id, a.workspace_id,
                       CONCAT(p.code, ' / ', ws.department) AS workspace, a.ip, a.user_agent, a.result, a.detail, a.hash";
        $join = "LEFT JOIN users u ON u.id = a.user_id
                LEFT JOIN dms_workspaces ws ON ws.id = a.workspace_id LEFT JOIN dms_projects p ON p.id = ws.project_id";

        if ($action === 'audit_export') {
            /* The whole answer to the filter, however long: the log is walked down its primary key, 5,000 ids at a time,
               so neither the memory nor the time per step grows with the log, whatever the filter (sorting all matches
               again for each step would). The highest id is fixed first, so rows written meanwhile (this export's own
               among them) are not in the file and the number in the audit log is the number of rows sent. */
            $maxId = (int) $conn->query('SELECT COALESCE(MAX(id), 0) FROM dms_audit_log')->fetch_row()[0];
            $xw = ($w === '' ? 'WHERE' : "$w AND") . ' a.id <= ?';
            $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log a LEFT JOIN users u ON u.id = a.user_id $xw");
            $st->bind_param($types . 'i', ...array_merge($args, [$maxId]));
            $st->execute();
            $total = (int) $st->get_result()->fetch_row()[0];
            dms_audit('audit_export', null, null, null, 'success', "$total rows");
            session_write_close();   // the person can go on working while a long file is sent
            set_time_limit(0);
            while (ob_get_level()) ob_end_clean();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="dms-audit-' . date('Ymd-His') . '.csv"');
            $out = fopen('php://output', 'w');
            $names = ['id', 'ts_utc', 'user_id', 'name', 'employee_id', 'user_role', 'action', 'object_type', 'object_id', 'workspace_id',
                      'workspace', 'ip', 'user_agent', 'result', 'detail', 'hash'];
            fputcsv($out, $names, ',', '"', '\\');
            $sent = 0;
            $step = max(10, (int) (getenv('DMS_AUDIT_EXPORT_STEP') ?: 5000));   // lower only in the tests
            try {
                $st = $conn->prepare("SELECT STRAIGHT_JOIN $cols FROM dms_audit_log a FORCE INDEX (PRIMARY) $join $xw AND a.id > ? ORDER BY a.id DESC");
                for ($hi = $maxId; $hi > 0 && $sent < $total; $hi -= $step) {
                    $st->bind_param($types . 'ii', ...array_merge($args, [$hi, $hi - $step]));
                    $st->execute();
                    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                        // the header says the time is UTC; the microseconds are kept
                        $r['ts'] = is_string($r['ts']) ? (new DateTimeImmutable($r['ts'], $utc))->format('Y-m-d H:i:s.u') : null;
                        // neutralise spreadsheet formulas in exported cells (CSV injection)
                        fputcsv($out, array_map(static fn($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, array_values($r)), ',', '"', '\\');
                        $sent++;
                    }
                    flush();
                }
                if ($sent !== $total) throw new RuntimeException("sent $sent of $total rows");
            } catch (Throwable $e) {
                // the headers are gone, so the file itself has to say that it is not whole
                error_log('[dms] audit_export: ' . $e->getMessage());
                fputcsv($out, ["EXPORT INCOMPLETE: $sent of $total rows. Export again."], ',', '"', '\\');
            }
            fclose($out);
            exit;
        }

        $st = $conn->prepare("SELECT $cols FROM dms_audit_log a $join $w ORDER BY a.id DESC LIMIT $limit OFFSET $off");
        if ($types !== '') $st->bind_param($types, ...$args);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as &$r) {
            $t = is_string($r['ts']) ? new DateTimeImmutable($r['ts'], $utc) : null;
            $r['ts'] = $t ? $t->format('Y-m-d\TH:i:s.v\Z') : null;
        }
        unset($r);
        dms_audit('audit_read', null, null, null, 'success', count($rows) . ' rows');
        $st = $conn->prepare("SELECT COUNT(*) FROM dms_audit_log a LEFT JOIN users u ON u.id = a.user_id $w");
        if ($types !== '') $st->bind_param($types, ...$args);
        $st->execute();
        $total = (int) $st->get_result()->fetch_row()[0];
        $scopeW = $orgWide ? '' : "WHERE a.workspace_id IN (SELECT id FROM dms_workspaces WHERE project_id IN (" . implode(',', array_fill(0, count($projects), '?')) . "))";
        $st = $conn->prepare("SELECT DISTINCT a.action FROM dms_audit_log a $scopeW ORDER BY a.action");
        if (!$orgWide) $st->bind_param(str_repeat('s', count($projects)), ...$projects);
        $st->execute();
        $actions = $st->get_result()->fetch_all();
        dms_json(['rows' => $rows, 'page' => $page, 'total' => $total, 'pages' => max(1, (int) ceil($total / $limit)),
                  'actions' => array_column($actions, 0), 'org_wide' => $orgWide]);
    }

    case 'audit_verify': {
        if (!dms_is_auditor($u) && !$u['is_super']) { dms_audit('audit_verify', null, null, null, 'denied'); dms_denied_watch($u['id']); dms_not_found(); }
        $r = dms_audit_verify();
        // the last anchor written outside the database by verify_audit.php (read only here; never written from the web)
        require_once __DIR__ . '/dms/lib/anchor.php';
        $af = dms_anchor_file();
        $r['anchor'] = ['state' => 'none', 'at' => null];
        if ($r['ok'] && $af !== '' && is_readable($af)) {
            [$last, $problem] = dms_anchor_read($af);
            if ($last) $problem ??= dms_anchor_compare($last, $r);
            $r['anchor'] = ['state' => $problem !== null ? 'mismatch' : ($last ? 'ok' : 'none'), 'at' => $last['ts'] ?? null];
            if ($problem !== null) $r['anchor']['problem'] = $problem;
        }
        dms_audit('audit_verify', null, null, null, $r['anchor']['state'] === 'mismatch' ? 'error' : 'success', json_encode($r));
        dms_json($r);
    }
    }
} catch (Throwable $e) {
    // an open transaction would swallow the error audit row below (rolled back when the connection closes)
    try { $conn->rollback(); } catch (Throwable $x) {}
    error_log('[dms-admin] ' . $action . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    try { dms_audit('admin_' . $action, null, null, null, 'error', mb_substr($e->getMessage(), 0, 200)); } catch (Throwable $x) {}
    dms_json(['error' => 'Something went wrong on the server. Nothing was changed.'], 500);
}

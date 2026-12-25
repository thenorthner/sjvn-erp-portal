<?php
/* Many projects and departments at once from CSV text. Used by dms/cli/workspaces.php and by the
   "Bulk setup" screen of Document administration (dms_admin_api.php action csv_setup). Super Admin only:
   the caller checks that. Space is checked like the admin screen: department quotas within the project quota,
   project quotas within the organisation pool. A row that does not fit is refused; the others go on. */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_CSV_SETUP_COLUMNS = ['project_code', 'project_name', 'project_quota_gb', 'department', 'department_quota_gb'];
const DMS_CSV_SETUP_MAX_ROWS = 2000;
/* optional column: the kind of a new project (dms/config.php folder_templates: standard, hydro, solar, wind,
   transmission), which decides the folders and checklists its departments start with */
const DMS_CSV_SETUP_KIND = 'project_kind';

/**
 * @return array ok=false + error (file-level problem), or ok=true + rows [{row, result, project, department, message}]
 *               + counts {projects, created, exists, refused}. result: project | created | would | exists | refused.
 */
function dms_csv_setup(array $admin, string $raw, bool $dry, string $via = 'CSV setup'): array
{
    global $conn;
    if (strlen($raw) > 2 * 1024 * 1024) return ['ok' => false, 'error' => 'The CSV is larger than 2 MB.'];
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) return ['ok' => false, 'error' => 'Save the CSV as UTF-8.'];
    $lines = preg_split('/\r\n|\n|\r/', trim($raw));
    if (!$lines || trim($lines[0]) === '') return ['ok' => false, 'error' => 'The file is empty.'];
    $head = array_map(static fn($h) => strtolower(trim((string) $h)), str_getcsv(array_shift($lines), ',', '"', ''));
    $miss = array_diff(DMS_CSV_SETUP_COLUMNS, $head);
    if ($miss) return ['ok' => false, 'error' => 'The first row must name the columns. Missing: ' . implode(', ', $miss) . '.'];
    if (count($lines) > DMS_CSV_SETUP_MAX_ROWS) return ['ok' => false, 'error' => 'At most ' . DMS_CSV_SETUP_MAX_ROWS . ' rows per file.'];
    $col = array_flip($head);

    global $DMS_CFG;
    $kinds = $DMS_CFG['folder_templates'] ?? [];
    $kindCol = isset($col[DMS_CSV_SETUP_KIND]) && dms_folder_template_column();
    $gb = static fn(string $v): ?int => preg_match('/^\d+(\.\d+)?$/', trim($v)) ? dms_gb_bytes($v) : null;
    if (!$dry && !dms_quota_lock()) return ['ok' => false, 'error' => 'Another quota change is being saved. Try again in a minute.'];
    $projects = [];
    $orgFree = dms_org_quota() - dms_org_allocated();
    $counts = ['projects' => 0, 'created' => 0, 'exists' => 0, 'refused' => 0];
    $rows = [];
    $add = static function (int $n, string $result, string $code, string $dept, string $msg) use (&$rows, &$counts) {
        $rows[] = ['row' => $n, 'result' => $result, 'project' => $code, 'department' => $dept, 'message' => $msg];
        if (isset($counts[$result])) $counts[$result]++;
    };

    foreach ($lines as $i => $line) {
        $n = $i + 2;
        if (trim($line) === '') continue;
        $c = str_getcsv($line, ',', '"', '');
        $get = static fn(string $k): string => trim((string) ($c[$col[$k]] ?? ''));
        $code = strtoupper($get('project_code'));
        $pname = mb_substr($get('project_name'), 0, 150);
        $pq = $gb($get('project_quota_gb'));
        $deptRaw = mb_substr($get('department'), 0, 100);
        $dept = dms_clean_name($get('department'), 100);
        $dq = $gb($get('department_quota_gb'));
        $kind = $kindCol ? strtolower($get(DMS_CSV_SETUP_KIND)) : '';
        if ($kind !== '' && !isset($kinds[$kind])) { $add($n, 'refused', $code, $deptRaw, 'project_kind must be one of: ' . implode(', ', array_keys($kinds)) . ' (or empty for standard).'); continue; }
        if (!preg_match('/^[A-Z0-9][A-Z0-9-]{1,29}$/', $code)) { $add($n, 'refused', $code, $deptRaw, 'Project code must be 2 to 30 letters, digits or dashes.'); continue; }
        if ($dept === null) { $add($n, 'refused', $code, $deptRaw, 'Department name is empty or has characters that are not allowed.'); continue; }
        if ($dq === null || $dq <= 0) { $add($n, 'refused', $code, $dept, 'department_quota_gb must be a number above 0 (at most ' . DMS_QUOTA_MAX_GB . ').'); continue; }

        if (!isset($projects[$code])) {
            $st = $conn->prepare('SELECT id, name, quota_bytes, status FROM dms_projects WHERE code = ?');
            $st->bind_param('s', $code);
            $st->execute();
            $p = $st->get_result()->fetch_assoc();
            if ($p) {
                $projects[$code] = ['id' => $p['id'], 'quota' => (int) $p['quota_bytes'], 'allocated' => dms_project_allocated($p['id']), 'status' => $p['status'], 'new' => false, 'planned' => []];
            } else {
                if ($pname === '') { $add($n, 'refused', $code, $dept, "Project $code is new: give project_name."); continue; }
                if ($pq === null || $pq <= 0) { $add($n, 'refused', $code, $dept, "Project $code is new: give project_quota_gb."); continue; }
                if ($pq > $orgFree) { $add($n, 'refused', $code, $dept, "Project $code needs " . dms_bytes($pq) . ' but the organisation pool has ' . dms_bytes(max(0, $orgFree)) . ' free.'); continue; }
                $pid = $dry ? 'dry-' . $code : dms_uuid4();
                if (!$dry) {
                    $st = $conn->prepare('INSERT INTO dms_projects (id, code, name, quota_bytes, created_by) VALUES (?,?,?,?,?)');
                    $st->bind_param('sssii', $pid, $code, $pname, $pq, $admin['id']);
                    $st->execute();
                    if ($kind !== '') {
                        $st = $conn->prepare('UPDATE dms_projects SET folder_template = ? WHERE id = ?');
                        $st->bind_param('ss', $kind, $pid);
                        $st->execute();
                    }
                    dms_audit('create_project', 'project', $pid, null, 'success', "$code quota=$pq" . ($kind !== '' ? " template=$kind" : '') . " ($via)", PHP_SAPI === 'cli' ? $admin['id'] : null);
                }
                $orgFree -= $pq;
                $projects[$code] = ['id' => $pid, 'quota' => $pq, 'allocated' => 0, 'status' => 'active', 'new' => true, 'planned' => []];
                $add($n, 'project', $code, '', ($dry ? 'Would create project ' : 'Created project ') . "$code ($pname), " . dms_bytes($pq)
                     . ($kind !== '' ? ', ' . $kinds[$kind]['label'] : '') . '.');
                $counts['projects']++;
            }
        }
        $p = &$projects[$code];
        if ($p['status'] !== 'active') { $add($n, 'refused', $code, $dept, "Project $code is closed."); unset($p); continue; }
        $exists = false;
        if (!$p['new']) {
            $st = $conn->prepare('SELECT id FROM dms_workspaces WHERE project_id = ? AND LOWER(department) = LOWER(?)');
            $st->bind_param('ss', $p['id'], $dept);
            $st->execute();
            $exists = (bool) $st->get_result()->fetch_row();
        }
        if ($exists || isset($p['planned'][mb_strtolower($dept)])) { $add($n, 'exists', $code, $dept, "$code / $dept is already there."); unset($p); continue; }
        if ($p['allocated'] + $dq > $p['quota']) {
            $add($n, 'refused', $code, $dept, "Needs " . dms_bytes($dq) . ' but the project has ' . dms_bytes(max(0, $p['quota'] - $p['allocated'])) . ' unallocated.');
            unset($p);
            continue;
        }
        if (!$dry) {
            try {
                $wsId = dms_create_workspace($admin, $p['id'], $dept, $dq);
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) throw $e;
                $add($n, 'exists', $code, $dept, "$code / $dept is already there."); unset($p); continue;
            }
            dms_audit('create_workspace', 'workspace', $wsId, $wsId, 'success', "$code/$dept quota=$dq ($via)", PHP_SAPI === 'cli' ? $admin['id'] : null);
        }
        $p['allocated'] += $dq;
        $p['planned'][mb_strtolower($dept)] = true;
        $add($n, $dry ? 'would' : 'created', $code, $dept, ($dry ? 'Would add ' : 'Added ') . dms_bytes($dq) . '.');
        if ($dry) $counts['created']++;
        unset($p);
    }
    if (!$dry) dms_quota_unlock();
    return ['ok' => true, 'rows' => $rows, 'counts' => $counts];
}

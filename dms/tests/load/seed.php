<?php
/* Load-test data for a STAGING copy of the DMS (docs/dms-operations.md 9). Never run it on production.

     DMS_LOAD_TEST=1 php dms/tests/load/seed.php --as=<it admin email> [--tag=L1] [--docs=100000] [--depts=10]
                                                 [--text=20] [--users=50] [--sessions] [--out=dms-load-L1.json]
     DMS_LOAD_TEST=1 php dms/tests/load/seed.php --sessions-only --tag=L1 [--out=dms-load-L1.json]
     DMS_LOAD_TEST=1 php dms/tests/load/seed.php --cleanup --tag=L1 [--out=dms-load-L1.json]

   Makes project LOAD-<tag> (hydro folders) with --depts departments; under each plant folder, five year folders,
   about a third of them closed to Viewers (no inherited rights), as in real plants. Then --docs documents spread
   over them with realistic names, types, type fields and dates, --text percent of them with 3 to 8 pages of OCR-like
   searchable text (form feeds between pages), and --users test people (70% Viewers, 20% Contributors, 10% Dept
   Admins, each in one department).
   The documents have database rows only, no stored file: lists, search, details and checklists can be tested, not
   downloads or previews (test those with real uploads).
   --sessions also signs the test people in on this server (PHP session files) and writes their session ids to the
   --out file, for dms/tests/load/k6-dms.js. A session ends after DMS_IDLE_TIMEOUT_MIN (15) without use, so start
   k6 soon after; --sessions-only signs the same people in again later without seeding anew. These sessions are as good as a password: delete the --out file and run
   --cleanup when the test is over. --cleanup removes the project, its documents, folders and roles, the test people
   and their sessions. Audit rows stay (the log is append-only). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('DMS_LOAD_TEST') !== '1') { fwrite(STDERR, "Refused: set DMS_LOAD_TEST=1 to confirm this is a staging copy, not production.\n"); exit(2); }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/load-seed';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ini_set('memory_limit', '1G');

$ROOT = dirname(__DIR__, 3);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'doctypes', 'findability'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$o = getopt('', ['as:', 'tag:', 'docs:', 'depts:', 'text:', 'users:', 'sessions', 'sessions-only', 'out:', 'cleanup', 'session-dir:']);
$tag = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($o['tag'] ?? 'L1'))) ?: 'L1';
$code = "LOAD-$tag";
$out = (string) ($o['out'] ?? "dms-load-$tag.json");
$sessDir = (string) ($o['session-dir'] ?? (session_save_path() ?: sys_get_temp_dir()));
$q = static function (string $sql, array $args = []) use ($conn) {
    $st = $conn->prepare($sql);
    if ($args) $st->bind_param(str_repeat('s', count($args)), ...array_map('strval', $args));
    $st->execute();
    return $st->get_result() ?: $st->affected_rows;   // a result for SELECT, else the rows changed
};
$emailLike = '%.' . strtolower($tag) . '@load.test';

/* ── cleanup ── */
if (isset($o['cleanup'])) {
    $pid = $q('SELECT id FROM dms_projects WHERE code = ?', [$code])->fetch_row()[0] ?? null;
    if ($pid) {
        foreach (array_column($q('SELECT id FROM dms_workspaces WHERE project_id = ?', [$pid])->fetch_all(), 0) as $ws) {
            while ($q('DELETE FROM dms_documents WHERE workspace_id = ? LIMIT 5000', [$ws]) > 0);
            $q('DELETE FROM dms_role_assignments WHERE workspace_id = ?', [$ws]);
            foreach (array_column($q('SELECT id FROM dms_folders WHERE workspace_id = ? ORDER BY depth DESC', [$ws])->fetch_all(), 0) as $f) $q('DELETE FROM dms_folders WHERE id = ?', [$f]);
            $q('DELETE FROM dms_workspaces WHERE id = ?', [$ws]);
        }
        $q('DELETE FROM dms_role_assignments WHERE project_id = ?', [$pid]);
        $q('DELETE FROM dms_projects WHERE id = ?', [$pid]);
    }
    $users = array_column($q('SELECT id FROM users WHERE email LIKE ?', [$emailLike])->fetch_all(), 0);
    foreach ($users as $id) $q('DELETE FROM users WHERE id = ?', [$id]);
    $gone = 0;
    if (is_file($out)) {
        $j = json_decode((string) file_get_contents($out), true);
        foreach ($j['sessions'] ?? [] as $s) if (preg_match('/^[a-z0-9]{32,64}$/', $s['sid']) && @unlink(rtrim($j['session_dir'], '/') . '/sess_' . $s['sid'])) $gone++;
        unlink($out);
    }
    echo "Removed $code, " . count($users) . " test people, $gone sessions" . (is_file($out) ? '' : " and $out") . ".\n";
    exit(0);
}

/* signs each person of $people in (PHP session files, as the login page would leave them: the DMS reads user_id
   and dms_last_seen, dms/bootstrap.php); returns [sid, user_id, role, workspace_id] */
$signIn = static function (array $people) use ($sessDir): array {
    // written as PHP's default files handler and 'php' serializer would (session_start() cannot run once this
    // script has printed): sess_<id> holding key|serialized value pairs
    if (ini_get('session.serialize_handler') !== 'php') throw new RuntimeException('session.serialize_handler must be php');
    if (!is_dir($sessDir)) mkdir($sessDir, 0700, true);
    $out = [];
    foreach ($people as $p) {
        $sid = bin2hex(random_bytes(20));
        $f = rtrim($sessDir, '/') . "/sess_$sid";
        file_put_contents($f, 'user_id|' . serialize((int) $p['user_id']) . 'dms_last_seen|' . serialize(time()));
        chmod($f, 0600);
        $out[] = ['sid' => $sid, 'user_id' => (int) $p['user_id'], 'role' => $p['role'], 'workspace_id' => $p['workspace_id']];
    }
    return $out;
};
if (isset($o['sessions-only'])) {
    $spec = is_file($out) ? json_decode((string) file_get_contents($out), true) : null;
    if (!$spec || ($spec['tag'] ?? '') !== $tag) { fwrite(STDERR, "$out is not the file of load test $tag.\n"); exit(2); }
    foreach ($spec['sessions'] ?? [] as $s) if (preg_match('/^[a-z0-9]{32,64}$/', $s['sid'])) @unlink(rtrim($spec['session_dir'], '/') . '/sess_' . $s['sid']);
    $spec['session_dir'] = $sessDir;
    $spec['sessions'] = $signIn($spec['people']);
    $old = umask(0077);
    file_put_contents($out, json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    umask($old);
    echo count($spec['sessions']) . " people of $code signed in again. Details in $out\n";
    exit(0);
}

/* ── seed ── */
$docs = max(100, min(2000000, (int) ($o['docs'] ?? 100000)));
$depts = max(1, min(50, (int) ($o['depts'] ?? 10)));
$textPct = max(0, min(100, (int) ($o['text'] ?? 20)));
$nUsers = max(1, min(2000, (int) ($o['users'] ?? 50)));
$admin = $q("SELECT id FROM users WHERE email = ? AND role = 'admin' AND status = 'active'", [(string) ($o['as'] ?? '')])->fetch_assoc();
if (!$admin) { fwrite(STDERR, "--as must be an active IT administrator's email.\n"); exit(2); }
$admin = ['id' => (int) $admin['id']];
if ($q('SELECT 1 FROM dms_projects WHERE code = ?', [$code])->fetch_row()) { fwrite(STDERR, "$code exists: run --cleanup --tag=$tag first.\n"); exit(2); }
mt_srand(crc32($tag));
$t0 = microtime(true);

$pid = dms_uuid4();
$q("INSERT INTO dms_projects (id, code, name, quota_bytes, created_by, folder_template) VALUES (?,?,?,?,?, 'hydro')", [$pid, $code, "Load test $tag", (string) (1 << 40), $admin['id']]);
$plantFolders = [];   // [ws, folder id, path, closed]
$wsIds = [];
for ($i = 1; $i <= $depts; $i++) {
    $ws = dms_create_workspace($admin, $pid, "Dept $i", 10 << 30);
    $wsIds[] = $ws;
    foreach ($q('SELECT id, path FROM dms_folders WHERE workspace_id = ? AND depth = 1', [$ws])->fetch_all(MYSQLI_ASSOC) as $f) {
        for ($y = 2021; $y <= 2025; $y++) {
            $fid = dms_uuid4();
            $closed = mt_rand(1, 3) === 1;
            $q('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by, inherit_perms) VALUES (?,?,?,?,?,2,?,?)',
               [$fid, $ws, $f['id'], (string) $y, $f['path'] . $fid . '/', $admin['id'], $closed ? '0' : '1']);
            $plantFolders[] = [$ws, $fid, $closed];
        }
    }
}

// words for names and text: plant vocabulary, vendors, places; a few rare words so searches can hit 1 to 10 files
$vendors = ['BHEL', 'Bharat Heavy Electricals', 'Larsen and Toubro', 'Andritz Hydro', 'Voith', 'GE Power', 'Siemens', 'ABB', 'Tata Projects', 'Kalpataru', 'KEC International', 'Gammon', 'HCC', 'Patel Engineering', 'Jaiprakash'];
$words = explode(' ', 'turbine generator penstock spillway surge shaft tunnel draft tube runner stator rotor transformer switchyard busbar breaker isolator relay panel cable trench foundation concrete reinforcement shuttering grouting excavation blasting rock anchor shotcrete erection commissioning inspection testing dispatch clearance material supply invoice payment milestone guarantee warranty defect liability schedule drawing revision approval sanction estimate tender award agreement amendment variation claim arbitration meeting minutes inspection report quality safety environment forest clearance land acquisition rehabilitation');
$places = ['Dhaulasidh', 'Nathpa Jhakri', 'Rampur', 'Luhri', 'Sunni', 'Naitwar Mori', 'Arun-3', 'Buxar', 'Bikaner', 'Nangal', 'Shimla', 'Kinnaur'];
$types = dms_doc_types();
$typeCodes = array_keys($types);
$rare = [];
for ($i = 0; $i < 200; $i++) $rare[] = 'zq' . strtolower(bin2hex(random_bytes(3)));
$pick = static fn(array $a) => $a[mt_rand(0, count($a) - 1)];
$sentence = static function () use ($pick, $words, $vendors, $places): string {
    $s = [];
    for ($k = mt_rand(8, 16); $k > 0; $k--) $s[] = $pick($words);
    if (mt_rand(1, 4) === 1) $s[] = $pick($vendors);
    if (mt_rand(1, 5) === 1) $s[] = $pick($places);
    return ucfirst(implode(' ', $s)) . '.';
};

$batch = 1000;
$made = 0; $withText = 0;
while ($made < $docs) {
    $n = min($batch, $docs - $made);
    $dRows = []; $dArgs = []; $vRows = []; $vArgs = []; $tRows = []; $tArgs = [];
    for ($k = 0; $k < $n; $k++) {
        $i = $made + $k + 1;
        [$ws, $folder] = $pick($plantFolders);
        $tc = $pick($typeCodes);
        $t = $types[$tc];
        $vendor = $pick($vendors);
        $num = sprintf('SJVN/%s/%s/%04d', strtoupper(substr($pick($places), 0, 3)), $tc, $i % 10000);
        $fields = [];
        foreach ($t['fields'] as $f) {
            $fields[$f['key']] = match ($f['kind']) {
                'date' => sprintf('%04d-%02d-%02d', mt_rand(2005, 2026), mt_rand(1, 12), mt_rand(1, 28)),
                'number', 'money' => (string) mt_rand(1000, 99999999),
                'select' => $pick($f['options'] ?? ['x']),
                default => preg_match('/(_no|_ref|reference)/', $f['key']) ? $num : (mt_rand(0, 1) ? $vendor : $pick($words) . ' ' . $pick($words)),
            };
        }
        $rareWord = mt_rand(1, 50) === 1 ? ' ' . $pick($rare) : '';
        $name = sprintf('%s %s %s %d%s.pdf', $tc, $vendor, $pick($words), $i, $rareWord);
        $id = dms_uuid4(); $ver = dms_uuid4();
        $date = sprintf('%04d-%02d-%02d', mt_rand(2005, 2026), mt_rand(1, 12), mt_rand(1, 28));
        $cls = mt_rand(1, 10) <= 7 ? 'internal' : (mt_rand(0, 1) ? 'public' : 'confidential');
        $dRows[] = '(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
        array_push($dArgs, $id, $ws, $folder, $name, ucfirst($pick($words)) . ' ' . $pick($words) . ' ' . $pick($places), $num, $t['label'], $date,
                   json_encode($fields, JSON_UNESCAPED_UNICODE), $cls, $admin['id'], $ver, 'available', (string) mt_rand(50000, 20000000), $date . ' 10:00:00');
        $vRows[] = '(?,?,?,1,?,?,?,?,?,?,\'clean\',?)';
        array_push($vArgs, $ver, $id, $ws, bin2hex(random_bytes(32)), (string) mt_rand(50000, 20000000), bin2hex(random_bytes(32)), 'application/pdf', 'pdf', 'load-test-no-file', $admin['id']);
        if ($cls !== 'confidential' && mt_rand(1, 100) <= $textPct) {
            $pages = [];
            for ($p = mt_rand(3, 8); $p > 0; $p--) {
                $txt = '';
                while (strlen($txt) < 1200) $txt .= $sentence() . ' ';
                $pages[] = $txt;
            }
            $pages[mt_rand(0, count($pages) - 1)] .= " $num $vendor" . $rareWord;
            $tRows[] = '(?,?,?,?,\'ocr\')';
            array_push($tArgs, $id, $ws, $ver, implode("\f", $pages));
            $withText++;
        }
    }
    $conn->begin_transaction();
    $q('SET FOREIGN_KEY_CHECKS = 0');   // the current version row is inserted right after its document
    $q('INSERT INTO dms_documents (id, workspace_id, folder_id, name, title, doc_number, doc_type, doc_date, type_fields, classification, owner_id, current_version_id, status, size_bytes, created_at) VALUES ' . implode(',', $dRows), $dArgs);
    $q('INSERT INTO dms_versions (id, document_id, workspace_id, version_no, storage_key, size_bytes, sha256, mime, ext, wrapped_dek, scan_status, uploaded_by) VALUES ' . implode(',', $vRows), $vArgs);
    if ($tRows) $q('INSERT INTO dms_doc_text (document_id, workspace_id, version_id, body, method) VALUES ' . implode(',', $tRows), $tArgs);
    $q('SET FOREIGN_KEY_CHECKS = 1');
    $conn->commit();
    $made += $n;
    if ($made % 10000 === 0 || $made === $docs) printf("%d documents (%d with text), %.0f s\n", $made, $withText, microtime(true) - $t0);
}

// people: 70% Viewers, 20% Contributors, 10% Dept Admins, each in one department
$people = [];
for ($i = 1; $i <= $nUsers; $i++) {
    $role = $i % 10 === 0 ? 'dept_admin' : ($i % 10 <= 2 ? 'contributor' : 'viewer');
    $ws = $wsIds[($i - 1) % count($wsIds)];
    $q("INSERT INTO users (name, employee_id, email, password, department, role) VALUES (?,?,?,?,?, 'user')",
       ["Load $tag $i", "LOAD$tag$i", "load$i." . strtolower($tag) . '@load.test', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'Load test']);
    $uid = (int) $conn->insert_id;
    $q('INSERT INTO dms_role_assignments (user_id, role, project_id, workspace_id, scope_key, granted_by) VALUES (?,?,?,?,?,?)', [$uid, $role, $pid, $ws, "$pid:$ws", $admin['id']]);
    $people[] = ['user_id' => $uid, 'role' => $role, 'workspace_id' => $ws];
}

// a sample of folders and documents for the k6 script to open
$sample = [];
foreach ($wsIds as $ws) {
    $sample[$ws] = [
        'root' => $q('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL', [$ws])->fetch_row()[0],
        'folders' => array_column($q('SELECT id FROM dms_folders WHERE workspace_id = ? AND depth >= 1 AND inherit_perms = 1 ORDER BY RAND() LIMIT 20', [$ws])->fetch_all(), 0),
        'docs' => array_column($q("SELECT d.id FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id WHERE d.workspace_id = ? AND f.inherit_perms = 1 AND d.classification <> 'confidential' ORDER BY RAND() LIMIT 50", [$ws])->fetch_all(), 0),
    ];
}
$spec = ['tag' => $tag, 'project' => $code, 'workspaces' => $sample, 'people' => $people,
         'words' => ['common' => array_slice($words, 0, 30), 'vendors' => $vendors, 'places' => $places, 'rare' => array_slice($rare, 0, 50)],
         'types' => $typeCodes, 'session_dir' => $sessDir, 'sessions' => []];

if (isset($o['sessions'])) $spec['sessions'] = $signIn($people);
$old = umask(0077);
file_put_contents($out, json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
umask($old);
printf("Done: %s, %d departments, %d folders, %d documents (%d with text), %d people%s in %.0f s. Details in %s\n",
       $code, $depts, count($plantFolders), $docs, $withText, $nUsers, isset($o['sessions']) ? ' signed in' : '', microtime(true) - $t0, $out);

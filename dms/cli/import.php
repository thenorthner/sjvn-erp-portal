<?php
/* Bulk import: brings an existing folder of documents (a shared drive, an old system's export) into one DMS
   workspace, with its folder structure. Run from a terminal on the server, never from the web.

     php dms/cli/import.php --source=/mnt/old-share/Finance --project=NJHPS --department=Finance --owner=hod.fin@sjvn.nic.in
         [--into="Legacy/2019"] [--classification=internal] [--on-conflict=skip|version]
         [--dry-run] [--limit=N] [--report=/path/report.csv]
     php dms/cli/import.php --workspace=<uuid> ...         (instead of --project and --department)
     php dms/cli/import.php --reap                         (clear abandoned browser uploads and stale quota reservations)

   Every file goes through dms_ingest(), exactly like a browser upload: type allowlist and content sniffing,
   Office/PDF/DWG structure checks, atomic quota reservation, antivirus, AES-256-GCM encryption, audit row.
   - Folders are created as needed under the workspace root (or under --into). Names that the DMS refuses
     (/ \ : * ? " < > |) are cleaned to "_" and the report says so. Folders deeper than max_folder_depth are skipped.
   - Hidden and temporary files (.DS_Store, Thumbs.db, desktop.ini, ~$… Office lock files) and symbolic links are skipped.
   - Resume: a file whose name already exists in the target folder with the SAME content (SHA-256) counts as
     already imported, so a run that stopped (power, quota, Ctrl-C) can simply be started again.
     A name that exists with DIFFERENT content is skipped and reported (--on-conflict=version stores it as a new version).
   - The owner (--owner) owns every imported document and is named in every audit row. They must be an active user.
   - When the department's quota runs out the run stops; raise the quota and run it again.
   - --dry-run checks everything it can without writing (types, sizes, names, total against the free quota).
   - The report (CSV) lists every file: imported / already / skipped / failed, with the reason.
   Exit code: 0 = every file imported or already there, 1 = some skipped or failed, 2 = bad arguments. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/import';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ini_set('memory_limit', '512M');

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'ingest'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$opts = getopt('', ['source:', 'workspace:', 'project:', 'department:', 'owner:', 'into:', 'classification:',
                    'on-conflict:', 'dry-run', 'limit:', 'report:', 'reap', 'help', 'quiet']);
$usage = "Usage: php dms/cli/import.php --source=DIR (--workspace=UUID | --project=CODE --department=NAME) --owner=EMAIL\n"
       . "       [--into=\"Folder/Sub\"] [--classification=internal] [--on-conflict=skip|version] [--dry-run] [--limit=N] [--report=FILE]\n"
       . "       php dms/cli/import.php --reap\n";
if (isset($opts['help'])) { echo $usage; exit(0); }
$bad = static function (string $m) use ($usage) { fwrite(STDERR, "ERROR: $m\n$usage"); exit(2); };

if (isset($opts['reap'])) {
    $u = dms_upload_reap($conn, 10000);
    $q = dms_quota_reap($conn, 6 * 3600);
    echo "Removed $u abandoned upload(s) and $q stale quota reservation(s).\n";
    exit(0);
}

/* ── arguments ─────────────────────────────────────────────────────── */
$src = isset($opts['source']) ? realpath((string) $opts['source']) : false;
if ($src === false || !is_dir($src) || !is_readable($src)) $bad('--source must be a readable folder');
$storage = realpath($DMS_CFG['storage_dir']) ?: $DMS_CFG['storage_dir'];
if (str_starts_with($src . '/', rtrim($storage, '/') . '/')) $bad('--source cannot be inside the DMS storage folder');
$dry = isset($opts['dry-run']);
$quiet = isset($opts['quiet']);
$limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : PHP_INT_MAX;
$cls = (string) ($opts['classification'] ?? 'internal');
if (!in_array($cls, ['public', 'internal', 'confidential', 'restricted'], true)) $bad('--classification must be public, internal, confidential or restricted');
$onConflict = (string) ($opts['on-conflict'] ?? 'skip');
if (!in_array($onConflict, ['skip', 'version'], true)) $bad('--on-conflict must be skip or version');

$st = $conn->prepare("SELECT id, name, email, employee_id, department, role FROM users WHERE email = ? AND status = 'active'");
$email = (string) ($opts['owner'] ?? '');
$st->bind_param('s', $email);
$st->execute();
$owner = $st->get_result()->fetch_assoc();
if (!$owner) $bad('--owner must be the email of an active portal user');
$owner['id'] = (int) $owner['id'];
$owner['is_super'] = $owner['role'] === 'admin';
$owner['assignments'] = dms_load_assignments($owner['id']);

if (isset($opts['workspace'])) {
    if (!dms_is_uuid((string) $opts['workspace'])) $bad('--workspace must be a workspace id');
    $wsId = (string) $opts['workspace'];
} else {
    $code = strtoupper((string) ($opts['project'] ?? ''));
    $dept = (string) ($opts['department'] ?? '');
    if ($code === '' || $dept === '') $bad('give --workspace, or --project and --department');
    $st = $conn->prepare('SELECT w.id FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id WHERE p.code = ? AND LOWER(w.department) = LOWER(?)');
    $st->bind_param('ss', $code, $dept);
    $st->execute();
    $wsId = $st->get_result()->fetch_row()[0] ?? null;
    if (!$wsId) $bad("no department \"$dept\" in project $code (create it first, e.g. with dms/cli/workspaces.php)");
}
$ws = dms_workspace($wsId);
if (!$ws) $bad('workspace not found');
if ($ws['status'] !== 'active' || $ws['project_status'] !== 'active') $bad('the workspace is read-only (archived, or its project is closed)');
$wsName = $ws['project_code'] . ' / ' . $ws['department'];
if (!$owner['is_super'] && !dms_ws_role($owner, $ws['id'])) {
    fwrite(STDERR, "note: {$owner['email']} has no role in $wsName; they will own the documents but cannot open them until given one.\n");
}

if ((int) $conn->query("SELECT GET_LOCK('dms_cli_import', 0)")->fetch_row()[0] !== 1) {
    fwrite(STDERR, "Another import is running. Nothing done.\n");
    exit(1);
}

/* ── folders ───────────────────────────────────────────────────────── */
$maxDepth = (int) $DMS_CFG['max_folder_depth'];
$folderCache = [];
/** A name the DMS accepts: refused characters become "_", trimmed to its length limit. */
function import_clean(string $name, int $max): ?string
{
    $n = dms_clean_name($name, $max);
    if ($n !== null) return $n;
    $fixed = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F\x7F]+/u', '_', $name);
    $fixed = trim((string) $fixed, " .\t");
    if (mb_strlen($fixed) > $max) {
        $ext = pathinfo($fixed, PATHINFO_EXTENSION);
        $fixed = mb_substr($fixed, 0, $max - ($ext !== '' ? mb_strlen($ext) + 1 : 0)) . ($ext !== '' ? '.' . $ext : '');
    }
    return dms_clean_name($fixed, $max);
}
/** The folder for $segments under $base, created when missing (never in a dry run: then a placeholder). */
function import_folder(array $base, array $segments, bool $dry, array $owner, array &$cache): ?array
{
    global $conn, $maxDepth;
    $f = $base;
    foreach ($segments as $seg) {
        $key = $f['id'] . "\0" . mb_strtolower($seg);
        if (isset($cache[$key])) { $f = $cache[$key]; continue; }
        if ((int) $f['depth'] + 1 > $maxDepth) return null;
        $row = null;
        if (!str_starts_with($f['id'], 'dry-')) {
            $st = $conn->prepare('SELECT * FROM dms_folders WHERE parent_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
            $st->bind_param('ss', $f['id'], $seg);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
        }
        if (!$row && $dry) {
            $row = ['id' => 'dry-' . bin2hex(random_bytes(8)), 'workspace_id' => $f['workspace_id'], 'depth' => (int) $f['depth'] + 1, 'path' => ''];
        } elseif (!$row) {
            $id = dms_uuid4();
            $path = $f['path'] . $id . '/';
            $depth = (int) $f['depth'] + 1;
            try {
                $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,?,?,?,?,?)');
                $st->bind_param('sssssii', $id, $f['workspace_id'], $f['id'], $seg, $path, $depth, $owner['id']);
                $st->execute();
                dms_audit('create_folder', 'folder', $id, $f['workspace_id'], 'success', $seg . ' (bulk import)', $owner['id']);
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) throw $e;   // made meanwhile: use it
            }
            $st = $conn->prepare('SELECT * FROM dms_folders WHERE parent_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
            $st->bind_param('ss', $f['id'], $seg);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
        }
        $cache[$key] = $row;
        $f = $row;
    }
    return $f;
}

$root = dms_ws_root($ws['id']);
if (!$root) $bad('the workspace has no root folder');
$intoSegs = [];
foreach (preg_split('~[/\\\\]+~', (string) ($opts['into'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $seg) {
    $c = import_clean($seg, 120);
    if ($c === null) $bad("--into has a folder name the DMS cannot use: $seg");
    $intoSegs[] = $c;
}

/* ── report ────────────────────────────────────────────────────────── */
$runId = dms_uuid4();
$reportPath = (string) ($opts['report'] ?? (getcwd() . '/dms-import-' . substr($runId, 0, 8) . ($dry ? '-dry-run' : '') . '.csv'));
$rep = @fopen($reportPath, 'xb');
if (!$rep) $bad("cannot create the report file $reportPath (it must not exist yet)");
fputcsv($rep, ['result', 'source_path', 'stored_as', 'bytes', 'detail', 'document_id'], ',', '"', '');
$count = ['imported' => 0, 'already' => 0, 'skipped' => 0, 'failed' => 0];
$bytes = 0;
$plannedBytes = 0;
$note = static function (string $result, string $rel, string $as, int $size, string $detail, string $docId = '') use ($rep, &$count, $quiet) {
    $count[$result]++;
    fputcsv($rep, [$result, $rel, $as, $size, $detail, $docId], ',', '"', '');
    if (!$quiet && $result !== 'imported' && $result !== 'already') fwrite(STDOUT, str_pad($result, 9) . " $rel" . ($detail !== '' ? "  ($detail)" : '') . "\n");
};

if (!$dry) {
    $st = $conn->prepare('INSERT INTO dms_import_runs (id, source, workspace_id, owner_id) VALUES (?,?,?,?)');
    $srcCut = mb_substr($src, 0, 500);
    $st->bind_param('sssi', $runId, $srcCut, $ws['id'], $owner['id']);
    $st->execute();
    dms_audit('bulk_import_start', 'workspace', $ws['id'], $ws['id'], 'success', "run $runId from $src into " . ($intoSegs ? implode('/', $intoSegs) : '(root)'), $owner['id']);
}
echo ($dry ? '[dry-run] ' : '') . "Importing $src into $wsName" . ($intoSegs ? ' / ' . implode(' / ', $intoSegs) : '') . " as {$owner['email']}\n";

$base = import_folder($root, $intoSegs, $dry, $owner, $folderCache);
if (!$base) $bad('--into is deeper than the folder depth limit');

/* private scratch folder for the copy of each file (plaintext only for the seconds it is checked and encrypted) */
$tmpDir = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
if (!$dry) {
    $old = umask(0077);
    if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) $bad("cannot create $tmpDir");
    umask($old);
    $tmpDir = realpath($tmpDir) ?: $tmpDir;
}

/* ── walk ──────────────────────────────────────────────────────────── */
$skipName = static fn(string $n): bool => $n === '' || $n[0] === '.' || str_starts_with($n, '~$')
    || in_array(strtolower($n), ['thumbs.db', 'desktop.ini', 'ehthumbs.db'], true);
$stack = [[$src, []]];
$seen = 0;
$stopped = null;
while ($stack && $stopped === null) {
    [$dir, $segs] = array_pop($stack);
    $entries = @scandir($dir);
    if ($entries === false) { $note('failed', substr($dir, strlen($src)) ?: '/', '', 0, 'folder could not be read'); continue; }
    $subdirs = [];
    foreach ($entries as $e) {
        if ($e === '.' || $e === '..') continue;
        $full = $dir . '/' . $e;
        $rel = ltrim(substr($full, strlen($src)), '/');
        if (is_link($full)) { $note('skipped', $rel, '', 0, 'symbolic link'); continue; }
        if ($skipName($e)) continue;   // hidden / temporary: not worth a report line
        if (is_dir($full)) {
            $c = import_clean($e, 120);
            if ($c === null) { $note('skipped', $rel . '/', '', 0, 'folder name cannot be used'); continue; }
            $subdirs[] = [$full, array_merge($segs, [$c]), $c !== $e ? $rel : null];
            continue;
        }
        if (!is_file($full)) continue;
        if ($seen >= $limit) { $stopped = 'limit'; break; }
        $seen++;
        $size = (int) filesize($full);
        $name = import_clean($e, 200);
        if ($name === null) { $note('skipped', $rel, '', $size, 'file name cannot be used'); continue; }
        $renamed = $name !== $e ? "renamed from \"$e\"" : '';
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($DMS_CFG['allowed_types'][$ext])) { $note('skipped', $rel, '', $size, 'type .' . ($ext ?: '?') . ' is not allowed'); continue; }
        if ($size <= 0) { $note('skipped', $rel, '', 0, 'empty file'); continue; }
        if ($size > $DMS_CFG['max_upload_bytes']) { $note('skipped', $rel, '', $size, 'larger than ' . dms_bytes($DMS_CFG['max_upload_bytes'])); continue; }

        $folder = import_folder($base, $segs, $dry, $owner, $folderCache);
        if (!$folder) { $note('skipped', $rel, '', $size, 'folder deeper than ' . $maxDepth . ' levels'); continue; }
        $as = implode('/', array_merge($intoSegs, $segs, [$name]));

        // already there? same name in the same folder: same content = done before (resume), different = conflict
        $doc = null;
        if (!str_starts_with($folder['id'], 'dry-')) {
            $st = $conn->prepare('SELECT d.*, v.sha256 FROM dms_documents d LEFT JOIN dms_versions v ON v.id = d.current_version_id
                                  WHERE d.folder_id = ? AND d.name_lc = LOWER(?) AND d.deleted_at IS NULL');
            $st->bind_param('ss', $folder['id'], $name);
            $st->execute();
            $doc = $st->get_result()->fetch_assoc();
        }
        if ($doc) {
            $sha = hash_file('sha256', $full);
            $same = $doc['sha256'] === $sha;
            if (!$same && $doc['current_version_id'] !== null) {
                $st = $conn->prepare('SELECT 1 FROM dms_versions WHERE document_id = ? AND sha256 = ? LIMIT 1');
                $st->bind_param('ss', $doc['id'], $sha);
                $st->execute();
                $same = (bool) $st->get_result()->fetch_row();
            }
            if ($same) { $note('already', $rel, $as, $size, 'imported before', $doc['id']); continue; }
            if ($onConflict === 'skip') { $note('skipped', $rel, $as, $size, 'a different file with this name is already there (use --on-conflict=version)', $doc['id']); continue; }
        }

        if ($dry) {
            // the same content checks as a real run (type sniffing, PDF/DWG/Office structure), nothing stored
            $val = dms_validate_upload(['name' => $name, 'tmp_name' => $full, 'error' => UPLOAD_ERR_OK], true);
            if (!$val['ok']) { $note('skipped', $rel, $as, $size, $val['error']); continue; }
            $plannedBytes += $size;
            $note('imported', $rel, $as, $size, trim('would import ' . $renamed));
            continue;
        }

        // the source may be on a share that is being written to: work from a private copy, so what is checked is what is stored
        $tmp = @tempnam($tmpDir, 'imp');
        if ($tmp !== false && dirname($tmp) !== $tmpDir) { @unlink($tmp); $tmp = false; }   // never plaintext in the shared system temp
        try {
            if ($tmp === false || !@copy($full, $tmp)) { $note('failed', $rel, $as, $size, 'could not be read'); continue; }
            @chmod($tmp, 0600);
            $r = dms_ingest($owner, $folder, $tmp, $name, ['classification' => $cls], $doc ?: null,
                            ['server_file' => true, 'cli' => true, 'detail' => 'bulk import ' . substr($runId, 0, 8) . ': ' . mb_substr($rel, 0, 300)]);
        } catch (Throwable $ex) {
            $r = ['ok' => false, 'code' => 500, 'error' => 'server error: ' . $ex->getMessage()];
        } finally {
            if ($tmp !== false) @unlink($tmp);
        }
        if ($r['ok']) {
            $bytes += $r['size'];
            $note('imported', $rel, $as, $r['size'], trim(($doc ? 'new version ' . $r['version'] . ' ' : '') . $renamed . ($r['status'] === 'scanning' ? ' waiting for virus scan' : '')), $r['document_id']);
        } elseif (!empty($r['quota'])) {
            $note('failed', $rel, $as, $size, 'department quota is full');
            $stopped = 'quota';
            break;
        } else {
            $note($r['code'] >= 500 ? 'failed' : 'skipped', $rel, $as, $size, $r['error']);
        }
        if (!$quiet && ($count['imported'] + $count['already']) % 200 === 0) {
            echo "  … {$count['imported']} imported, {$count['already']} already there, " . dms_bytes($bytes) . "\n";
        }
    }
    // depth-first, in name order
    foreach (array_reverse($subdirs) as [$full, $s2, $renamedFrom]) {
        if ($renamedFrom !== null) fputcsv($rep, ['renamed', $renamedFrom . '/', implode('/', array_merge($intoSegs, $s2)) . '/', 0, 'folder name cleaned', ''], ',', '"', '');
        $stack[] = [$full, $s2];
    }
}
fclose($rep);

/* ── summary ───────────────────────────────────────────────────────── */
$free = dms_quota_remaining(dms_workspace($ws['id']));
if ($dry) {
    echo "[dry-run] would import {$count['imported']} file(s), " . dms_bytes($plannedBytes) . "; {$count['already']} already there; "
       . "{$count['skipped']} skipped; {$count['failed']} unreadable.\n";
    echo "[dry-run] free space in $wsName: " . dms_bytes($free) . ($plannedBytes > $free ? "  — NOT ENOUGH: raise the quota before importing.\n" : ".\n");
} else {
    $st = $conn->prepare('UPDATE dms_import_runs SET finished_at = NOW(), imported = ?, skipped = ?, failed = ?, bytes = ? WHERE id = ?');
    $sk = $count['skipped'] + $count['already'];
    $st->bind_param('iiiis', $count['imported'], $sk, $count['failed'], $bytes, $runId);
    $st->execute();
    dms_audit('bulk_import_end', 'workspace', $ws['id'], $ws['id'], $stopped === 'quota' ? 'denied' : 'success',
              "run $runId: imported {$count['imported']} ($bytes B), already {$count['already']}, skipped {$count['skipped']}, failed {$count['failed']}"
              . ($stopped ? ", stopped: $stopped" : ''), $owner['id']);
    echo "Imported {$count['imported']} file(s), " . dms_bytes($bytes) . "; {$count['already']} were already there; "
       . "{$count['skipped']} skipped; {$count['failed']} failed. Free space left: " . dms_bytes($free) . ".\n";
}
if ($stopped === 'quota') echo "STOPPED: the department's quota is full. Raise it in Document administration and run the same command again.\n";
if ($stopped === 'limit') echo "Stopped after --limit=$limit files. Run again to continue.\n";
echo "Report: $reportPath\n";
$conn->query("SELECT RELEASE_LOCK('dms_cli_import')");
exit($count['skipped'] + $count['failed'] > 0 || $stopped === 'quota' ? 1 : 0);

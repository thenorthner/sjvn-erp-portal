<?php
/* Recycle-bin auto purge. Run from cron (see the schedule in docs or below), never from the web.

     php dms/cli/purge.php [--dry-run] [--days=N] [--workspace=UUID] [--reap-age=SECONDS] [--reconcile [--apply]]

   Permanently removes documents and folders that have been in the recycle bin longer than config
   recycle_days (DMS_RECYCLE_DAYS, default 30):
     - documents with deleted_at older than the cut-off: every version's blob is shredded, the rows are removed
       and the space is given back to the workspace quota (dms_purge_document);
     - folders with deleted_at older than the cut-off: every document anywhere in the subtree is purged the same
       way, then the folders are deleted deepest first.
   Each purged object gets one audit row: action 'auto_purge', user_id NULL (system).
   Whether an object is still in the bin and past the cut-off is checked again under row locks right before it is
   removed: anything restored while the run is going on is skipped (audit row with result 'denied', 'skipped').
   It also reaps quota reservations left by killed upload workers (older than --reap-age, default and minimum
   2 hours or twice max_execution_time if that is longer) and gives their bytes back to reserved_bytes.
   --dry-run lists what would go and changes nothing (no audit rows).
   --days=N overrides recycle_days for this run (must be >= 1).
   --workspace=UUID limits the purge, the reaping and the reconcile to one workspace.
   --reconcile recomputes used_bytes (every stored version, recycle bin included) and reserved_bytes (open
     reservation rows) per workspace and prints the differences. On its own it is a report: it implies --dry-run,
     so nothing is purged, reaped or written. With --apply it runs the normal purge and reaping and also writes
     the recomputed counters.
   Exit code: 0 = ok, 1 = at least one object failed (see stderr and the audit log), 2 = bad arguments. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/purge';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';                    // $conn (throws on failure because of mysqli_report above)
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'authz', 'quota', 'storage', 'repo', 'ratelimit', 'ingest'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$opts = getopt('', ['dry-run', 'days:', 'help', 'workspace:', 'reap-age:', 'reconcile', 'apply']);
if (isset($opts['help'])) { echo "Usage: php dms/cli/purge.php [--dry-run] [--days=N] [--workspace=UUID] [--reap-age=SECONDS] [--reconcile [--apply]]\n"; exit(0); }
$dry  = isset($opts['dry-run']);
$days = isset($opts['days']) ? (int) $opts['days'] : (int) $DMS_CFG['recycle_days'];
if ($days < 1) { fwrite(STDERR, "recycle days must be at least 1 (got $days)\n"); exit(2); }
$onlyWs = isset($opts['workspace']) ? (string) $opts['workspace'] : null;
if ($onlyWs !== null && !dms_is_uuid($onlyWs)) { fwrite(STDERR, "--workspace must be a workspace id\n"); exit(2); }
$minReap = max(7200, 2 * (int) ini_get('max_execution_time'));
$reapAge = isset($opts['reap-age']) ? (int) $opts['reap-age'] : $minReap;
if ($reapAge < 7200) { fwrite(STDERR, "--reap-age must be at least 7200 seconds (got $reapAge)\n"); exit(2); }
$reconcile = isset($opts['reconcile']);
$apply = isset($opts['apply']);
if ($apply && !$reconcile) { fwrite(STDERR, "--apply is only used with --reconcile\n"); exit(2); }
if ($apply && $dry) { fwrite(STDERR, "--apply cannot be combined with --dry-run\n"); exit(2); }
if ($reconcile && !$apply) $dry = true;   // --reconcile alone is report-only: no purge, no reap, no writes

// one purge at a time across all servers sharing this database
if ((int) $conn->query("SELECT GET_LOCK('dms_cli_purge', 0)")->fetch_row()[0] !== 1) {
    echo "Another purge is running. Nothing done.\n";
    exit(0);
}

// cut-off from the database clock: deleted_at is written with the DB's NOW(), so PHP's timezone cannot skew it
$st = $conn->prepare('SELECT NOW() - INTERVAL ? DAY');
$st->bind_param('i', $days);
$st->execute();
$cutoff = (string) $st->get_result()->fetch_row()[0];
$tag = $dry ? '[dry-run] ' : '';
echo "{$tag}Purging recycle-bin items deleted before $cutoff ($days days).\n";

$docsDone = 0; $foldersDone = 0; $freedTotal = 0; $errors = 0; $skipped = 0;

/* ── 1. folders (topmost first; anything inside them goes with them) ── */
$wsSql = $onlyWs !== null ? ' AND workspace_id = ?' : '';
$wsArgs = $onlyWs !== null ? [$onlyWs] : [];
$st = $conn->prepare("SELECT * FROM dms_folders WHERE deleted_at IS NOT NULL AND deleted_at < ? AND parent_id IS NOT NULL$wsSql ORDER BY depth ASC, deleted_at ASC");
$st->bind_param(str_repeat('s', 1 + count($wsArgs)), $cutoff, ...$wsArgs);
$st->execute();
$folders = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$gone = [];   // folder ids already removed as part of an ancestor in this run

foreach ($folders as $f) {
    if (isset($gone[$f['id']])) continue;
    try {
        if ($dry) {
            $ids = dms_subtree_ids($f);
            if (!$ids) continue;                      // already gone (removed by a parallel admin purge)
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $conn->prepare("SELECT id FROM dms_documents WHERE folder_id IN ($in)");
            $st->bind_param(str_repeat('s', count($ids)), ...$ids);
            $st->execute();
            $docs = array_column($st->get_result()->fetch_all(), 0);
            $bytes = 0;
            foreach ($docs as $did) {
                $s = $conn->prepare('SELECT COALESCE(SUM(size_bytes),0) FROM dms_versions WHERE document_id = ?');
                $s->bind_param('s', $did);
                $s->execute();
                $bytes += (int) $s->get_result()->fetch_row()[0];
            }
            printf("%sfolder %s (ws %s) deleted %s: %d folder(s), %d document(s), %s\n", $tag, $f['id'], $f['workspace_id'],
                   $f['deleted_at'], count($ids), count($docs), dms_bytes($bytes));
            $freedTotal += $bytes;
            foreach ($ids as $fid) $gone[$fid] = true;
            $foldersDone++;
            $docsDone += count($docs);
            continue;
        }
        // locks the folder, re-checks it is still in the bin and past the cut-off, then purges the whole subtree
        $n = dms_purge_folder($conn, $f['id'], $cutoff);
        if ($n === -1) {
            $skipped++;
            dms_audit('auto_purge', 'folder', $f['id'], $f['workspace_id'], 'denied',
                      'skipped: ' . $f['name'] . ' is no longer in the recycle bin or not past the cut-off', null);
            printf("skipped folder %s (restored or deleted again since the run started)\n", $f['id']);
            continue;
        }
        $stats = dms_purge_last_stats();
        if ($n === 0 && $stats['folders'] === 0) continue;   // already gone (removed by a parallel admin purge)
        $freed = (int) $stats['freed'];
        dms_audit('auto_purge', 'folder', $f['id'], $f['workspace_id'], 'success',
                  $f['name'] . ': ' . $stats['folders'] . ' folder(s), ' . $n . ' document(s), freed ' . $freed . 'B, deleted ' . $f['deleted_at'], null);
        printf("purged folder %s (%d folder(s), %d document(s), %s)\n", $f['id'], $stats['folders'], $n, dms_bytes($freed));
        $freedTotal += $freed;
        foreach ($stats['folder_ids'] as $fid) $gone[$fid] = true;
        $foldersDone++;
        $docsDone += $n;
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, "folder {$f['id']}: " . $e->getMessage() . "\n");
        if (!$dry) dms_audit('auto_purge', 'folder', $f['id'], $f['workspace_id'], 'error', mb_substr($e->getMessage(), 0, 300), null);
    }
}

/* ── 2. documents in the bin on their own ── */
$st = $conn->prepare("SELECT * FROM dms_documents WHERE deleted_at IS NOT NULL AND deleted_at < ?$wsSql ORDER BY deleted_at ASC");
$st->bind_param(str_repeat('s', 1 + count($wsArgs)), $cutoff, ...$wsArgs);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
    if (isset($gone[$d['folder_id']])) continue;   // handled with its folder (only possible in dry-run)
    try {
        if ($dry) {
            $s = $conn->prepare('SELECT COUNT(*), COALESCE(SUM(size_bytes),0) FROM dms_versions WHERE document_id = ?');
            $s->bind_param('s', $d['id']);
            $s->execute();
            [$nv, $bytes] = $s->get_result()->fetch_row();
            printf("%sdocument %s (ws %s) deleted %s: %d version(s), %s\n", $tag, $d['id'], $d['workspace_id'], $d['deleted_at'], $nv, dms_bytes((int) $bytes));
            $freedTotal += (int) $bytes;
        } else {
            // locks the row and re-checks it is still in the bin and deleted before the cut-off
            $freed = dms_purge_document($conn, $d['id'], false, $cutoff);
            if ($freed === 0) {
                if (dms_fetch_doc($d['id']) !== null) {
                    $skipped++;
                    dms_audit('auto_purge', 'document', $d['id'], $d['workspace_id'], 'denied',
                              'skipped: ' . $d['name'] . ' is no longer in the recycle bin or not past the cut-off', null);
                    printf("skipped document %s (restored or deleted again since the run started)\n", $d['id']);
                }
                continue;
            }
            dms_audit('auto_purge', 'document', $d['id'], $d['workspace_id'], 'success',
                      $d['name'] . ' freed ' . $freed . 'B, deleted ' . $d['deleted_at'], null);
            printf("purged document %s (%s)\n", $d['id'], dms_bytes($freed));
            $freedTotal += $freed;
        }
        $docsDone++;
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, "document {$d['id']}: " . $e->getMessage() . "\n");
        if (!$dry) dms_audit('auto_purge', 'document', $d['id'], $d['workspace_id'], 'error', mb_substr($e->getMessage(), 0, 300), null);
    }
}

printf("%s%s %d folder tree(s), %d document(s), %s%s.%s\n", $tag, $dry ? 'Would purge' : 'Purged', $foldersDone, $docsDone,
       dms_bytes($freedTotal), $dry ? ' would be freed' : ' freed', $skipped ? " Skipped $skipped restored item(s)." : '');

/* ── 3. quota reservations left by killed upload workers ── */
try {
    if ($dry) {
        $sql = 'SELECT COUNT(*), COALESCE(SUM(bytes),0) FROM dms_quota_reservations WHERE created_at < NOW() - INTERVAL ? SECOND' . $wsSql;
        $s = $conn->prepare($sql);
        $s->bind_param('i' . str_repeat('s', count($wsArgs)), $reapAge, ...$wsArgs);
        $s->execute();
        [$nr, $nb] = $s->get_result()->fetch_row();
        printf("%sWould reap %d stale quota reservation(s) older than %d s (%s).\n", $tag, $nr, $reapAge, dms_bytes((int) $nb));
    } else {
        $nr = dms_quota_reap($conn, $reapAge, $onlyWs);
        if ($nr > 0) dms_audit('quota_reap', 'workspace', $onlyWs, $onlyWs, 'success', "$nr stale reservation(s) older than {$reapAge}s removed", null);
        printf("Reaped %d stale quota reservation(s) older than %d s.\n", $nr, $reapAge);
    }
} catch (Throwable $e) {
    $errors++;
    fwrite(STDERR, 'quota reap: ' . $e->getMessage() . "\n");
}

/* ── 4. optional: recompute the quota counters from the rows ── */
if ($reconcile) {
    $wsList = $onlyWs !== null ? [$onlyWs] : array_column($conn->query('SELECT id FROM dms_workspaces ORDER BY id')->fetch_all(), 0);
    $diffs = 0;
    foreach ($wsList as $wsId) {
        try {
            $r = dms_quota_reconcile($conn, $wsId, $apply);
            if ($r === null) { fwrite(STDERR, "workspace $wsId not found\n"); $errors++; continue; }
            if ($r['used_before'] === $r['used_after'] && $r['reserved_before'] === $r['reserved_after']) continue;
            $diffs++;
            printf("%sworkspace %s: used %d -> %d, reserved %d -> %d%s\n", $tag, $wsId, $r['used_before'], $r['used_after'],
                   $r['reserved_before'], $r['reserved_after'], $apply ? ' (applied)' : ' (not applied; add --apply)');
            if ($apply) dms_audit('quota_reconcile', 'workspace', $wsId, $wsId, 'success',
                                  "used {$r['used_before']} -> {$r['used_after']}, reserved {$r['reserved_before']} -> {$r['reserved_after']}", null);
        } catch (Throwable $e) {
            $errors++;
            fwrite(STDERR, "reconcile $wsId: " . $e->getMessage() . "\n");
        }
    }
    printf("%sReconcile: %d workspace(s) checked, %d with differences.\n", $tag, count($wsList), $diffs);
}

// per-person rate-limit counters (sql/029) older than a day
if (!$dry && function_exists('dms_rate_prune')) dms_rate_prune();
// disk left behind (dms/cli/health.php reports it): expired uploads, part files whose upload row is gone (a crash
// between the two), and OCR scratch folders of text index workers that were killed; each a day old at least
if (!$dry) {
    $reaped = 0;
    do { $n = dms_upload_reap($conn, 500); $reaped += $n; } while ($n === 500);
    $updir = rtrim($DMS_CFG['storage_dir'], '/') . '/uploads';
    $live = array_flip(array_column($conn->query('SELECT id FROM dms_upload_sessions')->fetch_all(), 0));
    $orph = 0;
    foreach (glob("$updir/*.part") ?: [] as $p) {
        if (!isset($live[basename($p, '.part')]) && filemtime($p) < time() - 86400 && @unlink($p)) $orph++;
    }
    $scratch = 0;
    foreach (array_merge(glob(sys_get_temp_dir() . '/dms-ocr-*', GLOB_ONLYDIR) ?: [], glob(rtrim($DMS_CFG['storage_dir'], '/') . '/tmp/txt-*') ?: []) as $p) {
        if (filemtime($p) >= time() - 86400) continue;
        if (is_dir($p)) { foreach (glob("$p/*") ?: [] as $f) @unlink($f); if (@rmdir($p)) $scratch++; }
        elseif (@unlink($p)) $scratch++;
    }
    if ($reaped || $orph || $scratch) echo "Removed $reaped expired upload(s), $orph orphan part file(s), $scratch OCR scratch item(s).\n";
}
$conn->query("SELECT RELEASE_LOCK('dms_cli_purge')");
if ($errors) { fwrite(STDERR, "$errors object(s) failed.\n"); exit(1); }
exit(0);

<?php
/* Search inside documents: fills dms_doc_text. Run from cron every 10 minutes, never from the web.

     php dms/cli/textindex.php [--limit=N] [--workspace=UUID] [--rebuild] [--quiet]

   Takes live, available PUBLIC and INTERNAL documents whose current version has no text yet, decrypts each into a
   private temporary file (storage tmp folder, 0600, removed straight after), extracts the text (dms/lib/textract.php:
   pdftotext, OCR for scans and images, Office XML) and stores it. Confidential and Restricted documents are never
   indexed, and any text left from before a classification was raised is removed. Files that give no text are
   remembered per version and not tried again. --rebuild forgets all that and indexes everything again.
   Several runs may work at once, up to DMS_TEXT_WORKERS (config text_workers): each takes a free worker slot, and
   each file is claimed with its own lock, so two runs never read the same file. Start more than one from cron to
   get through a large backlog (a scanned archive) faster, or run them on a separate OCR machine that shares the
   database and the storage. Newest files are read first, so a fresh MDCC does not wait behind an old archive.
   Exit code: 0 = ok, 1 = some files failed, 2 = could not run. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/textindex';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $ROOT = dirname(__DIR__, 2);
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit', 'storage', 'textract'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";
    $opts = getopt('', ['limit:', 'workspace:', 'rebuild', 'quiet']);
    $limit = max(1, min(100000, (int) ($opts['limit'] ?? 500)));
    $ws = (string) ($opts['workspace'] ?? '');
    if ($ws !== '' && !dms_is_uuid($ws)) { fwrite(STDERR, "--workspace must be a workspace id\n"); exit(2); }
    $quiet = isset($opts['quiet']);
    // a free worker slot, or nothing to do: as many runs as text_workers may read files at the same time
    $slots = max(1, min(32, (int) ($DMS_CFG['text_workers'] ?? 1)));
    $slot = 0;
    for ($i = 1; $i <= $slots && !$slot; $i++) {
        if ((int) $conn->query("SELECT GET_LOCK('dms_textindex_$i', 0)")->fetch_row()[0] === 1) $slot = $i;
    }
    if (!$slot) { if (!$quiet) echo "All $slots text index workers are busy.\n"; exit(0); }
    if (isset($opts['rebuild']) && $slots > 1) {
        // forgetting all text while another worker writes would leave a mix: --rebuild needs every slot
        for ($i = 1; $i <= $slots; $i++) {
            if ($i !== $slot && (int) $conn->query("SELECT GET_LOCK('dms_textindex_$i', 0)")->fetch_row()[0] !== 1) { fwrite(STDERR, "--rebuild needs the other text index workers to stop first.\n"); exit(2); }
        }
    }

    // 1. text that must not be there any more (classification raised, deleted, scanning again)
    $gone = $conn->query("DELETE t FROM dms_doc_text t JOIN dms_documents d ON d.id = t.document_id
                          WHERE d.classification NOT IN ('public','internal') OR d.deleted_at IS NOT NULL OR d.status <> 'available'");
    $removed = $conn->affected_rows;
    if (isset($opts['rebuild'])) { $conn->query('DELETE FROM dms_doc_text'); $conn->query('DELETE FROM dms_doc_text_skip'); }

    // 2. what needs text
    $sql = "SELECT v.*, d.id AS doc_id, d.name AS doc_name FROM dms_documents d JOIN dms_versions v ON v.id = d.current_version_id
            LEFT JOIN dms_doc_text t ON t.document_id = d.id LEFT JOIN dms_doc_text_skip s ON s.version_id = d.current_version_id
            WHERE d.deleted_at IS NULL AND d.status = 'available' AND d.classification IN ('public','internal')
              AND v.scan_status IN ('clean','not_scanned') AND (t.document_id IS NULL OR t.version_id <> d.current_version_id) AND s.version_id IS NULL"
         . ($ws !== '' ? ' AND d.workspace_id = ?' : '') . " ORDER BY d.updated_at DESC LIMIT $limit";
    $st = $conn->prepare($sql);
    if ($ws !== '') $st->bind_param('s', $ws);
    $st->execute();
    $todo = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    // progress rows need sql/027; a stopped run may have left some behind
    $progressOn = (int) $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_ocr_progress'")->fetch_row()[0] === 1;
    // rows of stopped runs only: the other workers' rows are still being updated
    if ($progressOn) $conn->query('DELETE FROM dms_ocr_progress WHERE updated_at < NOW() - INTERVAL 15 MINUTE');
    $tmpDir = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
    if (!is_dir($tmpDir)) mkdir($tmpDir, 0700, true);
    $done = 0; $empty = 0; $failed = 0;
    foreach ($todo as $row) {
        $docId = $row['doc_id'];
        $verId = $row['id'];   // the current version
        // claim the file: another worker may be reading it, or may have finished it since this list was made
        $claim = 'dms_ti_' . $verId;
        if ((int) $conn->query("SELECT GET_LOCK('" . $conn->real_escape_string($claim) . "', 0)")->fetch_row()[0] !== 1) continue;
        $st = $conn->prepare('SELECT (SELECT COUNT(*) FROM dms_doc_text WHERE document_id = ? AND version_id = ?) + (SELECT COUNT(*) FROM dms_doc_text_skip WHERE version_id = ?)');
        $st->bind_param('sss', $docId, $verId, $verId);
        $st->execute();
        if ((int) $st->get_result()->fetch_row()[0] > 0) { $conn->query("DO RELEASE_LOCK('" . $conn->real_escape_string($claim) . "')"); continue; }
        $tmp = $tmpDir . '/txt-' . bin2hex(random_bytes(8)) . '.' . preg_replace('/[^a-z0-9]/', '', strtolower((string) $row['ext']));
        try {
            $fh = fopen($tmp, 'xb');
            chmod($tmp, 0600);
            dms_stream_file($row, static function (string $c) use ($fh) { fwrite($fh, $c); });
            fclose($fh);
            // progress for the file's details ("Reading scanned pages: 37 of 120"); removed when this file is done
            $prog = $progressOn ? static function (int $done, int $total) use ($conn, $verId, $docId): void {
                $st = $conn->prepare('INSERT INTO dms_ocr_progress (version_id, document_id, pages_done, pages_total) VALUES (?,?,?,?)
                                      ON DUPLICATE KEY UPDATE pages_done = VALUES(pages_done), pages_total = VALUES(pages_total), updated_at = CURRENT_TIMESTAMP');
                $st->bind_param('ssii', $verId, $docId, $done, $total);
                $st->execute();
            } : null;
            if ($prog) $prog(0, 0);
            [$text, $method] = dms_extract_text($tmp, (string) $row['ext'], DMS_INDEX_TEXT_MAX, $prog);
            if (mb_strlen($text) < 3) {
                $st = $conn->prepare('INSERT IGNORE INTO dms_doc_text_skip (version_id, reason) VALUES (?, ?)');
                $why = $method === 'none' ? 'file type has no text' : 'no text found';
                $st->bind_param('ss', $verId, $why);
                $st->execute();
                $empty++;
                continue;
            }
            // the document may have changed while we read it: store only if it is still this version and still allowed
            $st = $conn->prepare("INSERT INTO dms_doc_text (document_id, workspace_id, version_id, body, method)
                                  SELECT id, workspace_id, current_version_id, ?, ? FROM dms_documents
                                  WHERE id = ? AND current_version_id = ? AND classification IN ('public','internal') AND deleted_at IS NULL
                                  ON DUPLICATE KEY UPDATE version_id = VALUES(version_id), body = VALUES(body), method = VALUES(method), extracted_at = CURRENT_TIMESTAMP");
            $st->bind_param('ssss', $text, $method, $docId, $verId);
            $st->execute();
            $done++;
            if (!$quiet) echo "indexed  {$row['doc_name']} ($method, " . mb_strlen($text) . " characters)\n";
        } catch (Throwable $e) {
            $failed++;
            fwrite(STDERR, "failed   {$row['doc_name']}: " . $e->getMessage() . "\n");
            $st = $conn->prepare('INSERT IGNORE INTO dms_doc_text_skip (version_id, reason) VALUES (?, ?)');
            $why = 'error: ' . mb_substr($e->getMessage(), 0, 180);
            $st->bind_param('ss', $verId, $why);
            $st->execute();
        } finally {
            if (isset($fh) && is_resource($fh)) fclose($fh);
            @unlink($tmp);
            if ($progressOn) { $st = $conn->prepare('DELETE FROM dms_ocr_progress WHERE version_id = ?'); $st->bind_param('s', $verId); $st->execute(); }
            $conn->query("DO RELEASE_LOCK('" . $conn->real_escape_string($claim) . "')");
        }
    }
    if (!$quiet || $failed) echo "Text index: $done indexed, $empty without text, $failed failed, $removed removed.\n";
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Text index could not run: ' . $e->getMessage() . "\n");
    exit(2);
}

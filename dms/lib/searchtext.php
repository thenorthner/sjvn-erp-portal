<?php
if (!defined('DMS')) { http_response_code(404); exit; }
/*
 * Whether a document's words can be searched yet (docs/dms-design.md 6.4a), for its details panel:
 *   not_indexed  Confidential or Restricted: never put in plain text (dms/cli/textindex.php), by design
 *   unsupported  a file type with no text to read (a drawing, for example)
 *   waiting      not read yet: the text index runs every 10 minutes
 *   reading      being read now; for a scanned PDF with the pages read so far and the pages to read
 *   ready        searchable; 'ocr' when some of its words came from OCR, 'partial' when OCR ran out of time
 *   no_text      read, but nothing to search was found
 *   failed       the file could not be read
 * Only the state and page counts: never the text itself.
 */
const DMS_TEXT_EXTS = ['pdf', 'png', 'jpg', 'jpeg', 'tif', 'tiff', 'docx', 'xlsx', 'pptx', 'txt', 'csv'];
const DMS_OCR_STALE_SECONDS = 900;   // a progress row not updated for this long belongs to a stopped run

function dms_search_text_state(array $d): array
{
    global $conn;
    if (!in_array($d['classification'], ['public', 'internal'], true)) return ['state' => 'not_indexed'];
    if (!in_array(strtolower(pathinfo((string) $d['name'], PATHINFO_EXTENSION)), DMS_TEXT_EXTS, true)) return ['state' => 'unsupported'];
    $ver = (string) $d['current_version_id'];
    $st = $conn->prepare('SELECT method FROM dms_doc_text WHERE document_id = ? AND version_id = ?');
    $st->bind_param('ss', $d['id'], $ver);
    $st->execute();
    $t = $st->get_result()->fetch_assoc();
    if ($t) return ['state' => 'ready', 'ocr' => str_contains((string) $t['method'], 'ocr'), 'partial' => str_ends_with((string) $t['method'], '-partial')];
    $st = $conn->prepare('SELECT reason FROM dms_doc_text_skip WHERE version_id = ?');
    $st->bind_param('s', $ver);
    $st->execute();
    $s = $st->get_result()->fetch_assoc();
    if ($s) return ['state' => str_starts_with((string) $s['reason'], 'error') ? 'failed' : 'no_text'];
    if ($d['status'] !== 'available') return ['state' => 'waiting'];
    if (dms_ocr_progress_available()) {
        $st = $conn->prepare('SELECT pages_done, pages_total FROM dms_ocr_progress WHERE version_id = ? AND updated_at > NOW() - INTERVAL ' . DMS_OCR_STALE_SECONDS . ' SECOND');
        $st->bind_param('s', $ver);
        $st->execute();
        $p = $st->get_result()->fetch_assoc();
        if ($p) return ['state' => 'reading', 'done' => (int) $p['pages_done'], 'total' => (int) $p['pages_total']];
    }
    return ['state' => 'waiting'];
}

/** True once sql/027_dms_ocr_progress.sql has been applied. */
function dms_ocr_progress_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (int) $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_ocr_progress'")->fetch_row()[0] === 1;
    return $ok;
}

/**
 * How many files wait for their searchable text (the text index's queue) and how many are being read right now,
 * for the Super Admin's overview and dms/cli/health.php. A count only: no names.
 * @return array{waiting:int, reading:int}
 */
function dms_text_backlog(): array
{
    global $conn;
    $waiting = (int) $conn->query("SELECT COUNT(*) FROM dms_documents d JOIN dms_versions v ON v.id = d.current_version_id
            LEFT JOIN dms_doc_text t ON t.document_id = d.id AND t.version_id = d.current_version_id
            LEFT JOIN dms_doc_text_skip s ON s.version_id = d.current_version_id
            WHERE d.deleted_at IS NULL AND d.status = 'available' AND d.classification IN ('public','internal')
              AND v.scan_status IN ('clean','not_scanned') AND t.document_id IS NULL AND s.version_id IS NULL
              AND LOWER(SUBSTRING_INDEX(d.name, '.', -1)) IN ('" . implode("','", DMS_TEXT_EXTS) . "')")->fetch_row()[0];
    $reading = dms_ocr_progress_available()
        ? (int) $conn->query('SELECT COUNT(*) FROM dms_ocr_progress WHERE updated_at > NOW() - INTERVAL ' . DMS_OCR_STALE_SECONDS . ' SECOND')->fetch_row()[0] : 0;
    return ['waiting' => $waiting, 'reading' => $reading];
}

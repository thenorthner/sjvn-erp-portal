<?php
/* Preview copies (renditions) of Office and text files: DOCX, XLSX, PPTX, TXT and CSV are converted to PDF with
   LibreOffice the first time someone previews a version, and the PDF is kept encrypted like the original
   (table dms_renditions, sql/017_dms_renditions.sql). The preview and the watermarked viewer then serve that PDF.

   How a conversion runs:
     - only for a version that passed the upload checks (no macros: .docm and friends are refused at upload; OOXML
       with external targets is refused too) and the antivirus scan (pending or infected versions never get here);
     - the original is decrypted into a private folder (storage tmp, 0700) with a fresh LibreOffice profile, so
       conversions never share state; the folder is wiped afterwards whatever happens;
     - LibreOffice runs headless, with no restore and no default document, under a time limit (convert_timeout_s);
       files above convert_max_bytes are not converted (download them instead);
     - one conversion per version at a time (GET_LOCK); others wait for it and reuse the result;
     - a failure is recorded and not retried for a day, so a broken file does not cost a conversion on every click.
   Without LibreOffice on the server nothing changes: these types simply have no preview, as before. */
if (!defined('DMS')) { http_response_code(404); exit; }
require_once __DIR__ . '/textract.php';   // dms_run, dms_tool

const DMS_RENDITION_TYPES = ['docx', 'xlsx', 'pptx', 'txt', 'csv'];
const DMS_RENDITION_RETRY_H = 24;

/** Path of the LibreOffice program, or null when it is not installed (or switched off with DMS_SOFFICE=none). */
function dms_soffice(): ?string
{
    global $DMS_CFG;
    static $found = false;
    if ($found !== false) return $found;
    $cfg = (string) ($DMS_CFG['soffice'] ?? '');
    if ($cfg === 'none') return $found = null;
    $cands = array_filter([$cfg, '/Applications/LibreOffice.app/Contents/MacOS/soffice', '/usr/bin/soffice', '/usr/bin/libreoffice',
                           '/usr/local/bin/soffice', '/opt/homebrew/bin/soffice', '/usr/lib/libreoffice/program/soffice',
                           '/opt/libreoffice/program/soffice']);
    foreach (glob('/opt/libreoffice*/program/soffice') ?: [] as $g) $cands[] = $g;
    foreach ($cands as $c) if (is_file($c) && is_executable($c)) return $found = $c;
    return $found = null;
}

function dms_renditions_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_renditions'")->fetch_row();
    return $ok && dms_soffice() !== null;
}

/** Does this extension get its preview through a PDF rendition? */
function dms_rendition_ext(string $ext): bool
{
    return in_array(strtolower($ext), DMS_RENDITION_TYPES, true) && dms_renditions_available();
}

/** Can a file with this extension be previewed at all (natively, or through a rendition)? */
function dms_previewable_ext(string $ext): bool
{
    global $DMS_CFG;
    $ext = strtolower($ext);
    return isset($DMS_CFG['previewable'][$ext]) || dms_rendition_ext($ext);
}

/**
 * The PDF rendition of a version, made now if there is none: an array shaped like a version row (storage_key,
 * wrapped_dek, sha256, size_bytes, pages) that dms_stream_file() can read. Null when it cannot be made; then
 * $why says why (too large, conversion failed, recently failed).
 */
function dms_rendition_for(array $v, string $ext, ?string &$why = null): ?array
{
    global $conn, $DMS_CFG;
    $why = null;
    if (!dms_rendition_ext($ext)) { $why = 'no converter'; return null; }
    $row = dms_rendition_row($v['id']);
    if ($row && $row['status'] === 'ready') return $row;
    if ($row && $row['status'] === 'failed' && strtotime($row['created_at'] . ' UTC') > time() - DMS_RENDITION_RETRY_H * 3600) { $why = 'failed earlier: ' . $row['error']; return null; }
    if ((int) $v['size_bytes'] > (int) ($DMS_CFG['convert_max_bytes'] ?? 50 << 20)) { $why = 'too large'; return null; }

    // one conversion per version at a time; whoever waits reuses the result
    $lock = 'dms_rend_' . $v['id'];
    $got = (int) ($conn->query("SELECT GET_LOCK('" . $conn->real_escape_string($lock) . "', 150)")->fetch_row()[0] ?? 0);
    try {
        if ($got !== 1) { $why = 'busy'; return null; }
        $row = dms_rendition_row($v['id']);
        if ($row && $row['status'] === 'ready') return $row;
        [$ok, $info] = dms_convert_to_pdf($v, strtolower($ext));
        $conn->query('SET @x = 1');   // the connection may have idled during a long conversion; touch it
        if ($ok) {
            [$key, $wrapped, $sha, $size, $pages] = $info;
            $st = $conn->prepare("REPLACE INTO dms_renditions (version_id, document_id, workspace_id, status, storage_key, wrapped_dek, sha256, size_bytes, pages, error)
                                  VALUES (?, ?, ?, 'ready', ?, ?, ?, ?, ?, NULL)");
            $st->bind_param('ssssssii', $v['id'], $v['document_id'], $v['workspace_id'], $key, $wrapped, $sha, $size, $pages);
            $st->execute();
            if ($row && $row['storage_key']) dms_delete_blob($row['storage_key']);
            return dms_rendition_row($v['id']);
        }
        $err = mb_substr((string) $info, 0, 200);
        $st = $conn->prepare("REPLACE INTO dms_renditions (version_id, document_id, workspace_id, status, error) VALUES (?, ?, ?, 'failed', ?)");
        $st->bind_param('ssss', $v['id'], $v['document_id'], $v['workspace_id'], $err);
        $st->execute();
        $why = $err;
        return null;
    } finally {
        if ($got === 1) $conn->query("DO RELEASE_LOCK('" . $conn->real_escape_string($lock) . "')");
    }
}

function dms_rendition_row(string $versionId): ?array
{
    global $conn;
    $st = $conn->prepare('SELECT * FROM dms_renditions WHERE version_id = ?');
    $st->bind_param('s', $versionId);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/**
 * Decrypts the version into a private folder, converts it, encrypts the PDF into the blob store.
 * Returns [true, [key, wrapped_dek, sha256, size, pages]] or [false, reason].
 */
function dms_convert_to_pdf(array $v, string $ext): array
{
    global $DMS_CFG;
    $so = dms_soffice();
    if (!$so) return [false, 'no converter'];
    $base = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
    if (!is_dir($base)) mkdir($base, 0700, true);
    $dir = $base . '/conv-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    mkdir("$dir/out", 0700);
    try {
        $in = "$dir/document.$ext";
        $fh = fopen($in, 'xb');
        chmod($in, 0600);
        try { dms_stream_file($v, static function (string $c) use ($fh) { fwrite($fh, $c); }); } finally { fclose($fh); }
        $filter = $ext === 'txt' ? 'pdf:writer_pdf_Export' : 'pdf';
        $cmd = [$so, '-env:UserInstallation=file://' . $dir . '/profile', '--headless', '--invisible', '--norestore', '--nologo',
                '--nodefault', '--nolockcheck', '--nofirststartwizard', '--convert-to', $filter, '--outdir', "$dir/out", $in];
        dms_run($cmd, (int) ($DMS_CFG['convert_timeout_s'] ?? 120));
        $pdf = "$dir/out/document.pdf";
        if (!is_file($pdf) || filesize($pdf) < 100 || file_get_contents($pdf, false, null, 0, 5) !== '%PDF-') return [false, 'conversion failed'];
        $pages = null;
        if ($pi = dms_tool('pdfinfo')) {
            $info = (string) dms_run([$pi, $pdf], 20);
            if (preg_match('/^Pages:\s+(\d+)/m', $info, $m)) $pages = (int) $m[1];
        }
        [$key, $wrapped, $sha, $size] = dms_store_file($pdf);
        return [true, [$key, $wrapped, $sha, (int) $size, $pages]];
    } catch (Throwable $e) {
        error_log('[dms] rendition ' . $v['id'] . ': ' . $e->getMessage());
        return [false, 'conversion error'];
    } finally {
        dms_rm_tree($dir);
    }
}

/** Removes a temporary folder the converter used (its own files only). */
function dms_rm_tree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname()); else @unlink($f->getPathname()); }
    @rmdir($dir);
}

/** Storage keys of every rendition of a document (for the purge, which shreds them with the versions). */
function dms_rendition_keys(mysqli $conn, string $docId): array
{
    if (!$conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_renditions'")->fetch_row()) return [];
    $st = $conn->prepare('SELECT storage_key FROM dms_renditions WHERE document_id = ? AND storage_key IS NOT NULL');
    $st->bind_param('s', $docId);
    $st->execute();
    return array_column($st->get_result()->fetch_all(), 0);
}

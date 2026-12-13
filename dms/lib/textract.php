<?php
/* Plain text out of a document, for search. CLI only (dms/cli/textindex.php): OCR can take minutes.
   PDF: pdftotext, page by page; every page with almost no text (a scanned page) is OCRed (pdftoppm + tesseract),
   all pages of the file up to DMS_PDF_MAX_PAGES, so a scanned file and a typed letter with scanned annexures are
   both searchable to the last page. Images: tesseract. DOCX/XLSX/PPTX: the XML text inside the zip. TXT/CSV: as is.
   Every external tool runs with a time limit and without a shell. Text is capped at DMS_INDEX_TEXT_MAX characters for search
   and DMS_TEXT_MAX for comparing versions. Hindi is not OCRed (English only, by decision). */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_TEXT_MAX = 200000;          // text for comparing versions (dms/lib/compare.php)
const DMS_INDEX_TEXT_MAX = 2000000;   // text kept for search per document: about 1,000 full pages
const DMS_PDF_MAX_PAGES = 2000;       // pages read from one PDF
const DMS_OCR_MIN_CHARS = 40;         // a page with less text than this is treated as scanned
const DMS_OCR_BATCH = 20;             // scanned pages rendered at a time (bounds the temporary disk use)
const DMS_OCR_BUDGET = 3600;          // seconds of OCR per document at most; the pages after that keep no text

/** Runs a command (array, no shell) with a time limit; returns stdout or null on failure/timeout. */
function dms_run(array $cmd, int $seconds = 120): ?string
{
    // run in the system temp folder, so a tool that writes a stray file never writes into the web root
    $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, sys_get_temp_dir());
    if (!is_resource($p)) return null;
    stream_set_blocking($pipes[1], false);
    $out = '';
    $end = microtime(true) + $seconds;
    while (true) {
        $chunk = fread($pipes[1], 65536);
        if ($chunk !== false && $chunk !== '') { $out .= $chunk; if (strlen($out) > 8 * DMS_INDEX_TEXT_MAX) break; continue; }
        $st = proc_get_status($p);
        if (!$st['running']) { $out .= (string) stream_get_contents($pipes[1]); break; }
        if (microtime(true) > $end) { proc_terminate($p, 9); fclose($pipes[1]); proc_close($p); return null; }
        usleep(20000);
    }
    fclose($pipes[1]);
    $code = proc_close($p);
    return $code === 0 || $out !== '' ? $out : null;
}

function dms_tool(string $name): ?string
{
    static $found = [];
    if (!array_key_exists($name, $found)) {
        $found[$name] = null;
        foreach (['/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/bin'] as $d) if (is_executable("$d/$name")) { $found[$name] = "$d/$name"; break; }
    }
    return $found[$name];
}

function dms_ocr_image(string $path): string
{
    $t = dms_tool('tesseract');
    if (!$t) return '';
    return (string) dms_run([$t, $path, 'stdout', '-l', 'eng', '--psm', '3'], 180);
}

/** Number of pages in a PDF, or null if it cannot be read. */
function dms_pdf_page_count(string $path): ?int
{
    $pi = dms_tool('pdfinfo');
    if (!$pi) return null;
    $info = (string) dms_run([$pi, $path], 60);
    return preg_match('/^Pages:\s+(\d+)/m', $info, $m) ? (int) $m[1] : null;
}

/**
 * Text of a PDF, page by page: the text layer where a page has one, OCR where it has (almost) none.
 * @return array{0:string,1:string} [text, method]: method is 'pdf' (no OCR), 'ocr' (every page with text came
 *         from OCR), 'pdf+ocr' (both), with '-partial' added when the OCR time budget ran out.
 */
function dms_pdf_text(string $path, int $max, ?callable $progress = null): array
{
    $pt = dms_tool('pdftotext');
    $layer = $pt ? (string) dms_run([$pt, '-q', '-enc', 'UTF-8', '-l', (string) DMS_PDF_MAX_PAGES, $path, '-'], 600) : '';
    $pages = explode("\f", $layer);   // pdftotext ends every page with a form feed
    if (count($pages) > 1 && trim((string) end($pages)) === '') array_pop($pages);
    $count = min(DMS_PDF_MAX_PAGES, max(count($pages), (int) dms_pdf_page_count($path)));
    $thin = static fn(string $t): bool => mb_strlen(trim((string) preg_replace('/\s+/u', ' ', $t))) < DMS_OCR_MIN_CHARS;

    $scanned = [];
    for ($n = 1; $n <= $count; $n++) if ($thin($pages[$n - 1] ?? '')) $scanned[] = $n;
    $pp = dms_tool('pdftoppm');
    $ocrPages = 0; $partial = false;
    if ($scanned && $pp && dms_tool('tesseract')) {
        $dir = sys_get_temp_dir() . '/dms-ocr-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $end = microtime(true) + DMS_OCR_BUDGET;
        $read = 0;
        if ($progress) $progress(0, count($scanned));
        try {
            // runs of consecutive scanned pages, at most DMS_OCR_BATCH pages each
            $runs = [];
            foreach ($scanned as $n) {
                $k = count($runs) - 1;
                if ($k >= 0 && $runs[$k][1] === $n - 1 && $n - $runs[$k][0] < DMS_OCR_BATCH) $runs[$k][1] = $n;
                else $runs[] = [$n, $n];
            }
            foreach ($runs as [$from, $to]) {
                if (microtime(true) > $end) { $partial = true; break; }
                dms_run([$pp, '-r', '200', '-gray', '-png', '-f', (string) $from, '-l', (string) $to, $path, "$dir/p"], 600);
                $imgs = glob("$dir/p*.png") ?: [];
                sort($imgs, SORT_NATURAL);
                foreach ($imgs as $img) {
                    $n = preg_match('/-(\d+)\.png$/', $img, $m) ? (int) $m[1] : 0;
                    if ($n >= $from && $n <= $to && microtime(true) <= $end) {
                        $o = dms_ocr_image($img);
                        if (mb_strlen(trim($o)) >= 3) { $pages[$n - 1] = $o; $ocrPages++; }   // even a short scanned page (a signature, a stamp) keeps its words
                        if ($progress) $progress(++$read, count($scanned));
                    } elseif (microtime(true) > $end) {
                        $partial = true;
                    }
                    @unlink($img);
                }
            }
        } finally {
            foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
    }
    $text = ''; $typed = 0; $len = 0;
    $wasScanned = array_flip($scanned);
    for ($n = 1; $n <= $count && $len <= $max; $n++) {
        $t = (string) ($pages[$n - 1] ?? '');
        if (!isset($wasScanned[$n]) && !$thin($t)) $typed++;
        $text .= ($n > 1 ? "\f" : '') . $t;   // a form feed between pages: search finds the page a word is on
        $len += mb_strlen($t) + 1;
    }
    $method = $ocrPages === 0 ? 'pdf' : ($typed === 0 ? 'ocr' : 'pdf+ocr');
    return [$text, $partial ? "$method-partial" : $method];
}

/** @return array{0:string,1:string} [text, method] — text may be '' (nothing found).
 *  $max: characters kept (DMS_TEXT_MAX by default; the search index passes DMS_INDEX_TEXT_MAX).
 *  $progress: called as (scanned pages read, scanned pages in all) while a PDF's scanned pages are OCRed. */
function dms_extract_text(string $path, string $ext, int $max = DMS_TEXT_MAX, ?callable $progress = null): array
{
    $ext = strtolower($ext);
    $text = '';
    $method = $ext;
    if ($ext === 'pdf') {
        [$text, $method] = dms_pdf_text($path, $max, $progress);
    } elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'tif', 'tiff'], true)) {
        $text = dms_ocr_image($path);
        $method = 'ocr';
    } elseif (in_array($ext, ['docx', 'xlsx', 'pptx'], true)) {
        $z = new ZipArchive();
        if ($z->open($path, ZipArchive::RDONLY) === true) {
            $parts = [];
            for ($i = 0; $i < $z->numFiles && $i < 2000; $i++) {
                $n = (string) $z->getNameIndex($i);
                $st = $z->statIndex($i);
                if (($st['size'] ?? 0) > 50 * 1024 * 1024) continue;   // zip bomb guard
                if ($ext === 'docx' && preg_match('#^word/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$#', $n)) $parts[] = $n;
                if ($ext === 'xlsx' && preg_match('#^xl/(sharedStrings|worksheets/sheet\d+)\.xml$#', $n)) $parts[] = $n;
                if ($ext === 'pptx' && preg_match('#^ppt/(slides/slide\d+|notesSlides/notesSlide\d+)\.xml$#', $n)) $parts[] = $n;
            }
            foreach ($parts as $n) {
                $xml = (string) $z->getFromName($n, 20 * 1024 * 1024);
                $xml = preg_replace('#</(w:p|a:p|si|row)>#', "\n", $xml);
                $xml = preg_replace('#<(w:tab|w:br)[^>]*/>#', ' ', $xml);
                $text .= html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8') . "\n";
                if (strlen($text) > 4 * $max) break;
            }
            $z->close();
        }
    } elseif (in_array($ext, ['txt', 'csv'], true)) {
        $text = (string) file_get_contents($path, false, null, 0, 4 * $max);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    } else {
        return ['', 'none'];
    }
    if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    $text = preg_replace('/[^\P{C}\n\t\f]+/u', ' ', $text);       // control characters out (form feeds mark pages)
    $text = trim(preg_replace('/[ \t]+/u', ' ', preg_replace('/\n{3,}/u', "\n\n", (string) $text)));
    return [mb_substr($text, 0, $max), $method];
}

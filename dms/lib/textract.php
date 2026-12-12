<?php
/* Plain text out of a document, for search. CLI only (dms/cli/textindex.php): OCR can take minutes.
   PDF: pdftotext; a PDF with almost no text is treated as scanned and its first pages are OCRed (pdftoppm +
   tesseract). Images: tesseract. DOCX/XLSX/PPTX: the XML text inside the zip. TXT/CSV: as is.
   Every external tool runs with a time limit and without a shell. Text is capped at DMS_TEXT_MAX characters. */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_TEXT_MAX = 200000;
const DMS_OCR_PAGES = 10;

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
        if ($chunk !== false && $chunk !== '') { $out .= $chunk; if (strlen($out) > 8 * DMS_TEXT_MAX) break; continue; }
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

/** @return array{0:string,1:string} [text, method] — text may be '' (nothing found). */
function dms_extract_text(string $path, string $ext): array
{
    $ext = strtolower($ext);
    $text = '';
    $method = $ext;
    if ($ext === 'pdf') {
        if ($pt = dms_tool('pdftotext')) $text = (string) dms_run([$pt, '-q', '-enc', 'UTF-8', '-l', '500', $path, '-'], 120);
        if (mb_strlen(trim(preg_replace('/\s+/u', ' ', $text))) < 40 && ($pp = dms_tool('pdftoppm')) && dms_tool('tesseract')) {
            // scanned PDF: render the first pages and OCR them
            $dir = sys_get_temp_dir() . '/dms-ocr-' . bin2hex(random_bytes(6));
            mkdir($dir, 0700);
            try {
                dms_run([$pp, '-r', '200', '-gray', '-png', '-l', (string) DMS_OCR_PAGES, $path, "$dir/p"], 300);
                $pages = glob("$dir/p*.png") ?: [];
                sort($pages, SORT_NATURAL);
                $ocr = '';
                foreach ($pages as $img) $ocr .= dms_ocr_image($img) . "\n";
                if (trim($ocr) !== '') { $text = $ocr; $method = 'ocr'; }
            } finally {
                foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
                @rmdir($dir);
            }
        }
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
                if (strlen($text) > 4 * DMS_TEXT_MAX) break;
            }
            $z->close();
        }
    } elseif (in_array($ext, ['txt', 'csv'], true)) {
        $text = (string) file_get_contents($path, false, null, 0, 4 * DMS_TEXT_MAX);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    } else {
        return ['', 'none'];
    }
    if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    $text = preg_replace('/[^\P{C}\n\t]+/u', ' ', $text);          // control characters out
    $text = trim(preg_replace('/[ \t]+/u', ' ', preg_replace('/\n{3,}/u', "\n\n", (string) $text)));
    return [mb_substr($text, 0, DMS_TEXT_MAX), $method];
}

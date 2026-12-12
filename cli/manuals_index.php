<?php
/* Search inside the user manuals: fills manual_files and manual_pages (sql/013_manual_text.sql) with the text of every
   page of every manual in partials/manuals_data.php. Run from cron, never from the web:

     php cli/manuals_index.php [--rebuild] [--only=TEXT] [--quiet]

   A manual is read again only when its file changed (size or modification time), so a nightly run is quick.
   Text comes from pdftotext; a manual with almost no text is a scan, and its pages are read with OCR
   (pdftoppm + tesseract, English). Files no longer in the library are removed from the index.
   --rebuild reads every manual again. --only=TEXT indexes only files whose path contains TEXT.
   Every external tool runs without a shell and with a time limit, in the system temp folder. A lock stops two runs
   from overlapping. Exit code: 0 = ok, 1 = some files failed, 2 = could not run. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const MI_OCR_MAX_PAGES = 150;   // a scan longer than this is read up to here
const MI_PAGE_MAX = 60000;      // characters kept per page

$root = dirname(__DIR__);
$opt = getopt('', ['rebuild', 'only:', 'quiet', 'help']);
if (isset($opt['help'])) { fwrite(STDOUT, "php cli/manuals_index.php [--rebuild] [--only=TEXT] [--quiet]\n"); exit(0); }
$quiet = isset($opt['quiet']);
$say = static function (string $s) use ($quiet) { if (!$quiet) fwrite(STDOUT, $s . "\n"); };

require $root . '/config/database.php';
require $root . '/partials/manuals_data.php';
require $root . '/partials/manuals_search.php';

$lock = fopen(sys_get_temp_dir() . '/sjvn_manuals_index.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { fwrite(STDERR, "Another run is still going.\n"); exit(2); }

try {
    $c = portal_db_connect();
    $c->set_charset('utf8mb4');
} catch (Throwable $e) { fwrite(STDERR, 'Database: ' . $e->getMessage() . "\n"); exit(2); }
if (!manuals_text_available($c)) { fwrite(STDERR, "Table manual_pages is missing: run sql/013_manual_text.sql first.\n"); exit(2); }

function mi_tool(string $name): ?string
{
    foreach (['/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/bin'] as $d) if (is_executable("$d/$name")) return "$d/$name";
    return null;
}

/** Runs $cmd (an array: no shell) with a time limit; stdout, or null on failure or timeout. */
function mi_run(array $cmd, int $seconds): ?string
{
    $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, sys_get_temp_dir());
    if (!is_resource($p)) return null;
    stream_set_blocking($pipes[1], false);
    $out = '';
    $end = microtime(true) + $seconds;
    while (true) {
        $chunk = fread($pipes[1], 65536);
        if ($chunk !== false && $chunk !== '') { $out .= $chunk; continue; }
        $st = proc_get_status($p);
        if (!$st['running']) { $out .= (string) stream_get_contents($pipes[1]); break; }
        if (microtime(true) > $end) { proc_terminate($p, 9); fclose($pipes[1]); proc_close($p); return null; }
        usleep(20000);
    }
    fclose($pipes[1]);
    return proc_close($p) === 0 || $out !== '' ? $out : null;
}

/** @return array{0: list<string>, 1: string}  raw text of each page (index 0 = page 1) and the method */
function mi_extract(string $abs): array
{
    $pt = mi_tool('pdftotext');
    if (!$pt) throw new RuntimeException('pdftotext is not installed (poppler-utils).');
    $txt = mi_run([$pt, '-q', '-enc', 'UTF-8', '-layout', $abs, '-'], 180);
    if ($txt === null) throw new RuntimeException('pdftotext failed or timed out');
    $pages = explode("\f", $txt);
    if (end($pages) !== false && trim((string) end($pages)) === '') array_pop($pages);   // the form feed after the last page
    $chars = mb_strlen(manuals_text_clean($txt));
    if ($pages && $chars >= 30 * count($pages)) return [$pages, 'text'];

    /* a scan: render each page and read it */
    $pp = mi_tool('pdftoppm'); $ts = mi_tool('tesseract');
    if (!$pp || !$ts) return [$pages, $chars ? 'text' : 'none'];
    $info = mi_run([mi_tool('pdfinfo') ?? 'pdfinfo', $abs], 30);
    $n = $info && preg_match('/^Pages:\s+(\d+)/m', $info, $m) ? (int) $m[1] : count($pages);
    $n = min($n, MI_OCR_MAX_PAGES);
    $dir = sys_get_temp_dir() . '/sjvn-ocr-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $out = [];
    try {
        for ($i = 1; $i <= $n; $i++) {
            $base = "$dir/p";
            if (mi_run([$pp, '-q', '-r', '200', '-gray', '-png', '-singlefile', '-f', (string) $i, '-l', (string) $i, $abs, $base], 120) === null && !is_file("$base.png")) { $out[] = ''; continue; }
            $out[] = is_file("$base.png") ? (string) mi_run([$ts, "$base.png", 'stdout', '-l', 'eng', '--psm', '3'], 180) : '';
            @unlink("$base.png");
        }
    } finally {
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);
    }
    return [$out, trim(implode('', $out)) === '' ? 'none' : 'ocr'];
}

/* the manual files the library opens here: unique paths, PDF only */
$paths = [];
foreach ($pdfs as $k => $p) {
    if ($p === '' || lib_is_url($p) || empty($fileOk[$k]) || lib_ext($p) !== 'pdf') continue;
    if (isset($opt['only']) && stripos($p, (string) $opt['only']) === false) continue;
    $paths[$p] = true;
}
$known = [];
foreach ($c->query('SELECT path, sig FROM manual_files')->fetch_all(MYSQLI_ASSOC) as $r) $known[$r['path']] = $r['sig'];

$done = $skipped = $failed = $empty = 0;
$t0 = microtime(true);
foreach (array_keys($paths) as $p) {
    $abs = $root . '/' . $p;
    $sig = filesize($abs) . '|' . filemtime($abs);
    if (!isset($opt['rebuild']) && ($known[$p] ?? null) === $sig) { $skipped++; continue; }
    $head = (string) @file_get_contents($abs, false, null, 0, 5);
    if (strncmp($head, '%PDF', 4) !== 0) { $say("skipped  $p (not a PDF file)"); $skipped++; continue; }
    $t = microtime(true);
    try {
        [$raw, $method] = mi_extract($abs);
        $rows = [];
        foreach ($raw as $i => $text) {
            $body = mb_substr(manuals_text_clean($text), 0, MI_PAGE_MAX);
            if ($body !== '') $rows[] = [$i + 1, manuals_is_toc($text) ? 1 : 0, $body];
        }
        $chars = array_sum(array_map(static fn($r) => mb_strlen($r[2]), $rows));
        if (!$rows) $method = 'none';
        $c->begin_transaction();
        $st = $c->prepare('INSERT INTO manual_files (path, sig, pages, method, chars) VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE sig = VALUES(sig), pages = VALUES(pages), method = VALUES(method), chars = VALUES(chars), indexed_at = CURRENT_TIMESTAMP');
        $np = count($raw);
        $st->bind_param('ssisi', $p, $sig, $np, $method, $chars);
        $st->execute();
        $st = $c->prepare('DELETE FROM manual_pages WHERE path = ?');
        $st->bind_param('s', $p);
        $st->execute();
        $st = $c->prepare('INSERT INTO manual_pages (path, page, is_toc, body) VALUES (?,?,?,?)');
        foreach ($rows as [$page, $toc, $body]) { $st->bind_param('siis', $p, $page, $toc, $body); $st->execute(); }
        $c->commit();
        $done++;
        if ($method === 'none') $empty++;
        $say(sprintf('indexed  %-45s %3d pages, %6d characters, %s, %.1fs', $p, $np, $chars, $method === 'ocr' ? 'OCR' : ($method === 'none' ? 'NO TEXT' : 'text'), microtime(true) - $t));
    } catch (Throwable $e) {
        try { $c->rollback(); } catch (Throwable $ignored) {}
        $failed++;
        fwrite(STDERR, "FAILED   $p: " . $e->getMessage() . "\n");
    }
}

/* files that left the library */
$removed = 0;
if (!isset($opt['only'])) {
    $st = $c->prepare('DELETE FROM manual_files WHERE path = ?');
    foreach (array_keys($known) as $p) { if (!isset($paths[$p])) { $st->bind_param('s', $p); $st->execute(); $removed++; } }
}

$say(sprintf('Manual index: %d indexed (%d without text), %d unchanged, %d failed, %d removed, %.1fs.', $done, $empty, $skipped, $failed, $removed, microtime(true) - $t0));
exit($failed ? 1 : 0);

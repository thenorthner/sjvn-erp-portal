<?php
/* Comparing two versions of a document (docs/dms-design.md 6.11).

   The text of each version is taken out the same way as for search (dms/lib/textract.php), but here, in the web
   request, and never stored: each version is decrypted and checked into a private temporary file (0600) that is
   removed straight after. No OCR here (it can take minutes): a scanned PDF or a picture has no text to compare,
   and the answer says so. The texts are compared line by line (Myers' diff, with a limit on how different they may
   be), and each changed line that has a partner is compared word by word.

   Who: someone who can open the content (PREVIEW or DOWNLOAD). For a Restricted file that means the Dept Admin
   only: the watermarked page viewer gives pictures of pages, never text. Each comparison counts against the
   download rate limit and is audited ('compare'). */

require_once __DIR__ . '/textract.php';   // dms_run, dms_tool, dms_extract_text

const DMS_COMPARE_EXT = ['pdf', 'docx', 'xlsx', 'pptx', 'txt', 'csv'];
const DMS_COMPARE_MAX_BYTES = 50 * 1024 * 1024;   // each version
const DMS_COMPARE_MAX_EDITS = 1000;               // lines added + removed (the search keeps about D² numbers)
const DMS_COMPARE_MAX_ROWS = 3000;                // rows sent to the browser
const DMS_COMPARE_CONTEXT = 3;                    // unchanged lines shown around each change

/** The text of a version, or null if it has none to compare (with the reason in $why). */
function dms_compare_text(array $v, string $ext, ?string &$why = null): ?string
{
    global $DMS_CFG;
    if ((int) $v['size_bytes'] > DMS_COMPARE_MAX_BYTES) { $why = 'too large'; return null; }
    $dir = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $tmp = $dir . '/cmp-' . bin2hex(random_bytes(8)) . '.' . $ext;
    $fh = fopen($tmp, 'xb');
    chmod($tmp, 0600);
    try {
        try { dms_stream_file($v, static function (string $c) use ($fh) { fwrite($fh, $c); }); } finally { fclose($fh); }
        if ($ext === 'pdf') {
            // the text layer only: no OCR in a web request
            $pt = dms_tool('pdftotext');
            if (!$pt) { $why = 'no tool'; return null; }
            $text = (string) dms_run([$pt, '-q', '-layout', '-enc', 'UTF-8', '-l', '500', $tmp, '-'], 60);
            $text = preg_replace('/[^\P{C}\n\t]+/u', ' ', mb_convert_encoding($text, 'UTF-8', 'UTF-8')) ?? '';
            $text = mb_substr($text, 0, DMS_TEXT_MAX);
        } else {
            [$text] = dms_extract_text($tmp, $ext);
        }
    } finally {
        @unlink($tmp);
    }
    if (mb_strlen(trim(preg_replace('/\s+/u', ' ', $text) ?? '')) < 10) { $why = 'no text'; return null; }
    return $text;
}

/** Lines to compare: spacing inside a line evened out, empty lines dropped (layout noise). */
function dms_compare_lines(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/u', $text) as $l) {
        $l = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l) ?? '');
        if ($l !== '') $out[] = $l;
    }
    return $out;
}

/**
 * Myers' diff of two lists. Returns [['=', i, j] | ['-', i, null] | ['+', null, j], ...] in order, or null if more
 * than $maxD insertions and deletions would be needed.
 */
function dms_myers(array $a, array $b, int $maxD): ?array
{
    $n = count($a); $m = count($b);
    // common start and end first: most versions differ in a few places
    $pre = 0;
    while ($pre < $n && $pre < $m && $a[$pre] === $b[$pre]) $pre++;
    $suf = 0;
    while ($suf < $n - $pre && $suf < $m - $pre && $a[$n - 1 - $suf] === $b[$m - 1 - $suf]) $suf++;
    $A = array_slice($a, $pre, $n - $pre - $suf);
    $B = array_slice($b, $pre, $m - $pre - $suf);
    $N = count($A); $M = count($B);
    $mid = [];
    if ($N === 0) { for ($j = 0; $j < $M; $j++) $mid[] = ['+', null, $j]; }
    elseif ($M === 0) { for ($i = 0; $i < $N; $i++) $mid[] = ['-', $i, null]; }
    else {
        if (abs($N - $M) > $maxD) return null;   // at least that many edits
        $max = min($N + $M, $maxD);
        $v = [1 => 0];
        $trace = [];
        $found = false;
        for ($d = 0; $d <= $max; $d++) {
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                $x = ($k === -$d || ($k !== $d && ($v[$k - 1] ?? -1) < ($v[$k + 1] ?? -1))) ? ($v[$k + 1] ?? 0) : ($v[$k - 1] ?? 0) + 1;
                $y = $x - $k;
                while ($x < $N && $y < $M && $A[$x] === $B[$y]) { $x++; $y++; }
                $v[$k] = $x;
                if ($x >= $N && $y >= $M) { $found = true; break 2; }
            }
        }
        if (!$found) return null;
        // walk back through the trace
        $x = $N; $y = $M;
        $rev = [];
        for ($d = count($trace) - 1; $d >= 0; $d--) {
            $vv = $trace[$d];
            $k = $x - $y;
            $prevK = ($k === -$d || ($k !== $d && ($vv[$k - 1] ?? -1) < ($vv[$k + 1] ?? -1))) ? $k + 1 : $k - 1;
            $prevX = $vv[$prevK] ?? 0;
            $prevY = $prevX - $prevK;
            while ($x > $prevX && $y > $prevY) { $rev[] = ['=', $x - 1, $y - 1]; $x--; $y--; }
            if ($d > 0) {
                if ($x === $prevX) $rev[] = ['+', null, $y - 1]; else $rev[] = ['-', $x - 1, null];
            }
            $x = $prevX; $y = $prevY;
        }
        $mid = array_reverse($rev);
    }
    $ops = [];
    for ($i = 0; $i < $pre; $i++) $ops[] = ['=', $i, $i];
    foreach ($mid as [$op, $i, $j]) $ops[] = [$op, $i === null ? null : $i + $pre, $j === null ? null : $j + $pre];
    for ($s = 0; $s < $suf; $s++) $ops[] = ['=', $n - $suf + $s, $m - $suf + $s];
    return $ops;
}

/** Word-level marks for a removed line and its added partner: [[text, changed?], ...] for each side, or null when
    the two lines share no word (then marking every word would only add noise). */
function dms_compare_words(string $old, string $new): ?array
{
    $a = preg_split('/(\s+)/u', $old, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    $b = preg_split('/(\s+)/u', $new, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    if (count($a) > 400 || count($b) > 400) return null;
    $ops = dms_myers($a, $b, 200);
    if ($ops === null) return null;
    $common = false;
    foreach ($ops as [$op, $i]) if ($op === '=' && trim($a[$i]) !== '') { $common = true; break; }
    if (!$common) return null;
    $l = []; $r = [];
    $push = static function (array &$side, string $t, bool $chg) {
        $last = count($side) - 1;
        if ($last >= 0 && $side[$last][1] === $chg) $side[$last][0] .= $t; else $side[] = [$t, $chg];
    };
    foreach ($ops as [$op, $i, $j]) {
        if ($op === '=') { $push($l, $a[$i], false); $push($r, $b[$j], false); }
        elseif ($op === '-') $push($l, $a[$i], true);
        else $push($r, $b[$j], true);
    }
    return [$l, $r];
}

/**
 * Compares two texts. Returns ['added' => n, 'removed' => n, 'same' => bool, 'rows' => [...], 'truncated' => bool]
 * or null when they are too different to show line by line. A row: ['t' => '=' | '-' | '+' | '…', 'a' => line no,
 * 'b' => line no, 'text' => string, 'words' => [[text, changed], ...] (changed lines with a partner only)].
 */
function dms_compare(string $old, string $new): ?array
{
    $a = dms_compare_lines($old);
    $b = dms_compare_lines($new);
    $ops = dms_myers($a, $b, DMS_COMPARE_MAX_EDITS);
    if ($ops === null) return null;
    $added = 0; $removed = 0;
    foreach ($ops as $o) { if ($o[0] === '+') $added++; elseif ($o[0] === '-') $removed++; }
    if (!$added && !$removed) return ['added' => 0, 'removed' => 0, 'same' => true, 'rows' => [], 'truncated' => false];

    // which unchanged lines to show: those within DMS_COMPARE_CONTEXT of a change
    $n = count($ops);
    $show = array_fill(0, $n, false);
    foreach ($ops as $k => $o) {
        if ($o[0] === '=') continue;
        for ($c = max(0, $k - DMS_COMPARE_CONTEXT); $c <= min($n - 1, $k + DMS_COMPARE_CONTEXT); $c++) $show[$c] = true;
    }
    $rows = [];
    $truncated = false;
    $k = 0;
    while ($k < $n) {
        if (!$show[$k]) {
            $skip = 0;
            while ($k < $n && !$show[$k]) { $skip++; $k++; }
            $rows[] = ['t' => '…', 'skip' => $skip];
            continue;
        }
        if ($ops[$k][0] === '=') {
            $rows[] = ['t' => '=', 'a' => $ops[$k][1] + 1, 'b' => $ops[$k][2] + 1, 'text' => $a[$ops[$k][1]]];
            $k++;
        } else {
            // a block of changes: removed lines, then added lines; pair them up for word marks
            $del = []; $add = [];
            while ($k < $n && $ops[$k][0] !== '=') { if ($ops[$k][0] === '-') $del[] = $ops[$k][1]; else $add[] = $ops[$k][2]; $k++; }
            $pairs = min(count($del), count($add));
            $wl = []; $wr = [];
            for ($p = 0; $p < $pairs; $p++) [$wl[$p], $wr[$p]] = dms_compare_words($a[$del[$p]], $b[$add[$p]]) ?? [null, null];
            foreach ($del as $p => $i) $rows[] = ['t' => '-', 'a' => $i + 1, 'text' => $a[$i]] + (isset($wl[$p]) ? ['words' => $wl[$p]] : []);
            foreach ($add as $p => $j) $rows[] = ['t' => '+', 'b' => $j + 1, 'text' => $b[$j]] + (isset($wr[$p]) ? ['words' => $wr[$p]] : []);
        }
        if (count($rows) > DMS_COMPARE_MAX_ROWS) { $truncated = true; break; }
    }
    return ['added' => $added, 'removed' => $removed, 'same' => false, 'rows' => array_slice($rows, 0, DMS_COMPARE_MAX_ROWS), 'truncated' => $truncated];
}

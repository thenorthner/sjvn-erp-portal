<?php
/* Search inside the SAP user manuals: shared by the indexer (cli/manuals_index.php), the manual library (pdf.php and
   its JSON endpoint manuals_search.php) and the portal search (search.php).

   The text lives in manual_pages (sql/013_manual_text.sql), one row per page, so a hit can open its manual at that
   page. Ranking, in order of weight: every word on one page (MariaDB full-text, word starts: "revers" finds
   "reversal"), the exact phrase on the page, then how many pages of the manual match. Contents pages (dot leaders)
   are ranked well below the page they point to. Words of one or two letters and T-codes with a hyphen ("F-90")
   are not in a full-text index, so those are found with a substring search, which is quick at this size. */

const MANUALS_STOP = ['a', 'about', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from', 'how', 'i', 'in', 'is', 'it',
                      'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with'];

/** One page of extracted text made fit to store and show: no dot leaders, no Word field errors, single spaces. */
function manuals_text_clean(string $raw): string
{
    $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $raw);
    $s = (string) preg_replace('/[\x{E000}-\x{F8FF}\x{FFFD}]/u', ' ', $s);   // Wingdings bullets and other private-use glyphs
    $s = (string) preg_replace('/(?:[.…·]\s?){4,}|_{4,}/u', ' ', $s);   // contents-page leaders, dots and ellipses mixed
    $s = str_ireplace(['Error! Bookmark not defined.', 'TCS and SJVN Confidential'], ' ', $s);   // field errors, page footers
    $s = (string) preg_replace('/\bPage \d{1,4} of \d{1,4}\b/i', ' ', $s);
    return trim((string) preg_replace('/\s+/u', ' ', $s));
}

/** A contents page: several lines that end in dot leaders and a page number. */
function manuals_is_toc(string $raw): bool
{
    return preg_match_all('/(?:[.…·]\s?){4,}\s*\d{1,3}\s*$/mu', $raw) >= 3;
}

/** The searched words, lower case, at most 8. */
function manuals_tokens(string $q): array
{
    $w = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_slice(array_values(array_unique($w)), 0, 8);
}

/** Full-text words: three letters or more and not a stop word. */
function manuals_ft_words(array $tokens): array
{
    return array_values(array_filter($tokens, static fn($t) => mb_strlen($t) >= 3 && !in_array($t, MANUALS_STOP, true)));
}

function manuals_text_available(mysqli $c): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool) $c->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'manual_pages' LIMIT 1")->fetch_row();
        } catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

/** About 220 characters of $body around the phrase, else around the longest searched word found in it. */
function manuals_snippet(string $body, string $phrase, array $tokens): string
{
    $pos = $phrase !== '' ? mb_stripos($body, $phrase) : false;
    if ($pos === false) {
        $byLen = $tokens;
        usort($byLen, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($byLen as $t) { $p = mb_stripos($body, $t); if ($p !== false) { $pos = $p; break; } }
    }
    $pos = $pos === false ? 0 : $pos;
    $start = max(0, $pos - 70);
    if ($start > 0) { $sp = mb_strpos($body, ' ', $start); if ($sp !== false && $sp < $pos) $start = $sp + 1; }
    $len = 220;
    $cut = mb_substr($body, $start, $len);
    if ($start + $len < mb_strlen($body)) { $sp = mb_strrpos($cut, ' '); if ($sp !== false && $sp > 150) $cut = mb_substr($cut, 0, $sp); }
    return ($start > 0 ? '… ' : '') . $cut . ($start + mb_strlen($cut) < mb_strlen($body) ? ' …' : '');
}

/**
 * Manuals whose text contains the query, best first.
 * @param array $libAll  the library entries (partials/manuals_data.php); a file shared by two entries is shown once
 * @param array $fileOk  which entries' files exist
 * @return list<array{doc: array, pages: list<array{page:int, snippet:string, toc:bool}>, more: int}>
 */
function manuals_text_search(mysqli $c, string $q, array $libAll, array $fileOk, int $limit = 20): array
{
    $q = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $q)), 0, 100);
    $tokens = manuals_tokens($q);
    if (mb_strlen($q) < 2 || !$tokens || !manuals_text_available($c)) return [];

    /* the library entry for each indexed file: the first entry that opens it here */
    $docByPath = [];
    foreach ($libAll as $d) {
        if ($d['path'] === '' || lib_is_url($d['path']) || empty($fileOk[$d['key']]) || lib_ext($d['path']) !== 'pdf') continue;
        $docByPath[$d['path']] ??= $d;
    }

    $phrase = mb_strtolower(implode(' ', $tokens));
    $ft = manuals_ft_words($tokens);
    $rows = [];
    try {
        if ($ft) {
            $all = implode(' ', array_map(static fn($w) => '+' . $w . '*', $ft));
            $st = $c->prepare('SELECT path, page, is_toc, body, MATCH(body) AGAINST (? IN BOOLEAN MODE) AS score FROM manual_pages
                               WHERE MATCH(body) AGAINST (? IN BOOLEAN MODE) ORDER BY score DESC LIMIT 400');
            $st->bind_param('ss', $all, $all);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            /* no page has every word: accept pages that miss one word, if more than one word was asked */
            if (!$rows && count($ft) > 1) {
                $any = implode(' ', array_map(static fn($w) => $w . '*', $ft));
                $st = $c->prepare('SELECT path, page, is_toc, body, MATCH(body) AGAINST (? IN BOOLEAN MODE) AS score FROM manual_pages
                                   WHERE MATCH(body) AGAINST (? IN BOOLEAN MODE) ORDER BY score DESC LIMIT 400');
                $st->bind_param('ss', $any, $any);
                $st->execute();
                $need = count($ft) - 1;
                foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                    $low = mb_strtolower($r['body']);
                    $n = 0;
                    foreach ($ft as $w) { if (preg_match('/(?<![\p{L}\p{M}\p{N}])' . preg_quote($w, '/') . '/u', $low)) $n++; }
                    if ($n >= $need) { $r['score'] = (float) $r['score'] * $n / count($ft); $rows[] = $r; }
                }
            }
        }
        /* short words and T-codes ("F-90", "FB 60"): the query as typed, as a substring */
        if (!$rows) {
            $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
            $st = $c->prepare('SELECT path, page, is_toc, body, 1 AS score FROM manual_pages WHERE LOWER(body) LIKE ? ORDER BY path, page LIMIT 400');
            $st->bind_param('s', $like);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $phrase = mb_strtolower($q);
        }
    } catch (Throwable $e) {
        error_log('[manuals search] ' . $e->getMessage());
        return [];
    }

    /* page scores, then one entry per manual */
    $byPath = [];
    foreach ($rows as $r) {
        if (!isset($docByPath[$r['path']])) continue;   // a file no library entry opens any more
        $s = (float) $r['score'];
        if (mb_stripos($r['body'], $phrase) !== false) $s = $s * 2 + 1;   // the words together, as typed
        if ($r['is_toc']) $s *= 0.35;
        $byPath[$r['path']][] = ['page' => (int) $r['page'], 'score' => $s, 'toc' => (bool) $r['is_toc'], 'body' => $r['body']];
    }
    $out = [];
    foreach ($byPath as $path => $pages) {
        usort($pages, static fn($a, $b) => ($b['score'] <=> $a['score']) ?: ($a['page'] <=> $b['page']));
        $real = array_values(array_filter($pages, static fn($p) => !$p['toc']));
        $show = $real ?: $pages;                       // a contents page only when nothing else matched
        $best = $show[0]['score'];
        $rank = $best * (1 + 0.12 * min(5, max(0, count($real) - 1)));   // a manual that covers it on many pages
        $top = array_slice($show, 0, 4);
        $out[] = [
            'doc'   => $docByPath[$path],
            'rank'  => $rank,
            'pages' => array_map(static fn($p) => ['page' => $p['page'], 'snippet' => manuals_snippet($p['body'], $phrase, $tokens), 'toc' => $p['toc']], $top),
            'more'  => max(0, count($show) - count($top)),
        ];
    }
    usort($out, static fn($a, $b) => $b['rank'] <=> $a['rank']);
    return array_slice(array_map(static function ($x) { unset($x['rank']); return $x; }, $out), 0, $limit);
}

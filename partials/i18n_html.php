<?php
/* Hindi for whole pages without rewriting them: an output filter that swaps each English sentence inside <main>
   (and the <title>) for its Hindi version from lang/hi_pages.php.

   How a page is cut up: inside <main>, block tags (p, h1-h6, li, td, div, section, ...) end a "unit"; text and
   inline tags (a, b, span, abbr, time, ...) between two block tags form one unit. A unit's key is its text with
   every inline tag reduced to its bare name (<a href=...> becomes <a>), every <svg> to {svg} and every number to #,
   whitespace collapsed. The Hindi entry keeps the same tags, {svg} marks and # signs in the same order; the
   original tags (with their attributes), icons and numbers are put back into it. A unit whose Hindi entry does
   not match in tags, icons or numbers is left in English, so a stale entry can never break the markup.

   Units that are only made of known words (weekdays, months, holiday names) are translated word by word from the
   'terms' list. aria-label, title, placeholder and alt values are translated from the 'attr' list.
   Whatever stays English (manual titles, host names, notices written in English) is marked lang="en" where that
   can be done safely (GIGW 5.2.39). Scripts, styles, textareas and <pre> are never touched. */

if (!defined('I18N_HTML_INLINE')) {
    define('I18N_HTML_INLINE', ['a', 'abbr', 'b', 'strong', 'em', 'span', 'time', 'small', 'br', 'mark', 'code', 'kbd',
                                'sup', 'sub', 'i', 'bdi', 'q', 'img', 'wbr', 'data', 's', 'u']);
    define('I18N_HTML_VOID', ['br', 'img', 'wbr']);
}

if (!function_exists('i18n_html_dict')) {

    function i18n_html_dict(): array
    {
        static $d = null;
        if ($d === null) {
            $f = dirname(__DIR__) . '/lang/hi_pages.php';
            $x = is_file($f) ? include $f : [];
            $d = ['text' => (array) ($x['text'] ?? []), 'attr' => (array) ($x['attr'] ?? []), 'terms' => (array) ($x['terms'] ?? []),
                  'patterns' => (array) ($x['patterns'] ?? [])];
            uksort($d['terms'], static fn($a, $b) => strlen($b) <=> strlen($a));   // longest term first
        }
        return $d;
    }

    function i18n_html_norm(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    function i18n_html_tagname(string $tag): string
    {
        return preg_match('~^</?\s*([a-zA-Z][a-zA-Z0-9-]*)~', $tag, $m) ? strtolower($m[1]) : '';
    }

    /** Translate the translatable attribute values of one tag. */
    function i18n_html_attrs(string $tag, array $attr): string
    {
        if (!preg_match('~\s(aria-label|title|placeholder|alt)\s*=~i', $tag)) {
            return $tag;
        }
        return (string) preg_replace_callback('~(\s(?:aria-label|title|placeholder|alt)\s*=\s*)(["\'])(.*?)\2~is',
            static function (array $m) use ($attr): string {
                $val = $m[3];
                $nums = [];
                $key = preg_replace_callback('/\d+/', static function ($n) use (&$nums) { $nums[] = $n[0]; return '#'; }, i18n_html_norm($val));
                if (!isset($attr[$key])) {
                    if (isset($GLOBALS['i18n_attr_missing']) && preg_match('/[A-Za-z]{2}/', $key)) $GLOBALS['i18n_attr_missing'][$key] = 1;
                    return $m[0];
                }
                $out = $attr[$key];
                if (substr_count($out, '#') !== count($nums)) {
                    return $m[0];
                }
                $i = 0;
                $out = (string) preg_replace_callback('/#/', static function () use (&$i, $nums) { return $nums[$i++]; }, $out);
                return $m[1] . $m[2] . str_replace($m[2], $m[2] === '"' ? '&quot;' : '&#39;', $out) . $m[2];
            }, $tag);
    }

    /** Word-by-word fallback for a unit's text: accepted only when nothing English is left afterwards. */
    function i18n_html_terms(string $key, array $terms): ?string
    {
        if (!$terms) {
            return null;
        }
        $parts = preg_split('/(<[^>]*>|\{svg\})/', $key, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $out = '';
        foreach ($parts as $p) {
            if ($p[0] === '<' || $p === '{svg}') { $out .= $p; continue; }
            foreach ($terms as $en => $hi) {
                $p = (string) preg_replace('/(?<![A-Za-z])' . preg_quote($en, '/') . '(?![A-Za-z])/', $hi, $p);
            }
            if (preg_match('/[A-Za-z]{2}/', $p)) {
                return null;
            }
            $out .= $p;
        }
        return $out;
    }

    /** A pattern entry ('/^Welcome, (.+)$/' => 'नमस्ते, $1') for units with names or search words in them;
        known words in the result are translated too. */
    function i18n_html_pattern(string $key, array $d): ?string
    {
        foreach ($d['patterns'] as $re => $to) {
            if (preg_match($re, $key)) {
                $out = (string) preg_replace($re, $to, $key);
                $parts = preg_split('/(<[^>]*>|\{svg\})/', $out, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
                foreach ($parts as &$p) {
                    if ($p[0] === '<' || $p === '{svg}') continue;
                    foreach ($d['terms'] as $en => $hi) {
                        $p = (string) preg_replace('/(?<![A-Za-z])' . preg_quote($en, '/') . '(?![A-Za-z])/', $hi, $p);
                    }
                }
                return implode('', $parts);
            }
        }
        return null;
    }

    /** Put the original tags, icons and numbers of a unit back into its Hindi text. Null when they do not match. */
    function i18n_html_fill(string $hi, array $openTags, array $svgs, array $nums, array $attr): ?string
    {
        $parts = preg_split('~(</?[a-zA-Z][a-zA-Z0-9-]*>|\{svg\}|#)~', $hi, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $o = $s = $n = 0;
        $out = '';
        foreach ($parts as $p) {
            if ($p === '#') {
                if (!isset($nums[$n])) return null;
                $out .= $nums[$n++];
            } elseif ($p === '{svg}') {
                if (!isset($svgs[$s])) return null;
                $out .= $svgs[$s++];
            } elseif ($p[0] === '<' && preg_match('~^<([a-zA-Z][a-zA-Z0-9-]*)>$~', $p, $m)) {
                if (!isset($openTags[$o]) || i18n_html_tagname($openTags[$o]) !== strtolower($m[1])) return null;
                $out .= i18n_html_attrs($openTags[$o++], $attr);
            } elseif ($p[0] === '<' && $p[1] === '/') {
                $out .= $p;
            } else {
                $out .= htmlspecialchars(html_entity_decode($p, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_NOQUOTES, 'UTF-8');
            }
        }
        return ($o === count($openTags) && $s === count($svgs) && $n === count($nums)) ? $out : null;
    }

    /** True when the inline tags of a unit open and close in order (so the unit can be wrapped in a span). */
    function i18n_html_balanced(array $tags): bool
    {
        $stack = [];
        foreach ($tags as $t) {
            $name = i18n_html_tagname($t);
            if (in_array($name, I18N_HTML_VOID, true) || substr($t, -2) === '/>') continue;
            if ($t[1] === '/') {
                if (array_pop($stack) !== $name) return false;
            } else {
                $stack[] = $name;
            }
        }
        return !$stack;
    }

    /** A unit's key, and the tags, icons and numbers that go back into its Hindi text. */
    function i18n_html_key(array $tokens, array $svgStore): array
    {
        $key = ''; $open = []; $all = []; $svgs = []; $nums = []; $plain = '';
        foreach ($tokens as $t) {
            if ($t === '') continue;
            if ($t[0] === "\x01") {
                $svgs[] = $svgStore[(int) trim($t, "\x01")];
                $key .= '{svg}';
            } elseif ($t[0] === '<') {
                $name = i18n_html_tagname($t);
                $all[] = $t;
                if ($t[1] === '/') {
                    $key .= '</' . $name . '>';
                } elseif ($t[1] !== '!') {
                    $open[] = $t;
                    $key .= '<' . $name . '>';
                }
            } else {
                $plain .= $t;
                $key .= preg_replace_callback('/\d+/', static function ($m) use (&$nums) { $nums[] = $m[0]; return '#'; }, $t);
            }
        }
        return [i18n_html_norm($key), $open, $all, $svgs, $nums, html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
    }

    /** The top-level pieces of a balanced unit: text tokens, icons, void tags and whole elements. */
    function i18n_html_segments(array $tokens): array
    {
        $segs = []; $depth = 0; $cur = [];
        foreach ($tokens as $t) {
            if ($t === '') continue;
            $isTag = $t[0] === '<';
            $name = $isTag ? i18n_html_tagname($t) : '';
            $void = $isTag && (in_array($name, I18N_HTML_VOID, true) || substr($t, -2) === '/>' || $t[1] === '!');
            if ($depth === 0) {
                if (!$isTag || $void) { $segs[] = [$t]; continue; }
                if ($t[1] === '/') { $segs[] = [$t]; continue; }   // stray close tag
                $cur = [$t]; $depth = 1; continue;
            }
            $cur[] = $t;
            if ($isTag && !$void) {
                $depth += ($t[1] === '/') ? -1 : 1;
                if ($depth === 0) { $segs[] = $cur; $cur = []; }
            }
        }
        if ($cur) $segs[] = $cur;
        return $segs;
    }

    /** Translate one unit (a list of raw tokens). $missing collects keys that have no Hindi entry.
        A whole sentence (text that runs between inline tags) is looked up as one key. A group of elements with
        no text of its own between them (a card: name, meta, action) is translated element by element. */
    function i18n_html_unit(array $tokens, array $svgStore, array $d, ?array &$missing, string $parentBlock): string
    {
        $raw = implode('', $tokens);
        $restore = static function (string $s) use ($svgStore, $d): string {
            if ($d['attr']) {
                $s = (string) preg_replace_callback('/<[^>]+>/', static fn($m) => i18n_html_attrs($m[0], $d['attr']), $s);
            }
            return (string) preg_replace_callback('/\x01(\d+)\x01/', static fn($m) => $svgStore[(int) $m[1]], $s);
        };
        [$key, $openTags, $allTags, $svgs, $nums, $plain] = i18n_html_key($tokens, $svgStore);
        if (!preg_match('/[A-Za-z]{2}/', $plain)) {
            return $restore($raw);   // nothing to translate in the text; its tags' attributes still are
        }
        $lead = preg_match('/^\s/', $raw) ? ' ' : '';
        $trail = preg_match('/\s$/', $raw) ? ' ' : '';
        $hi = $d['text'][$key] ?? i18n_html_terms($key, $d['terms']) ?? i18n_html_pattern($key, $d);
        if ($hi !== null) {
            $filled = i18n_html_fill($hi, $openTags, $svgs, $nums, $d['attr']);
            if ($filled !== null) {
                return $lead . $filled . $trail;
            }
        }
        $balanced = i18n_html_balanced($allTags);
        if ($allTags && $balanced) {
            $segs = i18n_html_segments($tokens);
            $sentence = false;
            foreach ($segs as $sg) {
                if (count($sg) === 1 && $sg[0][0] !== '<' && $sg[0][0] !== "\x01" && preg_match('/[A-Za-z]{2}/', $sg[0])) {
                    $sentence = true;
                    break;
                }
            }
            if (!$sentence) {   // a card: translate each element on its own
                $out = '';
                foreach ($segs as $sg) {
                    if (count($sg) === 1) {
                        $out .= ($sg[0][0] === '<' || $sg[0][0] === "\x01") ? $restore($sg[0]) : $sg[0];
                        continue;
                    }
                    $name = i18n_html_tagname($sg[0]);
                    $out .= i18n_html_attrs($sg[0], $d['attr'])
                          . i18n_html_unit(array_slice($sg, 1, -1), $svgStore, $d, $missing, $name)
                          . end($sg);
                }
                return $out;
            }
        }
        if ($missing !== null) {
            $missing[] = $key;
        }
        // stays English: say so to screen readers and translators where a wrapper cannot break the markup
        $out = $restore($raw);
        if (!in_array($parentBlock, ['option', 'select', 'title', 'textarea', 'head', 'svg'], true)
            && !preg_match('/[\x{0900}-\x{097F}]/u', $plain) && $balanced) {
            return $lead . '<span lang="en">' . trim($out) . '</span>' . $trail;
        }
        return $out;
    }

    /** Translate the inside of <main>. */
    function i18n_html_main(string $html, array $d, ?array &$missing = null): string
    {
        $opaque = [];
        $html = (string) preg_replace_callback('~<(script|style|textarea|pre)\b.*?</\1\s*>~is', static function ($m) use (&$opaque) {
            $opaque[] = $m[0];
            return "\x00" . (count($opaque) - 1) . "\x00";
        }, $html);
        $svgStore = [];
        $html = (string) preg_replace_callback('~<svg\b.*?</svg\s*>~is', static function ($m) use (&$svgStore) {
            $svgStore[] = $m[0];
            return "\x01" . (count($svgStore) - 1) . "\x01";
        }, $html);
        $tokens = preg_split('~(<[^>]*>|\x00\d+\x00|\x01\d+\x01)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        $run = [];
        $parent = 'main';
        $flush = static function () use (&$run, &$out, $svgStore, $d, &$missing, &$parent) {
            if ($run) {
                $out .= i18n_html_unit($run, $svgStore, $d, $missing, $parent);
                $run = [];
            }
        };
        foreach ($tokens as $t) {
            if ($t === '') continue;
            if ($t[0] === "\x00") {
                $flush();
                $out .= $opaque[(int) trim($t, "\x00")];
            } elseif ($t[0] === "\x01") {
                $run[] = $t;
            } elseif ($t[0] === '<') {
                $name = i18n_html_tagname($t);
                if ($name !== '' && in_array($name, I18N_HTML_INLINE, true)) {
                    $run[] = $t;
                } else {
                    $flush();
                    $out .= i18n_html_attrs($t, $d['attr']);
                    if ($name !== '' && $t[1] !== '/') $parent = $name;
                }
            } else {
                $run[] = $t;
            }
        }
        $flush();
        return $out;
    }

    /** Output filter: the <title> and everything inside <main>. */
    function i18n_html_filter(string $html): string
    {
        $d = i18n_html_dict();
        $html = (string) preg_replace_callback('~(<title>)(.*?)(</title>)~is', static function ($m) use ($d) {
            $t = i18n_html_norm(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            foreach ([' | SJVN ERP Portal | SJVN Limited', ' | SJVN Limited', ' | SJVN ERP Portal', ''] as $suffix) {
                if ($suffix === '' || substr($t, -strlen($suffix)) === $suffix) {
                    $base = $suffix === '' ? $t : substr($t, 0, -strlen($suffix));
                    if (isset($d['text'][$base])) {
                        return $m[1] . htmlspecialchars($d['text'][$base] . $suffix, ENT_NOQUOTES, 'UTF-8') . $m[3];
                    }
                }
            }
            $hi = i18n_html_pattern($t, $d);
            return $hi !== null ? $m[1] . htmlspecialchars($hi, ENT_NOQUOTES, 'UTF-8') . $m[3] : $m[0];
        }, $html, 1);
        $start = stripos($html, '<main');
        $end = strripos($html, '</main>');
        if ($start === false || $end === false || $end < $start) {
            return $html;
        }
        $gt = strpos($html, '>', $start);
        $missing = null;
        return substr($html, 0, $gt + 1) . i18n_html_main(substr($html, $gt + 1, $end - $gt - 1), $d, $missing) . substr($html, $end);
    }
}

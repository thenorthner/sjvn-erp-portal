<?php
/* Lists the English units of a rendered page that have no Hindi entry in lang/hi_pages.php.
   Usage: php dms/tests/i18n_missing.php page.html [page2.html ...]   (one key per line, each once) */
require dirname(__DIR__, 2) . '/partials/i18n_html.php';
$d = i18n_html_dict();
$seen = [];
$GLOBALS['i18n_attr_missing'] = [];
foreach (array_slice($argv, 1) as $f) {
    $html = (string) file_get_contents($f);
    $a = stripos($html, '<main'); $b = strripos($html, '</main>');
    if ($a === false || $b === false) continue;
    $gt = strpos($html, '>', $a);
    $missing = [];
    i18n_html_main(substr($html, $gt + 1, $b - $gt - 1), $d, $missing);
    if (preg_match('~<title>(.*?)</title>~is', $html, $m)) {
        $t = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('~ \| SJVN( ERP Portal \| SJVN)? Limited$| \| SJVN ERP Portal$~', '', $t);
        if (!isset($d['text'][$t])) $missing[] = 'TITLE ' . $t;
    }
    foreach ($missing as $k) { if (!isset($seen[$k])) { $seen[$k] = 1; echo $k, "\n"; } }
}
foreach (array_keys($GLOBALS['i18n_attr_missing']) as $k) echo 'ATTR ', $k, "\n";

<?php require_once __DIR__ . '/partials/session.php';
/* type: software
   deal: hero (the library itself: h1, live search over every manual, the module grid), close type, footer dark,
         buttons pill, palette white-link-blue, type instrument, ground sky
   moments: none dealt for this page
   screens: library 1 (grows while a long module list or search result is open) · help 1 · closing 1 */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('manuals.page_title', 'User Manuals | SJVN ERP Portal | SJVN Limited');
$pageDesc     = 'Search every SAP user manual written for SJVN Limited staff, from asset creation to leave encashment, and open it in the browser.';
$pageKeywords = 'SAP user manuals, SJVN ERP, SAP Finance, human resource, plant maintenance, material management, ESS, PDF manuals, SJVN Limited';
$pageUpdated  = '2026-12-10';
$pageKey      = 'manuals';

require __DIR__ . '/partials/manuals_data.php';   /* $pdfs, $libData, $libAll and the lib_* helpers */
require_once __DIR__ . '/partials/notices.php';    /* notices_conn(), notices_staff(): who is signed in */
require_once __DIR__ . '/partials/manuals_search.php';   /* manuals_text_search(): words inside the manuals, by page */

/* the signed-in user's saved manuals and "Was this helpful?" answers (none for visitors) */
$libMe = ['in' => false, 'saved' => [], 'rated' => (object) []];
if (!empty($_SESSION['user_id']) && ($mc = notices_conn()) && notices_staff($mc)) {
    $muid = (int) $_SESSION['user_id'];
    $libMe['in'] = true;
    $libMe['csrf'] = portal_csrf_token();
    try {
        $st = mysqli_prepare($mc, 'SELECT manual_key FROM manual_favourites WHERE user_id = ? ORDER BY created_at DESC');
        mysqli_stmt_bind_param($st, 'i', $muid);
        mysqli_stmt_execute($st);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($st)) as [$k]) if (isset($pdfs[$k])) $libMe['saved'][] = $k;
        $st = mysqli_prepare($mc, 'SELECT manual_key, helpful FROM manual_feedback WHERE user_id = ?');
        mysqli_stmt_bind_param($st, 'i', $muid);
        mysqli_stmt_execute($st);
        $r = [];
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($st)) as [$k, $hv]) if (isset($pdfs[$k])) $r[$k] = (int) $hv;
        $libMe['rated'] = (object) $r;
    } catch (Throwable $e) { error_log('[manuals] ' . $e->getMessage()); }
}

include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';

$glyphs = [];
foreach (['landmark', 'users', 'package', 'wrench', 'house', 'folder-kanban', 'building-2', 'files', 'hard-hat', 'receipt',
          'truck', 'handshake', 'file-check', 'scale', 'clipboard-check', 'chart-line', 'smile', 'drafting-compass',
          'id-card', 'user-round', 'folder-open', 'arrow-up-right', 'download', 'triangle-alert', 'file-text', 'bookmark'] as $g) {
    $glyphs[$g] = icon($g);
}

/* ===== the first view, drawn on the server: ?m= a module, ?q= a search, else every module.
   The page script draws the same markup again on load and from then on, so without JavaScript the
   library still lists, searches (the search box submits as ?q=) and opens every manual. ===== */
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$libSizeText = fn(array $d) => isset($libSize[$d['key']]) ? '<span class="lib-row__size"> · ' . strtoupper(lib_ext($d['path'])) . ', ' . lib_size($libSize[$d['key']]) . (isset($libDate[$d['key']]) ? ' · updated ' . lib_month($libDate[$d['key']]) : '') . '</span>' : '';
$libDocRow = function (array $d) use ($h, $glyphs, $fileOk, $libSizeText): string {
    $txt = '<span><span class="lib-row__name">' . $h($d['name']) . '</span><span class="lib-row__mod">' . $h($d['where']) . $libSizeText($d) . '</span></span>';
    if (lib_is_url($d['path'])) {
        return '<a class="lib-row" href="' . $h($d['path']) . '" target="_blank" rel="noopener"><span class="lib-row__fold">' . $glyphs['user-round'] . '</span>' . $txt
             . '<span class="lib-row__go">Open portal ' . $glyphs['arrow-up-right'] . '<span class="sr-only"> (opens in a new window)</span></span></a>';
    }
    $x = lib_ext($d['path']);
    $file = '<span class="d-file' . ($x === 'csv' ? ' is-csv' : '') . '" aria-hidden="true">' . $h(strtoupper($x)) . '</span>';
    if ($d['path'] === '' || empty($fileOk[$d['key']])) {
        return '<div class="lib-row is-missing">' . $file . $txt . '<span class="lib-row__flag">File missing</span></div>';
    }
    if ($x !== 'pdf') {
        return '<a class="lib-row" href="' . $h(lib_file_url($d['path'])) . '" download>' . $file . $txt . '<span class="lib-row__go">Download ' . $h(strtoupper($x)) . ' ' . $glyphs['download'] . '</span></a>';
    }
    return '<a class="lib-row" href="' . $h(lib_file_url($d['path'])) . '" data-doc="' . $h($d['key']) . '">' . $file . $txt . '<span class="lib-row__go">Open</span></a>';
};
$libListRow = fn($k) => '<a class="lib-row" href="pdf.php?m=' . rawurlencode($k) . '" data-list="' . $h($k) . '"><span class="lib-row__fold">' . $glyphs['folder-open'] . '</span>'
    . '<span><span class="lib-row__name">' . $h($libTitle($k)) . '</span><span class="lib-row__mod">' . lib_plural($libLeaf($k), 'manual', 'manuals') . '</span></span><span class="lib-row__go">Open list</span></a>';
$libModCard = function (array $m) use ($h, $glyphs, $pdfs, $fileOk, $libLeaf): string {
    static $modIcon = ['exemployees' => 'id-card', 'ess' => 'user-round', 'finance' => 'landmark', 'hr' => 'users', 'mm' => 'package', 'opm' => 'wrench',
        'rehab' => 'house', 'project' => 'folder-kanban', 'township' => 'building-2', 'flcm' => 'files', 'clip' => 'hard-hat', 'billing' => 'receipt',
        'sd' => 'truck', 'srm' => 'handshake', 'vits' => 'file-check', 'legal' => 'scale', 'mdcc' => 'clipboard-check', 'primavera' => 'chart-line',
        'csi' => 'smile', 'edms' => 'drafting-compass'];
    [$key, $name, , $type] = $m;
    $ic = $glyphs[$modIcon[$key] ?? ''] ?? $glyphs['file-text'];
    $inner = fn($meta, $cls = '') => '<span class="ic-tile">' . $ic . '</span><span class="mod__name">' . $h(lib_clean($name)) . '</span><span class="mod__meta' . $cls . '">' . $meta . '</span>';
    if ($type === 'pdf') {
        $p = $pdfs[$key] ?? '';
        if (lib_is_url($p)) { return '<a class="mod" href="' . $h($p) . '" target="_blank" rel="noopener">' . $inner('Portal<span class="mod__more">, opens in a new window</span>') . '</a>'; }
        if ($p === '' || empty($fileOk[$key])) { return '<a class="mod" href="pdf.php?m=' . $h($key) . '" data-list="' . $h($key) . '">' . $inner('1 manual · file missing', ' is-missing') . '</a>'; }
        return '<a class="mod" href="' . $h(lib_file_url($p)) . '" data-doc="' . $h($key) . '">' . $inner('1 manual<span class="mod__more">, opens here</span>') . '</a>';
    }
    $n = $libLeaf($key);
    return '<a class="mod" href="pdf.php?m=' . $h($key) . '" data-list="' . $h($key) . '">' . $inner($n ? lib_plural($n, 'manual', 'manuals') : 'Manuals being added') . '</a>';
};

/* "Found inside manuals": the pages whose text has the searched words, each opening its manual at that page.
   The page script draws the same markup (insideBlock); keep the two in step. */
function libStatusText(int $byName, int $inside, string $q): string
{
    if ($byName && $inside) return lib_plural($byName, 'manual matches', 'manuals match') . ' by name · ' . $inside . ' more ' . ($inside === 1 ? 'mentions' : 'mention') . ' it inside';
    if ($byName) return lib_plural($byName, 'manual matches', 'manuals match');
    if ($inside) return lib_plural($inside, 'manual mentions', 'manuals mention') . ' “' . $q . '” inside';
    return 'No manual matches';
}
$libMark = function (string $text, string $q) use ($h): string {
    $words = array_filter(manuals_tokens($q), static fn($t) => mb_strlen($t) >= 2);
    if (preg_match('/[^\p{L}\p{M}\p{N}\s]/u', $q)) $words[] = mb_strtolower($q);   // a T-code such as "F-90": mark it whole
    if (!$words) return $h($text);
    usort($words, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $re = '/(?<![\p{L}\p{M}\p{N}])(' . implode('|', array_map(static fn($w) => preg_quote($w, '/'), $words)) . ')/iu';
    $out = ''; $at = 0;
    if (preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as [$word, $pos]) { $out .= $h(substr($text, $at, $pos - $at)) . '<mark>' . $h($word) . '</mark>'; $at = $pos + strlen($word); }
    }
    return $out . $h(substr($text, $at));
};
$libPageLabel = fn(array $p) => 'Page ' . $p['page'] . ($p['toc'] ? ' (contents)' : '');
$libInsideBlock = function (array $inside, string $q) use ($h, $libMark, $libSizeText, $libPageLabel): string {
    $rows = '';
    foreach ($inside as $x) {
        $d = $x['doc']; $first = $x['pages'][0]; $url = lib_file_url($d['path']);
        $rows .= '<div class="lib-hit"><a class="lib-row lib-row--hit" href="' . $h($url) . '#page=' . $first['page'] . '" data-doc="' . $h($d['key']) . '" data-page="' . $first['page'] . '">'
            . '<span class="d-file" aria-hidden="true">PDF</span><span><span class="lib-row__name">' . $h($d['name']) . '</span>'
            . '<span class="lib-row__mod">' . $h($d['where']) . $libSizeText($d) . '</span>'
            . '<span class="lib-row__snip">' . $libMark($first['snippet'], $q) . '</span></span>'
            . '<span class="lib-row__go">' . $h($libPageLabel($first)) . '</span></a>';
        $rest = array_slice($x['pages'], 1);
        if ($rest) {
            usort($rest, fn($a, $b) => $a['page'] <=> $b['page']);
            $links = array_map(fn($p) => '<a href="' . $h($url) . '#page=' . $p['page'] . '" data-doc="' . $h($d['key']) . '" data-page="' . $p['page'] . '">' . $p['page'] . '</a>', $rest);
            $rows .= '<p class="lib-hit__more">Also on ' . (count($rest) === 1 ? 'page ' : 'pages ') . implode(', ', $links)
                . ($x['more'] ? ' and ' . lib_plural($x['more'], 'more page', 'more pages') : '') . '</p>';
        }
        $rows .= '</div>';
    }
    return '<section class="lib-inside" aria-labelledby="lib-inside-h"><h3 id="lib-inside-h">Found inside manuals <span class="lib-saved__n">' . count($inside) . '</span></h3>'
        . '<p class="lib-inside__note">Pages that mention “' . $h($q) . '”. Each manual opens at that page.</p><div class="lib-rows">' . $rows . '</div></section>';
};

$libQ = lib_clean(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$libM = is_string($_GET['m'] ?? null) ? $_GET['m'] : '';
if (!isset($libData[$libM]) && !isset($libModBy[$libM])) { $libM = ''; }
$libTokens = array_values(array_filter(explode(' ', lib_norm($libQ)), 'strlen'));
$libCrumbs = '';
if ($libTokens) {
    $hit = fn($hay, $t) => strlen($t) <= 3 ? str_contains($hay, ' ' . $t) : str_contains($hay, $t);
    $phrase = ' ' . implode(' ', $libTokens);
    $hits = [];
    foreach ($libAll as $i => $d) {
        foreach ($libTokens as $t) { if (!$hit($d['hay'], $t)) { continue 2; } }
        $n = ' ' . lib_norm($d['name']) . ' ';
        $allIn = true;
        foreach ($libTokens as $t) { if (!$hit($n, $t)) { $allIn = false; break; } }
        $score = ($d['key'] === $d['mod'] && implode(' ', $libTokens) === $d['mod']) ? -1
            : (str_contains($n, $phrase) ? 0 : (str_contains($d['hay'], $phrase) ? 1 : (str_starts_with($n, ' ' . $libTokens[0]) ? 2 : ($allIn ? 3 : 4))));
        $hits[] = [$d, $score, $i];
    }
    usort($hits, fn($a, $b) => ($a[1] <=> $b[1]) ?: ($a[2] <=> $b[2]));
    /* words inside the manuals, page by page: manuals already found by name are not listed twice */
    $named = [];
    foreach ($hits as [$d]) { $named[$d['key']] = true; $named[$d['path']] = true; }
    $inside = [];
    if (($mc = notices_conn())) {
        foreach (manuals_text_search($mc, $libQ, $libAll, $fileOk, 20) as $x) {
            if (!isset($named[$x['doc']['key']]) && !isset($named[$x['doc']['path']])) $inside[] = $x;
        }
    }
    $libCrumbs  = '<a href="pdf.php' . ($libM ? '?m=' . rawurlencode($libM) : '') . '" data-clear>' . ($libM ? 'Back to ' . $h($libTitle($libM)) : 'All modules') . '</a>';
    $libHeading = 'Results for “' . $libQ . '”';
    $libStatus  = libStatusText(count($hits), count($inside), $libQ);
    $libBody    = ($hits
        ? '<div class="lib-rows' . (count($hits) > 6 ? ' lib-rows--two' : '') . '">' . implode('', array_map(fn($x) => $libDocRow($x[0]), $hits)) . '</div>'
        : '')
        . ($inside ? $libInsideBlock($inside, $libQ) : '')
        . (!$hits && !$inside
            ? '<div class="lib-empty"><p>No manual has “' . $h($libQ) . '” in its name, module or text. Try a shorter word, such as “asset” or “leave”, or browse the modules.</p><a class="btn btn--secondary" href="pdf.php' . ($libM ? '?m=' . rawurlencode($libM) : '') . '" data-clear>Clear search</a></div>'
            : '');
} elseif ($libM !== '') {
    $trail = []; for ($c = $libM; $c !== null && $c !== ''; $c = $libParent[$c] ?? null) { array_unshift($trail, $c); }
    $libCrumbs = implode('<span class="sep" aria-hidden="true">/</span>', array_merge(['<a href="pdf.php" data-list="">All modules</a>'],
        array_map(fn($c) => '<a href="pdf.php?m=' . rawurlencode($c) . '" data-list="' . $h($c) . '">' . $h($libTitle($c)) . '</a>', array_slice($trail, 0, -1))));
    $libHeading = isset($libData[$libM]) ? lib_clean($libData[$libM]['title']) : $libTitle($libM);
    $items = isset($libData[$libM]) ? $libData[$libM]['items'] : (($libModBy[$libM][3] ?? '') === 'pdf' ? [[$libM, $libModBy[$libM][1], 'pdf']] : []);
    if (!$items) {
        $libStatus = '';
        $libBody   = '<div class="lib-empty"><p>Manuals for this module are being added.</p><a class="btn btn--secondary" href="pdf.php" data-list="">See all modules</a></div>';
    } else {
        $libStatus = lib_plural(isset($libData[$libM]) ? $libLeaf($libM) : 1, 'manual', 'manuals');
        $rows = array_map(fn($i) => $i[2] === 'inner' ? $libListRow($i[0])
            : $libDocRow($libDocOf($i[0]) ?? ['key' => $i[0], 'mod' => $libM, 'name' => lib_clean($i[1]), 'where' => $libTitle($libM), 'path' => $pdfs[$i[0]] ?? '']), $items);
        $libBody = '<div class="lib-rows' . (count($items) > 6 ? ' lib-rows--two' : '') . '">' . implode('', $rows) . '</div>';
    }
} else {
    $libHeading = 'All modules';
    $libStatus  = lib_plural(count($libModules), 'module', 'modules') . ' · ' . lib_plural($libManuals, 'manual', 'manuals');
    $libBody    = '<div class="lib-grid">' . implode('', array_map($libModCard, $libModules)) . '</div>';
}
?>
</head>
<body class="page-manuals">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <?php $crumbs = [['User Manuals']]; include 'partials/breadcrumb.php'; ?>
  <section class="hero lib-hero" id="library" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text">
      <h1 id="hero-h">User manuals for <?= with_abbr('SAP') ?> at SJVN</h1>
      <div class="grid lib-top">
        <p class="hero__lead span-6" id="lib-lead">Step-by-step guides for <?= count($libModules) ?> SAP modules, from asset creation to leave encashment: <?= $libManuals ?> manuals in all. Each one opens here in the browser.</p>
        <form class="lib-find span-5 start-8" role="search" action="pdf.php" method="get">
          <label for="lib-q">Search every manual by name, module or the words inside it</label>
          <div class="lib-search<?= $libQ !== '' ? ' has-q' : '' ?>" id="lib-search">
            <?= icon('search') ?>
            <input id="lib-q" type="search" name="q" value="<?= $h($libQ) ?>" autocomplete="off" spellcheck="false" placeholder="Asset create, AS01, payment reversal" aria-describedby="lib-status">
            <kbd class="lib-key" aria-hidden="true">/</kbd>
          </div>
          <?php if ($libM !== ''): ?><input type="hidden" name="m" value="<?= $h($libM) ?>"><?php endif; ?>
        </form>
      </div>

      <div class="lib-view" id="lib-view">
        <div class="lib-bar">
          <nav class="lib-crumbs" id="lib-crumbs" aria-label="Manual library path"<?= $libCrumbs === '' ? ' hidden' : '' ?>><?= $libCrumbs ?></nav>
          <h2 id="lib-title" tabindex="-1"><?= $h($libHeading) ?></h2>
          <p class="lib-count" id="lib-status" role="status" aria-live="polite"><?= $h($libStatus) ?></p>
        </div>
        <div id="lib-body"><?= $libBody ?></div>
        <p class="lib-note">Manuals are Portable Document Format (PDF) files and open in the browser. <a href="help.php#pdf">How to open PDF files</a><?php abbr_seen('PDF'); ?></p>
      </div>
    </div></div>
  </section>

  <section class="section ground-surface" id="help" aria-labelledby="help-h">
    <div class="wrap grid grid--top">
      <div class="span-7">
        <h2 id="help-h">Can’t find a manual? Ask the <?= with_abbr('ERP') ?> team.</h2>
        <p class="t-lead help-lead"><?= with_abbr('If a manual is marked “File missing”, or the task you need is not listed, ask the ERP & IT Applications Division for the guide or for help with the transaction.') ?></p>
        <div class="portal-rows">
          <a class="portal-row" href="contact.php">
            <span class="portal-row__ic"><?= icon('mail') ?></span>
            <span class="portal-row__txt"><b>Contact Us</b><small>Phone numbers and email addresses of the ERP &amp; IT Applications Division</small></span>
            <span class="portal-row__host">Contact page <?= icon('arrow-right') ?></span>
          </a>
          <a class="portal-row" href="help.php#pdf">
            <span class="portal-row__ic"><?= icon('file-text') ?></span>
            <span class="portal-row__txt"><b>How to open PDF files</b><small>The free PDF readers and browser settings that open the manuals</small></span>
            <span class="portal-row__host">Help page <?= icon('arrow-right') ?></span>
          </a>
          <a class="portal-row" href="tel:+911772660002">
            <span class="portal-row__ic"><?= icon('phone') ?></span>
            <span class="portal-row__txt"><b>Call the ERP team</b><small>For a missing manual or a transaction that will not post</small></span>
            <span class="portal-row__host">+91 177-2660002 <?= icon('arrow-right') ?></span>
          </a>
          <a class="portal-row" href="https://portal.sjvn.co.in:44300/irj/portal" target="_blank" rel="noopener">
            <span class="portal-row__ic"><?= logo_img('sap', '', 32) ?></span>
            <span class="portal-row__txt"><b>Employee Self Service (ESS)<span class="sr-only"> (opens in a new window)</span></b><small>Leave, claims, medical slips and payslips are done in ESS; the HR manuals show each step</small></span>
            <span class="portal-row__host">portal.sjvn.co.in <?= icon('arrow-up-right') ?></span>
          </a>
          <a class="portal-row" href="portal.php">
            <span class="portal-row__ic"><?= icon('layout-dashboard') ?></span>
            <span class="portal-row__txt"><b>Web Portals</b><small><?= with_abbr('Gate pass, the SAC and BI dashboards and the ex-employee app') ?></small></span>
            <span class="portal-row__host">Portals page <?= icon('arrow-right') ?></span>
          </a>
        </div>
      </div>
      <div class="span-5 photo photo--tall">
        <img src="assets/img/sjvn-wind-800.jpg" srcset="assets/img/sjvn-wind-800.jpg 800w, assets/img/sjvn-wind-1800.webp 1800w" sizes="(max-width: 1023px) 100vw, 520px" width="1800" height="1197" alt="Wind turbines standing against the setting sun" loading="lazy" data-source="sjvn.nic.in" data-subject="SJVN wind power">
      </div>
    </div>
  </section>
</main>

<div class="viewer" id="viewer" role="dialog" aria-modal="true" aria-labelledby="viewer-title" hidden>
  <div class="viewer__bar">
    <div class="viewer__head">
      <span class="d-file" aria-hidden="true">PDF</span>
      <div><h2 class="viewer__title" id="viewer-title"></h2><span class="viewer__mod" id="viewer-mod"></span></div>
    </div>
    <div class="viewer__rate" id="viewer-rate">
      <?php if ($libMe['in']): ?>
      <button class="btn btn--secondary btn--sm viewer__save" id="viewer-save" type="button" aria-pressed="false"><?= icon('bookmark') ?><span class="viewer__save-lbl">Save</span></button>
      <div class="viewer__fb" role="group" aria-labelledby="viewer-fb-q">
        <span class="viewer__fb-q" id="viewer-fb-q">Helpful?</span>
        <button class="viewer__thumb" id="viewer-yes" type="button" aria-pressed="false" title="Yes, this manual helped"><?= icon('thumbs-up') ?><span class="sr-only">Yes, this manual helped</span></button>
        <button class="viewer__thumb" id="viewer-no" type="button" aria-pressed="false" title="No, something was missing"><?= icon('thumbs-down') ?><span class="sr-only">No, something was missing</span></button>
      </div>
      <?php else: ?>
      <a class="viewer__signin" href="login.php">Sign in to save and rate manuals</a>
      <?php endif; ?>
    </div>
    <div class="btn-row">
      <a class="btn btn--secondary btn--sm viewer__new" id="viewer-new" href="#" target="_blank" rel="noopener"><span class="lbl-long">Open in a new window</span><span class="lbl-short">New window</span> <?= icon('arrow-up-right') ?></a>
      <button class="btn btn--secondary btn--sm" id="viewer-close" type="button"><?= icon('x') ?> Close</button>
    </div>
  </div>
  <?php if ($libMe['in']): ?>
  <form class="viewer__more" id="viewer-more" hidden>
    <label for="viewer-more-txt">What was missing or wrong in this manual? <span class="muted">(optional)</span></label>
    <div class="viewer__more-row">
      <input id="viewer-more-txt" type="text" maxlength="500" autocomplete="off" placeholder="For example: the steps for reversing an entry">
      <button class="btn btn--primary btn--sm" type="submit">Send</button>
      <button class="btn btn--secondary btn--sm" type="button" id="viewer-more-skip">Skip</button>
    </div>
  </form>
  <?php endif; ?>
  <p class="viewer__msg" id="viewer-msg" role="status" aria-live="polite"></p>
  <iframe id="viewer-frame" title="Manual"></iframe>
</div>

<script nonce="<?= portal_csp_nonce() ?>">
/* ===== MODULES: key, title, colour (legacy), type; and SUB MODULE DATA (both from PHP, unchanged) ===== */
const modules = <?= json_encode($libModules, $jsonFlags) ?>;
const data = <?= json_encode($libData, $jsonFlags) ?>;

/* ===== PDF MAP (from PHP, unchanged) and which files exist on this server ===== */
const pdfs = <?= json_encode($pdfs, $jsonFlags) ?>;
const fileOk = <?= json_encode($fileOk, $jsonFlags) ?>;
const glyph = <?= json_encode($glyphs, $jsonFlags) ?>;
/* presentation only: each file's size in bytes, shown as "PDF, 2.3 MB" beside the manual (GIGW 5.1.6) */
const fileSize = <?= json_encode((object) $libSize, $jsonFlags) ?>;
/* when each manual was last revised (from the PDF's own metadata), as "Jul 2019" */
const fileDate = <?= json_encode((object) array_map('lib_month', $libDate), $jsonFlags) ?>;
/* the signed-in user's saved manuals and "Was this helpful?" answers */
const me = <?= json_encode($libMe, $jsonFlags) ?>;

/* presentation only: an icon for each module */
const modIcon = { exemployees:"id-card", ess:"user-round", finance:"landmark", hr:"users", mm:"package", opm:"wrench",
  rehab:"house", project:"folder-kanban", township:"building-2", flcm:"files", clip:"hard-hat", billing:"receipt",
  sd:"truck", srm:"handshake", vits:"file-check", legal:"scale", mdcc:"clipboard-check", primavera:"chart-line",
  csi:"smile", edms:"drafting-compass" };

(() => {
  const $ = (id) => document.getElementById(id);
  const qInput = $("lib-q"), searchBox = $("lib-search"), body = $("lib-body"), title = $("lib-title"),
        status = $("lib-status"), crumbs = $("lib-crumbs"), lead = $("lib-lead");
  const viewer = $("viewer"), vTitle = $("viewer-title"), vMod = $("viewer-mod"),
        vNew = $("viewer-new"), vClose = $("viewer-close"), vFile = viewer.querySelector(".d-file");

  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ "&":"&amp;", "<":"&lt;", ">":"&gt;", '"':"&quot;", "'":"&#39;" }[c]));
  const clean = (s) => String(s).replace(/\s+/g, " ").trim();
  const isUrl = (p) => /^https?:\/\//i.test(p || "");
  const fileUrl = (p) => isUrl(p) ? p : p.split("/").map(encodeURIComponent).join("/");
  const ext = (p) => (/\.([a-z0-9]{2,4})$/i.exec(p || "") || [, "pdf"])[1].toLowerCase();
  const plural = (n, one, many) => n + " " + (n === 1 ? one : many);
  const sizeOf = (k) => { const b = fileSize[k]; return b ? (b >= 1048576 ? (b / 1048576).toFixed(1) + " MB" : Math.max(1, Math.round(b / 1024)) + " KB") : ""; };
  const sizeNote = (d) => sizeOf(d.key) ? " · " + ext(d.path).toUpperCase() + ", " + sizeOf(d.key) + (fileDate[d.key] ? " · updated " + fileDate[d.key] : "") : "";
  const saved = new Set(me.saved || []);
  const modByKey = Object.fromEntries(modules.map((m) => [m[0], m]));

  /* where a list sits: its parent list, for the breadcrumb */
  const parentOf = {};
  Object.entries(data).forEach(([k, d]) => d.items.forEach((i) => { if (i[2] === "inner") parentOf[i[0]] = k; }));
  const listTitle = (k) => modByKey[k] ? clean(modByKey[k][1]) : (data[k] ? clean(data[k].title) : k);
  const trail = (k) => { const t = []; let c = k; while (c) { t.unshift(c); c = parentOf[c]; } return t; };

  /* every manual of every module, flattened once for search and counts */
  const all = [];
  /* the module's short key (ess, hr, mm, opm, sd, csi, flcm ...) is searchable too: staff use the acronyms */
  const walk = (listKey, path, mod) => {
    (data[listKey] ? data[listKey].items : []).forEach((i) => {
      if (i[2] === "inner") walk(i[0], path.concat(listKey), mod);
      else all.push({ key: i[0], mod, name: clean(i[1]), where: path.concat(listKey).map(listTitle).join(" · ") });
    });
  };
  modules.forEach((m) => {
    if (m[3] === "pdf") all.push({ key: m[0], mod: m[0], name: clean(m[1]), where: "Module manual" });
    else walk(m[0], [], m[0]);
  });
  all.forEach((d) => { d.path = pdfs[d.key] || ""; d.hay = " " + norm(d.name + " " + d.where + " " + d.mod) + " "; });
  const manuals = all.filter((d) => !isUrl(d.path));
  const leafCount = (k) => { let n = 0; (data[k] ? data[k].items : []).forEach((i) => { n += i[2] === "inner" ? leafCount(i[0]) : 1; }); return n; };

  function norm(s) { return String(s).toLowerCase().replace(/&/g, " and ").normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^a-z0-9.]+/g, " ").trim(); }

  lead.textContent = "Step-by-step guides for " + modules.length + " SAP modules, from asset creation to leave encashment: "
    + manuals.length + " manuals in all. Each one opens here in the browser.";

  /* ===== rows and cards ===== */
  function highlight(text, tokens) {
    const low = text.toLowerCase(), marks = [];
    /* as in the search: a short word is marked only where it starts a word */
    const starts = (i) => i === 0 || !/[a-z0-9]/.test(low[i - 1]);
    tokens.forEach((t) => { let i = low.indexOf(t); while (t && i > -1) { if (t.length > 3 || starts(i)) marks.push([i, i + t.length]); i = low.indexOf(t, i + t.length); } });
    if (!marks.length) return esc(text);
    marks.sort((a, b) => a[0] - b[0]);
    const merged = [marks[0]];
    marks.slice(1).forEach((m) => { const l = merged[merged.length - 1]; if (m[0] <= l[1]) l[1] = Math.max(l[1], m[1]); else merged.push(m); });
    let out = "", at = 0;
    merged.forEach(([a, b]) => { out += esc(text.slice(at, a)) + "<mark>" + esc(text.slice(a, b)) + "</mark>"; at = b; });
    return out + esc(text.slice(at));
  }

  function docRow(d, tokens) {
    const name = tokens ? highlight(d.name, tokens) : esc(d.name);
    const where = tokens ? highlight(d.where, tokens) : esc(d.where);
    const size = sizeNote(d) ? `<span class="lib-row__size">${esc(sizeNote(d))}</span>` : "";
    const txt = `<span><span class="lib-row__name">${name}</span><span class="lib-row__mod">${where}${size}</span></span>`;
    if (isUrl(d.path)) {
      return `<a class="lib-row" href="${esc(d.path)}" target="_blank" rel="noopener"><span class="lib-row__fold">${glyph["user-round"]}</span>${txt}<span class="lib-row__go">Open portal ${glyph["arrow-up-right"]}<span class="sr-only"> (opens in a new window)</span></span></a>`;
    }
    const x = ext(d.path), file = `<span class="d-file${x === "csv" ? " is-csv" : ""}" aria-hidden="true">${esc(x.toUpperCase())}</span>`;
    if (!d.path || !fileOk[d.key]) {
      return `<div class="lib-row is-missing">${file}${txt}<span class="lib-row__flag">File missing</span></div>`;
    }
    if (x !== "pdf") {
      return `<a class="lib-row" href="${esc(fileUrl(d.path))}" download>${file}${txt}<span class="lib-row__go">Download ${esc(x.toUpperCase())} ${glyph.download}</span></a>`;
    }
    const mark = saved.has(d.key) ? `<span class="lib-row__saved" title="In your saved manuals">${glyph.bookmark}<span class="sr-only"> (saved)</span></span>` : "";
    return `<a class="lib-row" href="${esc(fileUrl(d.path))}" data-doc="${esc(d.key)}">${file}${txt}<span class="lib-row__go">${mark}Open</span></a>`;
  }

  function listRow(k) {
    const n = leafCount(k);
    return `<a class="lib-row" href="pdf.php?m=${encodeURIComponent(k)}" data-list="${esc(k)}"><span class="lib-row__fold">${glyph["folder-open"]}</span>`
      + `<span><span class="lib-row__name">${esc(listTitle(k))}</span><span class="lib-row__mod">${plural(n, "manual", "manuals")}</span></span><span class="lib-row__go">Open list</span></a>`;
  }

  function modCard(m) {
    const [key, name, , type] = m, ic = glyph[modIcon[key]] || glyph["file-text"];
    const inner = (meta, cls) => `<span class="ic-tile">${ic}</span><span class="mod__name">${esc(clean(name))}</span><span class="mod__meta${cls || ""}">${meta}</span>`;
    if (type === "pdf") {
      const p = pdfs[key] || "";
      if (isUrl(p)) return `<a class="mod" href="${esc(p)}" target="_blank" rel="noopener">${inner('Portal<span class="mod__more">, opens in a new window</span>')}</a>`;
      if (!p || !fileOk[key]) return `<a class="mod" href="pdf.php?m=${key}" data-list="${key}">${inner("1 manual · file missing", " is-missing")}</a>`;
      return `<a class="mod" href="${esc(fileUrl(p))}" data-doc="${key}">${inner('1 manual<span class="mod__more">, opens here</span>')}</a>`;
    }
    const n = leafCount(key);
    return `<a class="mod" href="pdf.php?m=${key}" data-list="${key}">${inner(n ? plural(n, "manual", "manuals") : "Manuals being added")}</a>`;
  }

  /* ===== words inside the manuals (manuals_search.php), page by page; the server draws the same block ===== */
  const inside = {
    cache: new Map(), ctl: null, timer: 0,
    /* resolves with [{key, pages:[{page, snippet, toc}], more}], or null when the search inside could not run */
    load(q) {
      const k = q.toLowerCase();
      clearTimeout(this.timer);
      if (this.ctl) this.ctl.abort();
      return new Promise((resolve) => {
        this.timer = setTimeout(async () => {
          const ctl = this.ctl = new AbortController();
          try {
            const r = await fetch("manuals_search.php?q=" + encodeURIComponent(q), { signal: ctl.signal, credentials: "same-origin" });
            if (!r.ok) throw new Error(String(r.status));
            const j = await r.json();
            const res = Array.isArray(j.results) ? j.results : [];
            this.cache.set(k, res);
            if (this.cache.size > 50) this.cache.delete(this.cache.keys().next().value);
            resolve(res);
          } catch (e) {
            if (e.name !== "AbortError") resolve(null);   // aborted: a newer search has taken over
          }
        }, 220);
      });
    }
  };
  const pageLabel = (p) => "Page " + p.page + (p.toc ? " (contents)" : "");
  function hitRow(d, x, tokens) {
    const url = fileUrl(d.path), first = x.pages[0];
    const size = sizeNote(d) ? `<span class="lib-row__size">${esc(sizeNote(d))}</span>` : "";
    let out = `<div class="lib-hit"><a class="lib-row lib-row--hit" href="${esc(url)}#page=${first.page}" data-doc="${esc(d.key)}" data-page="${first.page}">`
      + `<span class="d-file" aria-hidden="true">PDF</span><span><span class="lib-row__name">${esc(d.name)}</span>`
      + `<span class="lib-row__mod">${esc(d.where)}${size}</span><span class="lib-row__snip">${highlight(first.snippet, tokens)}</span></span>`
      + `<span class="lib-row__go">${esc(pageLabel(first))}</span></a>`;
    const rest = x.pages.slice(1).sort((a, b) => a.page - b.page);
    if (rest.length) {
      out += `<p class="lib-hit__more">Also on ${rest.length === 1 ? "page " : "pages "}`
        + rest.map((p) => `<a href="${esc(url)}#page=${p.page}" data-doc="${esc(d.key)}" data-page="${p.page}">${p.page}</a>`).join(", ")
        + (x.more ? " and " + plural(x.more, "more page", "more pages") : "") + "</p>";
    }
    return out + "</div>";
  }
  function statusText(byName, n, q) {
    if (byName && n) return plural(byName, "manual matches", "manuals match") + " by name · " + n + " more " + (n === 1 ? "mentions" : "mention") + " it inside";
    if (byName) return plural(byName, "manual matches", "manuals match");
    if (n) return plural(n, "manual mentions", "manuals mention") + " “" + q + "” inside";
    return "No manual matches";
  }
  function paintSearch(q, named, names, res) {
    const tokens = q.toLowerCase().split(/[^\p{L}\p{M}\p{N}]+/u).filter((t) => t.length >= 2);
    if (/[^\p{L}\p{M}\p{N}\s]/u.test(q)) tokens.push(q.toLowerCase());   // a T-code such as "F-90": mark it whole
    const seen = new Set(named.flatMap((d) => [d.key, d.path]));
    const rows = (res || []).map((x) => ({ x, d: docOf(x.key) }))
      .filter(({ d }) => d && fileOk[d.key] && !seen.has(d.key) && !seen.has(d.path));
    status.textContent = statusText(named.length, rows.length, q);
    let html = names;
    if (rows.length) {
      html += `<section class="lib-inside" aria-labelledby="lib-inside-h"><h3 id="lib-inside-h">Found inside manuals <span class="lib-saved__n">${rows.length}</span></h3>`
        + `<p class="lib-inside__note">Pages that mention “${esc(q)}”. Each manual opens at that page.</p><div class="lib-rows">${rows.map(({ d, x }) => hitRow(d, x, tokens)).join("")}</div></section>`;
    } else if (res === null) {
      html += `<p class="lib-inside__note">Search inside the manuals is not available right now; the names above are still searched.</p>`;
    }
    if (!named.length && !rows.length) {
      html += `<div class="lib-empty"><p>No manual has “${esc(q)}” in its name, module or text. Try a shorter word, such as “asset” or “leave”, or browse the modules.</p><button class="btn btn--secondary" type="button" data-clear>Clear search</button></div>`;
    }
    body.innerHTML = html;
  }

  /* ===== views: all modules, one list, search results ===== */
  const docOf = (k) => all.find((d) => d.key === k);
  let state = { m: "", q: "" };

  function setCrumbs(k) {
    if (!k) { crumbs.hidden = true; crumbs.innerHTML = ""; return; }
    const t = trail(k).slice(0, -1);
    crumbs.innerHTML = [`<a href="pdf.php" data-list="">All modules</a>`]
      .concat(t.map((c) => `<a href="pdf.php?m=${encodeURIComponent(c)}" data-list="${esc(c)}">${esc(listTitle(c))}</a>`))
      .join('<span class="sep" aria-hidden="true">/</span>');
    crumbs.hidden = false;
  }

  function render() {
    const q = clean(state.q), tokens = norm(q).split(" ").filter(Boolean);
    searchBox.classList.toggle("has-q", !!q);
    if (tokens.length) {
      const rawTokens = q.toLowerCase().split(/\s+/).filter(Boolean);
      /* a word of three letters or fewer (tds, ess, r, and) must start a word; a longer one may sit inside one */
      const hit = (hay, t) => t.length <= 3 ? hay.includes(" " + t) : hay.includes(t);
      const phrase = " " + tokens.join(" ");
      const hits = all.map((d, i) => {
        if (!tokens.every((t) => hit(d.hay, t))) return null;
        const n = " " + norm(d.name) + " ";
        const score = (d.key === d.mod && tokens.join(" ") === d.mod) ? -1 : n.includes(phrase) ? 0 : d.hay.includes(phrase) ? 1 : n.startsWith(" " + tokens[0]) ? 2 : tokens.every((t) => hit(n, t)) ? 3 : 4;
        return { d, score, i };
      }).filter(Boolean).sort((a, b) => a.score - b.score || a.i - b.i);
      crumbs.hidden = false;
      crumbs.innerHTML = `<a href="pdf.php${state.m ? "?m=" + encodeURIComponent(state.m) : ""}" data-clear>${state.m ? "Back to " + esc(listTitle(state.m)) : "All modules"}</a>`;
      title.textContent = "Results for “" + q + "”";
      const named = hits.map((h) => h.d);
      const cached = inside.cache.get(q.toLowerCase());
      const names = named.length ? `<div class="lib-rows${named.length > 6 ? " lib-rows--two" : ""}">${named.map((d) => docRow(d, rawTokens)).join("")}</div>` : "";
      if (cached) { paintSearch(q, named, names, cached); return; }
      /* the names are known at once; the words inside the manuals follow from the server */
      status.textContent = named.length ? plural(named.length, "manual matches", "manuals match") + " by name · searching inside the manuals…" : "Searching inside the manuals…";
      body.innerHTML = names + `<section class="lib-inside is-wait" aria-labelledby="lib-inside-h"><h3 id="lib-inside-h">Found inside manuals</h3><p class="lib-inside__note">Searching the text of every manual…</p></section>`;
      inside.load(q).then((res) => { if (clean(state.q) === q) paintSearch(q, named, names, res); });
      return;
    }
    const k = state.m;
    if (k && (data[k] || modByKey[k])) {
      setCrumbs(k);
      title.textContent = data[k] ? clean(data[k].title) : listTitle(k);
      let items = [];
      if (data[k]) items = data[k].items;
      else if (modByKey[k][3] === "pdf") items = [[k, modByKey[k][1], "pdf"]];
      if (!items.length) {
        status.textContent = "";
        body.innerHTML = `<div class="lib-empty"><p>Manuals for this module are being added.</p><a class="btn btn--secondary" href="pdf.php" data-list="">See all modules</a></div>`;
        return;
      }
      const n = data[k] ? leafCount(k) : 1;
      status.textContent = plural(n, "manual", "manuals");
      const rows = items.map((i) => i[2] === "inner" ? listRow(i[0]) : docRow(docOf(i[0]) || { key: i[0], name: clean(i[1]), where: listTitle(k), path: pdfs[i[0]] || "" }));
      body.innerHTML = `<div class="lib-rows${items.length > 6 ? " lib-rows--two" : ""}">${rows.join("")}</div>`;
      return;
    }
    setCrumbs("");
    title.textContent = "All modules";
    status.textContent = plural(modules.length, "module", "modules") + " · " + plural(manuals.length, "manual", "manuals");
    const mine = [...saved].map(docOf).filter((d) => d && fileOk[d.key]);
    const savedBlock = mine.length
      ? `<section class="lib-saved" aria-labelledby="lib-saved-h"><h3 id="lib-saved-h">Your saved manuals <span class="lib-saved__n">${mine.length}</span></h3><div class="lib-rows${mine.length > 4 ? " lib-rows--two" : ""}">${mine.map((d) => docRow(d)).join("")}</div></section>`
      : "";
    body.innerHTML = savedBlock + `<div class="lib-grid">${modules.map(modCard).join("")}</div>`;
  }

  /* ===== history: ?m=<key> opens a module, ?q= keeps a search, ?doc= an open manual ===== */
  function urlFor(s) {
    const p = new URLSearchParams();
    if (s.m) p.set("m", s.m);
    if (s.q) p.set("q", s.q);
    if (s.doc) p.set("doc", s.doc);
    if (s.doc && s.page) p.set("page", String(s.page));
    const qs = p.toString();
    return "pdf.php" + (qs ? "?" + qs : "");
  }
  function readUrl() {
    const p = new URLSearchParams(location.search);
    const m = p.get("m") || "";
    const pg = parseInt(p.get("page") || "", 10);
    return { m: (data[m] || modByKey[m]) ? m : "", q: p.get("q") || "", doc: p.get("doc") || "", page: pg > 0 && pg < 10000 ? pg : 0 };
  }
  function focusView() {
    title.focus({ preventScroll: true });
    const top = $("lib-view").getBoundingClientRect().top;
    if (top < 80 || top > innerHeight * 0.6) $("lib-view").scrollIntoView({ block: "start", behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
  }
  function go(m) {
    state = { m, q: "" };
    qInput.value = "";
    history.pushState({ m, q: "" }, "", urlFor(state));
    render();
    focusView();
  }

  /* ===== save and "Was this helpful?" in the viewer (signed-in users) ===== */
  const rate = (() => {
    const bSave = $("viewer-save"), bYes = $("viewer-yes"), bNo = $("viewer-no"), more = $("viewer-more"),
          moreTxt = $("viewer-more-txt"), msg = $("viewer-msg");
    let key = "";
    const say = (t) => { if (msg) msg.textContent = t; };
    const post = async (fields) => {
      const fd = new FormData();
      Object.entries({ ...fields, key, _csrf: me.csrf }).forEach(([k, v]) => fd.append(k, v));
      const r = await fetch("manuals_api.php", { method: "POST", body: fd, credentials: "same-origin" });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || "Could not save. Try again.");
      return j;
    };
    const paint = () => {
      if (!bSave) return;
      const on = saved.has(key), v = me.rated[key];
      bSave.setAttribute("aria-pressed", on ? "true" : "false");
      bSave.querySelector(".viewer__save-lbl").textContent = on ? "Saved" : "Save";
      bYes.setAttribute("aria-pressed", v === 1 ? "true" : "false");
      bNo.setAttribute("aria-pressed", v === 0 ? "true" : "false");
    };
    if (bSave) {
      bSave.addEventListener("click", async () => {
        const on = !saved.has(key);
        try {
          await post({ action: "save", on: on ? "1" : "0" });
          on ? saved.add(key) : saved.delete(key);
          paint(); say(on ? "Saved. It is listed under Your saved manuals." : "Removed from your saved manuals.");
          render();
        } catch (e) { say(e.message); }
      });
      const answer = async (h) => {
        try {
          await post({ action: "feedback", helpful: String(h) });
          me.rated[key] = h; paint();
          if (h === 0) { more.hidden = false; say(""); moreTxt.focus(); }
          else { more.hidden = true; say("Thank you. The ERP team sees which manuals help."); }
        } catch (e) { say(e.message); }
      };
      bYes.addEventListener("click", () => answer(1));
      bNo.addEventListener("click", () => answer(0));
      more.addEventListener("submit", async (e) => {
        e.preventDefault();
        const t = moreTxt.value.trim();
        try {
          if (t) await post({ action: "feedback", helpful: "0", comment: t });
          more.hidden = true; moreTxt.value = "";
          say(t ? "Thank you. Your note goes to the ERP team." : "Thank you for the answer.");
        } catch (err) { say(err.message); }
      });
      $("viewer-more-skip").addEventListener("click", () => { more.hidden = true; say("Thank you for the answer."); });
    }
    return { show(k) { key = k; if (more) { more.hidden = true; moreTxt.value = ""; } say(""); paint(); } };
  })();

  /* ===== the viewer ===== */
  let trigger = null, pushedDoc = false, vFrame = $("viewer-frame");
  /* a fresh <iframe> each time: changing an existing frame's src would add entries to the tab's history */
  function setFrame(src, name) {
    const f = document.createElement("iframe");
    f.id = "viewer-frame";
    f.title = name;
    if (src) f.src = src;
    vFrame.replaceWith(f);
    vFrame = f;
  }
  const others = () => [...document.body.children].filter((el) => el !== viewer && el.tagName !== "SCRIPT");
  /* page: open at that page (#page=N, which the browser's PDF viewer follows); a search hit passes the page it is on */
  function showDoc(key, page) {
    const d = docOf(key), p = pdfs[key];
    if (!d || !p || isUrl(p) || !fileOk[key]) return false;
    const at = page > 0 ? "#page=" + page : "";
    vTitle.textContent = d.name;
    vMod.textContent = d.where + sizeNote(d) + (page > 0 ? " · opened at page " + page : "");
    vFile.textContent = ext(p).toUpperCase();
    vNew.href = fileUrl(p) + at;
    rate.show(key);
    setFrame(fileUrl(p) + at, d.name + (page > 0 ? ", page " + page : "") + " (manual)");
    viewer.hidden = false;
    others().forEach((el) => el.inert = true);
    document.documentElement.style.overflow = "hidden";
    vClose.focus();
    return true;
  }
  function hideDoc() {
    if (viewer.hidden) return;
    viewer.hidden = true;
    setFrame("", "Manual");
    others().forEach((el) => el.inert = false);
    document.documentElement.style.overflow = "";
    const back = trigger && document.contains(trigger) ? trigger : qInput;
    back.focus({ preventScroll: true });
    trigger = null;
  }
  function openDoc(key, from, page) {
    trigger = from || document.activeElement;
    if (!showDoc(key, page)) return;
    history.pushState({ m: state.m, q: state.q, doc: key, page: page || 0 }, "", urlFor({ ...state, doc: key, page }));
    pushedDoc = true;
  }
  function closeDoc() {
    if (pushedDoc && history.state && history.state.doc) { history.back(); return; }
    history.replaceState({ m: state.m, q: state.q }, "", urlFor(state));
    hideDoc();
  }
  vClose.addEventListener("click", closeDoc);
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && !viewer.hidden) { e.preventDefault(); closeDoc(); return; }
    if (e.key === "/" && viewer.hidden && !e.metaKey && !e.ctrlKey && !e.altKey && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && !document.activeElement.isContentEditable) {
      e.preventDefault(); qInput.focus();
    }
  });

  /* ===== clicks: plain left clicks stay in the page; modified clicks open the real link ===== */
  document.getElementById("library").addEventListener("click", (e) => {
    const a = e.target.closest("[data-doc], [data-list], [data-clear]");
    if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    if (a.hasAttribute("data-clear")) {
      e.preventDefault();
      state.q = ""; qInput.value = "";
      history.replaceState({ m: state.m, q: "" }, "", urlFor(state));
      render(); focusView();
      return;
    }
    if (a.hasAttribute("data-doc")) { e.preventDefault(); openDoc(a.getAttribute("data-doc"), a, parseInt(a.getAttribute("data-page") || "0", 10)); return; }
    e.preventDefault();
    go(a.getAttribute("data-list"));
  });

  /* ===== live search across every module ===== */
  let t;
  qInput.addEventListener("input", () => {
    state.q = qInput.value;
    render();
    clearTimeout(t);
    t = setTimeout(() => history.replaceState({ m: state.m, q: clean(state.q) }, "", urlFor({ m: state.m, q: clean(state.q) })), 250);
  });
  qInput.addEventListener("keydown", (e) => {
    if (e.key === "Enter") { e.preventDefault(); const first = body.querySelector("a.lib-row"); if (first && clean(qInput.value)) first.focus(); }
  });

  window.addEventListener("popstate", (e) => {
    const s = e.state || readUrl();
    const nextM = s.m || "", nextQ = s.q || "";
    const changed = nextM !== state.m || nextQ !== clean(state.q);
    state = { m: nextM, q: nextQ };
    qInput.value = nextQ;
    if (s.doc) { if (viewer.hidden) showDoc(s.doc, s.page || 0); }
    else { hideDoc(); pushedDoc = false; }
    if (changed) { render(); if (!s.doc) focusView(); }
  });

  /* ===== first paint: a deep link opens its module, search or manual ===== */
  const first = readUrl();
  state = { m: first.m, q: first.q };
  qInput.value = first.q;
  history.replaceState({ m: first.m, q: first.q }, "", urlFor(state));
  render();
  if (first.doc && showDoc(first.doc, first.page)) { trigger = null; history.replaceState({ m: first.m, q: first.q, doc: first.doc, page: first.page }, "", urlFor({ ...state, doc: first.doc, page: first.page })); }
})();
</script>

<?php include 'footer.php'; ?>
</body>
</html>

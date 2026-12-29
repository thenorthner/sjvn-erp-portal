<?php
/* Site search: one box for the user manuals, notices, portal pages, web portals, holidays and, for a signed-in user,
   their DMS documents. Every source is filtered for the reader: staff notices only for a valid sign-in, DMS documents
   only through dms_search() (workspaces the user may read, then a per-document VIEW check), so nothing the user may not
   open is named here. The DMS part runs only while the DMS session is still within its idle time, so searching never
   ends a session; otherwise a link to Documents is shown. */
require __DIR__ . '/dms/bootstrap.php';   // session, $conn (db.php), DMS search and authorisation
require_once __DIR__ . '/partials/notices.php';
require_once __DIR__ . '/partials/i18n.php';
require __DIR__ . '/partials/manuals_data.php';
require_once __DIR__ . '/partials/manuals_search.php';
require __DIR__ . '/partials/portals_data.php';
require __DIR__ . '/partials/holidays.php';

$raw = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
$q = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $raw)), 0, 100);
$norm = static fn(string $s): string => trim((string) preg_replace('/[^\p{L}\p{M}\p{N}.]+/u', ' ', mb_strtolower(str_replace('&', ' and ', $s))));
$tokens = array_values(array_filter(explode(' ', $norm($q)), static fn($t) => mb_strlen($t) >= 1));
$searching = mb_strlen($q) >= 2 && $tokens;
$matches = static function (string $hay) use ($tokens, $norm): bool {
    $h = ' ' . $norm($hay) . ' ';
    foreach ($tokens as $t) { if (!str_contains($h, ' ' . $t)) return false; }   // each word must start a word: "lease" does not find "please"
    return true;
};
$staff = notices_staff($conn);

$res = ['manuals' => [], 'inside' => [], 'notices' => [], 'pages' => [], 'docs' => []];
$docsState = 'none';   // none | ok | signin | expired
if ($searching) {
    /* manuals: the library's own ranking (pdf.php) */
    $libTokens = array_values(array_filter(explode(' ', lib_norm($q)), 'strlen'));
    if ($libTokens) {
        $hit = fn($hay, $t) => strlen($t) <= 3 ? str_contains($hay, ' ' . $t) : str_contains($hay, $t);
        $phrase = ' ' . implode(' ', $libTokens);
        foreach ($libAll as $i => $d) {
            foreach ($libTokens as $t) { if (!$hit($d['hay'], $t)) continue 2; }
            $n = ' ' . lib_norm($d['name']) . ' ';
            $allIn = true;
            foreach ($libTokens as $t) { if (!$hit($n, $t)) { $allIn = false; break; } }
            $score = str_contains($n, $phrase) ? 0 : (str_contains($d['hay'], $phrase) ? 1 : (str_starts_with($n, ' ' . $libTokens[0]) ? 2 : ($allIn ? 3 : 4)));
            $res['manuals'][] = [$d, $score, $i];
        }
        usort($res['manuals'], fn($a, $b) => ($a[1] <=> $b[1]) ?: ($a[2] <=> $b[2]));
    }
    /* the words inside the manuals, page by page (manuals already found by name are not listed twice) */
    $named = [];
    foreach ($res['manuals'] as [$d]) { $named[$d['key']] = true; $named[$d['path']] = true; }
    foreach (manuals_text_search($conn, $q, $libAll, $fileOk, 20) as $x) {
        if (!isset($named[$x['doc']['key']]) && !isset($named[$x['doc']['path']])) $res['inside'][] = $x;
    }

    /* notices: live ones the reader may see */
    [$live] = notices_live($conn, $staff, 200);
    foreach ($live as $n) { if ($matches($n['title'] . ' ' . $n['body'] . ' ' . (NOTICE_CATEGORIES[$n['category']] ?? ''))) $res['notices'][] = $n; }

    /* portal pages, web portals and holidays */
    $pages = [
        ['index.php', t('nav.home', 'Home'), 'Home page of the SJVN ERP Portal', 'home start erp portal sjvn'],
        ['about.php', t('nav.about', 'About Us'), 'SJVN Limited and the ERP & IT Applications Division', 'about company division sap erp history'],
        ['pdf.php', t('nav.manuals', 'User Manuals'), 'Every SAP user manual, by module', 'manuals guides pdf sap library modules'],
        ['portal.php', t('nav.portals', 'Web Portals'), 'ESS, gate pass, SAC and BI dashboards', 'portals ess self service gate pass sac bi dashboard links'],
        ['calender.php', t('nav.calendar', 'Holiday Calendar'), 'Holidays of SJVN for ' . $HOLIDAY_YEAR, 'holiday holidays calendar leave off'],
        ['contact.php', t('nav.contact', 'Contact Us'), 'Phone and email of the ERP team', 'contact phone email helpdesk support address'],
        ['notices.php', t('nb.title', 'Notice board'), 'Circulars, ERP downtime and new manuals', 'notices notice circular circulars downtime announcements'],
        ['help.php', t('footer.help', 'Help'), 'Signing in, two-factor authentication and common questions', 'help faq questions sign in login 2fa authenticator otp'],
        ['feedback.php', t('footer.feedback', 'Feedback'), 'Tell the ERP team what to improve', 'feedback suggestion complaint'],
        ['website-policies.php', t('footer.policies', 'Website Policies'), 'Privacy, copyright, hyperlinking and terms', 'policy policies privacy copyright terms hyperlink accessibility'],
        ['sitemap.php', t('footer.sitemap', 'Sitemap'), 'Every page of the portal', 'sitemap pages'],
        ['archives.php', t('footer.archives', 'Archives'), 'Older content of the portal', 'archive archives old'],
        ['related-links.php', t('footer.related', 'Related Links'), 'Ministry of Power and other related sites', 'related links ministry power government'],
        ['dms.php', t('nav.dms', 'Documents (DMS)'), 'Your department\'s documents and folders', 'documents dms files folders upload department'],
        ['forgot_password.php', t('fp.title', 'Forgot password'), 'Get a link to set a new password', 'forgot password reset recover locked'],
    ];
    if ($staff) {
        $pages[] = ['profile.php', t('prof.title', 'My profile'), 'Your details, phone number and recent sign-ins', 'profile my account phone details activity sign in history'];
        $pages[] = ['security.php', t('sec.title', 'Account security'), 'Password, two-factor authentication and backup codes', 'security password change 2fa backup codes authenticator'];
    }
    foreach ($pages as [$href, $title, $line, $kw]) {
        if (is_file(__DIR__ . '/' . $href) && $matches("$title $line $kw")) $res['pages'][] = ['href' => $href, 'title' => $title, 'line' => $line, 'kind' => 'page', 'ext' => false];
    }
    foreach ($portals as [$name, $host, $href, , $line]) {
        if ($matches("$name $host $line portal")) $res['pages'][] = ['href' => $href, 'title' => $name, 'line' => $line, 'kind' => 'portal', 'ext' => true];
    }
    foreach ($HOLIDAYS as $date => $name) {
        if ($matches($name)) $res['pages'][] = ['href' => 'calender.php', 'title' => $name, 'line' => date('l, j F Y', strtotime($date)) . (($only = $holOnly($date)) ? ' · ' . $only : ''), 'kind' => 'holiday', 'ext' => false];
    }

    /* DMS documents: only through dms_search (permission-filtered), only while the DMS session is still live */
    if (empty($_SESSION['user_id'])) {
        $docsState = 'signin';
    } elseif (time() - (int) ($_SESSION['dms_last_seen'] ?? 0) > $DMS_CFG['idle_timeout_s'] || !$staff) {
        $docsState = 'expired';
    } elseif (($u = dms_current_user()) !== null) {
        $docsState = 'ok';
        $found = dms_search($u, $q);
        dms_audit('search', null, null, null, 'success', 'site search q=' . mb_substr($q, 0, 100) . ' hits=' . count($found));
        $res['docs'] = $found;
    }
}

$total = count($res['manuals']) + count($res['inside']) + count($res['notices']) + count($res['pages']) + count($res['docs']);
$sx = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$e = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
/* escaped text with the searched words in <mark> */
$hl = static function (string $text) use ($tokens): string {
    $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $words = array_filter($tokens, static fn($t) => mb_strlen($t) >= 2);
    if (!$words) return $safe;
    usort($words, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $re = '/(?<![\p{L}\p{M}\p{N}])(' . implode('|', array_map(static fn($w) => preg_quote(htmlspecialchars($w, ENT_QUOTES, 'UTF-8'), '/'), $words)) . ')/iu';
    return (string) preg_replace_callback($re, static fn($m) => '<mark>' . $m[1] . '</mark>', $safe);
};
$snippet = static function (string $body) use ($tokens): string {
    $flat = trim((string) preg_replace('/\s+/u', ' ', $body));
    $pos = 0;
    foreach ($tokens as $t) { $p = mb_stripos($flat, $t); if ($p !== false) { $pos = $p; break; } }
    $start = max(0, $pos - 60);
    $cut = mb_substr($flat, $start, 200);
    return ($start > 0 ? '…' : '') . $cut . (mb_strlen($flat) > $start + 200 ? '…' : '');
};
$manualHref = static function (array $d) use ($fileOk): array {
    if (lib_is_url($d['path'])) return [$d['path'], true];
    if ($d['path'] === '' || empty($fileOk[$d['key']])) return ['pdf.php?m=' . rawurlencode($d['mod']), false];
    if (lib_ext($d['path']) !== 'pdf') return [lib_file_url($d['path']), false];
    return ['pdf.php?doc=' . rawurlencode($d['key']), false];
};
$LIMIT = ['manuals' => 8, 'inside' => 5, 'notices' => 5, 'pages' => 8, 'docs' => 8];

$pageTitle    = $searching ? t('srch.title_q', 'Search') . ': ' . $q . ' | SJVN ERP Portal' : t('srch.page_title', 'Search | SJVN ERP Portal');
$pageDesc     = t('srch.page_desc', 'Search the SJVN ERP Portal: user manuals, notices, pages and your documents.');
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
$sections = [
    'manuals' => [t('srch.manuals', 'User manuals'), 'book-open'],
    'notices' => [t('srch.notices', 'Notices'), 'megaphone'],
    'pages'   => [t('srch.pages', 'Pages, portals and holidays'), 'file-text'],
    'docs'    => [t('srch.docs', 'Your documents'), 'folder-open'],
];
?>
<meta name="robots" content="noindex, follow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[t('srch.title_q', 'Search')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?php if ($searching): ?><?= $sx('srch.results_for', 'Results for') ?> <span class="srch__q">“<?= $e($q) ?>”</span><?php else: ?><?= $sx('srch.title', 'Search the portal') ?><?php endif; ?></h1>
      <form class="srch__form" role="search" action="search.php" method="get">
        <label class="sr-only" for="srch-q"><?= $sx('srch.label', 'Search the portal') ?></label>
        <span class="srch__ic" aria-hidden="true"><?= icon('search') ?></span>
        <input id="srch-q" name="q" type="search" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $sx('srch.ph', 'Manuals, notices, pages, documents') ?>" autocomplete="off" spellcheck="false"<?= $searching ? '' : ' autofocus' ?>>
        <?php if (i18n_lang() !== 'en'): ?><input type="hidden" name="lang" value="<?= $e(i18n_lang()) ?>"><?php endif; ?>
        <button class="btn btn--primary" type="submit"><?= $sx('search.submit', 'Search') ?></button>
      </form>
      <?php if ($searching): ?>
      <p class="srch__sum" role="status"><?= $total === 0 ? $sx('srch.none', 'Nothing found.') : $e($total) . ' ' . ($total === 1 ? $sx('srch.result', 'result') : $sx('srch.results', 'results')) ?>
        <?php if ($total): ?><span class="srch__jump"><?php foreach ($sections as $k => [$label]): $n = count($res[$k]) + ($k === 'manuals' ? count($res['inside']) : 0); if ($n): ?><a href="#s-<?= $k ?>"><?= $e($label) ?> <span class="num"><?= $n ?></span></a><?php endif; endforeach; ?></span><?php endif; ?></p>
      <?php elseif ($raw !== '' && mb_strlen($q) < 2): ?>
      <p class="srch__sum" role="status"><?= $sx('srch.short', 'Type at least 2 letters.') ?></p>
      <?php endif; ?>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $sx('srch.label', 'Search the portal') ?>">
    <div class="wrap srch">
      <?php if (!$searching): ?>
      <div class="srch__hint">
        <p><?= $sx('srch.hint', 'Search finds user manuals by name, module and the words inside them, live notices, portal pages, web portals and holidays. Signed in, it also finds the documents you are allowed to open in Documents (DMS).') ?></p>
        <p class="srch__try"><?= $sx('srch.try', 'Try') ?>
          <?php foreach (['asset', 'leave', 'gate pass', 'vendor invoice', 'holi'] as $ex): ?><a href="search.php?q=<?= rawurlencode($ex) ?>"><?= $e($ex) ?></a><?php endforeach; ?></p>
      </div>
      <?php else: ?>

      <?php if ($total === 0): ?>
      <div class="srch__hint">
        <p><?= $sx('srch.none_long', 'No manual, notice, page or document matches. Try a shorter or different word, such as “asset” or “leave”.') ?></p>
        <a class="btn btn--secondary" href="pdf.php"><?= $sx('srch.browse', 'Browse all manuals') ?></a>
      </div>
      <?php endif; ?>

      <?php if ($res['manuals'] || $res['inside']): $all = count($res['manuals']); ?>
      <section class="srch__grp" id="s-manuals" aria-labelledby="h-manuals">
        <h2 id="h-manuals"><?= icon('book-open') ?><?= $e($sections['manuals'][0]) ?> <span class="muted num"><?= $all + count($res['inside']) ?></span></h2>
        <?php if ($res['manuals']): ?>
        <ul class="srch__list">
          <?php foreach (array_slice($res['manuals'], 0, $LIMIT['manuals']) as [$d]): [$href, $ext] = $manualHref($d); ?>
          <li><a class="srch__row" href="<?= $e($href) ?>"<?= $ext ? ' target="_blank" rel="noopener"' : '' ?>>
            <span class="srch__t"><?= $hl($d['name']) ?></span>
            <span class="srch__m"><?= $hl($d['where']) ?><?= $ext ? ' · ' . $sx('srch.opens_new', 'opens in a new window') : '' ?></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
        <?php if ($all > $LIMIT['manuals']): ?><a class="link srch__more" href="pdf.php?q=<?= rawurlencode($q) ?>"><?= $sx('srch.all_manuals', 'See all') ?> <?= $all ?> <?= $sx('srch.in_library', 'in the manual library') ?></a><?php endif; ?>
        <?php endif; ?>
        <?php if ($res['inside']): ?>
        <h3 class="srch__sub"><?= $sx('srch.inside', 'Found inside manuals') ?></h3>
        <ul class="srch__list">
          <?php foreach (array_slice($res['inside'], 0, $LIMIT['inside']) as $x): $d = $x['doc']; $pg = $x['pages'][0]; ?>
          <li><a class="srch__row" href="pdf.php?doc=<?= rawurlencode($d['key']) ?>&amp;page=<?= (int) $pg['page'] ?>">
            <span class="srch__t"><?= $e($d['name']) ?></span>
            <span class="srch__m"><?= $e($d['where']) ?> · <?= $sx('srch.page', 'Page') ?> <?= (int) $pg['page'] ?><?= count($x['pages']) + $x['more'] > 1 ? ' · ' . (count($x['pages']) + $x['more'] - 1) . ' ' . (count($x['pages']) + $x['more'] - 1 === 1 ? $sx('srch.more_page', 'more page') : $sx('srch.more_pages', 'more pages')) : '' ?></span>
            <span class="srch__x"><?= $hl($pg['snippet']) ?></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($res['inside']) > $LIMIT['inside']): ?><a class="link srch__more" href="pdf.php?q=<?= rawurlencode($q) ?>"><?= $sx('srch.inside_all', 'See every page that mentions it, in the manual library') ?></a><?php endif; ?>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($res['notices']): ?>
      <section class="srch__grp" id="s-notices" aria-labelledby="h-notices">
        <h2 id="h-notices"><?= icon('megaphone') ?><?= $e($sections['notices'][0]) ?> <span class="muted num"><?= count($res['notices']) ?></span></h2>
        <ul class="srch__list">
          <?php foreach (array_slice($res['notices'], 0, $LIMIT['notices']) as $n): ?>
          <li><a class="srch__row" href="notices.php#n-<?= (int) $n['id'] ?>">
            <span class="srch__t"><?= $hl($n['title']) ?></span>
            <span class="srch__m"><?= $sx('nb.cat.' . $n['category'], NOTICE_CATEGORIES[$n['category']] ?? '') ?> · <?= $e(notices_date($n['publish_at'])) ?></span>
            <span class="srch__x"><?= $hl($snippet($n['body'])) ?></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($res['notices']) > $LIMIT['notices']): ?><a class="link srch__more" href="notices.php"><?= $sx('home.nb_all', 'All notices') ?></a><?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($res['pages']): $kindLabel = ['page' => t('srch.k_page', 'Page'), 'portal' => t('srch.k_portal', 'Web portal'), 'holiday' => t('srch.k_holiday', 'Holiday')]; ?>
      <section class="srch__grp" id="s-pages" aria-labelledby="h-pages">
        <h2 id="h-pages"><?= icon('file-text') ?><?= $e($sections['pages'][0]) ?> <span class="muted num"><?= count($res['pages']) ?></span></h2>
        <ul class="srch__list">
          <?php foreach (array_slice($res['pages'], 0, $LIMIT['pages']) as $p): ?>
          <li><a class="srch__row" href="<?= $e($p['href']) ?>"<?= $p['ext'] ? ' target="_blank" rel="noopener"' : '' ?>>
            <span class="srch__t"><?= $hl($p['title']) ?></span>
            <span class="srch__m"><?= $e($kindLabel[$p['kind']]) ?> · <?= $hl($p['line']) ?><?= $p['ext'] ? ' · ' . $sx('srch.opens_new', 'opens in a new window') : '' ?></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>

      <section class="srch__grp" id="s-docs" aria-labelledby="h-docs">
        <h2 id="h-docs"><?= icon('folder-open') ?><?= $e($sections['docs'][0]) ?><?php if ($res['docs']): ?> <span class="muted num"><?= count($res['docs']) >= 100 ? '100+' : count($res['docs']) ?></span><?php endif; ?></h2>
        <?php if ($docsState === 'signin'): ?>
        <p class="srch__note"><?= $sx('srch.docs_signin', 'Sign in to search the documents of your department as well.') ?> <a href="login.php"><?= $sx('login.crumb', 'Sign in') ?></a></p>
        <?php elseif ($docsState === 'expired'): ?>
        <p class="srch__note"><?= $sx('srch.docs_expired', 'Your Documents session has timed out. Open Documents to search your files.') ?> <a href="dms.php"><?= $sx('nav.dms', 'Documents (DMS)') ?></a></p>
        <?php elseif (!$res['docs']): ?>
        <p class="srch__note"><?= $sx('srch.docs_none', 'No document you can open matches.') ?></p>
        <?php else: ?>
        <ul class="srch__list">
          <?php foreach (array_slice($res['docs'], 0, $LIMIT['docs']) as $d): ?>
          <li><a class="srch__row" href="dms.php#ws=<?= $e($d['workspace_id']) ?>&amp;f=<?= $e($d['folder_id']) ?>&amp;d=<?= $e($d['id']) ?>">
            <span class="srch__t"><?= $hl($d['title'] ?: $d['name']) ?></span>
            <span class="srch__m"><?= $e($d['workspace']) ?> · <?= $e($d['folder_name']) ?><?= $d['doc_number'] ? ' · ' . $hl($d['doc_number']) : '' ?> · <?= $e(ucfirst($d['classification'])) ?></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($res['docs']) > $LIMIT['docs']): ?><a class="link srch__more" href="dms.php#v=search"><?= $sx('srch.docs_more', 'Search all your documents in Documents') ?></a><?php endif; ?>
        <?php endif; ?>
      </section>
      <?php endif; ?>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

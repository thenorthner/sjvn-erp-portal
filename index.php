<?php
/* type: software
   deal: hero collage, nav mega, close type, footer dark, rhythm surface-pairs, buttons pill, mark: the client's logo,
         palette white-link-blue (SJVN's own blue on a white page), type instrument, ground sky
   moments: word-highlight in #one-system
   screens: hero 1 · modules 1 · portals 1 · one-system 1 · holidays 1 · closing 1
   languages: English and Hindi (partials/i18n.php, lang/hi.php "home.*"); the English text below is the fallback. */
require_once __DIR__ . '/partials/i18n.php';
$hi = i18n_lang() === 'hi';
$tx = static fn(string $k, string $f = ''): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$pageTitle    = t('home.page_title', 'SJVN ERP Portal | SJVN Limited, Ministry of Power, Government of India');
$pageDesc     = t('home.page_desc', 'The Enterprise Resource Planning (ERP) portal of SJVN Limited, a Public Sector Undertaking under the Ministry of Power, Government of India: SAP user manuals, the ESS and gate pass portals and the holiday calendar.');
$pageKeywords = 'SJVN Limited, SJVN ERP Portal, SAP user manuals, Employee Self Service, ESS, gate pass, holiday calendar, Ministry of Power, Government of India';
$pageUpdated  = '2026-12-29';
$pageKey      = 'home';
$moments      = ['word-highlight'];
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/holidays.php';
include 'partials/format.php';
require_once __DIR__ . '/partials/notices.php';

date_default_timezone_set('Asia/Kolkata');
$today = new DateTimeImmutable('today');
$next  = null;
foreach ($HOLIDAYS as $d => $name) { if ($d >= $today->format('Y-m-d')) { $next = [$d, $name]; break; } }

$modules = [
    ['finance', 'SAP Finance', 'Assets, EMD, ledger, TDS, vendor invoices', 22, 'landmark'],
    ['hr', 'Human resource', 'Leave, medical, loans, PMS, transfers', 27, 'users'],
    ['opm', 'Plant maintenance', 'Preventive, breakdown and planned work', 21, 'wrench'],
    ['mm', 'Material management', 'Procurement, inventory, CAPEX stores', 3, 'package'],
    ['rehab', 'Resettlement and rehabilitation', 'R&R data entry and the R&R module', 2, 'house'],
    ['exemployees', 'Ex-employees', 'Pension, records and the retiree app', 1, 'id-card'],
    ['township', 'Township billing', 'Quarters, power and water bills', 1, 'building-2'],
    ['flcm', 'File life cycle', 'Paperless files and approvals in FLM', 1, 'files'],
];
$portals = [
    ['Employee Self Service', 'portal.sjvn.co.in', 'https://portal.sjvn.co.in:44300/irj/portal', 'sap', 'Leave, payslips, claims and your records'],
    ['Management SAC dashboard', 'sjvn.ap10.hcs.cloud.sap', 'https://sjvn.ap10.hcs.cloud.sap', 'sap', 'SAP Analytics Cloud for the management team'],
    ['BI dashboard', 'Office network only', 'http://10.10.237.79:8080/BOE/BI', 'sap', 'BusinessObjects reports, on the office network'],
    ['Gate pass', 'gatepass.sjvn.co.in', 'https://gatepass.sjvn.co.in', 'door-open', 'Visitor and material passes for project sites'],
    ['Ex-employee app', 'connect.sjvn.co.in', 'https://connect.sjvn.co.in', 'id-card', 'Pension and service records for retirees'],
];
?>
</head>
<body class="page-home">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="hero hero--collage" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text grid hero__grid">
      <div class="hero__text span-5">
        <?php if ($hi): ?>
        <h1 id="hero-h"><?= $tx('home.h1') ?></h1>
        <p class="hero__lead"><?= $tx('home.lead') ?></p>
        <?php else: ?>
        <h1 id="hero-h"><?= with_abbr('SAP') ?> manuals and portals for every SJVN employee</h1>
        <p class="hero__lead">The Enterprise Resource Planning (ERP) portal of SJVN Limited. Find the step-by-step guide for an SAP task, open Employee Self Service (ESS) or the gate pass, and check this year’s holidays.<?php abbr_seen('ERP', 'ESS'); ?></p>
        <?php endif; ?>
        <div class="btn-row">
          <a class="btn btn--primary" href="pdf.php"><?= $tx('home.cta_manuals', 'Open user manuals') ?><svg class="m-arrow" viewBox="0 0 12 12" aria-hidden="true"><path class="m-arrow__stem" d="M1 6h8"/><path class="m-arrow__head" d="M4.5 2.5 8 6l-3.5 3.5"/></svg></a>
          <a class="btn btn--secondary" href="login.php"><?= $tx('user.signin', 'Sign in') ?></a>
        </div>
        <p class="hero__proof"><?php if ($next): ?><?= $tx('home.next_holiday', 'Next holiday:') ?> <?= $tx('holiday.' . $next[1], $next[1]) ?>, <time datetime="<?= $next[0] ?>"><?= fmt_date($next[0]) ?></time><?php if ($only = $holOnly($next[0])): ?> (<?= $tx('holiday_for.' . $only, $only) ?>)<?php endif; ?><?= $tx('home.full_stop', '.') ?><?php else: ?><?= $tx('home.hol_list_a', 'The holiday list for') ?> <?= $HOLIDAY_YEAR ?> <?= $tx('home.hol_list_b', 'is on the') ?> <a href="calender.php"><?= $tx('home.hol_list_link', 'holiday calendar') ?></a><?= $tx('home.hol_list_end', '.') ?><?php endif; ?></p>
      </div>
      <div class="hero__art span-6 start-7" role="img" aria-label="<?= $tx('home.art_label', 'The SJVN ERP manual library open on SAP Finance, beside a sign-in confirmed with an authenticator code') ?>"<?= $hi ? ' lang="hi"' : '' ?>>
        <div class="ly-piece ly-piece--main d-win" aria-hidden="true"<?= $hi ? ' lang="en"' : '' ?>>
          <div class="d-win__bar"><span class="d-win__dots"><i></i><i></i><i></i></span><span>SJVN ERP · User manuals</span></div>
          <div class="d-win__body">
            <div class="d-side">
              <span class="is-on"><i></i>SAP Finance</span><span><i></i>Human resource</span><span><i></i>Material mgmt</span><span><i></i>Plant maintenance</span><span><i></i>Project system</span>
              <span class="d-side__label">Portals</span><span><i></i>ESS</span><span><i></i>Gate pass</span>
            </div>
            <div class="d-main">
              <div class="d-main__head"><div class="d-main__title">SAP Finance</div><span class="d-btn">22 manuals</span></div>
              <div class="d-search">Search <b>asset</b></div>
              <div class="d-tabs"><span class="is-on">All 22</span><span>Assets 6</span><span>EMD 3</span><span>TDS 2</span></div>
              <div class="d-rows">
                <div class="d-row"><span class="d-file">PDF</span><div><b>Asset create</b><small>Finance user manual</small></div><span class="d-chip d-chip--new">Opens here</span></div>
                <div class="d-row"><span class="d-file">PDF</span><div><b>Asset master</b><small>Finance user manual</small></div><span class="d-chip d-chip--new">Opens here</span></div>
                <div class="d-row"><span class="d-file">PDF</span><div><b>Asset under construction</b><small>Finance user manual</small></div><span class="d-chip d-chip--new">Opens here</span></div>
                <div class="d-row"><span class="d-file">PDF</span><div><b>CWIP to fixed asset transfer</b><small>Finance user manual</small></div><span class="d-chip d-chip--new">Opens here</span></div>
                <div class="d-row"><span class="d-file">PDF</span><div><b>Asset scrapping</b><small>Finance user manual</small></div><span class="d-chip d-chip--new">Opens here</span></div>
                <div class="d-row"><span class="d-file">PDF</span><div><b>Asset retirement</b><small>Finance user manual</small></div><span class="d-chip d-chip--new">Opens here</span></div>
              </div>
            </div>
          </div>
        </div>
        <div class="ly-piece ly-piece--note d-card" aria-hidden="true" data-ly-steps="700"<?= $hi ? ' lang="en"' : '' ?>>
          <div class="d-card__row"><div class="d-card__title">Signed in to SJVN ERP</div><span class="d-chip" data-step data-step-at="4">Verified</span></div>
          <div class="d-note__line" data-step><i>✓</i><span><b>Password</b> checked for your email</span></div>
          <div class="d-note__line" data-step><i>✓</i><span><b>6-digit code</b> from your authenticator</span></div>
          <div class="d-note__line" data-step><i>✓</i><span>Dashboard opened for <b>Finance</b></span></div>
        </div>
      </div>
    </div></div>
  </section>

<?php
  $nbConn = notices_conn();
  $nbStaff = notices_staff($nbConn);
  [$nbRows, $nbTotal] = notices_live($nbConn, $nbStaff, 4);
  $nbIcon = ['circular' => 'file-text', 'downtime' => 'wrench', 'manual' => 'book-open', 'general' => 'megaphone'];
  if ($nbRows): ?>
  <section class="section nb-home" id="notices" aria-labelledby="notices-h">
    <div class="wrap">
      <div class="section-head section-head--split">
        <div><h2 id="notices-h"><?= $tx('home.nb_h', 'Notices') ?> <span class="muted"><?= $tx('home.nb_h2', 'From the ERP & IT Applications Division.') ?></span></h2></div>
        <a class="link" href="notices.php"><?= $tx('home.nb_all', 'All notices') ?><?= $nbTotal > 4 ? ' (' . $nbTotal . ')' : '' ?></a>
      </div>
      <ul class="nb-home__grid">
        <?php foreach ($nbRows as $n): ?>
        <li>
          <a class="nb-card<?= $n['pinned'] ? ' is-pinned' : '' ?>" href="notices.php#n-<?= (int) $n['id'] ?>">
            <span class="nb-card__meta"><span class="nb-card__ic" aria-hidden="true"><?= icon($nbIcon[$n['category']] ?? 'megaphone') ?></span><?= $tx('nb.cat.' . $n['category'], NOTICE_CATEGORIES[$n['category']] ?? '') ?><span aria-hidden="true">·</span><time datetime="<?= htmlspecialchars(notices_fmt($n['publish_at'], 'c')) ?>"><?= htmlspecialchars(notices_date($n['publish_at'])) ?></time><?php if ($n['pinned']): ?><span class="nb-card__flag"><?= icon('pin') ?><span class="sr-only"><?= $tx('nb.pinned', 'Pinned') ?></span></span><?php elseif (notices_is_new($n['publish_at'])): ?><span class="nb-card__flag nb-card__flag--new"><?= $tx('nb.new', 'New') ?></span><?php endif; ?></span>
            <span class="nb-card__t"><?= htmlspecialchars($n['title']) ?></span>
            <span class="nb-card__x"><?= htmlspecialchars(mb_strimwidth(preg_replace('/\s+/u', ' ', $n['body']), 0, 150, '…', 'UTF-8')) ?></span>
          </a>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

  <section class="section" id="modules" aria-labelledby="modules-h">
    <div class="wrap">
      <div class="section-head section-head--split">
        <div><h2 id="modules-h"><?= $tx('home.modules_h', 'A manual for each SAP module.') ?> <span class="muted"><?= $tx('home.modules_h2', 'Every guide opens in the browser.') ?></span></h2></div>
        <a class="link" href="pdf.php"><?= $tx('home.modules_all', 'See all 20 modules') ?></a>
      </div>
      <div class="lib-grid">
        <?php foreach ($modules as [$key, $name, $line, $count, $ic]): ?>
        <a class="mod mod--tall" href="pdf.php?m=<?= $key ?>">
          <span class="ic-tile"><?= icon($ic) ?></span>
          <span class="mod__name"><?= $tx('home.mod.' . $key, $name) ?></span>
          <span class="mod__line"><?= $hi ? $tx('home.mod.' . $key . '.line', $line) : with_abbr($line) ?></span>
          <span class="mod__meta"><?= $count ?> <?= $count === 1 ? $tx('home.manual', 'manual') : $tx('home.manuals', 'manuals') ?></span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="section ground-surface" id="portals" aria-labelledby="portals-h">
    <div class="wrap grid grid--top">
      <div class="span-7">
        <h2 id="portals-h"><?= $tx('home.portals_h', 'The portals you sign in to every week') ?></h2>
        <div class="portal-rows">
          <?php foreach ($portals as [$name, $host, $href, $ic, $line]): ?>
          <a class="portal-row" href="<?= $href ?>" target="_blank" rel="noopener">
            <span class="portal-row__ic"><?= $ic === 'sap' ? logo_img('sap', '', 32) : icon($ic) ?></span>
            <span class="portal-row__txt"><b><?= $hi ? $tx('home.portal.' . $name, $name) : with_abbr($name) ?><span class="sr-only"> <?= $tx('nav.new_tab', '(opens in a new window)') ?></span></b><small><?= $tx('home.portal.' . $name . '.line', $line) ?></small></span>
            <span class="portal-row__host"><?= str_contains($host, '.') ? t_en(htmlspecialchars($host)) : $tx('home.portal.host.' . $host, $host) ?> <?= icon('arrow-up-right') ?></span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="span-5 photo photo--tall">
        <img src="assets/img/sjvn-hydro-800.jpg" srcset="assets/img/sjvn-hydro-800.jpg 800w, assets/img/sjvn-hydro.webp 866w" sizes="(max-width: 1023px) 100vw, 520px" width="866" height="649" alt="<?= $tx('photo.luhri_alt', 'Water rushing through the open spillway gates of a hydro power dam') ?>" loading="lazy" data-source="sjvn.nic.in" data-subject="SJVN hydro power" class="home-portals__img">
      </div>
    </div>
  </section>

  <section class="section statement" id="one-system" data-moment="word-highlight" aria-label="<?= $tx('home.one_label', 'One ERP for SJVN') ?>">
    <div class="wrap">
      <p class="t-label"><?= $tx('home.one_label', 'One ERP for SJVN') ?></p>
      <?php if ($hi): ?>
      <p class="mo-wh__text"><?= $tx('home.one_a') ?> <strong><?= $tx('home.one_strong') ?></strong> <?= $tx('home.one_b') ?></p>
      <?php else: ?>
      <p class="mo-wh__text">Finance, <?= with_abbr('HR') ?>, procurement, projects and plant maintenance work on the same SAP records, so an approval given in Shimla is the figure a <strong>project site</strong> sees, with no report to retype.</p>
      <?php endif; ?>
    </div>
  </section>

  <section class="section" id="holidays" aria-labelledby="holidays-h">
    <div class="wrap">
      <div class="section-head section-head--split">
        <div><h2 id="holidays-h"><?= $tx('home.hol_h_a', 'Holidays in') ?> <?= $HOLIDAY_YEAR ?><?= $tx('home.hol_h_b', '.') ?> <span class="muted"><?= $hi ? $tx('home.hol_count_a') . ' ' . count($HOLIDAYS) . $tx('home.hol_count_b') : count($HOLIDAYS) . ' on SJVN’s list.' ?></span></h2></div>
        <a class="link" href="calender.php"><?= $tx('home.hol_view', 'View holiday calendar') ?></a>
      </div>
      <ol class="hol-tiles">
        <?php foreach ($HOLIDAYS as $d => $name):
          $t = new DateTimeImmutable($d);
          $past = $t < $today;
          $isNext = $next && $next[0] === $d;
          $days = (int)$today->diff($t)->format('%r%a');
        ?>
        <li class="hol-tile<?= $past ? ' is-past' : '' ?><?= $isNext ? ' is-next' : '' ?>">
          <span class="hol-tile__day" aria-hidden="true"><?= $t->format('j') ?></span>
          <span class="hol-tile__mon"><time datetime="<?= $d ?>"><?= fmt_date($t) ?></time> · <?= $tx('day.' . $t->format('l'), $t->format('l')) ?></span>
          <span class="hol-tile__name"><?= $tx('holiday.' . $name, $name) ?><?php if ($past): ?><span class="sr-only"><?= $tx('home.passed', ', passed') ?></span><?php endif; ?><?php if ($only = $holOnly($d)): ?> <span class="hol-for hol-for--<?= $HOLIDAY_SCOPE[$d] ?>"><?= $tx('holiday_for.' . $only, $only) ?></span><?php endif; ?></span>
          <?php if ($isNext): ?><span class="hol-tile__when"><?= $days === 0 ? $tx('home.today', 'Today') : ($hi ? $days . ' ' . $tx('home.in_days') : 'In ' . $days . ($days === 1 ? ' day' : ' days')) ?></span><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ol>
    </div>
  </section>

  <section class="section ground-surface" id="about-sjvn" aria-labelledby="about-sjvn-h">
    <div class="wrap grid grid--top">
      <div class="span-6 home-about__text">
        <h2 id="about-sjvn-h"><?= $tx('home.about_h', 'About SJVN') ?></h2>
        <?php if ($hi): ?>
        <p class="t-lead"><?= $tx('home.about_lead') ?></p>
        <p><?= $tx('home.about_p') ?></p>
        <?php else: ?>
        <p class="t-lead">SJVN Limited is a Navratna Central Public Sector Enterprise (CPSE) under the administrative control of the Ministry of Power, Government of India. It was incorporated on 24.05.1988 as a joint venture of the Government of India and the Government of Himachal Pradesh, and is now a listed company.<?php abbr_seen('CPSE'); ?></p>
        <p><?= with_abbr('Its ERP and IT Applications Division runs the SAP system and this portal for staff across its offices and project sites.') ?></p>
        <?php endif; ?>
        <a class="link" href="about.php"><?= $tx('home.about_link', 'About SJVN and its ERP') ?></a>
      </div>
      <dl class="facts home-about__facts span-5 start-8">
        <div><dt><?= $tx('home.fact_status', 'Status') ?></dt><dd><?= $tx('home.fact_status_v', 'Navratna') ?></dd></div>
        <div><dt><?= $tx('home.fact_ministry', 'Administrative ministry') ?></dt><dd><?= $tx('home.fact_ministry_v', 'Power') ?></dd></div>
        <div><dt><?= $tx('home.fact_year', 'Year of incorporation') ?></dt><dd>1988</dd></div>
        <div><dt><?= $tx('home.fact_share', 'Government of India share') ?></dt><dd>55.00%</dd></div>
      </dl>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

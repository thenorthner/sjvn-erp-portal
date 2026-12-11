<?php
require_once __DIR__ . '/partials/session.php';
/* type: software · page: web portals
   screens: hero 1 (split: words, khab photograph) · portals 1 (six cards: five portals and help) · closing 1 */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('portals.page_title', 'Web Portals | SJVN ERP Portal | SJVN Limited');
$pageDesc     = 'Links to the web portals of SJVN Limited: Employee Self Service, the gate pass and ex-employee apps, the BI dashboard and the management SAC dashboard.';
$pageKeywords = 'SJVN web portals, Employee Self Service, ESS, gate pass, ex-employee app, SAP Analytics Cloud, BI dashboard, SJVN ERP Portal';
$pageUpdated  = '2026-12-10';
$pageKey      = 'portals';
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';

require __DIR__ . '/partials/portals_data.php';   /* $portals */
?>
</head>
<body class="page-portals">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <?php $crumbs = [['Web Portals']]; include 'partials/breadcrumb.php'; ?>
  <section class="hero hero--split" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text grid hero__grid">
      <div class="hero__text pt-hero span-5">
        <h1 id="hero-h">Every SJVN web portal, one click from here</h1>
        <p class="hero__lead"><?php abbr_seen('ESS'); ?>Employee Self Service (ESS), the gate pass and ex-employee apps, and the two <?= with_abbr('SAP') ?> dashboards. Each one opens in a new window.</p>
        <div class="btn-row">
          <a class="btn btn--primary" href="https://portal.sjvn.co.in:44300/irj/portal" target="_blank" rel="noopener">Open ESS<span class="sr-only"> (opens in a new window)</span><svg class="m-arrow" viewBox="0 0 12 12" aria-hidden="true"><path class="m-arrow__stem" d="M1 6h8"/><path class="m-arrow__head" d="M4.5 2.5 8 6l-3.5 3.5"/></svg></a>
          <a class="btn btn--secondary" href="#portals">See all five portals</a>
        </div>
        <dl class="hero-facts">
          <div><dt>SAP portals</dt><dd><?= with_abbr('ESS, SAC and BI') ?></dd></div>
          <div><dt>SJVN web apps</dt><dd>Gate pass, ex-employee app</dd></div>
          <div><dt>Office network only</dt><dd>BI dashboard</dd></div>
        </dl>
      </div>
      <div class="hero__media span-6 start-7">
        <img class="portals-hero__img" src="assets/img/sjvn-solar-800.jpg" srcset="assets/img/sjvn-solar-800.jpg 800w, assets/img/sjvn-solar.webp 1200w" sizes="(max-width: 1023px) 100vw, 640px" width="1200" height="813" alt="Rows of solar panels at a solar power plant" data-source="sjvn.nic.in" data-subject="SJVN solar power" fetchpriority="high">
      </div>
    </div></div>
  </section>

  <section class="section ground-surface" id="portals" aria-labelledby="portals-h">
    <div class="wrap">
      <div class="section-head section-head--split">
        <div><h2 id="portals-h">Five portals. <span class="muted">Three of them run on SAP.</span></h2></div>
        <a class="link" href="contact.php">Contact Us</a>
      </div>
      <div class="grid pt-grid">
        <?php foreach ($portals as [$name, $host, $href, $ic, $line, $intranet]): ?>
        <a class="card pt-card span-4" href="<?= $href ?>" target="_blank" rel="noopener">
          <span class="pt-card__top">
            <span class="pt-ic"><?= $ic === 'sap' ? logo_img('sap', '', 38) : icon($ic) ?></span>
            <span class="pt-meta"><?php if ($intranet): ?><span class="pill"><?= icon('lock') ?>Office network only</span><?php endif; ?><span class="pt-go"><?= icon('arrow-up-right') ?></span></span>
          </span>
          <h3><?= with_abbr($name) ?><span class="sr-only"> (opens in a new window)</span></h3>
          <p><?= htmlspecialchars($line) ?></p>
          <span class="pt-host"><?= htmlspecialchars($host) ?></span>
        </a>
        <?php endforeach; ?>
        <div class="card pt-help span-4">
          <span class="pt-card__top"><span class="pt-ic"><?= icon('circle-question-mark') ?></span></span>
          <h3>Help with a portal</h3>
          <p><?= with_abbr('BI needs the SJVN office network. ESS claim steps are in the HR manuals.') ?></p>
          <div class="pt-help__links">
            <a class="link" href="pdf.php?m=hr">Open the HR manuals</a>
            <a class="link pt-help__call" href="contact.php">Contact Us</a>
          </div>
        </div>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

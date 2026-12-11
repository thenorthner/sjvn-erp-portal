<?php
/* Related Links (DBIM v3 5.6; GIGW 3.0 5.1.12, 5.4.4; checklist 4 "Related Links"): websites related to SJVN
   Limited and the Government of India. Each opens in a new window and says so. A link to a non-government host
   gets the leave-site notice from assets/external-links.js; these are all government websites. */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('related.page_title', 'Related Links | SJVN ERP Portal');
$pageDesc     = 'Websites related to the SJVN ERP Portal: SJVN Limited, the Ministry of Power, the National Portal of India, MyGov and Digital India.';
$pageKeywords = 'SJVN related links, Ministry of Power, SJVN Limited, National Portal of India, MyGov, Digital India';
$pageKey      = 'related';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$gpNew = '<span class="sr-only"> (opens in a new window)</span>';
$gpGoExt = '<span class="gp-card__go" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M7 17 17 7"/><path d="M8 7h9v9"/></svg></span>';
$gpGo  = '<span class="gp-card__go" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg></span>';
/* name, URL, host as shown, one line on what it is */
$rlLinks = [
    ['SJVN Limited', 'https://sjvn.nic.in', 'sjvn.nic.in', 'The corporate website of SJVN Limited.'],
    ['Ministry of Power', 'https://powermin.gov.in', 'powermin.gov.in', 'The website of the Ministry of Power, Government of India.'],
    ['National Portal of India', 'https://www.india.gov.in', 'www.india.gov.in', 'The single window to information and services of the Government of India.'],
    ['MyGov', 'https://www.mygov.in', 'www.mygov.in', 'The citizen engagement platform of the Government of India.'],
    ['Digital India', 'https://www.digitalindia.gov.in', 'www.digitalindia.gov.in', 'The Digital India programme of the Government of India.'],
];
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('related.title', 'Related Links')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('related.title', 'Related Links') ?></h1>
      <p class="gp-lead"><?= $gpT('related.lead', 'Websites of SJVN Limited and the Government of India. Each one opens in a new window.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('related.title', 'Related Links') ?>">
    <div class="wrap grid gp-layout">
      <div class="gp-main gp-main--full">
        <section class="gp-sec" aria-labelledby="rl-gov-h">
          <h2 id="rl-gov-h"><?= $gpT('related.gov', 'SJVN and Government of India websites') ?></h2>
          <ul class="gp-cards gp-cards--3" role="list">
            <?php foreach ($rlLinks as [$name, $url, $host, $desc]): ?>
            <li>
              <a class="gp-card" href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener">
                <span class="gp-card__name"><?= htmlspecialchars($name) ?><?= $gpNew ?></span><?= $gpGoExt ?>
                <span class="gp-card__desc"><?= htmlspecialchars($desc) ?></span>
                <span class="gp-card__host"><?= htmlspecialchars($host) ?></span>
              </a>
            </li>
            <?php endforeach; ?>
          </ul>
        </section>

        <section class="gp-sec" aria-labelledby="rl-sjvn-h">
          <h2 id="rl-sjvn-h"><?= $gpT('related.apps', 'SJVN applications') ?></h2>
          <ul class="gp-cards gp-cards--3" role="list">
            <li><a class="gp-card" href="portal.php"><span class="gp-card__name"><?= $gpT('nav.portals', 'Web Portals') ?></span><?= $gpGo ?><span class="gp-card__desc">Employee self service, the gate pass, the ex-employee app and the SAP dashboards.</span></a></li>
          </ul>
          <p>Links to websites outside the Government of India and SJVN domains show a notice before you leave the portal. Read the <a href="website-policies.php#hyperlinking">hyperlinking policy</a>.</p>
        </section>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

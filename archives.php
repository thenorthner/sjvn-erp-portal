<?php
/* Archives (GIGW 3.0 5.1.8; DBIM v3 5.6, A.5.6(xi); checklist 4 "Archives"). The portal has no archived content
   yet: this page says so plainly, explains what will be archived and when (the Content Archival Policy), and
   points to the current content. When items expire they are listed here with their archival date. */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('archives.page_title', 'Archives | SJVN ERP Portal');
$pageDesc     = 'Archived content of the SJVN ERP Portal: superseded user manuals, past holiday calendars and expired notices, each with its archival date.';
$pageKeywords = 'SJVN ERP archives, archived manuals, past holiday calendar, content archival policy';
$pageKey      = 'archives';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$gpGo  = '<span class="gp-card__go" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg></span>';
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('archives.title', 'Archives')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('archives.title', 'Archives') ?></h1>
      <p class="gp-lead"><?= $gpT('archives.lead', 'Content that has expired or been replaced, kept here for reference with the date it was archived.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('archives.title', 'Archives') ?>">
    <div class="wrap grid gp-layout">
      <div class="gp-main gp-main--full">
        <section class="gp-sec" aria-labelledby="arch-now-h">
          <h2 id="arch-now-h"><?= $gpT('archives.none_h', 'No archived content yet') ?></h2>
          <div class="gp-note">
            <p>There is no archived content on the portal at present. Every user manual, portal link and holiday on the portal today is current.</p>
          </div>
          <p>Under the <a href="website-policies.php#content-archival">content archival policy</a>, these items will be listed here, each with the date on which it was archived:</p>
          <ul>
            <li>user manuals that have been replaced by a newer version, with their version and release date;</li>
            <li>holiday calendars of past years, after the year ends;</li>
            <li>notices and circulars, after their expiry date.</li>
          </ul>
        </section>

        <section class="gp-sec" aria-labelledby="arch-current-h">
          <h2 id="arch-current-h"><?= $gpT('archives.current_h', 'Current content') ?></h2>
          <ul class="gp-cards" role="list">
            <li><a class="gp-card" href="pdf.php"><span class="gp-card__name"><?= $gpT('nav.manuals', 'User Manuals') ?></span><?= $gpGo ?><span class="gp-card__desc">Step-by-step guides for 20 SAP modules, from finance to plant maintenance.</span></a></li>
            <li><a class="gp-card" href="calender.php"><span class="gp-card__name"><?= $gpT('nav.calendar', 'Holiday Calendar') ?></span><?= $gpGo ?><span class="gp-card__desc">This year's holidays at SJVN, as a list and month by month.</span></a></li>
          </ul>
        </section>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

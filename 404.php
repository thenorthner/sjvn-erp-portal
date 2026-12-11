<?php
/* Page not found: shown for any address that does not exist (Apache ErrorDocument / Nginx error_page, see .htaccess
   and docs/deploy-web-server.md). Status 404, not indexed, no detail about the server or the address asked for. */
http_response_code(404);
require_once __DIR__ . '/partials/i18n.php';
$pageTitle    = t('err404.page_title', 'Page not found | SJVN ERP Portal');
$pageDesc     = t('err404.page_desc', 'The page you asked for is not on the SJVN ERP Portal.');
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include __DIR__ . '/partials/head.php';
include __DIR__ . '/partials/icons.php';
$ex = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include __DIR__ . '/header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner err" aria-labelledby="page-h">
    <div class="wrap">
      <p class="err__code" aria-hidden="true">404</p>
      <h1 id="page-h"><?= $ex('err404.title', 'Page not found') ?></h1>
      <p class="gp-lead"><?= $ex('err404.lead', 'The address may be mistyped, or the page has moved. These pages may help.') ?></p>
      <form class="err__search" action="search.php" method="get" role="search">
        <label class="sr-only" for="err-q"><?= $ex('err404.search', 'Search the portal') ?></label>
        <input id="err-q" name="q" type="search" placeholder="<?= $ex('err404.search', 'Search the portal') ?>">
        <button class="btn btn--primary" type="submit"><?= $ex('err404.search_btn', 'Search') ?></button>
      </form>
      <ul class="err__links">
        <li><a href="index.php"><?= icon('house') ?><?= $ex('err404.home', 'Home') ?></a></li>
        <li><a href="pdf.php"><?= icon('book-open') ?><?= $ex('err404.manuals', 'User manuals') ?></a></li>
        <li><a href="portal.php"><?= icon('layout-dashboard') ?><?= $ex('err404.portals', 'Web portals') ?></a></li>
        <li><a href="sitemap.php"><?= icon('list') ?><?= $ex('err404.sitemap', 'Sitemap') ?></a></li>
        <li><a href="contact.php"><?= icon('mail') ?><?= $ex('err404.contact', 'Contact us') ?></a></li>
      </ul>
    </div>
  </section>
</main>
<?php include __DIR__ . '/footer.php'; ?>
</body>
</html>

<?php
/* Sitemap (DBIM v3 5.6; GIGW 3.0 5.1.18(i), 5.2.31; checklist 4 "Sitemap"): every page of the portal, grouped,
   in a hierarchy of at least two levels (section -> page -> manual module or page section). */
require_once __DIR__ . '/partials/i18n.php';   /* English / Hindi (lang/hi.php "sitemap.*") */
$hi = i18n_lang() === 'hi';
$pageTitle    = t('sitemap.page_title', 'Sitemap | SJVN ERP Portal');
$pageDesc     = t('sitemap.page_desc', 'Every page of the SJVN ERP Portal in one list: user manuals by module, web portals, the holiday calendar, help and website policies.');
$pageKeywords = 'SJVN ERP sitemap, site map, user manuals, web portals, holiday calendar, help, website policies';
$pageKey      = 'sitemap';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$gpNew = '<span class="sr-only"> ' . $gpT('footer.new_window', '(opens in a new window)') . '</span>';
$gpExt = '<svg class="gp-ext" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>';

/* the 20 manual modules of the library (pdf.php), each with its deep link ?m= */
$smModules = [
    'exemployees' => 'User manual for ex-employees', 'ess' => 'Employee self service', 'finance' => 'Finance',
    'hr' => 'Human resource', 'mm' => 'Material management', 'opm' => 'Operation and plant maintenance',
    'rehab' => 'Resettlement and rehabilitation', 'project' => 'Project system', 'township' => 'Township billing',
    'flcm' => 'File life cycle management', 'clip' => 'CLIP portal', 'billing' => 'Commercial billing',
    'sd' => 'Sales and distribution', 'srm' => 'SRM', 'vits' => 'Vendor invoice tracking system',
    'legal' => 'Litigation management', 'mdcc' => 'Material dispatch clearance', 'primavera' => 'Primavera',
    'csi' => 'Customer satisfaction index', 'edms' => 'Engineering drawing system',
];
$smPortals = [
    ['Employee self service', 'https://portal.sjvn.co.in:44300/irj/portal'],
    ['Management SAC dashboard', 'https://sjvn.ap10.hcs.cloud.sap'],
    ['BI dashboard (office network only)', 'http://10.10.237.79:8080/BOE/BI'],
    ['Gate pass', 'https://gatepass.sjvn.co.in'],
    ['Ex-employee app', 'https://connect.sjvn.co.in'],
];
$smHasSearch = is_file(__DIR__ . '/search.php');
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('sitemap.title', 'Sitemap')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('sitemap.title', 'Sitemap') ?></h1>
      <p class="gp-lead"><?= $gpT('sitemap.lead', 'Every page of the SJVN ERP Portal, grouped by section. Links marked with an arrow open another website in a new window.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('sitemap.title', 'Sitemap') ?>">
    <div class="wrap grid gp-layout">
      <div class="gp-main gp-main--full">
        <ul class="gp-map">
          <li>
            <h2><a href="index.php"><?= $gpT('nav.home', 'Home') ?></a></h2>
            <ul>
              <li><a href="index.php#modules"><?= $gpT('sitemap.home_modules', 'Manuals for each SAP module') ?></a></li>
              <li><a href="index.php#portals"><?= $gpT('sitemap.home_portals', 'Portals you sign in to') ?></a></li>
              <li><a href="index.php#holidays"><?= $gpT('sitemap.home_holidays', 'Holidays this year') ?></a></li>
              <?php if ($smHasSearch): ?><li><a href="search.php"><?= $gpT('search.title', 'Search') ?></a></li><?php endif; ?>
            </ul>
          </li>
          <li>
            <h2><a href="about.php"><?= $gpT('nav.about', 'About Us') ?></a></h2>
            <ul>
              <li><a href="about.php#company"><?= $gpT('sitemap.about_company', 'SJVN Limited') ?></a></li>
              <li><a href="about.php#erp"><?= $gpT('sitemap.about_erp', 'The ERP system') ?></a></li>
              <li><a href="about.php#benefits"><?= $gpT('sitemap.about_benefits', 'Benefits of the ERP') ?></a></li>
              <li><a href="about.php#automation"><?= $gpT('sitemap.about_automation', 'Business process automation') ?></a></li>
            </ul>
          </li>
          <li>
            <h2><a href="portal.php"><?= $gpT('nav.portals', 'Web Portals') ?></a></h2>
            <ul>
              <?php foreach ($smPortals as [$name, $url]): ?>
              <li><a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener"><?= $gpT('sitemap.portal.' . $name, $name) ?><?= $gpNew ?><?= $gpExt ?></a></li>
              <?php endforeach; ?>
            </ul>
          </li>
          <li>
            <h2><a href="pdf.php"><?= $gpT('nav.manuals', 'User Manuals') ?></a></h2>
            <ul>
              <?php foreach ($smModules as $key => $name): ?>
              <li><a href="pdf.php?m=<?= $key ?>"><?= $gpT('sitemap.mod.' . $key, $name) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </li>
          <li>
            <h2><a href="calender.php"><?= $gpT('nav.calendar', 'Holiday Calendar') ?></a></h2>
            <ul>
              <li><a href="calender.php#list"><?= $gpT('sitemap.cal_list', 'Holiday list') ?></a></li>
              <li><a href="calender.php#year"><?= $gpT('sitemap.cal_year', 'The year, month by month') ?></a></li>
            </ul>
            <h2 class="gp-map__second"><a href="contact.php"><?= $gpT('nav.contact', 'Contact Us') ?></a></h2>
            <ul>
              <li><a href="feedback.php"><?= $gpT('feedback.title', 'Feedback') ?></a></li>
              <li><a href="related-links.php"><?= $gpT('related.title', 'Related Links') ?></a></li>
            </ul>
          </li>
          <li>
            <h2><a href="login.php"><?= $gpT('user.signin', 'Sign in') ?></a></h2>
            <ul>
              <li><a href="user_dashboard.php"><?= $gpT('sitemap.user_dash', 'Your dashboard') ?></a> <span class="gp-map__note"><?= $gpT('sitemap.after_signin', '(after you sign in)') ?></span></li>
              <li><a href="admin_dashboard.php"><?= $gpT('sitemap.admin_dash', 'Administration') ?></a> <span class="gp-map__note"><?= $gpT('sitemap.admins_only', '(administrators only)') ?></span></li>
              <?php if (is_file(__DIR__ . '/dms.php')): ?>
              <li><a href="dms.php"><?= $gpT('sitemap.dms', 'Documents') ?></a> <span class="gp-map__note"><?= $gpT('sitemap.after_signin', '(after you sign in)') ?></span></li>
              <li><a href="dms_admin.php"><?= $gpT('sitemap.dms_admin', 'Document administration') ?></a> <span class="gp-map__note"><?= $gpT('sitemap.dms_admins', '(Super Admins and Project Admins)') ?></span></li>
              <li><a href="dms_audit.php"><?= $gpT('sitemap.dms_audit', 'Document audit log') ?></a> <span class="gp-map__note"><?= $gpT('sitemap.authorised_only', '(authorised roles only)') ?></span></li>
              <?php endif; ?>
            </ul>
          </li>
          <li>
            <h2><a href="help.php"><?= $gpT('help.title', 'Help') ?></a></h2>
            <ul>
              <li><a href="help.php#accessibility"><?= $gpT('help.toc.accessibility', 'Accessibility features') ?></a></li>
              <li><a href="help.php#screen-reader"><?= $gpT('help.toc.screen_reader', 'Screen reader access') ?></a></li>
              <li><a href="help.php#text-size"><?= $gpT('help.toc.text_size', 'Changing the text size') ?></a></li>
              <li><a href="help.php#pdf"><?= $gpT('help.toc.pdf', 'Opening PDF files') ?></a></li>
              <li><a href="help.php#languages"><?= $gpT('help.toc.languages', 'Languages') ?></a></li>
              <li><a href="help.php#faq"><?= $gpT('help.toc.faq', 'Frequently asked questions') ?></a></li>
              <li><a href="help.php#credits"><?= $gpT('help.toc.credits', 'Image credits') ?></a></li>
            </ul>
          </li>
          <li>
            <h2><a href="website-policies.php"><?= $gpT('policies.title', 'Website Policies') ?></a></h2>
            <ul>
              <li><a href="website-policies.php#copyright"><?= $gpT('policies.toc.copyright', 'Copyright policy') ?></a></li>
              <li><a href="website-policies.php#hyperlinking"><?= $gpT('policies.toc.hyperlinking', 'Hyperlinking policy') ?></a></li>
              <li><a href="website-policies.php#privacy"><?= $gpT('policies.toc.privacy', 'Privacy policy') ?></a></li>
              <li><a href="website-policies.php#terms"><?= $gpT('policies.toc.terms', 'Terms and conditions') ?></a></li>
              <li><a href="website-policies.php#accessibility"><?= $gpT('policies.toc.accessibility', 'Accessibility statement') ?></a></li>
              <li><a href="website-policies.php#content-archival"><?= $gpT('policies.toc.archival', 'Content archival policy') ?></a></li>
              <li><a href="website-policies.php#content-review"><?= $gpT('policies.toc.review', 'Content review policy') ?></a></li>
              <li><a href="website-policies.php#contingency"><?= $gpT('policies.toc.contingency', 'Contingency management plan') ?></a></li>
              <li><a href="website-policies.php#security"><?= $gpT('policies.toc.security', 'Security policy') ?></a></li>
            </ul>
          </li>
          <li>
            <h2><?= $gpT('sitemap.more', 'More') ?></h2>
            <ul>
              <li><a href="archives.php"><?= $gpT('archives.title', 'Archives') ?></a></li>
              <li><a href="cookie-settings.php"><?= $gpT('cookies.title', 'Cookie Settings') ?></a></li>
              <li><a href="sitemap.php" aria-current="page"><?= $gpT('sitemap.title', 'Sitemap') ?></a></li>
            </ul>
          </li>
        </ul>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

<?php
require_once __DIR__ . '/partials/session.php';
/* type: software
   deal: hero split, nav mega, close type, footer dark, rhythm surface-pairs, buttons pill, mark: the client's logo,
         palette white-link-blue, type instrument, ground sky
   moments: counter-rolls on the company figures (the last row of #company)
   screens: hero 1 · company 1 · erp 1 · benefits 2 · automation 1 · closing 1 */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('about.page_title', 'About Us | SJVN ERP Portal | SJVN Limited');
$pageDesc     = 'SJVN Limited, a Navratna Central Public Sector Enterprise under the Ministry of Power, Government of India, and the SAP ERP that runs its finance, HR, procurement and projects: what it does and the 15 processes it automates.';
$pageKeywords = 'About SJVN Limited, Navratna CPSE, Ministry of Power, SAP ERP, business process automation, shareholding, SJVN ERP Portal';
$pageUpdated  = '2026-12-10';
$pageKey      = 'about';
$moments      = ['counter-rolls'];
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';

$shares = [
    ['Government of India', '55.00%', 55.00],
    ['Government of Himachal Pradesh', '26.85%', 26.85],
    ['Public', '18.15%', 18.15],
];
$figures = [
    ['Paid-up capital, in crore', '₹3,929.80'],
    ['Authorised capital, in crore', '₹7,000'],
    ['Net worth on 31.03.2025, in crore', '₹14,282.10'],
    ['Year of incorporation', '1988'],
];
$benefits = [
    ['chart-line', 'Effective and faster decision making', [
        ['Real-time data.', 'Up-to-date information from every department on a single platform.'],
        ['One information system.', 'All business data in one place, with no delays from manual reports.'],
        ['Accurate data.', 'Automated processes reduce human error, so the information is reliable.'],
    ]],
    ['clock', 'Shorter work life cycle', [
        ['Process automation.', 'Routine, repetitive tasks run in the system, cutting manual effort and processing time.'],
        ['Standard workflows.', 'Predefined workflows get activities done faster, with fewer delays.'],
        ['No duplicate work.', 'Data is entered once and repeated tasks drop away in a single system.'],
    ]],
    ['eye', 'Transparency and accountability', [
        ['Single source of truth.', 'Central data keeps information consistent across departments.'],
        ['Real-time visibility.', 'Every transaction and process can be viewed and tracked as it happens.'],
        ['Standard reports.', 'System-generated reports add clarity and leave no room for manual changes.'],
    ]],
    ['smile', 'Employee morale, collaboration and productivity', [
        ['Easy to use.', 'A clear, intuitive interface reduces work stress and builds confidence.'],
        ['Less manual work.', 'With repetitive tasks automated, staff focus on work that adds value.'],
        ['More job satisfaction.', 'Faster processes, fewer errors and smoother workflows lift morale.'],
    ]],
    ['network', 'Better business process interface and collaboration', [
        ['Simple interface.', 'A well-structured screen for each process, easy to understand and operate.'],
        ['Standard processes.', 'The same defined workflow in every department.'],
        ['Real-time collaboration.', 'Departments share information instantly and act on it faster.'],
    ]],
    ['hand-heart', 'Serving retirees (ex-employees)', [
        ['Pension in one place.', 'Pension, gratuity and other post-retirement benefits managed on one platform.'],
        ['Records online.', 'Retirees view their service history, pension details and payment statements.'],
        ['Clear payments.', 'Calculations, deductions and payment status are visible, which builds trust.'],
    ]],
    ['cog', 'Office automation', [
        ['Less manual work.', 'Fewer repetitive, time-consuming tasks, and fewer errors.'],
        ['Faster execution.', 'Automated workflows speed up daily office work and approvals.'],
        ['Standard procedures.', 'Uniform digital workflows keep every department consistent.'],
    ]],
    ['landmark', 'E-governance and Digital India', [
        ['Digital governance.', 'Administrative and operational processes run digitally, transparently and efficiently.'],
        ['Paperless operations.', 'Automated workflows replace physical files and support a paperless office.'],
        ['Better service delivery.', 'Digital processes give faster, accurate, citizen-centric service.'],
    ]],
];
/* a phone shows each card's three lead-ins as one line ("Real-time data, one information system, accurate data.") */
function short_points(array $points): string {
    $leads = array_map(fn($p) => rtrim($p[0], '.'), $points);
    foreach ($leads as $i => $l) { if ($i) $leads[$i] = lcfirst($l); }
    return implode(', ', $leads) . '.';
}
/* name, icon, link (or ''), what the link opens */
$processes = [
    ['HR', 'users', 'pdf.php?m=hr', 'User manuals'],
    ['Finance', 'coins', 'pdf.php?m=finance', 'User manuals'],
    ['ESS', 'id-card', 'pdf.php?m=ess', 'User manuals'],
    ['Quality', 'shield-check', '', ''],
    ['PM / PO', 'wrench', 'pdf.php?m=opm', 'User manuals'],
    ['E-Office', 'file-text', '', ''],
    ['Township billing', 'house', 'pdf.php?m=township', 'User manuals'],
    ['Commercial billing', 'receipt', 'pdf.php?m=billing', 'User manuals'],
    ['E-vendor portal', 'handshake', '', ''],
    ['Material management', 'package', 'pdf.php?m=mm', 'User manuals'],
    ['E-tendering', 'file-check', '', ''],
    ['Work life cycle procurement', 'workflow', '', ''],
    ['Management dashboard', 'layout-dashboard', 'https://sjvn.ap10.hcs.cloud.sap', 'SAC dashboard'],
    ['Project system and monitoring', 'gauge', 'pdf.php?m=project', 'User manuals'],
    ['Paperless working through FLM', 'folder-open', 'pdf.php?m=flcm', 'User manuals'],
];
$arrow = '<svg class="m-arrow" viewBox="0 0 12 12" aria-hidden="true"><path class="m-arrow__stem" d="M1 6h8"/><path class="m-arrow__head" d="M4.5 2.5 8 6l-3.5 3.5"/></svg>';
?>
</head>
<body class="page-about">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <?php $crumbs = [['About Us']]; include 'partials/breadcrumb.php'; ?>
  <section class="hero hero--split about-hero" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text grid hero__grid">
      <div class="hero__text span-5">
        <h1 id="hero-h">One <?= with_abbr('SAP ERP') ?> for all of SJVN</h1>
        <p class="hero__lead"><?= with_abbr('SJVN Limited runs finance, HR, procurement, projects and operations on one SAP ERP. Here is the company, what the ERP does for staff and retirees, and the 15 business processes it automates.') ?></p>
        <div class="btn-row">
          <a class="btn btn--primary" href="pdf.php">Open user manuals<?= $arrow ?></a>
          <a class="btn btn--secondary" href="portal.php">Open web portals</a>
        </div>
        <nav class="toc" aria-label="On this page">
          <p class="t-label muted">On this page</p>
          <ul>
            <li><a href="#company">Company overview</a></li>
            <li><a href="#erp">The ERP system</a></li>
            <li><a href="#benefits">Benefits</a></li>
            <li><a href="#automation">Process automation</a></li>
          </ul>
        </nav>
      </div>
      <div class="hero__media span-6 start-7">
        <img src="assets/img/luhri-800.jpg" srcset="assets/img/luhri-800.jpg 800w, assets/img/luhri-1600.webp 1600w" sizes="(max-width: 1023px) 100vw, 628px" width="1600" height="1200" alt="The diversion tunnel inlet of SJVN’s Luhri hydro project on the Satluj near Rampur, with site cabins and a road above the river" fetchpriority="high" data-source="stand-in" data-subject="Luhri hydro project">
      </div>
    </div></div>
  </section>

  <section class="section ground-surface g2m" id="company" aria-labelledby="company-h">
    <div class="wrap company">
      <div class="group company__a">
        <div class="section-head">
          <h2 id="company-h">SJVN Limited, a Navratna company under the Ministry of Power</h2>
        </div>
        <div class="company__text">
          <p class="t-lead"><?php abbr_seen('CPSE'); ?>SJVN Limited is a Navratna central public sector enterprise (CPSE) under the administrative control of the Ministry of Power, Government of India. It was incorporated on <time datetime="1988-05-24"><?= fmt_date('1988-05-24') ?></time> as a joint venture of the Government of India and the Government of Himachal Pradesh.</p>
          <p class="muted"><?= with_abbr('SJVN is now a listed company. Its ERP and IT Applications Division runs the SAP system and this portal for staff across its offices and project sites.') ?></p>
        </div>
      </div>
      <div class="group company__b">
        <div class="share">
          <h3 id="share-h">Shareholding</h3>
          <div class="share__bar" aria-hidden="true">
            <?php foreach ($shares as $i => [, , $w]): ?><span class="s<?= $i + 1 ?>" style="--w: <?= $w ?>"></span><?php endforeach; ?>
          </div>
          <dl class="share__list" aria-labelledby="share-h">
            <?php foreach ($shares as $i => [$who, $pct]): ?>
            <div class="s<?= $i + 1 ?>"><i aria-hidden="true"></i><dt><?= htmlspecialchars($who) ?></dt><dd><?= $pct ?></dd></div>
            <?php endforeach; ?>
          </dl>
        </div>
        <dl class="facts facts--4" data-moment="counter-rolls">
          <?php foreach ($figures as [$label, $value]): ?>
          <div><dt><?= htmlspecialchars($label) ?></dt><dd data-count><?= $value ?></dd></div>
          <?php endforeach; ?>
        </dl>
      </div>
    </div>
  </section>

  <section class="section" id="erp" aria-labelledby="erp-h">
    <div class="wrap grid grid--top">
      <div class="span-6 erp__text">
        <h2 id="erp-h">The ERP system: people, processes and data on one platform</h2>
        <p class="t-lead">At SJVN the ERP is the backbone of digital operations. Finance, HR, procurement, projects and operations work in one system, so information flows across the organisation without being typed in twice.</p>
        <p>Real-time figures and automated workflows help management make informed decisions, improve efficiency and strengthen transparency. Less depends on manual work, the data is reliable, and every step has an owner, which builds a culture of accountability and performance.</p>
        <div class="erp__depts">
          <h3>Departments on the one system</h3>
          <ul>
            <li class="pill">Finance</li><li class="pill">Human resource</li><li class="pill">Procurement</li><li class="pill">Projects</li><li class="pill">Operations</li>
          </ul>
        </div>
        <a class="link" href="#automation">See the 15 automated processes</a>
      </div>
      <div class="span-5 start-8 photo photo--tall">
        <img class="about-erp__img" src="assets/img/khab-800.jpg" srcset="assets/img/khab-800.jpg 800w, assets/img/khab-1600.webp 1600w" sizes="(max-width: 1023px) 100vw, 520px" width="1600" height="900" alt="The Satluj and Spiti rivers meeting in the rock gorge at Khab, with a steel truss bridge across" loading="lazy" data-source="stand-in" data-subject="Satluj valley at Khab">
      </div>
    </div>
  </section>

  <section class="section ground-surface g2" id="benefits" aria-labelledby="benefits-h">
    <div class="wrap">
      <div class="group">
        <div class="section-head section-head--split">
          <div><h2 id="benefits-h">Eight benefits of the ERP. <span class="muted">From faster decisions to Digital India.</span></h2></div>
        </div>
        <div class="grid">
          <?php foreach (array_slice($benefits, 0, 4) as [$ic, $title, $points]): ?>
          <article class="card benefit m-nolift span-3">
            <span class="ic-tile"><?= icon($ic) ?></span>
            <h3><?= htmlspecialchars($title) ?></h3>
            <ul class="checks">
              <?php foreach ($points as [$lead, $text]): ?><li><span><b><?= htmlspecialchars($lead) ?></b> <?= htmlspecialchars($text) ?></span></li><?php endforeach; ?>
            </ul>
            <p class="benefit__short"><?= htmlspecialchars(short_points($points)) ?></p>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="grid">
        <?php foreach (array_slice($benefits, 4) as [$ic, $title, $points]): ?>
        <article class="card benefit m-nolift span-3">
          <span class="ic-tile"><?= icon($ic) ?></span>
          <h3><?= htmlspecialchars($title) ?></h3>
          <ul class="checks">
            <?php foreach ($points as [$lead, $text]): ?><li><span><b><?= htmlspecialchars($lead) ?></b> <?= htmlspecialchars($text) ?></span></li><?php endforeach; ?>
          </ul>
          <p class="benefit__short"><?= htmlspecialchars(short_points($points)) ?></p>
        </article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="section" id="automation" aria-labelledby="automation-h">
    <div class="wrap">
      <div class="section-head section-head--split">
        <div><h2 id="automation-h">Business process automation in 15 areas. <span class="muted">Faster, paperless work.</span></h2></div>
        <a class="link" href="pdf.php">Browse all user manuals</a>
      </div>
      <ul class="bpa-grid">
        <?php foreach ($processes as [$name, $ic, $href, $go]):
          $ext = str_starts_with($href, 'http'); ?>
        <li>
          <?php if ($href): ?>
          <a class="bpa" href="<?= htmlspecialchars($href) ?>"<?= $ext ? ' target="_blank" rel="noopener"' : '' ?>>
            <span class="ic-tile"><?= icon($ic) ?></span>
            <span class="bpa__name"><?= with_abbr($name) ?></span>
            <span class="bpa__go"><span><?= with_abbr($go) ?><?= $ext ? '<span class="sr-only"> (opens in a new window)</span>' : '' ?></span><?= $ext ? icon('arrow-up-right') : $arrow ?></span>
          </a>
          <?php else: ?>
          <div class="bpa">
            <span class="ic-tile"><?= icon($ic) ?></span>
            <span class="bpa__name"><?= with_abbr($name) ?></span>
          </div>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

<?php
require_once __DIR__ . '/partials/session.php';
$pageKey   = $pageKey ?? '';
$signedIn  = isset($_SESSION['role']);
$dashHref  = ($signedIn && $_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'user_dashboard.php';
$self      = basename($_SERVER['SCRIPT_NAME'] ?? '');
$cur = fn($k) => $pageKey === $k ? ' aria-current="page"' : '';
$chev = '<svg class="chev" viewBox="0 0 12 12" aria-hidden="true"><path d="M3 4.5l3 3 3-3" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
?>
<?php
/* Presentation only: the DBIM v3 generic branding header (Header 3 + Lockup 3B, DBIM 5.2.4, 5.4.3, Fig 31)
   with the parent-ministry strip, the user controls cluster (DBIM 5.4(i): Skip to main content | language |
   accessibility), the site search, the sign-in control and the main navigation row (checklist 2.2-2.5).
   Labels go through t($key, $fallback) when partials/i18n.php provides it, else the English text.
   Styles: assets/gov-header.css (layout) and assets/a11y.css (the Accessibility Controls dialog and its modes).
   Behaviour: assets/a11y.js (dialog, language disclosure, phone menu sheet, sticky offsets). */
require_once __DIR__ . '/partials/icons.php';
require_once __DIR__ . '/partials/signout.php';
$curLang = (isset($lang) && $lang === 'hi') ? 'hi' : 'en';
$tt  = fn(string $k, string $en, string $hi = '') => htmlspecialchars(
    function_exists('t') ? (string) t($k, ($curLang === 'hi' && $hi !== '') ? $hi : $en) : (($curLang === 'hi' && $hi !== '') ? $hi : $en)
);
$langHref = function (string $code) use ($self): string {
    if (function_exists('lang_url')) { return htmlspecialchars((string) lang_url($code)); }
    $q = $_GET;
    $q['lang'] = $code;
    return htmlspecialchars(($self !== '' ? $self : 'index.php') . '?' . http_build_query($q));
};
$langCur = fn(string $code) => $curLang === $code ? ' aria-current="true"' : '';
$newTab  = '<span class="sr-only"> ' . $tt('nav.new_tab', '(opens in a new window)') . '</span>';
?>
<header class="gov-header" id="gov-header">
  <div class="gov-strip">
    <div class="wrap gov-strip__row">
      <p class="gov-strip__min"><?= $tt('strip.ministry', 'Ministry of Power, Government of India', 'विद्युत मंत्रालय, भारत सरकार') ?></p>
      <div class="gov-tools">
        <a class="gov-skip" href="#main-content"><?= $tt('strip.skip', 'Skip to main content') ?></a>
        <span class="gov-sep" aria-hidden="true"></span>
        <details class="gov-lang">
          <summary class="gov-tool" title="<?= $tt('strip.translate_tip', 'Translate this page') ?>">
            <?= icon('languages', 'gov-tool__ic') ?>
            <span class="sr-only"><?= $tt('strip.language', 'Language') ?>: </span>
            <?php if ($curLang === 'hi'): ?><span lang="hi">हिन्दी</span><?php else: ?><span lang="en">English</span><?php endif; ?>
            <?= $chev ?>
          </summary>
          <ul class="gov-lang__menu">
            <li><a href="<?= $langHref('en') ?>" lang="en" hreflang="en"<?= $langCur('en') ?>>English</a></li>
            <li><a href="<?= $langHref('hi') ?>" lang="hi" hreflang="hi"<?= $langCur('hi') ?>>हिन्दी <span lang="en">(Hindi)</span></a></li>
          </ul>
        </details>
        <span class="gov-sep" aria-hidden="true"></span>
        <button class="gov-tool gov-tool--a11y" type="button" data-a11y-open aria-haspopup="dialog" aria-controls="a11y-panel" title="<?= $tt('strip.a11y', 'Accessibility controls') ?>" hidden>
          <?= icon('accessibility', 'gov-tool__ic') ?><span class="sr-only"><?= $tt('strip.a11y', 'Accessibility controls') ?></span>
        </button>
      </div>
    </div>
  </div>

  <div class="gov-id">
    <div class="wrap gov-id__row">
      <a class="lockup" href="index.php">
        <img class="lockup__logo" src="picture/logo.png" alt="<?= $tt('org.logo_alt', 'SJVN Limited logo') ?>" width="37" height="56">
        <span class="lockup__text">
          <span class="lockup__name"<?= $curLang === 'hi' ? ' lang="hi"' : '' ?>><?= $tt('org.name', 'SJVN LIMITED', 'एसजेवीएन लिमिटेड') ?></span>
          <span class="lockup__tag"><?= $tt('site.tag', 'ERP Portal', 'ईआरपी पोर्टल') ?></span>
        </span>
      </a>

      <form class="gov-search" id="gov-search" role="search" action="pdf.php" method="get">
        <label class="sr-only" for="site-q"><?= $tt('search.label', 'Search manuals') ?></label>
        <span class="gov-search__ic" aria-hidden="true"><?= icon('search') ?></span>
        <input id="site-q" name="q" type="search" placeholder="<?= $tt('search.placeholder', 'Search manuals...') ?>" autocomplete="off" spellcheck="false">
        <?php if ($curLang !== 'en'): ?><input type="hidden" name="lang" value="<?= $curLang ?>"><?php endif; ?>
        <button class="gov-search__go" type="submit"><?= $tt('search.submit', 'Search') ?></button>
      </form>

      <div class="gov-user">
        <?php if ($signedIn): ?>
          <a class="btn btn--secondary gov-user__btn" href="<?= $dashHref ?>"<?= $self === $dashHref ? ' aria-current="page"' : '' ?>><?= icon('circle-user') ?><span><?= $tt('user.dashboard', 'Dashboard') ?></span></a>
          <?= portal_signout_button('gov-user__out', icon('log-out') . '<span>' . $tt('user.signout', 'Sign out') . '</span>') ?>
        <?php else: ?>
          <a class="btn btn--secondary gov-user__btn" href="login.php"<?= $self === 'login.php' ? ' aria-current="page"' : '' ?>><?= icon('circle-user') ?><span><?= $tt('user.signin', 'Sign in') ?></span></a>
        <?php endif; ?>
      </div>

      <button class="gov-iconbtn gov-search-toggle" type="button" aria-expanded="false" aria-controls="gov-search" title="<?= $tt('search.toggle', 'Search') ?>" hidden>
        <?= icon('search') ?><span class="sr-only"><?= $tt('search.toggle', 'Search') ?></span>
      </button>
      <button class="gov-iconbtn nav__toggle gov-menu-toggle" type="button" aria-expanded="false" aria-controls="gov-nav" title="<?= $tt('nav.menu', 'Menu') ?>" data-label-open="<?= $tt('nav.menu', 'Menu') ?>" data-label-close="<?= $tt('nav.menu_close', 'Close menu') ?>" hidden>
        <?= icon('menu', 'gov-menu-toggle__open') ?><?= icon('x', 'gov-menu-toggle__close') ?><span class="gov-menu-toggle__label"><?= $tt('nav.menu', 'Menu') ?></span>
      </button>
    </div>
  </div>

  <nav class="gov-nav" id="gov-nav" aria-label="<?= $tt('nav.label', 'Main') ?>">
    <div class="wrap gov-nav__row">
      <ul class="nav__links gov-nav__list">
        <li class="nav__item"><a class="nav__link" href="index.php"<?= $cur('home') ?>><?= $tt('nav.home', 'Home') ?></a></li>
        <li class="nav__item"><a class="nav__link" href="about.php"<?= $cur('about') ?>><?= $tt('nav.about', 'About Us') ?></a></li>
        <li class="nav__item nav__item--mega">
          <a class="nav__link" href="pdf.php"<?= $cur('manuals') ?>><?= $tt('nav.manuals', 'User Manuals') ?> <?= $chev ?></a>
          <button class="nav__expand" type="button" aria-expanded="false" aria-controls="menu-manuals"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="sr-only"><?= $tt('nav.manuals.show', 'Show User Manuals links') ?></span></button>
          <div class="nav__menu" id="menu-manuals">
            <div class="wrap grid">
              <div class="menu-col span-3">
                <p class="t-label"><?= $tt('mega.finance_people', 'Finance and people') ?></p>
                <a href="pdf.php?m=finance"><?= $tt('mega.finance', 'SAP Finance') ?><span><?= $tt('mega.finance_line', 'Assets, EMD, ledger, TDS') ?></span></a>
                <a href="pdf.php?m=hr"><?= $tt('mega.hr', 'Human resource') ?><span><?= $tt('mega.hr_line', 'Leave, medical, loans, PMS') ?></span></a>
                <a href="https://portal.sjvn.co.in:44300/irj/portal" target="_blank" rel="noopener"><?= $tt('mega.ess', 'Employee self service') ?><span><?= $tt('mega.ess_line', 'Leave, payslips and claims in ESS') ?></span><?= $newTab ?></a>
              </div>
              <div class="menu-col span-3">
                <p class="t-label"><?= $tt('mega.plants_projects', 'Plants and projects') ?></p>
                <a href="pdf.php?m=opm"><?= $tt('mega.opm', 'Plant maintenance') ?><span><?= $tt('mega.opm_line', 'Preventive, breakdown, operations') ?></span></a>
                <a href="pdf.php?m=mm"><?= $tt('mega.mm', 'Material management') ?><span><?= $tt('mega.mm_line', 'Procurement, stores, MSME') ?></span></a>
                <a href="pdf.php?m=rehab"><?= $tt('mega.rehab', 'Resettlement') ?><span><?= $tt('mega.rehab_line', 'R&R data entry and module') ?></span></a>
              </div>
              <a class="menu-card span-3 start-10" href="pdf.php">
                <div class="panel"><img class="frame__img" src="assets/img/karcham-800.jpg" alt="<?= $tt('mega.photo_alt', 'The Satluj river running through the Karcham gorge in Kinnaur') ?>" width="800" height="532" loading="lazy" data-source="stand-in" data-subject="Satluj valley"></div>
                <span class="t-card"><?= $tt('mega.all', 'All 20 modules') ?></span>
                <span class="t-small muted"><?= $tt('mega.all_line', 'Search every manual by name') ?></span>
              </a>
            </div>
          </div>
        </li>
        <li class="nav__item"><a class="nav__link" href="portal.php"<?= $cur('portals') ?>><?= $tt('nav.portals', 'Web Portals') ?></a></li>
        <li class="nav__item"><a class="nav__link" href="calender.php"<?= $cur('calendar') ?>><?= $tt('nav.calendar', 'Holiday Calendar') ?></a></li>
        <li class="nav__item"><a class="nav__link" href="contact.php"<?= $cur('contact') ?>><?= $tt('nav.contact', 'Contact Us') ?></a></li>
        <li class="nav__item"><a class="nav__link" href="dms.php"<?= in_array($self, ['dms.php', 'dms_admin.php', 'dms_audit.php'], true) ? ' aria-current="page"' : '' ?>><?= $tt('nav.dms', 'Documents (DMS)') ?></a></li>
      </ul>

      <div class="gov-sheet-extras">
        <p class="gov-sheet-extras__min"><?= $tt('strip.ministry', 'Ministry of Power, Government of India', 'विद्युत मंत्रालय, भारत सरकार') ?></p>
        <div class="gov-sheet-extras__group" role="group" aria-label="<?= $tt('strip.language', 'Language') ?>">
          <?= icon('languages') ?>
          <a href="<?= $langHref('en') ?>" lang="en" hreflang="en"<?= $langCur('en') ?>>English</a>
          <a href="<?= $langHref('hi') ?>" lang="hi" hreflang="hi"<?= $langCur('hi') ?>>हिन्दी <span lang="en">(Hindi)</span></a>
        </div>
        <button class="btn btn--secondary gov-sheet-extras__a11y" type="button" data-a11y-open aria-haspopup="dialog" aria-controls="a11y-panel" hidden><?= icon('accessibility') ?><span><?= $tt('strip.a11y', 'Accessibility controls') ?></span></button>
        <div class="gov-sheet-extras__user">
          <?php if ($signedIn): ?>
            <a class="btn btn--primary" href="<?= $dashHref ?>"<?= $self === $dashHref ? ' aria-current="page"' : '' ?>><?= icon('circle-user') ?><span><?= $tt('user.dashboard', 'Dashboard') ?></span></a>
            <?= portal_signout_button('btn btn--secondary', icon('log-out') . '<span>' . $tt('user.signout', 'Sign out') . '</span>') ?>
          <?php else: ?>
            <a class="btn btn--primary" href="login.php"<?= $self === 'login.php' ? ' aria-current="page"' : '' ?>><?= icon('circle-user') ?><span><?= $tt('user.signin', 'Sign in') ?></span></a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </nav>
</header>

<dialog class="a11y-panel" id="a11y-panel" role="dialog" aria-modal="true" aria-labelledby="a11y-title" data-msg-on="<?= $tt('a11y.msg_on', 'on') ?>" data-msg-off="<?= $tt('a11y.msg_off', 'off') ?>" data-msg-size="<?= $tt('a11y.msg_size', 'Text size') ?>" data-msg-reset="<?= $tt('a11y.msg_reset', 'All accessibility settings reset') ?>">
  <div class="a11y-panel__head">
    <?= icon('accessibility', 'a11y-panel__ic') ?>
    <h2 class="a11y-panel__title" id="a11y-title"><?= $tt('a11y.title', 'Accessibility Controls') ?></h2>
    <button class="gov-iconbtn a11y-panel__close" type="button" data-a11y-close title="<?= $tt('a11y.close_tip', 'Close') ?>"><?= icon('x') ?><span class="sr-only"><?= $tt('a11y.close', 'Close accessibility controls') ?></span></button>
  </div>
  <div class="a11y-panel__body">
    <div class="a11y-size" role="group" aria-labelledby="a11y-size-h">
      <p class="a11y-size__h" id="a11y-size-h"><?= icon('type') ?><span><?= $tt('a11y.size', 'Text size') ?></span> <output class="a11y-size__val" data-a11y-size-val>100%</output></p>
      <div class="a11y-size__btns">
        <button class="a11y-tile a11y-tile--size" type="button" data-a11y-font="down" aria-pressed="false"><span aria-hidden="true">A&minus;</span><span class="sr-only">A&minus; <?= $tt('a11y.smaller', 'Decrease text size') ?></span></button>
        <button class="a11y-tile a11y-tile--size" type="button" data-a11y-font="reset" aria-pressed="true"><span aria-hidden="true">A</span><span class="sr-only">A <?= $tt('a11y.normal', 'Default text size') ?></span></button>
        <button class="a11y-tile a11y-tile--size" type="button" data-a11y-font="up" aria-pressed="false"><span aria-hidden="true">A+</span><span class="sr-only">A+ <?= $tt('a11y.bigger', 'Increase text size') ?></span></button>
      </div>
    </div>
    <div class="a11y-grid">
      <button class="a11y-tile" type="button" data-a11y="dark" aria-pressed="false"><?= icon('moon') ?><span><?= $tt('a11y.dark', 'Dark contrast') ?></span></button>
      <button class="a11y-tile" type="button" data-a11y="invert" aria-pressed="false"><?= icon('contrast') ?><span><?= $tt('a11y.invert', 'Invert colours') ?></span></button>
      <button class="a11y-tile" type="button" data-a11y="sat" aria-pressed="false"><?= icon('droplets') ?><span><?= $tt('a11y.sat', 'Saturation') ?></span></button>
      <button class="a11y-tile" type="button" data-a11y="links" aria-pressed="false"><?= icon('link') ?><span><?= $tt('a11y.links', 'Highlight links') ?></span></button>
      <button class="a11y-tile" type="button" data-a11y="noimg" aria-pressed="false"><?= icon('image-off') ?><span><?= $tt('a11y.noimg', 'Hide images') ?></span></button>
      <button class="a11y-tile" type="button" data-a11y="cursor" aria-pressed="false"><?= icon('mouse-pointer') ?><span><?= $tt('a11y.cursor', 'Big cursor') ?></span></button>
    </div>
    <button class="btn btn--secondary a11y-reset" type="button" data-a11y-reset><?= icon('rotate-ccw') ?><span><?= $tt('a11y.reset', 'Reset all settings') ?></span></button>
    <p class="a11y-panel__note"><?= $tt('a11y.note', 'Your choices are kept on this device for one year.') ?></p>
    <p class="sr-only" role="status" aria-live="polite" data-a11y-status></p>
  </div>
</dialog>
<script src="assets/a11y.js" defer></script>

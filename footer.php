<?php
/* The site footer, DBIM v3 Fig 33 (checklist 3.1, 3.2, 3.3, 3.5): one structure on every page.
   Set before including (all optional):
   - $footerMode: 'full' (default) or 'app' (sign-in and dashboards: the same footer, only a little less space above and below it).
   - $pageUpdated: the page's last content update as 'Y-m-d'. Without it the date is the requesting script's
     file modification time. Shown as "Last updated on: DD.MM.YYYY" (DBIM 5.6; A.5.6(viii); decision D21).
   The older $closeTitle / $closeLine / $closeHref / $closeAction are ignored: the closing CTA screen is dropped (D24).
   Labels go through t($key, $fallback) when partials/i18n.php provides it (WP7).
   Also printed here: the cookie consent banner (DBIM 7.6.1, Fig 40) and the leave-site dialog (GIGW 5.4.4),
   both driven by assets/cookie-consent.js and assets/external-links.js. */
$footerMode = (($footerMode ?? 'full') === 'app') ? 'app' : 'full';
$ftT = static function (string $key, string $fallback): string {
    return htmlspecialchars(function_exists('t') ? (string) t($key, $fallback) : $fallback, ENT_QUOTES, 'UTF-8');
};
$ftTs = false;
if (!empty($pageUpdated) && is_string($pageUpdated)) {
    $ftDate = DateTime::createFromFormat('!Y-m-d', $pageUpdated);
    if ($ftDate && $ftDate->format('Y-m-d') === $pageUpdated) { $ftTs = $ftDate->getTimestamp(); }
}
if ($ftTs === false) {
    $ftFile = $_SERVER['SCRIPT_FILENAME'] ?? '';
    $ftTs = ($ftFile !== '' && is_file($ftFile)) ? filemtime($ftFile) : time();
}
$ftYear = date('Y');
$ftNewWin = $ftT('footer.new_window', '(opens in a new window)');
$ftExt = '<svg class="gov-footer__ext" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>';
?>
<footer class="gov-footer gov-footer--<?= $footerMode ?>" aria-labelledby="ft-h">
  <h2 id="ft-h" class="sr-only"><?= $ftT('footer.heading', 'Website footer') ?></h2>
  <div class="wrap gov-footer__grid">
    <section class="gov-footer__links" aria-labelledby="ft-links">
      <h3 id="ft-links" class="gov-footer__h"><?= $ftT('footer.useful_links', 'USEFUL LINKS') ?></h3>
      <ul class="gov-footer__list" role="list">
        <li><a href="notices.php"><?= $ftT('footer.notices', 'Notice board') ?></a></li>
        <li><a href="archives.php"><?= $ftT('footer.archives', 'Archives') ?></a></li>
        <li><a href="sitemap.php"><?= $ftT('footer.sitemap', 'Sitemap') ?></a></li>
        <li><a href="help.php"><?= $ftT('footer.help', 'Help') ?></a></li>
        <li><a href="contact.php"><?= $ftT('footer.contact', 'Contact Us') ?></a></li>
        <li><a href="website-policies.php"><?= $ftT('footer.policies', 'Website Policies') ?></a></li>
        <li><a href="related-links.php"><?= $ftT('footer.related', 'Related Links') ?></a></li>
        <li><a href="feedback.php"><?= $ftT('footer.feedback', 'Feedback') ?></a></li>
        <li><a href="website-policies.php#terms"><?= $ftT('footer.terms', 'Terms and Conditions') ?></a></li>
      </ul>
    </section>
    <section class="gov-footer__gov" aria-labelledby="ft-gov">
      <h3 id="ft-gov" class="gov-footer__h"><?= $ftT('footer.gov_portals', 'GOVERNMENT PORTALS') ?></h3>
      <ul class="gov-footer__list gov-footer__list--ext" role="list">
        <li><a href="https://www.mygov.in" target="_blank" rel="noopener"><?= $ftT('footer.mygov', 'MyGov') ?><span class="sr-only"> <?= $ftNewWin ?></span><?= $ftExt ?></a></li>
        <li><a href="https://www.india.gov.in" target="_blank" rel="noopener"><?= $ftT('footer.india_portal', 'National Portal of India') ?><span class="sr-only"> <?= $ftNewWin ?></span><?= $ftExt ?></a></li>
      </ul>
      <p class="gov-footer__updated"><?= $ftT('footer.last_updated', 'Last updated on:') ?> <time datetime="<?= date('Y-m-d', $ftTs) ?>"><?= date('d.m.Y', $ftTs) ?></time></p>
    </section>
  </div>
  <div class="wrap gov-footer__base">
    <p class="gov-footer__lineage"><?= $ftT('footer.lineage', 'This is the official Website of SJVN Limited (SJVN), a Public Sector Undertaking of the Government of India under the Ministry of Power.') ?></p>
    <div class="gov-footer__legal">
      <p>&copy; <?= $ftYear ?> <?= $ftT('footer.rights', 'All rights are reserved with SJVN Limited.') ?></p>
      <ul class="gov-footer__small" role="list">
        <li><a href="help.php#screen-reader"><?= $ftT('footer.screen_reader', 'Screen reader access') ?></a></li>
        <li><a href="cookie-settings.php"><?= $ftT('footer.cookie_settings', 'Cookie settings') ?></a></li>
        <li><a href="help.php#credits"><?= $ftT('footer.credits', 'Image credits') ?></a></li>
      </ul>
    </div>
  </div>
</footer>
<section class="ck-banner" id="ck-banner" aria-labelledby="ck-banner-h" data-consent-banner hidden>
  <div class="wrap ck-banner__row">
    <div class="ck-banner__text">
      <p id="ck-banner-h" class="ck-banner__h"><?= $ftT('cookies.banner_title', 'This website uses cookies to provide a better user experience.') ?></p>
      <p><?= $ftT('cookies.banner_line', 'Essential cookies keep you signed in and remember your choices. Optional functional cookies load embedded content, such as the map on the Contact page, only if you accept them. Read more in') ?> <a href="cookie-settings.php"><?= $ftT('cookies.settings_link', 'Cookie Settings') ?></a><?= $ftT('cookies.banner_end', '.') ?></p>
    </div>
    <div class="ck-banner__actions">
      <a class="btn btn--secondary" href="cookie-settings.php"><?= $ftT('cookies.customise', 'Cookie settings') ?></a>
      <button class="btn btn--secondary" type="button" data-consent-accept="essential"><?= $ftT('cookies.accept_essential', 'Accept essential cookies') ?></button>
      <button class="btn btn--primary" type="button" data-consent-accept="all"><?= $ftT('cookies.accept_all', 'Accept all cookies') ?></button>
    </div>
  </div>
</section>
<dialog class="xl-dialog" id="xl-dialog" aria-labelledby="xl-dialog-h" aria-describedby="xl-dialog-text" data-newwin="<?= $ftNewWin ?>">
  <h2 id="xl-dialog-h" class="xl-dialog__h"><?= $ftT('external.title', 'You are leaving this website') ?></h2>
  <p id="xl-dialog-text"><?= $ftT('external.notice', 'You are being redirected to an external website. Please note that SJVN Limited cannot be held responsible for external websites content and privacy policies.') ?></p>
  <p class="xl-dialog__dest"><?= $ftT('external.destination', 'Destination:') ?> <span data-xl-host></span></p>
  <div class="xl-dialog__actions">
    <button class="btn btn--secondary" type="button" data-xl-cancel><?= $ftT('external.cancel', 'Cancel') ?></button>
    <button class="btn btn--primary" type="button" data-xl-continue><?= $ftT('external.continue', 'Continue') ?></button>
  </div>
</dialog>
<script src="assets/external-links.js" defer></script>
<?php if (!empty($_SESSION['user_id']) && function_exists('portal_idle_limit')):   // "Are you still there?" before the idle sign-out
    $ftDms = str_starts_with(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), 'dms'); ?>
<script src="assets/session-timeout.js" data-limit="<?= $ftDms ? min(portal_idle_limit(), portal_idle_limit(true)) : portal_idle_limit() ?>"<?= $ftDms ? ' data-dms="1"' : '' ?> defer></script>
<?php endif; ?>
<script src="assets/cookie-consent.js" defer></script>
<script type="module" src="assets/system.js"></script>
<script type="module" src="assets/motion/motion.js"></script>
<script type="module" src="assets/layout/layout.js"></script>

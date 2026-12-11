<?php
/* Cookie Settings (DBIM v3 7.6.4(iii), Fig 41; 7.6.2-7.6.3; checklist 4 "Cookie Settings", 7.2): what each kind of
   cookie does, the essential ones shown ON and locked, the optional functional ones OFF until chosen, and a
   Save Preferences button. The choice is written by assets/cookie-consent.js (cookie sjvn_consent, 180 days). */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('cookies.page_title', 'Cookie Settings | SJVN ERP Portal');
$pageDesc     = 'Choose which cookies the SJVN ERP Portal may use: essential cookies that keep you signed in, and optional functional cookies for embedded content such as maps.';
$pageKeywords = 'SJVN cookie settings, cookie policy, essential cookies, functional cookies, consent';
$pageKey      = 'cookies';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$ckSession = htmlspecialchars(session_name());
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('cookies.crumb', 'Cookie Settings')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('cookies.title', 'Cookie Settings') ?></h1>
      <p class="gp-lead"><?= $gpT('cookies.lead', 'Cookies are small files that a website stores in your browser. Choose which ones the SJVN ERP Portal may use. You can change your choice at any time on this page.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('cookies.title', 'Cookie Settings') ?>">
    <div class="wrap grid gp-layout">
      <div class="gp-main gp-ck-main">
        <noscript><div class="gp-note"><p>Saving a cookie choice needs JavaScript. Without it the portal uses essential cookies only, and embedded content such as maps is not loaded.</p></div></noscript>

        <form class="gp-ck-form" data-consent-form aria-labelledby="page-h" hidden>
          <section class="ck-group" aria-labelledby="ck-ess-h">
            <div class="ck-group__head">
              <h2 class="ck-group__h" id="ck-ess-h"><?= $gpT('cookies.essential', 'Essential cookies') ?></h2>
              <label class="ck-switch" for="ck-essential">
                <input type="checkbox" role="switch" id="ck-essential" checked disabled aria-describedby="ck-ess-text">
                <span class="sr-only"><?= $gpT('cookies.essential', 'Essential cookies') ?>:</span>
                <span><?= $gpT('cookies.always_on', 'Always on') ?></span>
              </label>
            </div>
            <div class="ck-group__body">
              <p id="ck-ess-text">These cookies are needed for the portal to work, so they cannot be switched off. They do not track you, and they are not used for advertising.</p>
              <div class="gp-table-wrap" role="region" aria-labelledby="ck-ess-cap" tabindex="0">
                <table class="gp-table">
                  <caption id="ck-ess-cap">Essential cookies used by the portal</caption>
                  <thead><tr><th scope="col">Name</th><th scope="col">Purpose</th><th scope="col">Type</th><th scope="col">Kept for</th></tr></thead>
                  <tbody>
                    <tr><th scope="row"><?= $ckSession ?></th><td>Keeps you signed in as you move between pages.</td><td>Session</td><td>Until you sign out or close the browser</td></tr>
                    <tr><th scope="row">sjvn_consent</th><td>Remembers the cookie choice you make on the banner or on this page.</td><td>Persistent</td><td>180 days</td></tr>
                  </tbody>
                </table>
              </div>
              <p>Your accessibility settings (text size, contrast and the other controls) are saved in your browser's local storage, not in a cookie, and are never sent to the server.</p>
            </div>
          </section>

          <section class="ck-group" aria-labelledby="ck-fn-h">
            <div class="ck-group__head">
              <h2 class="ck-group__h" id="ck-fn-h"><?= $gpT('cookies.optional', 'Optional cookies') ?></h2>
              <label class="ck-switch" for="ck-functional">
                <input type="checkbox" role="switch" id="ck-functional" name="functional" aria-describedby="ck-fn-text">
                <span class="sr-only"><?= $gpT('cookies.functional', 'Functional cookies') ?>:</span>
                <span class="ck-switch__off" aria-hidden="true">Off</span><span class="ck-switch__on" aria-hidden="true">On</span>
              </label>
            </div>
            <div class="ck-group__body">
              <h3 class="gp-ck-sub"><?= $gpT('cookies.functional', 'Functional cookies') ?></h3>
              <p id="ck-fn-text">Functional cookies let the portal show content from other services inside its pages, such as the Google map of the corporate headquarters on the Contact page. Google sets its own cookies when the map loads. With functional cookies off, the map is not loaded; the Contact page still links to the location on Google Maps.</p>
              <p>The portal does not use analytics, advertising or social media cookies.</p>
            </div>
          </section>

          <div class="gp-form__actions">
            <button class="btn btn--primary" type="submit"><?= $gpT('cookies.save', 'Save Preferences') ?></button>
          </div>
          <p class="gp-status" role="status" aria-live="polite" data-consent-status
             data-msg-essential="<?= $gpT('cookies.saved_essential', 'Your preferences have been saved. The portal uses essential cookies only.') ?>"
             data-msg-all="<?= $gpT('cookies.saved_all', 'Your preferences have been saved. Functional cookies are on.') ?>"></p>
        </form>

        <p class="gp-ck-more">Read how the portal handles your information in the <a href="website-policies.php#privacy">privacy policy</a>.</p>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>

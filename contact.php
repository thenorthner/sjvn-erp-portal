<?php
require_once __DIR__ . '/partials/session.php';
/* type: software · page: contact
   screens: hero 1 (h1 across the top; phone, email and address rows on span-5, the map on span-7 start-6) · closing 1 */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('contact.page_title', 'Contact Us | SJVN ERP Portal | SJVN Limited');
$pageDesc     = 'Phone numbers, email addresses and the Shimla headquarters address of the ERP and IT Applications Division, SJVN Limited, and the contact of the Web Information Manager.';
$pageKeywords = 'Contact SJVN ERP, ERP and IT Applications Division, Web Information Manager, SJVN Limited Shimla, Shakti Sadan, feedback';
$pageUpdated  = '2026-12-10';
$pageKey      = 'contact';
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';

$phones = ['+91 177-2660002' => '+911772660002', '+91 177-2660003' => '+911772660003', '+91 177-2660004' => '+911772660004'];
$emails = ['cs.sjvn@sjvn.nic.in', 'info@sjvn.nic.in'];
?>
</head>
<body class="page-contact">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <?php $crumbs = [['Contact Us']]; include 'partials/breadcrumb.php'; ?>
  <section class="hero ct-hero" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text">
      <div class="hero__text ct-head">
        <h1 id="hero-h">Contact Us</h1>
        <p class="hero__lead"><?= with_abbr('The ERP and IT Applications Division of SJVN Limited, at the corporate headquarters in Shimla, runs the SAP system and this portal. Call, write or visit.') ?></p>
      </div>
      <div class="grid ct-split">
        <ul class="ct-rows span-5">
          <li class="ct-row">
            <span class="ic-tile"><?= icon('phone') ?></span>
            <div>
              <h2>Phone</h2>
              <div class="ct-links">
                <?php foreach ($phones as $shown => $tel): ?>
                <a href="tel:<?= $tel ?>"><?= $shown ?></a>
                <?php endforeach; ?>
              </div>
            </div>
          </li>
          <li class="ct-row">
            <span class="ic-tile"><?= icon('mail') ?></span>
            <div>
              <h2>Email</h2>
              <div class="ct-links">
                <?php foreach ($emails as $mail): ?>
                <a href="mailto:<?= $mail ?>"><?= $mail ?></a>
                <?php endforeach; ?>
              </div>
            </div>
          </li>
          <li class="ct-row">
            <span class="ic-tile"><?= icon('map-pin') ?></span>
            <div>
              <h2>Corporate headquarters</h2>
              <address><b>SJVN Limited</b>, Shakti Sadan, Shanan<br>Shimla, Himachal Pradesh 171006</address>
              <a class="link" href="https://www.google.com/maps?q=SJVN%20Limited%20Shimla" target="_blank" rel="noopener">Open in Google Maps<span class="sr-only"> (opens in a new window)</span></a>
            </div>
          </li>
          <li class="ct-row">
            <span class="ic-tile"><?= icon('user-round') ?></span>
            <div>
              <h2>Web Information Manager</h2>
              <p class="ct-role">Web Information Manager, ERP &amp; IT Applications Division</p>
              <div class="ct-links"><a href="mailto:cs.sjvn@sjvn.nic.in">cs.sjvn@sjvn.nic.in</a></div>
            </div>
          </li>
          <li class="ct-row">
            <span class="ic-tile"><?= icon('circle-question-mark') ?></span>
            <div>
              <h2>Feedback and help</h2>
              <p class="ct-role">Tell us what to fix or add to this portal, or read the help on manuals, sign-in and accessibility.</p>
              <div class="ct-actions"><a class="link" href="feedback.php">Send feedback</a><a class="link" href="help.php">Help</a></div>
            </div>
          </li>
        </ul>
        <div class="photo ct-map span-7 start-6" data-consent-src="https://www.google.com/maps?q=SJVN%20Limited%20Shimla&amp;output=embed" data-consent="functional" data-consent-title="Map of SJVN Limited, Shakti Sadan, Shimla" data-consent-allowfullscreen>
          <div class="ct-map__note">
            <span class="ic-tile"><?= icon('map-pin') ?></span>
            <p class="ct-map__title">Map of the corporate headquarters</p>
            <p>The map comes from Google Maps, which sets its own cookies. It loads only when you allow functional cookies.</p>
            <button class="btn btn--secondary" type="button" data-consent-show data-consent-grant="functional">Show the map</button>
            <a class="link" href="https://www.google.com/maps?q=SJVN%20Limited%20Shimla" target="_blank" rel="noopener">Open in Google Maps<span class="sr-only"> (opens in a new window)</span></a>
          </div>
        </div>
      </div>
    </div></div>
  </section>
</main>

<?php include 'footer.php'; ?>
<script nonce="<?= portal_csp_nonce() ?>">
/* the map behind functional-cookie consent (DBIM 7.6.3.2; gap report 7.2c). "Show the map" records the consent
   through the site's consent script when it is on the page (window.sjvnConsent), then loads the map here. */
(function () {
  var box = document.querySelector('.ct-map[data-consent-src]');
  if (!box) return;
  function hydrate() {
    if (box.querySelector('iframe')) return;
    var f = document.createElement('iframe');
    f.src = box.getAttribute('data-consent-src');
    f.title = box.getAttribute('data-consent-title') || 'Map';
    f.loading = 'lazy';
    f.referrerPolicy = 'no-referrer-when-downgrade';
    f.allowFullscreen = true;
    box.appendChild(f);
    box.classList.add('is-loaded');
    var note = box.querySelector('.ct-map__note');
    if (note) note.hidden = true;
  }
  function consent() {
    var c = window.sjvnConsent;
    if (!c) return false;
    try {
      if (typeof c.has === 'function') return !!c.has('functional');
      if (typeof c.get === 'function') return !!(c.get() || {}).functional;
      return false;
    } catch (e) { return false; }
  }
  var btn = box.querySelector('[data-consent-show]');
  if (btn) btn.addEventListener('click', function () {
    var c = window.sjvnConsent;
    /* assets/cookie-consent.js: set({ functional: true }) saves the choice and loads every functional placeholder */
    try { if (c && typeof c.set === 'function') c.set({ functional: true }); } catch (e) {}
    hydrate();
    var f = box.querySelector('iframe');
    if (f) f.focus();
  });
  if (consent()) hydrate();
  document.addEventListener('sjvn:consent', function () { if (consent()) hydrate(); });
})();
</script>
</body>
</html>

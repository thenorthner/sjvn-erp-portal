<?php
/* Feedback (GIGW 3.0 5.1.11; DBIM v3 5.6, Annex B; checklist 4 "Feedback", 7.1): a structured form with visible
   labels, required-field asterisks and an instruction line. A message is stored on the portal, emailed to the ERP & IT
   Applications Division and answered with a thank-you and a reference number (partials/feedback.php; the division
   reads the messages in feedback_admin.php). Works without JavaScript too. */
require_once __DIR__ . '/partials/session.php';
require_once __DIR__ . '/partials/feedback.php';
require_once __DIR__ . '/partials/i18n.php';   /* English / Hindi (lang/hi.php "feedback.*") */
$hi = i18n_lang() === 'hi';

$fb = ['name' => '', 'email' => '', 'category' => '', 'message' => '', 'page' => null];
$fbBad = []; $fbProblem = null;
$fbSent = is_string($_SESSION['feedback_sent'] ?? null) ? $_SESSION['feedback_sent'] : null;   /* the reference, shown once */
unset($_SESSION['feedback_sent']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $fbSent = null;
    $fb = feedback_input($_POST);
    $fbBad = feedback_errors($fb);
    if (!portal_csrf_ok()) {
        $fbProblem = t('feedback.err_csrf', 'The page was open for too long, so your feedback was not sent. Choose Send feedback again.');
    } elseif ($fbBad) {
        $fbProblem = count($fbBad) === 1 ? t('feedback.js_one', 'One field needs your attention.')
                                         : str_replace('{n}', (string) count($fbBad), t('feedback.js_many', '{n} fields need your attention.'));
    } else {
        $r = feedback_save($fb);
        if (is_int($r)) {
            $_SESSION['feedback_sent'] = feedback_ref($r);
            header('Location: feedback.php#fb-sent', true, 303);   /* a reload does not send it twice */
            exit;
        }
        $fbProblem = $r === 'limit'
            ? t('feedback.err_limit', 'Many messages came from you in a short time. Try again in an hour.')
            : str_replace('{to}', FEEDBACK_TO, t('feedback.err_save', 'Your feedback could not be saved just now. Try again later, or email it to {to}.'));
    }
}
$fbErr = static fn(string $k): string => in_array($k, $fbBad, true) ? '' : ' hidden';
$fbInv = static fn(string $k): string => in_array($k, $fbBad, true) ? ' aria-invalid="true"' : '';
$fbVal = static fn(string $k): string => htmlspecialchars((string) $fb[$k], ENT_QUOTES, 'UTF-8');
$pageTitle    = t('feedback.page_title', 'Feedback | SJVN ERP Portal');
$pageDesc     = t('feedback.page_desc', 'Send feedback about the SJVN ERP Portal, its user manuals and web portals to the ERP & IT Applications Division of SJVN Limited.');
$pageKeywords = 'SJVN ERP feedback, report a problem, suggestion, ERP & IT Applications Division, contact SJVN';
$pageKey      = 'feedback';
$pageUpdated  = '2026-12-28';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f = ''): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f = ''): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$fbTo = FEEDBACK_TO;
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('feedback.title', 'Feedback')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('feedback.title', 'Feedback') ?></h1>
      <p class="gp-lead"><?= $gpT('feedback.lead', 'Tell the ERP & IT Applications Division what works, what does not, and what you would like on the portal. Every message is read.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('feedback.title', 'Feedback') ?>">
    <div class="wrap grid gp-layout">
      <div class="gp-main gp-fb-form">
        <h2 id="fb-form-h"><?= $gpT('feedback.form', 'Feedback form') ?></h2>
        <?php if ($fbSent !== null): ?>
        <div class="gp-status gp-fb-sent" id="fb-sent" role="status" tabindex="-1">
          <h3><?= $gpT('feedback.thanks', 'Thank you. Your feedback has been sent.') ?></h3>
          <p><?= $gpT('feedback.thanks_ref', 'Your reference number is') ?> <strong><?= t_en(htmlspecialchars($fbSent)) ?></strong><?= $hi ? ' ' . $gpT('feedback.thanks_ref_b') : '.' ?> <?= $gpT('feedback.thanks_p', 'The ERP & IT Applications Division replies to the email address you gave.') ?></p>
        </div>
        <?php endif; ?>
        <form class="gp-form" id="fb-form" action="feedback.php#fb-form-h" method="post" aria-labelledby="fb-form-h" aria-describedby="fb-intro fb-req" data-msg-one="<?= $gpT('feedback.js_one', 'One field needs your attention.') ?>" data-msg-many="<?= $gpT('feedback.js_many', '{n} fields need your attention.') ?>">
          <input type="hidden" name="_csrf" value="<?= htmlspecialchars(portal_csrf_token()) ?>">
          <input type="hidden" name="page" id="fb-page" value="<?= $fbVal('page') ?>">
          <p class="gp-form__intro" id="fb-intro"><?= $gpT('feedback.intro_a', 'Fill in the form and choose') ?> <strong><?= $gpT('feedback.send', 'Send feedback') ?></strong><?= $hi ? ' ' : '' ?><?= $gpT('feedback.intro_b', '. Your message is saved on the portal and goes to the ERP & IT Applications Division.') ?></p>
          <p class="gp-form__intro" id="fb-req"><?= $gpT('form.required_note', 'All fields marked with an asterisk (*) are required.') ?></p>

          <div class="gp-field">
            <label for="fb-name"><?= $gpT('feedback.name', 'Name') ?><span class="req" aria-hidden="true">*</span></label>
            <input id="fb-name" name="name" type="text" autocomplete="name" required aria-required="true" aria-describedby="fb-name-err" maxlength="120" value="<?= $fbVal('name') ?>"<?= $fbInv('name') ?>>
            <p class="gp-field__error" id="fb-name-err"<?= $fbErr('name') ?>><?= $gpT('feedback.err_name', 'Enter your name.') ?></p>
          </div>

          <div class="gp-field">
            <label for="fb-email"><?= $gpT('feedback.email', 'Email address') ?><span class="req" aria-hidden="true">*</span></label>
            <p class="gp-field__hint" id="fb-email-hint"><?= $gpT('feedback.hint_email', 'We reply to this address. For example,') ?> <?= t_en('name@sjvn.nic.in') ?></p>
            <input id="fb-email" name="email" type="email" autocomplete="email" inputmode="email" required aria-required="true" aria-describedby="fb-email-hint fb-email-err" maxlength="160" value="<?= $fbVal('email') ?>"<?= $fbInv('email') ?>>
            <p class="gp-field__error" id="fb-email-err"<?= $fbErr('email') ?>><?= $hi ? $gpT('feedback.err_email_a') . ' ' . t_en('name@example.com') . ' ' . $gpT('feedback.err_email_b') : 'Enter an email address in the form name@example.com.' ?></p>
          </div>

          <div class="gp-field">
            <label for="fb-cat"><?= $gpT('feedback.category', 'Category') ?><span class="req" aria-hidden="true">*</span></label>
            <select id="fb-cat" name="category" required aria-required="true" aria-describedby="fb-cat-err"<?= $fbInv('category') ?>>
              <option value=""><?= $gpT('feedback.choose', '(Choose a category)') ?></option>
              <?php foreach (FEEDBACK_CATEGORIES as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>"<?= $fb['category'] === $c ? ' selected' : '' ?>><?= $gpT('feedback.cat.' . $c, $c) ?></option>
              <?php endforeach; ?>
            </select>
            <p class="gp-field__error" id="fb-cat-err"<?= $fbErr('category') ?>><?= $gpT('feedback.err_cat', 'Choose the category that fits your feedback best.') ?></p>
          </div>

          <div class="gp-field">
            <label for="fb-msg"><?= $gpT('feedback.message', 'Message') ?><span class="req" aria-hidden="true">*</span></label>
            <p class="gp-field__hint" id="fb-msg-hint"><?= $gpT('feedback.hint_msg', 'If it is about a page or a manual, give its name or address.') ?></p>
            <textarea id="fb-msg" name="message" rows="7" required aria-required="true" aria-describedby="fb-msg-hint fb-msg-err" maxlength="3000"<?= $fbInv('message') ?>><?= $fbVal('message') ?></textarea>
            <p class="gp-field__error" id="fb-msg-err"<?= $fbErr('message') ?>><?= $gpT('feedback.err_msg', 'Write your message.') ?></p>
          </div>

          <div class="gp-form__actions">
            <button class="btn btn--primary" type="submit"><?= $gpT('feedback.send', 'Send feedback') ?></button>
            <button class="btn btn--secondary" type="reset"><?= $gpT('feedback.clear', 'Clear form') ?></button>
          </div>
          <p class="gp-status<?= $fbProblem !== null ? ' gp-status--err' : '' ?>" id="fb-status" role="status" aria-live="polite"><?= htmlspecialchars((string) $fbProblem) ?></p>
        </form>

        <section class="gp-sec gp-fb-next" aria-labelledby="fb-next-h">
          <h2 id="fb-next-h"><?= $gpT('feedback.next', 'What happens next') ?></h2>
          <p><?= $gpT('feedback.next_p', 'The ERP & IT Applications Division reads every message and replies to the email address you give. Problems with the portal, such as a broken link or a manual that does not open, are fixed as soon as they are verified. Suggestions are considered when the portal is next reviewed.') ?></p>
        </section>
      </div>

      <aside class="gp-contact gp-fb-aside" aria-labelledby="fb-contact-h">
        <h2 id="fb-contact-h"><?= $gpT('feedback.contact', 'Contact details') ?></h2>
        <dl>
          <div><dt><?= $gpT('feedback.wim', 'Web Information Manager') ?></dt><dd><?= $gpT('feedback.division', 'ERP & IT Applications Division') ?><br><a href="mailto:<?= $fbTo ?>"<?= $hi ? ' lang="en"' : '' ?>><?= $fbTo ?></a></dd></div>
          <div><dt><?= $gpT('feedback.phone', 'Phone') ?></dt><dd><a href="tel:+911772660002">+91 177-2660002</a><br><a href="tel:+911772660003">+91 177-2660003</a><br><a href="tel:+911772660004">+91 177-2660004</a></dd></div>
          <div><dt><?= $gpT('feedback.email_label', 'Email') ?></dt><dd<?= $hi ? ' lang="en"' : '' ?>><a href="mailto:cs.sjvn@sjvn.nic.in">cs.sjvn@sjvn.nic.in</a><br><a href="mailto:info@sjvn.nic.in">info@sjvn.nic.in</a></dd></div>
          <div><dt><?= $gpT('feedback.address', 'Address') ?></dt><dd><address><?= $gpT('feedback.addr_1', 'SJVN Limited, Shakti Sadan, Shanan') ?><br><?= $gpT('feedback.addr_2', 'Shimla, Himachal Pradesh 171006') ?></address></dd></div>
        </dl>
        <p class="gp-contact__more"><a href="contact.php"><?= $gpT('feedback.all_contacts', 'All contact details') ?></a></p>
      </aside>
    </div>
  </section>
</main>

<script nonce="<?= portal_csp_nonce() ?>">
/* feedback: check the fields in words next to each one (GIGW 5.2.44-5.2.46) before the form is sent; the server
   checks them again, and without script the browser's own checks work */
(function () {
  var form = document.getElementById('fb-form');
  if (!form) return;
  form.setAttribute('novalidate', '');
  var status = document.getElementById('fb-status'), sending = false;
  var fields = [
    ['fb-name', function (v) { return v.trim() !== ''; }],
    ['fb-email', function (v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim()); }],
    ['fb-cat', function (v) { return v !== ''; }],
    ['fb-msg', function (v) { return v.trim() !== ''; }]
  ];
  function check(id, ok) {
    var el = document.getElementById(id), err = document.getElementById(id + '-err');
    var good = ok(el.value);
    if (good) { el.removeAttribute('aria-invalid'); err.hidden = true; }
    else { el.setAttribute('aria-invalid', 'true'); err.hidden = false; }
    return good;
  }
  fields.forEach(function (f) {
    var el = document.getElementById(f[0]);
    el.addEventListener('change', function () { if (el.getAttribute('aria-invalid')) check(f[0], f[1]); });
    el.addEventListener('input', function () { if (el.getAttribute('aria-invalid')) check(f[0], f[1]); });
  });
  form.addEventListener('reset', function () {
    fields.forEach(function (f) { var el = document.getElementById(f[0]); el.removeAttribute('aria-invalid'); document.getElementById(f[0] + '-err').hidden = true; });
    status.textContent = '';
    status.classList.remove('gp-status--err');
  });
  form.addEventListener('submit', function (e) {
    var first = null, bad = 0;
    fields.forEach(function (f) { if (!check(f[0], f[1])) { bad++; if (!first) first = document.getElementById(f[0]); } });
    if (first) {
      e.preventDefault();
      status.classList.add('gp-status--err');
      status.textContent = bad === 1 ? form.getAttribute('data-msg-one') : form.getAttribute('data-msg-many').replace('{n}', bad);
      first.focus();
      return;
    }
    if (sending) { e.preventDefault(); return; }   // pressed twice
    sending = true;
  });
  window.addEventListener('pageshow', function () { sending = false; });   // back from the next page
  // the page the visitor came from, without its query (it may hold a search or a token)
  var page = document.getElementById('fb-page');
  try {
    var from = document.referrer ? new URL(document.referrer) : null;
    if (!page.value && from && from.origin === location.origin && from.pathname !== location.pathname) page.value = from.pathname;
  } catch (err) {}
  var sent = document.getElementById('fb-sent');
  if (sent) sent.focus();
})();
</script>

<?php include 'footer.php'; ?>
</body>
</html>

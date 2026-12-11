<?php
/* Feedback (GIGW 3.0 5.1.11; DBIM v3 5.6, Annex B; checklist 4 "Feedback", 7.1): a structured form with visible
   labels, required-field asterisks and an instruction line. Sending opens the visitor's email program with the
   message addressed to cs.sjvn@sjvn.nic.in (a mailto: action); nothing is stored on the portal. A server-side
   feedback store with a reference number and a CAPTCHA are pending (gap report WP3/WP4b). */
require_once __DIR__ . '/partials/i18n.php';   /* English / Hindi (lang/hi.php "feedback.*") */
$hi = i18n_lang() === 'hi';
$pageTitle    = t('feedback.page_title', 'Feedback | SJVN ERP Portal');
$pageDesc     = t('feedback.page_desc', 'Send feedback about the SJVN ERP Portal, its user manuals and web portals to the ERP & IT Applications Division of SJVN Limited.');
$pageKeywords = 'SJVN ERP feedback, report a problem, suggestion, ERP & IT Applications Division, contact SJVN';
$pageKey      = 'feedback';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f = ''): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f = ''): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$fbTo = 'cs.sjvn@sjvn.nic.in';
$fbCategories = [   /* the value stays in English (it goes into the email); the label follows the page language */
    'User manuals', 'Web portals', 'Signing in and two-factor authentication', 'Holiday calendar',
    'Accessibility', 'Website content or a broken link', 'Suggestion', 'Other',
];
$fbToHtml = t_en($fbTo);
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
        <form class="gp-form" id="fb-form" action="mailto:<?= $fbTo ?>?subject=SJVN%20ERP%20Portal%20feedback" method="post" enctype="text/plain" aria-labelledby="fb-form-h" aria-describedby="fb-intro fb-req" data-msg-one="<?= $gpT('feedback.js_one', 'One field needs your attention.') ?>" data-msg-many="<?= $gpT('feedback.js_many', '{n} fields need your attention.') ?>" data-msg-sent="<?= $gpT('feedback.js_sent', 'Your email program should now open with your feedback ready to send to {to}. Send it from there. If nothing opens, copy your message and email it to {to}.') ?>">
          <?php if ($hi): ?>
          <p class="gp-form__intro" id="fb-intro"><?= $gpT('feedback.intro_a') ?> <strong><?= $gpT('feedback.send') ?></strong> <?= $gpT('feedback.intro_b') ?> <?= $fbToHtml ?> <?= $gpT('feedback.intro_c') ?></p>
          <?php else: ?>
          <p class="gp-form__intro" id="fb-intro">Fill in the form and choose <strong>Send feedback</strong>. Your email program opens with the message ready to send to <?= $fbTo ?>; send it from there. Nothing you type here is stored on the portal.</p>
          <?php endif; ?>
          <p class="gp-form__intro" id="fb-req"><?= $gpT('form.required_note', 'All fields marked with an asterisk (*) are required.') ?></p>

          <div class="gp-field">
            <label for="fb-name"><?= $gpT('feedback.name', 'Name') ?><span class="req" aria-hidden="true">*</span></label>
            <input id="fb-name" name="name" type="text" autocomplete="name" required aria-required="true" aria-describedby="fb-name-err" maxlength="120">
            <p class="gp-field__error" id="fb-name-err" hidden><?= $gpT('feedback.err_name', 'Enter your name.') ?></p>
          </div>

          <div class="gp-field">
            <label for="fb-email"><?= $gpT('feedback.email', 'Email address') ?><span class="req" aria-hidden="true">*</span></label>
            <p class="gp-field__hint" id="fb-email-hint"><?= $gpT('feedback.hint_email', 'We reply to this address. For example,') ?> <?= t_en('name@sjvn.nic.in') ?></p>
            <input id="fb-email" name="email" type="email" autocomplete="email" inputmode="email" required aria-required="true" aria-describedby="fb-email-hint fb-email-err" maxlength="160">
            <p class="gp-field__error" id="fb-email-err" hidden><?= $hi ? $gpT('feedback.err_email_a') . ' ' . t_en('name@example.com') . ' ' . $gpT('feedback.err_email_b') : 'Enter an email address in the form name@example.com.' ?></p>
          </div>

          <div class="gp-field">
            <label for="fb-cat"><?= $gpT('feedback.category', 'Category') ?><span class="req" aria-hidden="true">*</span></label>
            <select id="fb-cat" name="category" required aria-required="true" aria-describedby="fb-cat-err">
              <option value=""><?= $gpT('feedback.choose', '(Choose a category)') ?></option>
              <?php foreach ($fbCategories as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>"><?= $gpT('feedback.cat.' . $c, $c) ?></option>
              <?php endforeach; ?>
            </select>
            <p class="gp-field__error" id="fb-cat-err" hidden><?= $gpT('feedback.err_cat', 'Choose the category that fits your feedback best.') ?></p>
          </div>

          <div class="gp-field">
            <label for="fb-msg"><?= $gpT('feedback.message', 'Message') ?><span class="req" aria-hidden="true">*</span></label>
            <p class="gp-field__hint" id="fb-msg-hint"><?= $gpT('feedback.hint_msg', 'If it is about a page or a manual, give its name or address.') ?></p>
            <textarea id="fb-msg" name="message" rows="7" required aria-required="true" aria-describedby="fb-msg-hint fb-msg-err" maxlength="3000"></textarea>
            <p class="gp-field__error" id="fb-msg-err" hidden><?= $gpT('feedback.err_msg', 'Write your message.') ?></p>
          </div>

          <div class="gp-form__actions">
            <button class="btn btn--primary" type="submit"><?= $gpT('feedback.send', 'Send feedback') ?></button>
            <button class="btn btn--secondary" type="reset"><?= $gpT('feedback.clear', 'Clear form') ?></button>
          </div>
          <p class="gp-status" id="fb-status" role="status" aria-live="polite"></p>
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
/* feedback: check the fields in words next to each one (GIGW 5.2.44-5.2.46), then open the email program
   with the message laid out; without script the form's own mailto: action and the browser's checks work */
(function () {
  var form = document.getElementById('fb-form');
  if (!form) return;
  form.setAttribute('novalidate', '');
  var status = document.getElementById('fb-status');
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
    e.preventDefault();
    var first = null, bad = 0;
    fields.forEach(function (f) { if (!check(f[0], f[1])) { bad++; if (!first) first = document.getElementById(f[0]); } });
    if (first) {
      status.classList.add('gp-status--err');
      status.textContent = bad === 1 ? (form.getAttribute('data-msg-one') || 'One field needs your attention.') : (form.getAttribute('data-msg-many') || '{n} fields need your attention.').replace('{n}', bad);
      first.focus();
      return;
    }
    var ref = '';
    try { if (document.referrer && new URL(document.referrer).origin === location.origin) ref = document.referrer; } catch (err) {}
    var v = function (id) { return document.getElementById(id).value.trim(); };
    var subject = 'SJVN ERP Portal feedback: ' + v('fb-cat');
    var body = 'Name: ' + v('fb-name') + '\nEmail: ' + v('fb-email') + '\nCategory: ' + v('fb-cat') + (ref ? '\nPage: ' + ref : '') + '\n\n' + v('fb-msg');
    var to = form.getAttribute('action').replace(/^mailto:/, '').split('?')[0];
    status.classList.remove('gp-status--err');
    status.textContent = (form.getAttribute('data-msg-sent') || 'Your email program should now open with your feedback ready to send to {to}. Send it from there. If nothing opens, copy your message and email it to {to}.').split('{to}').join(to);
    window.location.href = 'mailto:' + to + '?subject=' + encodeURIComponent(subject) + '&body=' + encodeURIComponent(body);
  });
})();
</script>

<?php include 'footer.php'; ?>
</body>
</html>

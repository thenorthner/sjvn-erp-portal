<?php
/* Account security: two-factor authentication status and one-time backup codes for the signed-in user.
   New codes need the current authenticator code (same attempt limit and lock as sign-in). Codes are shown once:
   right after 2FA is turned on (made in login.php) or right after they are made here. Never cached. */
require_once __DIR__ . '/partials/session.php';
include "db.php";
require_once __DIR__ . '/partials/twofa.php';
require_once __DIR__ . '/partials/mailer.php';

$uid = (int) ($_SESSION['user_id'] ?? 0);
if ($uid <= 0) { header('Location: login.php'); exit; }
$st = mysqli_prepare($conn, "SELECT id, name, email, role, (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa FROM users WHERE id = ?");
mysqli_stmt_bind_param($st, 'i', $uid);
mysqli_stmt_execute($st);
$me = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
if (!$me) { header('Location: login.php'); exit; }
header('Cache-Control: no-store, private');

$codes = null; $msg = null; $msgOk = false;
if (!empty($_SESSION['twofa_show_codes']) && is_array($_SESSION['twofa_show_codes'])) {
    $codes = $_SESSION['twofa_show_codes'];
    unset($_SESSION['twofa_show_codes']);   // shown once
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['regen'])) {
    $otp = is_string($_POST['otp_code'] ?? null) ? trim($_POST['otp_code']) : '';
    if (!portal_csrf_ok()) {
        $msg = 'The request was refused (security token). Reload the page and try again.';
    } elseif ((int) $me['has_2fa'] !== 1) {
        $msg = 'Two-factor authentication is off for this account. Sign out and sign in again to set it up.';
    } else {
        $r = login_check_code($conn, $uid, $otp, null);
        if ($r['ok']) {
            try { $codes = twofa_backup_generate($conn, $uid); $msgOk = true; $msg = 'New backup codes are ready. Your old codes no longer work.'; }
            catch (Throwable $e) { error_log('[security] ' . $e->getMessage()); $msg = 'The codes could not be made. Try again.'; }
        } elseif ($r['reason'] === 'locked') {
            $msg = 'Too many wrong codes. Try again in 15 minutes.';
        } else {
            $msg = 'The code was not accepted. Enter the current 6-digit code from Google Authenticator.';
        }
    }
}
/* change password: current password, new one twice; 5 wrong current passwords stop this form for 15 minutes */
$pwMsg = null; $pwOk = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_pw'])) {
    $cur = is_string($_POST['current'] ?? null) ? $_POST['current'] : '';
    $new = is_string($_POST['new'] ?? null) ? $_POST['new'] : '';
    $new2 = is_string($_POST['new2'] ?? null) ? $_POST['new2'] : '';
    $tries = $_SESSION['pw_change_fails'] ?? ['n' => 0, 'at' => 0];
    if (time() - (int) $tries['at'] > 900) $tries = ['n' => 0, 'at' => 0];
    if (!portal_csrf_ok()) {
        $pwMsg = 'The request was refused (security token). Reload the page and try again.';
    } elseif ((int) $tries['n'] >= 5) {
        $pwMsg = 'Too many wrong passwords. Try again in 15 minutes.';
    } else {
        $st = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ?");
        mysqli_stmt_bind_param($st, 'i', $uid);
        mysqli_stmt_execute($st);
        $curHash = (string) (mysqli_fetch_row(mysqli_stmt_get_result($st))[0] ?? '');
        if (!password_verify($cur, $curHash)) {
            $_SESSION['pw_change_fails'] = ['n' => (int) $tries['n'] + 1, 'at' => time()];
            portal_audit('password_change', $uid, (string) $uid, 'denied', 'wrong current password');
            $pwMsg = 'Your current password is not right.';
        } elseif (!hash_equals($new, $new2)) {
            $pwMsg = 'The two new passwords are not the same.';
        } elseif (password_verify($new, $curHash)) {
            $pwMsg = 'Choose a password different from the current one.';
        } elseif (($p = portal_password_problem($new, (string) $me['email'])) !== null) {
            $pwMsg = $p;
        } else {
            $h = password_hash($new, PASSWORD_DEFAULT);
            $st = mysqli_prepare($conn, "UPDATE users SET password = ?, pw_changed_at = NOW(6), pw_failures = 0, pw_locked_until = NULL WHERE id = ?");
            mysqli_stmt_bind_param($st, 'si', $h, $uid);
            mysqli_stmt_execute($st);
            $st = mysqli_prepare($conn, "SELECT UNIX_TIMESTAMP(pw_changed_at) FROM users WHERE id = ?");
            mysqli_stmt_bind_param($st, 'i', $uid);
            mysqli_stmt_execute($st);
            $_SESSION['auth_at'] = (float) mysqli_fetch_row(mysqli_stmt_get_result($st))[0];   // this session stays signed in
            unset($_SESSION['pw_change_fails']);
            portal_audit('password_change', $uid, (string) $uid, 'success', null);
            portal_send_mail((string) $me['email'], 'Your SJVN ERP Portal password was changed',
                "Hello {$me['name']},\n\nThe password of your SJVN ERP Portal account was changed just now from the Account security page. "
              . "Other places where you were signed in have been signed out.\n\nIf this was not you, tell the ERP & IT Applications Division at cs.sjvn@sjvn.nic.in at once.\n");
            $pwOk = true;
            $pwMsg = 'Your password is changed. Other places where you were signed in have been signed out.';
        }
    }
}
$left = twofa_backup_remaining($conn, $uid);

require_once __DIR__ . '/partials/i18n.php';
$sx = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$pageTitle    = t('sec.page_title', 'Account security | SJVN ERP Portal');
$pageDesc     = t('sec.page_desc', 'Two-factor authentication and backup codes for your SJVN ERP account.');
$pageKeywords = 'SJVN ERP account security, two-factor authentication, backup codes';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
$home = $me['role'] === 'admin' ? 'admin_dashboard.php' : 'user_dashboard.php';
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[t('sec.dashboard', 'Dashboard'), $home], [t('sec.title', 'Account security')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $sx('sec.title', 'Account security') ?></h1>
      <p class="gp-lead"><?= $sx('sec.lead', 'Two-factor authentication and the backup codes that let you sign in if you lose your phone.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $sx('sec.title', 'Account security') ?>">
    <div class="wrap sec">
      <?php if (isset($_GET['used']) && $codes === null): ?>
      <p class="sec__note" role="status"><?= icon('key-round') ?><span><?= $sx('sec.used', 'You signed in with a backup code. That code no longer works.') ?> <?= $left <= 3 ? $sx('sec.used_low', 'Make new codes below, and set up Google Authenticator on your new phone by asking an ERP admin to reset your two-factor authentication.') : '' ?></span></p>
      <?php endif; ?>
      <?php if ($msg !== null): ?>
      <p class="<?= $msgOk ? 'sec__note' : 'auth__error' ?>" role="<?= $msgOk ? 'status' : 'alert' ?>"><?= htmlspecialchars($msg) ?></p>
      <?php endif; ?>

      <?php if ($codes !== null): ?>
      <article class="sec__card sec__card--codes" aria-labelledby="codes-h">
        <h2 id="codes-h"><?= $sx('sec.codes_h', 'Save your backup codes') ?></h2>
        <p><?= $sx('sec.codes_p', 'Each code works once, in place of the 6-digit code, if you lose your phone. Keep them somewhere safe and away from your phone. They are shown only now.') ?></p>
        <ol class="sec__codes" id="codes" aria-label="<?= $sx('sec.codes_h', 'Save your backup codes') ?>">
          <?php foreach ($codes as $c): ?><li><code><?= htmlspecialchars($c) ?></code></li><?php endforeach; ?>
        </ol>
        <div class="sec__actions">
          <button class="btn btn--secondary" type="button" data-codes="download"><?= icon('download') ?><?= $sx('sec.download', 'Download as text') ?></button>
          <button class="btn btn--secondary" type="button" data-codes="copy"><?= icon('copy') ?><span><?= $sx('sec.copy', 'Copy') ?></span></button>
          <button class="btn btn--secondary" type="button" data-codes="print"><?= icon('printer') ?><?= $sx('sec.print', 'Print') ?></button>
        </div>
        <a class="btn btn--primary" href="<?= $home ?>"><?= $sx('sec.saved', 'I have saved them, continue') ?></a>
      </article>
      <?php endif; ?>

      <article class="sec__card" aria-labelledby="pw-h">
        <h2 id="pw-h"><?= $sx('sec.pw_h', 'Password') ?></h2>
        <p><?= $sx('sec.pw_p', 'At least 10 characters that you do not use anywhere else. Changing it signs you out everywhere else.') ?></p>
        <?php if ($pwMsg !== null): ?>
        <p class="<?= $pwOk ? 'sec__note' : 'auth__error' ?>" role="<?= $pwOk ? 'status' : 'alert' ?>"><?= htmlspecialchars($pwMsg) ?></p>
        <?php endif; ?>
        <form class="sec__form sec__form--pw" method="POST" action="security.php">
          <input type="hidden" name="_csrf" value="<?= htmlspecialchars(portal_csrf_token()) ?>">
          <input type="email" name="username" value="<?= htmlspecialchars((string) $me['email']) ?>" autocomplete="username" hidden>
          <div class="field"><label for="pw-cur"><?= $sx('sec.pw_cur', 'Current password') ?></label><input type="password" id="pw-cur" name="current" autocomplete="current-password" required></div>
          <div class="field"><label for="pw-new"><?= $sx('sec.pw_new', 'New password') ?></label><input type="password" id="pw-new" name="new" autocomplete="new-password" minlength="10" maxlength="72" required></div>
          <div class="field"><label for="pw-new2"><?= $sx('sec.pw_new2', 'New password again') ?></label><input type="password" id="pw-new2" name="new2" autocomplete="new-password" minlength="10" maxlength="72" required></div>
          <button class="btn btn--primary" type="submit" name="change_pw" value="1"><?= icon('lock') ?><?= $sx('sec.pw_submit', 'Change password') ?></button>
        </form>
      </article>

      <article class="sec__card" aria-labelledby="tfa-h">
        <h2 id="tfa-h"><?= $sx('sec.tfa_h', 'Two-factor authentication') ?></h2>
        <dl class="sec__facts">
          <div><dt><?= $sx('sec.status', 'Status') ?></dt><dd><?= (int) $me['has_2fa'] === 1 ? icon('shield-check') . $sx('sec.on', 'On, with Google Authenticator') : $sx('sec.off', 'Off. It is set up at your next sign-in.') ?></dd></div>
          <div><dt><?= $sx('sec.left', 'Backup codes left') ?></dt><dd class="num"><?= $left ?> <?= $sx('sec.of', 'of') ?> <?= TWOFA_BACKUP_COUNT ?></dd></div>
        </dl>
        <?php if ((int) $me['has_2fa'] === 1): ?>
        <form class="sec__form" method="POST" action="security.php">
          <input type="hidden" name="_csrf" value="<?= htmlspecialchars(portal_csrf_token()) ?>">
          <div class="field">
            <label for="otp_code"><?= $sx('sec.code', 'Current code from Google Authenticator') ?></label>
            <p class="field__hint" id="otp-hint"><?= $sx('sec.code_hint', 'Making new codes stops your old codes from working.') ?></p>
            <input type="text" id="otp_code" name="otp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" aria-describedby="otp-hint" required>
          </div>
          <button class="btn btn--primary" type="submit" name="regen" value="1"><?= icon('rotate-ccw') ?><?= $sx('sec.regen', 'Make new backup codes') ?></button>
        </form>
        <?php endif; ?>
        <p class="sec__small"><?= $sx('sec.lost', 'Lost your phone and your codes? Ask an ERP admin to reset your two-factor authentication.') ?></p>
      </article>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
<script nonce="<?= portal_csp_nonce() ?>">
(function () {
  var list = document.getElementById('codes');
  if (!list) return;
  var text = 'SJVN ERP Portal backup codes\n' + <?= json_encode((string) $me['email'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + '\nEach code works once.\n\n' +
    Array.prototype.map.call(list.querySelectorAll('code'), function (c) { return c.textContent; }).join('\n') + '\n';
  document.querySelectorAll('[data-codes]').forEach(function (b) {
    b.addEventListener('click', function () {
      var what = b.getAttribute('data-codes');
      if (what === 'print') { window.print(); return; }
      if (what === 'copy') {
        navigator.clipboard && navigator.clipboard.writeText(text).then(function () {
          var s = b.querySelector('span'); if (s) s.textContent = <?= json_encode(t('sec.copied', 'Copied'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        });
        return;
      }
      var a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
      a.download = 'sjvn-erp-backup-codes.txt';
      document.body.appendChild(a); a.click(); a.remove();
    });
  });
})();
</script>
</body>
</html>

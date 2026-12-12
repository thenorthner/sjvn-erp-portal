<?php
/* My profile: the signed-in user's own details, phone number (the one field a user changes here; name, email and
   department come from the admin / HR records), a security summary and recent sign-in activity from the audit log
   (times in India time; the log keeps UTC). Never cached. */
require_once __DIR__ . '/partials/session.php';
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/twofa.php';

$uid = (int) ($_SESSION['user_id'] ?? 0);
if ($uid <= 0) { header('Location: login.php'); exit; }
header('Cache-Control: no-store, private');

$load = static function () use ($conn, $uid): ?array {
    $st = mysqli_prepare($conn, "SELECT id, name, employee_id, phone, email, department, role, created_at, pw_changed_at,
                                        (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa, phone_in_directory FROM users WHERE id = ?");
    mysqli_stmt_bind_param($st, 'i', $uid);
    mysqli_stmt_execute($st);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
};
$me = $load();
if (!$me) { header('Location: login.php'); exit; }

$msg = null; $msgOk = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_dir'])) {
    if (!portal_csrf_ok()) {
        $msg = 'The request was refused (security token). Reload the page and try again.';
    } else {
        $show = isset($_POST['phone_in_directory']) ? 1 : 0;
        $st = mysqli_prepare($conn, "UPDATE users SET phone_in_directory = ? WHERE id = ?");
        mysqli_stmt_bind_param($st, 'ii', $show, $uid);
        mysqli_stmt_execute($st);
        portal_audit('profile_directory_phone', $uid, (string) $uid, 'success', $show ? 'shown' : 'hidden');
        $msgOk = true;
        $msg = $show ? 'Colleagues can now see your mobile number in the employee directory.' : 'Your mobile number is now hidden from the employee directory.';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_phone'])) {
    $phone = is_string($_POST['phone'] ?? null) ? trim(preg_replace('/\s+/', ' ', $_POST['phone'])) : '';
    $digits = preg_replace('/\D/', '', $phone);
    if (!portal_csrf_ok()) {
        $msg = 'The request was refused (security token). Reload the page and try again.';
    } elseif (!preg_match('/^\+?[0-9][0-9 \-]{8,18}$/', $phone) || strlen($digits) < 10 || strlen($digits) > 15) {
        $msg = 'Enter a phone number of 10 to 15 digits, for example 98160 12345 or +91 98160 12345.';
    } elseif ($phone === (string) $me['phone']) {
        $msg = 'That is already your phone number.';
    } else {
        $st = mysqli_prepare($conn, "UPDATE users SET phone = ? WHERE id = ?");
        mysqli_stmt_bind_param($st, 'si', $phone, $uid);
        mysqli_stmt_execute($st);
        portal_audit('profile_phone_change', $uid, (string) $uid, 'success', null);
        $msgOk = true;
        $msg = 'Your phone number is saved.';
        $me = $load();
    }
}

/* recent sign-in and account security events */
$events = [
    'login' => 'Signed in', 'demo_login' => 'Demo sign-in (test server)', 'login_backup_code' => 'Signed in with a backup code',
    'login_otp_failed' => 'Wrong authenticator code', 'login_setup_failed' => 'Wrong code while setting up 2FA',
    'login_otp_locked' => 'Sign-in paused after wrong codes', 'login_pw_locked' => 'Sign-in paused after wrong passwords',
    'login_locked' => 'Sign-in refused while paused', 'password_change' => 'Password change', 'password_reset' => 'Password reset by email link',
    'password_reset_requested' => 'Password reset link asked for', '2fa_backup_codes_generated' => 'New backup codes made',
    'profile_phone_change' => 'Phone number changed', 'user_2fa_reset' => 'Two-factor authentication reset by an admin',
];
$in = implode(',', array_map(static fn($a) => "'" . $a . "'", array_keys($events)));
$st = mysqli_prepare($conn, "(SELECT ts, action, result, ip, user_agent FROM dms_audit_log WHERE user_id = ? AND action IN ($in))
                             UNION ALL
                             (SELECT ts, action, result, ip, user_agent FROM dms_audit_log WHERE object_id = ? AND object_type = 'user' AND action = 'user_2fa_reset')
                             ORDER BY ts DESC LIMIT 12");
$uidStr = (string) $uid;
mysqli_stmt_bind_param($st, 'is', $uid, $uidStr);
mysqli_stmt_execute($st);
$activity = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);

/* the sign-in before this one */
$st = mysqli_prepare($conn, "SELECT ts, ip, user_agent FROM dms_audit_log WHERE user_id = ? AND action IN ('login', 'login_backup_code', 'demo_login') AND result = 'success' ORDER BY ts DESC LIMIT 1 OFFSET 1");
mysqli_stmt_bind_param($st, 'i', $uid);
mysqli_stmt_execute($st);
$prev = mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;

$ist = new DateTimeZone('Asia/Kolkata');
$when = static fn(?string $utc): string => $utc ? (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($ist)->format('j M Y, g:i a') : '';
$local = static fn(?string $t): string => $t ? (new DateTimeImmutable($t))->format('j M Y') : '';
$device = static function (?string $ua): string {
    $ua = (string) $ua;
    if ($ua === '') return 'Unknown device';
    $b = match (true) {
        str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'Firefox/') => 'Firefox',
        str_contains($ua, 'Chrome/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', str_contains($ua, 'curl/') => 'Command-line tool',
        default => 'Other browser',
    };
    $o = match (true) {
        str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iPhone or iPad',
        str_contains($ua, 'Android') => 'Android', str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
        str_contains($ua, 'Linux') => 'Linux', default => '',
    };
    return $o !== '' ? "$b on $o" : $b;
};
$left = twofa_backup_remaining($conn, $uid);

require_once __DIR__ . '/partials/i18n.php';
$px = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$e  = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$pageTitle    = t('prof.page_title', 'My profile | SJVN ERP Portal');
$pageDesc     = t('prof.page_desc', 'Your SJVN ERP account details and recent sign-in activity.');
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
$home = $me['role'] === 'admin' ? 'admin_dashboard.php' : 'user_dashboard.php';
$initials = '';
foreach (array_slice(preg_split('/\s+/', trim((string) $me['name']), -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $p) $initials .= mb_strtoupper(mb_substr($p, 0, 1));
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap prof__head">
      <?php $crumbs = [[t('sec.dashboard', 'Dashboard'), $home], [t('prof.title', 'My profile')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <div class="prof__id">
        <span class="prof__avatar" aria-hidden="true"><?= $e($initials ?: '?') ?></span>
        <div>
          <h1 id="page-h"><?= $e($me['name']) ?></h1>
          <p class="gp-lead"><?= $e($me['email']) ?> · <?= $me['role'] === 'admin' ? $px('prof.role_admin', 'Admin') : $px('prof.role_user', 'User') ?></p>
        </div>
      </div>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $px('prof.title', 'My profile') ?>">
    <div class="wrap sec prof">
      <?php if ($prev): ?>
      <p class="sec__note" role="status"><?= icon('clock') ?><span><?= $px('prof.prev', 'Your sign-in before this one:') ?> <strong><?= $e($when($prev['ts'])) ?></strong>, <?= $e($device($prev['user_agent'])) ?>, <span class="num"><?= $e($prev['ip']) ?></span>. <?= $px('prof.not_you', 'Not you?') ?> <a href="security.php"><?= $px('prof.change_pw', 'Change your password') ?></a></span></p>
      <?php endif; ?>

      <article class="sec__card" aria-labelledby="det-h">
        <h2 id="det-h"><?= $px('prof.details', 'Your details') ?></h2>
        <dl class="sec__facts">
          <div><dt><?= $px('prof.name', 'Name') ?></dt><dd><?= $e($me['name']) ?></dd></div>
          <div><dt><?= $px('prof.emp', 'Employee ID') ?></dt><dd class="num"><?= $e($me['employee_id']) ?></dd></div>
          <div><dt><?= $px('login.email', 'Email') ?></dt><dd><?= $e($me['email']) ?></dd></div>
          <div><dt><?= $px('prof.dept', 'Department') ?></dt><dd><?= $me['department'] === 'ALL' ? $px('prof.all_depts', 'All departments') : $e($me['department']) ?></dd></div>
          <div><dt><?= $px('prof.since', 'Account since') ?></dt><dd><?= $e($local($me['created_at'])) ?></dd></div>
        </dl>
        <p class="sec__small"><?= $px('prof.wrong', 'Name, email or department wrong? Ask an ERP admin to correct them.') ?></p>
      </article>

      <article class="sec__card" aria-labelledby="ph-h">
        <h2 id="ph-h"><?= $px('prof.phone_h', 'Phone number') ?></h2>
        <?php if ($msg !== null): ?>
        <p class="<?= $msgOk ? 'sec__note' : 'auth__error' ?>" role="<?= $msgOk ? 'status' : 'alert' ?>"><?= $e($msg) ?></p>
        <?php endif; ?>
        <form class="sec__form sec__form--pw" method="POST" action="profile.php">
          <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
          <div class="field">
            <label for="phone"><?= $px('prof.phone', 'Mobile number') ?></label>
            <p class="field__hint" id="phone-hint"><?= $px('prof.phone_hint', 'Used by the ERP team to reach you about your account.') ?></p>
            <input type="tel" id="phone" name="phone" value="<?= $e($me['phone']) ?>" autocomplete="tel" inputmode="tel" maxlength="20" aria-describedby="phone-hint" required>
          </div>
          <button class="btn btn--primary" type="submit" name="save_phone" value="1"><?= $px('prof.save', 'Save') ?></button>
        </form>
        <form class="sec__form prof__dir" method="POST" action="profile.php">
          <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
          <label class="prof__check"><input type="checkbox" name="phone_in_directory" value="1"<?= (int) ($me['phone_in_directory'] ?? 1) === 1 ? ' checked' : '' ?>> <span>Show my mobile number to colleagues in the <a href="directory.php">employee directory</a></span></label>
          <button class="btn btn--secondary btn--sm" type="submit" name="save_dir" value="1">Save choice</button>
        </form>
      </article>

      <article class="sec__card" aria-labelledby="sum-h">
        <h2 id="sum-h"><?= $px('prof.sec_h', 'Security') ?></h2>
        <dl class="sec__facts">
          <div><dt><?= $px('sec.tfa_h', 'Two-factor authentication') ?></dt><dd><?= (int) $me['has_2fa'] === 1 ? icon('shield-check') . $px('prof.on', 'On') : $px('prof.off', 'Off') ?></dd></div>
          <div><dt><?= $px('sec.left', 'Backup codes left') ?></dt><dd class="num"><?= $left ?> <?= $px('sec.of', 'of') ?> <?= TWOFA_BACKUP_COUNT ?></dd></div>
          <div><dt><?= $px('prof.pw_changed', 'Password last changed') ?></dt><dd><?= $me['pw_changed_at'] ? $e($local($me['pw_changed_at'])) : $px('prof.pw_never', 'Not since the account was made') ?></dd></div>
        </dl>
        <a class="btn btn--secondary prof__btn" href="security.php"><?= icon('shield-check') ?><?= $px('prof.manage', 'Password, 2FA and backup codes') ?></a>
      </article>

      <article class="sec__card" aria-labelledby="act-h">
        <h2 id="act-h"><?= $px('prof.act_h', 'Recent sign-in activity') ?></h2>
        <p><?= $px('prof.act_p', 'The last 12 sign-ins and account changes, in India time (IST). Anything you do not recognise? Change your password and tell the ERP team.') ?></p>
        <?php if (!$activity): ?>
        <p class="sec__small"><?= $px('prof.act_none', 'No activity recorded yet.') ?></p>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="prof__tbl">
          <caption class="sr-only"><?= $px('prof.act_h', 'Recent sign-in activity') ?></caption>
          <thead><tr><th scope="col"><?= $px('prof.t_when', 'When (IST)') ?></th><th scope="col"><?= $px('prof.t_what', 'What') ?></th><th scope="col"><?= $px('prof.t_dev', 'Device') ?></th><th scope="col"><?= $px('prof.t_ip', 'Network address') ?></th></tr></thead>
          <tbody>
          <?php foreach ($activity as $a): $bad = $a['result'] !== 'success'; ?>
            <tr<?= $bad ? ' class="is-bad"' : '' ?>>
              <td class="num"><?= $e($when($a['ts'])) ?></td>
              <td><?= $bad ? '<span class="prof__dot" aria-hidden="true"></span>' : '' ?><?= $e($events[$a['action']] ?? $a['action']) ?><?= $bad && in_array($a['action'], ['password_change', 'password_reset_requested'], true) ? ' ' . $px('prof.refused', '(refused)') : '' ?></td>
              <td><?= $e($device($a['user_agent'])) ?></td>
              <td class="num"><?= $e($a['ip']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>
      </article>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

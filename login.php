<?php
require_once __DIR__ . '/partials/session.php';
include "db.php";
include "totp.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/twofa.php';   // TOTP check, attempt limit, backup codes

/* Second-factor limits (partials/twofa.php): 5 wrong codes lock the account's sign-in for 15 minutes; after every wrong
   code the password must be entered again; a code (time step) that was already used is never accepted again (no replay). */
const LOGIN_STEP_TTL_S       = 300;   // how long a correct password stays good for the code step
/* bcrypt of a random string nobody knows: checked for unknown emails so the response time does not reveal them */
const LOGIN_DUMMY_HASH       = '$2y$12$115yilIiw2h1YvfMeoI32.4EwVsdiltnZv.oY2FN01qHGMQPSz3Zi';
$LOCK_MSG = "Sign-in for this account is paused after too many attempts. Try again in 15 minutes.";
/* Password limits: 5 wrong passwords in a row pause password sign-in for that account for 15 minutes; 40 wrong
   passwords from one network address in 15 minutes (any accounts, known or not) pause sign-in from that address.
   While an account is paused its password is not checked at all, and the answer is the same as for a wrong password,
   so the pause can never tell a guesser that a password is right, and never tells an outsider that an account exists. */
const LOGIN_PW_MAX_FAILURES = 5;
const LOGIN_PW_LOCK_MINUTES = 15;
const LOGIN_IP_MAX_FAILURES = 40;
$IP_MSG = "Too many sign-in attempts from your network. Try again in 15 minutes.";

function login_ip_blocked($conn, string $ip): bool
{
    $st = mysqli_prepare($conn, "SELECT COUNT(*) FROM login_ip_failures WHERE ip = ? AND ts > NOW() - INTERVAL " . LOGIN_PW_LOCK_MINUTES . " MINUTE");
    mysqli_stmt_bind_param($st, 's', $ip);
    mysqli_stmt_execute($st);
    return (int) mysqli_fetch_row(mysqli_stmt_get_result($st))[0] >= LOGIN_IP_MAX_FAILURES;
}

/** Records a wrong password: one row for the address, and the account's counter (pausing it at the limit). */
function login_pw_failed($conn, string $ip, ?int $uid): void
{
    try {
        $st = mysqli_prepare($conn, "INSERT INTO login_ip_failures (ip) VALUES (?)");
        mysqli_stmt_bind_param($st, 's', $ip);
        mysqli_stmt_execute($st);
        if (random_int(1, 50) === 1) mysqli_query($conn, "DELETE FROM login_ip_failures WHERE ts < NOW() - INTERVAL 1 DAY");
        if ($uid === null) return;
        mysqli_begin_transaction($conn);
        $st = mysqli_prepare($conn, "SELECT pw_failures FROM users WHERE id = ? FOR UPDATE");
        mysqli_stmt_bind_param($st, 'i', $uid);
        mysqli_stmt_execute($st);
        $fails = (int) (mysqli_fetch_row(mysqli_stmt_get_result($st))[0] ?? 0) + 1;
        if ($fails >= LOGIN_PW_MAX_FAILURES) {
            $st = mysqli_prepare($conn, "UPDATE users SET pw_failures = 0, pw_locked_until = NOW() + INTERVAL " . LOGIN_PW_LOCK_MINUTES . " MINUTE WHERE id = ?");
            mysqli_stmt_bind_param($st, 'i', $uid);
        } else {
            $st = mysqli_prepare($conn, "UPDATE users SET pw_failures = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'ii', $fails, $uid);
        }
        mysqli_stmt_execute($st);
        mysqli_commit($conn);
        if ($fails >= LOGIN_PW_MAX_FAILURES) {
            portal_audit('login_pw_locked', $uid, (string) $uid, 'denied', LOGIN_PW_MAX_FAILURES . ' wrong passwords; paused ' . LOGIN_PW_LOCK_MINUTES . ' min');
        }
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $x) {}
        error_log('[login] pw limit: ' . $e->getMessage());
    }
}


/** A POST field as a string; an array or other non-string value counts as empty. */
function login_post_str(string $key): string
{
    $v = $_POST[$key] ?? null;
    return is_string($v) ? $v : '';
}

function login_clear_pending(): void
{
    unset($_SESSION['2fa_pending_id'], $_SESSION['2fa_pending_role'], $_SESSION['2fa_pending_dept'],
          $_SESSION['2fa_pending_email'], $_SESSION['2fa_pending_at']);
}

/** Clears the setup step. The unsaved secret is kept (bound to its user) so the QR code stays the same after the
    user signs in again; it is only ever shown to someone who has just entered that user's password. */
function login_clear_setup(bool $dropSecret = false): void
{
    unset($_SESSION['2fa_setup_id'], $_SESSION['2fa_setup_email'], $_SESSION['2fa_setup_at']);
    if ($dropSecret) unset($_SESSION['2fa_setup_secret'], $_SESSION['2fa_setup_secret_for']);
}


/** Completes the sign-in for a user row returned by login_check_code. */
function login_finish(array $user, ?string $next = null): void
{
    login_clear_pending();
    login_clear_setup(true);
    session_regenerate_id(true);   // new session id after sign-in (session fixation)
    $_SESSION['dms_last_seen'] = time();   // starts the DMS idle-timeout clock
    $_SESSION['user_id']    = (int) $user['id'];
    $_SESSION['auth_at']    = microtime(true);   // sessions older than a password change are signed out (db.php)
    $_SESSION['email']      = $user['email'];
    $_SESSION['role']       = $user['role'];
    $_SESSION['department'] = $user['department'];
    portal_audit('login', (int) $user['id'], (string) $user['id']);
    header('Location: ' . ($next ?? ($user['role'] === 'admin' ? 'admin_dashboard.php' : 'user_dashboard.php')));
    exit;
}

/** The message shown (on the email and password panel) after a code was not accepted. */
function login_code_message(array $r, string $lockMsg): string
{
    switch ($r['reason']) {
        case 'locked':   return $lockMsg;
        case 'no_2fa':   return "Two-factor authentication is not set up for this account. Contact your admin.";
        case 'enrolled': return "Two-factor authentication is already set up for this account. Sign in again.";
        case 'error':    return "Sign-in could not be completed. Try again.";
        case 'bad_code': return "The code was not accepted. Sign in again and enter the current code from your app.";
        default:         return "Your sign-in has expired. Enter your email and password again.";
    }
}

/* ─────────────────────────────────────────────────────
   STEP 1 – Validate email + password
───────────────────────────────────────────────────── */
if (isset($_POST['login'])) {

    $email = trim(login_post_str('email'));
    $pass  = login_post_str('password');

    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ipBlocked = login_ip_blocked($conn, $ip);

    $stmt = mysqli_prepare($conn, "SELECT id, email, password, role, department, status,
                                          (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa,
                                          (otp_locked_until IS NOT NULL AND otp_locked_until > NOW()) AS locked,
                                          (pw_locked_until IS NOT NULL AND pw_locked_until > NOW()) AS pw_locked
                                   FROM users WHERE email = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $email);
    mysqli_stmt_execute($stmt);
    $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    $pwLocked = $user !== null && (int) $user['pw_locked'] === 1;

    // the password is always run through bcrypt (a dummy hash for unknown emails or a paused account), so the timing
    // is the same in every case; a paused account's real hash is never checked; the OTP lock is looked at only after
    // a correct password, so neither the answer nor its timing tells an outsider whether an account exists or is locked
    $usable = $user !== null && !$pwLocked && !$ipBlocked;
    $pwOk = password_verify($pass, $usable ? (string) $user['password'] : LOGIN_DUMMY_HASH) && $usable;

    login_clear_pending();
    login_clear_setup();

    if ($pwOk) {   // correct password: the wrong-password count starts again
        $st = mysqli_prepare($conn, "UPDATE users SET pw_failures = 0 WHERE id = ? AND pw_failures <> 0");
        $okId = (int) $user['id'];
        mysqli_stmt_bind_param($st, 'i', $okId);
        mysqli_stmt_execute($st);
    }

    if ($ipBlocked) {
        $error = $IP_MSG;
        portal_audit('login_ip_throttled', 0, null, 'denied', 'email=' . mb_substr($email, 0, 150));

    } elseif (!$pwOk) {
        $error = "Invalid Email or Password";
        portal_audit('login_failed', 0, null, 'denied', 'email=' . mb_substr($email, 0, 150) . ($pwLocked ? '; account paused' : ''));
        if (!$pwLocked) login_pw_failed($conn, $ip, $user !== null ? (int) $user['id'] : null);

    } elseif ($user['status'] !== 'active') {   // told only after a correct password, so it reveals nothing to an outsider
        $error = "This account has been deactivated. If you still work at SJVN, contact the ERP & IT Applications Division.";
        portal_audit('login_inactive', (int) $user['id'], (string) $user['id'], 'denied', 'password step');

    } elseif ((int) $user['locked'] === 1) {
        $error = $LOCK_MSG;
        portal_audit('login_locked', (int) $user['id'], (string) $user['id'], 'denied', 'password step');

    } elseif ((int) $user['has_2fa'] === 1) {
        // Already enrolled → ask for OTP
        login_clear_setup(true);
        $_SESSION['2fa_pending_id']    = (int) $user['id'];
        $_SESSION['2fa_pending_role']  = $user['role'];
        $_SESSION['2fa_pending_dept']  = $user['department'];
        $_SESSION['2fa_pending_email'] = $user['email'];
        $_SESSION['2fa_pending_at']    = time();
        $show2FA = true;

    } else {
        // First login → enroll 2FA (one secret per user per session, kept if the user has to sign in again)
        if (empty($_SESSION['2fa_setup_secret']) || ($_SESSION['2fa_setup_secret_for'] ?? null) !== (int) $user['id']) {
            $_SESSION['2fa_setup_secret']     = TOTP::generateSecret();
            $_SESSION['2fa_setup_secret_for'] = (int) $user['id'];
        }
        $_SESSION['2fa_setup_id']    = (int) $user['id'];
        $_SESSION['2fa_setup_email'] = $user['email'];
        $_SESSION['2fa_setup_at']    = time();

        $otpAuthUrl = TOTP::getOtpAuthUrl($user['email'], $_SESSION['2fa_setup_secret']);
        $showSetup = true;
    }
}

/* ─────────────────────────────────────────────────────
   STEP 2A – Verify OTP (already enrolled users)
───────────────────────────────────────────────────── */
if (isset($_POST['verify_otp'])) {

    $pid = (int) ($_SESSION['2fa_pending_id'] ?? 0);
    $fresh = $pid > 0 && (time() - (int) ($_SESSION['2fa_pending_at'] ?? 0)) <= LOGIN_STEP_TTL_S;
    if (!$fresh) {
        login_clear_pending();
        $error = "Your sign-in has expired. Enter your email and password again.";
    } else {
        $backupCode = trim(login_post_str('backup_code'));
        $r = $backupCode !== ''
            ? login_check_code($conn, $pid, $backupCode, null, true)    // lost phone: one-time backup code
            : login_check_code($conn, $pid, trim(login_post_str('otp_code')), null);
        if ($r['ok']) login_finish($r['user'], $backupCode !== '' ? 'security.php?used=1' : null);
        login_clear_pending();   // any failure: the password has to be entered again
        $error = login_code_message($r, $LOCK_MSG);
        if ($backupCode !== '' && $r['reason'] === 'bad_code') {
            $error = "The code was not accepted. Sign in again and enter the current code from your app, or an unused backup code.";
        }
    }
}

/* ─────────────────────────────────────────────────────
   STEP 2B – Confirm OTP during first-time setup
───────────────────────────────────────────────────── */
if (isset($_POST['confirm_setup'])) {

    $sid = (int) ($_SESSION['2fa_setup_id'] ?? 0);
    $secret = (string) ($_SESSION['2fa_setup_secret'] ?? '');
    $fresh = $sid > 0 && $secret !== '' && ($_SESSION['2fa_setup_secret_for'] ?? null) === $sid
          && (time() - (int) ($_SESSION['2fa_setup_at'] ?? 0)) <= LOGIN_STEP_TTL_S;
    if (!$fresh) {
        login_clear_setup();
        $error = "Your sign-in has expired. Enter your email and password again.";
    } else {
        $r = login_check_code($conn, $sid, trim(login_post_str('otp_code')), $secret);
        if ($r['ok']) {
            // 2FA is on: make the backup codes now and show them once on the account security page
            try { $_SESSION['twofa_show_codes'] = twofa_backup_generate($conn, $sid); }
            catch (Throwable $e) { error_log('[login] backup codes: ' . $e->getMessage()); }
            login_finish($r['user'], 'security.php?new=1');
        }
        login_clear_setup($r['reason'] === 'enrolled');   // any failure: the password has to be entered again
        $error = login_code_message($r, $LOCK_MSG);
        if ($r['reason'] === 'bad_code') {
            $error = "The code was not accepted. Sign in again, then enter the current code from your app. Check that your phone's clock is set automatically.";
        }
    }
}
?>
<?php
/* type: software · app page (sign-in): photograph left, the form right, one screen; slim app footer.
   The PHP above is the sign-in, 2FA verify and 2FA setup logic (attempt limit, lock, no code replay); this part is presentation only. */
require_once __DIR__ . '/partials/i18n.php';   /* English / Hindi labels (lang/hi.php "login.*"); presentation only */
$lx = static fn(string $k, string $f = ''): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$pageTitle    = t('login.page_title', 'Sign in | SJVN ERP Portal | SJVN Limited');
$pageDesc     = t('login.page_desc', 'Sign in to the SJVN ERP Portal with your SJVN email and password, then confirm with a 6-digit code from Google Authenticator.');
$pageKeywords = 'SJVN ERP sign in, two-factor authentication, Google Authenticator, SJVN Limited, ERP dashboard';
$pageUpdated  = '2026-12-10';
$pageKey      = '';
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';
$panel = !empty($show2FA) ? 'verify' : (!empty($showSetup) ? 'setup' : 'login');
/* the messages set by the sign-in logic above, shown in the page language (matched on their English text) */
$loginMsgKeys = [
    'Invalid Email or Password' => 'login.err.invalid',
    'Too many sign-in attempts from your network. Try again in 15 minutes.' => 'login.err.ip',
    'Sign-in for this account is paused after too many attempts. Try again in 15 minutes.' => 'login.err.locked',
    'Two-factor authentication is not set up for this account. Contact your admin.' => 'login.err.no_2fa',
    'Two-factor authentication is already set up for this account. Sign in again.' => 'login.err.enrolled',
    'Sign-in could not be completed. Try again.' => 'login.err.error',
    'The code was not accepted. Sign in again and enter the current code from your app.' => 'login.err.bad_code',
    'The code was not accepted. Sign in again and enter the current code from your app, or an unused backup code.' => 'login.err.bad_code_backup',
    'Your sign-in has expired. Enter your email and password again.' => 'login.err.expired',
    "The code was not accepted. Sign in again, then enter the current code from your app. Check that your phone's clock is set automatically." => 'login.err.bad_setup_code',
];
$loginMsg = static fn(string $m): string => htmlspecialchars(isset($loginMsgKeys[$m]) ? t($loginMsgKeys[$m], $m) : $m, ENT_QUOTES, 'UTF-8');
$reqMark = '<abbr class="req" title="' . $lx('form.required', 'required') . '">*</abbr>';
?>
<script src="assets/vendor/qrcode.min.js"></script><!-- qrcodejs 1.0.0 (MIT), served from this site; sha256 c541ef06…4f36 -->
</head>
<body class="page-login">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1" class="auth">
  <div class="auth__photo">
    <img src="assets/img/sjvn-wind-800.jpg" srcset="assets/img/sjvn-wind-800.jpg 800w, assets/img/sjvn-wind-1800.webp 1800w" sizes="100vw" width="1800" height="1197" alt="<?= $lx('photo.wind_alt', 'Wind turbines standing against the setting sun') ?>" fetchpriority="high" data-source="sjvn.nic.in" data-subject="SJVN wind power">
  </div>

  <div class="auth__intro">
    <p class="auth__eyebrow"><?= $lx('login.intro.eyebrow', 'SJVN Limited') ?></p>
    <p class="auth__display"><?= $lx('login.intro.title', 'Powering India’s clean energy future') ?></p>
    <p class="auth__sub"><?= $lx('login.intro.sub', 'Hydro, solar, wind and thermal power, run on one SAP system for every office and project site.') ?></p>
    <ul class="auth__values">
      <li><?= icon('leaf') ?><span><?= $lx('login.intro.v1', 'Green energy') ?></span></li>
      <li><?= icon('zap') ?><span><?= $lx('login.intro.v2', 'Reliable power') ?></span></li>
      <li><?= icon('users') ?><span><?= $lx('login.intro.v3', 'One ERP for all staff') ?></span></li>
    </ul>
  </div>

  <section class="auth__panel" aria-labelledby="auth-h">
    <div class="auth__box<?= $panel === 'setup' ? ' auth__box--wide' : '' ?>">
      <?php $crumbs = [[t('login.crumb', 'Sign in')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>

<?php if ($panel === 'login'): ?>
      <!-- Panel A: email and password -->
      <div class="auth__head">
        <?php if (i18n_lang() === 'hi'): ?>
        <h1 id="auth-h"><?= $lx('login.h1') ?></h1>
        <p class="t-lead"><?= $lx('login.lead') ?></p>
        <?php else: ?>
        <h1 id="auth-h">Sign in to SJVN <?= with_abbr('ERP') ?></h1>
        <p class="t-lead">Use your SJVN email and password, then confirm with a 6-digit code from Google Authenticator (two-factor authentication). On your first sign-in you set the app up in the next step.</p>
        <?php endif; ?>
      </div>

      <form class="auth__form" method="POST" action="login.php">
        <p class="form__note"><?= $lx('login.req_a', 'All fields marked with an asterisk') ?> (<?= $reqMark ?>) <?= $lx('login.req_b', 'are required.') ?></p>
        <div class="field">
          <label for="email"><?= $lx('login.email', 'Email') ?> <?= $reqMark ?></label>
          <div class="auth__input"><?= icon('mail') ?><input type="email" id="email" name="email" autocomplete="email" placeholder="<?= $lx('login.email_ph', 'name@sjvn.nic.in') ?>" required<?= isset($error) ? ' aria-describedby="auth-error"' : '' ?>></div>
        </div>
        <div class="field">
          <label for="password"><?= $lx('login.password', 'Password') ?> <?= $reqMark ?></label>
          <div class="auth__input"><?= icon('lock') ?><input type="password" id="password" name="password" autocomplete="current-password" required><button class="auth__reveal" type="button" aria-controls="password" aria-pressed="false" data-show="<?= $lx('login.pw_show', 'Show password') ?>" data-hide="<?= $lx('login.pw_hide', 'Hide password') ?>" title="<?= $lx('login.pw_show', 'Show password') ?>" hidden><?= icon('eye', 'auth__eye') ?><?= icon('eye-off', 'auth__eye-off') ?><span class="sr-only"><?= $lx('login.pw_show', 'Show password') ?></span></button></div>
          <a class="auth__forgot" href="forgot_password.php"><?= $lx('login.forgot', 'Forgot password?') ?></a>
        </div>
        <?php if (isset($error)): ?>
          <p class="auth__error" id="auth-error" role="alert"><?= $loginMsg((string) $error) ?><?php if ($error === 'Invalid Email or Password'): ?><span class="auth__error-hint"><?= $lx('login.err.invalid_hint', 'After 5 wrong passwords in a row, sign-in for the account stops for 15 minutes.') ?></span><?php endif; ?></p>
        <?php endif; ?>
        <button class="btn btn--primary" type="submit" name="login"><?= icon('arrow-right') ?><span><?= $lx('login.submit', 'Sign in to ERP') ?></span></button>
      </form>

      <?php if (PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && empty($_SERVER['HTTP_X_FORWARDED_FOR']) && is_file(__DIR__ . '/demo_login.php')): ?>
      <!-- DEV ONLY: renders only under php -S from this machine; remove with demo_login.php before deploy -->
      <a class="btn btn--secondary" href="demo_login.php" style="margin-top:12px;width:100%;justify-content:center">Demo login (dev only)</a>
      <?php endif; ?>

      <p class="auth__help"><?= icon('circle-question-mark') ?><span><?= $lx('login.help_a', 'Trouble signing in?') ?> <a href="contact.php"><?= $lx('nav.contact', 'Contact Us') ?></a> <?= $lx('login.help_b', 'or read the') ?> <a href="help.php"><?= $lx('footer.help', 'Help') ?></a> <?= $lx('login.help_c', 'page.') ?></span></p>

<?php elseif ($panel === 'verify'): ?>
      <!-- Panel B: 6-digit code for an account that already has 2FA -->
      <div class="auth__head">
        <?php abbr_seen('2FA'); ?><span class="auth__step"><?= icon('shield-check') ?><?= $lx('login.v.step', 'Step 2 of 2 · Two-factor authentication') ?></span>
        <?php if (i18n_lang() === 'hi'): ?>
        <h1 id="auth-h"><?= $lx('login.v.h1') ?></h1>
        <p class="t-lead"><?= $lx('login.v.lead_a') ?> <strong lang="en">ERP System</strong> <?= $lx('login.v.lead_b') ?></p>
        <?php else: ?>
        <h1 id="auth-h">Enter your <span class="nowrap">6-digit</span> code</h1>
        <p class="t-lead">Open Google Authenticator and type the code shown for <strong>ERP System</strong>.</p>
        <?php endif; ?>
      </div>

      <form class="auth__form" method="POST" action="login.php" id="otpForm">
        <fieldset class="otp-field">
          <legend><?= $lx('login.v.legend', 'Authenticator code') ?></legend>
          <div class="otp" id="digitBoxes">
            <?php for ($n = 1; $n <= 6; $n++): ?>
            <input type="text" class="digit" inputmode="numeric" pattern="[0-9]*" maxlength="<?= $n === 1 ? 6 : 1 ?>" autocomplete="<?= $n === 1 ? 'one-time-code' : 'off' ?>" aria-label="<?= $lx('login.digit', 'Digit') ?> <?= $n ?>">
            <?php endfor; ?>
          </div>
        </fieldset>
        <input type="hidden" name="otp_code" id="otp_hidden">

        <div class="otp-timer">
          <span class="otp-timer__ring" id="timerCircle" aria-hidden="true">30</span>
          <span><?= $lx('login.timer', 'The code changes every 30 seconds.') ?></span>
        </div>

        <?php if (isset($otpError) || isset($error)): ?>
          <p class="auth__error" role="alert"><?= $loginMsg((string) ($otpError ?? $error)) ?></p>
        <?php endif; ?>

        <button class="btn btn--primary" type="submit" name="verify_otp" id="verifyBtn" disabled><?= $lx('login.v.submit', 'Verify') ?></button>
      </form>

      <details class="auth__alt">
        <summary><?= icon('key-round') ?><?= $lx('login.b.summary', 'Lost your phone? Use a backup code') ?></summary>
        <form class="auth__form" method="POST" action="login.php" id="backupForm">
          <div class="field">
            <label for="backup_code"><?= $lx('login.b.label', 'Backup code') ?></label>
            <p class="field__hint" id="backup-hint"><?= $lx('login.b.hint', 'One of the 10 codes you saved when you turned on 2FA, for example ABCDE-12345. Each code works once.') ?></p>
            <input type="text" id="backup_code" name="backup_code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="16" aria-describedby="backup-hint" required>
          </div>
          <button class="btn btn--secondary" type="submit" name="verify_otp"><?= $lx('login.b.submit', 'Sign in with backup code') ?></button>
        </form>
        <p class="auth__alt-note"><?= $lx('login.b.none', 'No backup codes? Ask an ERP admin to reset your two-factor authentication.') ?></p>
      </details>

      <a class="auth__back" href="login.php"><?= icon('arrow-left') ?><?= $lx('login.back', 'Back to sign-in') ?></a>

<?php else: ?>
      <!-- Panel C: first sign-in, set up Google Authenticator -->
      <div class="auth__head">
        <span class="auth__step"><?= icon('qr-code') ?><?= $lx('login.s.step', 'First sign-in · Set up two-factor authentication (2FA)') ?></span><?php abbr_seen('2FA'); ?>
        <h1 id="auth-h"><?= $lx('login.s.h1', 'Secure your account') ?></h1>
        <?php if (i18n_lang() === 'hi'): ?>
        <p class="t-lead"><?= $lx('login.s.lead') ?></p>
        <?php else: ?>
        <p class="t-lead">Scan the <?= with_abbr('QR') ?> code once with Google Authenticator, then type the 6-digit code it shows.</p>
        <?php endif; ?>
      </div>

      <div class="qr">
        <div class="qr__code">
          <p id="qrcode-fallback"><?= $lx('login.s.qr_fallback', 'The QR code could not be drawn. Enter the key by hand instead.') ?></p>
          <div id="qrcode" role="img" aria-label="<?= $lx('login.s.qr_label', 'QR code that adds your SJVN ERP account to Google Authenticator') ?>"></div>
        </div>
        <div>
          <?php if (i18n_lang() === 'hi'): ?>
          <ol>
            <li><?= $lx('login.s.li1_a') ?> <strong lang="en">Google Authenticator</strong> <?= $lx('login.s.li1_b') ?></li>
            <li><strong>+</strong> <?= $lx('login.s.li2_a') ?> <strong lang="en">Scan a QR code</strong> <?= $lx('login.s.li2_b') ?></li>
            <li><?= $lx('login.s.li3') ?></li>
          </ol>
          <?php else: ?>
          <ol>
            <li>Open <strong>Google Authenticator</strong> on your phone.</li>
            <li>Tap <strong>+</strong>, then <strong>Scan a QR code</strong>.</li>
            <li>Point the camera at this code.</li>
          </ol>
          <?php endif; ?>
          <div class="qr__key">
            <p><?= $lx('login.s.key', 'Or enter this key by hand') ?></p>
            <code class="secret"><?= htmlspecialchars($_SESSION['2fa_setup_secret'] ?? '') ?></code>
          </div>
        </div>
      </div>

      <form class="auth__form" method="POST" action="login.php" id="setupForm">
        <fieldset class="otp-field">
          <legend><?= $lx('login.s.legend', 'Code from Google Authenticator') ?></legend>
          <div class="otp" id="digitBoxes">
            <?php for ($n = 1; $n <= 6; $n++): ?>
            <input type="text" class="digit" inputmode="numeric" pattern="[0-9]*" maxlength="<?= $n === 1 ? 6 : 1 ?>" autocomplete="<?= $n === 1 ? 'one-time-code' : 'off' ?>" aria-label="<?= $lx('login.digit', 'Digit') ?> <?= $n ?>">
            <?php endfor; ?>
          </div>
        </fieldset>
        <input type="hidden" name="otp_code" id="otp_hidden">

        <div class="otp-timer">
          <span class="otp-timer__ring" id="timerCircle" aria-hidden="true">30</span>
          <span><?= $lx('login.s.timer', 'The code changes every 30 seconds. Keep your phone’s clock on automatic time.') ?></span>
        </div>

        <?php if (isset($otpError) || isset($error)): ?>
          <p class="auth__error" role="alert"><?= $loginMsg((string) ($otpError ?? $error)) ?></p>
        <?php endif; ?>

        <button class="btn btn--primary" type="submit" name="confirm_setup" id="verifyBtn" disabled><?= $lx('login.s.submit', 'Turn on 2FA') ?></button>
      </form>

      <a class="auth__back" href="login.php"><?= icon('arrow-left') ?><?= $lx('login.s.cancel', 'Cancel and go back') ?></a>
<?php endif; ?>

    </div>
  </section>
</main>
<script src="assets/login-ui.js" defer></script>

<script nonce="<?= portal_csp_nonce() ?>">
/* Digit boxes (both code panels): digits only, move on as you type, Backspace steps back,
   a pasted or autofilled 6-digit code fills every box. The button stays off until all 6 are in. */
(function () {
  const digits    = Array.from(document.querySelectorAll('.digit'));
  const hidden    = document.getElementById('otp_hidden');
  const verifyBtn = document.getElementById('verifyBtn');
  if (!digits.length) return;

  function assembleCode() {
    const code = digits.map(d => d.value).join('');
    if (hidden)    hidden.value = code;
    if (verifyBtn) verifyBtn.disabled = (code.length < 6);
  }

  function spread(text, from) {
    const chars = text.replace(/\D/g, '').slice(0, digits.length - from).split('');
    chars.forEach((ch, j) => { digits[from + j].value = ch; });
    assembleCode();
    digits[Math.min(from + chars.length, digits.length - 1)].focus();
  }

  digits.forEach((box, i) => {
    /* a filled box is selected on focus, so typing replaces its digit instead of adding to it */
    box.addEventListener('focus', () => box.select());

    box.addEventListener('input', () => {
      const clean = box.value.replace(/\D/g, '');
      if (clean.length > 1) { box.value = ''; spread(clean, i); return; }  /* autofill of the whole code */
      box.value = clean;
      assembleCode();
      if (box.value && i < digits.length - 1) digits[i + 1].focus();
    });

    box.addEventListener('keydown', e => {
      if (e.key === 'Backspace' && !box.value && i > 0) {
        digits[i - 1].focus();
        digits[i - 1].value = '';
        assembleCode();
      }
    });

    box.addEventListener('paste', e => {
      e.preventDefault();
      spread((e.clipboardData || window.clipboardData).getData('text'), 0);
    });
  });

  digits[0].focus();
})();

/* 30-second ring: the seconds left in the current code, and the ring's share of it (--p) */
(function () {
  const circle = document.getElementById('timerCircle');
  if (!circle) return;
  function tick() {
    const secs = 30 - (Math.floor(Date.now() / 1000) % 30);
    circle.textContent = secs;
    circle.style.setProperty('--p', (secs / 30 * 100).toFixed(1));
  }
  tick();
  setInterval(tick, 1000);
})();

/* QR code (setup panel only) */
const OTP_AUTH_URL = <?= json_encode($otpAuthUrl ?? '') ?>;

(function () {
  const container = document.getElementById('qrcode');
  const fallback  = document.getElementById('qrcode-fallback');
  if (!container || !OTP_AUTH_URL) return;
  if (typeof QRCode === 'undefined') { if (fallback) fallback.style.display = 'block'; return; }

  try {
    new QRCode(container, {
      text        : OTP_AUTH_URL,
      width       : 168,
      height      : 168,
      colorDark   : '#000000',
      colorLight  : '#ffffff',
      correctLevel: QRCode.CorrectLevel.M
    });
    container.removeAttribute('title');
    if (fallback) fallback.style.display = 'none';
  } catch (e) {
    if (fallback) fallback.style.display = 'block';
  }
})();
</script>

<?php
$footerMode = 'app';
include 'footer.php';
?>
</body>
</html>

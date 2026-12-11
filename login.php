<?php
require_once __DIR__ . '/partials/session.php';
include "db.php";
include "totp.php";
require_once __DIR__ . '/dms/portal_audit.php';

/* Second-factor limits: 5 wrong codes lock the account's sign-in for 15 minutes; after every wrong code the password
   must be entered again; a code (time step) that was already used is never accepted again (no replay). */
const LOGIN_OTP_MAX_FAILURES = 5;
const LOGIN_OTP_LOCK_MINUTES = 15;
const LOGIN_STEP_TTL_S       = 300;   // how long a correct password stays good for the code step
/* bcrypt of a random string nobody knows: checked for unknown emails so the response time does not reveal them */
const LOGIN_DUMMY_HASH       = '$2y$12$115yilIiw2h1YvfMeoI32.4EwVsdiltnZv.oY2FN01qHGMQPSz3Zi';
$LOCK_MSG = "Sign-in for this account is paused after too many attempts. Try again in 15 minutes.";

/** The TOTP time step (30 s) that $otp matches within ±1 step of now, or null. Same algorithm as TOTP::getCode. */
function login_totp_step(string $secret, string $otp, ?int $now = null): ?int
{
    if (!preg_match('/^\d{6}$/', $otp)) return null;
    $map = array_flip(str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
    $buf = 0; $bits = 0; $key = '';
    foreach (str_split(strtoupper($secret)) as $c) {
        if (!isset($map[$c])) continue;
        $buf = (($buf << 5) | $map[$c]) & 0xFFFFFF;
        $bits += 5;
        if ($bits >= 8) { $bits -= 8; $key .= chr(($buf >> $bits) & 0xFF); }
    }
    if ($key === '') return null;
    $base = intdiv($now ?? time(), 30);
    $found = null;
    foreach ([-1, 0, 1] as $w) {   // every window is checked (no early exit)
        $step = $base + $w;
        $h = hash_hmac('sha1', pack('N', 0) . pack('N', $step), $key, true);
        $o = ord($h[19]) & 0x0F;
        $code = (((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3])) % 1000000;
        if (hash_equals(str_pad((string) $code, 6, '0', STR_PAD_LEFT), $otp)) $found = $step;
    }
    return $found;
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

/**
 * Checks a code for user $uid under a row lock and records the result. Returns
 * ['ok' => bool, 'locked' => bool, 'user' => row|null, 'reason' => string].
 * On success with $newSecret the secret is saved (only if the account still has none).
 */
function login_check_code($conn, int $uid, string $otp, ?string $newSecret): array
{
    $audits = [];
    $out = ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'expired'];
    try {
        mysqli_begin_transaction($conn);
        $st = mysqli_prepare($conn, "SELECT id, email, role, department, totp_secret, otp_failures, otp_last_step,
                                            (otp_locked_until IS NOT NULL AND otp_locked_until > NOW()) AS locked
                                     FROM users WHERE id = ? FOR UPDATE");
        mysqli_stmt_bind_param($st, 'i', $uid);
        mysqli_stmt_execute($st);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
        $hasSecret = $row && (string) $row['totp_secret'] !== '';

        if (!$row) {
            mysqli_rollback($conn);
            return $out;
        }
        if ((int) $row['locked'] === 1) {
            mysqli_rollback($conn);
            portal_audit('login_locked', $uid, (string) $uid, 'denied', $newSecret === null ? 'otp' : 'setup');
            return ['ok' => false, 'locked' => true, 'user' => null, 'reason' => 'locked'];
        }
        if ($newSecret === null && !$hasSecret) {
            mysqli_rollback($conn);
            return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'no_2fa'];
        }
        if ($newSecret !== null && $hasSecret) {   // enrolled meanwhile (another session): never overwrite
            mysqli_rollback($conn);
            return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'enrolled'];
        }

        $secret = $newSecret ?? (string) $row['totp_secret'];
        $step = login_totp_step($secret, $otp);
        $last = $row['otp_last_step'] === null ? null : (int) $row['otp_last_step'];
        $replay = $step !== null && $last !== null && $step <= $last;

        if ($step !== null && !$replay) {
            if ($newSecret !== null) {
                $st = mysqli_prepare($conn, "UPDATE users SET totp_secret = ?, otp_failures = 0, otp_locked_until = NULL,
                                             otp_last_step = ? WHERE id = ? AND (totp_secret IS NULL OR totp_secret = '')");
                mysqli_stmt_bind_param($st, 'sii', $newSecret, $step, $uid);
            } else {
                $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = 0, otp_locked_until = NULL, otp_last_step = ? WHERE id = ?");
                mysqli_stmt_bind_param($st, 'ii', $step, $uid);
            }
            mysqli_stmt_execute($st);
            if (mysqli_stmt_affected_rows($st) !== 1) {
                mysqli_rollback($conn);
                return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'enrolled'];
            }
            mysqli_commit($conn);
            return ['ok' => true, 'locked' => false, 'user' => $row, 'reason' => 'ok'];
        }

        $fails = (int) $row['otp_failures'] + 1;
        $lockNow = $fails >= LOGIN_OTP_MAX_FAILURES;
        if ($lockNow) {
            $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = 0,
                                         otp_locked_until = NOW() + INTERVAL " . LOGIN_OTP_LOCK_MINUTES . " MINUTE WHERE id = ?");
            mysqli_stmt_bind_param($st, 'i', $uid);
        } else {
            $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'ii', $fails, $uid);
        }
        mysqli_stmt_execute($st);
        mysqli_commit($conn);

        $what = ($newSecret === null ? 'otp' : 'setup') . ($replay ? '; code already used' : '');
        portal_audit($newSecret === null ? 'login_otp_failed' : 'login_setup_failed', $uid, (string) $uid, 'denied', $what);
        if ($lockNow) {
            portal_audit('login_otp_locked', $uid, (string) $uid, 'denied',
                LOGIN_OTP_MAX_FAILURES . ' wrong codes; locked ' . LOGIN_OTP_LOCK_MINUTES . ' min');
        }
        return ['ok' => false, 'locked' => $lockNow, 'user' => null, 'reason' => $lockNow ? 'locked' : 'bad_code'];
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $x) {}
        error_log('[login] ' . $e->getMessage());
        return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'error'];
    }
}

/** Completes the sign-in for a user row returned by login_check_code. */
function login_finish(array $user): void
{
    login_clear_pending();
    login_clear_setup(true);
    session_regenerate_id(true);   // new session id after sign-in (session fixation)
    $_SESSION['dms_last_seen'] = time();   // starts the DMS idle-timeout clock
    $_SESSION['user_id']    = (int) $user['id'];
    $_SESSION['email']      = $user['email'];
    $_SESSION['role']       = $user['role'];
    $_SESSION['department'] = $user['department'];
    portal_audit('login', (int) $user['id'], (string) $user['id']);
    header('Location: ' . ($user['role'] === 'admin' ? 'admin_dashboard.php' : 'user_dashboard.php'));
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

    $stmt = mysqli_prepare($conn, "SELECT id, email, password, role, department,
                                          (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa,
                                          (otp_locked_until IS NOT NULL AND otp_locked_until > NOW()) AS locked
                                   FROM users WHERE email = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $email);
    mysqli_stmt_execute($stmt);
    $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;

    // the password is always checked (a dummy hash for unknown emails), and the lock is looked at only after a
    // correct password, so neither the answer nor its timing tells an outsider whether an account exists or is locked
    $pwOk = password_verify($pass, $user ? (string) $user['password'] : LOGIN_DUMMY_HASH) && $user !== null;

    login_clear_pending();
    login_clear_setup();

    if (!$pwOk) {
        $error = "Invalid Email or Password";
        portal_audit('login_failed', 0, null, 'denied', 'email=' . mb_substr($email, 0, 150));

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
        $r = login_check_code($conn, $pid, trim(login_post_str('otp_code')), null);
        if ($r['ok']) login_finish($r['user']);
        login_clear_pending();   // any failure: the password has to be entered again
        $error = login_code_message($r, $LOCK_MSG);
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
        if ($r['ok']) login_finish($r['user']);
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
    'Sign-in for this account is paused after too many attempts. Try again in 15 minutes.' => 'login.err.locked',
    'Two-factor authentication is not set up for this account. Contact your admin.' => 'login.err.no_2fa',
    'Two-factor authentication is already set up for this account. Sign in again.' => 'login.err.enrolled',
    'Sign-in could not be completed. Try again.' => 'login.err.error',
    'The code was not accepted. Sign in again and enter the current code from your app.' => 'login.err.bad_code',
    'Your sign-in has expired. Enter your email and password again.' => 'login.err.expired',
    "The code was not accepted. Sign in again, then enter the current code from your app. Check that your phone's clock is set automatically." => 'login.err.bad_setup_code',
];
$loginMsg = static fn(string $m): string => htmlspecialchars(isset($loginMsgKeys[$m]) ? t($loginMsgKeys[$m], $m) : $m, ENT_QUOTES, 'UTF-8');
$reqMark = '<abbr class="req" title="' . $lx('form.required', 'required') . '">*</abbr>';
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
</head>
<body class="page-login">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1" class="auth">
  <div class="auth__photo">
    <img src="assets/img/luhri-800.jpg" srcset="assets/img/luhri-800.jpg 800w, assets/img/luhri-1600.webp 1600w" sizes="(max-width: 1023px) 1px, 50vw" width="1600" height="1200" alt="<?= $lx('photo.luhri_alt', 'The diversion tunnel inlet of SJVN’s Luhri hydro project on the Satluj near Rampur') ?>" fetchpriority="high" data-source="stand-in" data-subject="Luhri hydro project">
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
          <input type="email" id="email" name="email" autocomplete="email" required<?= isset($error) ? ' aria-describedby="auth-error"' : '' ?>>
        </div>
        <div class="field">
          <label for="password"><?= $lx('login.password', 'Password') ?> <?= $reqMark ?></label>
          <input type="password" id="password" name="password" autocomplete="current-password" required>
        </div>
        <?php if (isset($error)): ?>
          <p class="auth__error" id="auth-error" role="alert"><?= $loginMsg((string) $error) ?></p>
        <?php endif; ?>
        <button class="btn btn--primary" type="submit" name="login"><?= $lx('login.submit', 'Sign in to ERP') ?></button>
      </form>

      <p class="auth__help"><?= $lx('login.help_a', 'Trouble signing in?') ?> <a href="contact.php"><?= $lx('nav.contact', 'Contact Us') ?></a> <?= $lx('login.help_b', 'or read the') ?> <a href="help.php"><?= $lx('footer.help', 'Help') ?></a> <?= $lx('login.help_c', 'page.') ?></p>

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

<script>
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

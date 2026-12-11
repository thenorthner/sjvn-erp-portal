<?php
/* Set a new password from a forgot-password link. The token is moved from the address into the session at once
   (the page then reloads without it, so it is not left in history or sent on as a referrer). The link works once,
   for 30 minutes, and every other open link of the account stops working when it is used. The new password must
   follow portal_password_problem(); sessions signed in before the change are signed out (db.php). */
require_once __DIR__ . '/partials/session.php';
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/mailer.php';
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');

if (isset($_GET['token'])) {
    $t = is_string($_GET['token']) ? $_GET['token'] : '';
    if (preg_match('/^[a-f0-9]{64}$/', $t)) $_SESSION['pw_reset_token'] = $t; else unset($_SESSION['pw_reset_token']);
    header('Location: reset_password.php');
    exit;
}

/** The open reset row for the session's token, or null. */
function pwr_row($conn, bool $lock = false): ?array
{
    $t = (string) ($_SESSION['pw_reset_token'] ?? '');
    if ($t === '') return null;
    $h = hash('sha256', $t);
    $st = mysqli_prepare($conn, "SELECT r.id, r.user_id, u.email, u.name FROM password_resets r JOIN users u ON u.id = r.user_id
                                 WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()" . ($lock ? " FOR UPDATE" : ""));
    mysqli_stmt_bind_param($st, 's', $h);
    mysqli_stmt_execute($st);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
}

$done = false; $error = null;
$row = pwr_row($conn);
if ($row && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pw  = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $pw2 = is_string($_POST['password2'] ?? null) ? $_POST['password2'] : '';
    if (!portal_csrf_ok()) {
        $error = 'The request was refused (security token). Reload the page and try again.';
    } elseif (!hash_equals($pw, $pw2)) {
        $error = 'The two passwords are not the same.';
    } elseif (($p = portal_password_problem($pw, (string) $row['email'])) !== null) {
        $error = $p;
    } else {
        try {
            mysqli_begin_transaction($conn);
            $row = pwr_row($conn, true);   // checked again under the lock: a link works once
            if (!$row) throw new RuntimeException('used');
            $uid = (int) $row['user_id'];
            $hash = password_hash($pw, PASSWORD_DEFAULT);
            $st = mysqli_prepare($conn, "UPDATE users SET password = ?, pw_changed_at = NOW(6), pw_failures = 0, pw_locked_until = NULL WHERE id = ?");
            mysqli_stmt_bind_param($st, 'si', $hash, $uid);
            mysqli_stmt_execute($st);
            $st = mysqli_prepare($conn, "UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
            mysqli_stmt_bind_param($st, 'i', $uid);
            mysqli_stmt_execute($st);
            mysqli_commit($conn);
            $done = true;
            unset($_SESSION['pw_reset_token']);
            portal_audit('password_reset', $uid, (string) $uid, 'success', 'by email link');
            portal_send_mail((string) $row['email'], 'Your SJVN ERP Portal password was changed',
                "Hello {$row['name']},\n\nThe password of your SJVN ERP Portal account was changed just now with a reset link.\n\n"
              . "If this was not you, tell the ERP & IT Applications Division at cs.sjvn@sjvn.nic.in at once.\n");
        } catch (Throwable $e) {
            try { mysqli_rollback($conn); } catch (Throwable $x) {}
            if ($e->getMessage() !== 'used') error_log('[reset_password] ' . $e->getMessage());
            $row = null;
        }
    }
}

require_once __DIR__ . '/partials/i18n.php';
$rx = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$pageTitle    = t('rp.page_title', 'Set a new password | SJVN ERP Portal');
$pageDesc     = t('rp.page_desc', 'Set a new password for your SJVN ERP Portal account.');
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
require_once __DIR__ . '/partials/auth_shell.php';
$eye = static fn(string $id): string => '<button class="auth__reveal" type="button" aria-controls="' . $id . '" aria-pressed="false" data-show="' . htmlspecialchars(t('login.pw_show', 'Show password')) . '" data-hide="' . htmlspecialchars(t('login.pw_hide', 'Hide password')) . '" title="' . htmlspecialchars(t('login.pw_show', 'Show password')) . '" hidden>' . icon('eye', 'auth__eye') . icon('eye-off', 'auth__eye-off') . '<span class="sr-only">' . htmlspecialchars(t('login.pw_show', 'Show password')) . '</span></button>';
?>
<meta name="robots" content="noindex, nofollow">
</head>
<?php auth_shell_open(t('rp.title', 'Set a new password'), t('fp.intro', 'Back into your account in a few minutes')); ?>
      <div class="auth__head">
        <h1 id="auth-h"><?= $done ? $rx('rp.done_h', 'Password changed') : $rx('rp.title', 'Set a new password') ?></h1>
        <?php if ($done): ?>
        <p class="t-lead"><?= $rx('rp.done', 'Sign in with your new password and the code from Google Authenticator. Any other place you were signed in has been signed out.') ?></p>
        <?php elseif (!$row): ?>
        <p class="t-lead"><?= $rx('rp.invalid', 'This link has expired or was already used. Ask for a new one.') ?></p>
        <?php else: ?>
        <p class="t-lead"><?= $rx('rp.lead', 'Choose a password of at least 10 characters that you do not use anywhere else.') ?></p>
        <?php endif; ?>
      </div>
      <?php if ($done): ?>
      <a class="btn btn--primary" href="login.php"><?= icon('arrow-right') ?><span><?= $rx('login.submit', 'Sign in to ERP') ?></span></a>
      <?php elseif (!$row): ?>
      <a class="btn btn--primary" href="forgot_password.php"><?= icon('arrow-right') ?><span><?= $rx('rp.again', 'Get a new link') ?></span></a>
      <?php else: ?>
      <form class="auth__form" method="POST" action="reset_password.php">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(portal_csrf_token()) ?>">
        <input type="email" name="username" value="<?= htmlspecialchars((string) $row['email']) ?>" autocomplete="username" hidden>
        <div class="field">
          <label for="password"><?= $rx('rp.new', 'New password') ?></label>
          <div class="auth__input"><?= icon('lock') ?><input type="password" id="password" name="password" autocomplete="new-password" minlength="10" maxlength="72" required><?= $eye('password') ?></div>
        </div>
        <div class="field">
          <label for="password2"><?= $rx('rp.again_pw', 'New password again') ?></label>
          <div class="auth__input"><?= icon('lock') ?><input type="password" id="password2" name="password2" autocomplete="new-password" minlength="10" maxlength="72" required><?= $eye('password2') ?></div>
        </div>
        <?php if ($error): ?><p class="auth__error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
        <button class="btn btn--primary" type="submit"><?= icon('arrow-right') ?><span><?= $rx('rp.submit', 'Save the new password') ?></span></button>
      </form>
      <?php endif; ?>
      <a class="auth__back" href="login.php"><?= icon('arrow-left') ?><?= $rx('login.back', 'Back to sign-in') ?></a>
<?php auth_shell_close(); ?>

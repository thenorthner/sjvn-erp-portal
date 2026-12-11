<?php
/* Forgot password: sends a one-time link (30 minutes) to the account's email.
   The answer is the same whether or not the email has an account. Limits: 3 links per email and 10 requests per
   network address in an hour. Only the SHA-256 of the token is stored. A new link cancels the older ones.
   The link sets a new password only; two-factor authentication is still asked at the next sign-in. */
require_once __DIR__ . '/partials/session.php';
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/mailer.php';

const PWR_TTL_MIN   = 30;
const PWR_PER_EMAIL = 3;
const PWR_PER_IP    = 10;

$sent = false; $error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    if (!portal_csrf_ok()) {
        $error = 'The request was refused (security token). Reload the page and try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        $error = 'Enter a valid email address.';
    } else {
        $count = static function (string $sql, string $v) use ($conn): int {
            $st = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param($st, 's', $v);
            mysqli_stmt_execute($st);
            return (int) mysqli_fetch_row(mysqli_stmt_get_result($st))[0];
        };
        if ($count("SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR", $ip) >= PWR_PER_IP) {
            $error = 'Too many requests from your network. Try again in an hour.';
            portal_audit('password_reset_throttled', 0, null, 'denied', 'ip limit');
        } else {
            $emailTooMany = $count("SELECT COUNT(*) FROM password_resets WHERE email_tried = ? AND created_at > NOW() - INTERVAL 1 HOUR", $email) >= PWR_PER_EMAIL;
            $st = mysqli_prepare($conn, "SELECT id, name, email FROM users WHERE email = ? AND status = 'active' LIMIT 1");
            mysqli_stmt_bind_param($st, 's', $email);
            mysqli_stmt_execute($st);
            $user = mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
            $base = portal_base_url();

            $uid = $user ? (int) $user['id'] : null;
            $hash = null;
            $token = bin2hex(random_bytes(32));
            if ($user && !$emailTooMany && $base !== '') {
                $hash = hash('sha256', $token);
                $st = mysqli_prepare($conn, "UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
                mysqli_stmt_bind_param($st, 'i', $uid);
                mysqli_stmt_execute($st);
            }
            $st = mysqli_prepare($conn, "INSERT INTO password_resets (user_id, email_tried, token_hash, ip, expires_at)
                                         VALUES (?, ?, ?, ?, NOW() + INTERVAL " . PWR_TTL_MIN . " MINUTE)");
            mysqli_stmt_bind_param($st, 'isss', $uid, $email, $hash, $ip);
            mysqli_stmt_execute($st);

            if ($hash !== null) {
                $link = $base . '/reset_password.php?token=' . $token;
                $body = "Hello {$user['name']},\n\nSomeone asked to set a new password for your SJVN ERP Portal account. "
                      . "If it was you, open this link within " . PWR_TTL_MIN . " minutes:\n\n$link\n\n"
                      . "The link works once. You will still confirm your sign-in with Google Authenticator.\n\n"
                      . "If you did not ask for this, ignore this email: your password stays the same. "
                      . "If it keeps happening, tell the ERP & IT Applications Division at cs.sjvn@sjvn.nic.in.\n";
                portal_send_mail($user['email'], 'Set a new password for the SJVN ERP Portal', $body);
                portal_audit('password_reset_requested', $uid, (string) $uid, 'success', null);
            } else {
                if ($user && $base === '') error_log('[forgot_password] PORTAL_BASE_URL is not set; no link sent');
                portal_audit('password_reset_requested', $uid ?? 0, $uid !== null ? (string) $uid : null, 'denied',
                    $user ? ($emailTooMany ? 'email limit' : 'no base url') : 'no such account');
            }
            $sent = true;
        }
    }
}

require_once __DIR__ . '/partials/i18n.php';
$fx = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$pageTitle    = t('fp.page_title', 'Forgot password | SJVN ERP Portal');
$pageDesc     = t('fp.page_desc', 'Get a link to set a new password for your SJVN ERP Portal account.');
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
require_once __DIR__ . '/partials/auth_shell.php';
?>
<meta name="robots" content="noindex, nofollow">
</head>
<?php auth_shell_open(t('fp.title', 'Forgot password'), t('fp.intro', 'Back into your account in a few minutes')); ?>
      <div class="auth__head">
        <h1 id="auth-h"><?= $fx('fp.title', 'Forgot password') ?></h1>
        <?php if ($sent): ?>
        <p class="t-lead"><?= $fx('fp.sent', 'If an account uses this email, a link to set a new password is on its way. It works for 30 minutes. Check your spam folder too.') ?></p>
        <?php else: ?>
        <p class="t-lead"><?= $fx('fp.lead', 'Enter your SJVN email. We will send a link to set a new password.') ?></p>
        <?php endif; ?>
      </div>
      <?php if (!$sent): ?>
      <form class="auth__form" method="POST" action="forgot_password.php">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(portal_csrf_token()) ?>">
        <div class="field">
          <label for="email"><?= $fx('login.email', 'Email') ?></label>
          <div class="auth__input"><?= icon('mail') ?><input type="email" id="email" name="email" autocomplete="email" placeholder="name@sjvn.nic.in" maxlength="150" required<?= $error ? ' aria-describedby="auth-error"' : '' ?>></div>
        </div>
        <?php if ($error): ?><p class="auth__error" id="auth-error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
        <button class="btn btn--primary" type="submit"><?= icon('arrow-right') ?><span><?= $fx('fp.submit', 'Send the link') ?></span></button>
      </form>
      <?php endif; ?>
      <a class="auth__back" href="login.php"><?= icon('arrow-left') ?><?= $fx('login.back', 'Back to sign-in') ?></a>
<?php auth_shell_close(); ?>

<?php
/* Sign out. Only a POST that carries the session's CSRF token ends the session (partials/signout.php prints that
   form on every page). A GET, or a POST without a valid token, never signs anyone out: it shows a small
   "Sign out?" page whose button posts back here, so another site cannot sign a user out with a link. */
require_once __DIR__ . '/partials/session.php';
require_once __DIR__ . '/dms/portal_audit.php';
include "db.php";

header('Cache-Control: no-store, private');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');

$signedIn = !empty($_SESSION['user_id']);
$isPost   = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($isPost && $signedIn && portal_csrf_ok()) {
    portal_audit('logout', (int) $_SESSION['user_id'], (string) $_SESSION['user_id']);
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'],
        'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    session_destroy();
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Signed out | SJVN ERP Portal</title>
<meta http-equiv="refresh" content="1;url=index.php">
</head>
<body>
<p>You are signed out. <a href="index.php">Go to the home page</a>.</p>
<script nonce="<?= portal_csp_nonce() ?>">
try { localStorage.removeItem("activePage"); } catch (e) {}
window.location.replace("index.php");
</script>
</body>
</html>
<?php
    exit;
}

if (!$signedIn) {
    // Nobody to sign out (already signed out, or the session timed out): go home.
    header('Location: index.php', true, 303);
    exit;
}

if ($isPost) {
    // Signed in but the token was missing or wrong: do nothing, ask again.
    http_response_code(403);
    $notice = 'Your sign-out could not be confirmed. Select Sign out again.';
}

$dashHref     = (($_SESSION['role'] ?? '') === 'admin') ? 'admin_dashboard.php' : 'user_dashboard.php';
$pageTitle    = 'Sign Out | SJVN ERP Portal | SJVN Limited';
$pageDesc     = 'Sign out of the SJVN ERP Portal.';
$pageUpdated  = '2026-12-10';
$pageKey      = '';
include 'partials/head.php';
require_once __DIR__ . '/partials/icons.php';
require_once __DIR__ . '/partials/signout.php';
?>
</head>
<body class="page-login">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1" class="auth">
  <div class="auth__photo">
    <img src="assets/img/sjvn-wind-800.jpg" srcset="assets/img/sjvn-wind-800.jpg 800w, assets/img/sjvn-wind-1800.webp 1800w" sizes="(max-width: 1023px) 1px, 50vw" width="1800" height="1197" alt="Wind turbines standing against the setting sun" data-source="sjvn.nic.in" data-subject="SJVN wind power">
  </div>

  <section class="auth__panel" aria-labelledby="auth-h">
    <div class="auth__box">
      <div class="auth__head">
        <h1 id="auth-h">Sign out of SJVN ERP?</h1>
        <p class="t-lead">You will need your password and a code from Google Authenticator to sign in again.</p>
      </div>
      <?php if (isset($notice)): ?>
        <p class="auth__error" role="alert"><?= htmlspecialchars($notice) ?></p>
      <?php endif; ?>
      <div class="auth__form">
        <?= portal_signout_button('btn btn--primary', icon('log-out') . '<span>Sign out</span>') ?>
      </div>
      <a class="auth__back" href="<?= $dashHref ?>"><?= icon('arrow-left') ?>Stay signed in and go back</a>
    </div>
  </section>
</main>

<?php
$footerMode = 'app';
include 'footer.php';
?>
</body>
</html>

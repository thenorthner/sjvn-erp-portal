<?php
/* Messages from the Feedback form (ERP admins only): read them, answer by email, and mark them as handled. Every
   change needs the CSRF token and is written to the audit log. The role is read from the database. */
require_once __DIR__ . '/partials/session.php';
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/feedback.php';
$admin = portal_require_admin($conn);
$aid = (int) $admin['id'];
header('Cache-Control: no-store, private');

$e = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$fbShow = ($_GET['show'] ?? '') === 'handled' ? 'handled' : 'open';
$fbPage = max(1, min(100000, (int) (is_string($_GET['p'] ?? null) ? $_GET['p'] : 1)));
$fbPer = 25;
$fbUrl = static fn(string $s, int $p = 1): string => 'feedback_admin.php' . (($q = http_build_query(array_filter(['show' => $s === 'handled' ? 'handled' : null, 'p' => $p > 1 ? $p : null]))) !== '' ? "?$q" : '');

$error = null; $flash = $_SESSION['feedback_flash'] ?? null; unset($_SESSION['feedback_flash']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) (is_string($_POST['id'] ?? null) ? $_POST['id'] : 0);
    $act = $_POST['act'] ?? '';
    if (!portal_csrf_ok()) {
        $error = 'The request was refused (security token). Reload the page and try again.';
    } elseif ($act === 'handled' || $act === 'reopen') {
        $st = mysqli_prepare($conn, $act === 'handled'
            ? 'UPDATE portal_feedback SET handled_at = NOW(), handled_by = ? WHERE id = ? AND handled_at IS NULL'
            : 'UPDATE portal_feedback SET handled_at = NULL, handled_by = NULL WHERE id = ? AND handled_at IS NOT NULL');
        if ($act === 'handled') mysqli_stmt_bind_param($st, 'ii', $aid, $id);
        else mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
        if (mysqli_stmt_affected_rows($st) === 1) {
            portal_audit('feedback_' . $act, $aid, null, 'success', feedback_ref($id));
            $_SESSION['feedback_flash'] = $act === 'handled' ? 'Message marked as handled.' : 'Message moved back to open.';
        }
        header('Location: ' . $fbUrl($fbShow, $fbPage));
        exit;
    }
}

$ready = (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'portal_feedback'"));
$fbN = ['open' => 0, 'handled' => 0]; $fbRows = [];
if ($ready) {
    [$fbN['open'], $fbN['handled']] = array_map('intval', mysqli_fetch_row(mysqli_query($conn, 'SELECT COALESCE(SUM(handled_at IS NULL), 0), COALESCE(SUM(handled_at IS NOT NULL), 0) FROM portal_feedback')));
    $fbPages = max(1, (int) ceil($fbN[$fbShow] / $fbPer));
    $fbPage = min($fbPage, $fbPages);
    $fbOff = ($fbPage - 1) * $fbPer;
    $st = mysqli_prepare($conn, 'SELECT f.*, u.employee_id, u.department, h.name AS handler FROM portal_feedback f
        LEFT JOIN users u ON u.id = f.user_id LEFT JOIN users h ON h.id = f.handled_by
        WHERE f.handled_at IS ' . ($fbShow === 'handled' ? 'NOT NULL ORDER BY f.handled_at DESC, f.id DESC' : 'NULL ORDER BY f.id DESC') . ' LIMIT ? OFFSET ?');
    mysqli_stmt_bind_param($st, 'ii', $fbPer, $fbOff);
    mysqli_stmt_execute($st);
    $fbRows = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
}

$pageTitle    = 'Feedback messages | SJVN ERP Portal';
$pageDesc     = 'Messages sent through the Feedback form of the SJVN ERP Portal.';
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-28';
include 'partials/head.php';
include 'partials/icons.php';
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [['Dashboard', 'admin_dashboard.php'], ['Feedback messages']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h">Feedback messages</h1>
      <p class="gp-lead">What people sent through <a href="feedback.php">the Feedback form</a>. Reply by email, then mark the message as handled.</p>
    </div>
  </section>

  <section class="gp-body" aria-label="Feedback messages">
    <div class="wrap sec mfb">
      <?php if ($flash): ?><p class="sec__note" role="status"><?= icon('check') ?><span><?= $e($flash) ?></span></p><?php endif; ?>
      <?php if ($error): ?><div class="auth__error" role="alert"><p><?= $e($error) ?></p></div><?php endif; ?>
      <?php if (!$ready): ?><div class="auth__error" role="alert"><p>The feedback table is missing. Apply sql/030_portal_feedback.sql.</p></div><?php endif; ?>

      <article class="sec__card mfb__card" aria-labelledby="fb-list-h">
        <h2 id="fb-list-h"><?= $fbShow === 'handled' ? 'Handled' : 'Open' ?> <span class="muted num"><?= $fbN[$fbShow] ?></span></h2>
        <p class="sec__small"><?php if ($fbShow === 'handled'): ?><a href="<?= $e($fbUrl('open')) ?>">Open messages (<?= $fbN['open'] ?>)</a><?php else: ?><a href="<?= $e($fbUrl('handled')) ?>">Handled messages (<?= $fbN['handled'] ?>)</a><?php endif; ?></p>
        <?php if (!$fbRows): ?>
        <p class="sec__small"><?= $fbShow === 'handled' ? 'No message has been handled yet.' : 'No open messages.' ?></p>
        <?php else: ?>
        <ul class="mfb__notes">
          <?php foreach ($fbRows as $r): $ref = feedback_ref((int) $r['id']); ?>
          <li>
            <p class="mfb__meta"><b><?= $e($ref) ?></b> · <span><?= $e(t('feedback.cat.' . $r['category'], $r['category'])) ?></span> · <time datetime="<?= $e(notices_fmt($r['created_at'], 'c')) ?>"><?= $e(notices_fmt($r['created_at'], 'd.m.Y, H:i')) ?> IST</time></p>
            <p class="mfb__note mfb__note--long"><?= $e($r['message']) ?></p>
            <p class="mfb__meta"><?= $e($r['name']) ?><?= $r['employee_id'] ? ', ' . $e($r['employee_id']) : '' ?><?= $r['department'] ? ', ' . $e($r['department']) : '' ?> · <a href="mailto:<?= $e(rawurlencode($r['email'])) ?>?subject=<?= rawurlencode("Your feedback $ref on the SJVN ERP Portal") ?>"><?= $e($r['email']) ?></a><?= $r['page'] ? ' · ' . $e($r['page']) : '' ?></p>
            <?php if (!$r['user_id']): ?><p class="mfb__meta">Sent without signing in: the name and email are not verified.</p><?php endif; ?>
            <?php if ($r['handled_at']): ?><p class="mfb__meta"><?= i18n_lang() === 'hi' ? 'निपटाने वाले' : 'Handled by' ?>: <?= $e($r['handler'] ?: '—') ?>, <?= $e(notices_fmt($r['handled_at'], 'd.m.Y, H:i')) ?> IST</p><?php endif; ?>
            <form method="POST" action="<?= $e($fbUrl($fbShow, $fbPage)) ?>" class="mfb__act">
              <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="btn btn--secondary btn--sm" type="submit" name="act" value="<?= $r['handled_at'] ? 'reopen' : 'handled' ?>"><?= $r['handled_at'] ? 'Move back to open' : 'Mark as handled' ?><span class="sr-only"> <?= $e($ref) ?></span></button>
            </form>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($fbPages > 1): ?>
        <p class="sec__small"><?php if ($fbPage > 1): ?><a href="<?= $e($fbUrl($fbShow, $fbPage - 1)) ?>">Previous page</a> · <?php endif; ?>Page <?= $fbPage ?> of <?= $fbPages ?><?php if ($fbPage < $fbPages): ?> · <a href="<?= $e($fbUrl($fbShow, $fbPage + 1)) ?>">Next page</a><?php endif; ?></p>
        <?php endif; ?>
        <?php endif; ?>
      </article>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

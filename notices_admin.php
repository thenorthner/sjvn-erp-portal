<?php
/* Notice board administration (ERP admins only): post, edit, pin, archive and restore notices.
   Every change needs the CSRF token and is written to the audit log. The role is read from the database. */
require_once __DIR__ . '/partials/session.php';
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/notices.php';
$admin = portal_require_admin($conn);
$aid = (int) $admin['id'];
header('Cache-Control: no-store, private');

$e = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$toLocal = static fn(?string $dt): string => notices_fmt($dt, 'Y-m-d\TH:i');
$fromLocal = static function (string $v): ?string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $v, notices_tz());
    return ($d && $d->format('Y-m-d\TH:i') === $v) ? $d->format('Y-m-d H:i:00') : null;
};
$load = static function (int $id) use ($conn): ?array {
    $st = mysqli_prepare($conn, "SELECT * FROM notices WHERE id = ?");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
};

$errors = []; $flash = $_SESSION['notice_flash'] ?? null; unset($_SESSION['notice_flash']);
$form = ['id' => 0, 'title' => '', 'body' => '', 'category' => 'general', 'audience' => 'staff', 'link_url' => '',
         'pinned' => 0, 'publish_at' => notices_now('Y-m-d\TH:i'), 'expires_at' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) {
        $errors[] = 'The request was refused (security token). Reload the page and try again.';
    } elseif (isset($_POST['act'], $_POST['id']) && in_array($_POST['act'], ['archive', 'restore', 'pin', 'unpin'], true)) {
        $id = (int) $_POST['id'];
        $n = $load($id);
        if (!$n) {
            $errors[] = 'That notice no longer exists.';
        } else {
            $sql = [
                'archive' => "UPDATE notices SET archived_at = NOW(), updated_by = ?, updated_at = NOW() WHERE id = ?",
                'restore' => "UPDATE notices SET archived_at = NULL, updated_by = ?, updated_at = NOW() WHERE id = ?",
                'pin'     => "UPDATE notices SET pinned = 1, updated_by = ?, updated_at = NOW() WHERE id = ?",
                'unpin'   => "UPDATE notices SET pinned = 0, updated_by = ?, updated_at = NOW() WHERE id = ?",
            ][$_POST['act']];
            $st = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param($st, 'ii', $aid, $id);
            mysqli_stmt_execute($st);
            portal_audit('notice_' . $_POST['act'], $aid, (string) $id, 'success', mb_substr($n['title'], 0, 120));
            $_SESSION['notice_flash'] = ['archive' => 'Notice archived. It no longer shows on the portal.', 'restore' => 'Notice restored.',
                                         'pin' => 'Notice pinned to the top.', 'unpin' => 'Notice unpinned.'][$_POST['act']];
            header('Location: notices_admin.php');
            exit;
        }
    } elseif (isset($_POST['save'])) {
        $s = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
        $form = ['id' => (int) ($_POST['id'] ?? 0), 'title' => preg_replace('/\s+/u', ' ', $s('title')), 'body' => str_replace("\r\n", "\n", $s('body')),
                 'category' => $s('category'), 'audience' => $s('audience'), 'link_url' => $s('link_url'),
                 'pinned' => isset($_POST['pinned']) ? 1 : 0, 'publish_at' => $s('publish_at'), 'expires_at' => $s('expires_at')];
        $len = static fn(string $v): int => mb_strlen($v, 'UTF-8');
        if ($len($form['title']) < 5 || $len($form['title']) > 160) $errors[] = 'Write a title of 5 to 160 characters.';
        if ($len($form['body']) < 10 || $len($form['body']) > 4000) $errors[] = 'Write the notice in 10 to 4,000 characters.';
        if (!isset(NOTICE_CATEGORIES[$form['category']])) $errors[] = 'Choose a type.';
        if (!in_array($form['audience'], ['public', 'staff'], true)) $errors[] = 'Choose who can see it.';
        if (!notices_link_ok($form['link_url'])) $errors[] = 'The link must be a page of this portal (for example pdf.php?m=fi) or an https:// address.';
        $pub = $fromLocal($form['publish_at']);
        $exp = $form['expires_at'] === '' ? null : $fromLocal($form['expires_at']);
        if ($pub === null) $errors[] = 'Enter when the notice starts to show.';
        if ($form['expires_at'] !== '' && $exp === null) $errors[] = 'Enter a valid end date, or leave it empty.';
        if ($pub !== null && $exp !== null && $exp <= $pub) $errors[] = 'The end must be after the start.';
        if ($form['id'] > 0 && !$load($form['id'])) $errors[] = 'That notice no longer exists.';
        if (!$errors) {
            $link = $form['link_url'] === '' ? null : $form['link_url'];
            if ($form['id'] > 0) {
                $st = mysqli_prepare($conn, "UPDATE notices SET title=?, body=?, category=?, audience=?, link_url=?, pinned=?, publish_at=?, expires_at=?, updated_by=?, updated_at=NOW() WHERE id=?");
                mysqli_stmt_bind_param($st, 'sssssissii', $form['title'], $form['body'], $form['category'], $form['audience'], $link, $form['pinned'], $pub, $exp, $aid, $form['id']);
                mysqli_stmt_execute($st);
                $nid = $form['id'];
                portal_audit('notice_edit', $aid, (string) $nid, 'success', mb_substr($form['title'], 0, 120));
                $_SESSION['notice_flash'] = 'Notice saved.';
            } else {
                $st = mysqli_prepare($conn, "INSERT INTO notices (title, body, category, audience, link_url, pinned, publish_at, expires_at, created_by) VALUES (?,?,?,?,?,?,?,?,?)");
                mysqli_stmt_bind_param($st, 'sssssissi', $form['title'], $form['body'], $form['category'], $form['audience'], $link, $form['pinned'], $pub, $exp, $aid);
                mysqli_stmt_execute($st);
                $nid = (int) mysqli_insert_id($conn);
                portal_audit('notice_create', $aid, (string) $nid, 'success', mb_substr($form['title'], 0, 120));
                $_SESSION['notice_flash'] = notices_ts($pub) > time() ? 'Notice scheduled. It shows from ' . notices_fmt($pub, 'j M Y, g:i a') . '.' : 'Notice posted.';
            }
            header('Location: notices_admin.php');
            exit;
        }
    }
} elseif (isset($_GET['edit'])) {
    $n = $load((int) $_GET['edit']);
    if ($n) {
        $form = ['id' => (int) $n['id'], 'title' => $n['title'], 'body' => $n['body'], 'category' => $n['category'], 'audience' => $n['audience'],
                 'link_url' => (string) $n['link_url'], 'pinned' => (int) $n['pinned'], 'publish_at' => $toLocal($n['publish_at']), 'expires_at' => $toLocal($n['expires_at'])];
    }
}

$all = mysqli_fetch_all(mysqli_query($conn, "SELECT id, title, category, audience, pinned, publish_at, expires_at, archived_at,
    CASE WHEN archived_at IS NOT NULL THEN 'archived' WHEN publish_at > NOW() THEN 'scheduled'
         WHEN expires_at IS NOT NULL AND expires_at <= NOW() THEN 'expired' ELSE 'live' END AS state
    FROM notices ORDER BY (archived_at IS NOT NULL), pinned DESC, publish_at DESC, id DESC LIMIT 200"), MYSQLI_ASSOC);
$stateLabel = ['live' => 'Live', 'scheduled' => 'Scheduled', 'expired' => 'Ended', 'archived' => 'Archived'];

$pageTitle    = 'Notices | SJVN ERP Portal';
$pageDesc     = 'Post and manage notices on the SJVN ERP Portal.';
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
$editing = $form['id'] > 0;
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [['Dashboard', 'admin_dashboard.php'], ['Notices']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h">Notices</h1>
      <p class="gp-lead">Circulars, ERP downtime and new manuals for SJVN staff. Live notices show on the home page and on <a href="notices.php">the notice board</a>.</p>
    </div>
  </section>

  <section class="gp-body" aria-label="Manage notices">
    <div class="wrap sec nad">
      <?php if ($flash): ?><p class="sec__note" role="status"><?= icon('check') ?><span><?= $e($flash) ?></span></p><?php endif; ?>

      <article class="sec__card" aria-labelledby="form-h" id="notice-form">
        <h2 id="form-h"><?= $editing ? 'Edit notice' : 'Post a notice' ?></h2>
        <?php if ($errors): ?>
        <div class="auth__error" role="alert"><?php foreach ($errors as $er): ?><p><?= $e($er) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <form class="sec__form nad__form" method="POST" action="notices_admin.php">
          <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
          <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
          <div class="field nad__wide"><label for="n-title">Title</label>
            <input id="n-title" name="title" value="<?= $e($form['title']) ?>" maxlength="160" required></div>
          <div class="field nad__wide"><label for="n-body">Notice</label>
            <p class="field__hint" id="n-body-hint">Plain text. Leave an empty line between paragraphs.</p>
            <textarea id="n-body" name="body" rows="6" maxlength="4000" aria-describedby="n-body-hint" required><?= $e($form['body']) ?></textarea></div>
          <div class="field"><label for="n-cat">Type</label>
            <select id="n-cat" name="category"><?php foreach (NOTICE_CATEGORIES as $k => $v): ?><option value="<?= $k ?>"<?= $form['category'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="n-aud">Who can see it</label>
            <select id="n-aud" name="audience">
              <option value="staff"<?= $form['audience'] === 'staff' ? ' selected' : '' ?>>Signed-in staff only</option>
              <option value="public"<?= $form['audience'] === 'public' ? ' selected' : '' ?>>Everyone, also without signing in</option>
            </select></div>
          <div class="field"><label for="n-pub">Show from</label>
            <input id="n-pub" name="publish_at" type="datetime-local" value="<?= $e($form['publish_at']) ?>" required></div>
          <div class="field"><label for="n-exp">Show until <span class="muted">(optional)</span></label>
            <input id="n-exp" name="expires_at" type="datetime-local" value="<?= $e($form['expires_at']) ?>"></div>
          <div class="field nad__wide"><label for="n-link">Link <span class="muted">(optional)</span></label>
            <p class="field__hint" id="n-link-hint">A page of this portal, like pdf.php?m=fi, or an https:// address.</p>
            <input id="n-link" name="link_url" value="<?= $e($form['link_url']) ?>" maxlength="300" aria-describedby="n-link-hint" inputmode="url"></div>
          <label class="nad__check nad__wide"><input type="checkbox" name="pinned" value="1"<?= $form['pinned'] ? ' checked' : '' ?>> Pin to the top</label>
          <div class="nad__actions nad__wide">
            <button class="btn btn--primary" type="submit" name="save" value="1"><?= $editing ? 'Save changes' : 'Post notice' ?></button>
            <?php if ($editing): ?><a class="btn btn--secondary" href="notices_admin.php">Cancel</a><?php endif; ?>
          </div>
        </form>
      </article>

      <article class="sec__card nad__list" aria-labelledby="list-h">
        <h2 id="list-h">All notices <span class="muted num"><?= count($all) ?></span></h2>
        <?php if (!$all): ?>
        <p class="sec__small">No notices yet. The first one you post shows on the home page.</p>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="prof__tbl">
          <caption class="sr-only">All notices, newest first</caption>
          <thead><tr><th scope="col">Notice</th><th scope="col">Status</th><th scope="col">Shows</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($all as $n): $st = $n['state']; ?>
            <tr>
              <td><strong class="nad__t"><?= $n['pinned'] ? icon('pin', 'nad__pin') : '' ?><?= $e($n['title']) ?></strong>
                <span class="nad__meta"><?= $e(NOTICE_CATEGORIES[$n['category']] ?? $n['category']) ?> · <?= $n['audience'] === 'public' ? 'Everyone' : 'Staff' ?></span></td>
              <td><span class="nad__state nad__state--<?= $st ?>"><?= $stateLabel[$st] ?></span></td>
              <td class="num"><?= $e(notices_date($n['publish_at'])) ?><?= $n['expires_at'] ? ' – ' . $e(notices_date($n['expires_at'])) : '' ?></td>
              <td><div class="nad__acts">
                <a class="btn btn--ghost btn--sm" href="notices_admin.php?edit=<?= (int) $n['id'] ?>#notice-form">Edit</a>
                <?php foreach ($st === 'archived' ? ['restore' => 'Restore'] : [($n['pinned'] ? 'unpin' : 'pin') => ($n['pinned'] ? 'Unpin' : 'Pin'), 'archive' => 'Archive'] as $act => $lbl): ?>
                <form method="POST" action="notices_admin.php"<?= $act === 'archive' ? ' data-confirm="Archive this notice? It stops showing on the portal."' : '' ?>>
                  <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
                  <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                  <button class="btn btn--ghost btn--sm" type="submit" name="act" value="<?= $act ?>"><?= $lbl ?><span class="sr-only">: <?= $e($n['title']) ?></span></button>
                </form>
                <?php endforeach; ?>
              </div></td>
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

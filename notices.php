<?php
/* Notice board: live notices (circulars, ERP downtime, new manuals, general), pinned first then newest.
   Everyone sees public notices; signed-in staff also see staff notices. Filter by type, 10 per page. */
require_once __DIR__ . '/partials/session.php';
include "db.php";
require_once __DIR__ . '/partials/notices.php';
require_once __DIR__ . '/partials/i18n.php';

$staff = notices_staff($conn);
$cat = is_string($_GET['type'] ?? null) && isset(NOTICE_CATEGORIES[$_GET['type']]) ? $_GET['type'] : null;
$page = max(1, min(500, (int) ($_GET['page'] ?? 1)));
$per = 10;
[$rows, $total] = notices_live($conn, $staff, $per, ($page - 1) * $per, $cat);
$pages = max(1, (int) ceil($total / $per));
if ($staff) header('Cache-Control: no-store, private');

$nx = static fn(string $k, string $f): string => htmlspecialchars(t($k, $f), ENT_QUOTES, 'UTF-8');
$e  = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$catIcon = ['circular' => 'file-text', 'downtime' => 'wrench', 'manual' => 'book-open', 'general' => 'megaphone'];
$qs = static fn(?string $c, int $p): string => 'notices.php' . (($q = http_build_query(array_filter(['type' => $c, 'page' => $p > 1 ? $p : null]))) ? '?' . $q : '');
$isAdmin = ($_SESSION['role'] ?? '') === 'admin' && $staff;

$pageTitle    = t('nb.page_title', 'Notice board | SJVN ERP Portal');
$pageDesc     = t('nb.page_desc', 'Circulars, ERP downtime and new user manuals from the ERP & IT Applications Division of SJVN Limited.');
$pageKeywords = 'SJVN notices, ERP circulars, ERP downtime, SAP manuals';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[t('nb.title', 'Notice board')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $nx('nb.title', 'Notice board') ?></h1>
      <p class="gp-lead"><?= $nx('nb.lead', 'Circulars, ERP downtime and new user manuals from the ERP & IT Applications Division.') ?>
        <?php if (!$staff): ?><?= $nx('nb.signin_more', 'Sign in to see notices for staff as well.') ?><?php endif; ?></p>
      <?php if ($isAdmin): ?><a class="btn btn--secondary nb__admin" href="notices_admin.php"><?= icon('megaphone') ?><?= $nx('nb.manage', 'Post or manage notices') ?></a><?php endif; ?>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $nx('nb.title', 'Notice board') ?>">
    <div class="wrap nb">
      <nav class="nb__filters" aria-label="<?= $nx('nb.filter', 'Filter notices by type') ?>">
        <a href="<?= $qs(null, 1) ?>"<?= $cat === null ? ' aria-current="page"' : '' ?>><?= $nx('nb.all', 'All') ?></a>
        <?php foreach (NOTICE_CATEGORIES as $k => $v): ?>
        <a href="<?= $qs($k, 1) ?>"<?= $cat === $k ? ' aria-current="page"' : '' ?>><?= $nx('nb.cat.' . $k, $v) ?></a>
        <?php endforeach; ?>
      </nav>

      <?php if (!$rows): ?>
      <p class="nb__empty"><?= $nx('nb.empty', 'No notices right now.') ?></p>
      <?php else: ?>
      <ol class="nb__list">
        <?php foreach ($rows as $n): ?>
        <li class="nb__item<?= $n['pinned'] ? ' is-pinned' : '' ?>" id="n-<?= (int) $n['id'] ?>">
          <span class="nb__ic" aria-hidden="true"><?= icon($catIcon[$n['category']] ?? 'megaphone') ?></span>
          <article aria-labelledby="nt-<?= (int) $n['id'] ?>">
            <p class="nb__meta">
              <span><?= $nx('nb.cat.' . $n['category'], NOTICE_CATEGORIES[$n['category']] ?? '') ?></span>
              <time datetime="<?= $e(notices_fmt($n['publish_at'], 'c')) ?>"><?= $e(notices_date($n['publish_at'])) ?></time>
              <?php if ($n['pinned']): ?><span class="nb__flag"><?= icon('pin') ?><?= $nx('nb.pinned', 'Pinned') ?></span><?php endif; ?>
              <?php if (!$n['pinned'] && notices_is_new($n['publish_at'])): ?><span class="nb__flag nb__flag--new"><?= $nx('nb.new', 'New') ?></span><?php endif; ?>
              <?php if ($n['audience'] === 'staff'): ?><span class="nb__flag"><?= $nx('nb.staff', 'Staff only') ?></span><?php endif; ?>
            </p>
            <h2 id="nt-<?= (int) $n['id'] ?>"><?= $e($n['title']) ?></h2>
            <div class="nb__body"><?= notices_body_html($n['body']) ?></div>
            <?php if ($n['expires_at']): ?><p class="nb__until"><?= $nx('nb.until', 'Shown until') ?> <?= $e(notices_fmt($n['expires_at'], 'j M Y, g:i a')) ?></p><?php endif; ?>
            <?php if ($n['link_url']): $ext = notices_is_external($n['link_url']); ?>
            <a class="link nb__link" href="<?= $e($n['link_url']) ?>"<?= $ext ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><?= $nx('nb.open', 'Open') ?><?= icon($ext ? 'external-link' : 'arrow-right') ?></a>
            <?php endif; ?>
          </article>
        </li>
        <?php endforeach; ?>
      </ol>
      <?php if ($pages > 1): ?>
      <nav class="nb__pages" aria-label="<?= $nx('nb.pages', 'Pages') ?>">
        <?php if ($page > 1): ?><a href="<?= $qs($cat, $page - 1) ?>" rel="prev"><?= $nx('nb.prev', 'Newer') ?></a><?php endif; ?>
        <span class="num"><?= $page ?> / <?= $pages ?></span>
        <?php if ($page < $pages): ?><a href="<?= $qs($cat, $page + 1) ?>" rel="next"><?= $nx('nb.next', 'Older') ?></a><?php endif; ?>
      </nav>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

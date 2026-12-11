<?php
/* "Was this helpful?" results for the user manuals (ERP admins only): per manual, how many found it helpful, how many
   did not, how many saved it, and what readers said was missing. Read-only. The role is read from the database. */
require_once __DIR__ . '/partials/session.php';
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
include "db.php";
require_once __DIR__ . '/partials/notices.php';   /* notices_fmt() for India time */
$admin = portal_require_admin($conn);
header('Cache-Control: no-store, private');
require __DIR__ . '/partials/manuals_data.php';

$e = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$nameOf = [];
foreach ($libAll as $d) $nameOf[$d['key']] = $d;

$rows = [];
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT manual_key, SUM(helpful = 1), SUM(helpful = 0), MAX(updated_at) FROM manual_feedback GROUP BY manual_key")) as [$k, $y, $n, $last]) {
    $rows[$k] = ['yes' => (int) $y, 'no' => (int) $n, 'saved' => 0, 'last' => $last];
}
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT manual_key, COUNT(*) FROM manual_favourites GROUP BY manual_key")) as [$k, $c]) {
    $rows[$k] ??= ['yes' => 0, 'no' => 0, 'saved' => 0, 'last' => null];
    $rows[$k]['saved'] = (int) $c;
}
$rows = array_filter($rows, fn($k) => isset($nameOf[$k]), ARRAY_FILTER_USE_KEY);
/* the manuals that most need work first: most "no" answers, then the lowest share of "yes" */
uasort($rows, fn($a, $b) => [$b['no'], $a['yes']] <=> [$a['no'], $b['yes']]);

$comments = mysqli_fetch_all(mysqli_query($conn,
    "SELECT f.manual_key, f.comment, f.updated_at, u.name, u.department FROM manual_feedback f
     LEFT JOIN users u ON u.id = f.user_id
     WHERE f.helpful = 0 AND f.comment IS NOT NULL ORDER BY f.updated_at DESC LIMIT 50"), MYSQLI_ASSOC);
$tot = ['yes' => array_sum(array_column($rows, 'yes')), 'no' => array_sum(array_column($rows, 'no')), 'saved' => array_sum(array_column($rows, 'saved'))];

$pageTitle    = 'Manual feedback | SJVN ERP Portal';
$pageDesc     = 'Which SJVN user manuals readers found helpful, and what they said was missing.';
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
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
      <?php $crumbs = [['Dashboard', 'admin_dashboard.php'], ['Manual feedback']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h">Manual feedback</h1>
      <p class="gp-lead">What signed-in staff answered to “Was this helpful?” in <a href="pdf.php">the user manuals</a>, and what they said was missing. Manuals with the most “no” answers come first.</p>
    </div>
  </section>

  <section class="gp-body" aria-label="Manual feedback">
    <div class="wrap sec mfb">
      <div class="dash-stats">
        <div class="dash-stat"><span class="dash-stat__label">Found it helpful</span><span class="dash-stat__fig num"><?= $tot['yes'] ?></span><span class="dash-stat__sub">“Yes” answers</span></div>
        <div class="dash-stat"><span class="dash-stat__label">Something was missing</span><span class="dash-stat__fig num"><?= $tot['no'] ?></span><span class="dash-stat__sub">“No” answers, <?= count($comments) ?> with a note</span></div>
        <div class="dash-stat"><span class="dash-stat__label">Saved by readers</span><span class="dash-stat__fig num"><?= $tot['saved'] ?></span><span class="dash-stat__sub">Across <?= count(array_filter($rows, fn($r) => $r['saved'])) ?> manuals</span></div>
      </div>

      <article class="sec__card mfb__card" aria-labelledby="by-h">
        <h2 id="by-h">By manual <span class="muted num"><?= count($rows) ?></span></h2>
        <?php if (!$rows): ?>
        <p class="sec__small">No answers yet. Readers rate a manual from the bar above it when they open it.</p>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="prof__tbl mfb__tbl">
          <caption class="sr-only">Answers per manual, the most “no” answers first</caption>
          <thead><tr><th scope="col">Manual</th><th scope="col" class="num">Helpful</th><th scope="col" class="num">Not helpful</th><th scope="col">Share helpful</th><th scope="col" class="num">Saved</th></tr></thead>
          <tbody>
          <?php foreach ($rows as $k => $r): $d = $nameOf[$k]; $n = $r['yes'] + $r['no']; $pct = $n ? (int) round(100 * $r['yes'] / $n) : null; ?>
            <tr>
              <td><a href="pdf.php?doc=<?= rawurlencode($k) ?>"><?= $e($d['name']) ?></a><span class="mfb__where"><?= $e($d['where']) ?><?= isset($libDate[$k]) ? ' · updated ' . $e(lib_month($libDate[$k])) : '' ?></span></td>
              <td class="num"><?= $r['yes'] ?></td>
              <td class="num<?= $r['no'] ? ' mfb__no' : '' ?>"><?= $r['no'] ?></td>
              <td><?php if ($pct === null): ?><span class="muted">No answers</span><?php else: ?><span class="mfb__bar" aria-hidden="true"><i style="width: <?= $pct ?>%"></i></span><span class="num"><?= $pct ?>%</span><?php endif; ?></td>
              <td class="num"><?= $r['saved'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>
      </article>

      <article class="sec__card mfb__card" aria-labelledby="notes-h">
        <h2 id="notes-h">What readers said was missing <span class="muted num"><?= count($comments) ?></span></h2>
        <?php if (!$comments): ?>
        <p class="sec__small">No notes yet. A reader who answers “no” can say what was missing.</p>
        <?php else: ?>
        <ul class="mfb__notes">
          <?php foreach ($comments as $c): $d = $nameOf[$c['manual_key']] ?? null; ?>
          <li>
            <p class="mfb__note">“<?= $e($c['comment']) ?>”</p>
            <p class="mfb__meta"><?= $d ? '<a href="pdf.php?doc=' . rawurlencode($c['manual_key']) . '">' . $e($d['name']) . '</a>' : $e($c['manual_key']) ?> · <?= $e($c['name'] ?: 'A former user') ?><?= $c['department'] ? ', ' . $e($c['department']) : '' ?> · <time datetime="<?= $e(notices_fmt($c['updated_at'], 'c')) ?>"><?= $e(notices_fmt($c['updated_at'], 'd.m.Y, H:i')) ?> IST</time></p>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </article>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

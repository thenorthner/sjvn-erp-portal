<?php
/* Employee directory: active staff by name, employee ID, department, email and (if they allow it) mobile number.
   Signed-in staff only, never indexed, never cached. Search by name, employee ID or email; filter by department;
   25 per page. Designation and office extension are not in the user master yet (they come with the HR sync). */
require_once __DIR__ . '/partials/session.php';
include "db.php";

$uid = (int) ($_SESSION['user_id'] ?? 0);
if ($uid <= 0) { header('Location: login.php'); exit; }
header('Cache-Control: no-store, private');
$st = mysqli_prepare($conn, "SELECT role FROM users WHERE id = ? AND status = 'active'");
mysqli_stmt_bind_param($st, 'i', $uid);
mysqli_stmt_execute($st);
$meRole = mysqli_fetch_row(mysqli_stmt_get_result($st))[0] ?? null;
if ($meRole === null) { header('Location: login.php'); exit; }

$q = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 80)) : '';
$dept = is_string($_GET['dept'] ?? null) ? trim(mb_substr($_GET['dept'], 0, 100)) : '';
$page = max(1, min(1000, (int) ($_GET['page'] ?? 1)));
$per = 25;

$depts = array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT department FROM users WHERE status = 'active' AND department <> '' AND department <> 'ALL' ORDER BY department")), 0);
if ($dept !== '' && !in_array($dept, $depts, true)) $dept = '';

$where = "status = 'active'";
$types = '';
$args = [];
if ($q !== '') {
    $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
    $where .= ' AND (LOWER(name) LIKE ? OR LOWER(employee_id) LIKE ? OR LOWER(email) LIKE ?)';
    $types .= 'sss';
    array_push($args, $like, $like, $like);
}
if ($dept !== '') { $where .= ' AND department = ?'; $types .= 's'; $args[] = $dept; }

$st = mysqli_prepare($conn, "SELECT COUNT(*) FROM users WHERE $where");
if ($args) mysqli_stmt_bind_param($st, $types, ...$args);
mysqli_stmt_execute($st);
$total = (int) mysqli_fetch_row(mysqli_stmt_get_result($st))[0];
$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$off = ($page - 1) * $per;
$st = mysqli_prepare($conn, "SELECT name, employee_id, email, department, phone, phone_in_directory FROM users WHERE $where ORDER BY name LIMIT $per OFFSET $off");
if ($args) mysqli_stmt_bind_param($st, $types, ...$args);
mysqli_stmt_execute($st);
$people = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);

require_once __DIR__ . '/partials/i18n.php';
$e = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$link = static fn(array $over) => 'directory.php?' . http_build_query(array_filter(array_merge(['q' => $q, 'dept' => $dept, 'page' => $page], $over), static fn($v) => $v !== '' && $v !== 1 && $v !== null));
$pageTitle    = 'Employee directory | SJVN ERP Portal';
$pageDesc     = 'Find SJVN colleagues by name, employee ID or department.';
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-12';
include 'partials/head.php';
include 'partials/icons.php';
$home = $meRole === 'admin' ? 'admin_dashboard.php' : 'user_dashboard.php';
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [['Dashboard', $home], ['Employee directory']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h">Employee directory</h1>
      <p class="gp-lead">Find a colleague by name, employee ID or email, or browse a department.</p>
    </div>
  </section>

  <section class="gp-body" aria-label="Employee directory">
    <div class="wrap dir">
      <form class="dir__search" method="GET" action="directory.php" role="search">
        <div class="field">
          <label for="dir-q">Name, employee ID or email</label>
          <input type="search" id="dir-q" name="q" value="<?= $e($q) ?>" maxlength="80" autocomplete="off">
        </div>
        <div class="field">
          <label for="dir-dept">Department</label>
          <select id="dir-dept" name="dept">
            <option value="">All departments</option>
            <?php foreach ($depts as $d): ?>
            <option value="<?= $e($d) ?>"<?= $d === $dept ? ' selected' : '' ?>><?= $e($d) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="btn btn--primary" type="submit"><?= icon('search') ?>Search</button>
      </form>

      <p class="dir__count" role="status">
        <?php if ($total === 0): ?>No one matches<?= $q !== '' ? ' "' . $e($q) . '"' : '' ?><?= $dept !== '' ? ' in ' . $e($dept) : '' ?>.
        <?php else: ?><?= $total === 1 ? '1 person' : number_format($total) . ' people' ?><?= $dept !== '' ? ' in ' . $e($dept) : '' ?><?= $pages > 1 ? ', page ' . $page . ' of ' . $pages : '' ?>
        <?php endif; ?>
      </p>

      <?php if ($people): ?>
      <ul class="dir__list">
        <?php foreach ($people as $p):
            $ini = '';
            foreach (array_slice(preg_split('/\s+/', trim((string) $p['name']), -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $w) $ini .= mb_strtoupper(mb_substr($w, 0, 1));
            $tel = (int) $p['phone_in_directory'] === 1 ? trim((string) $p['phone']) : '';
        ?>
        <li class="dir__card">
          <span class="dir__avatar" aria-hidden="true"><?= $e($ini ?: '?') ?></span>
          <div class="dir__who">
            <p class="dir__name"><?= $e($p['name']) ?></p>
            <p class="dir__meta"><?= $p['department'] === 'ALL' ? 'All departments' : $e($p['department']) ?> · <span class="num"><?= $e($p['employee_id']) ?></span></p>
          </div>
          <div class="dir__contact">
            <a href="mailto:<?= $e($p['email']) ?>"><?= icon('mail') ?><span><?= $e($p['email']) ?></span></a>
            <?php if ($tel !== ''): ?>
            <a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', $tel)) ?>"><?= icon('phone') ?><span class="num"><?= $e($tel) ?></span></a>
            <?php endif; ?>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>

      <?php if ($pages > 1): ?>
      <nav class="dir__pager" aria-label="Pages">
        <?php if ($page > 1): ?><a class="btn btn--secondary btn--sm" href="<?= $e($link(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn--secondary btn--sm" href="<?= $e($link(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
      </nav>
      <?php endif; ?>

      <p class="sec__small">Mobile numbers are shown only for people who allow it. Hide or show yours in <a href="profile.php">My profile</a>. Wrong details? Ask an ERP admin to correct them.</p>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

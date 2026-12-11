<?php
require_once __DIR__ . '/partials/session.php';
include "db.php";

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'user') {
  header("Location: login.php");
  exit;
}

$department = $_SESSION['department'] ?? '';

/* ---- presentation data (read-only) ----
   login.php stores user_id, email, role and department in the session, not the name,
   so the name is read once from the users table for the greeting. */
$email    = $_SESSION['email'] ?? '';
$fullName = $_SESSION['name'] ?? '';
if ($fullName === '' && isset($_SESSION['user_id'])) {
  try {
    $nameStmt = mysqli_prepare($conn, "SELECT name FROM users WHERE id = ? LIMIT 1");
    $nameUid  = (int) $_SESSION['user_id'];
    mysqli_stmt_bind_param($nameStmt, 'i', $nameUid);
    mysqli_stmt_execute($nameStmt);
    $nameRow  = mysqli_fetch_assoc(mysqli_stmt_get_result($nameStmt));
    $fullName = trim($nameRow['name'] ?? '');
  } catch (Throwable $e) {
    $fullName = '';
  }
}
$firstName = $fullName !== '' ? explode(' ', $fullName)[0] : '';

$pageTitle    = 'My Dashboard | SJVN ERP Portal | SJVN Limited';
$pageDesc     = 'Your department documents, user manuals, Employee Self Service and the holiday calendar on the SJVN ERP Portal.';
$pageKeywords = 'SJVN ERP dashboard, department documents, user manuals, Employee Self Service, holiday calendar';
$pageUpdated  = '2026-12-10';
$pageKey      = '';
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/holidays.php';
include 'partials/format.php';

date_default_timezone_set('Asia/Kolkata');
$today = new DateTimeImmutable('today');
$next  = null;
foreach ($HOLIDAYS as $d => $hname) { if ($d >= $today->format('Y-m-d')) { $next = [$d, $hname]; break; } }

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);

/* department -> icon, and the manuals that exist for it */
$deptIcons = [
  'HR' => 'users', 'Finance' => 'coins', 'Commercial' => 'chart-line',
  'PM' => 'folder-kanban', 'PO' => 'receipt', 'ESS' => 'user-round',
];
/* 'ALL' is a real department value (admin form: "All departments"): such a user picks a department first */
$allDepts  = ($department === 'ALL');
$deptLabel = $allDepts ? 'All departments' : $department;
$deptIcon  = $deptIcons[$department] ?? 'building-2';
$manuals = [
  'HR'      => ['pdf.php?m=hr', 'Human resource manuals', 'Leave, medical, loans, PMS, transfers'],
  'Finance' => ['pdf.php?m=finance', 'SAP Finance manuals', 'Assets, EMD, ledger, TDS, vendor invoices'],
];
[$manualHref, $manualTitle, $manualLine] = $manuals[$department] ?? ['pdf.php', 'User manuals', 'All 20 SAP modules, each opens in the browser'];
$manualAction = fn($title) => 'Open ' . ($title === 'SAP Finance manuals' ? $title : lcfirst($title));
/* for the empty documents state: each department's manuals link (JS picks the one for the department on screen) */
$manualFor = ['' => ['pdf.php', 'Open user manuals']];
foreach ($manuals as $d => $m) { $manualFor[$d] = [$m[0], $manualAction($m[1])]; }

$essUrl = 'https://portal.sjvn.co.in:44300/irj/portal';
$arrow  = '<svg class="m-arrow" viewBox="0 0 12 12" aria-hidden="true"><path class="m-arrow__stem" d="M1 6h8"/><path class="m-arrow__head" d="M4.5 2.5 8 6l-3.5 3.5"/></svg>';
?>
</head>
<body class="page-user">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1" class="app">
  <aside class="app-side" aria-label="Dashboard">
    <div class="app-side__who">
      <b><?= $fullName !== '' ? $h($fullName) : 'Signed in' ?></b>
      <span><?= $department === '' ? 'No department assigned' : ($allDepts ? 'All departments' : $h($department) . ' department') ?></span>
    </div>
    <button class="app-nav" type="button" data-view="overview" aria-current="page" onclick="dashboard(this)"><?= icon('layout-dashboard') ?>Overview</button>
    <?php if ($department !== ''): ?>
    <?php if ($allDepts): ?>
    <button class="app-nav" type="button" data-view="dept" onclick="dashboard()"><?= icon('building-2') ?>Departments</button>
    <?php else: ?>
    <button class="app-nav" type="button" data-view="dept" onclick="openDepartment(userDept, this)"><?= icon($deptIcon) ?>My department</button>
    <?php endif; ?>
    <?php endif; ?>
    <a class="app-nav" href="dms.php"><?= icon('folder-open') ?>Documents</a>
    <a class="app-nav" href="pdf.php"><?= icon('book-open') ?>User Manuals</a>
    <a class="app-nav" href="portal.php"><?= icon('grid-2x2') ?>Web Portals</a>
    <?php require_once __DIR__ . '/partials/signout.php'; ?>
    <?= portal_signout_button('app-nav app-nav--end', icon('log-out') . 'Sign out', 'Sign out of SJVN ERP?') ?>
  </aside>

  <div class="app-main">
    <?php $crumbs = [['My Dashboard']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
    <div class="app-head">
      <div>
        <h1><?= $firstName !== '' ? 'Welcome, ' . $h($firstName) : 'Welcome' ?></h1>
        <p class="app-head__meta">
          <?php if ($allDepts): ?>
            <span>You can open the documents of every department.</span>
          <?php elseif ($department !== ''): ?>
            <span>You are assigned to the <?= $h($department) ?> department.</span>
          <?php else: ?>
            <span>Your account has no department yet. Ask the <a class="link" href="contact.php"><?= with_abbr('ERP') ?> team</a> to set one.</span>
          <?php endif; ?>
          <?php if ($email !== ''): ?><span>Signed in as <?= $h($email) ?></span><?php endif; ?>
        </p>
      </div>
    </div>

    <div id="content">
      <!-- view 1: overview -->
      <div id="view-overview" class="view-stack">
        <?php if ($allDepts): ?>
        <section class="panel-box" aria-labelledby="dept-h">
          <div class="panel-head">
            <div>
              <h2 id="dept-h" tabindex="-1">Departments</h2>
              <p>Technical and functional documents for each department.</p>
            </div>
          </div>
          <div class="dept-grid">
            <?php foreach ($deptIcons as $d => $ic): ?>
            <button class="dept" type="button" data-dept="<?= $h($d) ?>" onclick="openDepartment(this.dataset.dept)">
              <span class="ic-tile"><?= icon($ic) ?></span>
              <b><?= $h($d) ?></b>
              <span>Technical and functional documents</span>
            </button>
            <?php endforeach; ?>
          </div>
        </section>
        <?php elseif ($department !== ''): ?>
        <section class="panel-box" aria-labelledby="dept-h">
          <div class="panel-head">
            <div>
              <h2 id="dept-h" tabindex="-1">Your department</h2>
              <p>Technical and functional documents for your team.</p>
            </div>
          </div>
          <button class="dept dept--wide" type="button" onclick="openDepartment(userDept)">
            <span class="ic-tile"><?= icon($deptIcon) ?></span>
            <b><?= $h($department) ?> department</b>
            <span>Technical documents and functional documents</span>
            <span class="dept__go">Open documents <?= $arrow ?></span>
          </button>
        </section>
        <?php endif; ?>

        <section class="panel-box" aria-labelledby="links-h">
          <div class="panel-head">
            <div>
              <h2 id="links-h" tabindex="-1">Quick links</h2>
              <p>Manuals for your work, <?= with_abbr('ESS') ?> and the holiday list.</p>
            </div>
          </div>
          <div class="dept-grid">
            <a class="dept" href="<?= $h($manualHref) ?>">
              <span class="ic-tile"><?= icon('book-open') ?></span>
              <b><?= $h($manualTitle) ?></b>
              <span><?= $h($manualLine) ?></span>
            </a>
            <a class="dept" href="<?= $h($essUrl) ?>" target="_blank" rel="noopener">
              <span class="ic-tile"><?= logo_img('sap', '', 26) ?></span>
              <b>Employee Self Service<span class="sr-only"> (opens in a new window)</span></b>
              <span>Leave, payslips, claims and your records</span>
            </a>
            <a class="dept" href="calender.php">
              <span class="ic-tile"><?= icon('calendar-days') ?></span>
              <b>Holiday Calendar <?= $HOLIDAY_YEAR ?></b>
              <?php if ($next):
                $nd   = new DateTimeImmutable($next[0]);
                $days = (int) $today->diff($nd)->days; ?>
              <span>Next: <?= $h($next[1]) ?>, <?= fmt_date($nd, 'l, d.m.Y') ?> · <?= $days === 0 ? 'today' : 'in ' . $days . ($days === 1 ? ' day' : ' days') ?></span>
              <?php else: ?>
              <span><?= count($HOLIDAYS) ?> holidays on SJVN’s <?= $HOLIDAY_YEAR ?> list</span>
              <?php endif; ?>
            </a>
          </div>
        </section>
      </div>

      <!-- view 2: one department, two document types -->
      <section id="view-dept" class="panel-box" aria-labelledby="deptview-h" hidden>
        <div class="panel-head">
          <div>
            <h2 id="deptview-h" tabindex="-1"><span data-slot="dept"></span> department</h2>
            <p>Choose the kind of document you need.</p>
          </div>
          <button class="btn btn--secondary btn--sm btn--back" type="button" onclick="dashboard()"><?= icon('arrow-left') ?>Back to overview</button>
        </div>
        <div class="dept-grid dept-grid--two">
          <button class="dept" type="button" data-type="technical" onclick="openDocs(this.dataset.dept, 'technical')">
            <span class="ic-tile"><?= icon('drafting-compass') ?></span>
            <b>Technical documents</b>
            <span>System and configuration documents</span>
          </button>
          <button class="dept" type="button" data-type="functional" onclick="openDocs(this.dataset.dept, 'functional')">
            <span class="ic-tile"><?= icon('file-text') ?></span>
            <b>Functional documents</b>
            <span>Process and user documents</span>
          </button>
        </div>
      </section>

      <!-- view 3: the documents of one type -->
      <section id="view-docs" class="panel-box" aria-labelledby="docs-h" hidden>
        <div class="panel-head">
          <div>
            <h2 id="docs-h" tabindex="-1"><span data-slot="type"></span> documents</h2>
            <p><span data-slot="dept"></span> department</p>
          </div>
          <button class="btn btn--secondary btn--sm btn--back" type="button" data-back-dept onclick="openDepartment(this.dataset.dept)"><?= icon('arrow-left') ?>Back to <span data-slot="dept"></span></button>
        </div>
        <div id="docs-body" aria-live="polite"></div>
      </section>

      <template id="tpl-docs-empty">
        <div class="docs-empty">
          <span class="ic-tile"><?= icon('folder-open') ?></span>
          <p>Documents for <span data-slot="dept"></span> are not published yet.</p>
          <a class="link" href="<?= $h($manualHref) ?>" data-manual><?= $h($manualAction($manualTitle)) ?></a>
        </div>
      </template>
    </div>
  </div>
</main>

<?php $footerMode = 'app'; include 'footer.php'; ?>

<script>
const userDept = <?= json_encode($department, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const manualFor = <?= json_encode($manualFor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let docsRequest = 0;

const views = {
  overview: document.getElementById('view-overview'),
  dept: document.getElementById('view-dept'),
  docs: document.getElementById('view-docs')
};

/* show one view, mark the side nav, move focus to the view's heading */
function show(name, focusEl){
  Object.entries(views).forEach(([k, el]) => { el.hidden = k !== name; });
  document.querySelectorAll('.app-side [data-view]').forEach(b => {
    if (b.dataset.view === (name === 'docs' ? 'dept' : name)) b.setAttribute('aria-current', 'page');
    else b.removeAttribute('aria-current');
  });
  if (focusEl) focusEl.focus({ preventScroll: false });
}

function fill(root, slot, text){
  root.querySelectorAll('[data-slot="' + slot + '"]').forEach(n => { n.textContent = text; });
}

/* DASHBOARD */
function dashboard(el){
  show('overview', el ? null : document.getElementById(userDept ? 'dept-h' : 'links-h'));
}

/* OPEN DEPARTMENT */
function openDepartment(dept, el){
  dept = String(dept || userDept);
  if (dept === 'ALL') { dashboard(); return; } /* "all departments": choose one on the overview first */
  fill(views.dept, 'dept', dept);
  views.dept.querySelectorAll('[data-type]').forEach(b => { b.dataset.dept = dept; });
  show('dept', el ? null : document.getElementById('deptview-h'));
}

/* LOAD DOCUMENTS (documents.php?dept=&type=) */
function openDocs(dept, type){
  dept = String(dept || userDept);
  const label = type === 'technical' ? 'Technical' : 'Functional';
  fill(views.docs, 'type', label);
  fill(views.docs, 'dept', dept);
  views.docs.querySelector('[data-back-dept]').dataset.dept = dept;
  const body = document.getElementById('docs-body');
  body.innerHTML = '';
  const status = document.createElement('p');
  status.className = 'docs-status';
  status.textContent = 'Loading ' + label.toLowerCase() + ' documents…';
  body.appendChild(status);
  show('docs', document.getElementById('docs-h'));

  const ticket = ++docsRequest; /* a slower, older request never overwrites the view on screen */
  const empty = () => {
    if (ticket !== docsRequest) return;
    const node = document.getElementById('tpl-docs-empty').content.cloneNode(true);
    fill(node, 'dept', dept);
    const [href, action] = Object.hasOwn(manualFor, dept) ? manualFor[dept] : manualFor[''];
    const link = node.querySelector('[data-manual]');
    link.href = href;
    link.textContent = action;
    body.innerHTML = '';
    body.appendChild(node);
  };

  fetch('documents.php?dept=' + encodeURIComponent(dept) + '&type=' + encodeURIComponent(type))
    .then(res => res.ok ? res.text() : Promise.reject(res.status))
    .then(data => {
      if (ticket !== docsRequest) return;
      /* documents.php answers with an HTML fragment. A whole page means the endpoint is missing: php -S falls back
         to index.php with status 200 for a file that does not exist, so the status alone cannot be trusted. */
      if (!data.trim() || /<!doctype|<html[\s>]|<body[\s>]/i.test(data)) { empty(); return; }
      body.innerHTML = data;
    })
    .catch(empty);
}


/* AUTO LOAD */
show('overview');
</script>
</body>
</html>

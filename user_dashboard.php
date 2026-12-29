<?php
require_once __DIR__ . '/partials/session.php';
include "db.php";

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'user') {
  header('Location: ' . (!empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'admin' ? 'admin_dashboard.php' : 'login.php'));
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

/* overview data: notices, recent documents, account security, the sign-in before this one */
require __DIR__ . '/dms/bootstrap.php';   // $DMS_CFG and the DMS permission checks (db.php is already loaded)
require_once __DIR__ . '/partials/dashboard_data.php';
$uid       = (int) ($_SESSION['user_id'] ?? 0);
[$dashNotices, $dashNoticeTotal] = notices_live($conn, notices_staff($conn), 3);
$dashDocs  = dash_documents();
$dashCodes = twofa_backup_remaining($conn, $uid);
$dash2fa   = (function () use ($conn, $uid): bool {
    $st = mysqli_prepare($conn, "SELECT totp_secret IS NOT NULL AND totp_secret <> '' FROM users WHERE id = ?");
    mysqli_stmt_bind_param($st, 'i', $uid);
    mysqli_stmt_execute($st);
    return (bool) (mysqli_fetch_row(mysqli_stmt_get_result($st))[0] ?? false);
})();
$dashPrev  = dash_prev_signin($uid);
$dashFails = dash_failed_since($uid, $dashPrev['ts'] ?? null);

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
    <button class="app-nav" type="button" data-view="overview" aria-current="page" data-act="overview"><?= icon('layout-dashboard') ?>Overview</button>
    <?php if ($department !== ''): ?>
    <?php if ($allDepts): ?>
    <button class="app-nav" type="button" data-view="dept" data-act="dashboard"><?= icon('building-2') ?>Departments</button>
    <?php else: ?>
    <button class="app-nav" type="button" data-view="dept" data-act="myDept"><?= icon($deptIcon) ?>My department</button>
    <?php endif; ?>
    <?php endif; ?>
    <a class="app-nav" href="dms.php"><?= icon('folder-open') ?>Documents</a>
    <a class="app-nav" href="profile.php"><?= icon('circle-user') ?>My profile</a>
    <a class="app-nav" href="directory.php"><?= icon('users') ?>Employee directory</a>
    <a class="app-nav" href="security.php"><?= icon('shield-check') ?>Account security</a>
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
          <?php if ($dashPrev): ?><span>Last sign-in <?= $h(dash_ago(dash_utc_ts($dashPrev['ts']))) ?>, <?= $h(dash_device($dashPrev['user_agent'])) ?></span><?php endif; ?>
        </p>
      </div>
    </div>

    <div id="content">
      <!-- view 1: overview -->
      <div id="view-overview" class="view-stack">
        <?php if ($dashFails > 0): ?>
        <p class="dash-alert" role="status"><?= icon('shield-check') ?><span><b><?= $dashFails ?> failed sign-in <?= $dashFails === 1 ? 'attempt' : 'attempts' ?></b> on your account since your last sign-in. If this was not you, <a href="security.php">change your password</a> and tell the ERP team. <a href="profile.php#act-h">See the activity</a></span></p>
        <?php endif; ?>

        <div class="dash-stats">
          <a class="dash-stat" href="dms.php">
            <span class="dash-stat__label">Document workspaces</span>
            <span class="dash-stat__fig num"><?= $dashDocs['state'] === 'ok' ? (int) $dashDocs['workspaces'] : '–' ?></span>
            <span class="dash-stat__sub"><?= $dashDocs['state'] === 'expired' ? 'Open Documents to sign back in' : ($dashDocs['state'] === 'none' ? 'None given to you yet' : 'Open Documents') ?></span>
          </a>
          <a class="dash-stat" href="notices.php">
            <span class="dash-stat__label">Live notices</span>
            <span class="dash-stat__fig num"><?= (int) $dashNoticeTotal ?></span>
            <span class="dash-stat__sub"><?= $dashNoticeTotal ? 'Circulars, downtime, manuals' : 'Nothing new' ?></span>
          </a>
          <?php if ($dash2fa): ?>
          <a class="dash-stat<?= $dashCodes <= 2 ? ' is-warn' : '' ?>" href="security.php">
            <span class="dash-stat__label">Backup codes left</span>
            <span class="dash-stat__fig num"><?= $dashCodes ?><span class="dash-stat__of"> of <?= TWOFA_BACKUP_COUNT ?></span></span>
            <span class="dash-stat__sub"><?= $dashCodes <= 2 ? 'Make new codes before you run out' : 'Two-factor sign-in is on' ?></span>
          </a>
          <?php else: ?>
          <a class="dash-stat is-warn" href="security.php">
            <span class="dash-stat__label">Two-factor sign-in</span>
            <span class="dash-stat__fig">Off</span>
            <span class="dash-stat__sub">You set it up with Google Authenticator at your next sign-in</span>
          </a>
          <?php endif; ?>
        </div>

        <div class="dash-two">
          <section class="panel-box" aria-labelledby="dn-h">
            <div class="panel-head">
              <div><h2 id="dn-h">Notices</h2><p>From the ERP &amp; IT Applications Division.</p></div>
              <a class="link" href="notices.php">All notices</a>
            </div>
            <?php if (!$dashNotices): ?>
            <p class="dash-empty">No notices right now.</p>
            <?php else: ?>
            <ul class="dash-list">
              <?php foreach ($dashNotices as $n): ?>
              <li><a href="notices.php#n-<?= (int) $n['id'] ?>">
                <span class="dash-list__t"><?php if ($n['pinned']): ?><?= icon('pin', 'dash-list__pin') ?><?php endif; ?><?= $h($n['title']) ?></span>
                <span class="dash-list__m"><?= $h(NOTICE_CATEGORIES[$n['category']] ?? '') ?> · <?= $h(notices_date($n['publish_at'])) ?><?php if (notices_is_new($n['publish_at'])): ?> · <b class="dash-new">New</b><?php endif; ?></span>
              </a></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </section>

          <section class="panel-box" aria-labelledby="dd-h">
            <div class="panel-head">
              <div><h2 id="dd-h">Recent documents</h2><p>The latest changes in your department’s files.</p></div>
              <a class="link" href="dms.php">Documents</a>
            </div>
            <?php if ($dashDocs['state'] === 'expired'): ?>
            <p class="dash-empty">Your Documents session has timed out. <a class="link" href="dms.php">Open Documents</a> to see recent files.</p>
            <?php elseif ($dashDocs['state'] === 'none'): ?>
            <p class="dash-empty">You have no document workspace yet. Your department admin adds you to one.</p>
            <?php elseif (!$dashDocs['docs']): ?>
            <p class="dash-empty">No documents yet. Uploads in your department show here.</p>
            <?php else: ?>
            <ul class="dash-list">
              <?php foreach ($dashDocs['docs'] as $d): $ext = strtoupper(pathinfo($d['name'], PATHINFO_EXTENSION) ?: 'FILE'); ?>
              <li><a href="dms.php#ws=<?= $h($d['workspace_id']) ?>&amp;f=<?= $h($d['folder_id']) ?>&amp;d=<?= $h($d['id']) ?>">
                <span class="dash-list__t"><span class="dash-ext" aria-hidden="true"><?= $h(mb_substr($ext, 0, 4)) ?></span><?= $h($d['title'] ?: $d['name']) ?></span>
                <span class="dash-list__m"><?= $h($d['workspace']) ?> · <?= $h($d['folder_name']) ?> · <?= $h(dash_ago(notices_ts($d['updated_at']))) ?></span>
              </a></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </section>
        </div>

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
            <button class="dept" type="button" data-dept="<?= $h($d) ?>" data-act="dept">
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
          <button class="dept dept--wide" type="button" data-act="myDeptWide">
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
              <span>Next: <?= $h($next[1]) ?>, <?= fmt_date($nd, 'l, d.m.Y') ?> · <?= $days === 0 ? 'today' : 'in ' . $days . ($days === 1 ? ' day' : ' days') ?><?= ($only = $holOnly($next[0])) ? ' · ' . $only : '' ?></span>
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
          <button class="btn btn--secondary btn--sm btn--back" type="button" data-act="dashboard"><?= icon('arrow-left') ?>Back to overview</button>
        </div>
        <div class="dept-grid dept-grid--two">
          <button class="dept" type="button" data-type="technical" data-act="docs">
            <span class="ic-tile"><?= icon('drafting-compass') ?></span>
            <b>Technical documents</b>
            <span>System and configuration documents</span>
          </button>
          <button class="dept" type="button" data-type="functional" data-act="docs">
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
          <button class="btn btn--secondary btn--sm btn--back" type="button" data-back-dept data-act="dept"><?= icon('arrow-left') ?>Back to <span data-slot="dept"></span></button>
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

<script nonce="<?= portal_csp_nonce() ?>">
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
portalActions.register({
  overview: function(el){ dashboard(el); },
  dashboard: function(){ dashboard(); },
  myDept: function(el){ openDepartment(userDept, el); },
  myDeptWide: function(){ openDepartment(userDept); },
  dept: function(el){ openDepartment(el.dataset.dept); },
  docs: function(el){ openDocs(el.dataset.dept, el.dataset.type); }
});
</script>
</body>
</html>

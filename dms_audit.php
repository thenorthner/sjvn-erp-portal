<?php
/*
 * DMS audit log (Auditor screen). Reads only through dms_admin_api.php: audit, audit_export, audit_verify.
 * Auditors (dms_role_assignments 'auditor': org-wide or one project) read the log. A Super Admin who is not an
 * auditor may only run the integrity check. Everyone else gets a plain "not available" page with a 404 status,
 * the same answer the API gives, so the page does not reveal that the screen exists.
 * Behaviour: assets/dms-audit.js (fills the table with textContent only).
 */
require __DIR__ . '/dms/bootstrap.php';

$u = dms_require_user();
$isAuditor = dms_is_auditor($u);
$canVerify = $isAuditor || $u['is_super'];
$isProjAdmin = (bool) array_filter($u['assignments'], fn($a) => $a['role'] === 'project_admin');

if (!$canVerify) {
    dms_audit('audit_read', null, null, null, 'denied');
    http_response_code(404);
}

$auditScope = 'none';
if ($isAuditor) {
    $auditScope = 'project';
    foreach ($u['assignments'] as $a) {
        if ($a['role'] === 'auditor' && $a['project_id'] === null) { $auditScope = 'org'; break; }
    }
}

$pageTitle    = 'Audit log | Document Management System | SJVN Limited';
$pageDesc     = 'Read and export the tamper-evident audit log of the SJVN Document Management System.';
$pageKeywords = 'SJVN DMS, audit log, document management, integrity check';
$pageKey      = '';
$footerMode   = 'app';
$headExtra    = '<meta name="csrf-token" content="' . dms_h(dms_csrf_token()) . '">' . "\n" . dms_theme_head() . <<<'CSS'
<style>
.page-dms-audit .app-main > .flash:empty { display: none; }
.page-dms-audit .app-head h1:focus { outline: none; }
.page-dms-audit .app-head h1:focus-visible { outline: 2px solid var(--focus); outline-offset: 4px; border-radius: 2px; }
.page-dms-audit .aud-form { grid-template-columns: repeat(3, minmax(0, 1fr)); max-width: none; }
.page-dms-audit .aud-form .btn-row { grid-column: 1 / -1; }
.page-dms-audit .aud-tbl td { vertical-align: top; }
.page-dms-audit .aud-tbl td.aud-time { white-space: nowrap; font: 400 12px/18px var(--d-mono); color: var(--d-ink-2); }
.page-dms-audit .aud-tbl td.aud-detail { max-width: 28rem; overflow-wrap: anywhere; }
.page-dms-audit .aud-tbl td.aud-obj, .page-dms-audit .aud-tbl td.aud-ip { overflow-wrap: anywhere; font: 400 12px/18px var(--d-mono); color: var(--d-ink-2); }
.page-dms-audit .aud-tbl small { display: block; color: var(--muted); font-size: var(--t-label); }
.page-dms-audit .aud-tbl tr.is-denied td { background: rgb(163 48 43 / .035); }
.page-dms-audit .aud-tbl tr.is-denied td:first-child { box-shadow: inset 3px 0 0 var(--d-err); }
.page-dms-audit .aud-tbl tr.is-error td:first-child { box-shadow: inset 3px 0 0 var(--d-ink-2); }
.page-dms-audit .aud-tbl tr.is-bg td { background: rgb(143 92 16 / .045); }
.page-dms-audit .aud-tbl tr.is-bg td:first-child { box-shadow: inset 3px 0 0 var(--d-warn); }
.page-dms-audit .aud-res { display: inline-flex; align-items: center; gap: 6px; min-height: 22px; padding: 0 8px; border-radius: 6px; font: 500 12px/1 var(--d-sans); white-space: nowrap; background: var(--d-sunk); color: var(--d-ink-2); box-shadow: inset 0 0 0 1px var(--d-line); }
.page-dms-audit .aud-res::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.page-dms-audit .aud-res--success { color: var(--d-ok); background: var(--d-ok-soft); box-shadow: inset 0 0 0 1px rgb(44 106 76 / .18); }
.page-dms-audit .aud-res--denied { color: var(--d-err); background: var(--d-err-soft); box-shadow: inset 0 0 0 1px rgb(163 48 43 / .2); }
.page-dms-audit .aud-res--error { color: var(--d-ink); background: var(--d-sunk); box-shadow: inset 0 0 0 1px var(--d-line-2); }
.page-dms-audit .aud-act { font: 500 13px/18px var(--d-mono); color: var(--d-ink); overflow-wrap: anywhere; }
.page-dms-audit .aud-act--bg { display: inline-block; padding: 0 6px; border-radius: 6px; background: var(--d-warn-soft); color: var(--d-warn); box-shadow: inset 0 0 0 1px rgb(143 92 16 / .22); }
.page-dms-audit .aud-legend { display: flex; flex-wrap: wrap; gap: var(--s-2) var(--s-5); font-size: var(--t-small); color: var(--muted); margin: 0; padding: 0; list-style: none; }
.page-dms-audit .aud-legend i { display: inline-block; width: 14px; height: 14px; margin-right: var(--s-2); vertical-align: -2px; border-radius: 2px; }
.page-dms-audit .aud-legend .k-denied { background: var(--d-err); }
.page-dms-audit .aud-legend .k-bg { background: var(--d-warn); }
.page-dms-audit .aud-pager { display: flex; flex-wrap: wrap; gap: var(--s-3); align-items: center; justify-content: space-between; }
.page-dms-audit .aud-pager p { margin: 0; font: 400 13px/20px var(--d-mono); color: var(--d-ink-3); }
.page-dms-audit .aud-verify { font: 500 14px/20px var(--d-sans); margin: 0; }
.page-dms-audit .aud-verify--ok { color: var(--ok); }
.page-dms-audit .aud-verify--bad { color: var(--err); }
.page-dms-audit .aud-empty { padding: var(--s-5); color: var(--muted); }
@media (max-width: 1023px) { .page-dms-audit .aud-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 599px)  { .page-dms-audit .aud-form { grid-template-columns: 1fr; } }
</style>
CSS;
include __DIR__ . '/partials/head.php';
include_once __DIR__ . '/partials/icons.php';

/* the filters the page was opened with (bookmarkable); the JS re-reads them from the URL */
$q = static fn(string $k, int $max = 120): string => is_string($_GET[$k] ?? null) ? mb_substr(trim((string) $_GET[$k]), 0, $max) : '';
$fUser = $q('user'); $fAct = $q('act', 40); $fRes = $q('result', 10); $fFrom = $q('from', 10); $fTo = $q('to', 10); $fObj = $q('object_id', 64);
?>
<script src="assets/dms-audit.js" defer></script>
</head>
<body class="page-admin page-dms-audit dms-ui">
<?php include __DIR__ . '/header.php'; ?>

<main id="main-content" tabindex="-1" class="app">
  <aside class="app-side" aria-label="Document Management System">
    <div class="app-side__who">
      <b><?= dms_h($u['name']) ?></b>
      <?php if (!empty($u['employee_id'])): ?><span>Employee ID <?= dms_h($u['employee_id']) ?></span><?php endif; ?>
      <span><?= $isAuditor ? ($auditScope === 'org' ? 'Auditor (all projects)' : 'Auditor (assigned projects)') : ($u['is_super'] ? 'Super Admin' : 'DMS user') ?></span>
    </div>
    <a class="app-nav" href="dms.php"><?= icon('folder-open') ?>Documents</a>
    <?php if ($u['is_super'] || $isProjAdmin): ?>
    <a class="app-nav" href="dms_admin.php"><?= icon('cog') ?>DMS administration</a>
    <?php endif; ?>
    <?php if ($canVerify): ?>
    <a class="app-nav" href="dms_audit.php" aria-current="page"><?= icon('shield-check') ?>Audit log</a>
    <?php endif; ?>
    <a class="app-nav" href="<?= $u['is_super'] ? 'admin_dashboard.php' : 'user_dashboard.php' ?>"><?= icon('layout-dashboard') ?>Dashboard</a>
    <?php require_once __DIR__ . '/partials/signout.php'; ?>
    <?= portal_signout_button('app-nav app-nav--end', icon('log-out') . 'Sign out') ?>
  </aside>

  <div class="app-main">
    <?php $crumbs = [['Documents', 'dms.php'], ['Audit log']]; $crumbsClass = 'crumbs--inline'; include __DIR__ . '/partials/breadcrumb.php'; ?>

<?php if (!$canVerify): ?>
    <div class="app-head">
      <div>
        <h1 id="view-h" tabindex="-1">Page not available</h1>
        <p>This page is not available to your account.</p>
      </div>
    </div>
    <section class="panel-box" aria-labelledby="na-h">
      <h2 id="na-h">You are not authorised to see this page</h2>
      <p>The audit log of the Document Management System is open only to people who hold the Auditor role.
         If your work needs it, ask the IT department (Super Admin) to give you the Auditor role.</p>
      <div class="btn-row">
        <a class="btn btn--primary" href="dms.php">Go to Documents</a>
        <a class="btn btn--secondary" href="<?= $u['is_super'] ? 'admin_dashboard.php' : 'user_dashboard.php' ?>">Go to your dashboard</a>
      </div>
    </section>
<?php else: ?>
    <div class="app-head">
      <div>
        <h1 id="view-h" tabindex="-1">Audit log</h1>
        <p><?php if ($isAuditor): ?>
          Every action in the Document Management System, newest first<?= $auditScope === 'org' ? ', for all projects' : ', for the projects you audit' ?>.
          Each row is chained to the one before it, so an edited or deleted row shows up in the integrity check.
        <?php else: ?>
          As Super Admin you can check that the audit log has not been changed. Reading the log is for Auditors only.
        <?php endif; ?></p>
      </div>
      <?php if ($isAuditor): ?>
      <a class="btn btn--secondary" id="aud-export" href="dms_admin_api.php?action=audit_export" download><?= icon('download') ?>Export CSV</a>
      <?php endif; ?>
    </div>

    <p class="flash" id="flash" role="status" aria-live="polite"></p>

    <section class="panel-box" aria-labelledby="verify-h">
      <div class="panel-head">
        <h2 id="verify-h">Log integrity</h2>
        <p>Recomputes the hash chain over every row of the log.</p>
      </div>
      <div class="btn-row">
        <button class="btn btn--secondary" type="button" id="aud-verify-btn"><?= icon('shield-check') ?>Verify log integrity</button>
        <p class="aud-verify" id="aud-verify-out" role="status" aria-live="polite"></p>
      </div>
    </section>

    <?php if ($isAuditor): ?>
    <section class="panel-box" aria-labelledby="filter-h">
      <h2 id="filter-h">Filter the log</h2>
      <form class="form aud-form" id="aud-filter" method="get" action="dms_audit.php" role="search" aria-labelledby="filter-h">
        <div class="field">
          <label for="f-user">Person</label>
          <input id="f-user" name="user" value="<?= dms_h($fUser) ?>" maxlength="120" autocomplete="off" aria-describedby="f-user-hint">
          <small id="f-user-hint" class="form__note">Employee ID, email, or part of the name.</small>
        </div>
        <div class="field">
          <label for="f-act">Action</label>
          <select id="f-act" name="act" data-initial="<?= dms_h($fAct) ?>">
            <option value="">All actions</option>
            <?php if ($fAct !== ''): ?><option value="<?= dms_h($fAct) ?>" selected><?= dms_h($fAct) ?></option><?php endif; ?>
          </select>
        </div>
        <div class="field">
          <label for="f-res">Result</label>
          <select id="f-res" name="result">
            <option value="">All results</option>
            <?php foreach (['success' => 'Success', 'denied' => 'Denied', 'error' => 'Error'] as $k => $lbl): ?>
            <option value="<?= $k ?>"<?= $fRes === $k ? ' selected' : '' ?>><?= $lbl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="f-from">From date (India time, IST)</label>
          <input id="f-from" name="from" type="date" value="<?= dms_h(preg_match('/^\d{4}-\d{2}-\d{2}$/', $fFrom) ? $fFrom : '') ?>" aria-describedby="f-date-hint">
        </div>
        <div class="field">
          <label for="f-to">To date (India time, IST)</label>
          <input id="f-to" name="to" type="date" value="<?= dms_h(preg_match('/^\d{4}-\d{2}-\d{2}$/', $fTo) ? $fTo : '') ?>" aria-describedby="f-date-hint">
          <small id="f-date-hint" class="form__note">Whole days in India time (IST, UTC+5:30), from 00:00 on the first day to the end of the last day.</small>
        </div>
        <div class="field">
          <label for="f-obj">Object ID</label>
          <input id="f-obj" name="object_id" value="<?= dms_h($fObj) ?>" maxlength="64" autocomplete="off" spellcheck="false" aria-describedby="f-obj-hint">
          <small id="f-obj-hint" class="form__note">The exact ID of a document, folder, user or workspace.</small>
        </div>
        <div class="btn-row">
          <button class="btn btn--primary" type="submit"><?= icon('search') ?>Show results</button>
          <button class="btn btn--secondary" type="reset" id="aud-clear">Clear filters</button>
        </div>
        <p class="form__status" data-form-status></p>
      </form>
    </section>

    <section class="panel-box" aria-labelledby="rows-h">
      <div class="panel-head">
        <h2 id="rows-h" tabindex="-1">Log entries</h2>
        <ul class="aud-legend" aria-label="Row colours">
          <li><i class="k-denied" aria-hidden="true"></i>Refused (denied) action</li>
          <li><i class="k-bg" aria-hidden="true"></i>Break-glass emergency access</li>
        </ul>
      </div>
      <p class="form__note" id="aud-tz">All times are shown in India time (IST, UTC+5:30). The CSV export keeps them in UTC (column ts_utc).</p>
      <div class="tbl-wrap">
        <table class="tbl aud-tbl" id="aud-table" aria-describedby="aud-count aud-tz">
          <caption class="sr-only">Audit log entries, newest first</caption>
          <thead>
            <tr>
              <th scope="col">Time (IST)</th>
              <th scope="col">Person</th>
              <th scope="col">Role</th>
              <th scope="col">Action</th>
              <th scope="col">Object</th>
              <th scope="col">Workspace</th>
              <th scope="col">IP address</th>
              <th scope="col">Result</th>
              <th scope="col">Detail</th>
            </tr>
          </thead>
          <tbody id="aud-rows">
            <tr><td colspan="9" class="aud-empty">Loading the log…</td></tr>
          </tbody>
        </table>
      </div>
      <nav class="aud-pager" aria-label="Pages of the audit log">
        <p id="aud-count" role="status" aria-live="polite"></p>
        <div class="btn-row">
          <button class="btn btn--secondary btn--sm" type="button" id="aud-prev" disabled>Newer entries</button>
          <button class="btn btn--secondary btn--sm" type="button" id="aud-next" disabled>Older entries</button>
        </div>
      </nav>
    </section>
    <?php endif; ?>
<?php endif; ?>
  </div>
</main>

<?php if ($canVerify): ?>
<script type="application/json" id="aud-config"><?= json_encode(['canRead' => $isAuditor, 'pageSize' => 100], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>
<?php include __DIR__ . '/footer.php'; ?>
</body>
</html>

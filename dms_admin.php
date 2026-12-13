<?php
/*
 * DMS administration: projects, departments (workspaces), storage quotas, administrator roles and break-glass.
 * For Super Admins (users.role 'admin') and Project Admins. Nobody reads document content on this page:
 * every figure and list comes from dms_admin_api.php, which checks every action again on the server.
 * Behaviour: assets/dms-admin.js. Page-only styles: assets/dms-admin.css.
 */
require __DIR__ . '/dms/bootstrap.php';

$u = dms_require_user();

$isSuper   = (bool) $u['is_super'];
$managed   = dms_managed_project_ids($u);          // null = every project (Super Admin)
$canManage = $isSuper || ($managed !== null && $managed !== []);
$isAuditor = dms_is_auditor($u);
$hasAudit  = is_file(__DIR__ . '/dms_audit.php');
$hasDms    = is_file(__DIR__ . '/dms.php');
$csrf      = dms_csrf_token();
$bgHours   = (int) ($DMS_CFG['break_glass_hours'] ?? 2);

$whoName   = (string) ($u['name'] ?? '');
$whoEmail  = (string) ($u['email'] ?? '');
$roleLabel = $isSuper ? 'Super Admin' : ($canManage ? 'Project Admin' : ($isAuditor ? 'Auditor' : 'User'));
$dashHref  = $isSuper ? 'admin_dashboard.php' : 'user_dashboard.php';

$pageTitle    = 'DMS administration | SJVN ERP Portal | SJVN Limited';
$pageDesc     = 'Manage Document Management System projects, departments, storage quotas and administrator roles.';
$pageKeywords = 'SJVN DMS administration, document management, projects, departments, storage quota, roles';
$pageUpdated  = '2026-12-10';
$pageKey      = '';
$footerMode   = 'app';
$headExtra    = '<meta name="csrf-token" content="' . dms_h($csrf) . '">' . "\n"
              . dms_theme_head()
              . '<link rel="stylesheet" href="assets/dms-admin.css">';
include 'partials/head.php';
include 'partials/icons.php';
?>
</head>
<body class="page-admin page-dms-admin dms-ui">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1" class="app">
  <aside class="app-side" aria-label="DMS administration">
    <div class="app-side__who">
      <b><?= dms_h($whoName !== '' ? $whoName : 'Signed in') ?></b>
      <?php if ($whoEmail !== ''): ?><span><?= dms_h($whoEmail) ?></span><?php endif; ?>
      <span><?= dms_h($roleLabel) ?> · Document Management</span>
    </div>
    <?php if ($canManage): ?>
    <button class="app-nav" type="button" data-view="overview" aria-current="page"><?= icon('layout-dashboard') ?>Overview</button>
    <?php if ($isSuper): ?>
    <button class="app-nav" type="button" data-view="project" data-mode="create"><?= icon('folder-kanban') ?>Create project</button>
    <?php endif; ?>
    <button class="app-nav" type="button" data-view="workspace" data-mode="create"><?= icon('building-2') ?>Add department</button>
    <button class="app-nav" type="button" data-view="roles"><?= icon('users') ?>Roles and people</button>
    <button class="app-nav" type="button" data-view="bulk"><?= icon('upload') ?>Bulk setup and imports</button>
    <button class="app-nav" type="button" data-view="retention"><?= icon('clock') ?>Retention rules</button>
    <?php if ($isSuper): ?>
    <button class="app-nav" type="button" data-view="org"><?= icon('gauge') ?>Storage pool</button>
    <button class="app-nav" type="button" data-view="bg"><?= icon('key-round') ?>Break-glass access</button>
    <button class="app-nav" type="button" data-view="approvals"><?= icon('handshake') ?>Approvals <span class="dms-count" id="ap-count" hidden></span></button>
    <button class="app-nav" type="button" data-view="keys"><?= icon('shield') ?>Encryption keys</button>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($hasDms): ?><a class="app-nav" href="dms.php"><?= icon('folder-open') ?>Documents</a><?php endif; ?>
    <?php if ($isAuditor && $hasAudit): ?><a class="app-nav" href="dms_audit.php"><?= icon('clipboard-check') ?>Audit log</a><?php endif; ?>
    <a class="app-nav" href="<?= dms_h($dashHref) ?>"><?= icon('house') ?>Dashboard</a>
    <?php require_once __DIR__ . '/partials/signout.php'; ?>
    <?= portal_signout_button('app-nav app-nav--end', icon('log-out') . 'Sign out', 'Sign out of SJVN ERP?') ?>
  </aside>

  <div class="app-main">
    <?php $crumbs = [['DMS administration']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>

<?php if (!$canManage): ?>
    <div class="app-head">
      <div>
        <h1 id="view-h" tabindex="-1">DMS administration</h1>
        <p>Projects, departments and storage for the Document Management System.</p>
      </div>
    </div>
    <section class="panel-box dms-empty" aria-labelledby="none-h">
      <h2 id="none-h">You do not manage any DMS projects</h2>
      <p>This page is for Super Admins and Project Admins. Your account does not have either role, so there is nothing to manage here.</p>
      <p>If you need to manage a project, ask the IT department (Super Admin) to make you its Project Admin.</p>
      <div class="btn-row">
        <?php if ($hasDms): ?><a class="btn btn--primary" href="dms.php">Go to your documents</a><?php endif; ?>
        <?php if ($isAuditor && $hasAudit): ?><a class="btn btn--secondary" href="dms_audit.php">Open the audit log</a><?php endif; ?>
        <a class="btn btn--secondary" href="<?= dms_h($dashHref) ?>">Back to your dashboard</a>
      </div>
    </section>
<?php else: ?>
    <div class="app-head">
      <div>
        <h1 id="view-h" tabindex="-1">DMS administration</h1>
        <p id="view-line">Projects, departments, storage and administrator roles.</p>
      </div>
      <button class="btn btn--primary" type="button" id="head-action" data-view="<?= $isSuper ? 'project' : 'workspace' ?>" data-mode="create"><?= $isSuper ? 'Create project' : 'Add department' ?></button>
    </div>

    <p class="flash" id="flash" role="status" aria-live="polite"></p>

    <div id="content">
      <!-- overview: filled by assets/dms-admin.js from dms_admin_api.php?action=overview -->
      <div class="app-view app-view--stack" data-view="overview">
        <p class="dms-loading" id="ov-loading">Loading projects…</p>
        <dl class="kpis" id="ov-kpis" aria-label="Storage summary" hidden></dl>
        <div class="dms-pool" id="ov-pool" hidden></div>
        <div class="dms-projects" id="ov-projects"></div>
      </div>

      <?php if ($isSuper): ?>
      <!-- create / edit a project (Super Admin) -->
      <div class="app-view" data-view="project" hidden>
        <section class="panel-box" aria-labelledby="pf-h">
          <h2 id="pf-h">New project</h2>
          <form class="form" id="projectForm" data-fix="{n} to fix before saving.">
            <input type="hidden" name="id" id="pf-id">
            <p class="form__note">Fields marked with an asterisk (<abbr class="req" title="required">*</abbr>) are required.</p>
            <div class="field" id="pf-code-field">
              <label for="pf-code">Project code <abbr class="req" title="required">*</abbr></label>
              <input id="pf-code" name="code" required maxlength="30" pattern="[A-Za-z0-9][A-Za-z0-9\-]{1,29}" autocomplete="off" aria-describedby="pf-code-hint" data-error="Use 2 to 30 letters, digits or dashes, starting with a letter or digit.">
              <p class="dms-hint" id="pf-code-hint">For example NJHPS or LUHRI-1. It cannot be changed later.</p>
            </div>
            <div class="field">
              <label for="pf-name">Project name <abbr class="req" title="required">*</abbr></label>
              <input id="pf-name" name="name" required maxlength="150" autocomplete="off">
            </div>
            <div class="field">
              <label for="pf-quota">Storage quota in GB <abbr class="req" title="required">*</abbr></label>
              <input id="pf-quota" name="quota_gb" type="number" min="0" step="0.01" inputmode="decimal" required aria-describedby="pf-quota-hint">
              <p class="dms-hint" id="pf-quota-hint">Taken from the organisation's storage pool.</p>
            </div>
            <div class="field">
              <label for="pf-template">Kind of project</label>
              <select id="pf-template" name="folder_template" aria-describedby="pf-template-hint"></select>
              <p class="dms-hint" id="pf-template-hint">Sets the folders each new department starts with, and the document types each folder's checklist asks for.</p>
            </div>

            <fieldset class="dms-fieldset field--full" id="pf-policy" hidden>
              <legend>Project Admin access to documents</legend>
              <label class="dms-check" for="pf-reads">
                <input type="checkbox" id="pf-reads" name="project_admin_reads_content" aria-describedby="pf-reads-warn">
                <span>Project Admin may read department documents</span>
              </label>
              <div class="dms-warn" id="pf-reads-warn">
                <?= icon('triangle-alert') ?>
                <p><b>Off by default, and best left off.</b> When this is on, every Project Admin of this project can open and preview the documents of all its departments, without asking the Department Admins. Restricted documents still cannot be downloaded. Each opening is written to the audit log. Turn it on only if a written order for this project requires it.</p>
              </div>
            </fieldset>

            <fieldset class="dms-fieldset field--full" id="pf-status" hidden>
              <legend>Project status</legend>
              <label class="dms-check" for="pf-st-active"><input type="radio" id="pf-st-active" name="status" value="active"><span>Open: departments work normally</span></label>
              <label class="dms-check" for="pf-st-closed"><input type="radio" id="pf-st-closed" name="status" value="closed" aria-describedby="pf-st-note"><span>Closed: every department becomes read-only</span></label>
              <p class="dms-hint" id="pf-st-note">A closed project keeps all its documents and they can still be read, but nobody can upload, edit or delete. You can reopen it at any time.</p>
            </fieldset>

            <div class="btn-row">
              <button class="btn btn--primary" type="submit" id="pf-submit">Create project</button>
              <button class="btn btn--secondary" type="button" data-view="overview">Cancel</button>
            </div>
            <p class="form__status" data-form-status></p>
          </form>
        </section>
      </div>
      <?php endif; ?>

      <!-- add / edit a department workspace (Super Admin, Project Admin) -->
      <div class="app-view" data-view="workspace" hidden>
        <section class="panel-box" aria-labelledby="wf-h">
          <h2 id="wf-h">Add a department</h2>
          <form class="form" id="wsForm" data-fix="{n} to fix before saving.">
            <input type="hidden" name="id" id="wf-id">
            <p class="form__note">Each department of a project gets its own workspace: its own documents, members and storage quota. Nothing is shared between workspaces.</p>
            <div class="field" id="wf-project-field">
              <label for="wf-project">Project <abbr class="req" title="required">*</abbr></label>
              <select id="wf-project" name="project_id" required aria-describedby="wf-project-hint">
                <option value="">(Choose a project)</option>
              </select>
              <p class="dms-hint" id="wf-project-hint"></p>
            </div>
            <div class="field" id="wf-dept-field">
              <label for="wf-dept">Department <abbr class="req" title="required">*</abbr></label>
              <input id="wf-dept" name="department" list="wf-dept-list" required maxlength="100" autocomplete="off" aria-describedby="wf-dept-hint">
              <datalist id="wf-dept-list"></datalist>
              <p class="dms-hint" id="wf-dept-hint">Pick from the list or type a name. Standard folders (Contracts, Drawings, Approvals, Correspondence, MoMs) are created for it.</p>
            </div>
            <p class="dms-summary field--full" id="wf-summary" hidden></p>
            <div class="field">
              <label for="wf-quota">Storage quota in GB <abbr class="req" title="required">*</abbr></label>
              <input id="wf-quota" name="quota_gb" type="number" min="0" step="0.01" inputmode="decimal" required aria-describedby="wf-quota-hint">
              <p class="dms-hint" id="wf-quota-hint">Counts every version of every file and the recycle bin.</p>
            </div>
            <fieldset class="dms-fieldset field--full" id="wf-status" hidden>
              <legend>Workspace status</legend>
              <label class="dms-check" for="wf-st-active"><input type="radio" id="wf-st-active" name="status" value="active"><span>Active</span></label>
              <label class="dms-check" for="wf-st-archived"><input type="radio" id="wf-st-archived" name="status" value="archived" aria-describedby="wf-st-note"><span>Archived: read-only</span></label>
              <p class="dms-hint" id="wf-st-note">An archived department keeps its documents and they can still be read, but nobody can upload, edit or delete. Its files still count against the quota.</p>
            </fieldset>
            <div class="btn-row">
              <button class="btn btn--primary" type="submit" id="wf-submit">Add department</button>
              <button class="btn btn--secondary" type="button" data-view="overview">Cancel</button>
            </div>
            <p class="form__status" data-form-status></p>
          </form>
        </section>
      </div>

      <!-- roles: give and remove administrator roles -->
      <div class="app-view app-view--stack" data-view="roles" hidden>
        <section class="panel-box" aria-labelledby="rf-h">
          <h2 id="rf-h">Give a role</h2>
          <form class="form" id="roleForm" data-fix="{n} to fix before saving.">
            <p class="form__note">The person is told about the new role. It takes effect on their next page load.<?php if (!$isSuper): ?> As a Project Admin you can make people Department Admins of your project's departments. Members (contributors and viewers) are added by the Department Admin.<?php endif; ?></p>
            <div class="field">
              <label for="rf-role">Role <abbr class="req" title="required">*</abbr></label>
              <select id="rf-role" name="role" required>
                <?php if ($isSuper): ?>
                <option value="">(Choose a role)</option>
                <option value="project_admin">Project Admin: manages a project's departments and quotas</option>
                <option value="auditor">Auditor: reads the audit log, never documents</option>
                <?php endif; ?>
                <option value="dept_admin"<?= $isSuper ? '' : ' selected' ?>>Department Admin: runs one department's documents</option>
              </select>
            </div>
            <div class="field" id="rf-project-field" hidden>
              <label for="rf-project">Project <abbr class="req" title="required">*</abbr></label>
              <select id="rf-project" name="project_id" disabled required>
                <option value="">(Choose a project)</option>
              </select>
            </div>
            <div class="field" id="rf-ws-field"<?= $isSuper ? ' hidden' : '' ?>>
              <label for="rf-ws">Department <abbr class="req" title="required">*</abbr></label>
              <select id="rf-ws" name="workspace_id" required<?= $isSuper ? ' disabled' : '' ?>>
                <option value="">(Choose a department)</option>
              </select>
            </div>
            <div class="field field--full dms-lookup">
              <label for="rf-q">Find the person <abbr class="req" title="required">*</abbr></label>
              <input id="rf-q" type="search" autocomplete="off" maxlength="60" aria-describedby="rf-q-hint rf-q-err" aria-controls="rf-results">
              <p class="dms-hint" id="rf-q-hint">Type at least 2 letters of their name, employee ID or email.</p>
              <p class="field__error" id="rf-q-err" hidden></p>
              <p class="dms-hint" id="rf-count" role="status" aria-live="polite"></p>
              <fieldset class="dms-results" id="rf-results" hidden>
                <legend class="sr-only">Choose the person</legend>
                <div id="rf-results-list"></div>
              </fieldset>
            </div>
            <div class="btn-row">
              <button class="btn btn--primary" type="submit">Give role</button>
            </div>
            <p class="form__status" data-form-status></p>
          </form>
        </section>

        <section class="panel-box" aria-labelledby="rl-h">
          <div class="panel-head">
            <h2 id="rl-h">Current roles</h2>
            <p id="rl-count"></p>
          </div>
          <div id="rl-body"></div>
        </section>
      </div>

      <!-- retention rules per document type (Super Admin edits; everyone who manages sees them) -->
      <div class="app-view app-view--stack" data-view="retention" hidden>
        <section class="panel-box" aria-labelledby="rt-h">
          <h2 id="rt-h">Retention rules</h2>
          <p class="dms-hint">How long each type of document must be kept, counted from its document date (or the upload date if it has none). A file inside its retention period cannot be deleted. Nothing is ever deleted automatically: once a period ends, the department's Dept Admins are told the files can be reviewed. Dept Admins can also put single files under <b>legal hold</b> from the file's details; a held file cannot be deleted or replaced at all.</p>
          <p id="rt-held" class="dms-hint" hidden></p>
          <p id="rt-empty" hidden>No retention rules yet.</p>
          <div class="tbl-wrap" id="rt-wrap" hidden>
            <table class="tbl">
              <caption class="sr-only">Retention rules</caption>
              <thead><tr><th scope="col">Document type</th><th scope="col" class="num">Keep for</th><th scope="col">Note</th><th scope="col">Set by</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
              <tbody id="rt-rows"></tbody>
            </table>
          </div>
        </section>
        <?php if ($isSuper): ?>
        <section class="panel-box" aria-labelledby="rtf-h">
          <h2 id="rtf-h">Add or change a rule</h2>
          <form class="form" id="retForm">
            <div class="field">
              <label for="rt-type">Document type <abbr class="req" title="required">*</abbr></label>
              <input id="rt-type" name="doc_type" maxlength="60" required aria-describedby="rt-type-hint">
              <p class="dms-hint" id="rt-type-hint">As it is typed in the file's "Document type", for example Contract or Board minutes. Matching ignores capital letters.</p>
            </div>
            <div class="field">
              <label for="rt-years">Keep for (years) <abbr class="req" title="required">*</abbr></label>
              <input id="rt-years" name="keep_years" type="number" min="1" max="100" required inputmode="numeric">
            </div>
            <div class="field field--full">
              <label for="rt-note">Note</label>
              <input id="rt-note" name="note" maxlength="250" aria-describedby="rt-note-hint">
              <p class="dms-hint" id="rt-note-hint">For example the circular or rule that sets this period.</p>
            </div>
            <div class="btn-row"><button class="btn btn--primary" type="submit">Save rule</button></div>
            <p class="form__status" data-form-status id="rt-status" aria-live="polite"></p>
          </form>
        </section>
        <?php endif; ?>
      </div>

      <!-- many projects and departments from a CSV file (Super Admin), and the bulk import history -->
      <div class="app-view app-view--stack" data-view="bulk" hidden>
        <?php if ($isSuper): ?>
        <section class="panel-box" aria-labelledby="cs-h">
          <h2 id="cs-h">Set up projects and departments from a CSV file</h2>
          <p class="dms-hint">One row per department, with the columns <code>project_code, project_name, project_quota_gb, department, department_quota_gb</code>. A project that does not exist yet is created from its first row; an optional <code>project_kind</code> column (standard, hydro, solar, wind or transmission) gives it the folders of that kind of plant. Nothing is changed until you have checked the file and pressed Create.</p>
          <form class="form" id="csvForm">
            <div class="field field--full">
              <label for="cs-file">CSV file (UTF-8, up to 900 KB) <abbr class="req" title="required">*</abbr></label>
              <input id="cs-file" name="csv" type="file" accept=".csv,text/csv" required>
            </div>
            <div class="btn-row">
              <button class="btn btn--primary" type="submit" id="cs-check">Check the file</button>
              <button class="btn btn--secondary" type="button" id="cs-go" hidden>Create these</button>
            </div>
            <p class="form__status" data-form-status id="cs-status" aria-live="polite"></p>
          </form>
          <div class="tbl-wrap" id="cs-result" hidden>
            <table class="tbl">
              <caption class="sr-only">What the CSV file would do, row by row</caption>
              <thead><tr><th scope="col">Row</th><th scope="col">Result</th><th scope="col">Project</th><th scope="col">Department</th><th scope="col">Details</th></tr></thead>
              <tbody id="cs-rows"></tbody>
            </table>
          </div>
        </section>
        <?php endif; ?>
        <section class="panel-box" aria-labelledby="ir-h">
          <h2 id="ir-h">Bulk imports of existing documents</h2>
          <p class="dms-hint">Imports of old folders are run on the server by the IT team (<code>dms/cli/import.php</code>, see docs/dms-bulk-import.md). Every file is checked, scanned, encrypted and audited like a browser upload. The last 50 runs:</p>
          <p id="ir-empty" hidden>No bulk imports yet.</p>
          <div class="tbl-wrap" id="ir-wrap" hidden>
            <table class="tbl">
              <caption class="sr-only">Bulk import runs</caption>
              <thead><tr><th scope="col">Started (IST)</th><th scope="col">Department</th><th scope="col">Owner</th><th scope="col" class="num">Imported</th><th scope="col" class="num">Skipped</th><th scope="col" class="num">Failed</th><th scope="col" class="num">Size</th></tr></thead>
              <tbody id="ir-rows"></tbody>
            </table>
          </div>
        </section>
      </div>

      <?php if ($isSuper): ?>
      <!-- the organisation's storage pool (Super Admin) -->
      <div class="app-view app-view--stack" data-view="org" hidden>
        <section class="panel-box" aria-labelledby="of-h">
          <h2 id="of-h">Organisation storage pool</h2>
          <div id="of-summary"></div>
          <form class="form" id="orgForm" data-fix="{n} to fix before saving.">
            <div class="field">
              <label for="of-quota">Pool size in GB <abbr class="req" title="required">*</abbr></label>
              <input id="of-quota" name="quota_gb" type="number" min="0" step="0.01" inputmode="decimal" required aria-describedby="of-quota-hint">
              <p class="dms-hint" id="of-quota-hint">The pool cannot be smaller than the storage already given to projects. 1 TB = 1024 GB.</p>
            </div>
            <div class="btn-row">
              <button class="btn btn--primary" type="submit">Save pool size</button>
            </div>
            <p class="form__status" data-form-status></p>
          </form>
        </section>
      </div>

      <!-- two-person approval (dms/lib/approvals.php) -->
      <div class="app-view app-view--stack" data-view="approvals" hidden>
        <section class="panel-box" aria-labelledby="ap-h">
          <h2 id="ap-h">Waiting for a second Super Admin</h2>
          <p class="dms-hint">Giving the Project Admin or Auditor role, and letting Project Admins read department documents, need two Super Admins: one asks, another approves. You cannot approve your own request, or one from an account linked to yours. Requests lapse after 7 days.</p>
          <p class="dms-ky-err" id="ap-off" role="note" hidden>Two-person approval is switched off on this server (DMS_TWO_PERSON). Ask IT to switch it on once there are two independent Super Admins.</p>
          <div id="ap-open" aria-live="polite"></div>
        </section>
        <section class="panel-box" aria-labelledby="ap-done-h">
          <h2 id="ap-done-h">Recent decisions</h2>
          <div id="ap-done"></div>
        </section>
      </div>

      <!-- encryption keys (dms/lib/keys.php): read only; changes are made on the server with php dms/cli/keys.php -->
      <div class="app-view app-view--stack" data-view="keys" hidden>
        <section class="panel-box" aria-labelledby="ky-h">
          <h2 id="ky-h">Key that protects new files</h2>
          <div id="ky-summary" aria-live="polite"></div>
        </section>
        <section class="panel-box" aria-labelledby="ky-use-h">
          <h2 id="ky-use-h">Files by key</h2>
          <p class="dms-hint">Each file has its own key. That key is stored wrapped by one of these. Until every file is on the active key, the older keys must be kept.</p>
          <div id="ky-usage"></div>
        </section>
        <section class="panel-box" aria-labelledby="ky-how-h">
          <h2 id="ky-how-h">Changing keys</h2>
          <p class="dms-hint">Keys are changed on the server by IT, not from this page, so that nobody can change them through a browser session:</p>
          <ul class="dms-ky-steps">
            <li><code>php dms/cli/keys.php new-local-key</code> <span>makes a new local key and uses it for new files.</span></li>
            <li><code>php dms/cli/keys.php use --key=v:sjvn-dms</code> <span>uses a key held in Vault (which can sit on an HSM).</span></li>
            <li><code>php dms/cli/keys.php rewrap --all</code> <span>moves older files to the active key. The files themselves are not rewritten. Back up the key folder first.</span></li>
          </ul>
          <div id="ky-history"></div>
        </section>
      </div>

      <!-- break-glass: emergency read access for a Super Admin, approved by a second Super Admin -->
      <div class="app-view app-view--stack" data-view="bg" hidden>
        <section class="panel-box" aria-labelledby="bf-h">
          <h2 id="bf-h">Ask for emergency read access</h2>
          <div class="dms-warn">
            <?= icon('shield') ?>
            <p><b>Use only for a real emergency</b>, such as a court order, a vigilance case or a security incident. A second Super Admin must approve. The access lasts <?= $bgHours ?> hours, lets you read but not change anything, and the department's Department Admins are told. Everything you open is written to the audit log.</p>
          </div>
          <form class="form" id="bgForm" data-fix="{n} to fix before sending.">
            <div class="field field--full">
              <label for="bf-ws">Department <abbr class="req" title="required">*</abbr></label>
              <select id="bf-ws" name="workspace_id" required>
                <option value="">(Choose a department)</option>
              </select>
            </div>
            <div class="field field--full">
              <label for="bf-reason">Reason <abbr class="req" title="required">*</abbr></label>
              <textarea id="bf-reason" name="reason" rows="4" required minlength="30" maxlength="2000" aria-describedby="bf-reason-hint bf-reason-count" data-error="Write the reason in full: at least 30 characters."></textarea>
              <p class="dms-hint" id="bf-reason-hint">Give the case, incident or order number, and what you need to see. At least 30 characters.</p>
              <p class="dms-hint" id="bf-reason-count" aria-live="polite">0 characters</p>
            </div>
            <div class="btn-row">
              <button class="btn btn--primary" type="submit">Send request</button>
            </div>
            <p class="form__status" data-form-status></p>
          </form>
        </section>

        <section class="panel-box" aria-labelledby="bl-h">
          <div class="panel-head">
            <h2 id="bl-h">Requests</h2>
            <p>The last 100, newest first. You cannot decide your own request.</p>
          </div>
          <div id="bl-body"><p class="dms-loading">Loading requests…</p></div>
        </section>
      </div>
      <?php endif; ?>
    </div>
<?php endif; ?>
  </div>
</main>

<?php include 'footer.php'; ?>

<?php if ($canManage): ?>
<script type="application/json" id="dms-admin-boot"><?= json_encode([
    'isSuper' => $isSuper,
    'userId'  => (int) $u['id'],
    'bgHours' => $bgHours,
    'hasDms'  => $hasDms,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="assets/dms-admin.js" defer></script>
<?php else: ?>
<script nonce="<?= portal_csp_nonce() ?>">
document.querySelectorAll('[data-confirm]').forEach(function (a) {
  a.addEventListener('click', function (e) { if (!confirm(a.getAttribute('data-confirm'))) e.preventDefault(); });
});
</script>
<?php endif; ?>
</body>
</html>

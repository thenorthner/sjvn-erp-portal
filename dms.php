<?php
/* Document Management System: the document browser for workspace members (Dept Admin, Contributor, Viewer) and for
   read-only access (Project Admin by policy, Super Admin under approved break-glass).
   This page is only the shell. Every list, document and action comes from dms_api.php, which checks permissions
   on each request; what the page hides is for convenience only. Behaviour: assets/dms.js. Styles: assets/dms.css. */
require __DIR__ . '/dms/bootstrap.php';
$u = dms_require_user();
require_once __DIR__ . '/partials/icons.php';

$csrf      = dms_csrf_token();
$whoName   = (string) ($u['name'] ?? '');
$whoEmail  = (string) ($u['email'] ?? '');
$isSuper   = !empty($u['is_super']);
$hasAdminPage = is_file(__DIR__ . '/dms_admin.php');
$idleMin   = (int) round(($DMS_CFG['idle_timeout_s'] ?? 900) / 60);
$maxUpload = (int) ($DMS_CFG['max_upload_bytes'] ?? 0);
$allowedExt = array_keys($DMS_CFG['allowed_types'] ?? []);
$accept    = implode(',', array_map(static fn($e) => '.' . $e, $allowedExt));

$pageTitle    = 'Documents | SJVN ERP Portal | SJVN Limited';
$pageDesc     = 'Department document workspaces: browse, upload and manage project documents.';
$pageKeywords = 'SJVN documents, document management, department workspace, project documents';
$pageUpdated  = '2026-12-10';
$pageKey      = '';
$footerMode   = 'app';
$headExtra    = '<meta name="csrf-token" content="' . dms_h($csrf) . '">' . "\n"
              . dms_theme_head()
              . '<link rel="stylesheet" href="assets/dms.css">' . "\n"
              . '<link rel="stylesheet" href="assets/dms-review.css">' . "\n"
              . '<script src="assets/dms.js" defer></script>' . "\n"
              . '<script src="assets/dms-review.js" defer></script>';
include __DIR__ . '/partials/head.php';
?>
</head>
<body class="page-admin page-dms dms-ui">
<?php include __DIR__ . '/header.php'; ?>

<main id="main-content" tabindex="-1" class="app" data-dms
      data-max-upload="<?= $maxUpload ?>"
      data-chunk="<?= dms_chunk_size() ?>"
      data-allowed="<?= dms_h(implode(',', $allowedExt)) ?>"
      data-idle-min="<?= $idleMin ?>">
  <aside class="app-side" aria-label="Documents">
    <div class="app-side__who">
      <b><?= dms_h($whoName !== '' ? $whoName : 'Signed in') ?></b>
      <?php if ($whoEmail !== ''): ?><span><?= dms_h($whoEmail) ?></span><?php endif; ?>
      <span id="dms-role-line">Loading your access…</span>
    </div>

    <div class="field dms-ws">
      <label for="dms-ws">Department workspace</label>
      <select id="dms-ws" disabled>
        <option value="">Loading…</option>
      </select>
    </div>

    <nav class="dms-nav" aria-label="Document views">
      <button class="app-nav" type="button" data-nav="files" aria-current="page"><?= icon('folder-open') ?>Files</button>
      <button class="app-nav" type="button" data-nav="search"><?= icon('search') ?>Search</button>
      <button class="app-nav" type="button" data-nav="mine"><?= icon('star') ?>My documents <span class="dms-count" id="dms-co-count" hidden></span></button>
      <button class="app-nav" type="button" data-nav="reviews"><?= icon('clipboard-check') ?>Reviews <span class="dms-count" id="dms-rv-count" hidden></span></button>
      <button class="app-nav" type="button" data-nav="recycle"><?= icon('trash-2') ?>Recycle bin</button>
      <button class="app-nav" type="button" data-nav="members" hidden><?= icon('users') ?>Members</button>
      <button class="app-nav" type="button" data-nav="reports" hidden><?= icon('chart-line') ?>Reports</button>
      <button class="app-nav" type="button" data-nav="intake" hidden><?= icon('mail') ?>Email and scanner</button>
      <button class="app-nav" type="button" data-nav="blocked" hidden><?= icon('shield-alert') ?>Blocked files</button>
      <button class="app-nav" type="button" data-nav="notifications"><?= icon('bell') ?>Notifications <span class="dms-count" id="dms-unread" hidden></span></button>
    </nav>

    <section class="dms-quota" id="dms-quota" aria-labelledby="dms-quota-h" hidden>
      <h2 id="dms-quota-h" class="dms-quota__h"><?= icon('database') ?>Storage</h2>
      <p class="dms-quota__fig" aria-hidden="true"><b id="dms-quota-used"></b><span id="dms-quota-of"></span></p>
      <div class="dms-quota__bar" aria-hidden="true"><span id="dms-quota-fill"></span></div>
      <p class="dms-quota__text" id="dms-quota-text"></p>
      <p class="dms-quota__state" id="dms-quota-state" role="status"></p>
    </section>

    <?php if ($isSuper && $hasAdminPage): ?>
    <a class="app-nav" href="dms_admin.php"><?= icon('cog') ?>Document administration</a>
    <?php endif; ?>
    <a class="app-nav" href="<?= $isSuper ? 'admin_dashboard.php' : 'user_dashboard.php' ?>"><?= icon('layout-dashboard') ?>Dashboard</a>
    <?php require_once __DIR__ . '/partials/signout.php'; ?>
    <?= portal_signout_button('app-nav app-nav--end', icon('log-out') . 'Sign out') ?>
  </aside>

  <div class="app-main">
    <?php $crumbs = [['Dashboard', $isSuper ? 'admin_dashboard.php' : 'user_dashboard.php'], ['Documents']]; $crumbsClass = 'crumbs--inline'; include __DIR__ . '/partials/breadcrumb.php'; ?>
    <div class="app-head">
      <div>
        <p class="dms-eyebrow" id="dms-eyebrow"></p>
        <h1 id="view-h" tabindex="-1">Documents</h1>
        <p id="view-line">Files of your department workspace.</p>
      </div>
      <div class="dms-head-actions" id="dms-head-actions">
        <button class="btn btn--secondary" type="button" id="dms-new-folder" hidden><?= icon('folder-plus') ?><span>New folder</span></button>
        <button class="btn btn--primary" type="button" id="dms-upload-open" hidden><?= icon('upload') ?><span>Upload files</span></button>
      </div>
    </div>

    <p class="dms-notice" id="dms-access-note" hidden></p>
    <p class="flash" id="flash" role="status" aria-live="polite"></p>

    <div id="content">
      <!-- no workspace -->
      <section class="panel-box dms-empty-box" id="dms-none" hidden aria-labelledby="dms-none-h">
        <h2 id="dms-none-h">No document workspace yet</h2>
        <?php if ($isSuper): ?>
        <p>Super Admins manage projects, workspaces and quotas, but do not see document content. To open a workspace's files in an emergency, request break-glass access; a second Super Admin must approve it, and it lasts two hours.</p>
        <?php if ($hasAdminPage): ?><p><a class="btn btn--primary" href="dms_admin.php">Go to document administration</a></p><?php endif; ?>
        <?php else: ?>
        <p>You are not a member of any department document workspace. Ask your department's Dept Admin to add you.</p>
        <?php endif; ?>
        <div id="dms-none-shared" hidden>
          <h3 class="dms-sub-h" id="dms-none-shared-h">Shared with you</h3>
          <div id="dms-none-shared-list"></div>
        </div>
      </section>

      <!-- files -->
      <div class="app-view app-view--stack" data-view="files" hidden>
        <section class="panel-box dms-files" aria-labelledby="dms-folder-h">
          <nav class="dms-path" aria-label="Folder path"><ol class="dms-path__list" id="dms-path"></ol></nav>
          <div class="dms-toolbar">
            <h2 id="dms-folder-h" class="dms-folder-h">Folder</h2>
            <div class="field dms-filter">
              <label for="dms-filter">Filter this folder by name</label>
              <input id="dms-filter" type="search" autocomplete="off" spellcheck="false" maxlength="100" placeholder="Filter by name">
            </div>
            <div class="dms-folder-actions" id="dms-folder-actions"></div>
          </div>
          <div class="dms-checklist" id="dms-checklist" hidden></div>
          <div class="dms-bulkbar" id="dms-bulkbar" role="region" aria-labelledby="dms-bulk-count" hidden>
            <p class="dms-bulkbar__count" id="dms-bulk-count" aria-live="polite"></p>
            <div class="dms-bulkbar__acts">
              <button class="btn btn--primary btn--sm" type="button" id="dms-bulk-zip"><?= icon('download') ?><span>Download as ZIP</span></button>
              <button class="btn btn--secondary btn--sm" type="button" id="dms-bulk-move">Move</button>
              <button class="btn btn--secondary btn--sm" type="button" id="dms-bulk-class">Change classification</button>
              <button class="btn btn--secondary btn--sm dms-bulkbar__danger" type="button" id="dms-bulk-del">Delete</button>
              <button class="btn btn--secondary btn--sm" type="button" id="dms-bulk-clear">Clear selection</button>
            </div>
            <p class="form__note dms-bulkbar__status" id="dms-bulk-status" role="status"></p>
          </div>
          <div class="dms-drop-target" id="dms-drop-target">
            <div class="tbl-wrap">
              <table class="tbl dms-tbl" id="dms-list">
                <caption class="sr-only" id="dms-list-cap">Folders and files</caption>
                <thead>
                  <tr>
                    <th scope="col" aria-sort="ascending" data-sort="name"><span class="dms-selcell"><input type="checkbox" class="dms-sel" id="dms-sel-all" aria-label="Select all files on this page" hidden></span><button type="button" class="dms-sort" data-sort="name">Name</button></th>
                    <th scope="col">Classification</th>
                    <th scope="col">Version</th>
                    <th scope="col" data-sort="size"><button type="button" class="dms-sort" data-sort="size">Size</button></th>
                    <th scope="col" data-sort="date"><button type="button" class="dms-sort" data-sort="date">Updated</button></th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody id="dms-list-body"></tbody>
              </table>
            </div>
            <p class="dms-drop-hint" id="dms-drop-hint" hidden>Drop files here to upload them to this folder.</p>
          </div>
          <nav class="dms-pager" id="dms-pager" aria-label="Pages of this folder" hidden>
            <button class="btn btn--secondary btn--sm" type="button" data-page="prev">Previous page</button>
            <span id="dms-page-text"></span>
            <button class="btn btn--secondary btn--sm" type="button" data-page="next">Next page</button>
          </nav>
        </section>
      </div>

      <!-- search -->
      <div class="app-view app-view--stack" data-view="search" hidden>
        <section class="panel-box" aria-labelledby="dms-search-h">
          <h2 id="dms-search-h">Search documents</h2>
          <form class="dms-search" id="dms-search-form" role="search">
            <div class="field">
              <label for="dms-q">Name, number, supplier, reference or words inside</label>
              <input id="dms-q" type="search" maxlength="100" autocomplete="off">
            </div>
            <div class="field">
              <label for="dms-q-type">Document type</label>
              <select id="dms-q-type"><option value="">All types</option></select>
            </div>
            <div class="field">
              <label for="dms-q-exp">Expiry</label>
              <select id="dms-q-exp">
                <option value="">Any</option>
                <option value="30">Expires within 30 days</option>
                <option value="90">Expires within 90 days</option>
                <option value="expired">Already expired</option>
              </select>
            </div>
            <div class="field">
              <label for="dms-q-year">Year</label>
              <select id="dms-q-year"><option value="">Any year</option></select>
            </div>
            <div class="field" id="dms-q-fieldwrap" hidden>
              <label for="dms-q-field">Field</label>
              <select id="dms-q-field"></select>
            </div>
            <div class="field" id="dms-q-valuewrap" hidden>
              <label for="dms-q-value">Contains</label>
              <input id="dms-q-value" type="text" maxlength="100" autocomplete="off">
            </div>
            <div class="field">
              <label for="dms-q-scope">Look in</label>
              <select id="dms-q-scope">
                <option value="all">All my workspaces</option>
                <option value="current">This workspace only</option>
              </select>
            </div>
            <button class="btn btn--primary" type="submit"><?= icon('search') ?><span>Search</span></button>
          </form>
          <p class="form__note">Type at least two characters, or choose a filter on its own. You see only documents you are allowed to open.</p>
          <div id="dms-saved" class="dms-saved" aria-label="Saved searches"></div>
          <div id="dms-search-results"></div>
        </section>
      </div>

      <!-- my documents (dms/lib/mydocs.php) -->
      <div class="app-view app-view--stack" data-view="mine" hidden>
        <section class="panel-box" aria-labelledby="dms-my-co-h">
          <div class="dms-row-between">
            <h2 id="dms-my-co-h">Checked out by you</h2>
            <p class="form__note">Nobody else can add a version until you check these in.</p>
          </div>
          <div id="dms-my-checkouts"><p class="form__note">Loading…</p></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-my-sh-h" id="dms-my-shared-box" hidden>
          <div class="dms-my-head">
            <h2 id="dms-my-sh-h">Shared with you</h2>
            <p class="form__note">Files another department's Dept Admin shared with you, until the date shown.</p>
          </div>
          <div id="dms-my-shared"></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-my-st-h">
          <h2 id="dms-my-st-h">Starred</h2>
          <div id="dms-my-starred"><p class="form__note">Loading…</p></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-my-rc-h">
          <div class="dms-row-between">
            <h2 id="dms-my-rc-h">Recently opened</h2>
            <p class="form__note">Files you opened or changed in the last 90 days, in every workspace you belong to.</p>
          </div>
          <div id="dms-my-recent"><p class="form__note">Loading…</p></div>
        </section>
      </div>

      <!-- reviews (assets/dms-review.js) -->
      <div class="app-view app-view--stack" data-view="reviews" hidden>
        <section class="panel-box" aria-labelledby="dms-rv-wait-h">
          <div class="dms-row-between">
            <h2 id="dms-rv-wait-h">Waiting for your decision</h2>
            <p class="form__note" id="dms-rv-wait-note"></p>
          </div>
          <div id="dms-rv-waiting"><p class="form__note">Loading…</p></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-rv-sent-h">
          <h2 id="dms-rv-sent-h">Sent by you</h2>
          <div id="dms-rv-sent"></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-rv-done-h">
          <h2 id="dms-rv-done-h">Decided by you</h2>
          <div id="dms-rv-done"></div>
        </section>
      </div>
      <!-- recycle bin -->
      <div class="app-view app-view--stack" data-view="recycle" hidden>
        <section class="panel-box" aria-labelledby="dms-bin-h">
          <div class="panel-head">
            <h2 id="dms-bin-h">Recycle bin</h2>
            <p id="dms-bin-note" class="form__note"></p>
          </div>
          <div id="dms-bin"></div>
        </section>
      </div>

      <!-- members -->
      <div class="app-view app-view--stack" data-view="members" hidden>
        <section class="panel-box" aria-labelledby="dms-add-h">
          <h2 id="dms-add-h">Add a member</h2>
          <form class="form dms-member-form" id="dms-member-form" novalidate>
            <div class="field">
              <label for="dms-who">Employee ID or email <abbr class="req" title="required">*</abbr></label>
              <input id="dms-who" name="who" autocomplete="off" required maxlength="120" aria-describedby="dms-who-hint">
              <span class="form__note" id="dms-who-hint">For example EMP001 or name@sjvn.nic.in</span>
            </div>
            <div class="field">
              <label for="dms-member-role">Role <abbr class="req" title="required">*</abbr></label>
              <select id="dms-member-role" name="role" required>
                <option value="viewer">Viewer: can open and download files</option>
                <option value="contributor">Contributor: can also upload and edit their own files</option>
              </select>
            </div>
            <div class="btn-row"><button class="btn btn--primary" type="submit"><?= icon('user-plus') ?><span>Add member</span></button></div>
          </form>
          <p class="form__note">Adding someone who is already a member changes their role.</p>
        </section>
        <section class="panel-box" aria-labelledby="dms-members-h">
          <h2 id="dms-members-h">Members of this workspace</h2>
          <div id="dms-members"></div>
        </section>
      </div>

      <!-- reports: the department's figures (dms/lib/reports.php) -->
      <div class="app-view app-view--stack" data-view="reports" hidden>
        <section class="panel-box" aria-labelledby="dms-rep-h">
          <div class="dms-row-between dms-rep-head">
            <h2 id="dms-rep-h">At a glance</h2>
            <div class="dms-rep-tools">
              <label for="dms-rep-days">Period</label>
              <select id="dms-rep-days">
                <option value="30">Last 30 days</option>
                <option value="91">Last 13 weeks</option>
                <option value="364">Last 52 weeks</option>
              </select>
              <button class="btn btn--secondary btn--sm" type="button" id="dms-rep-csv" disabled><?= icon('download') ?><span>Download as CSV</span></button>
            </div>
          </div>
          <p class="form__note" id="dms-rep-note" aria-live="polite"></p>
          <div class="dms-tiles" id="dms-rep-tiles"></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-rep-act-h">
          <h2 id="dms-rep-act-h">Activity</h2>
          <p class="form__note">Uploads count every new file and every new version. Opens count downloads, previews and views of Restricted files.</p>
          <div class="dms-charts" id="dms-rep-activity"></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-rep-kind-h">
          <h2 id="dms-rep-kind-h">What the files are</h2>
          <p class="form__note">Files in the workspace now, not counting the recycle bin.</p>
          <div class="dms-charts" id="dms-rep-kinds"></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-rep-rv-h">
          <h2 id="dms-rep-rv-h">Reviews</h2>
          <div id="dms-rep-reviews"></div>
        </section>
        <div class="dms-rep-pair">
          <section class="panel-box" aria-labelledby="dms-rep-top-h">
            <h2 id="dms-rep-top-h">Most opened files</h2>
            <div id="dms-rep-top"></div>
          </section>
          <section class="panel-box" aria-labelledby="dms-rep-up-h">
            <h2 id="dms-rep-up-h">Who uploaded</h2>
            <div id="dms-rep-up"></div>
          </section>
        </div>
        <section class="panel-box" aria-labelledby="dms-rep-att-h">
          <h2 id="dms-rep-att-h">Needs attention</h2>
          <div id="dms-rep-att"></div>
        </section>
      </div>

      <!-- quarantine review (dms/lib/quarantine.php): files the antivirus blocked -->
      <div class="app-view app-view--stack" data-view="blocked" hidden>
        <section class="panel-box" aria-labelledby="dms-q-h">
          <h2 id="dms-q-h">Files blocked or waiting for a scan</h2>
          <p class="form__note">Nobody can open a blocked file. If you think the scanner was wrong, scan it again. If a later version is clean, you can release the file: the blocked version stays blocked for good. Otherwise move the file to the recycle bin.</p>
          <p class="dms-in-warn" id="dms-q-noav" role="note" hidden>No virus scanner is set up on this server, so files cannot be scanned again here. Ask IT.</p>
          <div id="dms-q-list" aria-live="polite"></div>
        </section>
      </div>

      <!-- email and scanner intake (dms/lib/intake.php) -->
      <div class="app-view app-view--stack" data-view="intake" hidden>
        <section class="panel-box" aria-labelledby="dms-in-add-h">
          <h2 id="dms-in-add-h">Add an email address or a scanner</h2>
          <p class="form__note">Files sent to the address, or scanned into the scanner's folder, are stored in the folder you choose, with the same checks as an upload. They usually arrive within two minutes.</p>
          <p class="dms-in-warn" id="dms-in-noauth" role="note" hidden>Email intake is switched off on this server until IT names the mail server that confirms senders. Scanners work.</p>
          <form class="form dms-in-form" id="dms-in-form" novalidate>
            <div class="field">
              <label for="dms-in-kind">What <abbr class="req" title="required">*</abbr></label>
              <select id="dms-in-kind" required>
                <option value="email">Email address: members send files as attachments</option>
                <option value="scanner">Scanner: the scanner saves into a folder</option>
              </select>
            </div>
            <div class="field">
              <label for="dms-in-name">Name <abbr class="req" title="required">*</abbr></label>
              <input id="dms-in-name" maxlength="80" required autocomplete="off" aria-describedby="dms-in-name-hint">
              <span class="form__note" id="dms-in-name-hint">For example Finance mailbox, or Scanner on the third floor</span>
            </div>
            <div class="field">
              <label for="dms-in-folder">Folder</label>
              <input id="dms-in-folder" maxlength="120" value="Inbox" autocomplete="off" aria-describedby="dms-in-folder-hint">
              <span class="form__note" id="dms-in-folder-hint">At the top of the workspace. Made if it does not exist.</span>
            </div>
            <div class="field">
              <label for="dms-in-cls">Classification of the files</label>
              <select id="dms-in-cls">
                <option value="internal">Internal</option>
                <option value="public">Public</option>
                <option value="confidential">Confidential</option>
              </select>
            </div>
            <div class="btn-row"><button class="btn btn--primary" type="submit"><?= icon('plus') ?><span>Add</span></button></div>
          </form>
          <p class="form__note">Only members who may add files to the folder can send email to it, and only from their portal email address. A scanner's files are stored under the name of the Dept Admin who set it up.</p>
        </section>
        <section class="panel-box" aria-labelledby="dms-in-list-h">
          <h2 id="dms-in-list-h">Addresses and scanners</h2>
          <div id="dms-in-list"></div>
        </section>
        <section class="panel-box" aria-labelledby="dms-in-log-h">
          <h2 id="dms-in-log-h">Recently received</h2>
          <div id="dms-in-log"></div>
        </section>
      </div>

      <!-- notifications -->
      <div class="app-view app-view--stack" data-view="notifications" hidden>
        <section class="panel-box" aria-labelledby="dms-notif-h">
          <div class="dms-row-between">
            <h2 id="dms-notif-h">Notifications</h2>
            <button class="btn btn--secondary btn--sm" type="button" id="dms-notif-read"><?= icon('check') ?><span>Mark all as read</span></button>
          </div>
          <div id="dms-notifs"></div>
        </section>
      </div>
    </div>
  </div>
</main>

<!-- icons the script clones into rows (static, trusted markup) -->
<template id="dms-icons">
  <span data-ic="folder"><?= icon('folder') ?></span>
  <span data-ic="shield-alert"><?= icon('shield-alert') ?></span>
  <span data-ic="star"><?= icon('star') ?></span>
  <span data-ic="search"><?= icon('search') ?></span>
  <span data-ic="camera"><?= icon('camera') ?></span>
  <span data-ic="file"><?= icon('file-text') ?></span>
  <span data-ic="sheet"><?= icon('file-spreadsheet') ?></span>
  <span data-ic="image"><?= icon('image-off') ?></span>
  <span data-ic="drawing"><?= icon('drafting-compass') ?></span>
  <span data-ic="download"><?= icon('download') ?></span>
  <span data-ic="eye"><?= icon('eye') ?></span>
  <span data-ic="lock"><?= icon('lock') ?></span>
  <span data-ic="more"><?= icon('ellipsis') ?></span>
  <span data-ic="info"><?= icon('circle-question-mark') ?></span>
  <span data-ic="check"><?= icon('check') ?></span>
  <span data-ic="review"><?= icon('clipboard-check') ?></span>
  <span data-ic="send"><?= icon('send') ?></span>
  <span data-ic="up"><?= icon('arrow-up') ?></span>
  <span data-ic="down"><?= icon('arrow-down') ?></span>
  <span data-ic="x"><?= icon('x') ?></span>
  <span data-ic="xc"><?= icon('circle-x') ?></span>
  <span data-ic="undo"><?= icon('undo-2') ?></span>
  <span data-ic="record"><?= icon('file-check') ?></span>
  <span data-ic="warn"><?= icon('triangle-alert') ?></span>
</template>

<!-- details of one document -->
<dialog class="dms-dialog dms-sheet" id="dms-doc" aria-labelledby="dms-doc-h">
  <div class="dms-dialog__head">
    <h2 id="dms-doc-h">Document</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close document details</span></button>
  </div>
  <div class="dms-dialog__body" id="dms-doc-body"></div>
</dialog>

<!-- upload -->
<dialog class="dms-dialog" id="dms-upload" aria-labelledby="dms-upload-h">
  <div class="dms-dialog__head">
    <h2 id="dms-upload-h">Upload files</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close upload</span></button>
  </div>
  <form class="dms-dialog__body form" id="dms-upload-form" novalidate>
    <p class="form__note" id="dms-upload-to"></p>
    <div class="dms-drop" id="dms-drop">
      <?= icon('upload', 'dms-drop__ic') ?>
      <p><b>Drag files here</b> or choose them</p>
      <div class="field">
        <label for="dms-files">Files</label>
        <input id="dms-files" type="file" multiple accept="<?= dms_h($accept) ?>" aria-describedby="dms-files-hint">
      </div>
      <p class="form__note" id="dms-files-hint">Allowed: <?= dms_h(implode(', ', array_map('strtoupper', $allowedExt))) ?>. Up to <?= dms_h(dms_bytes($maxUpload)) ?> each. Every file is scanned for viruses.</p>
    </div>
    <?php if (in_array('pdf', $allowedExt, true)): ?>
    <details class="dms-cam" id="dms-cam">
      <summary><?= icon('camera') ?><span>Scan paper with the phone camera</span></summary>
      <p class="form__note" id="dms-cam-hint">Take a photo of each page, in order, up to 30 pages. They become one PDF, and its words become searchable a few minutes after upload.</p>
      <div class="field">
        <label for="dms-cam-input">Take or choose page photos</label>
        <input id="dms-cam-input" type="file" accept="image/jpeg,image/png,image/webp" capture="environment" multiple aria-describedby="dms-cam-hint">
      </div>
      <ol class="dms-cam__pages" id="dms-cam-pages" aria-label="Scanned pages"></ol>
      <div class="dms-check dms-cam__clean">
        <input type="checkbox" id="dms-cam-clean" checked>
        <label for="dms-cam-clean">Make it look like a scan (black and white, sharper text)</label>
      </div>
      <div class="field">
        <label for="dms-cam-name">File name</label>
        <input id="dms-cam-name" maxlength="120" autocomplete="off">
      </div>
      <div class="btn-row">
        <button class="btn btn--primary btn--sm" type="button" id="dms-cam-make" disabled>Make PDF and add it to the list</button>
      </div>
      <p class="form__note" id="dms-cam-status" role="status"></p>
    </details>
    <?php endif; ?>
    <div class="field">
      <label for="dms-up-class">Classification <abbr class="req" title="required">*</abbr></label>
      <select id="dms-up-class" required aria-describedby="dms-up-class-hint">
        <option value="public">Public</option>
        <option value="internal" selected>Internal</option>
        <option value="confidential">Confidential</option>
        <option value="restricted">Restricted (only the Dept Admin can open it)</option>
      </select>
      <span class="form__note" id="dms-up-class-hint">Applies to every file in this upload.</span>
    </div>
    <div class="field">
      <label for="dms-up-title">Title (optional)</label>
      <input id="dms-up-title" maxlength="250" autocomplete="off" aria-describedby="dms-up-title-hint">
      <span class="form__note" id="dms-up-title-hint">A plain description, for example "Tender drawing, Lot 2". Applies to every file in this upload.</span>
    </div>
    <h3 class="dms-sub-h" id="dms-queue-h" hidden>Files to upload</h3>
    <ul class="dms-queue" id="dms-queue" aria-labelledby="dms-queue-h" role="list"></ul>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-upload-go" disabled>Upload</button>
      <button class="btn btn--secondary" type="button" data-close>Close</button>
    </div>
  </form>
</dialog>

<!-- name prompt (new folder, rename) -->
<dialog class="dms-dialog dms-dialog--sm" id="dms-prompt" aria-labelledby="dms-prompt-h">
  <form class="dms-dialog__body form" id="dms-prompt-form" novalidate>
    <h2 id="dms-prompt-h">Name</h2>
    <div class="field">
      <label for="dms-prompt-input" id="dms-prompt-label">Name</label>
      <input id="dms-prompt-input" required maxlength="200" autocomplete="off" aria-describedby="dms-prompt-err">
      <span class="field__error" id="dms-prompt-err" hidden></span>
    </div>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-prompt-ok">Save</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>

<!-- confirm -->
<dialog class="dms-dialog dms-dialog--sm" id="dms-confirm" role="alertdialog" aria-labelledby="dms-confirm-h" aria-describedby="dms-confirm-text">
  <div class="dms-dialog__body">
    <h2 id="dms-confirm-h">Are you sure?</h2>
    <p id="dms-confirm-text"></p>
    <div class="btn-row">
      <button class="btn btn--primary" type="button" id="dms-confirm-ok">Yes</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </div>
</dialog>

<!-- compare two versions (dms/lib/compare.php) -->
<dialog class="dms-dialog dms-dialog--wide" id="dms-cmp-d" aria-labelledby="dms-cmp-h">
  <div class="dms-dialog__head">
    <h2 id="dms-cmp-h">Compare versions</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close the comparison</span></button>
  </div>
  <div class="dms-dialog__body">
    <form class="form dms-cmp-form" id="dms-cmp-form" novalidate>
      <div class="field">
        <label for="dms-cmp-from">Older version</label>
        <select id="dms-cmp-from"></select>
      </div>
      <div class="field">
        <label for="dms-cmp-to">Newer version</label>
        <select id="dms-cmp-to"></select>
      </div>
      <button class="btn btn--primary" type="submit" id="dms-cmp-ok">Compare</button>
    </form>
    <p class="form__note">Compares the text of the two versions, line by line. Pictures, layout and formatting are not compared.</p>
    <div id="dms-cmp-out" aria-live="polite"></div>
  </div>
</dialog>

<!-- share one file with someone outside the department (dms/lib/shares.php) -->
<dialog class="dms-dialog dms-dialog--sm" id="dms-share-d" aria-labelledby="dms-share-h">
  <form class="dms-dialog__body form" id="dms-share-form" novalidate>
    <h2 id="dms-share-h">Share outside the department</h2>
    <p class="form__note">The person can open this one file until the end date; nothing else in the workspace. You can end it at any time.</p>
    <div class="field">
      <label for="dms-share-who">Employee ID or email</label>
      <input type="text" id="dms-share-who" autocomplete="off" spellcheck="false">
    </div>
    <div class="field">
      <label for="dms-share-days">For how long</label>
      <select id="dms-share-days">
        <option value="7">7 days</option>
        <option value="14">14 days</option>
        <option value="30" selected>30 days</option>
        <option value="60">60 days</option>
        <option value="90">90 days</option>
      </select>
    </div>
    <div class="dms-check">
      <input type="checkbox" id="dms-share-dl" aria-describedby="dms-share-dl-note">
      <label for="dms-share-dl">Allow download</label>
    </div>
    <p class="form__note" id="dms-share-dl-note">Without this, the person can only view the file in the browser.</p>
    <div class="field">
      <label for="dms-share-reason">Why it is shared</label>
      <textarea id="dms-share-reason" rows="2" maxlength="300" aria-describedby="dms-share-reason-note"></textarea>
      <span class="form__note" id="dms-share-reason-note">The person sees this, and it is kept in the audit log.</span>
    </div>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-share-ok">Share</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>

<!-- related files: link this file to another (dms/lib/links.php) -->
<dialog class="dms-dialog" id="dms-link-d" aria-labelledby="dms-link-h">
  <form class="dms-dialog__body form" id="dms-link-form" novalidate>
    <h2 id="dms-link-h">Link a related file</h2>
    <div class="field">
      <label for="dms-link-kind">This file</label>
      <select id="dms-link-kind">
        <option value="related">is related to</option>
        <option value="supersedes">replaces</option>
        <option value="amends">amends</option>
        <option value="replies_to">is a reply to</option>
        <option value="attachment_of">is an attachment of</option>
      </select>
    </div>
    <div class="field">
      <label for="dms-link-q">Find the other file</label>
      <input type="search" id="dms-link-q" autocomplete="off" aria-describedby="dms-link-q-note">
      <span class="form__note" id="dms-link-q-note">Type at least 2 letters of its name, number or title. Only files you can see are listed.</span>
    </div>
    <fieldset class="dms-link-results" id="dms-link-results" hidden><legend class="sr-only">Matching files</legend><div id="dms-link-list"></div></fieldset>
    <p class="form__note" id="dms-link-status" role="status" aria-live="polite"></p>
    <div class="field">
      <label for="dms-link-note">Note (optional)</label>
      <input type="text" id="dms-link-note" maxlength="200">
    </div>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-link-ok">Link</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>

<!-- several files: one classification (dms/lib/bulk.php) -->
<dialog class="dms-dialog dms-dialog--sm" id="dms-bulk-class-d" aria-labelledby="dms-bulk-class-h">
  <form class="dms-dialog__body form" id="dms-bulk-class-form" novalidate>
    <h2 id="dms-bulk-class-h">Change classification</h2>
    <p id="dms-bulk-class-text"></p>
    <div class="field">
      <label for="dms-bulk-class-sel">New classification</label>
      <select id="dms-bulk-class-sel">
        <option value="public">Public</option>
        <option value="internal">Internal</option>
        <option value="confidential">Confidential</option>
        <option value="restricted">Restricted</option>
      </select>
      <span class="form__note" id="dms-bulk-class-note">Only the Dept Admin can lower a classification. Files you cannot change are left as they are.</span>
    </div>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-bulk-class-ok">Apply</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>

<!-- folder picker (move) -->
<dialog class="dms-dialog" id="dms-picker" aria-labelledby="dms-picker-h">
  <div class="dms-dialog__head">
    <h2 id="dms-picker-h">Move to</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close</span></button>
  </div>
  <div class="dms-dialog__body">
    <p class="form__note" id="dms-picker-note">Choose a folder in this workspace. Files cannot be moved to another department.</p>
    <nav aria-label="Folder path in the picker"><ol class="dms-path__list" id="dms-picker-path"></ol></nav>
    <ul class="dms-picker-list" id="dms-picker-list" role="list"></ul>
    <p class="field__error" id="dms-picker-err" hidden></p>
    <div class="btn-row">
      <button class="btn btn--primary" type="button" id="dms-picker-ok">Move here</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </div>
</dialog>

<!-- folder permissions -->
<dialog class="dms-dialog dms-dialog--wide" id="dms-acl" aria-labelledby="dms-acl-h">
  <div class="dms-dialog__head">
    <h2 id="dms-acl-h">Folder permissions</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close folder permissions</span></button>
  </div>
  <div class="dms-dialog__body" id="dms-acl-body"></div>
</dialog>

<!-- preview -->
<dialog class="dms-dialog dms-dialog--preview" id="dms-preview" aria-labelledby="dms-preview-h">
  <div class="dms-dialog__head">
    <h2 id="dms-preview-h">Preview</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close preview</span></button>
  </div>
  <div class="dms-dialog__body dms-preview-body" id="dms-preview-body"></div>
</dialog>

<!-- send for review (assets/dms-review.js) -->
<dialog class="dms-dialog dms-dialog--wide" id="dms-rv-start" aria-labelledby="dms-rv-start-h">
  <div class="dms-dialog__head">
    <h2 id="dms-rv-start-h">Send for review</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close</span></button>
  </div>
  <form class="dms-dialog__body form" id="dms-rv-start-form" novalidate>
    <p id="dms-rv-start-file" class="dms-rv-file"></p>
    <div class="dms-rv-pick">
      <div class="dms-rv-pick__col">
        <div class="field">
          <label for="dms-rv-find">Find a member</label>
          <input id="dms-rv-find" type="search" autocomplete="off" spellcheck="false" maxlength="60" placeholder="Name or employee ID">
        </div>
        <ul class="dms-rv-cands" id="dms-rv-cands" role="list" aria-label="Members who can review this file"></ul>
        <p class="form__note" id="dms-rv-cands-note"></p>
      </div>
      <div class="dms-rv-pick__col">
        <h3 class="dms-sub-h" id="dms-rv-chosen-h">Reviewers <span class="dms-rv-n" id="dms-rv-chosen-n"></span></h3>
        <ol class="dms-rv-chosen" id="dms-rv-chosen" aria-labelledby="dms-rv-chosen-h"></ol>
        <p class="form__note" id="dms-rv-chosen-empty">Add one or more reviewers from the list.</p>
      </div>
    </div>
    <fieldset class="dms-rv-mode">
      <legend>How do they review?</legend>
      <label class="dms-rv-radio"><input type="radio" name="mode" value="sequential" checked><span><b>One after another</b> in the order above. Each reviewer is asked when the one before has approved.</span></label>
      <label class="dms-rv-radio"><input type="radio" name="mode" value="parallel"><span><b>All at once.</b> Everyone is asked now.</span></label>
    </fieldset>
    <div class="dms-rv-row">
      <div class="field">
        <label for="dms-rv-due">Due by (optional)</label>
        <input id="dms-rv-due" type="date">
      </div>
      <div class="field">
        <label for="dms-rv-note">Message to reviewers (optional)</label>
        <textarea id="dms-rv-note" rows="3" maxlength="1000"></textarea>
      </div>
    </div>
    <p class="form__note">Every reviewer must approve. One rejection or one return for changes closes the review. A new version uploaded while it is open closes it as outdated.</p>
    <p class="flash flash--err" id="dms-rv-start-err" role="alert" hidden></p>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-rv-start-ok"><?= icon('send') ?><span>Send for review</span></button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>
<!-- approve / return / reject (assets/dms-review.js) -->
<dialog class="dms-dialog" id="dms-rv-act" aria-labelledby="dms-rv-act-h">
  <div class="dms-dialog__head">
    <h2 id="dms-rv-act-h">Decision</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close</span></button>
  </div>
  <form class="dms-dialog__body form" id="dms-rv-act-form" novalidate>
    <p id="dms-rv-act-text"></p>
    <div class="field">
      <label for="dms-rv-remark" id="dms-rv-remark-label">Remark</label>
      <textarea id="dms-rv-remark" rows="4" maxlength="1000" aria-describedby="dms-rv-remark-hint"></textarea>
      <span class="form__note" id="dms-rv-remark-hint"></span>
    </div>
    <p class="flash flash--err" id="dms-rv-act-err" role="alert" hidden></p>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-rv-act-ok">Confirm</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>
<!-- give a review step to someone else (assets/dms-review.js) -->
<dialog class="dms-dialog" id="dms-rv-re" aria-labelledby="dms-rv-re-h">
  <div class="dms-dialog__head">
    <h2 id="dms-rv-re-h">Give a review step to someone else</h2>
    <button class="gov-iconbtn dms-dialog__close" type="button" data-close><?= icon('x') ?><span class="sr-only">Close</span></button>
  </div>
  <form class="dms-dialog__body form" id="dms-rv-re-form" novalidate>
    <div class="field">
      <label for="dms-rv-re-step">Step</label>
      <select id="dms-rv-re-step" required></select>
    </div>
    <div class="field">
      <label for="dms-rv-re-user">New reviewer</label>
      <select id="dms-rv-re-user" required></select>
    </div>
    <div class="field">
      <label for="dms-rv-re-reason">Reason</label>
      <input id="dms-rv-re-reason" maxlength="200" autocomplete="off" placeholder="For example: on leave until 20 December">
    </div>
    <p class="flash flash--err" id="dms-rv-re-err" role="alert" hidden></p>
    <div class="btn-row">
      <button class="btn btn--primary" type="submit" id="dms-rv-re-ok">Give the step</button>
      <button class="btn btn--secondary" type="button" data-close>Cancel</button>
    </div>
  </form>
</dialog>

<!-- session ended -->
<dialog class="dms-dialog dms-dialog--sm" id="dms-ended" role="alertdialog" aria-labelledby="dms-ended-h" aria-describedby="dms-ended-text">
  <div class="dms-dialog__body">
    <h2 id="dms-ended-h">Your session ended</h2>
    <p id="dms-ended-text">You were signed out after <?= $idleMin ?> minutes without activity, to keep the documents safe. Anything you had not saved was not changed. Sign in again to continue.</p>
    <div class="btn-row"><a class="btn btn--primary" href="login.php">Sign in again</a></div>
  </div>
</dialog>

<?php include __DIR__ . '/footer.php'; ?>
</body>
</html>

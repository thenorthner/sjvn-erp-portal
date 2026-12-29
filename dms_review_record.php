<?php
/* Approval record of one document review: a printable page that says which version was reviewed (by its content
   hash), who decided what and when, and whether the stored record still matches the seal it got when it closed.
   Anyone who can see the document can open its records. Rules: dms/lib/review.php. Styles: assets/dms-review.css. */
require __DIR__ . '/dms/bootstrap.php';
require_once __DIR__ . '/dms/lib/review.php';
$u = dms_require_user();
require_once __DIR__ . '/partials/icons.php';

$id = dms_text($_GET['id'] ?? '');
$r = dms_review_fetch($id);
$d = $r ? dms_fetch_doc($r['document_id']) : null;
$f = $d ? dms_fetch_folder($d['folder_id']) : null;
$bits = ($d && $f && $d['deleted_at'] === null && $f['workspace_id'] === $d['workspace_id'] && !dms_folder_in_bin($f)) ? dms_doc_perms($u, $d, $f) : 0;
$isSuper = !empty($u['is_super']);
$dash = $isSuper ? 'admin_dashboard.php' : 'user_dashboard.php';

$pageUpdated  = '2026-12-12';
$pageKey      = '';
$footerMode   = 'app';
$headExtra    = dms_theme_head() . '<link rel="stylesheet" href="assets/dms.css">' . "\n"
              . '<link rel="stylesheet" href="assets/dms-review.css">' . "\n"
              . '<script src="assets/dms-review.js" defer></script>';

if (!($bits & DMS_P_VIEW)) {
    // a missing record and one the user may not see get the same answer
    dms_audit('review_record', 'review', mb_substr($id, 0, 64), $d['workspace_id'] ?? null, 'denied');
    dms_denied_watch($u['id']);
    http_response_code(404);
    $pageTitle = 'Approval record not found | SJVN ERP Portal | SJVN Limited';
    $pageDesc  = 'The approval record was not found.';
    include __DIR__ . '/partials/head.php';
    ?>
</head>
<body class="page-admin page-dms dms-ui page-dms-record">
<?php include __DIR__ . '/header.php'; ?>
<main id="main-content" tabindex="-1" class="dms-record">
  <section class="panel-box dms-record__box">
    <h1>Approval record not found</h1>
    <p>This record does not exist, or you do not have access to the document it belongs to.</p>
    <p><a class="btn btn--primary" href="dms.php">Go to Documents</a></p>
  </section>
</main>
<?php include __DIR__ . '/footer.php'; ?>
</body>
</html>
<?php
    exit;
}

$steps   = dms_review_steps($r['id']);
$ws      = dms_workspace($d['workspace_id']);
$canHash = dms_ws_role($u, $d['workspace_id']) === 'dept_admin' || ($bits & DMS_P_DOWNLOAD);
$sealOk  = dms_review_seal_ok($r, $steps);
$stale   = dms_review_stale($r, $d);
$applies = dms_review_current_sha($d['current_version_id']) === $r['sha256'];
$closer  = null;
if ($r['closed_by'] !== null) {
    $st = $conn->prepare('SELECT name, employee_id FROM users WHERE id = ?');
    $cb = (int) $r['closed_by'];
    $st->bind_param('i', $cb);
    $st->execute();
    $closer = $st->get_result()->fetch_assoc();
}
dms_audit('review_record', 'document', $d['id'], $d['workspace_id'], 'success', 'review ' . $r['id']);

$h = 'dms_h';
$status = $r['status'];
$statusLabel = DMS_REVIEW_LABEL[$status] ?? $status;   // not $label: partials/breadcrumb.php uses that name
$tone   = ['approved' => 'ok', 'rejected' => 'bad', 'returned' => 'warn', 'in_review' => 'wait', 'withdrawn' => 'muted', 'outdated' => 'muted'][$status] ?? 'muted';
$stateLabel = ['approved' => 'Approved', 'rejected' => 'Rejected', 'returned' => 'Returned for changes', 'pending' => 'Waiting for decision',
               'waiting' => 'Not their turn yet', 'skipped' => 'Did not act (review closed)'];
$docLink = 'dms.php#ws=' . rawurlencode($d['workspace_id']) . '&f=' . rawurlencode($d['folder_id']) . '&d=' . rawurlencode($d['id']);
$summary = match ($status) {
    'approved'  => 'Every reviewer approved version ' . (int) $r['version_no'] . ' of this file.',
    'rejected'  => 'A reviewer rejected version ' . (int) $r['version_no'] . ' of this file.',
    'returned'  => 'A reviewer returned version ' . (int) $r['version_no'] . ' of this file for changes.',
    'withdrawn' => 'The review was withdrawn before every reviewer had decided.',
    'outdated'  => 'A new version was uploaded while the review was open, so it closed without a result.',
    default     => $stale ? 'A new version was uploaded after this review started: no further decision will be accepted on it.'
                          : 'The review is still open. Decisions so far are listed below.',
};

$pageTitle = 'Approval record: ' . $d['name'] . ' | SJVN ERP Portal | SJVN Limited';
$pageDesc  = 'Approval record of a document review.';
include __DIR__ . '/partials/head.php';
?>
</head>
<body class="page-admin page-dms dms-ui page-dms-record">
<?php include __DIR__ . '/header.php'; ?>
<main id="main-content" tabindex="-1" class="dms-record">
  <?php $crumbs = [['Dashboard', $dash], ['Documents', 'dms.php'], ['Approval record']]; $crumbsClass = 'crumbs--inline'; include __DIR__ . '/partials/breadcrumb.php'; ?>
  <div class="dms-record__head">
    <div>
      <p class="dms-eyebrow"><span lang="en"><?= $h($ws['project_code'] ?? '') ?></span> · <span><?= $h($ws['department'] ?? '') ?></span></p>
      <h1>Approval record</h1>
      <p class="dms-record__file" lang="en"><?= $h($d['name']) ?></p>
    </div>
    <div class="btn-row dms-record__acts">
      <a class="btn btn--secondary" href="<?= $h($docLink) ?>"><?= icon('arrow-left') ?><span>Back to the document</span></a>
      <button class="btn btn--primary" type="button" data-print><?= icon('printer') ?><span>Print</span></button>
    </div>
  </div>

  <section class="dms-record__status dms-record__status--<?= $tone ?>" aria-labelledby="rec-status-h">
    <h2 id="rec-status-h"><?= $h($statusLabel) ?></h2>
    <p><?= $h($summary) ?></p>
    <?php if ($status === 'approved' && !$applies): ?>
    <p><b>A newer version of this file has been uploaded since.</b> This approval covers version <?= (int) $r['version_no'] ?> only.</p>
    <?php endif; ?>
  </section>

  <section class="panel-box dms-record__box" aria-labelledby="rec-doc-h">
    <h2 id="rec-doc-h">Document</h2>
    <dl class="dms-meta">
      <dt>File name</dt><dd lang="en"><?= $h($d['name']) ?></dd>
      <?php if ($d['title']): ?><dt>Title</dt><dd lang="en"><?= $h($d['title']) ?></dd><?php endif; ?>
      <?php if (!empty($d['description'])): ?><dt>Description</dt><dd class="dms-meta__text" lang="en"><?= $h($d['description']) ?></dd><?php endif; ?>
      <?php if ($d['doc_number']): ?><dt>Document number</dt><dd lang="en"><?= $h($d['doc_number']) ?></dd><?php endif; ?>
      <?php if ($d['doc_type']): ?><dt>Type</dt><dd lang="en"><?= $h($d['doc_type']) ?></dd><?php endif; ?>
      <dt>Workspace</dt><dd><span lang="en"><?= $h(($ws['project_code'] ?? '') . ' · ' . ($ws['project_name'] ?? '')) ?></span> · <?= $h($ws['department'] ?? '') ?></dd>
      <dt>Version reviewed</dt><dd>Version <?= (int) $r['version_no'] ?></dd>
      <dt>Content fingerprint (SHA-256)</dt>
      <dd><?php if ($canHash): ?><code class="dms-record__hash"><?= $h($r['sha256']) ?></code><?php else: ?>Shown only to people who may download the file.<?php endif; ?></dd>
    </dl>
  </section>

  <section class="panel-box dms-record__box" aria-labelledby="rec-rev-h">
    <h2 id="rec-rev-h">Review</h2>
    <dl class="dms-meta">
      <dt>Sent by</dt><dd><span lang="en"><?= $h($r['initiator_name']) ?></span><?php if ($r['initiator_emp']): ?> (<span lang="en"><?= $h($r['initiator_emp']) ?></span>)<?php endif; ?></dd>
      <dt>Sent on</dt><dd><?= $h(dms_review_ist($r['created_at'])) ?></dd>
      <dt>Order</dt><dd><?= $r['mode'] === 'sequential' ? 'One after another, in the order below' : 'All at once' ?></dd>
      <dt>Rule</dt><dd>Every reviewer must approve. One rejection or one return for changes closes the review.</dd>
      <?php if ($r['due_on']): ?><dt>Due by</dt><dd><?= $h(date('d M Y', strtotime($r['due_on']))) ?></dd><?php endif; ?>
      <?php if ($r['note']): ?><dt>Message to reviewers</dt><dd lang="en"><?= nl2br($h($r['note'])) ?></dd><?php endif; ?>
      <?php if ($r['closed_at']): ?>
      <dt>Closed on</dt><dd><?= $h(dms_review_ist($r['closed_at'])) ?><?php if ($closer && in_array($status, ['withdrawn'], true)): ?>, by <span lang="en"><?= $h($closer['name']) ?></span><?php endif; ?></dd>
      <?php endif; ?>
      <?php if ($r['closed_note']): ?><dt><?= $status === 'withdrawn' ? 'Reason' : 'Note' ?></dt><dd lang="en"><?= $h($r['closed_note']) ?></dd><?php endif; ?>
    </dl>
  </section>

  <section class="panel-box dms-record__box" aria-labelledby="rec-dec-h">
    <h2 id="rec-dec-h">Decisions</h2>
    <div class="tbl-wrap">
      <table class="tbl dms-tbl dms-record__tbl">
        <caption class="sr-only">Reviewers and their decisions, in order</caption>
        <thead><tr><th scope="col">#</th><th scope="col">Reviewer</th><th scope="col">Decision</th><th scope="col">Remark</th><th scope="col">Date and time</th></tr></thead>
        <tbody>
        <?php foreach ($steps as $s): ?>
          <tr>
            <td class="num"><?= (int) $s['seq'] ?></td>
            <td><span lang="en"><?= $h($s['reviewer_name']) ?></span><?php if ($s['reviewer_emp']): ?><br><small lang="en"><?= $h($s['reviewer_emp']) ?></small><?php endif; ?>
              <?php if ($s['reassigned_note']): ?><br><small class="dms-record__re" lang="en"><?= $h($s['reassigned_note']) ?></small><?php endif; ?></td>
            <td><span class="dms-rv-state dms-rv-state--<?= $h($s['state']) ?>"><?= $h($stateLabel[$s['state']] ?? $s['state']) ?></span></td>
            <td lang="en"><?= $s['remark'] !== null ? nl2br($h($s['remark'])) : '' ?></td>
            <td class="num"><?= $h(dms_review_ist($s['acted_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="dms-record__seal dms-record__seal--<?= $sealOk === null ? 'open' : ($sealOk ? 'ok' : 'bad') ?>" aria-labelledby="rec-seal-h">
    <h2 id="rec-seal-h"><?= icon($sealOk === false ? 'shield-alert' : 'shield-check') ?><span><?= $sealOk === null ? 'Not sealed yet' : ($sealOk ? 'Seal verified' : 'Seal does not match') ?></span></h2>
    <p><?php if ($sealOk === null): ?>The record is sealed when the review closes.<?php elseif ($sealOk): ?>The record above is exactly as it was when the review closed. It was checked against its seal just now.<?php else: ?>The stored record was changed after the review closed. Do not rely on it, and tell IT: the audit log has the original decisions.<?php endif; ?></p>
    <p class="dms-record__ids">Record <code lang="en"><?= $h($r['id']) ?></code><?php if ($r['seal']): ?> · Seal <code lang="en"><?= $h($r['seal']) ?></code><?php endif; ?></p>
    <p class="dms-record__ids">Printed by <span lang="en"><?= $h($u['name']) ?></span><?php if ($u['employee_id']): ?> (<span lang="en"><?= $h($u['employee_id']) ?></span>)<?php endif; ?> on <?= $h(dms_review_ist(dms_review_now())) ?>. Every step of this review is also in the tamper-evident audit log.</p>
  </section>
</main>
<?php include __DIR__ . '/footer.php'; ?>
</body>
</html>

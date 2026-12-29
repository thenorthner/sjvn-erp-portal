<?php
/*
 * DMS review and approval API (JSON). One endpoint, ?action=…  Rules: dms/lib/review.php.
 * Same pipeline as dms_api.php: signed-in user with roles read fresh from the DB → CSRF on POST → the document is
 * fetched through the repository layer (404 for anything the user cannot see) → work in one transaction →
 * audit row (object = the document, so the Dept Admin's "Who accessed this" shows review events too) → notices.
 */
require __DIR__ . '/dms/bootstrap.php';
require_once __DIR__ . '/dms/lib/review.php';

$u = dms_require_user(true);
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

const DMS_REVIEW_GET  = ['doc', 'candidates', 'tasks', 'states', 'summary'];
const DMS_REVIEW_POST = ['start', 'decide', 'withdraw', 'reassign'];

if (in_array($action, DMS_REVIEW_POST, true)) {
    if (!$isPost) dms_json(['error' => 'Use POST.'], 405);
    dms_check_csrf();
} elseif (in_array($action, DMS_REVIEW_GET, true)) {
    if ($isPost) dms_json(['error' => 'Use GET.'], 405);
} else {
    dms_json(['error' => 'Unknown action.'], 400);
}

/* Nothing below writes to the session. PHP keeps it locked until the request ends, so without this a long download or a
   ZIP held up every other page of the same person until it was finished. ($_SESSION can still be read.) */
session_write_close();

$in = $isPost ? dms_input() : $_GET;
$str = static fn(string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';

/* May $u see the content hash? Same rule as the document API: whoever may download it, and the Dept Admin. */
$canHash = static fn(array $d): bool => dms_ws_role($u, $d['workspace_id']) === 'dept_admin' || (bool) ($d['perms'] & DMS_P_DOWNLOAD);

/* The document behind a review, through the repository layer (404 + audit when the user cannot see it). */
$reviewAndDoc = static function (string $id) use ($u): array {
    $r = dms_review_fetch($id);
    if (!$r) dms_deny('review', 'review', mb_substr($id, 0, 64));
    $d = dms_doc_for($u, $r['document_id'], DMS_P_VIEW);
    return [$r, $d];
};

/* A document the user can still see, for the lists (no audit: lists skip what is not visible). */
$visibleDoc = static function (string $docId) use ($u): ?array {
    static $cache = [];
    if (array_key_exists($docId, $cache)) return $cache[$docId];
    $d = dms_fetch_doc($docId);
    if (!$d || $d['deleted_at'] !== null) return $cache[$docId] = null;
    $f = dms_fetch_folder($d['folder_id']);
    if (!$f || $f['workspace_id'] !== $d['workspace_id'] || dms_folder_in_bin($f)) return $cache[$docId] = null;
    $bits = dms_doc_perms($u, $d, $f);
    if (!($bits & DMS_P_VIEW)) return $cache[$docId] = null;
    $d['perms'] = $bits;
    $d['folder'] = $f;
    return $cache[$docId] = $d;
};

$docRef = static fn(array $d): array => ['id' => $d['id'], 'name' => $d['name'], 'title' => $d['title'], 'doc_number' => $d['doc_number'],
    'workspace_id' => $d['workspace_id'], 'folder_id' => $d['folder_id'], 'workspace' => dms_review_ws_label($d['workspace_id'])];

/* Steps waiting for $u's decision, on files they can still see. */
$waiting = static function () use ($conn, $u, $visibleDoc): array {
    $st = $conn->prepare("SELECT r.*, s.turn_at AS my_turn_at FROM dms_review_steps s JOIN dms_reviews r ON r.id = s.review_id
                          WHERE s.reviewer_id = ? AND s.state = 'pending' AND r.status = 'in_review' ORDER BY s.turn_at LIMIT 200");
    $st->bind_param('i', $u['id']);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $d = $visibleDoc($r['document_id']);
        if ($d) $out[] = [$r, $d];
    }
    return $out;
};

// every review notification is about one file: it carries the file, so the notification list can open it
$notifyOne = static function (int $id, string $msg, array $doc): void {
    if (dms_comments_available()) dms_notify_doc($id, 'review', $msg, $doc['id']);
    else dms_notify($id, 'review', $msg);
};
$notifyMany = static function (array $ids, string $msg, array $doc) use ($u, $notifyOne): void {
    foreach (array_unique($ids) as $id) { if ($id !== $u['id']) $notifyOne((int) $id, $msg, $doc); }
};

try {
    switch ($action) {

    /* ── the review panel of one document ───────────────────────────── */
    case 'doc': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        $st = $conn->prepare('SELECT * FROM dms_reviews WHERE document_id = ? ORDER BY created_at DESC LIMIT 21');
        $st->bind_param('s', $d['id']);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $cur = $rows[0] ?? null;
        $curSha = dms_review_current_sha($d['current_version_id']);
        $review = null;
        if ($cur) {
            $review = dms_review_public($u, $cur, dms_review_steps($cur['id']), $d, $canHash($d));
            $review['applies_to_current'] = $cur['sha256'] === $curSha;
            $review['record_url'] = 'dms_review_record.php?id=' . $cur['id'];
        }
        $block = dms_review_start_block($u, $d);
        if ($block === null && $cur && $cur['status'] === 'in_review' && !$review['stale']) $block = 'This file is already in review.';
        $history = array_map(static fn($r) => ['id' => $r['id'], 'status' => $r['status'], 'label' => DMS_REVIEW_LABEL[$r['status']],
            'version_no' => (int) $r['version_no'], 'initiator' => $r['initiator_name'], 'created_at' => dms_review_iso($r['created_at']),
            'closed_at' => dms_review_iso($r['closed_at']), 'record_url' => 'dms_review_record.php?id=' . $r['id']], array_slice($rows, 1));
        dms_json(['review' => $review, 'history' => $history, 'can_start' => $block === null, 'start_block' => $block]);
    }

    /* ── who may review this document ───────────────────────────────── */
    case 'candidates': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        if (($why = dms_review_start_block($u, $d)) !== null) dms_json(['error' => $why], 403);
        [$list, $left] = dms_review_candidates($u, $d);
        dms_json(['candidates' => $list, 'left_out' => $left, 'max' => DMS_REVIEW_MAX]);
    }

    /* ── "Reviews": waiting for me, sent by me, decided by me ────────── */
    case 'tasks': {
        $mine = [];
        foreach ($waiting() as [$r, $d]) {
            $steps = dms_review_steps($r['id']);
            $p = dms_review_public($u, $r, $steps, $d, false);
            $mine[] = ['review' => $p, 'doc' => $docRef($d), 'waiting_since' => dms_review_iso($r['my_turn_at'])];
        }
        $st = $conn->prepare('SELECT * FROM dms_reviews WHERE initiator_id = ? ORDER BY created_at DESC LIMIT 50');
        $st->bind_param('i', $u['id']);
        $st->execute();
        $sent = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            if (!($d = $visibleDoc($r['document_id']))) continue;
            $sent[] = ['review' => dms_review_public($u, $r, dms_review_steps($r['id']), $d, false), 'doc' => $docRef($d)];
        }
        $st = $conn->prepare("SELECT r.*, s.state AS my_state, s.remark AS my_remark, s.acted_at AS my_acted_at FROM dms_review_steps s
                              JOIN dms_reviews r ON r.id = s.review_id WHERE s.reviewer_id = ? AND s.acted_at IS NOT NULL ORDER BY s.acted_at DESC LIMIT 30");
        $st->bind_param('i', $u['id']);
        $st->execute();
        $done = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            if (!($d = $visibleDoc($r['document_id']))) continue;
            $done[] = ['review' => ['id' => $r['id'], 'status' => $r['status'], 'label' => DMS_REVIEW_LABEL[$r['status']], 'version_no' => (int) $r['version_no'],
                                    'initiator' => ['name' => $r['initiator_name']]],
                       'my' => ['state' => $r['my_state'], 'remark' => $r['my_remark'], 'acted_at' => dms_review_iso($r['my_acted_at'])],
                       'doc' => $docRef($d)];
        }
        $actionable = array_filter($mine, static fn($m) => !$m['review']['stale']);
        dms_json(['waiting' => $mine, 'sent' => $sent, 'decided' => $done,
                  'counts' => ['waiting' => count($actionable), 'overdue' => count(array_filter($actionable, static fn($m) => $m['review']['overdue']))]]);
    }

    case 'summary': {
        $n = 0; $late = 0;
        foreach ($waiting() as [$r, $d]) {
            if (dms_review_stale($r, $d)) continue;
            $n++;
            if ($r['due_on'] !== null && $r['due_on'] < dms_review_today()) $late++;
        }
        dms_json(['waiting' => $n, 'overdue' => $late]);
    }

    /* ── review state of the files on one page of a folder (for the chips) ── */
    case 'states': {
        $ids = array_values(array_unique(array_filter(explode(',', $str('ids')), 'dms_is_uuid')));
        $ids = array_slice($ids, 0, 100);
        $out = [];
        if ($ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $st = $conn->prepare("SELECT r.id, r.document_id, r.status, r.sha256, r.version_no,
                                         EXISTS(SELECT 1 FROM dms_review_steps s WHERE s.review_id = r.id AND s.reviewer_id = ? AND s.state = 'pending') AS mine
                                  FROM dms_reviews r WHERE r.document_id IN ($marks) ORDER BY r.created_at DESC");
            $st->bind_param('i' . str_repeat('s', count($ids)), $u['id'], ...$ids);
            $st->execute();
            foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                if (isset($out[$r['document_id']])) continue;            // newest review per document only
                $d = $visibleDoc($r['document_id']);
                if (!$d) continue;
                $applies = dms_review_current_sha($d['current_version_id']) === $r['sha256'];
                $out[$r['document_id']] = ['status' => $r['status'], 'applies' => $applies, 'version_no' => (int) $r['version_no'],
                                           'mine' => (int) $r['mine'] === 1 && $r['status'] === 'in_review' && $applies];
            }
        }
        dms_json(['states' => (object) $out]);
    }

    /* ── send for review ────────────────────────────────────────────── */
    case 'start': {
        $d = dms_doc_for($u, $str('id'), DMS_P_VIEW);
        $reviewers = is_array($in['reviewers'] ?? null) ? $in['reviewers'] : array_filter(explode(',', $str('reviewers')), 'strlen');
        $res = dms_review_start($u, $d, $reviewers, $str('mode'), $str('due_on'), $str('note'));
        $r = $res['review'];
        if ($res['outdated']) dms_audit('review_outdated', 'document', $d['id'], $d['workspace_id'], 'success', 'review ' . $res['outdated'] . ': replaced by a review of the new version');
        $names = implode(', ', array_column($res['steps'], 'reviewer_name'));
        dms_audit('review_start', 'document', $d['id'], $d['workspace_id'], 'success',
                  "review {$r['id']} of v{$r['version_no']} ({$r['mode']}): $names" . ($r['due_on'] ? "; due {$r['due_on']}" : ''));
        $msg = $u['name'] . ' sent "' . $d['name'] . '" (version ' . $r['version_no'] . ') to you for review.' . ($r['due_on'] ? ' Due by ' . date('d M Y', strtotime($r['due_on'])) . '.' : '');
        $notifyMany(array_map('intval', array_column(array_filter($res['steps'], static fn($s) => $s['state'] === 'pending'), 'reviewer_id')), $msg, $d);
        dms_json(['ok' => true, 'review' => dms_review_public($u, $r, $res['steps'], $d, $canHash($d))]);
    }

    /* ── approve / return for changes / reject ──────────────────────── */
    case 'decide': {
        [$r0, $d] = $reviewAndDoc($str('id'));
        $decision = $str('decision');
        $res = dms_review_decide($u, $d, $r0['id'], $decision, $str('remark'));
        $r = $res['review'];
        $initiator = $r['initiator_id'] !== null ? (int) $r['initiator_id'] : 0;
        if ($res['outdated']) {
            dms_audit('review_outdated', 'document', $d['id'], $d['workspace_id'], 'success', "review {$r['id']}: the file has a new version, decision by {$u['name']} not recorded");
            if ($initiator) $notifyOne($initiator, 'The review of "' . $d['name'] . '" was closed as outdated: a new version was uploaded after it started. Send the new version for review.', $d);
            dms_json(['error' => 'A new version of this file was uploaded after the review started, so your decision was not recorded. The review is now closed as outdated; the sender can send the new version for review.', 'outdated' => true], 409);
        }
        $remark = trim($str('remark'));
        dms_audit('review_' . $decision, 'document', $d['id'], $d['workspace_id'], 'success',
                  "review {$r['id']} v{$r['version_no']}" . ($remark !== '' ? ': ' . mb_substr($remark, 0, 300) : ''));
        $file = '"' . $d['name'] . '"';
        if ($r['status'] === 'approved') {
            dms_audit('review_approved', 'document', $d['id'], $d['workspace_id'], 'success', "review {$r['id']} v{$r['version_no']}: approved by every reviewer; seal {$r['seal']}");
            $notifyMany(array_filter([$initiator, $d['owner_id'] !== null ? (int) $d['owner_id'] : 0]), $file . ' (version ' . $r['version_no'] . ') was approved by every reviewer.', $d);
        } elseif ($r['status'] === 'rejected') {
            $notifyMany(array_filter([$initiator]), $u['name'] . ' rejected ' . $file . ': ' . mb_substr($remark, 0, 300), $d);
        } elseif ($r['status'] === 'returned') {
            $notifyMany(array_filter([$initiator]), $u['name'] . ' returned ' . $file . ' for changes: ' . mb_substr($remark, 0, 300), $d);
        }
        if ($res['next']) {
            $notifyMany($res['next'], 'Your turn: review ' . $file . ' (version ' . $r['version_no'] . '), sent by ' . $r['initiator_name'] . '. ' . $u['name'] . ' has approved it.', $d);
        }
        dms_json(['ok' => true, 'status' => $r['status'], 'review' => dms_review_public($u, $r, $res['steps'], $d, $canHash($d))]);
    }

    case 'withdraw': {
        [$r0, $d] = $reviewAndDoc($str('id'));
        $res = dms_review_withdraw($u, $d, $r0['id'], $str('reason'));
        $reason = trim($str('reason'));
        dms_audit('review_withdraw', 'document', $d['id'], $d['workspace_id'], 'success', "review {$r0['id']}: " . mb_substr($reason, 0, 300));
        $notifyMany($res['notify'], $u['name'] . ' withdrew the review of "' . $d['name'] . '": ' . mb_substr($reason, 0, 300) . '. Nothing is waiting for you on it now.', $d);
        dms_json(['ok' => true]);
    }

    case 'reassign': {
        [$r0, $d] = $reviewAndDoc($str('id'));
        $res = dms_review_reassign($u, $d, $r0['id'], dms_int($in['step_id'] ?? 0), dms_int($in['user_id'] ?? 0), $str('reason'));
        $s = $res['step'];
        dms_audit('review_reassign', 'document', $d['id'], $d['workspace_id'], 'success',
                  "review {$r0['id']} step {$s['seq']}: {$s['reviewer_name']} → {$s['new_name']}: " . mb_substr(trim($str('reason')), 0, 200));
        if ($s['state'] === 'pending') {
            $notifyMany([$s['new_id']], $u['name'] . ' gave you a review step: review "' . $d['name'] . '" (version ' . $r0['version_no'] . ').', $d);
            if ($res['old']) $notifyMany([$res['old']], 'Your review step on "' . $d['name'] . '" was given to ' . $s['new_name'] . ' by ' . $u['name'] . '.', $d);
        }
        dms_json(['ok' => true, 'review' => dms_review_public($u, $res['review'], $res['steps'], $d, $canHash($d))]);
    }
    }
} catch (DmsReviewRefused $e) {
    try { $conn->rollback(); } catch (Throwable $x) {}
    if (in_array($action, DMS_REVIEW_POST, true)) {
        try { dms_audit('review_' . $action, $action === 'start' ? 'document' : 'review', mb_substr($str('id'), 0, 64), null, 'denied', mb_substr($e->getMessage(), 0, 200)); } catch (Throwable $x) {}
    }
    dms_json(['error' => $e->getMessage()], $e->getCode() ?: 409);
} catch (mysqli_sql_exception $e) {
    try { $conn->rollback(); } catch (Throwable $x) {}
    if ((int) $e->getCode() === 1062 && $action === 'start') dms_json(['error' => 'This file is already in review.'], 409);
    error_log('[dms-review] ' . $action . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    try { dms_audit('review_' . $action, null, null, null, 'error', mb_substr($e->getMessage(), 0, 200)); } catch (Throwable $x) {}
    dms_json(['error' => 'Something went wrong on the server. Nothing was changed. Try again, and tell IT if it keeps happening.'], 500);
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $x) {}
    error_log('[dms-review] ' . $action . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    try { dms_audit('review_' . $action, null, null, null, 'error', mb_substr($e->getMessage(), 0, 200)); } catch (Throwable $x) {}
    dms_json(['error' => 'Something went wrong on the server. Nothing was changed. Try again, and tell IT if it keeps happening.'], 500);
}

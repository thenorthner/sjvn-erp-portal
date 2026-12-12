<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Review and approval workflow (tables: sql/014_dms_reviews.sql; API: dms_review_api.php; record: dms_review_record.php).
 *
 * A review sends ONE version of a document to 1–10 reviewers, in order (sequential) or all at once (parallel).
 * Every reviewer must approve. One "reject" or one "return for changes" closes the review at once.
 *
 * Rules (checked here, on the server, for every request):
 *   - Only the file's owner or the workspace's Dept Admin sends a file for review, and only a file whose virus scan
 *     is clean, in a workspace that is not read-only. One open review per document (also a unique key in the DB).
 *   - Separation of duties: neither the sender nor the file's owner can be a reviewer, and neither can an account
 *     the sender created or promoted, or one that created or promoted the sender (the same lineage rule the role
 *     grants use: such an account may be a second identity of the same person).
 *   - A reviewer must be a member of the workspace who can actually read the file (folder rules and
 *     classification included). This is checked again when they decide: access lost = no decision.
 *   - Decisions are bound to content: the review stores the SHA-256 of the version it was sent with. Once the
 *     document's current version has other content, no decision is accepted and the review closes as "outdated".
 *   - When a review closes, its record is sealed: an HMAC (key derived from the DMS master key) over every field
 *     that the printed approval record shows. dms_review_seal_ok() recomputes it, so an edit made directly in the
 *     database is visible on the record. Every step is also written to the hash-chained audit log.
 * All times are stored in UTC and leave the API as ISO-8601 with a Z.
 */

const DMS_REVIEW_MAX = 10;
const DMS_REVIEW_DECISIONS = ['approve' => 'approved', 'reject' => 'rejected', 'return' => 'returned'];
const DMS_REVIEW_LABEL = [
    'in_review' => 'In review', 'approved' => 'Approved', 'rejected' => 'Rejected', 'returned' => 'Returned for changes',
    'withdrawn' => 'Withdrawn', 'outdated' => 'Outdated',
];

/** A refusal the API turns into {error} with the exception code as the HTTP status. */
final class DmsReviewRefused extends RuntimeException {}

function dms_review_refuse(string $msg, int $status = 409): never
{
    throw new DmsReviewRefused($msg, $status);
}

function dms_review_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
}

/** UTC DATETIME → ISO-8601 with Z (what the browser shows in local time). */
function dms_review_iso(?string $ts): ?string
{
    if ($ts === null || $ts === '') return null;
    try { return (new DateTimeImmutable($ts, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'); } catch (Throwable $e) { return null; }
}

/** UTC DATETIME → "12 Dec 2026, 14:05 IST" (the printed record). */
function dms_review_ist(?string $ts): string
{
    if ($ts === null || $ts === '') return '';
    try {
        return (new DateTimeImmutable($ts, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, H:i') . ' IST';
    } catch (Throwable $e) { return (string) $ts; }
}

function dms_review_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
}

/** Another person's account, shaped like dms_current_user(), for checking what THEY may do. Active accounts only. */
function dms_review_user(int $id): ?array
{
    global $conn;
    if ($id <= 0) return null;
    $st = $conn->prepare("SELECT id, name, email, employee_id, department, role FROM users WHERE id = ? AND status = 'active'");
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    if (!$row) return null;
    $row['id'] = (int) $row['id'];
    $row['is_super'] = ($row['role'] === 'admin');
    $row['assignments'] = dms_load_assignments($row['id']);
    return $row;
}

/** Can $who read the file's content (preview, download, or the watermarked page viewer for Restricted files)? */
function dms_review_can_read(array $who, array $doc, array $folder): bool
{
    $bits = dms_doc_perms($who, $doc, $folder);
    if (!($bits & DMS_P_VIEW)) return false;
    if ($bits & (DMS_P_PREVIEW | DMS_P_DOWNLOAD)) return true;
    return dms_view_pages_ok($who, $doc, dms_folder_perms($who, $folder));
}

/** Why $u may not send this document for review now, or null. $doc as returned by dms_doc_for(). */
function dms_review_start_block(array $u, array $doc): ?string
{
    $ws = dms_workspace($doc['workspace_id']);
    if (!$ws || dms_ws_read_only($ws)) return 'This workspace is read-only (archived or project closed), so nothing can be sent for review.';
    $role = dms_ws_role($u, $doc['workspace_id']);
    $isOwner = $doc['owner_id'] !== null && (int) $doc['owner_id'] === $u['id'];
    if (!($role === 'dept_admin' || ($role === 'contributor' && $isOwner))) return 'Only the file’s owner or the Dept Admin can send it for review.';
    if ($doc['status'] !== 'available' || empty($doc['current_version_id'])) return 'The file can be sent for review once its virus scan is clean.';
    return null;
}

/**
 * Is $rid a valid reviewer for this document, chosen by $u? Returns [user, null] or [null, reason].
 */
function dms_review_check_reviewer(array $u, array $doc, array $folder, int $rid): array
{
    if ($rid === $u['id']) return [null, 'You cannot review a file you are sending for review.'];
    $who = dms_review_user($rid);
    if (!$who) return [null, 'One of the reviewers was not found, or their account is inactive.'];
    $name = $who['name'];
    if ($doc['owner_id'] !== null && (int) $doc['owner_id'] === $rid) return [null, "$name owns this file: the owner cannot approve their own file."];
    if ($who['is_super']) return [null, "$name is an IT Super Admin: Super Admins do not review document content."];
    if (dms_ws_role($who, $doc['workspace_id']) === null) return [null, "$name is not a member of this workspace."];
    if (!dms_review_can_read($who, $doc, $folder)) return [null, "$name cannot open this file (folder permissions or its classification). Choose someone who can."];
    if (dms_accounts_linked($u['id'], $rid, false) !== null) {
        return [null, "{$name}’s account was created or promoted by yours, or created or promoted yours. Choose an independent reviewer."];
    }
    return [$who, null];
}

/** Members of the workspace who may review this document for $u: [eligible list, how many members were left out]. */
function dms_review_candidates(array $u, array $doc): array
{
    global $conn;
    $folder = dms_fetch_folder($doc['folder_id']);
    $st = $conn->prepare("SELECT DISTINCT u.id FROM dms_role_assignments r JOIN users u ON u.id = r.user_id
                          WHERE r.workspace_id = ? AND u.status = 'active' ORDER BY u.name LIMIT 500");
    $st->bind_param('s', $doc['workspace_id']);
    $st->execute();
    $out = [];
    $left = 0;
    foreach ($st->get_result()->fetch_all() as [$id]) {
        $id = (int) $id;
        if ($id === $u['id']) continue;
        [$who, $why] = dms_review_check_reviewer($u, $doc, $folder, $id);
        if (!$who) { $left++; continue; }
        $out[] = ['id' => $who['id'], 'name' => $who['name'], 'employee_id' => $who['employee_id'], 'department' => $who['department'],
                  'role' => dms_ws_role($who, $doc['workspace_id'])];
    }
    return [$out, $left];
}

function dms_review_fetch(string $id, bool $forUpdate = false): ?array
{
    global $conn;
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_reviews WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

function dms_review_steps(string $reviewId, bool $forUpdate = false): array
{
    global $conn;
    $st = $conn->prepare('SELECT * FROM dms_review_steps WHERE review_id = ? ORDER BY seq' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->bind_param('s', $reviewId);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** Content hash of the document's current version. */
function dms_review_current_sha(?string $versionId): ?string
{
    global $conn;
    if (!$versionId) return null;
    $st = $conn->prepare('SELECT sha256 FROM dms_versions WHERE id = ?');
    $st->bind_param('s', $versionId);
    $st->execute();
    return $st->get_result()->fetch_row()[0] ?? null;
}

/** An open review whose document has since been given different content. */
function dms_review_stale(array $r, array $doc): bool
{
    return $r['status'] === 'in_review' && dms_review_current_sha($doc['current_version_id'] ?? null) !== $r['sha256'];
}

/* ── seal ───────────────────────────────────────────────────────────── */

function dms_review_seal_key(): string
{
    static $k = null;
    return $k ??= hash_hmac('sha256', 'sjvn-dms-review-seal-v1', dms_kek(), true);
}

/** Canonical text of everything the approval record shows (fixed field order, DB values as stored). */
function dms_review_canon(array $r, array $steps): string
{
    $f = static fn(array $row, array $keys): array => array_map(static fn($k) => $row[$k] === null ? null : (string) $row[$k], array_combine($keys, $keys));
    $doc = ['id', 'document_id', 'workspace_id', 'version_id', 'version_no', 'sha256', 'mode', 'status', 'note', 'due_on',
            'initiator_id', 'initiator_name', 'initiator_emp', 'created_at', 'closed_at', 'closed_by', 'closed_note'];
    $stepKeys = ['seq', 'reviewer_id', 'reviewer_name', 'reviewer_emp', 'state', 'remark', 'acted_at', 'reassigned_note'];
    return json_encode(['review' => $f($r, $doc), 'steps' => array_map(static fn($s) => $f($s, $stepKeys), $steps)],
                       JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** "<key id>:<hex>" with the signing key (6.19); $keyId '' gives the bare hex k1 seals made before key ids. */
function dms_review_seal(array $r, array $steps, ?string $keyId = null): string
{
    require_once __DIR__ . '/keys.php';
    $keyId ??= dms_sign_key_id();
    $msg = 'review|' . dms_review_canon($r, $steps);
    if ($keyId === '') return hash_hmac('sha256', $msg, dms_review_seal_key());
    return $keyId . ':' . hash_hmac('sha256', $msg, dms_sign_key('sjvn-dms-review-seal-v2', $keyId));
}

/** null: not closed yet (no seal); true: the stored record matches its seal; false: it was changed after sealing
    (or the key that sealed it is no longer in the key folder, so it cannot be shown to be unchanged). */
function dms_review_seal_ok(array $r, array $steps): ?bool
{
    if ($r['status'] === 'in_review' || $r['seal'] === null) return null;
    $seal = (string) $r['seal'];
    $kid = preg_match('/^(k[1-9][0-9]{0,3}):[0-9a-f]{64}$/', $seal, $m) ? $m[1] : '';
    try {
        return hash_equals($seal, dms_review_seal($r, $steps, $kid));
    } catch (RuntimeException $e) {
        return false;
    }
}

/* ── state changes (each runs in ONE transaction; callers audit and notify after commit) ─────────────── */

/** Closes an open review: open steps become "skipped", then the record is sealed. Call inside a transaction. */
function dms_review_close(string $reviewId, string $status, ?int $by, ?string $note): void
{
    global $conn;
    $now = dms_review_now();
    $st = $conn->prepare("UPDATE dms_review_steps SET state = 'skipped' WHERE review_id = ? AND state IN ('waiting','pending')");
    $st->bind_param('s', $reviewId);
    $st->execute();
    $st = $conn->prepare("UPDATE dms_reviews SET status = ?, closed_at = ?, closed_by = ?, closed_note = ? WHERE id = ? AND status = 'in_review'");
    $st->bind_param('ssiss', $status, $now, $by, $note, $reviewId);
    $st->execute();
    if ($st->affected_rows !== 1) throw new RuntimeException('review close lost a race');
    $r = dms_review_fetch($reviewId);
    $seal = dms_review_seal($r, dms_review_steps($reviewId));
    $st = $conn->prepare('UPDATE dms_reviews SET seal = ? WHERE id = ?');
    $st->bind_param('ss', $seal, $reviewId);
    $st->execute();
}

/** Runs $fn in a transaction; rolls back on any exception and rethrows it. */
function dms_review_tx(callable $fn): mixed
{
    global $conn;
    $conn->begin_transaction();
    try {
        $out = $fn();
        $conn->commit();
        return $out;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $x) {}
        throw $e;
    }
}

/**
 * Starts a review. $doc from dms_doc_for(). Returns ['review' => row, 'steps' => rows, 'outdated' => id of an
 * open review that was closed because the file changed, or null].
 */
function dms_review_start(array $u, array $doc, array $reviewerIds, string $mode, ?string $due, string $note): array
{
    global $conn;
    if (($why = dms_review_start_block($u, $doc)) !== null) dms_review_refuse($why, 403);
    if (!in_array($mode, ['sequential', 'parallel'], true)) dms_review_refuse('Choose how the reviewers act: one after another, or all at once.', 422);

    $ids = [];
    foreach ($reviewerIds as $v) {
        if (!is_scalar($v) || !preg_match('/^\d{1,10}$/', (string) $v)) dms_review_refuse('The list of reviewers is not valid.', 422);
        $ids[] = (int) $v;
    }
    if (!$ids) dms_review_refuse('Choose at least one reviewer.', 422);
    if (count($ids) !== count(array_unique($ids))) dms_review_refuse('Each person can be a reviewer only once.', 422);
    if (count($ids) > DMS_REVIEW_MAX) dms_review_refuse('Choose at most ' . DMS_REVIEW_MAX . ' reviewers.', 422);

    if ($due !== null && $due !== '') {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $due, new DateTimeZone('Asia/Kolkata'));
        if (!$d || $d->format('Y-m-d') !== $due) dms_review_refuse('The due date is not a valid date.', 422);
        if ($due < dms_review_today()) dms_review_refuse('The due date cannot be in the past.', 422);
        if ($due > (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->modify('+1 year')->format('Y-m-d')) dms_review_refuse('The due date must be within a year.', 422);
    } else {
        $due = null;
    }
    $note = trim($note);
    if (mb_strlen($note) > 1000) dms_review_refuse('The message to reviewers can be at most 1,000 characters.', 422);

    $folder = dms_fetch_folder($doc['folder_id']);
    $people = [];
    foreach ($ids as $rid) {
        [$who, $why] = dms_review_check_reviewer($u, $doc, $folder, $rid);
        if (!$who) dms_review_refuse($why, 422);
        $people[] = $who;
    }

    return dms_review_tx(static function () use ($conn, $u, $doc, $people, $mode, $due, $note) {
        $st = $conn->prepare('SELECT current_version_id, deleted_at, status FROM dms_documents WHERE id = ? FOR UPDATE');
        $st->bind_param('s', $doc['id']);
        $st->execute();
        $live = $st->get_result()->fetch_assoc();
        if (!$live || $live['deleted_at'] !== null) dms_review_refuse('This file was deleted.', 404);
        if ($live['current_version_id'] !== $doc['current_version_id'] || $live['status'] !== 'available') {
            dms_review_refuse('The file changed while you were choosing reviewers. Open it again and send it for review.');
        }
        $outdated = null;
        $st = $conn->prepare("SELECT * FROM dms_reviews WHERE document_id = ? AND status = 'in_review' FOR UPDATE");
        $st->bind_param('s', $doc['id']);
        $st->execute();
        if ($open = $st->get_result()->fetch_assoc()) {
            if (!dms_review_stale($open, $live + $doc)) dms_review_refuse('This file is already in review. Withdraw that review first, or wait for it to finish.');
            dms_review_close($open['id'], 'outdated', $u['id'], 'A new version was uploaded after the review started.');
            $outdated = $open['id'];
        }
        $st = $conn->prepare('SELECT version_no, sha256 FROM dms_versions WHERE id = ?');
        $st->bind_param('s', $doc['current_version_id']);
        $st->execute();
        $ver = $st->get_result()->fetch_assoc();
        if (!$ver) dms_review_refuse('The file’s current version could not be read.', 409);

        $id = dms_uuid4();
        $now = dms_review_now();
        $noteOrNull = $note === '' ? null : $note;
        $vno = (int) $ver['version_no'];
        $st = $conn->prepare('INSERT INTO dms_reviews (id, document_id, workspace_id, version_id, version_no, sha256, mode, note, due_on,
                                                       initiator_id, initiator_name, initiator_emp, created_at)
                              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->bind_param('ssssissssisss', $id, $doc['id'], $doc['workspace_id'], $doc['current_version_id'], $vno, $ver['sha256'],
                        $mode, $noteOrNull, $due, $u['id'], $u['name'], $u['employee_id'], $now);
        $st->execute();
        $ins = $conn->prepare('INSERT INTO dms_review_steps (review_id, seq, reviewer_id, reviewer_name, reviewer_emp, state, turn_at) VALUES (?,?,?,?,?,?,?)');
        foreach ($people as $i => $p) {
            $seq = $i + 1;
            $first = $mode === 'parallel' || $i === 0;
            $state = $first ? 'pending' : 'waiting';
            $turn = $first ? $now : null;
            $ins->bind_param('siissss', $id, $seq, $p['id'], $p['name'], $p['employee_id'], $state, $turn);
            $ins->execute();
        }
        return ['review' => dms_review_fetch($id), 'steps' => dms_review_steps($id), 'outdated' => $outdated];
    });
}

/**
 * Records $u's decision. Returns ['review' => row after, 'steps' => rows, 'next' => [user ids whose turn it now is],
 * 'outdated' => true when the file had changed: the review was closed as outdated and NO decision was recorded].
 */
function dms_review_decide(array $u, array $doc, string $reviewId, string $decision, string $remark): array
{
    global $conn;
    if (!isset(DMS_REVIEW_DECISIONS[$decision])) dms_review_refuse('Choose approve, return for changes, or reject.', 422);
    $remark = trim($remark);
    if (mb_strlen($remark) > 1000) dms_review_refuse('The remark can be at most 1,000 characters.', 422);
    if ($decision !== 'approve' && mb_strlen($remark) < 10) {
        dms_review_refuse($decision === 'reject' ? 'Say why you reject it: at least 10 characters.' : 'Say what needs to change: at least 10 characters.', 422);
    }
    $ws = dms_workspace($doc['workspace_id']);
    if (dms_ws_read_only($ws)) dms_review_refuse('This workspace is read-only (archived or project closed).');
    // access is checked again now: a reviewer who has lost access to the file cannot decide on it
    if (!dms_review_can_read($u, $doc, $doc['folder'])) dms_review_refuse('You can no longer open this file, so you cannot decide on it. Ask the sender to give your step to someone else.', 403);

    return dms_review_tx(static function () use ($conn, $u, $doc, $reviewId, $decision, $remark) {
        $r = dms_review_fetch($reviewId, true);
        if (!$r || $r['document_id'] !== $doc['id']) dms_review_refuse('That review was not found.', 404);
        $st = $conn->prepare('SELECT * FROM dms_review_steps WHERE review_id = ? AND reviewer_id = ? FOR UPDATE');
        $st->bind_param('si', $reviewId, $u['id']);
        $st->execute();
        $step = $st->get_result()->fetch_assoc();
        if (!$step) dms_review_refuse('You are not a reviewer on this review.', 403);
        if ($r['status'] !== 'in_review') dms_review_refuse('This review is already closed (' . strtolower(DMS_REVIEW_LABEL[$r['status']]) . ').');
        if ($step['state'] === 'waiting') {
            $st = $conn->prepare("SELECT reviewer_name FROM dms_review_steps WHERE review_id = ? AND state = 'pending' ORDER BY seq LIMIT 1");
            $st->bind_param('s', $reviewId);
            $st->execute();
            $who = $st->get_result()->fetch_row()[0] ?? 'an earlier reviewer';
            dms_review_refuse("It is not your turn yet: $who decides first.");
        }
        if ($step['state'] !== 'pending') dms_review_refuse('You have already decided on this review.');

        $st = $conn->prepare('SELECT current_version_id FROM dms_documents WHERE id = ? FOR UPDATE');
        $st->bind_param('s', $doc['id']);
        $st->execute();
        $cur = $st->get_result()->fetch_row()[0] ?? null;
        if (dms_review_current_sha($cur) !== $r['sha256']) {
            dms_review_close($reviewId, 'outdated', null, 'A new version was uploaded after the review started.');
            return ['review' => dms_review_fetch($reviewId), 'steps' => dms_review_steps($reviewId), 'next' => [], 'outdated' => true];
        }

        $now = dms_review_now();
        $state = DMS_REVIEW_DECISIONS[$decision];
        $rem = $remark === '' ? null : $remark;
        $st = $conn->prepare('UPDATE dms_review_steps SET state = ?, remark = ?, acted_at = ? WHERE id = ?');
        $st->bind_param('sssi', $state, $rem, $now, $step['id']);
        $st->execute();

        $next = [];
        if ($decision === 'approve') {
            if ($r['mode'] === 'sequential') {
                $st = $conn->prepare("SELECT id, reviewer_id FROM dms_review_steps WHERE review_id = ? AND state = 'waiting' ORDER BY seq LIMIT 1");
                $st->bind_param('s', $reviewId);
                $st->execute();
                if ($n = $st->get_result()->fetch_assoc()) {
                    $st = $conn->prepare("UPDATE dms_review_steps SET state = 'pending', turn_at = ? WHERE id = ?");
                    $st->bind_param('si', $now, $n['id']);
                    $st->execute();
                    if ($n['reviewer_id'] !== null) $next[] = (int) $n['reviewer_id'];
                }
            }
            $st = $conn->prepare("SELECT COUNT(*) FROM dms_review_steps WHERE review_id = ? AND state IN ('waiting','pending')");
            $st->bind_param('s', $reviewId);
            $st->execute();
            if ((int) $st->get_result()->fetch_row()[0] === 0) dms_review_close($reviewId, 'approved', $u['id'], null);
        } else {
            dms_review_close($reviewId, $state, $u['id'], null);
        }
        return ['review' => dms_review_fetch($reviewId), 'steps' => dms_review_steps($reviewId), 'next' => $next, 'outdated' => false];
    });
}

/** May $u withdraw or reassign on this review? The sender, or the workspace's Dept Admin. */
function dms_review_can_manage(array $u, array $r): bool
{
    return ($r['initiator_id'] !== null && (int) $r['initiator_id'] === $u['id']) || dms_ws_role($u, $r['workspace_id']) === 'dept_admin';
}

/** Withdraws an open review. Returns ['review', 'steps', 'notify' => reviewers who were waiting to act]. */
function dms_review_withdraw(array $u, array $doc, string $reviewId, string $reason): array
{
    global $conn;
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) dms_review_refuse('Say why the review is withdrawn: at least 5 characters.', 422);
    if (mb_strlen($reason) > 1000) dms_review_refuse('The reason can be at most 1,000 characters.', 422);
    return dms_review_tx(static function () use ($conn, $u, $doc, $reviewId, $reason) {
        $r = dms_review_fetch($reviewId, true);
        if (!$r || $r['document_id'] !== $doc['id']) dms_review_refuse('That review was not found.', 404);
        if (!dms_review_can_manage($u, $r)) dms_review_refuse('Only the person who sent it for review, or the Dept Admin, can withdraw it.', 403);
        if ($r['status'] !== 'in_review') dms_review_refuse('This review is already closed.');
        $notify = [];
        foreach (dms_review_steps($reviewId, true) as $s) {
            // only those whose turn it was were ever told about the review
            if ($s['state'] === 'pending' && $s['reviewer_id'] !== null) $notify[] = (int) $s['reviewer_id'];
        }
        dms_review_close($reviewId, 'withdrawn', $u['id'], $reason);
        return ['review' => dms_review_fetch($reviewId), 'steps' => dms_review_steps($reviewId), 'notify' => $notify];
    });
}

/** Gives one open step (waiting or pending) to another reviewer. Returns ['review', 'steps', 'step', 'old' => user id or null]. */
function dms_review_reassign(array $u, array $doc, string $reviewId, int $stepId, int $newId, string $reason): array
{
    global $conn;
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) dms_review_refuse('Say why the step is given to someone else: at least 5 characters.', 422);
    if (mb_strlen($reason) > 200) dms_review_refuse('The reason can be at most 200 characters.', 422);
    if (dms_ws_read_only(dms_workspace($doc['workspace_id']))) dms_review_refuse('This workspace is read-only (archived or project closed).');
    // the new reviewer must pass every rule a reviewer chosen by the sender passes
    $r0 = dms_review_fetch($reviewId);
    if (!$r0 || $r0['document_id'] !== $doc['id']) dms_review_refuse('That review was not found.', 404);
    $sender = $r0['initiator_id'] !== null ? dms_review_user((int) $r0['initiator_id']) : null;
    $base = $sender ?? $u;
    [$who, $why] = dms_review_check_reviewer($base, $doc, $doc['folder'], $newId);
    if (!$who) dms_review_refuse($why, 422);
    if ($newId === $u['id']) dms_review_refuse('You cannot give a review step to yourself.', 422);

    return dms_review_tx(static function () use ($conn, $u, $doc, $reviewId, $stepId, $who, $reason) {
        $r = dms_review_fetch($reviewId, true);
        if (!$r) dms_review_refuse('That review was not found.', 404);
        if (!dms_review_can_manage($u, $r)) dms_review_refuse('Only the person who sent it for review, or the Dept Admin, can change the reviewers.', 403);
        if ($r['status'] !== 'in_review') dms_review_refuse('This review is already closed.');
        $steps = dms_review_steps($reviewId, true);
        $step = null;
        foreach ($steps as $s) {
            if ((int) $s['id'] === $stepId) $step = $s;
            if ($s['reviewer_id'] !== null && (int) $s['reviewer_id'] === $who['id']) dms_review_refuse($who['name'] . ' is already a reviewer on this review.', 422);
        }
        if (!$step) dms_review_refuse('That step was not found.', 404);
        if (!in_array($step['state'], ['waiting', 'pending'], true)) dms_review_refuse('That reviewer has already decided, so the step cannot be given to someone else.');
        $note = mb_substr('Reassigned from ' . $step['reviewer_name'] . ' by ' . $u['name'] . ': ' . $reason, 0, 400);
        $turn = $step['state'] === 'pending' ? dms_review_now() : null;
        $st = $conn->prepare('UPDATE dms_review_steps SET reviewer_id = ?, reviewer_name = ?, reviewer_emp = ?, reassigned_note = ?, turn_at = COALESCE(?, turn_at) WHERE id = ?');
        $st->bind_param('issssi', $who['id'], $who['name'], $who['employee_id'], $note, $turn, $stepId);
        $st->execute();
        return ['review' => dms_review_fetch($reviewId), 'steps' => dms_review_steps($reviewId), 'step' => $step + ['new_id' => $who['id'], 'new_name' => $who['name']],
                'old' => $step['reviewer_id'] !== null ? (int) $step['reviewer_id'] : null];
    });
}

/* ── shapes for the API and the record page ──────────────────────────── */

/** What the browser gets for one review, from $u's point of view. */
function dms_review_public(array $u, array $r, array $steps, array $doc, bool $canHash): array
{
    $stale = dms_review_stale($r, $doc);
    $mine = null;
    $pending = [];
    foreach ($steps as $s) {
        if ($s['reviewer_id'] !== null && (int) $s['reviewer_id'] === $u['id']) $mine = $s;
        if ($s['state'] === 'pending') $pending[] = $s['reviewer_name'];
    }
    $open = $r['status'] === 'in_review';
    $approvedN = count(array_filter($steps, static fn($s) => $s['state'] === 'approved'));
    return [
        'id' => $r['id'], 'status' => $r['status'], 'label' => DMS_REVIEW_LABEL[$r['status']] ?? $r['status'],
        'stale' => $stale, 'mode' => $r['mode'], 'version_no' => (int) $r['version_no'],
        'sha256' => $canHash ? $r['sha256'] : null,
        'note' => $r['note'], 'due_on' => $r['due_on'], 'overdue' => $open && $r['due_on'] !== null && $r['due_on'] < dms_review_today(),
        'initiator' => ['id' => $r['initiator_id'] === null ? null : (int) $r['initiator_id'], 'name' => $r['initiator_name'], 'employee_id' => $r['initiator_emp']],
        'created_at' => dms_review_iso($r['created_at']), 'closed_at' => dms_review_iso($r['closed_at']), 'closed_note' => $r['closed_note'],
        'progress' => ['approved' => $approvedN, 'total' => count($steps)], 'waiting_on' => $pending,
        'steps' => array_map(static fn($s) => [
            'id' => (int) $s['id'], 'seq' => (int) $s['seq'], 'name' => $s['reviewer_name'], 'employee_id' => $s['reviewer_emp'],
            'state' => $s['state'], 'remark' => $s['remark'], 'acted_at' => dms_review_iso($s['acted_at']),
            'turn_at' => dms_review_iso($s['turn_at']), 'reassigned' => $s['reassigned_note'],
            'is_me' => $s['reviewer_id'] !== null && (int) $s['reviewer_id'] === $u['id'],
        ], $steps),
        'me' => [
            'step_state' => $mine['state'] ?? null,
            'can_decide' => $open && !$stale && $mine !== null && $mine['state'] === 'pending',
            'can_manage' => $open && dms_review_can_manage($u, $r),
        ],
        'sealed' => dms_review_seal_ok($r, $steps),
    ];
}

/** Workspace label "PROJ · Department" for lists. */
function dms_review_ws_label(string $wsId): string
{
    $w = dms_workspace($wsId);
    return $w ? $w['project_code'] . ' · ' . $w['department'] : '';
}

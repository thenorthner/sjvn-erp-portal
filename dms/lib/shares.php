<?php
/* Sharing one file with a named SJVN employee outside its department (sql/020_dms_shares.sql, docs/dms-design.md 6.10).

   Decision D5 (no cross-workspace sharing through roles or ACLs) still stands: SHARE is never granted, and nothing
   here widens a folder. A share is a separate, narrow grant on ONE document:
     - only the Dept Admin of the file's workspace creates or ends it, with a reason and an end date (1 to 90 days);
     - only to an active employee who is not a member of that workspace, not an IT Super Admin, not the Dept Admin
       themself, and not linked to the Dept Admin's account (dms_accounts_linked, as for role grants);
     - it gives VIEW and PREVIEW, plus DOWNLOAD only if chosen and the file is not Confidential;
     - Restricted files are never shared, and a share stops working the moment a file becomes Restricted;
     - the file's normal rules still apply on top (scanning, quarantine, recycle bin, rate limits, audit);
     - the person it was shared with can also end it ("Remove from my list");
     - it ends when the person's role in that department is taken away (dms_shares_end_for), whenever it was made.
   dms_doc_perms() (authz.php) asks dms_share_bits() only when the person has no rights through the workspace. */

const DMS_SHARE_MAX_DAYS = 90;
const DMS_SHARE_MAX_ACTIVE = 25;   // active shares on one file

function dms_shares_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) {
        $r = $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_shares'");
        $ok = (int) $r->fetch_row()[0] === 1;
    }
    return $ok;
}

/** The active share of $docId with $u, or null. Cached per request. */
function dms_share_active(array $u, string $docId): ?array
{
    global $conn;
    static $cache = [];
    if (!empty($u['is_super']) || !dms_shares_available()) return null;
    $key = $u['id'] . '|' . $docId;
    if (!array_key_exists($key, $cache)) {
        $st = $conn->prepare('SELECT s.*, x.name AS by_name FROM dms_shares s LEFT JOIN users x ON x.id = s.shared_by
                              WHERE s.document_id = ? AND s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)
                              ORDER BY s.id DESC LIMIT 1');
        $st->bind_param('si', $docId, $u['id']);
        $st->execute();
        $cache[$key] = $st->get_result()->fetch_assoc() ?: null;
    }
    return $cache[$key];
}

/** What a share gives $u on $doc (0 if none). Called by dms_doc_perms() for people with no workspace rights. */
function dms_share_bits(array $u, array $doc): int
{
    if ($doc['classification'] === 'restricted') return 0;
    $s = dms_share_active($u, $doc['id']);
    if (!$s) return 0;
    $bits = DMS_P_VIEW | DMS_P_PREVIEW;
    if ((int) $s['can_download'] === 1 && $doc['classification'] !== 'confidential') $bits |= DMS_P_DOWNLOAD;
    return $bits;
}

function dms_share_iso(?string $t): ?string
{
    return $t === null ? null : (new DateTimeImmutable($t, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

/** Why $u may not share $d, or null. */
function dms_share_block(array $u, array $d): ?string
{
    if (dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') return 'Only the Dept Admin can share a file outside the department.';
    $ws = dms_workspace($d['workspace_id']);
    if (!$ws || dms_ws_read_only($ws)) return 'This workspace is read-only (archived or project closed), so its files cannot be shared.';
    if ($d['classification'] === 'restricted') return 'Restricted files cannot be shared outside the department.';
    if ($d['status'] !== 'available') return 'The file can be shared once its virus scan is clean.';
    return null;
}

/** Shares of $d for its Dept Admin: active ones first, then the last 20 that ended. */
function dms_share_list(array $d): array
{
    global $conn;
    $st = $conn->prepare('SELECT s.*, r.name, r.employee_id, r.department, x.name AS by_name, y.name AS revoked_by_name,
                                 (s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)) AS active
                          FROM dms_shares s JOIN users r ON r.id = s.user_id LEFT JOIN users x ON x.id = s.shared_by LEFT JOIN users y ON y.id = s.revoked_by
                          WHERE s.document_id = ? ORDER BY active DESC, s.id DESC LIMIT 45');
    $st->bind_param('s', $d['id']);
    $st->execute();
    $out = [];
    $ended = 0;
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $s) {
        if (!$s['active'] && ++$ended > 20) continue;
        $out[] = ['id' => (int) $s['id'], 'name' => $s['name'], 'employee_id' => $s['employee_id'], 'department' => $s['department'],
                  'can_download' => (int) $s['can_download'] === 1, 'reason' => $s['reason'], 'by' => $s['by_name'],
                  'created_at' => dms_share_iso($s['created_at']), 'expires_at' => dms_share_iso($s['expires_at']),
                  'active' => (bool) $s['active'],
                  'revoked' => $s['revoked_at'] ? ['at' => dms_share_iso($s['revoked_at']), 'by' => $s['revoked_by_name']] : null];
    }
    return $out;
}

/** Shares $d with the person named by employee ID or email. Returns [share id, null] or [null, [message, status]]. */
function dms_share_add(array $u, array $d, string $who, int $days, bool $download, string $reason): array
{
    global $conn;
    if ($why = dms_share_block($u, $d)) {
        dms_audit('share', 'document', $d['id'], $d['workspace_id'], 'denied', $why);
        return [null, [$why, str_starts_with($why, 'Only') ? 403 : 409]];
    }
    $who = trim($who);
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    if ($days < 1 || $days > DMS_SHARE_MAX_DAYS) return [null, ['Choose how long, from 1 to ' . DMS_SHARE_MAX_DAYS . ' days.', 422]];
    if (mb_strlen($reason) < 5) return [null, ['Say why the file is shared (at least 5 characters).', 422]];
    if (mb_strlen($reason) > 300) return [null, ['The reason can be at most 300 characters.', 422]];
    if ($who === '') return [null, ['Enter the employee ID or email of the person.', 422]];
    $st = $conn->prepare("SELECT id FROM users WHERE status = 'active' AND (employee_id = ? OR email = ?) LIMIT 2");
    $st->bind_param('ss', $who, $who);
    $st->execute();
    $ids = array_map(static fn($r) => (int) $r[0], $st->get_result()->fetch_all());
    if (count($ids) !== 1) return [null, ['No active employee has that employee ID or email.', 404]];
    $r = dms_review_user($ids[0]);
    if (!$r) return [null, ['No active employee has that employee ID or email.', 404]];
    if ($r['id'] === $u['id']) return [null, ['You cannot share a file with yourself.', 422]];
    if ($r['is_super']) return [null, ["{$r['name']} is an IT Super Admin: Super Admins do not get document content.", 422]];
    if (dms_ws_role($r, $d['workspace_id']) !== null) return [null, ["{$r['name']} is already a member of this department's workspace. Use folder permissions for members.", 409]];
    if (dms_accounts_linked($u['id'], $r['id'], false) !== null) {
        dms_audit('share', 'document', $d['id'], $d['workspace_id'], 'denied', "lineage: user {$r['id']}");
        return [null, ["{$r['name']}’s account was created or promoted by yours, or created or promoted yours, so you cannot share files with it.", 403]];
    }
    $dl = $download && $d['classification'] !== 'confidential' ? 1 : 0;
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('SELECT user_id FROM dms_shares WHERE document_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6) FOR UPDATE');
        $st->bind_param('s', $d['id']);
        $st->execute();
        $act = array_map(static fn($x) => (int) $x[0], $st->get_result()->fetch_all());
        if (in_array($r['id'], $act, true)) { $conn->rollback(); return [null, ["The file is already shared with {$r['name']}. End that share first to change it.", 409]]; }
        if (count($act) >= DMS_SHARE_MAX_ACTIVE) { $conn->rollback(); return [null, ['A file can be shared with at most ' . DMS_SHARE_MAX_ACTIVE . ' people at a time.', 409]]; }
        $st = $conn->prepare('INSERT INTO dms_shares (document_id, user_id, can_download, reason, shared_by, created_at, expires_at)
                              VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL ? DAY)');
        $st->bind_param('siisii', $d['id'], $r['id'], $dl, $reason, $u['id'], $days);
        $st->execute();
        $id = (int) $conn->insert_id;
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    $until = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->modify("+$days days")->format('d.m.Y');
    dms_notify_doc($r['id'], 'share', "{$u['name']} shared \"{$d['name']}\" with you until $until" . ($dl ? ' (you can download it)' : ' (view only)') . ": $reason", $d['id']);
    $owner = $d['owner_id'] === null ? 0 : (int) $d['owner_id'];
    if ($owner && $owner !== $u['id']) dms_notify_doc($owner, 'share', "{$u['name']} shared your file \"{$d['name']}\" with {$r['name']} ({$r['employee_id']}) until $until: $reason", $d['id']);
    dms_audit('share', 'document', $d['id'], $d['workspace_id'], 'success',
              "share $id with {$r['name']} ({$r['employee_id']}), $days days, " . ($dl ? 'view and download' : 'view only') . ": $reason");
    return [$id, null];
}

/** Ends share $shareId of $d: by the Dept Admin, or by the person it was shared with. Returns null or [message, status]. */
function dms_share_revoke(array $u, array $d, int $shareId): ?array
{
    global $conn;
    $st = $conn->prepare('SELECT s.*, r.name FROM dms_shares s JOIN users r ON r.id = s.user_id
                          WHERE s.id = ? AND s.document_id = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)');
    $st->bind_param('is', $shareId, $d['id']);
    $st->execute();
    $s = $st->get_result()->fetch_assoc();
    $isDA = dms_ws_role($u, $d['workspace_id']) === 'dept_admin';
    $mine = $s && (int) $s['user_id'] === $u['id'];
    if (!$s || (!$isDA && !$mine)) return ['That share was not found, or it has already ended.', 404];
    $st = $conn->prepare('UPDATE dms_shares SET revoked_at = UTC_TIMESTAMP(6), revoked_by = ? WHERE id = ? AND revoked_at IS NULL');
    $st->bind_param('ii', $u['id'], $shareId);
    $st->execute();
    if (!$mine) dms_notify_doc((int) $s['user_id'], 'share', "{$u['name']} ended your access to \"{$d['name']}\".", $d['id']);
    dms_audit('unshare', 'document', $d['id'], $d['workspace_id'], 'success', "share $shareId with {$s['name']}" . ($mine ? ' (removed by that person)' : ''));
    return null;
}

/**
 * Ends every running share of a person on files of one department ($wsId), or everywhere ($wsId null), when their access
 * there is taken away: a share made before they joined must not outlive the removal. Runs inside the caller's
 * transaction; the caller passes the result to dms_shares_ended_audit() after its commit, because an audit row must
 * never wait in an open transaction (the hash chain). @return array[] the shares ended: id, document_id, workspace_id
 */
function dms_shares_end_for(int $userId, ?string $wsId, ?int $by): array
{
    global $conn;
    if (!dms_shares_available()) return [];
    $st = $conn->prepare('SELECT s.id, s.document_id, d.workspace_id FROM dms_shares s JOIN dms_documents d ON d.id = s.document_id
                          WHERE s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)' . ($wsId !== null ? ' AND d.workspace_id = ?' : ''));
    if ($wsId !== null) $st->bind_param('is', $userId, $wsId); else $st->bind_param('i', $userId);
    $st->execute();
    $open = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $ended = [];
    $up = $conn->prepare('UPDATE dms_shares SET revoked_at = UTC_TIMESTAMP(6), revoked_by = ? WHERE id = ? AND revoked_at IS NULL');
    foreach ($open as $s) {
        $id = (int) $s['id'];
        $up->bind_param('ii', $by, $id);
        $up->execute();
        if ($up->affected_rows === 1) $ended[] = $s;
    }
    return $ended;
}

/** How many running shares dms_shares_end_for() would end. */
function dms_shares_open_count(int $userId, ?string $wsId): int
{
    global $conn;
    if (!dms_shares_available()) return 0;
    $st = $conn->prepare('SELECT COUNT(*) FROM dms_shares s JOIN dms_documents d ON d.id = s.document_id
                          WHERE s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6) AND (? IS NULL OR d.workspace_id = ?)');
    $st->bind_param('iss', $userId, $wsId, $wsId);
    $st->execute();
    return (int) $st->get_result()->fetch_row()[0];
}

/** One audit row per share ended by dms_shares_end_for(), on the document it opened. */
function dms_shares_ended_audit(array $ended, int $userId, string $why, ?int $actor = null): void
{
    foreach ($ended as $s) dms_audit('unshare', 'document', $s['document_id'], $s['workspace_id'], 'success', "share {$s['id']} with user $userId ended: $why", $actor);
}

/** Files shared with $u that are still open to them, soonest ending first. */
function dms_shared_with_me(array $u): array
{
    global $conn;
    if (!empty($u['is_super'])) return [];
    $st = $conn->prepare('SELECT s.id AS share_id, s.document_id, s.expires_at, s.reason, x.name AS by_name
                          FROM dms_shares s LEFT JOIN users x ON x.id = s.shared_by
                          WHERE s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6) ORDER BY s.expires_at LIMIT 200');
    $st->bind_param('i', $u['id']);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $s) {
        $d = dms_fetch_doc($s['document_id']);
        if (!$d || $d['deleted_at'] !== null) continue;
        $f = dms_fetch_folder($d['folder_id']);
        if (!$f || dms_folder_in_bin($f)) continue;
        $bits = dms_doc_perms($u, $d, $f);
        if (!($bits & DMS_P_VIEW)) continue;
        $ws = dms_workspace($d['workspace_id']);
        $out[] = ['id' => $d['id'], 'name' => $d['name'], 'title' => $d['title'], 'classification' => $d['classification'],
                  'workspace' => $ws ? $ws['project_code'] . ' / ' . $ws['department'] : '', 'by' => $s['by_name'], 'reason' => $s['reason'],
                  'expires_at' => dms_share_iso($s['expires_at']), 'share_id' => (int) $s['share_id'], 'perms' => dms_perm_names($bits)];
    }
    return $out;
}

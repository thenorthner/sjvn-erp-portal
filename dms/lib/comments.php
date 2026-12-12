<?php
/* Comments on documents, with @mentions (sql/018_dms_comments.sql, docs/dms-design.md 6.8).

   Who: a comment is about the file's content, so only people who can open the content (preview, download, or
   the watermarked page viewer for Restricted files: dms_review_can_read) see and write comments. Someone who sees
   only a file's details sees no comments. The same rule picks who can be mentioned: members of the workspace who
   can open this file. A mention of anyone else is dropped without saying who, so a comment never tells its writer
   who else exists or what they may open.

   A mention is a notification ("mention") that opens the file; the file's owner gets one ("comment") for other
   comments. Writing is refused in a read-only workspace. The writer or the Dept Admin can remove a comment: the
   row stays (who removed it, when) and the text is no longer shown. Every comment and removal is audited. */

require_once __DIR__ . '/review.php';   // who can read a file (dms_review_can_read) and another person's account (dms_review_user)

const DMS_COMMENT_MAX = 2000;   // characters
const DMS_MENTION_MAX = 10;

function dms_comments_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) {
        $r = $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_comments'");
        $ok = (int) $r->fetch_row()[0] === 1;
    }
    return $ok;
}

/** May $u read (and so write) the comments of $d (a row from dms_doc_for)? */
function dms_comment_can_read(array $u, array $d): bool
{
    return dms_review_can_read($u, $d, dms_fetch_folder($d['folder_id']));
}

/** Workspace members other than $u who can open this file: who may be mentioned. [id => ['id','name','employee_id']] */
function dms_comment_people(array $u, array $d): array
{
    global $conn;
    $folder = dms_fetch_folder($d['folder_id']);
    $st = $conn->prepare("SELECT DISTINCT u.id FROM dms_role_assignments r JOIN users u ON u.id = r.user_id
                          WHERE r.workspace_id = ? AND u.status = 'active' LIMIT 500");
    $st->bind_param('s', $d['workspace_id']);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all() as [$id]) {
        $id = (int) $id;
        if ($id === $u['id']) continue;
        $who = dms_review_user($id);
        if (!$who || $who['is_super'] || !dms_review_can_read($who, $d, $folder)) continue;
        $out[$id] = ['id' => $id, 'name' => $who['name'], 'employee_id' => $who['employee_id']];
    }
    uasort($out, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $out;
}

/** A notification that opens a file (dms_notify cannot carry the document). */
function dms_notify_doc(int $userId, string $kind, string $msg, string $docId): void
{
    global $conn;
    $msg = mb_substr($msg, 0, 500);
    $st = $conn->prepare('INSERT INTO dms_notifications (user_id, kind, message, document_id) VALUES (?, ?, ?, ?)');
    $st->bind_param('isss', $userId, $kind, $msg, $docId);
    $st->execute();
}

/** The comment text as stored: control characters (other than new lines and tabs) removed, line ends made \n, trimmed. */
function dms_comment_clean(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $s) ?? '';
    return trim(preg_replace("/\n{3,}/", "\n\n", $s) ?? '');
}

/** All comments of the file, oldest first, as the API returns them. */
function dms_comment_list(array $u, array $d): array
{
    global $conn;
    $isDA = dms_ws_role($u, $d['workspace_id']) === 'dept_admin';
    $st = $conn->prepare('SELECT c.id, c.user_id, c.version_no, c.body, c.created_at, c.deleted_at, a.name AS author, x.name AS deleted_by_name
                          FROM dms_comments c JOIN users a ON a.id = c.user_id LEFT JOIN users x ON x.id = c.deleted_by
                          WHERE c.document_id = ? ORDER BY c.id LIMIT 500');
    $st->bind_param('s', $d['id']);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $mentions = [];
    if ($rows) {
        $ids = implode(',', array_map(static fn($r) => (int) $r['id'], $rows));
        foreach ($conn->query("SELECT m.comment_id, u.id, u.name FROM dms_comment_mentions m JOIN users u ON u.id = m.user_id WHERE m.comment_id IN ($ids)")->fetch_all() as [$cid, $uid, $name]) {
            $mentions[(int) $cid][] = ['id' => (int) $uid, 'name' => $name];
        }
    }
    $iso = static fn(?string $t) => $t === null ? null : (new DateTimeImmutable($t, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    return array_map(static function ($r) use ($u, $isDA, $mentions, $iso) {
        $gone = $r['deleted_at'] !== null;
        $mine = (int) $r['user_id'] === $u['id'];
        return [
            'id' => (int) $r['id'], 'author' => $r['author'], 'mine' => $mine, 'version_no' => $r['version_no'] === null ? null : (int) $r['version_no'],
            'created_at' => $iso($r['created_at']),
            'body' => $gone ? null : $r['body'],
            'mentions' => $gone ? [] : ($mentions[(int) $r['id']] ?? []),
            'deleted' => $gone ? ['at' => $iso($r['deleted_at']), 'by' => $r['deleted_by_name']] : null,
            'can_delete' => !$gone && ($mine || $isDA),
        ];
    }, $rows);
}

/**
 * Adds a comment. $mentionIds: people the writer picked; each is kept only if they can be mentioned here and the
 * text still has "@Their Name". Returns ['comment' => id, 'notified' => n, 'dropped' => n] or ['error' => msg].
 */
function dms_comment_add(array $u, array $d, string $body, array $mentionIds): array
{
    global $conn;
    $ws = dms_workspace($d['workspace_id']);
    if (!$ws || dms_ws_read_only($ws)) return ['error' => 'This workspace is read-only (archived or project closed), so no comments can be added.'];
    $body = dms_comment_clean($body);
    if ($body === '') return ['error' => 'Write a comment first.'];
    if (mb_strlen($body) > DMS_COMMENT_MAX) return ['error' => 'A comment can be at most ' . DMS_COMMENT_MAX . ' characters.'];
    $ids = [];
    foreach ($mentionIds as $m) {
        if (is_int($m) || (is_string($m) && ctype_digit($m))) $ids[(int) $m] = true;
    }
    if (count($ids) > DMS_MENTION_MAX) return ['error' => 'Mention at most ' . DMS_MENTION_MAX . ' people in one comment.'];

    $keep = [];
    $dropped = 0;
    if ($ids) {
        $people = dms_comment_people($u, $d);
        foreach (array_keys($ids) as $id) {
            if (isset($people[$id]) && mb_stripos($body, '@' . $people[$id]['name']) !== false) $keep[$id] = $people[$id];
            else $dropped++;
        }
    }
    $ver = null;
    if (!empty($d['current_version_id'])) {
        $st = $conn->prepare('SELECT version_no FROM dms_versions WHERE id = ?');
        $st->bind_param('s', $d['current_version_id']);
        $st->execute();
        $ver = $st->get_result()->fetch_row()[0] ?? null;
        $ver = $ver === null ? null : (int) $ver;
    }
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('INSERT INTO dms_comments (document_id, user_id, version_no, body, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6))');
        $st->bind_param('siis', $d['id'], $u['id'], $ver, $body);
        $st->execute();
        $cid = (int) $conn->insert_id;
        if ($keep) {
            $st = $conn->prepare('INSERT INTO dms_comment_mentions (comment_id, user_id) VALUES (?, ?)');
            foreach (array_keys($keep) as $mid) { $st->bind_param('ii', $cid, $mid); $st->execute(); }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    $snip = mb_strlen($body) > 120 ? mb_substr($body, 0, 117) . '…' : $body;
    $snip = preg_replace('/\s+/u', ' ', $snip);
    foreach ($keep as $id => $p) {
        dms_notify_doc($id, 'mention', "{$u['name']} mentioned you on \"{$d['name']}\": $snip", $d['id']);
    }
    $owner = $d['owner_id'] === null ? 0 : (int) $d['owner_id'];
    if ($owner && $owner !== $u['id'] && !isset($keep[$owner])) {
        $o = dms_review_user($owner);
        if ($o && dms_comment_can_read($o, $d)) dms_notify_doc($owner, 'comment', "{$u['name']} commented on your file \"{$d['name']}\": $snip", $d['id']);
    }
    dms_audit('comment', 'document', $d['id'], $d['workspace_id'], 'success', "comment $cid" . ($keep ? ', mentioned ' . implode(', ', array_column($keep, 'name')) : ''));
    return ['comment' => $cid, 'notified' => count($keep), 'dropped' => $dropped];
}

/** Removes a comment (writer or Dept Admin). Returns null, or why not. */
function dms_comment_delete(array $u, array $d, int $cid): ?string
{
    global $conn;
    $st = $conn->prepare('SELECT user_id, deleted_at FROM dms_comments WHERE id = ? AND document_id = ?');
    $st->bind_param('is', $cid, $d['id']);
    $st->execute();
    $c = $st->get_result()->fetch_assoc();
    if (!$c || $c['deleted_at'] !== null) return 'That comment was not found, or it was already removed.';
    $isDA = dms_ws_role($u, $d['workspace_id']) === 'dept_admin';
    if ((int) $c['user_id'] !== $u['id'] && !$isDA) {
        dms_audit('comment_delete', 'document', $d['id'], $d['workspace_id'], 'denied', "comment $cid");
        return 'Only the person who wrote a comment, or the Dept Admin, can remove it.';
    }
    $st = $conn->prepare('UPDATE dms_comments SET deleted_at = UTC_TIMESTAMP(6), deleted_by = ? WHERE id = ? AND deleted_at IS NULL');
    $st->bind_param('ii', $u['id'], $cid);
    $st->execute();
    dms_audit('comment_delete', 'document', $d['id'], $d['workspace_id'], 'success', "comment $cid" . ((int) $c['user_id'] !== $u['id'] ? ' (by the Dept Admin)' : ''));
    return null;
}

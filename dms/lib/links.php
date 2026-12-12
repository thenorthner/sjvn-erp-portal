<?php
/* Related documents (sql/019_dms_links.sql, docs/dms-design.md 6.9).

   A link goes from one file to another and says what it means: related, replaces (supersedes), amends, is a reply
   to, is an attachment of. One link per pair of files, whichever way round.

   Who sees a link: someone who can see BOTH files. The other file is checked quietly (no "denied" audit rows, no
   alert) because the person did not ask for it; a link to a file they cannot see is simply left out, and is not
   counted, so a link never tells anyone that a file they cannot see exists. Files in the recycle bin are left out too.

   Who adds a link: someone who can edit the details of this file and can see the other one, in a workspace that is
   not read-only. Who removes one: someone who sees both files and can edit the details of either. Both are audited
   on both files. Links go with a file when it is purged. */

const DMS_LINK_KINDS = ['related', 'supersedes', 'amends', 'replies_to', 'attachment_of'];
const DMS_LINK_MAX = 50;   // links on one file

function dms_links_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) {
        $r = $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_doc_links'");
        $ok = (int) $r->fetch_row()[0] === 1;
    }
    return $ok;
}

/** $u's permission bits on a document row, or 0 if it is deleted, in the bin or not theirs to see. Audits nothing. */
function dms_link_bits(array $u, array $d): int
{
    if ($d['deleted_at'] !== null) return 0;
    $f = dms_fetch_folder($d['folder_id']);
    if (!$f || $f['workspace_id'] !== $d['workspace_id'] || dms_folder_in_bin($f)) return 0;
    $bits = dms_doc_perms($u, $d, $f);
    return ($bits & DMS_P_VIEW) ? $bits : 0;
}

/** The links of $d (a row from dms_doc_for) that $u may see, newest first. */
function dms_link_list(array $u, array $d): array
{
    global $conn;
    $st = $conn->prepare('SELECT l.id, l.from_id, l.to_id, l.kind, l.note, l.created_at, x.name AS by_name
                          FROM dms_doc_links l LEFT JOIN users x ON x.id = l.created_by
                          WHERE l.from_id = ? OR l.to_id = ? ORDER BY l.id DESC LIMIT 200');
    $st->bind_param('ss', $d['id'], $d['id']);
    $st->execute();
    $out = [];
    $wsNames = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $l) {
        $out_ = $l['from_id'] === $d['id'];
        $o = dms_fetch_doc($out_ ? $l['to_id'] : $l['from_id']);
        if (!$o) continue;
        $bits = dms_link_bits($u, $o);
        if (!$bits) continue;
        if (!isset($wsNames[$o['workspace_id']])) { $w = dms_workspace($o['workspace_id']); $wsNames[$o['workspace_id']] = $w ? $w['project_code'] . ' / ' . $w['department'] : ''; }
        $out[] = [
            'id' => (int) $l['id'], 'kind' => $l['kind'], 'direction' => $out_ ? 'out' : 'in', 'note' => $l['note'],
            'by' => $l['by_name'], 'created_at' => (new DateTimeImmutable($l['created_at'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'can_remove' => (bool) (($d['perms'] & DMS_P_EDIT_METADATA) || ($bits & DMS_P_EDIT_METADATA)),
            'doc' => [
                'id' => $o['id'], 'name' => $o['name'], 'title' => $o['title'], 'auto_number' => $o['auto_number'] ?? null,
                'doc_number' => $o['doc_number'], 'classification' => $o['classification'],
                'workspace_id' => $o['workspace_id'], 'folder_id' => $o['folder_id'],
                'workspace' => $o['workspace_id'] === $d['workspace_id'] ? null : $wsNames[$o['workspace_id']],
            ],
        ];
    }
    return $out;
}

/** Links $d to $targetId. Returns [link id, null] or [null, [message, HTTP status]]. */
function dms_link_add(array $u, array $d, string $targetId, string $kind, string $note): array
{
    global $conn;
    if (!in_array($kind, DMS_LINK_KINDS, true)) return [null, ['Choose how the files are related.', 422]];
    if (!($d['perms'] & DMS_P_EDIT_METADATA)) return [null, ['You cannot change the details of this file, so you cannot link it.', 403]];
    $ws = dms_workspace($d['workspace_id']);
    if (!$ws || dms_ws_read_only($ws)) return [null, ['This workspace is read-only (archived or project closed), so no links can be added.', 409]];
    if ($targetId === $d['id']) return [null, ['A file cannot be linked to itself.', 422]];
    $o = dms_fetch_doc($targetId);
    if (!$o || !dms_link_bits($u, $o)) {
        dms_audit('link', 'document', $d['id'], $d['workspace_id'], 'denied', 'target ' . mb_substr($targetId, 0, 64));
        return [null, ['The other file was not found.', 404]];
    }
    $note = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note) ?? '');
    if (mb_strlen($note) > 200) return [null, ['The note can be at most 200 characters.', 422]];
    [$a, $b] = strcmp($d['id'], $o['id']) < 0 ? [$d['id'], $o['id']] : [$o['id'], $d['id']];
    $st = $conn->prepare('SELECT COUNT(*) FROM dms_doc_links WHERE pair_a = ? AND pair_b = ?');
    $st->bind_param('ss', $a, $b);
    $st->execute();
    if ((int) $st->get_result()->fetch_row()[0]) return [null, ['These two files are already linked. Remove that link first to change it.', 409]];
    $st = $conn->prepare('SELECT COUNT(*) FROM dms_doc_links WHERE from_id = ? OR to_id = ?');
    $st->bind_param('ss', $d['id'], $d['id']);
    $st->execute();
    if ((int) $st->get_result()->fetch_row()[0] >= DMS_LINK_MAX) return [null, ['A file can have at most ' . DMS_LINK_MAX . ' links.', 409]];
    $noteV = $note === '' ? null : $note;
    try {
        $st = $conn->prepare('INSERT INTO dms_doc_links (from_id, to_id, kind, note, created_by, created_at, pair_a, pair_b) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), ?, ?)');
        $st->bind_param('ssssiss', $d['id'], $o['id'], $kind, $noteV, $u['id'], $a, $b);
        $st->execute();
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === 1062) return [null, ['These two files are already linked. Remove that link first to change it.', 409]];
        throw $e;
    }
    $id = (int) $conn->insert_id;
    dms_audit('link', 'document', $d['id'], $d['workspace_id'], 'success', "$kind → \"{$o['name']}\" ({$o['id']}), link $id");
    dms_audit('link', 'document', $o['id'], $o['workspace_id'], 'success', "linked from \"{$d['name']}\" ({$d['id']}) as $kind, link $id");
    return [$id, null];
}

/** Removes link $linkId of $d. Returns null, or [message, HTTP status]. */
function dms_link_remove(array $u, array $d, int $linkId): ?array
{
    global $conn;
    $st = $conn->prepare('SELECT * FROM dms_doc_links WHERE id = ? AND (from_id = ? OR to_id = ?)');
    $st->bind_param('iss', $linkId, $d['id'], $d['id']);
    $st->execute();
    $l = $st->get_result()->fetch_assoc();
    $o = $l ? dms_fetch_doc($l['from_id'] === $d['id'] ? $l['to_id'] : $l['from_id']) : null;
    $bits = $o ? dms_link_bits($u, $o) : 0;
    if (!$l || !$bits) return ['That link was not found.', 404];
    if (!(($d['perms'] & DMS_P_EDIT_METADATA) || ($bits & DMS_P_EDIT_METADATA))) {
        dms_audit('unlink', 'document', $d['id'], $d['workspace_id'], 'denied', "link $linkId");
        return ['You cannot change the details of either file, so you cannot remove this link.', 403];
    }
    $ws = dms_workspace($d['workspace_id']);
    if (!$ws || dms_ws_read_only($ws)) return ['This workspace is read-only (archived or project closed), so links cannot be removed.', 409];
    $st = $conn->prepare('DELETE FROM dms_doc_links WHERE id = ?');
    $st->bind_param('i', $linkId);
    $st->execute();
    dms_audit('unlink', 'document', $d['id'], $d['workspace_id'], 'success', "{$l['kind']} with \"{$o['name']}\" ({$o['id']}), link $linkId");
    dms_audit('unlink', 'document', $o['id'], $o['workspace_id'], 'success', "{$l['kind']} with \"{$d['name']}\" ({$d['id']}), link $linkId");
    return null;
}

<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * "My documents": three lists of one person's files across every workspace they can read.
 *   recent     - files they opened, previewed, downloaded, uploaded or changed in the last 90 days, newest first.
 *                Read from their own success rows in dms_audit_log (index ix_user_action), so nothing new is
 *                written on each open and the list matches the audit trail exactly.
 *   starred    - files they starred (dms_stars, sql/016_dms_my_docs.sql), newest star first.
 *   checkouts  - files they hold checked out (dms_documents.locked_by), oldest first: those are the ones to check in.
 * Every row is re-checked with dms_doc_perms like a search result. A file in the recycle bin, in a workspace the
 * person has left, or behind a deny rule is left out, so a list never reveals a name the person may no longer see.
 */

const DMS_MY_KINDS = ['recent', 'starred', 'checkouts'];
const DMS_RECENT_ACTIONS = ['view', 'preview', 'download', 'view_page', 'upload', 'new_version', 'edit_metadata', 'rename', 'checkout', 'checkin', 'restore_version'];
const DMS_RECENT_DAYS = 90;
const DMS_MY_LIMIT = 50;
const DMS_STAR_MAX = 500;

function dms_stars_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_stars'")->fetch_row();
    return $ok;
}

/** Stars or unstars a document the user can see. Returns the new state. */
function dms_star_set(array $u, array $d, bool $on): bool
{
    global $conn;
    if ($on) {
        $st = $conn->prepare('SELECT COUNT(*) FROM dms_stars WHERE user_id = ?');
        $st->bind_param('i', $u['id']);
        $st->execute();
        if ((int) $st->get_result()->fetch_row()[0] >= DMS_STAR_MAX) dms_json(['error' => 'You can star at most ' . DMS_STAR_MAX . ' files. Remove some stars first.'], 409);
        $st = $conn->prepare('INSERT IGNORE INTO dms_stars (user_id, document_id) VALUES (?, ?)');
    } else {
        $st = $conn->prepare('DELETE FROM dms_stars WHERE user_id = ? AND document_id = ?');
    }
    $st->bind_param('is', $u['id'], $d['id']);
    $st->execute();
    return $on;
}

function dms_is_starred(array $u, string $docId): bool
{
    global $conn;
    if (!dms_stars_available()) return false;
    $st = $conn->prepare('SELECT 1 FROM dms_stars WHERE user_id = ? AND document_id = ?');
    $st->bind_param('is', $u['id'], $docId);
    $st->execute();
    return (bool) $st->get_result()->fetch_row();
}

/** How many entries each list has (before the permission check of each row: used only for the tab labels). */
function dms_my_counts(array $u): array
{
    global $conn;
    $c = ['starred' => 0, 'checkouts' => 0];
    if (dms_stars_available()) {
        $st = $conn->prepare('SELECT COUNT(*) FROM dms_stars s JOIN dms_documents d ON d.id = s.document_id WHERE s.user_id = ? AND d.deleted_at IS NULL');
        $st->bind_param('i', $u['id']);
        $st->execute();
        $c['starred'] = (int) $st->get_result()->fetch_row()[0];
    }
    $st = $conn->prepare('SELECT COUNT(*) FROM dms_documents WHERE locked_by = ? AND deleted_at IS NULL');
    $st->bind_param('i', $u['id']);
    $st->execute();
    $c['checkouts'] = (int) $st->get_result()->fetch_row()[0];
    return $c;
}

/** One of the lists, permission-filtered, at most DMS_MY_LIMIT rows. */
function dms_my_docs(array $u, string $kind): array
{
    global $conn;
    $wsIds = array_column(dms_content_workspaces($u), 'id');
    if (!$wsIds || !in_array($kind, DMS_MY_KINDS, true)) return [];
    $in = implode(',', array_fill(0, count($wsIds), '?'));
    $cols = 'd.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id';
    if ($kind === 'recent') {
        $acts = implode(',', array_fill(0, count(DMS_RECENT_ACTIONS), '?'));
        // newest row per file among this person's own successful actions; the audit timestamp is UTC
        $st = $conn->prepare("SELECT $cols, r.last_at, (SELECT a2.action FROM dms_audit_log a2 WHERE a2.id = r.last_id) AS last_action
                              FROM (SELECT a.object_id, MAX(a.id) AS last_id, MAX(a.ts) AS last_at FROM dms_audit_log a
                                    WHERE a.user_id = ? AND a.action IN ($acts) AND a.result = 'success' AND a.object_type = 'document'
                                      AND a.ts > UTC_TIMESTAMP(6) - INTERVAL " . DMS_RECENT_DAYS . " DAY
                                    GROUP BY a.object_id ORDER BY last_id DESC LIMIT 200) r
                              JOIN dms_documents d ON d.id = r.object_id JOIN dms_folders f ON f.id = d.folder_id
                              WHERE d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                              ORDER BY r.last_id DESC");
        $st->bind_param('i' . str_repeat('s', count(DMS_RECENT_ACTIONS)) . str_repeat('s', count($wsIds)), $u['id'], ...array_merge(DMS_RECENT_ACTIONS, $wsIds));
    } elseif ($kind === 'starred') {
        if (!dms_stars_available()) return [];
        $st = $conn->prepare("SELECT $cols, s.created_at AS starred_at FROM dms_stars s
                              JOIN dms_documents d ON d.id = s.document_id JOIN dms_folders f ON f.id = d.folder_id
                              WHERE s.user_id = ? AND d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                              ORDER BY s.created_at DESC LIMIT 300");
        $st->bind_param('i' . str_repeat('s', count($wsIds)), $u['id'], ...$wsIds);
    } else {
        $st = $conn->prepare("SELECT $cols FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                              WHERE d.locked_by = ? AND d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                              ORDER BY d.locked_at ASC LIMIT 300");
        $st->bind_param('i' . str_repeat('s', count($wsIds)), $u['id'], ...$wsIds);
    }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    $stars = [];
    if (dms_stars_available() && $rows) {
        $ids = array_column($rows, 'id');
        $q = $conn->prepare('SELECT document_id FROM dms_stars WHERE user_id = ? AND document_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->bind_param('i' . str_repeat('s', count($ids)), $u['id'], ...$ids);
        $q->execute();
        $stars = array_flip(array_column($q->get_result()->fetch_all(), 0));
    }
    $out = [];
    foreach ($rows as $d) {
        $folder = ['id' => $d['folder_id'], 'workspace_id' => $d['workspace_id'], 'path' => $d['path'], 'inherit_perms' => $d['inherit_perms']];
        if (dms_folder_in_bin($folder)) continue;
        $bits = dms_doc_perms($u, $d, $folder);
        if (!($bits & DMS_P_VIEW)) continue;
        $ws = dms_workspace($d['workspace_id']);
        $out[] = ['id' => $d['id'], 'workspace_id' => $d['workspace_id'], 'name' => $d['name'], 'title' => $d['title'],
                  'doc_number' => $d['doc_number'], 'doc_type' => $d['doc_type'], 'classification' => $d['classification'],
                  'status' => $d['status'], 'size' => dms_bytes((int) $d['size_bytes']), 'updated_at' => $d['updated_at'],
                  'folder_id' => $d['folder_id'], 'folder_name' => $d['folder_name'],
                  'workspace' => $ws['project_code'] . ' / ' . $ws['department'], 'perms' => dms_perm_names($bits),
                  'starred' => isset($stars[$d['id']]), 'locked_by_me' => (int) $d['locked_by'] === $u['id'],
                  'locked_at' => $kind === 'checkouts' ? $d['locked_at'] : null,
                  'last_at' => $d['last_at'] ?? null, 'last_action' => $d['last_action'] ?? null,
                  'expires_on' => $d['expires_on'] ?? null,
                  'days_left' => function_exists('dms_days_left') ? dms_days_left($d['expires_on'] ?? null) : null];
        if (count($out) >= DMS_MY_LIMIT) break;
    }
    return $out;
}

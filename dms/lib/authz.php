<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/* ── permission bits ─────────────────────────────────────────────── */
const DMS_P_VIEW = 1, DMS_P_PREVIEW = 2, DMS_P_DOWNLOAD = 4, DMS_P_UPLOAD = 8, DMS_P_CREATE_FOLDER = 16, DMS_P_RENAME = 32,
      DMS_P_MOVE = 64, DMS_P_EDIT_METADATA = 128, DMS_P_NEW_VERSION = 256, DMS_P_DELETE = 512, DMS_P_RESTORE = 1024,
      DMS_P_SHARE = 2048, DMS_P_MANAGE_PERMISSIONS = 4096;
const DMS_P_ALL   = 8191;
const DMS_P_READ  = DMS_P_VIEW | DMS_P_PREVIEW | DMS_P_DOWNLOAD;
const DMS_P_WRITE = DMS_P_UPLOAD | DMS_P_CREATE_FOLDER | DMS_P_RENAME | DMS_P_MOVE | DMS_P_EDIT_METADATA | DMS_P_NEW_VERSION | DMS_P_DELETE | DMS_P_RESTORE | DMS_P_SHARE | DMS_P_MANAGE_PERMISSIONS;

const DMS_PERM_NAMES = [
    'VIEW' => DMS_P_VIEW, 'PREVIEW' => DMS_P_PREVIEW, 'DOWNLOAD' => DMS_P_DOWNLOAD, 'UPLOAD' => DMS_P_UPLOAD,
    'CREATE_FOLDER' => DMS_P_CREATE_FOLDER, 'RENAME' => DMS_P_RENAME, 'MOVE' => DMS_P_MOVE, 'EDIT_METADATA' => DMS_P_EDIT_METADATA,
    'NEW_VERSION' => DMS_P_NEW_VERSION, 'DELETE' => DMS_P_DELETE, 'RESTORE' => DMS_P_RESTORE, 'SHARE' => DMS_P_SHARE,
    'MANAGE_PERMISSIONS' => DMS_P_MANAGE_PERMISSIONS,
];

/* Role baselines inside a workspace. SHARE is never granted: cross-workspace sharing is off in this build. */
const DMS_WS_ROLE_BASE = [
    'dept_admin'  => DMS_P_ALL & ~DMS_P_SHARE,
    'contributor' => DMS_P_READ | DMS_P_UPLOAD | DMS_P_CREATE_FOLDER | DMS_P_RENAME | DMS_P_MOVE | DMS_P_EDIT_METADATA | DMS_P_NEW_VERSION | DMS_P_DELETE,
    'viewer'      => DMS_P_READ,
];
const DMS_WS_ROLE_RANK = ['viewer' => 1, 'contributor' => 2, 'dept_admin' => 3];

function dms_perm_names(int $bits): array
{
    $o = [];
    foreach (DMS_PERM_NAMES as $n => $b) { if ($bits & $b) $o[] = $n; }
    return $o;
}

function dms_load_assignments(int $uid): array
{
    global $conn;
    $st = $conn->prepare('SELECT role, project_id, workspace_id FROM dms_role_assignments WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

function dms_role_summary(array $u): string
{
    $r = array_unique(array_column($u['assignments'] ?? [], 'role'));
    return $r ? implode(',', $r) : 'none';
}

/**
 * Highest workspace role the user holds in this workspace, or null.
 * Always null for an IT Super Admin: whatever rows are left in dms_role_assignments (for example from before a
 * promotion to admin), a Super Admin's only route to content is an approved, time-bound break-glass.
 */
function dms_ws_role(array $u, string $wsId): ?string
{
    if (!empty($u['is_super'])) return null;
    $best = null;
    foreach ($u['assignments'] as $a) {
        if ($a['workspace_id'] === $wsId && isset(DMS_WS_ROLE_RANK[$a['role']])) {
            if ($best === null || DMS_WS_ROLE_RANK[$a['role']] > DMS_WS_ROLE_RANK[$best]) $best = $a['role'];
        }
    }
    return $best;
}

function dms_is_project_admin(array $u, string $projectId): bool
{
    foreach ($u['assignments'] as $a) {
        if ($a['role'] === 'project_admin' && $a['project_id'] === $projectId) return true;
    }
    return false;
}

/** Auditor of the whole org (project_id NULL) or of this project. Pass null to ask "auditor anywhere?". */
function dms_is_auditor(array $u, ?string $projectId = null): bool
{
    foreach ($u['assignments'] as $a) {
        if ($a['role'] !== 'auditor') continue;
        if ($a['project_id'] === null || $projectId === null || $a['project_id'] === $projectId) return true;
    }
    return false;
}

/** Project ids the user may manage (Super Admin: all). */
function dms_managed_project_ids(array $u): ?array
{
    if ($u['is_super']) return null; // null = every project
    $ids = [];
    foreach ($u['assignments'] as $a) { if ($a['role'] === 'project_admin') $ids[] = $a['project_id']; }
    return array_values(array_unique($ids));
}

function dms_workspace(string $wsId): ?array
{
    global $conn;
    static $cache = [];
    if (array_key_exists($wsId, $cache)) return $cache[$wsId];
    $st = $conn->prepare('SELECT w.*, p.code AS project_code, p.name AS project_name, p.status AS project_status,
                                 p.project_admin_reads_content
                          FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id WHERE w.id = ?');
    $st->bind_param('s', $wsId);
    $st->execute();
    return $cache[$wsId] = ($st->get_result()->fetch_assoc() ?: null);
}

function dms_break_glass_active(array $u, string $wsId): bool
{
    global $conn;
    if (!$u['is_super']) return false;
    $st = $conn->prepare("SELECT 1 FROM dms_break_glass WHERE requester_id = ? AND workspace_id = ? AND status = 'approved' AND expires_at > NOW() LIMIT 1");
    $st->bind_param('is', $u['id'], $wsId);
    $st->execute();
    return (bool) $st->get_result()->fetch_row();
}

/**
 * What the user may do in a workspace before any folder ACL is applied.
 * Returns [bits, kind] where kind says where the access comes from (for audit and the UI).
 */
function dms_ws_baseline(array $u, array $ws): array
{
    // no workspace role ever applies to an IT Super Admin (dms_ws_role() also returns null for them)
    $role = empty($u['is_super']) ? dms_ws_role($u, $ws['id']) : null;
    if ($role) return [DMS_WS_ROLE_BASE[$role], $role];
    // the policy grant never applies to an IT Super Admin (their only content route is break-glass)
    if (!$u['is_super'] && dms_is_project_admin($u, $ws['project_id']) && (int) $ws['project_admin_reads_content'] === 1) {
        return [DMS_P_READ, 'project_admin'];
    }
    if (dms_break_glass_active($u, $ws['id'])) return [DMS_P_READ, 'break_glass'];
    return [0, null];
}

/** Workspaces whose CONTENT the user can open (the browse list). */
function dms_content_workspaces(array $u): array
{
    global $conn;
    $rows = $conn->query("SELECT w.id, w.department, w.status, w.quota_bytes, w.used_bytes, p.id AS project_id, p.code AS project_code,
                                 p.name AS project_name, p.status AS project_status, p.project_admin_reads_content
                          FROM dms_workspaces w JOIN dms_projects p ON p.id = w.project_id ORDER BY p.code, w.department")->fetch_all(MYSQLI_ASSOC);
    $out = [];
    foreach ($rows as $w) {
        [$bits, $kind] = dms_ws_baseline($u, $w);
        if ($bits & DMS_P_VIEW) { $w['access'] = $kind; $out[] = $w; }
    }
    return $out;
}

/**
 * Effective permissions on a folder.
 *   1. Start from the workspace baseline (role, project-admin policy, or break-glass).
 *   2. Walk root → folder: a folder with inherit_perms=0 resets inherited ALLOW grants to nothing (except the
 *      Dept Admin, who always keeps full control of their own workspace); explicit ALLOW entries on the way add bits.
 *   3. Every explicit DENY on the folder or any ancestor is removed at the end: deny always beats allow.
 *   4. Archived workspace / closed project: everything except reading is removed.
 * Cached per request; any ACL, role or tree change happens in a different request, so no stale cache survives.
 */
function dms_folder_perms(array $u, array $folder): int
{
    global $conn;
    static $cache = [];
    $key = $u['id'] . ':' . $folder['id'];
    if (isset($cache[$key])) return $cache[$key];

    $ws = dms_workspace($folder['workspace_id']);
    if (!$ws) return $cache[$key] = 0;
    [$base, $kind] = dms_ws_baseline($u, $ws);
    if ($base === 0) return $cache[$key] = 0;
    $wsRole = dms_ws_role($u, $ws['id']);

    $ids = array_values(array_filter(explode('/', $folder['path'])));
    if (!$ids) return $cache[$key] = 0;
    $in = implode(',', array_fill(0, count($ids), '?'));

    // ancestors (for inherit flags), ordered by depth
    $st = $conn->prepare("SELECT id, depth, inherit_perms FROM dms_folders WHERE workspace_id = ? AND id IN ($in) ORDER BY depth");
    $st->bind_param('s' . str_repeat('s', count($ids)), $ws['id'], ...$ids);
    $st->execute();
    $chain = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    // ACL entries that apply to this user on the chain
    $st = $conn->prepare("SELECT folder_id, principal_type, principal, perms, effect FROM dms_acl WHERE workspace_id = ? AND folder_id IN ($in)");
    $st->bind_param('s' . str_repeat('s', count($ids)), $ws['id'], ...$ids);
    $st->execute();
    $acl = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $e) {
        $applies = ($e['principal_type'] === 'user' && (int) $e['principal'] === $u['id'])
                || ($e['principal_type'] === 'role' && $wsRole !== null && $e['principal'] === $wsRole);
        if ($applies) $acl[$e['folder_id']][] = $e;
    }

    // An ALLOW entry may widen a member's rights in one folder (e.g. let a Viewer upload to "Inbox"), but it can
    // never lift read-only access (project-admin policy, break-glass) into write access, and never grants SHARE.
    $allowMask = ($wsRole !== null) ? (DMS_P_ALL & ~DMS_P_SHARE) : DMS_P_READ;
    // Same for the ancestor walk: the chain must be complete, or the folder is treated as unreachable.
    if (count($chain) !== count($ids)) return $cache[$key] = 0;

    $bits = $base;
    $deny = 0;
    foreach ($chain as $f) {
        if ((int) $f['inherit_perms'] === 0 && $wsRole !== 'dept_admin') $bits = 0;
        foreach ($acl[$f['id']] ?? [] as $e) {
            if ($e['effect'] === 'allow') $bits |= ((int) $e['perms'] & $allowMask);
            else $deny |= (int) $e['perms'];
        }
    }
    // A Dept Admin is never locked out of their own workspace by a deny (they own its permissions).
    if ($wsRole !== 'dept_admin') $bits &= ~$deny;
    // VIEW is the gate for everything else.
    if (!($bits & DMS_P_VIEW)) $bits = 0;
    if ($ws['status'] !== 'active' || $ws['project_status'] !== 'active') $bits &= DMS_P_READ;
    return $cache[$key] = $bits;
}

/**
 * Effective permissions on a document: folder permissions, then
 *   - Restricted: metadata only (no preview, no download) unless Dept Admin.
 *   - Quarantined: frozen for everyone but the Dept Admin.
 *   - Contributors may delete / rename / move only documents they own.
 *   - A document that is not 'available' (scanning, quarantined) cannot be previewed or downloaded.
 *   - A document checked out by someone else cannot get a new version.
 */
function dms_doc_perms(array $u, array $doc, array $folder): int
{
    $bits = dms_folder_perms($u, $folder);
    // no rights through the workspace: a file shared with this person on its own (dms/lib/shares.php) gives VIEW
    // and PREVIEW (and DOWNLOAD if chosen) on this one document; the rules below still apply on top
    if (!$bits && function_exists('dms_share_bits')) $bits = dms_share_bits($u, $doc);
    if (!$bits) return 0;
    $wsRole = dms_ws_role($u, $doc['workspace_id']);
    // Restricted: no preview or download for anyone but the Dept Admin (a browser preview hands over the full file).
    // Members with view rights read it as watermarked page images instead (dms/lib/viewpages.php).
    if ($doc['classification'] === 'restricted' && $wsRole !== 'dept_admin') $bits &= ~(DMS_P_DOWNLOAD | DMS_P_PREVIEW);
    // Quarantined (antivirus): nothing but the Dept Admin's review can release it, not even a new version.
    if ($doc['status'] === 'quarantined' && $wsRole !== 'dept_admin') $bits &= ~(DMS_P_NEW_VERSION | DMS_P_EDIT_METADATA | DMS_P_MOVE | DMS_P_RENAME);
    if ($wsRole === 'contributor' && (int) $doc['owner_id'] !== $u['id']) $bits &= ~(DMS_P_DELETE | DMS_P_RENAME | DMS_P_MOVE);
    if ($doc['status'] !== 'available') $bits &= ~(DMS_P_PREVIEW | DMS_P_DOWNLOAD);
    if (!empty($doc['locked_by']) && (int) $doc['locked_by'] !== $u['id'] && $wsRole !== 'dept_admin') $bits &= ~(DMS_P_NEW_VERSION | DMS_P_EDIT_METADATA);
    return $bits;
}

/**
 * Accounts that created $id or last changed its portal role, following those links up to $levels steps
 * (so a chain "A created B, B created C" puts both B and A in C's lineage). $id itself is not included.
 */
function dms_account_lineage(int $id, int $levels = 5): array
{
    global $conn;
    $seen = [];
    $frontier = [$id];
    for ($i = 0; $i < $levels && $frontier; $i++) {
        $in = implode(',', array_map('intval', $frontier));
        $next = [];
        foreach ($conn->query("SELECT created_by, role_changed_by FROM users WHERE id IN ($in)")->fetch_all() as $row) {
            foreach ($row as $p) {
                if ($p === null) continue;
                $p = (int) $p;
                if ($p === $id || isset($seen[$p])) continue;
                $seen[$p] = true;
                $next[] = $p;
            }
        }
        $frontier = $next;
    }
    return array_keys($seen);
}

/**
 * Are two accounts possibly controlled by the same person? Null when independent, otherwise the reason.
 *   'direct' : one of them is in the other's lineage (created it or changed its role, directly or through a chain);
 *   'shared' : (only when $shared) they have a creator or role-changer in common.
 */
function dms_accounts_linked(int $a, int $b, bool $shared = true): ?string
{
    $la = dms_account_lineage($a);
    $lb = dms_account_lineage($b);
    if (in_array($a, $lb, true) || in_array($b, $la, true)) return 'direct';
    if ($shared && array_intersect($la, $lb)) return 'shared';
    return null;
}

/** True when the user's admin account was created or promoted less than 7 days ago (or cannot be read). */
function dms_admin_too_new(int $id): bool
{
    global $conn;
    $st = $conn->prepare('SELECT COALESCE(role_changed_at, created_at) > NOW() - INTERVAL 7 DAY FROM users WHERE id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    return (int) ($st->get_result()->fetch_row()[0] ?? 1) === 1;
}

/** One role grant at a time: adding several people at once locked the same gap in the roles table and ended in deadlocks.
    Held until the end of the request; false when it could not be had within 15 seconds. */
function dms_grant_lock(): bool
{
    global $conn;
    return (int) $conn->query("SELECT GET_LOCK('dms_role_grant', 15)")->fetch_row()[0] === 1;
}

/**
 * May $u give a DMS role (dept_admin / contributor / viewer, project_admin, or auditor) to user $targetId?
 * Returns null when allowed, otherwise the reason. Closes the self-service routes around break-glass and the
 * Project Admin content policy:
 *   - nobody grants a role to themselves;
 *   - IT Super Admins never hold a project or workspace role (their only content route is a two-person,
 *     time-bound break-glass); the auditor role (audit log only) is the exception;
 *   - nobody grants a role to an account in their own lineage, or to an account that created or promoted them,
 *     following created_by / role_changed_by up to 5 levels: that account may be a second identity of the granter;
 *   - an IT Super Admin also may not grant to an account that shares a creator or role-changer with their own
 *     account (a second admin set up by the same person is not independent), and may not grant at all while their
 *     admin account is under 7 days old.
 */
function dms_grant_refusal(array $u, int $targetId, string $role = ''): ?string
{
    global $conn;
    if ($targetId === $u['id']) return 'You cannot give yourself access. Another administrator has to do it.';
    $st = $conn->prepare('SELECT role, status FROM users WHERE id = ?');
    $st->bind_param('i', $targetId);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    if (!$r) return 'Choose a person.';
    if ($r['status'] !== 'active') return 'This account is deactivated. Reactivate it before giving it access.';
    if ($r['role'] === 'admin' && $role !== 'auditor') return 'IT Super Admins cannot hold a department role. They open content only through break-glass.';
    $super = !empty($u['is_super']);
    if ($super && dms_admin_too_new($u['id'])) {
        return 'Your admin account is less than 7 days old. A longer-standing Super Admin must give this access.';
    }
    $link = dms_accounts_linked($u['id'], $targetId, $super);
    if ($link === 'direct') {
        $who = $super ? 'Ask a different Super Admin' : 'Ask a different administrator';
        return 'You created or promoted this account, or it created or promoted yours (directly or through accounts you set up), so you cannot give it access. ' . $who . ', one who did not create or promote either account, to do this.';
    }
    if ($link === 'shared') {
        return 'This account was created or promoted by the same administrator as yours (directly or through accounts they set up), so you cannot give it access. Ask a different Super Admin whose account was set up by someone else to do this. If one administrator set up every admin account, the organisation has to add an independent Super Admin first (see the DMS operations guide).';
    }
    return null;
}

/**
 * May $approver approve a break-glass request made by $requesterId? Null when allowed, otherwise the reason.
 * The two accounts must be independent in both directions: neither created or promoted the other (through a
 * chain of up to 5 accounts), and they do not share a creator or role-changer.
 */
function dms_bg_approver_refusal(int $approverId, int $requesterId): ?string
{
    $link = dms_accounts_linked($approverId, $requesterId, true);
    if ($link === 'direct') return 'You created or promoted the requester\'s account, or the requester created or promoted yours, so you cannot approve this request. Ask a different Super Admin, one who did not create or promote either account, to decide.';
    if ($link === 'shared') return 'The requester\'s account was created or promoted by the same administrator as yours, so you cannot approve this request. Ask a different Super Admin whose account was set up by someone else to decide. If one administrator set up every admin account, the organisation has to add an independent Super Admin first (see the DMS operations guide).';
    return null;
}

/**
 * Would moving document $doc into folder $to lift restrictions that apply where it is now?
 * Every deny entry on the current folder chain (any principal) must also be in force on the target chain, and every
 * folder on the current chain that stops inheritance must also be on the target chain. Null when the move keeps the
 * document at least as protected, otherwise the reason. The Dept Admin is not checked (they own the permissions).
 */
function dms_move_lifts_restrictions(array $fromFolder, array $toFolder): ?string
{
    global $conn;
    $chain = static function (array $f) use ($conn): array {
        $ids = array_values(array_filter(explode('/', $f['path'])));
        if (!$ids) return ['ids' => [], 'resets' => [], 'deny' => []];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $conn->prepare("SELECT id FROM dms_folders WHERE workspace_id = ? AND id IN ($in) AND inherit_perms = 0");
        $st->bind_param('s' . str_repeat('s', count($ids)), $f['workspace_id'], ...$ids);
        $st->execute();
        $resets = array_column($st->get_result()->fetch_all(), 0);
        $st = $conn->prepare("SELECT principal_type, principal, perms FROM dms_acl WHERE workspace_id = ? AND folder_id IN ($in) AND effect = 'deny'");
        $st->bind_param('s' . str_repeat('s', count($ids)), $f['workspace_id'], ...$ids);
        $st->execute();
        $deny = [];
        foreach ($st->get_result()->fetch_all() as [$t, $p, $bits]) {
            $k = $t . ':' . $p;
            $deny[$k] = ($deny[$k] ?? 0) | (int) $bits;
        }
        return ['ids' => $ids, 'resets' => $resets, 'deny' => $deny];
    };
    $a = $chain($fromFolder);
    $b = $chain($toFolder);
    foreach ($a['deny'] as $k => $bits) {
        if (($bits & ~($b['deny'][$k] ?? 0)) !== 0) return 'Moving this file there would lift a folder restriction. Ask your Dept Admin to move it.';
    }
    foreach ($a['resets'] as $id) {
        if (!in_array($id, $b['ids'], true)) return 'Moving this file there would take it out of a folder with its own permissions. Ask your Dept Admin to move it.';
    }
    return null;
}

function dms_ws_read_only(array $ws): bool
{
    return $ws['status'] !== 'active' || $ws['project_status'] !== 'active';
}

<?php
/* Two-person approval (docs/dms-design.md 6.18).

   Two changes give a Super Admin's choice of person wide reach, so one Super Admin can only ask for them:
     - giving the Project Admin role (all of a project's structure) or the Auditor role (the whole audit log);
     - turning on "Project Admins may read department documents" for a project.
   A second Super Admin approves or rejects. The approver must be independent of the requester (neither created
   or promoted the other, no shared creator), their admin account must be at least 7 days old, and for a role,
   they must themselves be allowed to give it to that person. Every check runs again at approval time, the
   requester may withdraw, and a request lapses after 7 days. Turning the flag OFF and taking roles away stay
   immediate: they only reduce access.
   DMS_TWO_PERSON=false switches this off (only for a deployment with a single Super Admin, until a second one
   exists; see 11.1). */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_APPROVAL_DAYS = 7;

function dms_two_person(): bool
{
    global $DMS_CFG;
    return (bool) ($DMS_CFG['two_person'] ?? true);
}

/** Marks requests older than DMS_APPROVAL_DAYS as expired. */
function dms_approvals_expire(): void
{
    global $conn;
    $conn->query("UPDATE dms_approvals SET status = 'expired', pending_key = NULL, decided_at = NOW()
                  WHERE status = 'pending' AND requested_at < NOW() - INTERVAL " . DMS_APPROVAL_DAYS . ' DAY');
}

/** Opens a request. @return array [id, true if a request for the same change was already open] */
function dms_approval_request(array $u, string $kind, ?int $userId, ?string $role, ?string $projectId, string $summary): array
{
    global $conn;
    dms_approvals_expire();
    $key = "$kind:" . ($userId ?? '-') . ':' . ($role ?? '-') . ':' . ($projectId ?? '-');
    $st = $conn->prepare("SELECT id FROM dms_approvals WHERE pending_key = ?");
    $st->bind_param('s', $key);
    $st->execute();
    if ($old = $st->get_result()->fetch_row()) return [$old[0], true];
    $id = dms_uuid4();
    $summary = mb_substr($summary, 0, 500);
    try {
        $st = $conn->prepare('INSERT INTO dms_approvals (id, kind, user_id, role, project_id, summary, pending_key, requested_by) VALUES (?,?,?,?,?,?,?,?)');
        $st->bind_param('ssissssi', $id, $kind, $userId, $role, $projectId, $summary, $key, $u['id']);
        $st->execute();
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1062) throw $e;
        $st = $conn->prepare("SELECT id FROM dms_approvals WHERE pending_key = ?");   // someone else asked at the same moment
        $st->bind_param('s', $key);
        $st->execute();
        return [(string) $st->get_result()->fetch_row()[0], true];
    }
    dms_audit('approval_request', 'approval', $id, null, 'success', "$kind: $summary");
    foreach ($conn->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'")->fetch_all() as $r) {
        if ((int) $r[0] !== $u['id']) dms_notify((int) $r[0], 'approval', mb_substr("{$u['name']} asks: $summary. A second Super Admin has to approve it (DMS administration → Approvals).", 0, 500));
    }
    return [$id, false];
}

/** Open requests, then the last 30 decided. */
function dms_approval_list(): array
{
    global $conn;
    dms_approvals_expire();
    $sql = "SELECT a.id, a.kind, a.role, a.summary, a.status, a.requested_at, a.decided_at, a.note, a.requested_by,
                   r.name AS requested_by_name, d.name AS decided_by_name,
                   a.requested_at + INTERVAL " . DMS_APPROVAL_DAYS . " DAY AS expires_at
            FROM dms_approvals a LEFT JOIN users r ON r.id = a.requested_by LEFT JOIN users d ON d.id = a.decided_by";
    $open = $conn->query("$sql WHERE a.status = 'pending' ORDER BY a.requested_at")->fetch_all(MYSQLI_ASSOC);
    $done = $conn->query("$sql WHERE a.status <> 'pending' ORDER BY a.decided_at DESC LIMIT 30")->fetch_all(MYSQLI_ASSOC);
    $fix = static function (array $r): array { $r['requested_by'] = (int) $r['requested_by']; return $r; };
    return ['open' => array_map($fix, $open), 'done' => array_map($fix, $done)];
}

/** Why $approver may not decide request $a, or null. Whether the role may be given matters only for an approval: a
    request for someone who has left since must still be possible to reject. */
function dms_approval_refusal(array $approver, array $a, bool $approving = true): ?string
{
    if ((int) $a['requested_by'] === $approver['id']) return 'You asked for this change, so you cannot approve it. Another Super Admin has to.';
    if (dms_admin_too_new($approver['id'])) return 'Your admin account is less than 7 days old. A longer-standing Super Admin must decide.';
    if ($why = dms_bg_approver_refusal($approver['id'], (int) $a['requested_by'])) return $why;
    if ($approving && $a['kind'] === 'role_grant' && ($why = dms_grant_refusal($approver, (int) $a['user_id'], (string) $a['role']))) {
        return 'You may not give this role to this person yourself, so you cannot approve it either: ' . $why;
    }
    return null;
}

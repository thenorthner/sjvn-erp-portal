<?php
/* DMS reports: the figures of one department workspace for its Dept Admin (and a project admin or IT).
   Everything is counted from tables that already exist: documents, versions, reviews, shares and the audit log.
   Nothing is stored; each request reads the figures afresh. Counts only, never file contents.

   Periods: the last 30 days by day, the last 13 weeks by week, the last 52 weeks by week. Buckets are rolling:
   bucket 0 ends now, so the last bar is always "the last day" or "the last 7 days". */

defined('DMS') || exit;
require_once __DIR__ . '/review.php';   // dms_review_today()

const DMS_REPORT_PERIODS = [30 => 1, 91 => 7, 364 => 7];   // days => days per bar
const DMS_REPORT_OPEN_ACTIONS = ['download', 'preview', 'view_restricted'];
const DMS_REPORT_STALE_CHECKOUT_DAYS = 14;

function dms_report_rows(string $sql, string $types = '', array $args = []): array
{
    global $conn;
    $st = $conn->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

function dms_report_one(string $sql, string $types = '', array $args = []): int
{
    $r = dms_report_rows($sql, $types, $args);
    return $r ? (int) array_values($r[0])[0] : 0;
}

/** Bars of the period, oldest first: [['start' => 'Y-m-d', 'end' => 'Y-m-d', 'uploads' => 0, 'opens' => 0], ...]. */
function dms_report_buckets(int $days, int $per): array
{
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
    $n = intdiv($days, $per);
    $out = [];
    for ($b = $n - 1; $b >= 0; $b--) {
        $end = $today->modify('-' . ($b * $per) . ' days');
        $out[] = ['start' => $end->modify('-' . ($per - 1) . ' days')->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'uploads' => 0, 'opens' => 0];
    }
    return $out;
}

function dms_report(array $ws, int $days): array
{
    $per = DMS_REPORT_PERIODS[$days];
    $n = intdiv($days, $per);
    $span = $per * 86400;
    $id = $ws['id'];
    $acts = "'" . implode("','", DMS_REPORT_OPEN_ACTIONS) . "'";

    /* ── where things stand now ── */
    $alive = 'workspace_id = ? AND deleted_at IS NULL';
    $now = [
        'files'      => dms_report_one("SELECT COUNT(*) FROM dms_documents WHERE $alive", 's', [$id]),
        'folders'    => dms_report_one("SELECT COUNT(*) FROM dms_folders WHERE $alive AND parent_id IS NOT NULL", 's', [$id]),
        'versions'   => dms_report_one('SELECT COUNT(*) FROM dms_versions v JOIN dms_documents d ON d.id = v.document_id WHERE d.workspace_id = ? AND d.deleted_at IS NULL', 's', [$id]),
        'in_bin'     => dms_report_one('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND deleted_at IS NOT NULL', 's', [$id]),
        'used_bytes' => (int) $ws['used_bytes'],
        'quota_bytes' => (int) $ws['quota_bytes'],
        'scanning'   => dms_report_one("SELECT COUNT(*) FROM dms_documents WHERE $alive AND status = 'scanning'", 's', [$id]),
        'quarantined' => dms_report_one("SELECT COUNT(*) FROM dms_documents WHERE $alive AND status = 'quarantined'", 's', [$id]),
        'checked_out' => dms_report_one("SELECT COUNT(*) FROM dms_documents WHERE $alive AND locked_by IS NOT NULL", 's', [$id]),
    ];
    $now['used'] = dms_bytes($now['used_bytes']);
    $now['quota'] = dms_bytes($now['quota_bytes']);

    /* ── the period, bar by bar ── */
    $bars = dms_report_buckets($days, $per);
    foreach (dms_report_rows("SELECT FLOOR(TIMESTAMPDIFF(SECOND, v.created_at, NOW()) / ?) AS b, COUNT(*) AS n
                              FROM dms_versions v WHERE v.workspace_id = ? AND v.created_at > NOW() - INTERVAL ? DAY GROUP BY b",
                             'isi', [$span, $id, $days]) as $r) {
        $b = (int) $r['b'];
        if ($b >= 0 && $b < $n) $bars[$n - 1 - $b]['uploads'] = (int) $r['n'];
    }
    foreach (dms_report_rows("SELECT FLOOR(TIMESTAMPDIFF(SECOND, ts, UTC_TIMESTAMP(6)) / ?) AS b, COUNT(*) AS n FROM dms_audit_log
                              WHERE workspace_id = ? AND action IN ($acts) AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? DAY GROUP BY b",
                             'isi', [$span, $id, $days]) as $r) {
        $b = (int) $r['b'];
        if ($b >= 0 && $b < $n) $bars[$n - 1 - $b]['opens'] = (int) $r['n'];
    }
    $period = [
        'new_files'    => dms_report_one('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND created_at > NOW() - INTERVAL ? DAY', 'si', [$id, $days]),
        'new_versions' => dms_report_one('SELECT COUNT(*) FROM dms_versions WHERE workspace_id = ? AND version_no > 1 AND created_at > NOW() - INTERVAL ? DAY', 'si', [$id, $days]),
        'uploads'      => array_sum(array_column($bars, 'uploads')),
        'opens'        => array_sum(array_column($bars, 'opens')),
        'openers'      => dms_report_one("SELECT COUNT(DISTINCT user_id) FROM dms_audit_log WHERE workspace_id = ? AND action IN ($acts) AND result = 'success' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? DAY", 'si', [$id, $days]),
        'deleted'      => dms_report_one('SELECT COUNT(*) FROM dms_documents WHERE workspace_id = ? AND deleted_at > NOW() - INTERVAL ? DAY', 'si', [$id, $days]),
        'refused'      => dms_report_one("SELECT COUNT(*) FROM dms_audit_log WHERE workspace_id = ? AND result = 'denied' AND ts > UTC_TIMESTAMP(6) - INTERVAL ? DAY", 'si', [$id, $days]),
    ];

    /* ── what the files are ── */
    $types = dms_report_rows("SELECT COALESCE(NULLIF(doc_type, ''), '') AS label, COUNT(*) AS n FROM dms_documents WHERE $alive GROUP BY label ORDER BY n DESC, label", 's', [$id]);
    $byType = [];
    $other = 0;
    $none = 0;
    foreach ($types as $t) {
        if ($t['label'] === '') { $none = (int) $t['n']; continue; }
        if (count($byType) < 8) $byType[] = ['label' => $t['label'], 'n' => (int) $t['n']];
        else $other += (int) $t['n'];
    }
    if ($other) $byType[] = ['label' => 'Other types', 'n' => $other, 'group' => 'other'];
    if ($none) $byType[] = ['label' => 'No type given', 'n' => $none, 'group' => 'none'];
    $byClass = [];
    $cls = array_column(dms_report_rows("SELECT classification AS k, COUNT(*) AS n FROM dms_documents WHERE $alive GROUP BY k", 's', [$id]), 'n', 'k');
    foreach (['public', 'internal', 'confidential', 'restricted'] as $k) $byClass[] = ['key' => $k, 'n' => (int) ($cls[$k] ?? 0)];

    /* ── reviews ── */
    $today = dms_review_today();
    $reviews = ['open' => 0, 'overdue' => 0, 'approved' => 0, 'rejected' => 0, 'returned' => 0, 'median_days' => null, 'overdue_list' => []];
    if (dms_report_one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_reviews'")) {
        $reviews['open'] = dms_report_one("SELECT COUNT(*) FROM dms_reviews WHERE workspace_id = ? AND status = 'in_review'", 's', [$id]);
        $reviews['overdue'] = dms_report_one("SELECT COUNT(*) FROM dms_reviews WHERE workspace_id = ? AND status = 'in_review' AND due_on < ?", 'ss', [$id, $today]);
        foreach (dms_report_rows("SELECT status, COUNT(*) AS n FROM dms_reviews WHERE workspace_id = ? AND status IN ('approved','rejected','returned')
                                  AND closed_at > NOW() - INTERVAL ? DAY GROUP BY status", 'si', [$id, $days]) as $r) {
            $reviews[$r['status']] = (int) $r['n'];
        }
        $took = array_map('floatval', array_column(dms_report_rows("SELECT TIMESTAMPDIFF(SECOND, created_at, closed_at) / 86400 AS d FROM dms_reviews
                    WHERE workspace_id = ? AND status IN ('approved','rejected','returned') AND closed_at > NOW() - INTERVAL ? DAY ORDER BY d", 'si', [$id, $days]), 'd'));
        if ($took) {
            $m = intdiv(count($took), 2);
            $reviews['median_days'] = round(count($took) % 2 ? $took[$m] : ($took[$m - 1] + $took[$m]) / 2, 1);
        }
        $reviews['overdue_list'] = array_map(static fn($r) => ['document_id' => $r['document_id'], 'name' => $r['name'], 'folder_id' => $r['folder_id'],
                'due_on' => $r['due_on'], 'sent_by' => $r['initiator_name'], 'version_no' => (int) $r['version_no']],
            dms_report_rows("SELECT r.document_id, r.due_on, r.initiator_name, r.version_no, d.name, d.folder_id FROM dms_reviews r JOIN dms_documents d ON d.id = r.document_id
                             WHERE r.workspace_id = ? AND r.status = 'in_review' AND r.due_on < ? AND d.deleted_at IS NULL ORDER BY r.due_on LIMIT 10", 'ss', [$id, $today]));
    }

    /* ── most opened files, most active uploaders ── */
    $topFiles = array_map(static fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'folder_id' => $r['folder_id'], 'opens' => (int) $r['n'], 'people' => (int) $r['p']],
        dms_report_rows("SELECT d.id, d.name, d.folder_id, COUNT(*) AS n, COUNT(DISTINCT a.user_id) AS p FROM dms_audit_log a JOIN dms_documents d ON d.id = a.object_id
                         WHERE a.workspace_id = ? AND a.object_type = 'document' AND a.action IN ($acts) AND a.result = 'success'
                         AND a.ts > UTC_TIMESTAMP(6) - INTERVAL ? DAY AND d.deleted_at IS NULL GROUP BY d.id ORDER BY n DESC, d.name LIMIT 10", 'si', [$id, $days]));
    $uploaders = array_map(static fn($r) => ['name' => $r['name'] ?? 'Former employee', 'employee_id' => $r['employee_id'], 'uploads' => (int) $r['n'], 'files' => (int) $r['f']],
        dms_report_rows('SELECT u.name, u.employee_id, COUNT(*) AS n, COUNT(DISTINCT v.document_id) AS f FROM dms_versions v LEFT JOIN users u ON u.id = v.uploaded_by
                         WHERE v.workspace_id = ? AND v.created_at > NOW() - INTERVAL ? DAY GROUP BY v.uploaded_by ORDER BY n DESC, u.name LIMIT 10', 'si', [$id, $days]));

    /* ── needs attention ── */
    $stale = array_map(static fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'folder_id' => $r['folder_id'], 'by' => $r['by_name'] ?? 'Former employee', 'since' => $r['locked_at']],
        dms_report_rows('SELECT d.id, d.name, d.folder_id, d.locked_at, u.name AS by_name FROM dms_documents d LEFT JOIN users u ON u.id = d.locked_by
                         WHERE d.workspace_id = ? AND d.deleted_at IS NULL AND d.locked_by IS NOT NULL AND d.locked_at < NOW() - INTERVAL ? DAY ORDER BY d.locked_at LIMIT 10',
                        'si', [$id, DMS_REPORT_STALE_CHECKOUT_DAYS]));
    $shares = dms_report_one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_shares'")
        ? dms_report_one('SELECT COUNT(*) FROM dms_shares s JOIN dms_documents d ON d.id = s.document_id WHERE d.workspace_id = ? AND d.deleted_at IS NULL
                          AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)', 's', [$id]) : 0;

    return [
        'workspace' => ['id' => $id, 'label' => $ws['project_code'] . ' / ' . $ws['department']],
        'period' => ['days' => $days, 'per' => $per, 'from' => $bars[0]['start'], 'to' => end($bars)['end']],
        'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i'),
        'now' => $now, 'in_period' => $period, 'bars' => $bars,
        'by_type' => $byType, 'by_class' => $byClass, 'reviews' => $reviews,
        'top_files' => $topFiles, 'uploaders' => $uploaders,
        'attention' => ['stale_checkouts' => $stale, 'stale_days' => DMS_REPORT_STALE_CHECKOUT_DAYS, 'active_shares' => $shares],
    ];
}

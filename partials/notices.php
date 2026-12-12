<?php
/* Notice board helpers, shared by notices.php, notices_admin.php and the home page section.
   Live = not archived, publish_at in the past, not expired. Staff notices need a signed-in session that is still
   valid (signed in after the account's last password change, the same rule db.php applies). */

/* Notice times are India time, like the database clock (NOW()); PHP here may run in UTC, so every conversion names the zone. */
function notices_tz(): DateTimeZone { static $tz; return $tz ??= new DateTimeZone('Asia/Kolkata'); }
function notices_ts(string $dt): int { return (new DateTimeImmutable($dt, notices_tz()))->getTimestamp(); }
function notices_fmt(?string $dt, string $fmt): string { return $dt ? (new DateTimeImmutable($dt, notices_tz()))->format($fmt) : ''; }
function notices_now(string $fmt): string { return (new DateTimeImmutable('now', notices_tz()))->format($fmt); }

const NOTICE_CATEGORIES = ['circular' => 'Circular', 'downtime' => 'ERP downtime', 'manual' => 'New manual', 'general' => 'General'];

/** A DB connection that never stops the page: null when the database cannot be reached (the section is then left out). */
function notices_conn()
{
    global $conn;
    if (isset($conn) && $conn instanceof mysqli) return $conn;
    try {
        require_once dirname(__DIR__) . '/config/database.php';
        $c = portal_db_connect();
        return $c ?: null;
    } catch (Throwable $e) {
        error_log('[notices] ' . $e->getMessage());
        return null;
    }
}

/** True when the session belongs to a signed-in user whose sign-in is still valid. */
function notices_staff($c): bool
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid <= 0 || !$c) return false;
    $st = mysqli_prepare($c, "SELECT UNIX_TIMESTAMP(pw_changed_at) FROM users WHERE id = ? AND status = 'active'");
    mysqli_stmt_bind_param($st, 'i', $uid);
    mysqli_stmt_execute($st);
    $r = mysqli_fetch_row(mysqli_stmt_get_result($st));
    return $r && ($r[0] === null || (float) $r[0] <= (float) ($_SESSION['auth_at'] ?? 0));
}

/** Live notices, pinned first then newest. $category null = all. Returns [rows, total]. */
function notices_live($c, bool $staff, int $limit, int $offset = 0, ?string $category = null): array
{
    if (!$c) return [[], 0];
    $where = "archived_at IS NULL AND publish_at <= NOW() AND (expires_at IS NULL OR expires_at > NOW())"
           . ($staff ? "" : " AND audience = 'public'")
           . ($category !== null ? " AND category = ?" : "");
    try {
        $st = mysqli_prepare($c, "SELECT COUNT(*) FROM notices WHERE $where");
        if ($category !== null) mysqli_stmt_bind_param($st, 's', $category);
        mysqli_stmt_execute($st);
        $total = (int) mysqli_fetch_row(mysqli_stmt_get_result($st))[0];
        $st = mysqli_prepare($c, "SELECT id, title, body, category, audience, link_url, pinned, publish_at, expires_at
                                  FROM notices WHERE $where ORDER BY pinned DESC, publish_at DESC, id DESC LIMIT ? OFFSET ?");
        if ($category !== null) mysqli_stmt_bind_param($st, 'sii', $category, $limit, $offset);
        else mysqli_stmt_bind_param($st, 'ii', $limit, $offset);
        mysqli_stmt_execute($st);
        return [mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC), $total];
    } catch (Throwable $e) {   // table missing on a server where portal_notices.sql was not run yet
        error_log('[notices] ' . $e->getMessage());
        return [[], 0];
    }
}

/** A link is either a page of this portal (name.php with a simple query) or an https address. */
function notices_link_ok(string $u): bool
{
    if ($u === '') return true;
    if (strlen($u) > 300) return false;
    if (preg_match('~^[a-z0-9_\-]+\.php(\?[a-zA-Z0-9_=&%\-.]*)?(#[a-zA-Z0-9_\-]*)?$~', $u)) return true;
    if (!preg_match('~^https://[^\s<>"\'\\\\]+$~', $u)) return false;
    $p = parse_url($u);
    return is_array($p) && !empty($p['host']) && empty($p['user']) && empty($p['pass']);
}

function notices_is_external(?string $u): bool
{
    return is_string($u) && str_starts_with($u, 'https://');
}

/** Notice body: plain text, escaped, blank lines become paragraphs. */
function notices_body_html(string $body): string
{
    $out = '';
    foreach (preg_split('/\R{2,}/', trim($body)) as $p) {
        $out .= '<p>' . nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8'), false) . '</p>';
    }
    return $out;
}

/** "11 Dec 2026" in India time (the server clock is IST). */
function notices_date(?string $dt): string
{
    return notices_fmt($dt, 'j M Y');
}

function notices_is_new(?string $dt): bool
{
    return $dt && notices_ts($dt) > time() - 7 * 86400;
}

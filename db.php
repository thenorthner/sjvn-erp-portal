<?php
require_once __DIR__ . '/partials/session.php';

require_once __DIR__ . '/config/database.php';   /* credentials from SJVN_DB_* env vars or config/database.local.php */
$conn = portal_db_connect();

if (!$conn) {
    die("DB Connection Failed");
}

/* partials/session.php ended this session for being idle (now, or on an earlier page without a database): record it. */
if (!empty($_SESSION['idle_ended_uid'])) {
    require_once __DIR__ . '/dms/portal_audit.php';
    portal_audit('session_timeout', (int) $_SESSION['idle_ended_uid'], (string) $_SESSION['idle_ended_uid']);
    unset($_SESSION['idle_ended_uid']);
}

/* A session signed in before the account's password was last changed (or whose account is gone) is signed out:
   a password reset or change ends every other open session. auth_at is set at sign-in. */
if (!empty($_SESSION['user_id']) && PHP_SAPI !== 'cli') {
    $pwSt = mysqli_prepare($conn, "SELECT UNIX_TIMESTAMP(pw_changed_at), status FROM users WHERE id = ?");
    $pwUid = (int) $_SESSION['user_id'];
    mysqli_stmt_bind_param($pwSt, 'i', $pwUid);
    mysqli_stmt_execute($pwSt);
    $pwRow = mysqli_fetch_row(mysqli_stmt_get_result($pwSt));
    if (!$pwRow || $pwRow[1] !== 'active' || ($pwRow[0] !== null && (float) $pwRow[0] > (float) ($_SESSION['auth_at'] ?? 0))) {   // deactivated, or signed in before the last password change
        $_SESSION = [];
        session_regenerate_id(true);
    }
    unset($pwSt, $pwUid, $pwRow);
}

/**
 * Admin-only portal endpoints (save_user, update, delete, edit): the role is read from the database on every
 * request, never trusted from the session (a demoted admin loses power at once). Ends the request otherwise.
 */
function portal_require_admin($conn, bool $needCsrf = false): array
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    $row = null;
    if ($uid > 0) {
        $st = mysqli_prepare($conn, "SELECT id, name, role FROM users WHERE id = ? AND status = 'active'");
        mysqli_stmt_bind_param($st, 'i', $uid);
        mysqli_stmt_execute($st);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    }
    if (!$row || $row['role'] !== 'admin') {
        http_response_code(403);
        exit($uid > 0 ? "Unauthorized" : "Unauthorized: you are not signed in, or your session has ended. Sign in again.");
    }
    $_SESSION['role'] = 'admin';
    if ($needCsrf && !portal_csrf_ok()) {
        http_response_code(403);
        exit("The request was refused (security token). Reload the page and try again.");
    }
    return $row;
}

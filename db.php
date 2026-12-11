<?php
require_once __DIR__ . '/partials/session.php';

$conn = mysqli_connect("localhost", "root", "", "sjvn");

if (!$conn) {
    die("DB Connection Failed");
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
        $st = mysqli_prepare($conn, "SELECT id, name, role FROM users WHERE id = ?");
        mysqli_stmt_bind_param($st, 'i', $uid);
        mysqli_stmt_execute($st);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    }
    if (!$row || $row['role'] !== 'admin') {
        http_response_code(403);
        exit("Unauthorized");
    }
    $_SESSION['role'] = 'admin';
    if ($needCsrf && !portal_csrf_ok()) {
        http_response_code(403);
        exit("The request was refused (security token). Reload the page and try again.");
    }
    return $row;
}

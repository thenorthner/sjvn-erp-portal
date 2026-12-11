<?php
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';

$admin = portal_require_admin($conn, true);   // role from the DB + CSRF token

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Use POST");
}
$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0) exit("No ID received");
$adminId = (int) $admin['id'];
if ($id === $adminId) {
    portal_audit('user_delete', $adminId, (string) $id, 'denied', 'self-delete refused');
    exit("You cannot delete your own account.");
}

/* One transaction, as in update.php: the admin rows are locked so two admins cannot delete each other at the same
   moment and leave the portal with no admin, and the caller's own role is checked again under the lock. */
$err = null;
$deleted = 0;
try {
    mysqli_begin_transaction($conn);

    $res = mysqli_query($conn, "SELECT id, status FROM users WHERE role = 'admin' FOR UPDATE");
    $adminIds = [];   // active admins only: a deactivated admin cannot sign in, so it does not keep the portal managed
    while ($r = mysqli_fetch_row($res)) if ($r[1] === 'active') $adminIds[] = (int) $r[0];

    $st = mysqli_prepare($conn, "SELECT role, status FROM users WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    $old = mysqli_fetch_assoc(mysqli_stmt_get_result($st));

    if (!in_array($adminId, $adminIds, true)) {
        $err = "Your account is no longer an admin.";
    } elseif (!$old) {
        $err = "User not found";
    } elseif ($old['status'] === 'active') {
        $err = "Deactivate this account first. Deleting removes it for good, so only a deactivated account can be deleted.";
    } elseif ($old['role'] === 'admin' && count(array_diff($adminIds, [$id])) < 1) {
        $err = "This is the last admin account. Make another user an admin first.";
    }
    if ($err !== null) {
        mysqli_rollback($conn);
        portal_audit('user_delete', $adminId, (string) $id, 'denied', $err);
        exit($err);
    }

    $st = mysqli_prepare($conn, "DELETE FROM users WHERE id = ?");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    $deleted = mysqli_stmt_affected_rows($st);
    mysqli_commit($conn);
} catch (mysqli_sql_exception $e) {
    try { mysqli_rollback($conn); } catch (Throwable $x) {}
    portal_audit('user_delete', $adminId, (string) $id, 'error', 'delete failed');
    exit("Delete failed");
}
if ($deleted > 0) {
    // DMS: role assignments cascade; owned documents keep owner NULL until a Dept Admin transfers them
    portal_audit('user_delete', $adminId, (string) $id);
    echo "User deleted successfully";
} else {
    portal_audit('user_delete', $adminId, (string) $id, 'denied', 'User not found');
    echo "User not found";
}

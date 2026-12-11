<?php
/* Deactivate or reactivate a user account (ERP admins only). Deactivating keeps the account, its audit history and its
   DMS records, refuses sign-in, ends every open session at once (pw_changed_at moves on, so db.php signs older sessions
   out) and cancels unused password-reset links. A reason is required and both actions are audited. The admin rows are
   locked, as in update.php and delete.php, so the last active admin can never be deactivated. */
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';

$admin = portal_require_admin($conn, true);   // role from the DB + CSRF token
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Use POST'); }

$adminId = (int) $admin['id'];
$id      = (int) ($_POST['id'] ?? 0);
$act     = $_POST['act'] ?? '';
$reason  = is_string($_POST['reason'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $_POST['reason'])) : '';
$action  = $act === 'reactivate' ? 'user_reactivate' : 'user_deactivate';

if (!in_array($act, ['deactivate', 'reactivate'], true) || $id <= 0) { http_response_code(400); exit('Error: unknown request.'); }
if ($id === $adminId) {
    portal_audit($action, $adminId, (string) $id, 'denied', 'own account');
    exit('Error: you cannot change the status of your own account. Ask another admin.');
}
if ($act === 'deactivate' && (mb_strlen($reason) < 5 || mb_strlen($reason) > 300 || !mb_check_encoding($reason, 'UTF-8'))) {
    exit('Error: write a reason of 5 to 300 characters, for example "Retired on 30.11.2026".');
}

$err = null;
try {
    mysqli_begin_transaction($conn);
    $res = mysqli_query($conn, "SELECT id, status FROM users WHERE role = 'admin' FOR UPDATE");
    $activeAdmins = [];
    while ($r = mysqli_fetch_row($res)) if ($r[1] === 'active') $activeAdmins[] = (int) $r[0];

    $st = mysqli_prepare($conn, "SELECT name, role, status FROM users WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    $old = mysqli_fetch_assoc(mysqli_stmt_get_result($st));

    if (!in_array($adminId, $activeAdmins, true)) {
        $err = 'Error: your account is no longer an admin.';
    } elseif (!$old) {
        $err = 'Error: user not found.';
    } elseif ($act === 'deactivate' && $old['status'] !== 'active') {
        $err = 'Error: this account is already deactivated.';
    } elseif ($act === 'reactivate' && $old['status'] === 'active') {
        $err = 'Error: this account is already active.';
    } elseif ($act === 'deactivate' && $old['role'] === 'admin' && count(array_diff($activeAdmins, [$id])) < 1) {
        $err = 'Error: this is the last active admin account. Make another user an admin first.';
    }
    if ($err !== null) {
        mysqli_rollback($conn);
        portal_audit($action, $adminId, (string) $id, 'denied', $err);
        exit($err);
    }

    if ($act === 'deactivate') {
        $st = mysqli_prepare($conn, "UPDATE users SET status = 'inactive', deactivated_at = NOW(), deactivated_by = ?, deactivation_reason = ?,
                                            pw_changed_at = NOW(6) WHERE id = ?");
        mysqli_stmt_bind_param($st, 'isi', $adminId, $reason, $id);
        mysqli_stmt_execute($st);
        $st = mysqli_prepare($conn, "UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
    } else {
        /* the old reason stays in the audit log; the account starts clean, and its wrong-password and 2FA locks are cleared */
        $st = mysqli_prepare($conn, "UPDATE users SET status = 'active', deactivated_at = NULL, deactivated_by = NULL, deactivation_reason = NULL,
                                            pw_failures = 0, pw_locked_until = NULL, otp_failures = 0, otp_locked_until = NULL WHERE id = ?");
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
    }
    mysqli_commit($conn);
} catch (mysqli_sql_exception $e) {
    try { mysqli_rollback($conn); } catch (Throwable $x) {}
    portal_audit($action, $adminId, (string) $id, 'error', 'update failed');
    exit('Error: the change could not be saved. Try again.');
}

portal_audit($action, $adminId, (string) $id, 'success', $act === 'deactivate' ? 'reason=' . $reason : null);
echo $act === 'deactivate'
    ? $old['name'] . ' was deactivated. They are signed out everywhere and cannot sign in.'
    : $old['name'] . ' was reactivated and can sign in again.';

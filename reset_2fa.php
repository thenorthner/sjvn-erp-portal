<?php
/* Admin: reset another user's two-factor authentication (lost or changed phone).
   POST only, admin role read from the DB, CSRF token, a written reason, never on your own account.
   Clears the authenticator secret, the code counters and every backup code; the user sets 2FA up again at next sign-in.
   Every attempt is written to the audit log with the reason. */
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';

$admin = portal_require_admin($conn, true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Use POST'); }

$adminId = (int) $admin['id'];
$id      = (int) ($_POST['id'] ?? 0);
$reason  = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
$reason  = preg_replace('/\s+/u', ' ', $reason);

if ($id <= 0) exit('No user selected.');
if ($id === $adminId) {
    portal_audit('user_2fa_reset', $adminId, (string) $id, 'denied', 'own account');
    exit('You cannot reset your own two-factor authentication. Ask another admin.');
}
if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
    exit('Write a reason of 10 to 300 characters, for example how you confirmed who asked.');
}

try {
    mysqli_begin_transaction($conn);
    $st = mysqli_prepare($conn, "SELECT id, (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa FROM users WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    if (!$row) { mysqli_rollback($conn); exit('User not found'); }

    $st = mysqli_prepare($conn, "UPDATE users SET totp_secret = NULL, otp_failures = 0, otp_locked_until = NULL, otp_last_step = NULL, pw_failures = 0, pw_locked_until = NULL WHERE id = ?");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    $st = mysqli_prepare($conn, "DELETE FROM user_backup_codes WHERE user_id = ?");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    mysqli_commit($conn);
} catch (Throwable $e) {
    try { mysqli_rollback($conn); } catch (Throwable $x) {}
    error_log('[reset_2fa] ' . $e->getMessage());
    portal_audit('user_2fa_reset', $adminId, (string) $id, 'error', 'reset failed');
    exit('Reset failed. Try again.');
}
portal_audit('user_2fa_reset', $adminId, (string) $id, 'success',
    ((int) $row['has_2fa'] === 1 ? '' : '2FA was already off; ') . 'reason: ' . mb_substr($reason, 0, 300));
echo 'Two-factor authentication was reset. The user sets it up again at their next sign-in.';

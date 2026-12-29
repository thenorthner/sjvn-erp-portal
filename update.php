<?php
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/mailer.php';          // password rules
require_once __DIR__ . '/partials/account_rules.php';   // phone and employee ID rules

$admin = portal_require_admin($conn, true);   // role from the DB + CSRF token

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    exit("Invalid request");
}

$id          = (int) ($_POST['id'] ?? 0);
$text        = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$name        = trim($text('name'));
$employee_id = trim($text('employee_id'));
$phone       = portal_phone_clean($_POST['phone'] ?? '');
$email       = trim($text('email'));
$department  = $text('department');
$role        = $text('role');

$allowedDepts = ["ALL", "HR", "Finance", "Commercial", "PM", "PO", "ESS"];
if ($id <= 0 || $name === '' || $employee_id === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150
    || !in_array($department, $allowedDepts, true) || !in_array($role, ['admin', 'user'], true)) {
    exit("Error: check the fields and try again.");
}

$adminId = (int) $admin['id'];
$pwChanged = $text('password') !== '';
if ($pwChanged && ($why = portal_password_problem($text('password'), $email))) exit("Error: choose another password. $why");
if (!portal_accounts_lock($conn)) exit("Error: another account is being saved right now. Try again.");

/* One transaction: the admin rows are locked so two admins cannot demote each other at the same moment and leave
   the portal with no admin, and the caller's own role is checked again under the lock. */
$cleanup = null;
$err = null;
try {
    mysqli_begin_transaction($conn);

    $res = mysqli_query($conn, "SELECT id, status FROM users WHERE role = 'admin' FOR UPDATE");
    $adminIds = [];   // active admins only: a deactivated admin cannot sign in, so it does not keep the portal managed
    while ($r = mysqli_fetch_row($res)) if ($r[1] === 'active') $adminIds[] = (int) $r[0];

    $st = mysqli_prepare($conn, "SELECT name, role, employee_id, phone FROM users WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    $old = mysqli_fetch_assoc(mysqli_stmt_get_result($st));

    if (!in_array($adminId, $adminIds, true)) {
        $err = "Error: your account is no longer an admin.";
    } elseif (!$old) {
        $err = "Error: user not found.";
    } elseif ($id === $adminId && $role !== $old['role']) {
        $err = "Error: you cannot change your own role. Ask another admin.";
    } elseif ($old['role'] === 'admin' && $role !== 'admin' && count(array_diff($adminIds, [$id])) < 1) {
        $err = "Error: this is the last admin account. Make another user an admin first.";
    // an older account may still hold an odd name, a repeated ID or an odd phone number: only a changed value is checked
    } elseif ($name !== trim((string) $old['name']) && ($why = portal_name_problem($name))) {
        $err = "Error: $why";
    } elseif ($employee_id !== trim((string) $old['employee_id']) && ($why = portal_employee_id_problem($employee_id))) {
        $err = "Error: $why";
    } elseif ($phone !== portal_phone_clean($old['phone']) && !portal_phone_ok($phone)) {
        $err = "Error: enter a phone number with 10 to 15 digits, for example +91 98765 43210.";
    } elseif (mb_strtolower($employee_id) !== mb_strtolower(trim((string) $old['employee_id'])) && portal_employee_id_taken($conn, $employee_id, $id)) {
        $err = "Error: another account already has this employee ID.";
    }
    if ($err !== null) {
        mysqli_rollback($conn);
        exit($err);
    }

    $roleChanged = $role !== $old['role'];
    $sets  = "name=?, employee_id=?, phone=?, email=?, department=?, role=?";
    $types = 'ssssss';
    $args  = [$name, $employee_id, $phone, $email, $department, $role];
    if ($roleChanged) {
        // role_changed_by: the DMS refuses grants and break-glass approvals between this admin and this account
        $sets .= ", role_changed_at=NOW(), role_changed_by=?";
        $types .= 'i';
        $args[] = $adminId;
    }
    if ($pwChanged) {
        $sets .= ", password=?, pw_changed_at=NOW(6)";   // signs out the user's other sessions (db.php)
        $types .= 's';
        $args[] = password_hash($text('password'), PASSWORD_DEFAULT);
    }
    $types .= 'i';
    $args[] = $id;
    $st = mysqli_prepare($conn, "UPDATE users SET $sets WHERE id=?");
    mysqli_stmt_bind_param($st, $types, ...$args);
    mysqli_stmt_execute($st);

    /* A Super Admin (users.role 'admin') never holds a workspace content role: on promotion, remove the user's
       Dept Admin / Contributor / Viewer / Project Admin assignments and their own (user-principal) folder ACL allow entries. Deny entries stay: they still narrow
       what a Super Admin can read during break-glass. */
    if ($roleChanged && $role === 'admin') {
        $st = mysqli_prepare($conn, "DELETE FROM dms_role_assignments
                                     WHERE user_id = ? AND role IN ('dept_admin','contributor','viewer','project_admin')");
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
        $roles = mysqli_stmt_affected_rows($st);
        $principal = (string) $id;
        $st = mysqli_prepare($conn, "DELETE FROM dms_acl WHERE principal_type = 'user' AND principal = ? AND effect = 'allow'");
        mysqli_stmt_bind_param($st, 's', $principal);
        mysqli_stmt_execute($st);
        $acls = mysqli_stmt_affected_rows($st);
        // files shared with them on their own must not come back if they stop being an admin later
        require_once __DIR__ . '/dms/lib/shares.php';
        $endedShares = dms_shares_end_for($id, null, $adminId);
        $cleanup = "removed $roles workspace/project role(s) and $acls user ACL allow entr" . ($acls === 1 ? 'y' : 'ies') . " (deny entries kept)";
    }

    mysqli_commit($conn);
} catch (mysqli_sql_exception $ex) {
    try { mysqli_rollback($conn); } catch (Throwable $x) {}
    portal_audit('user_update', $adminId, (string) $id, 'error', 'update failed');
    exit("Error: the update failed (is the email already in use?)");
}

portal_audit('user_update', $adminId, (string) $id, 'success',
    ($roleChanged ? "role {$old['role']}→$role; " : '') . ($pwChanged ? 'password reset; ' : '') . "dept=$department");
if ($cleanup !== null) {
    portal_audit('role_cleanup_on_promote', $adminId, (string) $id, 'success', $cleanup);
    dms_shares_ended_audit($endedShares, $id, 'made a Super Admin', $adminId);
}
echo "User Updated Successfully";

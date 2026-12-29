<?php
/* Rules every way of making or changing a portal account shares: Create user (save_user.php), Edit user (update.php)
   and the CSV import (users_import.php). Password rules are in partials/mailer.php (portal_password_problem). */

/** The phone as stored (single spaces), and whether it is 10 to 15 digits, as in My profile. */
function portal_phone_clean($v): string
{
    return is_string($v) ? trim((string) preg_replace('/\s+/', ' ', $v)) : '';
}
function portal_phone_ok(string $phone): bool
{
    $n = strlen((string) preg_replace('/\D/', '', $phone));
    return preg_match('/^\+?[0-9][0-9 \-]{8,18}$/', $phone) === 1 && $n >= 10 && $n <= 15;
}

/** What is wrong with a person's name or employee ID (typed by an admin), or null. The ID rule is the one of the CSV import. */
function portal_name_problem(string $name): ?string
{
    if (mb_strlen($name) >= 2 && mb_strlen($name) <= 100
        && preg_match("/^\\p{L}[\\p{L}\\p{M}\\p{N}\\x{200C}\\x{200D} .,'\\x{2019}()&\\/-]*$/Du", $name)) return null;
    return 'enter a name of 2 to 100 characters that starts with a letter, without symbols such as < or >.';
}
function portal_employee_id_problem(string $id): ?string
{
    return preg_match('/^[A-Za-z0-9\/-]{2,50}$/D', $id) ? null : 'the employee ID is 2 to 50 letters, digits, - or /.';
}

/**
 * One account change at a time: users.employee_id has no unique index (old data may hold repeats), so "is this ID
 * free?" and the write that follows must not overlap with another admin's. The lock ends with the request.
 */
function portal_accounts_lock($conn): bool
{
    return (int) mysqli_fetch_row(mysqli_query($conn, "SELECT GET_LOCK('portal_accounts', 15)"))[0] === 1;
}

/** True when another account (any status) already has this employee ID. Call it under portal_accounts_lock(). */
function portal_employee_id_taken($conn, string $employeeId, int $exceptUserId = 0): bool
{
    $st = mysqli_prepare($conn, 'SELECT 1 FROM users WHERE LOWER(TRIM(employee_id)) = LOWER(?) AND id <> ? LIMIT 1');
    mysqli_stmt_bind_param($st, 'si', $employeeId, $exceptUserId);
    mysqli_stmt_execute($st);
    return (bool) mysqli_fetch_row(mysqli_stmt_get_result($st));
}

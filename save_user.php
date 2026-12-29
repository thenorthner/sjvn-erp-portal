<?php
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/mailer.php';          // password rules
require_once __DIR__ . '/partials/account_rules.php';   // phone and employee ID rules

$admin = portal_require_admin($conn, true);   // role from the DB + CSRF token

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    exit("Invalid request");
}

$text  = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$name  = trim($text('name'));
$emp   = trim($text('employee_id'));
$phone = portal_phone_clean($_POST['phone'] ?? '');
$email = trim($text('email'));
$plainPassword = $text('password');
$dept  = $text('department');
$role  = $text('role');

$allowedDepts = ["ALL", "HR", "Finance", "Commercial", "PM", "PO", "ESS"];
if ($name === '' || $emp === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150
    || $plainPassword === '' || !in_array($dept, $allowedDepts, true) || !in_array($role, ['admin', 'user'], true)) {
    exit("Error: fill every field and check the email address.");
}
if ($why = portal_name_problem($name) ?? portal_employee_id_problem($emp)) exit("Error: $why");
if (!portal_phone_ok($phone)) exit("Error: enter a phone number with 10 to 15 digits, for example +91 98765 43210.");
if ($why = portal_password_problem($plainPassword, $email)) exit("Error: choose another password. $why");
if (!portal_accounts_lock($conn)) exit("Error: another account is being saved right now. Try again.");
if (portal_employee_id_taken($conn, $emp)) exit("Error: another account already has this employee ID.");

$pass = password_hash($plainPassword, PASSWORD_DEFAULT);
$creatorId = (int) $admin['id'];   // created_by: the DMS refuses grants and break-glass approvals between creator and account
$st = mysqli_prepare($conn, "INSERT INTO users (name, employee_id, phone, email, password, department, role, role_changed_at, created_by) VALUES (?,?,?,?,?,?,?,NOW(),?)");
mysqli_stmt_bind_param($st, 'sssssssi', $name, $emp, $phone, $email, $pass, $dept, $role, $creatorId);

try {
    mysqli_stmt_execute($st);
} catch (mysqli_sql_exception $e) {
    exit("Error: the user was not created (is the email already in use?)");
}
$newId = (string) mysqli_insert_id($conn);
portal_audit('user_create', (int) $admin['id'], $newId, 'success', "role=$role dept=$dept");

// The password is never sent by email: the admin hands it over in person and the user changes it.
$message = "Hello $name,\n\nAn SJVN ERP account has been created for you.\n\nEmail: $email\nRole: $role\nDepartment: $dept\n\n"
         . "Your administrator will give you your first password in person. At your first sign-in you will link Google Authenticator.\n";
@mail($email, "Your ERP Account Created", $message, "From: erp@sjvn.com");

echo "User created successfully";

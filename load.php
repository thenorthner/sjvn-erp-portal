<?php
include "db.php";
portal_require_admin($conn);   // the user directory is for admins only (role read from the DB)
include "partials/icons.php";

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

/* only the columns shown; the TOTP secret and the password hash are never loaded here */
$q = mysqli_query($conn, "SELECT id, name, email, employee_id, phone, department, role,
                                 (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa
                          FROM users ORDER BY id DESC");

$e = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$initials = function ($name) {
  $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
  $out = '';
  foreach (array_slice($parts, 0, 2) as $p) { $out .= mb_strtoupper(mb_substr($p, 0, 1)); }
  return $out !== '' ? $out : '?';
};
$count = $q ? mysqli_num_rows($q) : 0;

echo "<section class='panel-box' aria-labelledby='users-h'>";
echo "<div class='panel-head'><h2 id='users-h'>All users</h2><p>" . $count . ($count === 1 ? " account" : " accounts") . "</p></div>";

if($count==0){

  echo "<p class='muted'>No users yet. Create the first one from Create user.</p>";

}else{

  echo "
  <div class='tbl-wrap'>
  <table class='tbl'>
    <caption class='sr-only'>ERP user accounts, newest first</caption>
    <thead>
    <tr>
      <th scope='col'>Name</th>
      <th scope='col'>Employee ID</th>
      <th scope='col'>Phone</th>
      <th scope='col'>Department</th>
      <th scope='col'>Role</th>
      <th scope='col'>Two-factor authentication</th>
      <th scope='col'><span class='sr-only'>Actions</span></th>
    </tr>
    </thead>
    <tbody>
  ";

  while($r = mysqli_fetch_assoc($q)){

    $id    = (int) $r['id'];
    $name  = $e($r['name']);
    $dept  = ($r['department'] === 'ALL') ? 'All departments' : $e($r['department']);
    $admin = ($r['role'] === 'admin');
    $twoFa = !empty($r['has_2fa']);

    echo "
    <tr>
      <td><div class='who'><span class='avatar' aria-hidden='true'>" . $e($initials($r['name'])) . "</span><div><b>{$name}</b><small>" . $e($r['email']) . "</small></div></div></td>
      <td class='num'>" . $e($r['employee_id']) . "</td>
      <td class='num'>" . $e($r['phone']) . "</td>
      <td>{$dept}</td>
      <td><span class='role" . ($admin ? " role--admin" : "") . "'>" . ($admin ? "Admin" : ($r['role'] === 'user' ? "User" : $e($r['role']))) . "</span></td>
      <td>" . ($twoFa ? "<span class='tfa tfa--on'>" . icon('shield-check') . "On</span>" : "<span class='tfa tfa--off'>Off</span>") . "</td>
      <td>
        <div class='row-actions'>
          <button type='button' onclick='editUser({$id})' class='btn btn--secondary btn--sm' aria-label='Edit {$name}'>Edit</button>
          <button type='button' onclick='deleteUser({$id})' class='btn btn--secondary btn--sm btn--danger' aria-label='Delete {$name}'>Delete</button>
        </div>
      </td>
    </tr>
    ";
  }

  echo "</tbody></table></div>";
}

echo "</section>";
?>

<?php
include "db.php";
portal_require_admin($conn);   // the user directory is for admins only (role read from the DB)
include "partials/icons.php";

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

/* only the columns shown; the TOTP secret and the password hash are never loaded here */
$q = mysqli_query($conn, "SELECT id, name, email, employee_id, phone, department, role, status, deactivated_at, deactivation_reason,
                                 (totp_secret IS NOT NULL AND totp_secret <> '') AS has_2fa
                          FROM users ORDER BY status = 'active' DESC, id DESC");
$inactiveN = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM users WHERE status <> 'active'"))[0] ?? 0);

$e = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$initials = function ($name) {
  $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
  $out = '';
  foreach (array_slice($parts, 0, 2) as $p) { $out .= mb_strtoupper(mb_substr($p, 0, 1)); }
  return $out !== '' ? $out : '?';
};
$count = $q ? mysqli_num_rows($q) : 0;

echo "<section class='panel-box' aria-labelledby='users-h'>";
echo "<div class='panel-head'><h2 id='users-h'>All users</h2><p>" . $count . ($count === 1 ? " account" : " accounts") . ($inactiveN ? " · {$inactiveN} deactivated, listed last" : "") . "</p>"
   . "<a class='btn btn--secondary btn--sm' href='users_import.php'>" . icon('upload') . "Import from CSV</a></div>";

if($count==0){

  echo "<p class='muted'>No users yet. Create the first one from Create user.</p>";

}else{

  echo "
  <div class='tbl-wrap'>
  <table class='tbl'>
    <caption class='sr-only'>ERP user accounts, active first, newest first</caption>
    <thead>
    <tr>
      <th scope='col'>Name</th>
      <th scope='col'>Employee ID</th>
      <th scope='col'>Phone</th>
      <th scope='col'>Department</th>
      <th scope='col'>Role</th>
      <th scope='col'><abbr title='Two-factor authentication'>2FA</abbr></th>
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
    $active = $r['status'] === 'active';
    $self  = $id === (int) ($_SESSION['user_id'] ?? 0);
    $since = $r['deactivated_at'] ? date('d.m.Y', strtotime($r['deactivated_at'])) : '';

    echo "
    <tr" . ($active ? "" : " class='is-inactive'") . ">
      <td><div class='who'><span class='avatar' aria-hidden='true'>" . $e($initials($r['name'])) . "</span><div><b>{$name}</b><small>" . $e($r['email']) . "</small>" . ($active ? "" : "<span class='ustat ustat--off' title='" . $e($r['deactivation_reason']) . "'>Deactivated {$since}</span>") . "</div></div></td>
      <td class='num'>" . $e($r['employee_id']) . "</td>
      <td class='num'>" . $e($r['phone']) . "</td>
      <td>{$dept}</td>
      <td><span class='role" . ($admin ? " role--admin" : "") . "'>" . ($admin ? "Admin" : ($r['role'] === 'user' ? "User" : $e($r['role']))) . "</span></td>
      <td>" . ($twoFa ? "<span class='tfa tfa--on'>" . icon('shield-check') . "On</span>" : "<span class='tfa tfa--off'>Off</span>") . "</td>
      <td>
        <div class='row-actions'>
          " . ($active ? "<button type='button' data-act='editUser' data-id='{$id}' class='btn btn--secondary btn--sm' aria-label='Edit {$name}'>Edit</button>" : "") . "
          " . ($active && $twoFa && !$self ? "<button type='button' data-act='reset2fa' data-id='{$id}' class='btn btn--secondary btn--sm' aria-label='Reset two-factor authentication for {$name}'>Reset 2FA</button>" : "") . "
          " . ($self ? "" : ($active
              ? "<button type='button' data-act='deactivateUser' data-id='{$id}' data-name='{$name}' class='btn btn--secondary btn--sm btn--danger' aria-label='Deactivate {$name}'>Deactivate</button>"
              : "<button type='button' data-act='reactivateUser' data-id='{$id}' data-name='{$name}' class='btn btn--secondary btn--sm' aria-label='Reactivate {$name}'>Reactivate</button>
                 <button type='button' data-act='deleteUser' data-id='{$id}' data-name='{$name}' class='btn btn--secondary btn--sm btn--danger' aria-label='Delete {$name} for good'>Delete</button>")) . "
        </div>
      </td>
    </tr>
    ";
  }

  echo "</tbody></table></div>";
}

echo "</section>";
?>

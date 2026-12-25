<?php
include "db.php";

// ADMIN ONLY (role read from the database)
portal_require_admin($conn);

// CHECK ID
if (!isset($_GET['id'])) {
    exit("No ID provided");
}

$id = intval($_GET['id']);

// FETCH USER
$q = mysqli_query($conn, "SELECT * FROM users WHERE id=" . (int) $id);

if (!$q || mysqli_num_rows($q) == 0) {
    exit("User not found");
}

$user = mysqli_fetch_assoc($q);
$e = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>

<section class="panel-box" aria-labelledby="edit-h">
  <div class="panel-head">
    <h2 id="edit-h">Edit <?= $e($user['name']) ?></h2>
    <p><?= $e($user['email']) ?></p>
  </div>

  <form class="form" id="editForm" method="POST" action="update.php">
    <p class="form__note">All fields marked with an asterisk (<abbr class="req" title="required">*</abbr>) are required.</p>

    <input type="hidden" name="id" value="<?= (int) $user['id'] ?>">
    <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">

    <div class="field">
      <label for="eu-name">Full name <abbr class="req" title="required">*</abbr></label>
      <input id="eu-name" name="name" value="<?= $e($user['name']) ?>" autocomplete="name" required>
    </div>
    <div class="field">
      <label for="eu-emp">Employee ID <abbr class="req" title="required">*</abbr></label>
      <input id="eu-emp" name="employee_id" value="<?= $e($user['employee_id']) ?>" autocomplete="off" required>
    </div>
    <div class="field">
      <label for="eu-phone">Phone number<?php if (trim((string) $user['phone']) !== ''): ?> <abbr class="req" title="required">*</abbr><?php endif; ?></label>
      <input id="eu-phone" name="phone" type="tel" value="<?= $e($user['phone']) ?>" autocomplete="tel" aria-describedby="eu-phone-hint"<?= trim((string) $user['phone']) !== '' ? ' required' : '' ?>>
      <span class="form__note" id="eu-phone-hint">10 to 15 digits, for example +91 98765 43210.</span>
    </div>
    <div class="field">
      <label for="eu-email">Email <abbr class="req" title="required">*</abbr></label>
      <input id="eu-email" name="email" type="email" value="<?= $e($user['email']) ?>" autocomplete="email" required>
    </div>

    <!-- PASSWORD OPTIONAL -->
    <div class="field">
      <label for="eu-pass">New password</label>
      <input id="eu-pass" type="password" name="password" autocomplete="new-password" minlength="10" maxlength="72" aria-describedby="eu-pass-hint">
      <span class="form__note" id="eu-pass-hint">Leave blank to keep the current password. A new one needs at least 10 characters, without common words or number runs.</span>
    </div>

    <div class="field">
      <label for="eu-dept">Department <abbr class="req" title="required">*</abbr></label>
      <select id="eu-dept" name="department" required>
        <?php
        $depts = ["ALL","HR","Finance","Commercial","PM","PO","ESS"];
        foreach($depts as $d){
          $sel = ($user['department'] == $d) ? "selected" : "";
          $label = ($d === "ALL") ? "All departments" : $d;
          echo "<option value='$d' $sel>$label</option>";
        }
        ?>
      </select>
    </div>

    <div class="field">
      <label for="eu-role">Role <abbr class="req" title="required">*</abbr></label>
      <select id="eu-role" name="role" required>
        <option value="user"  <?= $user['role']=="user"?"selected":"" ?>>User</option>
        <option value="admin" <?= $user['role']=="admin"?"selected":"" ?>>Admin</option>
      </select>
    </div>

    <div class="btn-row">
      <button type="submit" class="btn btn--primary">Update user</button>
      <button type="button" class="btn btn--secondary" data-act="viewUsers">Back to users</button>
    </div>

  </form>
</section>

<script nonce="<?= portal_csp_nonce() ?>">
/* runs only when edit.php is opened on its own; inside the dashboard the form arrives by fetch and
   admin_dashboard.php handles its submit (scripts set through innerHTML never run) */
document.getElementById("editForm").onsubmit = function(e){
  e.preventDefault();

  let formData = new FormData(this);

  fetch("update.php", {
    method: "POST",
    body: formData
  })
  .then(res => res.text())
  .then(msg => {
    alert(msg);

    // reload users list
    if (typeof viewUsers === "function") viewUsers();
    else window.location.href = "admin_dashboard.php";
  });
};
</script>

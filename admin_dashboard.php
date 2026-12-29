<?php
include "db.php";

if (!isset($_SESSION['role']) || (int) ($_SESSION['user_id'] ?? 0) <= 0) {
  header("Location: login.php");
  exit;
}
/* The session role can be stale (the user may have been demoted), so the role is read again from the users table.
   Only an admin sees this page; anyone else goes to their own dashboard (or sign-in if the account is gone). */
$adminCheck = mysqli_prepare($conn, "SELECT role FROM users WHERE id = ?");
$adminUid = (int) $_SESSION['user_id'];
mysqli_stmt_bind_param($adminCheck, 'i', $adminUid);
mysqli_stmt_execute($adminCheck);
$adminRow = mysqli_fetch_assoc(mysqli_stmt_get_result($adminCheck));
if (!$adminRow) {
  header("Location: login.php");
  exit;
}
$_SESSION['role'] = (string) $adminRow['role'];
if ($adminRow['role'] !== 'admin') {
  header("Location: " . ($adminRow['role'] === 'user' ? 'user_dashboard.php' : 'login.php'));
  exit;
}

$role = $_SESSION['role'];
$department = $_SESSION['department'] ?? '';

/* the one PHP addition: real counts for the overview, read from the users table */
$countOf = function (string $sql) use ($conn): int {
  $r = mysqli_query($conn, $sql);
  if (!$r) return 0;
  $row = mysqli_fetch_row($r);
  return (int) ($row[0] ?? 0);
};
$totalUsers = $countOf("SELECT COUNT(*) FROM users WHERE status = 'active'");
$adminUsers = $countOf("SELECT COUNT(*) FROM users WHERE status = 'active' AND role = 'admin'");
$plainUsers = $countOf("SELECT COUNT(*) FROM users WHERE status = 'active' AND role = 'user'");
$twoFaUsers = $countOf("SELECT COUNT(*) FROM users WHERE status = 'active' AND totp_secret IS NOT NULL AND totp_secret <> ''");
$deptCounts = [];
$dq = mysqli_query($conn, "SELECT department, COUNT(*) AS n FROM users WHERE status = 'active' GROUP BY department");
if ($dq) { while ($d = mysqli_fetch_assoc($dq)) { $deptCounts[(string) $d['department']] = (int) $d['n']; } }
$allDeptUsers = $deptCounts['ALL'] ?? 0;

$departments = [
  'HR'         => 'users',
  'Finance'    => 'coins',
  'Commercial' => 'chart-line',
  'PM'         => 'folder-kanban',
  'PO'         => 'receipt',
  'ESS'        => 'user-round',
];
$isAdmin  = ($role === 'admin');
$whoName  = $_SESSION['name'] ?? '';
$whoEmail = $_SESSION['email'] ?? '';
$deptLabel = fn($d) => $d === 'ALL' ? 'All departments' : $d;
$people = fn($n) => $n . ($n === 1 ? ' user' : ' users');

$pageTitle    = 'Admin Dashboard | SJVN ERP Portal | SJVN Limited';
$pageDesc     = 'Manage SJVN ERP Portal user accounts: see users by department, create users and change their roles.';
$pageKeywords = 'SJVN ERP admin dashboard, user accounts, departments, roles, two-factor authentication';
$pageUpdated  = '2026-12-10';
$pageKey      = '';
$footerMode = 'app';
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';
?>
</head>
<body class="page-admin">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1" class="app">
  <aside class="app-side" aria-label="Dashboard">
    <div class="app-side__who">
      <b><?= htmlspecialchars($whoName !== '' ? $whoName : ($isAdmin ? 'Administrator' : 'Signed in')) ?></b>
      <?php if ($whoEmail !== ''): ?><span><?= htmlspecialchars($whoEmail) ?></span><?php endif; ?>
      <span><?= $isAdmin ? 'Admin' : 'User' ?> · <?= htmlspecialchars($deptLabel($department)) ?></span>
    </div>
    <button class="app-nav" type="button" data-view="overview" aria-current="page" data-act="dashboard"><?= icon('layout-dashboard') ?>Overview</button>
    <?php if ($isAdmin): ?>
    <button class="app-nav" type="button" data-view="users" data-act="viewUsers"><?= icon('users') ?>Users</button>
    <button class="app-nav" type="button" data-view="create" data-act="createUser"><?= icon('user-plus') ?>Create user</button>
    <?php endif; ?>
    <a class="app-nav" href="dms.php"><?= icon('folder-open') ?>Documents</a>
    <a class="app-nav" href="notices_admin.php"><?= icon('megaphone') ?>Notices</a>
    <a class="app-nav" href="manuals_feedback.php"><?= icon('thumbs-up') ?>Manual feedback</a>
    <a class="app-nav" href="feedback_admin.php"><?= icon('mail') ?>Feedback messages</a>
    <a class="app-nav" href="profile.php"><?= icon('circle-user') ?>My profile</a>
    <a class="app-nav" href="directory.php"><?= icon('users') ?>Employee directory</a>
    <a class="app-nav" href="security.php"><?= icon('shield-check') ?>Account security</a>
    <a class="app-nav" href="index.php"><?= icon('house') ?>Home</a>
    <?php require_once __DIR__ . '/partials/signout.php'; ?>
    <?= portal_signout_button('app-nav app-nav--end', icon('log-out') . 'Sign out', 'Sign out of SJVN ERP?') ?>
  </aside>

  <div class="app-main">
    <?php $crumbs = [['Admin Dashboard']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
    <div class="app-head">
      <div>
        <h1 id="view-h" tabindex="-1"><?= $isAdmin ? 'Admin overview' : 'Your dashboard' ?></h1>
        <p id="view-line"><?= $isAdmin ? 'Every ERP user account, by role and by department.' : 'Your department on the SJVN ERP portal.' ?></p>
      </div>
      <?php if ($isAdmin): ?>
      <button class="btn btn--primary" type="button" id="head-action" data-act="createUser">Create user</button>
      <?php endif; ?>
    </div>

    <p class="flash" id="flash" role="status"></p>

    <div id="content">
      <!-- overview -->
      <div class="app-view app-view--stack" data-view="overview">
        <?php if ($isAdmin): ?>
        <dl class="kpis" aria-label="User accounts">
          <div class="kpi"><dt>Total users</dt><dd><?= $totalUsers ?></dd></div>
          <div class="kpi"><dt>Admins</dt><dd><?= $adminUsers ?></dd></div>
          <div class="kpi"><dt>Users</dt><dd><?= $plainUsers ?></dd></div>
          <div class="kpi"><dt>Two-factor authentication (2FA) on</dt><dd><?= $twoFaUsers ?></dd></div>
        </dl>
        <section class="panel-box" aria-labelledby="dept-h">
          <div class="panel-head">
            <h2 id="dept-h">Departments</h2>
            <p><?= $people($allDeptUsers) ?> with access to all departments</p>
          </div>
          <ul class="dept-grid" role="list">
            <?php foreach ($departments as $d => $ic): ?>
            <li class="dept"><span class="ic-tile"><?= icon($ic) ?></span><b><?= $d ?></b><span><?= $people($deptCounts[$d] ?? 0) ?></span></li>
            <?php endforeach; ?>
          </ul>
        </section>
        <?php else: ?>
        <section class="panel-box" aria-labelledby="dept-h">
          <h2 id="dept-h">Your department</h2>
          <ul class="dept-grid dept-grid--one" role="list">
            <li class="dept"><span class="ic-tile"><?= icon($departments[$department] ?? 'building-2') ?></span><b><?= htmlspecialchars($deptLabel($department)) ?></b><span><?= $people($deptCounts[$department] ?? 0) ?></span></li>
          </ul>
        </section>
        <?php endif; ?>
      </div>

      <?php if ($isAdmin): ?>
      <!-- create user -->
      <div class="app-view" data-view="create" hidden>
        <section class="panel-box" aria-labelledby="create-h">
          <h2 id="create-h">New user account</h2>
          <form class="form" id="createForm" method="POST" action="save_user.php">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(portal_csrf_token()) ?>">
            <p class="form__note">All fields marked with an asterisk (<abbr class="req" title="required">*</abbr>) are required.</p>
            <div class="field">
              <label for="cu-name">Full name <abbr class="req" title="required">*</abbr></label>
              <input id="cu-name" name="name" autocomplete="name" required>
            </div>
            <div class="field">
              <label for="cu-emp">Employee ID <abbr class="req" title="required">*</abbr></label>
              <input id="cu-emp" name="employee_id" autocomplete="off" required>
            </div>
            <div class="field">
              <label for="cu-phone">Phone number <abbr class="req" title="required">*</abbr></label>
              <input id="cu-phone" name="phone" type="tel" autocomplete="tel" inputmode="tel" aria-describedby="cu-phone-hint" required>
              <span class="form__note" id="cu-phone-hint">10 to 15 digits, for example +91 98765 43210.</span>
            </div>
            <div class="field">
              <label for="cu-email">Email <abbr class="req" title="required">*</abbr></label>
              <input id="cu-email" name="email" type="email" autocomplete="email" required>
            </div>
            <div class="field">
              <label for="cu-pass">Password <abbr class="req" title="required">*</abbr></label>
              <input id="cu-pass" name="password" type="password" autocomplete="new-password" minlength="10" maxlength="72" aria-describedby="cu-pass-hint" required>
              <span class="form__note" id="cu-pass-hint">At least 10 characters. Avoid common words, number runs such as 12345 and the email name.</span>
            </div>
            <div class="field">
              <label for="cu-dept">Department <abbr class="req" title="required">*</abbr></label>
              <select id="cu-dept" name="department" required>
                <option value="">(Choose a department)</option>
                <option value="ALL">All departments</option>
                <?php foreach ($departments as $d => $ic): ?><option value="<?= $d ?>"><?= $d ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="cu-role">Role <abbr class="req" title="required">*</abbr></label>
              <select id="cu-role" name="role" required>
                <option value="">(Choose a role)</option>
                <option value="user">User</option>
                <option value="admin">Admin</option>
              </select>
            </div>
            <p class="form__note">The sign-in details are emailed to this address. At their first sign-in the user links Google Authenticator for two-factor sign-in.</p>
            <div class="btn-row">
              <button class="btn btn--primary" type="submit">Create user</button>
            </div>
            <p class="form__status" data-form-status></p>
          </form>
        </section>
      </div>

      <!-- users and edit: filled from load.php and edit.php -->
      <div class="app-view" data-view="remote" id="remote" hidden></div>
      <?php endif; ?>
    </div>
  </div>
</main>

<?php include 'footer.php'; ?>

<script nonce="<?= portal_csp_nonce() ?>">
const allDepartments = ["HR","Finance","Commercial","PM","PO","ESS"];
const userRole = <?= json_encode($role) ?>;
const userDept = <?= json_encode($department) ?>;

const content  = document.getElementById("content");
const viewH    = document.getElementById("view-h");
const viewLine = document.getElementById("view-line");
const flashEl  = document.getElementById("flash");
const headBtn  = document.getElementById("head-action");
const remote   = document.getElementById("remote");

const heads = {
  overview: userRole === "admin"
    ? ["Admin overview", "Every ERP user account, by role and by department."]
    : ["Your dashboard", "Your department on the SJVN ERP portal."],
  users:  ["Users", "Every account on the portal, newest first."],
  create: ["Create user", "Give an employee a sign-in to the SJVN ERP portal."],
  edit:   ["Edit user", "Change a user's details, department or role."]
};

function flash(msg, ok){
  flashEl.textContent = msg || "";
  flashEl.classList.toggle("flash--err", !!msg && !ok);
}

/* show one view: the nav button for it gets aria-current, the h1 and its line follow */
function show(view, panel, keepFlash){
  if(!keepFlash) flash("");
  content.querySelectorAll(".app-view").forEach(v => { v.hidden = v.dataset.view !== panel; });
  document.querySelectorAll(".app-side [data-view]").forEach(b => {
    if(b.dataset.view === (view === "edit" ? "users" : view)) b.setAttribute("aria-current", "page"); else b.removeAttribute("aria-current");
  });
  const h = heads[view];
  viewH.textContent = h[0];
  viewLine.textContent = h[1];
  if(headBtn) headBtn.hidden = view === "create" || view === "edit";
}

function focusHead(){ viewH.focus({ preventScroll: true }); window.scrollTo({ top: 0 }); }

/* the overview counts are drawn by PHP: after a user is created, changed or deleted, Overview reloads the page */
let countsStale = false;
const failed = () => flash("Not loaded: the connection failed. Try again.", false);

function dashboard(){
  if(countsStale){ window.location.reload(); return; }
  show("overview", "overview");
}

function viewUsers(keepFlash){
  if(!remote) return;
  fetch("load.php")
    .then(res=>res.text())
    .then(data=>{
      remote.innerHTML = data;
      show("users", "remote", keepFlash === true);
      focusHead();
    })
    .catch(failed);
}

function createUser(){
  if(!remote) return;
  show("create", "create");
  focusHead();
}

function deleteUser(id, name){
  if(!confirm("Delete " + (name || "this user") + " for good?\n\nThis removes the account and cannot be undone. Their audit history stays. To only stop them signing in, keep the account deactivated instead.")) return;
  const fd = new FormData();
  fd.append("id", id);
  fd.append("_csrf", <?= json_encode(portal_csrf_token()) ?>);
  fetch("delete.php", { method: "POST", body: fd })
    .then(r=>r.text())
    .then(msg=>{
      const ok = /deleted successfully/i.test(msg);
      if(ok) countsStale = true;
      flash(msg.trim(), ok);
      viewUsers(true);
    })
    .catch(failed);
}

function setStatus(id, act, name){
  let reason = "";
  if(act === "deactivate"){
    reason = prompt("Deactivate " + (name || "this user") + "?\n\nThey are signed out everywhere and cannot sign in. The account, its history and its documents stay, and you can reactivate it later.\n\nWrite the reason (5 to 300 characters), for example \"Retired on 30.11.2026\". It goes into the audit log.");
    if(reason === null) return;
  } else if(!confirm("Reactivate " + (name || "this user") + "? They can sign in again with their password and two-factor code.")) {
    return;
  }
  const fd = new FormData();
  fd.append("id", id);
  fd.append("act", act);
  fd.append("reason", reason);
  fd.append("_csrf", <?= json_encode(portal_csrf_token()) ?>);
  fetch("user_status.php", { method: "POST", body: fd })
    .then(r=>r.text())
    .then(msg=>{
      const ok = /was (de|re)activated/i.test(msg);
      if(ok) countsStale = true;
      flash(msg.trim(), ok);
      viewUsers(true);
    })
    .catch(failed);
}

function reset2fa(id){
  const reason = prompt("Reset two-factor authentication for this user?\n\nOnly do this after you have confirmed who is asking (for example by phone or in person). Write the reason (10 to 300 characters). It goes into the audit log.");
  if(reason === null) return;
  const fd = new FormData();
  fd.append("id", id);
  fd.append("reason", reason);
  fd.append("_csrf", <?= json_encode(portal_csrf_token()) ?>);
  fetch("reset_2fa.php", { method: "POST", body: fd })
    .then(r=>r.text())
    .then(msg=>{
      const ok = /was reset/i.test(msg);
      if(ok) countsStale = true;
      flash(msg.trim(), ok);
      viewUsers(true);
    })
    .catch(failed);
}

function editUser(id){
  fetch("edit.php?id="+id)
    .then(r=>r.text())
    .then(data=>{
      remote.innerHTML = data;
      /* checked by checkForm on submit, so the browser's own bubble never runs first */
      const form = remote.querySelector("#editForm");
      if(form) form.noValidate = true;
      show("edit", "remote");
      focusHead();
    })
    .catch(failed);
}


/* the edit form arrives by fetch, after system.js has bound its forms: the same checks, done here */
function checkForm(form){
  let first = null;
  form.querySelectorAll("input, select, textarea").forEach(el => {
    if(el.type === "hidden") return;
    let err = el.closest(".field") && el.closest(".field").querySelector(".field__error");
    if(!err && el.closest(".field")){
      err = document.createElement("p");
      err.className = "field__error"; err.hidden = true; err.id = el.id + "-err";
      el.closest(".field").append(err);
      el.setAttribute("aria-describedby", ((el.getAttribute("aria-describedby") || "") + " " + err.id).trim());
    }
    if(el.checkValidity()){ el.removeAttribute("aria-invalid"); if(err) err.hidden = true; }
    else { el.setAttribute("aria-invalid", "true"); if(err){ err.textContent = el.validationMessage; err.hidden = false; } if(!first) first = el; }
  });
  if(first) first.focus();
  return !first;
}

document.addEventListener("DOMContentLoaded", () => {
  /* create user: sent to save_user.php by fetch, its answer shown in the status line above (no page change) */
  const createForm = document.getElementById("createForm");
  if(createForm){
    createForm.addEventListener("submit", e => {
      if(e.defaultPrevented) return; // system.js found a field to fix
      e.preventDefault();
      const btn = createForm.querySelector('[type="submit"]');
      btn.disabled = true; btn.setAttribute("aria-busy", "true");
      fetch("save_user.php", { method: "POST", body: new FormData(createForm) })
        .then(r => r.text())
        .then(msg => {
          const ok = /created successfully/i.test(msg);
          flash(msg.trim(), ok);
          if(ok){ createForm.reset(); countsStale = true; }
          focusHead();
        })
        .catch(() => flash("Not sent: the connection failed. Your entries are still here; try again.", false))
        .finally(() => { btn.disabled = false; btn.removeAttribute("aria-busy"); });
    });
  }

  /* edit user: posted to update.php, then back to the users list */
  if(remote){
    remote.addEventListener("submit", e => {
      const form = e.target.closest("#editForm");
      if(!form) return;
      e.preventDefault();
      form.noValidate = true;
      if(!checkForm(form)) return;
      fetch("update.php", { method: "POST", body: new FormData(form) })
        .then(res => res.text())
        .then(msg => {
          const ok = /updated successfully/i.test(msg);
          flash(msg.trim(), ok);
          if(ok){ countsStale = true; viewUsers(true); }   // refused: the form stays, with what was typed
          else focusHead();
        })
        .catch(() => flash("Not sent: the connection failed. Your changes are still here; try again.", false));
    });
  }
});

dashboard();
portalActions.register({
  dashboard: function(){ dashboard(); },
  viewUsers: function(){ viewUsers(); },
  createUser: function(){ createUser(); },
  editUser: function(el){ editUser(Number(el.dataset.id)); },
  reset2fa: function(el){ reset2fa(Number(el.dataset.id)); },
  deactivateUser: function(el){ setStatus(Number(el.dataset.id), "deactivate", el.dataset.name); },
  reactivateUser: function(el){ setStatus(Number(el.dataset.id), "reactivate", el.dataset.name); },
  deleteUser: function(el){ deleteUser(Number(el.dataset.id), el.dataset.name); }
});
</script>
</body>
</html>

<?php
/* Import user accounts from a CSV file (ERP admins only), in two steps: upload and check every row, then confirm.
   Columns: name, employee_id, email, phone, department. Every imported account is an ordinary user: admins are still
   made one at a time from Create user. No password is in the file: each account gets an unusable random password,
   and the admin can email each person a one-time link (valid 72 hours) to set their own. The checked rows wait in the
   admin's session, so the confirm step needs no second upload; everything is audited. */
require_once __DIR__ . '/partials/session.php';
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
include "db.php";
require_once __DIR__ . '/dms/portal_audit.php';
require_once __DIR__ . '/partials/mailer.php';
require_once __DIR__ . '/partials/account_rules.php';
$admin = portal_require_admin($conn);
$aid = (int) $admin['id'];
header('Cache-Control: no-store, private');

const IMP_MAX_ROWS  = 500;
const IMP_MAX_BYTES = 1048576;
const IMP_LINK_HRS  = 72;
const IMP_COLS      = ['name', 'employee_id', 'email', 'phone', 'department'];
const IMP_DEPTS     = ['HR', 'Finance', 'Commercial', 'PM', 'PO', 'ESS'];   /* as in Create user; "All departments" is given one by one */

if (($_GET['template'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sjvn-users-template.csv"');
    header('X-Content-Type-Options: nosniff');
    echo "name,employee_id,email,phone,department\r\n";
    echo "Asha Verma,SJ10452,asha.verma@sjvn.nic.in,+91 9876543210,Finance\r\n";
    exit;
}

$e = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$errors = [];
$preview = $_SESSION['user_import'] ?? null;
if ($preview && ($preview['by'] !== $aid || $preview['at'] < time() - 1800)) { $preview = null; unset($_SESSION['user_import']); }
$done = $_SESSION['user_import_done'] ?? null;
$sending = $done && $done['mailed'] === null;   /* the emails are still going out: the notice is kept */
if ($sending) {   /* finished meanwhile, in the session of an earlier sign-in: the audit log has the count */
    $st = mysqli_prepare($conn, "SELECT detail FROM dms_audit_log WHERE user_id = ? AND action = 'user_import' AND result = 'success' ORDER BY id DESC LIMIT 5");
    mysqli_stmt_bind_param($st, 'i', $aid);
    mysqli_stmt_execute($st);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st)) as [$d]) {
        if (str_starts_with((string) $d, "batch={$done['batch']} ") && preg_match('/ mailed=(\d+)$/', (string) $d, $m)) { $done['mailed'] = (int) $m[1]; $sending = false; }
    }
}
$stopped = $sending && $done['at'] < time() - 1800;   /* never finished: the server was stopped meanwhile */
if (!$sending || $stopped) unset($_SESSION['user_import_done']);

/** Checks one data row; returns [clean row, problem or null]. */
function imp_check(array $r, array $seenEmail, array $seenEmp, array $dbEmail, array $dbEmp): array
{
    $c = [];
    foreach (IMP_COLS as $i => $k) $c[$k] = trim((string) preg_replace('/\s+/u', ' ', (string) ($r[$i] ?? '')));
    $c['email'] = mb_strtolower($c['email']);
    $deptMap = array_combine(array_map('mb_strtolower', IMP_DEPTS), IMP_DEPTS);
    $c['department'] = $deptMap[mb_strtolower($c['department'])] ?? $c['department'];
    if (mb_strlen($c['name']) < 2 || mb_strlen($c['name']) > 100) return [$c, 'Name must be 2 to 100 characters'];
    if (!preg_match('/^\p{L}[\p{L}\p{M}\x{200C}\x{200D} .\'-]*$/u', $c['name'])) return [$c, 'Name can have letters, spaces, dots, hyphens and apostrophes only'];
    if (!preg_match('/^[A-Za-z0-9\/-]{2,50}$/', $c['employee_id'])) return [$c, 'Employee ID: 2 to 50 letters, digits, - or /'];
    if (!filter_var($c['email'], FILTER_VALIDATE_EMAIL) || strlen($c['email']) > 150) return [$c, 'Not a valid email address'];
    if ($c['phone'] !== '' && !portal_phone_ok($c['phone'])) return [$c, 'Phone: 10 to 15 digits, or leave it empty'];
    if (!in_array($c['department'], IMP_DEPTS, true)) return [$c, 'Department must be one of ' . implode(', ', IMP_DEPTS)];
    if (isset($dbEmail[$c['email']])) return [$c, 'An account with this email already exists'];
    if (isset($dbEmp[mb_strtolower($c['employee_id'])])) return [$c, 'An account with this employee ID already exists'];
    if (isset($seenEmail[$c['email']])) return [$c, 'This email is already on row ' . $seenEmail[$c['email']]];
    if (isset($seenEmp[mb_strtolower($c['employee_id'])])) return [$c, 'This employee ID is already on row ' . $seenEmp[mb_strtolower($c['employee_id'])]];
    return [$c, null];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) {
        $errors[] = 'The request was refused (security token). Reload the page and try again.';
    } elseif (isset($_POST['cancel'])) {
        unset($_SESSION['user_import']);
        header('Location: users_import.php'); exit;
    } elseif (isset($_POST['check'])) {
        unset($_SESSION['user_import']); $preview = null;
        $f = $_FILES['csv'] ?? null;
        if (!$f || !is_array($f) || ($f['error'] ?? 4) === UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Choose a CSV file first.';
        } elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            $errors[] = 'The file did not upload. Files up to 1 MB are accepted.';
        } elseif ($f['size'] > IMP_MAX_BYTES) {
            $errors[] = 'The file is larger than 1 MB. Split it into smaller files.';
        } elseif (!preg_match('/\.csv$/i', (string) $f['name'])) {
            $errors[] = 'Upload a .csv file. In Excel: File, Save as, CSV UTF-8.';
        } else {
            $raw = (string) file_get_contents($f['tmp_name']);
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);   /* Excel's UTF-8 mark */
            if (!str_contains($raw, "\n")) $raw = str_replace("\r", "\n", $raw);   /* "CSV (Macintosh)": lines end in CR alone */
            if (!mb_check_encoding($raw, 'UTF-8')) {
                $errors[] = 'The file is not UTF-8 text. In Excel, save it as "CSV UTF-8".';
            } elseif (str_contains($raw, "\0")) {
                $errors[] = 'This is not a text CSV file.';
            } else {
                $fh = fopen('php://temp', 'r+'); fwrite($fh, $raw); rewind($fh);
                $head = fgetcsv($fh, 0, ',', '"', '');
                $head = array_map(static fn($h) => mb_strtolower(trim((string) $h)), $head ?: []);
                if ($head !== IMP_COLS) {
                    $errors[] = 'The first row must be exactly: ' . implode(', ', IMP_COLS) . '. Download the template to start from it.';
                } else {
                    $dbEmail = $dbEmp = [];
                    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT LOWER(email), LOWER(employee_id) FROM users')) as [$em, $ep]) { $dbEmail[$em] = 1; $dbEmp[$ep] = 1; }
                    $rows = []; $seenEmail = $seenEmp = []; $n = 1; $tooMany = false;
                    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                        $n++;
                        if ($r === [null] || implode('', array_map('trim', array_map('strval', $r))) === '') continue;   /* empty line */
                        if (count($rows) >= IMP_MAX_ROWS) { $tooMany = true; break; }
                        [$c, $why] = imp_check($r, $seenEmail, $seenEmp, $dbEmail, $dbEmp);
                        if ($why === null && count($r) > count(IMP_COLS) && trim(implode('', array_slice($r, count(IMP_COLS)))) !== '') $why = 'The row has more than five columns';
                        if ($why === null) { $seenEmail[$c['email']] = $n; $seenEmp[mb_strtolower($c['employee_id'])] = $n; }
                        $rows[] = ['line' => $n, 'row' => $c, 'why' => $why];
                    }
                    fclose($fh);
                    if ($tooMany) $errors[] = 'The file has more than ' . IMP_MAX_ROWS . ' people. Split it into smaller files.';
                    elseif (!$rows) $errors[] = 'The file has no people in it, only the first row.';
                    else {
                        $preview = ['by' => $aid, 'at' => time(), 'file' => mb_substr(basename((string) $f['name']), 0, 120), 'rows' => $rows, 'token' => bin2hex(random_bytes(16))];
                        $_SESSION['user_import'] = $preview;
                    }
                }
            }
        }
    } elseif (isset($_POST['confirm'])) {
        if (!$preview && $done && hash_equals((string) $done['token'], (string) ($_POST['token'] ?? ''))) {
            /* Import pressed twice: the first press did it, and the notice says so */
        } elseif (!$preview || !hash_equals($preview['token'], (string) ($_POST['token'] ?? ''))) {
            $errors[] = 'This check has expired. Upload the file again.';
            $preview = null; unset($_SESSION['user_import']);
        } else {
            $sendLinks = ($_POST['send_links'] ?? '') === '1';
            $base = portal_base_url();
            $batch = date('Ymd-His') . '-' . substr($preview['token'], 0, 6);
            $made = []; $skipped = 0;
            /* A big file takes a while (accounts, then one email each): the page's time limit must not stop it half-way,
               and neither must a closed browser tab. */
            set_time_limit(0);
            ignore_user_abort(true);
            /* One random secret, thrown away at once, for the whole file: nobody knows it and each person sets their own.
               Hashing is slow on purpose, so one hash per row made a large file hit the time limit. */
            $pw = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
            $ins = mysqli_prepare($conn, "INSERT INTO users (name, employee_id, phone, email, password, department, role, role_changed_at, created_by, import_batch)
                                          VALUES (?, ?, ?, ?, ?, ?, 'user', NOW(), ?, ?)");
            /* all the accounts or none: a failure part-way leaves nothing behind, and the file can be sent again */
            $saved = false;
            if (portal_accounts_lock($conn)) {
                try {
                    mysqli_begin_transaction($conn);
                    foreach ($preview['rows'] as $it) {
                        if ($it['why'] !== null) continue;
                        $c = $it['row'];
                        if (portal_employee_id_taken($conn, $c['employee_id'])) { $skipped++; continue; }   /* someone took the ID since the check */
                        $phone = $c['phone'] !== '' ? $c['phone'] : null;
                        mysqli_stmt_bind_param($ins, 'ssssssis', $c['name'], $c['employee_id'], $phone, $c['email'], $pw, $c['department'], $aid, $batch);
                        try { mysqli_stmt_execute($ins); }
                        catch (mysqli_sql_exception $x) {   /* someone took the email since the check; anything else stops the import */
                            if ($x->getCode() !== 1062) throw $x;
                            $skipped++;
                            continue;
                        }
                        $made[] = ['id' => (int) mysqli_insert_id($conn)] + $c;
                    }
                    mysqli_commit($conn);
                    $saved = true;
                } catch (Throwable $x) {
                    try { mysqli_rollback($conn); } catch (Throwable $y) {}
                    error_log('[users_import] ' . $x->getMessage());
                }
                mysqli_query($conn, "SELECT RELEASE_LOCK('portal_accounts')");
            }
            if (!$saved) {
                portal_audit('user_import', $aid, null, 'error', "batch=$batch file={$preview['file']}: nothing was created");
                $errors[] = 'The import did not finish and no account was created. Try again.';
            } else {
                /* The accounts exist: this file cannot be confirmed twice. The session is saved now, not at the end, so
                   this holds even if the server stops during the emails, and the admin's other pages need not wait. */
                $bad = count(array_filter($preview['rows'], fn($it) => $it['why'] !== null));
                unset($_SESSION['user_import']);
                $_SESSION['user_import_done'] = ['made' => count($made), 'skipped' => $bad + $skipped, 'mailed' => $sendLinks && $base !== '' ? null : 0, 'at' => time(), 'token' => $preview['token'], 'links' => $sendLinks, 'base' => $base !== '', 'batch' => $batch];
                session_write_close();
                foreach ($made as $m) portal_audit('user_create', $aid, (string) $m['id'], 'success', "import batch=$batch dept={$m['department']}");
                $mailed = 0;
                if ($sendLinks && $base !== '') {
                    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
                    $tk = mysqli_prepare($conn, "INSERT INTO password_resets (user_id, email_tried, token_hash, ip, expires_at) VALUES (?, ?, ?, ?, NOW() + INTERVAL " . IMP_LINK_HRS . " HOUR)");
                    foreach ($made as $m) {
                        $token = bin2hex(random_bytes(32)); $hash = hash('sha256', $token);
                        try {
                            mysqli_stmt_bind_param($tk, 'isss', $m['id'], $m['email'], $hash, $ip);
                            mysqli_stmt_execute($tk);
                        } catch (mysqli_sql_exception $x) {   /* one account (deleted meanwhile, say) must not stop the others' links */
                            error_log('[users_import] no link for user ' . $m['id'] . ': ' . $x->getMessage());
                            continue;
                        }
                        $body = "Hello {$m['name']},\n\nAn SJVN ERP Portal account has been made for you (department: {$m['department']}).\n\n"
                              . "Set your password with this link within " . IMP_LINK_HRS . " hours:\n\n$base/reset_password.php?token=$token\n\n"
                              . "The link works once. At your first sign-in you will link Google Authenticator for two-factor sign-in.\n"
                              . "If the link has expired, use \"Forgot password?\" on the sign-in page.\n\n"
                              . "If you did not expect this email, tell the ERP & IT Applications Division at cs.sjvn@sjvn.nic.in.\n";
                        if (portal_send_mail($m['email'], 'Your SJVN ERP Portal account', $body)) $mailed++;
                    }
                }
                portal_audit('user_import', $aid, null, 'success', "batch=$batch file={$preview['file']} created=" . count($made) . " skipped=" . ($bad + $skipped) . " mailed=$mailed");
                session_start(['use_cookies' => 0]);   /* no cookie: it would replace that of a new sign-in made meanwhile */
                if ((int) ($_SESSION['user_id'] ?? 0) === $aid) {   /* still signed in: they may have signed out meanwhile */
                    $_SESSION['portal_last_seen'] = time();
                    $_SESSION['user_import_done'] = ['made' => count($made), 'skipped' => $bad + $skipped, 'mailed' => $mailed, 'token' => $preview['token'], 'links' => $sendLinks, 'base' => $base !== '', 'batch' => $batch];
                }
                header('Location: users_import.php'); exit;
            }
        }
    }
}

$ok = $preview ? count(array_filter($preview['rows'], fn($it) => $it['why'] === null)) : 0;
$bad = $preview ? count($preview['rows']) - $ok : 0;

$pageTitle    = 'Import users | SJVN ERP Portal';
$pageDesc     = 'Import SJVN ERP user accounts from a CSV file.';
$pageKeywords = '';
$pageKey      = '';
$pageUpdated  = '2026-12-11';
include 'partials/head.php';
include 'partials/icons.php';
?>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [['Dashboard', 'admin_dashboard.php'], ['Import users']]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h">Import users</h1>
      <p class="gp-lead">Add many ERP accounts at once from a CSV file. You check every row before anything is saved. Imported accounts are ordinary users; make admins one at a time from Create user.</p>
    </div>
  </section>

  <section class="gp-body" aria-label="Import users">
    <div class="wrap sec imp">
      <?php if ($done): ?>
      <p class="sec__note" role="status"><?= icon('check') ?><span><b><?= $done['made'] ?> <?= $done['made'] === 1 ? 'account' : 'accounts' ?> created</b><?= $done['skipped'] ? ', ' . $done['skipped'] . ' rows skipped' : '' ?>.
        <?php if ($stopped): ?>The set-password emails did not all go out. People without one can use “Forgot password?” on the sign-in page.<?php elseif ($sending): ?>The set-password emails are going out now. Reload this page in a few minutes to see how many were sent.<?php elseif ($done['links'] && $done['base']): ?><?= $done['mailed'] ?> set-password <?= $done['mailed'] === 1 ? 'email' : 'emails' ?> sent, each link valid for <?= IMP_LINK_HRS ?> hours.<?php if ($done['mailed'] < $done['made']): ?> The others got no email: they can use “Forgot password?” on the sign-in page.<?php endif; ?><?php elseif ($done['links']): ?>No emails were sent: the portal address (PORTAL_BASE_URL) is not set on this server. People can use “Forgot password?” on the sign-in page.<?php else: ?>No emails were sent. People set a password with “Forgot password?” on the sign-in page.<?php endif; ?>
        Batch <span class="num"><?= $e($done['batch']) ?></span>. <a href="admin_dashboard.php">See all users</a></span></p>
      <?php endif; ?>
      <?php if ($errors): ?>
      <div class="auth__error" role="alert"><?php foreach ($errors as $er): ?><p><?= $e($er) ?></p><?php endforeach; ?></div>
      <?php endif; ?>

      <?php if (!$preview): ?>
      <article class="sec__card" aria-labelledby="up-h">
        <h2 id="up-h">1. Upload the file</h2>
        <p class="sec__small">One person per row, with this first row: <code>name, employee_id, email, phone, department</code>. Phone may be empty. Department is one of <?= $e(implode(', ', IMP_DEPTS)) ?>. Up to <?= IMP_MAX_ROWS ?> people and 1 MB per file. In Excel, save as “CSV UTF-8”.</p>
        <p><a class="link" href="users_import.php?template=1" download><?= icon('download') ?> Download the template (.csv)</a></p>
        <form class="sec__form imp__form" method="POST" action="users_import.php" enctype="multipart/form-data">
          <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
          <div class="field"><label for="imp-file">CSV file</label>
            <input id="imp-file" name="csv" type="file" accept=".csv,text/csv" required></div>
          <div><button class="btn btn--primary" type="submit" name="check" value="1">Check the file</button></div>
        </form>
      </article>
      <?php else: ?>
      <article class="sec__card imp__card" aria-labelledby="pv-h">
        <h2 id="pv-h">2. Check and confirm</h2>
        <p class="sec__small"><b class="num"><?= $ok ?></b> <?= $ok === 1 ? 'person is' : 'people are' ?> ready to import from <span class="num"><?= $e($preview['file']) ?></span><?= $bad ? '; <b class="num imp__bad">' . $bad . '</b> ' . ($bad === 1 ? 'row has a problem and is' : 'rows have a problem and are') . ' skipped. Fix them in the file and import them later.' : '.' ?></p>
        <div class="tbl-wrap">
        <table class="prof__tbl imp__tbl">
          <caption class="sr-only">Rows in the file and whether each can be imported</caption>
          <thead><tr><th scope="col">Row</th><th scope="col">Name</th><th scope="col">Employee ID</th><th scope="col">Email</th><th scope="col">Phone</th><th scope="col">Department</th><th scope="col">Check</th></tr></thead>
          <tbody>
          <?php foreach ($preview['rows'] as $it): $c = $it['row']; ?>
            <tr<?= $it['why'] ? ' class="is-bad"' : '' ?>>
              <td class="num"><?= (int) $it['line'] ?></td>
              <td><?= $e($c['name']) ?></td>
              <td class="num"><?= $e($c['employee_id']) ?></td>
              <td><?= $e($c['email']) ?></td>
              <td class="num"><?= $e($c['phone']) ?></td>
              <td><?= $e($c['department']) ?></td>
              <td><?= $it['why'] ? '<span class="imp__why">' . $e($it['why']) . '</span>' : '<span class="ustat ustat--on">Ready</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <form class="imp__confirm" method="POST" action="users_import.php">
          <input type="hidden" name="_csrf" value="<?= $e(portal_csrf_token()) ?>">
          <input type="hidden" name="token" value="<?= $e($preview['token']) ?>">
          <label class="nad__check"><input type="checkbox" name="send_links" value="1" checked> Email each person a link to set their password (valid <?= IMP_LINK_HRS ?> hours)</label>
          <div class="nad__actions">
            <button class="btn btn--primary" type="submit" name="confirm" value="1"<?= $ok ? '' : ' disabled' ?>>Import <?= $ok ?> <?= $ok === 1 ? 'person' : 'people' ?></button>
            <button class="btn btn--secondary" type="submit" name="cancel" value="1" formnovalidate>Cancel</button>
          </div>
        </form>
      </article>
      <?php endif; ?>
    </div>
  </section>
</main>
<?php include 'footer.php'; ?>
</body>
</html>

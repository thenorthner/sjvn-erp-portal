<?php
/* Every DMS entry point (dms.php, dms_api.php, dms_admin.php, dms_audit.php) starts with:
     require __DIR__ . '/dms/bootstrap.php';
   It loads config, the DB, the session (with the 15-minute idle timeout), the signed-in user with their
   CURRENT roles read fresh from the database on every request (so a revoked role or deleted user loses
   access on their very next request), CSRF, and the security headers. */
define('DMS', true);
ob_start();   // nothing may reach the client before the headers below (stray output in included files)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once dirname(__DIR__) . '/partials/session.php';   // hardened cookie flags, shared CSRF token

$DMS_CFG = require __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/db.php';           // $conn
mysqli_set_charset($conn, 'utf8mb4');

require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/authz.php';
require_once __DIR__ . '/lib/quota.php';
require_once __DIR__ . '/lib/storage.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/ingest.php';
require_once __DIR__ . '/lib/setup_csv.php';
require_once __DIR__ . '/lib/viewpages.php';
require_once __DIR__ . '/lib/doctypes.php';
require_once __DIR__ . '/lib/mydocs.php';
require_once __DIR__ . '/lib/rendition.php';
require_once __DIR__ . '/lib/bulk.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/links.php';
require_once __DIR__ . '/lib/shares.php';
require_once __DIR__ . '/lib/compare.php';
require_once __DIR__ . '/lib/reports.php';
require_once __DIR__ . '/lib/intake.php';
require_once __DIR__ . '/lib/quarantine.php';   // Dept Admin review of files the antivirus blocked
require_once __DIR__ . '/lib/dsc.php';          // digital signatures (DSC / eSign) in PDFs
require_once __DIR__ . '/lib/searchtext.php';   // whether a document's words are searchable yet (OCR progress)
require_once __DIR__ . '/lib/findability.php';  // saved searches, folder checklist, suggested links, fields from text
require_once __DIR__ . '/lib/ratelimit.php';    // per-person limits on heavy actions (search, ZIP, …)
require_once __DIR__ . '/lib/approvals.php';    // two-person approval of Super Admin grants and the Project Admin reading flag

/* security headers for every DMS response (download/preview set their own stricter ones) */
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, private');
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");

/**
 * The signed-in user, loaded from the DB. Returns null when not signed in.
 * Enforces the idle timeout. Call dms_require_user() on every protected entry point.
 */
function dms_current_user(): ?array
{
    global $conn, $DMS_CFG;
    static $user = false;
    if ($user !== false) return $user;

    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) return $user = null;

    $now  = time();
    $last = (int) ($_SESSION['dms_last_seen'] ?? 0);   // set at sign-in; missing = treat as timed out
    if ($now - $last > $DMS_CFG['idle_timeout_s']) {
        // An open DMS page asking by itself must not sign out a person who is working on a portal page in another
        // window: it only gets "session ended" for the DMS. The next real DMS request ends the session as before.
        if (portal_background_request() && $now - (int) ($_SESSION['portal_last_seen'] ?? 0) <= $DMS_CFG['idle_timeout_s']) return $user = null;
        dms_audit('session_timeout', 'user', (string) $uid, null, 'success', null, $uid);
        $_SESSION = [];
        session_destroy();
        return $user = null;
    }
    // requests the open page sends by itself (review counter, OCR progress) are not activity: they must not keep an
    // unattended screen signed in (partials/session.php)
    if (!portal_background_request()) $_SESSION['dms_last_seen'] = $now;

    $st = $conn->prepare('SELECT id, name, email, employee_id, department, role FROM users WHERE id = ? AND status = \'active\'');
    $st->bind_param('i', $uid);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    if (!$row) { $_SESSION = []; return $user = null; }   // user deleted / separated → access gone

    $row['id'] = (int) $row['id'];
    $row['is_super'] = ($row['role'] === 'admin');
    $row['assignments'] = dms_load_assignments($row['id']);
    return $user = $row;
}

function dms_require_user(bool $json = false): array
{
    $u = dms_current_user();
    if ($u) return $u;
    if ($json) { dms_json(['error' => 'Your session has ended. Sign in again.'], 401); }
    header('Location: login.php');
    exit;
}

/* CSRF: one token per session, sent as X-CSRF-Token header or _csrf field on every state-changing request. */
function dms_csrf_token(): string
{
    return portal_csrf_token();
}

function dms_check_csrf(): void
{
    if (!portal_csrf_ok()) {
        dms_audit('csrf_rejected', null, null, null, 'denied');
        dms_json(['error' => 'The request was refused (security token). Reload the page and try again.'], 403);
    }
}

<?php
/* For assets/session-timeout.js: how many seconds until this session is signed out for being idle (partials/session.php).
   Asking does not count as use. With active=1 it does: the page sends that when a key, the pointer or scrolling was
   used, so that writing a long form keeps the session. With dms=1 the DMS clock is looked at and renewed as well.
   401 when nobody is signed in any more. */
$_GET['action'] = 'ping';   // before the session starts: portal_background_request()
require_once __DIR__ . '/partials/session.php';
require_once __DIR__ . '/db.php';   // ends the session of a deactivated account or after a password change
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$uid  = (int) ($_SESSION['user_id'] ?? 0);
$now  = time();
$dms  = ($_GET['dms'] ?? '') === '1';
$left = portal_idle_limit() - ($now - max((int) ($_SESSION['portal_last_seen'] ?? 0), (int) ($_SESSION['dms_last_seen'] ?? 0)));
if ($uid > 0 && $dms) {
    $dmsLeft = portal_idle_limit(true) - ($now - (int) ($_SESSION['dms_last_seen'] ?? 0));
    if ($dmsLeft < 0) $uid = 0;   // the DMS part has ended (dms/bootstrap.php); active=1 does not bring it back
    elseif (!portal_background_request()) { $_SESSION['dms_last_seen'] = $now; $dmsLeft = portal_idle_limit(true); }
    $left = min($left, $dmsLeft);
}
if ($uid <= 0) { http_response_code(401); exit('{"error":"Your session has ended. Sign in again."}'); }
echo json_encode(['idle_left' => max(0, $left)]);

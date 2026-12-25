<?php
require_once __DIR__ . '/client_ip.php';          // real client IP / HTTPS behind a trusted proxy (SJVN_TRUSTED_PROXIES)
require_once __DIR__ . '/security_headers.php';   // CSP, framing, HSTS (sent before any output)
/* The one place a session is started, for every portal page and the DMS.
   Cookie: HttpOnly, SameSite=Lax, Secure under HTTPS; strict mode so an unknown session id is never adopted. */
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

/* Idle sign-out for every page (docs/dbim-gigw-gap-report.md D11: 15 minutes). A session nobody has used for
   PORTAL_IDLE_TIMEOUT_MIN minutes (default: DMS_IDLE_TIMEOUT_MIN, then 15) is emptied here, before the page runs.
   Work in the DMS counts as use of the portal, so the later of the two clocks is taken. The DMS keeps its own,
   stricter clock (dms_last_seen, dms/bootstrap.php). */
if (!function_exists('portal_idle_check')) {
    /** True for a request a page sends by itself while perhaps nobody is working: the review counter, the OCR progress,
        and session_ping.php unless it says that a key, the pointer or scrolling was used (active=1). */
    function portal_background_request(): bool
    {
        $a = $_GET['action'] ?? '';
        return in_array($a, ['summary', 'text_status'], true) || ($a === 'ping' && ($_GET['active'] ?? '') !== '1');
    }

    /** Seconds without use until the sign-out: on the portal pages, or in the DMS. */
    function portal_idle_limit(bool $dms = false): int
    {
        $min = (int) (($dms ? '' : getenv('PORTAL_IDLE_TIMEOUT_MIN')) ?: getenv('DMS_IDLE_TIMEOUT_MIN') ?: 15);
        return max(1, $min) * 60;
    }

    function portal_idle_check(): void
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) return;
        $last = max((int) ($_SESSION['portal_last_seen'] ?? 0), (int) ($_SESSION['dms_last_seen'] ?? 0));
        if (time() - $last > portal_idle_limit()) {
            $_SESSION = ['idle_ended_uid' => $uid];   // nobody is signed in any more; db.php writes this to the audit log
            if (!headers_sent()) session_regenerate_id(true);
            return;
        }
        if (!portal_background_request()) $_SESSION['portal_last_seen'] = time();
    }
    if (session_status() === PHP_SESSION_ACTIVE) portal_idle_check();
}

/* CSRF token shared by the portal forms and the DMS (one per session). */
if (!function_exists('portal_csrf_token')) {
    function portal_csrf_token(): string
    {
        if (empty($_SESSION['dms_csrf'])) $_SESSION['dms_csrf'] = bin2hex(random_bytes(32));
        return $_SESSION['dms_csrf'];
    }

    /** True when the request carries the session's token (header X-CSRF-Token or field _csrf). */
    function portal_csrf_ok(): bool
    {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        return is_string($sent) && !empty($_SESSION['dms_csrf']) && hash_equals($_SESSION['dms_csrf'], $sent);
    }
}

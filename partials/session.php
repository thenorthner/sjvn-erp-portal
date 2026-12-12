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

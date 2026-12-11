<?php
require_once __DIR__ . '/error_handler.php';   // no PHP error details to visitors; 500 page
/* Security headers for every portal page (included from partials/session.php and partials/head.php, sent once).
   CSP: scripts only from this site (the QR code library is in assets/vendor) and inline scripts that carry this
   request's nonce; no inline event handlers (onclick= etc.), no plugins, no <base> hijack, forms post only here, and
   the portal cannot be framed by another site. Styles allow inline (style="" attributes are used for layout).
   DMS download/preview responses set their own stricter CSP; a CSP already sent is never replaced. */
if (!function_exists('portal_csp_nonce')) {
    function portal_csp_nonce(): string
    {
        static $nonce = null;
        if ($nonce === null) $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        return $nonce;
    }

    function portal_send_security_headers(): void
    {
        static $sent = false;
        if ($sent || headers_sent() || PHP_SAPI === 'cli') return;
        $sent = true;
        $have = [];
        foreach (headers_list() as $h) $have[strtolower(strtok($h, ':'))] = true;
        $set = static function (string $name, string $value) use ($have): void {
            if (!isset($have[strtolower($name)])) header($name . ': ' . $value);
        };
        $n = portal_csp_nonce();
        $set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-$n'",
            "style-src 'self' 'unsafe-inline'",
            "font-src 'self' data:",
            "img-src 'self' data: blob:",
            "connect-src 'self'",
            "frame-src 'self' blob: https://www.google.com",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]));
        $set('X-Frame-Options', 'SAMEORIGIN');
        $set('X-Content-Type-Options', 'nosniff');
        $set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $set('Cross-Origin-Opener-Policy', 'same-origin');
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        if ($https) $set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        header_remove('X-Powered-By');
    }
}
portal_send_security_headers();

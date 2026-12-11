<?php
/* Never show PHP error details to visitors: errors go to the server log; an uncaught exception or a fatal error
   answers 500 with the plain error page (500.html), or JSON for the API endpoints. Included by security_headers.php,
   so every portal page has it. A handler a page sets later (the DMS API sets its own) takes over from this one. */
if (!function_exists('portal_error_page')) {
    if (PHP_SAPI !== 'cli') {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');
    }

    function portal_error_page(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) return;   // part of the page is out already: nothing more can be done
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code(500);
        header_remove('Content-Disposition');
        header('Cache-Control: no-store');
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $isApi  = in_array($script, ['dms_api.php', 'dms_admin_api.php'], true)
               || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"ok":false,"error":"The server could not finish this request. Try again."}';
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        $page = __DIR__ . '/../500.html';
        echo is_file($page) ? file_get_contents($page) : 'The server could not finish this request. Try again.';
    }

    set_exception_handler(static function (Throwable $e): void {
        error_log('[portal] uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        portal_error_page();
    });

    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            portal_error_page();
        }
    });
}

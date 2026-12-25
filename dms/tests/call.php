<?php
/*
 * DMS test harness: runs ONE API request in this process, without a web server.
 * Reads a JSON request on stdin:
 *   { api: "dms"|"admin", method: "GET"|"POST", get: {}, post: {}, files: {}, user_id: int|null,
 *     sid: "session id", csrf_session: "token stored in the session", csrf_header: "token sent"|null,
 *     last_seen: int|null, content_type: "...", session_dir: "...", meta_file: "...", error_log: "..." }
 * The response body goes to stdout untouched; the HTTP status is written as JSON to meta_file.
 * CLI only. Never reachable from the web (it is also refused if not run by the PHP CLI).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$req = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($req)) { fwrite(STDERR, "call.php: bad request JSON\n"); exit(2); }

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', (string) $req['error_log']);
ini_set('session.save_path', (string) $req['session_dir']);
ini_set('session.use_strict_mode', '0');
ini_set('session.cache_limiter', '');
// The web server's output_buffering (php.ini default 4096) is emulated: without it, any stray byte printed before
// the API sets its status code would make every response a 200 (see the db.php note in the test report).
ob_start();

// lets dms_validate_upload() accept files that did not come through a real HTTP upload (CLI only)
define('DMS_TEST', true);

$metaFile = (string) $req['meta_file'];
register_shutdown_function(static function () use ($metaFile) {
    $code = http_response_code();
    file_put_contents($metaFile, json_encode(['status' => $code === false ? 200 : $code]));
});

// establish the session the API will see
session_id((string) $req['sid']);
session_start();
$_SESSION = [];
if (!empty($req['user_id'])) {
    $_SESSION['user_id'] = (int) $req['user_id'];
    $_SESSION['dms_last_seen'] = (int) ($req['last_seen'] ?? time());
    if (!empty($req['portal_seen'])) $_SESSION['portal_last_seen'] = (int) $req['portal_seen'];   // the clock of the other portal pages
    if (!empty($req['csrf_session'])) $_SESSION['dms_csrf'] = (string) $req['csrf_session'];
}
session_write_close();

$method = strtoupper((string) ($req['method'] ?? 'GET'));
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['REMOTE_ADDR'] = (string) ($req['remote_addr'] ?? '127.0.0.1');
foreach ((array) ($req['headers'] ?? []) as $hk => $hv) $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', (string) $hk))] = (string) $hv;
define('SJVN_CLIENT_IP_TEST', true);   // partials/client_ip.php runs only on the web, and here
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli-tests';
$_SERVER['CONTENT_TYPE'] = (string) ($req['content_type'] ?? ($method === 'POST' ? 'multipart/form-data; boundary=x' : ''));
if (isset($req['csrf_header']) && $req['csrf_header'] !== null) $_SERVER['HTTP_X_CSRF_TOKEN'] = (string) $req['csrf_header'];
$_GET = is_array($req['get'] ?? null) ? $req['get'] : [];
$_POST = is_array($req['post'] ?? null) ? $req['post'] : [];
$_FILES = is_array($req['files'] ?? null) ? $req['files'] : [];
$_REQUEST = array_merge($_GET, $_POST);

// app_root: the real project, or a shadow copy made by run.php (DMS_TEST_SHADOW_FIX) to see past a known bug
$root = (string) ($req['app_root'] ?? dirname(__DIR__, 2));
chdir($root);
require $root . '/' . (['admin' => 'dms_admin_api.php', 'review' => 'dms_review_api.php'][$req['api'] ?? 'dms'] ?? 'dms_api.php');

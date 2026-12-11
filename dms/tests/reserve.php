<?php
/* DMS test helper (CLI only): php reserve.php <session_dir> <workspace_id> <bytes> <start_at_microtime> [app_root]
   Waits until start_at, then calls dms_quota_reserve() once and prints 1 (won) or 0 (refused).
   Two of these are started together by run.php to race for the last bytes of a workspace quota. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
ini_set('session.save_path', $argv[1]);
ob_start();
require ($argv[5] ?? dirname(__DIR__, 2)) . '/dms/bootstrap.php';
$conn->query('SELECT 1');   // connection is warm before the start line
$startAt = (float) $argv[4];
while (microtime(true) < $startAt) { usleep(200); }
echo dms_quota_reserve($argv[2], (int) $argv[3]) ? '1' : '0';

<?php
/* Test 41 helper, second process: rows signed by a key that has since left the key folder. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
foreach (['util', 'audit', 'storage', 'keys'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";
$r = dms_audit_verify_rows(json_decode((string) file_get_contents($argv[1] . '/rows3.json'), true));
echo json_encode(['missing' => !$r['ok'] && ($r['missing_key'] ?? '') === 'k3' && $r['broken_at'] === 2 && $r['keys'] === ['k1' => 1]]), "\n";

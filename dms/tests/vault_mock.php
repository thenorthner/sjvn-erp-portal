<?php
/* A stand-in for HashiCorp Vault's Transit engine, for the tests only (php -S 127.0.0.1:<port> vault_mock.php).
   encrypt/decrypt with AES-256-GCM and associated_data, the X-Vault-Token header, key versions (rotate), and a
   "down" switch. State lives in MOCK_VAULT_DIR. Never use it for anything real. */
$dir = getenv('MOCK_VAULT_DIR');
header('Content-Type: application/json');
$fail = static function (int $code, string $msg) { http_response_code($code); echo json_encode(['errors' => [$msg]]); exit; };
if (!$dir || is_file("$dir/down")) $fail(503, 'Vault is sealed');
if (($_SERVER['HTTP_X_VAULT_TOKEN'] ?? '') !== trim((string) @file_get_contents("$dir/token"))) $fail(403, 'permission denied');
if (!preg_match('#^/v1/transit/(encrypt|decrypt|rotate)/([A-Za-z0-9_-]+)$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) $fail(404, 'no handler');
[, $op, $name] = $m;
$kf = "$dir/key-$name.json";
$keys = is_file($kf) ? json_decode(file_get_contents($kf), true) : [1 => base64_encode(random_bytes(32))];
if ($op === 'rotate') { $keys[count($keys) + 1] = base64_encode(random_bytes(32)); file_put_contents($kf, json_encode($keys)); echo json_encode(['data' => ['latest_version' => count($keys)]]); exit; }
file_put_contents($kf, json_encode($keys));
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$aad = base64_decode((string) ($in['associated_data'] ?? ''), true);
if ($op === 'encrypt') {
    $v = count($keys);
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt(base64_decode((string) ($in['plaintext'] ?? '')), 'aes-256-gcm', base64_decode($keys[$v]), OPENSSL_RAW_DATA, $iv, $tag, (string) $aad);
    echo json_encode(['data' => ['ciphertext' => "vault:v$v:" . base64_encode($iv . $tag . $ct), 'key_version' => $v]]);
    exit;
}
if (!preg_match('/^vault:v(\d+):(.+)$/', (string) ($in['ciphertext'] ?? ''), $c) || !isset($keys[(int) $c[1]])) $fail(400, 'invalid ciphertext');
$b = base64_decode($c[2], true);
$pt = openssl_decrypt(substr($b, 28), 'aes-256-gcm', base64_decode($keys[(int) $c[1]]), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16), (string) $aad);
if ($pt === false) $fail(400, 'cipher: message authentication failed');
echo json_encode(['data' => ['plaintext' => base64_encode($pt)]]);

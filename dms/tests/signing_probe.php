<?php
/* Test 41 helper: checks the signing key logic in memory, with keys in a temp folder (DMS_KEY_FILE), so no row
   signed by a temporary key ever reaches the real audit log. Prints one JSON object of results. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
foreach (['util', 'audit', 'storage', 'keys', 'anchor'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";
require_once $ROOT . '/dms/lib/review.php';

$out = [];
$row = static function (int $id, int $alg, ?string $kid, string $prev, string $detail): array {
    $r = ['id' => $id, 'ts' => '2026-12-01 10:00:0' . ($id % 10) . '.000000', 'user_id' => 1, 'user_role' => 'super_admin', 'action' => 'probe',
          'object_type' => null, 'object_id' => null, 'workspace_id' => null, 'ip' => '127.0.0.1', 'user_agent' => 'cli',
          'result' => 'success', 'detail' => $detail, 'alg' => $alg, 'key_id' => $kid, 'prev_hash' => $prev];
    $r['hash'] = dms_audit_hash($alg, $prev, $r);
    return $r;
};
$chain = static function (array $spec) use ($row): array {
    $prev = str_repeat('0', 64); $rows = [];
    foreach ($spec as $i => [$alg, $kid]) { $r = $row($i + 1, $alg, $kid, $prev, "row $i"); $rows[] = $r; $prev = $r['hash']; }
    return $rows;
};

$out['sign_id'] = dms_sign_key_id();
$ok = dms_audit_verify_rows($chain([[1, null], [2, null], [3, 'k1'], [3, 'k2'], [3, 'k2']]));
$out['rotated_ok'] = $ok['ok'] && $ok['keys'] === ['-' => 1, 'k1' => 2, 'k2' => 2];

$rows = $chain([[2, null], [3, 'k1'], [3, 'k2']]);
$t = $rows; $t[2]['key_id'] = 'k1';
$r = dms_audit_verify_rows($t);
$out['key_id_swap_breaks'] = !$r['ok'] && $r['broken_at'] === 3 && !isset($r['missing_key']);
$r = dms_audit_verify_rows($chain([[3, 'k1'], [2, null]]));
$out['downgrade_breaks'] = !$r['ok'] && $r['broken_at'] === 2;
$t = $rows; $t[0]['key_id'] = 'k2';
$out['old_row_with_key_id_breaks'] = !dms_audit_verify_rows($t)['ok'];

$k3 = dms_key_dir() . '/master-k3.key';
file_put_contents($k3, base64_encode(random_bytes(32)) . "\n");
$rows3 = $chain([[3, 'k1'], [3, 'k3']]);
unlink($k3);
// the key cache inside dms_key_local() still holds k3 in this process: check with a fresh process instead
file_put_contents($argv[1] . '/rows3.json', json_encode($rows3));

// anchors: signed by the signing key, which they name
$af = $argv[1] . '/anchors.log';
@unlink($af);
$v = ['last_id' => 5, 'checked' => 5, 'head' => str_repeat('a', 64)];
dms_anchor_append($af, $v, null);
[$last, $problem] = dms_anchor_read($af);
$out['anchor_names_key'] = ($last['k'] ?? '') === dms_sign_key_id() && $problem === null;
$lines = file($af);
$a = json_decode($lines[0], true); $a['k'] = 'k1';
file_put_contents("$af.t", json_encode($a) . "\n");
$out['anchor_key_swap_breaks'] = str_contains((string) dms_anchor_read("$af.t")[1], 'altered');
// an anchor line from before key ids (no "k") still checks with k1
$old = ['ts' => '2026-12-01T00:00:00Z', 'id' => 3, 'rows' => 3, 'head' => str_repeat('b', 64), 'prev' => str_repeat('0', 64)];
$old['mac'] = dms_anchor_mac($old);
file_put_contents("$af.o", json_encode($old) . "\n");
$out['anchor_legacy_ok'] = dms_anchor_read("$af.o")[1] === null;

// review seals
$rv = ['id' => 'r', 'document_id' => 'd', 'workspace_id' => 'w', 'version_id' => 'v', 'version_no' => 1, 'sha256' => 'x', 'mode' => 'sequential',
       'status' => 'approved', 'note' => null, 'due_on' => null, 'initiator_id' => 1, 'initiator_name' => 'A', 'initiator_emp' => 'E1',
       'created_at' => '2026-12-01 10:00:00', 'closed_at' => '2026-12-02 10:00:00', 'closed_by' => 2, 'closed_note' => null];
$steps = [['seq' => 1, 'reviewer_id' => 2, 'reviewer_name' => 'B', 'reviewer_emp' => 'E2', 'state' => 'approved', 'remark' => 'ok', 'acted_at' => '2026-12-02 10:00:00', 'reassigned_note' => null]];
$rv['seal'] = dms_review_seal($rv, $steps);
$out['seal_names_key'] = str_starts_with($rv['seal'], dms_sign_key_id() . ':') && dms_review_seal_ok($rv, $steps) === true;
$t = $rv; $t['closed_note'] = 'edited';
$out['seal_edit_breaks'] = dms_review_seal_ok($t, $steps) === false;
$t = $rv; $t['seal'] = 'k1:' . substr($rv['seal'], strpos($rv['seal'], ':') + 1);
$out['seal_key_swap_breaks'] = dms_review_seal_ok($t, $steps) === false;
$t = $rv; $t['seal'] = dms_review_seal($rv, $steps, '');
$out['seal_legacy_ok'] = strlen($t['seal']) === 64 && dms_review_seal_ok($t, $steps) === true;
$t = $rv; $t['seal'] = 'k7:' . str_repeat('c', 64);
$out['seal_missing_key_false'] = dms_review_seal_ok($t, $steps) === false;

echo json_encode($out), "\n";

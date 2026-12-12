<?php
/* Key management for the DMS (dms/lib/keys.php, docs/dms-design.md 6.14). Run by IT from a terminal on the server.

     php dms/cli/keys.php status                 which key wraps new files, and how many files each key wraps
     php dms/cli/keys.php check [--key=ID]       wrap and unwrap a random key with the active key (or ID)
     php dms/cli/keys.php new-local-key          make the next local key (k2, k3, …) and make it active
     php dms/cli/keys.php use --key=ID           make ID active (k1, k2, … or v:<vault key name>), after a check
     php dms/cli/keys.php rewrap (--workspace=UUID | --all) [--limit=N] [--dry-run]
                                                 move file keys to the active key; the encrypted files are not touched
     php dms/cli/keys.php protect-master --key=v:NAME --out=FILE
                                                 write k1 wrapped by Vault, for DMS_MASTER_KEY_WRAPPED_FILE
     php dms/cli/keys.php sign-with (--new | --key=kN)
                                                 sign new audit rows, anchors and review seals with a new local key
                                                 (or kN); older ones keep naming the key that signed them (6.19)

   Rotation: new-local-key (or rotate the key in Vault, or `use` a new Vault key), then rewrap --all until 0 are left.
   Back up the key folder BEFORE a rewrap: a file key moved to a key that is then lost cannot be recovered.
   Every key that ever signed must be kept: without it, the records it signed can no longer be shown unchanged.
   Every change is audited (key_new, key_use, key_rewrap, key_protect_master, key_sign_with). Exit 0 = fine, 1 = something failed,
   2 = bad arguments. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/keys';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/db.php';
mysqli_set_charset($conn, 'utf8mb4');
foreach (['util', 'audit', 'storage', 'keys'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

$cmd = $argv[1] ?? 'help';
$usage = "Usage: php dms/cli/keys.php status | check [--key=ID] | new-local-key | use --key=ID\n"
       . "       | rewrap (--workspace=UUID | --all) [--limit=N] [--dry-run] | protect-master --key=v:NAME --out=FILE\n"
       . "       | sign-with (--new | --key=kN)\n";
$bad = static function (string $m) use ($usage) { fwrite(STDERR, "ERROR: $m\n$usage"); exit(2); };
// Options come after the command. Parsed here, not with getopt(), which stops at the command word and would
// silently drop them (a rewrap would then run on every workspace for real). Anything unknown is an error.
$opts = [];
foreach (array_slice($argv, 2) as $a) {
    if (!preg_match('/^--(key|limit|out|workspace)=(.+)$/', $a, $m) && !preg_match('/^--(dry-run|all|new)()$/', $a, $m)) $bad("unknown option $a");
    $opts[$m[1]] = $m[2] === '' ? true : $m[2];
}
$say = static fn(string $m) => print($m . "\n");

switch ($cmd) {
    case 'status': {
        $missing = 0;
        $active = dms_key_active();
        $say("Active key (wraps new files): $active");
        $say('Local keys in ' . dms_key_dir() . ': ' . implode(', ', dms_key_local_ids()));
        $say('Signing key (audit log, anchors, review seals): ' . dms_sign_key_id() . (($DMS_CFG['signing_key'] ?? '') !== '' ? ' (DMS_SIGNING_KEY)' : ''));
        $signedBy = $conn->query("SELECT COALESCE(key_id, IF(alg = 2, 'k1', '-')) k, COUNT(*) n FROM dms_audit_log GROUP BY k ORDER BY k")->fetch_all();
        $say('  audit rows by key: ' . implode(', ', array_map(static fn($r) => ($r[0] === '-' ? 'unkeyed (alg 1)' : $r[0]) . " $r[1]", $signedBy)));
        foreach ($signedBy as [$sk]) {
            if ($sk !== '-' && dms_key_present($sk) === false) { $missing++; $say("PROBLEM: audit rows are signed by $sk, which is not in the key folder. Restore it from the key backup."); }
        }
        $say('Master key k1: from ' . (($DMS_CFG['master_key_b64'] ?? '') !== '' ? 'DMS_MASTER_KEY'
            : (is_file($DMS_CFG['key_file']) ? 'the key file' : (($DMS_CFG['master_key_wrapped_file'] ?? '') !== '' ? 'Vault (wrapped file)' : 'nowhere'))));
        foreach (dms_key_usage() as $id => $n) {
            $gone = dms_key_present($id) === false;
            if ($gone) $missing += $n['versions'] + $n['previews'];
            $say(sprintf('  %-24s %6d file versions  %6d preview copies%s%s', $id, $n['versions'], $n['previews'], $id === $active ? '  (active)' : '', $gone ? '  KEY MISSING: these cannot be read' : ''));
        }
        $err = dms_key_check();
        $say($err === null ? 'Check: the active key works.' : "Check FAILED: $err");
        if ($missing) $say("PROBLEM: $missing stored files are wrapped by a key that is not in the key folder. Restore it from the key backup.");
        exit($err === null && !$missing ? 0 : 1);
    }
    case 'check': {
        $id = (string) ($opts['key'] ?? dms_key_active());
        if (!dms_key_valid_id($id)) $bad('--key must be k1, k2, … or v:<name>');
        $err = dms_key_check($id);
        $say($err === null ? "$id works." : "$id FAILED: $err");
        exit($err === null ? 0 : 1);
    }
    case 'new-local-key': {
        if (($DMS_CFG['key_active'] ?? '') !== '') $bad('DMS_KEY_ACTIVE is set, so the active key is chosen there. Unset it first.');
        $id = dms_key_new_local();
        if (($err = dms_key_check($id)) !== null) { $say("The new key $id does not work: $err"); exit(1); }
        dms_key_set_active($id);
        dms_audit('key_new', 'key', $id, null, 'success', "local key $id made and made active");
        $say("$id made and active. New files use it now. Run: php dms/cli/keys.php rewrap");
        $say('Back up ' . dms_key_dir() . " now: without $id the files it wraps cannot be read.");
        exit(0);
    }
    case 'use': {
        $id = (string) ($opts['key'] ?? '');
        if (!dms_key_valid_id($id)) $bad('--key must be k1, k2, … or v:<name>');
        if (($DMS_CFG['key_active'] ?? '') !== '') $bad('DMS_KEY_ACTIVE is set, so the active key is chosen there. Change it there instead.');
        if (($err = dms_key_check($id)) !== null) { dms_audit('key_use', 'key', $id, null, 'error', $err); $say("$id does not work, nothing changed: $err"); exit(1); }
        $old = dms_key_active();
        dms_key_set_active($id);
        dms_audit('key_use', 'key', $id, null, 'success', "active key $old -> $id");
        $say("$id is active. Run: php dms/cli/keys.php rewrap");
        exit(0);
    }
    case 'rewrap': {
        $limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : PHP_INT_MAX;
        $dry = isset($opts['dry-run']);
        if (($err = dms_key_check()) !== null) { $say("The active key does not work, nothing moved: $err"); exit(1); }
        $t0 = microtime(true);
        $ws = isset($opts['workspace']) ? (string) $opts['workspace'] : null;
        if ($ws === null && empty($opts['all'])) $bad('say which files: --workspace=UUID, or --all for every workspace');
        if ($ws !== null && !empty($opts['all'])) $bad('give --workspace or --all, not both');
        if ($ws !== null && !dms_is_uuid($ws)) $bad('--workspace must be a workspace id');
        [$moved, $failed, $left] = dms_key_rewrap($limit, $dry, $say, $ws);
        $msg = sprintf('%s %d file keys to %s, %d failed, %d left on other keys (%.1fs)', $dry ? 'Would move' : 'Moved', $moved, dms_key_active(), $failed, $left, microtime(true) - $t0);
        if (!$dry) dms_audit('key_rewrap', 'key', dms_key_active(), null, $failed ? 'error' : 'success', $msg);
        $say($msg);
        exit($failed ? 1 : 0);
    }
    case 'protect-master': {
        $id = (string) ($opts['key'] ?? '');
        $out = (string) ($opts['out'] ?? '');
        if (!str_starts_with($id, 'v:') || !dms_key_valid_id($id)) $bad('--key must be a Vault key: v:<name>');
        if ($out === '' || file_exists($out)) $bad('--out must be a new file');
        $ct = dms_vault_wrap(substr($id, 2), dms_kek(), 'dms-master-k1');
        if (!hash_equals(dms_kek(), dms_vault_unwrap(substr($id, 2), $ct, 'dms-master-k1'))) { $say('Vault gave back a different key; nothing written.'); exit(1); }
        $old = umask(0077);
        file_put_contents($out, "$id\n$ct\n");
        umask($old);
        dms_audit('key_protect_master', 'key', $id, null, 'success', 'k1 wrapped by Vault');
        $say("Written $out. Set DMS_MASTER_KEY_WRAPPED_FILE=$out, check that the DMS works, keep an offline copy of k1 in the safe, then remove the plain key file.");
        exit(0);
    }
    case 'sign-with': {
        if (($DMS_CFG['signing_key'] ?? '') !== '') $bad('DMS_SIGNING_KEY is set, so the signing key is chosen there. Change it there instead.');
        $new = !empty($opts['new']);
        $id = (string) ($opts['key'] ?? '');
        if ($new === ($id !== '')) $bad('give --new or --key=kN');
        if (!$new && !dms_sign_valid_id($id)) $bad('--key must be a local key: k1, k2, …');
        if ($new) $id = dms_key_new_local();
        try { dms_key_local($id); } catch (RuntimeException $e) { $say("$id is not in the key folder, nothing changed."); exit(1); }
        $old = dms_sign_key_id();
        dms_audit('key_sign_with', 'key', $id, null, 'success', "signing key $old -> $id");   // the last row signed by the old key
        dms_keyring_set(['signing' => $id, 'signing_since' => gmdate('c')]);
        dms_audit('key_sign_with', 'key', $id, null, 'success', "first row signed by $id");
        $say("New audit rows, anchors and review seals are signed by $id. Keep $old: the records it signed are checked with it.");
        if ($new) $say('Back up ' . dms_key_dir() . " now: without $id the records it signs cannot be shown unchanged.");
        exit(0);
    }
    default:
        echo $usage;
        exit($cmd === 'help' ? 0 : 2);
}

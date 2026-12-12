<?php
/* Key management (docs/dms-design.md 6.14).

   Every stored file (and every preview copy) has its own random AES-256 key, the DEK. The DEK is never stored as it
   is: it is wrapped by a key-encryption key (KEK) and the wrapped form goes in wrapped_dek. This file decides which
   KEK wraps new DEKs and finds the right KEK to unwrap old ones.

   Wrapped form:  "DMSK" | 0x01 | id length (1 byte) | key id | wrapped DEK
   Rows without the header (60 bytes) were wrapped by the original master key before this existed: they are "k1".

   Two kinds of KEK, by key id:
     k1, k2, …   local keys: 32 random bytes in base64, k1 in the key file (or DMS_MASTER_KEY), kN in
                 <key folder>/master-kN.key. AES-256-GCM, bound to the file (AAD "dek:<storage key>|<id>").
     v:<name>    a key held by HashiCorp Vault's Transit engine, which can sit on an HSM. The DEK goes to Vault and
                 comes back wrapped; the KEK never leaves Vault. AAD as above (associated_data).
   The active key wraps every new DEK. `php dms/cli/keys.php rewrap` moves older DEKs to the active key without
   touching the encrypted files themselves.

   Signing (6.19): the audit chain, the audit anchors and the review seals are HMACs. The signing key is a local key
   (DMS_SIGNING_KEY, then "signing" in keyring.json, then k1); every row, anchor and seal names the key that signed
   it, so the signing key can move on (`keys.php sign-with --new`) while older records still check against theirs.
   Records made before this have no key id: they are k1. Keep every key that ever signed.
   k1 can itself be kept wrapped by Vault (DMS_MASTER_KEY_WRAPPED_FILE), so no plain key needs to stay on disk. */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_WRAP_MAGIC = 'DMSK';
const DMS_WRAP_FORMAT = "\x01";

function dms_key_dir(): string
{
    global $DMS_CFG;
    return dirname((string) $DMS_CFG['key_file']);
}

function dms_key_valid_id(string $id): bool
{
    return (bool) preg_match('/^(k[1-9][0-9]{0,3}|v:[A-Za-z0-9_-]{1,64})$/', $id);
}

/** The key that wraps new file keys. Order: DMS_KEY_ACTIVE, then keyring.json in the key folder, then k1. */
function dms_key_active(): string
{
    global $DMS_CFG;
    $id = (string) ($DMS_CFG['key_active'] ?? '');
    if ($id === '') {
        $ring = dms_key_dir() . '/keyring.json';
        if (is_file($ring)) $id = (string) (json_decode((string) file_get_contents($ring), true)['active'] ?? '');
    }
    if ($id === '') $id = 'k1';
    if (!dms_key_valid_id($id)) throw new RuntimeException('DMS active key id is not valid: ' . $id);
    return $id;
}

function dms_key_set_active(string $id): void
{
    if (!dms_key_valid_id($id)) throw new InvalidArgumentException('bad key id');
    dms_keyring_set(['active' => $id, 'since' => gmdate('c')]);
}

/** Changes fields of keyring.json and keeps the others (written to a temp file, then renamed). */
function dms_keyring_set(array $fields): void
{
    $ring = dms_key_dir() . '/keyring.json';
    $cur = is_file($ring) ? (json_decode((string) file_get_contents($ring), true) ?: []) : [];
    $tmp = $ring . '.tmp' . bin2hex(random_bytes(4));
    $old = umask(0077);
    file_put_contents($tmp, json_encode(array_merge($cur, $fields), JSON_PRETTY_PRINT) . "\n");
    umask($old);
    rename($tmp, $ring);
}

/* ── signing key (audit chain, anchors, review seals) ── */

function dms_sign_valid_id(string $id): bool
{
    return (bool) preg_match('/^k[1-9][0-9]{0,3}$/', $id);
}

/** The local key that signs new audit rows, anchors and review seals. DMS_SIGNING_KEY, then keyring.json, then k1. */
function dms_sign_key_id(): string
{
    global $DMS_CFG;
    $id = (string) ($DMS_CFG['signing_key'] ?? '');
    if ($id === '') {
        $ring = dms_key_dir() . '/keyring.json';
        if (is_file($ring)) $id = (string) (json_decode((string) file_get_contents($ring), true)['signing'] ?? '');
    }
    if ($id === '') $id = 'k1';
    if (!dms_sign_valid_id($id)) throw new RuntimeException('DMS signing key id is not valid (a local key k1, k2, …): ' . $id);
    return $id;
}

/** A purpose-bound HMAC key from local key $id. Throws if that key is not in the key folder. */
function dms_sign_key(string $label, string $id): string
{
    static $cache = [];
    if (!dms_sign_valid_id($id)) throw new RuntimeException("not a signing key id: $id");
    return $cache["$label|$id"] ??= hash_hmac('sha256', "$label|$id", dms_key_local($id), true);
}

/** Raw 32 bytes of a local key. */
function dms_key_local(string $id): string
{
    static $cache = [];
    if ($id === 'k1') return dms_kek();
    if (isset($cache[$id])) return $cache[$id];
    if (!preg_match('/^k[1-9][0-9]{0,3}$/', $id)) throw new RuntimeException("unknown key $id");
    $f = dms_key_dir() . "/master-$id.key";
    $raw = is_file($f) && is_readable($f) ? base64_decode(trim((string) file_get_contents($f)), true) : false;
    if ($raw === false || strlen($raw) !== 32) throw new RuntimeException("DMS key $id missing or invalid");
    return $cache[$id] = $raw;
}

/** Local key ids present in the key folder (k1 always). */
function dms_key_local_ids(): array
{
    $ids = ['k1'];
    foreach (glob(dms_key_dir() . '/master-k*.key') ?: [] as $f) {
        if (preg_match('/master-(k[1-9][0-9]{0,3})\.key$/', $f, $m) && $m[1] !== 'k1') $ids[] = $m[1];
    }
    usort($ids, static fn($a, $b) => (int) substr($a, 1) <=> (int) substr($b, 1));
    return array_values(array_unique($ids));
}

/** Makes the next local key (0600, never overwritten) and returns its id. */
function dms_key_new_local(): string
{
    $ids = dms_key_local_ids();
    $next = 'k' . ((int) substr(end($ids), 1) + 1);
    $f = dms_key_dir() . "/master-$next.key";
    $old = umask(0077);
    $fh = @fopen($f, 'xb');
    umask($old);
    if (!$fh) throw new RuntimeException("cannot create $f");
    fwrite($fh, base64_encode(random_bytes(32)) . "\n");
    fclose($fh);
    @chmod($f, 0600);
    return $next;
}

/* ── HashiCorp Vault Transit ── */

function dms_vault_token(): string
{
    global $DMS_CFG;
    $t = (string) ($DMS_CFG['vault_token'] ?? '');
    $f = (string) ($DMS_CFG['vault_token_file'] ?? '');
    if ($t === '' && $f !== '' && is_readable($f)) $t = trim((string) file_get_contents($f));
    if ($t === '') throw new RuntimeException('Vault token not set (DMS_VAULT_TOKEN or DMS_VAULT_TOKEN_FILE)');
    return $t;
}

/** POST to Vault. Only https, except to this machine (a local Vault agent or a test double). */
function dms_vault_post(string $path, array $body): array
{
    global $DMS_CFG;
    $addr = rtrim((string) ($DMS_CFG['vault_addr'] ?? ''), '/');
    $host = strtolower((string) parse_url($addr, PHP_URL_HOST));
    $scheme = strtolower((string) parse_url($addr, PHP_URL_SCHEME));
    if ($addr === '' || !($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)))) {
        throw new RuntimeException('Vault address must be https:// (DMS_VAULT_ADDR)');
    }
    $mount = trim((string) ($DMS_CFG['vault_mount'] ?? 'transit'), '/');
    $ch = curl_init("$addr/v1/$mount/$path");
    $headers = ['X-Vault-Token: ' . dms_vault_token(), 'Content-Type: application/json'];
    if (($DMS_CFG['vault_namespace'] ?? '') !== '') $headers[] = 'X-Vault-Namespace: ' . $DMS_CFG['vault_namespace'];
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ]);
    if (($DMS_CFG['vault_ca_file'] ?? '') !== '') curl_setopt($ch, CURLOPT_CAINFO, $DMS_CFG['vault_ca_file']);
    $out = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) throw new RuntimeException('Vault unreachable: ' . $err);
    $j = json_decode((string) $out, true);
    if ($code !== 200 || !is_array($j) || !isset($j['data'])) {
        $why = is_array($j) && isset($j['errors']) ? implode('; ', array_map('strval', (array) $j['errors'])) : "HTTP $code";
        throw new RuntimeException('Vault refused: ' . mb_substr($why, 0, 200));
    }
    return $j['data'];
}

function dms_vault_wrap(string $name, string $plain, string $aad): string
{
    $d = dms_vault_post('encrypt/' . rawurlencode($name), ['plaintext' => base64_encode($plain), 'associated_data' => base64_encode($aad)]);
    $ct = (string) ($d['ciphertext'] ?? '');
    if (!preg_match('/^vault:v\d+:[A-Za-z0-9+\/=]+$/', $ct)) throw new RuntimeException('Vault returned no ciphertext');
    return $ct;
}

function dms_vault_unwrap(string $name, string $ct, string $aad): string
{
    $d = dms_vault_post('decrypt/' . rawurlencode($name), ['ciphertext' => $ct, 'associated_data' => base64_encode($aad)]);
    $p = base64_decode((string) ($d['plaintext'] ?? ''), true);
    if ($p === false) throw new RuntimeException('Vault returned no plaintext');
    return $p;
}

/* ── wrap / unwrap ── */

function dms_key_aad(string $storageKey, string $id): string
{
    return 'dek:' . $storageKey . '|' . $id;
}

/** Wraps a file key with the active key (or $id). */
function dms_wrap_dek(string $dek, string $storageKey, ?string $id = null): string
{
    $id ??= dms_key_active();
    if (!dms_key_valid_id($id)) throw new RuntimeException('bad key id');
    $aad = dms_key_aad($storageKey, $id);
    $body = str_starts_with($id, 'v:') ? dms_vault_wrap(substr($id, 2), $dek, $aad) : dms_gcm_encrypt($dek, dms_key_local($id), $aad);
    return DMS_WRAP_MAGIC . DMS_WRAP_FORMAT . chr(strlen($id)) . $id . $body;
}

/** [key id, body]; rows from before key ids are k1 with a null body marker. */
function dms_wrap_parse(string $wrapped): array
{
    if (strlen($wrapped) > 6 && substr($wrapped, 0, 5) === DMS_WRAP_MAGIC . DMS_WRAP_FORMAT) {
        $n = ord($wrapped[5]);
        $id = substr($wrapped, 6, $n);
        if ($n > 0 && strlen($id) === $n && dms_key_valid_id($id)) return [$id, substr($wrapped, 6 + $n)];
    }
    return ['k1', null];
}

function dms_wrap_key_id(string $wrapped): string
{
    return dms_wrap_parse($wrapped)[0];
}

function dms_unwrap_dek_with(string $wrapped, string $storageKey): string
{
    [$id, $body] = dms_wrap_parse($wrapped);
    if ($body === null) {
        // before key ids: AAD "dek:<storage key>", and before that none
        try {
            return dms_gcm_decrypt($wrapped, dms_kek(), 'dek:' . $storageKey);
        } catch (RuntimeException $e) {
            return dms_gcm_decrypt($wrapped, dms_kek());
        }
    }
    $aad = dms_key_aad($storageKey, $id);
    return str_starts_with($id, 'v:') ? dms_vault_unwrap(substr($id, 2), $body, $aad) : dms_gcm_decrypt($body, dms_key_local($id), $aad);
}

/** Wrap and unwrap a random key with the active key. Returns null when fine, or the reason. */
function dms_key_check(?string $id = null): ?string
{
    try {
        $id ??= dms_key_active();
        $k = random_bytes(32);
        $sk = bin2hex(random_bytes(32));
        return hash_equals($k, dms_unwrap_dek_with(dms_wrap_dek($k, $sk, $id), $sk)) ? null : 'round trip gave a different key';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/** Whether a local key can be read here (true/false); null for Vault keys, which only Vault can answer. */
function dms_key_present(string $id): ?bool
{
    if (str_starts_with($id, 'v:')) return null;
    try { dms_key_local($id); return true; } catch (Throwable $e) { return false; }
}

/** How many stored versions and preview copies each key wraps. */
function dms_key_usage(): array
{
    global $conn;
    $expr = "CASE WHEN LEFT(wrapped_dek, 5) = CONCAT('DMSK', CHAR(1)) THEN CAST(SUBSTRING(wrapped_dek, 7, ORD(SUBSTRING(wrapped_dek, 6, 1))) AS CHAR) ELSE 'k1' END";
    $out = [];
    foreach (['versions' => 'dms_versions', 'previews' => 'dms_renditions'] as $k => $t) {
        $exists = (int) $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'")->fetch_row()[0];
        if (!$exists) continue;
        foreach ($conn->query("SELECT $expr AS kid, COUNT(*) AS n FROM $t WHERE wrapped_dek IS NOT NULL GROUP BY kid")->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[$r['kid']][$k] = (int) $r['n'];
        }
    }
    foreach ($out as $id => $v) $out[$id] += ['versions' => 0, 'previews' => 0];
    ksort($out);
    return $out;
}

/** Moves file keys not wrapped by the active key over to it. The encrypted files are not touched.
    @return array [moved, failed, left] */
function dms_key_rewrap(int $limit, bool $dry, ?callable $say = null, ?string $wsId = null): array
{
    global $conn;
    $active = dms_key_active();
    $moved = $failed = 0;
    $prefix = DMS_WRAP_MAGIC . DMS_WRAP_FORMAT . chr(strlen($active)) . $active;
    foreach ([['dms_versions', 'id'], ['dms_renditions', 'version_id']] as [$t, $pk]) {
        if (!(int) $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'")->fetch_row()[0]) continue;
        $last = '';
        while ($moved + $failed < $limit) {
            $ws = $wsId ?? '';
            $st = $conn->prepare("SELECT $pk AS id, storage_key, wrapped_dek FROM $t WHERE wrapped_dek IS NOT NULL AND LEFT(wrapped_dek, ?) <> ? AND $pk > ?
                                  AND (? = '' OR workspace_id = ?) ORDER BY $pk LIMIT 200");
            $len = strlen($prefix);
            $st->bind_param('issss', $len, $prefix, $last, $ws, $ws);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            if (!$rows) break;
            foreach ($rows as $r) {
                $last = $r['id'];
                if ($moved + $failed >= $limit) break;
                try {
                    $dek = dms_unwrap_dek_with($r['wrapped_dek'], $r['storage_key']);
                    $new = dms_wrap_dek($dek, $r['storage_key'], $active);
                    sodium_memzero($dek);
                    if (!$dry) {
                        // only if nobody changed it meanwhile
                        $up = $conn->prepare("UPDATE $t SET wrapped_dek = ? WHERE $pk = ? AND wrapped_dek = ?");
                        $up->bind_param('sss', $new, $r['id'], $r['wrapped_dek']);
                        $up->execute();
                    }
                    $moved++;
                } catch (Throwable $e) {
                    $failed++;
                    if ($say) $say("$t {$r['id']}: " . $e->getMessage());
                }
            }
        }
    }
    $left = 0;
    foreach (dms_key_usage() as $id => $n) if ($id !== $active) $left += $n['versions'] + $n['previews'];
    return [$moved, $failed, $left];
}

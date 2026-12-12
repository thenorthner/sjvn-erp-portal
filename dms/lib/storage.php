<?php
if (!defined('DMS')) { http_response_code(404); exit; }
require_once __DIR__ . '/keys.php';   // which key wraps a file key (local keys, or Vault Transit / HSM)

/*
 * Storage: files are encrypted with AES-256-GCM under a random per-file key (DEK); the DEK is wrapped with the
 * master key (KEK) and stored in dms_versions.wrapped_dek. Blobs live outside the web root under random names:
 *   <storage_dir>/objects/ab/cd/<64 hex>
 * The KEK comes from DMS_MASTER_KEY or the key file, never from code or the database. dms/lib/keys.php picks the
 * key that wraps new DEKs (a newer local key, or a key in Vault Transit / an HSM) and reads the key id of old ones.
 */

const DMS_BLOB_MAGIC_V1 = "DMS1";   // legacy: whole file in one GCM message (read support only)
const DMS_BLOB_MAGIC    = "DMS2";   // chunked AES-256-GCM, constant memory
const DMS_CHUNK         = 1048576;  // 1 MiB of plaintext per chunk

function dms_kek(): string
{
    global $DMS_CFG;
    static $kek = null;
    if ($kek !== null) return $kek;
    $b64 = $DMS_CFG['master_key_b64'];
    if ($b64 === '' && is_file($DMS_CFG['key_file']) && is_readable($DMS_CFG['key_file'])) {
        $b64 = trim((string) file_get_contents($DMS_CFG['key_file']));
    }
    // the master key kept wrapped by Vault (php dms/cli/keys.php protect-master): no plain key on disk
    $wf = (string) ($DMS_CFG['master_key_wrapped_file'] ?? '');
    if ($b64 === '' && $wf !== '' && is_file($wf) && is_readable($wf)) {
        [$id, $ct] = array_pad(explode("\n", trim((string) file_get_contents($wf)), 2), 2, '');
        if (!str_starts_with($id, 'v:') || !dms_key_valid_id($id)) throw new RuntimeException('DMS wrapped master key file is not valid');
        $b64 = base64_encode(dms_vault_unwrap(substr($id, 2), trim($ct), 'dms-master-k1'));
    }
    $raw = base64_decode($b64, true);
    if ($raw === false || strlen($raw) !== 32) {
        throw new RuntimeException('DMS master key missing or invalid. Run: php dms/cli/setup.php');
    }
    return $kek = $raw;
}

function dms_gcm_encrypt(string $plain, string $key, string $aad = ''): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($ct === false) throw new RuntimeException('encryption failed');
    return $iv . $tag . $ct;
}

function dms_gcm_decrypt(string $blob, string $key, string $aad = ''): string
{
    if (strlen($blob) < 28) throw new RuntimeException('ciphertext too short');
    $pt = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $aad);
    if ($pt === false) throw new RuntimeException('integrity check failed');   // tampered blob or wrong key
    return $pt;
}

function dms_blob_path(string $storageKey): string
{
    global $DMS_CFG;
    if (!preg_match('/^[0-9a-f]{64}$/', $storageKey)) throw new RuntimeException('bad storage key');
    return rtrim($DMS_CFG['storage_dir'], '/') . '/objects/' . substr($storageKey, 0, 2) . '/' . substr($storageKey, 2, 2) . '/' . $storageKey;
}

/*
 * DMS2 blob layout:  "DMS2" | nonce prefix (4 random bytes) | chunk*
 *   chunk = u32 BE ciphertext length | 16-byte GCM tag | ciphertext
 *   nonce = prefix || u64 BE chunk counter   (unique per file: fresh DEK per file, counter never repeats)
 *   AAD   = "DMS2" || prefix || u64 counter || final-flag byte
 * Reordering, dropping, duplicating or truncating chunks fails authentication; a missing final chunk is detected.
 */
final class DmsBlobWriter
{
    private $fh;
    private string $dek;
    private string $prefix;
    private int $counter = 0;
    private string $buf = '';
    private $hash;
    private int $size = 0;
    public string $key;
    private string $path;
    private bool $done = false;

    public function __construct()
    {
        $this->dek = random_bytes(32);
        $this->prefix = random_bytes(4);
        $this->key = bin2hex(random_bytes(32));
        $this->path = dms_blob_path($this->key);
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('storage not writable');
        $old = umask(0077);
        $this->fh = fopen($this->path . '.part', 'xb');
        umask($old);
        if (!$this->fh) throw new RuntimeException('storage write failed');
        fwrite($this->fh, DMS_BLOB_MAGIC . $this->prefix);
        $this->hash = hash_init('sha256');
    }

    public function write(string $data): void
    {
        hash_update($this->hash, $data);
        $this->size += strlen($data);
        $this->buf .= $data;
        // always keep the last (possibly full) chunk back so finish() can mark it final
        while (strlen($this->buf) > DMS_CHUNK) {
            $this->emit(substr($this->buf, 0, DMS_CHUNK), false);
            $this->buf = substr($this->buf, DMS_CHUNK);
        }
    }

    private function emit(string $plain, bool $final): void
    {
        $ctr = pack('J', $this->counter++);
        $aad = DMS_BLOB_MAGIC . $this->prefix . $ctr . ($final ? "\1" : "\0");
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $this->dek, OPENSSL_RAW_DATA, $this->prefix . $ctr, $tag, $aad, 16);
        if ($ct === false) throw new RuntimeException('encryption failed');
        if (fwrite($this->fh, pack('N', strlen($ct)) . $tag . $ct) === false) throw new RuntimeException('storage write failed');
    }

    /** Returns [storage_key, wrapped_dek, sha256, size]. */
    public function finish(): array
    {
        $this->emit($this->buf, true);
        $this->buf = '';
        if (!fflush($this->fh) || !fclose($this->fh)) throw new RuntimeException('storage write failed');
        $this->fh = null;
        // wrap first: if the key service fails, abort() removes the .part file and nothing is left without a key
        $wrapped = dms_wrap_dek($this->dek, $this->key);
        if (!rename($this->path . '.part', $this->path)) throw new RuntimeException('storage write failed');
        $this->done = true;
        sodium_memzero($this->dek);
        return [$this->key, $wrapped, hash_final($this->hash), $this->size];
    }

    public function abort(): void
    {
        if ($this->fh) { fclose($this->fh); $this->fh = null; }
        @unlink($this->path . '.part');
        if ($this->done) dms_delete_blob($this->key);
    }

    public function __destruct()
    {
        if ($this->fh) $this->abort();   // never leave a half-written .part behind
    }
}

/** Encrypts the plaintext file and stores it (1 MiB at a time). Returns [storage_key, wrapped_dek, sha256, size]. */
function dms_store_file(string $plainPath): array
{
    $in = fopen($plainPath, 'rb');
    if (!$in) throw new RuntimeException('upload unreadable');
    $w = new DmsBlobWriter();
    try {
        while (!feof($in)) {
            $chunk = fread($in, DMS_CHUNK);
            if ($chunk === false) throw new RuntimeException('upload unreadable');
            if ($chunk !== '') $w->write($chunk);
        }
        fclose($in);
        return $w->finish();
    } catch (Throwable $e) {
        $w->abort();
        throw $e;
    }
}

function dms_unwrap_dek(array $version): string
{
    return dms_unwrap_dek_with($version['wrapped_dek'], $version['storage_key']);   // dms/lib/keys.php: by key id
}

/**
 * Decrypts a stored version chunk by chunk, passing plaintext to $sink. Every chunk is authenticated before it
 * is passed on; truncation is detected; the SHA-256 of the whole plaintext is checked at the end.
 */
function dms_stream_file(array $version, callable $sink): void
{
    $fh = @fopen(dms_blob_path($version['storage_key']), 'rb');
    if (!$fh) throw new RuntimeException('blob missing');
    try {
        $magic = fread($fh, 4);
        $dek = dms_unwrap_dek($version);
        $h = hash_init('sha256');
        if ($magic === DMS_BLOB_MAGIC_V1) {
            $plain = dms_gcm_decrypt((string) stream_get_contents($fh), $dek);
            hash_update($h, $plain);
            if (!hash_equals($version['sha256'], hash_final($h))) throw new RuntimeException('hash mismatch');
            $sink($plain);
            return;
        }
        if ($magic !== DMS_BLOB_MAGIC) throw new RuntimeException('unknown blob format');
        $prefix = fread($fh, 4);
        $ctr = 0;
        $final = false;
        while (!$final) {
            $hdr = fread($fh, 20);
            if ($hdr === false || strlen($hdr) !== 20) throw new RuntimeException('blob truncated');
            $len = unpack('N', substr($hdr, 0, 4))[1];
            if ($len > DMS_CHUNK) throw new RuntimeException('bad chunk');
            $ct = $len > 0 ? fread($fh, $len) : '';
            if (strlen($ct) !== $len) throw new RuntimeException('blob truncated');
            $c = pack('J', $ctr++);
            $pt = openssl_decrypt($ct, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $prefix . $c, substr($hdr, 4, 16), DMS_BLOB_MAGIC . $prefix . $c . "\0");
            if ($pt === false) {
                $pt = openssl_decrypt($ct, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $prefix . $c, substr($hdr, 4, 16), DMS_BLOB_MAGIC . $prefix . $c . "\1");
                if ($pt === false) throw new RuntimeException('integrity check failed');
                $final = true;
                if (fread($fh, 1) !== '') throw new RuntimeException('data after final chunk');
            }
            hash_update($h, $pt);
            $sink($pt);
        }
        sodium_memzero($dek);
        if (!hash_equals($version['sha256'], hash_final($h))) throw new RuntimeException('hash mismatch');
    } finally {
        fclose($fh);
    }
}

/** Whole plaintext as a string (CLI jobs on small files only; web requests stream). */
function dms_read_file(array $version): string
{
    $out = '';
    dms_stream_file($version, static function (string $c) use (&$out) { $out .= $c; });
    return $out;
}

/** Re-encrypts an existing version into a new blob without ever writing plaintext to disk. */
function dms_copy_version_blob(array $version): array
{
    $w = new DmsBlobWriter();
    try {
        dms_stream_file($version, static fn(string $c) => $w->write($c));
        return $w->finish();
    } catch (Throwable $e) {
        $w->abort();
        throw $e;
    }
}

function dms_delete_blob(string $storageKey): void
{
    $p = dms_blob_path($storageKey);
    if (is_file($p)) {
        // overwrite before unlink (best effort; on SSD/object storage rely on crypto-shredding: the DEK row is gone)
        $fh = @fopen($p, 'r+');
        if ($fh) { $n = filesize($p); fwrite($fh, str_repeat("\0", min($n, 1 << 20))); fclose($fh); }
        @unlink($p);
    }
}

/* ── upload validation ───────────────────────────────────────────── */

/**
 * Validates one entry of $_FILES. Returns ['ok'=>true, 'name','ext','mime','size'] or ['ok'=>false,'error'].
 * Extension allowlist + content sniffing + structure checks (macro-free Office, zip-bomb cap).
 */
/** $serverFile: tmp_name was written by the server itself (an assembled chunked upload, or the bulk import CLI
    reading a source folder), not a PHP upload; every other check is the same. */
function dms_validate_upload(array $f, bool $serverFile = false): array
{
    global $DMS_CFG;
    $err = static fn(string $m) => ['ok' => false, 'error' => $m];

    if (!isset($f['error']) || is_array($f['error'])) return $err('One file per field.');
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) return $err('The file is larger than the limit.');
    if ($f['error'] !== UPLOAD_ERR_OK) return $err('The upload did not complete. Try again.');
    // DMS_TEST is defined only by the CLI test runner (dms/tests), never on a web request
    $testSeam = PHP_SAPI === 'cli' && defined('DMS_TEST');
    if (!$serverFile && !is_uploaded_file($f['tmp_name']) && !$testSeam) return $err('Invalid upload.');
    if ($serverFile && (!is_file($f['tmp_name']) || is_link($f['tmp_name']))) return $err('Invalid upload.');

    $size = (int) filesize($f['tmp_name']);
    if ($size <= 0) return $err('The file is empty.');
    if ($size > $DMS_CFG['max_upload_bytes']) return $err('The file is larger than ' . dms_bytes($DMS_CFG['max_upload_bytes']) . '.');

    $name = dms_clean_name(basename((string) $f['name']), 200);
    if ($name === null) return $err('The file name has characters that are not allowed.');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset($DMS_CFG['allowed_types'][$ext])) {
        return $err('This file type is not allowed. Allowed: ' . implode(', ', array_keys($DMS_CFG['allowed_types'])) . '.');
    }
    // "invoice.php.pdf" style names: refuse any executable-looking inner extension
    if (preg_match('/\.(php\d?|phtml|phar|exe|bat|cmd|com|js|vbs|ps1|sh|jar|msi|scr|hta|docm|xlsm|pptm|dotm)\./i', $name)) {
        return $err('The file name contains an executable extension.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
    if (!in_array($mime, $DMS_CFG['allowed_types'][$ext], true)) {
        return $err("The file's content does not match its .$ext extension.");
    }

    $head = (string) file_get_contents($f['tmp_name'], false, null, 0, 8);
    switch ($ext) {
        case 'pdf':
            if (strncmp($head, '%PDF-', 5) !== 0) return $err('Not a valid PDF.');
            break;
        case 'dwg':
            if (strncmp($head, 'AC10', 4) !== 0 && strncmp($head, 'AC1.', 4) !== 0 && !preg_match('/^AC\d{4}/', $head)) return $err('Not a valid DWG drawing.');
            break;
        case 'docx': case 'xlsx': case 'pptx':
            $r = dms_check_ooxml($f['tmp_name']);
            if ($r !== null) return $err($r);
            break;
        case 'txt': case 'csv':
            if (str_contains((string) file_get_contents($f['tmp_name'], false, null, 0, 65536), "\0")) return $err('Not a text file.');
            break;
    }
    $storeMime = in_array($ext, ['docx', 'xlsx', 'pptx'], true) ? $DMS_CFG['allowed_types'][$ext][0] : $mime;
    return ['ok' => true, 'name' => $name, 'ext' => $ext, 'mime' => $storeMime, 'size' => $size];
}

/* ── Office (OOXML) structure check ──────────────────────────────────
 * Every entry is read by INDEX (never by name, so duplicate names cannot hide a second copy), with real inflated
 * byte counts and caps. Relationship parts and [Content_Types].xml are parsed in full as XML (no regexes), with
 * no network access and no DTD: any DOCTYPE or ENTITY declaration rejects the file. Attribute values are read
 * after XML decoding, so quoting style and character references make no difference.
 */
const DMS_OOXML_XML_CAP  = 5 * 1024 * 1024;   // a .rels or [Content_Types].xml part larger than this is refused
const DMS_OOXML_MAX_PARTS = 20000;
/* relationship types that fetch or run something when the file is opened if they point outside the package */
const DMS_OOXML_EXTERNAL_BAD_TYPES = [
    'attachedtemplate', 'oleobject', 'frame', 'subdocument', 'externallinkpath', 'package', 'afchunk',
    'control', 'activexcontrol', 'activexcontrolbinary', 'vbaproject', 'vbaprojectsignature', 'externallink',
    'externalreference', 'xlpathmissing', 'xlstartup', 'xllibrary', 'xlalternatestartup',
];
/* target prefixes that are dangerous whatever the TargetMode (checked after removing whitespace and controls) */
const DMS_OOXML_BAD_TARGET_PREFIXES = [
    'mhtml:', 'ms-', 'file:', 'javascript:', 'vbscript:', 'data:', 'mk:', 'its:', 'res:', 'jar:', 'shell:',
    'search:', 'search-ms:', 'hcp:', 'help:', 'smb:', 'webdav:', 'dav:',
];

/** Canonical form of a zip entry name, used to find entries that would collide inside Office. */
function dms_ooxml_canon_name(string $raw): string
{
    $n = str_replace('\\', '/', $raw);
    $n = rawurldecode($n);
    if (class_exists('Normalizer')) {
        $nf = Normalizer::normalize($n, Normalizer::FORM_KC);
        if (is_string($nf)) $n = $nf;
    }
    $n = mb_strtolower($n, 'UTF-8');
    $parts = [];
    foreach (explode('/', $n) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

/** True when a relationship Target (already XML-decoded) is a dangerous scheme or a network path. */
function dms_ooxml_bad_target(string $target): bool
{
    // browsers and Office ignore embedded tabs/newlines and leading whitespace/controls in URLs
    $variants = [$target, rawurldecode($target), html_entity_decode(rawurldecode($target), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
    foreach ($variants as $t) {
        $t = strtolower((string) preg_replace('/[\x00-\x20\x7f]+|\xc2\xa0|\xe2\x80[\x8b-\x8f]|\xef\xbb\xbf/', '', $t));
        if ($t === '') continue;
        // UNC and network-path references in any slash mix: \\host, //host, \/host, /\host
        if (preg_match('#^[\\\\/]{2}#', $t)) return true;
        foreach (DMS_OOXML_BAD_TARGET_PREFIXES as $p) {
            if (str_starts_with($t, $p)) return true;
        }
    }
    return false;
}

/**
 * Parses one XML part fully. Calls $onElement(XMLReader) for every element. Returns an error message or null.
 * Rejects DOCTYPE/ENTITY declarations, malformed XML and anything libxml reports as an error.
 */
function dms_ooxml_walk_xml(string $xml, callable $onElement): ?string
{
    $bad = 'The Office file is malformed.';
    if ($xml === '') return $bad;
    // fast fail on a DTD in 8-bit encodings; the reader below also catches it in any encoding
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return 'The Office file contains a document type declaration, which is not allowed.';
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $r = new XMLReader();
    try {
        // LIBXML_NONET: never fetch anything; no LIBXML_DTDLOAD / LIBXML_NOENT / LIBXML_DTDATTR
        if (!$r->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) return $bad;
        $r->setParserProperty(XMLReader::LOADDTD, false);
        $r->setParserProperty(XMLReader::DEFAULTATTRS, false);
        $r->setParserProperty(XMLReader::SUBST_ENTITIES, false);
        while (true) {
            $ok = @$r->read();
            if (!$ok) break;
            $t = $r->nodeType;
            if ($t === XMLReader::DOC_TYPE || $t === XMLReader::ENTITY || $t === XMLReader::ENTITY_REF
                || $t === XMLReader::NOTATION) {
                return 'The Office file contains a document type declaration, which is not allowed.';
            }
            if ($t === XMLReader::ELEMENT) {
                $e = $onElement($r);
                if ($e !== null) return $e;
            }
        }
        if (libxml_get_errors()) return $bad;
        return null;
    } finally {
        $r->close();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
    }
}

/**
 * Strict zip layout check, done before libzip opens the file. libzip trusts the LAST end-of-central-directory
 * record and only the entries that directory lists, so a file could carry a second, hidden package (its own local
 * entries and EOCD) that another reader would see instead. Require: exactly one EOCD, ending the file (after its
 * comment); the central directory immediately before it (or before the Zip64 records); the first local header at
 * offset 0; and the local entries, in offset order, covering every byte up to the central directory with no gap,
 * overlap or unreferenced entry. Returns true when the layout is clean.
 */
function dms_ooxml_layout_ok(string $path): bool
{
    $size = @filesize($path);
    if (!is_int($size) || $size < 22 + 30) return false;
    $fh = @fopen($path, 'rb');
    if (!$fh) return false;
    try {
        $read = static function (int $off, int $len) use ($fh, $size): ?string {
            if ($off < 0 || $len < 0 || $off + $len > $size) return null;
            if ($len === 0) return '';
            if (fseek($fh, $off) !== 0) return null;
            $s = '';
            while (strlen($s) < $len) {
                $c = fread($fh, $len - strlen($s));
                if ($c === false || $c === '') return null;
                $s .= $c;
            }
            return $s;
        };
        if ($read(0, 4) !== "PK\x03\x04") return false;

        // exactly one EOCD signature in the tail (fail closed if a comment happens to contain one)
        $tailLen = min($size, 65535 + 22);
        $tail = $read($size - $tailLen, $tailLen);
        if ($tail === null || substr_count($tail, "PK\x05\x06") !== 1) return false;
        $eocdPos = $size - $tailLen + strrpos($tail, "PK\x05\x06");
        $e = $read($eocdPos, 22);
        if ($e === null) return false;
        $eo = unpack('Vsig/vdisk/vcddisk/vdiskent/vent/Vcdsize/Vcdoff/vclen', $e);
        if ($eocdPos + 22 + $eo['clen'] !== $size) return false;           // nothing after the comment
        if ($eo['disk'] !== 0 || $eo['cddisk'] !== 0 || $eo['diskent'] !== $eo['ent']) return false;
        $entries = $eo['ent'];
        $cdSize = $eo['cdsize'];
        $cdOff = $eo['cdoff'];
        $cdEnd = $eocdPos;                                                   // where the central directory must end
        $zip64 = $entries === 0xFFFF || $cdSize === 0xFFFFFFFF || $cdOff === 0xFFFFFFFF;
        if ($eocdPos >= 20 && $read($eocdPos - 20, 4) === "PK\x06\x07") {
            $loc = unpack('Vsig/Vdisk/Poff/Vdisks', (string) $read($eocdPos - 20, 20));
            $z64Pos = $loc['off'];
            if ($loc['disk'] !== 0 || $loc['disks'] !== 1 || $z64Pos < 0 || $z64Pos + 56 > $eocdPos - 20) return false;
            $z = $read($z64Pos, 56);
            if ($z === null || substr($z, 0, 4) !== "PK\x06\x06") return false;
            $zr = unpack('Vsig/Prsize/vver/vneed/Vdisk/Vcddisk/Pdiskent/Pent/Pcdsize/Pcdoff', $z);
            if ($z64Pos + 12 + $zr['rsize'] !== $eocdPos - 20) return false;  // no extensible data games
            if ($zr['disk'] !== 0 || $zr['cddisk'] !== 0 || $zr['diskent'] !== $zr['ent']) return false;
            $entries = $zr['ent'];
            $cdSize = $zr['cdsize'];
            $cdOff = $zr['cdoff'];
            $cdEnd = $z64Pos;
        } elseif ($zip64) {
            return false;
        }
        if ($entries < 1 || $entries > DMS_OOXML_MAX_PARTS) return false;
        if ($cdOff < 30 || $cdSize < 46 || $cdOff + $cdSize !== $cdEnd) return false;
        if ($cdSize > 64 * 1024 * 1024) return false;
        $cd = $read($cdOff, $cdSize);
        if ($cd === null) return false;

        // walk the central directory
        $list = [];
        $p = 0;
        for ($i = 0; $i < $entries; $i++) {
            if ($p + 46 > $cdSize || substr($cd, $p, 4) !== "PK\x01\x02") return false;
            $c = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/viattr/Veattr/Voff', substr($cd, $p, 46));
            $next = $p + 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
            if ($next > $cdSize) return false;
            $usize = $c['usize'];
            $csize = $c['csize'];
            $off = $c['off'];
            $disk = $c['disk'];
            $isZ64 = false;
            if ($usize === 0xFFFFFFFF || $csize === 0xFFFFFFFF || $off === 0xFFFFFFFF || $disk === 0xFFFF) {
                // values come from the Zip64 extra field, in this fixed order, only for the fields that overflowed
                $x = substr($cd, $p + 46 + $c['nlen'], $c['xlen']);
                $q = 0;
                $z64 = null;
                while ($q + 4 <= strlen($x)) {
                    $h = unpack('vid/vlen', substr($x, $q, 4));
                    if ($q + 4 + $h['len'] > strlen($x)) return false;
                    if ($h['id'] === 0x0001) { $z64 = substr($x, $q + 4, $h['len']); break; }
                    $q += 4 + $h['len'];
                }
                if ($z64 === null) return false;
                $vals = ['usize' => $usize, 'csize' => $csize, 'off' => $off];
                $k = 0;
                foreach ($vals as $f => $v) {
                    if ($v !== 0xFFFFFFFF) continue;
                    if ($k + 8 > strlen($z64)) return false;
                    $vals[$f] = unpack('P', substr($z64, $k, 8))[1];
                    $k += 8;
                }
                ['usize' => $usize, 'csize' => $csize, 'off' => $off] = $vals;
                if ($disk === 0xFFFF) return false;
                $isZ64 = true;
            }
            if ($disk !== 0 || $off < 0 || $csize < 0) return false;
            $list[] = ['off' => $off, 'csize' => $csize, 'usize' => $usize, 'crc' => $c['crc'], 'flags' => $c['flags'],
                'nlen' => $c['nlen'], 'name' => substr($cd, $p + 46, $c['nlen']), 'z64' => $isZ64];
            $p = $next;
        }
        if ($p !== $cdSize) return false;                                   // no trailing bytes or extra entries

        // walk the local entries in offset order: they must tile [0, cdOff) exactly
        usort($list, static fn(array $a, array $b): int => $a['off'] <=> $b['off']);
        $pos = 0;
        foreach ($list as $en) {
            if ($en['off'] !== $pos) return false;
            $l = $read($pos, 30);
            if ($l === null || substr($l, 0, 4) !== "PK\x03\x04") return false;
            $lh = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen', $l);
            if ($lh['nlen'] !== $en['nlen'] || $read($pos + 30, $lh['nlen']) !== $en['name']) return false;
            $data = $pos + 30 + $lh['nlen'] + $lh['xlen'];
            $end = $data + $en['csize'];
            if ($end > $cdOff) return false;
            if ($lh['flags'] & 0x08) {
                // data descriptor: optional signature, CRC, then 4- or 8-byte sizes
                $sigLen = $read($end, 4) === "PK\x07\x08" ? 4 : 0;
                $sizeLen = $en['z64'] ? 8 : 4;
                $ok = false;
                foreach (array_unique([$sizeLen, $sizeLen === 8 ? 4 : 8]) as $sl) {
                    $dl = $sigLen + 4 + 2 * $sl;
                    $d = $read($end + $sigLen, 4 + 2 * $sl);
                    if ($d === null || $end + $dl > $cdOff) continue;
                    $crc = unpack('V', substr($d, 0, 4))[1];
                    $cs = $sl === 8 ? unpack('P', substr($d, 4, 8))[1] : unpack('V', substr($d, 4, 4))[1];
                    $us = $sl === 8 ? unpack('P', substr($d, 12, 8))[1] : unpack('V', substr($d, 8, 4))[1];
                    if ($crc === $en['crc'] && $cs === $en['csize'] && $us === $en['usize']
                        && ($end + $dl === $cdOff || $read($end + $dl, 4) === "PK\x03\x04")) {
                        $end += $dl;
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) return false;
            }
            $pos = $end;
        }
        return $pos === $cdOff;
    } finally {
        fclose($fh);
    }
}


function dms_check_ooxml(string $path): ?string
{
    global $DMS_CFG;
    $malformed = 'The Office file is malformed.';
    $bomb = 'The Office file expands too far (possible zip bomb).';
    // one package only: no second EOCD, no local entries the central directory does not list, no gaps
    if (!dms_ooxml_layout_ok($path)) return 'Not a valid Office file.';
    $z = new ZipArchive();
    // CHECKCONS: the central directory must agree with the local headers (no hidden or shadowed entries)
    if ($z->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) return 'Not a valid Office file.';
    $cap = (int) ($DMS_CFG['zip_uncompressed_cap'] ?? 300 * 1024 * 1024);
    $total = 0;
    $hasCT = false;
    $seen = [];
    try {
        $count = $z->numFiles;
        if ($count < 1) return 'Not a valid Office file.';
        if ($count > DMS_OOXML_MAX_PARTS) return 'The Office file has too many parts.';

        // pass 1: names only. Reject anything Office could resolve to the same part, or outside the package.
        for ($i = 0; $i < $count; $i++) {
            $stat = $z->statIndex($i, ZipArchive::FL_UNCHANGED);
            if (!is_array($stat) || !isset($stat['name']) || !is_string($stat['name'])) return $malformed;
            $raw = $stat['name'];
            if ($raw === '' || strlen($raw) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $raw)) return $malformed;
            if (!mb_check_encoding($raw, 'UTF-8')) return $malformed;
            if (str_contains($raw, '\\') || str_starts_with($raw, '/') || str_contains($raw, '//')
                || preg_match('#(^|/)\.{1,2}(/|$)#', $raw)) {
                return $malformed;
            }
            if (($stat['encryption_method'] ?? 0) !== 0) return $malformed;
            $key = dms_ooxml_canon_name($raw);
            if ($key === '' || isset($seen[$key])) return 'The Office file has duplicate parts.';
            $seen[$key] = true;
        }

        // pass 2: content, by index
        for ($i = 0; $i < $count; $i++) {
            $stat = $z->statIndex($i, ZipArchive::FL_UNCHANGED);
            $raw = $stat['name'];
            $n = dms_ooxml_canon_name($raw);
            // macros, ActiveX, embedded OLE packages (can carry executables), whatever they are named
            if (preg_match('#(vbaproject|vbadata|activex|(^|/)(macrosheets|intl-?macrosheets?)/|/embeddings/(oleobject|package)|\.(exe|dll|js|vbs|bat|cmd|ps1|hta|lnk|scr|msi|jar|com|pif|cpl|wsf|wsh|vbe|jse)$)#u', $n)) {
                return 'Office files with macros, ActiveX controls or embedded programs are not allowed.';
            }
            if (str_ends_with($raw, '/')) continue;   // directory entry, no content
            $isCT = $n === '[content_types].xml';
            $isRels = str_ends_with($n, '.rels');
            $inspect = $isCT || $isRels;
            // count REAL inflated bytes; the sizes in the zip directory are attacker-controlled
            $fp = $z->getStreamIndex($i, ZipArchive::FL_UNCHANGED);
            if (!$fp) return $malformed;
            $entry = 0;
            $text = '';
            try {
                while (!feof($fp)) {
                    $c = fread($fp, 65536);
                    if ($c === false) return $malformed;
                    if ($c === '') { if (feof($fp)) break; continue; }
                    $entry += strlen($c);
                    $total += strlen($c);
                    if ($total > $cap) return $bomb;
                    if ($inspect) {
                        if ($entry > DMS_OOXML_XML_CAP) return 'The Office file has a relationship or content-type part that is too large.';
                        $text .= $c;
                    }
                }
            } finally {
                fclose($fp);
            }
            if ((int) $stat['size'] !== $entry) return $malformed;
            if ($stat['comp_size'] > 0 && $entry > 1048576 && $entry / $stat['comp_size'] > 200) return $bomb;

            if ($isCT) {
                $hasCT = true;
                if (preg_match('/macroEnabled|vbaProject|ms-office\.activeX|oleObject|macrosheet/i', $text)) return 'Office files with macros or embedded objects are not allowed.';
                $e = dms_ooxml_walk_xml($text, static function (XMLReader $r): ?string {
                    // every attribute named ContentType, whatever its prefix
                    if ($r->hasAttributes) {
                        while ($r->moveToNextAttribute()) {
                            if (strtolower($r->localName) === 'contenttype'
                                && preg_match('/macroEnabled|vbaProject|activeX|oleObject|ms-office\.vba|macrosheet/i', $r->value)) {
                                $r->moveToElement();
                                return 'Office files with macros or embedded objects are not allowed.';
                            }
                        }
                        $r->moveToElement();
                    }
                    return null;
                });
                if ($e !== null) return $e;
            }
            if ($isRels) {
                $e = dms_ooxml_walk_xml($text, static function (XMLReader $r): ?string {
                    if (strtolower($r->localName) !== 'relationship') return null;
                    // read every attribute after XML decoding; a prefixed or repeated name counts too (fail closed)
                    $types = [];
                    $external = false;
                    $badTarget = false;
                    if ($r->hasAttributes) {
                        while ($r->moveToNextAttribute()) {
                            $an = strtolower($r->localName);
                            $v = (string) $r->value;
                            if ($an === 'type') {
                                $t = rtrim(trim($v), '/');
                                $types[] = strtolower(trim(substr($t, (int) strrpos($t, '/') + (str_contains($t, '/') ? 1 : 0))));
                            } elseif ($an === 'targetmode') {
                                $m = strtolower(trim($v));
                                if ($m !== 'internal') $external = true;
                            } elseif ($an === 'target' && dms_ooxml_bad_target($v)) {
                                $badTarget = true;
                            }
                        }
                        $r->moveToElement();
                    }
                    if ($badTarget) return 'The Office file contains a dangerous link.';
                    // Excel 4.0 (XLM) macro sheets and VBA projects, wherever the part lives
                    foreach ($types as $ty) {
                        if (str_contains($ty, 'macrosheet') || str_starts_with($ty, 'vbaproject')) {
                            return 'Office files with macros, ActiveX controls or embedded programs are not allowed.';
                        }
                    }
                    if ($external && array_intersect($types, DMS_OOXML_EXTERNAL_BAD_TYPES)) {
                        return 'The Office file links to an external template or object. Save it without external links and try again.';
                    }
                    return null;
                });
                if ($e !== null) return $e;
            }
        }
    } finally {
        $z->close();
    }
    return $hasCT ? null : 'Not a valid Office file.';
}

/**
 * Antivirus scan of the plaintext before it is stored. Returns 'clean', 'infected', 'not_scanned' or 'error'.
 */
function dms_av_scan(string $path): string
{
    global $DMS_CFG;
    $engine = $DMS_CFG['av_engine'];
    if ($engine === 'none') return 'not_scanned';
    $bin = $engine === 'clamd' ? 'clamdscan' : 'clamscan';
    $found = trim((string) @shell_exec('command -v ' . $bin . ' 2>/dev/null'));
    if ($found === '') return 'not_scanned';
    $args = $engine === 'clamd' ? ' --no-summary --fdpass ' : ' --no-summary ';
    exec(escapeshellarg($found) . $args . escapeshellarg($path) . ' 2>&1', $out, $code);
    return $code === 0 ? 'clean' : ($code === 1 ? 'infected' : 'error');
}

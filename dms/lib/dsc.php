<?php
/* Digital signatures in PDFs (DSC / eSign) (docs/dms-design.md 6.20).

   A signed PDF holds, for each signature, a /ByteRange (the bytes it covers: everything but the signature itself)
   and /Contents (a CMS / PKCS#7 detached signature, the form Indian DSC tokens and eSign produce). For each one:
     - intact:   OpenSSL checks the CMS signature over exactly those bytes (message digest and signer's key);
     - signer:   name, organisation, issuer and serial of the signing certificate;
     - trusted:  the certificate chains to a root in DMS_DSC_CA_FILE (the CCA India roots and the licensed CAs'
                 intermediates, PEM). Without that file the signer is shown but not confirmed;
     - expired:  the certificate is no longer valid today (it may well have been when the file was signed);
     - covers:   whether the signature covers the whole file. If the LAST signature does not, the file was
                 changed after it was signed (an incremental update: added pages, annotations or form data).
   Revocation (CRL/OCSP) is not checked: the server does not reach the internet. Old /SubFilter forms
   (adbe.x509.rsa_sha1, adbe.pkcs7.sha1) are reported as not supported.
   Results are kept per version in dms_dsc_checks (a version never changes), and checked again when the CA file
   changes. */
if (!defined('DMS')) { http_response_code(404); exit; }

const DMS_DSC_MAX_SIGS = 20;

/** Fingerprint of the trust store in use ('' = none), so cached results are redone when it changes. */
function dms_dsc_ca_file(): string
{
    global $DMS_CFG;
    $f = (string) ($DMS_CFG['dsc_ca_file'] ?? '');
    return $f !== '' && is_readable($f) ? $f : '';
}
function dms_dsc_ca_tag(): string
{
    $f = dms_dsc_ca_file();
    return $f === '' ? '' : substr(hash_file('sha256', $f), 0, 16);
}

/** Length of a DER object at the start of $der (tag + length + content), or null if malformed. */
function dms_dsc_der_len(string $der): ?int
{
    if (strlen($der) < 2 || ord($der[0]) !== 0x30) return null;
    $l = ord($der[1]);
    if ($l < 0x80) return 2 + $l;
    $n = $l & 0x7f;
    if ($n < 1 || $n > 4 || strlen($der) < 2 + $n) return null;
    $len = 0;
    for ($i = 0; $i < $n; $i++) $len = ($len << 8) | ord($der[2 + $i]);
    return 2 + $n + $len <= strlen($der) ? 2 + $n + $len : null;
}

/** A PDF literal string as plain text (simple escapes; UTF-16BE with a BOM). */
function dms_dsc_pdf_text(string $s): string
{
    $s = preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3})/', static function ($m) {
        $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c", '(' => '(', ')' => ')', '\\' => '\\'];
        return $map[$m[1]] ?? chr(octdec($m[1]) & 0xff);
    }, $s);
    if (str_starts_with($s, "\xFE\xFF")) $s = (string) mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16BE');
    $s = mb_check_encoding($s, 'UTF-8') ? $s : (string) mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, 200);
}

/** "D:20261201103000+05'30'" → ISO 8601, or null. */
function dms_dsc_pdf_date(string $s): ?string
{
    if (!preg_match("/^D:(\\d{4})(\\d{2})?(\\d{2})?(\\d{2})?(\\d{2})?(\\d{2})?([Zz]|[+-]\\d{2}'?\\d{2}'?)?/", $s, $m)) return null;
    $tz = $m[7] ?? '';
    $tz = $tz === '' || strtoupper($tz) === 'Z' ? '+00:00' : substr($tz, 0, 3) . ':' . substr(str_replace("'", '', $tz), 3, 2);
    $iso = sprintf('%s-%s-%sT%s:%s:%s%s', $m[1], $m[2] ?: '01', $m[3] ?: '01', $m[4] ?: '00', $m[5] ?: '00', $m[6] ?: '00', $tz);
    try { return (new DateTimeImmutable($iso))->format(DATE_ATOM); } catch (Throwable $e) { return null; }
}

/** One certificate's name parts for display. */
function dms_dsc_name(array $dn): array
{
    $one = static fn($v) => is_array($v) ? (string) end($v) : (string) $v;
    return ['cn' => mb_substr($one($dn['CN'] ?? ''), 0, 200), 'o' => mb_substr($one($dn['O'] ?? ''), 0, 200)];
}

/** Checks every signature in a PDF. @return array{signatures: list<array>, changed_after: bool, ca: bool} */
function dms_dsc_inspect(string $pdf): array
{
    $size = strlen($pdf);
    $out = ['signatures' => [], 'changed_after' => false, 'ca' => dms_dsc_ca_file() !== ''];
    if (!str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF-') && strpos(substr($pdf, 0, 1024), '%PDF-') === false) return $out;
    preg_match_all('/\/ByteRange\s*\[\s*(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})\s*\]/', $pdf, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $seen = [];
    $tmp = sys_get_temp_dir() . '/dms-dsc-' . bin2hex(random_bytes(6));
    $old = umask(0077);
    mkdir($tmp, 0700);
    umask($old);
    try {
        foreach ($all as $m) {
            if (count($out['signatures']) >= DMS_DSC_MAX_SIGS) break;
            [$o1, $l1, $o2, $l2] = [(int) $m[1][0], (int) $m[2][0], (int) $m[3][0], (int) $m[4][0]];
            $key = "$o1:$l1:$o2:$l2";
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $sig = ['state' => 'invalid', 'trusted' => false, 'covers_all' => false, 'signer' => null, 'issuer' => null, 'serial' => null,
                    'signed_at' => null, 'reason' => null, 'location' => null, 'valid_to' => null, 'problem' => null];
            // the signature value must sit exactly in the gap the byte range leaves out
            if ($o1 !== 0 || $l1 < 1 || $o2 <= $l1 + 1 || $o2 + $l2 > $size || $pdf[$l1] !== '<' || $pdf[$o2 - 1] !== '>') {
                $sig['problem'] = 'byte range'; $out['signatures'][] = $sig; continue;
            }
            $hex = substr($pdf, $l1 + 1, $o2 - $l1 - 2);
            $hex = preg_replace('/\s+/', '', $hex);
            if ($hex === '' || strlen($hex) % 2 || !ctype_xdigit($hex)) { $sig['problem'] = 'signature value'; $out['signatures'][] = $sig; continue; }
            $der = hex2bin($hex);
            $dlen = dms_dsc_der_len($der);
            if ($dlen === null) { $sig['problem'] = 'signature value'; $out['signatures'][] = $sig; continue; }
            $der = substr($der, 0, $dlen);
            $sig['covers_all'] = $o2 + $l2 === $size;

            // the signature dictionary: from its "obj" to its "endobj" (both sides of the value)
            $start = strrpos(substr($pdf, max(0, $l1 - 4096), min($l1, 4096)), ' obj');
            $before = substr($pdf, max(0, $l1 - 4096), min($l1, 4096));
            if ($start !== false) $before = substr($before, $start);
            $after = substr($pdf, $o2, 4096);
            if (($e = strpos($after, 'endobj')) !== false) $after = substr($after, 0, $e);
            $dict = $before . $after;
            $field = static function (string $k) use ($dict): ?string {
                return preg_match('/\/' . $k . '\s*\(((?:[^()\\\\]|\\\\.|\((?:[^()\\\\]|\\\\.)*\))*)\)/s', $dict, $x) ? dms_dsc_pdf_text($x[1]) : null;
            };
            $sub = preg_match('/\/SubFilter\s*\/([A-Za-z0-9.#_-]+)/', $dict, $x) ? $x[1] : '';
            $sig['signed_at'] = ($mm = $field('M')) !== null ? dms_dsc_pdf_date($mm) : null;
            $sig['reason'] = $field('Reason');
            $sig['location'] = $field('Location');
            if (in_array($sub, ['adbe.x509.rsa_sha1', 'adbe.pkcs7.sha1'], true) || $sub === 'ETSI.RFC3161') {
                $sig['state'] = 'unsupported'; $sig['problem'] = $sub; $out['signatures'][] = $sig; continue;
            }

            file_put_contents("$tmp/data", substr($pdf, 0, $l1) . substr($pdf, $o2, $l2));
            file_put_contents("$tmp/sig", $der);
            @unlink("$tmp/signer.pem"); @unlink("$tmp/all.p7");
            while (openssl_error_string()) {}
            $flags = OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED;
            $intact = openssl_cms_verify("$tmp/data", $flags, "$tmp/signer.pem", [], null, null, "$tmp/all.p7", "$tmp/sig", OPENSSL_ENCODING_DER);
            while (openssl_error_string()) {}
            $cert = is_file("$tmp/signer.pem") ? (string) file_get_contents("$tmp/signer.pem") : '';
            if ($cert === '') {
                // a broken signature gives no signer back: ask again without checking the signature, only for the name
                @openssl_cms_verify("$tmp/data", $flags | OPENSSL_CMS_NOSIGS, "$tmp/signer.pem", [], null, null, null, "$tmp/sig", OPENSSL_ENCODING_DER);
                while (openssl_error_string()) {}
                $cert = is_file("$tmp/signer.pem") ? (string) file_get_contents("$tmp/signer.pem") : '';
            }
            $x = $cert !== '' ? openssl_x509_parse($cert) : false;
            if ($x) {
                $sig['signer'] = dms_dsc_name($x['subject'] ?? []);
                $sig['issuer'] = dms_dsc_name($x['issuer'] ?? []);
                $sig['serial'] = mb_substr((string) ($x['serialNumberHex'] ?? ''), 0, 64);
                $sig['valid_to'] = isset($x['validTo_time_t']) ? gmdate(DATE_ATOM, (int) $x['validTo_time_t']) : null;
            }
            if (!$intact) { $sig['state'] = 'broken'; $out['signatures'][] = $sig; continue; }
            $expired = $x && (int) ($x['validTo_time_t'] ?? PHP_INT_MAX) < time();
            $trusted = false;
            if (($ca = dms_dsc_ca_file()) !== '' && $cert !== '') {
                // chain to the CA file, using the certificates the signature carries as intermediates
                $p7 = [];
                $untrusted = null;
                if (is_file("$tmp/all.p7") && @openssl_pkcs7_read((string) file_get_contents("$tmp/all.p7"), $p7) && $p7) {
                    file_put_contents("$tmp/chain.pem", implode("\n", $p7));
                    $untrusted = "$tmp/chain.pem";
                }
                $trusted = $untrusted !== null ? openssl_x509_checkpurpose($cert, X509_PURPOSE_ANY, [$ca], $untrusted) === true
                                               : openssl_x509_checkpurpose($cert, X509_PURPOSE_ANY, [$ca]) === true;
                while (openssl_error_string()) {}
            }
            $sig['trusted'] = $trusted;
            $sig['state'] = $expired ? 'expired' : ($trusted ? 'valid' : 'unconfirmed');
            $out['signatures'][] = $sig;
        }
    } finally {
        foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
        @rmdir($tmp);
    }
    // the file was changed after its last signature
    if ($out['signatures']) {
        $last = end($out['signatures']);
        $out['changed_after'] = !$last['covers_all'];
    }
    return $out;
}

/** The check for one version: from dms_dsc_checks, or done now and kept. */
function dms_dsc_for_version(array $v): array
{
    global $conn, $DMS_CFG;
    $tag = dms_dsc_ca_tag();
    $st = $conn->prepare('SELECT result, ca_tag, checked_at FROM dms_dsc_checks WHERE version_id = ?');
    $st->bind_param('s', $v['id']);
    $st->execute();
    if (($row = $st->get_result()->fetch_assoc()) && $row['ca_tag'] === $tag) {
        return (json_decode($row['result'], true) ?: []) + ['checked_at' => $row['checked_at'], 'cached' => true];
    }
    $max = (int) ($DMS_CFG['dsc_max_mb'] ?? 50) * 1048576;
    if ((int) $v['size_bytes'] > $max) throw new DomainException('too large');
    $r = dms_dsc_inspect(dms_read_file($v));
    $json = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $st = $conn->prepare('INSERT INTO dms_dsc_checks (version_id, result, ca_tag) VALUES (?,?,?)
                          ON DUPLICATE KEY UPDATE result = VALUES(result), ca_tag = VALUES(ca_tag), checked_at = CURRENT_TIMESTAMP');
    $st->bind_param('sss', $v['id'], $json, $tag);
    $st->execute();
    return $r + ['checked_at' => date('Y-m-d H:i:s'), 'cached' => false];
}

<?php
/* Test helper (run.php test 42): makes a test CA, a signer certificate and signed PDFs, all in the folder given.
     php dms/tests/dsc_make.php DIR      writes ca.pem, other-ca.pem and:
       signed.pdf     one signature over the whole file
       tampered.pdf   one byte of the signed content changed
       appended.pdf   signed, then an incremental update added after the signature
       twice.pdf      signed, updated, signed again over the whole file
       expired.pdf    signed with a certificate that is no longer valid
       plain.pdf      no signature
   Nothing here is a real certificate: the CA exists only for the test. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$d = rtrim($argv[1] ?? '', '/');
if ($d === '' || !is_dir($d)) { fwrite(STDERR, "usage: dsc_make.php DIR\n"); exit(2); }
$cnf = ['digest_alg' => 'sha256', 'private_key_bits' => 2048];
$ca = static function (string $cn) use ($cnf): array {
    $k = openssl_pkey_new($cnf);
    return [openssl_csr_sign(openssl_csr_new(['commonName' => $cn, 'organizationName' => 'DMS Test'], $k), null, $k, 30, $cnf + ['x509_extensions' => 'v3_ca']), $k];
};
[$caCert, $caKey] = $ca('DMS Test Root CA');
[$otherCa] = $ca('Some Other CA');
openssl_x509_export($caCert, $pem); file_put_contents("$d/ca.pem", $pem);
openssl_x509_export($otherCa, $pem); file_put_contents("$d/other-ca.pem", $pem);
$signer = static function (string $cn, int $days, int $serial) use ($caCert, $caKey, $cnf): array {
    $k = openssl_pkey_new($cnf);
    return [openssl_csr_sign(openssl_csr_new(['commonName' => $cn, 'organizationName' => 'SJVN Test'], $k), $caCert, $caKey, $days, $cnf, $serial), $k];
};
$good = $signer('Asha Verma', 10, 101);
$old = $signer('Ravi Old', 0, 102);   // valid for 0 days: expired by the time it is checked

$body = static fn(string $text) => "%PDF-1.7\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
    . "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R >>\nendobj\n4 0 obj\n<< /Length " . (strlen($text) + 24) . " >>\nstream\nBT /F1 12 Tf 20 100 Td ($text) Tj ET\nendstream\nendobj\n";
$sign = static function (string $pdf, array $who, int $obj, string $reason) use ($d): string {
    $hexLen = 16384;
    $dict = "$obj 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /adbe.pkcs7.detached /Name (" . 'Signer' . ") /Reason ($reason) /Location (Shimla) /M (D:20261201103000+05'30')"
          . " /ByteRange [0 ********** ********** **********] /Contents <";
    $pdf .= $dict;
    $l1 = strlen($pdf) - 1;                                  // the "<"
    $pdf .= str_repeat('0', $hexLen) . ">\n>>\nendobj\n";
    $o2 = $l1 + $hexLen + 2;
    $pdf .= "trailer\n<< /Root 1 0 R >>\n%%EOF\n";
    $l2 = strlen($pdf) - $o2;
    $br = sprintf('[0 %-10d %-10d %-10d]', $l1, $o2, $l2);
    $pdf = str_replace('[0 ********** ********** **********]', $br, $pdf);
    file_put_contents("$d/.data", substr($pdf, 0, $l1) . substr($pdf, $o2));
    openssl_x509_export($who[0], $c); file_put_contents("$d/.cert", $c);
    openssl_pkey_export($who[1], $k); file_put_contents("$d/.key", $k);
    if (!openssl_cms_sign("$d/.data", "$d/.sig", "file://$d/.cert", "file://$d/.key", [], OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER, "$d/ca.pem")) {
        fwrite(STDERR, 'sign failed: ' . openssl_error_string() . "\n"); exit(1);
    }
    $hex = bin2hex((string) file_get_contents("$d/.sig"));
    foreach (['.data', '.sig', '.cert', '.key'] as $f) @unlink("$d/$f");
    return substr($pdf, 0, $l1 + 1) . str_pad($hex, $hexLen, '0') . substr($pdf, $o2 - 1);
};

$signed = $sign($body('Signed letter'), $good, 5, 'Approved');
file_put_contents("$d/signed.pdf", $signed);
file_put_contents("$d/tampered.pdf", str_replace('(Signed letter)', '(Signed lettex)', $signed));
$update = "6 0 obj\n<< /Type /Annot /Subtype /Text /Contents (added later) >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
file_put_contents("$d/appended.pdf", $signed . $update);
file_put_contents("$d/twice.pdf", $sign($signed . $update, $good, 7, 'Countersigned'));
sleep(1);
file_put_contents("$d/expired.pdf", $sign($body('Old letter'), $old, 5, 'Approved'));
file_put_contents("$d/plain.pdf", $body('No signature') . "trailer\n<< /Root 1 0 R >>\n%%EOF\n");
echo "ok\n";

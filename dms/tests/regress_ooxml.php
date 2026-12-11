<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Regression tests for the OOXML structure check (dms_check_ooxml in dms/lib/storage.php).
 *   php dms/tests/regress_ooxml.php
 * Builds real zip files in a private temp dir, calls the library function directly, prints PASS/FAIL per case,
 * removes the temp dir, and exits non-zero on any failure. No database rows are written.
 */
ini_set('memory_limit', '512M');
define('DMS', true);
define('DMS_TEST', true);
$ROOT = dirname(__DIR__, 2);
$DMS_CFG = require $ROOT . '/dms/config.php';
require_once $ROOT . '/dms/lib/storage.php';

$PFX = 'ooxml-' . bin2hex(random_bytes(4));
$TMP = sys_get_temp_dir() . '/dms-regress-' . $PFX;
mkdir($TMP, 0700, true);
$fails = 0;
$n = 0;

/* ── a small raw zip writer, so we can build archives ZipArchive refuses to make (duplicate names etc.) ── */
function raw_zip(array $entries, bool $deflate = true): string
{
    $local = '';
    $central = '';
    foreach ($entries as [$name, $data]) {
        $crc = crc32($data);
        $method = $deflate ? 8 : 0;
        $comp = $deflate ? gzdeflate($data, 9) : $data;
        $off = strlen($local);
        $hdr = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, 0, 0x21, $crc, strlen($comp), strlen($data), strlen($name), 0);
        $local .= $hdr . $name . $comp;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, 0, 0x21, $crc, strlen($comp), strlen($data),
            strlen($name), 0, 0, 0, 0, 0, $off) . $name;
    }
    $end = pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);
    return $local . $central . $end;
}

/** Raw zip pieces with layout options: 'base' offset of the first local header, 'desc' => 'sig'|'nosig'
 *  (data descriptors), 'gap' bytes inserted after every local entry. Returns [local bytes, central bytes, count]. */
function zip_parts(array $entries, array $o = []): array
{
    $base = $o['base'] ?? 0;
    $desc = $o['desc'] ?? null;
    $gap = $o['gap'] ?? '';
    $local = '';
    $central = '';
    foreach ($entries as [$name, $data]) {
        $crc = crc32($data);
        $comp = gzdeflate($data, 9);
        $off = $base + strlen($local);
        $flags = 0x0800 | ($desc ? 0x08 : 0);
        $lcrc = $desc ? 0 : $crc; $lc = $desc ? 0 : strlen($comp); $lu = $desc ? 0 : strlen($data);
        $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, 8, 0, 0x21, $lcrc, $lc, $lu, strlen($name), 0) . $name . $comp;
        if ($desc === 'sig') $local .= pack('VVVV', 0x08074b50, $crc, strlen($comp), strlen($data));
        if ($desc === 'nosig') $local .= pack('VVV', $crc, strlen($comp), strlen($data));
        $local .= $gap;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $flags, 8, 0, 0x21, $crc, strlen($comp), strlen($data),
            strlen($name), 0, 0, 0, 0, 0, $off) . $name;
    }
    return [$local, $central, count($entries)];
}
function eocd(int $count, int $cdLen, int $cdOff, string $comment = ''): string
{
    return pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $cdLen, $cdOff, strlen($comment)) . $comment;
}
/** Zip with the given parts, laid out normally (optionally with a prefix before the first local header). */
function zip_with(array $entries, array $o = [], string $prefix = '', string $trailer = ''): string
{
    [$l, $c, $k] = zip_parts($entries, $o + ['base' => strlen($prefix)]);
    return $prefix . $l . $c . eocd($k, strlen($c), strlen($prefix) + strlen($l)) . $trailer;
}

const CT_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Default Extension="png" ContentType="image/png"/>'
    . '<Default Extension="bin" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.printerSettings"/>';
const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
const R_TYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

function rels(string $inner, string $decl = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'): string
{
    return $decl . '<Relationships xmlns="' . REL_NS . '">' . $inner . '</Relationships>';
}

/** Minimal valid package for $kind (docx|xlsx|pptx). $docRels replaces the main part's .rels; $extra adds entries. */
function pkg(string $kind, ?string $docRels = null, array $extra = [], ?string $ct = null): array
{
    $main = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'][$kind];
    $mainCT = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
    ][$kind];
    $body = [
        'docx' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Tom &amp; Jerry</w:t></w:r></w:p></w:body></w:document>',
        'xlsx' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets/></workbook>',
        'pptx' => '<?xml version="1.0" encoding="UTF-8"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>',
    ][$kind];
    $ct ??= CT_HEAD . '<Override PartName="/' . $main . '" ContentType="' . $mainCT . '"/></Types>';
    $dir = dirname($main);
    $docRels ??= rels('<Relationship Id="rId1" Type="' . R_TYPE . 'hyperlink" Target="https://www.sjvn.nic.in/a?b=1&amp;c=2" TargetMode="External"/>'
        . '<Relationship Id="rId2" Type="' . R_TYPE . 'image" Target="media/image1.png"/>');
    return array_merge([
        ['[Content_Types].xml', $ct],
        ['_rels/.rels', rels('<Relationship Id="rId1" Type="' . R_TYPE . 'officeDocument" Target="' . $main . '"/>')],
        [$main, $body],
        [$dir . '/_rels/' . basename($main) . '.rels', $docRels],
        [$dir . '/media/image1.png', "\x89PNG\r\n\x1a\n" . random_bytes(64)],
    ], $extra);
}

function write_zip(string $bytes): string
{
    global $TMP;
    $p = $TMP . '/' . bin2hex(random_bytes(6)) . '.zip';
    file_put_contents($p, $bytes);
    return $p;
}

function check(string $label, string $path, bool $expectOk, ?string $needle = null): void
{
    global $fails, $n;
    $n++;
    $r = dms_check_ooxml($path);
    $ok = $expectOk ? $r === null : ($r !== null && ($needle === null || stripos($r, $needle) !== false));
    if (!$ok) $fails++;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $ok ? '' : '  (got: ' . var_export($r, true) . ')');
}

$oleExt = static fn(string $q, string $mode = 'External', string $target = 'mhtml:http://evil.example/x.html!x') =>
    "<Relationship Id={$q}rId9{$q} Type={$q}" . R_TYPE . "oleObject{$q} Target={$q}{$target}{$q} TargetMode={$q}{$mode}{$q}/>";
$tmplExt = static fn(string $q, string $mode = 'External') =>
    "<Relationship Id={$q}rId8{$q} Type={$q}" . R_TYPE . "attachedTemplate{$q} Target={$q}https://evil.example/t.dotm{$q} TargetMode={$q}{$mode}{$q}/>";
$cleanRels = rels('<Relationship Id="rId2" Type="' . R_TYPE . 'image" Target="media/image1.png"/>');

try {
    /* clean files must pass */
    foreach (['docx', 'xlsx', 'pptx'] as $k) {
        check("clean $k (raw zip, external https hyperlink, &amp; in target)", write_zip(raw_zip(pkg($k))), true);
        $p = $TMP . "/clean-ziparchive.$k";
        $za = new ZipArchive();
        $za->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (pkg($k) as [$nm, $data]) $za->addFromString($nm, $data);
        $za->addEmptyDir('docProps');
        $za->close();
        check("clean $k (ZipArchive-built, with a directory entry)", $p, true);
    }
    check('clean docx stored without compression', write_zip(raw_zip(pkg('docx'), false)), true);
    check('clean docx with single-quoted attributes and harmless external template mode Internal',
        write_zip(raw_zip(pkg('docx', rels("<Relationship Id='rId1' Type='" . R_TYPE . "image' Target='media/image1.png'/>")))), true);

    /* (a) single quotes */
    check('single-quoted external oleObject (mhtml target)', write_zip(raw_zip(pkg('docx', rels($oleExt("'"))))), false);
    check('single-quoted external oleObject (https target)',
        write_zip(raw_zip(pkg('docx', rels($oleExt("'", 'External', 'https://evil.example/x'))))), false, 'external');
    check('single-quoted external attachedTemplate', write_zip(raw_zip(pkg('docx', rels($tmplExt("'"))))), false, 'external');
    check('double-quoted external oleObject (still caught)', write_zip(raw_zip(pkg('docx', rels($oleExt('"'))))), false);

    /* (b) character references */
    check('entity-encoded TargetMode (&#69;xternal) on oleObject, https target',
        write_zip(raw_zip(pkg('docx', rels($oleExt('"', '&#69;xternal', 'https://evil.example/x'))))), false, 'external');
    check('hex-entity TargetMode (&#x45;xternal) on attachedTemplate',
        write_zip(raw_zip(pkg('docx', rels($tmplExt('"', '&#x45;xternal'))))), false, 'external');
    check('entity-encoded Type basename (&#111;leObject)',
        write_zip(raw_zip(pkg('docx', rels('<Relationship Id="r" Type="' . R_TYPE . '&#111;leObject" Target="https://e.example/x" TargetMode="External"/>')))), false, 'external');
    check('entity-encoded mhtml: target, internal mode',
        write_zip(raw_zip(pkg('docx', rels('<Relationship Id="r" Type="' . R_TYPE . 'hyperlink" Target="&#109;html:http://e.example/x!y"/>')))), false, 'dangerous');
    check('TargetMode with whitespace and odd case ( external )',
        write_zip(raw_zip(pkg('docx', rels($oleExt('"', ' eXternal ', 'https://e.example/x'))))), false, 'external');
    check('prefixed Relationship element in another prefix',
        write_zip(raw_zip(pkg('docx', '<?xml version="1.0"?><x:Relationships xmlns:x="' . REL_NS . '"><x:Relationship Id="r" Type="' . R_TYPE . 'oleObject" Target="https://e.example/x" TargetMode="External"/></x:Relationships>'))), false, 'external');

    /* dangerous targets regardless of TargetMode */
    foreach (['mhtml:http://e/x!y', 'ms-msdt:/id PCWDiagnostic', ' file:///c:/windows/x', '\\\\evil\\share\\x.dotm', '//evil/share/x',
              'javascript:alert(1)', 'vbscript:msgbox', "jav\tascript:alert(1)", 'MS-WORD:ofe|u|https://e/x', '%6Dhtml:http://e/x'] as $t) {
        $esc = htmlspecialchars($t, ENT_XML1 | ENT_QUOTES);
        check('dangerous target ' . json_encode($t) . ' with no TargetMode',
            write_zip(raw_zip(pkg('docx', rels('<Relationship Id="r" Type="' . R_TYPE . 'hyperlink" Target="' . $esc . '"/>')))), false, 'dangerous');
    }

    /* (c) duplicate entries */
    $evil = rels($oleExt('"', 'External', 'https://evil.example/x'));
    $p = pkg('docx', $cleanRels);
    $p[] = ['word/_rels/document.xml.rels', $evil];
    check('duplicate entry name (harmless first, malicious second)', write_zip(raw_zip($p)), false);
    $p = pkg('docx', $cleanRels);
    $p[] = ['WORD/_rels/Document.xml.rels', $evil];
    check('duplicate entry name differing only by case', write_zip(raw_zip($p)), false);
    $p = pkg('docx', $cleanRels);
    $p[] = ['word/./_rels/document.xml.rels', $evil];
    check('entry name with ./ segment', write_zip(raw_zip($p)), false);
    $p = pkg('docx', $cleanRels);
    $p[] = ['word\\_rels\\document.xml.rels', $evil];
    check('entry name with backslashes', write_zip(raw_zip($p)), false);
    $p = pkg('docx', $cleanRels);
    $p[] = ['/word/_rels/document.xml.rels', $evil];
    check('entry name with leading slash', write_zip(raw_zip($p)), false);
    $p = pkg('docx', $cleanRels);
    $p[] = ['word//_rels/document.xml.rels', $evil];
    check('entry name with empty segment', write_zip(raw_zip($p)), false);
    $p = pkg('docx', $cleanRels);
    $p[] = ['word/_rels/document%2Exml.rels', $evil];
    check('entry name that collides after percent-decoding', write_zip(raw_zip($p)), false, 'duplicate');
    $p = pkg('docx', $cleanRels);
    $p[] = ['[content_types].xml', CT_HEAD . '</Types>'];
    check('duplicate [Content_Types].xml', write_zip(raw_zip($p)), false, 'duplicate');

    /* (d) padding past 2 MiB, and the 5 MiB cap */
    $pad = '<!-- ' . str_replace('--', '-a', base64_encode(random_bytes(2400 * 1024))) . ' -->';
    check('external oleObject placed after 3 MiB of incompressible padding',
        write_zip(raw_zip(pkg('docx', rels($pad . $oleExt('"', 'External', 'https://evil.example/x'))))), false, 'external');
    $big = '<!-- ' . str_replace('--', '-a', base64_encode(random_bytes(4 * 1024 * 1024))) . ' -->';
    check('.rels part over 5 MiB refused', write_zip(raw_zip(pkg('docx', rels($big . '<Relationship Id="r" Type="' . R_TYPE . 'image" Target="media/image1.png"/>')))), false, 'too large');

    /* DTD / entities */
    check('DOCTYPE in .rels', write_zip(raw_zip(pkg('docx', rels('<Relationship Id="r" Type="' . R_TYPE . 'image" Target="media/image1.png"/>',
        '<?xml version="1.0"?><!DOCTYPE Relationships [<!ENTITY m "External">]>')))), false, 'document type');
    check('DOCTYPE with external entity (XXE) in .rels', write_zip(raw_zip(pkg('docx', rels('<Relationship Id="r" Type="' . R_TYPE . 'oleObject" Target="x" TargetMode="&m;"/>',
        '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY m SYSTEM "file:///etc/passwd">]>')))), false, 'document type');
    $u16 = "\xFF\xFE" . mb_convert_encoding(rels('<Relationship Id="r" Type="' . R_TYPE . 'image" Target="media/image1.png"/>',
        '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE Relationships [<!ENTITY m "External">]>'), 'UTF-16LE', 'UTF-8');
    check('DOCTYPE hidden in a UTF-16 .rels', write_zip(raw_zip(pkg('docx', $u16))), false);
    check('DOCTYPE in [Content_Types].xml', write_zip(raw_zip(pkg('docx', null, [],
        '<?xml version="1.0"?><!DOCTYPE Types []>' . substr(CT_HEAD, strlen('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>')) . '</Types>'))), false, 'document type');
    check('malformed .rels XML', write_zip(raw_zip(pkg('docx', rels('<Relationship Id="r" Type="x" Target="y">')))), false);

    /* Excel 4.0 (XLM) macro sheets */
    $xlmCT = static fn(string $part, string $ct) => CT_HEAD . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/' . $part . '" ContentType="' . $ct . '"/></Types>';
    check('xlsx with xl/macrosheets/ part and macrosheet content type refused', write_zip(raw_zip(pkg('xlsx', null,
        [['xl/macrosheets/sheet1.xml', '<?xml version="1.0"?><xm:macrosheet xmlns:xm="http://schemas.microsoft.com/office/excel/2006/main"/>']],
        $xlmCT('xl/macrosheets/sheet1.xml', 'application/vnd.ms-excel.macrosheet+xml')))), false, 'macro');
    check('intlmacrosheet content type on an innocently named part refused', write_zip(raw_zip(pkg('xlsx', null,
        [['xl/worksheets/sheet9.xml', '<?xml version="1.0"?><x/>']],
        $xlmCT('xl/worksheets/sheet9.xml', 'application/vnd.ms-excel.intlmacrosheet+xml')))), false, 'macro');
    check('entity-encoded macrosheet content type refused', write_zip(raw_zip(pkg('xlsx', null,
        [['xl/worksheets/sheet9.xml', '<?xml version="1.0"?><x/>']],
        $xlmCT('xl/worksheets/sheet9.xml', 'application/vnd.ms-excel.&#109;acrosheet+xml')))), false, 'macro');
    check('xl/macrosheets/ part alone (generic content type) refused', write_zip(raw_zip(pkg('xlsx', null,
        [['xl/macrosheets/sheet1.xml', '<?xml version="1.0"?><x/>']]))), false, 'macro');
    check('xlMacrosheet relationship to an oddly named part refused', write_zip(raw_zip(pkg('xlsx',
        rels('<Relationship Id="rId5" Type="http://schemas.microsoft.com/office/2006/relationships/xlMacrosheet" Target="worksheets/sheet9.xml"/>'),
        [['xl/worksheets/sheet9.xml', '<?xml version="1.0"?><x/>']]))), false, 'macro');
    check('xlIntlMacrosheet relationship refused', write_zip(raw_zip(pkg('xlsx',
        rels("<Relationship Id='rId5' Type='http://schemas.microsoft.com/office/2006/relationships/xlIntl&#77;acrosheet' Target='worksheets/s.xml'/>"),
        [['xl/worksheets/s.xml', '<?xml version="1.0"?><x/>']]))), false, 'macro');

    /* zip layout: one package only, every local byte accounted for */
    $evil = pkg('docx', rels($oleExt('"')));
    $clean = pkg('docx');
    check('clean docx with signed data descriptors', write_zip(zip_with($clean, ['desc' => 'sig'])), true);
    check('clean docx with unsigned data descriptors', write_zip(zip_with($clean, ['desc' => 'nosig'])), true);
    $raw0 = zip_with($clean);
    check('clean docx with a zip comment', write_zip(substr($raw0, 0, -2) . pack('v', 22) . 'Saved by SJVN scanner.'), true);
    [$l1, $c1, $k1] = zip_parts($evil);
    $first = $l1 . $c1 . eocd($k1, strlen($c1), strlen($l1));
    [$l2, $c2, $k2] = zip_parts($clean, ['base' => strlen($first)]);
    check('malicious package + clean package, two EOCDs (clean last) refused',
        write_zip($first . $l2 . $c2 . eocd($k2, strlen($c2), strlen($first) + strlen($l2))), false, 'not a valid');
    [$l3, $c3, $k3] = zip_parts($clean, ['base' => strlen($l1)]);
    check('unreferenced malicious local entries before a clean package refused',
        write_zip($l1 . $l3 . $c3 . eocd($k3, strlen($c3), strlen($l1) + strlen($l3))), false, 'not a valid');
    [$l4, $c4, $k4] = zip_parts($clean);
    check('unreferenced local entry between the last entry and the central directory refused',
        write_zip($l4 . "PK\x03\x04" . str_repeat("\0", 40) . $c4 . eocd($k4, strlen($c4), strlen($l4) + 44)), false, 'not a valid');
    check('gap bytes between local entries refused', write_zip(zip_with($clean, ['gap' => str_repeat('X', 16)])), false, 'not a valid');
    check('prefix bytes before the first local header refused', write_zip(zip_with($clean, [], 'MZ' . str_repeat("\0", 62))), false, 'not a valid');
    check('trailing bytes after the EOCD refused', write_zip(zip_with($clean, [], '', 'junk')), false, 'not a valid');
    $raw = zip_with($clean);
    check('EOCD comment that contains a second EOCD signature refused',
        write_zip(substr($raw, 0, -2) . pack('v', 26) . eocd(0, 0, 0, 'xxxx')), false, 'not a valid');

    /* existing macro / OLE / exe / content-type checks */
    check('macro content type (docm main part) refused', write_zip(raw_zip(pkg('docx', null, [],
        CT_HEAD . '<Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>'))), false, 'macro');
    check('entity-encoded macro content type refused', write_zip(raw_zip(pkg('docx', null, [],
        CT_HEAD . '<Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.&#109;acroEnabled.main+xml"/></Types>'))), false, 'macro');
    check('single-quoted vbaProject Default content type refused', write_zip(raw_zip(pkg('docx', null, [],
        CT_HEAD . "<Default Extension='vb' ContentType='application/vnd.ms-office.&#118;baProject'/></Types>"))), false, 'macro');
    check('vbaProject.bin part refused', write_zip(raw_zip(pkg('docx', null, [['word/vbaProject.bin', random_bytes(32)]]))), false, 'macro');
    check('embedded OLE package refused', write_zip(raw_zip(pkg('docx', null, [['word/embeddings/oleObject1.bin', random_bytes(32)]]))), false);
    check('.exe part refused', write_zip(raw_zip(pkg('docx', null, [['word/media/a.exe', 'MZ']]))), false);
    check('missing [Content_Types].xml refused', write_zip(raw_zip(array_slice(pkg('docx'), 1))), false);
    check('not a zip at all', write_zip('PK' . random_bytes(100)), false);

    /* zip bomb: one highly compressible part over the ratio */
    check('high-ratio part refused', write_zip(raw_zip(pkg('docx', null, [['word/media/big.xml', str_repeat('A', 4 * 1024 * 1024)]]))), false, 'zip bomb');
    $saved = $DMS_CFG['zip_uncompressed_cap'];
    $DMS_CFG['zip_uncompressed_cap'] = 256 * 1024;
    check('total inflated size cap enforced', write_zip(raw_zip(pkg('docx', null, [['word/media/r.bin', random_bytes(300 * 1024)]]))), false, 'zip bomb');
    $DMS_CFG['zip_uncompressed_cap'] = $saved;
} finally {
    foreach (glob($TMP . '/*') ?: [] as $f) @unlink($f);
    @rmdir($TMP);
}

printf("%s: %d/%d passed\n", $fails ? 'FAILED' : 'OK', $n - $fails, $n);
exit($fails ? 1 : 0);

<?php
/* Watermarked page images for Restricted documents ("view, no download").
   The file is decrypted into a private temporary file (storage tmp, 0600) only long enough for pdftoppm to render
   one page; the page is then stamped with the viewer's name, employee ID, time (IST) and network address, tiled
   across the page, and sent as a PNG with no-store. The original never leaves the server. */
if (!defined('DMS')) { http_response_code(404); exit; }
require_once __DIR__ . '/textract.php';   // dms_run, dms_tool

const DMS_VIEW_TYPES = ['pdf', 'jpg', 'jpeg', 'png'];
const DMS_VIEW_MAX_PAGES = 300;

/** May $u see watermarked pages of this document (instead of nothing)? $folderBits = folder permissions. */
function dms_view_pages_ok(array $u, array $doc, int $folderBits): bool
{
    global $DMS_CFG;
    return !empty($DMS_CFG['restricted_view']) && $doc['classification'] === 'restricted' && $doc['status'] === 'available'
        && dms_ws_role($u, $doc['workspace_id']) !== 'dept_admin' && ($folderBits & DMS_P_PREVIEW)
        && (in_array(strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION)), DMS_VIEW_TYPES, true)
            || (function_exists('dms_rendition_ext') && dms_rendition_ext(pathinfo($doc['name'], PATHINFO_EXTENSION))));
}

/** Decrypts the version into a private temp file; caller must unlink. */
function dms_view_tmp(array $version, string $ext): string
{
    global $DMS_CFG;
    $dir = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $tmp = $dir . '/view-' . bin2hex(random_bytes(8)) . '.' . $ext;
    $fh = fopen($tmp, 'xb');
    chmod($tmp, 0600);
    try { dms_stream_file($version, static function (string $c) use ($fh) { fwrite($fh, $c); }); } finally { fclose($fh); }
    return $tmp;
}

function dms_view_page_count(array $version, string $ext): int
{
    if ($ext !== 'pdf') return 1;
    $tmp = dms_view_tmp($version, 'pdf');
    try {
        $info = (string) dms_run([dms_tool('pdfinfo') ?? 'pdfinfo', $tmp], 20);
    } finally { @unlink($tmp); }
    return preg_match('/^Pages:\s+(\d+)/m', $info, $m) ? max(1, min(DMS_VIEW_MAX_PAGES, (int) $m[1])) : 1;
}

/** PNG bytes of page $page (1-based), watermarked with $stamp. Null if the page cannot be rendered. */
function dms_view_page_png(array $version, string $ext, int $page, string $stamp): ?string
{
    $tmp = dms_view_tmp($version, $ext === 'jpeg' ? 'jpg' : $ext);
    $im = null;
    try {
        if ($ext === 'pdf') {
            $pp = dms_tool('pdftoppm');
            if (!$pp) return null;
            $png = dms_run([$pp, '-r', '110', '-f', (string) $page, '-l', (string) $page, '-png', '-singlefile', $tmp], 30);
            if ($png === null || $png === '') return null;
            $im = @imagecreatefromstring($png);
        } else {
            if ($page !== 1) return null;
            $im = @imagecreatefromstring((string) file_get_contents($tmp));
        }
    } finally { @unlink($tmp); }
    if (!$im) return null;
    // keep it screen-sized: no high-resolution copy leaves the server
    $w = imagesx($im); $h = imagesy($im);
    if ($w > 1400) { $nh = (int) round($h * 1400 / $w); $s = imagescale($im, 1400, $nh); $im = $s; $w = 1400; $h = $nh; }   // GD images free themselves (imagedestroy is deprecated in PHP 8.5)
    imagealphablending($im, true);
    dms_watermark($im, $w, $h, $stamp);
    ob_start();
    imagepng($im, null, 6);
    $im = null;
    return (string) ob_get_clean();
}

function dms_watermark($im, int $w, int $h, string $stamp): void
{
    global $DMS_CFG;
    $font = null;
    foreach ($DMS_CFG['watermark_fonts'] as $f) if (is_file($f)) { $font = $f; break; }
    $faint = imagecolorallocatealpha($im, 120, 20, 20, 100);   // 0 = opaque, 127 = clear
    $bar = imagecolorallocatealpha($im, 255, 255, 255, 30);
    $ink = imagecolorallocate($im, 110, 20, 20);
    if ($font && function_exists('imagettftext')) {
        $size = max(12, (int) round($w / 60));
        for ($y = -$h; $y < 2 * $h; $y += (int) ($size * 9)) {
            for ($x = -$w; $x < 2 * $w; $x += (int) ($size * 28)) imagettftext($im, $size, 30, $x, $y, $faint, $font, $stamp);
        }
        imagefilledrectangle($im, 0, $h - $size * 2, $w, $h, $bar);
        imagettftext($im, (int) round($size * .75), 0, 10, $h - (int) ($size * .6), $ink, $font, 'RESTRICTED · view only · ' . $stamp);
    } else {
        for ($y = 10; $y < $h; $y += 70) for ($x = ($y / 70 % 2) * 120; $x < $w; $x += 420) imagestring($im, 5, $x, $y, $stamp, $faint);
        imagefilledrectangle($im, 0, $h - 22, $w, $h, $bar);
        imagestring($im, 4, 8, $h - 19, 'RESTRICTED - view only - ' . $stamp, $ink);
    }
}

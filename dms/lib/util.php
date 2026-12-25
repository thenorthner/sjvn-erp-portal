<?php
if (!defined('DMS')) { http_response_code(404); exit; }

function dms_uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function dms_is_uuid($v): bool
{
    return is_string($v) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $v);
}

function dms_json($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

/** Unauthorised and missing objects get the SAME answer, so nobody can probe which ids exist. */
function dms_not_found(): void
{
    dms_json(['error' => 'Not found.'], 404);
}

function dms_h($v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dms_client_ip(): string
{
    // REMOTE_ADDR: partials/client_ip.php has already put the real client there when the request came through a
    // proxy listed in SJVN_TRUSTED_PROXIES. X-Forwarded-For is never read here: a client could write anything in it.
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Validates a folder or file name. Returns the cleaned name or null.
 * No path separators, no traversal, no control chars, no Windows reserved names, no leading/trailing dots or spaces.
 */
function dms_clean_name($name, int $max = 120): ?string
{
    if (!is_string($name)) return null;
    // Invisible characters go: those that turn the text around ("report\u{202E}fdp.exe" shows as "reportexe.pdf") and
    // those that make two different names look the same. The joiners U+200C/U+200D stay where a spelling needs them:
    // after a vowel sign or halant (Hindi), between letters of an Indian or the Urdu script, and inside an emoji.
    $name = preg_replace('/[\x{80}-\x{9F}\x{AD}\x{61C}\x{180E}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}]/u', '', $name) ?? '';
    $script = '\p{Devanagari}\p{Bengali}\p{Gurmukhi}\p{Gujarati}\p{Oriya}\p{Tamil}\p{Telugu}\p{Kannada}\p{Malayalam}\p{Sinhala}\p{Arabic}\p{So}\x{1F3FB}-\x{1F3FF}';
    $name = preg_replace("/(?<![\\p{M}$script])[\\x{200C}\\x{200D}]|(?<!\\p{M})[\\x{200C}\\x{200D}](?![\\p{L}\\p{M}\\p{So}])/u", '', $name) ?? '';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');   // after the characters above, or two spaces could be left side by side
    if ($name === '' || mb_strlen($name) > $max) return null;
    if (!mb_check_encoding($name, 'UTF-8')) return null;
    if (preg_match('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/u', $name)) return null;
    if ($name === '.' || $name === '..' || str_starts_with($name, '.') || str_ends_with($name, '.')) return null;
    $base = strtoupper(explode('.', $name)[0]);
    if (preg_match('/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])$/', $base)) return null;
    return $name;
}

/** A whole number of 0 or more from request data; anything else (text, a list, a fraction, too long) is $default. */
function dms_int($v, int $default = 0): int
{
    if (is_int($v)) return $v >= 0 ? $v : $default;
    if (is_float($v)) return $v >= 0 && $v <= 9e15 && floor($v) === $v ? (int) $v : $default;
    return is_string($v) && preg_match('/^\s*\d{1,18}\s*$/', $v) ? (int) trim($v) : $default;
}

/** A page number from request data: 1 to 1,000,000. */
function dms_page_no($v): int
{
    return max(1, min(1000000, dms_int($v, 1)));
}

/** Text from request data: a list or an object is $default, never the word "Array". */
function dms_text($v, string $default = ''): string
{
    return is_scalar($v) ? (string) $v : $default;
}

const DMS_QUOTA_MAX_GB = 1048576;   // 1 PB: far above any real quota, far below what the columns and sums can hold

/** A quota typed in GB, as bytes: empty is 0; null when it is not a number, is negative or is above DMS_QUOTA_MAX_GB. */
function dms_gb_bytes($v): ?int
{
    if ($v === null || (is_string($v) && trim($v) === '')) return 0;
    if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric(trim($v)))) return null;
    $f = (float) (is_string($v) ? trim($v) : $v);
    if (!is_finite($f) || $f < 0 || $f > DMS_QUOTA_MAX_GB) return null;
    return (int) round($f * 1024 * 1024 * 1024);
}

function dms_bytes(int $n): string
{
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0; $f = (float) $n;
    while ($f >= 1024 && $i < count($u) - 1) { $f /= 1024; $i++; }
    return ($i === 0 ? (string) $n : number_format($f, $f < 10 ? 1 : 0)) . ' ' . $u[$i];
}

function dms_input(): array
{
    static $in = null;
    if ($in !== null) return $in;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input', false, null, 0, 1024 * 1024);
        $in = json_decode((string) $raw, true);
        if (!is_array($in)) $in = [];
    } else {
        $in = $_POST;
    }
    return $in;
}

function dms_notify(int $userId, string $kind, string $msg): void
{
    global $conn;
    $st = $conn->prepare('INSERT INTO dms_notifications (user_id, kind, message) VALUES (?, ?, ?)');
    $msg = mb_substr($msg, 0, 500);
    $st->bind_param('iss', $userId, $kind, $msg);
    $st->execute();
}

/** The <head> lines every DMS screen shares: the three typefaces and the DMS theme (assets/dms-theme.css).
    The fonts are served from this server (assets/fonts/fonts.css); DMS_FONT_CSS may point at another local file. */
function dms_theme_head(): string
{
    $fonts = getenv('DMS_FONT_CSS');   // partials/head.php already links assets/fonts/fonts.css
    $out = '';
    if (!$fonts) {
        return '<link rel="stylesheet" href="assets/dms-theme.css">' . "\n";
    }
    $out .= '<link rel="stylesheet" href="' . dms_h($fonts) . '">' . "\n"
          . '<link rel="stylesheet" href="assets/dms-theme.css">' . "\n";
    return $out;
}

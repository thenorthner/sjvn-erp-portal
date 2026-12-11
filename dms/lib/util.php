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
    // REMOTE_ADDR only: X-Forwarded-For is client-controlled unless a trusted proxy sets it.
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Validates a folder or file name. Returns the cleaned name or null.
 * No path separators, no traversal, no control chars, no Windows reserved names, no leading/trailing dots or spaces.
 */
function dms_clean_name($name, int $max = 120): ?string
{
    if (!is_string($name)) return null;
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '' || mb_strlen($name) > $max) return null;
    if (!mb_check_encoding($name, 'UTF-8')) return null;
    if (preg_match('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/u', $name)) return null;
    if ($name === '.' || $name === '..' || str_starts_with($name, '.') || str_ends_with($name, '.')) return null;
    $base = strtoupper(explode('.', $name)[0]);
    if (preg_match('/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])$/', $base)) return null;
    return $name;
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
    Fonts come from Google Fonts with a system fallback in the font stacks, so the pages still work if the
    request is blocked. To self-host, put the woff2 files in assets/fonts and point DMS_FONT_CSS at a local file. */
function dms_theme_head(): string
{
    $fonts = getenv('DMS_FONT_CSS') ?: 'https://fonts.googleapis.com/css2?family=Instrument+Serif&family=Inter:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap';
    $out = '';
    if (str_starts_with($fonts, 'https://fonts.googleapis.com/')) {
        $out .= '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
              . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    }
    $out .= '<link rel="stylesheet" href="' . dms_h($fonts) . '">' . "\n"
          . '<link rel="stylesheet" href="assets/dms-theme.css">' . "\n";
    return $out;
}

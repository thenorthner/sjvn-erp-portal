<?php
/* Documents that arrive by email or from a network scanner (docs/dms-design.md 6.13).

   A Dept Admin sets up an intake channel for the workspace:
     - email:   an address such as dms+<token>@sjvn.nic.in ($DMS_CFG['intake_address']). The mail server delivers
                every message for it into a Maildir (<intake_dir>/mail/new). Only a portal user who may add files to the
                target folder can send, and only when the receiving mail server says the sender is genuine
                (Authentication-Results from intake_authserv_id with dmarc=pass, or an aligned dkim=pass / spf=pass).
     - scanner: a drop folder <intake_dir>/scan/<token>/ that the scanner writes to (SMB or FTP share set up by IT).
                The files are stored under the name of the Dept Admin who set the scanner up, while they stay Dept Admin.
   dms/cli/intake.php (cron, every minute) takes what arrived and stores each file through dms_ingest(): type checks,
   quota, antivirus and encryption exactly as a browser upload. The original is deleted from the intake folder at once;
   every file taken or refused is written to dms_intake_log with the reason. */
if (!defined('DMS')) { http_response_code(404); exit; }
require_once __DIR__ . '/review.php';   // dms_review_user()

const DMS_INTAKE_MAX_CHANNELS = 10;          // per workspace
const DMS_INTAKE_MAX_ATTACHMENTS = 20;       // per email
const DMS_INTAKE_MAX_PER_RUN = 200;          // files per scanner per run
const DMS_INTAKE_MIME_DEPTH = 6;
const DMS_INTAKE_MIME_PARTS = 120;

function dms_intake_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) {
        $ok = (bool) $conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_intake_channels'")->fetch_row()[0];
    }
    return $ok;
}

function dms_intake_dir(): string
{
    global $DMS_CFG;
    return rtrim((string) ($DMS_CFG['intake_dir'] ?? '') ?: rtrim($DMS_CFG['storage_dir'], '/') . '/intake', '/');
}

function dms_intake_token(): string
{
    $abc = 'abcdefghjkmnpqrstuvwxyz23456789';   // no 0/o, 1/l/i: read aloud and typed into a scanner
    $t = '';
    for ($i = 0; $i < 20; $i++) $t .= $abc[random_int(0, strlen($abc) - 1)];
    return $t;
}

function dms_intake_address(string $token): string
{
    global $DMS_CFG;
    return str_replace('{token}', $token, (string) $DMS_CFG['intake_address']);
}

function dms_intake_scan_path(string $token): string
{
    return dms_intake_dir() . '/scan/' . $token;
}

function dms_intake_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
}

function dms_intake_channel(string $id): ?array
{
    global $conn;
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_intake_channels WHERE id = ? AND removed_at IS NULL');
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

function dms_intake_log(?array $ch, array $row): void
{
    global $conn;
    $now = dms_intake_now();
    $cid = $ch['id'] ?? null;
    $ws = $ch['workspace_id'] ?? null;
    $f = static fn(string $k, int $max) => isset($row[$k]) && $row[$k] !== null ? mb_substr((string) $row[$k], 0, $max) : null;
    $sender = $f('sender', 255); $subject = $f('subject', 250); $mid = $f('message_id', 255); $file = $f('file_name', 200);
    $result = $row['result']; $reason = $f('reason', 300); $doc = $row['document_id'] ?? null; $uid = $row['user_id'] ?? null;
    $st = $conn->prepare('INSERT INTO dms_intake_log (channel_id, workspace_id, received_at, sender, subject, message_id, file_name, result, reason, document_id, user_id)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $st->bind_param('ssssssssssi', $cid, $ws, $now, $sender, $subject, $mid, $file, $result, $reason, $doc, $uid);
    $st->execute();
}

/* ── the Dept Admin's side: list, add, pause, new token, remove ── */

function dms_intake_list(string $wsId): array
{
    global $conn;
    $st = $conn->prepare('SELECT c.*, f.name AS folder_name, f.deleted_at AS folder_deleted, u.name AS created_by_name FROM dms_intake_channels c
                          JOIN dms_folders f ON f.id = c.folder_id LEFT JOIN users u ON u.id = c.created_by
                          WHERE c.workspace_id = ? AND c.removed_at IS NULL ORDER BY c.created_at');
    $st->bind_param('s', $wsId);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $out[] = ['id' => $c['id'], 'kind' => $c['kind'], 'name' => $c['name'], 'status' => $c['status'], 'classification' => $c['classification'],
                  'folder_id' => $c['folder_id'], 'folder_name' => $c['folder_name'], 'folder_gone' => $c['folder_deleted'] !== null,
                  'address' => $c['kind'] === 'email' ? dms_intake_address($c['token']) : null,
                  'drop_folder' => $c['kind'] === 'scanner' ? 'scan/' . $c['token'] : null,
                  'created_by' => $c['created_by_name'], 'created_at' => $c['created_at'], 'last_used_at' => $c['last_used_at']];
    }
    $st = $conn->prepare('SELECT l.id, l.channel_id, c.name AS channel_name, c.kind, l.received_at, l.sender, l.subject, l.file_name, l.result, l.reason, l.document_id,
                                 d.folder_id, d.deleted_at AS doc_deleted
                          FROM dms_intake_log l LEFT JOIN dms_intake_channels c ON c.id = l.channel_id LEFT JOIN dms_documents d ON d.id = l.document_id
                          WHERE l.workspace_id = ? ORDER BY l.id DESC LIMIT 50');
    $st->bind_param('s', $wsId);
    $st->execute();
    $log = array_map(static fn($r) => ['id' => (int) $r['id'], 'channel' => $r['channel_name'], 'kind' => $r['kind'], 'received_at' => $r['received_at'],
                                       'sender' => $r['sender'], 'subject' => $r['subject'], 'file_name' => $r['file_name'], 'result' => $r['result'],
                                       'reason' => $r['reason'], 'document_id' => $r['doc_deleted'] === null ? $r['document_id'] : null, 'folder_id' => $r['folder_id']],
                     $st->get_result()->fetch_all(MYSQLI_ASSOC));
    return ['channels' => $out, 'log' => $log];
}

/** Root-level folder of that name, made if missing. Returns the folder row or an error string. */
function dms_intake_folder(array $u, array $ws, string $name)
{
    global $conn;
    $root = dms_ws_root($ws['id']);
    if (!$root) return 'The workspace has no root folder.';
    $st = $conn->prepare('SELECT id FROM dms_folders WHERE workspace_id = ? AND parent_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
    $st->bind_param('sss', $ws['id'], $root['id'], $name);
    $st->execute();
    if ($r = $st->get_result()->fetch_row()) return dms_fetch_folder($r[0]);
    $id = dms_uuid4();
    $path = $root['path'] . $id . '/';
    $depth = (int) $root['depth'] + 1;
    try {
        $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,?,?,?,?,?)');
        $st->bind_param('sssssii', $id, $ws['id'], $root['id'], $name, $path, $depth, $u['id']);
        $st->execute();
        dms_audit('create_folder', 'folder', $id, $ws['id'], 'success', $name . ' (for intake)');
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1062) throw $e;
        return dms_intake_folder($u, $ws, $name);
    }
    return dms_fetch_folder($id);
}

/** @return array ok, channel | error, code */
function dms_intake_add(array $u, array $ws, string $kind, string $name, string $folderName, string $cls): array
{
    global $conn;
    if (!in_array($kind, ['email', 'scanner'], true)) return ['ok' => false, 'code' => 422, 'error' => 'Choose email or scanner.'];
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f<>]/u', $name)) return ['ok' => false, 'code' => 422, 'error' => 'Give a name of up to 80 characters, such as "Finance mailbox" or "Scanner on the third floor".'];
    $folderName = dms_clean_name($folderName === '' ? 'Inbox' : $folderName);
    if ($folderName === null) return ['ok' => false, 'code' => 422, 'error' => 'Folder names cannot be empty, longer than 120 characters, or contain / \\ : * ? " < > |.'];
    if (!in_array($cls, ['public', 'internal', 'confidential'], true)) return ['ok' => false, 'code' => 422, 'error' => 'Files that arrive by email or scanner can be Public, Internal or Confidential. Mark a file Restricted after it arrives.'];
    $st = $conn->prepare('SELECT COUNT(*) FROM dms_intake_channels WHERE workspace_id = ? AND removed_at IS NULL');
    $st->bind_param('s', $ws['id']);
    $st->execute();
    if ((int) $st->get_result()->fetch_row()[0] >= DMS_INTAKE_MAX_CHANNELS) return ['ok' => false, 'code' => 409, 'error' => 'A workspace can have at most ' . DMS_INTAKE_MAX_CHANNELS . ' email addresses and scanners.'];
    $folder = dms_intake_folder($u, $ws, $folderName);
    if (!is_array($folder)) return ['ok' => false, 'code' => 409, 'error' => $folder];
    $id = dms_uuid4();
    $token = dms_intake_token();
    $now = dms_intake_now();
    $st = $conn->prepare('INSERT INTO dms_intake_channels (id, workspace_id, kind, name, token, folder_id, classification, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
    $st->bind_param('sssssssis', $id, $ws['id'], $kind, $name, $token, $folder['id'], $cls, $u['id'], $now);
    $st->execute();
    if ($kind === 'scanner') dms_intake_make_drop($token);
    dms_audit('intake_add', 'workspace', $ws['id'], $ws['id'], 'success', "$kind \"$name\" into {$folder['name']} ($cls)");
    return ['ok' => true, 'id' => $id];
}

function dms_intake_make_drop(string $token): void
{
    $p = dms_intake_scan_path($token);
    if (!is_dir($p)) @mkdir($p, 0770, true);
}

/** pause | resume | new_token | remove */
function dms_intake_update(array $u, array $ch, string $op): array
{
    global $conn;
    $now = dms_intake_now();
    $label = "{$ch['kind']} \"{$ch['name']}\"";
    switch ($op) {
        case 'pause':
        case 'resume':
            $s = $op === 'pause' ? 'paused' : 'active';
            if ($op === 'resume' && $ch['kind'] === 'scanner') {
                // the scanner's files are stored under its owner's name: whoever turns it back on takes it over
                $st = $conn->prepare("UPDATE dms_intake_channels SET status = ?, created_by = ? WHERE id = ?");
                $st->bind_param('sis', $s, $u['id'], $ch['id']);
            } else {
                $st = $conn->prepare('UPDATE dms_intake_channels SET status = ? WHERE id = ?');
                $st->bind_param('ss', $s, $ch['id']);
            }
            $st->execute();
            break;
        case 'new_token':
            $t = dms_intake_token();
            $st = $conn->prepare('UPDATE dms_intake_channels SET token = ? WHERE id = ?');
            $st->bind_param('ss', $t, $ch['id']);
            $st->execute();
            if ($ch['kind'] === 'scanner') {
                $old = dms_intake_scan_path($ch['token']);
                if (is_dir($old)) @rename($old, dms_intake_scan_path($t)); else dms_intake_make_drop($t);
            }
            break;
        case 'remove':
            $st = $conn->prepare('UPDATE dms_intake_channels SET removed_at = ?, status = \'paused\' WHERE id = ?');
            $st->bind_param('ss', $now, $ch['id']);
            $st->execute();
            if ($ch['kind'] === 'scanner') @rmdir(dms_intake_scan_path($ch['token']));   // only if empty
            break;
        default:
            return ['ok' => false, 'code' => 422, 'error' => 'Unknown change.'];
    }
    dms_audit('intake_' . $op, 'workspace', $ch['workspace_id'], $ch['workspace_id'], 'success', $label);
    return ['ok' => true];
}

/* ── MIME: enough of RFC 5322 / 2045-2047 / 2231 to find the attachments of a message ── */

/** @return array [headers: lower-case name => [values, top first], body: string] */
function dms_mime_split(string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $pos = strpos($raw, "\n\n");
    $head = $pos === false ? $raw : substr($raw, 0, $pos);
    $body = $pos === false ? '' : substr($raw, $pos + 2);
    $head = preg_replace("/\n[ \t]+/", ' ', $head);   // unfold
    $h = [];
    foreach (explode("\n", $head) as $line) {
        if (!preg_match('/^([!-9;-~]+):[ \t]*(.*)$/', $line, $m)) continue;
        $h[strtolower($m[1])][] = trim($m[2]);
    }
    return ['headers' => $h, 'body' => $body];
}

function dms_mime_words(string $s): string
{
    $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    $d = $d === false ? $s : $d;
    return mb_check_encoding($d, 'UTF-8') ? $d : mb_convert_encoding($d, 'UTF-8', 'ISO-8859-1');
}

/** "text/plain; charset=utf-8; name*=UTF-8''a%20b.pdf" → ['value' => 'text/plain', 'charset' => 'utf-8', 'name' => 'a b.pdf'] */
function dms_mime_params(string $v): array
{
    $parts = [];
    $cur = ''; $q = false;
    for ($i = 0, $n = strlen($v); $i < $n; $i++) {
        $c = $v[$i];
        if ($c === '"' && ($i === 0 || $v[$i - 1] !== '\\')) $q = !$q;
        if ($c === ';' && !$q) { $parts[] = $cur; $cur = ''; continue; }
        $cur .= $c;
    }
    $parts[] = $cur;
    $out = ['value' => strtolower(trim(array_shift($parts)))];
    $cont = [];
    foreach ($parts as $p) {
        if (!preg_match('/^\s*([^=\s]+)\s*=\s*(.*?)\s*$/s', $p, $m)) continue;
        $k = strtolower($m[1]);
        $val = $m[2];
        if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') $val = stripcslashes(substr($val, 1, -1));
        if (preg_match('/^([a-z0-9_-]+)\*(\d+)(\*?)$/', $k, $mm)) { $cont[$mm[1]][(int) $mm[2]] = [$val, $mm[3] === '*']; continue; }   // RFC 2231 continuations
        if (substr($k, -1) === '*') { $out[substr($k, 0, -1)] = dms_mime_2231($val, true); continue; }
        $out[$k] = dms_mime_words($val);
    }
    foreach ($cont as $k => $segs) {
        ksort($segs);
        $s = '';
        $charsetDone = false;
        foreach ($segs as $seg) {
            [$val, $enc] = $seg;
            if ($enc && !$charsetDone) { $s .= dms_mime_2231($val, true); $charsetDone = true; }
            else $s .= $enc ? rawurldecode($val) : $val;
        }
        $out[$k] = $s;
    }
    return $out;
}

function dms_mime_2231(string $v, bool $withCharset): string
{
    $charset = 'UTF-8';
    if ($withCharset && preg_match("/^([^']*)'[^']*'(.*)$/s", $v, $m)) { $charset = $m[1] ?: 'UTF-8'; $v = $m[2]; }
    $v = rawurldecode($v);
    if (strtoupper($charset) !== 'UTF-8') { $c = @iconv($charset, 'UTF-8//IGNORE', $v); if ($c !== false) $v = $c; }
    return mb_check_encoding($v, 'UTF-8') ? $v : mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1');
}

function dms_mime_decode_body(string $body, string $cte): string
{
    $cte = strtolower(trim($cte));
    if ($cte === 'base64') return (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
    if ($cte === 'quoted-printable') return quoted_printable_decode($body);
    return $body;
}

/** Every leaf part with a file name: [['name' => ..., 'type' => ..., 'data' => ..., 'inline_cid' => bool], ...]. */
function dms_mime_attachments(string $raw): array
{
    $out = [];
    $count = 0;
    $walk = static function (string $raw, int $depth) use (&$walk, &$out, &$count): void {
        if ($depth > DMS_INTAKE_MIME_DEPTH || ++$count > DMS_INTAKE_MIME_PARTS) return;
        $m = dms_mime_split($raw);
        $ct = dms_mime_params($m['headers']['content-type'][0] ?? 'text/plain');
        if (str_starts_with($ct['value'], 'multipart/') && !empty($ct['boundary'])) {
            $b = '--' . $ct['boundary'];
            $body = "\n" . $m['body'];
            $pieces = explode("\n" . $b, $body);
            array_shift($pieces);   // the preamble
            foreach ($pieces as $p) {
                if (str_starts_with($p, '--')) break;   // the closing boundary
                $p = preg_replace('/^[ \t]*\n/', '', $p, 1);
                $walk($p, $depth + 1);
            }
            return;
        }
        $cd = dms_mime_params($m['headers']['content-disposition'][0] ?? '');
        $name = $cd['filename'] ?? $ct['name'] ?? null;
        if ($name === null || trim($name) === '') return;   // the message text itself
        $out[] = ['name' => trim($name), 'type' => $ct['value'],
                  'data' => dms_mime_decode_body($m['body'], $m['headers']['content-transfer-encoding'][0] ?? '7bit'),
                  'inline_cid' => ($cd['value'] ?? '') !== 'attachment' && isset($m['headers']['content-id']) && str_starts_with($ct['value'], 'image/')];
    };
    $walk($raw, 0);
    return $out;
}

/** The single address in a From header, lower case, or null (missing, several, or unreadable). */
function dms_mail_from(array $headers): ?string
{
    if (count($headers['from'] ?? []) !== 1) return null;
    $v = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $headers['from'][0]);   // a display name may contain @ or <>
    $v = preg_replace('/\([^()]*\)/', '', $v);
    if (preg_match_all('/<([^<>\s]*)>/', $v, $m)) {
        if (count($m[1]) !== 1 || substr_count(preg_replace('/<[^<>]*>/', '', $v), '@')) return null;
        $addr = $m[1][0];
    } else {
        $addr = trim($v);
    }
    $addr = strtolower(trim($addr));
    return substr_count($addr, '@') === 1 && filter_var($addr, FILTER_VALIDATE_EMAIL) ? $addr : null;
}

/** Is the sender genuine, by the topmost Authentication-Results our own mail server added? */
function dms_mail_authentic(array $headers, string $from): bool
{
    global $DMS_CFG;
    $serv = strtolower(trim((string) ($DMS_CFG['intake_authserv_id'] ?? '')));
    if ($serv === '') return false;
    $domain = substr(strrchr($from, '@'), 1);
    foreach ($headers['authentication-results'] ?? [] as $ar) {
        $id = strtolower(trim(strtok($ar, ';')));
        $id = preg_replace('/\s.*$/', '', $id);   // "mx.example 1" (version)
        if ($id !== $serv) continue;   // another server's claim: not trusted. The first of ours decides.
        $ar = strtolower($ar);
        if (preg_match('/\bdmarc=pass\b/', $ar)) return true;
        if (preg_match('/\bdkim=pass\b[^;]*\bheader\.d=([a-z0-9.-]+)/', $ar, $m) && $m[1] === $domain) return true;
        if (preg_match('/\bspf=pass\b[^;]*\bsmtp\.mailfrom=(?:[^@;\s]*@)?([a-z0-9.-]+)/', $ar, $m) && $m[1] === $domain) return true;
        return false;
    }
    return false;
}

/** Tokens of intake addresses this message was delivered to (the mail server's own headers first). */
function dms_mail_tokens(array $headers): array
{
    global $DMS_CFG;
    $pattern = '/' . str_replace('\{token\}', '([a-z2-9]{20})', preg_quote(strtolower((string) $DMS_CFG['intake_address']), '/')) . '/';
    $found = [];
    foreach (['delivered-to', 'x-original-to', 'to', 'cc'] as $h) {
        foreach ($headers[$h] ?? [] as $v) {
            if (preg_match_all($pattern, strtolower($v), $m)) foreach ($m[1] as $t) $found[$t] = true;
        }
    }
    return array_keys($found);
}

/** "a.pdf" → "a (2).pdf" until the name is free in the folder. */
function dms_intake_free_name(string $folderId, string $name): string
{
    global $conn;
    $base = pathinfo($name, PATHINFO_FILENAME);
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    for ($i = 1; $i < 1000; $i++) {
        $try = $i === 1 ? $name : mb_substr($base, 0, 180) . " ($i)" . ($ext !== '' ? ".$ext" : '');
        $st = $conn->prepare('SELECT 1 FROM dms_documents WHERE folder_id = ? AND name_lc = LOWER(?) AND deleted_at IS NULL');
        $st->bind_param('ss', $folderId, $try);
        $st->execute();
        if (!$st->get_result()->fetch_row()) return $try;
    }
    return $name;
}

/** A file name from an email or a scanner, made acceptable: forbidden characters become "_", the extension is kept. */
function dms_intake_clean_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    if (!mb_check_encoding($name, 'UTF-8')) $name = mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
    $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/u', '_', $name)));
    $name = rtrim(ltrim($name, '. '), '. ');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $base = pathinfo($name, PATHINFO_FILENAME);
    if (mb_strlen($name) > 200) $name = mb_substr($base, 0, 190) . ($ext !== '' ? ".$ext" : '');
    if (dms_clean_name($name, 200) === null) $name = 'file_' . $name;
    return dms_clean_name($name, 200) ?? ('file' . ($ext !== '' ? ".$ext" : ''));
}

function dms_intake_store(array $owner, array $ch, array $folder, string $path, string $name, array $meta, string $detail): array
{
    $name = dms_intake_clean_name($name);
    $name = dms_intake_free_name($folder['id'], $name);
    return dms_ingest($owner, $folder, $path, $name, $meta + ['classification' => $ch['classification']], null,
                      ['server_file' => true, 'cli' => true, 'detail' => $detail]) + ['name' => $name];
}

function dms_intake_tmp(string $data): string
{
    global $DMS_CFG;
    $dir = rtrim($DMS_CFG['storage_dir'], '/') . '/tmp';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $p = $dir . '/intake-' . bin2hex(random_bytes(8));
    $old = umask(0077);
    file_put_contents($p, $data);
    umask($old);
    return $p;
}

/** The channel's target folder, if it is still there and not in the recycle bin. */
function dms_intake_target(array $ch): ?array
{
    $f = dms_fetch_folder($ch['folder_id']);
    return $f && $f['deleted_at'] === null && !dms_folder_in_bin($f) ? $f : null;
}

/* ── email ── */

/** Takes one message file from the Maildir. Always removes it. Returns a one-line summary for the CLI. */
function dms_intake_mail(string $file): string
{
    global $conn, $DMS_CFG;
    $maxBytes = (int) $DMS_CFG['intake_mail_max_mb'] * 1048576;
    $size = (int) @filesize($file);
    $raw = $size > 0 && $size <= $maxBytes ? (string) file_get_contents($file, false, null, 0, 64 * 1024) : '';
    $h = dms_mime_split($raw)['headers'];
    $sender = dms_mail_from($h);
    $subject = isset($h['subject'][0]) ? mb_substr(trim(dms_mime_words($h['subject'][0])), 0, 250) : '';
    $mid = isset($h['message-id'][0]) ? mb_substr(trim($h['message-id'][0], " <>"), 0, 255) : null;
    $base = ['sender' => $sender ?? ($h['from'][0] ?? null), 'subject' => $subject, 'message_id' => $mid];
    $refuse = static function (?array $ch, string $reason) use ($file, $base) {
        dms_intake_log($ch, $base + ['result' => 'refused', 'reason' => $reason]);
        @unlink($file);
        return "refused: $reason";
    };

    $tokens = dms_mail_tokens($h);
    $ch = null;
    foreach ($tokens as $t) {
        $st = $conn->prepare('SELECT * FROM dms_intake_channels WHERE token = ? AND kind = \'email\'');
        $st->bind_param('s', $t);
        $st->execute();
        if ($ch = $st->get_result()->fetch_assoc()) break;
    }
    if (!$ch) return $refuse(null, 'Not sent to an intake address in use.');
    if ($ch['removed_at'] !== null) return $refuse($ch, 'This address is no longer in use.');
    if ($size <= 0) return $refuse($ch, 'The message was empty.');
    if ($size > $maxBytes) return $refuse($ch, 'The message is larger than ' . $DMS_CFG['intake_mail_max_mb'] . ' MB.');
    if ($mid !== null) {
        $st = $conn->prepare('SELECT 1 FROM dms_intake_log WHERE channel_id = ? AND message_id = ? LIMIT 1');
        $st->bind_param('ss', $ch['id'], $mid);
        $st->execute();
        if ($st->get_result()->fetch_row()) { @unlink($file); return 'skipped: delivered twice'; }
    }
    if ($ch['status'] !== 'active') return $refuse($ch, 'This address is paused.');
    if ($sender === null) return $refuse($ch, 'The sender address could not be read.');
    $st = $conn->prepare("SELECT id FROM users WHERE email = ? AND status = 'active'");
    $st->bind_param('s', $sender);
    $st->execute();
    $uid = (int) ($st->get_result()->fetch_row()[0] ?? 0);
    $user = $uid ? dms_review_user($uid) : null;
    if (!$user) return $refuse($ch, 'The sender is not an active portal user.');
    if (!dms_mail_authentic($h, $sender)) return $refuse($ch, 'The mail server could not confirm the sender (SPF, DKIM or DMARC).');
    $ws = dms_workspace($ch['workspace_id']);
    $folder = dms_intake_target($ch);
    if (!$folder) return $refuse($ch, 'The target folder was deleted. The Dept Admin must set the address up again.');
    if (!$ws || !(dms_folder_perms($user, $folder) & DMS_P_UPLOAD) || !in_array(dms_ws_role($user, $ws['id']), ['contributor', 'dept_admin'], true)) {
        return $refuse($ch, 'The sender may not add files to this folder.');
    }

    $raw = (string) file_get_contents($file);
    $atts = array_values(array_filter(dms_mime_attachments($raw), static fn($a) => !$a['inline_cid']));
    unset($raw);
    if (!$atts) return $refuse($ch, 'The message had no attachments.');
    if (count($atts) > DMS_INTAKE_MAX_ATTACHMENTS) return $refuse($ch, 'More than ' . DMS_INTAKE_MAX_ATTACHMENTS . ' attachments in one message.');

    $took = 0; $refused = [];
    foreach ($atts as $a) {
        $tmp = dms_intake_tmp($a['data']);
        try {
            $r = dms_intake_store($user, $ch, $folder, $tmp, $a['name'], ['title' => $subject, 'tags' => 'email'], "email intake \"{$ch['name']}\" from $sender");
        } catch (Throwable $e) {
            error_log('[dms] intake mail: ' . $e->getMessage());
            $r = ['ok' => false, 'error' => 'The file could not be stored.'];
        } finally {
            @unlink($tmp);
        }
        if ($r['ok']) {
            $took++;
            dms_intake_log($ch, $base + ['file_name' => $r['name'], 'result' => 'imported', 'document_id' => $r['document_id'], 'user_id' => $user['id']]);
        } else {
            $refused[] = $a['name'] . ': ' . $r['error'];
            dms_intake_log($ch, $base + ['file_name' => $a['name'], 'result' => 'refused', 'reason' => $r['error'], 'user_id' => $user['id']]);
        }
    }
    @unlink($file);
    $now = dms_intake_now();
    $st = $conn->prepare('UPDATE dms_intake_channels SET last_used_at = ? WHERE id = ?');
    $st->bind_param('ss', $now, $ch['id']);
    $st->execute();
    $where = $ws['department'] . ' / ' . $folder['name'];
    $msg = ($subject !== '' ? "Your email \"$subject\": " : 'Your email: ') . ($took === 1 ? '1 file was added' : "$took files were added") . " to $where.";
    if ($refused) $msg .= ' Not added: ' . implode('; ', array_slice($refused, 0, 5)) . (count($refused) > 5 ? '; …' : '');
    dms_notify($user['id'], 'intake', mb_substr($msg, 0, 900));
    return "imported $took, refused " . count($refused);
}

/* ── scanner ── */

/** Takes the files that have settled in one scanner's drop folder. Returns [imported, refused, waiting]. */
function dms_intake_scanner(array $ch): array
{
    global $conn, $DMS_CFG;
    $dir = dms_intake_scan_path($ch['token']);
    if (!is_dir($dir)) { dms_intake_make_drop($ch['token']); return [0, 0, 0]; }
    $files = [];
    foreach (scandir($dir) ?: [] as $n) {
        $p = "$dir/$n";
        if ($n[0] === '.' || $n === 'Thumbs.db' || str_starts_with($n, '~$') || is_link($p) || !is_file($p)) continue;
        $files[] = $p;
        if (count($files) >= DMS_INTAKE_MAX_PER_RUN) break;
    }
    if (!$files) return [0, 0, 0];
    $owner = dms_review_user((int) $ch['created_by']);
    $ws = dms_workspace($ch['workspace_id']);
    $folder = dms_intake_target($ch);
    $stop = null;
    if (!$owner || dms_ws_role($owner, $ch['workspace_id']) !== 'dept_admin') $stop = 'The Dept Admin who set up this scanner is no longer Dept Admin. Another Dept Admin can turn it back on.';
    elseif (!$folder) $stop = 'The target folder was deleted. Set the scanner up again.';
    if ($stop) {
        // pause it once; the files wait in the drop folder until someone turns it back on
        $st = $conn->prepare("UPDATE dms_intake_channels SET status = 'paused' WHERE id = ?");
        $st->bind_param('s', $ch['id']);
        $st->execute();
        dms_intake_log($ch, ['result' => 'refused', 'reason' => 'Paused: ' . $stop]);
        $st = $conn->prepare("SELECT user_id FROM dms_role_assignments WHERE role = 'dept_admin' AND workspace_id = ?");
        $st->bind_param('s', $ch['workspace_id']);
        $st->execute();
        foreach ($st->get_result()->fetch_all() as $r) dms_notify((int) $r[0], 'intake', "Scanner \"{$ch['name']}\" was paused. $stop");
        return [0, 0, count($files)];
    }
    $settle = (int) $DMS_CFG['intake_settle_s'];
    $took = $ref = $wait = 0;
    foreach ($files as $p) {
        clearstatcache(true, $p);
        $m = @filemtime($p);
        if ($m === false || time() - $m < $settle) { $wait++; continue; }   // still being written by the scanner
        $name = basename($p);
        // read into our own private copy first, so the scanner cannot change it while it is checked
        $tmp = dms_intake_tmp((string) file_get_contents($p));
        try {
            $r = dms_intake_store($owner, $ch, $folder, $tmp, $name, ['tags' => 'scan'], "scanner intake \"{$ch['name']}\"");
        } catch (Throwable $e) {
            error_log('[dms] intake scan: ' . $e->getMessage());
            $r = ['ok' => false, 'code' => 500, 'error' => 'The file could not be stored.'];
        } finally {
            @unlink($tmp);
        }
        if ($r['ok']) {
            $took++;
            @unlink($p);
            dms_intake_log($ch, ['file_name' => $r['name'], 'result' => 'imported', 'document_id' => $r['document_id'], 'user_id' => $owner['id']]);
        } elseif (in_array((int) ($r['code'] ?? 0), [413, 500], true)) {
            // quota full or a fault: leave it for the next run, and say so once an hour
            $wait++;
            $st = $conn->prepare('SELECT 1 FROM dms_intake_log WHERE channel_id = ? AND file_name = ? AND result = \'refused\' AND received_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR LIMIT 1');
            $st->bind_param('ss', $ch['id'], $name);
            $st->execute();
            if (!$st->get_result()->fetch_row()) dms_intake_log($ch, ['file_name' => $name, 'result' => 'refused', 'reason' => $r['error'] . ' The file waits and is tried again.']);
        } else {
            $ref++;
            @unlink($p);
            dms_intake_log($ch, ['file_name' => $name, 'result' => 'refused', 'reason' => $r['error'], 'user_id' => $owner['id']]);
        }
    }
    if ($took) {
        $now = dms_intake_now();
        $st = $conn->prepare('UPDATE dms_intake_channels SET last_used_at = ? WHERE id = ?');
        $st->bind_param('ss', $now, $ch['id']);
        $st->execute();
    }
    return [$took, $ref, $wait];
}

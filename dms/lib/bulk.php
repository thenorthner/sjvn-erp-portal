<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Several files at once. Moving and deleting several files use the single-file API calls one by one from the
 * browser, so every file goes through exactly the same checks and audit as when it is handled alone. Two things
 * need the server:
 *
 *   bulk_classify  - one classification for several files, with a result per file (the same rules as update_meta:
 *                    EDIT_METADATA on each file, lowering only by the Dept Admin, no plain text kept for
 *                    Confidential and Restricted files).
 *   download_zip   - several files as one ZIP. Each file needs DOWNLOAD (so Restricted files only for the Dept
 *                    Admin), counts against the download rate limit and gets its own "download" audit row.
 *                    Every file is decrypted and checked BEFORE the first byte is sent (first pass: CRC-32 and the
 *                    stored SHA-256), then streamed (second pass) into a ZIP written on the fly: plain text never
 *                    touches the disk, and a tampered file stops the whole download with a clean error.
 */

const DMS_BULK_MAX = 100;         // files per bulk request
const DMS_ZIP_MAX_FILES = 50;

/** Clean list of document ids from the request (unique, valid, at most $max). Null when there are too many. */
function dms_bulk_ids($raw, int $max): ?array
{
    if (is_string($raw)) $raw = explode(',', $raw);
    if (!is_array($raw)) return [];
    $ids = [];
    foreach ($raw as $id) if (is_string($id) && dms_is_uuid($id)) $ids[$id] = true;
    return count($ids) > $max ? null : array_keys($ids);
}

/**
 * Like dms_doc_for(), but answers null instead of ending the request: for bulk actions that report per file.
 * A refusal is audited exactly as a single refusal would be.
 */
function dms_doc_try(array $u, string $id, int $need): ?array
{
    $d = dms_fetch_doc($id);
    if (!$d) { dms_audit('access_document', 'document', $id, null, 'denied'); return null; }
    $f = dms_fetch_folder($d['folder_id']);
    if (!$f || $f['workspace_id'] !== $d['workspace_id'] || $d['deleted_at'] !== null || dms_folder_in_bin($f)) return null;
    $bits = dms_doc_perms($u, $d, $f);
    if (($bits & $need) !== $need) {
        dms_audit('access_document', 'document', $d['id'], $d['workspace_id'], 'denied');
        dms_denied_watch($u['id']);
        return null;
    }
    $d['perms'] = $bits;
    $d['folder'] = $f;
    return $d;
}

/** Sets one classification on several files. Returns [[id, name|null, ok, message], ...]. */
function dms_bulk_classify(array $u, array $ids, string $cls): array
{
    global $conn;
    $rank = ['public' => 0, 'internal' => 1, 'confidential' => 2, 'restricted' => 3];
    $out = [];
    foreach ($ids as $id) {
        $d = dms_doc_try($u, $id, DMS_P_EDIT_METADATA);
        if (!$d) { $out[] = ['id' => $id, 'name' => null, 'ok' => false, 'error' => 'Not found, or you cannot change its details.']; continue; }
        if ($d['classification'] === $cls) { $out[] = ['id' => $id, 'name' => $d['name'], 'ok' => true, 'unchanged' => true]; continue; }
        if ($rank[$cls] < $rank[$d['classification']] && dms_ws_role($u, $d['workspace_id']) !== 'dept_admin') {
            dms_audit('edit_metadata', 'document', $d['id'], $d['workspace_id'], 'denied', 'bulk: lower classification');
            $out[] = ['id' => $id, 'name' => $d['name'], 'ok' => false, 'error' => 'Only the Dept Admin can lower a classification.'];
            continue;
        }
        $st = $conn->prepare('UPDATE dms_documents SET classification = ? WHERE id = ?');
        $st->bind_param('ss', $cls, $d['id']);
        $st->execute();
        if (in_array($cls, ['confidential', 'restricted'], true) && dms_text_index_available()) {
            $st = $conn->prepare('DELETE FROM dms_doc_text WHERE document_id = ?');   // never keep plain text of a confidential file
            $st->bind_param('s', $d['id']);
            $st->execute();
        }
        dms_audit('edit_metadata', 'document', $d['id'], $d['workspace_id'], 'success', "classification {$d['classification']} → $cls (bulk)");
        $out[] = ['id' => $id, 'name' => $d['name'], 'ok' => true];
    }
    return $out;
}

/** Names inside the ZIP: the file name, made safe, with " (2)" etc. for repeats. */
function dms_zip_name(string $name, array &$used): string
{
    $n = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '_', $name);
    $n = ltrim($n, '.') ?: 'file';
    $base = $n; $ext = '';
    if (($p = strrpos($n, '.')) !== false && $p > 0) { $base = substr($n, 0, $p); $ext = substr($n, $p); }
    $try = $n; $i = 2;
    while (isset($used[mb_strtolower($try)])) { $try = $base . " ($i)" . $ext; $i++; }
    $used[mb_strtolower($try)] = true;
    return $try;
}

/**
 * Streams a ZIP (method "stored": these files are mostly compressed already) of the given current versions.
 * $files: [['name' => zip name, 'version' => version row, 'crc' => int, 'mtime' => unix time], ...] with the CRC from
 * the first pass. Sizes are known, so every header is final before its data (no data descriptors: every unzip
 * tool, including Windows Explorer and macOS Archive Utility, reads it).
 */
function dms_zip_stream(array $files, callable $out): void
{
    $central = '';
    $offset = 0;
    foreach ($files as $f) {
        $name = $f['name'];
        $size = (int) $f['version']['size_bytes'];
        [$dt, $dd] = dms_zip_dos_time($f['mtime']);
        // version 2.0, flag bit 11 = UTF-8 names, method 0 = stored
        $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dt, $dd, $f['crc'], $size, $size, strlen($name), 0) . $name;
        $out($local);
        $written = 0;
        dms_stream_file($f['version'], static function (string $c) use ($out, &$written) { $written += strlen($c); $out($c); });
        if ($written !== $size) throw new RuntimeException('size changed');
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x031E, 20, 0x0800, 0, $dt, $dd, $f['crc'], $size, $size, strlen($name), 0, 0, 0, 0, 0100644 << 16, $offset) . $name;
        $offset += strlen($local) + $size;
    }
    $out($central);
    $out(pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), $offset, 0));
}

/** The exact byte length of the ZIP dms_zip_stream() writes (for Content-Length). */
function dms_zip_length(array $files): int
{
    $n = 22;
    foreach ($files as $f) $n += 30 + 46 + 2 * strlen($f['name']) + (int) $f['version']['size_bytes'];
    return $n;
}

function dms_zip_dos_time(int $t): array
{
    $d = getdate($t);
    if ($d['year'] < 1980) $d = getdate(mktime(0, 0, 0, 1, 1, 1980));
    return [($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2),
            (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday']];
}

/** First pass: decrypts and authenticates the whole version (the stored SHA-256 is checked) and returns its CRC-32. */
function dms_zip_crc(array $version): int
{
    $h = hash_init('crc32b');
    dms_stream_file($version, static function (string $c) use ($h) { hash_update($h, $c); });
    return (int) hexdec(hash_final($h));
}

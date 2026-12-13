<?php
/* DMS health check for monitoring (Nagios, Zabbix, a cron mail): one line per check, worst result as exit code.

     php dms/cli/health.php [--json]

   Checks
     database     the portal's database answers
     keys         a file key can be wrapped and unwrapped with the active key (Vault or local key file): when this
                  fails no file can be opened or stored
     vault        Vault is reachable and unsealed (only when DMS_VAULT_ADDR is set)
     antivirus    a small clean file is scanned as clean (only when av_engine is not 'none')
     disk         space used on the storage disk, against health_disk_pct
     text_queue   files waiting for their searchable text, against health_backlog; workers stopped mid-file
     uploads      abandoned uploads still holding disk space
   Exit code: 0 = all OK, 1 = a warning, 2 = something critical (or the check itself could not run).
   Prints counts and states only: no file names, no user data. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DMS', true);
$_SERVER['HTTP_USER_AGENT'] = 'dms-cli/health';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$results = [];
$add = static function (string $name, int $level, string $detail) use (&$results): void {
    $results[] = ['check' => $name, 'level' => $level, 'state' => ['OK', 'WARN', 'CRIT'][$level], 'detail' => $detail];
};
$json = in_array('--json', $argv, true);

try {
    $ROOT = dirname(__DIR__, 2);
    $DMS_CFG = require $ROOT . '/dms/config.php';
    require_once $ROOT . '/db.php';
    mysqli_set_charset($conn, 'utf8mb4');
    foreach (['util', 'audit', 'keys', 'storage', 'ingest', 'searchtext'] as $lib) require_once $ROOT . "/dms/lib/$lib.php";

    $conn->query('SELECT 1');
    $add('database', 0, 'answers');

    // keys: the same round trip every upload and download makes
    try {
        $dek = random_bytes(32);
        $w = dms_wrap_dek($dek, 'health-check');
        $ok = hash_equals($dek, dms_unwrap_dek_with($w, 'health-check'));
        $add('keys', $ok ? 0 : 2, ($ok ? 'active key ' : 'round trip gave a different key: ') . dms_key_active());
    } catch (Throwable $e) {
        $add('keys', 2, 'cannot wrap or unwrap a file key: ' . mb_substr($e->getMessage(), 0, 160));
    }

    // Vault: sys/health needs no token (200 active, 429 standby, 472/473 DR or perf standby, 501 not set up, 503 sealed)
    $addr = rtrim((string) ($DMS_CFG['vault_addr'] ?? ''), '/');
    if ($addr !== '') {
        $ch = curl_init("$addr/v1/sys/health?standbyok=true");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
                                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
        if (($DMS_CFG['vault_ca_file'] ?? '') !== '') curl_setopt($ch, CURLOPT_CAINFO, $DMS_CFG['vault_ca_file']);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out === false) $add('vault', 2, 'unreachable');
        elseif ($code === 200 || $code === 429) $add('vault', 0, $code === 200 ? 'active, unsealed' : 'standby, unsealed');
        elseif ($code === 503) $add('vault', 2, 'sealed: no file can be opened until it is unsealed');
        else $add('vault', 1, "answered HTTP $code");
    }

    // antivirus: with av_required a file that cannot be scanned can never be opened
    if (($DMS_CFG['av_engine'] ?? 'none') !== 'none') {
        $f = tempnam(sys_get_temp_dir(), 'dms-health-');
        file_put_contents($f, "DMS health check: a clean file.\n");
        try {
            $r = dms_av_scan($f);
            $add('antivirus', $r === 'clean' ? 0 : 2, $r === 'clean' ? $DMS_CFG['av_engine'] . ' scans' : "a clean file came back '$r'" . (!empty($DMS_CFG['av_required']) ? ': new uploads will stay unopenable' : ''));
        } finally {
            @unlink($f);
        }
    }

    // disk of the storage folder
    $dir = (string) $DMS_CFG['storage_dir'];
    $total = @disk_total_space($dir);
    $free = @disk_free_space($dir);
    if (!$total || $free === false) $add('disk', 2, 'storage folder cannot be read');
    else {
        $used = (int) round(100 * ($total - $free) / $total);
        $lim = (int) ($DMS_CFG['health_disk_pct'] ?? 80);
        $add('disk', $used >= min(95, $lim + 10) ? 2 : ($used >= $lim ? 1 : 0), "$used% used, " . round($free / 1073741824, 1) . ' GB free');
    }

    // the text index's queue, and workers that stopped in the middle of a file
    $b = dms_text_backlog();
    $lim = (int) ($DMS_CFG['health_backlog'] ?? 500);
    $stale = dms_ocr_progress_available()
        ? (int) $conn->query('SELECT COUNT(*) FROM dms_ocr_progress WHERE updated_at <= NOW() - INTERVAL ' . DMS_OCR_STALE_SECONDS . ' SECOND')->fetch_row()[0] : 0;
    $add('text_queue', $b['waiting'] >= $lim * 4 ? 2 : ($b['waiting'] >= $lim || $stale ? 1 : 0),
         "{$b['waiting']} waiting, {$b['reading']} being read" . ($stale ? ", $stale left by stopped workers" : '') . ', ' . (int) ($DMS_CFG['text_workers'] ?? 1) . ' worker(s) allowed');

    // abandoned uploads: expired sessions (removed by the next upload or purge.php) and part files with no session
    $expired = (int) $conn->query('SELECT COUNT(*) FROM dms_upload_sessions WHERE expires_at < NOW()')->fetch_row()[0];
    $orphans = 0; $orphanBytes = 0;
    $updir = rtrim($dir, '/') . '/uploads';
    if (is_dir($updir)) {
        $live = array_flip(array_column($conn->query('SELECT id FROM dms_upload_sessions')->fetch_all(), 0));
        foreach (glob("$updir/*.part") ?: [] as $p) {
            if (!isset($live[basename($p, '.part')]) && filemtime($p) < time() - 86400) { $orphans++; $orphanBytes += (int) filesize($p); }
        }
    }
    $add('uploads', $orphans || $expired > 100 ? 1 : 0, "$expired expired, $orphans part files without an upload (" . dms_bytes($orphanBytes) . ')');
} catch (Throwable $e) {
    $add('health', 2, 'the check could not run: ' . mb_substr($e->getMessage(), 0, 160));
}

$worst = max(array_column($results, 'level') ?: [2]);
if ($json) echo json_encode(['state' => ['OK', 'WARN', 'CRIT'][$worst], 'checks' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
else foreach ($results as $r) printf("%-4s %-11s %s\n", $r['state'], $r['check'], $r['detail']);
exit($worst);

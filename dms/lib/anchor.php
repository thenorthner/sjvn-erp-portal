<?php
/* Audit head anchors (docs/dms-design.md 6.16).

   The hash chain shows any row that was edited or removed in the middle, but not rows removed from the END, nor a
   chain rebuilt from scratch by someone holding the key and DB rights. So every run of dms/cli/verify_audit.php
   writes the head it saw OUTSIDE the database, in the anchor file (DMS_AUDIT_ANCHOR_FILE: put it on another
   machine or a write-once share, and ship it to the SIEM), and the next run compares:
     - the row of the last anchor must still exist (nothing cut from the end),
     - with the same hash (nothing rewritten),
     - and the log may only have grown since.
   Anchor lines are JSON, chained by an HMAC keyed from k1 ("sjvn-dms-audit-anchor-v1"), so an edited, removed
   or re-ordered anchor line is seen too. */
if (!defined('DMS')) { http_response_code(404); exit; }

function dms_anchor_file(): string
{
    global $DMS_CFG;
    return (string) ($DMS_CFG['audit_anchor_file'] ?? '');
}

/** An anchor line names its signing key in "k" (6.19); lines from before that have none and are k1. */
function dms_anchor_mac(array $a): string
{
    static $k1 = null;
    $msg = implode('|', [$a['ts'], (int) $a['id'], (int) $a['rows'], $a['head'], $a['prev']]);
    if (!isset($a['k'])) {
        $k1 ??= hash_hmac('sha256', 'sjvn-dms-audit-anchor-v1', dms_kek(), true);
        return hash_hmac('sha256', $msg, $k1);
    }
    require_once __DIR__ . '/keys.php';
    return hash_hmac('sha256', $msg . '|' . $a['k'], dms_sign_key('sjvn-dms-audit-anchor-v2', (string) $a['k']));
}

/** Reads and checks every anchor line. @return array [last anchor or null, problem or null] */
function dms_anchor_read(string $file): array
{
    if (!is_file($file)) return [null, null];
    $prev = str_repeat('0', 64);
    $last = null;
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
        if (trim($line) === '') continue;
        $a = json_decode($line, true);
        if (!is_array($a) || !isset($a['ts'], $a['id'], $a['rows'], $a['head'], $a['prev'], $a['mac']) || $a['prev'] !== $prev) {
            return [$last, 'the anchor file was altered at line ' . ($i + 1)];
        }
        try {
            $mac = dms_anchor_mac($a);
        } catch (RuntimeException $e) {
            return [$last, 'line ' . ($i + 1) . ' of the anchor file was signed by key ' . preg_replace('/[^A-Za-z0-9]/', '', (string) $a['k']) . ', which is not in the key folder'];
        }
        if (!hash_equals($mac, (string) $a['mac'])) return [$last, 'the anchor file was altered at line ' . ($i + 1)];
        if ($last && ((int) $a['id'] < (int) $last['id'] || (int) $a['rows'] < (int) $last['rows'])) {
            return [$last, 'the anchor file goes backwards at line ' . ($i + 1)];
        }
        $prev = $a['mac'];
        $last = $a;
    }
    return [$last, null];
}

/** Compares the audit log now with the last anchor. Null when it only grew; otherwise what is wrong. */
function dms_anchor_compare(array $last, array $verify): ?string
{
    global $conn;
    $id = (int) $last['id'];
    if ($id === 0) return null;
    $st = $conn->prepare('SELECT hash FROM dms_audit_log WHERE id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $hash = $st->get_result()->fetch_row()[0] ?? null;
    if ($hash === null || (int) $verify['last_id'] < $id || (int) $verify['checked'] < (int) $last['rows']) {
        return "the audit log is shorter than at the last anchor ({$last['ts']}: {$last['rows']} rows up to id $id; now {$verify['checked']} rows up to id {$verify['last_id']})";
    }
    if (!hash_equals((string) $last['head'], (string) $hash)) {
        return "row $id no longer has the hash anchored on {$last['ts']}: the log was rewritten";
    }
    return null;
}

function dms_anchor_append(string $file, array $verify, ?array $last): void
{
    require_once __DIR__ . '/keys.php';
    $dir = dirname($file);
    if (!is_dir($dir)) { $old = umask(0077); @mkdir($dir, 0700, true); umask($old); }
    $a = ['ts' => gmdate('Y-m-d\TH:i:s\Z'), 'id' => (int) $verify['last_id'], 'rows' => (int) $verify['checked'],
          'head' => $verify['head'], 'prev' => $last['mac'] ?? str_repeat('0', 64), 'k' => dms_sign_key_id()];
    $a['mac'] = dms_anchor_mac($a);
    $old = umask(0077);
    $ok = file_put_contents($file, json_encode($a, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    umask($old);
    if ($ok === false) throw new RuntimeException("cannot write the anchor file $file");
}

/** Tells every Super Admin (and syslog, at alert level) that the audit log failed a check. */
function dms_anchor_alarm(string $what): void
{
    global $conn;
    if (function_exists('syslog')) { openlog('sjvn-dms', LOG_PID, LOG_AUTH); syslog(LOG_ALERT, "AUDIT LOG CHECK FAILED: $what"); }
    foreach ($conn->query("SELECT id FROM users WHERE role = 'admin'")->fetch_all() as $r) {
        dms_notify((int) $r[0], 'security_alert', mb_substr("The audit log check failed: $what. Preserve the database and investigate.", 0, 500));
    }
}

<?php
/* Two-factor authentication shared by login.php and security.php:
   - the TOTP check with attempt limit, lock and no code replay (moved here unchanged from login.php)
   - one-time backup codes: 10 codes of 10 characters (about 50 bits each), stored only as bcrypt hashes,
     shown once; each works once; a backup code counts toward the same failure limit as an authenticator code */
require_once __DIR__ . '/../dms/portal_audit.php';

/* Second-factor limits: 5 wrong codes lock the account's sign-in for 15 minutes; after every wrong code the password
   must be entered again; a code (time step) that was already used is never accepted again (no replay). */
const LOGIN_OTP_MAX_FAILURES = 5;
const LOGIN_OTP_LOCK_MINUTES = 15;

const TWOFA_BACKUP_COUNT    = 10;
const TWOFA_BACKUP_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no I, O, 0, 1

/** The TOTP time step (30 s) that $otp matches within ±1 step of now, or null. Same algorithm as TOTP::getCode. */
function login_totp_step(string $secret, string $otp, ?int $now = null): ?int
{
    if (!preg_match('/^\d{6}$/', $otp)) return null;
    $map = array_flip(str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
    $buf = 0; $bits = 0; $key = '';
    foreach (str_split(strtoupper($secret)) as $c) {
        if (!isset($map[$c])) continue;
        $buf = (($buf << 5) | $map[$c]) & 0xFFFFFF;
        $bits += 5;
        if ($bits >= 8) { $bits -= 8; $key .= chr(($buf >> $bits) & 0xFF); }
    }
    if ($key === '') return null;
    $base = intdiv($now ?? time(), 30);
    $found = null;
    foreach ([-1, 0, 1] as $w) {   // every window is checked (no early exit)
        $step = $base + $w;
        $h = hash_hmac('sha1', pack('N', 0) . pack('N', $step), $key, true);
        $o = ord($h[19]) & 0x0F;
        $code = (((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3])) % 1000000;
        if (hash_equals(str_pad((string) $code, 6, '0', STR_PAD_LEFT), $otp)) $found = $step;
    }
    return $found;
}

/** Upper case, spaces and dashes removed. */
function twofa_backup_normalize(string $code): string
{
    return strtoupper(preg_replace('/[\s\-]+/', '', $code) ?? '');
}

function twofa_backup_looks_valid(string $code): bool
{
    return (bool) preg_match('/^[' . TWOFA_BACKUP_ALPHABET . ']{10}$/', twofa_backup_normalize($code));
}

/** Replaces the user's backup codes with new ones; returns the plain codes (XXXXX-XXXXX) to show once. */
function twofa_backup_generate($conn, int $uid): array
{
    $codes = [];
    $max = strlen(TWOFA_BACKUP_ALPHABET) - 1;
    for ($i = 0; $i < TWOFA_BACKUP_COUNT; $i++) {
        $c = '';
        for ($j = 0; $j < 10; $j++) $c .= TWOFA_BACKUP_ALPHABET[random_int(0, $max)];
        $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
    }
    $hashes = array_map(static fn($c) => password_hash(twofa_backup_normalize($c), PASSWORD_DEFAULT), $codes);   // slow: before any lock is taken
    for ($try = 1; ; $try++) {
        mysqli_begin_transaction($conn);
        try {
            /* Old codes are looked up first and deleted by id: a DELETE that matches nothing locks the gap where every
               new account's codes go, and people setting up 2FA at the same moment then blocked each other. */
            $st = mysqli_prepare($conn, "SELECT id FROM user_backup_codes WHERE user_id = ?");
            mysqli_stmt_bind_param($st, 'i', $uid);
            mysqli_stmt_execute($st);
            $old = array_column(mysqli_fetch_all(mysqli_stmt_get_result($st)), 0);
            if ($old) mysqli_query($conn, 'DELETE FROM user_backup_codes WHERE id IN (' . implode(',', array_map('intval', $old)) . ')');
            $st = mysqli_prepare($conn, "INSERT INTO user_backup_codes (user_id, code_hash) VALUES (?, ?)");
            foreach ($hashes as $h) {
                mysqli_stmt_bind_param($st, 'is', $uid, $h);
                mysqli_stmt_execute($st);
            }
            mysqli_commit($conn);
            break;
        } catch (Throwable $e) {
            try { mysqli_rollback($conn); } catch (Throwable $x) {}
            if (!($e instanceof mysqli_sql_exception) || $e->getCode() !== 1213 || $try >= 4) throw $e;
            usleep(random_int(20000, 120000));   // a deadlock: the database asks to try again
        }
    }
    portal_audit('2fa_backup_codes_generated', $uid, (string) $uid, 'success', TWOFA_BACKUP_COUNT . ' codes');
    return $codes;
}

function twofa_backup_remaining($conn, int $uid): int
{
    $st = mysqli_prepare($conn, "SELECT COUNT(*) FROM user_backup_codes WHERE user_id = ? AND used_at IS NULL");
    mysqli_stmt_bind_param($st, 'i', $uid);
    mysqli_stmt_execute($st);
    return (int) mysqli_fetch_row(mysqli_stmt_get_result($st))[0];
}

/** Marks one matching unused code as used. Call inside a transaction that holds the user's row lock. */
function twofa_backup_consume($conn, int $uid, string $code): bool
{
    if (!twofa_backup_looks_valid($code)) return false;
    $norm = twofa_backup_normalize($code);
    $st = mysqli_prepare($conn, "SELECT id, code_hash FROM user_backup_codes WHERE user_id = ? AND used_at IS NULL FOR UPDATE");
    mysqli_stmt_bind_param($st, 'i', $uid);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    $hit = 0;
    while ($r = mysqli_fetch_assoc($res)) {
        if ($hit === 0 && password_verify($norm, (string) $r['code_hash'])) $hit = (int) $r['id'];
    }
    if ($hit === 0) return false;
    $st = mysqli_prepare($conn, "UPDATE user_backup_codes SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
    mysqli_stmt_bind_param($st, 'i', $hit);
    mysqli_stmt_execute($st);
    return mysqli_stmt_affected_rows($st) === 1;
}

/**
 * Checks a code for user $uid under a row lock and records the result. Returns
 * ['ok' => bool, 'locked' => bool, 'user' => row|null, 'reason' => string].
 * On success with $newSecret the secret is saved (only if the account still has none).
 * With $backup, $otp is a one-time backup code instead of an authenticator code (same failure count and lock).
 */
function login_check_code($conn, int $uid, string $otp, ?string $newSecret, bool $backup = false): array
{
    $audits = [];
    $out = ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'expired'];
    try {
        mysqli_begin_transaction($conn);
        $st = mysqli_prepare($conn, "SELECT id, email, role, department, totp_secret, otp_failures, otp_last_step,
                                            (otp_locked_until IS NOT NULL AND otp_locked_until > NOW()) AS locked
                                     FROM users WHERE id = ? FOR UPDATE");
        mysqli_stmt_bind_param($st, 'i', $uid);
        mysqli_stmt_execute($st);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
        $hasSecret = $row && (string) $row['totp_secret'] !== '';

        if (!$row) {
            mysqli_rollback($conn);
            return $out;
        }
        if ((int) $row['locked'] === 1) {
            mysqli_rollback($conn);
            portal_audit('login_locked', $uid, (string) $uid, 'denied', $newSecret === null ? 'otp' : 'setup');
            return ['ok' => false, 'locked' => true, 'user' => null, 'reason' => 'locked'];
        }
        if ($newSecret === null && !$hasSecret) {
            mysqli_rollback($conn);
            return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'no_2fa'];
        }
        if ($newSecret !== null && $hasSecret) {   // enrolled meanwhile (another session): never overwrite
            mysqli_rollback($conn);
            return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'enrolled'];
        }

        if ($backup) {
            $used = twofa_backup_consume($conn, $uid, $otp);
            if ($used) {
                $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = 0, otp_locked_until = NULL WHERE id = ?");
                mysqli_stmt_bind_param($st, 'i', $uid);
                mysqli_stmt_execute($st);
                mysqli_commit($conn);
                portal_audit('login_backup_code', $uid, (string) $uid, 'success', twofa_backup_remaining($conn, $uid) . ' backup codes left');
                return ['ok' => true, 'locked' => false, 'user' => $row, 'reason' => 'ok'];
            }
            $step = null; $replay = false;
        } else {
        $secret = $newSecret ?? (string) $row['totp_secret'];
        $step = login_totp_step($secret, $otp);
        $last = $row['otp_last_step'] === null ? null : (int) $row['otp_last_step'];
        $replay = $step !== null && $last !== null && $step <= $last;
        }

        if ($step !== null && !$replay) {
            if ($newSecret !== null) {
                $st = mysqli_prepare($conn, "UPDATE users SET totp_secret = ?, otp_failures = 0, otp_locked_until = NULL,
                                             otp_last_step = ? WHERE id = ? AND (totp_secret IS NULL OR totp_secret = '')");
                mysqli_stmt_bind_param($st, 'sii', $newSecret, $step, $uid);
            } else {
                $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = 0, otp_locked_until = NULL, otp_last_step = ? WHERE id = ?");
                mysqli_stmt_bind_param($st, 'ii', $step, $uid);
            }
            mysqli_stmt_execute($st);
            if (mysqli_stmt_affected_rows($st) !== 1) {
                mysqli_rollback($conn);
                return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'enrolled'];
            }
            mysqli_commit($conn);
            return ['ok' => true, 'locked' => false, 'user' => $row, 'reason' => 'ok'];
        }

        $fails = (int) $row['otp_failures'] + 1;
        $lockNow = $fails >= LOGIN_OTP_MAX_FAILURES;
        if ($lockNow) {
            $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = 0,
                                         otp_locked_until = NOW() + INTERVAL " . LOGIN_OTP_LOCK_MINUTES . " MINUTE WHERE id = ?");
            mysqli_stmt_bind_param($st, 'i', $uid);
        } else {
            $st = mysqli_prepare($conn, "UPDATE users SET otp_failures = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'ii', $fails, $uid);
        }
        mysqli_stmt_execute($st);
        mysqli_commit($conn);

        $what = ($backup ? 'backup code' : ($newSecret === null ? 'otp' : 'setup')) . ($replay ? '; code already used' : '');
        portal_audit($newSecret === null ? 'login_otp_failed' : 'login_setup_failed', $uid, (string) $uid, 'denied', $what);
        if ($lockNow) {
            portal_audit('login_otp_locked', $uid, (string) $uid, 'denied',
                LOGIN_OTP_MAX_FAILURES . ' wrong codes; locked ' . LOGIN_OTP_LOCK_MINUTES . ' min');
        }
        return ['ok' => false, 'locked' => $lockNow, 'user' => null, 'reason' => $lockNow ? 'locked' : 'bad_code'];
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $x) {}
        error_log('[login] ' . $e->getMessage());
        return ['ok' => false, 'locked' => false, 'user' => null, 'reason' => 'error'];
    }
}

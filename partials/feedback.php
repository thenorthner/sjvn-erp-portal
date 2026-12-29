<?php
/* The Feedback form's rules and storage (feedback.php sends, feedback_admin.php answers; table sql/030). */
require_once __DIR__ . '/notices.php';   /* notices_conn(), notices_staff(), notices_fmt() */
require_once __DIR__ . '/mailer.php';    /* portal_send_mail() */

const FEEDBACK_TO = 'cs.sjvn@sjvn.nic.in';
/* the value stays in English (it goes into the email and the admin list); the label follows the page language */
const FEEDBACK_CATEGORIES = ['User manuals', 'Web portals', 'Signing in and two-factor authentication', 'Holiday calendar',
                             'Accessibility', 'Website content or a broken link', 'Suggestion', 'Other'];
const FEEDBACK_PER_HOUR = 10;   // messages from one signed-in person, or from one address when signed out

/** The reference a sender is given, e.g. "FB-00042". */
function feedback_ref(int $id): string { return 'FB-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT); }

/** The posted fields as clean text. Anything that is not text becomes empty, which the rules then refuse. */
function feedback_input(array $post): array
{
    $s = static function (string $k) use ($post): string {
        $v = $post[$k] ?? '';
        return is_string($v) && mb_check_encoding($v, 'UTF-8') ? $v : '';
    };
    $line = static fn(string $v): string => trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $v));
    $page = $s('page');
    return [
        'name'     => $line($s('name')),
        'email'    => trim($s('email')),
        'category' => $s('category'),
        'message'  => trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $s('message')))),
        'page'     => preg_match('~^/[A-Za-z0-9_\-./]{0,199}$~D', $page) ? $page : null,
    ];
}

/** The names of the fields that need attention (name, email, category, message). */
function feedback_errors(array $f): array
{
    $bad = [];
    if ($f['name'] === '' || mb_strlen($f['name']) > 120) $bad[] = 'name';
    if (mb_strlen($f['email']) > 160 || !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $bad[] = 'email';
    if (!in_array($f['category'], FEEDBACK_CATEGORIES, true)) $bad[] = 'category';
    if ($f['message'] === '' || mb_strlen($f['message']) > 3000) $bad[] = 'message';
    return $bad;
}

/** Stores a checked message and emails it to the division. Returns its id, 'limit' or 'failed'. */
function feedback_save(array $f): int|string
{
    $c = notices_conn();
    if (!$c) return 'failed';
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    try {
        $uid = notices_staff($c) ? (int) $_SESSION['user_id'] : null;
        // colleagues behind one office address do not use up each other's messages once they are signed in
        $st = mysqli_prepare($c, 'SELECT COUNT(*) FROM portal_feedback WHERE created_at > NOW() - INTERVAL 1 HOUR AND '
                                 . ($uid !== null ? 'user_id = ?' : 'user_id IS NULL AND ip = ?'));
        $who = $uid !== null ? (string) $uid : $ip;
        // counted and stored under a lock, or messages sent at the same moment would all pass the count
        $lock = 'feedback_' . md5(($uid !== null ? 'u' : 'ip') . $who);
        if ((int) mysqli_fetch_row(mysqli_query($c, "SELECT GET_LOCK('$lock', 10)"))[0] !== 1) return 'limit';
        mysqli_stmt_bind_param($st, 's', $who);
        mysqli_stmt_execute($st);
        if ((int) mysqli_fetch_row(mysqli_stmt_get_result($st))[0] >= FEEDBACK_PER_HOUR) { mysqli_query($c, "SELECT RELEASE_LOCK('$lock')"); return 'limit'; }

        $st = mysqli_prepare($c, 'INSERT INTO portal_feedback (user_id, name, email, category, message, page, ip) VALUES (?,?,?,?,?,?,?)');
        if (!$st) return 'failed';
        mysqli_stmt_bind_param($st, 'issssss', $uid, $f['name'], $f['email'], $f['category'], $f['message'], $f['page'], $ip);
        if (!mysqli_stmt_execute($st)) return 'failed';
        $id = (int) mysqli_insert_id($c);
        mysqli_query($c, "SELECT RELEASE_LOCK('$lock')");   // before the email, which can take seconds
    } catch (Throwable $e) {   // sql/030 not applied yet, or the database is away
        error_log('[feedback] ' . $e->getMessage());
        return 'failed';
    }
    // the message is safe now: an email that does not go out is only logged, and the list still shows the message
    $base = portal_base_url();
    portal_send_mail(FEEDBACK_TO, 'SJVN ERP Portal feedback ' . feedback_ref($id) . ': ' . $f['category'],
        "Reference: " . feedback_ref($id) . "\nName: {$f['name']}\nEmail: {$f['email']}\nCategory: {$f['category']}"
        . ($f['page'] !== null ? "\nPage: {$f['page']}" : '') . "\n\n{$f['message']}\n"
        . ($base !== '' ? "\nAll messages: $base/feedback_admin.php\n" : ''));
    return $id;
}

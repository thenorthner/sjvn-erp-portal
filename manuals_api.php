<?php
/* User manuals: save or unsave a manual, and answer "Was this helpful?" (one answer per user per manual, which the
   user may change; an optional comment says what was missing). Signed-in users only, POST with the session's CSRF
   token, JSON back. The manual must be a real manual file in partials/manuals_data.php. */
require_once __DIR__ . '/partials/session.php';
require_once __DIR__ . '/partials/notices.php';   /* notices_conn(), notices_staff() */
require __DIR__ . '/partials/manuals_data.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function mapi_out(int $code, array $body): void { http_response_code($code); echo json_encode($body); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); mapi_out(405, ['error' => 'Use POST.']); }
$conn = notices_conn();
if (!$conn) mapi_out(503, ['error' => 'The service is not available right now.']);
if (!notices_staff($conn)) mapi_out(401, ['error' => 'Sign in to save manuals and rate them.']);
if (!portal_csrf_ok()) mapi_out(403, ['error' => 'Your session expired. Reload the page and try again.']);

$uid = (int) $_SESSION['user_id'];
$key = is_string($_POST['key'] ?? null) ? $_POST['key'] : '';
if (!isset($pdfs[$key]) || empty($fileOk[$key]) || lib_is_url($pdfs[$key])) mapi_out(404, ['error' => 'No such manual.']);
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

if ($action === 'save') {
    $on = ($_POST['on'] ?? '') === '1';
    $st = $on
        ? mysqli_prepare($conn, 'INSERT IGNORE INTO manual_favourites (user_id, manual_key) VALUES (?, ?)')
        : mysqli_prepare($conn, 'DELETE FROM manual_favourites WHERE user_id = ? AND manual_key = ?');
    mysqli_stmt_bind_param($st, 'is', $uid, $key);
    mysqli_stmt_execute($st);
    mapi_out(200, ['ok' => true, 'saved' => $on]);
}

if ($action === 'feedback') {
    $helpful = $_POST['helpful'] ?? '';
    if ($helpful !== '1' && $helpful !== '0') mapi_out(422, ['error' => 'Choose yes or no.']);
    $comment = is_string($_POST['comment'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $_POST['comment'])) : '';
    if ($comment !== '' && !mb_check_encoding($comment, 'UTF-8')) mapi_out(422, ['error' => 'The comment has characters that cannot be read.']);
    if (mb_strlen($comment) > 500) mapi_out(422, ['error' => 'Keep the comment under 500 characters.']);
    $h = (int) $helpful;
    /* a comment is kept only with the answer it was written for: changing the answer clears an old comment */
    $c = $comment === '' ? null : $comment;
    if (array_key_exists('comment', $_POST)) {
        $st = mysqli_prepare($conn, 'INSERT INTO manual_feedback (manual_key, user_id, helpful, comment) VALUES (?, ?, ?, ?)
                                     ON DUPLICATE KEY UPDATE helpful = VALUES(helpful), comment = VALUES(comment)');
        mysqli_stmt_bind_param($st, 'siis', $key, $uid, $h, $c);
    } else {
        $st = mysqli_prepare($conn, 'INSERT INTO manual_feedback (manual_key, user_id, helpful) VALUES (?, ?, ?)
                                     ON DUPLICATE KEY UPDATE comment = IF(helpful = VALUES(helpful), comment, NULL), helpful = VALUES(helpful)');
        mysqli_stmt_bind_param($st, 'sii', $key, $uid, $h);
    }
    mysqli_stmt_execute($st);
    mapi_out(200, ['ok' => true, 'helpful' => $h === 1]);
}

mapi_out(400, ['error' => 'Unknown action.']);

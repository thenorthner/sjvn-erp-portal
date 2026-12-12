<?php
/* Search inside the user manuals, for the manual library's live search (pdf.php). GET ?q=, JSON back:
     { "q": "...", "results": [ { "key": "f1", "pages": [ { "page": 4, "snippet": "…", "toc": false } ], "more": 2 } ] }
   The manuals are open to every visitor, so this needs no sign-in; it reads only the manuals' own text, never DMS
   documents. The library entry details (name, module, file) are already in the page, so only keys travel. */
require_once __DIR__ . '/config/database.php';
require __DIR__ . '/partials/manuals_data.php';
require __DIR__ . '/partials/manuals_search.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

function msearch_out(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); msearch_out(405, ['error' => 'Use GET.']); }
$q = is_string($_GET['q'] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $_GET['q'])), 0, 100) : '';
if (mb_strlen($q) < 2) msearch_out(200, ['q' => $q, 'results' => []]);

try {
    $c = portal_db_connect();
    $c->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('[manuals search] ' . $e->getMessage());
    msearch_out(503, ['error' => 'Search inside manuals is not available right now.']);
}

$found = manuals_text_search($c, $q, $libAll, $fileOk, 20);
/* the same answer for everyone until the index changes: let the browser keep it for a few minutes */
header('Cache-Control: private, max-age=300');
msearch_out(200, ['q' => $q, 'results' => array_map(static fn($r) => ['key' => $r['doc']['key'], 'pages' => $r['pages'], 'more' => $r['more']], $found)]);

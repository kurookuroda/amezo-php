<?php
declare(strict_types=1);
//
// api.php - 読み取り専用 JSON API (Python 版 api.py)
//
//   GET /api.cgi?boards
//   GET /api.cgi?board=main[&limit=50][&archived=1]
//   GET /api.cgi?board=main&thread=261220204922[&since=50]
//
// 保存形式は変えない。非表示スレッド・秘密鍵・keys.txt・delpass.txt は出さない。
// 鍵つきスレッドは題名とレス数だけ出し、本文は出さない (403)。
//
require __DIR__ . '/lib.php';

function api_json(int $status, array $payload, ?string $etag = null): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    if ($etag !== null) header('ETag: "' . $etag . '"');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_fail(int $status, string $message): never
{
    api_json($status, ['ok' => false, 'error' => $message]);
}

function api_respond(array $payload): never
{
    $etag = substr(hash('sha256', (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 32);
    $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), '"');
    if ($inm === $etag) {
        http_response_code(304);
        header('ETag: "' . $etag . '"');
        header('Cache-Control: no-cache');
        exit;
    }
    api_json(200, $payload, $etag);
}

if (!API_ENABLED) api_fail(404, 'API は無効です');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') api_fail(405, '読み取り専用です');

if (isset($_GET['boards'])) {
    $boards = boards_list();
    foreach ($boards as &$b) {
        [$files] = list_threads($b['folder'], false);
        $b['threads'] = count($files);
    }
    unset($b);
    api_respond(['ok' => true, 'boards' => $boards]);
}

$board = $_GET['board'] ?? '';
if (!is_string($board) || $board === '' || str_contains($board, '/') || str_contains($board, '..') || !is_board($board)) {
    api_fail(400, '板名が不正です');
}

if (!isset($_GET['thread'])) {
    $limit = 50;
    if (isset($_GET['limit'])) {
        if (!is_string($_GET['limit']) || !preg_match('/^-?\d+$/', $_GET['limit'])) api_fail(400, 'limit が不正です');
        $limit = (int)$_GET['limit'];
    }
    $archived = ($_GET['archived'] ?? '') === '1' || ($_GET['archived'] ?? '') === 'true';
    api_respond(['ok' => true, 'board' => $board, 'threads' => api_thread_list($board, $limit, $archived)]);
}

$since = 0;
if (isset($_GET['since'])) {
    if (!is_string($_GET['since']) || !preg_match('/^\d+$/', $_GET['since'])) api_fail(400, 'since が不正です');
    $since = (int)$_GET['since'];
}
$thread = $_GET['thread'];
[$summary, $posts, $state] = api_thread_posts($board, is_string($thread) ? $thread : '', $since);
if ($state === 'missing') api_fail(404, 'スレッドがありません');
if ($state === 'locked') {
    api_json(403, ['ok' => false, 'error' => '鍵つきスレッドの本文は API では出しません', 'thread' => $summary]);
}
api_respond(['ok' => true, 'thread' => $summary, 'posts' => $posts]);

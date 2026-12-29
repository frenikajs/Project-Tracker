<?php
/**
 * POST /api/threads-sync.php  { section }
 *
 * Forwards a bundle's `threads_posts` section (the skills' `Threads Posts.json`)
 * to the Content Generator's token endpoint `api.php?action=importthreads`. The
 * posts are SCHEDULED there at their times, chains included (since 2026-12-29); one
 * that can't be (no Threads account connected, no valid time) waits as a draft.
 * Same host and token as api/content-sync.php; the URL is $content_api_url with
 * its action swapped, or $content_threads_api_url if config/db.php sets one.
 *
 * Best-effort, like post-drafts-sync: answers {synced:true, imported, scheduled, skipped,
 * warnings} or {synced:false, reason}.
 */
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/outbound.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

function threadsPostsUrl(): string {
    global $content_threads_api_url, $content_api_url;
    if (!empty($content_threads_api_url)) return (string)$content_threads_api_url;
    $base = (string)$content_api_url;
    if (preg_match('/([?&])action=[^&]*/', $base)) {
        return preg_replace('/([?&])action=[^&]*/', '$1action=importthreads', $base, 1);
    }
    return $base . (strpos($base, '?') === false ? '?' : '&') . 'action=importthreads';
}

global $content_api_url, $content_api_token;

$body    = json_decode(file_get_contents('php://input'), true) ?? [];
$section = is_array($body['section'] ?? null) ? $body['section'] : $body;
$items   = $section['posts'] ?? $section['items'] ?? null;
if (!is_array($items) || !$items) {
    echo json_encode(['synced' => false, 'reason' => 'no Threads posts']);
    exit;
}

if (!$content_api_token || $content_api_token === 'CHANGE_ME_API_TOKEN' || empty($content_api_url)) {
    echo json_encode(['synced' => false, 'reason' => 'content API not configured']);
    exit;
}

$envelope = [
    'import_type' => 'threads_posts',
    'version'     => (string)($section['version'] ?? '1.0'),
    'platform'    => 'threads',
    'posts'       => array_values($items),
];
foreach (['brand', 'numbering', 'product'] as $key) {
    if (!empty($section[$key])) $envelope[$key] = (string)$section[$key];
}
$url = threadsPostsUrl();
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($envelope),
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . $content_api_token],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
]);
[$text, $err, $status] = outboundExec($ch, $url, OUTBOUND_BACKGROUND);

if ($text === false || $text === null) {
    echo json_encode(['synced' => false, 'reason' => 'content API unreachable: ' . ($err ?: 'skipped while the host cools down')]);
    exit;
}
$data = json_decode((string)$text, true);
if ($status === 200 && is_array($data) && !empty($data['ok'])) {
    echo json_encode(['synced' => true, 'imported' => (int)($data['imported'] ?? 0),
                      'scheduled' => (int)($data['scheduled'] ?? 0),
                      'skipped' => (int)($data['skipped'] ?? 0), 'warnings' => $data['warnings'] ?? []]);
    exit;
}
$reason = is_array($data) && !empty($data['error']) ? $data['error']
        : ($status === 404 || stripos((string)$text, 'Unknown') !== false
            ? "the Content Generator has no importthreads action yet (HTTP $status) — upload its new api.php"
            : "HTTP $status");
echo json_encode(['synced' => false, 'reason' => $reason]);

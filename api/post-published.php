<?php
// ============================================================================
// POST /api/post-published.php  { posts: [{platform, ref, product, planned, text}] }
//
// The Content Generator's cron (publish_due.php) says which posts went out, and
// the Priorities task about each one is checked off (lib/needs-you.php).
// Answers { ok, completed: [task titles] }. Any failure is an error status: the
// Content app keeps its notes and sends them again on its next run.
//
// A server calls this, so it takes a token, never a session: the
// 'content_generator' entry of REGISTRY_FEED_TOKENS, the one that app already
// uses for api/registry-feed.php. No other app's token is accepted.
// ============================================================================

require_once __DIR__ . '/../config/errors.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function postedReply(int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') postedReply(405, ['ok' => false, 'error' => 'POST required']);

$integrations = __DIR__ . '/../config/integrations.php';
if (file_exists($integrations)) require_once $integrations;
$token = defined('REGISTRY_FEED_TOKENS') && is_array(REGISTRY_FEED_TOKENS) ? (REGISTRY_FEED_TOKENS['content_generator'] ?? '') : '';
if (!is_string($token) || strlen($token) < 16 || stripos($token, 'CHANGE') === 0) {
    postedReply(503, ['ok' => false, 'error' => 'No content_generator token in config/integrations.php']);
}
if (!hash_equals($token, (string)($_SERVER['HTTP_X_API_TOKEN'] ?? ''))) {
    postedReply(401, ['ok' => false, 'error' => 'Invalid or missing X-Api-Token']);
}

$posts = json_decode((string)file_get_contents('php://input'), true)['posts'] ?? null;
if (!is_array($posts)) postedReply(422, ['ok' => false, 'error' => 'A "posts" array is required']);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/needs-you.php';

try {
    $completed = [];
    foreach (array_slice($posts, 0, 50) as $post) {
        if (is_array($post)) array_push($completed, ...completePostedTasks($pdo, $post));
    }
    try { array_push($completed, ...completePublishedBlogs($pdo)); }
    catch (Throwable $e) { error_log('post-published blogs: ' . $e->getMessage()); }   // the posts are done; don't resend them
    postedReply(200, ['ok' => true, 'completed' => $completed]);
} catch (Throwable $e) {
    error_log('post-published: ' . $e->getMessage());
    postedReply(500, ['ok' => false, 'error' => 'The tasks could not be updated']);
}

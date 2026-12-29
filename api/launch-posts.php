<?php
// ============================================================
// Launch posts: Coming Soon / Available Now / Last Call on Instagram
// (sql/080, lib/launch-posts.php, docs/Launch_Posts_Plan.md).
//
// GET  ?projectId=   → { available, posts: [...] } for the form's card.
// PUT  ?projectId=   → body { posts: [...] } from the bundle import. Stores the
//                      captions; schedules nothing.
// POST { projectId, type }        → "Images are ready", one post per request
//                      (each downloads a full-size image from Dropbox).
// POST { projectId, move: true }  → after a save: posts already scheduled
//                      follow the project's dates.
// ============================================================
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/launch-posts.php';

header('Content-Type: application/json');

function launchPostsReply(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$method    = $_SERVER['REQUEST_METHOD'];
$body      = $method === 'GET' ? [] : (json_decode((string) file_get_contents('php://input'), true) ?: []);
$projectId = (int) ($_GET['projectId'] ?? $body['projectId'] ?? 0);
if (!in_array($method, ['GET', 'PUT', 'POST'], true)) launchPostsReply(['error' => 'Method not allowed'], 405);
if ($projectId <= 0) launchPostsReply(['error' => 'projectId is required'], 400);

try {
    if (!launchPostsEnabled($pdo)) {
        $why = 'The ProjectLaunchPosts table is missing - run sql/080_launch_posts.sql (Diagnostics > Database).';
        if ($method === 'GET') launchPostsReply(['available' => false, 'reason' => $why, 'posts' => []]);
        if (!empty($body['move'])) launchPostsReply(['ok' => true, 'moved' => [], 'warnings' => []]);
        launchPostsReply(['error' => $why], 409);
    }
    if ($method === 'GET') launchPostsReply(['available' => true, 'posts' => launchPostsForCard($pdo, $projectId)]);

    $exists = $pdo->prepare('SELECT 1 FROM Projects WHERE projectID = ?');
    $exists->execute([$projectId]);
    if (!$exists->fetchColumn()) launchPostsReply(['error' => 'Project not found'], 404);

    if ($method === 'PUT') {
        if (!is_array($body['posts'] ?? null) || !$body['posts']) launchPostsReply(['error' => 'posts must be a non-empty list'], 400);
        launchPostsReply(['ok' => true] + launchPostsImport($pdo, $projectId, $body['posts']));
    }

    if (!empty($body['move'])) launchPostsReply(launchPostsMove($pdo, $projectId));
    $key = launchPostKey($body['type'] ?? '');
    if ($key === '') launchPostsReply(['error' => 'type must be coming_soon, available_now or last_call'], 400);
    @set_time_limit(240);
    launchPostsReply(launchPostSend($pdo, $projectId, $key));
} catch (Throwable $e) {
    error_log('api/launch-posts.php: ' . $e->getMessage());
    launchPostsReply(['error' => 'The launch posts could not be read or saved.', 'detail' => errorDetail($e)], 500);
}

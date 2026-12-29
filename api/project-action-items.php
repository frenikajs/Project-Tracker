<?php
// ── /api/project-action-items.php?projectId=12 ────────────────────────────────
// A project's Needs You list (js/needs-you.js on the project's summary and form):
// its open tasks in the SEPARATE Priorities DB, filed under category = project name
// (marketing imports write them that way, api/marketing-sync.php), plus the campaign
// tasks it shares (lib/campaigns.php). Rules in lib/needs-you.php.
//
// GET               → { today, tasks }
// PUT  &itemId=345  { completed: bool } → check one off in Priorities. A shared
//                     campaign task is one task, so that completes it for every product.
//
// Best-effort: when Priorities is unreachable this answers 500 with a sentence the
// list shows; it never blocks the project.
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/needs-you.php';

header('Content-Type: application/json');

function answer(int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$projectId = (int)($_GET['projectId'] ?? 0);
if ($projectId < 1) answer(400, ['error' => 'projectId is required']);

try {
    $s = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
    $s->execute([$projectId]);
    $name = (string)$s->fetchColumn();
    if ($name === '') answer(404, ['error' => 'Unknown project']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        try { completePublishedBlogs($pdo); } catch (Throwable $e) { error_log('needs-you blogs: ' . $e->getMessage()); }
        answer(200, ['today' => date('Y-m-d'), 'tasks' => needsYouTasks($pdo, $projectId, $name)]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
        $itemId = (int)($_GET['itemId'] ?? 0);
        $done = !empty((json_decode((string)file_get_contents('php://input'), true) ?? [])['completed']);
        if (!needsYouComplete($pdo, $projectId, $name, $itemId, $done)) answer(404, ['error' => 'That task is not on this project.']);
        answer(200, ['projectID' => $projectId, 'itemID' => $itemId, 'completed' => $done]);
    }
    answer(405, ['error' => 'Method not allowed']);
} catch (Throwable $e) {
    error_log('project-action-items: ' . $e->getMessage());
    answer(500, ['error' => linkedDbConfigured('priorities')
        ? 'The Priorities tasks could not be reached. Try again in a minute.'
        : 'config/db.php on the server has no Priorities database settings (the $priorities_db_* lines).']);
}

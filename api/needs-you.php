<?php
// GET  /api/needs-you.php          every open hand task (lib/needs-you.php) + today's date
// PUT  /api/needs-you.php?id=123   { completed: bool }  check one off in Priorities
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/needs-you.php';

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        try { completePublishedBlogs($pdo); } catch (Throwable $e) { error_log('needs-you blogs: ' . $e->getMessage()); }
        $tasks = needsYouTasks();
        // Open the task's project from the list.
        $ids = $pdo->query('SELECT projectName, projectID FROM Projects')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($tasks as &$t) $t['projectID'] = isset($ids[$t['category'] ?? '']) ? (int)$ids[$t['category']] : null;
        unset($t);
        echo json_encode(['today' => date('Y-m-d'), 'tasks' => $tasks], JSON_INVALID_UTF8_SUBSTITUTE);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'PUT') {
        $done = !empty((json_decode((string)file_get_contents('php://input'), true) ?? [])['completed']);
        echo json_encode(['changed' => needsYouComplete((int)($_GET['id'] ?? 0), $done)]);
    } else {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => linkedDbConfigured('priorities')
        ? 'The Priorities tasks could not be reached. Try again in a minute.'
        : 'config/db.php on the server has no Priorities database settings (the $priorities_db_* lines).']);
}

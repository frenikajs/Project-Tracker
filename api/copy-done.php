<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';

header('Content-Type: application/json');

// ── /api/copy-done ───────────────────────────────────────────────────────────
// Which items on the project form's copy cards (Patreon Posts, Emails,
// Pinterest, Blog Posts) have been marked done. sql/066, ProjectCopyDone.
//
// GET  ?projectId=                       → { available, done: {patreon:[keys], email:[], pin:[], blog:[]} }
// POST {projectId, kind, key, done}      → mark one done, or bring it back.
//
// A database without sql/066 answers available:false on GET (the cards then
// show no Done button) and refuses a POST by name.

const COPY_DONE_KINDS = ['patreon', 'email', 'pin', 'blog'];

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
    if ($projectId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'projectId is required']);
        exit;
    }
    $done = array_fill_keys(COPY_DONE_KINDS, []);
    try {
        if (!schemaHasTable($pdo, 'ProjectCopyDone')) {
            echo json_encode(['available' => false, 'reason' => 'Run sql/066_project_copy_done.sql (Diagnostics > Database) to enable Done.', 'done' => $done]);
            exit;
        }
        $stmt = $pdo->prepare('SELECT kind, itemKey FROM ProjectCopyDone WHERE projectID = ?');
        $stmt->execute([$projectId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($done[$r['kind']])) $done[$r['kind']][] = (string) $r['itemKey'];
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to read done marks', 'detail' => errorDetail($e)]);
        exit;
    }
    echo json_encode(['available' => true, 'done' => $done]);
    exit;
}

if ($method === 'POST') {
    $body      = json_decode(file_get_contents('php://input'), true) ?? [];
    $projectId = (int) ($body['projectId'] ?? 0);
    $kind      = (string) ($body['kind'] ?? '');
    $key       = trim((string) ($body['key'] ?? ''));
    $done      = !empty($body['done']);
    if ($projectId <= 0 || !in_array($kind, COPY_DONE_KINDS, true) || $key === '' || strlen($key) > 64) {
        http_response_code(400);
        echo json_encode(['error' => 'projectId, kind (patreon, email, pin or blog) and key are required']);
        exit;
    }
    try {
        if (!schemaHasTable($pdo, 'ProjectCopyDone')) {
            http_response_code(409);
            echo json_encode(['error' => 'Run sql/066_project_copy_done.sql (Diagnostics > Database) before marking items done.']);
            exit;
        }
        if ($done) {
            $pdo->prepare('INSERT IGNORE INTO ProjectCopyDone (projectID, kind, itemKey) VALUES (?, ?, ?)')
                ->execute([$projectId, $kind, $key]);
        } else {
            $pdo->prepare('DELETE FROM ProjectCopyDone WHERE projectID = ? AND kind = ? AND itemKey = ?')
                ->execute([$projectId, $kind, $key]);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update the done mark', 'detail' => errorDetail($e)]);
        exit;
    }
    echo json_encode(['ok' => true, 'done' => $done]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

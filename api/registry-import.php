<?php
/**
 * POST /api/registry-import.php  { projectId, item }
 *
 * The registry half of a Project Data import (lib/registry-import.php): the
 * channel, other release platforms, and warnings for names the registry does
 * not know. Called by importOne() in js/main.js after the project and its
 * details are saved. Never fails the import: a missing registry answers
 * {ok:true, registry:false}, a database error answers ok:false with a reason.
 */
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/registry-import.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];
$projectId = (int)($body['projectId'] ?? 0);
$item = is_array($body['item'] ?? null) ? $body['item'] : null;
if ($projectId <= 0 || $item === null) {
    http_response_code(422);
    echo json_encode(['error' => 'projectId and item are required']);
    exit;
}

try {
    echo json_encode(['ok' => true] + registryImportProject($pdo, $projectId, $item));
} catch (PDOException $e) {
    error_log('registry-import: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'reason' => 'The channel and platforms could not be saved.', 'detail' => errorDetail($e)]);
}

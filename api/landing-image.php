<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/landing-image.php';

header('Content-Type: application/json');

// ── POST /api/landing-image.php — the landing page shows the project's image ─
//
//   Body: { "projectId": 12 }
//   200:  { "ok": true,  "image": "updated" | "same" | "removed" | "none" }
//         { "ok": false, "image": "none", "error": "…" }
//
// Called by js/project-form.js after an image upload or removal and after every
// Save. Best-effort: a landing-page problem is a 200 with ok:false, shown as a
// toast. The work and the reasons are in lib/landing-image.php.

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
$body      = json_decode((string) file_get_contents('php://input'), true) ?: [];
$projectId = (int) ($body['projectId'] ?? 0);
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT landingPage FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load the project']);
    exit;
}
if (!$project) {
    http_response_code(404);
    echo json_encode(['error' => 'Project not found']);
    exit;
}

echo json_encode(landingImageSync($projectId, (string) ($project['landingPage'] ?? '')));

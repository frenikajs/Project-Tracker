<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/puzzle-vault.php';   // mysteryStore(), MYSTERY_STORE_NEED
require_once __DIR__ . '/../lib/schema.php';   // schemaHasColumn()

header('Content-Type: application/json');

// ── /api/mystery-shelf.php — list a non-mystery type on /mystery ─────────────
//
//   POST {projectId: 12, on: true|false}
//
// The four mystery types need none of this: every Save lists them
// (api/site-sync.php, 2026-12-28). This is the + for a Simply Creative Games
// project of ANOTHER type (SHELF_PRODUCT_LINES in config/registry.php), which a
// Save must not list until someone chooses to.
// It only flips Details.mysteryShelf (sql/038); the client then calls
// api/site-sync.php, which is what actually publishes the flag to frenikadevon,
// exactly as a Save would. NOT best-effort: the button was clicked and is being
// waited on, so turning it ON refuses BY NAME anything the shelf card needs and
// the project lacks, rather than setting a flag that publishes nothing.

function shelfOut(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') shelfOut(['error' => 'Method not allowed'], 405);
$body      = json_decode(file_get_contents('php://input'), true) ?: [];
$projectId = (int) ($body['projectId'] ?? 0);
$on        = !empty($body['on']);
if ($projectId <= 0) shelfOut(['error' => 'projectId is required'], 400);

try {
    if (!schemaHasColumn($pdo, 'Details', 'mysteryShelf')) {
        shelfOut(['error' => 'The Details table is missing mysteryShelf - run sql/038_free_and_mystery_shelf.sql'], 500);
    }

    $stmt = $pdo->prepare(
        'SELECT d.*, p.projectID, p.slug, d.projectID AS detailsID
           FROM Projects p
           LEFT JOIN Details d ON d.projectID = p.projectID
          WHERE p.projectID = ?'
    );
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();
    if (!$project) shelfOut(['error' => 'Project not found'], 404);
    if ($project['detailsID'] === null) shelfOut(['error' => 'Save the project first'], 409);

    if ($on) {
        // The same three things api/site-sync.php needs before it publishes.
        $needs = [];
        if (!preg_match('/^[a-z0-9-]+$/', strtolower(trim((string) $project['slug'])))) $needs[] = 'a slug';
        if (($project['freeOn'] ?? '') === '' && mysteryStore($project) === '') $needs[] = MYSTERY_STORE_NEED;
        if (trim((string) $project['blurb']) === '') $needs[] = 'the Blurb';
        if ($needs) shelfOut(['error' => 'Add ' . implode(', ', $needs) . ' and save first.', 'needs' => $needs], 422);
    }

    $pdo->prepare('UPDATE Details SET mysteryShelf = ? WHERE projectID = ?')
        ->execute([$on ? 1 : 0, $projectId]);
} catch (PDOException $e) {
    error_log('mystery-shelf: ' . $e->getMessage());
    shelfOut(['error' => 'Failed to update the mystery shelf'], 500);
}

shelfOut(['ok' => true, 'mysteryShelf' => $on]);

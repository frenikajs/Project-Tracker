<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/utm.php';   // fetchUtmLinks() / generateUtmLinks()

header('Content-Type: application/json');

/**
 * Turn a PDO failure into something the person who clicked the button can act
 * on. Deploys here are manual uploads plus hand-run SQL, so "the migration was
 * never run" is a real and easily-confused failure mode: without this it looks
 * identical to a broken query, and the actual reason only reaches the server
 * error log (see config/errors.php).
 */
function utmDbError(PDOException $e, string $fallback): string
{
    // 42S02 = base table or view not found.
    if (($e->getCode() === '42S02') || stripos($e->getMessage(), 'ProjectUtmLinks') !== false) {
        return 'The ProjectUtmLinks table is missing from the database. '
             . 'Run sql/015_landing_utm.sql against this database, then try again.';
    }
    return $fallback;
}

// ── /api/utm-links.php?projectId= ────────────────────────────────────────────
// The per-channel campaign links pointing at a project's landing page — the
// playbook's T-16 task, generated instead of hand-assembled.
//
//   GET   list the project's links (empty array when none yet)
//   POST  generate/refresh them from the project's current landingPage + slug
//
// Generation is an upsert keyed on (projectID, channel), so re-running after
// the landing page changes rewrites the URLs in place rather than duplicating
// them, and picks up any channel newly added to config/utm.php.

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : null;

if (!$projectId) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

// ── GET — list ───────────────────────────────────────────────────────────────
if ($method === 'GET') {
    try {
        echo json_encode(['links' => fetchUtmLinks($pdo, $projectId)]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'error'  => utmDbError($e, 'Failed to retrieve UTM links'),
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

// ── POST — generate / refresh ────────────────────────────────────────────────
if ($method === 'POST') {
    try {
        $stmt = $pdo->prepare('SELECT projectID, slug, landingPage FROM Projects WHERE projectID = ?');
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }

        $landingPage = trim((string) ($project['landingPage'] ?? ''));
        if ($landingPage === '') {
            http_response_code(400);
            echo json_encode(['error' => 'This project has no landing page yet. Create one first — the links point at it.']);
            exit;
        }

        $written = generateUtmLinks($pdo, $projectId, $landingPage, $project['slug'] ?? null);

        echo json_encode(['generated' => $written, 'links' => fetchUtmLinks($pdo, $projectId)]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'error'  => utmDbError($e, 'Failed to generate UTM links'),
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

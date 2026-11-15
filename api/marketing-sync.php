<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/priorities-sync.php';

header('Content-Type: application/json');

// ── POST /api/marketing-sync ──────────────────────────────────────────────────
// Insert the "marketing" section of a project-bundle import into the SEPARATE
// Priorities DB (the Daily Issue Prioritizer app). Each item mirrors that app's
// own "schedule" import format (title, due_date, description, category, priority,
// goal, brand) and is mapped onto its Priorities table exactly as the Priorities
// app's import_helpers.php does: brand → project, category resolved/created in
// Categories, priority High → 1 else 2, appended after the last active item —
// plus duration / mode / effort / impact, addedBy, and the product's brand
// (lib/priorities-sync.php).
//
// Best-effort: a failure here does NOT roll back the tracker project — the client
// reports it as a warning.
//
// With `projectId` in the body (the form's Import Tasks button, for a project that
// has no Project Data file) every item's `category` is FORCED to that project's
// name. That is the whole link: api/project-action-items.php finds a project's
// tasks by category = project name, so a Marketing Timeline.json whose category
// was spelled even slightly differently would import tasks nobody could see here.
//
// Re-importing is safe either way: an item whose title, category and due date
// already exist in Priorities is skipped rather than added a second time, so
// pressing the button twice (or re-running a bundle) doesn't double the plan.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body  = json_decode(file_get_contents('php://input'), true) ?? [];
$items = $body['items'] ?? null;

if (!is_array($items) || count($items) === 0) {
    echo json_encode(['synced' => false, 'reason' => 'no marketing items']);
    exit;
}

// Linked to a project: its name becomes every item's category (see above).
$forcedCategory = null;
if (isset($body['projectId'])) {
    // The tracker's own $pdo — it is reassigned to the Priorities DB below.
    try {
        $stmt = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
        $stmt->execute([(int) $body['projectId']]);
        $forcedCategory = trim((string) $stmt->fetchColumn());
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to look up the project', 'detail' => errorDetail($e)]);
        exit;
    }
    if ($forcedCategory === '') {
        http_response_code(404);
        echo json_encode(['error' => 'Unknown project']);
        exit;
    }
}

// The write itself (category resolution, duplicate skip, duration / mode /
// effort / impact, addedBy, and the brand of the product's channel as
// `project`) lives in lib/priorities-sync.php, shared with the events and
// giveaway plans. Warnings come back for the caller to show.
try {
    $result = prioritiesImportItems($pdo, $items, isset($body['projectId']) ? (int) $body['projectId'] : null, $forcedCategory);
    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to sync marketing tasks', 'detail' => errorDetail($e)]);
}

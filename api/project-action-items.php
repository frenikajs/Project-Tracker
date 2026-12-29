<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/linked-db.php';
require_once __DIR__ . '/../lib/campaigns.php';

header('Content-Type: application/json');

// ── /api/project-action-items ─────────────────────────────────────────────────
// "Action items" for a project, sourced from the SEPARATE Priorities DB (the Daily
// Issue Prioritizer app) — distinct from the main-DB To-Dos checklist. A project's
// action items are the Priorities rows whose Category matches the project's name
// (marketing imports write category = project name — see api/marketing-sync.php and
// the skill's Marketing Timeline.json).
//
// Campaign tasks (sql/071, lib/campaigns.php) are filed under the CAMPAIGN's
// name, not the project's, so they are added from CampaignTaskProducts: every
// open shared task this project is on, with `campaign` = the campaign's name.
// Ticking one completes it for every product it covers (it is one task).
//
// GET  → the project's INCOMPLETE items (priorityID + title, + campaign).
// PUT  → mark one item complete/incomplete in the Priorities DB.
//
// Best-effort: if the Priorities DB is unreachable the endpoint 500s and the form
// simply hides the panel — it never blocks editing the project.

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int)$_GET['projectId'] : null;

if ($projectId === null) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

/** Resolve the project's name (used to match the Priorities Category). */
function actionItemProjectName(PDO $pdo, int $projectId): ?string {
    $stmt = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $name = $stmt->fetchColumn();
    return $name === false ? null : (string)$name;
}

// GET — incomplete action items for this project, matched by category = project name
if ($method === 'GET') {
    try {
        $projectName = actionItemProjectName($pdo, $projectId);
        if ($projectName === null || $projectName === '') {
            echo json_encode([]);
            exit;
        }

        $stmt = linkedDb('priorities')->prepare("
            SELECT p.priorityID AS itemID, p.item AS title
            FROM Priorities p
            JOIN Categories c ON c.categoryID = p.categoryID
            WHERE c.category = ? AND p.isCompleted = FALSE
            ORDER BY p.itemOrder ASC, p.priorityID ASC
        ");
        $stmt->execute([$projectName]);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['itemID'] = (int)$r['itemID'];
            $r['campaign'] = null;
        }
        unset($r);

        // Shared campaign tasks this project is on (best-effort: a failure here
        // still shows the project's own tasks).
        try {
            $campaign = [];
            foreach (campaignTasksForProject($pdo, $projectId) as $t) $campaign[(int)$t['priorityID']] = $t['campaignName'];
            $have = array_column($rows, 'itemID');
            $ids = array_values(array_diff(array_keys($campaign), $have));
            if ($ids) {
                $q = linkedDb('priorities')->prepare('SELECT priorityID AS itemID, item AS title, dueDate FROM Priorities
                                                       WHERE isCompleted = FALSE AND priorityID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                                                       ORDER BY dueDate, priorityID');
                $q->execute($ids);
                foreach ($q->fetchAll() as $r) {
                    $rows[] = ['itemID' => (int)$r['itemID'], 'title' => $r['title'], 'campaign' => $campaign[(int)$r['itemID']]];
                }
            }
        } catch (Throwable $e) {
            error_log('project-action-items campaign tasks: ' . $e->getMessage());
        }

        echo json_encode($rows);
    } catch (PDOException $e) {
        http_response_code(500);
        $out = ['error' => 'Failed to retrieve action items', 'detail' => errorDetail($e)];
        // Missing settings are said plainly (see linkedDbConfigured()), so the
        // form can show why the panel is empty instead of hiding it.
        if (!linkedDbConfigured('priorities')) {
            $out['notConfigured'] = true;
            $out['error'] = 'config/db.php on the server has no Priorities database settings (the $priorities_db_* lines).';
        }
        echo json_encode($out);
    }
    exit;
}

// PUT — mark one action item complete/incomplete in the Priorities DB
if ($method === 'PUT') {
    $itemId = isset($_GET['itemId']) ? (int)$_GET['itemId'] : null;
    if ($itemId === null) {
        http_response_code(400);
        echo json_encode(['error' => 'itemId is required']);
        exit;
    }

    try {
        $body      = json_decode(file_get_contents('php://input'), true) ?? [];
        $completed = !empty($body['completed']) ? 1 : 0;

        // Constrain the update to this project's own category so an item can only be
        // toggled from the project it belongs to.
        $projectName = actionItemProjectName($pdo, $projectId);
        if ($projectName === null || $projectName === '') {
            http_response_code(404);
            echo json_encode(['error' => 'Unknown project']);
            exit;
        }

        // A shared campaign task this project is on may be toggled from it too.
        $isCampaignTask = false;
        foreach (campaignTasksForProject($pdo, $projectId) as $t) {
            if ((int)$t['priorityID'] === $itemId) $isCampaignTask = true;
        }
        if ($isCampaignTask) {
            $stmt = linkedDb('priorities')->prepare('UPDATE Priorities SET isCompleted = ? WHERE priorityID = ?');
            $stmt->execute([$completed, $itemId]);
        } else {
            $stmt = linkedDb('priorities')->prepare("
                UPDATE Priorities p
                JOIN Categories c ON c.categoryID = p.categoryID
                SET p.isCompleted = ?
                WHERE p.priorityID = ? AND c.category = ?
            ");
            $stmt->execute([$completed, $itemId, $projectName]);
        }

        echo json_encode(['projectID' => $projectId, 'itemID' => $itemId, 'completed' => (bool)$completed]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update action item', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

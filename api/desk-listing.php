<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';          // isDeskType()
require_once __DIR__ . '/../lib/linked-db.php';       // linkedDb('puzzle')
require_once __DIR__ . '/../lib/puzzle-desk.php';

header('Content-Type: application/json');

// ── /api/desk-listing.php — this Online Puzzle on the Puzzle Desk ─────────────
//
//   GET  ?projectId=12   is its playable case there, valid, card set, listed?
//   POST {projectId:12}  list it (the + on the Desk row of the project form)
//
// The Puzzle Shelf's twin (api/puzzle-listing.php), for the Online Puzzle type:
// its shelf is the Desk, not frenikadevon.com/puzzles. The playable case itself
// is authored in the Desk admin; the + copies this project's name, blurb, store
// link (/go/shopify/<slug>, or /go/etsy/<slug>; deskStore()), release date,
// difficulty and elimination type onto it and publishes
// it. See lib/puzzle-desk.php for the field list and SPEC_PuzzleDesk.md §13.
//
// GET is BEST-EFFORT (it decorates a form somebody is using): an unreachable
// Vault answers 200 with available:false and a reason. POST is not: the + was
// pressed, so every refusal is named.

function deskOut(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId'])
    ? (int) $_GET['projectId']
    : (int) ((json_decode(file_get_contents('php://input'), true) ?: [])['projectId'] ?? 0);
if ($projectId <= 0) deskOut(['error' => 'projectId is required'], 400);

try {
    $project = deskProjectRow($pdo, $projectId);
} catch (PDOException $e) {
    deskOut(['error' => 'Failed to load the project', 'detail' => errorDetail($e)], 500);
}
if (!$project) deskOut(['error' => 'Project not found'], 404);

// A Combo Puzzle's case is found by its Desk Code (deskCodeOf()).
$code = deskCodeOf($project);
$base = [
    'projectId' => $projectId,
    'code'      => $code,
    'codeLabel' => deskCodeLabel($project),
    'combo'     => isComboPuzzleType($project['productType'] ?? null),
    'pageUrl'   => PUZZLE_DESK_PAGE,
    'adminUrl'  => PUZZLE_DESK_ADMIN,
    // The tracker's copy, shown when the Desk has none (or can't be asked).
    // Not for a Combo Puzzle: its Solution Code is its Vault puzzle's answer.
    'trackerSolutionCode' => isComboPuzzleType($project['productType'] ?? null) ? ''
                           : strtoupper(trim((string) ($project['solutionCode'] ?? ''))),
];

if ($method === 'GET') {
    try {
        $vault = linkedDb('puzzle');
        $row   = deskCaseForCode($vault, $code);
        $state = deskCaseState($row);
    } catch (Throwable $e) {
        deskOut($base + ['available' => false, 'reason' => linkedDbConfigured('puzzle')
            ? 'the Puzzles database did not answer, or it has no Desk tables yet (run sql/migrate_2026_11_desk.sql there)'
            : 'config/db.php has no Puzzles database settings']);
    }
    $needs = deskListingNeeds($project, $state, $code);
    // A case already live on the Desk under this project's code and slug, made
    // live in the Desk admin rather than by the button: link it now
    // (deskCaseAdoptable()). Best-effort, like the Vault's solution-code adoption.
    $adopted = false;
    if (isDeskType($project['productType'] ?? '') && deskCaseAdoptable($state, $needs)) {
        try {
            deskStampTracker($vault, (int) $row['id'], deskListingFields($project, $projectId)['tracker']);
            $state   = deskCaseState(deskCaseForCode($vault, $code));
            $adopted = $state['listed'];
        } catch (Throwable $e) {
            // Leave it showing "Not listed yet"; the button still works.
        }
    }
    deskOut($base + ['available' => true] + $state + ['needs' => $needs, 'adopted' => $adopted]);
}

if ($method !== 'POST') deskOut(['error' => 'Method not allowed'], 405);

if (!isDeskType($project['productType'] ?? '')) {
    deskOut(['error' => 'Only an Online Puzzle or a Combo Puzzle goes on the Puzzle Desk.'], 422);
}
try {
    $vault = linkedDb('puzzle');
    $row   = deskCaseForCode($vault, $code);
} catch (Throwable $e) {
    deskOut(['error' => 'Could not reach the Puzzle Desk: '
        . (linkedDbConfigured('puzzle') ? 'the Puzzles database did not answer, or it has no Desk tables yet (run sql/migrate_2026_11_desk.sql there).'
                                        : 'config/db.php has no Puzzles database settings.')], 502);
}
$state = deskCaseState($row);
$needs = deskListingNeeds($project, $state, $code);
if ($needs) {
    // One at a time, as the shelf does: the first is the one to go and fix.
    deskOut(['error' => 'Add ' . $needs[0] . ' and save first.', 'needs' => $needs] + $state, 422);
}

try {
    deskWriteListing($vault, (int) $row['id'], deskListingFields($project, $projectId), true);
    $state = deskCaseState(deskCaseForCode($vault, $code));
} catch (PDOException $e) {
    deskOut(['error' => 'The Puzzle Desk refused the listing: ' . errorDetail($e)], 500);
}
deskOut($base + ['ok' => true, 'available' => true] + $state + ['needs' => []]);

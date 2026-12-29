<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';          // PUZZLE_TYPES / isPuzzleType()
require_once __DIR__ . '/../lib/puzzle-vault.php';    // seedPuzzle() — shared with puzzle-create.php
require_once __DIR__ . '/../lib/linked-db.php';       // linkedDb() — the vault connection, time-limited

header('Content-Type: application/json');

// ── POST /api/puzzle-sync ─────────────────────────────────────────────────────
// Seed a puzzle row in the SEPARATE Puzzles DB (puzzles.frenikadevon.com) from an
// imported "Online Puzzle" project. Keyed on the Puzzle Code (accessCode → code,
// which is UNIQUE in that DB). Existing codes are skipped, never overwritten, so
// anything hand-edited over there is preserved.
//
// Beyond the puzzle row itself this also seeds the solver-facing content the
// puzzle skill now generates:
//   • hints          → one `notes` row each (position 1..N, max 10), shown on the
//                      puzzle's page as the per-clue hints
//   • completionNote → projects.completion_note, revealed only after the solver
//                      enters the completion code
//   • completionCode → projects.completion_code (the culprit's suspect number).
//                      Without it the completion note is unreachable — complete.php
//                      refuses to reveal a note on a project with no code. This is
//                      the SAME value the tracker now stores as Details.solutionCode,
//                      so `solutionCode` is accepted as an alias and either name
//                      seeds the puzzle page identically.
//   • request_feedback is forced ON for elimination puzzles (all Online Puzzles),
//                      which makes the tracker show its rating + feedback form.
//
// The actual write lives in seedPuzzle() in lib/puzzle-vault.php, shared with
// api/puzzle-create.php (the interactive Create Puzzle button) so an imported
// puzzle and a hand-created one are the same row built the same way.
//
// This is best-effort: a failure here does NOT roll back the tracker project that
// was just created — the client reports it as a warning. That is what separates
// it from api/puzzle-create.php, where the user is waiting on the answer.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body        = json_decode(file_get_contents('php://input'), true) ?? [];
$productType = trim($body['productType'] ?? '');
$code        = normalizePuzzleCode($body['accessCode'] ?? '');
$title       = trim($body['projectName'] ?? '');
// completionCode and solutionCode are two names for one fact (the code that
// unlocks the reveal). Prefer the explicit completionCode when both are sent.
$completionC = trim($body['completionCode'] ?? '') ?: trim($body['solutionCode'] ?? '');

// Only the print-and-solve puzzle types belong in the Puzzles DB. The list lives
// in config/dod.php (required above), which needs the same test to decide whether
// a card owes a solution code before Review — one list, not two that can drift.
if (!isPuzzleType($productType)) {
    echo json_encode(['synced' => false, 'reason' => 'not a puzzle type']);
    exit;
}
// An Online Puzzle is played on the Puzzle Desk and never seeded into the
// vault from here: the Desk admin makes the row for its code when the case is
// authored there.
if (isDeskOnlyType($productType)) {
    echo json_encode(['synced' => false, 'reason' => 'an Online Puzzle goes on the Puzzle Desk, not the vault']);
    exit;
}

// code + title are the only hard requirements for a puzzle row.
if ($code === '' || $title === '') {
    echo json_encode(['synced' => false, 'reason' => 'missing puzzle code or title']);
    exit;
}

try {
    // The same field mapping the Create buttons use (puzzleFieldsFromJson): the
    // vault copy for description / instruction / hints / completion note — never
    // the blurb — and the product type as the vault's puzzle_type.
    $result = seedPuzzle(linkedDb('puzzle'), [
        'code'         => $code,
        'title'        => $title,
        'solutionCode' => $completionC,
    ] + puzzleFieldsFromJson($body));

    if (!$result['created']) {
        echo json_encode(['synced' => false, 'reason' => $result['reason'], 'code' => $result['code']]);
        exit;
    }

    echo json_encode([
        'synced'   => true,
        'code'     => $result['code'],
        'id'       => $result['id'],
        'hints'    => $result['hints'],
        'feedback' => array_key_exists('requestFeedback', $body) ? (bool) $body['requestFeedback'] : true,
    ]);
} catch (PDOException $e) {
    // A concurrent import could win the UNIQUE(code) race — treat that as a skip.
    if ($e->getCode() === '23000') {
        echo json_encode(['synced' => false, 'reason' => 'code already exists', 'code' => $code]);
        exit;
    }
    http_response_code(500);
    echo json_encode(['error' => 'Failed to sync puzzle', 'detail' => errorDetail($e)]);
}

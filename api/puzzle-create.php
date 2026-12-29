<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';          // isPuzzleType()
require_once __DIR__ . '/../lib/puzzle-vault.php';    // seedPuzzle() / puzzleFieldsFromJson()
require_once __DIR__ . '/../lib/linked-db.php';       // linkedDb() — the vault connection, time-limited

header('Content-Type: application/json');

// ── POST /api/puzzle-create.php ──────────────────────────────────────────────
// Create this project's puzzle in the Puzzle Vault from an uploaded Project
// Data JSON, then record its code on the project.
//
//   Body: { "projectId": 12, "puzzle": { …Project Data.json, or its details… } }
//   200:  { "ok": true, "code": "MANOR26", "id": 12, "hints": 8, "links": [...] }
//
// This is the puzzle counterpart of api/landing-page.php, and it takes that
// endpoint's posture rather than api/puzzle-sync.php's:
//
//   • puzzle-sync is BEST-EFFORT — it runs inside a JSON import, where a
//     Puzzles-DB hiccup must not fail the tracker project that just imported
//     fine, so it degrades to a toast warning.
//   • THIS one is NOT. Somebody pressed a button and is waiting. A failure is
//     reported in full and nothing is written locally, exactly as Create
//     Landing Page behaves.
//
// The two paths write the same row through the same seedPuzzle() in
// lib/puzzle-vault.php, so a puzzle cannot behave differently depending on
// which way it was created.
//
// The local write is code + solution code onto Details, because those two are
// what makes the project and the vault puzzle findable from each other. On an
// existing Details row it touches ONLY those two columns, so it can never blank
// a field the open form has unsaved edits in; a project with no Details row at
// all gets a fresh one (see the comment on that branch for why it is not one
// partial upsert).

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body      = json_decode(file_get_contents('php://input'), true) ?? [];
$projectId = (int) ($body['projectId'] ?? 0);
$puzzle    = $body['puzzle'] ?? null;

if (!$projectId) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}
if (!is_array($puzzle) || !$puzzle) {
    http_response_code(400);
    echo json_encode(['error' => 'A "puzzle" object is required (the Project Data JSON).']);
    exit;
}

// ── Load the project and check it is in a state that wants a puzzle ──────────
try {
    $stmt = $pdo->prepare(
        'SELECT p.projectID, p.projectName, d.accessCode, d.productType, d.patreonListing
           FROM Projects p
           LEFT JOIN Details d ON d.projectID = p.projectID
          WHERE p.projectID = ?'
    );
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load the project', 'detail' => errorDetail($e)]);
    exit;
}

if (!$project) {
    http_response_code(404);
    echo json_encode(['error' => 'Project not found']);
    exit;
}

// The button is hidden once a code exists; enforce it here too so a stale tab
// can't create a second puzzle for a project that already has one.
$existingCode = normalizePuzzleCode($project['accessCode'] ?? '');
if ($existingCode !== '') {
    http_response_code(409);
    echo json_encode(['error' => 'This project already has the puzzle code ' . $existingCode
                               . '. Clear the Puzzle Code field and save, then try again.']);
    exit;
}

$fields = puzzleFieldsFromJson($puzzle, (string) $project['projectName']);

// The code is what the two apps match on and what is printed on the PDF; there
// is no sensible default to invent for it.
if ($fields['code'] === '') {
    http_response_code(422);
    echo json_encode(['error' => 'That JSON has no "accessCode" — the puzzle code is what the vault stores '
                               . 'the puzzle under and what a solver types in, so it cannot be generated here.']);
    exit;
}
if ($fields['title'] === '') {
    http_response_code(422);
    echo json_encode(['error' => 'The puzzle needs a title, and neither the JSON nor the project supplied one.']);
    exit;
}

// A type mismatch is worth saying out loud rather than silently seeding a
// puzzle for a project the board does not consider one — but the SAVED type is
// what counts, and it may legitimately be about to change. Warn, don't block:
// the JSON's own productType is the better hint when the two disagree.
$savedType = (string) ($project['productType'] ?? '');
// An Online Puzzle is played on the Puzzle Desk, never created in the vault here.
if (isDeskOnlyType($savedType) || ($savedType === '' && isDeskOnlyType($fields['productType']))) {
    http_response_code(409);
    echo json_encode(['error' => 'An Online Puzzle is not created in the Puzzle Vault. Author its case in the Puzzle Desk admin, then use + on the Puzzle Desk row.']);
    exit;
}
$warning   = null;
if ($savedType !== '' && !isPuzzleType($savedType) && !isPuzzleType($fields['productType'])) {
    $warning = 'This project is saved as "' . $savedType . '", not a puzzle type. '
             . 'The puzzle was created, but set the Type to Elimination Puzzle so the board treats it as one.';
}

// ── Create it in the vault ───────────────────────────────────────────────────
try {
    $result = seedPuzzle(linkedDb('puzzle'), $fields);
} catch (PDOException $e) {
    // A concurrent create could win the UNIQUE(code) race. Unlike the import,
    // that is not a quiet skip here: the user asked for a puzzle and did not
    // get one, so say which code collided.
    if ($e->getCode() === '23000') {
        http_response_code(409);
        echo json_encode(['error' => 'The Puzzle Vault already has a puzzle with the code ' . $fields['code'] . '.']);
        exit;
    }
    http_response_code(502);
    echo json_encode([
        'error'  => 'Could not reach the Puzzle Vault, so no puzzle was created and nothing was saved here.',
        'detail' => errorDetail($e),
    ]);
    exit;
}

if (!$result['created']) {
    // The code belongs to a puzzle that already exists. Refuse rather than
    // adopt it: silently pointing this project at somebody else's puzzle is the
    // kind of wrong that only surfaces when a solver gets the wrong reveal.
    http_response_code(409);
    echo json_encode([
        'error' => 'The Puzzle Vault already has a puzzle with the code ' . $result['code']
                 . '. Use a different code, or paste that code into the Puzzle Code field to link to it.',
        'code'  => $result['code'],
    ]);
    exit;
}

// ── Record the code (and the answer) on the project ──────────────────
//
// Through the shared savePuzzleCodesToProject() in lib/puzzle-vault.php, which
// api/puzzle-link.php also writes through — the same reasoning as seedPuzzle()
// above: two buttons that attach a puzzle to a project must attach it the same
// way. That helper touches ONLY the two code columns (so it can never blank a
// field the open form has unsaved edits in), and treats a null answer as "leave
// it alone" rather than "clear it".
try {
    savePuzzleCodesToProject(
        $pdo,
        $projectId,
        $result['code'],
        $fields['solutionCode'] !== '' ? $fields['solutionCode'] : null,
        $fields['productType']
    );
} catch (PDOException $e) {
    // The puzzle IS live in the vault at this point — say so, so it isn't
    // created twice under a second code.
    http_response_code(500);
    echo json_encode([
        'error'  => 'The puzzle was created in the vault as ' . $result['code']
                  . ', but saving that code to this project failed. Paste it into the Puzzle Code field manually.',
        'code'   => $result['code'],
        'detail' => errorDetail($e),
    ]);
    exit;
}

// Switch on the puzzle's feedback + CTA, give it the Patreon post and the
// product image — best-effort, see handProjectToVault(). The type is the
// saved one, or the JSON's when the project has none yet.
[$imageSent, $handWarnings] = handProjectToVault(
    linkedDb('puzzle'), $projectId, $result['code'],
    ['productType' => $savedType !== '' ? $savedType : $fields['productType']] + $project
);
if ($warning !== null) array_unshift($handWarnings, $warning);
$warning = $handWarnings ? implode(' ', $handWarnings) : null;

echo json_encode([
    'ok'           => true,
    'imageSent'    => $imageSent,
    'code'         => $result['code'],
    'id'           => $result['id'],
    'hints'        => $result['hints'],
    'solutionCode' => $fields['solutionCode'],
    'title'        => $fields['title'],
    'links'        => puzzleShareLinks($result['code']),
    'warning'      => $warning,
]);

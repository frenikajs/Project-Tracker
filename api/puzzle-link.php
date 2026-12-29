<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';          // isPuzzleType()
require_once __DIR__ . '/../lib/puzzle-vault.php';    // findPuzzleByCode() / seedPuzzle() / …
require_once __DIR__ . '/../lib/linked-db.php';       // linkedDb() — the vault connection, time-limited

header('Content-Type: application/json');

// ── /api/puzzle-link.php — attach a typed puzzle code to this project ────────
//
// The one question this endpoint answers, in both its methods: WHAT HAPPENS IF
// THIS PROJECT TAKES THIS CODE? There are exactly four answers, and they are the
// four states the Puzzle Vault panel paints from:
//
//   taken   another project already holds it → refuse; a new code is needed
//   link    the vault has it and nobody here claims it → adopt that puzzle
//   create  the vault has never heard of it → make the puzzle, then adopt it
//   blank   no code to act on
//
// GET  ?projectId=&code=   → the verdict, WITHOUT changing anything. The panel
//                            calls this as the code is typed, so "that code is
//                            already used" arrives before a save, not after.
// POST {projectId, code}   → carries the verdict out.
//
// WHY "TAKEN" IS A TRACKER-SIDE QUESTION. The vault stores no project reference
// — the code is the only identifier either side keeps (config/puzzle-vault.php
// explains why) — so "is this puzzle already linked to a project?" can only be
// asked here: it is linked when some other project's Details.accessCode is that
// code. projectUsingCode() in lib/puzzle-vault.php is that query, and it counts
// only puzzle-typed projects, because an Online Mystery's access code lives in
// the same column and never goes near the vault.
//
// POST IS NOT BEST-EFFORT — same posture as api/puzzle-create.php and
// api/landing-page.php, and for the same reason: somebody pressed a button and
// is waiting. A vault failure is reported in full and nothing is written here.
// GET is the opposite: it decorates a form that must stay usable, so an
// unreachable vault answers 200 with state "unavailable".
//
// A PUZZLE CREATED FROM A TYPED CODE IS BUILT FROM THE PROJECT: title ←
// projectName, puzzle_type ← "Elimination Puzzle", completion_code ←
// solutionCode, and description / instruction / hints / completion_note ← the
// vault copy the import stored on Details (sql/047, written by the /puzzle
// skill). Never the blurb. A project with no vault copy gets a bare puzzle, and
// the response names what is missing rather than leaving it to a solver.

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?? []) : [];

$projectId = $method === 'POST'
    ? (int) ($body['projectId'] ?? 0)
    : (isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0);

if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

// ── The project, and everything a puzzle would be built out of ──────────────
try {
    $stmt = $pdo->prepare(
        // d.* rather than a column list so the vault copy (sql/047) is read
        // when it exists and simply absent when it doesn't. The p.* columns
        // come AFTER it, so a missing Details row can't null projectID.
        'SELECT d.*, p.projectID, p.projectName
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

$savedCode   = normalizePuzzleCode($project['accessCode'] ?? '');
$savedType   = (string) ($project['productType'] ?? '');
$localAnswer = trim((string) ($project['solutionCode'] ?? ''));

// The code being asked about: what was sent, or what is already saved.
$raw  = $method === 'POST' ? ($body['code'] ?? null) : ($_GET['code'] ?? null);
$code = normalizePuzzleCode($raw ?? $savedCode);

// ── GET: the verdict, and nothing else ──────────────────────────────────────
if ($method === 'GET') {
    $out = [
        'projectId'    => $projectId,
        'code'         => $code,
        'savedCode'    => $savedCode,
        'isSavedCode'  => $code !== '' && $code === $savedCode,
        'isPuzzleType' => isPuzzleType($savedType),
        'state'        => 'blank',
        'message'      => '',
        'puzzle'       => null,
        'claimedBy'    => null,
    ];

    if ($code === '') {
        $out['message'] = 'No puzzle code to look up.';
        echo json_encode($out);
        exit;
    }

    // Asked first: a code somebody else owns is not available whatever the
    // vault says about it, and this answer costs one local query.
    try {
        $claim = projectUsingCode($pdo, $code, $projectId);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to check that puzzle code', 'detail' => errorDetail($e)]);
        exit;
    }

    if ($claim !== null) {
        $out['state']     = 'taken';
        $out['claimedBy'] = $claim;
        $out['message']   = 'The puzzle code ' . $code . ' is already used by "' . $claim['projectName']
                          . '". Enter a different code.';
        echo json_encode($out);
        exit;
    }

    try {
        $puzzle = findPuzzleByCode(linkedDb('puzzle'), $code);
    } catch (PDOException $e) {
        $out['state']   = 'unavailable';
        $out['message'] = 'The Puzzle Vault could not be reached, so ' . $code . ' could not be checked.';
        $out['detail']  = errorDetail($e);
        echo json_encode($out);
        exit;
    }

    if ($puzzle !== null) {
        $out['state']   = 'link';
        $out['puzzle']  = $puzzle;
        $out['message'] = $code . ' is in the vault as "' . $puzzle['title'] . '" and is not linked to any project.';
    } else {
        $out['state']   = 'create';
        $out['message'] = $code . ' is not in the vault yet.';
    }

    echo json_encode($out);
    exit;
}

// ── POST: carry it out ──────────────────────────────────────────────────────
// An Online Puzzle is played on the Puzzle Desk and is never linked into the
// vault from here: its case is authored in the Desk admin under this code, and
// the form's Puzzle Desk row lists it.
if (isDeskOnlyType($savedType)) {
    http_response_code(409);
    echo json_encode(['error' => 'An Online Puzzle is not linked in the Puzzle Vault. Author its case in the Puzzle Desk admin under this code, then use + on the Puzzle Desk row.']);
    exit;
}
if ($code === '') {
    http_response_code(400);
    echo json_encode(['error' => 'A puzzle code is required — it is what the two apps match on, '
                               . 'so there is nothing to generate here.']);
    exit;
}

// Already pointed at a different puzzle? Re-pointing a linked project would
// silently hand its solvers somebody else's reveal, so it takes a deliberate
// clear-and-save first. A saved code that matches NOTHING in the vault is not a
// link and is replaced without ceremony — fixing a typo is the normal case.
if ($savedCode !== '' && $savedCode !== $code) {
    try {
        $current = findPuzzleByCode(linkedDb('puzzle'), $savedCode);
    } catch (PDOException $e) {
        http_response_code(502);
        echo json_encode([
            'error'  => 'Could not reach the Puzzle Vault, so nothing was changed.',
            'detail' => errorDetail($e),
        ]);
        exit;
    }
    if ($current !== null) {
        http_response_code(409);
        echo json_encode(['error' => 'This project is already linked to ' . $savedCode . ' ("' . $current['title']
                                   . '") in the vault. Clear the Puzzle Code field and save before linking a different puzzle.']);
        exit;
    }
}

try {
    $claim = projectUsingCode($pdo, $code, $projectId);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to check that puzzle code', 'detail' => errorDetail($e)]);
    exit;
}

if ($claim !== null) {
    http_response_code(409);
    echo json_encode([
        'error'     => 'The puzzle code ' . $code . ' is already used by "' . $claim['projectName']
                     . '". Enter a different code.',
        'code'      => $code,
        'claimedBy' => $claim,
    ]);
    exit;
}

// A type mismatch is worth saying out loud rather than silently seeding a
// puzzle for a project the board does not consider one — but warn, don't block,
// exactly as api/puzzle-create.php does: the saved type may be about to change.
$warnings = [];
if ($savedType !== '' && !isPuzzleType($savedType)) {
    $warnings[] = 'This project is saved as "' . $savedType . '", not a puzzle type. '
                . 'Set the Type to Elimination Puzzle so the board treats it as one.';
}

try {
    $vault  = linkedDb('puzzle');
    $puzzle = findPuzzleByCode($vault, $code);
} catch (PDOException $e) {
    http_response_code(502);
    echo json_encode([
        'error'  => 'Could not reach the Puzzle Vault, so nothing was linked and nothing was saved here.',
        'detail' => errorDetail($e),
    ]);
    exit;
}

$action = $puzzle !== null ? 'linked' : 'created';

// ── Not in the vault: make it, out of what the project already knows ────────
if ($puzzle === null) {
    $fields = puzzleFieldsFromProject($project, $code);

    if ($fields['title'] === '') {
        http_response_code(422);
        echo json_encode(['error' => 'The puzzle needs a title and this project has no name.']);
        exit;
    }

    try {
        $result = seedPuzzle($vault, $fields);
    } catch (PDOException $e) {
        // A concurrent create could win the UNIQUE(code) race.
        if ($e->getCode() === '23000') {
            http_response_code(409);
            echo json_encode(['error' => 'The Puzzle Vault already has a puzzle with the code ' . $code
                                       . '. Reload the page and try again — it can be linked instead.']);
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
        // Something landed between the lookup above and the insert.
        http_response_code(409);
        echo json_encode(['error' => 'The Puzzle Vault already has a puzzle with the code ' . $code
                                   . '. Reload the page and try again — it can be linked instead.']);
        exit;
    }

    // Re-read rather than assembling the response out of $fields: what the
    // vault stored is what the panel must show, and the vault is the authority
    // on every one of these values from here on.
    $puzzle = findPuzzleByCode($vault, $code) ?? [
        'id'           => $result['id'],
        'code'         => $code,
        'title'        => $fields['title'],
        'solutionCode' => $fields['solutionCode'],
        'hints'        => $result['hints'],
    ];

    $missing = [];
    if (trim($fields['description']) === '')    $missing[] = 'description';
    if (trim($fields['instruction']) === '')    $missing[] = 'instruction';
    if (!$result['hints'])                      $missing[] = 'hints';
    if (trim($fields['completionNote']) === '') $missing[] = 'completion note';
    if ($missing) {
        $warnings[] = 'It was created with no ' . implode(', ', $missing) . ' — this project has no '
                    . 'Puzzle Vault copy for ' . (count($missing) > 1 ? 'them' : 'it') . '. Re-import its '
                    . 'Project Data.json from the /puzzle skill, or add them in the Puzzles admin.';
    }
    if ($fields['solutionCode'] === '') {
        $warnings[] = 'It has no solution code, so its reveal can never unlock. Add one and save.';
    }
}

// ── Write the code onto the project ─────────────────────────────────────────
//
// THE VAULT'S ANSWER IS ADOPTED ONLY INTO AN EMPTY COLUMN. Where the tracker
// already holds a solution code that disagrees, the panel reports it as drift
// rather than this endpoint picking a winner behind the user's back — the two
// values are a real disagreement between two apps and someone has to look at
// it. Null here means "leave it alone" (see savePuzzleCodesToProject).
$vaultAnswer = (string) ($puzzle['solutionCode'] ?? '');
$adoptAnswer = ($localAnswer === '' && $vaultAnswer !== '') ? $vaultAnswer : null;

try {
    savePuzzleCodesToProject($pdo, $projectId, $code, $adoptAnswer, $savedType ?: 'Elimination Puzzle');
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'error'  => $action === 'created'
            ? 'The puzzle was created in the vault as ' . $code
              . ', but saving that code to this project failed. Paste it into the Puzzle Code field manually.'
            : 'The puzzle ' . $code . ' was found, but saving its code to this project failed.',
        'code'   => $code,
        'detail' => errorDetail($e),
    ]);
    exit;
}

if ($vaultAnswer !== '' && $localAnswer !== '' && strcasecmp($vaultAnswer, $localAnswer) !== 0) {
    $warnings[] = "The vault's solution code is " . $vaultAnswer . ', not ' . mb_strtoupper($localAnswer)
                . ' — the vault is what a solver types.';
}

// Joined: switch on the vault puzzle's feedback + CTA, give it the Patreon post
// and the product image. Best-effort — see handProjectToVault().
[$imageSent, $handWarnings] = handProjectToVault($vault, $projectId, $code, $project);
$warnings = array_merge($warnings, $handWarnings);

echo json_encode([
    'ok'                  => true,
    'action'              => $action,
    'imageSent'           => $imageSent,
    'code'                => $code,
    'puzzle'              => $puzzle,
    'links'               => puzzleShareLinks($code),
    'solutionCode'        => $adoptAnswer ?? $localAnswer,
    'adoptedSolutionCode' => $adoptAnswer !== null,
    'warnings'            => $warnings,
]);

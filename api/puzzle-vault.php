<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';          // isPuzzleType()
require_once __DIR__ . '/../lib/puzzle-vault.php';    // findPuzzleByCode() / puzzleShareLinks()
require_once __DIR__ . '/../lib/linked-db.php';       // linkedDb() — the vault connection, time-limited

header('Content-Type: application/json');

// ── GET /api/puzzle-vault.php?projectId=N ────────────────────────────────────
// What the project form's Puzzle Vault panel is painted from: does this
// project's puzzle code match a puzzle in the vault (the Puzzles DB behind
// puzzles.frenikadevon.com), and what are its share links?
//
//   { "code": "MANOR26", "linked": true,
//     "puzzle": { "id": 12, "title": "…", "hints": 8, … },
//     "links": [ { "platform": "general", "label": "General", "url": "…" }, … ] }
//
// THE MATCH IS THE CODE — Details.accessCode here against projects.code there.
// See lib/puzzle-vault.php for why there is no stored id on either side.
//
// BEST-EFFORT, unlike api/puzzle-create.php next door. This decorates a form
// somebody is already using; a Puzzles-DB outage must leave them editing the
// project normally, so an unreachable vault answers 200 with
// vaultAvailable:false and a reason the panel can show, rather than a 500 the
// form has to treat as a bug. The one hard error is a missing projectId, which
// is a caller mistake and not a condition to degrade around.
//
// The links do NOT depend on the vault being reachable: they are built from the
// code alone (config/puzzle-vault.php), so a code that is set still yields
// copyable URLs while the vault is down — they just can't be confirmed to
// resolve to a real puzzle.

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

try {
    $stmt = $pdo->prepare(
        'SELECT p.projectName, d.accessCode, d.solutionCode, d.productType
           FROM Projects p
           LEFT JOIN Details d ON d.projectID = p.projectID
          WHERE p.projectID = ?'
    );
    $stmt->execute([$projectId]);
    $row = $stmt->fetch();
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load the project', 'detail' => errorDetail($e)]);
    exit;
}

if (!$row) {
    http_response_code(404);
    echo json_encode(['error' => 'Project not found']);
    exit;
}

$code        = normalizePuzzleCode($row['accessCode'] ?? '');
$productType = (string) ($row['productType'] ?? '');

$out = [
    'projectId'      => $projectId,
    'projectName'    => (string) $row['projectName'],
    'productType'    => $productType,
    // Reported, not enforced: the panel is only rendered for puzzle types, but
    // an Online Mystery carries its own solution code and a caller asking about
    // one should get an honest answer rather than an error.
    'isPuzzleType'   => isPuzzleType($productType),
    'code'           => $code,
    'solutionCode'   => (string) ($row['solutionCode'] ?? ''),
    'links'          => puzzleShareLinks($code),
    'linked'         => false,
    'puzzle'         => null,
    'vaultAvailable' => true,
    'reason'         => null,
];

// No code means nothing to look up — this is the state the Create Puzzle button
// exists for, not a failure. Answer without touching the vault at all.
if ($code === '') {
    $out['reason'] = 'no puzzle code';
    echo json_encode($out);
    exit;
}

try {
    $vault  = linkedDb('puzzle');
    $puzzle = findPuzzleByCode($vault, $code);
    if ($puzzle !== null) {
        $out['linked'] = true;
        $out['puzzle'] = $puzzle;

        // ── THE VAULT IS THE AUTHORITY ON THE ANSWER ─────────────────────────
        //
        // Its completion_code is the string a solver actually types, so once a
        // puzzle is matched the panel shows the VAULT's copy. Where the tracker
        // has none at all, adopt it: a linked project whose Solution Code field
        // reads "—" beside a puzzle that plainly has one is the bug this whole
        // panel exists to prevent, and it also fails the Definition of Done for
        // a code that demonstrably exists.
        //
        // ADOPT ONLY INTO AN EMPTY COLUMN, never over a value. A disagreement
        // between two non-empty codes is drift and gets reported as drift — see
        // renderPuzzleVault() in js/project-form.js. The guard is in the WHERE
        // clause as well as the PHP so a save landing at the same moment cannot
        // be overwritten by this read.
        //
        // Yes, this writes during a GET. It is an idempotent backfill of a
        // missing value from the system of record, it deliberately does NOT
        // touch Projects.lastUpdated (nobody edited anything), and it is
        // best-effort: a failure leaves the panel showing the vault's value
        // anyway, which is the part that matters on screen.
        $vaultSolution = $puzzle['solutionCode'];
        if ($vaultSolution !== '' && trim((string) ($row['solutionCode'] ?? '')) === '') {
            try {
                $pdo->prepare(
                    'UPDATE Details SET solutionCode = ?
                      WHERE projectID = ? AND (solutionCode IS NULL OR TRIM(solutionCode) = ?)'
                )->execute([mb_substr($vaultSolution, 0, 20), $projectId, '']);
                $out['solutionCode']        = $vaultSolution;
                $out['adoptedSolutionCode'] = true;
            } catch (PDOException $e) {
                // Nothing to report to the user: the value is on screen either
                // way, and the next save writes it for good.
                error_log('puzzle-vault: could not adopt the solution code: ' . $e->getMessage());
            }
        }
    } else {
        $out['reason'] = 'no puzzle in the vault with this code';
    }
} catch (PDOException $e) {
    // The links above are still good; only the confirmation is missing.
    $out['vaultAvailable'] = false;
    $out['reason']         = 'the Puzzle Vault could not be reached';
    $out['detail']         = errorDetail($e);
    // Settings missing is a different fix from a database that is down, and
    // naming it gives nothing away, so it is said even on the live host.
    if (!linkedDbConfigured('puzzle')) {
        $out['notConfigured'] = true;
        $out['reason']        = 'config/db.php on the server has no Puzzles database settings';
    }
}

echo json_encode($out);

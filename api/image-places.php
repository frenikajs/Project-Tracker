<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/errors.php';
require_once __DIR__ . '/../lib/schema.php';

header('Content-Type: application/json');

// ── /api/image-places.php — two of the places Update Image sends to ──────────
//
//   POST {projectId: 12, place: 'vault'}      the puzzle's header image in the
//                                             Puzzle Vault, when linked there
//   POST {projectId: 12, place: 'giveaways'}  every planned or live giveaway with
//                                             its own page and this as a prize
//
// Called only by the Update Image button (updateImages() in js/project-form.js),
// which asks the other places through the endpoints they already have. Answers
// {ok, updated: <how many>}; 0 = the project isn't shown there.

function placesOut(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') placesOut(['error' => 'Method not allowed'], 405);
$input     = json_decode(file_get_contents('php://input'), true) ?: [];
$projectId = (int) ($input['projectId'] ?? 0);
$place     = (string) ($input['place'] ?? '');
if ($projectId <= 0) placesOut(['error' => 'projectId is required'], 400);

try {
    if ($place === 'vault') {
        require_once __DIR__ . '/../config/dod.php';
        require_once __DIR__ . '/../lib/linked-db.php';
        require_once __DIR__ . '/../lib/puzzle-vault.php';
        $s = $pdo->prepare('SELECT productType, accessCode FROM Details WHERE projectID = ?');
        $s->execute([$projectId]);
        $d    = $s->fetch() ?: [];
        $type = canonicalProductType($d['productType'] ?? '');
        $code = trim((string) ($d['accessCode'] ?? ''));
        // An Online Puzzle is never in the Vault; its code is a Desk case's.
        if ($code === '' || !isPuzzleType($type) || isDeskOnlyType($type)) placesOut(['ok' => true, 'updated' => 0]);
        if (!findPuzzleByCode(linkedDb('puzzle'), $code)) placesOut(['ok' => true, 'updated' => 0]);
        $banner = pushPuzzleBanner($projectId, $code);
        if ($banner['warning'] !== '') placesOut(['ok' => false, 'error' => $banner['warning']]);
        placesOut(['ok' => true, 'updated' => $banner['sent'] ? 1 : 0]);
    }
    if ($place === 'giveaways') {
        if (!schemaHasTable($pdo, 'Giveaways')) placesOut(['ok' => true, 'updated' => 0]);
        require_once __DIR__ . '/../lib/registry.php';        // brings lib/events-giveaways.php
        require_once __DIR__ . '/../lib/giveaway-page.php';
        $updated = 0; $errors = [];
        foreach ($pdo->query("SELECT giveawayID FROM Giveaways WHERE status IN ('planned', 'live')")->fetchAll() as $row) {
            $g = giveawayRow($pdo, (int) $row['giveawayID']);
            if (!$g || !$g['hasPage'] || !in_array($projectId, $g['prizeProjectIDs'], true)) continue;
            $warning = giveawayPageRefresh($g);
            if ($warning === null) $updated++; else $errors[] = $g['title'] . ': ' . $warning;
        }
        placesOut($errors ? ['ok' => false, 'error' => implode(' ', $errors)] : ['ok' => true, 'updated' => $updated]);
    }
} catch (Throwable $e) {
    error_log('image-places: ' . $e->getMessage());
    placesOut(['error' => $place === 'vault' ? 'the Puzzle Vault did not answer' : 'the giveaways could not be read'], 502);
}
placesOut(['error' => 'Unknown place'], 400);

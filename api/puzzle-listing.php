<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/puzzle-vault.php';   // PUZZLE_LANDING_PAGE / ELIMINATION_TYPES
require_once __DIR__ . '/../lib/utm.php';              // generateUtmLinks() / fetchUtmLinks()
require_once __DIR__ . '/../config/dod.php';            // isPuzzleBookType() / isDeskType()
require_once __DIR__ . '/../lib/outbound.php';         // outboundExec() — cap, cool-down, cache

header('Content-Type: application/json');

// ── /api/puzzle-listing.php — this project's card on the frenikadevon shelf ───
//
//   GET  ?projectId=12   is it on /puzzles, and does it have a thumbnail yet?
//   POST {projectId:12}  put it there (the + button beside the shelf link)
//
// An elimination puzzle has no landing page of its own — it is one card on the
// shared shelf at frenikadevon.com/puzzles. The card is matched to this project
// BY SLUG (`Projects.slug` ↔ the card's `slug`), which is why the shelf grew a
// slug field: without it nothing could say which card belongs to which project.
//
// GET is BEST-EFFORT, like api/puzzle-vault.php beside it: it decorates a form
// somebody is already using, so an unreachable frenikadevon answers 200 with
// available:false and a reason rather than an error the form must treat as a
// bug.
//
// POST is NOT, exactly like api/landing-page.php: the + was clicked and someone
// is waiting, so a failure is reported in full and the remote message is passed
// through verbatim (that endpoint is first-party, so "already on the shelf" is
// the actionable thing to show).
//
// The card is built ENTIRELY from what this project already holds — nothing is
// typed twice:
//     title       ← Projects.projectName
//     slug        ← Projects.slug
//     type        ← Details.eliminationType   ('suspect' | 'code' | none)
//     difficulty  ← Details.difficulty        (one of DIFFICULTY_LEVELS, or none)
//     link        ← Details.listing           (the Etsy listing)
//     description ← Details.blurb
//     publishDate ← Projects.releaseDate      (the Etsy release date)
// The THUMBNAIL is deliberately not sent: images are chosen by eye and uploaded
// by hand in landing-admin. The reply's hasImage tells the form to keep showing
// that one is still missing.

/** Load the project + details this endpoint needs, or answer and exit. */
function listingProject(PDO $pdo, int $projectId): array {
    try {
        $stmt = $pdo->prepare(
            'SELECT d.*, p.projectID, p.projectName, p.slug, p.releaseDate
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
    return $row;
}

/** Require the gitignored config that holds the frenikadevon token. */
function listingConfig(): void {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) {
        http_response_code(500);
        echo json_encode(['error' => 'config/integrations.php is missing on this server. '
                                   . 'It holds the frenikadevon API token and is not in version control — upload it.']);
        exit;
    }
    require_once $integrations;
}

/**
 * Call frenikadevon's puzzle-api.php.
 * Returns [$decodedBody|null, $httpStatus, $curlError].
 */
function listingCall(string $method, string $url, ?array $payload): array {
    if (!function_exists('curl_init')) {
        return [null, 0, 'PHP cURL is not available on this server'];
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN,
        ],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => defined('FRENIKADEVON_TIMEOUT') ? FRENIKADEVON_TIMEOUT : 10,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opts);

    // GET decorates the form (short, cached); POST is the + button.
    [$body, $error, $status] = outboundExec($ch, $url, $method === 'GET' ? OUTBOUND_DECORATE : OUTBOUND_USER);
    curl_close($ch);

    if ($body === false) {
        return [null, $status, $error];
    }
    return [json_decode((string) $body, true), $status, ''];
}

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId'])
    ? (int) $_GET['projectId']
    : (int) (json_decode(file_get_contents('php://input'), true)['projectId'] ?? 0);

if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

$project = listingProject($pdo, $projectId);
$slug    = strtolower(trim((string) ($project['slug'] ?? '')));
// A project of type Book goes on the Puzzle Book Shelf, the "Puzzle Books"
// section of the same /puzzles page (frenikadevon's shelf "books").
$isBook   = isPuzzleBookType($project['productType'] ?? '');
// An Online Puzzle goes in the Puzzle Desk section of the same page
// (frenikadevon's shelf "desk"), never on the Puzzle Shelf. Its card links to
// its store (/go/shopify/<slug>, deskStore()) with that store's date.
$isDesk   = isDeskType($project['productType'] ?? '');
if ($isDesk) {
    require_once __DIR__ . '/../lib/puzzle-desk.php';
    try { $project = array_merge($project, deskProjectRow($pdo, $projectId) ?: []); } catch (PDOException $e) { /* the d.* row is enough */ }
}
$shelfUrl  = $isBook ? PUZZLE_BOOK_PAGE : ($isDesk ? PUZZLE_DESK_SECTION_PAGE : PUZZLE_LANDING_PAGE);
$shelfName = $isBook ? PUZZLE_BOOK_SHELF : ($isDesk ? PUZZLE_DESK_SHELF : 'puzzles');

// ── GET — the form's status read ─────────────────────────────────────────────
if ($method === 'GET') {
    $out = [
        'projectId' => $projectId,
        'slug'      => $slug,
        'pageUrl'   => $shelfUrl,
        'shelf'     => $shelfName,
        'available' => true,
        'listed'    => false,
        'hasImage'  => false,
        'published' => false,
        'reason'    => null,
    ];

    // The card is found by slug, so without one there is nothing to look up and
    // nothing that could be added. Say so rather than calling out pointlessly.
    if ($slug === '') {
        $out['available'] = false;
        $out['reason']    = 'this project has no slug, and the shelf is matched by slug';
        echo json_encode($out);
        exit;
    }

    listingConfig();
    if (!defined('FRENIKADEVON_PUZZLE_API')) {
        $out['available'] = false;
        $out['reason']    = 'FRENIKADEVON_PUZZLE_API is not set in config/integrations.php';
        echo json_encode($out);
        exit;
    }

    [$remote, $status, $error] = listingCall('GET', FRENIKADEVON_PUZZLE_API . '?slug=' . rawurlencode($slug) . ($shelfName !== 'puzzles' ? '&shelf=' . $shelfName : ''), null);

    if ($remote === null || !is_array($remote)) {
        $out['available'] = false;
        $out['reason']    = $error !== '' ? 'could not reach frenikadevon (' . $error . ')'
                                          : 'frenikadevon returned HTTP ' . $status;
        echo json_encode($out);
        exit;
    }
    if (empty($remote['ok'])) {
        $out['available'] = false;
        $out['reason']    = (string) ($remote['error'] ?? 'frenikadevon returned HTTP ' . $status);
        echo json_encode($out);
        exit;
    }

    $out['listed']      = !empty($remote['listed']);
    $out['hasImage']    = !empty($remote['hasImage']);
    $out['published']   = !empty($remote['published']);
    $out['publishDate'] = $remote['publishDate'] ?? null;
    $out['pageUrl']     = (string) ($remote['pageUrl'] ?? $shelfUrl);
    $out['card']        = $remote['puzzle'] ?? null;
    echo json_encode($out);
    exit;
}

// ── POST — add the card ──────────────────────────────────────────────────────
if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Everything below is a hard error: the + was clicked and is being waited on.
if ($slug === '') {
    http_response_code(422);
    echo json_encode(['error' => 'This project needs a lowercase-hyphenated slug before it can go on the puzzle shelf — the shelf matches cards to projects by slug.']);
    exit;
}
if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
    http_response_code(422);
    echo json_encode(['error' => 'The slug "' . $slug . '" is not lowercase letters, numbers and hyphens, so the shelf cannot store it.']);
    exit;
}

$title = trim((string) $project['projectName']);
// A book links to its Etsy listing (pretty link) or else its Amazon KDP /
// Shopify / TPT link; a puzzle to its Etsy listing, as before.
$link  = $isBook ? puzzleBookStoreLink($project)
       : ($isDesk ? (deskStoreListing($project) === '' ? '' : prettyLinkFor(deskStore($project), $slug))
       : trim((string) ($project['listing'] ?? '')));
$desc  = trim((string) ($project['blurb'] ?? ''));

// Named one at a time rather than as "some fields are missing": each lives in a
// different place on the form, and knowing which one to go and fill in is the
// whole value of the message.
if ($link === '') {
    http_response_code(422);
    echo json_encode(['error' => $isDesk
        ? (deskStore($project) === 'shopify'
            ? 'Add the Shopify link (a Shopify row under eCommerce Platforms with its listing link) and save — the card is a link to it.'
            : 'Add the Etsy Listing and save — the card is a link to it.')
        : ($isBook
        ? 'Add a store link and save (the Etsy listing, or an Amazon KDP / Shopify / TPT row with its link under eCommerce Platforms) — the card is a link to it.'
        : 'Add the Etsy Listing and save — the shelf card is a link to it, so there is nothing to add without one.')]);
    exit;
}
if ($desc === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Add the Blurb and save — it is the description printed on the shelf card.']);
    exit;
}

listingConfig();
if (!defined('FRENIKADEVON_PUZZLE_API')) {
    http_response_code(500);
    echo json_encode(['error' => 'FRENIKADEVON_PUZZLE_API is not set in config/integrations.php on this server.']);
    exit;
}

// releaseDate IS the Etsy release date (see CLAUDE.md on why the column keeps
// its name). It becomes the card's publishDate, so the shelf holds the card
// back until launch day rather than showing an unbuyable product. A project
// with no date yet publishes immediately, which is the shelf's own default.
// A Desk card waits for the STORE's date (deskStoreReleaseDate()), never the
// Combo Puzzle's earlier Patreon open date.
$publish = $isDesk ? deskStoreReleaseDate($project) : trim((string) ($project['releaseDate'] ?? ''));
if ($publish !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $publish)) {
    $publish = substr($publish, 0, 10);   // a DATETIME column would arrive with a time
}

[$remote, $status, $error] = listingCall('POST', FRENIKADEVON_PUZZLE_API, [
    'slug'   => $slug,
    'shelf'  => $shelfName,
    'puzzle' => [
        'title'       => $title,
        'type'        => $isBook ? '' : normalizeEliminationType($project['eliminationType'] ?? ''),
        // The star rating printed under the card's title. Sent as the KEY, not
        // the label or the star count — frenikadevon holds its own copy of both
        // in $PUZZLE_DIFFICULTIES. An unset one is '' over there, which draws no
        // stars at all rather than one, because "ungraded" and "Relaxing" are
        // different claims about a puzzle.
        'difficulty'  => normalizeDifficulty($project['difficulty'] ?? ''),
        'link'        => $link,
        'description' => $desc,
        'publishDate' => $publish,
    ] + puzzleCardFacts($project),
]);

if ($remote === null || !is_array($remote)) {
    http_response_code(502);
    echo json_encode(['error' => $error !== ''
        ? 'Could not reach frenikadevon: ' . $error
        : 'frenikadevon returned HTTP ' . $status . '.']);
    exit;
}

if (empty($remote['ok'])) {
    // Passed through verbatim — that endpoint is first-party, so its message
    // ("already on the shelf", "check file permissions") is the actionable one.
    http_response_code($status >= 400 && $status < 600 ? $status : 502);
    echo json_encode([
        'error'    => (string) ($remote['error'] ?? 'frenikadevon returned HTTP ' . $status),
        // A 409 still tells us the true state, so the form can repaint itself
        // as "listed" instead of leaving a + that will never work.
        'listed'   => !empty($remote['listed']),
        'hasImage' => !empty($remote['hasImage']),
    ]);
    exit;
}

// ── The card is live: NOW the campaign links are honest ──────────────────────
//
// This is the moment they become worth having. /puzzles has always existed, but
// until this POST succeeded THIS puzzle was not on it — a tagged link handed out
// before now would have sent people to a shelf without the product on it. That
// is why generation moved here from the save path in api/details.php.
//
// The launch playbook's UTM task cannot be done retroactively (skip it and "best
// post by clicks" is permanently unavailable in the retro), so this happens
// automatically rather than waiting for another button press.
//
// Best-effort, unlike the POST above: the card IS on the shelf now, and failing
// the whole request over the links would leave the caller thinking the add
// failed and pressing + again — into a 409. The count comes back so the form can
// say what happened, and Create UTM Links is still there if it was 0.
$utmGenerated = 0;
$utmError     = null;
try {
    // Not for an Online Puzzle: its landing page is the Desk itself.
    if (!$isDesk) $utmGenerated = generateUtmLinks($pdo, $projectId, $shelfUrl, $slug);
} catch (PDOException $e) {
    $utmError = errorDetail($e);
}

echo json_encode([
    'ok'          => true,
    'projectId'   => $projectId,
    'slug'        => $slug,
    'listed'      => true,
    'added'       => !empty($remote['added']),
    'utmGenerated' => $utmGenerated,
    'utmError'     => $utmError,
    'links'        => $utmGenerated > 0 ? fetchUtmLinks($pdo, $projectId) : [],
    // Always false on a fresh card: no thumbnail is sent, and the form keeps
    // showing the "needs an image" marker until one is uploaded in the admin.
    'hasImage'    => !empty($remote['hasImage']),
    'published'   => !empty($remote['published']),
    'publishDate' => $remote['publishDate'] ?? null,
    'pageUrl'     => (string) ($remote['pageUrl'] ?? $shelfUrl),
    'card'        => $remote['puzzle'] ?? null,
]);

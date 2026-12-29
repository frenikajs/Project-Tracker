<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';            // isEliminationPuzzleType() / canonicalProductType()
require_once __DIR__ . '/../config/pretty-links.php';   // prettyLinkFor()
require_once __DIR__ . '/../config/puzzle-vault.php';   // PUZZLE_LANDING_PAGE, normalizeEliminationType(), normalizeDifficulty()
require_once __DIR__ . '/../lib/project-images.php';
require_once __DIR__ . '/../lib/utm.php';               // generateUtmLinks()
require_once __DIR__ . '/../lib/outbound.php';          // outboundExec() — cap, cool-down

header('Content-Type: application/json');

// ── /api/site-sync.php — publish this project to the public sites on SAVE ────
//
//   POST {projectId: 12}                 every Save: the words, link and dates
//   POST {projectId: 12, images: true}   the Update Image button: the pictures too
//
// Called by js/project-form.js after every successful Save, so one Save is the whole job: the owner never presses a second
// button to get a puzzle onto /puzzles, hello and experiences.frenikadevon.com.
//
// Posts the project's CURRENT state to frenikadevon's catalog-sync-api.php,
// which upserts it (this tracker wins over hand edits there, by the owner's
// choice) — a puzzle's /puzzles shelf card plus the catalog every other page
// reads. RELEASE DATES ARE NOT ACTED ON HERE: the item goes over with its Etsy
// release date and each page decides at render time whether it is out yet, so
// a future date goes live on the day with no scheduled job.
//
// Only elimination puzzles and the mystery types are synced; any other type
// answers {synced:false, skipped:…}. A project missing something the public card
// needs answers {synced:false, needs:[…]} — not an error, because the save
// itself succeeded and a half-finished project is normal. BEST-EFFORT like
// api/marketing-sync.php: the form shows the outcome as a toast and never fails
// the save over it.
//
// Sends, all from fields the project already has:
//     title        ← Projects.projectName
//     description  ← Details.blurb
//     link         ← /go/etsy/<slug> — the pretty link, so a relisted product
//                    needs no resync to keep working. A mystery sold only on
//                    Shopify sends /go/shopify/<slug> (mysteryStore()).
//     releaseDate  ← Projects.releaseDate (the Etsy date, as the shelf uses);
//                    a Shopify mystery's is its Shopify row's date, when set
//     type, difficulty (puzzles only)
//     images       ← the `square` (hello tile) and `poster` (shelf, 4:5) cuts
//                    from config/project-images.php, when uploaded. ONLY for
//                    Update Image, or when the site has no picture of this
//                    project yet: a Save never re-sends one (2026-12-29)

// The mystery product types (sql/031's Mystery family). Matched after
// canonicalProductType(), so a renamed type still syncs.
const SITE_SYNC_MYSTERY_TYPES = ['Printable Mystery', 'Online Mystery', 'Interactive Mystery', 'Combo Mystery'];

function syncOut(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') syncOut(['error' => 'Method not allowed'], 405);
$input      = json_decode(file_get_contents('php://input'), true) ?: [];
$projectId  = (int) ($input['projectId'] ?? 0);
$withImages = !empty($input['images']);   // the Update Image button
if ($projectId <= 0) syncOut(['error' => 'projectId is required'], 400);

try {
    $stmt = $pdo->prepare(
        'SELECT p.projectID, p.projectName, p.slug, p.releaseDate, d.*
           FROM Projects p
           LEFT JOIN Details d ON d.projectID = p.projectID
          WHERE p.projectID = ?'
    );
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();
} catch (PDOException $e) {
    syncOut(['error' => 'Failed to load the project'], 500);
}
if (!$project) syncOut(['error' => 'Project not found'], 404);

// Free gift page + /mystery shelf (sql/038). A mystery TYPE is always on the
// /mystery shelf (2026-12-28); the flag only lists a Simply Creative Games
// project of another type (below). Read tolerantly: before that
// migration the columns are simply absent from d.*.
$freeOn       = in_array($project['freeOn'] ?? '', ['puzzles', 'mystery'], true) ? $project['freeOn'] : '';
$mysteryShelf = !empty($project['mysteryShelf']);

$type = canonicalProductType($project['productType'] ?? '');
// A puzzle book is a 'puzzle' to the catalog, on the Puzzle Book Shelf
// (shelf "books", the "Puzzle Books" section of /puzzles) and published on
// every Save like an elimination puzzle. Its card links to the Etsy listing,
// or else its Amazon KDP / Shopify / TPT link (puzzleBookStoreLink()).
$isBook = isPuzzleBookType($type);
$kind = (isEliminationPuzzleType($type) || $isBook) ? 'puzzle'
      : (in_array($type, SITE_SYNC_MYSTERY_TYPES, true) ? 'mystery' : '');
// The product line offers a shelf too (SHELF_PRODUCT_LINES in config/registry.php).
// A Simply Creative Games project someone put on the /mystery shelf publishes as
// a mystery whatever its type. A Simply Creative Puzzles project of another type
// is NOT auto-published here: its card goes on through the + (api/puzzle-listing.php),
// so a Save never lists a product nobody chose to list.
if ($kind === '' && $mysteryShelf) {
    try {
        require_once __DIR__ . '/../lib/registry.php';
        if (schemaHasColumn($pdo, 'Projects', 'channelID')) {
            $cs = $pdo->prepare('SELECT c.slug FROM Projects p JOIN Channels c ON c.channelID = p.channelID WHERE p.projectID = ?');
            $cs->execute([$projectId]);
            if (shelfForProductLine((string)$cs->fetchColumn()) === 'mystery') $kind = 'mystery';
        }
    } catch (Throwable $e) { /* no registry: type alone decides, as before */ }
}

// AN ONLINE PUZZLE IS PLAYED ON THE PUZZLE DESK (isDeskType(), lib/puzzle-desk.php)
// and its /puzzles card goes in the Puzzle Desk section (shelf "desk",
// #puzzle-desk), never on the Puzzle Shelf. Two things happen on every Save:
//   1. the Desk case, once the + on the form's Desk row has listed it, gets the
//      synced fields re-copied (name, blurb, store link, release date,
//      difficulty, elimination type), so the tracker wins over a hand edit;
//   2. the card is published to the Desk section of /puzzles below, linking to
//      the store (/go/shopify/<slug>, deskStore()) with the store's date.
// Both best-effort; a Desk problem is reported beside the /puzzles result.
$isDesk = isDeskType($project['productType'] ?? '');
$desk   = null;   // the Desk case outcome, reported back as `desk`
if ($isDesk) {
    require_once __DIR__ . '/../lib/linked-db.php';
    require_once __DIR__ . '/../lib/puzzle-desk.php';
    try {
        // The Desk's own row adds the Shopify row's date and link (deskProjectRow()).
        $project = array_merge($project, deskProjectRow($pdo, $projectId) ?: []);
        $vault = linkedDb('puzzle');
        $code  = deskCodeOf($project);   // a Combo Puzzle: its Desk Code
        $row   = deskCaseForCode($vault, $code);
        $state = deskCaseState($row);
        $fields = deskListingFields($project, $projectId);
        // Live on the Desk already (made live in the Desk admin): link it
        // here, then copy the fields as for any listed case.
        if (deskCaseAdoptable($state, deskListingNeeds($project, $state, $code))) {
            deskStampTracker($vault, (int) $row['id'], $fields['tracker']);
            $state = deskCaseState(deskCaseForCode($vault, $code));
        }
        if (!$state['listed']) {
            $desk = ['synced' => false, 'skipped' => 'Not on the Puzzle Desk yet — the + on its row lists it.'];
        } elseif (!$state['valid']) {
            $desk = ['synced' => false, 'needs' => [deskListingNeeds($project, $state, $code)[0] ?? 'a valid playable case']];
        } elseif ($fields['etsy_url'] === '' || $fields['blurb'] === '') {
            $desk = ['synced' => false, 'needs' => array_values(array_filter([
                $fields['etsy_url'] === '' ? 'a slug' : null, $fields['blurb'] === '' ? 'the Blurb' : null]))];
        } else {
            deskWriteListing($vault, (int) $row['id'], $fields, false);
            $desk = ['synced' => true,
                     'released' => $fields['release_date'] === '' || $fields['release_date'] <= deskToday(),
                     'releaseDate' => $fields['release_date']];
        }
    } catch (Throwable $e) {
        $desk = ['synced' => false, 'error' => 'the Puzzle Desk could not be updated ('
            . (linkedDbConfigured('puzzle') ? 'the Puzzles database did not answer' : 'no Puzzles database settings') . ')'];
    }
    $kind = 'puzzle';
}
if ($kind === '') syncOut(['ok' => true, 'synced' => false, 'skipped' => 'Only elimination puzzles, puzzle books and mysteries are published to the sites.']);

$slug  = strtolower(trim((string) ($project['slug'] ?? '')));
$blurb = trim((string) ($project['blurb'] ?? ''));
$bookStore = $isBook ? puzzleBookStore($project) : ['link' => '', 'store' => ''];
$bookLink  = $bookStore['link'];
$mStore    = $kind === 'mystery' ? mysteryStore($project) : '';   // 'etsy' | 'shopify' | ''
$needs = [];
if ($slug === '' || !preg_match('/^[a-z0-9-]+$/', $slug)) $needs[] = 'a slug';
// A freebie is given away by email, so it has no Etsy listing to link to.
if ($isBook) {
    if ($bookLink === '') $needs[] = 'a store link (the Etsy listing, or an Amazon KDP / Shopify / TPT link under eCommerce Platforms)';
} elseif ($isDesk) {
    if ($freeOn === '' && deskStoreListing($project) === '') {
        $needs[] = deskStore($project) === 'shopify' ? 'the Shopify link (under eCommerce Platforms)' : 'the Etsy Listing';
    }
} elseif ($kind === 'mystery') {
    if ($freeOn === '' && $mStore === '') $needs[] = MYSTERY_STORE_NEED;
} elseif ($freeOn === '' && trim((string) ($project['listing'] ?? '')) === '') $needs[] = 'the Etsy Listing';
if ($blurb === '')                                         $needs[] = 'the Blurb';
if ($needs) syncOut(['ok' => true, 'synced' => false, 'kind' => $kind, 'needs' => $needs, 'desk' => $desk]);

$integrations = __DIR__ . '/../config/integrations.php';
if (!is_file($integrations)) syncOut(['ok' => false, 'synced' => false, 'error' => 'config/integrations.php is missing on this server — upload it.'], 500);
require_once $integrations;
$api = defined('FRENIKADEVON_CATALOG_SYNC_API') ? FRENIKADEVON_CATALOG_SYNC_API : 'https://frenikadevon.com/catalog-sync-api.php';

// The card waits for the STORE's date, even when a Combo Puzzle's case opens
// on the Desk a week earlier for Patreons (deskCaseOpenDate()).
$release = $isDesk ? deskStoreReleaseDate($project)
                  : substr(trim((string) ($project['releaseDate'] ?? '')), 0, 10);
$deskStore = $isDesk ? deskStore($project) : '';
if ($mStore === 'shopify') {
    // The Shopify row's own date (ProductPlatforms), else the project's.
    require_once __DIR__ . '/../lib/puzzle-desk.php';   // deskProjectRow()
    try { $shopifyDate = substr(trim((string) (deskProjectRow($pdo, $projectId)['shopifyDate'] ?? '')), 0, 10); }
    catch (Throwable $e) { syncOut(['ok' => false, 'synced' => false, 'error' => 'the Shopify release date could not be read'], 500); }
    if ($shopifyDate !== '') $release = $shopifyDate;
}
// Both cuts for every kind: the square for hello, the 4:5 poster for the
// /puzzles and /mystery shelves and the free-gift art. The site keeps the
// pictures it has when none are sent.
$imagePaths = array_filter(array_combine(['square', 'poster'],
    array_map(fn($size) => projectImagePath($projectId, $size), ['square', 'poster'])), 'is_file');
$readImages = fn() => (object) array_map(fn($p) => ['data' => base64_encode((string) file_get_contents($p))], $imagePaths);

$payload = [
    'slug' => $slug,
    'kind' => $kind,
    // Which /puzzles shelf: frenikadevon's PUZZLE_SHELVES ("books" or the default).
    'shelf' => $isBook ? PUZZLE_BOOK_SHELF : ($isDesk ? PUZZLE_DESK_SHELF : 'puzzles'),
    'item' => [
        'title'       => trim((string) $project['projectName']),
        'description' => $blurb,
        'link'        => $isBook ? $bookLink
                       : ($isDesk ? (deskStoreListing($project) === '' ? '' : prettyLinkFor($deskStore, $slug))
                       : ($kind === 'mystery' ? ($mStore === '' ? '' : prettyLinkFor($mStore, $slug))
                       : ($freeOn !== '' && trim((string) ($project['listing'] ?? '')) === '' ? '' : prettyLinkFor('etsy', $slug)))),
        'freeOn'       => $freeOn,         // '' | 'puzzles' | 'mystery'
        'mysteryShelf' => $kind === 'mystery' && $freeOn === '',
        'theme'        => trim((string) ($project['theme'] ?? '')),
        'releaseDate' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $release) ? $release : '',
        'type'        => $kind === 'puzzle' && !$isBook ? normalizeEliminationType($project['eliminationType'] ?? '') : '',
        'difficulty'  => $kind === 'puzzle' ? normalizeDifficulty($project['difficulty'] ?? '') : '',
        // The hello featured tile's button: "Get the <productType> on <store>".
        'productType' => $type,
        'store'       => $isBook ? $bookStore['store'] : STORE_BUTTON_NAMES[$isDesk ? $deskStore : ($mStore ?: 'etsy')],
    ],
    'images' => $withImages ? $readImages() : (object) [],
];

$send = function (array $payload) use ($api, $withImages) {
    $ch = curl_init($api);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => count((array) $payload['images']) ? 30 : 15,
    ]);
    // A Save is best-effort: skipped while frenikadevon is struggling. The button always tries.
    $answer = outboundExec($ch, $api, $withImages ? OUTBOUND_USER : OUTBOUND_BACKGROUND);
    curl_close($ch);
    return $answer;
};
[$body, $error, $status] = $send($payload);

$remote = $body === false ? null : json_decode((string) $body, true);
if (!is_array($remote) || empty($remote['ok'])) {
    syncOut(['ok' => false, 'synced' => false, 'desk' => $desk, 'error' => is_array($remote) && isset($remote['error'])
        ? 'frenikadevon: ' . $remote['error']
        : ($error !== '' ? 'Could not reach frenikadevon: ' . $error : 'frenikadevon returned HTTP ' . $status)], 502);
}

// The site has no picture of this project yet (a new card): give it its first
// one, so it is never blank. After that only Update Image sends pictures.
$hasImage = $withImages ? (bool) $imagePaths : !empty($remote['hasSquare']);
if (!$withImages && $imagePaths && isset($remote['hasSquare']) && !$remote['hasSquare']) {
    [$body] = $send(['images' => $readImages()] + $payload);
    $hasImage = !empty(json_decode((string) $body, true)['ok']);
}

// A puzzle's campaign links become honest the moment its card first lands on
// the shelf — the same moment api/puzzle-listing.php builds them for the +.
$utm = 0;
// Not for an Online Puzzle: its landing page is the Desk itself (PUZZLE_DESK_PAGE).
if ($kind === 'puzzle' && !$isDesk && !empty($remote['added'])) {
    try { $utm = generateUtmLinks($pdo, $projectId, $isBook ? PUZZLE_BOOK_PAGE : PUZZLE_LANDING_PAGE, $slug); } catch (PDOException $e) { $utm = 0; }
}

syncOut([
    'ok'          => true,
    'synced'      => true,
    'kind'        => $kind,
    'added'       => !empty($remote['added']),
    'released'    => !empty($remote['released']),
    'releaseDate' => (string) ($remote['releaseDate'] ?? ''),
    'freeOn'      => $freeOn,
    'mysteryShelf' => $kind === 'mystery' && $freeOn === '',
    'hasImage'    => $hasImage,
    'utmGenerated' => $utm,
    'shelf'       => $isBook ? PUZZLE_BOOK_SHELF : ($isDesk ? PUZZLE_DESK_SHELF : 'puzzles'),
    'desk'        => $desk,
]);

<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/pretty-links.php';   // prettyLinkFor() / PRETTY_LINK_CHANNELS
require_once __DIR__ . '/../lib/project-images.php';
require_once __DIR__ . '/../lib/outbound.php';        // outboundExec() — cap, cool-down, cache

header('Content-Type: application/json');

// ── /api/hello-quick-cards.php — the 📱 Add to Quick Cards button ────────────
//
//   GET    ?projectId=12          is this project on hello's Quick Cards?
//   POST   {projectId:12}         add it (or refresh it: new blurb / image)
//   POST   {projectId:12, refresh:true}   every Save: refresh blurb + link if
//                                 it is already on the cards (never adds one)
//   DELETE ?projectId=12          take it off
//
// The Quick Cards are the phone-only row of small cards at the top of
// hello.frenikadevon.com, held in frenikadevon's offerings-data.json and written
// by its quick-cards-api.php. A card is ONLY:
//     image  ← this project's `square` cut (config/project-images.php)
//     text   ← Details.shortBlurb (sql/039, up to 75 characters)
//     link   ← the first eCommerce Platforms row with a link: the pretty
//              /go/etsy|patreon/<slug> link for Etsy / Patreon (so a later
//              listing fix follows through), another store's own listing URL.
//              Without the registry: Etsy, then Patreon.
//              A SPECIAL project (Details.isSpecial) links to its Special Page
//              instead, when that field holds a real link.
// plus the matching release date (Etsy or Patreon), which frenikadevon uses to
// hold the card back until that day.
//
// Same outbound shape and token as api/hello-featured.php. GET is best-effort
// (it decorates a form); POST and DELETE are not (a button was pressed), and
// the remote message is passed through verbatim.

const QUICK_CARD_BLURB_MAX = 75;

function quickCardsConfig(): string {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) {
        http_response_code(500);
        echo json_encode(['error' => 'config/integrations.php is missing on this server. '
                                   . 'It holds the frenikadevon API token and is not in version control — upload it.']);
        exit;
    }
    require_once $integrations;
    // The endpoint's address is not a secret, so a live integrations.php older
    // than this feature falls back rather than fails.
    return defined('FRENIKADEVON_QUICK_CARDS_API') ? FRENIKADEVON_QUICK_CARDS_API : 'https://frenikadevon.com/quick-cards-api.php';
}

/** Call frenikadevon's quick-cards-api.php. Returns [$decodedBody|null, $httpStatus, $curlError]. */
function quickCardsCall(string $method, string $url, ?array $payload, ?string $mode = null): array {
    if (!function_exists('curl_init')) return [null, 0, 'PHP cURL is not available on this server'];
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => $method === 'POST' ? 30 : (defined('FRENIKADEVON_TIMEOUT') ? FRENIKADEVON_TIMEOUT : 10),
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } elseif ($method === 'DELETE') {
        $opts[CURLOPT_CUSTOMREQUEST] = 'DELETE';
    }
    curl_setopt_array($ch, $opts);
    // GET decorates the form; POST/DELETE are a button. A Save-time refresh
    // passes OUTBOUND_BACKGROUND, so it skips a host that is struggling.
    $mode = $mode ?? ($method === 'GET' ? OUTBOUND_DECORATE : OUTBOUND_USER);
    [$body, $error, $status] = outboundExec($ch, $url, $mode);
    curl_close($ch);
    if ($body === false) return [null, $status, $error];
    return [json_decode((string) $body, true), $status, ''];
}

function quickCardsRemoteError($remote, int $status, string $error): string {
    if (is_array($remote) && isset($remote['error'])) return (string) $remote['error'];
    return $error !== '' ? 'Could not reach frenikadevon: ' . $error : 'frenikadevon returned HTTP ' . $status . '.';
}

$method    = $_SERVER['REQUEST_METHOD'];
$input     = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$projectId = (int) ($_GET['projectId'] ?? $input['projectId'] ?? 0);
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

try {
    $stmt = $pdo->prepare(
        'SELECT p.projectID, p.projectName, p.slug, p.releaseDate, p.patreonReleaseDate, d.*
           FROM Projects p
           LEFT JOIN Details d ON d.projectID = p.projectID
          WHERE p.projectID = ?'
    );
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load the project']);
    exit;
}
if (!$project) {
    http_response_code(404);
    echo json_encode(['error' => 'Project not found']);
    exit;
}
$slug = strtolower(trim((string) ($project['slug'] ?? '')));
$api  = quickCardsConfig();

// ── GET — is it on the cards? ────────────────────────────────────────────────
if ($method === 'GET') {
    if ($slug === '' || !preg_match('/^[a-z0-9-]+$/', $slug)) {
        echo json_encode(['available' => true, 'onCards' => false, 'reason' => null]);
        exit;
    }
    [$remote, $status, $error] = quickCardsCall('GET', $api . '?slug=' . rawurlencode($slug), null);
    if (!is_array($remote) || empty($remote['ok'])) {
        echo json_encode(['available' => false, 'onCards' => false, 'reason' => quickCardsRemoteError($remote, $status, $error)]);
        exit;
    }
    echo json_encode(['available' => true, 'onCards' => !empty($remote['onCards']), 'count' => (int) ($remote['count'] ?? 0),
                      'pageUrl' => (string) ($remote['pageUrl'] ?? 'https://hello.frenikadevon.com')]);
    exit;
}

if ($slug === '' || !preg_match('/^[a-z0-9-]+$/', $slug)) {
    // No slug = no card keyed to it, so a Save-time refresh has nothing to do.
    if (!empty($input['refresh'])) { echo json_encode(['ok' => true, 'skipped' => true, 'reason' => 'no slug']); exit; }
    http_response_code(422);
    echo json_encode(['error' => 'This project needs a lowercase-hyphenated slug first — the card links to its /go/<channel>/<slug> pretty link.']);
    exit;
}

// ── DELETE — take it off ─────────────────────────────────────────────────────
if ($method === 'DELETE') {
    [$remote, $status, $error] = quickCardsCall('DELETE', $api . '?slug=' . rawurlencode($slug), null);
    if (!is_array($remote) || empty($remote['ok'])) {
        http_response_code(502);
        echo json_encode(['error' => quickCardsRemoteError($remote, $status, $error)]);
        exit;
    }
    echo json_encode(['ok' => true, 'onCards' => false]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// ── POST — add / refresh ─────────────────────────────────────────────────────
//
//   {projectId}                  the button: add, or refresh blurb + link + image
//   {projectId, refresh: true}   every Save (js/project-form.js): refresh the
//                                card's blurb + link ONLY if it is already on
//                                the cards; never adds one, never re-sends the
//                                image (the site keeps the one it has)
//   {projectId, refresh: true, image: true}   Update Image: the same, with it
$refresh   = !empty($input['refresh']);
$withImage = !$refresh || !empty($input['image']);
$mode      = $withImage ? OUTBOUND_USER : OUTBOUND_BACKGROUND;   // a button always tries

/** Answer a Save-time refresh that had nothing to do. Not an error: the save itself succeeded. */
function quickCardsSkip(string $reason): void {
    echo json_encode(['ok' => true, 'skipped' => true, 'reason' => $reason]);
    exit;
}

if ($refresh) {
    [$remote, $status, $error] = quickCardsCall('GET', $api . '?slug=' . rawurlencode($slug), null, $mode);
    if (!is_array($remote) || empty($remote['ok'])) {
        http_response_code(502);
        echo json_encode(['error' => quickCardsRemoteError($remote, $status, $error)]);
        exit;
    }
    if (empty($remote['onCards'])) quickCardsSkip('not on the Quick Cards');
}

/** Fail the button with a message naming the field to fill; a Save-time refresh just reports it. */
function quickCardsNeeds(bool $refresh, string $message): void {
    if ($refresh) {
        echo json_encode(['ok' => true, 'skipped' => true, 'onCards' => true, 'needs' => $message]);
        exit;
    }
    http_response_code(422);
    echo json_encode(['error' => $message]);
    exit;
}

$shortBlurb = trim(preg_replace('/\s+/u', ' ', (string) ($project['shortBlurb'] ?? '')));
if ($shortBlurb === '') quickCardsNeeds($refresh, 'Add the Short Blurb and save — it is the only text on a Quick Card.');
if (mb_strlen($shortBlurb) > QUICK_CARD_BLURB_MAX) {
    quickCardsNeeds($refresh, 'The Short Blurb is longer than ' . QUICK_CARD_BLURB_MAX . ' characters — shorten it and save.');
}

// A SPECIAL project (Details.isSpecial) links to its own Special Page, the one
// place it is sold or given away from. That field also takes plain notes, so
// only a real link counts: an http(s) URL, or a root-relative path on
// frenikadevon.com ("/thankful"). Anything else falls back to the listing.
$specialUrl = '';
if (!empty($project['isSpecial'])) {
    $page = trim((string) ($project['specialPage'] ?? ''));
    if (preg_match('#^https?://\S+$#i', $page))      $specialUrl = $page;
    elseif (preg_match('#^/[^/\s]\S*$#', $page))     $specialUrl = 'https://www.frenikadevon.com' . $page;
}

// The store link: the FIRST row under the form's eCommerce Platforms (platform
// order, registryStoreRows()) that has a link. An Etsy or Patreon row links to
// its pretty /go/<channel>/<slug> link; any other store (Amazon KDP, Shopify,
// TPT ...) to its own listing link, which must be http(s), and its row's date
// is the release date the card waits for. Without the registry, or with no row
// holding a link, it falls back to Etsy, then Patreon, as before.
// For a special page the channel only picks the release date.
$channel = null;
$storeUrl = '';
$releaseDate = '';
try {
    require_once __DIR__ . '/../lib/registry.php';
    foreach (registryStoreRows($pdo, ['projectID' => $projectId] + $project) as $r) {
        $link = trim((string) ($r['listingUrl'] ?? ''));
        if ($link === '') continue;
        $slugKey = (string) ($r['slug'] ?? '');
        if ($slugKey === 'etsy' || $slugKey === 'patreon') { $channel = $slugKey; break; }
        if (!preg_match('#^https?://\S+$#i', $link)) continue;
        $key         = STORE_PLATFORM_KEYS[$slugKey] ?? preg_replace('/[^a-z]/', '', strtolower($slugKey));
        $channel     = $key !== '' ? $key : 'store';
        $storeUrl    = $link;
        $releaseDate = (string) ($r['plannedDate'] ?? '');
        break;
    }
} catch (Throwable $e) {
    $channel = null; $storeUrl = '';   // registry unreadable: the old rule below
}
if ($channel === null) {
    foreach (['etsy', 'patreon'] as $c) {
        $column = prettyLinkColumn($c);
        if ($column !== null && trim((string) ($project[$column] ?? '')) !== '') { $channel = $c; break; }
    }
}
if ($channel === null && $specialUrl === '') {
    quickCardsNeeds($refresh, !empty($project['isSpecial'])
        ? 'Add the Special Page (a full https:// link) or a listing link under eCommerce Platforms and save — the card links to it.'
        : 'Add a listing link under eCommerce Platforms (Etsy, Patreon, Amazon KDP …) and save — the card links to it.');
}
if ($storeUrl === '') {
    $releaseDate = $channel === 'patreon' ? ($project['patreonReleaseDate'] ?? '') : ($project['releaseDate'] ?? '');
}

$payload = [
    'slug'        => $slug,
    'title'       => trim((string) $project['projectName']),
    'blurb'       => $shortBlurb,
    'url'         => $specialUrl !== '' ? $specialUrl : ($storeUrl !== '' ? $storeUrl : prettyLinkFor($channel, $slug)),
    'channel'     => $specialUrl !== '' ? 'special' : $channel,
    'releaseDate' => (string) $releaseDate,
];
if ($withImage) {
    $imagePath = projectImagePath($projectId, 'square');
    if (!is_file($imagePath)) quickCardsNeeds($refresh, 'Upload this project’s Product Image first — the Quick Card uses its square size.');
    $payload['image'] = ['data' => base64_encode((string) file_get_contents($imagePath))];
}

[$remote, $status, $error] = quickCardsCall('POST', $api, $payload, $mode);
if (!is_array($remote) || empty($remote['ok'])) {
    http_response_code(is_array($remote) && $status >= 400 && $status < 600 ? $status : 502);
    echo json_encode(['error' => quickCardsRemoteError($remote, $status, $error)]);
    exit;
}

echo json_encode([
    'ok'      => true,
    'onCards' => true,
    'added'   => !empty($remote['added']),
    'refreshed' => $refresh,
    'channel' => $payload['channel'],
    'url'     => $payload['url'],
    'pageUrl' => (string) ($remote['pageUrl'] ?? 'https://hello.frenikadevon.com'),
]);

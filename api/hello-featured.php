<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/pretty-links.php';   // prettyLinkFor() / PRETTY_LINK_CHANNELS
require_once __DIR__ . '/../lib/project-images.php';
require_once __DIR__ . '/../lib/outbound.php';        // outboundExec() — cap, cool-down, cache

header('Content-Type: application/json');

// ── /api/hello-featured.php — the ⭐ Feature on hello button ──────────────────
//
//   GET  ?projectId=12                       is this project the one featured?
//   POST {projectId:12, channel:"etsy"}      PIN it as the featured product
//   DELETE                                   unpin (back to the automatic pick)
//
// Normally the tile picks itself — the newest released puzzle or mystery that
// api/site-sync.php has published — so this endpoint is only for overriding it.
//
// The featured tile at the top of hello.frenikadevon.com is ONE slot, held in
// frenikadevon's offerings-data.json and written by its featured-api.php. A
// POST here REPLACES whatever is there (frenikadevon keeps the one it displaces
// so it can be restored from offerings-admin.php).
//
// Built entirely from what this project already holds — nothing typed twice:
//     title        ← Projects.projectName
//     description  ← Details.blurb
//     link         ← the pretty /go/<channel>/<slug> link, NOT the raw listing,
//                    so fixing a listing URL here later fixes the tile too
//     image        ← this project's `square` image (config/project-images.php)
//
// Same outbound shape and the same token as api/puzzle-listing.php and
// api/landing-page.php. GET is best-effort (it decorates a form); POST is not
// (the button was pressed and someone is waiting), and the remote message is
// passed through verbatim.

const FEATURED_BUTTON_LABELS = [
    'etsy'    => 'Shop It on Etsy',
    'patreon' => 'Get It on Patreon',
];

function featuredConfig(): string {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) {
        http_response_code(500);
        echo json_encode(['error' => 'config/integrations.php is missing on this server. '
                                   . 'It holds the frenikadevon API token and is not in version control — upload it.']);
        exit;
    }
    require_once $integrations;
    // A live integrations.php older than this feature has no URL for it; the
    // endpoint's address is not a secret, so fall back rather than fail.
    return defined('FRENIKADEVON_FEATURED_API') ? FRENIKADEVON_FEATURED_API : 'https://frenikadevon.com/featured-api.php';
}

/** Call frenikadevon's featured-api.php. Returns [$decodedBody|null, $httpStatus, $curlError]. */
function featuredCall(string $method, string $url, ?array $payload): array {
    if (!function_exists('curl_init')) return [null, 0, 'PHP cURL is not available on this server'];
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_CONNECTTIMEOUT => 5,
        // POST carries the image, so it gets a little longer than the others.
        CURLOPT_TIMEOUT        => $method === 'POST' ? 30 : (defined('FRENIKADEVON_TIMEOUT') ? FRENIKADEVON_TIMEOUT : 10),
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } elseif ($method === 'DELETE') {
        $opts[CURLOPT_CUSTOMREQUEST] = 'DELETE';
    }
    curl_setopt_array($ch, $opts);
    // GET only decorates the form (short, cached); a pin/unpin was clicked.
    [$body, $error, $status] = outboundExec($ch, $url, $method === 'GET' ? OUTBOUND_DECORATE : OUTBOUND_USER);
    curl_close($ch);
    if ($body === false) return [null, $status, $error];
    return [json_decode((string) $body, true), $status, ''];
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
        'SELECT p.projectID, p.projectName, p.slug, d.blurb, d.listing, d.patreonListing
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

// ── GET — is it the featured one? ────────────────────────────────────────────
if ($method === 'GET') {
    $out = ['available' => true, 'featured' => false, 'current' => null, 'reason' => null];
    $api = featuredConfig();
    [$remote, $status, $error] = featuredCall('GET', $api, null);
    if (!is_array($remote) || empty($remote['ok'])) {
        $out['available'] = false;
        $out['reason'] = $error !== '' ? 'could not reach frenikadevon (' . $error . ')'
                       : (string) ($remote['error'] ?? 'frenikadevon returned HTTP ' . $status);
        echo json_encode($out);
        exit;
    }
    $out['current']  = ['title' => (string) ($remote['title'] ?? ''), 'slug' => (string) ($remote['slug'] ?? ''),
                        'channel' => (string) ($remote['channel'] ?? ''), 'setAt' => (string) ($remote['setAt'] ?? ''),
                        'pinned' => !empty($remote['pinned']), 'auto' => !empty($remote['auto'])];
    $out['featured'] = $slug !== '' && ($remote['slug'] ?? '') === $slug;
    $out['pageUrl']  = (string) ($remote['pageUrl'] ?? 'https://hello.frenikadevon.com');
    echo json_encode($out);
    exit;
}

// ── DELETE — unpin: the tile goes back to the newest release on its own ──────
if ($method === 'DELETE') {
    [$remote, $status, $error] = featuredCall('DELETE', featuredConfig(), null);
    if (!is_array($remote) || empty($remote['ok'])) {
        http_response_code(502);
        echo json_encode(['error' => is_array($remote) && isset($remote['error']) ? (string) $remote['error']
                                   : ($error !== '' ? 'Could not reach frenikadevon: ' . $error : 'frenikadevon returned HTTP ' . $status)]);
        exit;
    }
    echo json_encode(['ok' => true, 'current' => ['title' => (string) ($remote['title'] ?? ''), 'pinned' => false]]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// ── POST — feature it ────────────────────────────────────────────────────────
// Each check names the one field to go and fill in.
// {projectId, refresh: true} is the Update Image button: send it again only if
// this project is pinned now, keeping the store its button points at.
if (!empty($input['refresh'])) {
    [$now, $status, $error] = featuredCall('GET', featuredConfig(), null);
    if (!is_array($now) || empty($now['ok'])) {
        http_response_code(502);
        echo json_encode(['error' => $error !== '' ? 'Could not reach frenikadevon: ' . $error : 'frenikadevon returned HTTP ' . $status]);
        exit;
    }
    if ($slug === '' || ($now['slug'] ?? '') !== $slug || empty($now['pinned'])) {
        echo json_encode(['ok' => true, 'skipped' => true]);
        exit;
    }
    $input['channel'] = (string) ($now['channel'] ?? '');
}
$channel = strtolower(trim((string) ($input['channel'] ?? '')));
if (!isset(FEATURED_BUTTON_LABELS[$channel])) {
    http_response_code(422);
    echo json_encode(['error' => 'Choose Etsy or Patreon for the button to point at.']);
    exit;
}
if ($slug === '' || !preg_match('/^[a-z0-9-]+$/', $slug)) {
    http_response_code(422);
    echo json_encode(['error' => 'This project needs a lowercase-hyphenated slug first — the featured link is its /go/' . $channel . '/<slug> pretty link.']);
    exit;
}
$column = prettyLinkColumn($channel);
if ($column === null || trim((string) ($project[$column] ?? '')) === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Add the ' . PRETTY_LINK_CHANNELS[$channel]['label'] . ' Listing and save — the featured button links to it.']);
    exit;
}
$blurb = trim((string) ($project['blurb'] ?? ''));
if ($blurb === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Add the Blurb and save — it is the description printed on the featured tile.']);
    exit;
}
$imagePath = projectImagePath($projectId, 'square');
if (!is_file($imagePath)) {
    http_response_code(422);
    echo json_encode(['error' => 'Upload this project’s Product Image first — the featured tile uses its square size.']);
    exit;
}

$api = featuredConfig();
[$remote, $status, $error] = featuredCall('POST', $api, [
    'slug'     => $slug,
    'channel'  => $channel,
    'featured' => [
        'eyebrow'     => 'Featured Right Now',
        'title'       => trim((string) $project['projectName']),
        'description' => $blurb,
        'url'         => prettyLinkFor($channel, $slug),
        'button'      => FEATURED_BUTTON_LABELS[$channel],
    ],
    'image' => ['data' => base64_encode((string) file_get_contents($imagePath))],
]);

if (!is_array($remote)) {
    http_response_code(502);
    echo json_encode(['error' => $error !== '' ? 'Could not reach frenikadevon: ' . $error
                                               : 'frenikadevon returned HTTP ' . $status . '.']);
    exit;
}
if (empty($remote['ok'])) {
    http_response_code($status >= 400 && $status < 600 ? $status : 502);
    echo json_encode(['error' => (string) ($remote['error'] ?? 'frenikadevon returned HTTP ' . $status)]);
    exit;
}

echo json_encode([
    'ok'       => true,
    'featured' => true,
    'replaced' => (string) ($remote['replaced'] ?? ''),
    'current'  => ['title' => (string) ($remote['title'] ?? ''), 'slug' => $slug, 'channel' => $channel,
                   'setAt' => (string) ($remote['setAt'] ?? '')],
    'pageUrl'  => (string) ($remote['pageUrl'] ?? 'https://hello.frenikadevon.com'),
]);

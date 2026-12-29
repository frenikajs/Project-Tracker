<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/utm.php';   // fetchUtmLinks() / generateUtmLinks()
require_once __DIR__ . '/../lib/outbound.php';   // outboundExec() — cap, cool-down
require_once __DIR__ . '/../lib/landing-image.php';   // landingImageSync()

header('Content-Type: application/json');

// ── POST /api/landing-page.php ───────────────────────────────────────────────
// Create a project's landing page on frenikadevon.com from an uploaded
// landing-page JSON, then record the URL and generate the campaign links.
//
//   Body: { "projectId": 12, "page": { …landing-page JSON… } }
//   200:  { "ok": true, "url": "https://frenikadevon.com/<slug>", "links": [...] }
//
// Outbound HTTP + X-Api-Token, the same shape as api/content-sync.php (the
// Puzzles and Priorities syncs instead talk to a second database directly).
// What IS different: this one is NOT best-effort. Those swallow a failure into
// a toast so the import still succeeds; here the user clicked a button and is
// waiting, so a failure is reported and nothing is written locally.

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$integrations = __DIR__ . '/../config/integrations.php';
if (!is_file($integrations)) {
    http_response_code(500);
    echo json_encode(['error' => 'config/integrations.php is missing on this server. '
                               . 'It holds the frenikadevon API token and is not in version control — upload it.']);
    exit;
}
require_once $integrations;

$body       = json_decode(file_get_contents('php://input'), true) ?? [];
$projectId  = (int) ($body['projectId'] ?? 0);
$page       = $body['page'] ?? null;
// Sent by the grid's Import JSON (importOne() in js/main.js) when a bundle
// carries the Landing Page JSON. Two differences from the button: a page that
// already exists on frenikadevon is kept (not an error, never overwritten), and
// a stored Landing Page that is already this slug's own address doesn't block.
$fromImport = !empty($body['fromImport']);

/** https://frenikadevon.com/<slug>: where landing-api.php puts this slug's page. */
function landingAddressFor(string $slug): string {
    $parts = parse_url(FRENIKADEVON_LANDING_API) ?: [];
    $base  = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'frenikadevon.com');
    return $base . '/' . $slug;
}

/** Is $stored the address this slug's page gets (any scheme, www or not, trailing slash)? */
function isOwnLandingAddress(string $stored, string $slug): bool {
    $a = parse_url(trim($stored)) ?: [];
    $b = parse_url(landingAddressFor($slug)) ?: [];
    $host = fn($h) => preg_replace('/^www\./i', '', strtolower((string) $h));
    return isset($a['host']) && $host($a['host']) === $host($b['host'] ?? '')
        && rtrim((string) ($a['path'] ?? ''), '/') === '/' . $slug;
}

if (!$projectId) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}
if (!is_array($page) || !$page) {
    http_response_code(400);
    echo json_encode(['error' => 'A "page" object is required (the landing-page JSON).']);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT projectID, projectName, slug, landingPage FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();

    if (!$project) {
        http_response_code(404);
        echo json_encode(['error' => 'Project not found']);
        exit;
    }

    // The slug names the page: /<slug> on frenikadevon, and the same value the
    // Dropbox folder uses. Prefer the project's; fall back to one in the JSON.
    $slug = trim((string) ($project['slug'] ?? ''));
    if ($slug === '') {
        $slug = trim((string) ($page['slug'] ?? ''));
    }
    if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
        http_response_code(422);
        echo json_encode(['error' => 'This project needs a lowercase-hyphenated slug before a landing page can be created — it becomes the page URL.']);
        exit;
    }

    // The button is hidden once a landing page exists; enforce it here too so
    // a stale tab can't quietly replace a live page. An import may go ahead
    // when the stored value is this slug's own frenikadevon address: an earlier
    // import stored that URL without creating the page, and frenikadevon
    // itself refuses to overwrite a page that does exist.
    $stored = trim((string) ($project['landingPage'] ?? ''));
    if ($stored !== '' && !($fromImport && isOwnLandingAddress($stored, $slug))) {
        http_response_code(409);
        // "and save" matters: the check is against the stored value, so
        // clearing the field without saving still lands here.
        echo json_encode(['error' => $fromImport
            ? 'This project already has a different landing page (' . $stored . '), so the Landing Page JSON was not used.'
            : 'This project already has a landing page. Clear the Landing Page field and save, then try again.']);
        exit;
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load the project', 'detail' => errorDetail($e)]);
    exit;
}

// ── Create the page on frenikadevon.com ──────────────────────────────────────
if (!function_exists('curl_init')) {
    http_response_code(500);
    echo json_encode(['error' => 'PHP cURL is not available on this server, so the landing page cannot be created remotely.']);
    exit;
}

$payload = json_encode(['slug' => $slug, 'page' => $page], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$ch = curl_init(FRENIKADEVON_LANDING_API);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN,
    ],
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT        => defined('FRENIKADEVON_TIMEOUT') ? FRENIKADEVON_TIMEOUT : 10,
]);

[$responseBody, $curlError, $httpStatus] = outboundExec($ch, FRENIKADEVON_LANDING_API, OUTBOUND_USER);
curl_close($ch);

if ($responseBody === false) {
    http_response_code(502);
    echo json_encode(['error' => 'Could not reach the landing-page site: ' . $curlError]);
    exit;
}

$remote = json_decode((string) $responseBody, true);

// An import of a page that is already there: keep it (hand edits in
// landing-admin must survive a re-import) and record its address.
$alreadyThere = false;
if ($fromImport && $httpStatus === 409 && is_array($remote)
    && stripos((string) ($remote['error'] ?? ''), 'already exists') !== false) {
    $remote       = ['ok' => true, 'url' => landingAddressFor($slug), 'created' => false];
    $alreadyThere = true;
}

if (!is_array($remote) || empty($remote['ok'])) {
    // Pass the remote message through — this is a first-party endpoint you own,
    // so its error ("slug already exists", "check folder permissions") is the
    // actionable thing to show, not a leak.
    $message = is_array($remote) && !empty($remote['error'])
        ? (string) $remote['error']
        : 'The landing-page site returned HTTP ' . $httpStatus . '.';
    http_response_code($httpStatus >= 400 && $httpStatus < 600 ? $httpStatus : 502);
    echo json_encode(['error' => $message]);
    exit;
}

$url = trim((string) ($remote['url'] ?? ''));
if ($url === '') {
    http_response_code(502);
    echo json_encode(['error' => 'The landing page was created but no URL came back, so nothing was saved here. Check landing-admin.php.']);
    exit;
}

// ── Record it, and build the campaign links in the same transaction ──────────
try {
    $pdo->beginTransaction();

    $now = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE Projects SET landingPage = ?, lastUpdated = ? WHERE projectID = ?')
        ->execute([mb_substr($url, 0, 500), $now, $projectId]);

    $generated = generateUtmLinks($pdo, $projectId, $url, $slug);

    $pdo->commit();

    // The page shows the project's own image from the start, when it has one.
    // The page exists either way, so a failure here is only a warning.
    $image = landingImageSync($projectId, $url, OUTBOUND_USER);

    echo json_encode([
        'ok'        => true,
        'url'       => $url,
        'slug'      => $slug,
        'created'   => !empty($remote['created']),
        'existed'   => $alreadyThere,
        'generated' => $generated,
        'links'     => fetchUtmLinks($pdo, $projectId),
        'image'     => $image,   // {ok, image, error?} — lib/landing-image.php
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    // The page IS live on the site at this point — say so, so it isn't created twice.
    echo json_encode([
        'error'  => 'The landing page was created at ' . $url
                  . ', but saving it to this project failed. Paste the URL into the Landing Page field manually.',
        'url'    => $url,
        'detail' => errorDetail($e),
    ]);
}

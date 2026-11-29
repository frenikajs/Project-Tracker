<?php
// ============================================================================
// GET /api/registry-feed.php — the registry for the other apps
// (docs/Registry_Spec.md §7).
//
// The third endpoint authenticated by a TOKEN instead of the session, beside
// api/released-projects.php and api/listing-link.php: the callers are servers
// (Content Generator, Priorities, Rainbow Organizer, Metrics, the blog,
// frenikadevon.com, the puzzle apps, Escape-Room, the calculator). It requires
// config/errors.php + config/db.php and pointedly NOT config/auth_check.php, so
// it never starts a session.
//
// One token per consumer (REGISTRY_FEED_TOKENS in the gitignored
// config/integrations.php) so one can be revoked alone; each read is counted in
// RegistryFeedLog so an unused token can be retired. Fails closed on a missing,
// unset or placeholder token. 60 requests a minute per consumer.
//
//   ?resource=all (default) | brands | channels | platforms | accounts |
//             product-types | seasons | holidays | events | giveaways |
//             giveaway-stats | products
//   &from=&to=  (YYYY-MM-DD; events, seasons, holidays, giveaways, giveaway-stats)
//   &giveaway=  (giveaway-stats; one giveaway by slug or id, whatever its dates)
//
// giveaway-stats = each giveaway's status plus its entry-page visits and entries
// by source, asked of frenikadevon.com (lib/giveaway-stats.php; cached 60s).
// `statistics.available` false + `reason` when it could not be asked.
//   &year=      (seasons, holidays)
//   &status=    (products; comma list of Kanban statuses)
//   &app=       (resolve aliases for that consumer: appName)
//
// Every answer carries `version` and an ETag of it; a request sending
// If-None-Match with the current version gets 304 and no body.
//
// Read-only, no personal data, no secrets, no entrant data.
// ============================================================================

require_once __DIR__ . '/../config/errors.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');

function feedFail(int $status, string $message, array $headers = []): void {
    http_response_code($status);
    foreach ($headers as $h) header($h);
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    feedFail(405, 'Method not allowed', ['Allow: GET']);
}

$integrations = __DIR__ . '/../config/integrations.php';
if (!file_exists($integrations)) {
    feedFail(503, 'config/integrations.php is missing on this server. Upload it (it is gitignored) to enable the registry feed.');
}
require_once $integrations;

$tokens = defined('REGISTRY_FEED_TOKENS') && is_array(REGISTRY_FEED_TOKENS) ? REGISTRY_FEED_TOKENS : [];
$usable = array_filter($tokens, fn($t) => is_string($t) && strlen($t) >= 16 && stripos($t, 'CHANGE') !== 0);
if (!$usable) {
    feedFail(503, 'No registry feed tokens are configured (REGISTRY_FEED_TOKENS in config/integrations.php).');
}

$headers  = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$supplied = (string)($headers['x-api-token'] ?? ($_SERVER['HTTP_X_API_TOKEN'] ?? ''));
$consumer = null;
if ($supplied !== '') {
    foreach ($usable as $name => $token) {
        if (hash_equals($token, $supplied)) { $consumer = (string)$name; break; }
    }
}
if ($consumer === null) {
    feedFail(401, 'Invalid or missing X-Api-Token');
}

require_once __DIR__ . '/../lib/registry-feed.php';

if (registryFeedRateLimited($consumer)) {
    feedFail(429, 'Too many requests: the registry feed allows ' . REGISTRY_FEED_RATE . ' a minute per app. Cache the answer (it carries an ETag).', ['Retry-After: 60']);
}

require_once __DIR__ . '/../config/db.php';

$resource = (string)($_GET['resource'] ?? 'all');
if (!in_array($resource, REGISTRY_FEED_RESOURCES, true)) {
    feedFail(400, 'Unknown resource. Use one of: ' . implode(', ', REGISTRY_FEED_RESOURCES) . '.');
}

try {
    if (!registryReady($pdo)) {
        feedFail(503, 'The registry is not set up on this server yet (run sql/049-051 and the seed).');
    }
    registryFeedLog($pdo, $consumer, $resource);

    // The ETag is the registry version plus the query, so a different
    // resource or window never matches another's cached copy. Products,
    // events and giveaways change without a registry write, so their ETag
    // also carries the day (and their content is not cached past it).
    $version = registryVersion($pdo);
    $varies  = in_array($resource, ['products', 'events', 'giveaways', 'giveaway-stats', 'all', 'seasons', 'holidays'], true) ? date('Y-m-d') : '';
    $etag    = '"' . $version . '-' . substr(sha1($resource . '|' . http_build_query($_GET) . '|' . $varies), 0, 12) . '"';
    header('ETag: ' . $etag);
    $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($inm !== '' && ($inm === $etag || $inm === '"' . $version . '"') && !in_array($resource, ['products', 'events', 'giveaways', 'giveaway-stats'], true)) {
        http_response_code(304);
        exit;
    }

    $params = $_GET;
    if (!isset($params['app'])) $params['app'] = $consumer;
    echo json_encode(registryFeedResource($pdo, $resource, $params), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $e) {
    feedFail(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('registry-feed: ' . $e->getMessage());
    feedFail(500, 'The registry feed failed on the server. See the server error log.');
}

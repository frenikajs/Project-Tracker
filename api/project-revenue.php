<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';   // isEscapeRoomType(), canonicalProductType()
require_once __DIR__ . '/../lib/outbound.php'; // outboundExec() — cap, cool-down, cache

header('Content-Type: application/json');

// ── GET /api/project-revenue.php?projectId=N ─────────────────────────────────
// What this project has earned, pulled live from the Metrics app — on Etsy for
// every product type, and from the room's own sales for an Escape Room.
//
//   { "available": true, "revenue": 184.50, "sales": 15, "monthRevenue": 42.00,
//     "month": "2026-08", "firstDay": "…", "lastDay": "…", "currency": "USD" }
//
// Metrics keeps one line per (day, shop, product) in `etsy_project_daily`, and
// its `project_ref` IS this app's Projects.projectID — the id travelled there in
// the first place, via api/released-projects.php filling its product dropdown.
// So this is the return leg of a chain that already ran outward, and neither
// side maintains a mapping table.
//
// ALWAYS 200 WHEN THE PROJECT EXISTS. This decorates the project form the way
// price history does; a Metrics outage, a missing config file or an unapplied
// migration over there must leave somebody editing their project normally. So
// every one of those answers 200 with available:false and a `reason` the panel
// prints, rather than an error the form has to treat as a bug. The exceptions
// are a missing projectId and an unknown project, which are caller mistakes and
// not conditions to degrade around.
//
// No caching, deliberately: yesterday's number shown as today's is worse than a
// one-second wait, and the call is bounded by METRICS_API_TIMEOUT (4s).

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

/** Answer "no numbers, and here's why", without failing the request. */
function revenueUnavailable(int $projectId, string $reason): void {
    echo json_encode([
        'projectId' => $projectId,
        'available' => false,
        'reason'    => $reason,
    ]);
    exit;
}

// The project has to exist here before we go asking another app about it — a
// 404 from Metrics for an id this app never had would be a confusing way to
// find out the id is wrong.
try {
    // d.* rather than named columns, so this still answers for every other
    // type on a database that has not had sql/035 (roomNumber) applied yet.
    $stmt = $pdo->prepare('SELECT d.*, p.projectName, p.releaseDate
                             FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID
                            WHERE p.projectID = ?');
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

// A product with no Etsy release date has never been on Etsy, so it cannot have
// Etsy revenue. This is the same rule api/released-projects.php applies in the
// other direction — it only offers released products as somewhere to attribute
// a sale — so asking about an unreleased one would always be answered with
// zeros. Say why instead: "$0.00" next to a card still in Backlog reads like a
// flop rather than a product that has not launched.
//
// AN ESCAPE ROOM IS ASKED ABOUT BY ROOM #, NOT BY PROJECT ID. It is never on
// Etsy; Metrics files its sales under the room number instead
// (escape_room_daily.room_number), which is Details.roomNumber here — the one
// value the two apps share for a room. So a room without a Room # has nothing
// to look up, and says so rather than showing $0.00.
$isRoom     = isEscapeRoomType(canonicalProductType($project['productType'] ?? null));
$roomNumber = (int) ($project['roomNumber'] ?? 0);

if ($isRoom) {
    if ($roomNumber <= 0) {
        revenueUnavailable($projectId, 'no Room # set — it is the number the Metrics app files this room’s revenue under');
    }
} elseif (trim((string) ($project['releaseDate'] ?? '')) === '') {
    revenueUnavailable($projectId, 'not released on Etsy yet');
}

$integrations = __DIR__ . '/../config/integrations.php';
if (!is_file($integrations)) {
    revenueUnavailable($projectId, 'config/integrations.php is missing on this server — it holds the Metrics API token and is not in version control.');
}
require_once $integrations;

if (!defined('METRICS_API') || !defined('METRICS_API_TOKEN') || METRICS_API_TOKEN === '') {
    revenueUnavailable($projectId, 'the Metrics API is not configured in config/integrations.php');
}
if (!function_exists('curl_init')) {
    revenueUnavailable($projectId, 'PHP cURL is not available on this server');
}

$url = $isRoom
    ? METRICS_API . '?action=room_revenue&room=' . $roomNumber
    : METRICS_API . '?action=project_revenue&project_ref=' . $projectId;
$url .= '&month=' . rawurlencode(date('Y-m'));

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['X-Api-Token: ' . METRICS_API_TOKEN],
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT        => defined('METRICS_API_TIMEOUT') ? METRICS_API_TIMEOUT : 4,
]);

[$responseBody, $curlError, $httpStatus] = outboundExec($ch, $url, OUTBOUND_DECORATE);
curl_close($ch);

if ($responseBody === false) {
    revenueUnavailable($projectId, 'could not reach the Metrics app (' . $curlError . ')');
}

$remote = json_decode((string) $responseBody, true);

if (!is_array($remote) || empty($remote['ok'])) {
    // Metrics is first-party, so its own message is the actionable one — a 503
    // here means "run db/019 over there", which is a fix, not a leak. A 401
    // means the two copies of the token have drifted apart.
    $message = is_array($remote) && !empty($remote['error'])
        ? (string) $remote['error']
        : 'the Metrics app returned HTTP ' . $httpStatus;
    if ($httpStatus === 401) {
        $message = 'the Metrics app rejected the API token (401) — METRICS_API_TOKEN and its api_token have drifted apart';
    }
    revenueUnavailable($projectId, $message);
}

echo json_encode([
    'projectId'    => $projectId,
    'available'    => true,
    // 'room' for an escape room (Metrics' per-room lines), 'etsy' otherwise —
    // the panel titles itself from this.
    'source'       => $isRoom ? 'room' : 'etsy',
    'roomNumber'   => $isRoom ? $roomNumber : null,
    // The name Metrics last stored with this room's lines. Not displayed as the
    // project's name — the project already has one — but it is what proves the
    // two apps are talking about the same room when a number looks wrong.
    'metricsName'  => isset($remote['name']) ? (string) $remote['name'] : null,
    'currency'     => (string) ($remote['currency'] ?? 'USD'),
    // False for a released product that simply has not sold yet — a real $0.00,
    // which the panel says differently from "no data".
    'hasSales'     => !empty($remote['has_lines']),
    'revenue'      => round((float) ($remote['revenue'] ?? 0), 2),
    'sales'        => (int) ($remote['sales'] ?? 0),
    'month'        => (string) ($remote['month'] ?? date('Y-m')),
    'monthRevenue' => round((float) ($remote['month_revenue'] ?? 0), 2),
    'monthSales'   => (int) ($remote['month_sales'] ?? 0),
    'firstDay'     => $remote['first_day'] ?? null,
    'lastDay'      => $remote['last_day']  ?? null,
    'days'         => (int) ($remote['days'] ?? 0),
]);

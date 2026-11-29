<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/outbound.php';   // outboundExec() — cap, cool-down

header('Content-Type: application/json');

// ── POST /api/content-sync ────────────────────────────────────────────────────
// Forward the "content" section of a project-bundle import to the Content
// Generator app's token-authenticated import endpoint
// (POST https://content.frenikadevon.com/api.php?action=importcontent). The tracker
// acts as a server-side proxy so the shared api_token never reaches the browser.
//
// The endpoint expects a content_calendar envelope
//   { "type": "content_calendar", "version": "1.0", "product": "...", "items": [ ... ] }
// as the raw request body, with the token in an X-Api-Token header. It replies with
// plain text "OK" on success (no per-item counts) or an error message otherwise.
//
// NOTE: this replaces the old direct write into the Content DB (contentDb() in
// config/db.php), which is kept for possible future use but no longer called here.
//
// Best-effort: a failure here does NOT roll back the tracker project — the client
// reports it as a warning.
//
// With `projectId` in the body (the form's Import Content button, for a project
// that has no Project Data file) the envelope's `product` AND every item's
// `product` are forced to that project's name, so the posts land filed under the
// project exactly as a Project Data import would have filed them — whatever
// product name the Content Calendar.json happened to carry.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

global $content_api_url, $content_api_token;

$body    = json_decode(file_get_contents('php://input'), true) ?? [];
$items   = $body['items'] ?? null;
$product = trim((string) ($body['product'] ?? ''));

if (!is_array($items) || count($items) === 0) {
    echo json_encode(['synced' => false, 'reason' => 'no content items']);
    exit;
}

if (isset($body['projectId'])) {
    try {
        $stmt = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
        $stmt->execute([(int) $body['projectId']]);
        $product = trim((string) $stmt->fetchColumn());
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to look up the project', 'detail' => errorDetail($e)]);
        exit;
    }
    if ($product === '') {
        http_response_code(404);
        echo json_encode(['error' => 'Unknown project']);
        exit;
    }
    foreach ($items as &$item) {
        if (is_array($item)) $item['product'] = $product;
    }
    unset($item);
}

if (!$content_api_token || $content_api_token === 'CHANGE_ME_API_TOKEN') {
    echo json_encode(['synced' => false, 'reason' => 'content API token not configured']);
    exit;
}

// Build the content_calendar envelope the Content app validates on `type`.
$envelope = ['type' => 'content_calendar', 'version' => '1.0'];
if ($product !== '') {
    $envelope['product'] = $product;
}
$envelope['items'] = array_values($items);

$payload = json_encode($envelope);

$ch = curl_init($content_api_url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'X-Api-Token: ' . $content_api_token,
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
]);

[$responseText, $curlError, $httpStatus] = outboundExec($ch, $content_api_url, OUTBOUND_USER);
curl_close($ch);

if ($responseText === false) {
    echo json_encode(['synced' => false, 'reason' => 'content API unreachable: ' . $curlError]);
    exit;
}

$responseText = trim((string) $responseText);

// The endpoint returns plain text "OK" (HTTP 200) on success. It does not report a
// per-item count, so we surface the number of items we sent.
if ($httpStatus === 200 && strcasecmp($responseText, 'OK') === 0) {
    echo json_encode(['synced' => true, 'imported' => count($items)]);
    exit;
}

echo json_encode([
    'synced' => false,
    'reason' => ($responseText !== '' ? $responseText : "HTTP {$httpStatus}"),
]);

<?php
/**
 * POST /api/guide-sync.php  { section, projectId? }
 *
 * Forwards a bundle's `content_guide` section (the skills' Content Guide.json:
 * scripts, shots, props and spoiler rules for every post on the Content Calendar)
 * to the Content Generator's token endpoint `api.php?action=importguide`, where it
 * becomes that project's page in the Content Guide. Same host and token as
 * api/content-sync.php; the URL is $content_api_url with its action swapped, or
 * $content_guide_api_url if config/db.php sets one.
 *
 * With projectId the guide's `name` and `tracker_slug` are forced to the saved
 * project's name and slug, as content-sync does for `product`.
 *
 * Best-effort, like content-sync: answers {synced:true, slug, created} or
 * {synced:false, reason}.
 */
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/outbound.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

function contentGuideUrl(): string {
    global $content_guide_api_url, $content_api_url;
    if (!empty($content_guide_api_url)) return (string)$content_guide_api_url;
    $base = (string)$content_api_url;
    if (preg_match('/([?&])action=[^&]*/', $base)) {
        return preg_replace('/([?&])action=[^&]*/', '$1action=importguide', $base, 1);
    }
    return $base . (strpos($base, '?') === false ? '?' : '&') . 'action=importguide';
}

global $content_api_url, $content_api_token;

$body    = json_decode(file_get_contents('php://input'), true) ?? [];
$section = is_array($body['section'] ?? null) ? $body['section'] : $body;
$guide   = is_array($section['guide'] ?? null) ? $section['guide'] : null;
if (!$guide) {
    echo json_encode(['synced' => false, 'reason' => 'no guide in the content_guide section']);
    exit;
}

if (isset($body['projectId'])) {
    $stmt = $pdo->prepare('SELECT projectName, slug FROM Projects WHERE projectID = ?');
    $stmt->execute([(int)$body['projectId']]);
    $proj = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $name = trim((string)($proj['projectName'] ?? ''));
    if ($name === '') {
        http_response_code(404);
        echo json_encode(['error' => 'Unknown project']);
        exit;
    }
    $guide['name'] = $name;
    $guide['tracker_name'] = $name;
    if (trim((string)($proj['slug'] ?? '')) !== '') $guide['tracker_slug'] = strtolower(trim((string)$proj['slug']));
}

if (!$content_api_token || $content_api_token === 'CHANGE_ME_API_TOKEN' || empty($content_api_url)) {
    echo json_encode(['synced' => false, 'reason' => 'content API not configured']);
    exit;
}

$envelope = [
    'type'    => 'content_guide',
    'version' => $section['version'] ?? 1,
    'guide'   => $guide,
];
$url = contentGuideUrl();
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($envelope),
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . $content_api_token],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
]);
[$text, $err, $status] = outboundExec($ch, $url, OUTBOUND_BACKGROUND);
curl_close($ch);

if ($text === false || $text === null) {
    echo json_encode(['synced' => false, 'reason' => 'content API unreachable: ' . ($err ?: 'skipped while the host cools down')]);
    exit;
}
$data = json_decode((string)$text, true);
if ($status === 200 && is_array($data) && !empty($data['ok'])) {
    echo json_encode(['synced' => true, 'slug' => $data['slug'] ?? null, 'created' => !empty($data['created'])]);
    exit;
}
// An api.php without importguide falls through to its session check (401) or "Unknown action".
$reason = ($status === 401 || $status === 404 || stripos((string)$text, 'Unknown') !== false
           || stripos((string)$text, 'Not authenticated') !== false)
        ? "the Content Generator has no importguide action yet (HTTP $status) — upload its new api.php and guide_lib.php"
        : (is_array($data) && !empty($data['error']) ? $data['error'] : "HTTP $status");
echo json_encode(['synced' => false, 'reason' => $reason]);

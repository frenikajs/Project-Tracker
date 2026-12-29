<?php
/**
 * POST /api/post-drafts-sync.php  { section, projectId?, schedule? }
 *
 * Forwards a bundle's `post_drafts` section (docs/Registry_Spec.md §10.2) to the
 * Content Generator's token endpoint `api.php?action=importdrafts`, where the
 * posts land as DRAFTS with a proposed time; someone approves them there.
 * Same host and token as api/content-sync.php; the URL is $content_api_url with
 * its action swapped, or $content_drafts_api_url if config/db.php sets one.
 *
 * Best-effort, like content-sync: answers {synced:true, imported, refused,
 * warnings} or {synced:false, reason}. With projectId the section's `product`
 * is forced to the saved project name, as content-sync does.
 *
 * With projectId AND schedule: true (a bundle imported with its project, since
 * 2026-12-29) the posts are SCHEDULED at their proposed times, and every one goes to
 * the project's own product line, whatever brand the file named: that is what decides
 * the Facebook Page. Giveaway posts, and any that can't be scheduled, wait as drafts.
 */
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/outbound.php';
require_once __DIR__ . '/../lib/launch-posts.php';   // launchPostBrand()

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

function postDraftsUrl(): string {
    global $content_drafts_api_url, $content_api_url;
    if (!empty($content_drafts_api_url)) return (string)$content_drafts_api_url;
    $base = (string)$content_api_url;
    if (preg_match('/([?&])action=[^&]*/', $base)) {
        return preg_replace('/([?&])action=[^&]*/', '$1action=importdrafts', $base, 1);
    }
    return $base . (strpos($base, '?') === false ? '?' : '&') . 'action=importdrafts';
}

global $content_api_url, $content_api_token;

$body    = json_decode(file_get_contents('php://input'), true) ?? [];
$section = is_array($body['section'] ?? null) ? $body['section'] : $body;
$items   = $section['items'] ?? null;
if (!is_array($items) || !$items) {
    echo json_encode(['synced' => false, 'reason' => 'no draft items']);
    exit;
}

$schedule = false;
$notes    = [];
if (isset($body['projectId'])) {
    $stmt = $pdo->prepare('SELECT projectName, channelID FROM Projects WHERE projectID = ?');
    $stmt->execute([(int)$body['projectId']]);
    $project = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $name = trim((string)($project['projectName'] ?? ''));
    if ($name === '') {
        http_response_code(404);
        echo json_encode(['error' => 'Unknown project']);
        exit;
    }
    $section['product'] = $name;

    if (($body['schedule'] ?? false) === true) {
        $line = launchPostBrand($pdo, $project);
        if ($line === '') {
            $notes[] = 'left as drafts: the project has no Product Line, which decides the Facebook Page';
        } else {
            $schedule = true;
            $wrong    = [];
            $links    = null;
            foreach ($items as &$item) {
                if (!is_array($item)) continue;
                $was = trim((string)($item['brand'] ?? $section['brand'] ?? ''));
                if ($was !== '' && $was !== $line) $wrong[$was] = true;
                $item['brand'] = $line;

                // Nobody reads these before they publish: fill the link
                // placeholders, and hold back a post that still has one.
                $hold = '';
                foreach (['text', 'link', 'hashtags'] as $key) {
                    $value = (string)($item[$key] ?? '');
                    if ($value === '') continue;
                    $links = $links ?? copyLinkMap($pdo, (int)$body['projectId'], 'facebook');
                    $item[$key] = strtr($value, $links);
                    if (preg_match('/\{[^{}\n]{1,60}\}|\[(?:[^\[\]\n]* )?link\]/i', $item[$key], $m)) $hold = 'it still has the placeholder ' . $m[0];
                }
                if ($hold !== '') $item['hold'] = $hold;
            }
            unset($item);
            if ($wrong) $notes[] = 'filed under ' . $line . ', the project\'s Product Line, not ' . implode(', ', array_keys($wrong));
        }
    }
}

if (!$content_api_token || $content_api_token === 'CHANGE_ME_API_TOKEN' || empty($content_api_url)) {
    echo json_encode(['synced' => false, 'reason' => 'content API not configured']);
    exit;
}

$envelope = [
    'import_type' => 'post_drafts',
    'version'     => (string)($section['version'] ?? '1.0'),
    'product'     => $section['product'] ?? null,
    'items'       => array_values($items),
];
if ($schedule) $envelope['schedule'] = true;
elseif (!empty($section['brand'])) $envelope['brand'] = (string)$section['brand'];
$url = postDraftsUrl();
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
    echo json_encode(['synced' => true, 'imported' => (int)($data['imported'] ?? 0),
                      'scheduled' => (int)($data['scheduled'] ?? 0),
                      'refused' => $data['refused'] ?? [], 'warnings' => array_merge($notes, $data['warnings'] ?? [])]);
    exit;
}
$reason = is_array($data) && !empty($data['error']) ? $data['error']
        : ($status === 404 || stripos((string)$text, 'Unknown') !== false
            ? "the Content Generator has no importdrafts action yet (HTTP $status) — upload its new api.php"
            : "HTTP $status");
echo json_encode(['synced' => false, 'reason' => $reason]);

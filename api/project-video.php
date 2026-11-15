<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/outbound.php';        // outboundExec() — cap, cool-down, cache

header('Content-Type: application/json');

// ── /api/project-video.php — a project's one product video ───────────────────
//
//   GET    ?projectId=12                  is there one? (best-effort, decorates the form)
//   POST   projectId, uploadId, offset, total, chunk=<file>
//                                         one piece, passed straight on
//   DELETE ?projectId=12                  take it off the sites
//
// The video lives ONLY on frenikadevon, as product-videos/<saved slug>.mp4, which
// the /puzzles card, hello's featured tile and a giveaway's prize section all
// read by slug. Unlike the product image nothing is kept here: every page that
// shows it is over there, and a second copy of a file this size on the same
// shared package buys nothing while the master is in Dropbox.
//
// The browser sends the file in pieces (uploadProjectVideo() in
// js/project-form.js), each its own short request, so no single PHP process waits
// on a whole video and the host's upload limit doesn't cap its size. A failed
// POST is reported verbatim: a button somebody is waiting on.

function videoFail(int $status, string $message, array $extra = []): void {
    http_response_code($status);
    echo json_encode(['error' => $message] + $extra);
    exit;
}

/** php.ini's "64M" as bytes. */
function videoIniBytes(string $key): int {
    $v = trim((string) ini_get($key));
    $n = (int) $v;
    switch (strtoupper(substr($v, -1))) {
        case 'G': return $n * 1024 * 1024 * 1024;
        case 'M': return $n * 1024 * 1024;
        case 'K': return $n * 1024;
    }
    return $n;
}

function videoApiUrl(): string {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) {
        videoFail(500, 'config/integrations.php is missing on this server. It holds the frenikadevon API token and is not in version control — upload it.');
    }
    require_once $integrations;
    // A live integrations.php older than this feature has no URL for it; the
    // endpoint's address is not a secret, so fall back rather than fail.
    return defined('FRENIKADEVON_VIDEO_API') ? FRENIKADEVON_VIDEO_API : 'https://frenikadevon.com/product-video-api.php';
}

/** Call frenikadevon's product-video-api.php. Returns [$decodedBody|null, $httpStatus, $curlError]. */
function videoCall(string $method, string $url, string $mode, ?array $fields = null): array {
    if (!function_exists('curl_init')) return [null, 0, 'PHP cURL is not available on this server'];
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_TIMEOUT        => 60,   // a piece of video, on a host that stalls
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = $fields;
    } elseif ($method === 'DELETE') {
        $opts[CURLOPT_CUSTOMREQUEST] = 'DELETE';
    }
    curl_setopt_array($ch, $opts);
    [$body, $error, $status] = outboundExec($ch, $url, $mode);
    curl_close($ch);
    if ($body === false) return [null, $status, $error];
    $data = json_decode((string) $body, true);
    return [is_array($data) ? $data : null, $status, ''];
}

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = (int) ($_GET['projectId'] ?? $_POST['projectId'] ?? 0);

// A request larger than post_max_size arrives with $_POST and $_FILES empty.
if ($method === 'POST' && $projectId <= 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > videoIniBytes('post_max_size')) {
    videoFail(413, 'That piece is larger than this server accepts (post_max_size is ' . ini_get('post_max_size') . ').');
}
if ($projectId <= 0) videoFail(400, 'projectId is required');

try {
    $stmt = $pdo->prepare('SELECT slug FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $row = $stmt->fetch();
} catch (PDOException $e) {
    videoFail(500, 'Failed to load the project');
}
if (!$row) videoFail(404, 'Project not found');
$slug = strtolower(trim((string) ($row['slug'] ?? '')));
$slugOk = preg_match('/^[a-z0-9-]{1,100}$/', $slug) === 1;

// ── GET — is there one? Always 200, like the other panels that ask another app ──
if ($method === 'GET') {
    $out = ['available' => true, 'hasVideo' => false, 'url' => '', 'size' => 0, 'updatedAt' => '', 'slug' => $slug, 'reason' => null];
    if (!$slugOk) {
        $out['available'] = false;
        $out['reason'] = 'This project needs a lowercase-hyphenated slug first: the video is filed under it.';
        echo json_encode($out);
        exit;
    }
    $api = videoApiUrl();
    [$remote, $status, $error] = videoCall('GET', $api . '?slug=' . rawurlencode($slug), OUTBOUND_DECORATE);
    if (!is_array($remote) || empty($remote['ok'])) {
        $out['available'] = false;
        $out['reason'] = $status === 404 ? 'product-video-api.php is missing on frenikadevon.com — upload it.'
                       : ($error !== '' ? 'could not reach frenikadevon (' . $error . ')'
                       : (string) ($remote['error'] ?? 'frenikadevon returned HTTP ' . $status));
        echo json_encode($out);
        exit;
    }
    $out['hasVideo']  = !empty($remote['exists']);
    $out['url']       = (string) ($remote['url'] ?? '');
    $out['size']      = (int) ($remote['size'] ?? 0);
    $out['updatedAt'] = (string) ($remote['updatedAt'] ?? '');
    $out['maxBytes']  = (int) ($remote['maxBytes'] ?? 0);
    // The smallest limit on the way there, and never so large a piece that one
    // stalled request costs much to send again.
    $out['chunkBytes'] = max(256 * 1024, min(
        8 * 1024 * 1024,
        (int) ($remote['maxChunk'] ?? PHP_INT_MAX),
        videoIniBytes('upload_max_filesize'),
        videoIniBytes('post_max_size') - 64 * 1024
    ));
    echo json_encode($out);
    exit;
}

if (!$slugOk) videoFail(422, 'This project needs a lowercase-hyphenated slug first: the video is filed under it.');

/** Answer with frenikadevon's own reply, or say why there was none. */
function videoRelay(?array $remote, int $status, string $error): void {
    if (!is_array($remote)) {
        videoFail($status >= 500 && $status < 600 ? $status : 502,
            $status === 404 ? 'product-video-api.php is missing on frenikadevon.com — upload it, then try again.'
            : ($error !== '' ? 'Could not reach frenikadevon: ' . $error : 'frenikadevon returned HTTP ' . $status . '.'));
    }
    if (empty($remote['ok'])) {
        videoFail($status >= 400 && $status < 600 ? $status : 502,
            (string) ($remote['error'] ?? 'frenikadevon returned HTTP ' . $status),
            isset($remote['received']) ? ['received' => (int) $remote['received']] : []);
    }
    echo json_encode($remote);
    exit;
}

if ($method === 'DELETE') {
    [$remote, $status, $error] = videoCall('DELETE', videoApiUrl() . '?slug=' . rawurlencode($slug), OUTBOUND_USER);
    videoRelay($remote, $status, $error);
}

if ($method !== 'POST') videoFail(405, 'Method not allowed');

$chunk = $_FILES['chunk'] ?? null;
if (!$chunk || ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($chunk['tmp_name'])) {
    videoFail(422, 'The piece did not arrive (upload code ' . (int) ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) . ').');
}
[$remote, $status, $error] = videoCall('POST', videoApiUrl(), OUTBOUND_USER, [
    'slug'     => $slug,
    'uploadId' => (string) ($_POST['uploadId'] ?? ''),
    'offset'   => (string) (int) ($_POST['offset'] ?? -1),
    'total'    => (string) (int) ($_POST['total'] ?? 0),
    'chunk'    => new CURLFile($chunk['tmp_name'], 'application/octet-stream', 'chunk'),
]);
videoRelay($remote, $status, $error);

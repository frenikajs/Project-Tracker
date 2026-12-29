<?php
/**
 * lib/landing-image.php — put a project's own product image on its landing page
 * (2026-12-29).
 *
 * The page is on frenikadevon.com and this app's images are not public, so the
 * cuts are sent there: `square` is drawn on the page and `share` (1200x630) is
 * its link preview. frenikadevon's landing-api.php keeps them beside the page's
 * JSON and draws them in place of whatever picture the JSON names, so neither a
 * landing-admin edit nor a re-import brings an older picture back.
 *
 * landingImageSync() runs when the page is created (api/landing-page.php) and
 * when Update Image is pressed in the Marketing card (api/landing-image.php). Nothing
 * else calls it: not a Save, an upload or a removal (the owner's rule). It
 * sends the two sha1s first and the pictures only when frenikadevon says it
 * needs them.
 *
 * Never throws. Same token as landing-api.php always used.
 */

require_once __DIR__ . '/project-images.php';
require_once __DIR__ . '/outbound.php';

// frenikadevon's name for each picture => the cut it is (config/project-images.php).
const LANDING_IMAGE_CUTS = ['hero' => 'square', 'share' => 'share'];

// Shared pages, not a project's own landing page (puzzles live on /puzzles).
const LANDING_SHARED_PAGES = ['puzzles', 'mystery'];

/**
 * The slug of the frenikadevon page this Landing Page address opens, or '' when
 * it isn't one. Read from the ADDRESS, not Projects.slug, so a project whose
 * slug changed after its page was made still updates the right page.
 */
function landingPageSlug(string $url): string {
    $parts = parse_url(trim($url)) ?: [];
    $host  = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? '')));
    if ($host !== 'frenikadevon.com') return '';
    $slug = preg_replace('/\.php$/', '', trim((string) ($parts['path'] ?? ''), '/'));
    return preg_match('/^[a-z0-9-]+$/', $slug) && !in_array($slug, LANDING_SHARED_PAGES, true) ? $slug : '';
}

/** POST {slug, projectImages}. Returns [$decoded|null, $error]. */
function landingImageCall(string $slug, $images, string $mode): array {
    $ch = curl_init(FRENIKADEVON_LANDING_API);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['slug' => $slug, 'projectImages' => $images], JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 20,
    ]);
    [$body, $error, $status] = outboundExec($ch, FRENIKADEVON_LANDING_API, $mode);
    curl_close($ch);
    if ($body === false) return [null, 'could not reach frenikadevon.com (' . $error . ')'];

    $data = json_decode((string) $body, true);
    if (is_array($data) && !empty($data['ok'])) return [$data, ''];
    $message = is_array($data) ? (string) ($data['error'] ?? '') : '';
    if (stripos($message, 'Missing "page"') !== false) {
        $message = 'the landing-api.php on frenikadevon.com is an older copy; upload the current files';
    }
    return [null, $message !== '' ? $message : 'frenikadevon.com returned HTTP ' . $status];
}

/**
 * Make the project's landing page show the project's image.
 *
 * An image REMOVED on the form comes off the page too. That is known from the
 * marker projectImageDelete() leaves, which goes once the page has dropped the
 * picture; merely finding no image sends nothing, or a lost uploads/ folder
 * would strip every page.
 *
 * Returns ['ok' => bool, 'image' => 'updated'|'same'|'removed'|'none', 'error'?, 'reason'?].
 * 'none' = nothing to do, and 'reason' says why.
 */
function landingImageSync(int $projectId, string $landingPage, string $mode = OUTBOUND_USER): array {
    $none = fn(string $why) => ['ok' => true, 'image' => 'none', 'reason' => $why];
    $slug = landingPageSlug($landingPage);
    if ($slug === '') return $none('This project has no landing page of its own on frenikadevon.com.');

    $bytes = [];
    foreach (LANDING_IMAGE_CUTS as $name => $cut) {
        $path = projectImageEnsureVariant($projectId, $cut);
        if ($path !== null) $bytes[$name] = (string) @file_get_contents($path);
    }
    $marker  = projectImageDir($projectId) . '/' . PROJECT_IMAGE_REMOVED;
    $removed = !$bytes && is_file($marker);
    if (!$bytes && !$removed) return $none('Upload an image to this project first.');
    // Only one cut on file (a hand-made crop with no master): it stands in for the other.
    foreach (array_keys(LANDING_IMAGE_CUTS) as $name) {
        if ($bytes && !isset($bytes[$name])) $bytes[$name] = reset($bytes);
    }

    if (!function_exists('curl_init')) return ['ok' => false, 'image' => 'none', 'error' => 'PHP cURL is not available on this server'];
    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) return ['ok' => false, 'image' => 'none', 'error' => 'config/integrations.php is missing on this server'];
    require_once $integrations;

    if ($removed) {
        [$data, $error] = landingImageCall($slug, 'remove', $mode);
    } else {
        $images = array_map(fn($b) => ['sha1' => sha1($b)], $bytes);
        [$data, $error] = landingImageCall($slug, $images, $mode);
        if ($data && ($data['image'] ?? '') === 'needed') {
            foreach ($bytes as $name => $b) $images[$name]['data'] = base64_encode($b);
            [$data, $error] = landingImageCall($slug, $images, $mode);
        }
    }
    if (!$data) return ['ok' => false, 'image' => 'none', 'error' => $error];
    if ($removed) @unlink($marker);
    return empty($data['page']) ? $none('frenikadevon.com has no landing page at that address.') : ['ok' => true, 'image' => (string) ($data['image'] ?? 'none')];
}

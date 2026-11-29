<?php
/**
 * A giveaway's own entry page on frenikadevon.com (2026-10-25): Registry >
 * Giveaways > Create giveaway page (api/registry.php ?action=create_giveaway_page).
 *
 * The page is https://frenikadevon.com/<giveaway slug>. frenikadevon's
 * giveaway-page-api.php writes a <slug>.php stub there that draws giveaway.php
 * for that slug, so every word on the page still comes from the registry feed:
 * editing the giveaway here edits the page (within that site's 5-minute feed
 * cache). The official rules are a section of the page (#rules), built from the
 * giveaway's own fields, eligibility included, so the Rules page becomes
 * <page>#rules instead of a page of its own (giveawaySave() keeps it that way).
 *
 * Before anything is written the address is checked, and every check must say
 * it is free:
 *  - no project here has that slug (a project's landing page is
 *    frenikadevon.com/<its slug>, and a stub there would hide it);
 *  - this server asks https://frenikadevon.com/<slug> itself, following
 *    redirects: 404/410 means nothing is live there; a 2xx, 401 or 403 means
 *    something is; anything else means it could not be checked, which stops
 *    it too;
 *  - frenikadevon checks its own disk: any <slug>.* file or <slug>/ folder,
 *    a mystery landing page's games/<slug>.json, the names its .htaccess routes.
 * A page this button made earlier is adopted rather than refused, so pressing
 * it again after a failed save here finishes the job.
 *
 * Not best-effort: a button somebody is waiting on (api/landing-page.php's
 * posture). A failure is reported in full and nothing is saved here. Same
 * token as landing-api.php (FRENIKADEVON_LANDING_TOKEN = LANDING_API_TOKEN).
 *
 * Afterwards every save or status move of a giveaway with its page calls
 * giveawayPageRefresh() (from giveawaySave() / giveawaySetStatus()), so the
 * page shows the change at once instead of after frenikadevon's 5-minute copy
 * of the feed. Both the create and the refresh send the prize products'
 * `square` cuts (giveawayPrizeImages()), because this app's images are not
 * public; the page's prize section draws them with each product's tagline and
 * blurb from the feed (prize.items). The refresh is best-effort: a failure is a
 * warning on the save, and the page catches up within 5 minutes anyway.
 */

require_once __DIR__ . '/events-giveaways.php';
require_once __DIR__ . '/outbound.php';
require_once __DIR__ . '/project-images.php';

/** frenikadevon's endpoint; optional in config/integrations.php, its address is not a secret. */
function giveawayPageApiUrl(): string {
    return defined('FRENIKADEVON_GIVEAWAY_PAGE_API') ? FRENIKADEVON_GIVEAWAY_PAGE_API : 'https://frenikadevon.com/giveaway-page-api.php';
}

/**
 * Call giveaway-page-api.php; a POST sends {slug} + $extra. Returns
 * [$decoded|null, $httpStatus, $curlError].
 */
function giveawayPageCall(string $method, string $slug, array $extra = [], string $mode = OUTBOUND_USER): array {
    $url = giveawayPageApiUrl();
    $ch = curl_init($method === 'GET' ? $url . '?slug=' . rawurlencode($slug) : $url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_TIMEOUT        => defined('FRENIKADEVON_TIMEOUT') ? FRENIKADEVON_TIMEOUT : 10,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode(['slug' => $slug] + $extra, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opts);
    [$body, $error, $status] = outboundExec($ch, $url, $mode);
    curl_close($ch);
    if ($body === false) return [null, 0, $error];
    $data = json_decode((string) $body, true);
    return [is_array($data) ? $data : null, $status, $error];
}

/**
 * The prize products' `square` cuts for the page's prize section, as
 * giveaway-page-api.php takes them: [{slug, data (base64 JPEG)}]. A product
 * with no slug or no image is simply left out (its entry shows text only).
 */
function giveawayPrizeImages(array $g): array {
    $out = [];
    foreach ($g['prizes'] ?? [] as $p) {
        if (empty($p['slug'])) continue;
        $path = projectImageEnsureVariant((int) $p['projectID'], 'square');
        $bytes = $path ? @file_get_contents($path) : false;
        if ($bytes) $out[] = ['slug' => $p['slug'], 'data' => base64_encode($bytes)];
    }
    return $out;
}

/**
 * Tell frenikadevon a giveaway with its own page changed: it stores the prize
 * pictures and reads the feed again at once, rather than showing its 5-minute
 * copy. Best-effort (the save has happened): null when all went well, else a
 * warning for the save's toast.
 */
function giveawayPageRefresh(array $g): ?string {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (is_file($integrations)) require_once $integrations;
    if (!defined('FRENIKADEVON_LANDING_TOKEN') || FRENIKADEVON_LANDING_TOKEN === '' || stripos(FRENIKADEVON_LANDING_TOKEN, 'CHANGE') === 0
        || !function_exists('curl_init')) {
        return 'The giveaway page was not told about this change (no frenikadevon token in config/integrations.php); it shows it within 5 minutes.';
    }
    [$data, $status, $err] = giveawayPageCall('POST', (string) $g['slug'], ['refresh' => true, 'prizeImages' => giveawayPrizeImages($g)], OUTBOUND_BACKGROUND);
    if (!$data || empty($data['ok'])) {
        return 'The giveaway page could not be refreshed (' . ($data['error'] ?? ($err !== '' ? $err : "HTTP $status")) . '); it shows this change within 5 minutes.';
    }
    return isset($data['warning']) ? 'Giveaway page: ' . $data['warning'] : null;
}

/**
 * Is anything live at $url? ['live' => true|false|null, 'status' => final HTTP
 * status, 'error' => string]. null = could not tell, which callers treat as "no".
 */
function giveawayPageLive(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY         => true,          // the status is the answer
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,          // the www / https hops, and any redirect rule
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_USERAGENT      => 'Project Tracker giveaway page check',
    ]);
    [$body, $error, $status] = outboundExec($ch, $url, OUTBOUND_USER);
    curl_close($ch);
    if ($body === false || $status === 0) return ['live' => null, 'status' => 0, 'error' => $error ?: 'no answer'];
    if ($status === 404 || $status === 410) return ['live' => false, 'status' => $status, 'error' => ''];
    if (($status >= 200 && $status < 300) || $status === 401 || $status === 403) return ['live' => true, 'status' => $status, 'error' => ''];
    return ['live' => null, 'status' => $status, 'error' => "HTTP $status"];
}

/**
 * Create (or adopt) the giveaway's page and make it the entry page, with the
 * rules at its #rules. Returns { ok, url, created, warnings[], saved, plan? }
 * or { ok:false, status, error, url? }.
 */
function giveawayPageCreate(PDO $pdo, int $id): array {
    $fail = fn(int $status, string $error, array $extra = []) => ['ok' => false, 'status' => $status, 'error' => $error] + $extra;

    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) {
        return $fail(500, 'config/integrations.php is missing on this server. It holds the frenikadevon API token and is not in version control — upload it.');
    }
    require_once $integrations;
    if (!defined('FRENIKADEVON_LANDING_TOKEN') || FRENIKADEVON_LANDING_TOKEN === '' || stripos(FRENIKADEVON_LANDING_TOKEN, 'CHANGE') === 0) {
        return $fail(500, 'FRENIKADEVON_LANDING_TOKEN is not set in config/integrations.php, so frenikadevon.com cannot be asked to make the page.');
    }
    if (!function_exists('curl_init')) return $fail(500, 'PHP cURL is not available on this server, so the page cannot be created remotely.');

    $g = giveawayRow($pdo, $id);
    if (!$g) return $fail(404, 'That giveaway no longer exists. Reload the page.');
    $slug = (string) $g['slug'];
    $url  = giveawayPageUrl($slug);
    if (!empty($g['hasPage'])) return $fail(409, "This giveaway already has its page: $url.", ['url' => $url]);
    if (!in_array($g['status'], ['planned', 'live'], true)) {
        return $fail(409, 'A ' . (GIVEAWAY_STATUSES[$g['status']] ?? $g['status']) . ' giveaway gets no new page: it would only say the giveaway is over.');
    }
    if (trim((string) $g['eligibility']) === '') {
        return $fail(422, 'Fill in Eligibility first (Edit): it becomes the Eligibility section of the rules on the page.');
    }
    if (!preg_match('/^[a-z0-9-]{1,80}$/', $slug)) return $fail(422, "The slug \"$slug\" can't be a page address; use lowercase letters, numbers and hyphens.");

    // A project's landing page lives at frenikadevon.com/<project slug>.
    $s = $pdo->prepare('SELECT projectName FROM Projects WHERE slug = ?');
    $s->execute([$slug]);
    if (($project = $s->fetchColumn()) !== false) {
        return $fail(409, "The project \"$project\" has the slug \"$slug\", and frenikadevon.com/$slug is its landing page's address. Give the giveaway another slug (Edit) and try again.");
    }

    // Is anything live there? Then only a page this button made may stay.
    $live = giveawayPageLive($url);
    if ($live['live'] === null) {
        return $fail(502, "Could not check whether $url is live ({$live['error']}), so nothing was created. Try again in a moment.");
    }
    if ($live['live']) {
        [$slot, $status, $err] = giveawayPageCall('GET', $slug);
        if (!$slot || empty($slot['ok'])) {
            return $fail(502, "$url is already live (HTTP {$live['status']}), and frenikadevon.com could not say whether it is this giveaway's page: "
                            . ($slot['error'] ?? ($err ?: "HTTP $status")) . '. Nothing was created.');
        }
        if (($slot['state'] ?? '') !== 'ours') {
            $why = ($slot['state'] ?? '') === 'taken' ? ($slot['reason'] ?? 'something else is there') : "it answers HTTP {$live['status']}, probably a redirect";
            return $fail(409, "$url is already live ($why). Give the giveaway another slug (Edit) and try again.");
        }
        // Adopted without a POST, so the save below refreshes it (and sends the prize pictures).
        $remote = ['ok' => true, 'created' => false, 'url' => $url, 'adopted' => true];
    } else {
        [$remote, $status, $err] = giveawayPageCall('POST', $slug, ['prizeImages' => giveawayPrizeImages($g)]);
        if (!$remote || empty($remote['ok'])) {
            // frenikadevon is first-party, so its reason ("… is already a page on the site") is the thing to show.
            $msg = $remote['error'] ?? ($err !== '' ? "Could not reach frenikadevon.com: $err" : "frenikadevon.com answered HTTP $status");
            if ($status === 404 && !$remote) $msg = 'giveaway-page-api.php is missing on frenikadevon.com — upload it, then try again.';
            return $fail($status >= 400 && $status < 600 ? $status : 502, $msg . ' Nothing was saved here.');
        }
    }

    // The page exists: make it the entry page (and the share link's target), rules at #rules.
    $save = giveawaySave($pdo, ['giveawayID' => $id, 'entryUrl' => $url, 'rulesUrl' => $url . '#rules'], 'strict', 'admin', false, !empty($remote['adopted']));
    if (empty($save['ok'])) {
        return $fail(422, "The page is live at $url, but saving it to the giveaway failed: " . implode(' ', $save['refused'] ?? ['not saved'])
                        . ' Fix that, then press Create giveaway page again; it will use the page that is there.', ['url' => $url]);
    }
    $warnings = $save['warnings'] ?? [];
    if (!empty($remote['warning'])) array_unshift($warnings, (string) $remote['warning']);
    return ['ok' => true, 'url' => $url, 'rulesUrl' => $url . '#rules', 'created' => !empty($remote['created']),
            'warnings' => $warnings, 'saved' => $save['saved'], 'plan' => $save['plan'] ?? null];
}

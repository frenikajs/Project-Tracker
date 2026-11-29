<?php
/**
 * A giveaway's statistics (2026-11-14): visits to its entry page and the people
 * who entered, split by where they came from.
 *
 * frenikadevon.com counts them (its lib/giveaway-stats.php, kept in
 * giveaway-private/stats.json) and nothing is stored here: this file asks
 * frenikadevon's giveaway-page-api.php?stats=1, the same token and endpoint as
 * the giveaway page (lib/giveaway-page.php). Counts only; no visitor or entrant
 * ever reaches this app.
 *
 * Readers: the Statistics button on Registry > Giveaways
 * (api/registry.php?resource=giveaway-stats, OUTBOUND_USER), the registry feed's
 * `giveaway-stats` resource and the MCP tool get_giveaway_stats (both
 * OUTBOUND_DECORATE: cached 60s, skipped while frenikadevon is not answering).
 *
 * Never throws and never fails its caller: a problem is
 * ['available' => false, 'reason' => '…'].
 */

require_once __DIR__ . '/giveaway-page.php';

/** Percent of $d that $n is, one decimal; null when there is nothing to divide by. */
function giveawayStatsRate(int $n, int $d): ?float {
    return $d > 0 ? round(100 * $n / $d, 1) : null;
}

/**
 * frenikadevon's summary of one giveaway as this app hands it on:
 * { counted, visits, visitors, entries, newSubscribers, entryRate (% of unique
 * visitors who entered), sources: [{source, visits, visitors, entries,
 * newSubscribers, entryRate}], days: [{date, visits, entries}] newest first }.
 * null = nothing counted yet, which gives the same shape with zeros.
 */
function giveawayStatsShape(?array $s): array {
    $n = fn($v) => max(0, (int) $v);
    $sources = [];
    foreach ((array) ($s['rows'] ?? []) as $r) {
        if (!is_array($r)) continue;
        $sources[] = [
            'source'         => (string) ($r['source'] ?? ''),
            'visits'         => $n($r['visits'] ?? 0),
            'visitors'       => $n($r['visitors'] ?? 0),
            'entries'        => $n($r['entries'] ?? 0),
            'newSubscribers' => $n($r['newSubscribers'] ?? 0),
            'entryRate'      => giveawayStatsRate($n($r['entries'] ?? 0), $n($r['visitors'] ?? 0)),
        ];
    }
    $days = [];
    foreach ((array) ($s['days'] ?? []) as $date => $d) {
        $days[] = ['date' => (string) $date, 'visits' => $n($d['visits'] ?? 0), 'entries' => $n($d['entries'] ?? 0)];
    }
    usort($days, fn($a, $b) => strcmp($b['date'], $a['date']));
    return [
        'counted'        => $s !== null,
        'visits'         => $n($s['visits'] ?? 0),
        'visitors'       => $n($s['visitors'] ?? 0),
        'entries'        => $n($s['entries'] ?? 0),
        'newSubscribers' => $n($s['newSubscribers'] ?? 0),
        'entryRate'      => giveawayStatsRate($n($s['entries'] ?? 0), $n($s['visitors'] ?? 0)),
        'sources'        => $sources,
        'days'           => $days,
    ];
}

/**
 * Ask frenikadevon for the counts: every giveaway's, or one slug's.
 * ['available' => true, 'generatedAt' => …, 'stats' => [slug => giveawayStatsShape()]]
 * (a giveaway with no visit yet is simply absent), or
 * ['available' => false, 'reason' => '…'].
 */
function giveawayStatsFetch(?string $slug = null, string $mode = OUTBOUND_DECORATE): array {
    $no = fn(string $reason) => ['available' => false, 'reason' => $reason];
    $integrations = __DIR__ . '/../config/integrations.php';
    if (!is_file($integrations)) return $no('config/integrations.php is missing on this server; it holds the frenikadevon token.');
    require_once $integrations;
    if (!defined('FRENIKADEVON_LANDING_TOKEN') || FRENIKADEVON_LANDING_TOKEN === '' || stripos(FRENIKADEVON_LANDING_TOKEN, 'CHANGE') === 0) {
        return $no('FRENIKADEVON_LANDING_TOKEN is not set in config/integrations.php, so frenikadevon.com cannot be asked for the statistics.');
    }
    if (!function_exists('curl_init')) return $no('PHP cURL is not available on this server.');

    $url = giveawayPageApiUrl() . '?stats=1' . ($slug !== null && $slug !== '' ? '&slug=' . rawurlencode($slug) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'X-Api-Token: ' . FRENIKADEVON_LANDING_TOKEN],
        CURLOPT_TIMEOUT        => defined('FRENIKADEVON_TIMEOUT') ? FRENIKADEVON_TIMEOUT : 10,
    ]);
    [$body, $error, $status] = outboundExec($ch, $url, $mode);
    curl_close($ch);

    if ($body === false) return $no('frenikadevon.com could not be reached' . ($error !== '' ? " ($error)" : '') . '.');
    $data = json_decode((string) $body, true);
    if ($status === 401) return $no('frenikadevon.com refused the token (FRENIKADEVON_LANDING_TOKEN must equal its LANDING_API_TOKEN).');
    if ($status === 404 && !is_array($data)) return $no('giveaway-page-api.php is missing on frenikadevon.com; upload it.');
    if (in_array($status, [502, 503, 504, 508], true)) return $no("frenikadevon.com was busy (HTTP $status); try again in a moment.");
    if (!is_array($data) || empty($data['ok'])) return $no('frenikadevon.com answered ' . (is_array($data) && isset($data['error']) ? '"' . $data['error'] . '"' : "HTTP $status") . '.');
    // The copy from before 2026-11-14 ignores ?stats and answers about the page address instead.
    if (!array_key_exists('stats', $data)) {
        return $no('giveaway-page-api.php on frenikadevon.com is older than the statistics; upload the current file.');
    }
    $stats = [];
    foreach ((array) $data['stats'] as $s => $summary) {
        if (is_array($summary)) $stats[(string) $s] = giveawayStatsShape($summary);
    }
    return ['available' => true, 'generatedAt' => $data['generatedAt'] ?? null, 'stats' => $stats];
}

/**
 * One giveaway's statistics: ['available' => true, 'generatedAt', …shape] or
 * ['available' => false, 'reason']. `counted` false = no visit counted yet.
 */
function giveawayStatsFor(string $slug, string $mode = OUTBOUND_DECORATE): array {
    $r = giveawayStatsFetch($slug, $mode);
    if (!$r['available']) return $r;
    return ['available' => true, 'generatedAt' => $r['generatedAt']] + ($r['stats'][$slug] ?? giveawayStatsShape(null));
}

/**
 * Giveaways with their status and statistics, for the feed and MCP: one
 * giveaway (slug or id, whatever its dates) or every one between $from and $to.
 * One call to frenikadevon covers the whole list.
 * { statistics: {available, reason?, generatedAt?}, giveaways: [{id, slug, title,
 *   brand, channel, status, startDate, endDate, drawDate, entryUrl, shareLink,
 *   statistics: shape|null}] }  (statistics null = could not be read).
 */
function giveawayStatsList(PDO $pdo, string $from, string $to, ?string $giveaway = null, string $mode = OUTBOUND_DECORATE): array {
    $rows = [];
    if ($giveaway !== null && trim($giveaway) !== '') {
        $g = schemaHasTable($pdo, 'Giveaways') ? giveawayFind($pdo, trim($giveaway)) : null;
        if (!$g) throw new InvalidArgumentException("No giveaway with the slug or id \"$giveaway\".");
        $base = defined('PRETTY_LINK_BASE') ? PRETTY_LINK_BASE : 'https://frenikadevon.com/go';
        $rows[] = ['id' => (int) $g['giveawayID'], 'slug' => $g['slug'], 'title' => $g['title'], 'brand' => $g['brandName'],
                   'channel' => $g['channelName'], 'status' => $g['status'], 'startDate' => $g['startDate'], 'endDate' => $g['endDate'],
                   'drawDate' => $g['drawDate'], 'entryUrl' => $g['entryUrl'],
                   'shareLink' => !empty($g['linkSlug']) ? rtrim($base, '/') . '/' . $g['linkSlug'] : null];
    } else {
        $keep = array_flip(['id', 'slug', 'title', 'brand', 'channel', 'status', 'startDate', 'endDate', 'drawDate', 'entryUrl', 'shareLink']);
        foreach (registryGiveawaysList($pdo, $from, $to) as $g) $rows[] = array_intersect_key($g, $keep);
    }
    if (!$rows) return ['statistics' => ['available' => true], 'giveaways' => []];

    $r = giveawayStatsFetch(count($rows) === 1 ? (string) $rows[0]['slug'] : null, $mode);
    foreach ($rows as &$row) {
        $row['statistics'] = $r['available'] ? ($r['stats'][$row['slug']] ?? giveawayStatsShape(null)) : null;
    }
    unset($row);
    return ['statistics' => array_diff_key($r, ['stats' => 1]), 'giveaways' => $rows];
}

<?php
/**
 * The registry as other apps and Claude read it — docs/Registry_Spec.md §7, §8.
 *
 * One function per feed resource, shared by api/registry-feed.php (token feed
 * for the other apps) and mcp.php (Claude). No HTTP round-trip between them:
 * the same "one shared PHP function" arrangement as lib/insights.php.
 *
 * Read-only. Nothing here returns entrant data, list totals, prices beyond the
 * product's own, or any secret.
 */

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/../config/giveaways.php';
require_once __DIR__ . '/../config/pretty-links.php';   // PRETTY_LINK_BASE for giveaway share links

const REGISTRY_FEED_RESOURCES = ['all', 'brands', 'channels', 'platforms', 'accounts', 'product-types',
                                 'seasons', 'holidays', 'events', 'giveaways', 'giveaway-stats', 'products'];

// ── Dates ────────────────────────────────────────────────────────────────────

/** A YYYY-MM-DD string or null. */
function feedDateParam($v): ?string {
    if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return null;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
}

/** Every holiday occurrence and season range overlapping [from, to]. */
function registrySeasonWindow(PDO $pdo, string $from, string $to): array {
    $seasons  = [];
    $holidays = [];
    for ($y = (int)substr($from, 0, 4) - 1; $y <= (int)substr($to, 0, 4); $y++) {
        foreach (seasonCalendar($pdo, $y) as $s) {
            if ($s['range'] && $s['range']['end'] >= $from && $s['range']['start'] <= $to) {
                $seasons[] = $s + ['year' => $y];
            }
            foreach ($s['holidays'] as $h) {
                if (!$h['start']) continue;
                $end = $h['end'] ?? $h['start'];
                if ($end >= $from && $h['start'] <= $to) {
                    $holidays[$h['key'] . '|' . $h['start']] = $h + ['season' => $s['key'], 'seasonLabel' => $s['label']];
                }
            }
        }
    }
    $holidays = array_values($holidays);
    usort($holidays, fn($a, $b) => strcmp($a['start'], $b['start']));
    return ['seasons' => $seasons, 'holidays' => $holidays];
}

// ── Products ─────────────────────────────────────────────────────────────────

/**
 * Every project (optionally only those in $statuses) with brand, channel,
 * type, spine, anchor date, all release platforms, phases, season and
 * readiness (spec §7.2 resource=products).
 */
function registryProductsFeed(PDO $pdo, ?array $statuses = null): array {
    registryLoadDodProfiles($pdo);
    $sql = 'SELECT projectID FROM Projects';
    $args = [];
    if ($statuses) {
        $sql .= ' WHERE status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $args = array_values($statuses);
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY projectName');
    $stmt->execute($args);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $row = registryProductRow($pdo, (int)$id);
        if (!$row) continue;
        $out[] = registryProductPayload($pdo, $row);
    }
    return $out;
}

/** One product as the feed and get_product_readiness describe it. */
function registryProductPayload(PDO $pdo, array $row): array {
    $ready = productReadiness($pdo, $row);
    $d = fn($v) => $v ? substr((string)$v, 0, 10) : null;
    $platforms = [];
    if ($d($row['releaseDate'] ?? null) || trim((string)($row['listing'] ?? '')) !== '') {
        $platforms[] = ['platform' => 'Etsy', 'role' => 'launch', 'date' => $d($row['releaseDate'] ?? null),
                        'url' => $row['listing'] ?: null, 'status' => trim((string)($row['listing'] ?? '')) !== '' ? 'live' : 'planned'];
    }
    if ($d($row['patreonReleaseDate'] ?? null) || trim((string)($row['patreonListing'] ?? '')) !== '') {
        $platforms[] = ['platform' => 'Patreon', 'role' => 'early_access', 'date' => $d($row['patreonReleaseDate'] ?? null),
                        'url' => $row['patreonListing'] ?: null, 'status' => !empty($row['patreonLive']) ? 'live' : 'planned'];
    }
    foreach ($row['otherPlatforms'] ?? [] as $p) {
        $platforms[] = ['platform' => $p['platform'], 'role' => $p['role'], 'date' => $d($p['plannedDate']),
                        'url' => $p['listingUrl'], 'status' => $p['status']];
    }
    $season = $ready['season'];
    return [
        'id'            => (int)$row['projectID'],
        'name'          => $row['projectName'],
        'slug'          => $row['slug'],
        'status'        => $row['status'],
        'brand'         => $ready['brand'],
        'channel'       => $ready['channel'],
        'productType'   => $row['productType'] ?? null,
        'dodProfile'    => dodProfileFor($row['productType'] ?? null),
        'engine'        => $row['type']['engine'] ?? null,
        'spineVariant'  => $ready['effectiveSpine'],
        'price'         => $row['price'] !== null && $row['price'] !== '' ? (float)$row['price'] : null,
        'anchorDate'    => $ready['anchorDate'],
        'anchorSource'  => $ready['anchorSource'],
        'releaseDate'   => $d($row['releaseDate'] ?? null),
        'patreonReleaseDate' => $d($row['patreonReleaseDate'] ?? null),
        'platforms'     => $platforms,
        'phases'        => $ready['phases'],
        'landingPage'   => $row['landingPage'] ?? null,
        'season'        => ($row['season'] ?? null) ? [
            'key'      => $row['season'],
            'label'    => $season['label'] ?? $row['season'],
            'range'    => $season['range'] ?? null,
            'peak'     => $season['peak'] ?? null,
            'holidays' => array_map(fn($h) => ['name' => $h['name'], 'start' => $h['start'], 'end' => $h['end']], $season['holidays'] ?? []),
        ] : null,
        'hook'          => $row['hook'] ?? null,
        'audience'      => $row['audience'] ?? null,
        'frontDoor'     => $ready['frontDoor'],
        'evergreenCadence' => $row['evergreenCadence'] ?? null,
        'roomNumber'    => isset($row['roomNumber']) && $row['roomNumber'] !== null ? (int)$row['roomNumber'] : null,
        'readiness'     => ['ok' => $ready['ok'], 'missing' => $ready['missing'], 'labels' => $ready['labels']],
    ];
}

// ── Events and giveaways ─────────────────────────────────────────────────────

function registryEventsList(PDO $pdo, string $from, string $to, ?string $type = null, bool $needsPlan = false): array {
    if (!schemaHasTable($pdo, 'Events')) return [];
    $sql = 'SELECT e.*, b.name AS brandName FROM Events e LEFT JOIN Brands b ON b.brandID = e.brandID
             WHERE COALESCE(e.endDate, e.startDate) >= ? AND e.startDate <= ?';
    $args = [$from, $to];
    if ($type) { $sql .= ' AND e.eventType = ?'; $args[] = $type; }
    if ($needsPlan) $sql .= " AND e.status = 'booked' AND e.copyDraftedAt IS NULL";
    $stmt = $pdo->prepare($sql . ' ORDER BY e.startDate');
    $stmt->execute($args);
    return array_map(fn($e) => [
        'id' => (int)$e['eventID'], 'name' => $e['name'], 'type' => $e['eventType'], 'brand' => $e['brandName'],
        'startDate' => $e['startDate'], 'endDate' => $e['endDate'], 'startTime' => $e['startTime'], 'endTime' => $e['endTime'],
        'venue' => $e['venue'], 'city' => $e['city'], 'status' => $e['status'],
        'captureKitChecked' => (bool)$e['captureKitChecked'],
        'miniSpine' => ['planGeneratedAt' => $e['planGeneratedAt'], 'copyDraftedAt' => $e['copyDraftedAt']],
    ], $stmt->fetchAll());
}

function registryGiveawaysList(PDO $pdo, string $from, string $to, ?array $statuses = null, bool $needsPlan = false, bool $needsCopy = false): array {
    if (!schemaHasTable($pdo, 'Giveaways')) return [];
    $sql = 'SELECT g.*, c.name AS channelName, b.name AS brandName, lp.projectName AS linkedName, pp.projectName AS prizeName,
                   s.seasonKey, s.label AS seasonLabel, l.slug AS linkSlug
              FROM Giveaways g
              JOIN Channels c ON c.channelID = g.channelID JOIN Brands b ON b.brandID = c.brandID
              LEFT JOIN Projects lp ON lp.projectID = g.linkedProjectID
              LEFT JOIN Projects pp ON pp.projectID = g.prizeProjectID
              LEFT JOIN Seasons s ON s.seasonID = g.seasonID
              LEFT JOIN Links l ON l.linkID = g.linkID
             WHERE COALESCE(g.drawDate, g.endDate) >= ? AND g.startDate <= ?';
    $args = [$from, $to];
    if ($statuses) {
        $sql .= ' AND g.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $args = array_merge($args, array_values($statuses));
    }
    if ($needsPlan) $sql .= " AND g.status = 'planned' AND g.planGeneratedAt IS NULL";
    if ($needsCopy) $sql .= " AND g.status IN ('planned','live') AND g.copyDraftedAt IS NULL";
    $stmt = $pdo->prepare($sql . ' ORDER BY g.startDate');
    $stmt->execute($args);
    $rows = $stmt->fetchAll();
    $actions = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['giveawayID'], $rows);
        $a = $pdo->prepare('SELECT ga.*, p.name AS platformName, p.slug AS platformSlug FROM GiveawayEntryActions ga
                              JOIN Platforms p ON p.platformID = ga.platformID
                             WHERE ga.giveawayID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $a->execute($ids);
        foreach ($a->fetchAll() as $r) {
            $rule = giveawayActionRule($r['platformSlug'], $r['action']);
            $actions[(int)$r['giveawayID']][] = ['platform' => $r['platformName'], 'action' => $r['action'],
                'bonusEntries' => (int)$r['bonusEntries'], 'instruction' => $r['instruction'], 'url' => $r['url'] ?? null,
                'allowed' => $rule === 'allowed' || $rule === 'verify', 'rule' => $rule];
        }
    }
    $base = defined('PRETTY_LINK_BASE') ? PRETTY_LINK_BASE : 'https://frenikadevon.com/go';
    return array_map(fn($g) => [
        'id' => (int)$g['giveawayID'], 'slug' => $g['slug'], 'title' => $g['title'], 'kind' => $g['kind'],
        'brand' => $g['brandName'], 'channel' => $g['channelName'],
        // product = the first prize product (as before); products = all of them, each winner gets every one;
        // items = the same with the slug, tagline, blurb and Etsy link the giveaway page's prize section draws
        // (etsyLink = the pretty /go/etsy/<slug> link, null without a saved Etsy listing).
        'prize' => (function () use ($pdo, $g) {
            $prizes = giveawayPrizes($pdo, $g);
            return ['product' => $g['prizeName'], 'products' => array_map(fn($p) => $p['projectName'], $prizes),
                    'items' => array_map(fn($p) => ['name' => $p['projectName'], 'slug' => $p['slug'], 'tagline' => $p['tagline'],
                                                    'blurb' => $p['blurb'], 'etsyLink' => $p['etsyLink']], $prizes),
                    'text' => $g['prizeText'], 'kind' => $g['prizeKind'], 'winnerCount' => (int)$g['winnerCount']];
        })(),
        'linkedProduct' => $g['linkedName'], 'season' => $g['seasonKey'] ? ['key' => $g['seasonKey'], 'label' => $g['seasonLabel']] : null,
        'startDate' => $g['startDate'], 'endDate' => $g['endDate'], 'drawDate' => $g['drawDate'], 'status' => $g['status'],
        'entryGroupName' => $g['entryGroupName'], 'entryUrl' => $g['entryUrl'],
        'shareLink' => $g['linkSlug'] ? rtrim($base, '/') . '/' . $g['linkSlug'] : null,
        'rulesUrl' => $g['rulesUrl'], 'eligibility' => $g['eligibility'], 'requireEmail' => (bool)$g['requireEmail'],
        'entryActions' => $actions[(int)$g['giveawayID']] ?? [],
        'miniSpine' => ['planGeneratedAt' => $g['planGeneratedAt']], 'copyDraftedAt' => $g['copyDraftedAt'],
    ], $rows);
}

// ── Upcoming dates ───────────────────────────────────────────────────────────

/**
 * One merged, sorted list of what is coming in the next $days days: season
 * starts and ends, holidays, events, release dates (Etsy, Patreon, other
 * platforms), phase starts and price changes, giveaway start/end/draw, and
 * evergreen pushes due. Lets a skill plan around what is already there.
 *
 * Evergreen pushes: monthly = the first Monday of each month, quarterly = the
 * first Monday of Jan / Apr / Jul / Oct (the "Week 0 Monday" of archmage.md's
 * monthly push template).
 */
function registryUpcomingDates(PDO $pdo, int $days = 120, ?string $today = null): array {
    $today = $today ?? date('Y-m-d');
    $to    = seasonAddDays($today, max(1, min(730, $days)));
    $out   = [];
    $add   = function (string $date, string $kind, string $what, array $extra = []) use (&$out, $today, $to) {
        if ($date >= $today && $date <= $to) $out[] = ['date' => $date, 'kind' => $kind, 'what' => $what] + $extra;
    };

    $win = registrySeasonWindow($pdo, $today, $to);
    foreach ($win['seasons'] as $s) {
        $add($s['range']['start'], 'season_start', "{$s['label']} season starts", ['season' => $s['key'], 'until' => $s['range']['end']]);
        $add($s['range']['end'], 'season_end', "{$s['label']} season ends", ['season' => $s['key']]);
        if ($s['leadWindow']) $add($s['leadWindow']['from'], 'season_lead_window', "{$s['label']} listing window opens", ['season' => $s['key'], 'until' => $s['leadWindow']['to']]);
    }
    foreach ($win['holidays'] as $h) {
        $add($h['start'], 'holiday', $h['name'], ['season' => $h['season'], 'until' => $h['end']]);
    }

    foreach (registryEventsList($pdo, $today, $to) as $e) {
        if ($e['status'] === 'cancelled') continue;
        $add($e['startDate'], 'event', $e['name'], ['eventId' => $e['id'], 'status' => $e['status'], 'until' => $e['endDate']]);
    }
    foreach (registryGiveawaysList($pdo, $today, $to) as $g) {
        if ($g['status'] === 'cancelled') continue;
        $add($g['startDate'], 'giveaway_start', "{$g['title']} opens", ['giveaway' => $g['slug']]);
        $add($g['endDate'], 'giveaway_end', "{$g['title']} closes (11:59 pm Central)", ['giveaway' => $g['slug']]);
        if ($g['drawDate']) $add($g['drawDate'], 'giveaway_draw', "{$g['title']} draw", ['giveaway' => $g['slug']]);
    }

    registryLoadDodProfiles($pdo);
    $ids = $pdo->query("SELECT projectID FROM Projects WHERE status IS NULL OR status <> 'Icebox'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $row = registryProductRow($pdo, (int)$id);
        if (!$row) continue;
        $name = $row['projectName'];
        $pid  = (int)$row['projectID'];
        if (!empty($row['releaseDate']))        $add(substr($row['releaseDate'], 0, 10), 'release_etsy', "$name on Etsy", ['projectId' => $pid]);
        if (!empty($row['patreonReleaseDate'])) $add(substr($row['patreonReleaseDate'], 0, 10), 'release_patreon', "$name on Patreon", ['projectId' => $pid]);
        foreach ($row['otherPlatforms'] as $p) {
            if ($p['plannedDate']) $add(substr($p['plannedDate'], 0, 10), 'release_other', "$name on {$p['platform']} ({$p['role']})", ['projectId' => $pid]);
        }
        foreach (productPhases($row) as $ph) {
            $label = ['beta' => 'beta starts', 'early_access' => 'early access starts', 'live' => 'goes live', 'price_change' => 'price changes to $' . number_format((float)$ph['price'], 2)][$ph['phaseKey']];
            $add($ph['startDate'], 'phase_' . $ph['phaseKey'], "$name $label", ['projectId' => $pid]);
        }
        $spine = productEffectiveSpine($row);
        $cad   = $row['evergreenCadence'] ?? null;
        if ($spine === 'evergreen' && $cad && ($row['status'] ?? '') !== 'Icebox') {
            $d = new DateTimeImmutable(substr($today, 0, 7) . '-01');
            for ($i = 0; $i < 30; $i++, $d = $d->modify('first day of next month')) {
                if ($cad === 'quarterly' && !in_array((int)$d->format('n'), [1, 4, 7, 10], true)) continue;
                $mon = $d;
                while ((int)$mon->format('w') !== 1) $mon = $mon->modify('+1 day');
                if ($mon->format('Y-m-d') > $to) break;
                $add($mon->format('Y-m-d'), 'evergreen_push', "$name: $cad push", ['projectId' => $pid]);
            }
        }
    }

    usort($out, fn($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp($a['kind'], $b['kind']));
    return ['from' => $today, 'to' => $to, 'dates' => $out];
}

// ── The feed dispatcher ──────────────────────────────────────────────────────

/**
 * The payload for one feed resource. $p: from, to, year, status (comma list),
 * group (platforms only, comma list), app. Throws InvalidArgumentException for an unknown resource.
 */
function registryFeedResource(PDO $pdo, string $resource, array $p = []): array {
    $app = isset($p['app']) && preg_match('/^[a-z_]{1,30}$/', (string)$p['app']) ? (string)$p['app'] : null;
    $today = date('Y-m-d');
    $from = feedDateParam($p['from'] ?? null);
    $to   = feedDateParam($p['to'] ?? null);
    $head = ['ok' => true, 'version' => registryVersion($pdo), 'generatedAt' => date('c'), 'timezone' => date_default_timezone_get()];

    switch ($resource) {
        case 'all':
            $snap = registrySnapshot($pdo, $app);
            $snap['giveaways'] = registryGiveawaysList($pdo, $today, seasonAddDays($today, 120));
            $snap['giveawayRules'] = giveawayRules();
            return $snap;
        case 'platforms':
            // ?group=sales|social|owned (comma list) narrows to those groups.
            $rows = registrySnapshot($pdo, $app)['platforms'];
            if (!empty($p['group'])) {
                $want = array_intersect(explode(',', (string)$p['group']), array_keys(PLATFORM_GROUPS));
                if (!$want) throw new InvalidArgumentException('group must be one of: ' . implode(', ', array_keys(PLATFORM_GROUPS)) . '.');
                $rows = array_values(array_filter($rows, fn($r) => in_array($r['group'], $want, true)));
            }
            return $head + ['platformGroups' => array_map(fn($g) => ['label' => $g['label'], 'kinds' => $g['kinds']], PLATFORM_GROUPS),
                            'platforms' => $rows];
        case 'brands':
        case 'channels':
            return $head + [$resource => registrySnapshot($pdo, $app)[$resource]];
        case 'product-types':
            return $head + ['productTypes' => registrySnapshot($pdo, $app)['productTypes']];
        case 'accounts':
            return $head + ['accounts' => array_map(fn($a) => [
                'platform' => $a['platformName'], 'ownerType' => $a['ownerType'],
                'owner' => $a['ownerType'] === 'umbrella' ? REGISTRY_UMBRELLA_NAME : null,
                'brandId' => $a['brandID'] !== null ? (int)$a['brandID'] : null,
                'channelId' => $a['channelID'] !== null ? (int)$a['channelID'] : null,
                'handle' => $a['handle'], 'url' => $a['url'], 'status' => $a['status']], registryAccounts($pdo))];
        case 'seasons':
            if (isset($p['year']) && preg_match('/^\d{4}$/', (string)$p['year'])) {
                return $head + ['year' => (int)$p['year'], 'seasons' => seasonCalendar($pdo, (int)$p['year'])];
            }
            if ($from && $to) return $head + registrySeasonWindow($pdo, $from, $to);
            return $head + ['seasons' => registrySeasonsNext($pdo)];
        case 'holidays':
            $f = $from ?? (isset($p['year']) && preg_match('/^\d{4}$/', (string)$p['year']) ? $p['year'] . '-01-01' : $today);
            $t = $to ?? (isset($p['year']) && preg_match('/^\d{4}$/', (string)$p['year']) ? $p['year'] . '-12-31' : seasonAddDays($today, 365));
            return $head + ['holidays' => registrySeasonWindow($pdo, $f, $t)['holidays']];
        case 'events':
            return $head + ['events' => registryEventsList($pdo, $from ?? seasonAddDays($today, -30), $to ?? seasonAddDays($today, 120))];
        case 'giveaways':
            return $head + ['giveaways' => registryGiveawaysList($pdo, $from ?? seasonAddDays($today, -30), $to ?? seasonAddDays($today, 120)),
                            'giveawayRules' => giveawayRules()];
        case 'giveaway-stats':
            // Each giveaway's status plus the visit and entry counts frenikadevon keeps
            // (lib/giveaway-stats.php). Its own resource, not part of `giveaways`:
            // frenikadevon reads `giveaways` to draw its pages, and that read must
            // never call frenikadevon back. ?giveaway=<slug|id> picks one, whatever its dates.
            require_once __DIR__ . '/giveaway-stats.php';
            return $head + giveawayStatsList($pdo, $from ?? seasonAddDays($today, -30), $to ?? seasonAddDays($today, 120),
                                             isset($p['giveaway']) ? (string)$p['giveaway'] : null);
        case 'products':
            $statuses = null;
            if (!empty($p['status'])) {
                $statuses = array_values(array_filter(array_map('trim', explode(',', (string)$p['status'])),
                    fn($s) => isset(KANBAN_ORDER[$s])));
            }
            return $head + ['products' => registryProductsFeed($pdo, $statuses ?: null)];
    }
    throw new InvalidArgumentException('Unknown resource');
}

// ── Feed bookkeeping ─────────────────────────────────────────────────────────

const REGISTRY_FEED_RATE = 60;   // requests per minute per consumer

/** True when $consumer is over its per-minute allowance (a temp-dir counter under flock()). */
function registryFeedRateLimited(string $consumer): bool {
    $file = sys_get_temp_dir() . '/pt-regfeed-' . sha1($consumer) . '.json';
    $fh = @fopen($file, 'c+');
    if ($fh === false) return false;   // fail open: an unwritable temp dir must not take the feed down
    try {
        flock($fh, LOCK_EX);
        $d = json_decode((string)stream_get_contents($fh), true);
        $now = time();
        $cur = (is_array($d) && $now - (int)($d['first'] ?? 0) < 60) ? $d : ['first' => $now, 'count' => 0];
        $cur['count']++;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($cur));
        return $cur['count'] > REGISTRY_FEED_RATE;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Count a read in RegistryFeedLog (best-effort). */
function registryFeedLog(PDO $pdo, string $consumer, string $resource): void {
    try {
        $pdo->prepare('INSERT INTO RegistryFeedLog (consumer, resource, hits) VALUES (?, ?, 1)
                       ON DUPLICATE KEY UPDATE hits = hits + 1, lastSeenAt = CURRENT_TIMESTAMP')
            ->execute([$consumer, $resource]);
    } catch (PDOException $e) {
        error_log('registry feed log: ' . $e->getMessage());
    }
}

// ── Writing a season range or holiday date (Registry page + MCP) ─────────────

/**
 * Enter (or clear, with $start null) the range of a season or the date of a
 * holiday for one year. $kind is 'season' or 'holiday'; $which is its key or
 * label/name. Returns ['ok', 'previous', 'new', 'undo'] or ['ok' => false,
 * 'error']. $dryRun computes the answer and writes nothing. Every write bumps
 * the registry version and is logged with $actor ('admin' or 'AI').
 */
function registrySetSeasonOrHolidayDate(PDO $pdo, string $kind, string $which, int $year, ?string $start, ?string $end,
                                        string $actor = 'admin', bool $dryRun = false): array {
    $isSeason = $kind === 'season';
    if ($year < 2000 || $year > 2100) return ['ok' => false, 'error' => 'Pick a year between 2000 and 2100.'];
    if ($start !== null && !feedDateParam($start)) return ['ok' => false, 'error' => 'The start must be a date (YYYY-MM-DD).'];
    if ($end !== null && !feedDateParam($end))     return ['ok' => false, 'error' => 'The end must be a date (YYYY-MM-DD).'];
    if ($start !== null && $end !== null && $end < $start) return ['ok' => false, 'error' => 'The end is before the start.'];
    if ($isSeason && $start !== null && $end === null) return ['ok' => false, 'error' => 'A season range needs an end date.'];

    $lower = mb_strtolower(trim($which));
    $row = null;
    if ($isSeason) {
        foreach (seasonsAll($pdo, false) as $s) {
            if ($lower === mb_strtolower($s['seasonKey']) || $lower === mb_strtolower($s['label'])) { $row = $s; break; }
        }
        if (!$row || $row['seasonID'] === null) return ['ok' => false, 'error' => "No season called \"$which\". Seasons: "
            . implode(', ', array_map(fn($s) => $s['seasonKey'], seasonsAll($pdo, false))) . '.'];
        $id = (int)$row['seasonID']; $table = 'SeasonDates'; $col = 'seasonID'; $name = $row['label'];
    } else {
        foreach (holidaysAll($pdo, false) as $h) {
            if ($lower === mb_strtolower($h['holidayKey']) || $lower === mb_strtolower($h['name'])) { $row = $h; break; }
        }
        if (!$row) return ['ok' => false, 'error' => "No holiday called \"$which\". Holidays: "
            . implode(', ', array_map(fn($h) => $h['holidayKey'], holidaysAll($pdo, false))) . '.'];
        $id = (int)$row['holidayID']; $table = 'HolidayDates'; $col = 'holidayID'; $name = $row['name'];
    }

    $cur = $pdo->prepare("SELECT startDate, endDate FROM $table WHERE $col = ? AND year = ?");
    $cur->execute([$id, $year]);
    $prev = $cur->fetch() ?: null;
    $previous = $prev ? ['startDate' => substr($prev['startDate'], 0, 10), 'endDate' => $prev['endDate'] ? substr($prev['endDate'], 0, 10) : null, 'source' => 'manual']
                      : ['startDate' => null, 'endDate' => null, 'source' => 'rule'];
    $new = $start === null ? ['startDate' => null, 'endDate' => null, 'source' => 'rule'] : ['startDate' => $start, 'endDate' => $end, 'source' => 'manual'];
    $tool = $isSeason ? 'set_season_range' : 'set_holiday_date';
    $undo = $previous['source'] === 'manual'
        ? "$tool(" . ($isSeason ? 'season' : 'holiday') . "=\"$name\", year=$year, start_date=\"{$previous['startDate']}\"" . ($previous['endDate'] ? ", end_date=\"{$previous['endDate']}\"" : '') . ')'
        : "$tool(" . ($isSeason ? 'season' : 'holiday') . "=\"$name\", year=$year) with no start_date (back to the rule)";

    if (!$dryRun) {
        $pdo->beginTransaction();
        try {
            if ($start === null) {
                $pdo->prepare("DELETE FROM $table WHERE $col = ? AND year = ?")->execute([$id, $year]);
            } else {
                $pdo->prepare("INSERT INTO $table ($col, year, startDate, endDate) VALUES (?,?,?,?)
                               ON DUPLICATE KEY UPDATE startDate = VALUES(startDate), endDate = VALUES(endDate)")
                    ->execute([$id, $year, $start, $end]);
            }
            registryBump($pdo, $isSeason ? 'season_date' : 'holiday_date', $id, 'update', $previous + ['year' => $year], $new + ['year' => $year], $actor);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    return ['ok' => true, 'dryRun' => $dryRun, ($isSeason ? 'season' : 'holiday') => $name, 'year' => $year,
            'previous' => $previous, 'new' => $new, 'undo' => $undo];
}

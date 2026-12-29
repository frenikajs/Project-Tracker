<?php
// ============================================================================
// GET /api/released-projects.php — the project list the Metrics app pulls.
//
// The ONLY endpoint in the tracker authenticated by a token instead of the
// session: metrics.frenikadevon.com fills its Etsy entry dropdown from here,
// and a server cannot type the daily password. Same shape as the token checks
// in the Content / Puzzles apps — X-Api-Token, JSON out, fail closed.
//
// It answers one question: which products are ON SALE ON ETSY, and since when.
// So the list is projects with an ETSY release date (Projects.releaseDate —
// see sql/019_patreon_release_date.sql for why the column kept that name), and
// the Patreon date rides along for reference only. A project with no Etsy date
// has never been listed and is deliberately absent: Metrics must not offer a
// project to attribute Etsy revenue to before it existed on Etsy.
//
// `asOf=YYYY-MM-DD` limits the list to what was already released on that day,
// which is exactly what the entry form wants when back-filling an older date.
//
// Read-only, and narrow on purpose: id, name, slug, the two dates, price,
// type, status. No Details, no blurbs, no links, and no write path at all.
// ============================================================================

require_once __DIR__ . '/../config/errors.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// The token lives in the gitignored config/integrations.php, which has to be
// uploaded by hand. Say so plainly rather than 401-ing a correct caller.
$integrations = __DIR__ . '/../config/integrations.php';
if (!file_exists($integrations)) {
    http_response_code(500);
    echo json_encode(['error' => 'config/integrations.php is missing on this server. '
        . 'Upload it (it is gitignored) to enable the Metrics feed.']);
    exit;
}
require_once $integrations;

$expected = defined('METRICS_FEED_TOKEN') ? (string) METRICS_FEED_TOKEN : '';
$headers  = function_exists('getallheaders') ? getallheaders() : [];
$supplied = $headers['X-Api-Token'] ?? ($_SERVER['HTTP_X_API_TOKEN'] ?? '');

// An unset or placeholder token rejects everyone rather than admitting anyone.
if ($expected === '' || strpos($expected, 'CHANGE') === 0
    || !hash_equals($expected, (string) $supplied)) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid or missing X-Api-Token']);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/check-in.php';  // checkInEnabled()
require_once __DIR__ . '/../lib/registry.php';   // the off-Etsy type names, brand/channel

/** Accept only a real YYYY-MM-DD date; anything else means "no cutoff". */
function feedDate($raw): ?string
{
    if (!is_string($raw) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) return null;
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $raw : null;
}

$asOf = feedDate($_GET['asOf'] ?? null);

// Every type sold from its own site (the escape_room and own_site DoD
// profiles: Escape Room, Calculator, Licence, or any type given one of those
// profiles) is kept out of the Etsy list, as quoted literals: comparing the
// column to a literal is collation-safe (CLAUDE.md).
registryLoadDodProfiles($pdo);
$offEtsyTypes = implode(', ', array_map([$pdo, 'quote'], dodBadgeWaiverTypes()['listing'] ?: ['Escape Room']));

try {
    $sql = 'SELECT p.projectID, p.projectName, p.slug, p.status, p.price,
                   p.releaseDate AS etsyReleaseDate, p.patreonReleaseDate,
                   d.productType
            FROM Projects p
            LEFT JOIN Details d ON d.projectID = p.projectID
            WHERE p.releaseDate IS NOT NULL
              -- Escape rooms are never on Etsy and never earn Etsy revenue. The
              -- tracker already clears any Etsy date on a room when it is saved
              -- (projectIsEscapeRoom()); this keeps a row that has not been saved
              -- since out of the Etsy dropdown too. Rooms reach Metrics through
              -- the separate `rooms` list below. The same holds for every other
              -- product sold from its own site (Calculator, Licence).
              -- Literal comparison: collation-safe.
              AND (d.productType IS NULL OR d.productType NOT IN (' . $offEtsyTypes . '))';
    // A project whose eCommerce platforms (sql/062) were chosen WITHOUT Etsy is
    // not on Etsy, even if an Etsy date is still stored from before the untick
    // (the form keeps hidden values). NULL = not chosen = the old rule.
    if (schemaHasColumn($pdo, 'Details', 'salesPlatforms')) {
        $sql .= " AND (d.salesPlatforms IS NULL OR FIND_IN_SET('etsy', REPLACE(d.salesPlatforms, ' ', '')) > 0)";
    }
    $params = [];
    if ($asOf !== null) {
        $sql .= ' AND p.releaseDate <= ?';
        $params[] = $asOf;
    }
    $sql .= ' ORDER BY p.releaseDate DESC, p.projectName ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $projects = [];
    foreach ($stmt->fetchAll() as $row) {
        $projects[] = [
            'projectID'          => (int) $row['projectID'],
            'projectName'        => $row['projectName'],
            'slug'               => $row['slug'],
            'status'             => $row['status'],
            'price'              => $row['price'] === null ? null : (float) $row['price'],
            // DATE columns come back as 'YYYY-MM-DD' already; substr guards a
            // host configured to hand back a datetime.
            'etsyReleaseDate'    => substr((string) $row['etsyReleaseDate'], 0, 10),
            'patreonReleaseDate' => $row['patreonReleaseDate'] ? substr((string) $row['patreonReleaseDate'], 0, 10) : null,
            'productType'        => $row['productType'],
        ];
    }

    // ── Expansion Pack / Host Pack slugs (sql/044) ──────────────────────────
    //
    // A pack is a second product on Etsy with its own SKU, and that SKU is its
    // slug, so Metrics needs it to file the pack's sales under this project.
    // Added to each project only when set. Its own try, like `rooms` below:
    // a database without sql/044 just sends no pack slugs.
    try {
        // The Add-On's slug (sql/068) rides along once its column exists.
        $packCols = ['expansionSlug', 'hostPackSlug'];
        try {
            $pdo->query('SELECT addOnSlug FROM Details LIMIT 0');
            $packCols[] = 'addOnSlug';
        } catch (PDOException $e) {
            // sql/068 not run yet.
        }
        $packs = $pdo->query('SELECT projectID, ' . implode(', ', $packCols) . ' FROM Details
                               WHERE ' . implode(' IS NOT NULL OR ', $packCols) . ' IS NOT NULL')
                     ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        foreach ($projects as &$project) {
            $pack = $packs[$project['projectID']] ?? null;
            if ($pack === null) continue;
            foreach ($packCols as $col) {
                if ($pack[$col] !== null) $project[$col] = $pack[$col];
            }
        }
        unset($project);
    } catch (PDOException $e) {
        error_log('released-projects: pack slugs not listed: ' . $e->getMessage());
    }

    // ── Etsy follow-up messages (sql/067) ───────────────────────────────────
    //
    // Metrics' follow-ups page copies these for an order whose SKU is this
    // project's slug. Always sent once the columns exist (null = blank, so
    // Metrics uses its default and a message cleared here is cleared there).
    // A database without sql/067 omits both keys, which Metrics reads as
    // "unchanged". Its own try, like the pack slugs above.
    if (schemaHasColumn($pdo, 'Details', 'followupMessage') && schemaHasColumn($pdo, 'Details', 'sevenDayMessage')) {
        try {
            $msgs = $pdo->query('SELECT projectID, followupMessage, sevenDayMessage FROM Details')
                        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            foreach ($projects as &$project) {
                $m = $msgs[$project['projectID']] ?? null;
                $project['followupMessage'] = $m['followupMessage'] ?? null;
                $project['sevenDayMessage'] = $m['sevenDayMessage'] ?? null;
            }
            unset($project);
        } catch (PDOException $e) {
            error_log('released-projects: follow-up messages not listed: ' . $e->getMessage());
        }
    }

    // ── Send Check-In Message (sql/076) ─────────────────────────────────────
    //
    // Whether Metrics lists a check-in for this product's orders, and after how
    // many days. `sendCheckIn` is the ANSWER (a project nobody has chosen for is
    // off when it is a mystery), so Metrics needs no type rule of its own.
    // `checkInDays` null = Metrics' own default. A database without sql/076
    // omits both, which Metrics reads as "unchanged".
    if (schemaHasColumn($pdo, 'Details', 'sendCheckIn') && schemaHasColumn($pdo, 'Details', 'checkInDays')) {
        try {
            $checkIns = $pdo->query('SELECT projectID, sendCheckIn, checkInDays FROM Details')
                            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            foreach ($projects as &$project) {
                $c = $checkIns[$project['projectID']] ?? null;
                $project['sendCheckIn'] = checkInEnabled($c['sendCheckIn'] ?? null, $project['productType']);
                $project['checkInDays'] = isset($c['checkInDays']) ? (int) $c['checkInDays'] : null;
            }
            unset($project);
        } catch (PDOException $e) {
            error_log('released-projects: check-in settings not listed: ' . $e->getMessage());
        }
    }

    // ── Brand and channel (sql/049) ─────────────────────────────────────────
    //
    // Additive: each project (and each room below) gains `brand` and
    // `channel` names so Metrics can group revenue by them; every existing
    // field is unchanged. Its own try, so a database without the registry
    // still serves the feed.
    $channelOf = [];
    $hasChannels = false;
    try {
        if (schemaHasColumn($pdo, 'Projects', 'channelID') && registryReady($pdo)) {
            $hasChannels = true;
            foreach ($pdo->query('SELECT p.projectID, c.name AS channel, b.name AS brand FROM Projects p
                                    JOIN Channels c ON c.channelID = p.channelID JOIN Brands b ON b.brandID = c.brandID') as $r) {
                $channelOf[(int)$r['projectID']] = ['brand' => $r['brand'], 'channel' => $r['channel']];
            }
            foreach ($projects as &$project) {
                $project += $channelOf[$project['projectID']] ?? ['brand' => null, 'channel' => null];
            }
            unset($project);
        }
    } catch (PDOException $e) {
        error_log('released-projects: brand/channel not listed: ' . $e->getMessage());
    }

    // ── Escape rooms ────────────────────────────────────────────────────────
    //
    // A room is never on Etsy, so it can never be in `projects` above — and
    // must not be, or Metrics would offer it as somewhere to attribute ETSY
    // revenue. Its sales are filed by ROOM NUMBER instead (Details.roomNumber,
    // sql/035 — escape_room_daily.room_number over there), and this list is
    // how Metrics learns each number's NAME: the project name here IS the room
    // name there, so renaming the project renames the room on the dashboard.
    //
    // Every room with a number is listed, released or not, with its dates, so
    // Metrics can decide per day which rooms to offer. `asOf` deliberately does
    // not filter it: a room's name is needed to label history either way.
    //
    // Its own try, and best-effort: a database without sql/035 yet has no
    // roomNumber column, and that must not take the Etsy feed down with it.
    // `rooms` is then simply absent, which Metrics reads as "not supported"
    // rather than "no rooms" — it never prunes its cache on a missing key.
    $rooms = null;
    try {
        $roomStmt = $pdo->query("SELECT p.projectID, p.projectName, p.slug, p.status, p.price,
                                        d.roomNumber, d.betaStartDate, d.betaEndDate,
                                        d.earlyReleaseDate, d.earlyReleasePrice, d.accessLiveDate, d.productType
                                   FROM Projects p
                                   JOIN Details d ON d.projectID = p.projectID
                                  WHERE d.roomNumber IS NOT NULL
                                  ORDER BY d.roomNumber ASC");
        $rooms = [];
        $day = static fn($v) => $v ? substr((string) $v, 0, 10) : null;
        foreach ($roomStmt->fetchAll() as $row) {
            $rooms[] = [
                'roomNumber'        => (int) $row['roomNumber'],
                'projectID'         => (int) $row['projectID'],
                'projectName'       => $row['projectName'],
                'slug'              => $row['slug'],
                'status'            => $row['status'],
                'productType'       => $row['productType'],
                'price'             => $row['price'] === null ? null : (float) $row['price'],
                'earlyReleasePrice' => $row['earlyReleasePrice'] === null ? null : (float) $row['earlyReleasePrice'],
                'betaStartDate'     => $day($row['betaStartDate']),
                'betaEndDate'       => $day($row['betaEndDate']),
                'earlyReleaseDate'  => $day($row['earlyReleaseDate']),
                'accessLiveDate'    => $day($row['accessLiveDate']),
            ] + ($hasChannels ? ($channelOf[(int) $row['projectID']] ?? ['brand' => null, 'channel' => null]) : []);
        }
    } catch (PDOException $e) {
        error_log('released-projects: escape rooms not listed: ' . $e->getMessage());
        $rooms = null;
    }

    // ── Amazon and TPT (sql/062) ────────────────────────────────────────────
    //
    // Every project with Amazon or TPT ticked under eCommerce Platforms, so the
    // Metrics entry form can offer it on that store's daily sales lines
    // (platform_project_daily over there, filed under projectID). These stores
    // have no release date, so there is no date filter and `asOf` does not
    // apply. `platforms` lists only the stores Metrics records (amazon, tpt).
    // Its own try, like `rooms`: before sql/062 the key is absent, which
    // Metrics reads as "not supported" and never prunes on.
    $platformProjects = null;
    try {
        if (schemaHasColumn($pdo, 'Details', 'salesPlatforms')) {
            $platStmt = $pdo->query("SELECT p.projectID, p.projectName, p.slug, p.status, p.price,
                                            d.productType, d.salesPlatforms, d.amazonLink, d.tptLink
                                       FROM Projects p
                                       JOIN Details d ON d.projectID = p.projectID
                                      WHERE FIND_IN_SET('amazon', REPLACE(d.salesPlatforms, ' ', '')) > 0
                                         OR FIND_IN_SET('tpt',    REPLACE(d.salesPlatforms, ' ', '')) > 0
                                      ORDER BY p.projectName ASC");
            $platformProjects = [];
            foreach ($platStmt->fetchAll() as $row) {
                $keys = array_values(array_intersect(normalizeSalesPlatforms($row['salesPlatforms']), ['amazon', 'tpt']));
                $platformProjects[] = [
                    'projectID'   => (int) $row['projectID'],
                    'projectName' => $row['projectName'],
                    'slug'        => $row['slug'],
                    'status'      => $row['status'],
                    'productType' => $row['productType'],
                    'price'       => $row['price'] === null ? null : (float) $row['price'],
                    'platforms'   => $keys,
                    'amazonLink'  => $row['amazonLink'],
                    'tptLink'     => $row['tptLink'],
                ] + ($hasChannels ? ($channelOf[(int) $row['projectID']] ?? ['brand' => null, 'channel' => null]) : []);
            }
        }
    } catch (PDOException $e) {
        error_log('released-projects: Amazon/TPT projects not listed: ' . $e->getMessage());
        $platformProjects = null;
    }

    // ── Special Messages (sql/069) ──────────────────────────────────────────
    //
    // Every SPECIAL project (Details.isSpecial) with both a Special Message and
    // its date, so Metrics' Follow-ups page can list every order of the slug
    // under Special Messages from that day on. Its own list rather than fields
    // on `projects`: a special project need not have an Etsy release date, and
    // the orders are found by SKU = slug either way. No asOf filter. Before
    // sql/069 the key is absent, which Metrics reads as "not supported" and
    // never prunes on; an empty list means "none", and Metrics clears its copy.
    $specialMessages = null;
    if (schemaHasColumn($pdo, 'Details', 'specialMessage') && schemaHasColumn($pdo, 'Details', 'specialMessageDate')) {
        try {
            $specialMessages = [];
            $specStmt = $pdo->query("SELECT p.projectID, p.projectName, p.slug, d.specialMessage, d.specialMessageDate
                                       FROM Projects p
                                       JOIN Details d ON d.projectID = p.projectID
                                      WHERE d.isSpecial = 1
                                        AND d.specialMessage IS NOT NULL AND d.specialMessage <> ''
                                        AND d.specialMessageDate IS NOT NULL
                                        AND p.slug IS NOT NULL AND p.slug <> ''
                                      ORDER BY d.specialMessageDate ASC, p.projectName ASC");
            foreach ($specStmt->fetchAll() as $row) {
                $specialMessages[] = [
                    'projectID'   => (int) $row['projectID'],
                    'projectName' => $row['projectName'],
                    'slug'        => $row['slug'],
                    'message'     => $row['specialMessage'],
                    'messageDate' => substr((string) $row['specialMessageDate'], 0, 10),
                ];
            }
        } catch (PDOException $e) {
            error_log('released-projects: special messages not listed: ' . $e->getMessage());
            $specialMessages = null;
        }
    }

    $out = [
        'ok'          => true,
        'generatedAt' => date('c'),
        'asOf'        => $asOf,
        'count'       => count($projects),
        'projects'    => $projects,
    ];
    if ($rooms !== null) {
        $out['rooms'] = $rooms;
    }
    if ($platformProjects !== null) {
        $out['platformProjects'] = $platformProjects;
    }
    if ($specialMessages !== null) {
        $out['specialMessages'] = $specialMessages;
    }
    echo json_encode($out);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to retrieve released projects', 'detail' => errorDetail($e)]);
}

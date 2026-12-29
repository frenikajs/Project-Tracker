<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';
// The shared write path — the WIP limit, the Definition-of-Done gate, the
// history inserts and the reschedule. It lives in lib/ because mcp.php's write
// tools run the same rules, and a second copy of any of them would be a board
// that enforces one thing on a drag and another on an MCP call.
require_once __DIR__ . '/../lib/project-write.php';
require_once __DIR__ . '/../lib/registry.php';

// The channel a save sends: a known Channels.channelID, or null to clear it.
// Returns [present, value]; present is false when the key wasn't sent, so a
// board drag (which sends no channel) leaves it alone.
function channelFromBody(PDO $pdo, array $body): array {
    if (!array_key_exists('channelID', $body)) return [false, null];
    $v = $body['channelID'];
    if ($v === null || $v === '' || (int)$v <= 0) return [true, null];
    $stmt = $pdo->prepare('SELECT channelID FROM Channels WHERE channelID = ?');
    $stmt->execute([(int)$v]);
    $found = $stmt->fetchColumn();
    if ($found === false) {
        http_response_code(422);
        echo json_encode(['error' => 'That channel does not exist. Reload the page and pick it again.']);
        exit;
    }
    return [true, (int)$found];
}

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;
$slugParam = isset($_GET['slug']) ? trim((string)$_GET['slug']) : null;

// Done cards auto-archive off the board/grid this many days after their ETSY
// RELEASE DATE (they stay reachable via the archive view). Computed on the fly;
// nothing is stored.
//
// It used to count from statusChangedAt — when the card was dragged to Done —
// which measures when the admin work finished, not when the product launched.
// Those are routinely weeks apart in both directions: a card can sit in Done for
// a month before release day, and a launch can be marked done long afterwards.
// The release date is the event the whole board counts down to, so it is the one
// worth ageing from, and it means a product leaves the board a fixed time after
// it is actually out rather than a fixed time after somebody moved a card.
const ARCHIVE_DAYS = 60;

// The Etsy release date, under either name. `releaseDate` is the original field
// (and what every skill-generated Project Data.json sends); `etsyReleaseDate` is
// the name the form, the docs and the Metrics feed use for that same column
// now that Patreon has a date of its own. Whichever name the caller sends wins,
// so both vocabularies keep working and no import needed rewriting.
function etsyReleaseDateFrom(array $body) {
    if (array_key_exists('etsyReleaseDate', $body)) {
        return ($body['etsyReleaseDate'] ?? null) ?: null;
    }
    return ($body['releaseDate'] ?? null) ?: null;
}

// Normalize an incoming price to a canonical "0.00" string, or null when unset/invalid.
// Mirrors how releaseDate is coerced to a comparable value for history logging.
function normalizePrice($v) {
    if ($v === null || $v === '' || !is_numeric($v)) return null;
    return number_format((float)$v, 2, '.', '');
}

// Normalize a slug to lowercase, hyphenated form (e.g. "Midnight at the Manor"
// → "midnight-at-the-manor"). Returns null when empty. This is the identifier
// that must match the project's Dropbox folder name.
function normalizeSlug($v) {
    if ($v === null) return null;
    $s = strtolower(trim((string)$v));
    if ($s === '') return null;
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);   // non-alphanumerics → hyphen
    $s = trim($s, '-');                            // no leading/trailing hyphens
    return $s === '' ? null : $s;
}

// The longest project slug. The slug is the Etsy SKU Metrics matches sales
// on, and a pack's SKU is the slug plus "-exp" or "-host" (5 characters at
// most), so 27 keeps every SKU inside Etsy's 32 (sql/044).
const PROJECT_SLUG_MAX = 27;

// The types sold on Shopify, never Etsy, with no packs, so the SKU limit
// doesn't apply to them: an Online Puzzle (isDeskType(); its slug must equal
// the Puzzle Desk case's, and case slugs run longer) and an Interactive
// Mystery (an Immersive party game). Held only to what Projects.slug
// (VARCHAR 150) and a URL path can comfortably carry (2026-11-18). Mirrored
// as LONG_SLUG_TYPES in js/project-form.js.
const PROJECT_SLUG_MAX_LONG = 100;
const LONG_SLUG_TYPES = ['Online Puzzle', 'Interactive Mystery'];

/** The slug limit for a product type. */
function projectSlugMax($productType): int {
    $t = canonicalProductType((string) $productType);
    foreach (LONG_SLUG_TYPES as $long) {
        if (strcasecmp($t, $long) === 0) return PROJECT_SLUG_MAX_LONG;
    }
    // A Combo Puzzle is sold on Etsy too, so it keeps the Etsy SKU limit.
    return isDeskOnlyType($t) ? PROJECT_SLUG_MAX_LONG : PROJECT_SLUG_MAX;
}

// Derive a slug from the project name when none was supplied. A typed slug
// over the type's limit (projectSlugMax()) is refused, except one the project
// already has (a slug saved before the limit keeps saving). One made from the
// name is cut back to its last whole word instead, since nobody chose its
// length. $productType is the one the caller sent, else the saved one.
function slugFrom($slug, $projectName, $currentSlug = null, $productType = null) {
    $max = projectSlugMax($productType);
    $s = normalizeSlug($slug);
    if ($s !== null) {
        if (strlen($s) > $max && $s !== $currentSlug) {
            http_response_code(400);
            echo json_encode(['error' => 'The slug "' . $s . '" is ' . strlen($s) . ' characters. Slugs are '
                                       . $max . ' characters at most'
                                       . ($max === PROJECT_SLUG_MAX ? ' so the Etsy SKU fits (an Online Puzzle or Interactive Mystery may use up to ' . PROJECT_SLUG_MAX_LONG . ').' : '.')]);
            exit;
        }
        return $s;
    }
    $s = normalizeSlug($projectName);
    if ($s !== null && strlen($s) > $max) {
        $cut = substr($s, 0, $max);
        $at  = strrpos($cut, '-');
        $s   = trim($at ? substr($cut, 0, $at) : $cut, '-');
    }
    return $s;
}

// The product type a project save is for: the one the body names (the form
// and the import send it, since a new project has no Details row yet), else
// the saved one.
function slugTypeFor(PDO $pdo, array $body, ?int $id): ?string {
    $t = trim((string) ($body['productType'] ?? ''));
    if ($t !== '') return canonicalProductType($t);
    if ($id === null) return null;
    $st = $pdo->prepare('SELECT productType FROM Details WHERE projectID = ?');
    $st->execute([$id]);
    $saved = $st->fetchColumn();
    return $saved ? canonicalProductType($saved) : null;
}

// The free gift for joining the list (Details.freeOn, sql/038) owes nothing —
// not the Definition of Done (config/dod.php isFreeGift()) and not the "!"
// badge. The column is probed rather than named outright, so a database that
// hasn't run sql/038 yet still lists its projects instead of failing every read.
$FREE_ON_SQL = schemaHasColumn($pdo, 'Details', 'freeOn') ? 'd.freeOn' : 'NULL';

// The channel (sql/049) and its brand, when the registry exists. Probed, like
// freeOn, so a database without sql/049 still lists projects.
$HAS_CHANNEL = schemaHasColumn($pdo, 'Projects', 'channelID') && registryReady($pdo);
$CHANNEL_COLS = $HAS_CHANNEL
    ? 'p.channelID, ch.name AS channelName, br.name AS brandName'
    : 'NULL AS channelID, NULL AS channelName, NULL AS brandName';
$CHANNEL_JOIN = $HAS_CHANNEL
    ? ' LEFT JOIN Channels ch ON ch.channelID = p.channelID LEFT JOIN Brands br ON br.brandID = ch.brandID'
    : '';

// The grid's "!" badge. dodIncompleteCaseSql() (config/dod.php) builds it from
// the Definition-of-Done profiles, so the waivers (no mock-ups for elimination
// puzzles, no Etsy listing for products sold from their own site) follow
// Registry > Product Types; lib/insights.php runs the PHP twin.
registryLoadDodProfiles($pdo);
// The eCommerce platforms and their links (sql/062), probed like freeOn: the
// board grades the Definition of Done off these rows.
$HAS_PLATFORMS = schemaHasColumn($pdo, 'Details', 'salesPlatforms');
$PLATFORMS_SQL = $HAS_PLATFORMS ? 'd.salesPlatforms' : 'NULL';
$PLATFORM_COLS = $HAS_PLATFORMS
    ? 'd.salesPlatforms, d.patreonListing, d.amazonLink, d.shopifyLink, d.tptLink'
    : 'NULL AS salesPlatforms, d.patreonListing, NULL AS amazonLink, NULL AS shopifyLink, NULL AS tptLink';
$INCOMPLETE_CASE = dodIncompleteCaseSql($pdo, $FREE_ON_SQL, $PLATFORMS_SQL);

// Shared SELECT with isIncomplete CASE expression
$BASE_SELECT = "
  SELECT
    p.projectID, p.projectName, p.slug, p.landingPage, p.dateCreated, p.lastUpdated, p.status, p.releaseDate, p.releaseDate AS etsyReleaseDate, p.patreonReleaseDate, p.price,
    p.blocked, p.blockedReason, p.statusChangedAt, p.lane,
    $CHANNEL_COLS,
    d.`theme`,
    d.dropbox, d.listing, d.blurb, d.accessCode, d.solutionCode, d.sequenceLink, d.specialPage,
    d.pinterest, d.blog, d.socialMedia, d.email, d.patreonLive, d.isSpecial, d.productType,
    -- The escape room's own fields (sql/035). Selected here because the board
    -- runs the client-side Definition of Done straight off these rows.
    d.roomNumber, d.betaStartDate, d.betaEndDate, d.earlyReleaseDate, d.earlyReleasePrice, d.accessLiveDate,
    $FREE_ON_SQL AS freeOn,
    $PLATFORM_COLS,
    $INCOMPLETE_CASE AS isIncomplete
  FROM Projects p
  LEFT JOIN Details d ON d.projectID = p.projectID$CHANNEL_JOIN
";

/**
 * The grid's Next Release column: every release date a project has, on every
 * store it is sold on, and the soonest one still to come (else the latest one
 * already past). Adds `releaseDates` ([{platform, date}], date order),
 * `nextReleaseDate`, `nextReleasePlatform` and `nextReleasePast` to each row.
 *
 * Etsy and Patreon dates live in their own columns (Projects.releaseDate /
 * patreonReleaseDate) and count only when the store list includes them, or
 * when no list was ever recorded (salesPlatforms NULL, graded as before).
 * Every other store's date is its ProductPlatforms row, read in ONE query for
 * the whole list; a retired row is left out. An escape room adds its Early
 * Release and Access Live dates. Best-effort: without the registry tables only
 * the Etsy / Patreon / room dates are used.
 */
function addNextReleases(PDO $pdo, array &$rows): void {
    if (!$rows) return;
    $day = fn($v) => ($v && substr((string)$v, 0, 10) !== '0000-00-00') ? substr((string)$v, 0, 10) : null;

    $other = [];
    try {
        if (registryReady($pdo) && schemaHasTable($pdo, 'ProductPlatforms')) {
            $ids = array_map(fn($r) => (int)$r['projectID'], $rows);
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT pp.projectID, pp.plannedDate, pl.name FROM ProductPlatforms pp
                                     JOIN Platforms pl ON pl.platformID = pp.platformID
                                    WHERE pp.projectID IN ($in) AND pl.slug NOT IN ('etsy', 'patreon')
                                      AND pp.plannedDate IS NOT NULL AND pp.status <> 'retired'
                                    ORDER BY pl.sortOrder");
            $stmt->execute($ids);
            foreach ($stmt->fetchAll() as $pp) {
                if ($d = $day($pp['plannedDate'])) $other[(int)$pp['projectID']][] = ['platform' => $pp['name'], 'date' => $d];
            }
        }
    } catch (PDOException $e) {
        error_log('addNextReleases: ' . $e->getMessage());
    }

    $today = date('Y-m-d');
    foreach ($rows as &$r) {
        $stores = dodSalesPlatforms($r);   // null = never recorded
        $sells  = fn($k) => $stores === null || in_array($k, $stores, true);
        $dates  = [];
        if ($sells('etsy')    && ($d = $day($r['releaseDate'] ?? null)))        $dates[] = ['platform' => 'Etsy',    'date' => $d];
        if ($sells('patreon') && ($d = $day($r['patreonReleaseDate'] ?? null))) $dates[] = ['platform' => 'Patreon', 'date' => $d];
        foreach ($other[(int)$r['projectID']] ?? [] as $o) $dates[] = $o;
        if ($d = $day($r['earlyReleaseDate'] ?? null)) $dates[] = ['platform' => 'Early Release', 'date' => $d];
        if ($d = $day($r['accessLiveDate'] ?? null))   $dates[] = ['platform' => 'Access Live',   'date' => $d];
        usort($dates, fn($a, $b) => strcmp($a['date'], $b['date']));

        $next = null;
        foreach ($dates as $x) { if ($x['date'] >= $today) { $next = $x; break; } }
        $past = $next === null && $dates;
        if ($past) $next = end($dates);

        $r['releaseDates']        = $dates;
        $r['nextReleaseDate']     = $next['date'] ?? null;
        // Two stores launching the same day are both named ("Shopify, Puzzle Desk").
        $r['nextReleasePlatform'] = $next
            ? implode(', ', array_unique(array_map(fn($x) => $x['platform'],
                  array_filter($dates, fn($x) => $x['date'] === $next['date']))))
            : null;
        $r['nextReleasePast']     = (bool)$past;
    }
    unset($r);
}

// ── GET /api/projects  or  GET /api/projects/:id ──────────────────────────────
if ($method === 'GET') {

    // Lookup by slug (used by the JSON importer to find the project to update).
    // Returns the single matching project, or 404 when no project has that slug.
    if ($slugParam !== null && $slugParam !== '') {
        try {
            $stmt = $pdo->prepare($BASE_SELECT . ' WHERE p.slug = ?');
            $stmt->execute([$slugParam]);
            $row = $stmt->fetch();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'No project with that slug']);
                exit;
            }
            $row['isIncomplete'] = (bool)$row['isIncomplete'];
            $row['blocked']      = (bool)$row['blocked'];
            echo json_encode($row);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to retrieve project', 'detail' => errorDetail($e)]);
        }
        exit;
    }

    // Single project
    if ($id !== null) {
        try {
            $stmt = $pdo->prepare($BASE_SELECT . ' WHERE p.projectID = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'Project not found']);
                exit;
            }
            $row['isIncomplete'] = (bool)$row['isIncomplete'];
            $row['blocked']      = (bool)$row['blocked'];
            echo json_encode($row);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to retrieve project', 'detail' => errorDetail($e)]);
        }
        exit;
    }

    // List with optional search and option filter
    try {
        $search = trim($_GET['search'] ?? '');
        $option = trim($_GET['option'] ?? '');
        $sql    = $BASE_SELECT;
        $params = [];
        $wheres = [];

        if ($search !== '') {
            $term     = '%' . $search . '%';
            $wheres[] = '(p.projectName LIKE ? OR CAST(p.projectID AS CHAR) LIKE ?)';
            $params[] = $term;
            $params[] = $term;
        }

        if ($option !== '') {
            $wheres[] = 'd.`theme` = ?';
            $params[] = $option;
        }

        // Auto-archive: Done cards whose ETSY RELEASE DATE is more than
        // ARCHIVE_DAYS ago. Default view hides them; ?archived=1 shows only them.
        //
        // A Done card with NO Etsy release date never archives, deliberately: it
        // has no launch to age from, so archiving it would be measuring nothing.
        // That is also a signal worth leaving on the board — the Definition of
        // Done requires that date before Review, so a Done card without one is a
        // record with a hole in it, and hiding it after sixty days is how it
        // would stay that way. Same IS NOT NULL guard the old rule used, for a
        // different reason.
        //
        // Compared as a DATE, not a datetime: releaseDate is a DATE column, and
        // the cutoff is built in the server timezone (America/Chicago, set in
        // config/db.php) so "sixty days ago" means the same calendar day the
        // board's own countdowns use.
        //
        // An ESCAPE ROOM has no Etsy release date by design (sql/035), so it
        // ages from its ACCESS LIVE date instead — its launch. COALESCE is safe
        // because only a room ever has that column set, and a room with neither
        // date stays on the board for the same "record with a hole" reason.
        $archived     = trim($_GET['archived'] ?? '');
        $cutoff       = date('Y-m-d', strtotime('-' . ARCHIVE_DAYS . ' days'));
        $archivedExpr = "(p.status = 'Done' AND COALESCE(p.releaseDate, d.accessLiveDate) IS NOT NULL"
                      . " AND COALESCE(p.releaseDate, d.accessLiveDate) < ?)";
        // The form's Archive option (sql/070) archives a Done card at once.
        if (schemaHasColumn($pdo, 'Projects', 'archivedAt')) {
            $archivedExpr = "(" . $archivedExpr . " OR (p.status = 'Done' AND p.archivedAt IS NOT NULL))";
        }
        if ($archived === '1') {
            $wheres[] = $archivedExpr;
            $params[] = $cutoff;
        } else {
            $wheres[] = 'NOT ' . $archivedExpr;
            $params[] = $cutoff;
        }

        // The Icebox: work deliberately deferred past the current horizon, so
        // the Backlog stays small enough to scan. Same shape as the archive
        // above — a FILTER, not a board column. Default view hides iced cards;
        // ?icebox=1 shows only them.
        //
        // This is also what keeps them OFF THE BOARD: js/board.js fetches this
        // endpoint with no parameters, so excluding them here means board.js
        // never has to know the status exists. Doing it there instead would put
        // the rule in two places and let the grid and the board disagree.
        //
        // Unlike the archive there is no date in it: a card is iced because
        // somebody decided so, not because time passed. The NULL guard matters —
        // status is a nullable VARCHAR, and `status <> 'Icebox'` alone is NULL
        // (not true) for a row that has none, which would hide it.
        $iceboxView = trim($_GET['icebox'] ?? '') === '1';
        if ($iceboxView) {
            $wheres[] = 'p.status = ?';
        } else {
            $wheres[] = '(p.status IS NULL OR p.status <> ?)';
        }
        $params[] = ICEBOX_STATUS;

        if ($wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $wheres);
        }

        $sql .= ' ORDER BY p.lastUpdated DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['isIncomplete'] = (bool)$r['isIncomplete'];
            $r['blocked']      = (bool)$r['blocked'];
        }
        unset($r);

        addNextReleases($pdo, $rows);

        echo json_encode($rows);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to retrieve projects', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── POST /api/projects ────────────────────────────────────────────────────────
if ($method === 'POST') {
    try {
        $body        = json_decode(file_get_contents('php://input'), true) ?? [];
        $projectName = trim($body['projectName'] ?? '');
        $status      = trim($body['status'] ?? 'Backlog') ?: 'Backlog';
        $forceDone   = ($status === 'Archive') || (!empty($body['forceDone']) && $status === 'Done');
        if ($status === 'Archive') $status = 'Done';   // the form's force-Done option
        $releaseDate = etsyReleaseDateFrom($body);
        $patreonReleaseDate = ($body['patreonReleaseDate'] ?? null) ?: null;
        $price       = normalizePrice($body['price'] ?? null);
        $landingPage = array_key_exists('landingPage', $body) ? ((trim((string)$body['landingPage']) !== '') ? trim((string)$body['landingPage']) : null) : null;
        $blocked       = !empty($body['blocked']) ? 1 : 0;
        $blockedReason = ($body['blockedReason'] ?? null) ?: null;
        $lane          = ($body['lane'] ?? null) ? trim((string)$body['lane']) : null;

        if ($projectName === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Project name is required']);
            exit;
        }

        // Enforce the Kanban WIP limit for new cards created directly In Progress.
        if ($status === 'In Progress' && inProgressCount($pdo) >= WIP_LIMIT) {
            http_response_code(409);
            echo json_encode([
                'error'    => 'WIP limit reached: only ' . WIP_LIMIT . ' projects can be In Progress at once.',
                'wipLimit' => true,
            ]);
            exit;
        }

        $slug  = slugFrom($body['slug'] ?? null, $projectName, null, slugTypeFor($pdo, $body, null));
        $now   = date('Y-m-d H:i:s');
        $newId = (int)$pdo->query('SELECT COALESCE(MAX(projectID), 0) + 1 FROM Projects')->fetchColumn();

        $stmt = $pdo->prepare(
            'INSERT INTO Projects (projectID, projectName, slug, landingPage, lane, dateCreated, lastUpdated, statusChangedAt, status, releaseDate, patreonReleaseDate, price, blocked, blockedReason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$newId, $projectName, $slug, $landingPage, $lane, $now, $now, $now, $status, $releaseDate, $patreonReleaseDate, $price, $blocked, $blockedReason]);

        // The channel (sql/049), written separately so a database without the
        // column still creates projects.
        if ($HAS_CHANNEL) {
            [$sent, $channelID] = channelFromBody($pdo, $body);
            if ($sent && $channelID !== null) {
                $pdo->prepare('UPDATE Projects SET channelID = ? WHERE projectID = ?')->execute([$channelID, $newId]);
            }
        }

        // Log the initial status as the first StatusHistory entry (drives metrics).
        // CHANGED_BY_ADMIN throughout this file: every write here came off the
        // form or the board. The MCP write tools pass 'AI' instead — see
        // lib/project-write.php and sql/032-034.
        logStatusChange($pdo, $newId, null, $status, $now, $forceDone ? CHANGED_BY_ADMIN_FORCED : CHANGED_BY_ADMIN);
        if ($forceDone) projectSetArchived($pdo, $newId, true);   // sql/070
        $archiveResult = $forceDone ? completeProjectActionItems([$projectName]) : null;

        // Record the initial release date (if any) as the first history entry
        if ($releaseDate !== null) {
            logReleaseDateChange($pdo, $newId, null, $releaseDate, CHANGED_BY_ADMIN);
        }

        // Record the initial price (if any) as the first history entry
        if ($price !== null) {
            logPriceChange($pdo, $newId, null, $price, CHANGED_BY_ADMIN);
        }

        $stmt = $pdo->prepare($BASE_SELECT . ' WHERE p.projectID = ?');
        $stmt->execute([$newId]);
        $row = $stmt->fetch();
        $row['isIncomplete'] = (bool)$row['isIncomplete'];
        $row['blocked']      = (bool)$row['blocked'];
        if ($archiveResult !== null) $row['archive'] = $archiveResult;

        http_response_code(201);
        echo json_encode($row);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' && stripos($e->getMessage(), 'slug') !== false) {
            http_response_code(409);
            echo json_encode(['error' => "Another project already uses the slug \"$slug\". Pick a different one."]);
            exit;
        }
        http_response_code(500);
        echo json_encode(['error' => 'Failed to create project', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── PUT /api/projects/:id ─────────────────────────────────────────────────────
if ($method === 'PUT') {
    if ($id === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Project ID is required']);
        exit;
    }

    try {
        $body        = json_decode(file_get_contents('php://input'), true) ?? [];
        $projectName = trim($body['projectName'] ?? '');
        $status      = trim($body['status'] ?? 'Backlog') ?: 'Backlog';
        // ARCHIVE (the form's Status select): set the card to Done WITHOUT the
        // Definition of Done or the blocked check. Sent as status "Archive" or
        // as Done + forceDone:true; stored as plain Done, and logged in
        // StatusHistory as 'admin-forced' so the bypass shows on audit.
        $forceDone = ($status === 'Archive') || (!empty($body['forceDone']) && $status === 'Done');
        if ($status === 'Archive') $status = 'Done';
        $releaseDate = etsyReleaseDateFrom($body);
        // An Escape Room (or another product sold from its own site) is never
        // on Etsy, so it never keeps an Etsy release date, whatever the caller
        // sent (see projectIsEscapeRoom()). A stored
        // one is cleared by this save and logged as a change like any other.
        if (projectIsEscapeRoom($pdo, $id)) {
            $releaseDate = null;
        }
        $price       = normalizePrice($body['price'] ?? null);
        $landingPage = array_key_exists('landingPage', $body) ? ((trim((string)$body['landingPage']) !== '') ? trim((string)$body['landingPage']) : null) : null;

        if ($projectName === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Project name is required']);
            exit;
        }

        $currentSlug = $pdo->prepare('SELECT slug FROM Projects WHERE projectID = ?');
        $currentSlug->execute([$id]);
        $slug = slugFrom($body['slug'] ?? null, $projectName, $currentSlug->fetchColumn() ?: null, slugTypeFor($pdo, $body, $id));

        // Capture the full existing row: release date + price for history logging,
        // and status/blocked/statusChangedAt for the Definition-of-Done gate.
        $oldRow = $pdo->prepare('SELECT projectName, status, releaseDate, patreonReleaseDate, price, blocked, blockedReason, statusChangedAt, lane FROM Projects WHERE projectID = ?');
        $oldRow->execute([$id]);
        $existing = $oldRow->fetch();
        if (!$existing) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }
        $oldStatus = $existing['status'] ?? 'Backlog';

        // Preserved when the caller omits it, the same way blocked/lane are: a
        // board drag posts no Patreon date and must not clear one.
        $patreonReleaseDate = array_key_exists('patreonReleaseDate', $body)
            ? (($body['patreonReleaseDate'] ?? null) ?: null)
            : ($existing['patreonReleaseDate'] ?? null);

        // blocked / blockedReason / lane are preserved when the caller omits them, so a
        // board drag (which touches none of them) can't accidentally clear the flag or lane.
        $blocked       = array_key_exists('blocked', $body)       ? (!empty($body['blocked']) ? 1 : 0) : (int)$existing['blocked'];
        $blockedReason = array_key_exists('blockedReason', $body) ? (($body['blockedReason'] ?? null) ?: null) : ($existing['blockedReason'] ?? null);
        $lane          = array_key_exists('lane', $body)          ? (($body['lane'] ?? null) ? trim((string)$body['lane']) : null) : ($existing['lane'] ?? null);

        // ── Definition of Done gate (enforced only on a forward transition) ──────
        $movingForward = kanbanOrder($status) > kanbanOrder($oldStatus);

        // A blocked card may not advance until it is unblocked (in this same request
        // or a prior one). Uses the incoming blocked value so unblock+move works.
        if ($blocked === 1 && $movingForward && !$forceDone) {
            http_response_code(422);
            echo json_encode([
                'error'   => 'This card is blocked' . ($blockedReason ? ': ' . $blockedReason : '') . '. Unblock it before advancing.',
                'blocked' => true,
            ]);
            exit;
        }

        // When entering Review/Done, all requirements must be met. Validated
        // against the INCOMING project fields plus the persisted Details row, so
        // a save that supplies a missing value and moves the card in one request
        // passes on its own new data.
        // projectDodMissing() (lib/project-write.php) fetches the Details row,
        // asks the Puzzles DB for the vault context when — and only when — the
        // type needs it, and runs config/dod.php. mcp.php's move_status calls
        // the same function, so both surfaces gate on identical rules.
        if (!$forceDone && $status !== $oldStatus && ($status === 'Review' || $status === 'Done')) {
            $dodFields = [
                'releaseDate'        => $releaseDate,
                'patreonReleaseDate' => $patreonReleaseDate,
                'price'              => $price,
                'landingPage'        => $landingPage,
            ];
            // The product line as it will stand after this save (DOD_REQUIRE_CHANNEL).
            if ($HAS_CHANNEL) {
                $dodFields['channelID'] = array_key_exists('channelID', $body)
                    ? (((int)($body['channelID'] ?? 0)) ?: null) : ($existing['channelID'] ?? null);
            }
            $missing = projectDodMissing($pdo, $id, $status, $dodFields);

            if ($missing) {
                http_response_code(422);
                echo json_encode([
                    'error'      => "Can't move to $status — missing: " . implode(', ', $missing) . '.',
                    'missing'    => $missing,
                    'dodBlocked' => true,
                ]);
                exit;
            }
        }

        // Enforce the Kanban WIP limit when a card is moving INTO In Progress.
        // Exclude this project from the count so a card already there is fine.
        if ($status === 'In Progress' && inProgressCount($pdo, $id) >= WIP_LIMIT) {
            http_response_code(409);
            echo json_encode([
                'error'    => 'WIP limit reached: only ' . WIP_LIMIT . ' projects can be In Progress at once.',
                'wipLimit' => true,
            ]);
            exit;
        }

        // Release date + price change tracking (values come from the row fetched above)
        $oldReleaseDate = ($existing['releaseDate'] !== null) ? $existing['releaseDate'] : null;
        $oldPrice       = ($existing['price'] !== null) ? normalizePrice($existing['price']) : null;

        // The release dates as they stood BEFORE this save, which is what the
        // project's whole plan was scheduled against. Captured here, used after
        // the UPDATE to drag that plan along — see the reschedule block below.
        $oldAnchors = [
            DATE_ANCHOR_ETSY    => $oldReleaseDate ? substr((string) $oldReleaseDate, 0, 10) : null,
            DATE_ANCHOR_PATREON => !empty($existing['patreonReleaseDate'])
                                    ? substr((string) $existing['patreonReleaseDate'], 0, 10) : null,
        ];

        $now = date('Y-m-d H:i:s');
        // Stamp statusChangedAt only when the card actually changes column (drives
        // card aging); otherwise preserve the existing timestamp.
        $statusChangedAt = ($status !== $oldStatus) ? $now : ($existing['statusChangedAt'] ?? $now);

        $stmt = $pdo->prepare(
            'UPDATE Projects SET projectName = ?, slug = ?, landingPage = ?, lane = ?, lastUpdated = ?, statusChangedAt = ?, status = ?, releaseDate = ?, patreonReleaseDate = ?, price = ?, blocked = ?, blockedReason = ? WHERE projectID = ?'
        );
        $stmt->execute([$projectName, $slug, $landingPage, $lane, $now, $statusChangedAt, $status, $releaseDate, $patreonReleaseDate, $price, $blocked, $blockedReason, $id]);

        // The channel (sql/049): only when sent, so a board drag keeps it. A
        // change is a registry write, logged to RegistryChangeLog.
        if ($HAS_CHANNEL) {
            [$sent, $channelID] = channelFromBody($pdo, $body);
            if ($sent) {
                $cur = $pdo->prepare('SELECT channelID FROM Projects WHERE projectID = ?');
                $cur->execute([$id]);
                $was = $cur->fetchColumn();
                $was = $was === null || $was === false ? null : (int)$was;
                if ($was !== $channelID) {
                    $pdo->prepare('UPDATE Projects SET channelID = ? WHERE projectID = ?')->execute([$channelID, $id]);
                    registryBump($pdo, 'project_channel', $id, 'update', ['channelID' => $was], ['channelID' => $channelID]);
                }
            }
        }

        // Log the status transition (drives cycle/lead-time metrics).
        if ($status !== $oldStatus) {
            logStatusChange($pdo, $id, $oldStatus, $status, $now, $forceDone ? CHANGED_BY_ADMIN_FORCED : CHANGED_BY_ADMIN);
        }
        // Archive takes the card off the grid and board now; leaving Done
        // brings it back (sql/070; skipped without the column).
        if ($forceDone)              projectSetArchived($pdo, $id, true);
        elseif ($status !== 'Done')  projectSetArchived($pdo, $id, false);
        // Archive also marks every open action item in Priorities done.
        $archiveResult = $forceDone
            ? completeProjectActionItems([$projectName, $existing['projectName'] ?? ''])
            : null;

        // Log the release-date change (covers set, clear, and reschedule)
        if ($oldReleaseDate !== $releaseDate) {
            logReleaseDateChange($pdo, $id, $oldReleaseDate, $releaseDate, CHANGED_BY_ADMIN);
        }

        // Log the price change (covers set, clear, and re-price)
        if ($oldPrice !== $price) {
            logPriceChange($pdo, $id, $oldPrice, $price, CHANGED_BY_ADMIN);
        }

        // ── Reschedule: drag the plan along with the dates ──────────────────
        //
        // rescheduleProjectPlan() (lib/project-write.php) moves the Important
        // Dates milestones with their anchor and shifts the Priorities action
        // items as a block. mcp.php's set_release_date calls the same function,
        // so a date moved from a chat drags the same plan a form save does.
        //
        // NOT wrapped into the save's success: the project row is already
        // updated and the user is watching, so a failure here is REPORTED and
        // the save stands. Losing a correct save over a bookkeeping follow-up
        // would be the worse trade.
        $newAnchors = [
            DATE_ANCHOR_ETSY    => $releaseDate        ? substr((string) $releaseDate, 0, 10)        : null,
            DATE_ANCHOR_PATREON => $patreonReleaseDate ? substr((string) $patreonReleaseDate, 0, 10) : null,
        ];
        $reschedule = rescheduleProjectPlan($pdo, $id, $projectName, $oldAnchors, $newAnchors);

        $stmt = $pdo->prepare($BASE_SELECT . ' WHERE p.projectID = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }

        $row['isIncomplete'] = (bool)$row['isIncomplete'];
        $row['blocked']      = (bool)$row['blocked'];
        // What the reschedule moved, so the form can say so rather than leaving
        // the user to notice that the Important Dates card changed underneath
        // them. Always present, empty when nothing moved.
        $row['reschedule']   = $reschedule;
        if ($archiveResult !== null) $row['archive'] = $archiveResult;
        echo json_encode($row);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update project', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

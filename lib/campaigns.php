<?php
/**
 * Seasonal campaigns (docs/Campaigns_Plan.md, sql/071).
 *
 * Products that launch for the same BRAND in the same SEASON form one
 * campaign ("Halloween 2026 · Simply Creative Puzzles"); an Anytime product
 * (or one with no season) is grouped by brand + launch month ("March 2027 ·
 * Simply Creative Puzzles"). Promotion work is done once per campaign: a
 * marketing-timeline item that carries `campaign_kind` + `campaign_step` JOINS
 * an open campaign task with the same step whose due date is inside the item's
 * `campaign_window`, instead of adding a task of its own. The task already
 * planned never moves; a product it doesn't suit gets a new campaign task.
 *
 * Kinds and their scope:
 *   email, giveaway  - one mailing list, so they join only within the same
 *                      product line (channel), not just the same brand;
 *   social           - brand-wide;
 *   filming          - recorded, never joined: each product films its own
 *                      session, booked near the others (get_campaign shows them).
 *
 * The Priorities side is written by lib/priorities-sync.php; this file holds
 * the tracker-side reads. Everything here is read-only except the two writers
 * at the end, which prioritiesImportItems() calls after its own commit.
 */

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/seasons.php';
require_once __DIR__ . '/../config/dod.php';

/** kind => scope ('channel' = same product line, 'brand' = whole brand). */
const CAMPAIGN_KINDS = [
    'email'    => 'channel',
    'social'   => 'brand',
    'giveaway' => 'channel',
    'filming'  => 'channel',
];

/** Kinds that are recorded but never joined. */
const CAMPAIGN_NEVER_JOIN = ['filming'];

/**
 * The step names every skill uses, with the title a shared task gets.
 * An unknown step is still accepted (it joins only its own name); its task
 * keeps the item's own title.
 */
const CAMPAIGN_STEPS = [
    'teaser_email'    => ['kind' => 'email',    'title' => 'Send the teaser email'],
    'launch_email'    => ['kind' => 'email',    'title' => 'Send the launch email'],
    'review_email'    => ['kind' => 'email',    'title' => 'Send the review-request email'],
    'social_schedule' => ['kind' => 'social',   'title' => 'Schedule the campaign social content'],
    'ads_outreach'    => ['kind' => 'social',   'title' => 'Ads and outreach'],
    'promotion_push'  => ['kind' => 'social',   'title' => 'Run the campaign promotion'],
    'promotion_end'   => ['kind' => 'social',   'title' => 'End the campaign promotion'],
    'giveaway'        => ['kind' => 'giveaway', 'title' => 'Run the campaign giveaway'],
    'filming_day'     => ['kind' => 'filming',  'title' => 'Filming day'],
];

/** Days either side of the due date when an item sends no campaign_window. */
const CAMPAIGN_DEFAULT_WINDOW_DAYS = 3;

/** Minutes added to a shared task's duration for each product that joins it. */
const CAMPAIGN_JOIN_MINUTES = 15;

function campaignsReady(PDO $pdo): bool {
    return schemaHasTable($pdo, 'CampaignTasks') && schemaHasTable($pdo, 'CampaignTaskProducts');
}

/** A valid step name, or null. */
function campaignStepName($raw): ?string {
    $s = strtolower(trim((string)($raw ?? '')));
    return preg_match('/^[a-z0-9_]{1,40}$/', $s) ? $s : null;
}

function campaignDay($v): ?string {
    $v = substr(trim((string)($v ?? '')), 0, 10);
    if ($v === '' || $v === '0000-00-00') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}

/**
 * The project's launch: the earliest PUBLIC release date (Etsy, Shopify,
 * Amazon, the Puzzle Desk, a room's Early Release / Access Live). The Patreon
 * date is early access, so it is used only when there is nothing else, and not
 * at all with $patreonFallback = false (the launch posts, lib/launch-posts.php).
 */
function campaignLaunchDate(PDO $pdo, int $projectID, bool $patreonFallback = true): ?string {
    $s = $pdo->prepare('SELECT p.releaseDate, p.patreonReleaseDate, d.* FROM Projects p
                          LEFT JOIN Details d ON d.projectID = p.projectID WHERE p.projectID = ?');
    $s->execute([$projectID]);
    $r = $s->fetch();
    if (!$r) return null;
    $stores = dodSalesPlatforms($r);
    $dates = [];
    if (($stores === null || in_array('etsy', $stores, true)) && ($d = campaignDay($r['releaseDate'] ?? null))) $dates[] = $d;
    foreach (['earlyReleaseDate', 'accessLiveDate'] as $c) if ($d = campaignDay($r[$c] ?? null)) $dates[] = $d;
    try {
        if (schemaHasTable($pdo, 'ProductPlatforms') && schemaHasTable($pdo, 'Platforms')) {
            $q = $pdo->prepare("SELECT pp.plannedDate FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
                                 WHERE pp.projectID = ? AND pl.slug NOT IN ('etsy', 'patreon')
                                   AND pp.plannedDate IS NOT NULL AND pp.status <> 'retired'");
            $q->execute([$projectID]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $v) if ($d = campaignDay($v)) $dates[] = $d;
        }
    } catch (PDOException $e) {
        error_log('campaignLaunchDate: ' . $e->getMessage());
    }
    if ($dates) { sort($dates); return $dates[0]; }
    return $patreonFallback ? campaignDay($r['patreonReleaseDate'] ?? null) : null;
}

/** One season's ranges around $year, oldest first: [[start, end, startYear], ...]. */
function campaignSeasonRanges(PDO $pdo, string $key, int $year): array {
    static $cal = [];
    $out = [];
    foreach ([$year - 1, $year, $year + 1] as $y) {
        if (!isset($cal[$y])) $cal[$y] = seasonCalendar($pdo, $y);
        foreach ($cal[$y] as $s) {
            if ($s['key'] === $key && $s['range']) $out[] = [$s['range']['start'], $s['range']['end'], $y];
        }
    }
    usort($out, fn($a, $b) => strcmp($a[0], $b[0]));
    return $out;
}

/**
 * The campaign a project belongs to:
 *   ['ok' => true, 'key', 'name', 'period', 'brandID', 'brandName', 'channelID',
 *    'channelName', 'seasonKey', 'seasonLabel', 'range' => [start, end]|null, 'launchDate']
 * or ['ok' => false, 'reason'] when it has none (no product line, no dates).
 * $launchDate overrides the project's own (for a timeline item dated before
 * the project's dates are saved).
 */
function campaignForProject(PDO $pdo, int $projectID, ?string $launchDate = null): array {
    if (!schemaHasColumn($pdo, 'Projects', 'channelID')) return ['ok' => false, 'reason' => 'The registry (sql/049) is not set up, so projects have no product line.'];
    $s = $pdo->prepare('SELECT p.projectID, p.projectName, c.channelID, c.name AS channelName, b.brandID, b.name AS brandName
                          FROM Projects p JOIN Channels c ON c.channelID = p.channelID JOIN Brands b ON b.brandID = c.brandID
                         WHERE p.projectID = ?');
    $s->execute([$projectID]);
    $p = $s->fetch();
    if (!$p) return ['ok' => false, 'reason' => 'The project has no product line, so it has no brand to run a campaign for.'];

    $seasonKey = null;
    if (schemaHasColumn($pdo, 'Details', 'season')) {
        $q = $pdo->prepare('SELECT season FROM Details WHERE projectID = ?');
        $q->execute([$projectID]);
        $seasonKey = trim((string)$q->fetchColumn()) ?: null;
    }
    $launch = campaignDay($launchDate) ?? campaignLaunchDate($pdo, $projectID);
    return campaignBuild($pdo, $p, $seasonKey, $launch);
}

/**
 * The campaign for a product line, season and launch date, whether or not the
 * product is in the tracker yet (a skill plans before it imports). $line is
 * ['channelID', 'channelName', 'brandID', 'brandName']. Same answer shape as
 * campaignForProject().
 */
function campaignBuild(PDO $pdo, array $line, ?string $seasonKey, ?string $launch): array {
    $season = null;
    if ($seasonKey !== null && $seasonKey !== '' && $seasonKey !== 'anytime') {
        foreach (seasonsAll($pdo, false) as $row) {
            if ($row['seasonKey'] === $seasonKey && ($row['rangeRule'] ?? '') !== 'none') $season = $row;
        }
    }
    $launch = campaignDay($launch);
    $brandID = (int)$line['brandID'];
    $base = ['ok' => true, 'brandID' => $brandID, 'brandName' => $line['brandName'],
             'channelID' => (int)$line['channelID'], 'channelName' => $line['channelName'], 'launchDate' => $launch];

    if ($season) {
        $label = $season['label'];
        $pivot = $launch ?? date('Y-m-d');
        $range = null;
        foreach (campaignSeasonRanges($pdo, $seasonKey, (int)substr($pivot, 0, 4)) as $r) {
            if ($r[1] >= $pivot) { $range = $r; break; }   // the range it falls in, or the coming one
        }
        $year = $range ? (int)substr($range[0], 0, 4) : (int)substr($pivot, 0, 4);
        // A range that crosses New Year is named for the year it ends in (New Year's 2027).
        if ($range && substr($range[0], 0, 4) !== substr($range[1], 0, 4) && substr($range[1], 5) <= '01-15') $year = (int)substr($range[1], 0, 4);
        $period = "$label $year";
        return $base + [
            'key' => "b$brandID:season:$seasonKey:$year",
            'name' => "$period · {$line['brandName']}", 'period' => $period,
            'seasonKey' => $seasonKey, 'seasonLabel' => $label,
            'range' => $range ? [$range[0], $range[1]] : null,
        ];
    }

    if ($launch === null) return ['ok' => false, 'reason' => 'An Anytime product is grouped by its launch month, and this one has no release date yet.'];
    $ym = substr($launch, 0, 7);
    $period = (new DateTimeImmutable("$ym-01"))->format('F Y');
    return $base + [
        'key' => "b$brandID:month:$ym",
        'name' => "$period · {$line['brandName']}", 'period' => $period,
        'seasonKey' => $seasonKey ?: null, 'seasonLabel' => null,
        'range' => [$ym . '-01', (new DateTimeImmutable("$ym-01"))->format('Y-m-t')],
    ];
}

/** The product line row campaignBuild() needs, by channel id; null when unknown. */
function campaignLine(PDO $pdo, int $channelID): ?array {
    $s = $pdo->prepare('SELECT c.channelID, c.name AS channelName, b.brandID, b.name AS brandName
                          FROM Channels c JOIN Brands b ON b.brandID = c.brandID WHERE c.channelID = ?');
    $s->execute([$channelID]);
    return $s->fetch() ?: null;
}

/**
 * Open campaign tasks a timeline item could join, nearest its due date first.
 * Only rows of the tracker are read; whether the Priorities task is still open
 * is checked by the caller (it holds that connection).
 */
function campaignJoinCandidates(PDO $pdo, array $campaign, string $kind, string $step, string $from, string $to, string $due): array {
    if (in_array($kind, CAMPAIGN_NEVER_JOIN, true)) return [];
    $sql = 'SELECT * FROM CampaignTasks WHERE campaignKey = ? AND step = ? AND dueDate BETWEEN ? AND ?';
    $args = [$campaign['key'], $step, $from, $to];
    if ((CAMPAIGN_KINDS[$kind] ?? 'brand') === 'channel') { $sql .= ' AND channelID = ?'; $args[] = $campaign['channelID']; }
    $sql .= ' ORDER BY ABS(DATEDIFF(dueDate, ?)), campaignTaskID';
    $args[] = $due;
    $s = $pdo->prepare($sql);
    $s->execute($args);
    return $s->fetchAll();
}

/** Products on a campaign task: [projectID => projectName]. */
function campaignTaskProducts(PDO $pdo, int $campaignTaskID): array {
    $s = $pdo->prepare('SELECT p.projectID, p.projectName FROM CampaignTaskProducts ctp JOIN Projects p ON p.projectID = ctp.projectID
                         WHERE ctp.campaignTaskID = ? ORDER BY ctp.addedAt, p.projectName');
    $s->execute([$campaignTaskID]);
    $out = [];
    foreach ($s->fetchAll() as $r) $out[(int)$r['projectID']] = $r['projectName'];
    return $out;
}

/** Record a new campaign task and its first product. Returns its id. */
function campaignRecordTask(PDO $pdo, array $campaign, string $kind, string $step, int $priorityID, string $title, ?string $due, int $projectID): int {
    $scoped = (CAMPAIGN_KINDS[$kind] ?? 'brand') === 'channel';
    $pdo->prepare('INSERT INTO CampaignTasks (campaignKey, campaignName, brandID, channelID, kind, step, priorityID, title, dueDate)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$campaign['key'], mb_substr($campaign['name'], 0, 150), $campaign['brandID'],
                   $scoped ? $campaign['channelID'] : null, $kind, $step, $priorityID, mb_substr($title, 0, 200), $due]);
    $id = (int)$pdo->lastInsertId();
    campaignAddProduct($pdo, $id, $projectID);
    return $id;
}

function campaignAddProduct(PDO $pdo, int $campaignTaskID, int $projectID): void {
    $pdo->prepare('INSERT IGNORE INTO CampaignTaskProducts (campaignTaskID, projectID) VALUES (?, ?)')->execute([$campaignTaskID, $projectID]);
}

/** Every campaign task a project is on: rows of CampaignTasks. */
function campaignTasksForProject(PDO $pdo, int $projectID): array {
    if (!campaignsReady($pdo)) return [];
    $s = $pdo->prepare('SELECT ct.* FROM CampaignTasks ct JOIN CampaignTaskProducts ctp ON ctp.campaignTaskID = ct.campaignTaskID
                         WHERE ctp.projectID = ? ORDER BY ct.dueDate, ct.campaignTaskID');
    $s->execute([$projectID]);
    return $s->fetchAll();
}

/**
 * A campaign as the MCP tool and the skills see it: the campaign, its products
 * and every task with its products and (when Priorities answers) whether it is
 * done. $priorities is the Priorities PDO, or null to leave `completed` out.
 */
function campaignSummary(PDO $pdo, array $campaign, ?PDO $priorities = null): array {
    $s = $pdo->prepare('SELECT * FROM CampaignTasks WHERE campaignKey = ? ORDER BY dueDate, campaignTaskID');
    $s->execute([$campaign['key']]);
    $tasks = $s->fetchAll();
    $done = [];
    if ($priorities && $tasks) {
        $ids = array_map(fn($t) => (int)$t['priorityID'], $tasks);
        $q = $priorities->prepare('SELECT priorityID, isCompleted, dueDate FROM Priorities WHERE priorityID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute($ids);
        foreach ($q->fetchAll() as $r) $done[(int)$r['priorityID']] = $r;
    }
    $channels = [];
    $products = [];
    $outTasks = [];
    foreach ($tasks as $t) {
        $names = campaignTaskProducts($pdo, (int)$t['campaignTaskID']);
        foreach ($names as $pid => $n) $products[$pid] = $n;
        $row = [
            'kind' => $t['kind'], 'step' => $t['step'], 'title' => $t['title'],
            'dueDate' => isset($done[(int)$t['priorityID']]) ? campaignDay($done[(int)$t['priorityID']]['dueDate']) : campaignDay($t['dueDate']),
            'productLine' => null, 'products' => array_values($names), 'priorityID' => (int)$t['priorityID'],
        ];
        if ($t['channelID'] !== null) {
            if (!isset($channels[(int)$t['channelID']])) {
                $c = $pdo->prepare('SELECT name FROM Channels WHERE channelID = ?');
                $c->execute([(int)$t['channelID']]);
                $channels[(int)$t['channelID']] = (string)$c->fetchColumn();
            }
            $row['productLine'] = $channels[(int)$t['channelID']];
        }
        if ($priorities) {
            $p = $done[(int)$t['priorityID']] ?? null;
            $row['status'] = $p === null ? 'deleted' : ((int)$p['isCompleted'] ? 'done' : 'open');
        }
        $outTasks[] = $row;
    }
    return [
        'campaign' => $campaign['name'], 'key' => $campaign['key'], 'period' => $campaign['period'],
        'brand' => $campaign['brandName'], 'seasonRange' => $campaign['range'],
        'products' => array_values($products), 'tasks' => $outTasks,
    ];
}

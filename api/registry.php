<?php
/**
 * The Registry page's API (registry.php + js/registry.js) and the project
 * form's registry panel. Session-authenticated; requireAuth() also checks the
 * CSRF token on every non-GET request. docs/Registry_Spec.md §6.
 *
 * GET  ?resource=all                     everything the Registry page draws
 * GET  ?resource=health                  the §12 warnings
 * GET  ?resource=project&projectId=N     channel, readiness, anchor, phases, other platforms, season
 * GET  ?resource=backfill[&format=csv]   proposed channel per project (from its type's default)
 * GET  ?resource=events-giveaways        the Events and Giveaways tabs
 * GET  ?resource=open-tasks&kind=&id=    an event's / giveaway's open Priorities tasks
 * GET  ?resource=giveaway-stats&id=      a giveaway's visits and entries (from frenikadevon)
 * GET  ?resource=plan&year=              the Planning tab: the year's release plan (sql/074)
 * GET  ?resource=plan-recheck&year=      what the release rules would give now
 * POST ?action=<name>                    the writes below (JSON body)
 *
 * Every registry write runs in one transaction that also bumps
 * RegistryMeta.version and writes RegistryChangeLog (registryBump()).
 * No hard deletes for brands, platforms, seasons or holidays (isActive = 0).
 * A channel can be deleted only while nothing uses it (delete_channel); one that
 * is used is deactivated. Accounts and aliases are attachments and can be removed.
 */

require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/registry.php';
require_once __DIR__ . '/../lib/registry-seed.php';
require_once __DIR__ . '/../lib/registry-feed.php';   // registrySetSeasonOrHolidayDate()
require_once __DIR__ . '/../lib/release-plan.php';    // the Planning tab

header('Content-Type: application/json');

function regFail(int $status, string $message, array $extra = []): void {
    http_response_code($status);
    echo json_encode(['error' => $message] + $extra);
    exit;
}

function regBody(): array {
    $b = json_decode(file_get_contents('php://input'), true);
    return is_array($b) ? $b : [];
}

function regStr(array $b, string $k, int $max = 500): ?string {
    if (!array_key_exists($k, $b) || $b[$k] === null) return null;
    $v = trim((string)$b[$k]);
    return $v === '' ? null : mb_substr($v, 0, $max);
}

function regInt(array $b, string $k): ?int {
    if (!isset($b[$k]) || $b[$k] === '' || $b[$k] === null) return null;
    return (int)$b[$k];
}

function regEnum(array $b, string $k, array $allowed, ?string $default = null): ?string {
    $v = isset($b[$k]) ? (string)$b[$k] : '';
    return in_array($v, $allowed, true) ? $v : $default;
}

function regUrl(?string $v): ?string {
    if ($v === null) return null;
    if (!preg_match('#^https?://#i', $v)) regFail(422, 'Links must start with http:// or https://.');
    return $v;
}

// Brands.website / Channels.website (sql/052). Reads work without the
// column; a save that sends a website is refused by name until it exists,
// because a field that saves and does nothing is worse than an error.
function regWebsite(PDO $pdo, array $b, string $table, array &$fields): void {
    $url = regUrl(regStr($b, 'website', 500));
    if (schemaHasColumn($pdo, $table, 'website')) { $fields['website'] = $url; return; }
    if ($url !== null) regFail(409, "The $table table has no website column yet - run sql/052_registry_websites.sql (Diagnostics > Database).");
}

function regDate(?string $v, string $label): ?string {
    if ($v === null) return null;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        regFail(422, "$label must be a date (YYYY-MM-DD).");
    }
    return $v;
}

function regRow(PDO $pdo, string $table, string $idCol, int $id): ?array {
    $s = $pdo->prepare("SELECT * FROM $table WHERE $idCol = ?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

// Insert or update one row and log it. $fields = column => value.
function regSave(PDO $pdo, string $table, string $idCol, ?int $id, array $fields, string $entityType): array {
    if ($id) {
        $old = regRow($pdo, $table, $idCol, $id);
        if (!$old) regFail(404, 'That row no longer exists. Reload the page.');
        [$o, $n] = registryDiff($old, $fields);
        if (!$n) return ['id' => $id, 'changed' => false, 'old' => $old];
        $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($n)));
        $pdo->prepare("UPDATE $table SET $sets WHERE $idCol = ?")->execute([...array_values($n), $id]);
        $action = isset($n['isActive']) ? ((int)$n['isActive'] === 1 ? 'reactivate' : 'deactivate') : 'update';
        registryBump($pdo, $entityType, $id, $action, $o, $n);
        return ['id' => $id, 'changed' => true, 'old' => $old, 'diff' => $n];
    }
    $cols = implode(', ', array_keys($fields));
    $qs   = implode(', ', array_fill(0, count($fields), '?'));
    $pdo->prepare("INSERT INTO $table ($cols) VALUES ($qs)")->execute(array_values($fields));
    $newId = (int)$pdo->lastInsertId();
    registryBump($pdo, $entityType, $newId, 'create', null, $fields);
    return ['id' => $newId, 'changed' => true, 'old' => null, 'diff' => $fields];
}

// Run $fn in a transaction; a duplicate-key error becomes a readable 409.
function regTx(PDO $pdo, callable $fn) {
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((int)($e->errorInfo[1] ?? 0) === 1062) regFail(409, 'That name or slug is already used by another row.');
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// The proposed channel for every project (its type's default) — the §15 backfill.
function regBackfillRows(PDO $pdo): array {
    $types = [];
    foreach (registryProductTypes($pdo) as $t) $types[mb_strtolower($t['typeName'])] = $t;
    $channels = [];
    foreach (registryChannels($pdo) as $c) $channels[(int)$c['channelID']] = $c;
    $rows = $pdo->query('SELECT p.projectID, p.projectName, p.status, p.channelID, d.productType
                           FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID ORDER BY p.projectName')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $type = $types[mb_strtolower(canonicalProductType($r['productType'] ?? null))] ?? null;
        $prop = $type['defaultChannelID'] ?? null;
        $out[] = [
            'projectID'        => (int)$r['projectID'],
            'projectName'      => $r['projectName'],
            'status'           => $r['status'],
            'productType'      => $r['productType'],
            'currentChannelID' => $r['channelID'] !== null ? (int)$r['channelID'] : null,
            'currentChannel'   => $r['channelID'] !== null ? ($channels[(int)$r['channelID']]['name'] ?? null) : null,
            'proposedChannelID'=> $prop !== null ? (int)$prop : null,
            'proposedChannel'  => $prop !== null ? ($channels[(int)$prop]['name'] ?? null) : null,
        ];
    }
    return $out;
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        $resource = $_GET['resource'] ?? 'all';

        // The type -> Definition-of-Done profile map for js/dod.js (types whose
        // ProductTypes.dodProfile is set; everything else is derived there).
        if ($resource === 'dod-profiles') {
            echo json_encode(['profiles' => registryDodProfilesForJs($pdo)]);
            exit;
        }

        if ($resource === 'health') {
            echo json_encode(['health' => registryHealthCached($pdo, !empty($_GET['fresh']))]);
            exit;
        }

        // The counts the grid and board banners show (cached 10 minutes).
        if ($resource === 'health-summary') {
            if (!registryReady($pdo)) { echo json_encode(['warn' => 0, 'info' => 0, 'codes' => []]); exit; }
            $rows = registryHealthCached($pdo);
            $codes = [];
            foreach ($rows as $h) if ($h['severity'] === 'warn') $codes[$h['code']] = ($codes[$h['code']] ?? 0) + 1;
            echo json_encode(['warn' => array_sum($codes), 'info' => count($rows) - array_sum($codes), 'codes' => $codes]);
            exit;
        }

        // What the project form's registry panel needs: the channels (with
        // their brand), the release platforms other than Etsy/Patreon, the
        // season list with this year's / next ranges and holidays, each type's
        // defaults, and — for a saved project — its channel, other platforms
        // and readiness. One request, so the form adds one call, not five.
        if ($resource === 'form') {
            $ready = registryReady($pdo);
            $types = [];
            foreach (registryProductTypes($pdo) as $t) {
                if ($t['isGroup']) continue;
                $types[mb_strtolower($t['typeName'])] = [
                    'defaultChannelID' => isset($t['defaultChannelID']) && $t['defaultChannelID'] !== null ? (int)$t['defaultChannelID'] : null,
                    'spineVariant'     => $t['spineVariant'] ?? null,
                    'defaultPlatforms' => $t['defaultPlatforms'],
                ];
            }
            $out = [
                'ready'     => $ready,
                'hasFields' => schemaHasColumn($pdo, 'Details', 'hook'),
                'channels'  => array_map(fn($c) => ['channelID' => (int)$c['channelID'], 'name' => $c['name'], 'slug' => $c['slug'],
                                    'brandName' => $c['brandName'],
                                    'isActive' => (bool)$c['isActive'], 'lifecycle' => $c['lifecycle']], registryChannels($pdo)),
                'shelfLines' => SHELF_PRODUCT_LINES,
                // Every platform, Etsy and Patreon included: the form's
                // eCommerce Platforms section records every store (2026-11-15).
                'platforms' => array_values(array_map(fn($p) => ['platformID' => (int)$p['platformID'], 'name' => $p['name'],
                                    'slug' => $p['slug'], 'group' => $p['group']], registryPlatforms($pdo, true))),
                'seasons'   => seasonOptions($pdo),
                'seasonDates' => registrySeasonsNext($pdo),
                'types'     => $types,
                'project'   => null,
            ];
            $pid = (int)($_GET['projectId'] ?? 0);
            if ($pid && ($row = registryProductRow($pdo, $pid))) {
                registryLoadDodProfiles($pdo);
                $out['project'] = [
                    'channelID' => isset($row['channelID']) && $row['channelID'] !== null ? (int)$row['channelID'] : null,
                    // Every store row, Etsy and Patreon included, theirs with
                    // the date and link from their own columns.
                    'stores' => registryStoreRows($pdo, $row),
                    // null until the project's stores have been recorded once
                    // (Details.salesPlatforms, sql/062): the form then
                    // pre-fills Etsy / Patreon rows from what it holds.
                    'salesPlatforms' => array_key_exists('salesPlatforms', $row) && $row['salesPlatforms'] !== null
                        ? normalizeSalesPlatforms($row['salesPlatforms']) : null,
                    'readiness' => productReadiness($pdo, $row),
                ];
            }
            echo json_encode($out);
            exit;
        }

        if ($resource === 'project') {
            $pid = (int)($_GET['projectId'] ?? 0);
            $row = registryProductRow($pdo, $pid);
            if (!$row) regFail(404, 'Project not found');
            registryLoadDodProfiles($pdo);
            $ready = productReadiness($pdo, $row);
            echo json_encode([
                'channelID'      => isset($row['channelID']) ? ($row['channelID'] !== null ? (int)$row['channelID'] : null) : null,
                'readiness'      => $ready,
                'otherPlatforms' => array_map(fn($p) => [
                    'platformID' => (int)$p['platformID'], 'platform' => $p['platform'], 'role' => $p['role'],
                    'plannedDate' => $p['plannedDate'] ? substr($p['plannedDate'], 0, 10) : null,
                    'listingUrl' => $p['listingUrl'], 'status' => $p['status']], $row['otherPlatforms']),
                'typeDefaults'   => $row['type']['defaultPlatforms'] ?? [],
                'typeDefaultChannelID' => isset($row['type']['defaultChannelID']) && $row['type']['defaultChannelID'] !== null ? (int)$row['type']['defaultChannelID'] : null,
            ]);
            exit;
        }

        // The Events and Giveaways tabs: every event and giveaway from six months
        // back to a year ahead, plus the lists their forms pick from.
        if ($resource === 'events-giveaways') {
            $from = seasonAddDays(date('Y-m-d'), -183);
            $to   = seasonAddDays(date('Y-m-d'), 400);
            $events = [];
            if (schemaHasTable($pdo, 'Events')) {
                $s = $pdo->prepare('SELECT e.*, b.name AS brandName FROM Events e LEFT JOIN Brands b ON b.brandID = e.brandID
                                     WHERE COALESCE(e.endDate, e.startDate) >= ? AND e.startDate <= ? ORDER BY e.startDate');
                $s->execute([$from, $to]);
                $events = $s->fetchAll();
            }
            $giveaways = [];
            if (schemaHasTable($pdo, 'Giveaways')) {
                $s = $pdo->prepare('SELECT giveawayID FROM Giveaways WHERE COALESCE(drawDate, endDate) >= ? AND startDate <= ? ORDER BY startDate');
                $s->execute([$from, $to]);
                foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $gid) $giveaways[] = giveawayRow($pdo, (int)$gid);
            }
            $idx = registryAliasIndex($pdo);
            echo json_encode([
                'events'    => $events,
                'giveaways' => $giveaways,
                'channels'  => array_map(fn($c) => ['channelID' => (int)$c['channelID'], 'name' => $c['name'], 'brandName' => $c['brandName'],
                                  'lifecycle' => $c['lifecycle'], 'group' => $idx['channel'][(int)$c['channelID']]['mailerlite_group_name'][0] ?? null],
                                  registryChannels($pdo, true)),
                'products'  => $pdo->query("SELECT projectID, projectName FROM Projects WHERE status IS NULL OR status <> 'Icebox' ORDER BY projectName")->fetchAll(),
                'socialPlatforms' => array_values(array_map(fn($p) => ['platformID' => (int)$p['platformID'], 'name' => $p['name'], 'slug' => $p['slug']],
                                  array_filter(registryPlatforms($pdo, true), fn($p) => $p['kind'] === 'social'))),
                'eventTypes' => EVENT_TYPES, 'eventStatuses' => EVENT_STATUSES,
                'giveawayKinds' => GIVEAWAY_KINDS, 'giveawayStatuses' => GIVEAWAY_STATUSES, 'statusNext' => GIVEAWAY_STATUS_NEXT,
                'rules'     => giveawayRules(),
                'shareBase' => rtrim(PRETTY_LINK_BASE, '/'),
                'pageBase'  => rtrim(GIVEAWAY_PAGE_BASE, '/'),
                'today'     => date('Y-m-d'),
            ]);
            exit;
        }

        // The Statistics button on a giveaway row: its entry page's visits and
        // entries, asked of frenikadevon.com (lib/giveaway-stats.php). Always 200
        // for a giveaway that exists; a problem is available:false + reason.
        if ($resource === 'giveaway-stats') {
            require_once __DIR__ . '/../lib/giveaway-stats.php';
            $g = schemaHasTable($pdo, 'Giveaways') ? giveawayRow($pdo, (int)($_GET['id'] ?? 0)) : null;
            if (!$g) regFail(404, 'That giveaway no longer exists. Reload the page.');
            echo json_encode(['slug' => $g['slug'], 'status' => $g['status'],
                              'statistics' => giveawayStatsFor((string)$g['slug'], OUTBOUND_USER)]);
            exit;
        }

        // The open Priorities tasks of an event's or giveaway's plan (shown
        // before "Remove its open tasks?").
        if ($resource === 'open-tasks') {
            $kind = ($_GET['kind'] ?? '') === 'event' ? 'event' : 'giveaway';
            $id = (int)($_GET['id'] ?? 0);
            try {
                if ($kind === 'event') { $e = eventRow($pdo, $id); $tasks = $e ? planOpenTasks($e['name'], $e['name']) : []; }
                else { $g = giveawayRow($pdo, $id); $tasks = $g ? planOpenTasks(giveawayTaskCategory($g), $g['title']) : []; }
                echo json_encode(['tasks' => $tasks]);
            } catch (Throwable $e) {
                echo json_encode(['tasks' => [], 'error' => 'Priorities could not be reached.']);
            }
            exit;
        }

        if ($resource === 'backfill') {
            if (!registryReady($pdo)) regFail(503, registrySchemaHint($pdo) ?? 'Registry not set up.');
            $rows = regBackfillRows($pdo);
            if (($_GET['format'] ?? '') === 'csv') {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="channel-backfill.csv"');
                $f = fopen('php://output', 'w');
                fputcsv($f, ['projectID', 'project', 'status', 'type', 'current channel', 'proposed channel']);
                foreach ($rows as $r) {
                    // Neutralise spreadsheet formulas in user text.
                    $safe = fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v;
                    fputcsv($f, [$r['projectID'], $safe($r['projectName']), $r['status'], $safe($r['productType']), $r['currentChannel'], $r['proposedChannel']]);
                }
                fclose($f);
                exit;
            }
            echo json_encode(['rows' => $rows]);
            exit;
        }

        // The Planning tab (lib/release-plan.php). Without sql/074 it says so
        // and the tab shows that instead of a plan.
        if ($resource === 'plan' || $resource === 'plan-recheck') {
            $year = (int)($_GET['year'] ?? 0);
            if ($year < 2000 || $year > 2100) regFail(422, 'year must be a four-digit year.');
            if (!releasePlanReady($pdo)) {
                echo json_encode(['ready' => false, 'year' => $year,
                    'hint' => 'The ReleasePlan table is missing - run sql/074_release_plan.sql (Diagnostics > Database).']);
                exit;
            }
            if ($resource === 'plan-recheck') {
                echo json_encode(['ok' => true, 'year' => $year] + releasePlanRecheck($pdo, $year));
                exit;
            }
            $typeKinds = [];
            foreach (registryProductTypes($pdo) as $t) {
                if (!$t['isGroup']) $typeKinds[$t['typeName']] = releasePlanKindFor($t['typeName'], $t['parentName'] ?? null);
            }
            $years = array_map('intval', $pdo->query('SELECT DISTINCT planYear FROM ReleasePlan ORDER BY planYear')->fetchAll(PDO::FETCH_COLUMN));
            $planRows = releasePlanRows($pdo, $year);
            echo json_encode([
                'ready'     => true,
                'year'      => $year,
                'years'     => $years,
                'rows'      => $planRows,
                'lineup'    => releasePlanLineup($pdo, $planRows),
                'lineupKinds' => RELEASE_PLAN_LINEUP_KINDS,
                'existing'  => releasePlanExisting($pdo, $year),
                'linkable'  => releasePlanLinkable($pdo),
                'kinds'     => RELEASE_PLAN_KINDS,
                'days'      => RELEASE_PLAN_DAYS,
                'typeKinds' => $typeKinds,
                'today'     => date('Y-m-d'),
            ]);
            exit;
        }

        // resource=all: everything the Registry page draws.
        $year = (int)date('Y');
        $out = [
            'ready'        => registryReady($pdo),
            'schemaHint'   => registrySchemaHint($pdo),
            'version'      => registryVersion($pdo),
            'umbrella'     => REGISTRY_UMBRELLA_NAME,
            'umbrellaWebsite' => registryUmbrellaWebsite($pdo),
            'appKeys'      => REGISTRY_APP_KEYS,
            'entityTypes'  => REGISTRY_ENTITY_TYPES,
            'textConsumers'=> REGISTRY_TEXT_CONSUMERS,
            'profiles'     => DOD_PROFILES,
            'brands'       => registryBrands($pdo),
            'channels'     => registryChannels($pdo),
            'platforms'    => registryPlatforms($pdo),
            'platformGroups' => PLATFORM_GROUPS,
            'accounts'     => registryAccounts($pdo),
            'aliases'      => registryAliases($pdo),
            'productTypes' => registryProductTypes($pdo),
            'seasons'      => seasonsTableReady($pdo) ? $pdo->query('SELECT * FROM Seasons ORDER BY sortOrder, label')->fetchAll() : [],
            'holidays'     => holidaysAll($pdo, false),
            'calendar'     => [$year => seasonCalendar($pdo, $year), $year + 1 => seasonCalendar($pdo, $year + 1)],
            'today'        => date('Y-m-d'),
        ];
        echo json_encode($out);
        exit;
    }

    if ($method !== 'POST') regFail(405, 'Method not allowed');
    $action = $_GET['action'] ?? '';
    $b = regBody();

    if ($action === 'seed') {
        $r = registrySeed($pdo);
        echo json_encode(['ok' => true] + $r);
        exit;
    }

    if (!registryReady($pdo)) regFail(503, registrySchemaHint($pdo) ?? 'The registry tables are missing.');

    // ── Events and giveaways (lib/events-giveaways.php is the one writer) ────
    $egReply = function (array $r) {
        if (empty($r['ok'])) regFail(422, implode(' ', $r['refused'] ?? ['Not saved.']), ['refused' => $r['refused'] ?? [], 'warnings' => $r['warnings'] ?? []]);
        echo json_encode($r);
        exit;
    };
    switch ($action) {
        case 'save_event':
            if (!schemaHasTable($pdo, 'Events')) regFail(503, 'The Events table is missing - run sql/051 (Diagnostics > Database).');
            $egReply(eventSave($pdo, $b));
        case 'event_copy_drafted':
            $egReply(eventSetCopyDrafted($pdo, (int)($b['eventID'] ?? 0), !empty($b['drafted'])));
        case 'save_giveaway':
            if (!schemaHasTable($pdo, 'Giveaways')) regFail(503, 'The Giveaways table is missing - run sql/051 (Diagnostics > Database).');
            $egReply(giveawaySave($pdo, $b, 'strict'));
        case 'import_giveaway':
            // A skill's giveaway section (§10.4). Never blocks on a fixable slip.
            if (!schemaHasTable($pdo, 'Giveaways')) regFail(503, 'The Giveaways table is missing - run sql/051 (Diagnostics > Database).');
            $sec = is_array($b['section'] ?? null) ? $b['section'] : $b;
            $egReply(giveawaySave($pdo, $sec, 'import'));
        case 'create_giveaway_page': {
            // frenikadevon.com/<slug>, after checking nothing is live there (lib/giveaway-page.php).
            if (!schemaHasTable($pdo, 'Giveaways')) regFail(503, 'The Giveaways table is missing - run sql/051 (Diagnostics > Database).');
            require_once __DIR__ . '/../lib/giveaway-page.php';
            $r = giveawayPageCreate($pdo, (int)($b['giveawayID'] ?? 0));
            if (empty($r['ok'])) regFail((int)$r['status'], $r['error'], isset($r['url']) ? ['url' => $r['url']] : []);
            echo json_encode($r);
            exit;
        }
        case 'giveaway_status':
            $egReply(giveawaySetStatus($pdo, $b['giveawayID'] ?? ($b['giveaway'] ?? 0),
                                       isset($b['status']) && $b['status'] !== '' ? (string)$b['status'] : null,
                                       array_key_exists('copyDrafted', $b) ? (bool)$b['copyDrafted'] : null));
        case 'plan_tasks':
            echo json_encode(['ok' => true, 'plan' => planRegenerate($pdo, ($b['kind'] ?? '') === 'event' ? 'event' : 'giveaway', (int)($b['id'] ?? 0))]);
            exit;
        case 'close_tasks': {
            $kind = ($b['kind'] ?? '') === 'event' ? 'event' : 'giveaway';
            $id = (int)($b['id'] ?? 0);
            if ($kind === 'event') { $e = eventRow($pdo, $id); if (!$e) regFail(404, 'Event not found'); $n = planCloseOpenTasks($e['name'], $e['name']); }
            else { $g = giveawayRow($pdo, $id); if (!$g) regFail(404, 'Giveaway not found'); $n = planCloseOpenTasks(giveawayTaskCategory($g), $g['title']); }
            echo json_encode(['ok' => true, 'closed' => $n]);
            exit;
        }
    }

    switch ($action) {
        case 'save_brand': {
            $name = (string)($b['name'] ?? '');
            if ($p = registryNameProblem($name)) regFail(422, $p);
            $id = regInt($b, 'brandID');
            $fields = [
                'name'      => $name,
                'slug'      => regStr($b, 'slug', 100) ?? registrySlugify($name),
                'tagline'   => regStr($b, 'tagline', 255),
                'notes'     => regStr($b, 'notes', 5000),
                'sortOrder' => regInt($b, 'sortOrder') ?? 0,
                'isActive'  => !empty($b['isActive']) || !array_key_exists('isActive', $b) ? 1 : 0,
            ];
            regWebsite($pdo, $b, 'Brands', $fields);
            if ($id && $fields['isActive'] === 0) {
                $n = $pdo->prepare('SELECT COUNT(*) FROM Channels WHERE brandID = ? AND isActive = 1');
                $n->execute([$id]);
                if ((int)$n->fetchColumn() > 0) regFail(409, 'Deactivate this brand\'s channels first.');
            }
            $r = regTx($pdo, fn() => regSave($pdo, 'Brands', 'brandID', $id, $fields, 'brand'));
            $renamed = ($id && $r['old'] && $r['old']['name'] !== $name)
                ? ['from' => $r['old']['name'], 'to' => $name, 'consumers' => REGISTRY_TEXT_CONSUMERS['brand']] : null;
            echo json_encode(['ok' => true, 'id' => $r['id'], 'renamed' => $renamed]);
            exit;
        }

        case 'save_channel': {
            $name = (string)($b['name'] ?? '');
            if ($p = registryNameProblem($name)) regFail(422, $p);
            $id = regInt($b, 'channelID');
            $brandID = regInt($b, 'brandID');
            if (!$brandID || !regRow($pdo, 'Brands', 'brandID', $brandID)) regFail(422, 'Pick the brand this channel belongs to.');
            $fields = [
                'brandID'         => $brandID,
                'name'            => $name,
                'slug'            => regStr($b, 'slug', 100) ?? registrySlugify($name),
                'description'     => regStr($b, 'description', 500),
                'frontDoorName'   => regStr($b, 'frontDoorName', 150),
                'frontDoorUrl'    => regUrl(regStr($b, 'frontDoorUrl', 500)),
                'frontDoorStatus' => regEnum($b, 'frontDoorStatus', ['live', 'building', 'open_decision'], 'open_decision'),
                'lifecycle'       => regEnum($b, 'lifecycle', ['active', 'dormant', 'planned'], 'active'),
                'dormantUntil'    => regStr($b, 'dormantUntil', 40),
                'sortOrder'       => regInt($b, 'sortOrder') ?? 0,
                'isActive'        => !empty($b['isActive']) || !array_key_exists('isActive', $b) ? 1 : 0,
            ];
            regWebsite($pdo, $b, 'Channels', $fields);
            if ($id && $fields['isActive'] === 0) {
                $n = $pdo->prepare("SELECT COUNT(*) FROM Projects WHERE channelID = ? AND (status IS NULL OR status <> 'Done')");
                $n->execute([$id]);
                if ((int)$n->fetchColumn() > 0) regFail(409, 'Projects that are not Done still use this channel. Move them first.');
            }
            $r = regTx($pdo, fn() => regSave($pdo, 'Channels', 'channelID', $id, $fields, 'channel'));
            $renamed = ($id && $r['old'] && $r['old']['name'] !== $name)
                ? ['from' => $r['old']['name'], 'to' => $name, 'consumers' => REGISTRY_TEXT_CONSUMERS['channel']] : null;
            echo json_encode(['ok' => true, 'id' => $r['id'], 'renamed' => $renamed]);
            exit;
        }

        case 'delete_channel': {
            $id  = regInt($b, 'channelID') ?? regFail(422, 'channelID is required');
            $old = regRow($pdo, 'Channels', 'channelID', $id) ?? regFail(404, 'Channel not found');
            if ($uses = registryChannelUses($pdo, $id)) {
                regFail(409, $old['name'] . ' is still used by ' . implode('; ', $uses) . '. Move or remove those first, or untick Active to retire it instead.');
            }
            regTx($pdo, function () use ($pdo, $id, $old) {
                $pdo->prepare("DELETE FROM RegistryAliases WHERE entityType = 'channel' AND entityID = ?")->execute([$id]);
                $pdo->prepare('DELETE FROM Channels WHERE channelID = ?')->execute([$id]);
                registryBump($pdo, 'channel', $id, 'delete', $old, null);
            });
            echo json_encode(['ok' => true]);
            exit;
        }

        case 'save_platform': {
            $name = (string)($b['name'] ?? '');
            if ($p = registryNameProblem($name)) regFail(422, $p);
            $id = regInt($b, 'platformID');
            $auto = regEnum($b, 'automation', ['auto', 'manual', 'none'], 'manual');
            $fields = [
                'name'       => $name,
                'slug'       => regStr($b, 'slug', 100) ?? registrySlugify($name),
                'kind'       => regEnum($b, 'kind', ['sales', 'membership', 'social', 'email', 'owned_media', 'event']) ?? regFail(422, 'Pick what kind of platform this is.'),
                'automation' => $auto,
                'publisher'  => $auto === 'auto' ? regStr($b, 'publisher', 50) : null,
                'charLimit'  => regInt($b, 'charLimit'),
                'needsImage' => !empty($b['needsImage']) ? 1 : 0,
                'utmSource'  => regStr($b, 'utmSource', 50) !== null ? strtolower(regStr($b, 'utmSource', 50)) : null,
                'utmMedium'  => regStr($b, 'utmMedium', 50) !== null ? strtolower(regStr($b, 'utmMedium', 50)) : null,
                'notes'      => regStr($b, 'notes', 500),
                'sortOrder'  => regInt($b, 'sortOrder') ?? 0,
                'isActive'   => !empty($b['isActive']) || !array_key_exists('isActive', $b) ? 1 : 0,
            ];
            if ($fields['utmSource'] !== null && !preg_match('/^[a-z0-9_-]+$/', $fields['utmSource'])) regFail(422, 'UTM source: lowercase letters, numbers, - and _ only.');
            $r = regTx($pdo, fn() => regSave($pdo, 'Platforms', 'platformID', $id, $fields, 'platform'));
            echo json_encode(['ok' => true, 'id' => $r['id']]);
            exit;
        }

        case 'save_account': {
            $id = regInt($b, 'accountID');
            $owner = regEnum($b, 'ownerType', ['umbrella', 'brand', 'channel']) ?? regFail(422, 'Pick who owns the account.');
            $platformID = regInt($b, 'platformID');
            if (!$platformID || !regRow($pdo, 'Platforms', 'platformID', $platformID)) regFail(422, 'Pick the platform.');
            $brandID   = $owner === 'brand'   ? regInt($b, 'brandID')   : null;
            $channelID = $owner === 'channel' ? regInt($b, 'channelID') : null;
            if ($owner === 'brand' && (!$brandID || !regRow($pdo, 'Brands', 'brandID', $brandID))) regFail(422, 'Pick the brand that owns it.');
            if ($owner === 'channel' && (!$channelID || !regRow($pdo, 'Channels', 'channelID', $channelID))) regFail(422, 'Pick the channel that owns it.');
            $handle = regStr($b, 'handle', 150);
            if ($handle !== null && preg_match('/(token|password|secret|api[_ -]?key)/i', $handle)) regFail(422, 'Accounts hold handles and public links only, never a token or password.');
            $fields = [
                'platformID' => $platformID, 'ownerType' => $owner, 'brandID' => $brandID, 'channelID' => $channelID,
                'handle' => $handle, 'url' => regUrl(regStr($b, 'url', 500)),
                'status' => regEnum($b, 'status', ['active', 'planned', 'pending_rename', 'inactive'], 'active'),
                'notes'  => regStr($b, 'notes', 500),
            ];
            $r = regTx($pdo, fn() => regSave($pdo, 'PlatformAccounts', 'accountID', $id, $fields, 'account'));
            echo json_encode(['ok' => true, 'id' => $r['id']]);
            exit;
        }

        case 'delete_account': {
            $id = regInt($b, 'accountID') ?? regFail(422, 'accountID is required');
            $old = regRow($pdo, 'PlatformAccounts', 'accountID', $id) ?? regFail(404, 'Account not found');
            regTx($pdo, function () use ($pdo, $id, $old) {
                $pdo->prepare('DELETE FROM PlatformAccounts WHERE accountID = ?')->execute([$id]);
                registryBump($pdo, 'account', $id, 'deactivate', $old, null);
            });
            echo json_encode(['ok' => true]);
            exit;
        }

        case 'save_umbrella': {
            // The umbrella's website (sql/053). It has no row; RegistryMeta does.
            if (!schemaHasColumn($pdo, 'RegistryMeta', 'umbrellaWebsite')) {
                regFail(409, 'The umbrella has no website column yet - run sql/053_umbrella_website.sql (Diagnostics > Database).');
            }
            $url = regUrl(regStr($b, 'website', 500));
            $old = registryUmbrellaWebsite($pdo);
            regTx($pdo, function () use ($pdo, $url, $old) {
                $pdo->exec('INSERT IGNORE INTO RegistryMeta (id, version) VALUES (1, 1)');
                $pdo->prepare('UPDATE RegistryMeta SET umbrellaWebsite = ? WHERE id = 1')->execute([$url]);
                if ($old !== $url) registryBump($pdo, 'umbrella', 0, 'update', ['website' => $old], ['website' => $url]);
            });
            echo json_encode(['ok' => true]);
            exit;
        }

        case 'save_alias': {
            $type = regEnum($b, 'entityType', REGISTRY_ENTITY_TYPES) ?? regFail(422, 'Unknown entity type.');
            $appKey = (string)($b['appKey'] ?? '');
            if (!isset(REGISTRY_APP_KEYS[$appKey])) regFail(422, 'Unknown alias kind.');
            $value = regStr($b, 'aliasValue', 255) ?? regFail(422, 'The alias value is required.');
            $eid = $type === 'umbrella' ? 0 : (regInt($b, 'entityID') ?? regFail(422, 'entityID is required'));
            if ($appKey === 'mailerlite_group_id' && !preg_match('/^\d{6,30}$/', $value)) regFail(422, 'A MailerLite group ID is digits only.');
            $r = regTx($pdo, fn() => regSave($pdo, 'RegistryAliases', 'aliasID', regInt($b, 'aliasID'), [
                'entityType' => $type, 'entityID' => $eid, 'appKey' => $appKey, 'aliasValue' => $value, 'notes' => regStr($b, 'notes', 255),
            ], 'alias'));
            echo json_encode(['ok' => true, 'id' => $r['id']]);
            exit;
        }

        case 'delete_alias': {
            $id = regInt($b, 'aliasID') ?? regFail(422, 'aliasID is required');
            $old = regRow($pdo, 'RegistryAliases', 'aliasID', $id) ?? regFail(404, 'Alias not found');
            regTx($pdo, function () use ($pdo, $id, $old) {
                $pdo->prepare('DELETE FROM RegistryAliases WHERE aliasID = ?')->execute([$id]);
                registryBump($pdo, 'alias', $id, 'deactivate', $old, null);
            });
            echo json_encode(['ok' => true]);
            exit;
        }

        case 'save_type': {
            $id = regInt($b, 'typeID') ?? regFail(422, 'typeID is required');
            if (!regRow($pdo, 'ProductTypes', 'typeID', $id)) regFail(404, 'Type not found');
            $profile = (string)($b['dodProfile'] ?? '');
            $chID = regInt($b, 'defaultChannelID');
            if ($chID && !regRow($pdo, 'Channels', 'channelID', $chID)) regFail(422, 'That channel does not exist.');
            $fields = [
                'spineVariant'     => regEnum($b, 'spineVariant', ['early_access', 'teaser_only', 'evergreen', 'none'], 'teaser_only'),
                'engine'           => regEnum($b, 'engine', ['recurring', 'high_ticket', 'catalog']),
                'dodProfile'       => isset(DOD_PROFILES[$profile]) ? $profile : null,
                'defaultChannelID' => $chID,
            ];
            $platforms = is_array($b['platforms'] ?? null) ? $b['platforms'] : null;
            regTx($pdo, function () use ($pdo, $id, $fields, $platforms) {
                regSave($pdo, 'ProductTypes', 'typeID', $id, $fields, 'product_type');
                if ($platforms !== null) {
                    $pdo->prepare('DELETE FROM ProductTypePlatforms WHERE typeID = ?')->execute([$id]);
                    $i = 0;
                    foreach ($platforms as $p) {
                        $pid  = (int)($p['platformID'] ?? 0);
                        $role = in_array($p['role'] ?? '', ['early_access', 'launch', 'sustain', 'sale'], true) ? $p['role'] : null;
                        if (!$pid || !$role) continue;
                        $pdo->prepare('INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder) VALUES (?,?,?,?)')
                            ->execute([$id, $pid, $role, $i++]);
                    }
                    registryBump($pdo, 'product_type_platforms', $id, 'update', null, ['platforms' => $platforms]);
                }
            });
            echo json_encode(['ok' => true]);
            exit;
        }

        case 'save_season': {
            $id = regInt($b, 'seasonID');
            $label = regStr($b, 'label', 100) ?? regFail(422, 'The season needs a label.');
            $key = regStr($b, 'seasonKey', 50);
            if ($id) {
                $old = regRow($pdo, 'Seasons', 'seasonID', $id) ?? regFail(404, 'Season not found');
                $key = $old['seasonKey'];   // the key is what projects store: never changed
            } else {
                $key = $key !== null ? registrySlugify($key) : registrySlugify($label);
                if ($key === '') regFail(422, 'The season needs a key.');
            }
            $rule = regEnum($b, 'rangeRule', ['none', 'fixed', 'around_holidays', 'manual'], 'manual');
            $fields = [
                'seasonKey' => $key, 'label' => $label, 'rangeRule' => $rule,
                'startMonth' => $rule === 'fixed' ? regInt($b, 'startMonth') : null,
                'startDay'   => $rule === 'fixed' ? regInt($b, 'startDay') : null,
                'endMonth'   => $rule === 'fixed' ? regInt($b, 'endMonth') : null,
                'endDay'     => $rule === 'fixed' ? regInt($b, 'endDay') : null,
                'daysBefore' => $rule === 'around_holidays' ? (regInt($b, 'daysBefore') ?? 0) : null,
                'daysAfter'  => $rule === 'around_holidays' ? (regInt($b, 'daysAfter') ?? 0) : null,
                'leadWeeksMin' => max(0, min(52, regInt($b, 'leadWeeksMin') ?? 6)),
                'leadWeeksMax' => max(0, min(52, regInt($b, 'leadWeeksMax') ?? 10)),
                'sortOrder'  => regInt($b, 'sortOrder') ?? 0,
                'isActive'   => !empty($b['isActive']) || !array_key_exists('isActive', $b) ? 1 : 0,
                'notes'      => regStr($b, 'notes', 500),
            ];
            if ($rule === 'fixed' && (!seasonValidDate(2024, $fields['startMonth'], $fields['startDay']) || !seasonValidDate(2024, $fields['endMonth'], $fields['endDay']))) {
                regFail(422, 'A fixed range needs a valid start and end month/day.');
            }
            if ($fields['leadWeeksMin'] > $fields['leadWeeksMax']) regFail(422, 'The lead window\'s minimum is more than its maximum.');
            $r = regTx($pdo, fn() => regSave($pdo, 'Seasons', 'seasonID', $id, $fields, 'season'));
            echo json_encode(['ok' => true, 'id' => $r['id']]);
            exit;
        }

        case 'save_holiday': {
            $id = regInt($b, 'holidayID');
            $name = regStr($b, 'name', 100) ?? regFail(422, 'The holiday needs a name.');
            $seasonID = regInt($b, 'seasonID');
            if (!$seasonID || !regRow($pdo, 'Seasons', 'seasonID', $seasonID)) regFail(422, 'Pick the season this holiday belongs to.');
            if ($id) {
                $old = regRow($pdo, 'Holidays', 'holidayID', $id) ?? regFail(404, 'Holiday not found');
                $key = $old['holidayKey'];
            } else {
                $key = registrySlugify(regStr($b, 'holidayKey', 50) ?? $name);
                if ($key === '') regFail(422, 'The holiday needs a key.');
            }
            $rule = regEnum($b, 'dateRule', ['fixed', 'nth_weekday', 'easter', 'offset', 'manual'], 'manual');
            $fields = [
                'holidayKey' => $key, 'name' => $name, 'seasonID' => $seasonID, 'dateRule' => $rule,
                'ruleMonth'  => in_array($rule, ['fixed', 'nth_weekday'], true) ? regInt($b, 'ruleMonth') : null,
                'ruleDay'    => $rule === 'fixed' ? regInt($b, 'ruleDay') : null,
                'ruleNth'    => $rule === 'nth_weekday' ? regInt($b, 'ruleNth') : null,
                'ruleWeekday'=> $rule === 'nth_weekday' ? regInt($b, 'ruleWeekday') : null,
                'ruleBaseKey'=> $rule === 'offset' ? regStr($b, 'ruleBaseKey', 50) : null,
                'ruleOffsetDays' => $rule === 'offset' ? (regInt($b, 'ruleOffsetDays') ?? 0) : null,
                'durationDays' => max(1, min(366, regInt($b, 'durationDays') ?? 1)),
                'isPeak'     => !empty($b['isPeak']) ? 1 : 0,
                'sortOrder'  => regInt($b, 'sortOrder') ?? 0,
                'isActive'   => !empty($b['isActive']) || !array_key_exists('isActive', $b) ? 1 : 0,
                'notes'      => regStr($b, 'notes', 500),
            ];
            if ($rule === 'fixed' && !seasonValidDate(2024, $fields['ruleMonth'], $fields['ruleDay'])) regFail(422, 'A fixed date needs a valid month and day.');
            if ($rule === 'nth_weekday' && !seasonNthWeekday(2027, (int)$fields['ruleMonth'], (int)$fields['ruleNth'], (int)$fields['ruleWeekday'])) regFail(422, 'Pick the month, which week and the weekday.');
            if ($rule === 'offset') {
                $base = $pdo->prepare('SELECT holidayID FROM Holidays WHERE holidayKey = ?');
                $base->execute([$fields['ruleBaseKey']]);
                if ($base->fetchColumn() === false || $fields['ruleBaseKey'] === $key) regFail(422, 'Pick the holiday this one is counted from.');
            }
            $r = regTx($pdo, fn() => regSave($pdo, 'Holidays', 'holidayID', $id, $fields, 'holiday'));
            echo json_encode(['ok' => true, 'id' => $r['id']]);
            exit;
        }

        case 'set_season_date':
        case 'set_holiday_date': {
            // One shared writer (lib/registry-feed.php) for this page and the
            // MCP set_season_range / set_holiday_date tools.
            $isSeason = $action === 'set_season_date';
            $col = $isSeason ? 'seasonID' : 'holidayID';
            $eid = regInt($b, $col) ?? regFail(422, "$col is required");
            $row = regRow($pdo, $isSeason ? 'Seasons' : 'Holidays', $col, $eid) ?? regFail(404, 'Not found');
            $r = registrySetSeasonOrHolidayDate($pdo, $isSeason ? 'season' : 'holiday',
                $isSeason ? $row['seasonKey'] : $row['holidayKey'], (int)(regInt($b, 'year') ?? 0),
                regStr($b, 'startDate', 10), regStr($b, 'endDate', 10), 'admin');
            if (!$r['ok']) regFail(422, $r['error']);
            echo json_encode(['ok' => true]);
            exit;
        }

        case 'backfill_apply': {
            // Sets each project's channel to its type's default, for projects
            // that have none yet — never overwrites a channel someone chose.
            $only = is_array($b['projectIDs'] ?? null) ? array_map('intval', $b['projectIDs']) : null;
            $done = regTx($pdo, function () use ($pdo, $only) {
                $n = 0;
                foreach (regBackfillRows($pdo) as $r) {
                    if ($r['currentChannelID'] !== null || $r['proposedChannelID'] === null) continue;
                    if ($only !== null && !in_array($r['projectID'], $only, true)) continue;
                    $pdo->prepare('UPDATE Projects SET channelID = ? WHERE projectID = ? AND channelID IS NULL')
                        ->execute([$r['proposedChannelID'], $r['projectID']]);
                    registryBump($pdo, 'project_channel', $r['projectID'], 'update', ['channelID' => null], ['channelID' => $r['proposedChannelID'], 'via' => 'backfill']);
                    $n++;
                }
                return $n;
            });
            echo json_encode(['ok' => true, 'updated' => $done]);
            exit;
        }

        // ── The Planning tab (sql/074, lib/release-plan.php) ─────────────────
        case 'plan_build':
        case 'plan_apply_recheck':
        case 'plan_save':
        case 'plan_delete':
        case 'plan_status':
        case 'plan_link': {
            if (!releasePlanReady($pdo)) regFail(409, 'The ReleasePlan table is missing - run sql/074_release_plan.sql (Diagnostics > Database).');
            if ($action === 'plan_build') {
                $year = regInt($b, 'year') ?? regFail(422, 'year is required');
                echo json_encode(['ok' => true] + releasePlanBuild($pdo, $year));
                exit;
            }
            if ($action === 'plan_apply_recheck') {
                $year = regInt($b, 'year') ?? regFail(422, 'year is required');
                $ids = is_array($b['planIDs'] ?? null) ? $b['planIDs'] : [];
                echo json_encode(['ok' => true] + releasePlanApplyRecheck($pdo, $year, $ids, !empty($b['addNew'])));
                exit;
            }
            $planID = regInt($b, 'planID');
            $old = $planID ? releasePlanRow($pdo, $planID) : null;
            if ($planID && !$old) regFail(404, 'That plan row no longer exists. Reload the page.');

            if ($action === 'plan_delete') {
                if ($old['projectID'] !== null) regFail(409, 'Unlink the project first.');
                if ($old['source'] === 'rule') {
                    // A row the rules made comes back on Recheck if deleted, so it is skipped instead.
                    $pdo->prepare("UPDATE ReleasePlan SET status = 'skipped' WHERE planID = ?")->execute([$planID]);
                    echo json_encode(['ok' => true, 'skipped' => true]);
                    exit;
                }
                $pdo->prepare('DELETE FROM ReleasePlan WHERE planID = ?')->execute([$planID]);
                echo json_encode(['ok' => true]);
                exit;
            }

            // Skip ("not doing this one this year") and its undo. Only the status and
            // the notes are written, so the dates come back exactly as they were.
            if ($action === 'plan_status') {
                if (!$old) regFail(422, 'planID is required');
                $status = regEnum($b, 'status', ['planned', 'skipped'], null) ?? regFail(422, 'status is required');
                if ($status === 'skipped' && $old['projectID'] !== null) regFail(409, 'This release has a project. Unlink it first, then skip.');
                $notes = array_key_exists('notes', $b) ? regStr($b, 'notes', 500) : $old['notes'];
                $pdo->prepare('UPDATE ReleasePlan SET status = ?, notes = ? WHERE planID = ?')->execute([$status, $notes, $planID]);
                echo json_encode(['ok' => true, 'status' => $status]);
                exit;
            }

            if ($action === 'plan_link') {
                if (!$old) regFail(422, 'planID is required');
                $pid = regInt($b, 'projectID');
                if ($pid !== null) {
                    if (!regRow($pdo, 'Projects', 'projectID', $pid)) regFail(404, 'That project no longer exists.');
                    $s = $pdo->prepare('SELECT planID, label, kind, planYear FROM ReleasePlan WHERE projectID = ? AND planID <> ?');
                    $s->execute([$pid, $planID]);
                    if ($other = $s->fetch()) {
                        regFail(409, "That project is already linked to the {$other['planYear']} {$other['label']} " . (RELEASE_PLAN_KINDS[$other['kind']]['label'] ?? '') . ' row.');
                    }
                }
                $pdo->prepare('UPDATE ReleasePlan SET projectID = ? WHERE planID = ?')->execute([$pid, $planID]);
                echo json_encode(['ok' => true, 'projectID' => $pid]);
                exit;
            }

            // plan_save: a new row (added by hand) or an edit.
            $kind = regEnum($b, 'kind', array_keys(RELEASE_PLAN_KINDS), $old['kind'] ?? null) ?? regFail(422, 'Pick what kind of release this is.');
            $year = $old ? (int)$old['planYear'] : (regInt($b, 'year') ?? regFail(422, 'year is required'));
            $label = regStr($b, 'label', 100) ?? ($old['label'] ?? null) ?? regFail(422, 'Say what the release is for (a season, a holiday or Anytime).');
            $want = regDate(regStr($b, 'releaseDate', 10), 'Release date') ?? ($old['releaseDate'] ?? null) ?? regFail(422, 'A release date is required.');
            $placed = ['date' => $want, 'movedFrom' => null, 'snapped' => false, 'clashWith' => null];
            if (!$old || $want !== $old['releaseDate'] || $kind !== $old['kind']) {
                $placed = releasePlanPlace($pdo, $year, $kind, $want, $planID);
            }
            $patreon = RELEASE_PLAN_KINDS[$kind]['patreon'] && !empty($b['patreonEarly']) ? 1 : 0;
            $fields = [
                'kind'        => $kind,
                'label'       => $label,
                'workingName' => regStr($b, 'workingName', 150),
                'productType' => regStr($b, 'productType', 50),
                'releaseDate' => $placed['date'],
                'patreonEarly'=> $patreon,
                'status'      => regEnum($b, 'status', ['planned', 'skipped'], 'planned'),
                'notes'       => regStr($b, 'notes', 500),
            ];
            if ($old) {
                $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($fields)));
                $pdo->prepare("UPDATE ReleasePlan SET $sets WHERE planID = ?")->execute([...array_values($fields), $planID]);
            } else {
                $fields += ['planYear' => $year, 'source' => 'added', 'seasonKey' => regStr($b, 'seasonKey', 50),
                            'holidayDate' => regDate(regStr($b, 'holidayDate', 10), 'Holiday date'), 'idealDate' => $placed['movedFrom'] ? $want : null];
                $cols = implode(', ', array_keys($fields));
                $pdo->prepare("INSERT INTO ReleasePlan ($cols) VALUES (" . implode(', ', array_fill(0, count($fields), '?')) . ')')
                    ->execute(array_values($fields));
                $planID = (int)$pdo->lastInsertId();
            }
            echo json_encode(['ok' => true, 'planID' => $planID, 'placed' => $placed]);
            exit;
        }

        case 'save_product_platforms': {
            // Every store the project is sold on (the form's eCommerce
            // Platforms section), replaced as a set, then mirrored into
            // Details.salesPlatforms and the Amazon / Shopify / TPT links by
            // registrySyncSalesPlatforms(). Etsy and Patreon keep their date and
            // link in their own columns (the form saves those with the project
            // and details), so their rows here hold the role and status only.
            $pid = regInt($b, 'projectId') ?? regFail(422, 'projectId is required');
            if (!regRow($pdo, 'Projects', 'projectID', $pid)) regFail(404, 'Project not found');
            $rows = is_array($b['rows'] ?? null) ? $b['rows'] : [];
            $refused = [];
            $clean = [];
            foreach ($rows as $i => $r) {
                $platform = regRow($pdo, 'Platforms', 'platformID', (int)($r['platformID'] ?? 0));
                if (!$platform) continue;
                $ownColumns = in_array($platform['slug'], ['etsy', 'patreon'], true);
                $clean[(int)$platform['platformID']] = [
                    'role'        => regEnum($r, 'role', ['early_access', 'launch', 'sustain', 'sale'], 'launch'),
                    'plannedDate' => $ownColumns ? null : regDate(regStr($r, 'plannedDate', 10), $platform['name'] . ' date'),
                    'listingUrl'  => $ownColumns ? null : regUrl(regStr($r, 'listingUrl', 500)),
                    'status'      => regEnum($r, 'status', ['planned', 'live', 'retired'], 'planned'),
                ];
            }
            regTx($pdo, function () use ($pdo, $pid, $clean) {
                $pdo->prepare('DELETE FROM ProductPlatforms WHERE projectID = ?')->execute([$pid]);
                foreach ($clean as $platformID => $r) {
                    $pdo->prepare('INSERT INTO ProductPlatforms (projectID, platformID, role, plannedDate, listingUrl, status) VALUES (?,?,?,?,?,?)')
                        ->execute([$pid, $platformID, $r['role'], $r['plannedDate'], $r['listingUrl'], $r['status']]);
                }
                registryBump($pdo, 'product_platforms', $pid, 'update', null, ['rows' => $clean]);
                registrySyncSalesPlatforms($pdo, $pid, true);
            });
            echo json_encode(['ok' => true, 'warnings' => $refused]);
            exit;
        }
    }
    regFail(400, 'Unknown action');
} catch (PDOException $e) {
    regFail(500, 'The registry could not be saved or read.', ['detail' => errorDetail($e), 'hint' => registrySchemaHint($pdo)]);
} catch (RuntimeException $e) {
    regFail(503, $e->getMessage());
}

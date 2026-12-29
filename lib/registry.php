<?php
/**
 * The registry — brands, channels, platforms, accounts, aliases, product-type
 * defaults — and the per-product questions asked of it (anchor date, phases,
 * readiness) plus the Health warnings. docs/Registry_Spec.md §4–§7, §12.
 *
 * One set of functions for every caller: the Registry page's API
 * (api/registry.php), the project form, the feed (api/registry-feed.php) and
 * the MCP tools — the same "one shared PHP function, no round-trip" arrangement
 * as lib/insights.php.
 *
 * Names are mutable, IDs are not. Nothing here compares a name column to a
 * name column in another table (collations differ, CLAUDE.md); names are
 * matched in PHP or against a bound parameter.
 *
 * Every function degrades on a database that hasn't run sql/049–051:
 * registryReady() says whether the tables exist, and readers return empty
 * lists rather than throwing.
 */

require_once __DIR__ . '/../config/registry.php';
require_once __DIR__ . '/../config/dod.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/seasons.php';
require_once __DIR__ . '/linked-db.php';   // the price-change check asks Priorities

// ── Readiness of the schema ──────────────────────────────────────────────────

function registryReady(PDO $pdo): bool {
    static $ready = null;
    if ($ready === null) {
        try { $ready = schemaHasTable($pdo, 'Brands') && schemaHasTable($pdo, 'Channels'); }
        catch (PDOException $e) { $ready = false; }
    }
    return $ready;
}

// What is missing, as a message naming the file to run, or null.
function registrySchemaHint(PDO $pdo): ?string {
    try {
        if (!schemaHasTable($pdo, 'Brands'))   return 'The registry tables are missing - run sql/049_registry.sql (Diagnostics > Database).';
        if (!schemaHasTable($pdo, 'Seasons'))  return 'The Seasons/Holidays tables are missing - run sql/050_seasons_holidays.sql (Diagnostics > Database).';
        if (!schemaHasTable($pdo, 'Events'))   return 'The Events/Giveaways tables are missing - run sql/051_events_giveaways.sql (Diagnostics > Database).';
    } catch (PDOException $e) {
        return null;
    }
    return null;
}

// Fill config/dod.php's profile map from ProductTypes.dodProfile, once per
// request. Every caller that grades the Definition of Done with a database
// handy calls this first so the board, the form, the move gate and the
// connector all use the same profile for a type. Silent on an old schema.
function registryLoadDodProfiles(PDO $pdo): array {
    static $loaded = null;
    if ($loaded !== null) return $loaded;
    $loaded = [];
    try {
        if (schemaHasColumn($pdo, 'ProductTypes', 'dodProfile')) {
            foreach ($pdo->query('SELECT typeName, dodProfile FROM ProductTypes WHERE dodProfile IS NOT NULL') as $r) {
                $loaded[$r['typeName']] = $r['dodProfile'];
            }
        }
    } catch (PDOException $e) {
        $loaded = [];
    }
    dodProfileMap($loaded);
    return $loaded;
}

// The same map, lowercased, for the browser (window.DOD_TYPE_PROFILES).
function registryDodProfilesForJs(PDO $pdo): array {
    $out = [];
    foreach (registryLoadDodProfiles($pdo) as $name => $profile) $out[mb_strtolower($name)] = $profile;
    return $out;
}

// ── Names ────────────────────────────────────────────────────────────────────

// Why a Brand/Channel/Platform name is not allowed, or null (spec §5 rule 3).
function registryNameProblem(string $name): ?string {
    if ($name === '')                      return 'A name is required.';
    if ($name !== trim($name))             return 'Remove the space at the start or end of the name.';
    if (preg_match('/\s{2,}/', $name))     return 'Use single spaces in the name.';
    if (preg_match("/['’]/u", $name))      return 'Leave the apostrophe out of the name (other apps match it exactly).';
    if (mb_strlen($name) > 100)            return 'Keep the name to 100 characters.';
    return null;
}

// Lowercase, trimmed, single spaces, & -> and, no apostrophes. For "did you
// mean" suggestions only; exact-match consumers still get the exact name.
function registryMatchKey(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = str_replace(["'", '’', '&'], ['', '', ' and '], $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function registrySlugify(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = str_replace(['&', "'", '’'], ['and', '', ''], $s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

// ── Audit ────────────────────────────────────────────────────────────────────

// Record a registry write and bump the version (spec §4.4). Call inside the
// caller's transaction. $old/$new are arrays of the changed fields only.
function registryBump(PDO $pdo, string $entityType, int $entityID, string $action, ?array $old, ?array $new, string $actor = 'admin'): void {
    // RegistryChangeLog.action is ENUM('create','update','deactivate','reactivate')
    // (sql/049). Finer actions (a giveaway's 'status', an event's 'copy_drafted')
    // are logged as 'update' with the real one kept in newValue as _action: on a
    // strict-mode server the bare value was refused, which failed Mark live.
    if (!in_array($action, ['create', 'update', 'deactivate', 'reactivate'], true)) {
        $new = ['_action' => $action] + ($new ?? []);
        $action = 'update';
    }
    $pdo->prepare('INSERT INTO RegistryChangeLog (entityType, entityID, action, oldValue, newValue, actor) VALUES (?,?,?,?,?,?)')
        ->execute([$entityType, $entityID, $action,
                   $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
                   $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE), $actor]);
    $pdo->exec('INSERT INTO RegistryMeta (id, version) VALUES (1, 2) ON DUPLICATE KEY UPDATE version = version + 1');
}

function registryVersion(PDO $pdo): int {
    try {
        $v = $pdo->query('SELECT version FROM RegistryMeta WHERE id = 1')->fetchColumn();
        return $v === false ? 0 : (int)$v;
    } catch (PDOException $e) {
        return 0;
    }
}

// The fields of $new whose values differ from $old: [oldSubset, newSubset].
function registryDiff(array $old, array $new): array {
    $o = [];
    $n = [];
    foreach ($new as $k => $v) {
        $was = $old[$k] ?? null;
        if ((string)$was !== (string)$v || ($was === null) !== ($v === null)) {
            $o[$k] = $was;
            $n[$k] = $v;
        }
    }
    return [$o, $n];
}

// ── Reading the registry ─────────────────────────────────────────────────────

function registryBrands(PDO $pdo, bool $activeOnly = false): array {
    if (!registryReady($pdo)) return [];
    return $pdo->query('SELECT * FROM Brands' . ($activeOnly ? ' WHERE isActive = 1' : '') . ' ORDER BY sortOrder, name')->fetchAll();
}

function registryChannels(PDO $pdo, bool $activeOnly = false): array {
    if (!registryReady($pdo)) return [];
    return $pdo->query('SELECT c.*, b.name AS brandName, b.isActive AS brandActive
                          FROM Channels c JOIN Brands b ON b.brandID = c.brandID'
                     . ($activeOnly ? ' WHERE c.isActive = 1' : '')
                     . ' ORDER BY b.sortOrder, c.sortOrder, c.name')->fetchAll();
}

function registryPlatforms(PDO $pdo, bool $activeOnly = false): array {
    if (!registryReady($pdo)) return [];
    $rows = $pdo->query('SELECT * FROM Platforms' . ($activeOnly ? ' WHERE isActive = 1' : '') . ' ORDER BY sortOrder, name')->fetchAll();
    foreach ($rows as &$r) $r['group'] = platformGroupFor($r['kind']);
    return $rows;
}

// The umbrella's website (RegistryMeta.umbrellaWebsite, sql/053). The umbrella
// has no row of its own, so it lives on the registry's single meta row. Null
// before sql/053 has run.
function registryUmbrellaWebsite(PDO $pdo): ?string {
    if (!registryReady($pdo) || !schemaHasColumn($pdo, 'RegistryMeta', 'umbrellaWebsite')) return null;
    $v = $pdo->query('SELECT umbrellaWebsite FROM RegistryMeta WHERE id = 1')->fetchColumn();
    return $v === false || $v === null || $v === '' ? null : (string)$v;
}

function registryAccounts(PDO $pdo): array {
    if (!registryReady($pdo)) return [];
    return $pdo->query('SELECT a.*, p.name AS platformName, p.kind AS platformKind
                          FROM PlatformAccounts a JOIN Platforms p ON p.platformID = a.platformID
                         ORDER BY p.sortOrder, a.ownerType, a.accountID')->fetchAll();
}

function registryAliases(PDO $pdo): array {
    if (!registryReady($pdo)) return [];
    return $pdo->query('SELECT * FROM RegistryAliases ORDER BY entityType, entityID, appKey, aliasValue')->fetchAll();
}

// entityType => entityID => appKey => [values].
function registryAliasIndex(PDO $pdo): array {
    $idx = [];
    foreach (registryAliases($pdo) as $a) {
        $idx[$a['entityType']][(int)$a['entityID']][$a['appKey']][] = $a['aliasValue'];
    }
    return $idx;
}

// The product types with their registry fields, parent name and default
// platforms. Works before sql/049 (registry fields come back null).
function registryProductTypes(PDO $pdo): array {
    $hasReg = schemaHasColumn($pdo, 'ProductTypes', 'dodProfile');
    $cols = 't.typeID, t.typeName, t.parentID, t.sortOrder, p.typeName AS parentName'
          . ($hasReg ? ', t.spineVariant, t.defaultChannelID, t.engine, t.dodProfile' : '');
    $rows = $pdo->query("SELECT $cols FROM ProductTypes t LEFT JOIN ProductTypes p ON p.typeID = t.parentID
                          ORDER BY COALESCE(p.sortOrder, t.sortOrder), t.parentID IS NOT NULL, t.sortOrder, t.typeName")->fetchAll();
    $children = [];
    foreach ($rows as $r) if ($r['parentID'] !== null) $children[(int)$r['parentID']] = true;
    $defaults = [];
    if ($hasReg && schemaHasTable($pdo, 'ProductTypePlatforms')) {
        foreach ($pdo->query('SELECT tp.typeID, tp.role, tp.sortOrder, pl.platformID, pl.name
                                FROM ProductTypePlatforms tp JOIN Platforms pl ON pl.platformID = tp.platformID
                               ORDER BY tp.sortOrder, pl.sortOrder') as $d) {
            $defaults[(int)$d['typeID']][] = ['platformID' => (int)$d['platformID'], 'platform' => $d['name'], 'role' => $d['role']];
        }
    }
    foreach ($rows as &$r) {
        $r['typeID']        = (int)$r['typeID'];
        $r['isGroup']       = isset($children[$r['typeID']]);
        $r['effectiveProfile'] = $r['isGroup'] ? null : dodProfileFor($r['typeName'], ['dodProfile' => $r['dodProfile'] ?? null]);
        $r['defaultPlatforms'] = $defaults[$r['typeID']] ?? [];
    }
    return $rows;
}

// One type row by name (bound parameter, never a cross-table comparison),
// resolving the Online Sequence alias.
function registryTypeByName(PDO $pdo, ?string $name): ?array {
    $name = canonicalProductType($name);
    foreach (registryProductTypes($pdo) as $t) {
        if (strcasecmp($t['typeName'], $name) === 0) return $t;
    }
    return null;
}

// Every account a channel has: its own, its brand's and the umbrella's, each
// flagged inheritedFrom (channel | brand | umbrella).
function registryChannelAccounts(array $channel, array $accounts): array {
    $out = [];
    foreach ($accounts as $a) {
        $from = null;
        if ($a['ownerType'] === 'channel' && (int)$a['channelID'] === (int)$channel['channelID']) $from = 'channel';
        elseif ($a['ownerType'] === 'brand' && (int)$a['brandID'] === (int)$channel['brandID'])  $from = 'brand';
        elseif ($a['ownerType'] === 'umbrella')                                                 $from = 'umbrella';
        if ($from === null) continue;
        $out[] = ['platform' => $a['platformName'], 'kind' => $a['platformKind'], 'handle' => $a['handle'],
                  'url' => $a['url'], 'status' => $a['status'], 'inheritedFrom' => $from];
    }
    return $out;
}

// What still points at a channel, as readable lines ("2 projects: A, B"). Empty
// means nothing does, so it may be deleted. Its aliases are not counted: they
// are its own and go with it. Ideas are not either: they stay, with no line.
function registryChannelUses(PDO $pdo, int $channelID): array {
    $uses = [];
    foreach ([
        ['Projects',         'projectName',  'channelID',        'project'],
        ['ProductTypes',     'typeName',     'defaultChannelID', 'product type'],
        ['Giveaways',        'title',        'channelID',        'giveaway'],
        ['PlatformAccounts', "COALESCE(handle, url, '')", 'channelID', 'account'],
        ['CampaignTasks',    'campaignName', 'channelID',        'campaign task'],
    ] as [$table, $label, $col, $what]) {
        if (!schemaHasTable($pdo, $table)) continue;
        $s = $pdo->prepare("SELECT $label FROM $table WHERE $col = ?");
        $s->execute([$channelID]);
        $names = $s->fetchAll(PDO::FETCH_COLUMN);
        if (!$names) continue;
        $n     = count($names);
        $shown = array_slice(array_values(array_unique(array_filter($names))), 0, 5);
        $uses[] = $n . ' ' . $what . ($n === 1 ? '' : 's') . ($shown ? ': ' . implode(', ', $shown) : '');
    }
    return $uses;
}

// Aliases for an entity as appKey => value (or a list for legacy and keys
// that legitimately hold several, like the umbrella's blog page keys).
function registryAliasMap(array $idx, string $type, int $id): array {
    $out = [];
    foreach ($idx[$type][$id] ?? [] as $appKey => $values) {
        $out[$appKey] = ($appKey === 'legacy' || count($values) > 1) ? $values : $values[0];
    }
    if (!isset($out['legacy'])) $out['legacy'] = [];
    return $out;
}

// The name an app should use for an entity: its alias for that app, else the
// canonical name.
function registryAppName(array $aliases, string $name, ?string $app): string {
    if ($app === 'content_generator' && !empty($aliases['content_generator'])) {
        return is_array($aliases['content_generator']) ? $aliases['content_generator'][0] : $aliases['content_generator'];
    }
    return $name;
}

// The whole registry as one array: the feed's resource=all and the MCP
// get_registry payload (spec §7.2).
function registrySnapshot(PDO $pdo, ?string $app = null): array {
    $idx      = registryAliasIndex($pdo);
    $accounts = registryAccounts($pdo);
    $channels = registryChannels($pdo);

    $out = [
        'ok'          => true,
        'version'     => registryVersion($pdo),
        'generatedAt' => date('c'),
        'timezone'    => date_default_timezone_get(),
        'umbrella'    => [
            'name'     => REGISTRY_UMBRELLA_NAME,
            'website'  => registryUmbrellaWebsite($pdo),
            'aliases'  => registryAliasMap($idx, 'umbrella', 0),
            'accounts' => array_values(array_map(fn($a) => ['platform' => $a['platformName'], 'handle' => $a['handle'], 'url' => $a['url'], 'status' => $a['status']],
                                    array_filter($accounts, fn($a) => $a['ownerType'] === 'umbrella'))),
        ],
        'brands' => [], 'channels' => [], 'platforms' => [], 'productTypes' => [], 'seasons' => [],
        'platformGroups' => array_map(fn($g) => ['label' => $g['label'], 'kinds' => $g['kinds']], PLATFORM_GROUPS),
    ];
    $brandSite = [];
    foreach (registryBrands($pdo) as $b) {
        $al = registryAliasMap($idx, 'brand', (int)$b['brandID']);
        $brandSite[(int)$b['brandID']] = $b['website'] ?? null;
        $out['brands'][] = ['id' => (int)$b['brandID'], 'name' => $b['name'], 'slug' => $b['slug'],
            'website' => $b['website'] ?? null,
            'isActive' => (bool)$b['isActive'], 'sortOrder' => (int)$b['sortOrder'],
            'appName' => registryAppName($al, $b['name'], $app), 'aliases' => $al,
            'accounts' => array_values(array_map(fn($a) => ['platform' => $a['platformName'], 'handle' => $a['handle'], 'url' => $a['url'], 'status' => $a['status']],
                          array_filter($accounts, fn($a) => $a['ownerType'] === 'brand' && (int)$a['brandID'] === (int)$b['brandID'])))];
    }
    foreach ($channels as $c) {
        $al = registryAliasMap($idx, 'channel', (int)$c['channelID']);
        $out['channels'][] = ['id' => (int)$c['channelID'], 'brandId' => (int)$c['brandID'], 'brandName' => $c['brandName'],
            'name' => $c['name'], 'slug' => $c['slug'], 'appName' => registryAppName($al, $c['name'], $app),
            'description' => $c['description'], 'lifecycle' => $c['lifecycle'], 'dormantUntil' => $c['dormantUntil'],
            // A channel with no website of its own inherits its brand's, the
            // same way it inherits the brand's accounts; websiteFrom says which.
            'website' => ($c['website'] ?? null) ?: ($brandSite[(int)$c['brandID']] ?? null),
            'websiteFrom' => ($c['website'] ?? null) ? 'channel' : (($brandSite[(int)$c['brandID']] ?? null) ? 'brand' : null),
            'frontDoor' => ['name' => $c['frontDoorName'], 'url' => $c['frontDoorUrl'], 'status' => $c['frontDoorStatus']],
            'aliases' => $al, 'accounts' => registryChannelAccounts($c, $accounts), 'isActive' => (bool)$c['isActive']];
    }
    foreach (registryPlatforms($pdo) as $p) {
        $out['platforms'][] = ['id' => (int)$p['platformID'], 'name' => $p['name'], 'slug' => $p['slug'], 'kind' => $p['kind'],
            'group' => $p['group'], 'automation' => $p['automation'], 'publisher' => $p['publisher'],
            'charLimit' => $p['charLimit'] !== null ? (int)$p['charLimit'] : null, 'needsImage' => (bool)$p['needsImage'],
            'utmSource' => $p['utmSource'], 'utmMedium' => $p['utmMedium'], 'notes' => $p['notes'], 'isActive' => (bool)$p['isActive']];
    }
    $chName = [];
    foreach ($channels as $c) $chName[(int)$c['channelID']] = $c['name'];
    foreach (registryProductTypes($pdo) as $t) {
        $legacy = [];
        foreach (PRODUCT_TYPE_ALIASES as $old => $new) if (strcasecmp($new, $t['typeName']) === 0) $legacy[] = $old;
        foreach ($idx['product_type'][$t['typeID']]['legacy'] ?? [] as $l) $legacy[] = $l;
        $out['productTypes'][] = ['id' => $t['typeID'], 'name' => $t['typeName'], 'parent' => $t['parentName'],
            'isGroup' => $t['isGroup'], 'spineVariant' => $t['spineVariant'] ?? null, 'engine' => $t['engine'] ?? null,
            'dodProfile' => $t['effectiveProfile'],
            'defaultChannel' => isset($t['defaultChannelID']) && $t['defaultChannelID'] !== null ? ($chName[(int)$t['defaultChannelID']] ?? null) : null,
            'defaultPlatforms' => array_map(fn($d) => ['platform' => $d['platform'], 'role' => $d['role']], $t['defaultPlatforms']),
            'legacyNames' => array_values(array_unique($legacy))];
    }
    $out['seasons'] = registrySeasonsNext($pdo);
    return $out;
}

// Each season with its current-or-next range (the one that hasn't ended).
function registrySeasonsNext(PDO $pdo, ?string $today = null): array {
    $today = $today ?? date('Y-m-d');
    $y = (int)substr($today, 0, 4);
    $byYear = [$y - 1 => seasonCalendar($pdo, $y - 1), $y => seasonCalendar($pdo, $y), $y + 1 => seasonCalendar($pdo, $y + 1)];
    $out = [];
    foreach ($byYear[$y] as $i => $s) {
        $pick = $s;
        foreach ([$y - 1, $y, $y + 1] as $yy) {
            $c = $byYear[$yy][$i] ?? null;
            if ($c && $c['range'] && $c['range']['end'] >= $today) { $pick = $c; break; }
        }
        $out[] = $pick;
    }
    return $out;
}

// ── Resolving names (spec §5 rule 5) ─────────────────────────────────────────

// How a name resolves for one entity type. Returns
// ['status' => exact|alias|legacy|suggest|unknown, 'canonical', 'appName', 'id', 'suggestions' => [...]].
// $type: brand | channel | platform | product_type | season | holiday | product.
// A Channel or Brand name given as a brand / channel follows the legacy rule
// of the spec (a channel name in a `brand` field resolves to its Brand).
function registryResolve(PDO $pdo, string $type, ?string $value, ?string $app = null): array {
    $value = trim((string)$value);
    $none  = ['status' => 'unknown', 'canonical' => null, 'appName' => null, 'id' => null, 'suggestions' => []];
    if ($value === '') return $none;
    $lower = mb_strtolower($value);
    $mk    = registryMatchKey($value);

    if ($type === 'season' || $type === 'holiday') {
        if ($type === 'season') {
            $r = seasonResolve($pdo, $value);
            return ['status' => $r['status'] === 'empty' ? 'unknown' : $r['status'], 'canonical' => $r['key'], 'appName' => $r['key'],
                    'id' => null, 'suggestions' => $r['suggestions'], 'label' => $r['label'], 'via' => $r['via']];
        }
        foreach (holidaysAll($pdo, false) as $h) {
            if ($lower === mb_strtolower($h['holidayKey']) || $lower === mb_strtolower($h['name'])) {
                return ['status' => 'exact', 'canonical' => $h['holidayKey'], 'appName' => $h['name'], 'id' => (int)$h['holidayID'], 'suggestions' => [], 'season' => $h['seasonKey']];
            }
        }
        return $none;
    }

    if ($type === 'product') {
        $stmt = $pdo->prepare('SELECT projectID, projectName, slug FROM Projects WHERE projectName = ? OR slug = ? LIMIT 1');
        $stmt->execute([$value, $value]);
        if ($row = $stmt->fetch()) {
            return ['status' => 'exact', 'canonical' => $row['projectName'], 'appName' => $row['projectName'], 'id' => (int)$row['projectID'], 'suggestions' => []];
        }
        $sugg = [];
        foreach ($pdo->query('SELECT projectName FROM Projects ORDER BY projectName') as $r) {
            if (levenshtein(registryMatchKey($r['projectName']), $mk) <= 3) $sugg[] = $r['projectName'];
        }
        return array_merge($none, ['status' => $sugg ? 'suggest' : 'unknown', 'suggestions' => $sugg]);
    }

    if ($type === 'product_type') {
        foreach (registryProductTypes($pdo) as $t) {
            if (strcasecmp($t['typeName'], $value) === 0) {
                return ['status' => 'exact', 'canonical' => $t['typeName'], 'appName' => $t['typeName'], 'id' => $t['typeID'], 'suggestions' => []];
            }
        }
        $canon = canonicalProductType($value);
        $idx = registryAliasIndex($pdo);
        foreach (registryProductTypes($pdo) as $t) {
            $legacy = array_map('mb_strtolower', $idx['product_type'][$t['typeID']]['legacy'] ?? []);
            if (strcasecmp($t['typeName'], $canon) === 0 || in_array($lower, $legacy, true)) {
                return ['status' => 'legacy', 'canonical' => $t['typeName'], 'appName' => $t['typeName'], 'id' => $t['typeID'], 'suggestions' => []];
            }
        }
        $sugg = [];
        foreach (registryProductTypes($pdo) as $t) {
            if (!$t['isGroup'] && levenshtein(registryMatchKey($t['typeName']), $mk) <= 3) $sugg[] = $t['typeName'];
        }
        return array_merge($none, ['status' => $sugg ? 'suggest' : 'unknown', 'suggestions' => $sugg]);
    }

    // brand / channel / platform
    $rows = $type === 'brand' ? registryBrands($pdo) : ($type === 'channel' ? registryChannels($pdo) : registryPlatforms($pdo));
    $idKey = $type === 'brand' ? 'brandID' : ($type === 'channel' ? 'channelID' : 'platformID');
    $idx = registryAliasIndex($pdo);

    if ($type === 'brand' && strcasecmp($value, REGISTRY_UMBRELLA_NAME) === 0) {
        return ['status' => 'exact', 'canonical' => REGISTRY_UMBRELLA_NAME, 'appName' => REGISTRY_UMBRELLA_NAME, 'id' => 0, 'suggestions' => [], 'umbrella' => true];
    }
    foreach ($rows as $r) {
        if ($r['name'] === $value) {
            $al = registryAliasMap($idx, $type, (int)$r[$idKey]);
            return ['status' => 'exact', 'canonical' => $r['name'], 'appName' => registryAppName($al, $r['name'], $app), 'id' => (int)$r[$idKey], 'suggestions' => []];
        }
    }
    foreach ($rows as $r) {
        foreach ($idx[$type][(int)$r[$idKey]] ?? [] as $appKey => $values) {
            if ($appKey === 'legacy') continue;
            if ($app !== null && $appKey !== $app && !in_array($appKey, ['mailerlite_group_name', 'content_generator'], true)) continue;
            foreach ($values as $v) {
                if (mb_strtolower($v) === $lower) {
                    return ['status' => 'alias', 'canonical' => $r['name'], 'appName' => $v, 'id' => (int)$r[$idKey], 'suggestions' => []];
                }
            }
        }
    }
    foreach ($rows as $r) {
        foreach ($idx[$type][(int)$r[$idKey]]['legacy'] ?? [] as $v) {
            if (mb_strtolower($v) === $lower) {
                $al = registryAliasMap($idx, $type, (int)$r[$idKey]);
                return ['status' => 'legacy', 'canonical' => $r['name'], 'appName' => registryAppName($al, $r['name'], $app), 'id' => (int)$r[$idKey], 'suggestions' => []];
            }
        }
    }
    // A brand field holding a CHANNEL name resolves to that channel's brand.
    if ($type === 'brand') {
        foreach (registryChannels($pdo) as $c) {
            if (strcasecmp($c['name'], $value) === 0) {
                return ['status' => 'legacy', 'canonical' => $c['brandName'], 'appName' => $c['brandName'], 'id' => (int)$c['brandID'], 'suggestions' => [], 'fromChannel' => $c['name']];
            }
        }
    }
    $sugg = [];
    foreach ($rows as $r) {
        $rk = registryMatchKey($r['name']);
        if ($rk === $mk || levenshtein($rk, $mk) <= 3) $sugg[] = $r['name'];
    }
    return array_merge($none, ['status' => $sugg ? 'suggest' : 'unknown', 'suggestions' => $sugg]);
}

// ── One product ──────────────────────────────────────────────────────────────

// ── eCommerce Platforms: ProductPlatforms is where every store is recorded ──
//
// Since 2026-11-15 the project form's eCommerce Platforms section lists EVERY
// store a project is sold on as a ProductPlatforms row, Etsy and Patreon
// included. Two kinds of fact come out of that list:
//   - Etsy's and Patreon's DATE and LINK stay in their own columns
//     (Projects.releaseDate / patreonReleaseDate, Details.listing /
//     patreonListing), which the DoD, the board, Metrics, the pretty links and
//     the reschedule all read and several other paths write. The form's Etsy
//     and Patreon rows edit those columns; their ProductPlatforms rows keep
//     the role and status only (date and link stored NULL), so no second copy
//     can go stale.
//   - Which stores the DoD asks about (Details.salesPlatforms, sql/062) and the
//     Amazon / Shopify / TPT links (Details.amazonLink / shopifyLink / tptLink)
//     are MIRRORS of the rows, written only by registrySyncSalesPlatforms()
//     below after the rows change. The rows are the record for those.
// Registry slug => SALES_PLATFORMS key (config/dod.php).
const STORE_PLATFORM_KEYS = ['etsy' => 'etsy', 'patreon' => 'patreon', 'amazon-kdp' => 'amazon', 'shopify' => 'shopify', 'tpt' => 'tpt'];
const STORE_LINK_COLUMNS  = ['amazon' => 'amazonLink', 'shopify' => 'shopifyLink', 'tpt' => 'tptLink'];

/**
 * Which stores a project with no recorded choice was graded by: Etsy for any
 * type not sold from its own site, Patreon when it holds a Patreon date,
 * listing or confirmation (or is an elimination puzzle that isn't special,
 * which always owed the date) and isn't digital. The PHP twin of
 * defaultSalesPlatforms() in js/project-form.js.
 */
function registryInferStorePlatforms(array $d, array $p): array {
    $type = $d['productType'] ?? null;
    if (isOffEtsyType($type)) return [];
    $profile = dodProfileFor($type);
    $has = fn($v) => trim((string)($v ?? '')) !== '';
    $keys = ['etsy'];
    if ($profile !== 'digital' && ($has($p['patreonReleaseDate'] ?? null) || $has($d['patreonListing'] ?? null)
            || !empty($d['patreonLive']) || ($profile === 'elimination_puzzle' && empty($d['isSpecial'])))) {
        $keys[] = 'patreon';
    }
    return $keys;
}

/**
 * Rewrite Details.salesPlatforms and the Amazon / Shopify / TPT link mirrors
 * from the project's ProductPlatforms rows.
 *
 * $explicit = true: the rows ARE the whole choice (the form sends every store).
 * $explicit = false (an import's `platforms`, which never carries Etsy or
 * Patreon): when the project has no Etsy or Patreon row, those two come from
 * the recorded choice, or are inferred for a project that never had one, and
 * their rows are added so the form shows them.
 * Best-effort: a database without sql/062 or ProductPlatforms just returns.
 */
function registrySyncSalesPlatforms(PDO $pdo, int $projectId, bool $explicit): void {
    if (!schemaHasTable($pdo, 'ProductPlatforms') || !schemaHasColumn($pdo, 'Details', 'salesPlatforms')) return;
    $stmt = $pdo->prepare('SELECT pl.slug, pp.listingUrl FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
                            WHERE pp.projectID = ?');
    $stmt->execute([$projectId]);
    $keys  = [];
    $links = array_fill_keys(array_values(STORE_LINK_COLUMNS), null);
    foreach ($stmt->fetchAll() as $r) {
        $key = STORE_PLATFORM_KEYS[$r['slug']] ?? null;
        if ($key === null) continue;
        $keys[$key] = true;
        if (isset(STORE_LINK_COLUMNS[$key])) $links[STORE_LINK_COLUMNS[$key]] = $r['listingUrl'] ?: null;
    }

    $d = $pdo->prepare('SELECT d.*, p.patreonReleaseDate FROM Details d JOIN Projects p ON p.projectID = d.projectID WHERE d.projectID = ?');
    $d->execute([$projectId]);
    $d = $d->fetch();
    if (!$d) return;   // no Details row yet: the details save that follows writes it, and the next sync fills this

    if (!$explicit && !isset($keys['etsy']) && !isset($keys['patreon'])) {
        $was   = dodSalesPlatforms($d);
        $carry = $was !== null ? array_values(array_intersect($was, ['etsy', 'patreon'])) : registryInferStorePlatforms($d, $d);
        foreach ($carry as $k) {
            $keys[$k] = true;
            $slug = array_search($k, STORE_PLATFORM_KEYS, true);
            $pid  = $pdo->prepare('SELECT platformID FROM Platforms WHERE slug = ?');
            $pid->execute([$slug]);
            if ($platformID = $pid->fetchColumn()) {
                $pdo->prepare('INSERT IGNORE INTO ProductPlatforms (projectID, platformID, role, plannedDate, listingUrl, status) VALUES (?,?,?,NULL,NULL,?)')
                    ->execute([$projectId, (int)$platformID, $k === 'patreon' ? 'early_access' : 'launch', 'planned']);
            }
        }
    }

    $list = implode(',', normalizeSalesPlatforms(array_keys($keys)));
    $pdo->prepare('UPDATE Details SET salesPlatforms = ?, amazonLink = ?, shopifyLink = ?, tptLink = ? WHERE projectID = ?')
        ->execute([$list, $links['amazonLink'], $links['shopifyLink'], $links['tptLink'], $projectId]);
}

/**
 * Every store row of a project for the form, in platform order: Etsy and
 * Patreon with the date and link from their own columns (see above), every
 * other store with its own. $row is registryProductRow()'s answer.
 */
function registryStoreRows(PDO $pdo, array $row): array {
    if (!registryReady($pdo) || !schemaHasTable($pdo, 'ProductPlatforms')) return [];
    $pp = $pdo->prepare('SELECT pp.*, pl.slug FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
                          WHERE pp.projectID = ? ORDER BY pl.sortOrder');
    $pp->execute([(int)$row['projectID']]);
    $day = fn($v) => $v ? substr((string)$v, 0, 10) : null;
    $out = [];
    foreach ($pp->fetchAll() as $p) {
        $date = $day($p['plannedDate']);
        $url  = $p['listingUrl'];
        if ($p['slug'] === 'etsy')    { $date = $day($row['releaseDate'] ?? null);        $url = $row['listing'] ?? null; }
        if ($p['slug'] === 'patreon') { $date = $day($row['patreonReleaseDate'] ?? null); $url = $row['patreonListing'] ?? null; }
        $out[] = ['platformID' => (int)$p['platformID'], 'slug' => $p['slug'], 'role' => $p['role'], 'plannedDate' => $date,
                  'listingUrl' => $url, 'status' => $p['status']];
    }
    return $out;
}

// Projects + Details + channel/brand + type row + other platforms for one
// project, or null. The input every per-product question below needs.
function registryProductRow(PDO $pdo, int $projectId): ?array {
    $hasCh = schemaHasColumn($pdo, 'Projects', 'channelID');
    $stmt = $pdo->prepare('SELECT p.*, d.* , p.projectID AS projectID, d.projectID AS detailsID FROM Projects p
                             LEFT JOIN Details d ON d.projectID = p.projectID WHERE p.projectID = ?');
    $stmt->execute([$projectId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $row['channel'] = null;
    if ($hasCh && $row['channelID'] !== null && registryReady($pdo)) {
        $c = $pdo->prepare('SELECT c.*, b.name AS brandName FROM Channels c JOIN Brands b ON b.brandID = c.brandID WHERE c.channelID = ?');
        $c->execute([(int)$row['channelID']]);
        $row['channel'] = $c->fetch() ?: null;
    }
    $row['type'] = registryTypeByName($pdo, $row['productType'] ?? null);
    $row['otherPlatforms'] = [];
    if (registryReady($pdo) && schemaHasTable($pdo, 'ProductPlatforms')) {
        // Etsy and Patreon rows exist since the form's eCommerce Platforms
        // section (2026-11-15) records every store, but their dates and links
        // live in their own columns, which every reader here already uses. So
        // `otherPlatforms` stays what its name says.
        $pp = $pdo->prepare("SELECT pp.*, pl.name AS platform FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
                              WHERE pp.projectID = ? AND pl.slug NOT IN ('etsy', 'patreon') ORDER BY pl.sortOrder");
        $pp->execute([$projectId]);
        $row['otherPlatforms'] = $pp->fetchAll();
    }
    return $row;
}

// The release spine variant in effect: the project's override, else its type's.
function productEffectiveSpine(array $row): ?string {
    if (!empty($row['spineOverride'])) return $row['spineOverride'];
    return $row['type']['spineVariant'] ?? null;
}

// T (spec §4.2): the Etsy release date; else the earliest planned launch on
// another platform; else the early release date; else the access-live date.
// Returns ['date' => ?string, 'source' => string].
function productAnchorDate(array $row): array {
    $d = fn($v) => $v ? substr((string)$v, 0, 10) : null;
    if ($d($row['releaseDate'] ?? null)) return ['date' => $d($row['releaseDate']), 'source' => 'Etsy release date'];
    $best = null;
    foreach ($row['otherPlatforms'] ?? [] as $p) {
        if (($p['role'] ?? '') === 'launch' && $d($p['plannedDate'] ?? null) && ($best === null || $d($p['plannedDate']) < $best[0])) {
            $best = [$d($p['plannedDate']), $p['platform'] . ' launch'];
        }
    }
    if ($best) return ['date' => $best[0], 'source' => $best[1]];
    if ($d($row['earlyReleaseDate'] ?? null)) return ['date' => $d($row['earlyReleaseDate']), 'source' => 'Early release date'];
    if ($d($row['accessLiveDate'] ?? null))   return ['date' => $d($row['accessLiveDate']),   'source' => 'Access live date'];
    return ['date' => null, 'source' => 'none'];
}

// Phases (spec §4.2), derived from the sql/035 columns for escape rooms and
// the other own-site products. Empty for everything else.
function productPhases(array $row): array {
    if (!isOffEtsyType($row['productType'] ?? null)) return [];
    $d = fn($v) => $v ? substr((string)$v, 0, 10) : null;
    $out = [];
    if ($d($row['betaStartDate'] ?? null)) {
        $out[] = ['phaseKey' => 'beta', 'startDate' => $d($row['betaStartDate']), 'endDate' => $d($row['betaEndDate'] ?? null), 'price' => null];
    }
    $live = $d($row['accessLiveDate'] ?? null);
    if ($d($row['earlyReleaseDate'] ?? null)) {
        $out[] = ['phaseKey' => 'early_access', 'startDate' => $d($row['earlyReleaseDate']),
                  'endDate' => $live ? seasonAddDays($live, -1) : null,
                  'price' => $row['earlyReleasePrice'] !== null ? (float)$row['earlyReleasePrice'] : null];
    }
    if ($live) {
        $price = $row['price'] !== null && $row['price'] !== '' ? (float)$row['price'] : null;
        $out[] = ['phaseKey' => 'live', 'startDate' => $live, 'endDate' => null, 'price' => $price];
        $early = $row['earlyReleasePrice'] ?? null;
        if ($early !== null && $early !== '' && $price !== null && abs((float)$early - $price) > 0.001) {
            $out[] = ['phaseKey' => 'price_change', 'startDate' => $live, 'endDate' => null, 'price' => $price];
        }
    }
    return $out;
}

// What a product is missing before marketing can be generated (spec §12,
// D13): ['ok' => bool, 'missing' => [keys], 'labels' => [...], 'anchorDate',
// 'anchorSource', 'effectiveSpine', 'phases', 'season', 'frontDoor'].
function productReadiness(PDO $pdo, $rowOrId): ?array {
    $row = is_array($rowOrId) ? $rowOrId : registryProductRow($pdo, (int)$rowOrId);
    if (!$row) return null;
    $missing = [];
    if (empty($row['channelID'])) $missing[] = 'channel';
    if (trim((string)($row['productType'] ?? '')) === '') $missing[] = 'type';
    $anchor = productAnchorDate($row);
    if ($anchor['date'] === null) $missing[] = 'anchor';
    if ($row['price'] === null || $row['price'] === '') $missing[] = 'price';
    if (trim((string)($row['hook'] ?? '')) === '') $missing[] = 'hook';
    if (trim((string)($row['audience'] ?? '')) === '') $missing[] = 'audience';
    $front = $row['channel'] ? ['name' => $row['channel']['frontDoorName'], 'url' => $row['channel']['frontDoorUrl'], 'status' => $row['channel']['frontDoorStatus']] : null;
    if ($row['channel'] && $row['channel']['frontDoorStatus'] === 'open_decision') $missing[] = 'frontDoor';
    $hasPlatform = trim((string)($row['listing'] ?? '')) !== '' || !empty($row['releaseDate'])
                || trim((string)($row['patreonListing'] ?? '')) !== '' || !empty($row['patreonReleaseDate'])
                || !empty($row['otherPlatforms']) || !empty($row['type']['defaultPlatforms']);
    if (!$hasPlatform) $missing[] = 'platform';
    $season = null;
    $key = $row['season'] ?? null;
    if ($key && $key !== 'anytime') {
        $season = seasonUpcoming($pdo, $key);
        $peakMissing = false;
        foreach ($season['holidays'] ?? [] as $h) if ($h['isPeak'] && $h['start'] === null) $peakMissing = true;
        if (!$season || !$season['range'] || $peakMissing) $missing[] = 'season';
    }
    return [
        'ok'             => !$missing,
        'missing'        => $missing,
        'labels'         => array_map(fn($k) => REGISTRY_READINESS_LABELS[$k] ?? $k, $missing),
        'anchorDate'     => $anchor['date'],
        'anchorSource'   => $anchor['source'],
        'effectiveSpine' => productEffectiveSpine($row),
        'phases'         => productPhases($row),
        'season'         => $season,
        'frontDoor'      => $front,
        'brand'          => $row['channel']['brandName'] ?? null,
        'channel'        => $row['channel']['name'] ?? null,
    ];
}

// ── Health (spec §12) ────────────────────────────────────────────────────────

// [['severity' => warn|info, 'code', 'message', 'fix'], ...]. Never throws;
// a section whose tables are missing is skipped.
function registryHealth(PDO $pdo, ?string $today = null): array {
    $today = $today ?? date('Y-m-d');
    $out = [];
    $add = function (string $sev, string $code, string $msg, string $fix) use (&$out) {
        $out[] = ['severity' => $sev, 'code' => $code, 'message' => $msg, 'fix' => $fix];
    };
    if ($hint = registrySchemaHint($pdo)) {
        $add('warn', 'registry_schema', $hint, 'Open Diagnostics > Database and apply the pending migrations.');
        if (!registryReady($pdo)) return $out;
    }
    try {
        // Seasons and holidays.
        $y = (int)substr($today, 0, 4);
        $horizon = seasonAddDays($today, 90);
        foreach ([$y, $y + 1] as $yy) {
            foreach (seasonCalendar($pdo, $yy) as $s) {
                if ($s['source'] === 'none') continue;
                if ($s['source'] === 'missing') {
                    $add('warn', 'season_range_missing', "{$s['label']} has no date range for $yy.",
                         "Enter the $yy range on Registry > Seasons & Holidays.");
                }
                foreach ($s['holidays'] as $h) {
                    if ($h['dateSource'] === 'missing') {
                        $add('warn', 'holiday_date_missing', "{$h['name']} ({$s['label']}) has no date for $yy.",
                             "Enter the $yy date on Registry > Seasons & Holidays.");
                    } elseif ($h['outsideSeason']) {
                        $add('warn', 'holiday_outside_season', "{$h['name']} ($yy: {$h['start']}) falls outside the {$s['label']} season range.",
                             'Widen the season range or move the holiday to another season.');
                    }
                }
            }
        }
        $withSeason = [];
        foreach ($pdo->query("SELECT DISTINCT d.season FROM Details d JOIN Projects p ON p.projectID = d.projectID
                               WHERE d.season IS NOT NULL AND (p.status IS NULL OR p.status NOT IN ('Done','Icebox'))") as $r) {
            $withSeason[$r['season']] = true;
        }
        foreach (registrySeasonsNext($pdo, $today) as $s) {
            if (!$s['leadWindow']) continue;
            $from = $s['leadWindow']['from'];
            if ($from >= $today && $from <= seasonAddDays($today, 14) && empty($withSeason[$s['key']])) {
                $add('warn', 'season_lead_window_open', "The {$s['label']} listing window opens $from and no product is planned for that season.",
                     "Plan a product for {$s['label']}, or ignore if you're skipping it this year.");
            }
        }

        // Brands, channels, accounts, aliases.
        $brands = registryBrands($pdo, true);
        if (count($brands) > 3) {
            $add('info', 'new_brand_created', 'There are ' . count($brands) . ' brands. Freedom Constraint #3: no new brands through Year 2.',
                 'Make sure the new brand is intended, or deactivate it.');
        }
        $accounts = registryAccounts($pdo);
        $idx = registryAliasIndex($pdo);
        foreach (registryChannels($pdo, true) as $c) {
            $dormant = $c['lifecycle'] === 'dormant';
            if (!$dormant && $c['frontDoorStatus'] === 'open_decision') {
                $add('warn', 'channel_no_front_door', "{$c['name']} has no front door decided.", 'Set its front door on Registry > Brands & Channels.');
            }
            $social = array_filter(registryChannelAccounts($c, $accounts), fn($a) => $a['kind'] === 'social' && $a['status'] === 'active');
            if (!$dormant && !$social) {
                $add('warn', 'channel_no_accounts', "{$c['name']} has no active social account (its own or its brand's).", 'Add one on Registry > Platforms & Accounts.');
            }
            $al = $idx['channel'][(int)$c['channelID']] ?? [];
            if (isset($al['mailerlite_group_name']) !== isset($al['mailerlite_group_id'])) {
                $add('warn', 'alias_gap', "{$c['name']} has a MailerLite group name without an ID, or an ID without a name.", 'Fill in both aliases.');
            }
        }
        foreach ($brands as $b) {
            $al = $idx['brand'][(int)$b['brandID']] ?? [];
            if (isset($al['mailerlite_group_name']) !== isset($al['mailerlite_group_id'])) {
                $add('warn', 'alias_gap', "{$b['name']} has a MailerLite group name without an ID, or an ID without a name.", 'Fill in both aliases.');
            }
            if (empty($al['blog_page_key'])) {
                $add('info', 'brand_no_blog_page_key', "{$b['name']} has no blog homepage page key.", 'Add a blog_page_key alias when the brand gets a homepage on the blog.');
            }
        }
        foreach ($accounts as $a) {
            if ($a['status'] === 'planned' || $a['status'] === 'pending_rename') {
                $label = $a['handle'] ?: ($a['url'] ?: 'TBD');
                $add('warn', 'account_pending', "{$a['platformName']} account $label is " . str_replace('_', ' ', $a['status']) . '.',
                     'Update it on Registry > Platforms & Accounts once it exists.');
            }
        }

        // Product types.
        $typed = [];
        if (schemaHasTable($pdo, 'TodoTypes')) {
            foreach ($pdo->query('SELECT DISTINCT typeID FROM TodoTypes') as $r) $typed[(int)$r['typeID']] = true;
        }
        foreach (registryProductTypes($pdo) as $t) {
            if ($t['isGroup']) continue;
            if (empty($typed[$t['typeID']])) {
                $add('info', 'type_no_templates', "{$t['typeName']} has no to-do templates of its own.", 'Add templates under Diagnostics > To-Do Templates if it needs any.');
            }
            if (array_key_exists('dodProfile', $t) && $t['dodProfile'] === null && dodDeriveProfile($t['typeName']) === 'standard'
                && !in_array($t['typeName'], ['Printable Mystery', 'Interactive Mystery', 'Combo Mystery', 'Other'], true)) {
                $add('info', 'type_no_profile', "{$t['typeName']} is graded by the standard Definition of Done because no profile is set.",
                     'Pick its profile on Registry > Product Types.');
            }
        }

        // Products.
        $hasCh = schemaHasColumn($pdo, 'Projects', 'channelID');
        $rows = $pdo->query('SELECT p.projectID FROM Projects p WHERE p.status IS NULL OR p.status NOT IN (\'Done\',\'Icebox\')')->fetchAll(PDO::FETCH_COLUMN);
        $anchors = [];
        $priceChanges = [];
        foreach ($rows as $id) {
            $row = registryProductRow($pdo, (int)$id);
            if (!$row) continue;
            $name = $row['projectName'];
            if ($hasCh && empty($row['channelID'])) {
                $add('warn', 'product_no_channel', "$name has no channel.", 'Set its channel on the project form (or run the channel backfill).');
            }
            $ready = productReadiness($pdo, $row);
            if ($ready['anchorDate'] && $ready['anchorDate'] >= $today && $ready['anchorDate'] <= seasonAddDays($today, 45) && !$ready['ok']) {
                $add('warn', 'product_not_ready', "$name launches {$ready['anchorDate']} and is missing: " . implode(', ', $ready['labels']) . '.',
                     'Fill those in on the project form before marketing is generated.');
            }
            foreach ($ready['phases'] as $ph) {
                if ($ph['phaseKey'] === 'price_change' && $ph['startDate'] >= $today && $ph['startDate'] <= seasonAddDays($today, 14)) {
                    $priceChanges[] = ['name' => $name, 'date' => $ph['startDate'], 'price' => $ph['price']];
                }
            }
            if ($ready['anchorDate'] && $ready['anchorDate'] >= seasonAddDays($today, -7) && $ready['effectiveSpine'] !== 'evergreen') {
                $anchors[] = [$name, $ready['anchorDate']];
            }
            if (isEscapeRoomType(canonicalProductType($row['productType'] ?? null))
                && !in_array((string)$row['slug'], ESCAPE_ROOM_GAME_IDS, true)) {
                $add('info', 'room_slug_not_game_id', "$name's slug ({$row['slug']}) is not an Escape-Room game id, so Metrics can't match its Stripe sales by slug.",
                     'Set the slug to its game id (' . implode(', ', ESCAPE_ROOM_GAME_IDS) . ') or add it to Metrics\' game_rooms map.');
            }
        }
        // A price change (the end of an early-release price) within 14 days
        // needs an open Priorities task, because missing it costs real money.
        // A task counts when its category is the product's name and its title
        // mentions the price. Best-effort: Priorities is a second database.
        if ($priceChanges) {
            $open = null;
            try {
                if (linkedDbConfigured('priorities')) {
                    $q = linkedDb('priorities')->prepare(
                        "SELECT c.category, p.item FROM Priorities p JOIN Categories c ON c.categoryID = p.categoryID
                          WHERE p.isCompleted = 0 AND p.item LIKE '%price%'");
                    $q->execute();
                    $open = [];
                    foreach ($q->fetchAll() as $t) $open[mb_strtolower($t['category'])] = true;
                }
            } catch (Throwable $e) {
                $open = null;
            }
            foreach ($priceChanges as $pc) {
                if ($open === null) {
                    $add('info', 'phase_price_change_unchecked', "{$pc['name']} changes price on {$pc['date']}; Priorities could not be checked for its task.",
                         'Make sure a High-priority task "Change checkout to $' . number_format((float)$pc['price'], 2) . '" exists for that day.');
                } elseif (empty($open[mb_strtolower($pc['name'])])) {
                    $add('warn', 'phase_price_change_missing', "{$pc['name']} changes price on {$pc['date']} and has no open price task in Priorities.",
                         'Add a High-priority task "Change checkout to $' . number_format((float)$pc['price'], 2) . '" on that day and one the day before.');
                }
            }
        }

        usort($anchors, fn($a, $b) => strcmp($a[1], $b[1]));
        // Neighbours in date order are enough: three launches in one week
        // show as two rows, not three.
        // A pair overlaps when both fall in one ISO week, or the second's
        // T-7...T window starts on or before the first's T.
        for ($i = 0; $i + 1 < count($anchors); $i++) {
            [$n1, $d1] = $anchors[$i];
            [$n2, $d2] = $anchors[$i + 1];
            $sameWeek = (new DateTimeImmutable($d1))->format('oW') === (new DateTimeImmutable($d2))->format('oW');
            if ($sameWeek || seasonAddDays($d2, -7) <= $d1) {
                $add('warn', 'launch_window_overlap', "$n1 ($d1) and $n2 ($d2) launch within a week of each other.",
                     'Move one launch so only one is active at a time (rule of one).');
            }
        }

        // Events and giveaways (lib/events-giveaways.php).
        registryGiveawayHealth($pdo, $today, $add, $anchors);
    } catch (Throwable $e) {
        error_log('Project Tracker registryHealth: ' . $e->getMessage());
        $add('warn', 'health_error', 'Part of the health check could not run.', 'See the server error log.');
    }
    return $out;
}

// The health list, cached for 10 minutes in the temp dir so the grid and board
// banners don't recompute it on every page load (it walks every project).
// $fresh = true recomputes (the Health tab's Refresh, the MCP tool).
function registryHealthCached(PDO $pdo, bool $fresh = false): array {
    $file = sys_get_temp_dir() . '/pt-registry-health-' . sha1(__DIR__) . '.json';
    if (!$fresh && is_file($file) && time() - filemtime($file) < 600) {
        $d = json_decode((string)@file_get_contents($file), true);
        if (is_array($d)) return $d;
    }
    $rows = registryHealth($pdo);
    @file_put_contents($file, json_encode($rows), LOCK_EX);
    return $rows;
}

// Events and giveaways: their writer and health rows (registryGiveawayHealth() above).
require_once __DIR__ . '/events-giveaways.php';

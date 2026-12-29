<?php
/**
 * The yearly release plan: Registry > Planning (sql/074, api/registry.php,
 * js/registry.js). The rules are the owner's (Dec 10, 2026) and the same as
 * Release_Strategy.md §3 and the year's Guides/<year> Release Guide.md:
 *
 *   - Puzzles (every kind) launch on a THURSDAY, the latest one at least 7 days
 *     before the season's peak. Patreon early access is a week earlier.
 *   - Mysteries (every kind) launch on a TUESDAY, the latest one at least 14
 *     days before the peak. Patreon early access, when a mystery has it, is a
 *     week earlier.
 *   - Every holiday in RELEASE_PLAN_LINEUP also gets an ESCAPE ROOM (planned as an
 *     online one, Saturday; a printable one, Wednesday, fills the same place)
 *     and a PRINTABLE SCAVENGER HUNT (Wednesday; an online one is not part of the
 *     plan and doesn't fill the place), each at least 14 days before the peak
 *     (2027_Plan.md, "a full lineup for every holiday", Dec 27, 2026). They are
 *     placed LAST, in the weeks the puzzles and mysteries leave free, so adding
 *     them never moves a puzzle or a mystery.
 *   - Puzzle books launch on a FRIDAY (added by hand).
 *   - One public launch per Monday-Sunday week as far as possible: a clash moves
 *     the launch for the EARLIER holiday a week earlier. Patreon dates don't count.
 *     A launch never leaves its year (or, for the lineup, its season's listing
 *     window) to find a free week: it shares the emptiest one instead, because
 *     every holiday must get its release.
 *   - Patreon gets one elimination puzzle a month; a second holiday puzzle in
 *     that month is Etsy-only. Months left with none get an Anytime puzzle:
 *     Patreon on the 2nd Thursday, the store on the 3rd.
 *
 * releasePlanCompute() is pure (calendar in, rows out) so it can be checked
 * against the guide without a database. Every other function takes the PDO.
 * The rows are SAVED when the plan is built and then edited by hand; a later
 * change to a holiday date does not move them (Recheck lists what would).
 */

require_once __DIR__ . '/../config/dod.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/seasons.php';

// kind => label, ISO weekday (1 = Mon), days it must land before the peak,
// the type a new row starts with, and whether it can have Patreon early access.
const RELEASE_PLAN_KINDS = [
    'puzzle'      => ['label' => 'Puzzle',       'weekday' => 4, 'lead' => 7,  'type' => 'Elimination Puzzle', 'patreon' => true],
    'mystery'     => ['label' => 'Mystery',      'weekday' => 2, 'lead' => 14, 'type' => 'Printable Mystery',  'patreon' => true],
    'escape_room' => ['label' => 'Online Escape Room', 'weekday' => 6, 'lead' => 14, 'type' => 'Online Escape Room', 'patreon' => false],
    'printable_escape' => ['label' => 'Printable Escape Room', 'weekday' => 3, 'lead' => 14, 'type' => 'Printable Escape Room', 'patreon' => false],
    'scavenger_hunt' => ['label' => 'Printable Scavenger Hunt', 'weekday' => 3, 'lead' => 14, 'type' => 'Printable Scavenger Hunt', 'patreon' => false],
    'puzzle_book' => ['label' => 'Puzzle Book',  'weekday' => 5, 'lead' => 0,  'type' => 'Puzzle Book',             'patreon' => false],
    'other'       => ['label' => 'Other',        'weekday' => null, 'lead' => 0, 'type' => null,              'patreon' => false],
];
const RELEASE_PLAN_DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

// Seasons that get no puzzle or mystery of their own (Anytime has no peak;
// Black Friday is a sale, not a theme: owner's answer, Dec 10, 2026).
const RELEASE_PLAN_SKIP_SEASONS = ['anytime', 'black-friday'];

// Seasons that give up the month's Patreon slot when another season's puzzle
// wants it (January goes to Valentine's, not Galentine's). Otherwise the
// earlier launch keeps it.
const RELEASE_PLAN_PATREON_YIELDS = ['galentines'];

// The holidays that must each have a full lineup (2027_Plan.md, Dec 27, 2026),
// and the season keys that count for each. The FIRST key is the one the escape
// room and scavenger hunt are planned for: Valentine's and Galentine's share one.
const RELEASE_PLAN_LINEUP = [
    ['label' => "Valentine's / Galentine's", 'seasons' => ['valentines', 'galentines']],
    ['label' => 'Easter',         'seasons' => ['easter']],
    ['label' => "Mother's Day",   'seasons' => ['mothers-day']],
    ['label' => "Father's Day",   'seasons' => ['fathers-day']],
    ['label' => 'July 4',         'seasons' => ['summer']],
    ['label' => 'Back to School', 'seasons' => ['back-to-school']],
    ['label' => 'Halloween',      'seasons' => ['halloween']],
    ['label' => 'Thanksgiving',   'seasons' => ['thanksgiving']],
    ['label' => 'Christmas',      'seasons' => ['christmas']],
];
// The lineup's four products, and the two only the lineup's holidays get (every
// season gets the other two).
const RELEASE_PLAN_LINEUP_KINDS = ['puzzle', 'mystery', 'escape_room', 'scavenger_hunt'];
const RELEASE_PLAN_LINEUP_ONLY  = ['escape_room', 'scavenger_hunt'];

// The lineup place a kind fills: an online or a printable escape room, either one.
function releasePlanSlot(string $kind): string {
    return $kind === 'printable_escape' ? 'escape_room' : $kind;
}

function releasePlanReady(PDO $pdo): bool {
    return schemaHasTable($pdo, 'ReleasePlan');
}

// ── Date helpers (Y-m-d strings) ─────────────────────────────────────────────

function rpAdd(string $d, int $days): string {
    return (new DateTimeImmutable($d))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}
function rpDow(string $d): int {
    return (int)(new DateTimeImmutable($d))->format('N');
}
// The Monday that starts the date's week: the key "one launch a week" counts by.
function rpWeek(string $d): string {
    return rpAdd($d, 1 - rpDow($d));
}
// The latest $weekday on or before $d.
function rpOnOrBefore(string $d, int $weekday): string {
    return rpAdd($d, -((rpDow($d) - $weekday + 7) % 7));
}
// The $n-th $weekday of a month.
function rpNth(int $y, int $m, int $weekday, int $n): string {
    $first = sprintf('%04d-%02d-01', $y, $m);
    return rpAdd($first, (($weekday - rpDow($first) + 7) % 7) + 7 * ($n - 1));
}

// The date a launch lands on: $ideal, or the same weekday in the latest week
// before it with no launch. When no week back to $floor is free, the emptiest
// one is shared (the latest of them, and if avoidable not with a kind that has
// the same release day: printable escape rooms and scavenger hunts share Wednesday).
// $weeks = [week Monday => [kind, ...]], and the launch is added to it.
function rpPlace(string $ideal, string $kind, array &$weeks, string $floor): string {
    $best = $ideal;
    $bestCost = null;
    $day = RELEASE_PLAN_KINDS[$kind]['weekday'] ?? null;
    for ($d = $ideal; $bestCost === null || $d >= $floor; $d = rpAdd($d, -7)) {
        $there = $weeks[rpWeek($d)] ?? [];
        $sameDay = array_filter($there, fn($t) => $t === $kind || (RELEASE_PLAN_KINDS[$t]['weekday'] ?? 0) === $day);
        $cost = count($there) + ($sameDay ? 100 : 0);
        if ($bestCost === null || $cost < $bestCost) { $best = $d; $bestCost = $cost; }
        if ($cost === 0) break;
    }
    $weeks[rpWeek($best)][] = $kind;
    return $best;
}

// The plan kind a product type belongs to.
function releasePlanKindFor(?string $type, ?string $parentName = null): string {
    if (isPuzzleBookType($type)) return 'puzzle_book';
    if (strcasecmp(trim((string)$type), RELEASE_PLAN_KINDS['printable_escape']['type']) === 0) return 'printable_escape';
    if (isEscapeRoomType($type) || strcasecmp((string)$parentName, 'Escape Room') === 0) return 'escape_room';
    // The printable one only (or the old name for it); an Online Scavenger Hunt is 'other'.
    if (strcasecmp(canonicalProductType($type), RELEASE_PLAN_KINDS['scavenger_hunt']['type']) === 0) return 'scavenger_hunt';
    if (isPuzzleType($type) || strcasecmp((string)$parentName, 'Puzzle') === 0) return 'puzzle';
    if (isMysteryType($type) || strcasecmp((string)$parentName, 'Mystery') === 0) return 'mystery';
    return 'other';
}

// ── The rules ────────────────────────────────────────────────────────────────

// Rows for one year from seasonCalendar() output. $taken = [week Monday => label]
// of launches already on the books (existing projects); the rows work around
// them. $skip = ['kind|seasonKey' => true] for releases already settled (a
// linked or skipped row) that must not be placed again, and $patreonTaken =
// ['Y-m' => true] for months whose Patreon puzzle is already settled.
// $lineupTaken = weeks (as $taken) held by lineup releases already settled: only
// the other lineup releases work around those, never a puzzle or a mystery.
// $printable = [seasonKey => true] for holidays whose escape room is a printable one.
function releasePlanCompute(array $calendar, int $year, array $taken = [], array $skip = [], array $patreonTaken = [], array $lineupTaken = [], array $printable = []): array {
    $yearStart = "$year-01-01";
    $items = [];
    foreach ($calendar as $s) {
        if (in_array($s['key'], RELEASE_PLAN_SKIP_SEASONS, true) || empty($s['peak'])) continue;
        foreach (['puzzle', 'mystery'] as $kind) {
            if (isset($skip[$kind . '|' . $s['key']])) continue;
            $k = RELEASE_PLAN_KINDS[$kind];
            $ideal = rpOnOrBefore(rpAdd($s['peak'], -$k['lead']), $k['weekday']);
            $items[] = ['kind' => $kind, 'seasonKey' => $s['key'], 'label' => $s['label'],
                        'holidayDate' => $s['peak'], 'idealDate' => $ideal];
        }
    }
    // Latest first, so the later holiday keeps its week and the earlier one
    // moves back (on a tie of dates, the later holiday wins).
    usort($items, fn($a, $b) => [$b['idealDate'], $b['holidayDate']] <=> [$a['idealDate'], $a['holidayDate']]);
    $weeks = array_map(fn() => ['existing'], $taken);
    foreach ($items as &$it) $it['releaseDate'] = rpPlace($it['idealDate'], $it['kind'], $weeks, $yearStart);
    unset($it);

    // Patreon: one puzzle a month, in launch order; a yielding season gives way.
    $puzzles = array_values(array_filter($items, fn($i) => $i['kind'] === 'puzzle'));
    usort($puzzles, fn($a, $b) => $a['releaseDate'] <=> $b['releaseDate']);
    $slot = array_map(fn() => '', $patreonTaken);   // 'Y-m' => seasonKey ('' = settled elsewhere)
    foreach ($puzzles as $p) {
        $m = substr(rpAdd($p['releaseDate'], -7), 0, 7);
        if (!isset($slot[$m])) { $slot[$m] = $p['seasonKey']; continue; }
        if (in_array($slot[$m], RELEASE_PLAN_PATREON_YIELDS, true) && !in_array($p['seasonKey'], RELEASE_PLAN_PATREON_YIELDS, true)) {
            $slot[$m] = $p['seasonKey'];
        }
    }
    foreach ($items as &$it) {
        $it['patreonEarly'] = $it['kind'] === 'puzzle'
            && ($slot[substr(rpAdd($it['releaseDate'], -7), 0, 7)] ?? null) === $it['seasonKey'];
    }
    unset($it);

    // Anytime puzzles for the year's months that have no Patreon puzzle.
    for ($m = 1; $m <= 12; $m++) {
        $key = sprintf('%04d-%02d', $year, $m);
        if (isset($slot[$key])) continue;
        $ideal = rpNth($year, $m, 4, 3);
        $d = rpPlace($ideal, 'puzzle', $weeks, $yearStart);
        $items[] = ['kind' => 'puzzle', 'seasonKey' => 'anytime', 'label' => 'Anytime',
                    'holidayDate' => null, 'idealDate' => $ideal, 'releaseDate' => $d, 'patreonEarly' => true];
    }

    // The rest of each holiday's lineup, latest first, in the weeks still free
    // inside the season's listing window.
    $byKey = array_column($calendar, null, 'key');
    $extra = [];
    foreach (RELEASE_PLAN_LINEUP as $h) {
        $s = $byKey[$h['seasons'][0]] ?? null;
        if (!$s || empty($s['peak'])) continue;
        foreach (RELEASE_PLAN_LINEUP_ONLY as $kind) {
            if (isset($skip[$kind . '|' . $s['key']])) continue;
            $order = rpOnOrBefore(rpAdd($s['peak'], -RELEASE_PLAN_KINDS[$kind]['lead']), RELEASE_PLAN_KINDS[$kind]['weekday']);
            if ($kind === 'escape_room' && isset($printable[$s['key']])) $kind = 'printable_escape';
            $k = RELEASE_PLAN_KINDS[$kind];
            $extra[] = ['kind' => $kind, 'seasonKey' => $s['key'], 'label' => $s['label'], 'holidayDate' => $s['peak'],
                        'idealDate' => rpOnOrBefore(rpAdd($s['peak'], -$k['lead']), $k['weekday']), 'patreonEarly' => false,
                        'order' => $order, 'floor' => max($yearStart, $s['leadWindow']['from'] ?? $yearStart)];
        }
    }
    // A printable escape room is placed in the turn an online one would have, so
    // switching a room's type keeps its week and never moves anything else.
    usort($extra, fn($a, $b) => [$b['order'], $b['holidayDate']] <=> [$a['order'], $a['holidayDate']]);
    foreach (array_keys($lineupTaken) as $w) $weeks[$w][] = 'existing';
    foreach ($extra as $it) {
        $it['releaseDate'] = rpPlace($it['idealDate'], $it['kind'], $weeks, $it['floor']);
        unset($it['floor'], $it['order']);
        $items[] = $it;
    }

    // Only what launches in (or has its Patreon drop in) the year.
    $items = array_values(array_filter($items, function ($i) use ($year) {
        $first = $i['patreonEarly'] ? rpAdd($i['releaseDate'], -7) : $i['releaseDate'];
        return (int)substr($first, 0, 4) === $year || (int)substr($i['releaseDate'], 0, 4) === $year;
    }));
    usort($items, fn($a, $b) => [$a['releaseDate'], $a['kind']] <=> [$b['releaseDate'], $b['kind']]);
    foreach ($items as &$it) {
        $it['productType'] = RELEASE_PLAN_KINDS[$it['kind']]['type'];
        $it['patreonEarly'] = (bool)$it['patreonEarly'];
    }
    return $items;
}

// ── Reading ──────────────────────────────────────────────────────────────────

// Each project's public launch date: the Etsy column, else its first dated
// launch store, else an escape room's Early Release. [projectID => date|null]
function releasePlanProjectLaunches(PDO $pdo, ?array $ids = null): array {
    $in = $ids === null ? null : ($ids ? implode(',', array_map('intval', $ids)) : '0');
    $where = $in === null ? '' : "WHERE p.projectID IN ($in)";
    $early = schemaHasColumn($pdo, 'Details', 'earlyReleaseDate') ? 'd.earlyReleaseDate' : 'NULL';
    $out = [];
    foreach ($pdo->query("SELECT p.projectID, p.releaseDate, $early AS earlyReleaseDate
                            FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID $where") as $r) {
        $out[(int)$r['projectID']] = $r['releaseDate'] ?: ($r['earlyReleaseDate'] ?: null);
    }
    if (schemaHasTable($pdo, 'ProductPlatforms')) {
        $only = $in === null ? '' : "AND pp.projectID IN ($in)";
        foreach ($pdo->query("SELECT pp.projectID, MIN(pp.plannedDate) AS d FROM ProductPlatforms pp
                               WHERE pp.role = 'launch' AND pp.plannedDate IS NOT NULL AND pp.status <> 'retired' $only
                               GROUP BY pp.projectID") as $r) {
            $id = (int)$r['projectID'];
            if (array_key_exists($id, $out) && $out[$id] === null) $out[$id] = $r['d'];
        }
    }
    return $out;
}

// Launches already on the books that no plan row is linked to, in and around
// the year: [['date', 'label', 'projectID']]. Iced projects don't launch.
function releasePlanExisting(PDO $pdo, int $year): array {
    $linked = releasePlanReady($pdo)
        ? array_map('intval', $pdo->query('SELECT projectID FROM ReleasePlan WHERE projectID IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN))
        : [];
    $names = [];
    foreach ($pdo->query("SELECT projectID, projectName FROM Projects WHERE status IS NULL OR status <> 'Icebox'") as $r) {
        $names[(int)$r['projectID']] = $r['projectName'];
    }
    $from = ($year - 1) . '-12-01';
    $to   = ($year + 1) . '-01-31';
    $out = [];
    foreach (releasePlanProjectLaunches($pdo) as $id => $d) {
        if ($d === null || !isset($names[$id]) || in_array($id, $linked, true) || $d < $from || $d > $to) continue;
        $out[] = ['date' => $d, 'label' => $names[$id], 'projectID' => $id];
    }
    usort($out, fn($a, $b) => $a['date'] <=> $b['date']);
    return $out;
}

function releasePlanTakenWeeks(array $existing): array {
    $w = [];
    foreach ($existing as $e) $w[rpWeek($e['date'])] = $e['label'];
    return $w;
}

// The saved rows of a year, each with its linked project (name, status and
// CURRENT dates, which are what the tab shows once it exists), the date the
// row stands for (`date`), its Patreon date, and the warnings.
function releasePlanRows(PDO $pdo, int $year): array {
    $s = $pdo->prepare('SELECT r.*, p.projectName, p.slug, p.status AS projectStatus,
                               p.releaseDate AS projectRelease, p.patreonReleaseDate AS projectPatreon, d.productType AS projectType
                          FROM ReleasePlan r
                          LEFT JOIN Projects p ON p.projectID = r.projectID
                          LEFT JOIN Details d ON d.projectID = r.projectID
                         WHERE r.planYear = ?
                         ORDER BY r.releaseDate, r.kind, r.planID');
    $s->execute([$year]);
    $rows = $s->fetchAll();
    $ids = array_values(array_filter(array_map(fn($r) => $r['projectID'] !== null ? (int)$r['projectID'] : null, $rows)));
    $launch = $ids ? releasePlanProjectLaunches($pdo, $ids) : [];

    foreach ($rows as &$r) {
        $r['planID'] = (int)$r['planID'];
        $r['planYear'] = (int)$r['planYear'];
        $r['patreonEarly'] = (bool)$r['patreonEarly'];
        $r['projectID'] = $r['projectID'] !== null ? (int)$r['projectID'] : null;
        $r['linked'] = $r['projectID'] !== null && $r['projectName'] !== null;
        if ($r['linked']) {
            $r['date'] = $launch[$r['projectID']] ?? null;
            $r['patreonDate'] = $r['projectPatreon'] ?: null;
        } else {
            $r['date'] = $r['releaseDate'];
            $r['patreonDate'] = $r['patreonEarly'] ? rpAdd($r['releaseDate'], -7) : null;
        }
        $r['firstDate'] = $r['patreonDate'] && (!$r['date'] || $r['patreonDate'] < $r['date']) ? $r['patreonDate'] : $r['date'];
        $r['warnings'] = [];
    }
    unset($r);
    releasePlanWarn($rows, releasePlanExisting($pdo, $year));
    usort($rows, fn($a, $b) => [$a['firstDate'] ?? '9999', $a['planID']] <=> [$b['firstDate'] ?? '9999', $b['planID']]);
    return $rows;
}

// Fill each row's `warnings`: wrong weekday, a week it shares, too close to
// the holiday, a second Patreon puzzle in a month, a linked project that left
// the plan's date.
function releasePlanWarn(array &$rows, array $existing): void {
    $weeks = [];
    foreach ($rows as $i => $r) {
        if ($r['status'] === 'skipped' || !$r['date']) continue;
        $weeks[rpWeek($r['date'])][] = ['row' => $i, 'label' => releasePlanRowName($r)];
    }
    foreach ($existing as $e) $weeks[rpWeek($e['date'])][] = ['row' => null, 'label' => $e['label']];
    $patreonMonths = [];
    foreach ($rows as $i => $r) {
        if ($r['status'] !== 'skipped' && $r['kind'] === 'puzzle' && $r['patreonDate']) $patreonMonths[substr($r['patreonDate'], 0, 7)][] = $i;
    }

    foreach ($rows as $i => &$r) {
        if ($r['status'] === 'skipped') continue;
        // An escape room row can be linked to a printable one, which has its own day.
        $kind = $r['linked'] && $r['kind'] === 'escape_room' ? releasePlanKindFor($r['projectType']) : $r['kind'];
        $k = RELEASE_PLAN_KINDS[$kind] ?? RELEASE_PLAN_KINDS['other'];
        if (!$r['date']) { $r['warnings'][] = 'The project has no launch date yet.'; continue; }
        if ($k['weekday'] && rpDow($r['date']) !== $k['weekday']) {
            $r['warnings'][] = "{$k['label']}s launch on a " . RELEASE_PLAN_DAYS[$k['weekday']] . '; this is a ' . RELEASE_PLAN_DAYS[rpDow($r['date'])] . '.';
        }
        $others = array_values(array_filter($weeks[rpWeek($r['date'])] ?? [], fn($w) => $w['row'] !== $i));
        if ($others) $r['warnings'][] = 'Shares its week with ' . implode(', ', array_column($others, 'label')) . '.';
        if ($r['holidayDate'] && $k['lead'] > 0) {
            $gap = (int)(new DateTimeImmutable($r['date']))->diff(new DateTimeImmutable($r['holidayDate']))->format('%r%a');
            if ($gap < $k['lead']) $r['warnings'][] = "Only $gap days before {$r['label']} (at least {$k['lead']}).";
        }
        if ($r['kind'] === 'puzzle' && $r['patreonDate']) {
            $same = $patreonMonths[substr($r['patreonDate'], 0, 7)] ?? [];
            if (count($same) > 1 && $same[0] !== $i) {
                $r['warnings'][] = 'A second Patreon puzzle in ' . (new DateTimeImmutable($r['patreonDate']))->format('F') . ' (Patreon gets one a month).';
            }
        }
        if ($r['linked'] && $r['date'] !== $r['releaseDate']) {
            $r['warnings'][] = 'The project launches ' . (new DateTimeImmutable($r['date']))->format('D M j') . '; the plan had ' . (new DateTimeImmutable($r['releaseDate']))->format('D M j') . '.';
        }
    }
    unset($r);
}

// The year's lineup: for each holiday, each of the four products, what covers
// it. A cell counts the year's rows (not skipped) and the products already in
// the tracker for that season, whatever year they launched; an iced project
// covers nothing. state: 'have' (a finished product), 'tracker' (a project not
// done yet), 'planned' (a row with no project), 'missing'.
function releasePlanLineup(PDO $pdo, array $rows): array {
    $parents = [];
    if (schemaHasColumn($pdo, 'ProductTypes', 'parentID')) {
        foreach ($pdo->query('SELECT t.typeName, p.typeName AS parentName FROM ProductTypes t JOIN ProductTypes p ON p.typeID = t.parentID') as $t) {
            $parents[$t['typeName']] = $t['parentName'];
        }
    }
    $cells = [];     // seasonKey|kind => [items]
    $skipped = [];
    $inPlan = [];
    foreach ($rows as $r) {
        if ($r['linked']) $inPlan[$r['projectID']] = true;
        $type = $r['linked'] ? $r['projectType'] : null;
        $kind = $type ? releasePlanKindFor($type, $parents[$type] ?? null) : $r['kind'];
        $key = $r['seasonKey'] . '|' . releasePlanSlot($kind);
        if ($r['status'] === 'skipped') { $skipped[$key] = true; continue; }
        if ($r['linked'] && $r['projectStatus'] === ICEBOX_STATUS) continue;
        $cells[$key][] = ['name' => $r['projectName'] ?? $r['workingName'], 'date' => $r['date'], 'projectID' => $r['linked'] ? $r['projectID'] : null,
                          'state' => !$r['linked'] ? 'planned' : ($r['projectStatus'] === 'Done' ? 'have' : 'tracker')];
    }
    if (schemaHasColumn($pdo, 'Details', 'season')) {
        $q = $pdo->prepare("SELECT p.projectID, p.projectName, p.status, d.productType, d.season
                              FROM Projects p JOIN Details d ON d.projectID = p.projectID
                             WHERE d.season IS NOT NULL AND (p.status IS NULL OR p.status <> ?) ORDER BY p.projectName");
        $q->execute([ICEBOX_STATUS]);
        foreach ($q->fetchAll() as $p) {
            if (isset($inPlan[(int)$p['projectID']])) continue;
            $kind = releasePlanKindFor($p['productType'], $parents[$p['productType']] ?? null);
            $cells[$p['season'] . '|' . releasePlanSlot($kind)][] = ['name' => $p['projectName'], 'date' => null, 'projectID' => (int)$p['projectID'],
                                                   'state' => $p['status'] === 'Done' ? 'have' : 'tracker'];
        }
    }
    $rank = ['have' => 0, 'tracker' => 1, 'planned' => 2];
    $out = [];
    foreach (RELEASE_PLAN_LINEUP as $h) {
        $row = ['label' => $h['label'], 'cells' => []];
        foreach (RELEASE_PLAN_LINEUP_KINDS as $kind) {
            $items = [];
            $wasSkipped = false;
            foreach ($h['seasons'] as $s) {
                $items = array_merge($items, $cells["$s|$kind"] ?? []);
                $wasSkipped = $wasSkipped || isset($skipped["$s|$kind"]);
            }
            usort($items, fn($a, $b) => $rank[$a['state']] <=> $rank[$b['state']]);
            $row['cells'][$kind] = ['state' => $items[0]['state'] ?? 'missing', 'skipped' => $wasSkipped, 'items' => $items];
        }
        $out[] = $row;
    }
    return $out;
}

function releasePlanRowName(array $r): string {
    $what = RELEASE_PLAN_KINDS[$r['kind']]['label'] ?? 'Release';
    $name = $r['projectName'] ?? $r['workingName'] ?? null;
    return $name ? "$name ($what)" : "{$r['label']} $what";
}

// Projects no plan row links to, for "Link existing" (iced ones included: a
// parked project can still be planned).
function releasePlanLinkable(PDO $pdo): array {
    $season = schemaHasColumn($pdo, 'Details', 'season') ? 'd.season' : 'NULL';
    $join = releasePlanReady($pdo) ? 'LEFT JOIN ReleasePlan r ON r.projectID = p.projectID' : '';
    $cond = releasePlanReady($pdo) ? 'WHERE r.planID IS NULL' : '';
    return $pdo->query("SELECT p.projectID, p.projectName, p.status, p.releaseDate, d.productType, $season AS season
                          FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID $join $cond
                         ORDER BY p.projectName")->fetchAll();
}

// ── Writing ──────────────────────────────────────────────────────────────────

function releasePlanRow(PDO $pdo, int $planID): ?array {
    $s = $pdo->prepare('SELECT * FROM ReleasePlan WHERE planID = ?');
    $s->execute([$planID]);
    return $s->fetch() ?: null;
}

// Build a year's plan from the seasons. Refused when the year already has rows
// (Recheck compares instead), so a second press never doubles the plan.
function releasePlanBuild(PDO $pdo, int $year): array {
    $n = $pdo->prepare('SELECT COUNT(*) FROM ReleasePlan WHERE planYear = ?');
    $n->execute([$year]);
    if ((int)$n->fetchColumn() > 0) throw new RuntimeException("The $year plan is already built. Use Recheck dates to compare it with the seasons.");
    $missing = array_values(array_filter(seasonCalendar($pdo, $year), fn($s) => !in_array($s['key'], RELEASE_PLAN_SKIP_SEASONS, true) && empty($s['peak'])));
    $rows = releasePlanCompute(seasonCalendar($pdo, $year), $year, releasePlanTakenWeeks(releasePlanExisting($pdo, $year)));
    $ins = $pdo->prepare('INSERT INTO ReleasePlan (planYear, kind, source, seasonKey, label, holidayDate, productType, idealDate, releaseDate, patreonEarly)
                          VALUES (?, ?, \'rule\', ?, ?, ?, ?, ?, ?, ?)');
    $pdo->beginTransaction();
    try {
        foreach ($rows as $r) {
            $ins->execute([$year, $r['kind'], $r['seasonKey'], $r['label'], $r['holidayDate'], $r['productType'], $r['idealDate'], $r['releaseDate'], $r['patreonEarly'] ? 1 : 0]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['created' => count($rows), 'missingSeasons' => array_column($missing, 'label')];
}

// What the rules would give now, against the saved rows built from them that
// are not linked yet (a linked row's dates are its project's). [{planID, label,
// kind, saved, now, patreonSaved, patreonNow}] plus seasons with no row.
function releasePlanRecheck(PDO $pdo, int $year): array {
    $s = $pdo->prepare("SELECT * FROM ReleasePlan WHERE planYear = ? AND source = 'rule'");
    $s->execute([$year]);
    $saved = [];
    foreach ($s->fetchAll() as $r) $saved[releasePlanSlot($r['kind']) . '|' . $r['seasonKey'] . ($r['seasonKey'] === 'anytime' ? '|' . substr($r['idealDate'] ?? $r['releaseDate'], 0, 7) : '')] = $r;
    // Linked and hand-added rows hold their weeks (and Patreon months), as
    // existing projects do; linked and skipped rows are not placed again.
    $taken = releasePlanTakenWeeks(releasePlanExisting($pdo, $year));
    $skip = [];
    $patreonTaken = [];
    $lineupTaken = [];
    $printable = [];
    foreach (releasePlanRows($pdo, $year) as $r) {
        $slot = releasePlanSlot($r['kind']);
        $settled = $r['linked'] || $r['status'] === 'skipped';
        // A rule row switched to a printable escape room is placed as one.
        if ($r['source'] === 'rule' && !$settled && $r['kind'] === 'printable_escape') $printable[$r['seasonKey']] = true;
        if ($r['source'] === 'rule' && $settled && $r['seasonKey'] !== 'anytime') $skip[$slot . '|' . $r['seasonKey']] = true;
        if ($r['status'] === 'skipped' || !($r['linked'] || $r['source'] === 'added')) continue;
        $lineup = in_array($slot, RELEASE_PLAN_LINEUP_ONLY, true);
        // One added by hand for the holiday already fills its place in the lineup.
        if ($lineup && $r['source'] === 'added' && $r['seasonKey']) $skip[$slot . '|' . $r['seasonKey']] = true;
        if ($r['date']) {
            if ($lineup && $r['source'] === 'rule') $lineupTaken[rpWeek($r['date'])] = releasePlanRowName($r);
            else $taken[rpWeek($r['date'])] = releasePlanRowName($r);
        }
        if ($r['kind'] === 'puzzle' && $r['patreonDate']) $patreonTaken[substr($r['patreonDate'], 0, 7)] = true;
    }
    $changes = [];
    $new = [];
    foreach (releasePlanCompute(seasonCalendar($pdo, $year), $year, $taken, $skip, $patreonTaken, $lineupTaken, $printable) as $c) {
        $key = releasePlanSlot($c['kind']) . '|' . $c['seasonKey'] . ($c['seasonKey'] === 'anytime' ? '|' . substr($c['idealDate'], 0, 7) : '');
        $r = $saved[$key] ?? null;
        if (!$r) { $new[] = $c; continue; }
        if ($r['projectID'] !== null || $r['status'] === 'skipped') continue;
        if ($r['releaseDate'] !== $c['releaseDate'] || (bool)$r['patreonEarly'] !== $c['patreonEarly']) {
            $changes[] = ['planID' => (int)$r['planID'], 'label' => $r['label'], 'kind' => $r['kind'],
                          'saved' => $r['releaseDate'], 'now' => $c['releaseDate'],
                          'patreonSaved' => (bool)$r['patreonEarly'], 'patreonNow' => $c['patreonEarly'],
                          'holidayDate' => $c['holidayDate'], 'idealDate' => $c['idealDate']];
        }
    }
    return ['changes' => $changes, 'new' => $new];
}

// Apply a Recheck: the listed rows take the dates the rules give now, and the
// listed new rows are added.
function releasePlanApplyRecheck(PDO $pdo, int $year, array $planIDs, bool $addNew): array {
    $re = releasePlanRecheck($pdo, $year);
    $want = array_flip(array_map('intval', $planIDs));
    $up = $pdo->prepare('UPDATE ReleasePlan SET releaseDate = ?, patreonEarly = ?, holidayDate = ?, idealDate = ? WHERE planID = ? AND projectID IS NULL');
    $ins = $pdo->prepare('INSERT INTO ReleasePlan (planYear, kind, source, seasonKey, label, holidayDate, productType, idealDate, releaseDate, patreonEarly)
                          VALUES (?, ?, \'rule\', ?, ?, ?, ?, ?, ?, ?)');
    $n = 0;
    $pdo->beginTransaction();
    try {
        foreach ($re['changes'] as $c) {
            if (!isset($want[$c['planID']])) continue;
            $up->execute([$c['now'], $c['patreonNow'] ? 1 : 0, $c['holidayDate'], $c['idealDate'], $c['planID']]);
            $n++;
        }
        if ($addNew) {
            foreach ($re['new'] as $r) {
                $ins->execute([$year, $r['kind'], $r['seasonKey'], $r['label'], $r['holidayDate'], $r['productType'], $r['idealDate'], $r['releaseDate'], $r['patreonEarly'] ? 1 : 0]);
                $n++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['updated' => $n];
}

// The date a release added by hand lands on: the kind's weekday on or before
// the date asked for, moved a week earlier while its week is taken by another
// planned row or an existing project. ['date', 'movedFrom'|null, 'snapped']
function releasePlanPlace(PDO $pdo, int $year, string $kind, string $want, ?int $ignorePlanID = null): array {
    $wd = RELEASE_PLAN_KINDS[$kind]['weekday'] ?? null;
    $snapped = $wd ? rpOnOrBefore($want, $wd) : $want;
    $taken = releasePlanTakenWeeks(releasePlanExisting($pdo, $year));
    foreach (releasePlanRows($pdo, $year) as $r) {
        if ($r['status'] === 'skipped' || !$r['date'] || $r['planID'] === $ignorePlanID) continue;
        $taken[rpWeek($r['date'])] = releasePlanRowName($r);
    }
    $d = $snapped;
    for ($i = 0; $i < 52 && isset($taken[rpWeek($d)]); $i++) $d = rpAdd($d, -7);
    return ['date' => $d, 'movedFrom' => $d !== $snapped ? $snapped : null, 'snapped' => $snapped !== $want,
            'clashWith' => $d !== $snapped ? $taken[rpWeek($snapped)] : null];
}

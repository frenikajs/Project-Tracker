<?php
/**
 * Events and giveaways (docs/Registry_Spec.md §4.3, §4.3a, §10.4, §11, §11a).
 *
 * The ONE writer for both, used by the Registry page (api/registry.php), the
 * bundle import and the MCP write tools, so every surface validates, links and
 * plans them the same way:
 *
 *  - eventSave() / giveawaySave(): validate, insert or update, and (for a
 *    giveaway) keep its one-off share link. Return
 *    { ok, id, saved, warnings[], refused[], previous, undo?, plan? }.
 *    $mode 'strict' (page, MCP) refuses a broken rule; 'import' turns what it
 *    can into warnings (a skill's file is never rejected for a fixable slip).
 *    $dryRun returns what would happen and writes nothing.
 *  - eventMiniSpine() / giveawayMiniSpine(): the dated Priorities tasks,
 *    through lib/priorities-sync.php (brand, duration, re-run safe). They run
 *    on save once the record is complete and planGeneratedAt is empty, and set
 *    it. Priorities being down is a warning; the plan is retried on the next
 *    save or with the page's Create tasks button.
 *  - giveawaySetStatus() / eventSetStatus() / *CopyDrafted(): the status moves.
 *  - planOpenTasks() / planCloseOpenTasks(): what "Remove its open tasks?"
 *    lists and does when something is cancelled. Priorities never purges a
 *    row (completing IS its delete), so removing marks them complete with
 *    checkedBy 'Project Tracker (cancelled)'.
 *  - registryGiveawayHealth(): the event_ and giveaway_ health rows, called by
 *    registryHealth() in lib/registry.php.
 *
 * Never stored: entrant counts or lists, winner names or emails, MailerLite totals.
 */

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/priorities-sync.php';
require_once __DIR__ . '/links.php';
require_once __DIR__ . '/../config/events.php';
require_once __DIR__ . '/../config/giveaways.php';

// ── Small helpers ────────────────────────────────────────────────────────────

function egDate($v): ?string {
    $v = trim((string)($v ?? ''));
    if ($v === '') return null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) return $v;
    $ts = strtotime($v);
    return $ts === false ? null : date('Y-m-d', $ts);
}
function egTime($v): ?string {
    $v = trim((string)($v ?? ''));
    if ($v === '') return null;
    return preg_match('/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v) ? substr(str_pad($v, 5, '0', STR_PAD_LEFT), 0, 5) : null;
}
function egUrl($v): ?string {
    $v = trim((string)($v ?? ''));
    return $v !== '' && preg_match('#^https?://#i', $v) ? mb_substr($v, 0, 500) : null;
}
function egWeekday(string $date): int { return (int)(new DateTimeImmutable($date))->format('w'); }

/** Nearest duration Priorities accepts (ties go up). */
function egDurationBucket(int $minutes): int {
    $best = 30;
    $bestD = PHP_INT_MAX;
    foreach (PRIORITIES_DURATION_MINUTES as $b) {
        if ($b === 999) continue;
        $d = abs($b - $minutes);
        if ($d < $bestD || ($d === $bestD && $b > $best)) { $best = $b; $bestD = $d; }
    }
    return $best;
}

/** A date moved off a rest day: earlier when $before (prep), later otherwise. */
/**
 * Priorities' capacity model (minutes per weekday + dated overrides), read from
 * its api/capacity.php (Registry_Spec.md ⚠21) so a plan never lands on a day it
 * rates at 0 minutes. PRIORITIES_CAPACITY_API + PRIORITIES_API_KEY in
 * config/integrations.php (the key is an X-Api-Key client in Priorities'
 * config/api_clients.php). Cached an hour in the temp dir; null when unset or
 * unreachable, and then GIVEAWAY_REST_WEEKDAYS (Sunday) is the fallback.
 */
function egCapacityModel(): ?array {
    static $mem = false;
    if ($mem !== false) return $mem;
    $file = __DIR__ . '/../config/integrations.php';
    if (is_file($file)) require_once $file;
    if (!defined('PRIORITIES_CAPACITY_API') || !defined('PRIORITIES_API_KEY')
        || PRIORITIES_CAPACITY_API === '' || stripos((string)PRIORITIES_API_KEY, 'CHANGE') === 0) {
        return $mem = null;
    }
    $cache = sys_get_temp_dir() . '/pt-priorities-capacity-' . sha1(__DIR__) . '.json';
    $c = json_decode((string)@file_get_contents($cache), true);
    if (is_array($c) && time() - (int)($c['at'] ?? 0) < 3600) return $mem = $c['model'];
    require_once __DIR__ . '/outbound.php';
    $ch = curl_init(PRIORITIES_CAPACITY_API);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6,
                            CURLOPT_HTTPHEADER => ['X-Api-Key: ' . PRIORITIES_API_KEY, 'Accept: application/json']]);
    [$body, , $status] = outboundExec($ch, PRIORITIES_CAPACITY_API, OUTBOUND_DECORATE);
    curl_close($ch);
    $d = $status === 200 ? json_decode((string)$body, true) : null;
    if (is_array($d) && !empty($d['success']) && is_array($d['capacity_minutes'] ?? null)) {
        $model = ['byDay' => $d['capacity_minutes'], 'overrides' => (array)($d['capacity_overrides'] ?? [])];
        @file_put_contents($cache, json_encode(['at' => time(), 'model' => $model]), LOCK_EX);
        return $mem = $model;
    }
    return $mem = (is_array($c) ? $c['model'] : null);
}

/** True when Priorities gives $date no task time (an override, or a 0-minute weekday). */
function egIsRestDay(string $date): bool {
    $m = egCapacityModel();
    if ($m === null) return in_array(egWeekday($date), GIVEAWAY_REST_WEEKDAYS, true);
    if (array_key_exists($date, $m['overrides'])) return (int)$m['overrides'][$date] <= 0;
    $dow = (new DateTimeImmutable($date))->format('D');
    return (int)($m['byDay'][$dow] ?? 1) <= 0;
}

function egWorkingDay(string $date, bool $before): string {
    for ($i = 0; $i < 7 && egIsRestDay($date); $i++) {
        $date = seasonAddDays($date, $before ? -1 : 1);
    }
    return $date;
}

function egChannelAlias(PDO $pdo, int $channelID, string $appKey): ?string {
    $idx = registryAliasIndex($pdo);
    $v = $idx['channel'][$channelID][$appKey] ?? null;
    return $v ? (string)$v[0] : null;
}

function egProjectAnchor(PDO $pdo, int $projectID): ?string {
    $row = registryProductRow($pdo, $projectID);
    if (!$row) return null;
    return productReadiness($pdo, $row)['anchorDate'] ?? null;
}

function egLinkSlug(string $giveawaySlug): string {
    return str_starts_with($giveawaySlug, 'giveaway-') ? $giveawaySlug : 'giveaway-' . $giveawaySlug;
}

// ── Open tasks of a plan (for "Remove its open tasks?") ──────────────────────

/** Incomplete Priorities tasks of a plan: category $category whose title mentions $name. */
function planOpenTasks(string $category, string $name): array {
    if (!linkedDbConfigured('priorities')) return [];
    $q = linkedDb('priorities')->prepare(
        'SELECT p.priorityID, p.item, p.dueDate FROM Priorities p JOIN Categories c ON c.categoryID = p.categoryID
          WHERE p.isCompleted = 0 AND c.category = ? AND p.item LIKE ? ORDER BY p.dueDate');
    $q->execute([$category, '%' . $name . '%']);
    return array_map(fn($r) => ['id' => (int)$r['priorityID'], 'title' => $r['item'], 'dueDate' => $r['dueDate']], $q->fetchAll());
}

/** Mark those tasks complete (Priorities' own soft delete). Returns how many. */
function planCloseOpenTasks(string $category, string $name): int {
    $tasks = planOpenTasks($category, $name);
    if (!$tasks) return 0;
    $p = linkedDb('priorities');
    $hasChecked = false;
    foreach ($p->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Priorities'") as $r) {
        if (strcasecmp($r['COLUMN_NAME'], 'checkedBy') === 0) $hasChecked = true;
    }
    $sql = 'UPDATE Priorities SET isCompleted = 1' . ($hasChecked ? ", checkedBy = 'Project Tracker (cancelled)'" : '') . ' WHERE priorityID = ? AND isCompleted = 0';
    $upd = $p->prepare($sql);
    $n = 0;
    foreach ($tasks as $t) { $upd->execute([$t['id']]); $n += $upd->rowCount(); }
    return $n;
}

// ── Events ───────────────────────────────────────────────────────────────────

function eventRow(PDO $pdo, int $id): ?array {
    $s = $pdo->prepare('SELECT e.*, b.name AS brandName FROM Events e LEFT JOIN Brands b ON b.brandID = e.brandID WHERE e.eventID = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/**
 * Create or update an event. $data: eventID?, name, eventType|type, brand|brandID,
 * startDate, endDate, startTime, endTime, venue, city, status, captureKitChecked, notes.
 */
function eventSave(PDO $pdo, array $data, string $actor = 'admin', bool $dryRun = false): array {
    $warnings = [];
    $refused = [];
    $id = (int)($data['eventID'] ?? $data['id'] ?? 0);
    $old = $id ? eventRow($pdo, $id) : null;
    if ($id && !$old) return ['ok' => false, 'refused' => ['That event no longer exists.']];
    $pick = fn($k, $alt = null) => array_key_exists($k, $data) ? $data[$k] : ($alt !== null && array_key_exists($alt, $data) ? $data[$alt] : ($old[$k] ?? null));

    $name = trim((string)$pick('name'));
    if ($name === '' || mb_strlen($name) > 200) $refused[] = 'A name of 1 to 200 characters is required.';
    $type = (string)($pick('eventType', 'type') ?? 'popup');
    if (!isset(EVENT_TYPES[$type])) { $warnings[] = "Unknown type \"$type\"; used Pop-up."; $type = 'popup'; }
    $status = (string)($pick('status') ?? 'booked');
    if (!isset(EVENT_STATUSES[$status])) { $refused[] = "Unknown status \"$status\"."; }
    $start = egDate($pick('startDate'));
    if (!$start) $refused[] = 'A start date (YYYY-MM-DD) is required.';
    $end = egDate($pick('endDate'));
    if ($start && $end && $end < $start) $refused[] = 'The end date is before the start date.';

    $brandID = null;
    if (array_key_exists('brand', $data) && trim((string)$data['brand']) !== '') {
        $r = registryResolve($pdo, 'brand', (string)$data['brand']);
        if (in_array($r['status'], ['exact', 'alias', 'legacy'], true) && (int)$r['id'] > 0) $brandID = (int)$r['id'];
        else $warnings[] = "\"{$data['brand']}\" is not a brand; tasks will use " . EVENT_DEFAULT_BRAND . '.';
    } elseif (array_key_exists('brandID', $data)) {
        $brandID = (int)$data['brandID'] > 0 ? (int)$data['brandID'] : null;
    } else {
        $brandID = $old['brandID'] ?? null;
    }

    if ($refused) return ['ok' => false, 'refused' => $refused, 'warnings' => $warnings];
    $vals = [
        'name' => $name, 'eventType' => $type, 'brandID' => $brandID, 'startDate' => $start, 'endDate' => $end,
        'startTime' => egTime($pick('startTime')), 'endTime' => egTime($pick('endTime')),
        'venue' => mb_substr(trim((string)$pick('venue')), 0, 200) ?: null, 'city' => mb_substr(trim((string)$pick('city')), 0, 100) ?: null,
        'status' => $status, 'captureKitChecked' => (int)!empty($pick('captureKitChecked')),
        'notes' => trim((string)$pick('notes')) ?: null,
    ];
    if ($dryRun) return ['ok' => true, 'dryRun' => true, 'saved' => $vals, 'previous' => $old, 'warnings' => $warnings];

    $cols = array_keys($vals);
    if ($old) {
        $pdo->prepare('UPDATE Events SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE eventID = ?')
            ->execute(array_merge(array_values($vals), [$id]));
        registryBump($pdo, 'event', $id, 'update', $old, $vals, $actor);
    } else {
        $pdo->prepare('INSERT INTO Events (' . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($vals));
        $id = (int)$pdo->lastInsertId();
        registryBump($pdo, 'event', $id, 'create', null, $vals, $actor);
    }
    $out = ['ok' => true, 'id' => $id, 'saved' => eventRow($pdo, $id), 'previous' => $old, 'warnings' => $warnings];
    $row = $out['saved'];
    if ($row['status'] === 'booked' && $row['planGeneratedAt'] === null) {
        $out['plan'] = eventMiniSpine($pdo, $row);
    }
    if ($old && $old['status'] !== 'cancelled' && $row['status'] === 'cancelled') {
        try { $out['openTasks'] = planOpenTasks($row['name'], $row['name']); } catch (Throwable $e) { $out['openTasks'] = []; }
    }
    return $out;
}

/** The §11 tasks for a booked event. Sets planGeneratedAt on success. */
function eventMiniSpine(PDO $pdo, array $e): array {
    $brand = $e['brandName'] ?: EVENT_DEFAULT_BRAND;
    $start = $e['startDate'];
    $end = $e['endDate'] ?: $start;
    $items = [];
    foreach (EVENT_SPINE as $t) {
        $dates = [];
        if (!empty($t['each_day'])) {
            for ($d = $start; $d <= $end; $d = seasonAddDays($d, 1)) $dates[] = $d;
        } elseif (isset($t['after_end'])) {
            $dates[] = egWorkingDay(seasonAddDays($end, (int)$t['after_end']), false);
        } else {
            // Prep tasks move earlier off a rest day; the event days themselves never move.
            $dates[] = egWorkingDay(seasonAddDays($start, (int)$t['offset']), true);
        }
        foreach ($dates as $d) {
            $items[] = ['title' => str_replace('{event}', $e['name'], $t['title']), 'brand' => $brand,
                        'due_date' => $d, 'priority' => $t['priority'], 'duration' => egDurationBucket((int)$t['duration']),
                        'mode' => 'business', 'goal' => 'Event: ' . $e['name'] . ' (list sign-ups at the table)',
                        'description' => trim(($e['venue'] ?? '') . ' ' . ($e['city'] ?? ''))];
        }
    }
    try {
        $res = prioritiesImportItems($pdo, $items, null, $e['name']);
    } catch (Throwable $ex) {
        error_log('eventMiniSpine: ' . $ex->getMessage());
        return ['created' => false, 'reason' => 'Priorities could not be reached; the tasks were not created. Save again or press Create tasks to retry.'];
    }
    $pdo->prepare('UPDATE Events SET planGeneratedAt = NOW() WHERE eventID = ?')->execute([(int)$e['eventID']]);
    return ['created' => true, 'imported' => $res['imported'], 'skipped' => $res['skipped'], 'warnings' => $res['warnings']];
}

function eventSetCopyDrafted(PDO $pdo, int $id, bool $drafted, string $actor = 'admin', bool $dryRun = false): array {
    $e = eventRow($pdo, $id);
    if (!$e) return ['ok' => false, 'refused' => ['That event no longer exists.']];
    $prev = $e['copyDraftedAt'];
    if ($dryRun) return ['ok' => true, 'dryRun' => true, 'previous' => ['copyDraftedAt' => $prev]];
    $pdo->prepare('UPDATE Events SET copyDraftedAt = ' . ($drafted ? 'NOW()' : 'NULL') . ' WHERE eventID = ?')->execute([$id]);
    registryBump($pdo, 'event', $id, 'copy_drafted', ['copyDraftedAt' => $prev], ['copyDrafted' => $drafted], $actor);
    return ['ok' => true, 'previous' => ['copyDraftedAt' => $prev], 'undo' => ['eventId' => $id, 'drafted' => $prev !== null]];
}

// ── Giveaways ────────────────────────────────────────────────────────────────

function giveawayRow(PDO $pdo, int $id): ?array {
    $s = $pdo->prepare('SELECT g.*, c.name AS channelName, c.lifecycle, b.name AS brandName, l.slug AS linkSlug,
                               lp.projectName AS linkedName, pp.projectName AS prizeName
                          FROM Giveaways g JOIN Channels c ON c.channelID = g.channelID JOIN Brands b ON b.brandID = c.brandID
                          LEFT JOIN Links l ON l.linkID = g.linkID
                          LEFT JOIN Projects lp ON lp.projectID = g.linkedProjectID
                          LEFT JOIN Projects pp ON pp.projectID = g.prizeProjectID
                         WHERE g.giveawayID = ?');
    $s->execute([$id]);
    $g = $s->fetch();
    if (!$g) return null;
    $a = $pdo->prepare('SELECT ga.*, p.name AS platformName, p.slug AS platformSlug FROM GiveawayEntryActions ga
                          JOIN Platforms p ON p.platformID = ga.platformID WHERE ga.giveawayID = ? ORDER BY p.sortOrder, ga.action');
    $a->execute([$id]);
    $g['entryActions'] = array_map(fn($r) => $r + ['rule' => giveawayActionRule($r['platformSlug'], $r['action'])], $a->fetchAll());
    $g['prizes'] = giveawayPrizes($pdo, $g);
    $g['prizeProjectIDs'] = array_map(fn($p) => $p['projectID'], $g['prizes']);
    $base = defined('PRETTY_LINK_BASE') ? PRETTY_LINK_BASE : 'https://frenikadevon.com/go';
    $g['shareLink'] = $g['linkSlug'] ? rtrim($base, '/') . '/' . $g['linkSlug'] : null;
    // Its own page, frenikadevon.com/<slug> (Create giveaway page), is the entry page when hasPage.
    $g['pageUrl'] = giveawayPageUrl($g['slug']);
    $g['hasPage'] = giveawayIsOwnPage($g['entryUrl'], $g['slug']);
    return $g;
}

/**
 * The prize products, in order: [{projectID, projectName, slug, tagline, blurb,
 * etsyLink}] (slug / tagline / blurb feed the prize section of the giveaway's
 * page; etsyLink, the pretty /go/etsy/<slug> link, the Announce Winner email,
 * and is null without a saved http(s) Etsy listing). GiveawayPrizes (sql/055)
 * when it exists, else the single Giveaways.prizeProjectID; [] for a prize
 * described in words.
 */
function giveawayPrizes(PDO $pdo, array $g): array {
    $cols = 'p.projectID, p.projectName, p.slug, d.tagline, d.blurb, d.listing';
    $rows = [];
    if (schemaHasTable($pdo, 'GiveawayPrizes')) {
        $s = $pdo->prepare("SELECT $cols FROM GiveawayPrizes gp JOIN Projects p ON p.projectID = gp.projectID
                              LEFT JOIN Details d ON d.projectID = p.projectID
                             WHERE gp.giveawayID = ? ORDER BY gp.sortOrder, p.projectName");
        $s->execute([(int)$g['giveawayID']]);
        $rows = $s->fetchAll();
    }
    if (!$rows && $g['prizeProjectID']) {
        $s = $pdo->prepare("SELECT $cols FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID WHERE p.projectID = ?");
        $s->execute([(int)$g['prizeProjectID']]);
        $rows = $s->fetchAll();
    }
    return array_map(fn($r) => ['projectID' => (int)$r['projectID'], 'projectName' => $r['projectName'], 'slug' => $r['slug'],
                                'tagline' => $r['tagline'], 'blurb' => $r['blurb'],
                                'etsyLink' => preg_match('#^https?://#i', trim((string)$r['listing'])) ? (prettyLinkFor('etsy', $r['slug']) ?: null) : null], $rows);
}

/** "A", "A and B", "A, B and C". */
function giveawayNameList(array $names): string {
    $names = array_values(array_filter(array_map('strval', $names), fn($n) => $n !== ''));
    if (count($names) < 3) return implode(' and ', $names);
    return implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
}

/** A giveaway by id or slug. */
function giveawayFind(PDO $pdo, $idOrSlug): ?array {
    if (is_numeric($idOrSlug)) return giveawayRow($pdo, (int)$idOrSlug);
    $s = $pdo->prepare('SELECT giveawayID FROM Giveaways WHERE slug = ?');
    $s->execute([trim((string)$idOrSlug)]);
    $id = $s->fetchColumn();
    return $id ? giveawayRow($pdo, (int)$id) : null;
}

/**
 * Create or update a giveaway. Accepts the §10.4 import shape (names) or the
 * page's ids: title, slug, kind, channel|channelID, linkedProduct|linkedProjectID,
 * season|seasonID, prize{product|products[],text,kind,winnerCount} | prizeProjectIDs[]/prizeProjectID/prizeText/prizeKind/winnerCount,
 * entryGroup|entryGroupName, startDate, endDate, drawDate, eligibility, requireEmail,
 * entryActions[{platform|platformID, action, bonusEntries, instruction, url}], rulesUrl, entryUrl, notes.
 */
function giveawaySave(PDO $pdo, array $d, string $mode = 'strict', string $actor = 'admin', bool $dryRun = false, bool $refreshPage = true): array {
    $warnings = [];
    $refused = [];
    $strict = $mode === 'strict';
    // A fixable problem: refused on the page, a warning in an import.
    $problem = function (string $msg) use ($strict, &$refused, &$warnings) { if ($strict) $refused[] = $msg; else $warnings[] = $msg; };

    $id = (int)($d['giveawayID'] ?? $d['id'] ?? 0);
    $old = $id ? giveawayRow($pdo, $id) : null;
    if ($id && !$old) return ['ok' => false, 'refused' => ['That giveaway no longer exists.']];
    // A re-import (or a named slug) updates the giveaway in place. The import
    // may leave the slug out, so it is matched on the slug the title makes.
    // The page's "New giveaway" never adopts one by its title: a clash is refused.
    if (!$id) {
        $want = trim((string)($d['slug'] ?? ''));
        if ($want === '' && $mode === 'import' && trim((string)($d['title'] ?? '')) !== '') $want = 'giveaway-' . linkSlugify((string)$d['title']);
        $existing = $want !== '' ? giveawayFind($pdo, linkSlugify($want)) : null;
        if ($existing) { $old = $existing; $id = (int)$existing['giveawayID']; }
    }
    // One giveaway per campaign (docs/Campaigns_Plan.md): an IMPORTED new
    // giveaway whose product's campaign already has a planned or live giveaway
    // on the same product line adds the product to that giveaway's prize
    // instead of making a second giveaway (and a second set of tasks).
    if (!$old && $mode === 'import' && !$dryRun) {
        $joined = giveawayJoinCampaign($pdo, $d, $actor, $refreshPage);
        if ($joined !== null) return $joined;
    }

    $has = fn($k) => array_key_exists($k, $d);
    $get = fn($k, $default = null) => $has($k) ? $d[$k] : ($old[$k] ?? $default);

    // Title, slug, kind.
    $title = trim((string)$get('title', ''));
    if ($title === '' || mb_strlen($title) > 200) $refused[] = 'A title of 1 to 200 characters is required.';
    $slug = trim((string)($has('slug') ? $d['slug'] : ($old['slug'] ?? '')));
    if ($slug === '' && $title !== '') $slug = 'giveaway-' . linkSlugify($title);
    $slug = mb_substr(linkSlugify($slug), 0, 80);
    // Once the giveaway has its own page the slug IS that page's address, so a
    // new slug would leave the page at the old one showing "not found".
    if ($old && !empty($old['hasPage']) && $slug !== $old['slug']) {
        $problem("The slug is the address of this giveaway's page ({$old['pageUrl']}), so it can't change now." . ($strict ? '' : ' Kept it.'));
        $slug = $old['slug'];
    }
    if ($slug === '') $refused[] = 'A slug is required.';
    elseif ($slug) {
        $s = $pdo->prepare('SELECT giveawayID FROM Giveaways WHERE slug = ? AND giveawayID <> ?');
        $s->execute([$slug, $id]);
        if ($s->fetchColumn()) $refused[] = "The slug \"$slug\" is already used by another giveaway.";
    }
    $kind = (string)$get('kind', 'list_builder');
    if (!isset(GIVEAWAY_KINDS[$kind])) { $problem("Unknown kind \"$kind\" (list_builder, launch_teaser or seasonal)."); $kind = 'list_builder'; }

    // Channel (whose list it grows). Required; dormant refused.
    $channelID = null;
    if ($has('channel') && trim((string)$d['channel']) !== '') {
        $r = registryResolve($pdo, 'channel', (string)$d['channel']);
        if (in_array($r['status'], ['exact', 'alias', 'legacy'], true)) {
            $channelID = (int)$r['id'];
            if ($r['status'] === 'legacy') $warnings[] = "\"{$d['channel']}\" is the old name of \"{$r['canonical']}\"; used that.";
        } else {
            $refused[] = "\"{$d['channel']}\" is not a channel" . ($r['suggestions'] ? ' (did you mean "' . $r['suggestions'][0] . '"?)' : '') . '.';
        }
    } else {
        $channelID = (int)($has('channelID') ? $d['channelID'] : ($old['channelID'] ?? 0)) ?: null;
        if (!$channelID) $refused[] = 'A channel is required (the list this giveaway grows).';
    }
    $groupAlias = null;
    if ($channelID) {
        $c = null;
        foreach (registryChannels($pdo) as $row) if ((int)$row['channelID'] === $channelID) $c = $row;
        if (!$c) $refused[] = 'That channel does not exist.';
        elseif ($c['lifecycle'] === 'dormant') $refused[] = "{$c['name']} is dormant, so it has no list to grow; pick an active channel.";
        $groupAlias = egChannelAlias($pdo, $channelID, 'mailerlite_group_name');
        if ($c && !$groupAlias) $refused[] = "{$c['name']} has no MailerLite group (alias mailerlite_group_name), so entrants would land nowhere. Add the alias on Registry > Brands & Channels.";
    }
    $group = trim((string)($has('entryGroup') ? $d['entryGroup'] : ($has('entryGroupName') ? $d['entryGroupName'] : ($old['entryGroupName'] ?? ''))));
    if ($groupAlias !== null) {
        if ($group !== '' && strcasecmp($group, $groupAlias) !== 0) {
            $problem("The entry group \"$group\" is not the channel's MailerLite group (\"$groupAlias\")." . ($strict ? '' : ' Used the channel\'s.'));
        }
        $group = $groupAlias;
    }

    // Products and season.
    $resolveProduct = function (string $field, $nameVal, $idVal) use ($pdo, &$warnings, $has, $old) {
        if ($nameVal !== null && trim((string)$nameVal) !== '') {
            $r = registryResolve($pdo, 'product', (string)$nameVal);
            if ($r['status'] === 'exact') return (int)$r['id'];
            $warnings[] = "\"$nameVal\" ($field) is not a product in the tracker" . ($r['suggestions'] ? ' (did you mean "' . $r['suggestions'][0] . '"?)' : '') . '.';
            return null;
        }
        return $idVal !== null ? ((int)$idVal ?: null) : null;
    };
    $linkedID = $resolveProduct('linked product', $d['linkedProduct'] ?? null,
                                $has('linkedProjectID') ? $d['linkedProjectID'] : ($has('linkedProduct') ? null : ($old['linkedProjectID'] ?? null)));
    $seasonID = null;
    if ($has('season') && trim((string)$d['season']) !== '') {
        $r = seasonResolve($pdo, (string)$d['season']);
        if (in_array($r['status'], ['exact', 'alias'], true)) {
            $s = $pdo->prepare('SELECT seasonID FROM Seasons WHERE seasonKey = ?');
            $s->execute([$r['key']]);
            $seasonID = (int)$s->fetchColumn() ?: null;
            if ($r['status'] === 'alias') $warnings[] = "{$d['season']} → season \"{$r['key']}\".";
        } else {
            $warnings[] = "\"{$d['season']}\" is not a season.";
        }
    } else {
        $seasonID = (int)($has('seasonID') ? $d['seasonID'] : ($old['seasonID'] ?? 0)) ?: null;
    }
    if ($kind === 'launch_teaser' && !$linkedID) $problem('A launch teaser needs the product it launches (linkedProduct).');
    if ($kind === 'seasonal' && !$seasonID) $problem('A seasonal giveaway needs its season.');

    // Prize: one or more products (each winner gets all of them), or text.
    $prize = is_array($d['prize'] ?? null) ? $d['prize'] : null;
    $prizeIDs = []; $prizeText = null;
    if ($prize !== null) {
        $names = !empty($prize['products']) && is_array($prize['products']) ? $prize['products']
               : (!empty($prize['product']) ? [$prize['product']] : []);
        $unknown = [];
        foreach ($names as $n) {
            $pid = $resolveProduct('prize', $n, null);
            if ($pid) $prizeIDs[] = $pid; else $unknown[] = trim((string)$n);
        }
        // A name the tracker doesn't know still describes the prize, as before.
        if ($unknown && !$prizeIDs) $prizeText = mb_substr(giveawayNameList($unknown), 0, 255);
        elseif ($unknown) $warnings[] = 'Left out of the prize (not products in the tracker): ' . implode(', ', $unknown) . '.';
        if (!$names && !empty($prize['text'])) $prizeText = mb_substr(trim((string)$prize['text']), 0, 255);
        $prizeKind = (string)($prize['kind'] ?? 'digital');
        $winners = (int)($prize['winnerCount'] ?? 1);
    } else {
        if ($has('prizeProjectIDs') && is_array($d['prizeProjectIDs'])) {
            // The page's rows: [{projectID}] or plain ids.
            $prizeIDs = array_map(fn($p) => (int)(is_array($p) ? ($p['projectID'] ?? 0) : $p), $d['prizeProjectIDs']);
        } elseif ($has('prizeProjectID')) {
            $prizeIDs = [(int)$d['prizeProjectID']];
        } else {
            $prizeIDs = $old['prizeProjectIDs'] ?? [];
        }
        $prizeText = trim((string)($has('prizeText') ? $d['prizeText'] : ($old['prizeText'] ?? ''))) ?: null;
        $prizeKind = (string)$get('prizeKind', 'digital');
        $winners = (int)$get('winnerCount', 1);
    }
    $prizeIDs = array_values(array_unique(array_filter($prizeIDs)));
    if ($prizeIDs) {
        $s = $pdo->prepare('SELECT projectID FROM Projects WHERE projectID IN (' . implode(',', array_fill(0, count($prizeIDs), '?')) . ')');
        $s->execute($prizeIDs);
        $known = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        if (count($known) < count($prizeIDs)) $warnings[] = 'A prize product no longer exists in the tracker; it was left out.';
        $prizeIDs = array_values(array_filter($prizeIDs, fn($pid) => in_array($pid, $known, true)));
    }
    if (count($prizeIDs) > GIVEAWAY_MAX_PRIZES) {
        $problem('A prize can be at most ' . GIVEAWAY_MAX_PRIZES . ' products.');
        $prizeIDs = array_slice($prizeIDs, 0, GIVEAWAY_MAX_PRIZES);
    }
    $prizeTable = schemaHasTable($pdo, 'GiveawayPrizes');
    if (count($prizeIDs) > 1 && !$prizeTable) {
        $problem('A prize of more than one product needs sql/055_giveaway_prizes.sql - run it under Diagnostics > Database.' . ($strict ? '' : ' Kept the first.'));
        $prizeIDs = array_slice($prizeIDs, 0, 1);
    }
    if ($prizeIDs && $prizeText) { $problem('Pick prize products or describe the prize, not both.'); $prizeText = null; }
    if (!$prizeIDs && !$prizeText) $refused[] = 'A prize is required (products from the catalog, or a description).';
    if (!in_array($prizeKind, ['digital', 'physical'], true)) $prizeKind = 'digital';
    $winners = max(1, min(50, $winners ?: 1));

    // Dates.
    $start = egDate($get('startDate'));
    $end = egDate($get('endDate'));
    if (!$start) $refused[] = 'A start date is required.';
    if (!$end) $refused[] = 'An end date is required.';
    if ($start && $end && $end < $start) $refused[] = 'The end date is before the start date.';
    $draw = egDate($has('drawDate') ? $d['drawDate'] : ($old['drawDate'] ?? null));
    if (!$draw && $end) $draw = seasonAddDays($end, GIVEAWAY_DEFAULTS['drawOffsetDays']);
    if ($draw && $end && $draw < $end) $problem('The draw date is before the giveaway closes.');
    if ($start && egWeekday($start) !== GIVEAWAY_DEFAULTS['startWeekday']) $warnings[] = 'It starts on a ' . (new DateTimeImmutable($start))->format('l') . ', not a Thursday.';
    if ($kind === 'launch_teaser' && $linkedID && $start && $draw) {
        $T = egProjectAnchor($pdo, $linkedID);
        if ($T) {
            if ($start < seasonAddDays($T, -21)) $warnings[] = "It starts before the product's teaser period (T−21 = " . seasonAddDays($T, -21) . ').';
            if ($draw > seasonAddDays($T, -8)) $warnings[] = "The draw ($draw) is after T−8 (" . seasonAddDays($T, -8) . "), so the winner won't have the file when Patreon opens.";
        } else {
            $warnings[] = 'The linked product has no launch date yet, so the teaser window cannot be checked.';
        }
    }

    // Links and text.
    $entryUrl = $has('entryUrl') ? egUrl($d['entryUrl']) : ($old['entryUrl'] ?? null);
    if ($has('entryUrl') && trim((string)$d['entryUrl']) !== '' && !$entryUrl) $problem('The entry URL must be an http(s) link.');
    $rulesUrl = $has('rulesUrl') ? egUrl($d['rulesUrl']) : ($old['rulesUrl'] ?? null);
    if ($has('rulesUrl') && trim((string)$d['rulesUrl']) !== '' && !$rulesUrl) $problem('The rules URL must be an http(s) link.');
    // On the giveaway's own page the official rules are a section of it (#rules),
    // built from these fields, so the rules link always points there.
    $ownPage = $slug !== '' && giveawayIsOwnPage($entryUrl, $slug);
    if ($ownPage) $rulesUrl = giveawayPageUrl($slug) . '#rules';
    $eligibility = mb_substr(trim((string)$get('eligibility', '')), 0, 255) ?: null;
    if ($ownPage && $eligibility === null) $problem('Eligibility is required while the giveaway has its own page: it is the Eligibility section of the rules on it.');
    $requireEmail = $has('requireEmail') ? (int)!empty($d['requireEmail']) : (int)($old['requireEmail'] ?? 1);
    if (!$requireEmail) $warnings[] = 'Email is not required, so this giveaway will not grow the list.';
    if ($prizeKind === 'physical') $warnings[] = 'A physical prize: shipping, cost and eligibility need a decision.';

    // Entry actions.
    $actions = null;
    if ($has('entryActions') && is_array($d['entryActions'])) {
        $actions = [];
        $platforms = [];
        foreach (registryPlatforms($pdo) as $p) $platforms[(int)$p['platformID']] = $p;
        $actionUrlCol = schemaHasColumn($pdo, 'GiveawayEntryActions', 'url');
        foreach ($d['entryActions'] as $i => $a) {
            if (!is_array($a)) continue;
            $pid = null;
            if (!empty($a['platform'])) {
                $r = registryResolve($pdo, 'platform', (string)$a['platform']);
                if (in_array($r['status'], ['exact', 'alias', 'legacy'], true)) $pid = (int)$r['id'];
            } elseif (!empty($a['platformID'])) {
                $pid = (int)$a['platformID'];
            }
            $label = (string)($a['platform'] ?? ($platforms[$pid]['name'] ?? '?'));
            if (!$pid || !isset($platforms[$pid])) { $warnings[] = "Entry action " . ($i + 1) . ": \"$label\" is not a platform; skipped."; continue; }
            $p = $platforms[$pid];
            if ($p['kind'] !== 'social') { $warnings[] = "Entry action " . ($i + 1) . ": {$p['name']} is not a social platform, so it cannot host entries; skipped."; continue; }
            $action = (string)($a['action'] ?? '');
            if (!in_array($action, GIVEAWAY_ACTIONS, true)) { $warnings[] = "Entry action " . ($i + 1) . ": unknown action \"$action\"; skipped."; continue; }
            $rule = giveawayActionRule($p['slug'], $action);
            if ($rule === 'not_allowed') $warnings[] = "{$p['name']} does not allow \"$action\" entries; saved, but flagged and never used by the skills. Move it to Instagram or Threads, or use comment.";
            elseif ($rule === 'verify') $warnings[] = "{$p['name']} \"$action\" is unverified; check the platform's rules before using it.";
            elseif ($rule === 'not_host') $warnings[] = "{$p['name']} is not a host platform for giveaways in v1.";
            $url = egUrl($a['url'] ?? null);
            if (trim((string)($a['url'] ?? '')) !== '' && !$url) $problem("Entry action " . ($i + 1) . " ({$p['name']}): the link must be an http(s) link.");
            if ($url && !$actionUrlCol) { $problem('A link on an entry action needs sql/056_giveaway_action_links.sql - run it under Diagnostics > Database.' . ($strict ? '' : ' Saved without it.')); $url = null; }
            $actions[$pid . '|' . $action] = [$pid, $action, max(1, min(20, (int)($a['bonusEntries'] ?? 1))),
                                               mb_substr(trim((string)($a['instruction'] ?? '')), 0, 255) ?: null, $url];
        }
        if (!$actions) $warnings[] = 'No social entry actions: entering is the sign-up only.';
    }

    if ($refused) return ['ok' => false, 'refused' => $refused, 'warnings' => $warnings];

    $vals = [
        'title' => $title, 'slug' => $slug, 'kind' => $kind, 'channelID' => $channelID,
        'linkedProjectID' => $linkedID, 'seasonID' => $seasonID, 'prizeProjectID' => $prizeIDs[0] ?? null, 'prizeText' => $prizeText,
        'prizeKind' => $prizeKind, 'winnerCount' => $winners, 'requireEmail' => $requireEmail, 'entryGroupName' => $group,
        'entryUrl' => $entryUrl, 'rulesUrl' => $rulesUrl,
        'eligibility' => $eligibility,
        'startDate' => $start, 'endDate' => $end, 'drawDate' => $draw,
        'notes' => trim((string)$get('notes', '')) ?: null,
    ];
    if (!$old) $vals['status'] = 'planned';
    if ($dryRun) {
        return ['ok' => true, 'dryRun' => true, 'saved' => $vals + ['prizeProjectIDs' => $prizeIDs], 'entryActions' => array_values($actions ?? []),
                'shareLink' => $entryUrl ? rtrim(PRETTY_LINK_BASE, '/') . '/' . egLinkSlug($slug) : null,
                'previous' => $old, 'warnings' => $warnings];
    }

    $pdo->beginTransaction();
    try {
        $cols = array_keys($vals);
        if ($old) {
            $pdo->prepare('UPDATE Giveaways SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE giveawayID = ?')
                ->execute(array_merge(array_values($vals), [$id]));
        } else {
            $pdo->prepare('INSERT INTO Giveaways (' . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($vals));
            $id = (int)$pdo->lastInsertId();
        }
        if ($actions !== null) {
            $pdo->prepare('DELETE FROM GiveawayEntryActions WHERE giveawayID = ?')->execute([$id]);
            if ($actionUrlCol) {
                $ins = $pdo->prepare('INSERT INTO GiveawayEntryActions (giveawayID, platformID, action, bonusEntries, instruction, url) VALUES (?,?,?,?,?,?)');
                foreach ($actions as [$pid, $action, $bonus, $instr, $url]) $ins->execute([$id, $pid, $action, $bonus, $instr, $url]);
            } else {
                $ins = $pdo->prepare('INSERT INTO GiveawayEntryActions (giveawayID, platformID, action, bonusEntries, instruction) VALUES (?,?,?,?,?)');
                foreach ($actions as [$pid, $action, $bonus, $instr]) $ins->execute([$id, $pid, $action, $bonus, $instr]);
            }
        }
        // The whole prize list (prizeProjectID above is its first product).
        if ($prizeTable) {
            $pdo->prepare('DELETE FROM GiveawayPrizes WHERE giveawayID = ?')->execute([$id]);
            $ins = $pdo->prepare('INSERT INTO GiveawayPrizes (giveawayID, projectID, sortOrder) VALUES (?,?,?)');
            foreach ($prizeIDs as $i => $pid) $ins->execute([$id, $pid, $i]);
        }
        // The share link: a one-off link giveaway-<slug> -> the entry page.
        if ($entryUrl) {
            $linkSlug = egLinkSlug($slug);
            $linkID = (int)($old['linkID'] ?? 0);
            if (!$linkID) {
                $s = $pdo->prepare('SELECT linkID FROM Links WHERE slug = ?');
                $s->execute([$linkSlug]);
                $linkID = (int)$s->fetchColumn();
            }
            if ($linkID) {
                $pdo->prepare('UPDATE Links SET name = ?, slug = ?, url = ? WHERE linkID = ?')
                    ->execute([mb_substr($title, 0, 150), uniqueLinkSlug($pdo, $linkSlug, $linkID), $entryUrl, $linkID]);
            } else {
                $pdo->prepare('INSERT INTO Links (name, slug, url) VALUES (?, ?, ?)')
                    ->execute([mb_substr($title, 0, 150), uniqueLinkSlug($pdo, $linkSlug), $entryUrl]);
                $linkID = (int)$pdo->lastInsertId();
            }
            $pdo->prepare('UPDATE Giveaways SET linkID = ? WHERE giveawayID = ?')->execute([$linkID, $id]);
        }
        $logged = $vals + ['prizeProjectIDs' => $prizeIDs];
        registryBump($pdo, 'giveaway', $id, $old ? 'update' : 'create', $old ? array_intersect_key($old, $logged) : null, $logged, $actor);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $row = giveawayRow($pdo, $id);
    $out = ['ok' => true, 'id' => $id, 'saved' => $row, 'previous' => $old, 'warnings' => $warnings];
    if ($row['status'] === 'planned' && $row['planGeneratedAt'] === null) {
        $out['plan'] = giveawayMiniSpine($pdo, $row);
    }
    // Its page on frenikadevon shows the change at once, not after its 5-minute feed copy.
    if ($refreshPage && (!empty($row['hasPage']) || !empty($old['hasPage']))) {
        require_once __DIR__ . '/giveaway-page.php';
        if ($w = giveawayPageRefresh($row)) $out['warnings'][] = $w;
    }
    return $out;
}

/**
 * The product an imported giveaway is about: its linkedProduct, else the first
 * prize product. Null when neither names a product in the tracker.
 */
function giveawayImportProduct(PDO $pdo, array $d): ?int {
    $names = [];
    if (!empty($d['linkedProduct'])) $names[] = $d['linkedProduct'];
    $prize = is_array($d['prize'] ?? null) ? $d['prize'] : [];
    if (!empty($prize['products']) && is_array($prize['products'])) $names = array_merge($names, $prize['products']);
    elseif (!empty($prize['product'])) $names[] = $prize['product'];
    foreach ($names as $n) {
        $r = registryResolve($pdo, 'product', (string)$n);
        if ($r['status'] === 'exact') return (int)$r['id'];
    }
    return null;
}

/**
 * The planned or live giveaway already running in this product's campaign on
 * its product line (channel), or null. A giveaway's campaign is its linked
 * product's (else its first prize product's), worked out the same way.
 */
function giveawayCampaignMatch(PDO $pdo, int $projectID): ?array {
    if (!function_exists('campaignForProject')) require_once __DIR__ . '/campaigns.php';
    $mine = campaignForProject($pdo, $projectID);
    if (!$mine['ok']) return null;
    $s = $pdo->prepare("SELECT giveawayID, COALESCE(linkedProjectID, prizeProjectID) AS anchorID FROM Giveaways
                         WHERE channelID = ? AND status IN ('planned', 'live') AND endDate >= ?
                         ORDER BY startDate, giveawayID");
    $s->execute([$mine['channelID'], date('Y-m-d')]);
    foreach ($s->fetchAll() as $g) {
        if (!$g['anchorID'] || (int)$g['anchorID'] === $projectID) continue;
        $theirs = campaignForProject($pdo, (int)$g['anchorID']);
        if ($theirs['ok'] && $theirs['key'] === $mine['key']) return giveawayRow($pdo, (int)$g['giveawayID']) + ['campaignName' => $mine['name']];
    }
    return null;
}

/** Add an imported giveaway's product to its campaign's giveaway; null when there is none. */
function giveawayJoinCampaign(PDO $pdo, array $d, string $actor, bool $refreshPage): ?array {
    $pid = giveawayImportProduct($pdo, $d);
    if (!$pid) return null;
    $g = giveawayCampaignMatch($pdo, $pid);
    if (!$g) return null;
    $name = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
    $name->execute([$pid]);
    $product = (string)$name->fetchColumn();
    $ids = $g['prizeProjectIDs'];
    $note = "One giveaway per campaign: {$g['campaignName']} already has \"{$g['title']}\" ({$g['startDate']} to {$g['endDate']}), so no new giveaway was made";
    if (in_array($pid, $ids, true)) {
        return ['ok' => true, 'id' => (int)$g['giveawayID'], 'saved' => $g, 'previous' => $g, 'joinedCampaign' => true,
                'warnings' => ["$note; $product is already in its prize."]];
    }
    if (count($ids) >= GIVEAWAY_MAX_PRIZES || (count($ids) >= 1 && !schemaHasTable($pdo, 'GiveawayPrizes'))) {
        return ['ok' => true, 'id' => (int)$g['giveawayID'], 'saved' => $g, 'previous' => $g, 'joinedCampaign' => true,
                'warnings' => ["$note, but its prize is full, so $product was not added. Add it by hand on Registry > Giveaways if it should be."]];
    }
    $ids[] = $pid;
    $res = giveawaySave($pdo, ['giveawayID' => (int)$g['giveawayID'], 'prizeProjectIDs' => $ids], 'import', $actor, false, $refreshPage);
    $res['joinedCampaign'] = true;
    $res['warnings'] = array_merge(["$note; $product was added to its prize."], $res['warnings'] ?? []);
    return $res;
}

/** The §11a tasks. Sets planGeneratedAt on success. */
function giveawayMiniSpine(PDO $pdo, array $g): array {
    $category = ($g['kind'] === 'launch_teaser' && $g['linkedName']) ? $g['linkedName'] : $g['title'];
    $engine = $g['kind'] === 'launch_teaser' ? 'launch teaser' : ($g['kind'] === 'seasonal' ? 'seasonal push' : 'list growth');
    $goal = "Grow the {$g['entryGroupName']} list ({$g['channelName']}) — giveaway, $engine";
    $emailRule = (int)$g['requireEmail'] ? 'drop anyone not on the list (email sign-up is required), ' : '';
    $items = [];
    foreach (GIVEAWAY_SPINE as $t) {
        $base = $t['from'] === 'end' ? $g['endDate'] : $g['startDate'];
        $due = seasonAddDays($base, (int)$t['offset']);
        $due = egWorkingDay($due, $t['from'] === 'start' && (int)$t['offset'] < 0);
        $fill = fn($s) => str_replace(['{giveaway}', '{group}', '{emailRule}'], [$g['title'], $g['entryGroupName'], $emailRule], $s);
        $items[] = ['title' => $fill($t['title']), 'description' => $fill($t['description']), 'brand' => $g['brandName'],
                    'due_date' => $due, 'priority' => $t['priority'], 'duration' => egDurationBucket((int)$t['duration']),
                    'mode' => 'business', 'goal' => $goal];
    }
    try {
        $res = prioritiesImportItems($pdo, $items, $g['kind'] === 'launch_teaser' ? ((int)$g['linkedProjectID'] ?: null) : null, $category);
    } catch (Throwable $ex) {
        error_log('giveawayMiniSpine: ' . $ex->getMessage());
        return ['created' => false, 'reason' => 'Priorities could not be reached; the tasks were not created. Save again or press Create tasks to retry.'];
    }
    $pdo->prepare('UPDATE Giveaways SET planGeneratedAt = NOW() WHERE giveawayID = ?')->execute([(int)$g['giveawayID']]);
    return ['created' => true, 'imported' => $res['imported'], 'skipped' => $res['skipped'], 'warnings' => $res['warnings'], 'category' => $category];
}

/** Category the giveaway's tasks were filed under (for the open-task list). */
function giveawayTaskCategory(array $g): string {
    return ($g['kind'] === 'launch_teaser' && !empty($g['linkedName'])) ? $g['linkedName'] : $g['title'];
}

/**
 * Move a giveaway's status and/or mark its copy drafted. planned -> live ->
 * drawn -> delivered, any -> cancelled, cancelled -> planned.
 */
function giveawaySetStatus(PDO $pdo, $idOrSlug, ?string $status, ?bool $copyDrafted, string $actor = 'admin', bool $dryRun = false): array {
    $g = giveawayFind($pdo, $idOrSlug);
    if (!$g) return ['ok' => false, 'refused' => ['No giveaway "' . $idOrSlug . '".']];
    $prev = ['status' => $g['status'], 'copyDrafted' => $g['copyDraftedAt'] !== null];
    if ($status !== null && $status !== $g['status']) {
        if (!isset(GIVEAWAY_STATUSES[$status])) return ['ok' => false, 'refused' => ["Unknown status \"$status\"."]];
        $allowed = array_merge(GIVEAWAY_STATUS_NEXT[$g['status']] ?? [], ['cancelled']);
        if (!in_array($status, $allowed, true)) {
            return ['ok' => false, 'refused' => ["A {$g['status']} giveaway can move to " . implode(' or ', array_unique($allowed)) . ", not $status."]];
        }
    }
    if ($dryRun) return ['ok' => true, 'dryRun' => true, 'previous' => $prev, 'giveaway' => $g['slug']];
    if ($status !== null && $status !== $g['status']) {
        $pdo->prepare('UPDATE Giveaways SET status = ?, deliveredAt = ' . ($status === 'delivered' ? 'CURDATE()' : 'deliveredAt') . ' WHERE giveawayID = ?')
            ->execute([$status, (int)$g['giveawayID']]);
    }
    if ($copyDrafted !== null) {
        $pdo->prepare('UPDATE Giveaways SET copyDraftedAt = ' . ($copyDrafted ? 'COALESCE(copyDraftedAt, NOW())' : 'NULL') . ' WHERE giveawayID = ?')
            ->execute([(int)$g['giveawayID']]);
    }
    registryBump($pdo, 'giveaway', (int)$g['giveawayID'], 'status', $prev, ['status' => $status ?? $g['status'], 'copyDrafted' => $copyDrafted], $actor);
    $out = ['ok' => true, 'giveaway' => $g['slug'], 'previous' => $prev,
            'undo' => ['giveaway' => $g['slug'], 'status' => $prev['status'], 'copyDrafted' => $prev['copyDrafted']]];
    // The page opens / closes with the status, so it hears about the move at once.
    if ($status !== null && $status !== $g['status'] && !empty($g['hasPage'])) {
        require_once __DIR__ . '/giveaway-page.php';
        if ($w = giveawayPageRefresh(giveawayRow($pdo, (int)$g['giveawayID']))) $out['warnings'] = [$w];
    }
    if ($status === 'cancelled' && $g['status'] !== 'cancelled') {
        try { $out['openTasks'] = planOpenTasks(giveawayTaskCategory($g), $g['title']); } catch (Throwable $e) { $out['openTasks'] = []; }
    }
    return $out;
}

/** Retry a plan by hand (the page's Create tasks button). */
function planRegenerate(PDO $pdo, string $kind, int $id): array {
    if ($kind === 'event') {
        $e = eventRow($pdo, $id);
        if (!$e) return ['created' => false, 'reason' => 'That event no longer exists.'];
        return eventMiniSpine($pdo, $e);
    }
    $g = giveawayRow($pdo, $id);
    if (!$g) return ['created' => false, 'reason' => 'That giveaway no longer exists.'];
    return giveawayMiniSpine($pdo, $g);
}

// ── Health (called by registryHealth()) ──────────────────────────────────────

/**
 * $add(severity, code, message, fix). $anchors = [[productName, anchorDate], …]
 * for non-evergreen products (for giveaway_launch_conflict).
 */
function registryGiveawayHealth(PDO $pdo, string $today, callable $add, array $anchors = []): void {
    if (schemaHasTable($pdo, 'Events')) {
        $s = $pdo->prepare("SELECT name, startDate FROM Events WHERE status = 'booked' AND planGeneratedAt IS NULL AND startDate BETWEEN ? AND ?");
        $s->execute([$today, seasonAddDays($today, 21)]);
        foreach ($s->fetchAll() as $e) {
            $add('warn', 'event_no_plan', "{$e['name']} ({$e['startDate']}) is booked but has no tasks in Priorities.", 'Open Registry > Events and press Create tasks.');
        }
    }
    if (!schemaHasTable($pdo, 'Giveaways')) return;
    $rows = $pdo->query("SELECT g.*, c.name AS channelName, c.channelID AS cid, lp.projectName AS linkedName
                           FROM Giveaways g JOIN Channels c ON c.channelID = g.channelID
                           LEFT JOIN Projects lp ON lp.projectID = g.linkedProjectID
                          WHERE g.status <> 'cancelled' ORDER BY g.startDate")->fetchAll();
    $idx = registryAliasIndex($pdo);
    $active = [];
    foreach ($rows as $g) {
        $t = $g['title'];
        $start = $g['startDate']; $end = $g['endDate']; $draw = $g['drawDate'] ?: seasonAddDays($end, 1);
        $open = in_array($g['status'], ['planned', 'live'], true);
        if ($open) $active[] = $g;
        if ($open && $start >= $today && $start <= seasonAddDays($today, 14) && !$g['rulesUrl']) {
            $add('warn', 'giveaway_no_rules', "$t starts $start and has no rules link.", 'Press Create giveaway page on Registry > Giveaways: the rules are the #rules section of that page.');
        }
        if ($open && $start >= $today && $start <= seasonAddDays($today, 10) && !$g['entryUrl']) {
            $add('warn', 'giveaway_no_entry_url', "$t starts $start and has no entry page, so there is no share link.", 'Press Create giveaway page on Registry > Giveaways.');
        }
        $alias = $idx['channel'][(int)$g['cid']]['mailerlite_group_name'][0] ?? null;
        if ($open && $alias !== null && strcasecmp($alias, $g['entryGroupName']) !== 0) {
            $add('warn', 'giveaway_group_mismatch', "$t sends entrants to \"{$g['entryGroupName']}\" but {$g['channelName']}'s MailerLite group is now \"$alias\".", 'Open the giveaway and save it again to take the new group.');
        }
        if ($g['status'] === 'planned' && $start <= $today) {
            $add('info', 'giveaway_should_be_live', "$t started $start and is still marked planned.", 'Press Mark live on Registry > Giveaways.');
        }
        if ($draw < $today && in_array($g['status'], ['planned', 'live'], true)) {
            $add('warn', 'giveaway_draw_overdue', "$t was due to be drawn on $draw.", 'Draw the winner, then Mark drawn.');
        }
        if ($g['status'] === 'drawn' && seasonAddDays($draw, 3) < $today) {
            $add('warn', 'giveaway_prize_undelivered', "$t was drawn more than 3 days ago and the prize is not marked delivered.", 'Send the prize, then Mark delivered.');
        }
        if ($g['kind'] === 'launch_teaser' && $g['linkedProjectID']) {
            $T = egProjectAnchor($pdo, (int)$g['linkedProjectID']);
            if ($T && $draw > seasonAddDays($T, -8)) {
                $add('warn', 'giveaway_after_launch', "$t draws $draw, after {$g['linkedName']}'s T−8 (" . seasonAddDays($T, -8) . ').', 'Move the draw to T−8 or earlier so the winner has the file when Patreon opens.');
            }
        }
        if ($g['kind'] === 'seasonal' && $g['seasonID']) {
            // The draw should land before peak − leadWeeksMin weeks (§4.3a).
            foreach (seasonCalendar($pdo, (int)substr($draw, 0, 4)) as $sc) {
                if ((int)($sc['seasonID'] ?? 0) === (int)$g['seasonID'] && !empty($sc['leadWindow']['to']) && $draw > $sc['leadWindow']['to']) {
                    $add('info', 'giveaway_after_lead_window', "$t draws after {$sc['label']}'s listing window ({$sc['leadWindow']['to']}).",
                         'Draw earlier so the seasonal listings get the attention.');
                }
            }
        }
        if (egWeekday($start) !== GIVEAWAY_DEFAULTS['startWeekday']) {
            $add('info', 'giveaway_not_thursday', "$t starts on a " . (new DateTimeImmutable($start))->format('l') . '.', 'Giveaways start on a Thursday by default.');
        }
        if ($g['prizeKind'] === 'physical') {
            $add('info', 'giveaway_physical_prize', "$t has a physical prize.", 'Decide shipping, cost and eligibility.');
        }
        if (!(int)$g['requireEmail']) {
            $add('info', 'giveaway_no_email', "$t does not require an email sign-up, so it won't grow the list.", 'Tick Require email unless that is deliberate.');
        }
        $a = $pdo->prepare('SELECT ga.action, p.name, p.slug FROM GiveawayEntryActions ga JOIN Platforms p ON p.platformID = ga.platformID WHERE ga.giveawayID = ?');
        $a->execute([(int)$g['giveawayID']]);
        $acts = $a->fetchAll();
        if (!$acts && $open) $add('info', 'giveaway_no_actions', "$t has no social entry actions.", 'Add at least a comment action on Instagram.');
        foreach ($acts as $act) {
            $rule = giveawayActionRule($act['slug'], $act['action']);
            if ($rule === 'not_allowed') $add('warn', 'giveaway_action_not_allowed', "$t asks for \"{$act['action']}\" on {$act['name']}, which that platform does not allow.", 'Move it to Instagram or Threads, or use comment.');
            elseif ($rule === 'verify') $add('info', 'giveaway_action_unverified', "$t uses \"{$act['action']}\" on {$act['name']}, which is unverified.", "Check {$act['name']}'s promotion rules.");
        }
        if ($open && $g['kind'] !== 'launch_teaser') {
            foreach ($anchors as [$pname, $T]) {
                if ($start <= $T && $end >= seasonAddDays($T, -7)) {
                    $add('warn', 'giveaway_launch_conflict', "$t overlaps $pname's launch week (" . seasonAddDays($T, -7) . " to $T).", 'Move the giveaway, or make it that launch\'s teaser.');
                }
            }
        }
    }
    // Overlaps (rule of one): neighbours in start order.
    for ($i = 0; $i + 1 < count($active); $i++) {
        $a = $active[$i]; $b = $active[$i + 1];
        $aDraw = $a['drawDate'] ?: seasonAddDays($a['endDate'], 1);
        if ($b['startDate'] <= $a['endDate'] || $b['startDate'] < seasonAddDays($aDraw, GIVEAWAY_DEFAULTS['minGapDays'])) {
            $add('warn', 'giveaway_overlap', "{$a['title']} and {$b['title']} are less than " . GIVEAWAY_DEFAULTS['minGapDays'] . ' days apart.', 'Space giveaways at least two weeks after the previous draw.');
        }
    }
    $soon = array_filter($active, fn($g) => $g['startDate'] <= seasonAddDays($today, GIVEAWAY_DEFAULTS['noGiveawayDays']) && ($g['drawDate'] ?: $g['endDate']) >= $today);
    if (!$soon) {
        $add('info', 'no_giveaway_90_days', 'No giveaway is planned or live in the next ' . GIVEAWAY_DEFAULTS['noGiveawayDays'] . ' days.',
             'Create a list-builder giveaway for the Channel whose list you most want to grow; use an existing digital product as the prize and let the skill draft everything.');
    }
}

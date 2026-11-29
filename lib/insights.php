<?php
// ============================================================
// Project Tracker — board insights engine.
//
// The ONE place the "is this project in trouble?" math lives. mcp.php calls
// build_board_snapshot($pdo, $config) directly — a shared PHP function, not an
// HTTP round-trip to api/*.php — exactly like Metrics/lib/snapshot.php.
//
// It answers three questions the board itself can't:
//   1. Which projects are falling behind?   → risks[] on each project
//   2. Which have sat in a column too long? → stuck / daysInStatus
//   3. What should I work on next?          → recommend_next_actions()
//
// Everything here is READ-ONLY. Nothing in this file writes to any database.
// ============================================================

require_once __DIR__ . '/../config/dod.php';
require_once __DIR__ . '/registry.php';   // registryLoadDodProfiles(): the type -> DoD profile map
require_once __DIR__ . '/../config/project-dates.php';
require_once __DIR__ . '/linked-db.php';
require_once __DIR__ . '/schema.php';          // schemaHasColumn()
require_once __DIR__ . '/todo-fields.php';     // todoLinkedFieldsFilled()

// The board-wide WIP limit. api/projects.php owns the authoritative constant and
// js/board.js mirrors it; this is the third mirror, under its own name so it
// can't collide when both files are loaded in one request.
const WIP_LIMIT_FOR_INSIGHTS = 3;

// Risk weights. These only decide ORDERING between projects — the messages are
// what a human actually reads — but keeping them in one table makes the ranking
// auditable instead of a pile of nested ifs.
const RISK_WEIGHTS = [
    'release_overdue'        => 100,
    'blocked_in_flight'      => 80,   // blocked while occupying a WIP slot
    'release_soon_not_ready' => 60,
    'milestone_overdue'      => 45,
    'blocked'                => 40,   // blocked but parked in Backlog/Next
    'stuck'                  => 30,
    'in_flight_no_release'   => 15,
    'incomplete_record'      => 5,
];

// ── Small helpers ────────────────────────────────────────────────────────────

/** Whole days between two Y-m-d dates (positive when $to is later). */
function insight_day_diff(string $from, string $to): int {
    $a = new DateTimeImmutable($from . ' 00:00:00');
    $b = new DateTimeImmutable($to . ' 00:00:00');
    return (int)$a->diff($b)->format('%r%a');
}

/** Seconds → whole days, rounded down. */
function insight_days(int $seconds): int {
    return (int)floor($seconds / 86400);
}

/**
 * A card is "in flight" once it has been pulled off the backlog — these are the
 * columns where dwell time and missing release dates actually mean something.
 */
function insight_in_flight(string $status): bool {
    return $status === 'In Progress' || $status === 'Review';
}

// ── The snapshot ─────────────────────────────────────────────────────────────

/**
 * Everything the connector knows about the board, in one pass.
 *
 * Five queries against the main DB plus one best-effort query against the
 * Priorities DB — deliberately not N+1 per project, because the whole point is
 * that Claude can ask one question and get the entire picture.
 *
 * @param array $opts  'include_done' => bool (default false: Done cards are
 *                     reported in the column counts but not as projects, since
 *                     nothing about a shipped project is actionable).
 *                     'include_icebox' => bool (default false, for the mirror
 *                     reason: an iced card is one somebody has already decided
 *                     not to work on yet, so every risk it carries is noise. A
 *                     2027 release with no landing page is not falling behind.)
 */
function build_board_snapshot(PDO $pdo, array $config, array $opts = []): array {
    $includeDone   = !empty($opts['include_done']);
    $includeIcebox = !empty($opts['include_icebox']);
    $tz          = new DateTimeZone($config['timezone'] ?? 'America/Chicago');
    $nowDt       = new DateTimeImmutable('now', $tz);
    $now         = $nowDt->getTimestamp();
    $today       = $nowDt->format('Y-m-d');

    $staleDays     = $config['stale_days'] ?? [];
    $releaseSoon   = (int)($config['release_soon_days'] ?? 14);
    $milestoneSoon = (int)($config['milestone_soon_days'] ?? 7);

    // 1. Projects + their Details row. Same LEFT JOIN shape as api/projects.php's
    //    BASE_SELECT, extended with the fields the Definition-of-Done gate needs.
    //    freeOn (sql/038) is probed, as it is there, so an un-migrated database
    //    still answers.
    $freeOnSql = schemaHasColumn($pdo, 'Details', 'freeOn') ? 'd.freeOn' : 'NULL';
    // The product line, for the DOD_REQUIRE_CHANNEL switch (config/dod.php); left
    // out entirely before sql/049 so it can never block there.
    $chanSql = schemaHasColumn($pdo, 'Projects', 'channelID') ? ' p.channelID,' : '';
    // The eCommerce platforms and their links (sql/062), probed the same way.
    $platSql = schemaHasColumn($pdo, 'Details', 'salesPlatforms')
        ? 'd.salesPlatforms, d.amazonLink, d.shopifyLink, d.tptLink,'
        : 'NULL AS salesPlatforms, NULL AS amazonLink, NULL AS shopifyLink, NULL AS tptLink,';
    // Grade every type by the same Definition-of-Done profile the board and
    // the move gate use (ProductTypes.dodProfile, else derived from the name).
    registryLoadDodProfiles($pdo);
    $projects = $pdo->query("
        SELECT p.projectID, p.projectName, p.slug, p.lane, p.status,{$chanSql}
               p.blocked, p.blockedReason, p.releaseDate, p.patreonReleaseDate, p.price, p.landingPage,
               p.dateCreated, p.lastUpdated, p.statusChangedAt,
               d.projectID AS detailsID,
               d.productType, d.theme, d.dropbox, d.listing, d.blurb, d.canva, d.mockUps,
               d.accessCode, d.solutionCode, d.sequenceLink, d.specialPage, d.pinterest, d.blog, d.socialMedia, d.email,
               d.patreonLive, d.isSpecial, d.difficulty, d.patreonListing,
               $platSql
               d.roomNumber, d.betaStartDate, d.betaEndDate, d.earlyReleaseDate, d.earlyReleasePrice, d.accessLiveDate,
               $freeOnSql AS freeOn
        FROM Projects p
        LEFT JOIN Details d ON d.projectID = p.projectID
        ORDER BY p.projectName ASC
    ")->fetchAll();

    // 2. Status transitions, ascending, so each row's segment runs until the
    //    next one (or now). Identical replay to api/metrics.php.
    $history = [];
    foreach ($pdo->query("
        SELECT projectID, fromStatus, toStatus, changedAt
        FROM StatusHistory
        ORDER BY projectID ASC, changedAt ASC, historyID ASC
    ")->fetchAll() as $h) {
        $history[(int)$h['projectID']][] = $h;
    }

    // 3. Milestone dates (Patreon posts, blog, emails …).
    $dates = [];
    foreach ($pdo->query("
        SELECT projectID, dateKey, label, dateValue, notes
        FROM ProjectDates
        ORDER BY projectID ASC, sortOrder ASC, dateValue ASC
    ")->fetchAll() as $d) {
        $dates[(int)$d['projectID']][] = $d;
    }

    // 4. Open to-dos per project. A project with no ProjectTodos rows at all has
    //    every template to-do outstanding, so LEFT JOIN from Todos, not from
    //    ProjectTodos — the same logic api/project-todos.php uses per project.
    //    A to-do linked to a project field (sql/046) is done while that field
    //    is filled, so it is dropped here exactly as api/project-todos.php
    //    reports it — through the same lib/todo-fields.php check, asked once
    //    per project that has an open linked to-do.
    $linkSql = schemaHasColumn($pdo, 'Todos', 'linkedField') ? 't.linkedField' : 'NULL';
    $openTodos = $pdo->query("
        SELECT p.projectID, t.todoText, $linkSql AS linkedField
        FROM Projects p
        CROSS JOIN Todos t
        LEFT JOIN ProjectTodos pt ON pt.projectID = p.projectID AND pt.todoID = t.todoID
        WHERE IFNULL(pt.completed, 0) = 0
        ORDER BY p.projectID ASC, t.sortOrder ASC, t.createdAt ASC
    ")->fetchAll();

    $linkedKeys = [];
    foreach ($openTodos as $t) {
        if ($t['linkedField'] !== null) $linkedKeys[(int)$t['projectID']][] = $t['linkedField'];
    }
    $linkedFilled = [];
    foreach ($linkedKeys as $pid => $keys) {
        $linkedFilled[$pid] = todoLinkedFieldsFilled($pdo, $pid, $keys);
    }

    $todos = [];
    foreach ($openTodos as $t) {
        $pid = (int)$t['projectID'];
        if ($t['linkedField'] !== null && !empty($linkedFilled[$pid][$t['linkedField']])) continue;
        $todos[$pid][] = $t['todoText'];
    }

    // 5. Action items from the SEPARATE Priorities DB, keyed by category = project
    //    name (see api/project-action-items.php). Best-effort in exactly the way
    //    the rest of the app treats that database: an outage degrades the answer,
    //    it never fails the request.
    $actionItems     = [];
    $actionItemsNote = null;
    try {
        foreach (linkedDb('priorities')->query("
            SELECT c.category AS category, p.item AS title
            FROM Priorities p
            JOIN Categories c ON c.categoryID = p.categoryID
            WHERE p.isCompleted = FALSE
            ORDER BY p.itemOrder ASC, p.priorityID ASC
        ")->fetchAll() as $a) {
            $actionItems[$a['category']][] = $a['title'];
        }
    } catch (Throwable $e) {
        $actionItemsNote = 'Priorities database unreachable — marketing action items are omitted from this snapshot.';
    }

    // ── Per-project analysis ────────────────────────────────────────────────
    $out        = [];
    $columns    = [ICEBOX_STATUS => 0, 'Backlog' => 0, 'Next' => 0, 'In Progress' => 0, 'Review' => 0, 'Done' => 0];
    $lanes      = [];
    $leadTimes  = [];

    foreach ($projects as $p) {
        $pid    = (int)$p['projectID'];
        $status = $p['status'] ?? 'Backlog';

        // Column + lane tallies count EVERY project, Done included — the board's
        // shape is part of the answer even when Done cards are filtered out below.
        $columns[$status] = ($columns[$status] ?? 0) + 1;
        $laneKey = ($p['lane'] !== null && trim((string)$p['lane']) !== '') ? $p['lane'] : 'Unassigned';
        $lanes[$laneKey] = ($lanes[$laneKey] ?? 0) + 1;

        // Replay the transitions for time-in-column and lead time.
        $rows      = $history[$pid] ?? [];
        $perStatus = [];
        $firstNext = null;
        $firstDone = null;
        $enteredAt = null;
        $count     = count($rows);
        for ($i = 0; $i < $count; $i++) {
            $enter = strtotime($rows[$i]['changedAt']);
            $to    = $rows[$i]['toStatus'];
            $end   = ($i + 1 < $count) ? strtotime($rows[$i + 1]['changedAt']) : $now;
            $perStatus[$to] = ($perStatus[$to] ?? 0) + max(0, $end - $enter);
            if ($to === 'Next' && $firstNext === null) $firstNext = $enter;
            if ($to === 'Done' && $firstDone === null) $firstDone = $enter;
            $enteredAt = $enter;
        }
        // No history at all (pre-migration rows) → fall back the same way the
        // board's age pill does.
        if ($enteredAt === null) {
            $enteredAt = strtotime($p['statusChangedAt'] ?? $p['lastUpdated'] ?? $p['dateCreated']);
        }
        $daysInStatus = insight_days(max(0, $now - $enteredAt));

        $leadTimeDays = null;
        if ($firstDone !== null) {
            $start = $firstNext ?? (isset($rows[0]) ? strtotime($rows[0]['changedAt']) : null);
            if ($start !== null && $firstDone >= $start) {
                $leadTimeDays = insight_days($firstDone - $start);
                $leadTimes[]  = $leadTimeDays;
            }
        }

        // Definition of Done, evaluated with the SAME rules api/projects.php
        // enforces on a move — so "missing" here is exactly what would block the
        // card, not a second opinion.
        $projFields = [
            'releaseDate'        => $p['releaseDate'],
            'patreonReleaseDate' => $p['patreonReleaseDate'],
            'price'              => $p['price'],
            'landingPage'        => $p['landingPage'],
        ] + (array_key_exists('channelID', $p) ? ['channelID' => $p['channelID']] : []);
        // No $ctx: the vault check is one query against a SECOND database, and
        // this walks the WHOLE board. Absent means "not asked", which never
        // blocks — so the connector can under-report a 'Puzzle vault' gap that
        // api/projects.php would catch on the actual move. That is the right
        // trade for a read-only snapshot; it is never the thing enforcing it.
        // A missing Details row and an all-empty one are different things to the
        // DoD rules, so key off whether the LEFT JOIN actually matched.
        $details = $p['detailsID'] !== null ? $p : null;
        // `today` so the escape room's date gates are graded against the same
        // day this snapshot reports as its own.
        $missingReview = dodMissing('Review', $projFields, $details, ['today' => $today]);
        $missingDone   = dodMissing('Done',   $projFields, $details, ['today' => $today]);

        // ── Risks ───────────────────────────────────────────────────────────
        $risks   = [];
        $addRisk = function (string $code, string $message, array $extra = []) use (&$risks) {
            $risks[] = ['code' => $code, 'weight' => RISK_WEIGHTS[$code] ?? 0, 'message' => $message] + $extra;
        };

        // An escape room (or another own-site product: Calculator, Licence) is
        // never on Etsy (sql/035): the date it can be late against is its
        // ACCESS LIVE date, which is also what its Done gate and its archiving
        // measure from. Every other type keeps the Etsy date.
        $isRoom      = isOffEtsyType($p['productType'] ?? null);
        $releaseOn   = $isRoom ? ($p['accessLiveDate'] ?? null) : ($p['releaseDate'] ?? null);
        $releaseWord = $isRoom ? 'Access live date' : 'Etsy release date';

        $daysToRelease = null;
        if (!empty($releaseOn)) {
            $daysToRelease = insight_day_diff($today, substr((string)$releaseOn, 0, 10));
        }

        if ($status !== 'Done') {
            if ($daysToRelease !== null && $daysToRelease < 0) {
                $addRisk('release_overdue', sprintf(
                    '%s was %s (%d day%s ago) and the card is still in %s.',
                    $releaseWord, substr((string)$releaseOn, 0, 10), abs($daysToRelease), abs($daysToRelease) === 1 ? '' : 's', $status
                ));
            } elseif ($daysToRelease !== null && $daysToRelease <= $releaseSoon && $missingDone) {
                $addRisk('release_soon_not_ready', sprintf(
                    'Releases in %d day%s but %d Definition-of-Done item%s still missing: %s.',
                    $daysToRelease, $daysToRelease === 1 ? '' : 's',
                    count($missingDone), count($missingDone) === 1 ? ' is' : 's are',
                    implode(', ', $missingDone)
                ), ['missing' => $missingDone]);
            }

            if ((int)$p['blocked'] === 1) {
                $code   = insight_in_flight($status) ? 'blocked_in_flight' : 'blocked';
                $reason = trim((string)$p['blockedReason']);
                $addRisk($code, 'Blocked' . ($reason !== '' ? ': ' . rtrim($reason, '.') . '.' : '.')
                    . ($code === 'blocked_in_flight' ? ' It is holding a WIP slot while blocked.' : ''));
            }

            // A free gift requires no fields, a release date included.
            if (insight_in_flight($status) && $daysToRelease === null && !isFreeGift($p)) {
                $addRisk('in_flight_no_release', "In $status with no " . strtolower($releaseWord) . " set, so there is nothing to be late against.");
            }
        }

        // Stuck: dwell past this column's threshold.
        $threshold = $staleDays[$status] ?? null;
        $stuck     = $threshold !== null && $daysInStatus >= $threshold;
        if ($stuck) {
            $addRisk('stuck', sprintf(
                'Sitting in %s for %d days (threshold %d).', $status, $daysInStatus, $threshold
            ));
        }

        // Overdue / upcoming milestones.
        $overdueDates  = [];
        $upcomingDates = [];
        foreach ($dates[$pid] ?? [] as $d) {
            $dv   = substr((string)$d['dateValue'], 0, 10);
            $diff = insight_day_diff($today, $dv);
            $entry = ['key' => $d['dateKey'], 'label' => $d['label'], 'date' => $dv, 'daysAway' => $diff];
            if ($diff < 0) {
                if ($status !== 'Done') $overdueDates[] = $entry;
            } elseif ($diff <= $milestoneSoon) {
                $upcomingDates[] = $entry;
            }
        }
        if ($overdueDates) {
            $labels = array_map(fn($d) => $d['label'] . ' (' . $d['date'] . ')', $overdueDates);
            $addRisk('milestone_overdue', 'Marketing milestone' . (count($overdueDates) === 1 ? '' : 's')
                . ' past due: ' . implode(', ', $labels) . '.');
        }

        // The grid's own "!" badge, recomputed here so the connector agrees with
        // what the web UI shows: dodRecordIncomplete() in config/dod.php, the
        // PHP twin of dodIncompleteCaseSql() that api/projects.php runs.
        $incomplete = dodRecordIncomplete($p);
        if ($incomplete && $status !== 'Done') {
            $addRisk('incomplete_record', 'Project record is incomplete (the grid shows a "!" badge for it).');
        }

        $riskScore = array_sum(array_column($risks, 'weight'));

        $record = [
            'projectID'      => $pid,
            'projectName'    => $p['projectName'],
            'slug'           => $p['slug'],
            'lane'           => $laneKey,
            'status'         => $status,
            'productType'    => $p['productType'],
            'blocked'        => (int)$p['blocked'] === 1,
            'blockedReason'  => $p['blockedReason'],
            'releaseDate'    => $p['releaseDate'] ? substr((string)$p['releaseDate'], 0, 10) : null,
            'daysToRelease'  => $daysToRelease,
            'price'          => $p['price'],
            'landingPage'    => $p['landingPage'],
            'enteredStatusAt'=> date('Y-m-d', $enteredAt),
            'daysInStatus'   => $daysInStatus,
            'stuck'          => $stuck,
            'stuckAfterDays' => $threshold,
            'daysInProgress' => isset($perStatus['In Progress']) ? insight_days($perStatus['In Progress']) : 0,
            'daysInReview'   => isset($perStatus['Review']) ? insight_days($perStatus['Review']) : 0,
            'leadTimeDays'   => $leadTimeDays,
            'missingForReview' => $missingReview,
            'missingForDone'   => $missingDone,
            'openTodos'        => $todos[$pid] ?? [],
            'openActionItems'  => $actionItems[$p['projectName']] ?? [],
            'overdueDates'     => $overdueDates,
            'upcomingDates'    => $upcomingDates,
            'risks'            => $risks,
            'riskScore'        => $riskScore,
        ];

        // Dropped from the project list for the same reason Done cards are —
        // nothing about it is actionable — but still counted in $columns above,
        // so the snapshot can say how much is parked without listing it all.
        $parked = ($status === ICEBOX_STATUS);

        if (($status !== 'Done' || $includeDone) && (!$parked || $includeIcebox)) {
            $out[] = $record;
        }
    }

    // Highest risk first; ties broken by the nearest release date, then name, so
    // the ordering is stable between calls.
    usort($out, function ($a, $b) {
        if ($a['riskScore'] !== $b['riskScore']) return $b['riskScore'] <=> $a['riskScore'];
        $ad = $a['daysToRelease'] ?? PHP_INT_MAX;
        $bd = $b['daysToRelease'] ?? PHP_INT_MAX;
        if ($ad !== $bd) return $ad <=> $bd;
        return strcasecmp($a['projectName'], $b['projectName']);
    });

    $wipUsed = $columns['In Progress'] ?? 0;

    $snapshot = [
        'generatedAt' => $nowDt->format('Y-m-d H:i:s T'),
        'today'       => $today,
        'board' => [
            'columns'      => $columns,
            'lanes'        => $lanes,
            'wipLimit'     => WIP_LIMIT_FOR_INSIGHTS,
            'wipUsed'      => $wipUsed,
            'wipRoom'      => max(0, WIP_LIMIT_FOR_INSIGHTS - $wipUsed),
            'atWipLimit'   => $wipUsed >= WIP_LIMIT_FOR_INSIGHTS,
        ],
        'thresholds' => [
            'staleDays'         => $staleDays,
            'releaseSoonDays'   => $releaseSoon,
            'milestoneSoonDays' => $milestoneSoon,
        ],
        'summary' => [
            'activeProjects'  => count($out),
            'atRisk'          => count(array_filter($out, fn($r) => $r['riskScore'] > 0)),
            'stuck'           => count(array_filter($out, fn($r) => $r['stuck'])),
            'blocked'         => count(array_filter($out, fn($r) => $r['blocked'])),
            'overdueRelease'  => count(array_filter($out, fn($r) => $r['daysToRelease'] !== null && $r['daysToRelease'] < 0)),
            'avgLeadTimeDays' => $leadTimes ? (int)round(array_sum($leadTimes) / count($leadTimes)) : null,
        ],
        'projects' => $out,
    ];

    if ($actionItemsNote !== null) {
        $snapshot['notes'] = [$actionItemsNote];
    }

    return $snapshot;
}

/** Turn a bare Definition-of-Done list into readable next steps. */
function insight_missing_steps(array $missing): array {
    return array_map(fn($m) => 'Missing: ' . $m, $missing);
}

// ── Recommendations ──────────────────────────────────────────────────────────

/**
 * "What should I work on next?", as a ranked, explained list.
 *
 * The ordering encodes how a Kanban board is meant to be worked: finish and
 * unblock what is already in flight BEFORE pulling anything new, and only pull
 * from Next when there is genuine WIP room. Each entry says what to do, why it
 * ranks where it does, and the concrete steps — so the answer is checkable
 * rather than a vibe.
 */
function recommend_next_actions(array $snapshot, int $limit = 5): array {
    $recs = [];

    foreach ($snapshot['projects'] as $p) {
        $status = $p['status'];
        $steps  = [];
        $action = null;
        $why    = null;
        $rank   = null;   // lower sorts first

        // 1. Blocked while holding a WIP slot — nothing else can start until
        //    this clears, so it outranks everything.
        if ($p['blocked'] && insight_in_flight($status)) {
            $rank   = 10;
            $action = 'Unblock';
            $why    = 'Blocked in ' . $status . ' — it is holding one of the ' . $snapshot['board']['wipLimit']
                    . ' WIP slots and cannot advance until the block clears.';
            $steps[] = $p['blockedReason'] ? 'Resolve: ' . $p['blockedReason'] : 'Record or resolve the blocking reason.';
        }
        // 2. Past its release date and not shipped — already late.
        elseif ($p['daysToRelease'] !== null && $p['daysToRelease'] < 0) {
            $rank   = 20;
            $action = 'Ship or reschedule';
            $why    = 'Etsy release date passed ' . abs($p['daysToRelease']) . ' day(s) ago and the card is in ' . $status . '.';
            $steps  = $p['missingForDone']
                ? insight_missing_steps($p['missingForDone'])
                : ['Everything the Definition of Done requires is in place — move the card to Done.'];
        }
        // 3. In Review — the shortest distance to shipped.
        elseif ($status === 'Review') {
            $rank   = 30;
            $action = $p['missingForDone'] ? 'Close out the last gaps' : 'Move to Done';
            $why    = $p['missingForDone']
                ? 'In Review with ' . count($p['missingForDone']) . ' item(s) left before it can move to Done.'
                : 'In Review with every Definition-of-Done requirement met.';
            $steps  = $p['missingForDone'] ? insight_missing_steps($p['missingForDone']) : ['Move the card to Done.'];
        }
        // 4. In Progress, ordered by release urgency and dwell.
        elseif ($status === 'In Progress') {
            $rank   = 40;
            $action = $p['missingForReview'] ? 'Finish the work' : 'Move to Review';
            $why    = $p['daysToRelease'] !== null
                ? 'In Progress with ' . $p['daysToRelease'] . ' day(s) to its Etsy release date.'
                : 'In Progress for ' . $p['daysInStatus'] . ' day(s).';
            $steps  = $p['missingForReview'] ? insight_missing_steps($p['missingForReview']) : ['Ready for Review — move the card.'];
        }
        // 5. Only pull something new when a WIP slot is genuinely free.
        elseif ($status === 'Next' && $snapshot['board']['wipRoom'] > 0) {
            $rank   = 50;
            $action = 'Pull into In Progress';
            $why    = $snapshot['board']['wipRoom'] . ' WIP slot(s) free, and this is the most urgent card in Next.';
            // The DoD gaps aren't blocking the pull — they're what this card will
            // need before it can reach Review, so list them as the work ahead.
            $steps  = array_merge(['Start the build.'], insight_missing_steps($p['missingForReview']));
        }
        // 6. Backlog card with an imminent release date — it should not still be
        //    sitting there.
        elseif ($status === 'Backlog' && $p['daysToRelease'] !== null
                && $p['daysToRelease'] <= $snapshot['thresholds']['releaseSoonDays']) {
            $rank   = 60;
            $action = 'Promote out of Backlog';
            $why    = 'Releases in ' . $p['daysToRelease'] . ' day(s) but is still in Backlog.';
            $steps  = ['Move to Next (or In Progress if a WIP slot is free).'];
        }

        if ($rank === null) continue;

        // Open to-dos and Priorities action items are the concrete "and then what"
        // once the Definition-of-Done gaps are listed. Capped so one project with
        // a long checklist can't drown the answer.
        foreach (array_slice($p['openTodos'], 0, 3) as $t)       { $steps[] = 'To-do: ' . $t; }
        foreach (array_slice($p['openActionItems'], 0, 3) as $a) { $steps[] = 'Action item: ' . $a; }
        foreach ($p['overdueDates'] as $d) {
            $steps[] = 'Overdue milestone: ' . $d['label'] . ' (' . $d['date'] . ', ' . abs($d['daysAway']) . ' day(s) late)';
        }

        $recs[] = [
            'projectID'     => $p['projectID'],
            'projectName'   => $p['projectName'],
            'status'        => $status,
            'lane'          => $p['lane'],
            'action'        => $action,
            'why'           => $why,
            'nextSteps'     => $steps,
            'releaseDate'   => $p['releaseDate'],
            'daysToRelease' => $p['daysToRelease'],
            'daysInStatus'  => $p['daysInStatus'],
            '_rank'         => $rank,
            '_risk'         => $p['riskScore'],
        ];
    }

    // Within a tier, the riskiest card wins; then the nearest release date; then
    // the longest-sitting card, so nothing can be starved forever.
    usort($recs, function ($a, $b) {
        if ($a['_rank'] !== $b['_rank']) return $a['_rank'] <=> $b['_rank'];
        if ($a['_risk'] !== $b['_risk']) return $b['_risk'] <=> $a['_risk'];
        $ad = $a['daysToRelease'] ?? PHP_INT_MAX;
        $bd = $b['daysToRelease'] ?? PHP_INT_MAX;
        if ($ad !== $bd) return $ad <=> $bd;
        return $b['daysInStatus'] <=> $a['daysInStatus'];
    });

    $recs = array_slice($recs, 0, $limit);
    foreach ($recs as $i => &$r) {
        $r['rank'] = $i + 1;
        unset($r['_rank'], $r['_risk']);
    }
    unset($r);

    return $recs;
}

/** Only the projects carrying at least one risk, most at-risk first. */
function projects_at_risk(array $snapshot): array {
    return array_values(array_filter($snapshot['projects'], fn($p) => $p['riskScore'] > 0));
}

/** Only the projects past their column's dwell threshold, longest-sitting first. */
function projects_stuck(array $snapshot): array {
    $stuck = array_values(array_filter($snapshot['projects'], fn($p) => $p['stuck']));
    usort($stuck, fn($a, $b) => $b['daysInStatus'] <=> $a['daysInStatus']);
    return $stuck;
}

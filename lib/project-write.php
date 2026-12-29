<?php
// ============================================================
// Project Tracker — the WRITE path, shared by the form and the MCP connector.
//
// WHY THIS FILE EXISTS: api/projects.php used to hold the whole write path
// inline — the WIP limit, the Definition-of-Done gate, the history inserts and
// the reschedule. That was fine while a form save was the only way a project
// could change. mcp.php can now move a release date, a column and the blocked
// flag, and a second copy of any of those rules is a board that enforces one
// thing when you drag a card and another when you ask Claude to move it.
//
// So the rules live here ONCE and both callers require this file. Every
// function below is still the same code api/projects.php ran before; it moved,
// it was not rewritten.
//
// WHAT IS DELIBERATELY *NOT* HERE: a general-purpose "update project" function.
// The MCP writes are three narrow operations (dates, column, blocked flag),
// each doing one job, for the same reason Priorities' reschedule_* tools are
// narrow — CRUD-by-AI is exactly what makes a board untrustworthy. Price,
// listing, blurb and the DoD flags stay form-only: they feed Etsy revenue
// attribution, the Definition of Done and the puzzle shelf, so a wrong edit
// there costs more than it saves.
//
// Callers pass $pdo (the main tracker DB) — nothing here opens a connection.
// ============================================================

require_once __DIR__ . '/../config/errors.php';       // errorDetail()
require_once __DIR__ . '/../config/dod.php';          // dodMissing(), kanbanOrder()
require_once __DIR__ . '/schema.php';                 // schemaHasColumn()
require_once __DIR__ . '/project-dates.php';          // shiftProjectDates() / shiftActionItemDueDates()
require_once __DIR__ . '/puzzle-vault.php';           // puzzleVaultComplete()
require_once __DIR__ . '/reveal.php';                 // revealDodState()
require_once __DIR__ . '/blog-link.php';              // blogSyncProject()
require_once __DIR__ . '/launch-posts.php';           // launchPostsMove()
require_once __DIR__ . '/registry.php';               // registryLoadDodProfiles(), isOffEtsyType()

// Kanban WIP limit: at most this many projects may sit in "In Progress" at once,
// shared across the whole board. Enforced on every write that sets that status,
// from either surface. AUTHORITATIVE — js/board.js and lib/insights.php mirror
// it (see CLAUDE.md); it moved here from api/projects.php when mcp.php became a
// second writer, so that there is still exactly one server-side copy.
const WIP_LIMIT = 3;

// The valid Kanban columns, in board order. KANBAN_ORDER in config/dod.php is
// the same list keyed by name; this is the ordered form the MCP tool's error
// message and parameter validation need.
//
// 'Icebox' is in the list because it is a legal place to move a card TO, but it
// is not drawn on the board — js/board.js renders COLUMNS, which starts at
// Backlog, and api/projects.php filters iced cards out of the list both the
// board and the grid read. It is a status you move through, not a column you
// look at.
const KANBAN_STATUSES = ['Icebox', 'Backlog', 'Next', 'In Progress', 'Review', 'Done'];

// Who made a change, as written to the three history tables' changedBy column
// (sql/032-034). The SURFACE, never the person — same pattern as addedBy /
// checkedBy in the Priorities schema.
const CHANGED_BY_ADMIN     = 'admin';       // a form save or a board drag
const CHANGED_BY_AI        = 'AI';          // an MCP write tool
const CHANGED_BY_AI_FORCED = 'AI-forced';   // an MCP move that bypassed the gate
const CHANGED_BY_ADMIN_FORCED = 'admin-forced'; // the form's Archive: Done without the DoD

// ── Archive now (sql/070) ────────────────────────────────────────────────────
// Projects.archivedAt takes a Done card off the grid and board at once (the
// form's Archive option). Set by that save, cleared whenever the card leaves
// Done. Probed, so a database without sql/070 just skips it.
function projectSetArchived(PDO $pdo, int $projectId, bool $archived): void {
    if (!schemaHasColumn($pdo, 'Projects', 'archivedAt')) return;
    if ($archived) {
        $pdo->prepare('UPDATE Projects SET archivedAt = COALESCE(archivedAt, ?) WHERE projectID = ?')
            ->execute([date('Y-m-d H:i:s'), $projectId]);
    } else {
        $pdo->prepare('UPDATE Projects SET archivedAt = NULL WHERE projectID = ? AND archivedAt IS NOT NULL')
            ->execute([$projectId]);
    }
}

/**
 * Archive closes the project's plan: every INCOMPLETE action item in the
 * Priorities DB whose category is the project's name (the same match
 * api/project-action-items.php uses) is marked complete, with checkedBy
 * 'Project Tracker (archived)' where that column exists. Several names may be
 * passed (a save that renames the project and archives it at once).
 * Best-effort, like shiftActionItemDueDates(): never throws; returns
 * ['completed' => n, 'warning' => ?string].
 */
function completeProjectActionItems(array $projectNames): array {
    $names = array_values(array_unique(array_filter(array_map(fn($n) => trim((string) $n), $projectNames))));
    if (!$names) return ['completed' => 0, 'warning' => null];
    try {
        $p = linkedDb('priorities');
        $hasChecked = (bool) $p->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Priorities' AND COLUMN_NAME = 'checkedBy'")->fetchColumn();
        $in  = implode(',', array_fill(0, count($names), '?'));
        $upd = $p->prepare('UPDATE Priorities p JOIN Categories c ON c.categoryID = p.categoryID
                               SET p.isCompleted = 1' . ($hasChecked ? ", p.checkedBy = 'Project Tracker (archived)'" : '') . "
                             WHERE c.category IN ($in) AND p.isCompleted = 0");
        $upd->execute($names);
        return ['completed' => $upd->rowCount(), 'warning' => null];
    } catch (Throwable $e) {
        error_log('completeProjectActionItems: ' . $e->getMessage());
        return ['completed' => 0, 'warning' => 'Archived, but the action items in Priorities could not be marked done: '
            . (linkedDbConfigured('priorities') ? 'the Priorities database could not be reached.' : 'config/db.php has no Priorities settings.')];
    }
}

// ── WIP ──────────────────────────────────────────────────────────────────────

// Count projects currently in "In Progress", optionally excluding one project
// (used on update so a card already In Progress doesn't count against itself).
function inProgressCount(PDO $pdo, ?int $excludeId = null): int {
    if ($excludeId !== null) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM Projects WHERE status = 'In Progress' AND projectID <> ?");
        $s->execute([$excludeId]);
    } else {
        $s = $pdo->query("SELECT COUNT(*) FROM Projects WHERE status = 'In Progress'");
    }
    return (int)$s->fetchColumn();
}

// ── History ──────────────────────────────────────────────────────────────────
//
// The three log* functions below are the ONLY writers of the history tables.
// Each takes $by so the row records which surface made the change.
//
// changedBy is probed rather than assumed: deploys here are files first, SQL
// second (see CLAUDE.md), so the new code will meet the old schema at least
// once on every host. Naming the column in an INSERT before sql/032-034 have
// run would fail the whole statement with "Unknown column" and lose a history
// row over a bookkeeping field — so when it is missing the insert simply omits
// it and the write still lands. Probed once per table per request.

function historyHasChangedBy(PDO $pdo, string $table): bool {
    static $cache = [];
    if (!array_key_exists($table, $cache)) {
        try {
            $cache[$table] = schemaHasColumn($pdo, $table, 'changedBy');
        } catch (PDOException $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

/** Log a status transition (drives the cycle/lead-time metrics). */
function logStatusChange(PDO $pdo, int $projectId, ?string $from, string $to, string $at, string $by): void {
    if (historyHasChangedBy($pdo, 'StatusHistory')) {
        $pdo->prepare('INSERT INTO StatusHistory (projectID, fromStatus, toStatus, changedAt, changedBy) VALUES (?, ?, ?, ?, ?)')
            ->execute([$projectId, $from, $to, $at, $by]);
        return;
    }
    $pdo->prepare('INSERT INTO StatusHistory (projectID, fromStatus, toStatus, changedAt) VALUES (?, ?, ?, ?)')
        ->execute([$projectId, $from, $to, $at]);
}

/** Log a release-date change (covers set, clear, and reschedule). */
function logReleaseDateChange(PDO $pdo, int $projectId, ?string $old, ?string $new, string $by): void {
    if (historyHasChangedBy($pdo, 'ReleaseDateHistory')) {
        $pdo->prepare('INSERT INTO ReleaseDateHistory (projectID, oldDate, newDate, changedBy) VALUES (?, ?, ?, ?)')
            ->execute([$projectId, $old, $new, $by]);
        return;
    }
    $pdo->prepare('INSERT INTO ReleaseDateHistory (projectID, oldDate, newDate) VALUES (?, ?, ?)')
        ->execute([$projectId, $old, $new]);
}

// ── Escape rooms never have an Etsy release date ─────────────────────────────
//
// A room is never sold on Etsy, so it can have no Etsy release date and no
// Etsy revenue. That is not just a hidden field: Projects.releaseDate is what
// api/released-projects.php hands Metrics as the list of things Etsy revenue
// can be filed under, so a stray date on a room would offer it there. Every
// writer of that column therefore goes through the rule below — the form's
// project PUT, the Details save that sets the type (which covers a new
// project, whose type arrives after its row), and the MCP set_release_date
// tool. See docs/DOD-Escape-Room.md.
//
// The same holds for every product sold from its OWN site rather than Etsy:
// the escape_room and own_site Definition-of-Done profiles (Escape Room,
// Calculator, Licence, or any type given one of those profiles under
// Registry > Product Types). The function keeps its old name because every
// caller means exactly that: "never on Etsy".

/** Is this project (by its SAVED Details row) sold off Etsy — an escape room or other own-site product? */
function projectIsEscapeRoom(PDO $pdo, int $projectId): bool {
    $stmt = $pdo->prepare('SELECT productType FROM Details WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $type = $stmt->fetchColumn();
    if ($type === false) return false;
    registryLoadDodProfiles($pdo);
    return isOffEtsyType((string)$type);
}

/**
 * Clear an escape room's Etsy release date if one is stored, logging the
 * change like any other. Returns true when something was cleared.
 */
function clearEscapeRoomEtsyDate(PDO $pdo, int $projectId, string $by): bool {
    $stmt = $pdo->prepare('SELECT releaseDate FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $old = $stmt->fetchColumn();
    if ($old === false || $old === null || trim((string)$old) === '') return false;

    $pdo->prepare('UPDATE Projects SET releaseDate = NULL WHERE projectID = ?')->execute([$projectId]);
    logReleaseDateChange($pdo, $projectId, substr((string)$old, 0, 10), null, $by);
    return true;
}

/** Log a price change (covers set, clear, and re-price). */
function logPriceChange(PDO $pdo, int $projectId, ?string $old, ?string $new, string $by): void {
    if (historyHasChangedBy($pdo, 'PriceHistory')) {
        $pdo->prepare('INSERT INTO PriceHistory (projectID, oldPrice, newPrice, changedBy) VALUES (?, ?, ?, ?)')
            ->execute([$projectId, $old, $new, $by]);
        return;
    }
    $pdo->prepare('INSERT INTO PriceHistory (projectID, oldPrice, newPrice) VALUES (?, ?, ?)')
        ->execute([$projectId, $old, $new]);
}

// ── The Definition-of-Done gate ──────────────────────────────────────────────

/**
 * What is still missing before this project may enter $target, using the
 * project fields supplied plus the PERSISTED Details row.
 *
 * $projectFields carries releaseDate / patreonReleaseDate / price / landingPage
 * as they will stand AFTER the write, so a save that supplies a missing value
 * and moves the card in one request passes on its own new data.
 *
 * The elimination-puzzle vault check lives in a SECOND database, so it is
 * passed into dodMissing() as context rather than looked up there — and it is
 * asked for only when the type needs it, so an ordinary save never touches the
 * Puzzles DB. A null answer ("could not ask") is omitted, and absent never
 * blocks: an outage over there must not freeze this board.
 */
function projectDodMissing(PDO $pdo, int $projectId, string $target, array $projectFields): array {
    // SELECT *, not a column list: the escape room's rules read six more
    // columns (sql/035), and a named list would turn "that migration hasn't been
    // run yet" into a fatal error on EVERY move for every type. With * a missing
    // column is just an absent key, which only an escape room's gate notices.
    $dStmt = $pdo->prepare('SELECT * FROM Details WHERE projectID = ?');
    $dStmt->execute([$projectId]);
    $details = $dStmt->fetch() ?: null;

    registryLoadDodProfiles($pdo);
    $ctx = [];
    if (dodProfileFor($details['productType'] ?? null) === 'elimination_puzzle') {
        $vault = puzzleVaultComplete($pdo, $projectId);
        if ($vault !== null) $ctx['puzzleVault'] = $vault;
    }
    // An Online Puzzle's playable case and card on the Puzzle Desk: the same
    // arrangement, asked only for that type (lib/puzzle-desk.php).
    if (isDeskType($details['productType'] ?? null)) {
        require_once __DIR__ . '/puzzle-desk.php';
        $ctx += deskDodContext($pdo, $projectId);
    }
    // Reveal is an optional add-on for a Printable Mystery and never part of
    // the Definition of Done, so Reveal's database is not asked here.

    return dodMissing($target, $projectFields, $details, $ctx);
}

// ── Reschedule ───────────────────────────────────────────────────────────────

/**
 * Drag the plan along with the dates.
 *
 * A release date never moves alone. Every Important Dates milestone was
 * scheduled relative to one of the two dates (sql/030 stores which, and by how
 * many days), and every open action item in the Priorities app is a task off
 * the same launch playbook. Moving the date and leaving those behind is what
 * turns one edit into a correction pass across three apps — or, more often, a
 * plan that quietly goes stale.
 *
 * NEVER throws: the project row is already updated by the time this runs, and
 * losing a correct save over a bookkeeping follow-up is the worse trade. Both
 * failures come back as `warnings` for the caller to report.
 */
function rescheduleProjectPlan(PDO $pdo, int $projectId, string $projectName, array $oldAnchors, array $newAnchors): array {
    $reschedule = ['datesShifted' => [], 'actionItemsShifted' => 0, 'warnings' => []];
    if ($oldAnchors === $newAnchors) return $reschedule;

    try {
        $reschedule['datesShifted'] = shiftProjectDates($pdo, $projectId, $oldAnchors, $newAnchors);
    } catch (PDOException $e) {
        $reschedule['warnings'][] = 'The important dates could not be rescheduled: ' . errorDetail($e);
    }

    // The Priorities app is a SECOND DATABASE, so this is best-effort in the
    // same way api/marketing-sync.php is: a warning, never a failure.
    //
    // Those rows carry a due date and nothing else — no anchor, no way to tell
    // a Patreon task from an Etsy one — so they move as a BLOCK by a single
    // delta. The ETSY delta is preferred, because the playbook they came from
    // counts down to the Etsy launch; a slip that moved only the Patreon date
    // falls back on the Patreon delta, so the plan still follows the product
    // rather than being left behind on a technicality.
    $shift = dateOffsetDays($oldAnchors[DATE_ANCHOR_ETSY] ?? null, $newAnchors[DATE_ANCHOR_ETSY] ?? null);
    if ($shift === null || $shift === 0) {
        $shift = dateOffsetDays($oldAnchors[DATE_ANCHOR_PATREON] ?? null, $newAnchors[DATE_ANCHOR_PATREON] ?? null);
    }
    if ($shift !== null && $shift !== 0) {
        try {
            $reschedule['actionItemsShifted'] = shiftActionItemDueDates($projectName, $shift);
        } catch (PDOException $e) {
            $reschedule['warnings'][] = 'The action items in Priorities could not be rescheduled: ' . errorDetail($e);
        }
    }

    // The project's blog post follows its `blog_tips_post` date, just moved
    // above. A third server, so best-effort like Priorities; blogSyncProject()
    // never throws, and a project with no blog post is a no-op.
    $blog = blogSyncProject($pdo, $projectId);
    if (!$blog['ok']) {
        $reschedule['warnings'][] = 'The blog post could not be rescheduled: ' . $blog['error'];
    } elseif ($blog['moved']) {
        $reschedule['blogPostMoved'] = $blog['post']['publishAt'] ?? true;
    }

    // The Instagram launch posts already scheduled in the Content app. Never
    // throws either, and a project with none scheduled is one query.
    $launch = launchPostsMove($pdo, $projectId);
    array_push($reschedule['warnings'], ...$launch['warnings']);
    if ($launch['moved'] || $launch['warnings']) {
        $reschedule['launchPosts'] = ['moved' => $launch['moved'], 'warnings' => $launch['warnings']];
    }
    return $reschedule;
}

/** The two anchor dates of a project row, as plain Y-m-d or null. */
function projectAnchorsFromRow(array $row): array {
    return [
        DATE_ANCHOR_ETSY    => !empty($row['releaseDate'])        ? substr((string)$row['releaseDate'], 0, 10)        : null,
        DATE_ANCHOR_PATREON => !empty($row['patreonReleaseDate']) ? substr((string)$row['patreonReleaseDate'], 0, 10) : null,
    ];
}

// ============================================================
// The three narrow write operations, used by mcp.php.
//
// Each returns a plain array — never throws, never echoes, never sets a status
// code — so the MCP tool can hand it straight back as JSON and the caller sees
// what happened. A refusal carries `ok: false` plus the specific reason;
// a success carries `previous` and `current`, so ANY SINGLE WRITE IS UNDOABLE
// WITH ONE FOLLOW-UP CALL. That is the same guarantee Priorities' reschedule_*
// tools give, and it is what makes these safe to hand to a model at all.
// ============================================================

/** A YYYY-MM-DD string, or null for "clear", or false when it doesn't parse. */
function writeParseDate($value) {
    if ($value === null) return null;
    $v = strtolower(trim((string)$value));
    if ($v === '' || $v === 'none' || $v === 'null' || $v === 'clear') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    // createFromFormat accepts 2026-02-31 and rolls it over, so compare back.
    if (!$d || $d->format('Y-m-d') !== $v) return false;
    return $v;
}

/**
 * Find one project by numeric id, slug, exact name, or partial name — the same
 * lookup get_project uses, with one difference that matters for a WRITE: an
 * AMBIGUOUS partial name is refused with the candidates listed, rather than
 * quietly taking the first match. Reading the wrong project is a confusing
 * answer; writing to the wrong project is a corrupted board.
 */
function findProjectForWrite(PDO $pdo, string $query): array {
    $needle = strtolower(trim($query));
    if ($needle === '') {
        return ['ok' => false, 'error' => 'A project id, slug, or name is required.'];
    }

    $rows = $pdo->query('SELECT projectID, projectName, slug, status, blocked, blockedReason, releaseDate, patreonReleaseDate, price, landingPage, statusChangedAt FROM Projects')->fetchAll();

    foreach ($rows as $r) {
        if ((string)$r['projectID'] === $needle
            || strtolower((string)$r['slug']) === $needle
            || strtolower((string)$r['projectName']) === $needle) {
            return ['ok' => true, 'project' => $r];
        }
    }

    $partial = [];
    foreach ($rows as $r) {
        if (str_contains(strtolower((string)$r['projectName']), $needle)
            || str_contains(strtolower((string)$r['slug']), $needle)) {
            $partial[] = $r;
        }
    }
    if (count($partial) === 1) {
        return ['ok' => true, 'project' => $partial[0]];
    }
    if (count($partial) > 1) {
        return [
            'ok'         => false,
            'error'      => '"' . $query . '" matched ' . count($partial) . ' projects. Name one exactly, or use its id or slug.',
            'candidates' => array_map(fn($p) => [
                'projectID' => (int)$p['projectID'], 'projectName' => $p['projectName'],
                'slug'      => $p['slug'],           'status'      => $p['status'],
            ], $partial),
        ];
    }

    return [
        'ok'         => false,
        'error'      => 'No project matched "' . $query . '".',
        'candidates' => array_map(fn($p) => [
            'projectID' => (int)$p['projectID'], 'projectName' => $p['projectName'],
            'slug'      => $p['slug'],           'status'      => $p['status'],
        ], $rows),
    ];
}

/**
 * TOOL 1 — set or clear the Etsy and/or Patreon release date.
 *
 * Writes the same two columns a form save writes, logs ReleaseDateHistory the
 * same way, and runs the SAME reschedule: the Important Dates milestones move
 * with their anchor and the Priorities action items shift as a block. A date
 * moved from here is therefore indistinguishable from one moved on the form,
 * except that the history row says 'AI'.
 *
 * Deliberately does NOT re-run the Definition-of-Done gate: it changes no
 * column. Clearing a date under a card that is already in Review is exactly
 * what a postponement looks like, and the follow-up move_status back to Backlog
 * is what records the retreat.
 */
function writeSetReleaseDates(PDO $pdo, string $query, $etsy, $patreon, string $by = CHANGED_BY_AI): array {
    $found = findProjectForWrite($pdo, $query);
    if (!$found['ok']) return $found;
    $p  = $found['project'];
    $id = (int)$p['projectID'];

    $setEtsy    = $etsy    !== null;   // null here means "parameter not supplied"
    $setPatreon = $patreon !== null;
    if (!$setEtsy && !$setPatreon) {
        return ['ok' => false, 'error' => 'Nothing to do: supply release_date, patreon_release_date, or both.'];
    }

    // A room has neither date — it is never on Etsy or Patreon. Its schedule
    // (beta window, early release, access live) is edited on the form.
    if (projectIsEscapeRoom($pdo, $id)) {
        return ['ok' => false, 'error' => '"' . $p['projectName'] . '" is sold from its own site (an escape room or similar), so it is never released on Etsy or Patreon '
            . 'and has no release dates to set. Its early release and access live dates are edited on the project form.'];
    }

    $newEtsy    = $setEtsy    ? writeParseDate($etsy)    : (!empty($p['releaseDate'])        ? substr((string)$p['releaseDate'], 0, 10)        : null);
    $newPatreon = $setPatreon ? writeParseDate($patreon) : (!empty($p['patreonReleaseDate']) ? substr((string)$p['patreonReleaseDate'], 0, 10) : null);

    if ($newEtsy === false || $newPatreon === false) {
        return ['ok' => false, 'error' => 'Dates must be YYYY-MM-DD, or "none" to clear.'];
    }

    $oldAnchors = projectAnchorsFromRow($p);
    $newAnchors = [DATE_ANCHOR_ETSY => $newEtsy, DATE_ANCHOR_PATREON => $newPatreon];

    if ($oldAnchors === $newAnchors) {
        return [
            'ok'       => true,
            'changed'  => false,
            'note'     => 'Both dates already had these values — nothing was written.',
            'project'  => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
            'previous' => ['releaseDate' => $oldAnchors[DATE_ANCHOR_ETSY], 'patreonReleaseDate' => $oldAnchors[DATE_ANCHOR_PATREON]],
            'current'  => ['releaseDate' => $newEtsy,                      'patreonReleaseDate' => $newPatreon],
        ];
    }

    try {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE Projects SET releaseDate = ?, patreonReleaseDate = ?, lastUpdated = ? WHERE projectID = ?')
            ->execute([$newEtsy, $newPatreon, $now, $id]);

        // Only the ETSY date has a history table — that is the date the whole
        // board counts down to and the one that slips (see sql/019).
        if ($oldAnchors[DATE_ANCHOR_ETSY] !== $newEtsy) {
            logReleaseDateChange($pdo, $id, $oldAnchors[DATE_ANCHOR_ETSY], $newEtsy, $by);
        }
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'Failed to update the release dates: ' . errorDetail($e)];
    }

    $reschedule = rescheduleProjectPlan($pdo, $id, (string)$p['projectName'], $oldAnchors, $newAnchors);

    return [
        'ok'         => true,
        'changed'    => true,
        'project'    => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
        'previous'   => ['releaseDate' => $oldAnchors[DATE_ANCHOR_ETSY], 'patreonReleaseDate' => $oldAnchors[DATE_ANCHOR_PATREON]],
        'current'    => ['releaseDate' => $newEtsy,                      'patreonReleaseDate' => $newPatreon],
        'changedBy'  => $by,
        'reschedule' => $reschedule,
        'undo'       => 'set_release_date(project: "' . $p['slug'] . '", release_date: "'
                        . ($oldAnchors[DATE_ANCHOR_ETSY] ?? 'none') . '", patreon_release_date: "'
                        . ($oldAnchors[DATE_ANCHOR_PATREON] ?? 'none') . '")',
    ];
}

/**
 * TOOL 2 — move a project's Kanban column.
 *
 * Runs the EXACT same gate a board drag runs, because it runs the same code:
 * the blocked check, config/dod.php's Review/Done rules (with the elimination
 * puzzle's vault context), and the WIP limit. A move that fails the gate writes
 * NOTHING and returns the specific missing fields — the same shape the board's
 * readiness pill and get_at_risk_projects already report.
 *
 * force:true exists for the one legitimate exception the gate was never built
 * for: moving something BACK because a launch was postponed. The DoD gate only
 * makes sense on a forward move, so force bypasses it and the blocked check —
 * and the bypass is logged as 'AI-forced' in StatusHistory so it is visible on
 * audit rather than looking like an ordinary move.
 *
 * force does NOT bypass the WIP limit. That is a capacity rule, not a readiness
 * gate: it says how much work may be in flight at once, and a postponement is
 * never a reason to put a fourth card In Progress.
 */
function writeMoveStatus(PDO $pdo, string $query, string $status, bool $force = false, string $by = CHANGED_BY_AI): array {
    $found = findProjectForWrite($pdo, $query);
    if (!$found['ok']) return $found;
    $p  = $found['project'];
    $id = (int)$p['projectID'];

    $status = trim($status);
    $match  = null;
    foreach (KANBAN_STATUSES as $s) {
        if (strcasecmp($s, $status) === 0) { $match = $s; break; }
    }
    if ($match === null) {
        return ['ok' => false, 'error' => 'Unknown status "' . $status . '". Valid columns: ' . implode(', ', KANBAN_STATUSES) . '.'];
    }
    $status    = $match;
    $oldStatus = (string)($p['status'] ?? 'Backlog');

    if ($status === $oldStatus) {
        return [
            'ok'       => true,
            'changed'  => false,
            'note'     => 'Already in ' . $status . ' — nothing was written.',
            'project'  => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
            'previous' => ['status' => $oldStatus],
            'current'  => ['status' => $status],
        ];
    }

    $movingForward = kanbanOrder($status) > kanbanOrder($oldStatus);

    if (!$force) {
        // A blocked card may not advance until it is unblocked. Unlike the form
        // — which can unblock and move in one save — this tool only moves, so
        // clearing the flag is a separate set_blocked call and the message says so.
        if ((int)$p['blocked'] === 1 && $movingForward) {
            return [
                'ok'      => false,
                'blocked' => true,
                'error'   => 'This card is blocked' . ($p['blockedReason'] ? ': ' . $p['blockedReason'] : '')
                             . '. Clear it with set_blocked first, or pass force: true.',
                'project' => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
            ];
        }

        if ($status === 'Review' || $status === 'Done') {
            $missing = projectDodMissing($pdo, $id, $status, [
                'releaseDate'        => $p['releaseDate'],
                'patreonReleaseDate' => $p['patreonReleaseDate'],
                'price'              => $p['price'],
                'landingPage'        => $p['landingPage'],
            ] + (array_key_exists('channelID', $p) ? ['channelID' => $p['channelID']] : []));
            if ($missing) {
                return [
                    'ok'         => false,
                    'dodBlocked' => true,
                    'error'      => "Can't move to $status — missing: " . implode(', ', $missing) . '.',
                    'missing'    => $missing,
                    'project'    => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
                ];
            }
        }
    }

    // Enforced even under force — see the note above.
    if ($status === 'In Progress' && inProgressCount($pdo, $id) >= WIP_LIMIT) {
        return [
            'ok'       => false,
            'wipLimit' => true,
            'error'    => 'WIP limit reached: only ' . WIP_LIMIT . ' projects can be In Progress at once. Move one out first.',
            'project'  => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
        ];
    }

    // A force flag only actually BYPASSED something when there was a gate to
    // bypass — a forward move, or an entry into Review/Done. Passing force on a
    // plain Backlog→Next move is logged as an ordinary move, because it was one.
    $bypassed  = $force && ($movingForward || $status === 'Review' || $status === 'Done');
    $changedBy = ($by === CHANGED_BY_AI && $bypassed) ? CHANGED_BY_AI_FORCED : $by;

    try {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE Projects SET status = ?, statusChangedAt = ?, lastUpdated = ? WHERE projectID = ?')
            ->execute([$status, $now, $now, $id]);
        logStatusChange($pdo, $id, $oldStatus, $status, $now, $changedBy);
        if ($status !== 'Done') projectSetArchived($pdo, $id, false);
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'Failed to move the project: ' . errorDetail($e)];
    }

    return [
        'ok'        => true,
        'changed'   => true,
        'project'   => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
        'previous'  => ['status' => $oldStatus],
        'current'   => ['status' => $status],
        'forced'    => $bypassed,
        'changedBy' => $changedBy,
        'undo'      => 'move_status(project: "' . $p['slug'] . '", status: "' . $oldStatus . '", force: true)',
    ];
}

/**
 * TOOL 3 — set or clear the blocked flag and its reason.
 *
 * A reason is REQUIRED when blocking. "Blocked" with no reason is the state the
 * board can do least with: it stops the card advancing and tells nobody what
 * would unstick it, and get_at_risk_projects would then report a blocker it
 * cannot describe. Clearing the flag clears the reason with it.
 *
 * There is no history table for this flag, so nothing is logged beyond the row
 * itself — the same as a form save, which is the point.
 */
function writeSetBlocked(PDO $pdo, string $query, bool $blocked, ?string $reason, string $by = CHANGED_BY_AI): array {
    $found = findProjectForWrite($pdo, $query);
    if (!$found['ok']) return $found;
    $p  = $found['project'];
    $id = (int)$p['projectID'];

    $reason = $reason !== null ? trim($reason) : null;
    if ($blocked && ($reason === null || $reason === '')) {
        return ['ok' => false, 'error' => 'A reason is required when blocking a project — it is what tells the board (and the next person) what would unstick it.'];
    }
    if (!$blocked) $reason = null;   // clearing the flag clears the reason with it

    $oldBlocked = (int)$p['blocked'] === 1;
    $oldReason  = ($p['blockedReason'] !== null && $p['blockedReason'] !== '') ? (string)$p['blockedReason'] : null;

    if ($oldBlocked === $blocked && $oldReason === $reason) {
        return [
            'ok'       => true,
            'changed'  => false,
            'note'     => 'Already ' . ($blocked ? 'blocked with that reason' : 'unblocked') . ' — nothing was written.',
            'project'  => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
            'previous' => ['blocked' => $oldBlocked, 'blockedReason' => $oldReason],
            'current'  => ['blocked' => $blocked,    'blockedReason' => $reason],
        ];
    }

    try {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE Projects SET blocked = ?, blockedReason = ?, lastUpdated = ? WHERE projectID = ?')
            ->execute([$blocked ? 1 : 0, $reason, $now, $id]);
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'Failed to update the blocked flag: ' . errorDetail($e)];
    }

    return [
        'ok'        => true,
        'changed'   => true,
        'project'   => ['projectID' => $id, 'projectName' => $p['projectName'], 'slug' => $p['slug']],
        'previous'  => ['blocked' => $oldBlocked, 'blockedReason' => $oldReason],
        'current'   => ['blocked' => $blocked,    'blockedReason' => $reason],
        'changedBy' => $by,
        'undo'      => $oldBlocked
            ? 'set_blocked(project: "' . $p['slug'] . '", blocked: true, reason: "' . (string)$oldReason . '")'
            : 'set_blocked(project: "' . $p['slug'] . '", blocked: false)',
    ];
}

<?php
/**
 * Rescheduling — keeping a project's plan attached to its release dates.
 *
 * A release date slips. When it does, every milestone on the Important Dates
 * card and every open action item in the Priorities app was scheduled relative
 * to it, and all of them are now wrong. This is the one place that moves them.
 *
 * THE MODEL. A milestone stores an ANCHOR (which release date it hangs off) and
 * an OFFSET in days from it — `patreon_remove` at +30 from the Patreon drop,
 * `email_coming_soon` at -10 from the Etsy launch. Reschedule = anchor + offset.
 *
 * THE OFFSETS ARE MEASURED, NEVER INVENTED. They come from the dates the skill
 * actually produced for this project, captured by captureDateOffsets() on every
 * save of the Important Dates. A table of T-minus numbers kept here would be a
 * second copy of the launch playbook and would drift from it the first time the
 * skill's timeline changed — and puzzles and mysteries do not share one
 * spacing. Measuring means the app's formula IS the skill's formula, for each
 * project, and a plan somebody adjusted by hand keeps its adjustment.
 *
 * Config vs. lib split, as with config/utm.php ↔ lib/utm.php: the anchor of
 * each known milestone type is config (config/project-dates.php), the
 * arithmetic and the database writes are here, shared by api/project-dates.php
 * (capture) and api/projects.php (reschedule) so the two cannot disagree.
 */

require_once __DIR__ . '/../config/project-dates.php';
require_once __DIR__ . '/linked-db.php';

/** Whole calendar days from $from to $to (negative = before), or null. */
function dateOffsetDays(?string $from, ?string $to): ?int
{
    if (!$from || !$to) return null;
    $a = DateTime::createFromFormat('!Y-m-d', substr($from, 0, 10));
    $b = DateTime::createFromFormat('!Y-m-d', substr($to,   0, 10));
    if (!$a || !$b) return null;
    // Counted calendar-day to calendar-day (the times are pinned to midnight by
    // the leading `!`), so a DST boundary can never turn +30 into +29.
    return (int) $a->diff($b)->format('%r%a');
}

/** $anchorDate shifted by $offset days, as YYYY-MM-DD, or null. */
function dateFromOffset(?string $anchorDate, ?int $offset): ?string
{
    if (!$anchorDate || $offset === null) return null;
    $d = DateTime::createFromFormat('!Y-m-d', substr($anchorDate, 0, 10));
    if (!$d) return null;
    return $d->modify(($offset >= 0 ? '+' : '-') . abs($offset) . ' days')->format('Y-m-d');
}

/** The project's two release dates as ['etsy' => ?date, 'patreon' => ?date]. */
function projectAnchorDates(PDO $pdo, int $projectId): array
{
    $stmt = $pdo->prepare('SELECT releaseDate, patreonReleaseDate FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $row = $stmt->fetch() ?: [];
    return [
        DATE_ANCHOR_ETSY    => !empty($row['releaseDate'])        ? substr((string) $row['releaseDate'], 0, 10)        : null,
        DATE_ANCHOR_PATREON => !empty($row['patreonReleaseDate']) ? substr((string) $row['patreonReleaseDate'], 0, 10) : null,
    ];
}

/**
 * Re-measure every milestone's offset against the project's CURRENT release
 * dates, and store it alongside the anchor.
 *
 * Idempotent and self-healing: the offset is by definition whatever gap the
 * stored date has from its anchor right now, so running this after a save
 * records the truth rather than overwriting it. It is also the backfill for
 * every row that predates sql/030 — they arrive with a null anchor and pick one
 * up the first time the dates are saved or the project is rescheduled.
 *
 * A milestone whose anchor has NO date on the project keeps a null offset: it
 * is pinned, and a reschedule leaves it alone rather than guessing.
 *
 * MUST be called while the release dates the stored milestones were built
 * against are still in place — so after a capture, and never after a move.
 * shiftProjectDates() does its own measuring against the old dates for exactly
 * that reason.
 */
function captureDateOffsets(PDO $pdo, int $projectId): void
{
    $anchors = projectAnchorDates($pdo, $projectId);

    $rows = $pdo->prepare('SELECT dateID, dateKey, dateValue, anchor FROM ProjectDates WHERE projectID = ?');
    $rows->execute([$projectId]);
    $update = $pdo->prepare('UPDATE ProjectDates SET anchor = ?, offsetDays = ? WHERE dateID = ?');

    foreach ($rows->fetchAll() as $r) {
        // A row that already carries an anchor keeps it — that choice may have
        // been made deliberately. Only the offset is re-measured.
        $anchor = normalizeDateAnchor($r['anchor'] ?? null, projectDateAnchor((string) $r['dateKey']));
        $offset = dateOffsetDays($anchors[$anchor] ?? null, (string) $r['dateValue']);
        $update->execute([$anchor, $offset, (int) $r['dateID']]);
    }
}

/**
 * Move a project's Important Dates to follow new release dates.
 *
 * $old / $new are ['etsy' => ?YYYY-MM-DD, 'patreon' => ?YYYY-MM-DD]. Only
 * milestones anchored to a date that actually MOVED are touched; slipping Etsy
 * alone leaves the Patreon drop and its posts exactly where they are, which is
 * the whole reason the two anchors exist.
 *
 * The offset used is the stored one, falling back to a measurement against the
 * OLD anchor date — which is what makes this work on rows written before
 * sql/030, and what makes it safe to run before captureDateOffsets() ever has.
 *
 * `patreon_live` IS Projects.patreonReleaseDate (api/project-dates.php keeps
 * the column in step with the milestone), so it is pinned to the new Patreon
 * date rather than offset-shifted. An offset of 0 measured against itself says
 * the same thing, but stating it means a row whose offset drifted cannot send
 * the two copies of one fact apart.
 *
 * Returns one row per milestone that actually moved:
 * ['dateKey', 'label', 'from', 'to'].
 */
function shiftProjectDates(PDO $pdo, int $projectId, array $old, array $new): array
{
    $moved = [];
    foreach ([DATE_ANCHOR_ETSY, DATE_ANCHOR_PATREON] as $a) {
        $moved[$a] = (($old[$a] ?? null) !== ($new[$a] ?? null));
    }
    if (!$moved[DATE_ANCHOR_ETSY] && !$moved[DATE_ANCHOR_PATREON]) return [];

    $rows = $pdo->prepare('SELECT dateID, dateKey, label, dateValue, anchor, offsetDays FROM ProjectDates WHERE projectID = ?');
    $rows->execute([$projectId]);
    $update = $pdo->prepare('UPDATE ProjectDates SET dateValue = ?, anchor = ?, offsetDays = ? WHERE dateID = ?');

    $shifted = [];
    foreach ($rows->fetchAll() as $r) {
        $key    = (string) $r['dateKey'];
        $anchor = normalizeDateAnchor($r['anchor'] ?? null, projectDateAnchor($key));
        if (!$moved[$anchor]) continue;

        $offset = ($r['offsetDays'] !== null)
            ? (int) $r['offsetDays']
            : dateOffsetDays($old[$anchor] ?? null, (string) $r['dateValue']);
        if ($key === 'patreon_live') $offset = 0;

        // Nothing to compute from: the anchor was never set (so there is no old
        // gap to measure) or has just been cleared. Leave the date pinned where
        // it is — inventing one would be worse than leaving it visibly stale.
        $to = dateFromOffset($new[$anchor] ?? null, $offset);
        if ($to === null) continue;

        $from = substr((string) $r['dateValue'], 0, 10);
        $update->execute([$to, $anchor, $offset, (int) $r['dateID']]);
        if ($to !== $from) {
            $shifted[] = ['dateKey' => $key, 'label' => (string) $r['label'], 'from' => $from, 'to' => $to];
        }
    }
    return $shifted;
}

/**
 * Shift the project's OPEN action items in the Priorities app by $days.
 *
 * Those items are the marketing timeline the skill generated — one Priorities
 * row per playbook task, matched to the project by Categories.category =
 * projectName, exactly as api/marketing-sync.php writes them and
 * api/project-action-items.php reads them back.
 *
 * ONLY INCOMPLETE ITEMS MOVE. A completed item's due date is a record of when
 * work was actually scheduled and done; rewriting it would falsify history to
 * tidy up a plan that has already served its purpose.
 *
 * A FLAT SHIFT, and the only place in this file that is. Priorities rows carry
 * a due date and nothing else — no anchor, no offset, no way to tell a Patreon
 * task from an Etsy one — so the caller picks ONE delta and every open item
 * moves by it. api/projects.php prefers the Etsy delta, which is the date the
 * marketing playbook counts down to, and falls back on the Patreon one when
 * only that date moved, so a Patreon-only slip still carries the plan with it.
 *
 * Lives on a SECOND DATABASE, so every caller treats it as best-effort — that
 * host being down must not cost somebody the save they just made.
 */
function shiftActionItemDueDates(string $projectName, int $days): int
{
    if ($days === 0 || trim($projectName) === '') return 0;

    $stmt = linkedDb('priorities')->prepare(
        'UPDATE Priorities p
           JOIN Categories c ON c.categoryID = p.categoryID
            SET p.dueDate = DATE_ADD(p.dueDate, INTERVAL ? DAY)
          WHERE c.category = ?
            AND p.isCompleted = FALSE
            AND p.dueDate IS NOT NULL'
    );
    $stmt->execute([$days, $projectName]);
    return $stmt->rowCount();
}

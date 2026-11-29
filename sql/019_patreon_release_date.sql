-- ============================================================
-- Project Tracker — Patreon release date
-- Run against: dbs15601515
--
-- Adds:
--   1. Projects.patreonReleaseDate — the day the product goes live on Patreon.
--
-- WHY, and what happens to the existing column:
--
-- `Projects.releaseDate` IS the Etsy release date and always was — it is the
-- date the launch playbook counts down to, the one the Definition of Done
-- requires before a card can reach Review, and the one ReleaseDateHistory has
-- been logging changes to. It is now LABELLED "Etsy Release Date" everywhere a
-- person sees it, but the column keeps its name on purpose: renaming it would
-- break every skill-generated `Project Data.json` (they all send
-- `releaseDate`), plus dod.php, insights.php, board.js and dod.js. The API
-- accepts `etsyReleaseDate` as an alias on write and echoes one back on read,
-- so new imports can use the clearer name without a migration.
--
-- Patreon is a genuinely different date — the two platforms are launched days
-- apart, and Metrics attributes Etsy revenue by the ETSY date only — so it gets
-- its own column rather than sharing one.
--
-- No history table for the Patreon date: ReleaseDateHistory exists because the
-- Etsy date slipping is the thing the retro asks about. Add one later if the
-- Patreon date starts moving too.
-- ============================================================

ALTER TABLE Projects
    ADD COLUMN patreonReleaseDate DATE NULL AFTER releaseDate;

-- ============================================================
-- Backfill from the milestone that already holds this date.
--
-- Every project imported from a skill-generated `Project Data.json` already has
-- its Patreon go-live day stored -- as the `patreon_live` milestone in
-- ProjectDates ("the product itself is posted on Patreon"). That is the same
-- fact as the new column, so the column starts filled rather than empty and
-- nobody has to re-import a launch that already happened.
--
-- From here on api/project-dates.php keeps the two in step whenever that
-- milestone is written, so this is a one-time catch-up, not a repeated sync.
--
-- `IS NULL` guard: safe to re-run on its own, and it never overwrites a date
-- someone has since corrected on the form. If the ALTER above has already been
-- applied (it errors on a second run -- MySQL has no ADD COLUMN IF NOT EXISTS
-- before 8.0.29), run just this statement.
-- ============================================================

UPDATE Projects p
  JOIN ProjectDates d
    ON d.projectID = p.projectID
   AND d.dateKey   = 'patreon_live'
   SET p.patreonReleaseDate = d.dateValue
 WHERE p.patreonReleaseDate IS NULL;

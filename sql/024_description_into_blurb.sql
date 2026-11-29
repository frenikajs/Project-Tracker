-- ============================================================
-- Project Tracker — Fold Projects.description into Details.blurb
-- Run against: dbs15601515
--
-- The form had TWO free-text "what is this project" boxes and only ever needed
-- one. `Details.blurb` is the one that does work:
--   • it is a Definition of Done requirement before Review (config/dod.php)
--   • it becomes the puzzle's description in the Puzzles DB (api/puzzle-sync.php)
--   • it becomes the card description on frenikadevon's puzzle shelf
--     (api/puzzle-listing.php)
--   • it is what the grid's summary panel shows
--
-- `Projects.description` did none of that. It was added by sql/007 to be the
-- KANBAN CARD BODY, and the board never rendered it — renderCard() in
-- js/board.js draws the name, slug, badges and pills, and passes description
-- through its PUT untouched. So it was a second box that looked important and
-- fed nothing.
--
-- WHAT THIS DOES: copies description into blurb for every project whose blurb
-- is empty, so nothing typed into that box is lost from view. A project that
-- already has a blurb keeps it — blurb is the field with downstream consumers,
-- so it wins any conflict, and the description stays in its column to be read
-- by hand if the two ever needed reconciling.
--
-- WHAT THIS DELIBERATELY DOES NOT DO: drop Projects.description. Nothing reads
-- it after this change, but dropping it destroys the only copy of any text this
-- backfill decided not to move (a project with BOTH filled in). It is left in
-- place, unread, exactly as Metrics left daily_metrics.etsy_games_* after
-- db/019 carried that data elsewhere. Drop it later, deliberately, once you
-- have looked at what is in it.
--
-- Safe to re-run: the WHERE clause skips any row that now has a blurb, so a
-- second run moves nothing.
--
-- Check what it WILL move before running it:
--   SELECT p.projectID, p.projectName, p.description
--     FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID
--    WHERE TRIM(COALESCE(p.description,'')) <> ''
--      AND TRIM(COALESCE(d.blurb,'')) = '';
--
-- And what it will LEAVE (both filled — reconcile these by hand if you care):
--   SELECT p.projectID, p.projectName, p.description, d.blurb
--     FROM Projects p JOIN Details d ON d.projectID = p.projectID
--    WHERE TRIM(COALESCE(p.description,'')) <> ''
--      AND TRIM(COALESCE(d.blurb,'')) <> '';
-- ============================================================

-- A project with a description but no Details row at all still needs one, or
-- the UPDATE below has nothing to write into. Only the projects that would
-- otherwise lose text — an empty Details row is harmless and api/details.php
-- upserts over it normally.
INSERT INTO Details (projectID, blurb)
SELECT p.projectID, TRIM(p.description)
  FROM Projects p
  LEFT JOIN Details d ON d.projectID = p.projectID
 WHERE d.projectID IS NULL
   AND TRIM(COALESCE(p.description, '')) <> '';

-- The backfill proper.
UPDATE Details d
  JOIN Projects p ON p.projectID = d.projectID
   SET d.blurb = TRIM(p.description)
 WHERE TRIM(COALESCE(p.description, '')) <> ''
   AND TRIM(COALESCE(d.blurb, ''))       = '';

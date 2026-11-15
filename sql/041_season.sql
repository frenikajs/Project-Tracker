-- ============================================================
-- Project Tracker — Season
-- Run against: dbs15601515
--
-- Details.season — the time of year a product is made for (Valentine's Day,
-- Halloween, Christmas…, or Anytime). Stores a KEY from SEASONS in
-- config/seasons.php ('valentines'), never the label, so rewording a label
-- doesn't rewrite every project. NULL = not set, which is a different claim
-- from 'anytime'.
--
-- A new column rather than the orphaned pre-sql/001 `holiday` column: nothing
-- writes that one and its contents are unknown.
--
-- Written by a separate, guarded UPDATE in api/details.php (not the main
-- upsert), so a database that has not run this file yet still saves.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN season VARCHAR(30) NULL DEFAULT NULL AFTER theme;

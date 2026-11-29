-- ============================================================
-- Project Tracker — Notes
-- Run against: dbs15601515
--
-- Details.notes — free-form, long-text working notes about the project.
-- Feeds nothing: not the Definition of Done, not the grid's ! badge, not any
-- of the public sites. TEXT, capped at 20,000 characters by api/details.php.
--
-- Written by a separate, guarded UPDATE in api/details.php (not the main
-- upsert), so a database that has not run this file yet still saves.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN notes TEXT NULL DEFAULT NULL;

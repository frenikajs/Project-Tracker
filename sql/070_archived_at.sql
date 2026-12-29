-- ============================================================
-- Project Tracker - Archive now (2026-11-30)
-- Run against: dbs15601515
--
-- The form's Status select has an Archive option: it saves the card as Done
-- WITHOUT the Definition of Done (logged 'admin-forced' in StatusHistory)
-- and stamps this column, which takes the card off the grid and board at
-- once instead of 60 days after its release date. Its status stays Done and
-- it reads as Done everywhere else; it shows under Archive (?archived=1).
--
-- Moving the card out of Done (form, board drag or MCP move_status) clears
-- it. api/projects.php probes for the column, so a database without this
-- file still works (Archive then forces Done but does not hide the card).
-- Diagnostics > Database runs this file.
-- ============================================================

ALTER TABLE Projects
    ADD COLUMN archivedAt DATETIME NULL DEFAULT NULL;

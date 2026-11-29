-- ============================================================
-- Project Tracker - ReleaseDateHistory.changedBy
-- Run against: dbs15601515
--
-- Adds:
--   1. ReleaseDateHistory.changedBy - which SURFACE made the change.
--
-- The MCP connector can now move a release date (mcp.php's set_release_date),
-- and a date that moved on its own is the one thing a history table must be
-- able to explain. This records the surface, not the person - the same
-- "record the surface" pattern the Priorities schema uses for addedBy/checkedBy.
--
-- Values written by the app:
--   'admin' - a form save through api/projects.php (the default)
--   'AI'    - an MCP write tool
--
-- Every existing row predates the MCP write tools, so DEFAULT 'admin' backfills
-- correctly with no UPDATE pass: nothing but the form could have written them.
-- ============================================================

ALTER TABLE ReleaseDateHistory
    ADD COLUMN changedBy VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER newDate;

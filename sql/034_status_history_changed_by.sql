-- ============================================================
-- Project Tracker - StatusHistory.changedBy
-- Run against: dbs15601515
--
-- Adds:
--   1. StatusHistory.changedBy - which SURFACE made the change.
--
-- Companion to sql/032. This is the one of the three where a THIRD value
-- matters: mcp.php's move_status accepts force:true, which bypasses the
-- Definition-of-Done gate for the one move the gate was never built for -
-- sending a card BACKWARDS because a launch was postponed. A bypass has to be
-- visible on audit, so it is logged distinctly rather than as an ordinary move:
--
--   'admin'     - a board drag or a form save through api/projects.php
--   'AI'        - an MCP move that passed the same gate a drag runs
--   'AI-forced' - an MCP move that bypassed the gate (force: true)
--
-- VARCHAR(20) holds all three with room to spare. Existing rows predate the
-- write tools, so DEFAULT 'admin' backfills them correctly.
-- ============================================================

ALTER TABLE StatusHistory
    ADD COLUMN changedBy VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER changedAt;

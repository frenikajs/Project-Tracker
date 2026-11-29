-- ============================================================
-- Project Tracker - Add Kanban swimlane to projects
-- Run against: dbs15601515
--
-- Adds:
--   1. Projects.lane — the swimlane a card belongs to (product-line grouping).
--                      Stored as the lane label; NULL/'' = Unassigned.
--
-- The board groups cards into horizontal lane bands. Lanes share the single
-- business-wide WIP limit of 3 (they are NOT 3-per-lane) — see the Kanban
-- operating doc. The canonical lane list is duplicated in the form <select>
-- (project-form.php) and the LANES array in js/board.js.
-- ============================================================

ALTER TABLE Projects ADD COLUMN lane VARCHAR(60) NULL AFTER status;

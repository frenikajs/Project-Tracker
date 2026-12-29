-- ============================================================
-- Project Tracker - a Special Message for special projects (2026-11-30)
-- Run against: dbs15601515
--
-- A special project (Details.isSpecial, sql/036) can carry one extra Etsy
-- message beside the two follow-up messages (sql/067), with the day it goes
-- out:
--
--   specialMessage      the text, copied once on Metrics' Follow-ups page
--   specialMessageDate  the Message Date: from this day (America/Chicago)
--                       Metrics lists every order of this project's slug
--                       under Special Messages, until it is marked sent
--
-- Metrics reads both through api/released-projects.php's `specialMessages`
-- list, which carries only special projects with both fields set. Changing
-- the date makes the message show again in Metrics (its sent mark is per
-- project and date).
--
-- Placeholders: [first name] stays literal; {product} becomes the project
-- name. Saved by a separate, guarded UPDATE in api/details.php, so a database
-- without this file still saves. Diagnostics > Database runs this file.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN specialMessage TEXT NULL DEFAULT NULL,
    ADD COLUMN specialMessageDate DATE NULL DEFAULT NULL;

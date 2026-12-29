-- ============================================================
-- Project Tracker - when to send a product's check-in message (2026-12-22)
-- Run against: dbs15601515
--
-- Metrics' Follow-ups page used to ask for every order's check-in (Message 2,
-- Details.sevenDayMessage) 7 days after it was paid. That suits a puzzle, but a
-- mystery party may be bought weeks ahead, so each project now says:
--
--   sendCheckIn   1 = send a check-in, 0 = never list one for this product
--   checkInDays   how many days after the order was paid (config/check-in.php)
--
-- sendCheckIn NULL = never chosen: off for the Mystery types, on for every
-- other type at Metrics' own default (7 days). So no row needs a backfill, and
-- a project that is retyped before anyone chooses follows its new type.
--
-- Metrics reads both through api/released-projects.php. Saved by a separate,
-- guarded UPDATE in api/details.php. Diagnostics > Database runs this file.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN sendCheckIn TINYINT(1) NULL DEFAULT NULL,
    ADD COLUMN checkInDays SMALLINT NULL DEFAULT NULL;

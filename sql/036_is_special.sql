-- ============================================================
-- Project Tracker — Special projects
-- Run against: dbs15601515
--
-- Adds Details.isSpecial — "this project is an exception; the Definition of
-- Done should not hold it to the parts of the standard launch it was never
-- going to have."
--
-- WHY A FLAG AND NOT A PRODUCT TYPE. A type says what the thing IS, and drives
-- the to-do templates, the puzzle vault, the shelf and the landing-page rules.
-- This says nothing about what the project is — it is a one-off collaboration,
-- a freebie, a bundle, a thing that simply is not going on Patreon — and
-- minting a type per exception would multiply the type list without teaching
-- the form anything.
--
-- WHAT IT WAIVES, FOR NOW, IS EXACTLY ONE THING: the elimination puzzle's
-- PATREON RELEASE DATE requirement before Review (dodReviewMissing() in
-- config/dod.php, mirrored in js/dod.js). Everything else still applies. The
-- 'Patreon live' gate beside it already only fires when a Patreon date is set,
-- so waiving the date waives the confirmation with it and the two stay
-- consistent. Add further waivers HERE and in both DoD files together, so the
-- flag never means one thing on the board and another on the form.
--
-- NOT BACKFILLED, deliberately: "special" is a claim somebody makes about a
-- project, and defaulting anything to true would silently drop a gate on cards
-- nobody has looked at.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN isSpecial TINYINT(1) NOT NULL DEFAULT 0 AFTER patreonLive;

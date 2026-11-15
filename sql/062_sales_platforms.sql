-- ============================================================
-- Project Tracker — eCommerce platforms (2026-11-15)
-- Run against: dbs15601515
--
-- Which stores a project is sold on, picked on the project form as checkboxes:
-- Etsy, Patreon, Amazon, Shopify, TPT (Teachers Pay Teachers). Stored as a
-- comma-separated list of keys ('etsy,patreon,amazon'), the order fixed by
-- SALES_PLATFORMS in config/dod.php.
--
-- NULL means NOBODY HAS CHOSEN YET, and it is graded exactly as before this
-- file: the Etsy date and listing are required, and the Patreon gates fire
-- the way they always have (Patreon Live when a Patreon date is set; an
-- elimination puzzle owes the Patreon date). An empty string means "none of
-- them" — a deliberate choice, not a missing one. Nothing is backfilled, so
-- no card's Definition of Done changes the day this runs; the form pre-ticks
-- the boxes from what the project already has, and the first save records it.
--
-- Once chosen, Etsy's fields are owed only when Etsy is ticked, Patreon's only
-- when Patreon is ticked, and each of Amazon / Shopify / TPT owes its link.
-- Those three have no release date.
--
-- Diagnostics > Database runs this file (it adds columns).
-- ============================================================

ALTER TABLE Details
  ADD COLUMN salesPlatforms VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN amazonLink     VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN shopifyLink    VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN tptLink        VARCHAR(500) NULL DEFAULT NULL;

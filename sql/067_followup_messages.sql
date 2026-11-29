-- ============================================================
-- Project Tracker - Etsy follow-up messages per project (2026-11-26)
-- Run against: dbs15601515
--
-- The two messages Metrics' follow-ups page (followups.php) copies for an
-- Etsy order of this product:
--
--   followupMessage  Message 1, the thank-you sent when the order arrives
--   sevenDayMessage  Message 2, the 7-day check-in with the review ask
--
-- Metrics reads both through api/released-projects.php and matches an order
-- to a project by its Etsy SKU = this project's slug. A blank field (or an
-- order with no SKU, or a SKU no project has) uses Metrics' default wording in
-- its config/followup_messages.php, one message at a time.
--
-- Placeholders: [first name] stays literal (Etsy has the buyer's name, Metrics
-- stores none). {product} is optional and becomes the short product name.
--
-- Written by the puzzle-family skills (Project Data.json details) and on the
-- form's Etsy Follow-up Messages section. Saved by a separate, guarded UPDATE
-- in api/details.php, so a database without this file still saves.
-- Diagnostics > Database runs this file.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN followupMessage TEXT NULL DEFAULT NULL,
    ADD COLUMN sevenDayMessage TEXT NULL DEFAULT NULL;

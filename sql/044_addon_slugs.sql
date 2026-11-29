-- ============================================================
-- Project Tracker — Expansion Pack / Host Pack slugs
-- Run against: dbs15601515
--
-- Adds:
--   1. Details.expansionSlug — the expansion pack's own slug.
--   2. Details.hostPackSlug  — the host pack's own slug.
--
-- Metrics attributes Etsy sales by SKU, and the SKU is a slug. An expansion
-- or a host pack is a second product with its own Etsy listing, so it needs a
-- slug of its own to be counted apart from the game it belongs to. The form
-- fills them in as <project slug>-exp and <project slug>-host when the
-- box is ticked; either can be edited.
--
-- VARCHAR(32): Etsy's SKU limit. Project slugs are held to 27 by
-- api/projects.php, so <slug>-exp and <slug>-host always fit. api/details.php enforces
-- the same length and the lowercase-hyphenated
-- shape, and refuses a slug already used by any project or any other pack —
-- two products under one SKU would merge their revenue in Metrics.
--
-- Written by their own guarded UPDATE in api/details.php, not the main upsert,
-- so a database that has not run this file yet still saves. api/released-
-- projects.php sends them to Metrics beside each project.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN expansionSlug VARCHAR(32) NULL DEFAULT NULL AFTER expansionLink,
    ADD COLUMN hostPackSlug  VARCHAR(32) NULL DEFAULT NULL AFTER hostPackLink;

-- ============================================================
-- Project Tracker - Add tagline to project details
-- Run against: dbs15601515
--
-- Adds:
--   1. Details.tagline — short one-line tagline (sits above the blurb)
-- ============================================================

ALTER TABLE Details ADD COLUMN tagline VARCHAR(250) NULL AFTER productType;

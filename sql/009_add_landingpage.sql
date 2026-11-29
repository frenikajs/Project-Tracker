-- ============================================================
-- Project Tracker - Add landing page URL to projects
-- Run against: dbs15601515
--
-- Adds:
--   1. Projects.landingPage — URL of the project's landing page
--                             (clickable from the summary modal)
-- ============================================================

ALTER TABLE Projects ADD COLUMN landingPage VARCHAR(500) NULL AFTER slug;

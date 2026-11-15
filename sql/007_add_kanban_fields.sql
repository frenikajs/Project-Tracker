-- ============================================================
-- Project Tracker - Add Kanban fields to Projects
-- Run against: dbs15601515
--
-- Adds to Projects:
--   1. description — free-text project description (Kanban card body)
--   2. slug        — lowercase, hyphenated identifier that must match the
--                    project's Dropbox folder name (ties record ↔ files ↔ imports)
--
-- Groundwork for using the tracker as a Kanban board (see Kanban operating doc).
-- ============================================================

ALTER TABLE Projects ADD COLUMN description TEXT         NULL AFTER projectName;
ALTER TABLE Projects ADD COLUMN slug        VARCHAR(150) NULL AFTER description;

-- slug is the cross-system identifier, so keep it unique when present.
-- (NULLs are allowed to repeat in MySQL, so existing rows without a slug are fine.)
ALTER TABLE Projects ADD UNIQUE KEY uq_projects_slug (slug);

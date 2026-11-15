-- ============================================================
-- Project Tracker - UTM campaign links per project
-- Run against: dbs15601515
--
-- Adds:
--   1. ProjectUtmLinks - one row per (project, channel) tagged link
--      pointing at the project's landing page.
--
-- WHY THIS EXISTS: the launch playbook builds these by hand at T-16, and the
-- timeline is explicit that it cannot be done retroactively -- skip it and
-- "best post by clicks" is permanently unavailable in the retro. Generating
-- and storing them here means the links exist the moment the landing page
-- does, and the Metrics app can attribute the traffic they bring in.
--
-- The channel list and each channel's utm_medium live in config/utm.php,
-- NOT in this schema, so adding a channel needs no migration.
--
-- Generated (not typed): api/utm-links.php builds every URL from the
-- project's landingPage + slug. Re-running it UPDATEs in place thanks to the
-- unique key below, so changing the landing page refreshes the links rather
-- than duplicating them.
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectUtmLinks (
    utmID       INT AUTO_INCREMENT PRIMARY KEY,
    projectID   INT          NOT NULL,
    channel     VARCHAR(40)  NOT NULL,   -- utm_source, e.g. 'tiktok'
    medium      VARCHAR(40)  NOT NULL,   -- utm_medium, e.g. 'social'
    campaign    VARCHAR(150) NOT NULL,   -- utm_campaign; the project slug
    url         VARCHAR(700) NOT NULL,   -- the full tagged link, ready to copy
    dateCreated DATETIME     NOT NULL,

    -- One link per channel per project: this is what makes regeneration an
    -- UPDATE instead of a pile of duplicates.
    UNIQUE KEY uq_project_channel (projectID, channel),

    -- Matches how Details hangs off Projects: deleting a project takes its
    -- links with it.
    CONSTRAINT fk_utm_project FOREIGN KEY (projectID)
        REFERENCES Projects(projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

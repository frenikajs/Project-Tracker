-- ============================================================
-- Project Tracker - Important Dates
-- Run against: dbs15601515
--
-- Adds:
--   1. ProjectDates — the launch/marketing milestone dates for a project
--      (Patreon Coming Soon post, blog post, Patreon go-live, the two emails,
--      Patreon removal, plus any custom date an import sends).
--
-- One row per date, keyed on (projectID, dateKey), so imports can upsert a
-- single milestone without touching the others. `label` is stored per row so
-- an import can introduce a new date type without a schema change; the known
-- types and their display order live in config/project-dates.php.
--
-- Powers api/project-dates.php and the read-only Important Dates card that sits
-- under the Definition of Done panel on the project form.
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectDates (
    dateID    INT AUTO_INCREMENT PRIMARY KEY,
    projectID INT          NOT NULL,
    dateKey   VARCHAR(50)  NOT NULL,
    label     VARCHAR(100) NOT NULL,
    dateValue DATE         NOT NULL,
    notes     VARCHAR(255) NULL,
    sortOrder INT          NOT NULL DEFAULT 0,
    UNIQUE KEY uq_projectdates_key (projectID, dateKey),
    FOREIGN KEY (projectID) REFERENCES Projects(projectID)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_projectdates_project ON ProjectDates (projectID, sortOrder);

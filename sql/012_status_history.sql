-- ============================================================
-- Project Tracker - Status transition history (cycle / lead-time metrics)
-- Run against: dbs15601515
--
-- Adds:
--   1. StatusHistory — one row per status change, written by api/projects.php
--      on create (fromStatus NULL) and on every PUT that changes status.
--
-- Powers api/metrics.php: time spent in In Progress / Review, current dwell,
-- and Next->Done lead time. Existing projects are seeded with a single baseline
-- row so current-dwell is correct immediately; full historical time-in-status
-- accrues accurately from here forward.
-- ============================================================

CREATE TABLE IF NOT EXISTS StatusHistory (
    historyID  INT AUTO_INCREMENT PRIMARY KEY,
    projectID  INT         NOT NULL,
    fromStatus VARCHAR(20) NULL,
    toStatus   VARCHAR(20) NOT NULL,
    changedAt  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (projectID) REFERENCES Projects(projectID)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_statushistory_project ON StatusHistory (projectID, changedAt);

-- Seed a baseline row per existing project (treat the current column as entered
-- when the card last changed status / was last updated).
INSERT INTO StatusHistory (projectID, fromStatus, toStatus, changedAt)
    SELECT projectID, NULL, COALESCE(status, 'Backlog'),
           COALESCE(statusChangedAt, lastUpdated, dateCreated)
    FROM Projects;

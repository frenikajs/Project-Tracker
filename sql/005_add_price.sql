-- ============================================================
-- Project Tracker - Add price + price-change history
-- Run against: dbs15601515
--
-- Adds:
--   1. Projects.price     — current price of the project
--   2. PriceHistory       — log of every price change
-- ============================================================

-- ── 1. Price on the project itself ───────────────────────────────────────────
ALTER TABLE Projects ADD COLUMN price DECIMAL(10,2) NULL AFTER releaseDate;

-- ── 2. History of price changes ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS PriceHistory (
    historyID  INT AUTO_INCREMENT PRIMARY KEY,
    projectID  INT           NOT NULL,
    oldPrice   DECIMAL(10,2) NULL,
    newPrice   DECIMAL(10,2) NULL,
    changedAt  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (projectID) REFERENCES Projects(projectID)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

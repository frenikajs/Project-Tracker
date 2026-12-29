-- ============================================================
-- Project Tracker - Seasonal campaigns (2026-12-01, docs/Campaigns_Plan.md)
-- Run against: dbs15601515
--
-- Products that launch for the same brand in the same season (or, for an
-- Anytime product, the same launch month) form one CAMPAIGN. Promotion work
-- is done once per campaign: a later product JOINS the task already planned
-- instead of stacking its own (lib/campaigns.php, lib/priorities-sync.php).
--
-- CampaignTasks: one row per shared task in Priorities (the task itself
-- lives there; priorityID is its id in the Priorities database, so there is
-- no foreign key). channelID is set for the kinds that go to one mailing
-- list (email, giveaway) and for filming; NULL for brand-wide social tasks.
-- CampaignTaskProducts: the products each task covers.
--
-- Filming tasks (kind 'filming') are recorded but never joined: each product
-- films its own session, booked near the campaign's other filming days.
--
-- Before this file runs the campaign fields in an import are ignored (with a
-- warning) and the tasks import one per product, as before.
-- Diagnostics > Database runs this file.
-- ============================================================

CREATE TABLE IF NOT EXISTS CampaignTasks (
    campaignTaskID INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    campaignKey    VARCHAR(120) NOT NULL,
    campaignName   VARCHAR(150) NOT NULL,
    brandID        INT NULL,
    channelID      INT NULL,
    kind           VARCHAR(20)  NOT NULL,
    step           VARCHAR(40)  NOT NULL,
    priorityID     INT NOT NULL,
    title          VARCHAR(200) NOT NULL,
    dueDate        DATE NULL,
    createdAt      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ct_priority (priorityID),
    KEY idx_ct_campaign (campaignKey, step)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS CampaignTaskProducts (
    campaignTaskID INT NOT NULL,
    projectID      INT NOT NULL,
    addedAt        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (campaignTaskID, projectID),
    KEY idx_ctp_project (projectID),
    CONSTRAINT fk_ctp_task    FOREIGN KEY (campaignTaskID) REFERENCES CampaignTasks(campaignTaskID) ON DELETE CASCADE,
    CONSTRAINT fk_ctp_project FOREIGN KEY (projectID)      REFERENCES Projects(projectID)           ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

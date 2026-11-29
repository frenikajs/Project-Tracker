-- ============================================================
-- Project Tracker — Events (pop-ups, markets) and giveaways
-- Run against: dbs15601515
--
-- An EVENT is a dated occasion Frenika attends; booking one creates its
-- mini-spine of Priorities tasks (docs/Registry_Spec.md §11).
--
-- A GIVEAWAY is a time-boxed prize draw whose job is growing one channel's
-- MailerLite list (§4.3a, §11a). The tracker stores the plan only: never
-- entrant data, winner names, emails or entry counts — MailerLite is the system
-- of record for people. The share link is a one-off link (Links row, slug
-- giveaway-<slug>), because one-off links are the only /go/ URLs whose clicks
-- Metrics counts.
--
-- Safe to re-run.
-- ============================================================

CREATE TABLE IF NOT EXISTS Events (
    eventID            INT AUTO_INCREMENT PRIMARY KEY,
    name               VARCHAR(200) NOT NULL,
    eventType          ENUM('popup','market','live_event','other') NOT NULL DEFAULT 'popup',
    brandID            INT NULL,
    startDate          DATE NOT NULL,
    endDate            DATE NULL,
    startTime          TIME NULL,
    endTime            TIME NULL,
    venue              VARCHAR(200) NULL,
    city               VARCHAR(100) NULL,
    status             ENUM('tentative','booked','done','cancelled') NOT NULL DEFAULT 'booked',
    captureKitChecked  TINYINT(1) NOT NULL DEFAULT 0,
    planGeneratedAt    DATETIME NULL,
    copyDraftedAt      DATETIME NULL,
    notes              TEXT NULL,
    dateCreated        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lastUpdated        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_event_brand FOREIGN KEY (brandID) REFERENCES Brands(brandID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS Giveaways (
    giveawayID        INT AUTO_INCREMENT PRIMARY KEY,
    title             VARCHAR(200) NOT NULL,
    slug              VARCHAR(80)  NOT NULL,
    kind              ENUM('list_builder','launch_teaser','seasonal') NOT NULL DEFAULT 'list_builder',
    channelID         INT NOT NULL,
    linkedProjectID   INT NULL,
    seasonID          INT NULL,
    prizeProjectID    INT NULL,
    prizeText         VARCHAR(255) NULL,
    prizeKind         ENUM('digital','physical') NOT NULL DEFAULT 'digital',
    winnerCount       TINYINT NOT NULL DEFAULT 1,
    requireEmail      TINYINT(1) NOT NULL DEFAULT 1,
    entryGroupName    VARCHAR(100) NOT NULL,
    entryUrl          VARCHAR(500) NULL,
    linkID            INT NULL,
    rulesUrl          VARCHAR(500) NULL,
    eligibility       VARCHAR(255) NULL,
    startDate         DATE NOT NULL,
    endDate           DATE NOT NULL,
    drawDate          DATE NULL,
    status            ENUM('planned','live','drawn','delivered','cancelled') NOT NULL DEFAULT 'planned',
    deliveredAt       DATE NULL,
    planGeneratedAt   DATETIME NULL,
    copyDraftedAt     DATETIME NULL,
    notes             TEXT NULL,
    dateCreated       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lastUpdated       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_giveaway_slug (slug),
    CONSTRAINT fk_gw_channel FOREIGN KEY (channelID)       REFERENCES Channels(channelID),
    CONSTRAINT fk_gw_linked  FOREIGN KEY (linkedProjectID) REFERENCES Projects(projectID) ON DELETE SET NULL,
    CONSTRAINT fk_gw_prize   FOREIGN KEY (prizeProjectID)  REFERENCES Projects(projectID) ON DELETE SET NULL,
    CONSTRAINT fk_gw_season  FOREIGN KEY (seasonID)        REFERENCES Seasons(seasonID)   ON DELETE SET NULL,
    CONSTRAINT fk_gw_link    FOREIGN KEY (linkID)          REFERENCES Links(linkID)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The social ways to earn entries, one row per (host platform, action).
-- Checked against the matrix in config/giveaways.php.
CREATE TABLE IF NOT EXISTS GiveawayEntryActions (
    giveawayID    INT NOT NULL,
    platformID    INT NOT NULL,
    action        ENUM('comment','tag_friend','share','like','follow') NOT NULL,
    bonusEntries  TINYINT NOT NULL DEFAULT 1,
    instruction   VARCHAR(255) NULL,
    PRIMARY KEY (giveawayID, platformID, action),
    CONSTRAINT fk_gea_giveaway FOREIGN KEY (giveawayID) REFERENCES Giveaways(giveawayID) ON DELETE CASCADE,
    CONSTRAINT fk_gea_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

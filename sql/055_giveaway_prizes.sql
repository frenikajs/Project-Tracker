-- ============================================================
-- Project Tracker — A giveaway's prize can be several products
-- Run against: dbs15601515
--
-- GiveawayPrizes: the products a giveaway's prize is made of, in order. Every
-- winner receives all of them (the prize is the bundle). Giveaways.prizeProjectID
-- stays as the FIRST of them, so every reader that knows one product (the feed's
-- prize.product, MCP, the skills) keeps working; lib/events-giveaways.php writes
-- both. A prize described in words (Giveaways.prizeText) has no rows here.
--
-- The INSERT copies each existing prize product in as the first row of its list.
-- Before this file runs a giveaway still saves with one product; a save with more
-- is refused by name.
-- ============================================================

CREATE TABLE IF NOT EXISTS GiveawayPrizes (
    giveawayID  INT NOT NULL,
    projectID   INT NOT NULL,
    sortOrder   TINYINT NOT NULL DEFAULT 0,
    PRIMARY KEY (giveawayID, projectID),
    CONSTRAINT fk_gp_giveaway FOREIGN KEY (giveawayID) REFERENCES Giveaways(giveawayID) ON DELETE CASCADE,
    CONSTRAINT fk_gp_project  FOREIGN KEY (projectID)  REFERENCES Projects(projectID)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO GiveawayPrizes (giveawayID, projectID, sortOrder)
SELECT giveawayID, prizeProjectID, 0 FROM Giveaways WHERE prizeProjectID IS NOT NULL;

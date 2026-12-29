-- 075: the Idea Board (ideas.php, api/ideas.php, lib/ideas.php, MCP get_ideas /
-- add_ideas / update_idea).
--
-- One row per idea, of any kind (category). Product ideas also carry the
-- product type (by name, like Details.productType), the product line and the
-- season key. stage is the column on the board; 'used' is off the board: the
-- idea became a project (projectID) or was simply done. Deleting the project
-- keeps the idea (ON DELETE SET NULL).

CREATE TABLE IF NOT EXISTS Ideas (
    ideaID       INT          NOT NULL AUTO_INCREMENT,
    title        VARCHAR(150) NOT NULL,
    notes        TEXT         NULL,
    category     VARCHAR(20)  NOT NULL DEFAULT 'product',  -- IDEA_CATEGORIES in lib/ideas.php
    stage        VARCHAR(20)  NOT NULL DEFAULT 'new',      -- IDEA_STAGES, or 'used'
    productType  VARCHAR(50)  NULL,
    channelID    INT          NULL,
    seasonKey    VARCHAR(50)  NULL,
    projectID    INT          NULL,
    addedBy      VARCHAR(20)  NOT NULL DEFAULT 'admin',    -- the surface: admin (the page) | AI (MCP)
    createdAt    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updatedAt    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    usedAt       DATETIME     NULL,
    PRIMARY KEY (ideaID),
    KEY idx_ideas_stage (stage, createdAt),
    CONSTRAINT fk_ideas_channel FOREIGN KEY (channelID) REFERENCES Channels (channelID) ON DELETE SET NULL,
    CONSTRAINT fk_ideas_project FOREIGN KEY (projectID) REFERENCES Projects (projectID) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

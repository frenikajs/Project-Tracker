-- 074: the yearly release plan (Registry > Planning, lib/release-plan.php).
--
-- One row per planned release: a puzzle or a mystery for every season (built
-- from the seasons and holidays by the release rules), Anytime puzzles for the
-- months with no Patreon puzzle, and any release added by hand. A row is the
-- PLAN; once "Add to Tracker" creates the project, projectID links them and the
-- project's own dates are what the tab shows. Deleting the project unlinks the
-- row (ON DELETE SET NULL) rather than losing the plan.

CREATE TABLE IF NOT EXISTS ReleasePlan (
    planID        INT          NOT NULL AUTO_INCREMENT,
    planYear      SMALLINT     NOT NULL,
    kind          VARCHAR(20)  NOT NULL,                 -- puzzle | mystery | escape_room | puzzle_book | other
    source        VARCHAR(10)  NOT NULL DEFAULT 'rule',  -- rule (built from the seasons) | added (by hand)
    seasonKey     VARCHAR(50)  NULL,
    label         VARCHAR(100) NOT NULL,                 -- the season / holiday the release is for
    holidayDate   DATE         NULL,                     -- the peak it must land ahead of
    workingName   VARCHAR(150) NULL,
    productType   VARCHAR(50)  NULL,
    idealDate     DATE         NULL,                     -- where the rule put it before a week clash moved it
    releaseDate   DATE         NOT NULL,                 -- the public launch (Etsy / Shopify / Amazon / the site)
    patreonEarly  TINYINT(1)   NOT NULL DEFAULT 0,       -- Patreon early access a week before
    status        VARCHAR(10)  NOT NULL DEFAULT 'planned', -- planned | skipped
    notes         VARCHAR(500) NULL,
    projectID     INT          NULL,
    createdAt     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updatedAt     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (planID),
    KEY idx_releaseplan_year (planYear, releaseDate),
    UNIQUE KEY uq_releaseplan_project (projectID),
    CONSTRAINT fk_releaseplan_project FOREIGN KEY (projectID) REFERENCES Projects (projectID) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

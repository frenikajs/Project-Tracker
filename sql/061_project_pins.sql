-- ============================================================
-- Project Tracker — Pinterest pins (2026-11-11)
-- Run against: dbs15601515
--
-- The puzzle skill already writes the pins into Content Calendar.json (the
-- dated Pinterest entries plus the 12+ pin ideas bank, each with a
-- `pin_title`, the description as `caption`, a `date` and a board named in its
-- `steps`). The import now also keeps them here (api/project-pins.php), so the
-- project form's Pinterest card can show each pin's title, description and
-- scheduling date with Copy buttons.
--
-- The DATE follows the Etsy release: `offsetDays` is the pin's distance from
-- Projects.releaseDate when it was imported, so a slipped release moves every
-- pin. `pinDate` is the date as imported, used when there was no release date.
-- A re-import replaces the project's pins.
--
-- Diagnostics > Database runs this file (it creates a table).
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectPins (
    pinID       INT AUTO_INCREMENT PRIMARY KEY,
    projectID   INT NOT NULL,
    title       VARCHAR(255) NOT NULL,      -- the pin title (the calendar's pin_title)
    description TEXT         NOT NULL,      -- the pin description (the calendar's caption)
    pinDate     DATE         NULL,          -- the date as imported
    offsetDays  INT          NULL,          -- days from the Etsy release; NULL = pinned to pinDate
    pinTime     VARCHAR(30)  NULL,          -- suggested time of day, as written ("8-10pm")
    board       VARCHAR(150) NULL,          -- the board named in the entry's steps
    link        VARCHAR(1000) NULL,         -- the destination link, when the entry has one
    isIdea      TINYINT(1)   NOT NULL DEFAULT 0,   -- an idea-bank pin ("pick & choose")
    sortOrder   INT          NOT NULL DEFAULT 0,
    createdAt   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_project_pins (projectID, sortOrder),
    CONSTRAINT fk_project_pins_project FOREIGN KEY (projectID)
        REFERENCES Projects (projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

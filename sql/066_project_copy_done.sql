-- ============================================================
-- Project Tracker - copy marked done (2026-11-20)
-- Run against: dbs15601515
--
-- The project form's sidebar cards (Patreon Posts, Emails, Pinterest, Blog
-- Posts) list copy to paste somewhere else. Done on one of them moves it
-- behind that card's "N done" toggle, so the card shows only what is still to
-- do. This table holds those marks and nothing else (api/copy-done.php).
--
-- kind    = patreon | email | pin | blog
-- itemKey = the item's own key: the post/email type (coming_soon, teaser,
--           launch, tips ...) or, for a pin, a hash of its title and
--           description (api/project-pins.php `key`). Pins are replaced on
--           every re-import, so their row ids cannot be the key; an unchanged
--           pin keeps its mark, and a rewritten pin comes back as to-do.
--
-- Diagnostics > Database runs this file (it creates a table). Safe to re-run.
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectCopyDone (
    projectID INT         NOT NULL,
    kind      VARCHAR(20) NOT NULL,
    itemKey   VARCHAR(64) NOT NULL,
    doneAt    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (projectID, kind, itemKey),
    CONSTRAINT fk_copy_done_project FOREIGN KEY (projectID)
        REFERENCES Projects(projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Project Tracker: puzzle facts for the Puzzle Shelf (2026-12-29)
--
-- Printed on a puzzle's card at frenikadevon.com/puzzles, beside the
-- elimination type and difficulty it already shows:
--
--   eliminationCount  how many suspects or codes there are to cross off
--   clueCount         how many clues
--   clueType          'visual', 'math' or 'both' (CLUE_TYPES in
--                     config/puzzle-vault.php; frenikadevon holds the
--                     same keys)
--
-- NULL = not stated, and the card leaves that line off. Not in the
-- Definition of Done. Saved by a separate, guarded UPDATE in
-- api/details.php. Diagnostics > Database runs this file.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN eliminationCount INT UNSIGNED      NULL DEFAULT NULL,
    ADD COLUMN clueCount        SMALLINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN clueType         VARCHAR(10)       NULL DEFAULT NULL;

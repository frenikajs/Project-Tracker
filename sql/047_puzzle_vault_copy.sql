-- ============================================================
-- Project Tracker — Puzzle Vault copy
-- Run against: dbs15601515
--
-- The solver-facing text a project's Puzzle Vault entry is created from.
-- The /puzzle skill writes all four into Project Data.json; the import stores
-- them here, and "Create in Vault" on the project form sends them across.
-- Before this, the vault description was the project's marketing blurb and a
-- puzzle created from the form had no instruction, hints or completion note.
--
--   vaultDescription    → projects.description     (a short backstory summary)
--   vaultInstruction    → projects.instruction     ("Who is the last name standing?")
--   vaultHints          → notes rows               (a JSON array of strings, clue order)
--   vaultCompletionNote → projects.completion_note (the reveal)
--
-- Not shown on the form, not in the Definition of Done or the ! badge.
-- Written by a separate, guarded UPDATE in api/details.php (not the main
-- upsert), so a database that has not run this file yet still saves.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN vaultDescription    TEXT NULL DEFAULT NULL,
    ADD COLUMN vaultInstruction    TEXT NULL DEFAULT NULL,
    ADD COLUMN vaultHints          TEXT NULL DEFAULT NULL,
    ADD COLUMN vaultCompletionNote TEXT NULL DEFAULT NULL;

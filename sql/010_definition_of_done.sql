-- ============================================================
-- Project Tracker - Definition of Done: blocked flag + card aging
-- Run against: dbs15601515
--
-- Adds to Projects:
--   1. blocked          — card is blocked and may not advance forward
--   2. blockedReason     — free-text reason shown on the board
--   3. statusChangedAt   — when the card last CHANGED column (drives card
--                          aging; distinct from lastUpdated, which any edit resets)
--
-- No column is needed for the new "Other" product type — Details.productType
-- is already a VARCHAR that accepts any label.
--
-- The Definition of Done requirements (release date, price, landing page,
-- dropbox, listing, blurb, access code, sequence link, and the pinterest/blog/
-- socialMedia/email flags) all reference columns that already exist, so no
-- schema change is required for the gating itself — see config/dod.php.
-- ============================================================

ALTER TABLE Projects ADD COLUMN blocked         TINYINT(1)   NOT NULL DEFAULT 0 AFTER status;
ALTER TABLE Projects ADD COLUMN blockedReason   VARCHAR(500) NULL              AFTER blocked;
ALTER TABLE Projects ADD COLUMN statusChangedAt DATETIME     NULL              AFTER lastUpdated;

-- Seed a sane aging baseline for existing cards (treat their last edit as the
-- last column change until they next move).
UPDATE Projects SET statusChangedAt = lastUpdated WHERE statusChangedAt IS NULL;

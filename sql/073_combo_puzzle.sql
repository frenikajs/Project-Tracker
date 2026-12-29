-- ============================================================
-- Project Tracker — the Combo Puzzle (2026-12-04)
-- Run against: dbs15601515
--
-- A Combo Puzzle (Puzzle → Combo Puzzle, added under Diagnostics > Types) is a
-- printable elimination puzzle AND the same case played on the Puzzle Desk,
-- sold together on Etsy, Shopify and Patreon. It needs TWO codes:
--   Details.accessCode — the Puzzle Vault puzzle (hints, answer check), as for
--                        every elimination puzzle;
--   Details.deskCode   — the Desk case's code. The Desk admin makes its own
--                        Vault row for that code and refuses a code that
--                        belongs to a printable puzzle, so it must differ.
--
-- Also gives the type its registry defaults where they are still empty:
-- Simply Creative Puzzles, early-access spine, the elimination-puzzle DoD
-- profile, and Patreon (early access) + Etsy, Shopify and the Puzzle Desk
-- (launch). INSERT IGNORE / "IS NULL" never overwrite an edit. Safe to re-run.
-- ============================================================

ALTER TABLE Details ADD COLUMN deskCode VARCHAR(20) NULL AFTER solutionCode;

UPDATE ProductTypes t
   -- spineVariant is NOT NULL, default teaser_only: a type made in Diagnostics
   -- starts there, and a Combo Puzzle has Patreon early access.
   SET t.spineVariant = IF(t.spineVariant = 'teaser_only', 'early_access', t.spineVariant),
       t.engine       = COALESCE(t.engine, 'catalog'),
       t.dodProfile   = COALESCE(t.dodProfile, 'elimination_puzzle'),
       t.defaultChannelID = COALESCE(t.defaultChannelID,
           (SELECT c.channelID FROM Channels c WHERE c.slug = 'simply-creative-puzzles' LIMIT 1))
 WHERE t.typeName = 'Combo Puzzle';

INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT t.typeID, p.platformID, x.role, x.sortOrder
  FROM ProductTypes t
  JOIN (SELECT 'patreon' AS slug, 'early_access' AS role, 0 AS sortOrder
        UNION ALL SELECT 'etsy', 'launch', 1
        UNION ALL SELECT 'shopify', 'launch', 2
        UNION ALL SELECT 'puzzle-desk', 'launch', 3) x
  JOIN Platforms p ON p.slug = x.slug
 WHERE t.typeName = 'Combo Puzzle'
   AND NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypePlatforms) y WHERE y.typeID = t.typeID);

-- Verify: SELECT t.typeName, p.slug, ptp.role FROM ProductTypePlatforms ptp
--   JOIN ProductTypes t USING (typeID) JOIN Platforms p USING (platformID)
--  WHERE t.typeName = 'Combo Puzzle' ORDER BY ptp.sortOrder;

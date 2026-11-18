-- ============================================================
-- Project Tracker — Online Puzzle launches on Shopify, not Etsy (2026-11-18)
-- Run against: dbs15601515
--
-- An Online Puzzle (a Puzzle Desk case) is sold on Shopify: Etsy doesn't
-- allow selling access codes. Its default release platforms become Patreon
-- (early access), Shopify (launch) and the Puzzle Desk (launch); the Etsy row
-- takes Shopify's place in the same position. lib/registry-seed.php says the
-- same for a fresh registry, but the seed is insert-only and never changes a
-- type's defaults once set, so an existing database needs this file.
--
-- Only the TYPE's defaults change ("Use the type's defaults" on the form).
-- Projects already saved keep their own eCommerce Platforms rows.
--
-- DATA ONLY, so Diagnostics > Database never runs it: run it by hand.
-- Safe to re-run.
-- ============================================================

-- Shopify takes the Etsy row's place (same role, same sortOrder), unless the
-- type already lists Shopify.
UPDATE ProductTypePlatforms ptp
  JOIN ProductTypes t ON t.typeID = ptp.typeID AND t.typeName = 'Online Puzzle'
  JOIN Platforms e    ON e.platformID = ptp.platformID AND e.slug = 'etsy'
  JOIN Platforms s    ON s.slug = 'shopify'
   SET ptp.platformID = s.platformID, ptp.role = 'launch'
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT x.typeID FROM ProductTypePlatforms x
                                    JOIN Platforms xs ON xs.platformID = x.platformID AND xs.slug = 'shopify') y
                    WHERE y.typeID = t.typeID);

-- If Shopify was already listed, the Etsy row is simply removed.
DELETE ptp FROM ProductTypePlatforms ptp
  JOIN ProductTypes t ON t.typeID = ptp.typeID AND t.typeName = 'Online Puzzle'
  JOIN Platforms e    ON e.platformID = ptp.platformID AND e.slug = 'etsy';

-- A type that had neither gets Shopify as a launch platform at the end.
INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT t.typeID, p.platformID, 'launch',
       COALESCE((SELECT MAX(x.sortOrder) + 1 FROM ProductTypePlatforms x WHERE x.typeID = t.typeID), 0)
  FROM ProductTypes t, Platforms p
 WHERE t.typeName = 'Online Puzzle' AND p.slug = 'shopify';

-- Verify: SELECT t.typeName, p.slug, ptp.role, ptp.sortOrder FROM ProductTypePlatforms ptp
--   JOIN ProductTypes t USING (typeID) JOIN Platforms p USING (platformID)
--  WHERE t.typeName = 'Online Puzzle' ORDER BY ptp.sortOrder;

-- ============================================================
-- Project Tracker — Interactive Mystery launches on Shopify only (2026-11-18)
-- Run against: dbs15601515
--
-- An Interactive Mystery (an Immersive party game, played on guests' phones)
-- is sold only on Shopify, with no Patreon early access. Its default release
-- platforms become Shopify (launch) alone: the Etsy and Patreon rows go.
-- lib/registry-seed.php says the same for a fresh registry, but the seed is
-- insert-only and never changes a type's defaults once set.
--
-- Only the TYPE's defaults change ("Use the type's defaults" on the form).
-- Projects already saved keep their own eCommerce Platforms rows. With no
-- Patreon week its launch plan (spineVariant) becomes teaser_only, like Book.
--
-- DATA ONLY, so Diagnostics > Database never runs it: run it by hand.
-- Safe to re-run.
-- ============================================================

DELETE ptp FROM ProductTypePlatforms ptp
  JOIN ProductTypes t ON t.typeID = ptp.typeID AND t.typeName = 'Interactive Mystery'
  JOIN Platforms p    ON p.platformID = ptp.platformID AND p.slug IN ('etsy', 'patreon');

INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT t.typeID, p.platformID, 'launch',
       COALESCE((SELECT MAX(x.sortOrder) + 1 FROM ProductTypePlatforms x WHERE x.typeID = t.typeID), 0)
  FROM ProductTypes t, Platforms p
 WHERE t.typeName = 'Interactive Mystery' AND p.slug = 'shopify';

UPDATE ProductTypes SET spineVariant = 'teaser_only'
 WHERE typeName = 'Interactive Mystery' AND spineVariant = 'early_access';

-- Verify: SELECT typeName, spineVariant FROM ProductTypes WHERE typeName = 'Interactive Mystery';
-- Verify: SELECT t.typeName, p.slug, ptp.role, ptp.sortOrder FROM ProductTypePlatforms ptp
--   JOIN ProductTypes t USING (typeID) JOIN Platforms p USING (platformID)
--  WHERE t.typeName = 'Interactive Mystery' ORDER BY ptp.sortOrder;

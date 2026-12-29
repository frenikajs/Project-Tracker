-- ============================================================
-- Project Tracker — the Scavenger Hunt product type (2026-12-27)
-- Run against: dbs15601515
--
-- Registry > Planning gives every holiday an elimination puzzle, a mystery, an
-- escape room and a scavenger hunt. The first three have product types; this
-- adds the fourth, so a planned hunt can be added to the tracker. Top level (no
-- parent), sold on Etsy, on the Simply Creative Games product line, standard
-- Definition of Done, no Patreon early access. lib/registry-seed.php has the
-- same row for a fresh registry.
--
-- DATA ONLY, so Diagnostics > Database never runs it: run it by hand.
-- Safe to re-run; it never changes a Scavenger Hunt type that already has its
-- defaults set.
-- ============================================================

INSERT INTO ProductTypes (typeName, parentID, sortOrder)
SELECT 'Scavenger Hunt', NULL,
       COALESCE((SELECT e.sortOrder FROM (SELECT sortOrder FROM ProductTypes WHERE typeName = 'Escape Room') e), 60)
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypes WHERE typeName = 'Scavenger Hunt') x);

INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT t.typeID, p.platformID, 'launch', 0
  FROM ProductTypes t, Platforms p
 WHERE t.typeName = 'Scavenger Hunt' AND t.dodProfile IS NULL AND p.slug = 'etsy';

UPDATE ProductTypes
   SET spineVariant = 'teaser_only', engine = 'catalog', dodProfile = 'standard',
       defaultChannelID = (SELECT channelID FROM Channels WHERE slug = 'simply-creative-games')
 WHERE typeName = 'Scavenger Hunt' AND dodProfile IS NULL;

-- Verify: SELECT typeID, typeName, spineVariant, dodProfile, defaultChannelID FROM ProductTypes WHERE typeName = 'Scavenger Hunt';

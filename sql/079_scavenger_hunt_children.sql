-- ============================================================
-- Project Tracker — Scavenger Hunt becomes a parent type (2026-12-27)
-- Run against: dbs15601515
--
-- Diagnostics > Types now has Scavenger Hunt > Online Scavenger Hunt /
-- Printable Scavenger Hunt. The scavenger hunts on the yearly plan (Registry >
-- Planning) are the PRINTABLE ones. The registry defaults (product line, store)
-- and any to-do templates were still on the parent, and the planned rows still
-- said "Scavenger Hunt". This moves all of it to the children:
--   Printable Scavenger Hunt  everything Scavenger Hunt had: Etsy launch, the
--                             Simply Creative Games line, its to-do templates,
--                             and every project, planned release and idea.
--   Online Scavenger Hunt     the standard Definition of Done and the same
--                             product line. NO default stores: where it is sold
--                             is not decided yet (set them under Registry >
--                             Product Types).
--
-- DATA ONLY, so Diagnostics > Database never runs it: run it by hand, after
-- sql/077. Safe to re-run: it never replaces a product line or stores already
-- set on a child, and never touches a type's own to-do templates.
-- ============================================================

-- 1. The types, for a database that does not have them yet.
INSERT INTO ProductTypes (typeName, parentID, sortOrder)
SELECT 'Online Scavenger Hunt', p.typeID, p.sortOrder FROM (SELECT typeID, sortOrder FROM ProductTypes WHERE typeName = 'Scavenger Hunt') p
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypes WHERE typeName = 'Online Scavenger Hunt') x);
INSERT INTO ProductTypes (typeName, parentID, sortOrder)
SELECT 'Printable Scavenger Hunt', p.typeID, p.sortOrder FROM (SELECT typeID, sortOrder FROM ProductTypes WHERE typeName = 'Scavenger Hunt') p
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypes WHERE typeName = 'Printable Scavenger Hunt') x);

-- 2. The rules and the product line.
UPDATE ProductTypes SET dodProfile = 'standard' WHERE typeName IN ('Online Scavenger Hunt', 'Printable Scavenger Hunt') AND dodProfile IS NULL;
UPDATE ProductTypes c JOIN ProductTypes p ON p.typeID = c.parentID
   SET c.engine           = COALESCE(c.engine, p.engine, 'catalog'),
       c.spineVariant     = COALESCE(c.spineVariant, p.spineVariant),
       c.defaultChannelID = COALESCE(c.defaultChannelID, p.defaultChannelID)
 WHERE c.typeName IN ('Online Scavenger Hunt', 'Printable Scavenger Hunt');

-- 3. The default store, only for a Printable Scavenger Hunt that has none.
INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT c.typeID, tp.platformID, tp.role, tp.sortOrder
  FROM ProductTypes c
  JOIN ProductTypePlatforms tp ON tp.typeID = c.parentID
 WHERE c.typeName = 'Printable Scavenger Hunt'
   AND c.typeID NOT IN (SELECT typeID FROM (SELECT DISTINCT typeID FROM ProductTypePlatforms) has);

-- 4. The to-do templates tied to the parent now also apply to the printable.
INSERT IGNORE INTO TodoTypes (todoID, typeID)
SELECT tt.todoID, c.typeID
  FROM ProductTypes c
  JOIN TodoTypes tt ON tt.typeID = c.parentID
 WHERE c.typeName = 'Printable Scavenger Hunt';

-- 5. The projects, planned releases and ideas that say the old name.
UPDATE Details     SET productType = 'Printable Scavenger Hunt' WHERE productType = 'Scavenger Hunt';
UPDATE ReleasePlan SET productType = 'Printable Scavenger Hunt' WHERE productType = 'Scavenger Hunt';
UPDATE Ideas       SET productType = 'Printable Scavenger Hunt' WHERE productType = 'Scavenger Hunt';

-- 6. Tell the other apps' cached copies that the registry changed.
UPDATE RegistryMeta SET version = version + 1 WHERE id = 1;

-- Verify: SELECT typeName, dodProfile, engine, defaultChannelID FROM ProductTypes WHERE typeName LIKE '%Scavenger Hunt';
--         SELECT planYear, label, productType, releaseDate FROM ReleasePlan WHERE kind = 'scavenger_hunt' ORDER BY releaseDate;

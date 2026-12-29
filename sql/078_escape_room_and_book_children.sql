-- ============================================================
-- Project Tracker — Escape Room and Book become parent types (2026-12-27)
-- Run against: dbs15601515
--
-- Diagnostics > Types now has Escape Room > Online Escape Room / Printable
-- Escape Room, and Book > Puzzle Book. A project is always a child, but the
-- registry defaults (Definition of Done profile, product line, stores) and the
-- to-do templates were still on the parents, and the projects made before the
-- split still said "Escape Room". This moves all of it to the children:
--   Online Escape Room     everything Escape Room had: its rules (Room #, beta,
--                          Early Release, Access Live), product line and store.
--   Puzzle Book            everything Book had: Amazon launch, Shopify and
--                          Pop-up sale, the Simply Creative Puzzles line.
--   Printable Escape Room  the standard Definition of Done and the Simply
--                          Creative Escapes line. NO default stores: where it is
--                          sold is not decided yet (set them under Registry >
--                          Product Types).
--
-- RUN THIS BEFORE UPLOADING the files that go with it. The new code reads
-- "Escape Room" as Online Escape Room, and until this runs that type is graded
-- as a standard Etsy product.
--
-- DATA ONLY, so Diagnostics > Database never runs it: run it by hand.
-- Safe to re-run: it never replaces a product line or stores already set on a
-- child, and never touches a type's own to-do templates.
-- ============================================================

-- 1. The types, for a database that does not have them yet.
INSERT INTO ProductTypes (typeName, parentID, sortOrder)
SELECT 'Online Escape Room', p.typeID, p.sortOrder FROM (SELECT typeID, sortOrder FROM ProductTypes WHERE typeName = 'Escape Room') p
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypes WHERE typeName = 'Online Escape Room') x);
INSERT INTO ProductTypes (typeName, parentID, sortOrder)
SELECT 'Printable Escape Room', p.typeID, p.sortOrder FROM (SELECT typeID, sortOrder FROM ProductTypes WHERE typeName = 'Escape Room') p
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypes WHERE typeName = 'Printable Escape Room') x);
INSERT INTO ProductTypes (typeName, parentID, sortOrder)
SELECT 'Puzzle Book', p.typeID, p.sortOrder FROM (SELECT typeID, sortOrder FROM ProductTypes WHERE typeName = 'Book') p
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT typeID FROM ProductTypes WHERE typeName = 'Puzzle Book') x);

-- 2. The rules and the product line. Online Escape Room's profile is set even
--    though it already has one: it was created as "standard", which is wrong.
UPDATE ProductTypes SET dodProfile = 'escape_room' WHERE typeName = 'Online Escape Room';
UPDATE ProductTypes SET dodProfile = 'standard'    WHERE typeName IN ('Printable Escape Room', 'Puzzle Book') AND dodProfile IS NULL;
UPDATE ProductTypes c JOIN ProductTypes p ON p.typeID = c.parentID
   SET c.engine           = COALESCE(c.engine, p.engine, 'catalog'),
       c.spineVariant     = COALESCE(c.spineVariant, p.spineVariant),
       c.defaultChannelID = COALESCE(c.defaultChannelID, p.defaultChannelID)
 WHERE c.typeName IN ('Online Escape Room', 'Printable Escape Room', 'Puzzle Book');

-- 3. The default stores, only for a child that has none.
INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT c.typeID, tp.platformID, tp.role, tp.sortOrder
  FROM ProductTypes c
  JOIN ProductTypePlatforms tp ON tp.typeID = c.parentID
 WHERE c.typeName IN ('Online Escape Room', 'Puzzle Book')
   AND c.typeID NOT IN (SELECT typeID FROM (SELECT DISTINCT typeID FROM ProductTypePlatforms) has);

-- 4. The to-do templates tied to the parent now also apply to the child.
INSERT IGNORE INTO TodoTypes (todoID, typeID)
SELECT tt.todoID, c.typeID
  FROM ProductTypes c
  JOIN TodoTypes tt ON tt.typeID = c.parentID
 WHERE c.typeName IN ('Online Escape Room', 'Puzzle Book');

-- 5. The projects, planned releases and ideas that say the old name.
UPDATE Details     SET productType = 'Online Escape Room' WHERE productType = 'Escape Room';
UPDATE Details     SET productType = 'Puzzle Book'        WHERE productType = 'Book';
UPDATE ReleasePlan SET productType = 'Online Escape Room' WHERE productType = 'Escape Room';
UPDATE ReleasePlan SET productType = 'Puzzle Book'        WHERE productType = 'Book';
UPDATE Ideas       SET productType = 'Online Escape Room' WHERE productType = 'Escape Room';
UPDATE Ideas       SET productType = 'Puzzle Book'        WHERE productType = 'Book';

-- 6. Tell the other apps' cached copies that the registry changed.
UPDATE RegistryMeta SET version = version + 1 WHERE id = 1;

-- Verify: SELECT typeName, dodProfile, engine, defaultChannelID FROM ProductTypes WHERE typeName LIKE '%Escape Room' OR typeName LIKE '%Book';
--         SELECT p.projectName, d.productType FROM Details d JOIN Projects p ON p.projectID = d.projectID WHERE d.productType LIKE '%Escape Room' OR d.productType LIKE '%Book';

-- ============================================================
-- Project Tracker — the Puzzle Desk release platform
-- Run against: dbs15601515
--
-- puzzles.frenikadevon.com/desk is where an Online Puzzle (an online
-- elimination puzzle) is played and listed — its shelf, the way Puzzle Shelf
-- is the /puzzles shelf for an Elimination Puzzle (SPEC_PuzzleDesk.md §13).
-- Owned media, automated by the tracker: the + on the project form's Puzzle
-- Desk row lists the case (api/desk-listing.php), every Save re-copies it
-- (api/site-sync.php).
--
-- Data only (two rows), so Diagnostics > Database does not run it: run it by
-- hand, or press "Seed missing rows" under Registry > Health, which inserts
-- the platform (lib/registry-seed.php) but does NOT add it to Online Puzzle's
-- defaults once that type's defaults are set — the second INSERT below does.
-- Both are guarded, so running it twice changes nothing.
-- ============================================================

INSERT INTO Platforms (name, slug, kind, automation, publisher, charLimit, needsImage, utmSource, utmMedium, notes, sortOrder)
SELECT 'Puzzle Desk', 'puzzle-desk', 'owned_media', 'auto', 'tracker', NULL, 0, NULL, NULL,
       'puzzles.frenikadevon.com/desk, where an Online Puzzle is played; the tracker lists the case with the + on the Desk row (api/desk-listing.php).',
       COALESCE((SELECT s.sortOrder + 1 FROM (SELECT sortOrder FROM Platforms WHERE slug = 'puzzle-shelf') s), 155)
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT platformID FROM Platforms WHERE slug = 'puzzle-desk' OR name = 'Puzzle Desk') x);

-- Online Puzzle's default release platforms: Patreon (early access), Etsy
-- (launch) and now the Desk (launch), placed after the existing ones.
INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder)
SELECT t.typeID, p.platformID, 'launch',
       COALESCE((SELECT MAX(x.sortOrder) + 1 FROM ProductTypePlatforms x WHERE x.typeID = t.typeID), 0)
  FROM ProductTypes t, Platforms p
 WHERE t.typeName = 'Online Puzzle' AND p.slug = 'puzzle-desk';

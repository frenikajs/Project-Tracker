-- ============================================================
-- Project Tracker — Printables product types
-- Run against: dbs15601515
--
-- Adds the parent 'Printables' and its three children: Stickers, Trackers,
-- Journal. A project is always a leaf (sql/031), so a project is a 'Stickers'
-- or a 'Journal', never a 'Printables'.
--
-- What a printable does NOT have — difficulty, landing page, access code, link,
-- special page, mystery/puzzle shelf, expansion pack, host pack — is decided in
-- code by name, not stored here: PRINTABLES_TYPES / isPrintablesType() in
-- config/dod.php (the Definition of Done) and js/dod.js, and the form's
-- hiddenForPrintables() in js/project-form.js. Renaming one of these types in
-- Diagnostics therefore needs that list changed too.
--
-- DATA ONLY, SO DIAGNOSTICS > DATABASE WILL NOT RUN IT. The migration runner
-- only runs files that CREATE TABLE / ADD COLUMN something missing. Run this by
-- hand, or add the four types under Diagnostics > Types (Printables first, then
-- the three children with Printables as their parent). Re-runnable: INSERT
-- IGNORE skips names that already exist (typeName is UNIQUE).
--
-- sortOrder slots the group between Escape Room (30) and Other (40).
-- ============================================================

INSERT IGNORE INTO ProductTypes (typeName, sortOrder) VALUES
    ('Printables', 35),
    ('Stickers',   36),
    ('Trackers',   37),
    ('Journal',    38);

UPDATE ProductTypes c
  JOIN ProductTypes p ON p.typeName = 'Printables'
   SET c.parentID = p.typeID
 WHERE c.typeName IN ('Stickers', 'Trackers', 'Journal');

-- ── Verify ───────────────────────────────────────────────────────────────────
-- Expect Printables with no parent, then its three children under it.
SELECT c.typeID, c.typeName, p.typeName AS parent, c.sortOrder
  FROM ProductTypes c
  LEFT JOIN ProductTypes p ON p.typeID = c.parentID
 WHERE 'Printables' IN (c.typeName, p.typeName)
 ORDER BY c.sortOrder;

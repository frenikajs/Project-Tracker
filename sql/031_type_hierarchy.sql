-- ============================================================
-- Project Tracker — Parent / child product types
-- Run against: dbs15601515
--
-- Adds:
--   1. ProductTypes.parentID — a self-reference making the flat type list two
--      levels deep. NULL = a top-level (parent) type.
--   2. Renames 'Online Sequence' to 'Online Mystery', carrying every project
--      that uses it across in the same transaction.
--   3. Seeds the four parents (Mystery, Puzzle, Escape Room, Other) and the
--      two new mystery children (Interactive Mystery, Combo Mystery), and
--      attaches the existing types to their parents.
--
-- WHY. The flat list had grown past the point where a toggle of equal-weight
-- pills said anything: 'Elimination Puzzle' and 'Printable Mystery' sat beside
-- each other as if they were the same KIND of choice. Grouping them under the
-- thing they actually are makes the toggle readable and leaves room to add a
-- fifth mystery without the control getting longer in the only direction that
-- matters.
--
-- A PROJECT IS ALWAYS A LEAF. Details.productType still stores one type NAME,
-- and the form only ever offers types with no children — so a project is a
-- 'Printable Mystery', never a 'Mystery'. 'Escape Room' and 'Other' have no
-- children, which makes them leaves and selectable in their own right; give
-- either one a child later and it stops being selectable, so move the existing
-- projects first (api/product-types.php refuses a rename that would strand
-- them, and the form keeps an unrecognised saved type checked regardless).
--
-- THE RENAME IS A RENAME, NOT A NEW TYPE. 'Online Sequence' and 'Online
-- Mystery' are one thing under two names: the row keeps its typeID, so its
-- to-do templates (TodoTypes) follow it, and Details.productType is rewritten
-- in step exactly as api/product-types.php's rename does — projects store the
-- type by NAME and would otherwise silently orphan. Old Project Data.json
-- bundles still say 'Online Sequence'; canonicalProductType() in config/dod.php
-- accepts it as a legacy alias so an import lands on the renamed type instead
-- of inventing a duplicate.
--
-- ON DELETE SET NULL, not CASCADE: deleting a parent must not silently delete
-- the products under it. The children become top-level and visible, which is a
-- state somebody can see and fix. api/product-types.php refuses the delete
-- outright while a type still has children, so this is the backstop, not the
-- plan.
-- ============================================================

-- 1. The self-reference ───────────────────────────────────────────────────────
ALTER TABLE ProductTypes
    ADD COLUMN parentID INT NULL AFTER typeName;

ALTER TABLE ProductTypes
    ADD CONSTRAINT fk_producttypes_parent FOREIGN KEY (parentID)
        REFERENCES ProductTypes(typeID) ON DELETE SET NULL ON UPDATE CASCADE;

-- 2. Online Sequence → Online Mystery (row and every project using it) ────────
UPDATE ProductTypes SET typeName    = 'Online Mystery' WHERE typeName    = 'Online Sequence';
UPDATE Details      SET productType = 'Online Mystery' WHERE productType = 'Online Sequence';

-- 3. The parents ─────────────────────────────────────────────────────────────
-- sortOrder leaves room for each parent's children immediately below it, so the
-- flat `ORDER BY sortOrder` the API already uses yields parent-then-children.
INSERT IGNORE INTO ProductTypes (typeName, sortOrder) VALUES
    ('Mystery',     10),
    ('Puzzle',      20),
    ('Escape Room', 30),
    ('Other',       40);

-- 4. The two new mystery children ────────────────────────────────────────────
INSERT IGNORE INTO ProductTypes (typeName, sortOrder) VALUES
    ('Interactive Mystery', 13),
    ('Combo Mystery',       14);

-- 5. Attach the children and slot them under their parent ────────────────────
UPDATE ProductTypes c
  JOIN ProductTypes p ON p.typeName = 'Mystery'
   SET c.parentID  = p.typeID,
       c.sortOrder = CASE c.typeName
                        WHEN 'Printable Mystery'   THEN 11
                        WHEN 'Online Mystery'      THEN 12
                        WHEN 'Interactive Mystery' THEN 13
                        ELSE 14
                     END
 WHERE c.typeName IN ('Printable Mystery', 'Online Mystery', 'Interactive Mystery', 'Combo Mystery');

UPDATE ProductTypes c
  JOIN ProductTypes p ON p.typeName = 'Puzzle'
   SET c.parentID  = p.typeID,
       c.sortOrder = CASE c.typeName WHEN 'Elimination Puzzle' THEN 21 ELSE 22 END
 WHERE c.typeName IN ('Elimination Puzzle', 'Online Puzzle');

-- 6. The default for a Details row that names no type ────────────────────────
ALTER TABLE Details MODIFY COLUMN productType VARCHAR(50) NOT NULL DEFAULT 'Online Mystery';

-- ── Verify ───────────────────────────────────────────────────────────────────
-- Expect ten rows, parents first with parentID NULL, each child directly under
-- its parent, and no row still named 'Online Sequence'.
SELECT c.typeID, c.typeName, p.typeName AS parent, c.sortOrder
  FROM ProductTypes c
  LEFT JOIN ProductTypes p ON p.typeID = c.parentID
 ORDER BY c.sortOrder ASC, c.typeID ASC;

SELECT productType, COUNT(*) AS projects FROM Details GROUP BY productType;

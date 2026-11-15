-- ============================================================
-- Project Tracker - Let one To-Do template belong to SEVERAL types
-- Run against: dbs15601515
-- Requires sql/016_product_types.sql to have been run first.
--
-- Replaces the single Todos.typeID with a join table. The "no rows = applies to
-- every type" rule carries over from typeID NULL, so nothing changes for
-- templates that were never scoped to a type.
-- ============================================================

-- 1. One row per (template, type) ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS TodoTypes (
    todoID INT NOT NULL,
    typeID INT NOT NULL,
    PRIMARY KEY (todoID, typeID),
    FOREIGN KEY (todoID) REFERENCES Todos(todoID)
        ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (typeID) REFERENCES ProductTypes(typeID)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Carry over whatever sql/016 assigned ────────────────────────────────────
INSERT IGNORE INTO TodoTypes (todoID, typeID)
SELECT todoID, typeID FROM Todos WHERE typeID IS NOT NULL;

-- 3. Cleanup — the old column is no longer read by any code ──────────────────
-- These two are HOUSEKEEPING ONLY. The app works whether or not they run, so if
-- either errors (e.g. the constraint was never created because sql/016 stopped
-- early), ignore it and carry on — steps 1 and 2 above are what matter.
ALTER TABLE Todos DROP FOREIGN KEY fk_todos_type;
ALTER TABLE Todos DROP COLUMN typeID;

-- ── Verify ───────────────────────────────────────────────────────────────────
-- The first must return a row. The second lists what carried over from 016 and
-- is allowed to be empty (it will be, if no template was ever scoped to a type).
SHOW TABLES LIKE 'TodoTypes';
SELECT * FROM TodoTypes;

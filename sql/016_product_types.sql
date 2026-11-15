-- ============================================================
-- Project Tracker - Manage product Types + scope To-Do templates to a Type
-- Run against: dbs15601515
--
-- Adds:
--   1. ProductTypes  — the managed list of project types (was hardcoded radios)
--   2. Todos.typeID  — which type a to-do template belongs to (NULL = all types)
--   3. Widens Details.productType so longer type names fit
-- ============================================================

-- 1. Managed type list ────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS ProductTypes (
    typeID    INT AUTO_INCREMENT PRIMARY KEY,
    typeName  VARCHAR(50) NOT NULL,
    sortOrder INT         NOT NULL DEFAULT 0,
    createdAt DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_productTypes_name (typeName)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO ProductTypes (typeName, sortOrder) VALUES
    ('Elimination Puzzle', 0),
    ('Printable Mystery',  1),
    ('Online Sequence',    2),
    ('Online Puzzle',      3);

-- 2. Scope each to-do template to a type ─────────────────────────────────────
-- NULL means "applies to every type", which is what all existing rows become,
-- so nothing disappears from a project that already tracks these to-dos.
ALTER TABLE Todos ADD COLUMN typeID INT NULL AFTER todoText;

ALTER TABLE Todos
    ADD CONSTRAINT fk_todos_type FOREIGN KEY (typeID) REFERENCES ProductTypes(typeID)
        ON DELETE CASCADE ON UPDATE CASCADE;

-- 3. Type names are now user-defined and longer than the old 20-char cap ─────
ALTER TABLE Details MODIFY COLUMN productType VARCHAR(50) NOT NULL DEFAULT 'Online Sequence';

-- ── Verify ───────────────────────────────────────────────────────────────────
-- Run these after the statements above. Both must return a row; if either comes
-- back empty, that part didn't apply and Diagnostics > Types will fail to load.
-- Note the statements above are NOT re-runnable as a block: the CREATE and the
-- INSERT are guarded, but re-running an ALTER that already applied errors out
-- (harmlessly). Re-run only the specific statement that's missing.
SHOW TABLES LIKE 'ProductTypes';
SHOW COLUMNS FROM Todos LIKE 'typeID';

-- ============================================================
-- Project Tracker — To-do templates linked to a project field
-- Run against: dbs15601515
--
-- Adds Todos.linkedField — the key of ONE project field (see TODO_LINK_FIELDS
-- in config/todo-fields.php) that completes the to-do on its own. "Save real
-- product images" linked to the product image is done the moment a project
-- has one, with nobody ticking anything.
--
-- The completion is DERIVED, never written: api/project-todos.php reports a
-- linked to-do as completed while its field is filled, OR'd with the manual
-- tick in ProjectTodos. So clearing the field reopens it (unless somebody also
-- ticked it by hand), and there is no backfill to run — every project already
-- holding the value reads as done the first time it is opened.
--
-- The key is a name from the config list, not a column name: the product image
-- has no column (the files are the record), and a list keeps the dropdown to
-- fields that mean something. NULL = not linked, which is every existing row.
-- ============================================================

ALTER TABLE Todos
    ADD COLUMN linkedField VARCHAR(40) NULL;

-- ============================================================
-- Project Tracker - Replace statuses with Kanban columns
-- Run against: dbs15601515
--
-- Old statuses:  Draft, Idea, In Progress, Live
-- New Kanban columns:  Backlog, Next, In Progress, Review, Done
--
-- Mapping of existing rows:
--   Draft        → Backlog   (unstarted / dumping ground)
--   Idea         → Backlog
--   In Progress  → In Progress (unchanged)
--   Live         → Done       (shipped)
--   NULL / other → Backlog
-- ============================================================

-- Widen the column so every new label fits comfortably, and set the new default.
ALTER TABLE Projects
  MODIFY COLUMN status VARCHAR(20) NULL DEFAULT 'Backlog';

UPDATE Projects SET status = 'Backlog' WHERE status IN ('Draft', 'Idea');
UPDATE Projects SET status = 'Done'    WHERE status = 'Live';

-- Anything that wasn't a recognized old status (incl. NULL) lands in Backlog.
UPDATE Projects
  SET status = 'Backlog'
  WHERE status IS NULL
     OR status NOT IN ('Backlog', 'Next', 'In Progress', 'Review', 'Done');

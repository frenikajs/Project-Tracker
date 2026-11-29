-- ============================================================
-- Project Tracker — Marketing prompts marked done
-- Run against: dbs15601515
--
-- The Content Generator's prompts flagged "Send to projects" are listed in
-- every project's Marketing card (api/project-prompts.php), with
-- {project_name} filled in. The prompts themselves live in the Content app
-- and are fetched on every load; all this table holds is which ones a project
-- has finished with, so ✓ Done takes a prompt off THAT project's list only.
--
-- promptID is the Content app's prompts.id — no FK, it is another database.
-- A prompt deleted over there simply stops being listed; its rows here are
-- harmless and never read.
--
-- Safe to re-run.
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectPromptsDone (
    projectID INT      NOT NULL,
    promptID  INT      NOT NULL,
    doneAt    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (projectID, promptID),

    -- Matches how Details hangs off Projects: deleting a project takes its
    -- done marks with it.
    CONSTRAINT fk_prompt_done_project FOREIGN KEY (projectID)
        REFERENCES Projects(projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Project Tracker — Patreon posts copy (2026-11-11)
-- Run against: dbs15601515
--
-- The puzzle skill writes four Patreon posts per elimination puzzle (Coming
-- Soon, Sneak Peek, Sale, Review) into Project Data.json as `patreonPosts`.
-- The import stores them here (api/patreon-posts.php) and the project form's
-- Patreon Posts card lists them with their date and a Copy button.
--
-- One row per (project, post). The post's DATE is not stored as a fact of its
-- own: `dateKey` names the ProjectDates milestone it publishes on
-- (patreon_coming_soon, patreon_sneak_peek, patreon_live, patreon_review), so a
-- release date that slips moves the post with the rest of the plan.
-- `postDate` is only the fallback for a post whose milestone is missing.
--
-- Diagnostics > Database runs this file (it creates a table).
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectPatreonPosts (
    postID     INT AUTO_INCREMENT PRIMARY KEY,
    projectID  INT NOT NULL,
    postKey    VARCHAR(30)  NOT NULL,          -- coming_soon | sneak_peek | sale | review (or a custom key)
    title      VARCHAR(255) NOT NULL,          -- the Patreon post title, e.g. "Sneak Peek :: It Wasn't the Bride"
    body       TEXT         NOT NULL,          -- the post copy; {puzzle_vault_link} / {etsy_link} filled in on read
    dateKey    VARCHAR(50)  NULL,              -- the ProjectDates milestone it publishes on
    postDate   DATE         NULL,              -- fallback date when that milestone is missing
    sortOrder  INT          NOT NULL DEFAULT 0,
    updatedAt  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_project_post (projectID, postKey),
    CONSTRAINT fk_patreon_posts_project FOREIGN KEY (projectID)
        REFERENCES Projects (projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

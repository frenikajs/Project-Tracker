-- ============================================================
-- Project Tracker: launch posts (2026-12-27, docs/Launch_Posts_Plan.md)
--
-- The three Instagram posts of a launch (Coming Soon, Available Now, Last
-- Call). The bundle import stores their captions from `launchPosts`; the
-- form's "Images are ready" button finds each picture in the project's Dropbox
-- Images folder and schedules the post in the Content app
-- (lib/launch-posts.php).
--
-- The planned date is not stored: it is worked out from the dates the project
-- already holds. `sentAt` is the time last asked for, `scheduledAt` the time
-- the Content app gave (it moves a post that would land on another one), and
-- the two hashes say whether the caption or picture changed since it was sent.
--
-- Diagnostics > Database runs this file (it creates a table).
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectLaunchPosts (
    launchPostID INT AUTO_INCREMENT PRIMARY KEY,
    projectID    INT NOT NULL,
    postKey      VARCHAR(30)  NOT NULL,          -- coming_soon | available_now | last_call
    caption      TEXT         NOT NULL,
    hashtags     VARCHAR(1000) NULL,
    postTime     CHAR(5)      NOT NULL DEFAULT '12:00',   -- America/Chicago
    postDate     DATE         NULL,              -- last_call only: overrides the holiday rule
    status       VARCHAR(20)  NOT NULL DEFAULT 'waiting', -- waiting | scheduled | published | cancelled | removed | draft | failed | missed
    sentAt       DATETIME     NULL,
    scheduledAt  DATETIME     NULL,
    captionSha   CHAR(40)     NULL,
    imageSha     CHAR(40)     NULL,
    imageFiles   VARCHAR(255) NULL,              -- the Dropbox file names it was made from
    lastError    VARCHAR(500) NULL,
    updatedAt    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_project_launch_post (projectID, postKey),
    CONSTRAINT fk_project_launch_posts_project FOREIGN KEY (projectID)
        REFERENCES Projects (projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

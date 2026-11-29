-- ============================================================
-- Project Tracker — several blog posts per project (2026-11-11)
-- Run against: dbs15601515
--
-- The puzzle skill now writes FOUR blog posts per elimination puzzle into
-- Project Data.json as `blogPosts` (craft = behind the design, T-14; launch,
-- T; tips = best times to do one, T+1; evergreen SEO post, T+14). Each is
-- created on blog.frenikadevon.com as a scheduled post linked to the project
-- by its slug, exactly like the single tips post (sql/043) was. The blog's
-- project-api.php already allows several posts per project (it addresses each
-- by its own id + the project slug), so nothing changes on the blog.
--
-- One row per (project, post). `dateKey` names the Important Date it
-- publishes on, so a rescheduled plan moves it. The blog* columns are what
-- was last sent / last heard back, for the form's Blog Posts card and so a
-- Save that changed nothing sends nothing (lib/blog-link.php).
--
-- The existing single post on Details (sql/043) is copied in as `tips`; the
-- Details columns are left in place, unused from now on.
--
-- Diagnostics > Database runs this file (it creates a table).
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectBlogPosts (
    blogRowID    INT AUTO_INCREMENT PRIMARY KEY,
    projectID    INT NOT NULL,
    postKey      VARCHAR(30)  NOT NULL,       -- craft | launch | tips | evergreen (or a custom key)
    postJson     MEDIUMTEXT   NULL,           -- the blog Import Post JSON; NULL once the blog deleted it
    title        VARCHAR(500) NULL,
    dateKey      VARCHAR(50)  NULL,           -- the ProjectDates milestone it publishes on
    blogPostId   INT          NULL,           -- the blog's post id once created
    blogPostAt   DATETIME     NULL,           -- the publish time last sent
    blogImageSha CHAR(40)     NULL,           -- the featured image last sent
    blogStatus   VARCHAR(20)  NULL,           -- scheduled | published | draft | deleted (as last heard)
    blogUrl      VARCHAR(500) NULL,
    blogEditUrl  VARCHAR(500) NULL,
    lastError    VARCHAR(500) NULL,
    sortOrder    INT          NOT NULL DEFAULT 0,
    updatedAt    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_project_blog_post (projectID, postKey),
    CONSTRAINT fk_project_blog_posts_project FOREIGN KEY (projectID)
        REFERENCES Projects (projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Carry the single tips post over (sql/043 columns), link and all.
INSERT IGNORE INTO ProjectBlogPosts (projectID, postKey, postJson, dateKey, blogPostId, blogPostAt, blogImageSha, sortOrder)
SELECT projectID, 'tips', blogPostJson, 'blog_tips_post', blogPostId, blogPostAt, blogImageSha, 30
  FROM Details
 WHERE blogPostId IS NOT NULL OR (blogPostJson IS NOT NULL AND blogPostJson <> '');

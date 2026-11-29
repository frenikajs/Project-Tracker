-- ============================================================
-- Project Tracker — Blog link
-- Run against: dbs15601515
--
-- A project's own blog post on blog.frenikadevon.com — the "best times to do
-- an elimination puzzle" post the puzzle skill writes into Project Data.json
-- as `blogPost`. lib/blog-link.php creates it through the blog's
-- project-api.php and then keeps it in step:
--
--   blogPostJson  the post as imported (the blog's Import Post JSON). Kept so
--                 a create that failed (blog down, token missing) is retried
--                 on the next Save instead of being lost with the import.
--   blogPostId    the blog's posts.id once created. NULL = not created yet.
--   blogPostAt    the publish time last sent ('YYYY-MM-DD HH:MM:00'), so a
--                 Save only moves the post when the date actually changed.
--   blogImageSha  sha1 of the `blog` product-image size last sent, so the
--                 same image is never uploaded twice.
--
-- Written only by lib/blog-link.php's own guarded statements, never by the
-- api/details.php upsert, so a database that has not run this file yet still
-- saves — it just has no blog link.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN blogPostJson MEDIUMTEXT NULL DEFAULT NULL,
    ADD COLUMN blogPostId INT NULL DEFAULT NULL,
    ADD COLUMN blogPostAt DATETIME NULL DEFAULT NULL,
    ADD COLUMN blogImageSha CHAR(40) NULL DEFAULT NULL;

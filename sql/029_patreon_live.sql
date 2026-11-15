-- ============================================================
-- Project Tracker — Patreon Live gate
-- Run against: dbs15601515
--
-- Adds Details.patreonLive — "the Patreon AVAILABLE NOW post is confirmed up".
--
-- WHY IT EXISTS. The launch playbook used to publish the Etsy listing early
-- (T-3) "for SEO indexing". That has been retimed: the listing is now fully
-- built and SEO'd at T-20 but stays a DRAFT in Etsy until launch day, and is
-- only published once the Patreon drop is confirmed live. A drafted-but-
-- published listing is still findable and buyable even when nothing announces
-- it, which was quietly undercutting the Patreon-exclusive window.
--
-- WHY IT IS A FLAG AND NOT A DATE. Projects.patreonReleaseDate already holds
-- the PLAN (and is the `patreon_live` milestone in importantDates). This is the
-- CONFIRMATION — somebody looked at the Patreon page and saw the post. A date
-- that has passed is not evidence the post went out; that is the whole failure
-- this gate exists to catch, so the two are deliberately separate facts.
--
-- IT IS A REVIEW REQUIREMENT, not a Done one (config/dod.php, mirrored in
-- js/dod.js). For every non-puzzle type Review already requires `listing`, and
-- the project-data spec now forbids writing a listing URL while patreonLive is
-- false — so the two land together and the gate is consistent either way round.
--
-- BACKFILL: every card already in Done shipped under the old rule and its
-- Patreon drop demonstrably went out, so it is set true rather than being
-- re-graded against a rule that did not exist when it launched. Cards in
-- Review and earlier are deliberately LEFT FALSE: those are exactly the ones
-- this gate is meant to hold, and backfilling them true would be a claim
-- nobody checked.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN patreonLive TINYINT(1) NOT NULL DEFAULT 0 AFTER patreonListing;

UPDATE Details d
    JOIN Projects p ON p.projectID = d.projectID
   SET d.patreonLive = 1
 WHERE p.status = 'Done';

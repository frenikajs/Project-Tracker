-- ============================================================
-- Project Tracker — Short Blurb (hello Quick Cards)
-- Run against: dbs15601515
--
-- Details.shortBlurb — one line of up to 75 characters, the only text on a
-- Quick Card: the phone-only cards at the top of hello.frenikadevon.com, added
-- with the form's "Add to Quick Cards" button (api/hello-quick-cards.php →
-- frenikadevon's quick-cards-api.php). The long Blurb is too long for a card.
--
-- Written by a separate, guarded UPDATE in api/details.php (not the main
-- upsert), so a database that has not run this file yet still saves.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN shortBlurb VARCHAR(75) NULL DEFAULT NULL AFTER blurb;

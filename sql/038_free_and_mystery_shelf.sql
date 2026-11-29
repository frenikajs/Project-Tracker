-- ============================================================
-- Project Tracker — Free lead magnet + /mystery shelf
-- Run against: dbs15601515
--
-- Details.freeOn — which frenikadevon page this project is the FREE gift for,
-- the thing people get for joining the mailing list:
--     'puzzles' → the free puzzle shown on frenikadevon.com/puzzles
--     'mystery' → the free mini mystery shown on frenikadevon.com/mystery
--     NULL      → not a freebie (every existing project)
-- ONE project per page: api/details.php clears the value from any other project
-- when one is chosen, and frenikadevon's catalog-sync-api.php does the same on
-- its side. A page is a value rather than a yes/no because the free "mini
-- mystery" has been an elimination puzzle (The Code Isn't 384) — so the product
-- type cannot decide which page a freebie belongs on.
--
-- Details.mysteryShelf — list this mystery on the /mystery shelf (grouped under
-- its Theme there, shown from its Etsy release date). Opt-in per project: not
-- every mystery belongs on that page.
--
-- Both are written by a separate, guarded UPDATE in api/details.php (not the
-- main upsert), so a database that has not run this file yet still saves.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN freeOn VARCHAR(10) NULL DEFAULT NULL AFTER isSpecial;

ALTER TABLE Details
    ADD COLUMN mysteryShelf TINYINT(1) NOT NULL DEFAULT 0 AFTER freeOn;

-- ============================================================
-- Project Tracker - Add-On, the mysteries' third pack (2026-11-29)
-- Run against: dbs15601515
--
-- Expansion Pack and Host Pack's sibling, offered to the Mystery types
-- (Printable / Online / Interactive / Combo Mystery):
--
--   addOn      the project has an Add-On sold as its own product
--   addOnLink  where it is sold (link or notes), kept out of `listing`
--              for the same reason expansionLink / hostPackLink are
--   addOnSlug  its own Etsy SKU slug (32 max, default <slug>-addon), so
--              Metrics can file its sales apart from the game; unique
--              across every project slug and every other pack slug
--
-- Not in the Definition of Done or the `!` badge. Saved by a separate,
-- guarded UPDATE in api/details.php (only when `addOn` is sent), so a
-- database without this file still saves. Diagnostics > Database runs it.
-- ============================================================

ALTER TABLE Details
    ADD COLUMN addOn     TINYINT(1)   NOT NULL DEFAULT 0,
    ADD COLUMN addOnLink VARCHAR(250) NULL DEFAULT NULL,
    ADD COLUMN addOnSlug VARCHAR(32)  NULL DEFAULT NULL;

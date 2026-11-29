-- ============================================================
-- Project Tracker — A website for the umbrella (Frenika Devon)
-- Run against: dbs15601515
--
-- Brands and channels got a `website` in sql/052. The umbrella is not a brand
-- and has no row of its own, so its website lives on RegistryMeta, the
-- registry's single row (id = 1).
--
-- The UPDATE copies the umbrella's "Own Website" account link (frenikadevon.com)
-- into it, only while it is still empty. The account row is NOT deleted:
-- remove it on Registry > Platforms & Accounts once the website looks right.
--
-- Safe to re-run (Diagnostics > Database skips whatever already exists).
-- ============================================================

ALTER TABLE RegistryMeta ADD COLUMN umbrellaWebsite VARCHAR(500) NULL;

INSERT IGNORE INTO RegistryMeta (id, version) VALUES (1, 1);

UPDATE RegistryMeta m
  JOIN (SELECT a.url
          FROM PlatformAccounts a
          JOIN Platforms p ON p.platformID = a.platformID AND p.slug = 'own-website'
         WHERE a.ownerType = 'umbrella' AND a.url IS NOT NULL
         ORDER BY a.accountID
         LIMIT 1) x
   SET m.umbrellaWebsite = x.url
 WHERE m.id = 1 AND m.umbrellaWebsite IS NULL;

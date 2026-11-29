-- ============================================================
-- Project Tracker — A website for each brand and channel
-- Run against: dbs15601515
--
-- A brand's or channel's own website used to be stored as a PlatformAccounts
-- row on the "Own Website" platform, which filled the Accounts list with
-- things that are not accounts. Accounts are now for handles on platforms;
-- the website is a field on the brand or channel itself.
--
-- The "Own Website" PLATFORM stays: product types still name it as where they
-- release (Escape Room, Calculator, Licence, Service).
--
-- The two UPDATEs copy each existing Own Website account's link into the new
-- field, only where the field is still empty. They do NOT delete the account
-- rows: remove those on Registry > Platforms & Accounts once the websites
-- look right. The umbrella (frenikadevon.com) has no brand row, so its
-- account stays where it is.
--
-- Safe to re-run (Diagnostics > Database skips whatever already exists).
-- ============================================================

ALTER TABLE Brands   ADD COLUMN website VARCHAR(500) NULL AFTER tagline;
ALTER TABLE Channels ADD COLUMN website VARCHAR(500) NULL AFTER description;

UPDATE Brands b
  JOIN PlatformAccounts a ON a.ownerType = 'brand' AND a.brandID = b.brandID
  JOIN Platforms p ON p.platformID = a.platformID AND p.slug = 'own-website'
   SET b.website = a.url
 WHERE b.website IS NULL AND a.url IS NOT NULL;

UPDATE Channels c
  JOIN PlatformAccounts a ON a.ownerType = 'channel' AND a.channelID = c.channelID
  JOIN Platforms p ON p.platformID = a.platformID AND p.slug = 'own-website'
   SET c.website = a.url
 WHERE c.website IS NULL AND a.url IS NOT NULL;

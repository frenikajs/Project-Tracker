-- ============================================================
-- Project Tracker — Escape Room fields
-- Run against: dbs15601515
--
-- An Escape Room is a completely different kind of project from the rest of
-- the board. It has no Etsy or Patreon release, no access code, no Etsy or
-- Patreon listing, no sequence link and no special page. Instead it has:
--
--   roomNumber        "Room #" — the number the METRICS app files the room's
--                     sales and revenue under (escape_room_daily.room_number
--                     over there). It is the ONLY link between the two apps,
--                     so it is UNIQUE: two projects claiming Room #3 would split
--                     one room's revenue between them. NULLs are exempt from a
--                     UNIQUE index in MySQL, so every non-room project can leave
--                     it empty. There is no upper limit on how many rooms exist.
--   betaStartDate     The beta testing window — when beta users play the room.
--   betaEndDate       The window's END is the Review gate: a room may not enter
--                     Review until it has passed (config/dod.php).
--   earlyReleaseDate  When the room opens early, at earlyReleasePrice.
--   earlyReleasePrice
--   accessLiveDate    When the room goes live for everyone. The Done gate, and
--                     what a Done room archives from (api/projects.php).
--
-- WHY ON `Details` AND NOT BESIDE Projects.releaseDate. `releaseDate` IS the
-- Etsy release date — the Metrics feed (api/released-projects.php) offers every
-- project that has one as somewhere to attribute ETSY revenue. Storing a room's
-- live date there would put every escape room into the Etsy dropdown. These are
-- per-type fields, and per-type fields live on Details.
--
-- THE ROOM PAGE IS NOT A NEW COLUMN. It is Projects.landingPage, relabelled
-- "Room Page" on the form for this type: it is still "where this product is
-- sold from", and keeping it there means the UTM campaign links keep working
-- for rooms with no change at all.
--
-- No backfill: every column is new and optional. Existing Escape Room projects
-- simply show the empty fields the next time they are opened.
-- ============================================================

ALTER TABLE Details
  ADD COLUMN roomNumber        INT UNSIGNED  NULL DEFAULT NULL,
  ADD COLUMN betaStartDate     DATE          NULL DEFAULT NULL,
  ADD COLUMN betaEndDate       DATE          NULL DEFAULT NULL,
  ADD COLUMN earlyReleaseDate  DATE          NULL DEFAULT NULL,
  ADD COLUMN earlyReleasePrice DECIMAL(10,2) NULL DEFAULT NULL,
  ADD COLUMN accessLiveDate    DATE          NULL DEFAULT NULL,
  ADD UNIQUE KEY uq_details_room_number (roomNumber);

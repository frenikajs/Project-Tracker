-- ============================================================
-- Project Tracker — TPT (Teachers Pay Teachers) as a sales platform (2026-11-15)
-- Run against: dbs15601515
--
-- The project form's eCommerce Platforms section offers the registry's Sales
-- Platforms; TPT joins them here. DATA ONLY, so Diagnostics > Database never
-- runs it: run it by hand, or press Registry > Health > Seed missing rows
-- (lib/registry-seed.php has the same row). Safe to re-run.
-- ============================================================

INSERT INTO Platforms (name, slug, kind, automation, publisher, charLimit, needsImage, utmSource, utmMedium, notes, sortOrder)
SELECT 'TPT', 'tpt', 'sales', 'manual', NULL, NULL, 0, NULL, NULL,
       'Teachers Pay Teachers. Its sales are typed into Metrics per product (platform_project_daily).',
       COALESCE((SELECT s.sortOrder + 1 FROM (SELECT sortOrder FROM Platforms WHERE slug = 'amazon-kdp') s), 45)
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT platformID FROM Platforms WHERE slug = 'tpt' OR name = 'TPT') x);

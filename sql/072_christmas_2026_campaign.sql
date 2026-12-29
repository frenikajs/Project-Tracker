-- ============================================================
-- Project Tracker - Christmas 2026 campaign: link the merged tasks (2026-12-01)
-- Run against: dbs15601515 (by hand: data only, so Diagnostics > Database
-- never runs it). Needs sql/071 first.
--
-- On 2026-12-01 the Christmas launches' promotion tasks were merged by hand
-- in Priorities (docs/Campaigns_Plan.md section 7): 18 per-product tasks were
-- completed and five shared tasks made, priorityIDs 678-682. This records
-- them as the campaign's tasks, as an import would have, so that
--   - each product's Action Items panel shows them ("Shared: ..."), and
--   - a later Christmas 2026 import JOINS them instead of starting its own.
--
-- Products: The Thief on the Naughty List, No Vacancy at the Grand Meridian
-- (Simply Creative Puzzles), The Naughty List: A Christmas Traitors Party Game
-- (Simply Creative Games), The Great Santa Search (Simply Creative Escapes).
-- The brand and the campaign key come from the Simply Creative Puzzles
-- channel, matching campaignBuild() in lib/campaigns.php.
--
-- Safe to run twice: priorityID is unique and the product links are
-- INSERT IGNORE.
-- ============================================================

SET @brand := (SELECT brandID FROM Channels WHERE slug = 'simply-creative-puzzles');
SET @puzzles := (SELECT channelID FROM Channels WHERE slug = 'simply-creative-puzzles');
SET @key := CONCAT('b', @brand, ':season:christmas:2026');
SET @name := 'Christmas 2026 · Simply Creative Experiences';

INSERT IGNORE INTO CampaignTasks (campaignKey, campaignName, brandID, channelID, kind, step, priorityID, title, dueDate) VALUES
  (@key, @name, @brand, NULL,     'social', 'ads_outreach',    678, 'Ads and outreach · Christmas 2026',                                    '2026-12-01'),
  (@key, @name, @brand, @puzzles, 'email',  'launch_email',    679, 'Send the Christmas gift email (Simply Creative Puzzles) · Christmas 2026', '2026-12-02'),
  (@key, @name, @brand, NULL,     'social', 'social_schedule', 680, 'Schedule the campaign social content · Christmas 2026',                '2026-12-03'),
  (@key, @name, @brand, NULL,     'social', 'promotion_push',  681, 'Run the campaign promotion · Christmas 2026',                          '2026-12-15'),
  (@key, @name, @brand, NULL,     'social', 'promotion_end',   682, 'End the campaign promotion · Christmas 2026',                          '2026-12-26');

INSERT IGNORE INTO CampaignTaskProducts (campaignTaskID, projectID)
SELECT ct.campaignTaskID, p.projectID
FROM CampaignTasks ct
JOIN (
          SELECT 678 AS priorityID, 'the-thief-on-the-naughty-list' AS slug
    UNION SELECT 678, 'naughty-list-traitors'
    UNION SELECT 678, 'no-vacancy-at-the-grand'
    UNION SELECT 678, 'the-great-santa-search'
    UNION SELECT 679, 'no-vacancy-at-the-grand'
    UNION SELECT 679, 'the-thief-on-the-naughty-list'
    UNION SELECT 680, 'the-thief-on-the-naughty-list'
    UNION SELECT 680, 'naughty-list-traitors'
    UNION SELECT 680, 'no-vacancy-at-the-grand'
    UNION SELECT 680, 'the-great-santa-search'
    UNION SELECT 681, 'naughty-list-traitors'
    UNION SELECT 681, 'no-vacancy-at-the-grand'
    UNION SELECT 681, 'the-thief-on-the-naughty-list'
    UNION SELECT 682, 'no-vacancy-at-the-grand'
    UNION SELECT 682, 'the-thief-on-the-naughty-list'
    UNION SELECT 682, 'the-great-santa-search'
) m ON m.priorityID = ct.priorityID
JOIN Projects p ON p.slug = m.slug;

-- Check: five tasks, 16 product links, and the key the tracker computes.
SELECT ct.priorityID, ct.step, ct.campaignKey, COUNT(ctp.projectID) AS products
FROM CampaignTasks ct LEFT JOIN CampaignTaskProducts ctp ON ctp.campaignTaskID = ct.campaignTaskID
WHERE ct.priorityID BETWEEN 678 AND 682
GROUP BY ct.campaignTaskID ORDER BY ct.dueDate;

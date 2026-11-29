<?php
// ============================================================================
// lib/utm.php — reading and writing a project's campaign links.
//
// The channel list and URL formatting live in config/utm.php (pure config,
// like config/dod.php); the database side lives here (like lib/insights.php).
//
// Two endpoints share these: api/utm-links.php (the explicit "Create UTM
// Links" button) and api/landing-page.php (which generates them as part of
// creating the page). One implementation means the two paths can never
// produce different URLs for the same project.
// ============================================================================

require_once __DIR__ . '/../config/utm.php';

/**
 * A project's links, ordered by the config channel list so the panel reads
 * the same way every time. Channels no longer in the config trail after it
 * rather than disappearing — an old link is still a link someone posted.
 */
function fetchUtmLinks(PDO $pdo, int $projectId): array
{
    $stmt = $pdo->prepare(
        'SELECT utmID, projectID, channel, medium, campaign, url, dateCreated
         FROM ProjectUtmLinks WHERE projectID = ?'
    );
    $stmt->execute([$projectId]);
    $rows = $stmt->fetchAll();

    $order = array_flip(array_keys(utmChannels($pdo)));
    usort($rows, static function ($a, $b) use ($order) {
        $ai = $order[$a['channel']] ?? PHP_INT_MAX;
        $bi = $order[$b['channel']] ?? PHP_INT_MAX;
        return $ai === $bi ? strcmp($a['channel'], $b['channel']) : $ai <=> $bi;
    });

    return $rows;
}

/**
 * Create or refresh every configured channel's link for a project.
 *
 * Upserts on (projectID, channel), so re-running after the landing-page URL
 * changes rewrites the URLs in place instead of duplicating them, and picks
 * up any channel newly added to config/utm.php.
 *
 * @return int How many links were written.
 */
function generateUtmLinks(PDO $pdo, int $projectId, string $landingPage, ?string $slug): int
{
    $campaign = utmCampaignFor($slug, $projectId);
    $now      = date('Y-m-d H:i:s');

    $upsert = $pdo->prepare(
        'INSERT INTO ProjectUtmLinks (projectID, channel, medium, campaign, url, dateCreated)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           medium   = VALUES(medium),
           campaign = VALUES(campaign),
           url      = VALUES(url)'
    );

    $written = 0;
    foreach (utmChannels($pdo) as $channel => $medium) {
        $url = buildUtmUrl($landingPage, $channel, $medium, $campaign);
        if ($url === '') continue;
        $upsert->execute([$projectId, $channel, $medium, $campaign, mb_substr($url, 0, 700), $now]);
        $written++;
    }

    return $written;
}

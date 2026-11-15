<?php
// ============================================================================
// config/utm.php — the campaign-link channel list, in one editable place.
//
// These are the links the launch playbook builds by hand at T-16 ("one tagged
// link per channel … that's 14 links. Save them in a table"), and which the
// timeline warns cannot be reconstructed after the fact. api/utm-links.php
// generates them from a project's landingPage + slug.
//
// To add or remove a channel, edit UTM_CHANNELS below — nothing else needs to
// change. Existing links are left alone; re-running Create UTM Links on a
// project tops it up with any newly-added channel.
// ============================================================================

/**
 * utm_source => utm_medium.
 *
 * The five social channels share medium=social, which is what the playbook's
 * base string uses. Email and blog differ deliberately: they are not social
 * traffic, and lumping them in would make "best social channel" wrong.
 */
const UTM_CHANNELS = [
    'tiktok'    => 'social',
    'instagram' => 'social',
    'facebook'  => 'social',
    'threads'   => 'social',
    'pinterest' => 'social',
    'email'     => 'email',
    'blog'      => 'referral',
    // A link printed or placed INSIDE a product somebody already bought — the
    // customer reaching it from their download. Its own medium, because a
    // buyer is neither social nor referral traffic and counting them as either
    // would flatter that channel.
    'purchase'  => 'product',
];

/**
 * The campaign channels: utm_source => utm_medium (Registry_Spec.md §6).
 *
 * The registry's active platforms with a UTM source come first (Registry >
 * Platforms & Accounts: give a platform a UTM source and it joins every
 * project's links on the next Create / Regenerate). UTM_CHANNELS above is the
 * fallback when the registry isn't set up or has none, so nothing is lost on a
 * database without sql/049. Read once per request.
 */
function utmChannels(?PDO $pdo = null): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    if ($pdo === null && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) $pdo = $GLOBALS['pdo'];
    if ($pdo !== null) {
        try {
            $rows = $pdo->query("SELECT utmSource, utmMedium FROM Platforms
                                  WHERE isActive = 1 AND utmSource IS NOT NULL AND utmSource <> ''
                                  ORDER BY sortOrder, name")->fetchAll(PDO::FETCH_ASSOC);
            $map = [];
            foreach ($rows as $r) {
                $src = strtolower(trim((string) $r['utmSource']));
                if ($src !== '' && !isset($map[$src])) $map[$src] = trim((string) ($r['utmMedium'] ?? '')) ?: 'social';
            }
            if ($map) return $cache = $map;
        } catch (Throwable $e) {
            // No Platforms table yet: the config list below.
        }
    }
    return $cache = UTM_CHANNELS;
}

/**
 * Build one tagged URL.
 *
 * Appends correctly whether or not $base already carries a query string, and
 * preserves any existing fragment (#anchor must stay last or the browser
 * swallows the parameters into it).
 */
function buildUtmUrl(string $base, string $source, string $medium, string $campaign): string
{
    $base = trim($base);
    if ($base === '') return '';

    // Split off a #fragment so the query lands before it.
    $fragment = '';
    $hash = strpos($base, '#');
    if ($hash !== false) {
        $fragment = substr($base, $hash);
        $base     = substr($base, 0, $hash);
    }

    $query = http_build_query([
        'utm_source'   => $source,
        'utm_medium'   => $medium,
        'utm_campaign' => $campaign,
    ], '', '&', PHP_QUERY_RFC3986);

    $separator = (strpos($base, '?') === false) ? '?' : '&';

    // A base ending in '?' or '&' already has its separator.
    if (substr($base, -1) === '?' || substr($base, -1) === '&') {
        $separator = '';
    }

    return $base . $separator . $query . $fragment;
}

/**
 * The utm_campaign value for a project: its slug, which is already
 * lowercase-hyphenated and unique. Falls back to the project ID for the rare
 * project saved without one.
 */
function utmCampaignFor(?string $slug, int $projectId): string
{
    $slug = trim((string) $slug);
    return $slug !== '' ? mb_substr($slug, 0, 150) : 'project-' . $projectId;
}

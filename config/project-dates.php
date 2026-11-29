<?php
// ============================================================
// Important Dates — the known milestone types (AUTHORITATIVE).
//
// Keyed by the `dateKey` an import sends in its `importantDates` object. Each
// entry supplies the display label and the sort order used by the Important
// Dates card on the project form.
//
// An import may send a key that isn't listed here: it is still stored, using
// the label it supplies (or a title-cased fallback) and a sort order after all
// the known types. Adding a type here needs no schema change.
//
// Each entry also names the ANCHOR the milestone hangs off — which of the two
// release dates it is scheduled relative to. That is what lets a rescheduled
// project drag its whole plan along with it (lib/project-dates.php). The
// Patreon-named milestones follow the Patreon drop; everything else follows the
// Etsy launch, which is the date the marketing playbook counts down to.
// ============================================================

// The two things a milestone can be scheduled relative to.
const DATE_ANCHOR_ETSY    = 'etsy';     // Projects.releaseDate
const DATE_ANCHOR_PATREON = 'patreon';  // Projects.patreonReleaseDate

const PROJECT_DATE_TYPES = [
    'patreon_coming_soon' => ['label' => 'Patreon: Coming Soon post', 'sortOrder' => 10, 'anchor' => DATE_ANCHOR_PATREON],
    // The project's blog posts (lib/blog-link.php): each is scheduled on the
    // blog at 9:00 on its date and moved with it. blog_post (the launch post)
    // and blog_tips_post are below.
    'blog_craft_post'     => ['label' => 'Blog: behind the design',   'sortOrder' => 12, 'anchor' => DATE_ANCHOR_ETSY],
    // The Sneak Peek and Review posts (api/patreon-posts.php reads their dates
    // from these two rows, so they move with the Patreon drop).
    'patreon_sneak_peek'  => ['label' => 'Patreon: Sneak Peek post',  'sortOrder' => 15, 'anchor' => DATE_ANCHOR_PATREON],
    'email_coming_soon'   => ['label' => 'Email: Coming Soon',        'sortOrder' => 20, 'anchor' => DATE_ANCHOR_ETSY],
    'blog_post'           => ['label' => 'Blog: launch post',         'sortOrder' => 30, 'anchor' => DATE_ANCHOR_ETSY],
    'patreon_live'        => ['label' => 'Patreon: Product live',     'sortOrder' => 40, 'anchor' => DATE_ANCHOR_PATREON],
    // The elimination puzzle's Free Tier and Hint Drop posts (api/patreon-posts.php).
    'patreon_free_tier'   => ['label' => 'Patreon: Free Tier post',   'sortOrder' => 42, 'anchor' => DATE_ANCHOR_PATREON],
    'patreon_hint_drop'   => ['label' => 'Patreon: Hint Drop post',   'sortOrder' => 44, 'anchor' => DATE_ANCHOR_PATREON],
    'email_available_now' => ['label' => 'Email: Available Now',      'sortOrder' => 50, 'anchor' => DATE_ANCHOR_ETSY],
    // The project's own blog post (lib/blog-link.php): created on the blog,
    // scheduled at 9:00 on this date, and moved with it while still scheduled.
    'blog_tips_post'      => ['label' => 'Blog: puzzle tips post',    'sortOrder' => 55, 'anchor' => DATE_ANCHOR_ETSY],
    'patreon_review'      => ['label' => 'Patreon: Review post',      'sortOrder' => 57, 'anchor' => DATE_ANCHOR_PATREON],
    'blog_evergreen_post' => ['label' => 'Blog: evergreen post',      'sortOrder' => 58, 'anchor' => DATE_ANCHOR_ETSY],
    'patreon_remove'      => ['label' => 'Patreon: Remove product',   'sortOrder' => 60, 'anchor' => DATE_ANCHOR_PATREON],
];

// Sort order given to a date type that isn't in the list above, so custom dates
// fall below the known milestones instead of interleaving with them.
const PROJECT_DATE_CUSTOM_ORDER = 900;

/** Display label for a date key: the caller's label, the known label, or a fallback. */
function projectDateLabel(string $key, ?string $supplied = null): string
{
    $supplied = trim((string) $supplied);
    if ($supplied !== '') return mb_substr($supplied, 0, 100);
    if (isset(PROJECT_DATE_TYPES[$key])) return PROJECT_DATE_TYPES[$key]['label'];
    return mb_substr(ucwords(str_replace(['_', '-'], ' ', $key)), 0, 100);
}

/** Sort order for a date key (known types first, custom dates after). */
function projectDateSortOrder(string $key): int
{
    return PROJECT_DATE_TYPES[$key]['sortOrder'] ?? PROJECT_DATE_CUSTOM_ORDER;
}

/**
 * Which release date a milestone is scheduled relative to.
 *
 * An unknown key falls back on its NAME: anything starting `patreon` follows
 * the Patreon drop, everything else follows the Etsy launch. That guess is only
 * ever used to seed a row's stored anchor — the row keeps whatever it was given,
 * so a custom date an import invents still reschedules sensibly without anybody
 * having to edit this file first.
 */
function projectDateAnchor(string $key): string
{
    if (isset(PROJECT_DATE_TYPES[$key]['anchor'])) {
        return PROJECT_DATE_TYPES[$key]['anchor'];
    }
    return str_starts_with(strtolower($key), 'patreon') ? DATE_ANCHOR_PATREON : DATE_ANCHOR_ETSY;
}

/** Normalize a stored/supplied anchor to one of the two known values. */
function normalizeDateAnchor($raw, string $fallback = DATE_ANCHOR_ETSY): string
{
    $raw = strtolower(trim((string) $raw));
    return ($raw === DATE_ANCHOR_PATREON || $raw === DATE_ANCHOR_ETSY) ? $raw : $fallback;
}

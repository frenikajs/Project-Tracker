<?php
// ============================================================================
// config/registry.php — fixed lists for the registry (docs/Registry_Spec.md).
//
// The registry's DATA (brands, channels, platforms, accounts, aliases, seasons,
// holidays) lives in the database and is edited on the Registry page. This
// file holds only what is code: the alias kinds, the umbrella, and the list of
// apps that store a brand/channel name as text (shown on every rename).
// Config-vs-lib split like config/utm.php <-> lib/utm.php.
// ============================================================================

// "Frenika Devon" is the person/umbrella, not a Brand (D3). It has no row; its
// MailerLite group and page keys are aliases with entityType 'umbrella',
// entityID 0. Priorities accepts it as a `project` value for business tasks.
const REGISTRY_UMBRELLA_NAME = 'Frenika Devon';

// The kinds of alias another app's string can be (RegistryAliases.appKey).
// Adding a kind is an edit here, not a migration.
const REGISTRY_APP_KEYS = [
    'mailerlite_group_name' => 'MailerLite group name',
    'mailerlite_group_id'   => 'MailerLite group ID',
    'landing_group_key'     => "frenikadevon.com MAILERLITE_GROUPS key",
    'content_generator'     => 'Content Generator name (only when it must differ)',
    'legacy'                => 'Legacy name (accepted with a warning)',
    'metrics_etsy_shop'     => 'Metrics Etsy shop key',
    'metrics_patreon_site'  => 'Metrics Patreon site key',
    'metrics_stripe_store'  => 'Metrics Stripe store key',
    'blog_page_key'         => 'Blog homepage-feed page key',
    'signup_page_key'       => 'frenikadevon.com MAILERLITE_PAGES key',
];

// The three platform groups the Registry page lists separately, derived from
// Platforms.kind (no column of its own, so a kind can never disagree with its
// group). Sales = where a product is sold or released, Social = social media,
// Owned = email and our own pages. The project form's "Other release
// platforms" offers the sales group only. Order here is the page's order.
const PLATFORM_GROUPS = [
    'sales'  => ['label' => 'Sales Platforms',        'kinds' => ['sales', 'membership', 'event'],
                 'blurb' => 'Where a product is sold or released.'],
    'social' => ['label' => 'Social Media Platforms', 'kinds' => ['social'],
                 'blurb' => 'Where posts go. Giveaway entry actions are hosted here.'],
    'owned'  => ['label' => 'Email & Owned Media',    'kinds' => ['email', 'owned_media'],
                 'blurb' => 'The list, the blog, our own pages and in-product links.'],
];

function platformGroupFor(?string $kind): string {
    foreach (PLATFORM_GROUPS as $key => $g) if (in_array($kind, $g['kinds'], true)) return $key;
    return 'owned';
}

// The entity kinds an alias can attach to.
const REGISTRY_ENTITY_TYPES = ['umbrella', 'brand', 'channel', 'platform', 'product_type', 'season', 'holiday'];

// Apps that store a Brand or Channel NAME as text, so a rename does not reach
// them on its own. Shown in the "these apps need updating" panel on rename.
const REGISTRY_TEXT_CONSUMERS = [
    'brand' => [
        'Priorities — the `project` column of existing tasks',
        'Rainbow Organizer — the `brand` of existing tasks',
        'Skills and Dropbox docs that name the brand',
        'Puzzle Generator — Mystery Pack footers already printed',
    ],
    'channel' => [
        'Content Generator — the Brands (lanes) list, until it syncs from the registry',
        'Metrics — display names beside its shop/site/store keys',
        'frenikadevon.com — MailerLite group labels',
        'Escape-Room / Pricing-Calculator — their own name, until they read the registry',
        'Skills and Dropbox docs that name the channel',
    ],
];

// The Escape-Room site's game ids. Metrics files a room's Stripe sales by
// `metadata.game` and finds the room through a tracker project whose SLUG is
// that id, so an escape-room project's slug should be one of these
// (health row room_slug_not_game_id). Add one when a room is added there
// (Escape-Room api/games.php).
const ESCAPE_ROOM_GAME_IDS = ['archmage', 'nineties', 'casino', 'bigtop', 'christmas'];

// Fields the readiness check asks for before marketing is generated (D13).
const REGISTRY_READINESS_LABELS = [
    'channel'   => 'Channel',
    'type'      => 'Product type',
    'anchor'    => 'Release / anchor date',
    'price'     => 'Price',
    'hook'      => 'Hook',
    'audience'  => 'Audience',
    'frontDoor' => "Channel front door",
    'platform'  => 'A release platform',
    'season'    => 'Season dates',
];

// Which product line (channel, matched by SLUG so a rename keeps working)
// offers which frenikadevon shelf on the project form, on top of the product
// types that always do (Elimination Puzzle -> /puzzles, the mystery types ->
// /mystery). 2026-10-18.
//  - puzzle:  the Puzzle Shelf row and its + (api/puzzle-listing.php). Only an
//             Elimination Puzzle is ALSO kept up to date on every Save by
//             api/site-sync.php; for any other type the + is the only way on.
//  - mystery: the Mystery Shelf row. The mystery types are listed by every
//             Save; any other type gets a + (api/mystery-shelf.php), and
//             site-sync publishes it while that flag is on.
const SHELF_PRODUCT_LINES = [
    'simply-creative-puzzles' => 'puzzle',
    'simply-creative-games'   => 'mystery',
];

/** 'puzzle' | 'mystery' | null for a channel slug. */
function shelfForProductLine(?string $channelSlug): ?string {
    return SHELF_PRODUCT_LINES[(string)$channelSlug] ?? null;
}


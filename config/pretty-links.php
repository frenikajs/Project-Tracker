<?php
// ============================================================================
// config/pretty-links.php — the "pretty link" channel list, in one editable
// place. Same config-vs-lib split as config/utm.php.
//
// A pretty link is a short, slug-shaped URL on a domain WE control that
// 302-redirects to the real product listing:
//
//     https://frenikadevon.com/go/etsy/the-code-isnt-4837
//     https://frenikadevon.com/go/patreon/the-code-isnt-4837
//
// It exists because the URL Etsy and Patreon hand you when you press Share is
// the canonical listing plus a pile of session junk (?ref=, click_key,
// share_time, creator params). That link works, but it is unreadable in a
// caption and it leaks a browsing session into a public post.
//
// The redirect target is the listing URL stored on the project, VERBATIM. So
// whatever parameters the real link carries still travel with it — the pretty
// link behaves exactly like the long one, it just doesn't LOOK like it.
//
// Nothing here is a secret: the base URL is public by definition. The token
// that lets the redirector read a target lives in config/integrations.php.
// ============================================================================

/**
 * Where the redirector lives. `/go` is a path on frenikadevon.com, ahead of
 * that site's `/<slug>` landing-page rule in its .htaccess (see
 * docs/pretty-links.md — the ordering is load-bearing).
 *
 * No trailing slash. Change it here and the form, the summary panel and the
 * generated links all move together; the redirector on frenikadevon has its
 * own copy of nothing — it only needs to keep answering on this path.
 */
const PRETTY_LINK_BASE = 'https://frenikadevon.com/go';

/**
 * channel => [ label, column ]
 *
 * `column` is the Details column holding that channel's real listing URL.
 * `label` is what the form and the summary panel call it.
 *
 * `etsy` reads `Details.listing`, which has held the Etsy listing since long
 * before there was a second channel — see sql/021_patreon_listing.sql for why
 * that column was not renamed.
 *
 * To add a channel (a Ko-fi shop, say): add a row here, add the column in a
 * migration, and add the field to the form. api/listing-link.php and the
 * redirector both read this list, so neither needs to change.
 */
//
// `shopify` (2026-11-18) reads `Details.shopifyLink`, the mirror of the
// project's Shopify row under eCommerce Platforms (sql/062, written by
// registrySyncSalesPlatforms()). It exists for the Online Puzzle, which is
// sold on Shopify and never on Etsy: the Puzzle Desk's buy link is
// /go/shopify/<slug> (lib/puzzle-desk.php). The redirector on frenikadevon
// needs no change, it passes any channel through to api/listing-link.php.
const PRETTY_LINK_CHANNELS = [
    'etsy'    => ['label' => 'Etsy',    'column' => 'listing'],
    'patreon' => ['label' => 'Patreon', 'column' => 'patreonListing'],
    'shopify' => ['label' => 'Shopify', 'column' => 'shopifyLink'],
];

/**
 * The pretty URL for a project on a channel, or '' when it cannot be built.
 *
 * A project with no slug gets nothing rather than a link to `/go/etsy/` —
 * unlike the UTM campaign name, which falls back to the project ID, this is a
 * path the redirector has to look a project up by, and an ID-shaped path would
 * be a second lookup key to support forever for the sake of a project that is
 * one field away from having a slug.
 */
function prettyLinkFor(string $channel, ?string $slug): string
{
    $slug = trim((string) $slug);
    if ($slug === '' || !isset(PRETTY_LINK_CHANNELS[$channel])) return '';

    return PRETTY_LINK_BASE . '/' . $channel . '/' . rawurlencode($slug);
}

/** The Details column a channel's real listing URL is stored in. */
function prettyLinkColumn(string $channel): ?string
{
    return PRETTY_LINK_CHANNELS[$channel]['column'] ?? null;
}

// ── One-off links ───────────────────────────────────────────────────────────
//
// A second kind of pretty link, resolved by the SAME redirector: a URL that
// belongs to no project at all.
//
//     https://frenikadevon.com/go/link/summer-sale
//
// It is a channel like `etsy` and `patreon`, and go.php cannot tell the
// difference — but its target is a row in the `Links` table (sql/027_links.sql)
// rather than a column on a project, so it is deliberately NOT a member of
// PRETTY_LINK_CHANNELS: everything that reads that list expects to find a
// Details column behind every entry. api/listing-link.php branches on this
// channel BEFORE it looks a column up.
//
// The name is reserved: never add a project channel called `link`, or one of
// the two lookups would shadow the other.
const STANDALONE_LINK_CHANNEL = 'link';

/** True when this channel means "look in the Links table", not at a project. */
function isStandaloneLinkChannel(string $channel): bool
{
    return strtolower(trim($channel)) === STANDALONE_LINK_CHANNEL;
}

/**
 * The pretty URL for a one-off link, or '' without a slug.
 *
 * ONE segment, no channel: https://frenikadevon.com/go/patreon
 *
 * The shape is what tells the two kinds apart, and it is why there is no
 * channel in the path. /go/patreon is "my Patreon page"; /go/patreon/<slug> is
 * "that product on Patreon". Different depths, so they coexist — and a one-off
 * link may safely be named after a channel.
 *
 * The two-segment spelling, /go/link/<slug>, resolves to exactly the same row
 * and is kept working: it is what the redirector maps this to internally, and
 * anything already printed in that form must not break. This function returns
 * the short one because it is the one worth printing.
 *
 * NOTE this needs the go.php that recognises a one-segment path (uploaded to
 * frenikadevon.com — see docs/one-off-links.md). Without it these 404 while
 * the /go/link/<slug> form still works.
 */
function standaloneLinkFor(?string $slug): string
{
    $slug = trim((string) $slug);
    if ($slug === '') return '';

    return PRETTY_LINK_BASE . '/' . rawurlencode($slug);
}

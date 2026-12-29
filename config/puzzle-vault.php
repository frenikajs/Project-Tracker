<?php
// ============================================================================
// config/puzzle-vault.php — where the Puzzle Vault lives and how its links are
// shaped. Same config-vs-lib split as config/utm.php ↔ lib/utm.php and
// config/pretty-links.php: the editable facts here, the work in
// lib/puzzle-vault.php.
//
// The "Puzzle Vault" is the Puzzles app at puzzles.frenikadevon.com — the
// separate MySQL database (config/db.php → puzzleDb()) that holds the solver-
// facing side of an elimination puzzle: its hints, its completion note, and
// the code that unlocks them. This tracker seeds it on import
// (api/puzzle-sync.php) and reads it back on the project form
// (api/puzzle-vault.php).
//
// A PUZZLE AND A PROJECT ARE MATCHED BY THE PUZZLE CODE — `Details.accessCode`
// here, `projects.code` (UNIQUE) over there. There is no id stored on either
// side, deliberately: the code is the thing printed on the PDF, so it is the
// one identifier that cannot be silently wrong. Both apps normalize it to
// trimmed uppercase before comparing (normalizePuzzleCode() mirrors that app's
// normalize_code()), or a lower-case import would look like a missing puzzle.
//
// Nothing here is a secret — these URLs are printed on the product. The
// credentials for the vault database are in config/db.php.
// ============================================================================

/**
 * Public origin of the Puzzles app. No trailing slash.
 *
 * Must equal `base_url` in the Puzzles app's own config/config.php — that is
 * what its share_url_for_code() builds from, and a link copied here has to be
 * byte-identical to one copied there or the two apps would be handing out
 * different URLs for one puzzle.
 */
const PUZZLE_VAULT_BASE = 'https://puzzles.frenikadevon.com';

/**
 * platform key => the label that goes in the URL.
 *
 * Mirrors platforms() in the Puzzles app. The platform tag is that app's
 * campaign tracking — it is why a scan from a printed Etsy insert counts as an
 * Etsy visit in its Analytics tab, and it does the same job for a puzzle that
 * utm_source does for a landing page. 'general' is the untagged link and is
 * deliberately NOT written into the URL.
 */
const PUZZLE_VAULT_PLATFORMS = [
    'general' => 'General',
    'etsy'    => 'Etsy',
    'patreon' => 'Patreon',
];

/** Trimmed + uppercase, matching normalize_code() in the Puzzles app. */
function normalizePuzzleCode(?string $code): string
{
    return strtoupper(trim((string) $code));
}

/** Coerce a submitted platform to a known key; anything else is 'general'. */
function normalizePuzzlePlatform(?string $platform): string
{
    $platform = strtolower(trim((string) $platform));
    return array_key_exists($platform, PUZZLE_VAULT_PLATFORMS) ? $platform : 'general';
}

/**
 * The solver-facing URL for a puzzle code on a platform, or '' with no code.
 *
 * A byte-for-byte port of share_url_for_code() in the Puzzles app — same
 * `?code=` first, same `&platform=<Label>` second, same `&preview=1` third,
 * same urlencode on both. If that function ever changes, this one changes with it.
 *
 * $preview (added there 2026-10-28) gives the PUBLIC TEASER: title, banner,
 * description and hints, with no solution code box, reveal link or "Try
 * another code", and no visit counted. Marketing copy (Patreon posts, emails)
 * always links the preview (lib/copy-links.php).
 */
function puzzleShareUrl(?string $code, string $platform = 'general', bool $preview = false): string
{
    $code = normalizePuzzleCode($code);
    if ($code === '') return '';

    $url      = rtrim(PUZZLE_VAULT_BASE, '/') . '/?code=' . urlencode($code);
    $platform = normalizePuzzlePlatform($platform);

    if ($platform !== 'general') {
        $url .= '&platform=' . urlencode(PUZZLE_VAULT_PLATFORMS[$platform]);
    }
    if ($preview) {
        $url .= '&preview=1';
    }
    return $url;
}

// ============================================================================
// THE PUZZLE SHELF on frenikadevon — the other half of a puzzle's public life.
//
// The vault above (puzzles.frenikadevon.com) is where a solver VERIFIES an
// answer. The shelf below (frenikadevon.com/puzzles) is where a buyer FINDS the
// puzzle — one page listing every elimination puzzle, each card linking out to
// Etsy. Both are keyed off this app, by different values: the vault by the
// puzzle code, the shelf by the project SLUG.
// ============================================================================

/**
 * Every elimination puzzle shares ONE landing page, and this is it.
 *
 * Unlike a mystery — which gets its own generated `/<slug>` page — a puzzle is
 * a card on a shared shelf. So there is nothing per-project to create, the
 * Landing Page field is hidden for these types on the form, and this value is
 * written to `Projects.landingPage` on save (see api/details.php) so that:
 *
 *   • the UTM campaign links have a base URL to hang off, and
 *   • `Projects.landingPage` still says where the product is sold from, which
 *     is what every other reader of that column expects it to mean.
 *
 * The links stay per-project despite the shared page, because `utm_campaign` is
 * the project's slug — so "which puzzle did this visit come for?" is still
 * answerable in Metrics. See docs/puzzle-shelf.md.
 */
const PUZZLE_LANDING_PAGE = 'https://frenikadevon.com/puzzles';

/**
 * The Puzzle Desk (SPEC_PuzzleDesk.md): where an Online Puzzle is played and
 * listed, instead of the /puzzles shelf. lib/puzzle-desk.php does the listing.
 */
const PUZZLE_DESK_PAGE  = PUZZLE_VAULT_BASE . '/desk/';
const PUZZLE_DESK_ADMIN = PUZZLE_VAULT_BASE . '/desk/admin.php';

/**
 * The landing page pinned onto a puzzle-typed project (api/details.php): the
 * Desk for an Online Puzzle (isDeskType() in config/dod.php), the shared
 * /puzzles shelf for every other puzzle type.
 */
function puzzleLandingPageFor(?string $type): string
{
    if (function_exists('isPuzzleBookType') && isPuzzleBookType($type)) return PUZZLE_BOOK_PAGE;
    return function_exists('isDeskType') && isDeskType($type) ? PUZZLE_DESK_PAGE : PUZZLE_LANDING_PAGE;
}

/**
 * The Puzzle Book Shelf (2026-11-15): the "Puzzle Books" section of the same
 * /puzzles page, where every project of type Book (isPuzzleBookType() in
 * config/dod.php) is a card. Pinned as such a project's landing page, like
 * PUZZLE_LANDING_PAGE for a puzzle. frenikadevon calls it shelf "books"
 * (PUZZLE_SHELVES in its landing-styles.php).
 */
const PUZZLE_BOOK_PAGE  = PUZZLE_LANDING_PAGE . '#puzzle-books';
const PUZZLE_BOOK_SHELF = 'books';

/**
 * The Puzzle Desk section of /puzzles (2026-11-20): an Online Puzzle's card,
 * published on every Save by api/site-sync.php, goes here and never on the
 * Puzzle Shelf. frenikadevon calls it shelf "desk" (PUZZLE_SHELVES in its
 * landing-styles.php, list `puzzleDesk`, anchor #puzzle-desk). The project's
 * landing page stays the Desk itself (PUZZLE_DESK_PAGE).
 */
const PUZZLE_DESK_SECTION_PAGE = PUZZLE_LANDING_PAGE . '#puzzle-desk';
const PUZZLE_DESK_SHELF        = 'desk';

/**
 * Where a puzzle book's shelf card links to: the /go/etsy/<slug> pretty link
 * when the Etsy listing is a link, else the first http(s) link among its
 * Amazon KDP / Shopify / TPT rows (the Details mirrors, sql/062). '' when it
 * has none. $p is a Projects + Details row (slug, listing, amazonLink ...).
 */
function puzzleBookStoreLink(array $p): string
{
    return puzzleBookStore($p)['link'];
}

/**
 * The store names a button says ("Get the Book on Amazon"), keyed like
 * SALES_PLATFORMS. Amazon KDP is just "Amazon" to a buyer.
 */
const STORE_BUTTON_NAMES = ['etsy' => 'Etsy', 'patreon' => 'Patreon', 'amazon' => 'Amazon', 'shopify' => 'Shopify', 'tpt' => 'TPT'];

/**
 * puzzleBookStoreLink() plus which store it is: ['link' => …, 'store' => 'Amazon'].
 * Both '' when the book has no store link.
 */
function puzzleBookStore(array $p): array
{
    $slug = strtolower(trim((string)($p['slug'] ?? '')));
    if ($slug !== '' && preg_match('#^https?://#i', trim((string)($p['listing'] ?? '')))) {
        require_once __DIR__ . '/pretty-links.php';
        return ['link' => prettyLinkFor('etsy', $slug), 'store' => STORE_BUTTON_NAMES['etsy']];
    }
    foreach (['amazonLink' => 'amazon', 'shopifyLink' => 'shopify', 'tptLink' => 'tpt'] as $col => $key) {
        $url = trim((string)($p[$col] ?? ''));
        if (preg_match('#^https?://#i', $url)) return ['link' => $url, 'store' => STORE_BUTTON_NAMES[$key]];
    }
    return ['link' => '', 'store' => ''];
}

/**
 * The store a MYSTERY's public card links to: 'etsy', 'shopify', or '' when it
 * has no listing on either. Etsy wins when it is listed on both, except when its
 * eCommerce Platforms name Shopify and not Etsy (an Interactive Mystery is sold
 * only on Shopify), which leaves out a stale Etsy listing. $p is a Projects +
 * Details row. Mirrored by mysteryStore() in js/project-form.js.
 */
function mysteryStore(array $p): string
{
    require_once __DIR__ . '/dod.php';   // dodSalesPlatforms()
    $list    = dodSalesPlatforms($p) ?? [];
    $etsy    = trim((string)($p['listing'] ?? '')) !== '';
    $shopify = trim((string)($p['shopifyLink'] ?? '')) !== '';
    if (in_array('shopify', $list, true) && !in_array('etsy', $list, true)) return $shopify ? 'shopify' : '';
    return $etsy ? 'etsy' : ($shopify ? 'shopify' : '');
}

/** What a mystery with no store link is told it needs (the form says the same). */
const MYSTERY_STORE_NEED = 'a store link (the Etsy Listing, or the Shopify link under eCommerce Platforms)';

/**
 * The two kinds of elimination puzzle: key => label.
 *
 * THE KEYS ARE frenikadevon's, not ours — they are posted straight across as a
 * shelf card's `type` and must match `$PUZZLE_TYPES` in that site's
 * landing-styles.php exactly, or the card silently loses its badge. Stored in
 * `Details.eliminationType` (sql/022) and mirrored in js/project-form.js for
 * the form's radio buttons; a third kind means editing all three places.
 *
 * '' is a legal value and means "no badge" over there — a puzzle with no stated
 * kind still ships, which is why this is not part of the Definition of Done.
 */
const ELIMINATION_TYPES = [
    'suspect' => 'Suspect Elimination',
    'code'    => 'Code Elimination',
];

/** Coerce a submitted elimination type to a known key, or '' for none. */
function normalizeEliminationType(?string $type): string
{
    $type = strtolower(trim((string) $type));
    return array_key_exists($type, ELIMINATION_TYPES) ? $type : '';
}

/**
 * What a puzzle's clues ask of the solver: key => label (sql/081). The keys are
 * shared with $PUZZLE_CLUE_TYPES in frenikadevon's landing-styles.php, like the
 * elimination types above. '' = not stated.
 */
const CLUE_TYPES = [
    'visual' => 'Visual',
    'math'   => 'Mathematical',
    'both'   => 'Both',
];

/** Coerce a submitted clue type to a known key, or '' for none. */
function normalizeClueType(?string $type): string
{
    $type = strtolower(trim((string) $type));
    return array_key_exists($type, CLUE_TYPES) ? $type : '';
}

/**
 * The extra facts and short text a /puzzles card prints, from a Details row:
 * what api/site-sync.php and api/puzzle-listing.php both send. A column this
 * database doesn't have yet is left out, so the site keeps what it holds.
 */
function puzzleCardFacts(array $project): array
{
    $out = [];
    if (array_key_exists('shortBlurb', $project))       $out['shortBlurb']       = trim((string) $project['shortBlurb']);
    if (array_key_exists('eliminationCount', $project)) $out['eliminationCount'] = (int) $project['eliminationCount'];
    if (array_key_exists('clueCount', $project))        $out['clueCount']        = (int) $project['clueCount'];
    if (array_key_exists('clueType', $project))         $out['clueType']         = normalizeClueType($project['clueType']);
    return $out;
}

/**
 * How hard this is to solve: key => [label, stars out of five].
 *
 * THE KEYS ARE SHARED WITH frenikadevon, like ELIMINATION_TYPES above — they
 * are posted straight across as a shelf card's `difficulty` and must match
 * $PUZZLE_DIFFICULTIES in that site's landing-styles.php, which holds the same
 * five keys with its own copy of the label and the star count. Stored in
 * `Details.difficulty` (sql/026) and emitted to the project form as
 * window.DIFFICULTY_LEVELS, so js/project-form.js holds no copy to drift. A
 * sixth level means editing this and that site together.
 *
 * The star count lives here rather than being derived from the array position,
 * because position is an accident of ordering and the rating is the point: five
 * stars is a promise about the puzzle, and it should take an edit to change it.
 *
 * '' is a legal value and means "no rating" over there — an ungraded product
 * still ships, which is why this is not part of the Definition of Done. Note
 * this is stored for EVERY project, not only the puzzle types: a mystery is as
 * easy or hard as a puzzle is. The shelf is simply the only surface that prints
 * it today.
 */
const DIFFICULTY_LEVELS = [
    'relaxing'   => ['Relaxing',               1],
    'thinking'   => ['Some Thinking Involved', 2],
    'scratching' => ['Mild Head-Scratching',   3],
    'snacks'     => ['Snacks Needed',          4],
    'einstein'   => ['Einstein-level',         5],
];

/** Coerce a submitted difficulty to a known key, or '' for none. */
function normalizeDifficulty(?string $level): string
{
    $level = strtolower(trim((string) $level));
    return array_key_exists($level, DIFFICULTY_LEVELS) ? $level : '';
}

/** A difficulty's star count 1-5, or 0 when it is unset or unknown. */
function difficultyStars(?string $level): int
{
    $level = normalizeDifficulty($level);
    return $level === '' ? 0 : DIFFICULTY_LEVELS[$level][1];
}

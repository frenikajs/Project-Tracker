<?php
// ============================================================
// Definition of Done — server-side gating rules (AUTHORITATIVE).
//
// A card may only enter Review / Done once it satisfies the requirements below.
// The rules are mirrored for instant UI feedback in js/dod.js — keep the two in
// sync (same convention the app uses for WIP_LIMIT in api/projects.php ↔ js/board.js).
// ============================================================

// Left-to-right column order. Used to decide whether a move is "forward"
// (a higher index) — blocked cards may not move forward.
//
// 'Icebox' is DELIBERATELY NEGATIVE, and it is deliberately not a board column.
// It sits before the commitment point: work ruled out for the current horizon,
// parked so the Backlog stays small enough to actually scan. Being below Backlog
// means moving INTO it is always backwards, so no Definition-of-Done gate can
// ever fire on the way in — you can ice a card from anywhere — while moving one
// OUT is forward, so a blocked card must be unblocked before it is un-iced,
// which is the same rule every other forward move follows.
// The parked column. Named once here because api/projects.php filters on it,
// lib/insights.php skips it and mcp.php lists it — mirrored as ICEBOX_STATUS in
// js/dod.js for the client half.
const ICEBOX_STATUS = 'Icebox';

// Product line (Projects.channelID) required before Review (Registry_Spec.md
// §15.4). OFF until the channel backfill has been reviewed: switch it on here
// AND in js/dod.js together. It never applies to a free gift, and only when the
// caller passes channelID at all (a database without sql/049 never blocks).
const DOD_REQUIRE_CHANNEL = false;

const KANBAN_ORDER = [
    'Icebox'      => -1,
    'Backlog'     => 0,
    'Next'        => 1,
    'In Progress' => 2,
    'Review'      => 3,
    'Done'        => 4,
];

// Order index for a status label (unknown labels sort as Backlog).
function kanbanOrder(?string $status): int {
    return KANBAN_ORDER[$status ?? 'Backlog'] ?? 0;
}

// The print-and-solve puzzle types. 'Elimination Puzzle' is what the puzzle
// skill assigns; 'Online Puzzle' is the original name, kept so already-imported
// projects behave the same. 'Combo Puzzle' (2026-12-04) is the printable
// elimination puzzle AND its Puzzle Desk case, sold together. This is the
// AUTHORITATIVE copy — api/puzzle-sync.php requires this file for it, and
// js/main.js / js/dod.js mirror it client-side.
const PUZZLE_TYPES = ['Elimination Puzzle', 'Online Puzzle', 'Combo Puzzle'];

// Is $type one of the puzzle types? Case-insensitive, because Details.productType
// is free text (no FK to ProductTypes) and imports set it by name.
function isPuzzleType(?string $type): bool {
    foreach (PUZZLE_TYPES as $t) {
        if (strcasecmp((string)$type, $t) === 0) return true;
    }
    return false;
}

// The elimination puzzles specifically — the print-and-solve "cross off the
// suspects" ones. A narrower list than PUZZLE_TYPES above, because the
// Elimination Type badge (`suspect` / `code`) describes how THAT puzzle is
// solved and means nothing on an Online Puzzle. A Combo Puzzle's printable half
// IS an elimination puzzle (Vault page, Patreon date, difficulty), so it is here.
const ELIMINATION_PUZZLE_TYPES = ['Elimination Puzzle', 'Combo Puzzle'];

function isEliminationPuzzleType(?string $type): bool {
    foreach (ELIMINATION_PUZZLE_TYPES as $t) {
        if (strcasecmp((string)$type, $t) === 0) return true;
    }
    return false;
}

// The types played on the Puzzle Desk (puzzles.frenikadevon.com/desk): an
// Online Puzzle is an online elimination puzzle, its playable case authored in
// the Desk admin and listed there by the Desk row's + (lib/puzzle-desk.php,
// SPEC_PuzzleDesk.md §13). Its shelf is the Desk, never /puzzles. Mirrored in
// js/dod.js, js/main.js and js/project-form.js — change all four together.
const DESK_TYPES = ['Online Puzzle', 'Combo Puzzle'];

function isDeskType(?string $type): bool {
    foreach (DESK_TYPES as $t) {
        if (strcasecmp(trim((string)$type), $t) === 0) return true;
    }
    return false;
}

// THE COMBO PUZZLE (2026-12-04): a printable elimination puzzle (its Puzzle
// Vault page: hints, answer check) and the same case played on the Puzzle Desk,
// sold together on Etsy, Shopify and Patreon. It is on the Desk AND in the
// Vault, so it carries TWO codes: Details.accessCode is the Vault puzzle's code
// (every Vault path reads it, unchanged) and Details.deskCode (sql/073) is the
// Desk case's code — the Desk admin makes its own Vault row for that code and
// refuses one that belongs to a printable puzzle, so the two can never share.
// Mirrored in js/dod.js and js/main.js.
const COMBO_PUZZLE_TYPES = ['Combo Puzzle'];

function isComboPuzzleType(?string $type): bool {
    foreach (COMBO_PUZZLE_TYPES as $t) {
        if (strcasecmp(trim((string)$type), $t) === 0) return true;
    }
    return false;
}

// Played on the Desk and NEVER in the Puzzle Vault: the Online Puzzle. Every
// "not in the vault" rule asks this, not isDeskType(), so a Combo Puzzle keeps
// its Vault puzzle.
function isDeskOnlyType(?string $type): bool {
    return isDeskType($type) && !isComboPuzzleType($type);
}

// The type a Details row falls back on when none was sent. Renamed from
// 'Online Sequence' by sql/031 — see canonicalProductType() below.
const DEFAULT_PRODUCT_TYPE = 'Online Mystery';

// Type names that have been RENAMED, as old (lowercased) => current.
//
// Projects store the type by NAME (Details.productType has no FK), and every
// skill-generated Project Data.json in existence still says 'Online Sequence'.
// Mapping it here means an old bundle lands on the renamed type instead of
// quietly creating an unrecognised one that matches no to-do templates — the
// same "accept the old name, store the new one" arrangement as `etsyListing`
// in api/details.php and `completionCode` beside it.
const PRODUCT_TYPE_ALIASES = [
    'online sequence' => 'Online Mystery',
    // Became PARENT types in Dec 2026: every room made before the split is an
    // online one, the scavenger hunts on the yearly plan are printable ones, and
    // the escaperoom and puzzlebook skills still send the old names.
    'escape room'     => 'Online Escape Room',
    'book'            => 'Puzzle Book',
    'scavenger hunt'  => 'Printable Scavenger Hunt',
];

/** The current name for a type, resolving a rename. '' yields the default. */
function canonicalProductType(?string $type): string {
    $type = trim((string)$type);
    if ($type === '') return DEFAULT_PRODUCT_TYPE;
    return PRODUCT_TYPE_ALIASES[mb_strtolower($type)] ?? $type;
}

// The online mystery — what 'Online Sequence' was renamed to by sql/031. It is
// the one type whose access code and link are a SEQUENCE's, not a puzzle's,
// which is why it carries its own two Definition-of-Done requirements. Matched
// through canonicalProductType() so a row still holding the old name (an import
// that ran before the migration) is graded by the same rules.
function isOnlineMysteryType(?string $type): bool {
    return strcasecmp(canonicalProductType($type), 'Online Mystery') === 0;
}

// The mystery types — the ones frenikadevon publishes as mysteries (the same
// list as SITE_SYNC_MYSTERY_TYPES in api/site-sync.php). Used to pick a vault
// puzzle's call-to-action ('mystery') when a project is linked to one.
const MYSTERY_TYPES = ['Printable Mystery', 'Online Mystery', 'Interactive Mystery', 'Combo Mystery'];

function isMysteryType(?string $type): bool {
    $type = canonicalProductType($type);
    foreach (MYSTERY_TYPES as $t) {
        if (strcasecmp($type, $t) === 0) return true;
    }
    return false;
}

// The types linked to a mystery in REVEAL (reveal.frenikadevon.com), matched by
// slug, whose Access Code is that mystery's host unlock code (config/reveal.php).
// Reveal's own "custom" mysteries are not tracked here. Reveal is an optional
// add-on: it is never part of the Definition of Done (2026-11-30).
// Mirrored in js/dod.js.
const REVEAL_TYPES = ['Printable Mystery'];

function isRevealType(?string $type): bool {
    $type = canonicalProductType($type);
    foreach (REVEAL_TYPES as $t) {
        if (strcasecmp($type, $t) === 0) return true;
    }
    return false;
}

// The escape rooms — a completely different kind of project from everything
// else on the board. No Etsy or Patreon release, no listing, no access code;
// instead a Room #, a beta testing window, an early release and an access-live
// date, with revenue reported by the Metrics app under the Room #. So they get
// their OWN Review rules (dodEscapeRoomReviewMissing() below) rather than a
// string of exemptions threaded through everyone else's. Mirrored in js/dod.js.
// Full criteria: docs/DOD-Escape-Room.md.
//
// These are the ONLINE rooms. 'Escape Room' is now the parent of Online Escape
// Room and Printable Escape Room (2026-12-27) and stays here for rows that still
// hold it. A PRINTABLE Escape Room is not one of these: it is a printed kit with
// no Room #, beta or Access Live, graded by the standard profile.
const ESCAPE_ROOM_TYPES = ['Online Escape Room', 'Escape Room'];

function isEscapeRoomType(?string $type): bool {
    foreach (ESCAPE_ROOM_TYPES as $t) {
        if (strcasecmp((string)$type, $t) === 0) return true;
    }
    return false;
}

// The printables — stickers, trackers, journals: a print-at-home file sold on
// Etsy, with no game, no puzzle and no page of their own. 'Printables' is the
// parent in ProductTypes (sql/040); a project is always a leaf, but the parent
// name is listed too so a row that ever stored it is graded the same way.
// None of the landing page, special page, access code, sequence link or
// difficulty applies to them, so dodReviewMissing() drops the rows that would
// otherwise ask (the access code, sequence link and difficulty rows are
// already type-gated to other types). Everything every product owes — the Etsy
// date, price, Dropbox, listing, blurb, Patreon live when a Patreon date is set
// and the four marketing flags at Done — still applies. Mirrored in js/dod.js,
// and the form hides the same fields (applyProductType() in js/project-form.js).
// Not to be confused with 'Printable Mystery', which is a mystery.
const PRINTABLES_TYPES = ['Printables', 'Stickers', 'Trackers', 'Journal'];

function isPrintablesType(?string $type): bool {
    foreach (PRINTABLES_TYPES as $t) {
        if (strcasecmp((string)$type, $t) === 0) return true;
    }
    return false;
}

// The digital products — a download sold on Etsy, with no page of its own and
// no Patreon drop. None of the landing page, Patreon release date / live /
// listing, difficulty, access code, theme, sequence link, special page,
// expansion pack or host pack applies to them, so dodReviewMissing() drops the
// three rows that would otherwise ask: 'Landing page', 'Special page' and
// 'Patreon live' (the rest of that list is already type-gated to other types).
// Everything every product owes — the Etsy date, price, Dropbox, listing, blurb
// and the four marketing flags at Done — still applies. Mirrored in js/dod.js,
// and the form hides the same fields (hiddenForDigital() in js/project-form.js).
// Matched by name, like the printables, so renaming the type in Diagnostics
// means editing both lists.
const DIGITAL_TYPES = ['Digital'];

function isDigitalType(?string $type): bool {
    foreach (DIGITAL_TYPES as $t) {
        if (strcasecmp((string)$type, $t) === 0) return true;
    }
    return false;
}

// The puzzle books (2026-11-15): a project of type Puzzle Book (a child of the
// parent type Book since Dec 2026; 'Book' is the name it had before) is a card on the Puzzle
// Book Shelf, the "Puzzle Books" section of frenikadevon.com/puzzles, the way an
// elimination puzzle is a card on the Puzzle Shelf. So its landing page is
// pinned to that section (puzzleLandingPageFor() in config/puzzle-vault.php),
// every Save syncs its card (api/site-sync.php), and it has no Special Page,
// Access Code, Sequence Link, Expansion Pack or Host Pack (the form hides them
// while empty). Of those only the Special Page is ever a DoD row, so
// dodReviewMissing() drops it for a book. Matched by name; mirrored in js/dod.js.
const PUZZLE_BOOK_TYPES = ['Puzzle Book', 'Book'];

function isPuzzleBookType(?string $type): bool {
    foreach (PUZZLE_BOOK_TYPES as $t) {
        if (strcasecmp(trim((string)$type), $t) === 0) return true;
    }
    return false;
}

// The printable scavenger hunts (2027-01-02): sold only on Etsy, with no landing
// page and no Pinterest, blog, email or social posts, so neither the Landing page
// row at Review nor the four marketing flags at Done is asked, and the grid's
// badge does not ask for Pinterest. Everything else a standard product owes still
// applies. Tested by NAME and not by profile, because sql/079 stored 'standard'
// as this type's dodProfile. The online hunt keeps the standard rules. Mirrored
// in js/dod.js. The old name 'Scavenger Hunt' is its alias.
const ETSY_ONLY_TYPES = ['Printable Scavenger Hunt', 'Scavenger Hunt'];

function isEtsyOnlyType(?string $type): bool {
    foreach (ETSY_ONLY_TYPES as $t) {
        if (strcasecmp(trim((string)$type), $t) === 0) return true;
    }
    return false;
}

// The products sold from their OWN website rather than Etsy: the Makers Profit
// Calculator's features and the escape-room educator licence. They follow the
// escape room's pattern (docs/Registry_Spec.md §4.2): no Etsy release date, no
// Etsy listing, no add-ons; a beta window, an early release (date + price) and
// an access-live date instead. Graded by the 'own_site' profile, which is the
// escape room's rules minus Room # (that is the escape room's link to Metrics),
// with "Room page" called "Product page". Matched by name like every other
// type list; ProductTypes.dodProfile can also give the profile to a type added
// later under Registry > Product Types. Mirrored in js/dod.js.
const OWN_SITE_TYPES = ['Calculator', 'Licence'];

function isOwnSiteType(?string $type): bool {
    foreach (OWN_SITE_TYPES as $t) {
        if (strcasecmp((string)$type, $t) === 0) return true;
    }
    return false;
}

// ── Definition-of-Done PROFILES ──────────────────────────────────────────────
//
// A profile is a NAME for the rules a type has always been graded by, not a
// new rule set. Which profile a type uses is ProductTypes.dodProfile when that
// is set (Registry > Product Types); otherwise it is derived from the type name
// exactly as the isXType() tests above always decided. The derivation is the
// fallback forever: Details.productType is free text with no FK, so a name with
// no ProductTypes row is still graded the way it always was.
//
// The rows each profile asks for, in order, are in dodReviewMissing() /
// dodDoneMissing() below; the cross-cutting rules (free gift, Patreon live,
// special project, the four marketing flags) apply on top with the per-profile
// exceptions noted there. The "!" badge waivers are dodBadgeWaives(). Mirrored
// in js/dod.js — change both together.
const DOD_PROFILES = [
    'standard'           => 'Standard (Etsy product with a landing page)',
    'online_mystery'     => 'Online mystery (+ access code, sequence link)',
    'puzzle'             => 'Puzzle (no landing page; listing at Done)',
    'elimination_puzzle' => 'Elimination puzzle (+ Patreon date, difficulty, vault)',
    'printable'          => 'Printable (no landing page or special page)',
    'digital'            => 'Digital (no landing page, special page or Patreon)',
    'escape_room'        => 'Escape room (beta, early release, access live, Room #)',
    'own_site'           => 'Own website (escape-room rules without Room #)',
];

// The profile a type name falls into by name alone: today's rules.
function dodDeriveProfile(?string $type): string {
    $type = canonicalProductType($type);
    if (isEscapeRoomType($type))        return 'escape_room';
    if (isOwnSiteType($type))           return 'own_site';
    if (isEliminationPuzzleType($type)) return 'elimination_puzzle';
    if (isPuzzleType($type))            return 'puzzle';
    if (isOnlineMysteryType($type))     return 'online_mystery';
    if (isPrintablesType($type))        return 'printable';
    if (isDigitalType($type))           return 'digital';
    return 'standard';
}

// lowercased type name => profile, for the types whose ProductTypes.dodProfile
// is set. Filled once per request by registryLoadDodProfiles() in
// lib/registry.php for callers that have a database. A caller that never fills
// it (or a database without sql/049) gets the derived profile.
function dodProfileMap(?array $set = null): array {
    static $map = [];
    if ($set !== null) {
        $map = [];
        foreach ($set as $name => $profile) {
            if (isset(DOD_PROFILES[$profile])) $map[mb_strtolower(trim((string)$name))] = $profile;
        }
    }
    return $map;
}

// The profile that grades a type: $ctx['dodProfile'] when the caller already
// knows it, then the registry's map (canonical name, then the raw name), then
// the derivation.
function dodProfileFor(?string $type, array $ctx = []): string {
    $given = $ctx['dodProfile'] ?? null;
    if (is_string($given) && isset(DOD_PROFILES[$given])) return $given;
    $map = dodProfileMap();
    if ($map) {
        $canon = mb_strtolower(canonicalProductType($type));
        if (isset($map[$canon])) return $map[$canon];
        $raw = mb_strtolower(trim((string)$type));
        if ($raw !== '' && isset($map[$raw])) return $map[$raw];
    }
    return dodDeriveProfile($type);
}

// The profiles graded by the escape-room rules. Their Etsy date, listing and
// add-ons are cleared on save (lib/project-write.php, api/details.php) and they
// never appear in the Metrics Etsy feed (api/released-projects.php).
function dodIsOwnSiteProfile(string $profile): bool {
    return $profile === 'escape_room' || $profile === 'own_site';
}

// Is this type sold from its own site (escape room, Calculator, Licence ...)?
function isOffEtsyType(?string $type, array $ctx = []): bool {
    return dodIsOwnSiteProfile(dodProfileFor($type, $ctx));
}

// THE FREE GIFT IS OUTSIDE THE DEFINITION OF DONE. Details.freeOn (sql/038)
// marks the project given away for joining the mailing list on
// frenikadevon.com/puzzles or /mystery. It is not sold, not launched and not on
// Patreon, so nothing the checklist asks — release dates, price, listing,
// landing page, marketing flags — applies, and it owes NOTHING before Review or
// Done. dodReviewMissing() and dodDoneMissing() both return empty for it, so
// every caller (the move gate, the board, the connector) agrees. Mirrored as
// isFreeGift() in js/dod.js. An un-migrated Details row has no freeOn key and
// is simply not free.
const FREE_GIFT_PAGES = ['puzzles', 'mystery'];

function isFreeGift(?array $d): bool {
    return in_array($d['freeOn'] ?? null, FREE_GIFT_PAGES, true);
}

// "Today" for the date-based gates, as YYYY-MM-DD in the server timezone
// (America/Chicago, set in config/db.php) — the same calendar day js/dod.js
// computes with dodToday(). $ctx['today'] overrides it so a caller that already
// has a "today" (lib/insights.php) grades against the same day it reports.
function dodToday(array $ctx = []): string {
    $t = $ctx['today'] ?? null;
    return (is_string($t) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) ? $t : date('Y-m-d');
}

// The YYYY-MM-DD part of a DATE/DATETIME value, or '' when there is none.
// Plain string comparison of two of these is a correct date comparison.
function dodDate($v): string {
    $s = substr(trim((string)$v), 0, 10);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : '';
}

// Treat "", null, and (for numbers) 0-length as "not provided".
function dodHas($v): bool {
    return $v !== null && trim((string)$v) !== '';
}

// A truthy boolean flag (accepts 1 / '1' / true).
function dodTruthy($v): bool {
    return $v === 1 || $v === '1' || $v === true;
}

// ── eCommerce platforms (Details.salesPlatforms, sql/062) ────────────────────
//
// Which stores a project is sold on, ticked on the project form. Each key owes
// its own fields, and only when ticked:
//   - etsy:    the Etsy release date (Review) and the Etsy listing (Review; a
//              puzzle's at Done, as always).
//   - patreon: the Patreon release date (Review, waived for a special project
//              exactly as the elimination puzzle's always was), Patreon Live
//              once that date is set (Review) and the Patreon listing (Done,
//              because a scheduled post has no public link until it goes up).
//   - amazon / shopify / tpt: their link, at the same stage as the Etsy
//              listing. They have no release date.
// THE COLUMN BEING NULL MEANS "NOT CHOSEN YET", graded exactly as before the
// column existed (dodSalesPlatforms() returns null): Etsy owed, Patreon gated
// the old way. An empty string is "none of them". The free gift and the
// own-site profiles (escape room, Calculator, Licence) ignore the list: the
// first owes nothing and the second has its own rules. Mirrored as
// SALES_PLATFORMS in js/dod.js and drawn by applySalesPlatforms() in
// js/project-form.js; the order here is the stored and displayed order.
const SALES_PLATFORMS = [
    'etsy'    => ['label' => 'Etsy',    'link' => 'listing',        'linkLabel' => 'Listing'],
    'patreon' => ['label' => 'Patreon', 'link' => 'patreonListing', 'linkLabel' => 'Patreon listing'],
    'amazon'  => ['label' => 'Amazon',  'link' => 'amazonLink',     'linkLabel' => 'Amazon link'],
    'shopify' => ['label' => 'Shopify', 'link' => 'shopifyLink',    'linkLabel' => 'Shopify link'],
    'tpt'     => ['label' => 'TPT',     'link' => 'tptLink',        'linkLabel' => 'TPT link'],
];

// The platform keys in $raw (a list, or the stored comma-separated string),
// known keys only, in SALES_PLATFORMS order. Labels are accepted too
// ('Etsy', 'TPT'), so an import can name them either way.
function normalizeSalesPlatforms($raw): array {
    $parts = is_array($raw) ? $raw : explode(',', (string)$raw);
    $want  = [];
    foreach ($parts as $part) {
        $k = mb_strtolower(trim((string)$part));
        if ($k === 'teachers pay teachers' || $k === 'teacherspayteachers') $k = 'tpt';
        if (isset(SALES_PLATFORMS[$k])) $want[$k] = true;
    }
    return array_values(array_filter(array_keys(SALES_PLATFORMS), fn($k) => isset($want[$k])));
}

// The platforms a Details row has chosen, or null when it has not chosen
// (NULL column, an un-migrated row, or no row at all): the legacy rules.
function dodSalesPlatforms(?array $d): ?array {
    if (!$d || !array_key_exists('salesPlatforms', $d) || $d['salesPlatforms'] === null) return null;
    return normalizeSalesPlatforms($d['salesPlatforms']);
}

// The Amazon / Shopify / TPT rows, owed when ticked. Etsy and Patreon have
// their own rules in the functions below.
function dodOtherPlatformMissing(?array $platforms, ?array $d): array {
    $missing = [];
    foreach (['amazon', 'shopify', 'tpt'] as $k) {
        if ($platforms !== null && in_array($k, $platforms, true)
            && !dodHas($d[SALES_PLATFORMS[$k]['link']] ?? null)) {
            $missing[] = SALES_PLATFORMS[$k]['linkLabel'];
        }
    }
    return $missing;
}

// Requirements to reach REVIEW. $p = project fields (releaseDate, price,
// landingPage); $d = persisted Details row (or null). Online Mystery cards
// additionally require access code + sequence link; puzzle cards require the
// solution code, which is what makes their Verify page able to reveal anything.
//
// PUZZLES DO NOT OWE A LANDING PAGE. An elimination puzzle ships as a printable
// PDF and its public front door is the Verify page on puzzles.frenikadevon.com,
// reached by the puzzle code — there is no frenikadevon /<slug> page to create,
// so requiring one would badge every puzzle forever for a thing that is never
// going to exist. Mirrored in js/dod.js, and in renderLandingActions() in
// js/project-form.js, which hides the Create Landing Page button for the same
// reason. A puzzle that DOES have a URL in the field keeps it: this drops the
// requirement, it does not reject the value.
//
// $ctx carries the facts this function cannot see for itself — today just
// `puzzleVault`, which needs a query against a SECOND database. It is a
// tri-state: true (complete), false (missing or incomplete), or absent/null
// meaning NOT ASKED. Absent never blocks. A caller that cannot afford the
// lookup (lib/insights.php walks the whole board; js/dod.js has no database at
// all) simply omits it, and an unreachable Puzzles DB must not freeze the
// board — every other read of that vault is best-effort for the same reason.
function dodReviewMissing(array $p, ?array $d, array $ctx = []): array {
    $missing = dodReviewMissingRules($p, $d, $ctx);
    if (DOD_REQUIRE_CHANNEL && !isFreeGift($d) && array_key_exists('channelID', $p) && empty($p['channelID'])) {
        $missing[] = 'Product line';
    }
    return $missing;
}

// The Review rules proper (dodReviewMissing() adds the product-line switch).
function dodReviewMissingRules(array $p, ?array $d, array $ctx = []): array {
    // A free gift owes nothing — see isFreeGift().
    if (isFreeGift($d)) return [];

    $profile = dodProfileFor($d['productType'] ?? null, $ctx);

    // An escape room (and the other own-site products) shares almost none of
    // the rules below — see dodEscapeRoomReviewMissing().
    if (dodIsOwnSiteProfile($profile)) {
        return dodEscapeRoomReviewMissing($p, $d, ['dodProfile' => $profile] + $ctx);
    }
    $isPuzzle = $profile === 'puzzle' || $profile === 'elimination_puzzle';
    $noPage   = $isPuzzle || $profile === 'printable' || $profile === 'digital';

    // The eCommerce platforms (sql/062). null = not chosen: the rules below as
    // they always were. Otherwise Etsy's and Patreon's rows are owed only when
    // ticked — see SALES_PLATFORMS.
    $platforms = dodSalesPlatforms($d);
    $etsy      = $platforms === null || in_array('etsy', $platforms, true);
    $patreon   = $platforms !== null && in_array('patreon', $platforms, true);

    $missing = [];
    if ($etsy && !dodHas($p['releaseDate'] ?? null)) $missing[] = 'Etsy release date';
    // A ticked Patreon owes its date, except on a special project — the same
    // waiver the elimination puzzle's Patreon date has always had (below).
    if ($patreon && !dodTruthy($d['isSpecial'] ?? null)
        && !dodHas($p['patreonReleaseDate'] ?? null)) $missing[] = 'Patreon release date';
    if (!dodHas($p['price']       ?? null)) $missing[] = 'Price';
    // Puzzles, printables and digital products have no landing page — see
    // isPrintablesType() and isDigitalType(). Nor has a printable scavenger hunt.
    if (!$noPage && !isEtsyOnlyType($d['productType'] ?? null) && !dodHas($p['landingPage'] ?? null)) $missing[] = 'Landing page';
    if (!dodHas($d['dropbox']     ?? null)) $missing[] = 'Dropbox';
    // A PUZZLE'S ETSY LISTING IS A **DONE** REQUIREMENT, NOT A REVIEW ONE — see
    // dodDoneMissing() below. Every other type still owes it before Review.
    if ($etsy && !$isPuzzle && !dodHas($d['listing'] ?? null)) $missing[] = 'Listing';
    // Amazon / Shopify / TPT links follow the Etsy listing's stage: here, or
    // at Done for a puzzle.
    if (!$isPuzzle) $missing = array_merge($missing, dodOtherPlatformMissing($platforms, $d));
    if (!dodHas($d['blurb']       ?? null)) $missing[] = 'Blurb';
    // PATREON MUST BE CONFIRMED LIVE BEFORE ANYTHING REACHES REVIEW.
    //
    // The launch playbook no longer publishes the Etsy listing early "for SEO
    // indexing" — the listing is built and SEO'd at T-20 but stays a DRAFT
    // until launch day, and is published only after somebody has seen the
    // Patreon AVAILABLE NOW post actually go up. A drafted-but-published
    // listing is still findable and buyable with nothing announcing it, which
    // was quietly undercutting the Patreon-exclusive window.
    //
    // This is the CONFIRMATION, not the plan: Projects.patreonReleaseDate (and
    // the `patreon_live` milestone behind it) says when the drop was meant to
    // happen, and a date that has passed is not evidence the post went out.
    // That gap is the whole failure this gate catches, so they stay separate.
    //
    // It sits in REVIEW rather than Done because Review already requires
    // `listing` for every non-puzzle type, and the project-data spec now
    // forbids recording a listing URL while patreonLive is false — so the two
    // arrive together. Puzzles owe their listing at Done instead, but their
    // Patreon drop still leads Etsy, so the row belongs here for them too.
    //
    // NO PATREON DATE, NO GATE. A project with no patreonReleaseDate has no
    // Patreon drop planned at all, and there is nothing for somebody to have
    // seen go up — demanding the confirmation there would badge every product
    // that simply isn't going on Patreon. An elimination puzzle is unaffected:
    // it owes that date below, so the gate always applies to it.
    //
    // A DIGITAL PRODUCT IS NEVER ASKED, not even with a Patreon date on file
    // (one left over from a retype, say). It has no Patreon drop to confirm,
    // and the form hides the Patreon Live box for it while unticked, so the
    // gate would block the card with no box to tick.
    //
    // ONCE THE PLATFORMS ARE CHOSEN (sql/062) the tick decides instead: Patreon
    // ticked asks it whenever a Patreon date is set (a digital product
    // included — ticking Patreon is what shows its box), unticked never asks.
    $patreonGate = $platforms === null ? $profile !== 'digital' : $patreon;
    if ($patreonGate
        && dodHas($p['patreonReleaseDate'] ?? null)
        && !dodTruthy($d['patreonLive'] ?? null)) $missing[] = 'Patreon live';

    // WHAT A SPECIAL PROJECT OWES IN RETURN (sql/036). isSpecial drops the
    // standard-launch requirements this project was never going to meet, so it
    // has to say where the thing actually lives instead: Details.specialPage is
    // the one-off page it is sold or given away from. Without it a special
    // project would reach Review having answered nothing about its own front
    // door, which would make the flag a way of switching the checklist off.
    // Escape rooms are graded by dodEscapeRoomReviewMissing() and are not held
    // to this — their front door is the Room Page, and the form hides Special
    // Page for them.
    // Printables and digital products have no Special Page (the form hides
    // it), so they are not held to it either.
    // A puzzle book has no Special Page either (isPuzzleBookType()).
    if (dodTruthy($d['isSpecial'] ?? null) && $profile !== 'printable' && $profile !== 'digital'
        && !isPuzzleBookType($d['productType'] ?? null)
        && !dodHas($d['specialPage'] ?? null)) $missing[] = 'Special page';

    if ($profile === 'online_mystery') {
        if (!dodHas($d['accessCode']   ?? null)) $missing[] = 'Access code';
        if (!dodHas($d['sequenceLink'] ?? null)) $missing[] = 'Sequence link';
    }
    if ($isPuzzle) {
        if (!dodHas($d['solutionCode'] ?? null)) $missing[] = 'Solution code';
    }

    // AN ONLINE PUZZLE OWES ITS PLAYABLE CASE (SPEC_PuzzleDesk.md §13): a case
    // on the Puzzle Desk with this project's code that passes the Desk's
    // validator, and its Case Closed card's art and tagline. Both live in a
    // SECOND database, so they arrive in $ctx (deskDodContext() in
    // lib/puzzle-desk.php) as the same tri-state as `puzzleVault`: true,
    // false, or absent = not asked, which never blocks.
    if (isDeskType($d['productType'] ?? null)) {
        // A Combo Puzzle finds its case by its own Desk Code (sql/073). Asked
        // only where the column was read (projectDodMissing()'s SELECT *), so
        // a query that doesn't select it, or a database before 073, never blocks.
        if (isComboPuzzleType($d['productType'] ?? null) && array_key_exists('deskCode', $d)
            && !dodHas($d['deskCode'] ?? null)) $missing[] = 'Desk code';
        if (array_key_exists('deskCase', $ctx) && $ctx['deskCase'] === false) $missing[] = 'Playable case';
        if (array_key_exists('deskCard', $ctx) && $ctx['deskCard'] === false) $missing[] = 'Card art & tagline';
    }

    // ── What an ELIMINATION PUZZLE owes on top of everything above ──────────
    //
    // Narrower than isPuzzleType() beside it, deliberately: these are the
    // print-and-solve puzzles that ship through the vault and the shelf, and
    // 'Online Puzzle' is only kept alive so already-imported projects keep
    // working — holding old rows to a standard invented after them would badge
    // them forever.
    //
    // A puzzle is reviewable when somebody else could pick it up and launch it,
    // and each of these is a thing that cannot be recovered later:
    //   - BOTH release dates, because the Patreon drop leads Etsy and the gap
    //     between them IS the exclusive window. The Etsy date is required of
    //     every type above; the Patreon one is required only here.
    //   - Difficulty, because the shelf card is built from the project when the
    //     + is pressed and puzzle-api.php refuses to overwrite one afterwards —
    //     an ungraded card has to be re-graded by hand in landing-admin.
    //   - The vault, because a puzzle whose Verify page has no hints and no
    //     answer is not a puzzle anybody can finish.
    if ($profile === 'elimination_puzzle') {
        // ISSPECIAL WAIVES THIS ONE ROW (sql/036). A special project is an
        // exception — a collaboration, a freebie, something that was never
        // going on Patreon — and badging it forever for a drop it is not
        // having is how a checklist stops being read. Nothing else here is
        // waived; the 'Patreon live' gate above already only fires when a
        // Patreon date is set, so it falls away with the date rather than
        // needing its own exemption.
        // Once the platforms are chosen, the Patreon tick asks for it instead
        // (above), so an elimination puzzle that isn't going on Patreon owes
        // no Patreon date.
        if ($platforms === null && !dodTruthy($d['isSpecial'] ?? null)
            && !dodHas($p['patreonReleaseDate'] ?? null)) $missing[] = 'Patreon release date';
        if (!dodHas($d['difficulty']         ?? null)) $missing[] = 'Difficulty';
        // Tri-state: only an explicit FALSE blocks. See $ctx above.
        if (array_key_exists('puzzleVault', $ctx) && $ctx['puzzleVault'] === false) {
            $missing[] = 'Puzzle vault';
        }
    }

    // A Printable Mystery's Reveal mystery is an optional add-on, never a
    // Definition-of-Done row (2026-11-30): no Reveal rule here or in Done.
    return $missing;
}

// What an ESCAPE ROOM owes before Review — instead of, not on top of, the
// rules in dodReviewMissing(). Documented for people in docs/DOD-Escape-Room.md.
//
// DELIBERATELY NOT REQUIRED: the Etsy release date, the Etsy listing and
// Patreon Live. A room is never on Etsy or Patreon, so each of those would
// badge every room forever for a thing that is never going to exist.
//
// REVIEW MEANS "BETA IS OVER". The one date gate here is that the beta testing
// window has ENDED — its last day is strictly before today, so a room whose
// testers are still playing today is not reviewable yet. Everything else is a
// field a person has to fill in so the room can be launched from the record:
//   - Room #, because it is the only thing that ties the room to its revenue
//     in the Metrics app; without it the project's revenue panel is empty.
//   - Room page (Projects.landingPage, relabelled), required of every room.
//   - Early release date + price and the access-live date: the launch plan the
//     Done gate is then measured against.
//   - Price, Dropbox and Blurb, which every product type owes.
function dodEscapeRoomReviewMissing(array $p, ?array $d, array $ctx = []): array {
    $today     = dodToday($ctx);
    $betaStart = dodDate($d['betaStartDate'] ?? null);
    $betaEnd   = dodDate($d['betaEndDate']   ?? null);

    // The own-site products (Calculator, Licence) follow these rules too, minus
    // Room # (that number exists only to tie an escape room to its Metrics
    // revenue), and their front door is called the Product page.
    $isRoom = dodProfileFor($d['productType'] ?? null, $ctx) === 'escape_room';

    $missing = [];
    if ($isRoom && !dodHas($d['roomNumber'] ?? null)) $missing[] = 'Room #';
    if (!dodHas($p['landingPage'] ?? null)) $missing[] = $isRoom ? 'Room page' : 'Product page';
    if (!dodHas($p['price']       ?? null)) $missing[] = 'Price';
    if (!dodHas($d['dropbox']     ?? null)) $missing[] = 'Dropbox';
    if (!dodHas($d['blurb']       ?? null)) $missing[] = 'Blurb';
    if ($betaStart === '' || $betaEnd === '') $missing[] = 'Beta testing window';
    // Reported whenever it is not demonstrably over — including when there is
    // no end date to judge by — so the server's list and the client checklist
    // (which always shows this row) name the same things.
    if ($betaEnd === '' || $betaEnd >= $today) $missing[] = 'Beta testing finished';
    if (!dodHas($d['earlyReleaseDate']  ?? null)) $missing[] = 'Early release date';
    if (!dodHas($d['earlyReleasePrice'] ?? null)) $missing[] = 'Early release price';
    if (!dodHas($d['accessLiveDate']    ?? null)) $missing[] = 'Access live date';
    return $missing;
}

// Requirements DONE adds on top of Review's.
//
// A PUZZLE'S ETSY LISTING LIVES HERE, not in Review. A puzzle is finished and
// reviewable as a PDF before it is a product for sale: the listing is written
// from the blurb and the mock-ups once the thing itself is done, so demanding
// it at Review inverts the order the work actually happens in. Every other type
// still owes its listing before Review — for those the listing IS the review.
//
// AN ESCAPE ROOM IS DONE ONCE IT IS LIVE. Its access-live date must have
// ARRIVED (today or earlier — on the day it goes live it is live), on top of
// the four marketing flags every type owes. Unlike the beta gate this one is
// inclusive: the beta window's last day is still a testing day, whereas the
// live date is the first day the room is open.
function dodDoneMissing(array $p, ?array $d, array $ctx = []): array {
    // A free gift owes nothing — see isFreeGift().
    if (isFreeGift($d)) return [];

    $profile = dodProfileFor($d['productType'] ?? null, $ctx);

    $isPuzzle  = $profile === 'puzzle' || $profile === 'elimination_puzzle';
    // The eCommerce platforms (sql/062); null = not chosen, the old rules.
    // The own-site profiles never use them.
    $platforms = dodIsOwnSiteProfile($profile) ? [] : dodSalesPlatforms($d);
    $etsy      = $platforms === null || in_array('etsy', $platforms, true);

    $missing = [];
    if ($isPuzzle && $etsy && !dodHas($d['listing'] ?? null)) $missing[] = 'Listing';
    if ($isPuzzle) $missing = array_merge($missing, dodOtherPlatformMissing($platforms, $d));
    // The Patreon post's link, owed once Patreon is ticked. At Done for every
    // type: a post scheduled ahead (which satisfies Patreon Live at Review)
    // has no public link until it goes up.
    if ($platforms !== null && in_array('patreon', $platforms, true)
        && !dodHas($d['patreonListing'] ?? null)) $missing[] = 'Patreon listing';
    if (dodIsOwnSiteProfile($profile)) {
        $live = dodDate($d['accessLiveDate'] ?? null);
        if ($live === '' || $live > dodToday($ctx)) $missing[] = 'Access live date reached';
    }
    // A printable scavenger hunt has no marketing to confirm — see isEtsyOnlyType().
    if (isEtsyOnlyType($d['productType'] ?? null)) return $missing;
    if (!dodTruthy($d['pinterest']   ?? null)) $missing[] = 'Pinterest';
    if (!dodTruthy($d['blog']        ?? null)) $missing[] = 'Blog';
    if (!dodTruthy($d['socialMedia'] ?? null)) $missing[] = 'Social media';
    if (!dodTruthy($d['email']       ?? null)) $missing[] = 'Email';
    return $missing;
}

// Human-readable list of what's still missing to move this card to $target.
// Empty array means every requirement is met. Done is cumulative — it includes
// all of Review's requirements plus everything in dodDoneMissing().
function dodMissing(string $target, array $p, ?array $d, array $ctx = []): array {
    if ($target === 'Review') {
        return dodReviewMissing($p, $d, $ctx);
    }
    if ($target === 'Done') {
        return array_merge(dodReviewMissing($p, $d, $ctx), dodDoneMissing($p, $d, $ctx));
    }
    // Backlog / Next / In Progress have no Definition-of-Done gate.
    return [];
}

// ── The grid's "!" badge (isIncomplete) ──────────────────────────────────────
//
// "Is this record filled in?", not "may this card advance?". True when the
// Details row is missing, or canva / dropbox / mockUps / listing / pinterest is
// empty, minus each profile's waivers: an elimination puzzle owes no mock-ups
// (it ships as a PDF and the skill never makes one), and a product sold from
// its own site (escape room, Calculator, Licence) owes no Etsy listing. A
// printable scavenger hunt owes no Pinterest (isEtsyOnlyType()). A free
// gift is never incomplete. Computed twice, here for lib/insights.php and as
// SQL by dodIncompleteCaseSql() for api/projects.php, and both must agree.
// The waivers key off the RAW stored type (no alias mapping), as the badge
// always has.

// The derivation WITHOUT the alias/default mapping, for the badge. Only the
// profiles that waive something matter here.
function dodDeriveProfileRaw(string $type): string {
    if (isEscapeRoomType($type))        return 'escape_room';
    if (isOwnSiteType($type))           return 'own_site';
    if (isEliminationPuzzleType($type)) return 'elimination_puzzle';
    return 'standard';
}

// [waivesMockUps, waivesListing] for a stored type name.
function dodBadgeWaives(?string $type): array {
    $raw = trim((string)$type);
    if ($raw === '') return [false, false];
    $profile = dodProfileMap()[mb_strtolower($raw)] ?? dodDeriveProfileRaw($raw);
    return [$profile === 'elimination_puzzle', dodIsOwnSiteProfile($profile)];
}

// The badge for one row carrying the Details columns plus `detailsID` (null
// when the project has no Details row): the shape lib/insights.php selects.
function dodRecordIncomplete(array $p): bool {
    if (isFreeGift($p)) return false;
    if (($p['detailsID'] ?? null) === null) return true;
    [$noMockUps, $noListing] = dodBadgeWaives($p['productType'] ?? null);
    // Not sold on Etsy (the platforms chosen without it, sql/062): no listing owed.
    $platforms = dodSalesPlatforms($p);
    if ($platforms !== null && !in_array('etsy', $platforms, true)) $noListing = true;
    return trim((string)($p['canva']   ?? '')) === ''
        || trim((string)($p['dropbox'] ?? '')) === ''
        || (!$noMockUps && trim((string)($p['mockUps'] ?? '')) === '')
        || (!$noListing && trim((string)($p['listing'] ?? '')) === '')
        || (!isEtsyOnlyType($p['productType'] ?? null) && (int)($p['pinterest'] ?? 0) === 0);
}

// The stored type names whose profile waives mock-ups / the listing, for the
// SQL badge: the derived names plus every name the registry's map gives such a
// profile, minus any derived name the map moved to a profile that does not.
function dodBadgeWaiverTypes(): array {
    $map  = dodProfileMap();
    $mock = [];
    $list = [];
    foreach (array_merge(ELIMINATION_PUZZLE_TYPES, ESCAPE_ROOM_TYPES, OWN_SITE_TYPES, array_keys($map)) as $name) {
        [$m, $l] = dodBadgeWaives($name);
        if ($m) $mock[mb_strtolower($name)] = $name;
        if ($l) $list[mb_strtolower($name)] = $name;
    }
    return ['mockUps' => array_values($mock), 'listing' => array_values($list)];
}

// The isIncomplete CASE expression for a query joining Projects p and Details
// d. $freeOnSql is 'd.freeOn', or 'NULL' on a database without sql/038. The
// type lists are quoted LITERALS: comparing a column to a literal is safe (the
// literal adopts the column's collation); column-to-column comparison is what
// raises "Illegal mix of collations" (CLAUDE.md).
//
// $platformsSql is 'd.salesPlatforms', or 'NULL' before sql/062: a project whose
// platforms were chosen without Etsy owes no Etsy listing.
function dodIncompleteCaseSql(PDO $pdo, string $freeOnSql, string $platformsSql = 'NULL'): string {
    $w  = dodBadgeWaiverTypes();
    $in = fn(array $names) => implode(', ', array_map([$pdo, 'quote'], $names ?: ['']));
    return "CASE
      WHEN d.projectID IS NULL THEN 1
      -- A free gift requires no fields, so it is never incomplete.
      WHEN IFNULL($freeOnSql, '') IN ('puzzles', 'mystery') THEN 0
      WHEN IFNULL(d.canva, '') = '' THEN 1
      WHEN IFNULL(d.dropbox, '') = '' THEN 1
      -- Mock-ups are waived for elimination puzzles (printable PDFs).
      WHEN IFNULL(d.mockUps, '') = '' AND IFNULL(d.productType, '') NOT IN (" . $in($w['mockUps']) . ") THEN 1
      -- The Etsy listing is waived for products sold from their own site.
      -- ...and for a project whose chosen platforms leave Etsy out (sql/062).
      WHEN IFNULL(d.listing, '') = '' AND IFNULL(d.productType, '') NOT IN (" . $in($w['listing']) . ")
           AND ($platformsSql IS NULL OR FIND_IN_SET('etsy', REPLACE($platformsSql, ' ', '')) > 0) THEN 1
      -- Pinterest is waived for the printable scavenger hunts.
      WHEN IFNULL(d.pinterest, 0) = 0 AND IFNULL(d.productType, '') NOT IN (" . $in(ETSY_ONLY_TYPES) . ") THEN 1
      ELSE 0
    END";
}


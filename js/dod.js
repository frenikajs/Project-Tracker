// ============================================================
// Definition of Done — client-side mirror of config/dod.php.
// Used for instant feedback in the form checklist and the board.
// MUST stay in sync with config/dod.php (the authoritative server copy).
//
// Exposes globals: KANBAN_ORDER, kanbanOrder(), isPuzzleType(), isEscapeRoomType(),
// isPrintablesType(), isDigitalType(), isOwnSiteType(), dodProfileFor(), isOffEtsyType(),
// isFreeGift(), dodToday(), dodMissing().
// ============================================================

// The parked column — mirrors ICEBOX_STATUS in config/dod.php.
const ICEBOX_STATUS = 'Icebox';

// Product line required before Review — mirrors DOD_REQUIRE_CHANNEL in
// config/dod.php (off until the channel backfill is reviewed; switch both).
const DOD_REQUIRE_CHANNEL = false;

// Left-to-right column order. A move to a higher index is "forward";
// blocked cards may not move forward.
//
// 'Icebox' is negative and is not a board column: it sits before the commitment
// point, holding work ruled out for the current horizon. Below Backlog means
// icing a card is always a backwards move (so no Definition-of-Done gate fires
// on the way in, from any column), while un-icing it is forward (so a blocked
// card must be unblocked first, exactly like every other forward move).
const KANBAN_ORDER = {
  'Icebox':      -1,
  'Backlog':     0,
  'Next':        1,
  'In Progress': 2,
  'Review':      3,
  'Done':        4,
};

function kanbanOrder(status) {
  return KANBAN_ORDER[status ?? 'Backlog'] ?? 0;
}

// The print-and-solve puzzle types — mirrors PUZZLE_TYPES in config/dod.php
// (the authoritative copy) and PUZZLE_PRODUCT_TYPES in js/main.js.
const PUZZLE_TYPES = ['Elimination Puzzle', 'Online Puzzle', 'Combo Puzzle'];

// Case-insensitive, because productType is free text set by name on import.
function isPuzzleType(type) {
  return PUZZLE_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// The elimination puzzles specifically - narrower than PUZZLE_TYPES, because
// the Elimination Type badge describes how THAT puzzle is solved and means
// nothing on an Online Puzzle. Mirrors isEliminationPuzzleType() in config/dod.php.
const ELIMINATION_PUZZLE_TYPES = ['Elimination Puzzle', 'Combo Puzzle'];

function isEliminationPuzzleType(type) {
  return ELIMINATION_PUZZLE_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// The types played on the Puzzle Desk — mirrors DESK_TYPES / isDeskType() in
// config/dod.php (the authoritative copy), DESK_PRODUCT_TYPES in js/main.js and
// js/project-form.js's Desk row.
const DESK_TYPES = ['Online Puzzle', 'Combo Puzzle'];

function isDeskType(type) {
  return DESK_TYPES.some(t => t.toLowerCase() === String(type ?? '').trim().toLowerCase());
}

// The Combo Puzzle: printable (Puzzle Vault, Details.accessCode) + the same
// case on the Desk (Details.deskCode). Mirrors isComboPuzzleType() /
// isDeskOnlyType() in config/dod.php.
const COMBO_PUZZLE_TYPES = ['Combo Puzzle'];

function isComboPuzzleType(type) {
  return COMBO_PUZZLE_TYPES.some(t => t.toLowerCase() === String(type ?? '').trim().toLowerCase());
}

// On the Desk and never in the Vault (the Online Puzzle).
function isDeskOnlyType(type) {
  return isDeskType(type) && !isComboPuzzleType(type);
}

// The type a record falls back on when none is set, and the renames that have
// happened to type names. 'Online Sequence' became 'Online Mystery' in sql/031;
// every Project Data.json in existence still says the old name, so it is mapped
// rather than treated as an unknown type. Mirrors config/dod.php.
const DEFAULT_PRODUCT_TYPE = 'Online Mystery';

const PRODUCT_TYPE_ALIASES = {
  'online sequence': 'Online Mystery',
  'escape room': 'Online Escape Room',   // a parent type since Dec 2026
  'book': 'Puzzle Book',                 // likewise
  'scavenger hunt': 'Printable Scavenger Hunt',   // likewise
};

function canonicalProductType(type) {
  const t = String(type ?? '').trim();
  if (t === '') return DEFAULT_PRODUCT_TYPE;
  return PRODUCT_TYPE_ALIASES[t.toLowerCase()] ?? t;
}

// The online mystery - the one type whose access code and link belong to a
// SEQUENCE rather than a puzzle, which is why it owes both before Review.
function isOnlineMysteryType(type) {
  return canonicalProductType(type).toLowerCase() === 'online mystery';
}

// The types linked to a mystery in Reveal (reveal.frenikadevon.com) by slug,
// whose Access Code is the Reveal host code. Mirrors REVEAL_TYPES /
// isRevealType() in config/dod.php.
const REVEAL_TYPES = ['Printable Mystery'];

function isRevealType(type) {
  const t = canonicalProductType(type).toLowerCase();
  return REVEAL_TYPES.some(r => r.toLowerCase() === t);
}

// The escape rooms — a completely different kind of project, with their own
// Review rules (escapeRoomReviewChecklist() below). Mirrors ESCAPE_ROOM_TYPES /
// isEscapeRoomType() in config/dod.php. Full criteria: docs/DOD-Escape-Room.md.
// The ONLINE rooms: 'Escape Room' is their parent type now, and a Printable
// Escape Room is graded as a standard product.
const ESCAPE_ROOM_TYPES = ['Online Escape Room', 'Escape Room'];

function isEscapeRoomType(type) {
  return ESCAPE_ROOM_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// The printables (stickers, trackers, journals) — no landing page, special
// page, access code, sequence link or difficulty. Mirrors PRINTABLES_TYPES /
// isPrintablesType() in config/dod.php. Not 'Printable Mystery', a mystery.
const PRINTABLES_TYPES = ['Printables', 'Stickers', 'Trackers', 'Journal'];

function isPrintablesType(type) {
  return PRINTABLES_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// The digital products — no landing page, Patreon drop, special page, access
// code, sequence link, difficulty or theme. Mirrors DIGITAL_TYPES /
// isDigitalType() in config/dod.php.
const DIGITAL_TYPES = ['Digital'];

function isDigitalType(type) {
  return DIGITAL_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// The puzzle books — cards on the Puzzle Book Shelf of frenikadevon.com/puzzles,
// with no Special Page, Access Code, Sequence Link or add-ons. Mirrors
// PUZZLE_BOOK_TYPES / isPuzzleBookType() in config/dod.php.
const PUZZLE_BOOK_TYPES = ['Puzzle Book', 'Book'];

function isPuzzleBookType(type) {
  return PUZZLE_BOOK_TYPES.some(t => t.toLowerCase() === String(type ?? '').trim().toLowerCase());
}

// The printable scavenger hunts: sold only on Etsy, with no landing page and no
// marketing posts, so neither the Landing page row nor the four marketing flags
// is asked. Mirrors ETSY_ONLY_TYPES / isEtsyOnlyType() in config/dod.php.
const ETSY_ONLY_TYPES = ['Printable Scavenger Hunt', 'Scavenger Hunt'];

function isEtsyOnlyType(type) {
  return ETSY_ONLY_TYPES.some(t => t.toLowerCase() === String(type ?? '').trim().toLowerCase());
}

// The products sold from their own website (Calculator, Licence): the escape
// room's rules minus Room #. Mirrors OWN_SITE_TYPES / isOwnSiteType() in
// config/dod.php.
const OWN_SITE_TYPES = ['Calculator', 'Licence'];

function isOwnSiteType(type) {
  return OWN_SITE_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// Definition-of-Done PROFILES — names for the rules each type has always been
// graded by. Mirrors DOD_PROFILES / dodProfileFor() in config/dod.php. The
// server emits window.DOD_TYPE_PROFILES (lowercased type name => profile) for
// the types whose ProductTypes.dodProfile is set; anything else is derived
// from the name, exactly as before.
const DOD_PROFILE_NAMES = ['standard', 'online_mystery', 'puzzle', 'elimination_puzzle',
                           'printable', 'digital', 'escape_room', 'own_site'];

function dodDeriveProfile(type) {
  const t = canonicalProductType(type);
  if (isEscapeRoomType(t))        return 'escape_room';
  if (isOwnSiteType(t))           return 'own_site';
  if (isEliminationPuzzleType(t)) return 'elimination_puzzle';
  if (isPuzzleType(t))            return 'puzzle';
  if (isOnlineMysteryType(t))     return 'online_mystery';
  if (isPrintablesType(t))        return 'printable';
  if (isDigitalType(t))           return 'digital';
  return 'standard';
}

function dodProfileFor(type) {
  const map = (typeof window !== 'undefined' && window.DOD_TYPE_PROFILES) || null;
  if (map) {
    const canon = canonicalProductType(type).toLowerCase();
    if (DOD_PROFILE_NAMES.includes(map[canon])) return map[canon];
    const raw = String(type ?? '').trim().toLowerCase();
    if (raw && DOD_PROFILE_NAMES.includes(map[raw])) return map[raw];
  }
  return dodDeriveProfile(type);
}

// Fetch the registry's map once per page. Until it arrives (or if it can't),
// every type is graded by its name — which is what the seeded map says for
// every existing type anyway — and a page that wants to repaint when it lands
// listens for the 'dodprofiles' event on window. The server always grades
// with the map, so a late answer can only change what the page SHOWS.
if (typeof window !== 'undefined' && typeof fetch === 'function' && !window.DOD_TYPE_PROFILES) {
  fetch('/api/registry.php?resource=dod-profiles', { credentials: 'same-origin' })
    .then(r => (r.ok ? r.json() : null))
    .then(data => {
      if (!data || !data.profiles) return;
      window.DOD_TYPE_PROFILES = data.profiles;
      window.dispatchEvent(new Event('dodprofiles'));
    })
    .catch(() => {});
}

// Escape rooms and the other own-site products: no Etsy date, listing or
// add-ons. Mirrors dodIsOwnSiteProfile() / isOffEtsyType() in config/dod.php.
function dodIsOwnSiteProfile(profile) {
  return profile === 'escape_room' || profile === 'own_site';
}

function isOffEtsyType(type) {
  return dodIsOwnSiteProfile(dodProfileFor(type));
}

// The free gift for joining the mailing list (Details.freeOn, sql/038) is
// outside the Definition of Done: it owes nothing before Review or Done, so both
// checklists come back empty. Mirrors isFreeGift() in config/dod.php.
const FREE_GIFT_PAGES = ['puzzles', 'mystery'];

function isFreeGift(v) {
  return FREE_GIFT_PAGES.includes(v?.freeOn);
}

// Today as YYYY-MM-DD in the server's timezone, so a date gate flips on the
// same calendar day here as it does in config/dod.php (dodToday()). Local to
// this file rather than borrowed from project-form.js's todayChicago(), because
// the board loads this file without that one.
function dodToday() {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'America/Chicago', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date());
}

// The YYYY-MM-DD part of a date value, or '' — mirrors dodDate() in config/dod.php.
function dodDate(v) {
  const s = String(v ?? '').trim().slice(0, 10);
  return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s : '';
}

// "", null, undefined all count as "not provided".
function dodHas(v) {
  return v !== null && v !== undefined && String(v).trim() !== '';
}

// Truthy boolean flag (accepts true / 1 / '1', and checkbox booleans).
function dodTruthy(v) {
  return v === true || v === 1 || v === '1';
}

// The eCommerce platforms (Details.salesPlatforms, sql/062) — mirrors
// SALES_PLATFORMS in config/dod.php, in the same order. Etsy owes its date and
// listing, Patreon its date, Patreon Live and listing, the other three their
// link — each only when ticked. A record with no choice (salesPlatforms null
// or absent) is graded by the old rules. The form draws its checkboxes and
// link fields from this list (applySalesPlatforms() in js/project-form.js).
const SALES_PLATFORMS = [
  { key: 'etsy',    label: 'Etsy',    link: 'listing',        linkLabel: 'Listing' },
  { key: 'patreon', label: 'Patreon', link: 'patreonListing', linkLabel: 'Patreon listing' },
  { key: 'amazon',  label: 'Amazon',  link: 'amazonLink',     linkLabel: 'Amazon link' },
  { key: 'shopify', label: 'Shopify', link: 'shopifyLink',    linkLabel: 'Shopify link' },
  { key: 'tpt',     label: 'TPT',     link: 'tptLink',        linkLabel: 'TPT link' },
];

// Known keys from a list or the stored comma-separated string, in list order.
function normalizeSalesPlatforms(raw) {
  const parts = Array.isArray(raw) ? raw : String(raw ?? '').split(',');
  const want = new Set(parts.map(p => {
    const k = String(p ?? '').trim().toLowerCase();
    return (k === 'teachers pay teachers' || k === 'teacherspayteachers') ? 'tpt' : k;
  }));
  return SALES_PLATFORMS.map(p => p.key).filter(k => want.has(k));
}

// The chosen platforms, or null when none were chosen (the old rules).
// Mirrors dodSalesPlatforms() in config/dod.php.
function dodSalesPlatforms(v) {
  if (!v || v.salesPlatforms === null || v.salesPlatforms === undefined) return null;
  return normalizeSalesPlatforms(v.salesPlatforms);
}

// Amazon / Shopify / TPT rows for the ticked ones. Mirrors dodOtherPlatformMissing().
function dodOtherPlatformRows(platforms, v) {
  if (platforms === null) return [];
  return SALES_PLATFORMS
    .filter(p => ['amazon', 'shopify', 'tpt'].includes(p.key) && platforms.includes(p.key))
    .map(p => ({ label: p.linkLabel, met: dodHas(v[p.link]) }));
}

// Review requirements as {label, met} rows. `v` is a flat object carrying both
// project and detail fields (releaseDate, price, landingPage, dropbox, listing,
// blurb, productType, accessCode, solutionCode, sequenceLink). Online Mystery
// cards additionally require access code + sequence link; puzzle cards require
// the solution code, which is what lets their Verify page reveal anything.
//
// Puzzles do NOT owe a landing page — their front door is the Verify page on
// puzzles.frenikadevon.com, reached by the puzzle code, so the row is dropped
// rather than shown permanently unmet. See dodReviewMissing() in config/dod.php.
function dodReviewChecklist(v) {
  const list = dodReviewChecklistRules(v);
  if (DOD_REQUIRE_CHANNEL && !isFreeGift(v) && Object.prototype.hasOwnProperty.call(v, 'channelID')) {
    list.push({ label: 'Product line', met: dodHas(v.channelID) });
  }
  return list;
}

// The Review rules proper (dodReviewChecklist() adds the product-line switch).
function dodReviewChecklistRules(v) {
  // A free gift owes nothing — see isFreeGift().
  if (isFreeGift(v)) return [];

  const profile = dodProfileFor(v.productType);

  // An escape room (and the other own-site products) shares almost none of
  // the rules below.
  if (dodIsOwnSiteProfile(profile)) return escapeRoomReviewChecklist(v, profile);
  const isPuzzle = profile === 'puzzle' || profile === 'elimination_puzzle';

  // The eCommerce platforms (sql/062): null = not chosen, the old rules.
  // Mirrors dodReviewMissingRules().
  const platforms = dodSalesPlatforms(v);
  const etsy      = platforms === null || platforms.includes('etsy');
  const patreon   = platforms !== null && platforms.includes('patreon');

  const list = [];
  if (etsy) list.push({ label: 'Etsy release date', met: dodHas(v.releaseDate) });
  // A ticked Patreon owes its date, except on a special project.
  if (patreon && !dodTruthy(v.isSpecial)) {
    list.push({ label: 'Patreon release date', met: dodHas(v.patreonReleaseDate) });
  }
  list.push({ label: 'Price', met: dodHas(v.price) });
  // Printables and digital products have no landing page either — see
  // isPrintablesType() and isDigitalType(). Nor has a printable scavenger hunt.
  if (!isPuzzle && profile !== 'printable' && profile !== 'digital' && !isEtsyOnlyType(v.productType)) {
    list.push({ label: 'Landing page', met: dodHas(v.landingPage) });
  }
  list.push({ label: 'Dropbox', met: dodHas(v.dropbox) });
  // A puzzle's Etsy listing is a DONE requirement, not a Review one — it moves
  // to dodDoneExtraChecklist(). Every other type still owes it before Review.
  if (etsy && !isPuzzle) {
    list.push({ label: 'Listing', met: dodHas(v.listing) });
  }
  // Amazon / Shopify / TPT links: here, or at Done for a puzzle.
  if (!isPuzzle) list.push(...dodOtherPlatformRows(platforms, v));
  list.push({ label: 'Blurb', met: dodHas(v.blurb) });
  // Patreon must be CONFIRMED live before anything reaches Review — the Etsy
  // listing is now built as a draft at T-20 and published only once somebody
  // has seen the Patreon AVAILABLE NOW post go up. This is the confirmation,
  // not the planned patreonReleaseDate. Mirrors dodReviewMissing().
  // No Patreon release date means no Patreon drop is planned, so there is
  // nothing to confirm and the row is dropped entirely. An elimination puzzle
  // owes that date below, so the gate always applies to it.
  // A digital product is never asked, even with a Patreon date on file: it has
  // no Patreon drop, and the form hides the box. Mirrors dodReviewMissing().
  // Once the platforms are chosen, the Patreon tick decides instead.
  const patreonGate = platforms === null ? profile !== 'digital' : patreon;
  if (patreonGate && dodHas(v.patreonReleaseDate)) {
    list.push({ label: 'Patreon live', met: dodTruthy(v.patreonLive) });
  }
  // What a special project owes in RETURN for the rows it waives: the one-off
  // page it is actually sold or given away from. Mirrors dodReviewMissing().
  // Printables and digital products have no Special Page, so they are not
  // held to it.
  // A puzzle book has no Special Page either.
  if (dodTruthy(v.isSpecial) && profile !== 'printable' && profile !== 'digital' && !isPuzzleBookType(v.productType)) {
    list.push({ label: 'Special page', met: dodHas(v.specialPage) });
  }
  if (profile === 'online_mystery') {
    list.push({ label: 'Access code',   met: dodHas(v.accessCode) });
    list.push({ label: 'Sequence link', met: dodHas(v.sequenceLink) });
  }
  if (isPuzzle) {
    list.push({ label: 'Solution code', met: dodHas(v.solutionCode) });
  }
  // An Online Puzzle owes its playable case on the Puzzle Desk and the case's
  // card art + tagline. Tri-states like `puzzleVault` below: the form fills
  // them from the Desk row it has loaded; undefined = not asked, never blocks.
  // Mirrors dodReviewMissing().
  if (isDeskType(v.productType)) {
    // A Combo Puzzle finds its case by its own Desk Code (sql/073). Only asked
    // where the value was read (the form sends it; the board's rows don't).
    if (isComboPuzzleType(v.productType) && v.deskCode !== undefined) {
      list.push({ label: 'Desk code', met: String(v.deskCode ?? '').trim() !== '' });
    }
    if (v.deskCase === true || v.deskCase === false) list.push({ label: 'Playable case', met: v.deskCase });
    if (v.deskCard === true || v.deskCard === false) list.push({ label: 'Card art & tagline', met: v.deskCard });
  }

  // What an ELIMINATION PUZZLE owes on top of all of the above. Narrower than
  // isPuzzleType() beside it: 'Online Puzzle' is only kept alive so already-
  // imported projects keep working, and holding those to a standard invented
  // after them would badge them forever. Mirrors dodReviewMissing().
  //
  // `puzzleVault` is a TRI-STATE, exactly as the server's $ctx is: true, false,
  // or undefined/null meaning "not asked" — which never blocks. The form fills
  // it from the Puzzle Vault panel it has already loaded; the board has no
  // vault state at all and simply leaves it out.
  if (profile === 'elimination_puzzle') {
    // isSpecial waives this row outright (sql/036) — a special project is an
    // exception that was never having the standard Patreon drop. Mirrors
    // dodReviewMissing(). The 'Patreon live' row above falls away with it,
    // since that one only appears when a Patreon date is set.
    // Once the platforms are chosen, the Patreon tick asks for it (above).
    if (platforms === null && !dodTruthy(v.isSpecial)) {
      list.push({ label: 'Patreon release date', met: dodHas(v.patreonReleaseDate) });
    }
    list.push({ label: 'Difficulty',           met: dodHas(v.difficulty) });
    if (v.puzzleVault === true || v.puzzleVault === false) {
      list.push({ label: 'Puzzle vault', met: v.puzzleVault });
    }
  }

  // Reveal is an optional add-on, never a DoD row. Mirrors config/dod.php.
  return list;
}

// What an ESCAPE ROOM owes before Review — instead of the list above, not on
// top of it. No Etsy release date, no listing, no Patreon Live: a room is never
// on Etsy or Patreon. Review means the beta testing window is OVER (its last day
// is strictly before today). Mirrors dodEscapeRoomReviewMissing() in
// config/dod.php — the same labels, in the same order.
// The own-site products (Calculator, Licence) follow these rules minus Room #,
// with the front door called the Product page.
function escapeRoomReviewChecklist(v, profile = dodProfileFor(v.productType)) {
  const betaStart = dodDate(v.betaStartDate);
  const betaEnd   = dodDate(v.betaEndDate);
  const isRoom    = profile === 'escape_room';
  return [
    ...(isRoom ? [{ label: 'Room #', met: dodHas(v.roomNumber) }] : []),
    { label: isRoom ? 'Room page' : 'Product page', met: dodHas(v.landingPage) },
    { label: 'Price',                 met: dodHas(v.price) },
    { label: 'Dropbox',               met: dodHas(v.dropbox) },
    { label: 'Blurb',                 met: dodHas(v.blurb) },
    { label: 'Beta testing window',   met: betaStart !== '' && betaEnd !== '' },
    { label: 'Beta testing finished', met: betaEnd !== '' && betaEnd < dodToday() },
    { label: 'Early release date',    met: dodHas(v.earlyReleaseDate) },
    { label: 'Early release price',   met: dodHas(v.earlyReleasePrice) },
    { label: 'Access live date',      met: dodHas(v.accessLiveDate) },
  ];
}

// What Done requires on top of everything in Review.
//
// A puzzle's Etsy LISTING lives here rather than in Review: a puzzle is
// finished and reviewable as a PDF before it is a product for sale, so
// demanding the listing at Review inverts the order the work happens in.
// An escape room is Done once its access-live date has ARRIVED (today counts —
// the live date is the first day it is open). Mirrors dodDoneMissing() in
// config/dod.php.
function dodDoneExtraChecklist(v) {
  if (isFreeGift(v)) return [];

  const profile = dodProfileFor(v.productType);
  const isPuzzle  = profile === 'puzzle' || profile === 'elimination_puzzle';
  // The eCommerce platforms (sql/062); never used by the own-site profiles.
  const platforms = dodIsOwnSiteProfile(profile) ? [] : dodSalesPlatforms(v);
  const etsy      = platforms === null || platforms.includes('etsy');
  const list = [];
  if (isPuzzle && etsy) {
    list.push({ label: 'Listing', met: dodHas(v.listing) });
  }
  if (isPuzzle) list.push(...dodOtherPlatformRows(platforms, v));
  // The Patreon post's link, at Done for every type. Mirrors dodDoneMissing().
  if (platforms !== null && platforms.includes('patreon')) {
    list.push({ label: 'Patreon listing', met: dodHas(v.patreonListing) });
  }
  if (dodIsOwnSiteProfile(profile)) {
    const live = dodDate(v.accessLiveDate);
    list.push({ label: 'Access live date reached', met: live !== '' && live <= dodToday() });
  }
  // A printable scavenger hunt has no marketing to confirm — see isEtsyOnlyType().
  if (isEtsyOnlyType(v.productType)) return list;
  list.push(
    { label: 'Pinterest',    met: dodTruthy(v.pinterest) },
    { label: 'Blog',         met: dodTruthy(v.blog) },
    { label: 'Social media', met: dodTruthy(v.socialMedia) },
    { label: 'Email',        met: dodTruthy(v.email) },
  );
  return list;
}

// Human-readable list of what's still missing to move this card to `target`.
// Empty array = all requirements met. Done is cumulative (Review + 4 flags).
function dodMissing(target, v) {
  const unmet = list => list.filter(x => !x.met).map(x => x.label);
  if (target === 'Review') {
    return unmet(dodReviewChecklist(v));
  }
  if (target === 'Done') {
    return unmet(dodReviewChecklist(v)).concat(unmet(dodDoneExtraChecklist(v)));
  }
  return [];
}

let isEditMode = false;
let projectId  = null;
let originalStatus = 'Backlog';   // the card's status when the form loaded (for the blocked-forward guard)

function formatDate(dateStr) {
  if (!dateStr) return '—';
  const date = new Date(dateStr);
  if (isNaN(date.getTime())) return dateStr;
  return new Intl.DateTimeFormat('en-US', {
    year: 'numeric', month: 'short', day: 'numeric',
    hour: '2-digit', minute: '2-digit', hour12: true,
    timeZone: 'America/Chicago',
  }).format(date);
}

// Format a bare YYYY-MM-DD date without timezone conversion (avoids off-by-one)
function formatDateOnly(dateStr) {
  if (!dateStr) return '—';
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr);
  if (!m) return dateStr;
  const date = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  return new Intl.DateTimeFormat('en-US', {
    year: 'numeric', month: 'short', day: 'numeric',
  }).format(date);
}

/**
 * Whole days from today (America/Chicago) to a YYYY-MM-DD date, or null when
 * the date is absent or unparseable.
 *
 * Counted in CALENDAR DAYS from midnight to midnight, not in elapsed hours: a
 * release is a day, not a moment, so "tomorrow" has to read as 1 whether it is
 * asked at 9am or 11pm. Both ends are built as local Date objects from the
 * date parts alone — the same off-by-one dodge formatDateOnly() makes.
 */
function daysUntil(dateStr) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr || '');
  if (!m) return null;
  const t = /^(\d{4})-(\d{2})-(\d{2})/.exec(todayChicago());
  if (!t) return null;

  const target = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  const today  = new Date(Number(t[1]), Number(t[2]) - 1, Number(t[3]));
  return Math.round((target - today) / 86400000);
}

/** "Today" / "Tomorrow" / "12 days" for a countdown that is still running. */
function countdownLabel(days) {
  if (days === 0) return 'Today';
  if (days === 1) return 'Tomorrow';
  return `${days} days`;
}

// Format a numeric price as "$12.00"; returns '—' when unset
function formatPrice(value) {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  if (isNaN(n)) return String(value);
  return '$' + n.toFixed(2);
}

// Keyed on the CURRENT type name. 'Online Sequence' was renamed 'Online
// Mystery' by sql/031; a saved value still holding the old name is resolved
// through canonicalProductType() (js/dod.js) before it reaches this map.
const PRODUCT_LABELS = {
  'Online Mystery':      { accessCode: 'Access Code', sequenceLink: 'Sequence Link' },
  'Printable Mystery':   { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Interactive Mystery': { accessCode: 'Access Code', sequenceLink: 'Sequence Link' },
  'Combo Mystery':       { accessCode: 'Access Code', sequenceLink: 'Sequence Link' },
  'Online Escape Room':  { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Printable Escape Room': { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Online Scavenger Hunt': { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Printable Scavenger Hunt': { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Puzzle Book':         { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Online Puzzle':      { accessCode: 'Puzzle Code', sequenceLink: 'Puzzle URL' },
  'Elimination Puzzle': { accessCode: 'Puzzle Code', sequenceLink: 'Puzzle URL' },
  'Combo Puzzle':       { accessCode: 'Puzzle Code', sequenceLink: 'Puzzle URL' },
  'Other':              { accessCode: 'Access Code', sequenceLink: 'Link' },
};

// The types offered by the toggle, loaded from Diagnostics > Types.
let productTypes = [];

// The types that can have a Host Pack — the printable mysteries, which are the
// only ones with any hosting to pack for. Deliberately local to the form rather
// than in js/dod.js beside PUZZLE_TYPES: a host pack gates nothing, is not part
// of the Definition of Done, and is not written type-conditionally on the
// server, so this list decides visibility and nothing else. Case-insensitive,
// because Details.productType is free text.
const HOST_PACK_TYPES = ['Printable Mystery'];

function isHostPackType(type) {
  return HOST_PACK_TYPES.some(t => t.toLowerCase() === String(type ?? '').toLowerCase());
}

// The types that can have an Add-On (sql/068): every child of the Mystery
// parent in Diagnostics > Types, so a mystery type added there later qualifies
// with no code change. The four named here are the fallback for a type list
// that failed to load. Visibility only, like HOST_PACK_TYPES.
const ADD_ON_PARENT = 'Mystery';
const ADD_ON_TYPES  = ['Printable Mystery', 'Online Mystery', 'Interactive Mystery', 'Combo Mystery'];

function isAddOnType(type) {
  const name = String(type ?? '').trim().toLowerCase();
  if (name === '') return false;
  const row = productTypes.find(t => String(t.typeName).toLowerCase() === name);
  if (row && row.parentID != null) {
    const parent = productTypes.find(t => t.typeID === row.parentID);
    if (parent) return String(parent.typeName).toLowerCase() === ADD_ON_PARENT.toLowerCase();
  }
  return ADD_ON_TYPES.some(t => t.toLowerCase() === name);
}

// Types that never have an add-on: no Expansion Pack and no Host Pack. Like
// the puzzle rule, a box already ticked keeps showing so it can be cleared.
// Matched by name, so renaming the type in Diagnostics means editing this list.
const NO_ADDON_TYPES = ['Puzzle Book', 'Book'];

function isNoAddonType(type) {
  return NO_ADDON_TYPES.some(t => t.toLowerCase() === String(type ?? '').trim().toLowerCase());
}

// ── Escape rooms ─────────────────────────────────────────────────────────────
// A completely different kind of project: no Etsy or Patreon release, no access
// code, no Etsy/Patreon listing, no sequence link, no special page. It has a
// Room # (the link to the Metrics app), a beta testing window, an early release
// and an access-live date instead (sql/035). isEscapeRoomType() lives in
// js/dod.js beside isPuzzleType(), because the Definition of Done uses it too.

// The escape room's own inputs, in the #escapeRoomFields block.
const ESCAPE_ROOM_INPUTS = ['roomNumber', 'betaStartDate', 'betaEndDate', 'earlyReleaseDate', 'earlyReleasePrice', 'accessLiveDate'];

// The groups an escape room does NOT have, each with the input that holds its
// value. They are hidden for a room — but only while empty, the same "never
// hide a value somebody entered" rule Solution Code and Expansion Pack follow:
// a hidden field still submits, so a stranded value could never be cleared.
// Access Code and Sequence Link are handled in setCodeFieldsHidden(), which
// the Puzzle Vault repaints on its own schedule.
const ESCAPE_ROOM_HIDDEN_GROUPS = {
  patreonReleaseDateGroup: 'patreonReleaseDate',
  patreonLiveGroup:        'patreonLive',
  patreonListingGroup:     'patreonListing',
  specialPageGroup:        'specialPage',
};

// What a room can NEVER have — hidden outright, even when something is saved,
// because the server clears it on the next save anyway (api/details.php and
// api/projects.php): a room is never on Etsy, so it has no Etsy release date
// and no Etsy listing, and it has no add-ons, so no Expansion Pack or Host
// Pack. The inputs keep their values while hidden, so switching the type back
// before saving loses nothing; isEscapeRoomForm() makes the save send them
// empty. See docs/DOD-Escape-Room.md.
const ESCAPE_ROOM_NEVER_GROUPS = ['releaseDateGroup', 'listingGroup'];

// THE SAME RULES COVER EVERY PRODUCT SOLD FROM ITS OWN SITE. Calculator and
// Licence (and any type given the escape_room or own_site Definition-of-Done
// profile on Registry > Product Types) have no Etsy release, listing or
// add-ons either, and use the same beta / early release / access-live dates.
// isOffEtsyType() and dodProfileFor() live in js/dod.js. Only Room # stays an
// escape-room field: it is the escape room's link to Metrics.

/** Is the form currently set to a type sold from its own site (escape room, Calculator, Licence ...)? */
function isEscapeRoomForm() {
  return isOffEtsyType(getProductType());
}

/** Is the form an escape room specifically (the one type with a Room #)? */
function isRoomProfileForm() {
  return dodProfileFor(getProductType()) === 'escape_room';
}

/** Is this field one the current type (an escape room or other own-site product) doesn't have, with nothing in it? */
function hiddenForEscapeRoom(inputId) {
  if (!isEscapeRoomForm()) return false;
  const el = document.getElementById(inputId);
  if (!el) return false;
  return el.type === 'checkbox' ? !el.checked : el.value.trim() === '';
}

/** Show the escape room's own fields, and hide the ones it doesn't have. */
function applyEscapeRoomFields(type) {
  const isRoom   = isOffEtsyType(type);
  const hasValue = ESCAPE_ROOM_INPUTS.some(id => document.getElementById(id).value.trim() !== '');
  // Any other type keeps the block on screen while it holds a value, for the
  // same reason the groups below stay visible on a room.
  document.getElementById('escapeRoomFields').style.display = (isRoom || hasValue) ? '' : 'none';
  // Room # belongs to escape rooms only (kept on screen while it holds a value).
  const roomGroup = document.getElementById('roomNumberGroup');
  if (roomGroup) {
    roomGroup.style.display = (dodProfileFor(type) === 'escape_room'
      || document.getElementById('roomNumber').value.trim() !== '') ? '' : 'none';
  }

  // The eCommerce Platforms section shows once the registry has answered.
  document.getElementById('salesPlatformsGroup').style.display = registryFormLoaded ? '' : 'none';
  const rowsMode = registryFormLoaded;
  const saved    = salesPlatformsSaved;

  // The printables and digital products lack some of these groups too.
  // PATREON: with the platforms section on screen, the Patreon date and
  // listing are edited in the Patreon row, so their own groups stay hidden;
  // Patreon Live shows while there is a Patreon row. Without the section
  // (the registry didn't answer), the old fields show, following a recorded
  // choice when there is one. A room keeps its old rule (shown only to clear
  // a stray value).
  Object.entries(ESCAPE_ROOM_HIDDEN_GROUPS).forEach(([groupId, inputId]) => {
    let hide;
    if (isRoom)                                         hide = hiddenForEscapeRoom(inputId);
    else if (STORE_PATREON_GROUPS.includes(groupId)) {
      if (rowsMode)            hide = groupId !== 'patreonLiveGroup' || !salesPlatformOn('patreon');
      else if (saved !== null) hide = !saved.includes('patreon');
      else                     hide = hiddenForDigital(inputId);
    }
    else                                                hide = hiddenForPrintables(inputId) || hiddenForDigital(inputId) || hiddenForBook(inputId);
    document.getElementById(groupId).style.display = hide ? 'none' : '';
  });
  // The Special Page belongs to special projects: hidden while Special Project
  // is unticked, unless a link is already saved (so it can still be cleared).
  if (!document.getElementById('isSpecial').checked
      && document.getElementById('specialPage').value.trim() === '') {
    document.getElementById('specialPageGroup').style.display = 'none';
  }
  // The Etsy date and listing: never on a room; edited in the Etsy row while
  // the platforms section is on screen; otherwise shown unless a recorded
  // choice leaves Etsy out.
  ESCAPE_ROOM_NEVER_GROUPS.forEach(groupId => {
    const hide = isRoom || rowsMode || (saved !== null && !saved.includes('etsy'));
    document.getElementById(groupId).style.display = hide ? 'none' : '';
  });
}

// ── Printables ───────────────────────────────────────────────────────────────
// Stickers, trackers and journals (isPrintablesType() in js/dod.js) have no
// difficulty, landing page, access code, link, special page, mystery or puzzle
// shelf, expansion pack or host pack. Each of those inputs is hidden for them —
// but only while empty, the same "never hide a value somebody entered" rule the
// escape room follows: a hidden field still submits, so a stranded value could
// never be cleared. (The puzzle shelf, mystery shelf and host pack are already
// gated to other types; they are listed so the rule is stated in one place.)
const PRINTABLES_HIDDEN_INPUTS = [
  'difficulty', 'landingPage', 'accessCode', 'sequenceLink', 'specialPage',
  'mysteryShelf', 'expansion', 'hostPack',
];

/** Is this field one a printable doesn't have, with nothing in it? */
function hiddenForPrintables(inputId) {
  return hiddenWhileEmpty(inputId, PRINTABLES_HIDDEN_INPUTS, isPrintablesType);
}

// ── Digital ──────────────────────────────────────────────────────────────────
// Digital products (isDigitalType() in js/dod.js) have no landing page, Patreon
// release date, Patreon Live or Patreon listing, difficulty, access code, theme,
// sequence link, special page, expansion pack or host pack. Hidden for them by
// the printables' rule: only while empty, so a value left over from another
// type can still be seen and cleared. (Host pack is already gated to printable
// mysteries; it is listed so the rule is stated in one place.)
const DIGITAL_HIDDEN_INPUTS = [
  'landingPage', 'patreonReleaseDate', 'patreonLive', 'patreonListing',
  'difficulty', 'accessCode', 'theme', 'sequenceLink', 'specialPage',
  'expansion', 'hostPack',
];

/** Is this field one a digital product doesn't have, with nothing in it? */
function hiddenForDigital(inputId) {
  return hiddenWhileEmpty(inputId, DIGITAL_HIDDEN_INPUTS, isDigitalType);
}

// ── Puzzle books ─────────────────────────────────────────────────────────────
// A Book (isPuzzleBookType() in js/dod.js) is a card on the Puzzle Book Shelf,
// so it has no Access Code, Sequence Link or Special Page (and no add-ons, see
// NO_ADDON_TYPES). Hidden by the printables' rule: only while empty.
const BOOK_HIDDEN_INPUTS = ['accessCode', 'sequenceLink', 'specialPage'];

/** Is this field one a puzzle book doesn't have, with nothing in it? */
function hiddenForBook(inputId) {
  return hiddenWhileEmpty(inputId, BOOK_HIDDEN_INPUTS, isPuzzleBookType);
}

/**
 * The test behind hiddenForPrintables() and hiddenForDigital(): is `inputId`
 * one of `inputs`, does `isType` accept the form's current type, and is the
 * field empty?
 */
function hiddenWhileEmpty(inputId, inputs, isType) {
  if (!inputs.includes(inputId)) return false;
  if (!isType(canonicalProductType(getProductType()))) return false;
  const el = document.getElementById(inputId);
  // Never pull a field out from under the cursor while it is being cleared.
  if (!el || el === document.activeElement) return false;
  return el.type === 'checkbox' ? !el.checked : el.value.trim() === '';
}

// ── eCommerce Platforms (the registry's ProductPlatforms rows) ───────────────
// Every store a project is sold on is one row in the eCommerce Platforms
// section (renderStoreRows() further down, with the rest of the registry
// panel): platform, role, date, listing link, status. Which rows exist is
// what the Definition of Done asks about (SALES_PLATFORMS in js/dod.js):
// an Etsy row owes the Etsy release date and listing, a Patreon row the
// Patreon date, Patreon Live and listing, an Amazon KDP / Shopify / TPT row
// its link.
//
// THE ETSY AND PATREON ROWS EDIT THE OLD FIELDS. Their date and link ARE
// Projects.releaseDate / Details.listing and Projects.patreonReleaseDate /
// Details.patreonListing, which the DoD, the board, Metrics, the pretty links
// and the reschedule all read. Those inputs stay in the DOM, their groups
// hidden, and the row's inputs write straight into them (syncBoundStore()),
// so every reader and the save keep working unchanged.
//
// The section needs the registry. When it didn't answer, the old fields show
// instead and nothing about the stores is sent, so nothing saved is cleared.
const STORE_SLUG_KEYS = { etsy: 'etsy', patreon: 'patreon', 'amazon-kdp': 'amazon', shopify: 'shopify', tpt: 'tpt' };
const BOUND_STORE_INPUTS = {
  etsy:    { date: 'releaseDate',        link: 'listing',        copy: 'copyEtsyPrettyBtn' },
  patreon: { date: 'patreonReleaseDate', link: 'patreonListing', copy: 'copyPatreonPrettyBtn' },
};
const STORE_PATREON_GROUPS = ['patreonReleaseDateGroup', 'patreonLiveGroup', 'patreonListingGroup'];
let salesPlatformsSaved = null;   // Details.salesPlatforms as loaded (array of keys) or null
let savedStoreLinks     = {};     // Details.amazonLink / shopifyLink / tptLink as loaded

/** The platform row's registry slug, from its select. */
function storeRowSlug(row) {
  const id = Number(row.querySelector('[data-k="platformID"]')?.value || 0);
  return (registryForm?.platforms || []).find(p => p.platformID === id)?.slug || '';
}

/** The SALES_PLATFORMS key of a row ('etsy', 'amazon' ...), or null for any other platform. */
function storeRowKey(row) {
  return STORE_SLUG_KEYS[storeRowSlug(row)] || null;
}

function storeRowEls() {
  return [...document.querySelectorAll('#otherPlatforms .reg-row')];
}

/** The first row for a store key, or null. */
function storeRowFor(key) {
  return storeRowEls().find(r => storeRowKey(r) === key) || null;
}

/**
 * The stores the Definition of Done asks about. With the section on screen,
 * the stores that have a row; without it, the recorded choice (null = never
 * recorded, graded by the old rules).
 */
function getSalesPlatforms() {
  if (!registryFormLoaded) return salesPlatformsSaved;
  return normalizeSalesPlatforms(storeRowEls().map(storeRowKey).filter(Boolean));
}

function salesPlatformOn(key) {
  const list = getSalesPlatforms();
  return list === null ? (key === 'etsy' || key === 'patreon') : list.includes(key);
}

/** A store's listing link for the DoD: the row's, or the stored mirror without the section. */
function storeLink(key) {
  if (!registryFormLoaded) return savedStoreLinks[key] || '';
  const row = storeRowFor(key);
  return row ? row.querySelector('[data-k="listingUrl"]').value.trim() : '';
}

/**
 * The stores for a project whose stores were never recorded: Etsy, plus
 * Patreon when it holds a Patreon date / listing / confirmation (or is an
 * elimination puzzle that isn't special, which always owed the Patreon date),
 * never Patreon for a digital product and nothing for a type sold from its own
 * site. That is what it was graded by, so pre-filling these rows changes
 * nothing until somebody edits them. Mirrors registryInferStorePlatforms() in
 * lib/registry.php. A NEW project starts with no rows.
 */
function defaultSalesPlatforms(type) {
  if (!isEditMode || isOffEtsyType(type)) return [];
  const profile = dodProfileFor(type);
  const val     = id => document.getElementById(id).value.trim() !== '';
  const keys    = ['etsy'];
  const patreon = profile !== 'digital' && (
       val('patreonReleaseDate') || val('patreonListing') || document.getElementById('patreonLive').checked
    || (profile === 'elimination_puzzle' && !document.getElementById('isSpecial').checked));
  if (patreon) keys.push('patreon');
  return keys;
}

// The mystery product types — the same list api/site-sync.php publishes as
// mysteries (SITE_SYNC_MYSTERY_TYPES). Drives the Mystery Shelf row and the
// free-gift options in applyProductType().
const SITE_MYSTERY_TYPES = ['Printable Mystery', 'Online Mystery', 'Interactive Mystery', 'Combo Mystery'];

// Slugs are 27 characters (the Etsy SKU, plus room for "-exp" / "-host"),
// except for the Shopify-only types: an Online Puzzle (its slug is the Puzzle
// Desk case's, which runs longer) and an Interactive Mystery. Mirrors
// projectSlugMax() / LONG_SLUG_TYPES in api/projects.php.
const PROJECT_SLUG_MAX = 27;
const PROJECT_SLUG_MAX_LONG = 100;
const LONG_SLUG_TYPES = ['Online Puzzle', 'Interactive Mystery'];
function applySlugLimit(type) {
  const input = document.getElementById('slug');
  const hint  = document.getElementById('slugHint');
  const long  = isDeskOnlyType(type) || LONG_SLUG_TYPES.some(t => t.toLowerCase() === String(type || '').toLowerCase());
  const desk  = isDeskType(type);
  // A saved slug over the limit keeps saving, so never cut what is there.
  input.maxLength = Math.max(long ? PROJECT_SLUG_MAX_LONG : PROJECT_SLUG_MAX, input.value.length);
  if (hint) {
    hint.innerHTML = long
      ? 'Lowercase, hyphenated, ' + PROJECT_SLUG_MAX_LONG + ' characters max. Must match ' + (desk ? 'the Puzzle Desk case&rsquo;s slug and ' : '') + 'the Dropbox folder name. Leave blank to auto-generate from the project name.'
      : 'Lowercase, hyphenated, ' + PROJECT_SLUG_MAX + ' characters max (it is the Etsy SKU, and pack SKUs add &ldquo;-exp&rdquo; / &ldquo;-host&rdquo;). Must match ' + (desk ? 'the Puzzle Desk case&rsquo;s slug and ' : '') + 'the Dropbox folder name. Leave blank to auto-generate from the project name.';
  }
}

function applyProductType(rawType) {
  const type   = canonicalProductType(rawType);
  const labels = PRODUCT_LABELS[type] || PRODUCT_LABELS[DEFAULT_PRODUCT_TYPE];
  document.getElementById('accessCodeLabel').textContent   = labels.accessCode;
  document.getElementById('sequenceLinkLabel').textContent = labels.sequenceLink;
  applySlugLimit(type);
  renderCheckIn();

  // Solution Code belongs to the puzzle types — it is what their Verify page
  // checks. A value already saved keeps the field visible whatever the type, so
  // switching the toggle can never hide (and then silently re-save) a code
  // somebody entered; same reasoning as renderProductTypes() keeping an
  // unrecognised type checked.
  const solutionCode = document.getElementById('solutionCode');
  const show = isPuzzleType(type) || solutionCode.value.trim() !== '';
  document.getElementById('solutionCodeGroup').style.display = show ? '' : 'none';
  // The Desk Code: a Combo Puzzle's, or any saved one (renderDeskRow() hides
  // it again once the Desk has found the case).
  renderDeskCodeField();

  // Elimination type is narrower than the Solution Code above it: it is the
  // badge describing how an ELIMINATION puzzle is solved: the printable
  // Elimination Puzzle and the Online Puzzle (an online elimination puzzle on
  // the Puzzle Desk) offer it. Same "never hide a value somebody entered"
  // exception — a saved badge keeps the field on screen whatever the type.
  const showElim = isEliminationPuzzleType(type) || isDeskType(type) || getEliminationType() !== '';
  document.getElementById('eliminationTypeGroup').style.display = showElim ? '' : 'none';

  // Puzzles don't get expansion packs, so the checkbox goes — unless it is
  // already ticked. A hidden checked box still submits as true and could never
  // be cleared, which is a worse outcome than one checkbox too many.
  //
  // Escape rooms never have one, ticked or not — the server clears it on save.
  const expansion = document.getElementById('expansion');
  // Printables and digital products don't get one either (unless it is
  // already ticked).
  const showExpansion = !isOffEtsyType(type)
                     && !hiddenForPrintables('expansion') && !hiddenForDigital('expansion')
                     && ((!isPuzzleType(type) && !isNoAddonType(type)) || expansion.checked);
  document.getElementById('expansionLabel').style.display = showExpansion ? '' : 'none';

  // Host Pack is the mirror image: offered to printable mysteries only, and
  // kept on screen for any other type that already has it ticked, for exactly
  // the reason above.
  // Escape rooms are the exception to the exception: they never have one.
  const hostPack = document.getElementById('hostPack');
  const showHostPack = !isOffEtsyType(type) && ((isHostPackType(type) && !isNoAddonType(type)) || hostPack.checked);
  document.getElementById('hostPackLabel').style.display = showHostPack ? '' : 'none';

  // Add-On: the Mystery types only, kept on screen once ticked, never for an
  // off-Etsy type (the server clears it).
  const addOn = document.getElementById('addOn');
  const showAddOn = !isOffEtsyType(type) && ((isAddOnType(type) && !isNoAddonType(type)) || addOn.checked);
  document.getElementById('addOnLabel').style.display = showAddOn ? '' : 'none';

  renderExpansionLink();
  renderHostPackLink();
  renderAddOnLink();

  // Difficulty is shown for every type except the printables and digital
  // products — a sticker sheet is not easy or hard. A saved rating keeps it on
  // screen.
  document.getElementById('difficultyGroup').style.display =
    (hiddenForPrintables('difficulty') || hiddenForDigital('difficulty')) ? 'none' : '';

  // A digital product has no theme. A saved one keeps the picker on screen,
  // which is why populateDetails() selects it before the type is applied.
  document.getElementById('themeGroup').style.display = hiddenForDigital('theme') ? 'none' : '';

  // Mystery Shelf row: the mystery types (the Puzzle Shelf row's counterpart).
  const isMystery = SITE_MYSTERY_TYPES.includes(type);
  // The product line offers it too (Simply Creative Games, SHELF_PRODUCT_LINES).
  document.getElementById('mysteryShelfGroup').style.display =
    (isMystery || productLineShelf() === 'mystery') ? '' : 'none';
  renderMysteryShelf();

  // Free gift: puzzles and mysteries only. "Free puzzle on /puzzles" is a
  // puzzle-only choice; "Free mini mystery on /mystery" is open to both, since
  // the free mini mystery has been an elimination puzzle. A value already
  // saved stays offered, so it can't be dropped silently.
  const freeOn = document.getElementById('freeOn');
  const isPuzzleKind = isPuzzleType(type);
  document.getElementById('freeOnGroup').style.display = (isPuzzleKind || isMystery || freeOn.value) ? '' : 'none';
  const puzzlesOpt = freeOn.querySelector('option[value="puzzles"]');
  puzzlesOpt.hidden = puzzlesOpt.disabled = !(isPuzzleKind || freeOn.value === 'puzzles');

  // Escape rooms swap the Etsy/Patreon fields for their own. The countdowns in
  // Project Information follow, since which dates count down depends on type.
  applyEscapeRoomFields(type);
  renderReleaseCountdowns();

  // The Puzzle Vault panel is gated on the same types, and the landing-page
  // actions on their inverse (puzzles have no landing page), so switching the
  // toggle has to repaint both.
  renderPuzzleVault();
  // A code already in the box becomes a question the moment the type says
  // "puzzle" — and stops being one the moment it doesn't.
  scheduleCodeCheck();
  renderLandingActions();
  // Retyped into a puzzle: ask the vault and shelf now (see loadPuzzleLookups()).
  loadPuzzleLookups();
  // A Printable Mystery shows its Reveal section (and asks Reveal once).
  renderReveal();
  // The type's default channel and platforms (Registry > Product Types).
  registryOnTypeChange();
}

/**
 * Show the Expansion Pack Link field only when there is an expansion to link to.
 *
 * The checkbox above it is the switch: tick it and the field appears, clear it
 * and the field goes. Puzzles never qualify — they don't get expansions, which
 * is why their checkbox is hidden too.
 *
 * The exception is a value already saved. Hiding a field that holds a URL would
 * strand it: invisible, unclearable, and still submitted on every save. Same
 * rule the Solution Code and Elimination Type fields follow, and the same
 * reason the expansion checkbox itself stays put once ticked.
 */
function renderExpansionLink() {
  const group = document.getElementById('expansionLinkGroup');
  const input = document.getElementById('expansionLink');
  if (!group || !input) return;

  const checked = document.getElementById('expansion').checked;
  const show    = !isEscapeRoomForm()
               && ((checked && !isPuzzleType(getProductType()) && !isNoAddonType(getProductType())) || input.value.trim() !== '');
  group.style.display = show ? '' : 'none';
  renderAddonSlug('expansion', checked);
}

/**
 * Show the Host Pack Link field only when there is a host pack to link to.
 *
 * Identical rules to renderExpansionLink() above, with the type test inverted:
 * only the printable mysteries can have one. A value already saved keeps the
 * field visible whatever the type, so a URL can never end up invisible,
 * unclearable and still submitted on every save.
 */
function renderHostPackLink() {
  const group = document.getElementById('hostPackLinkGroup');
  const input = document.getElementById('hostPackLink');
  if (!group || !input) return;

  const checked = document.getElementById('hostPack').checked;
  const show    = !isEscapeRoomForm()
               && ((checked && isHostPackType(getProductType())) || input.value.trim() !== '');
  group.style.display = show ? '' : 'none';
  renderAddonSlug('hostPack', checked);
}

/**
 * Show the Add-On Link field only when there is an add-on to link to: same
 * rules as renderHostPackLink(), for the Mystery types (sql/068).
 */
function renderAddOnLink() {
  const group = document.getElementById('addOnLinkGroup');
  const input = document.getElementById('addOnLink');
  if (!group || !input) return;

  const checked = document.getElementById('addOn').checked;
  const show    = !isEscapeRoomForm()
               && ((checked && isAddOnType(getProductType())) || input.value.trim() !== '');
  group.style.display = show ? '' : 'none';
  renderAddonSlug('addOn', checked);
}

/**
 * The Expansion Pack / Host Pack slug (sql/044), which Metrics matches against
 * that pack's Etsy SKU.
 *
 * Shown while the pack's box is ticked; an unticked pack has no product, so the
 * server drops its slug on save. An empty field is filled with the default
 * <project slug>-exp / -host and marked as automatic, so it keeps
 * following the project slug until someone types in it.
 */
const ADDON_SLUG_MAX = 32;
const ADDON_SLUG_SUFFIX = { expansion: 'exp', hostPack: 'host', addOn: 'addon' };

// <project slug>-<suffix>, within ADDON_SLUG_MAX (Etsy's 32-character SKU
// limit). Project slugs are held to 27 so '-exp' / '-host' always fit; one saved
// before that limit is cut back to its last whole word instead.
// Falls back to the project name while the slug is still blank, which is what
// the server will generate it from.
function addonSlugDefault(kind) {
  const suffix = ADDON_SLUG_SUFFIX[kind];
  const source = document.getElementById('slug').value.trim()
              || document.getElementById('projectName').value.trim();
  let base = source.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  if (!base) return '';
  const room = ADDON_SLUG_MAX - suffix.length - 1;
  if (base.length > room) {
    base = base.slice(0, room);
    const cut = base.lastIndexOf('-');
    if (cut > 0) base = base.slice(0, cut);
    base = base.replace(/-+$/, '');
  }
  return `${base}-${suffix}`;
}

function renderAddonSlug(kind, checked) {
  const group = document.getElementById(`${kind}SlugGroup`);
  const input = document.getElementById(`${kind}Slug`);
  if (!group || !input) return;

  const show = checked && !isEscapeRoomForm();
  group.style.display = show ? '' : 'none';
  if (show && (input.value.trim() === '' || input.dataset.auto === '1')) {
    input.value = addonSlugDefault(kind);
    input.dataset.auto = input.value ? '1' : '';
  }
}

// What a save sends: the slug while the pack is ticked, null otherwise.
function addonSlugValue(kind) {
  if (isEscapeRoomForm() || !document.getElementById(kind).checked) return null;
  return document.getElementById(`${kind}Slug`).value.trim().toLowerCase() || null;
}

// The project's type is the checked CHILD when the selected parent has any, and
// the PARENT ITSELF when it does not — 'Escape Room' and 'Other' have no
// children, which is exactly what makes them types in their own right (sql/031).
function getProductType() {
  const checked = document.querySelector('input[name="productType"]:checked');
  if (checked) return checked.value;

  const parent = document.getElementById('productTypeParent');
  if (parent && parent.value) return parent.value;

  return selectableProductTypes()[0]?.typeName ?? DEFAULT_PRODUCT_TYPE;
}

// Paint the Type toggle from the managed list. `selected` keeps an already-saved
// type checked even if it was since renamed or removed in Diagnostics — in that
// case it's appended so editing the project doesn't silently change its type.
async function loadProductTypes(selected = null) {
  try {
    const res = await fetch('/api/product-types.php');
    if (!res.ok) throw new Error('Failed to fetch');
    productTypes = await res.json();
  } catch (err) {
    console.error('Failed to load types', err);
    productTypes = [];
    showToast('Could not load Types - check Diagnostics before saving.', 'error');
  }
  renderProductTypes(selected);
}

// The types a project may actually BE: the leaves of the hierarchy (sql/031).
// A type with children is a heading — 'Mystery' is not a product, 'Printable
// Mystery' is. 'Escape Room' and 'Other' have no children, so they are leaves
// and selectable in their own right. `selectable` comes from the API; the
// childCount fallback covers a client talking to a server that predates it.
function selectableProductTypes() {
  return productTypes.filter(t => t.selectable ?? ((t.childCount ?? 0) === 0));
}

// The child types under one parent, in the list's own order.
function childTypesOf(parentID) {
  return productTypes.filter(t => t.parentID != null && t.parentID === parentID);
}

// The top-level types — what the dropdown offers. A parent with children is a
// GROUP (pick a child below it); one without children is a type you can pick
// outright. Both live in the same dropdown because from the user's side they
// are the same question: "what kind of thing is this?"
function parentTypesList() {
  return productTypes.filter(t => t.parentID == null);
}

// The row in `productTypes` for a saved type NAME, or null when Diagnostics no
// longer lists it. Compared through canonicalProductType() so a project still
// holding 'Online Sequence' finds the renamed 'Online Mystery' (sql/031).
function productTypeByName(name) {
  const want = canonicalProductType(name).toLowerCase();
  return productTypes.find(t => t.typeName.toLowerCase() === want) ?? null;
}

function renderProductTypes(selected = null) {
  const parentSel = document.getElementById('productTypeParent');

  const saved   = selected ? canonicalProductType(selected) : null;
  const parents = parentTypesList();

  // A saved type Diagnostics no longer lists — deleted, or renamed to something
  // this client hasn't reloaded — is offered as its own top-level entry so that
  // opening an old project cannot quietly change its type. Same rule the flat
  // toggle followed before the hierarchy existed.
  const savedRow = saved ? productTypeByName(saved) : null;
  const orphan   = saved && !savedRow ? { typeID: null, typeName: saved, parentID: null } : null;
  if (orphan) parents.push(orphan);

  if (parents.length === 0) {
    parents.push({ typeID: null, typeName: DEFAULT_PRODUCT_TYPE, parentID: null });
  }

  // Which parent is showing: the saved type's own parent when it is a child,
  // the saved type itself when it is top-level, else the first parent listed.
  let activeParent = parents[0];
  if (savedRow) {
    activeParent = savedRow.parentID != null
      ? (parents.find(pt => pt.typeID === savedRow.parentID) ?? parents[0])
      : (parents.find(pt => pt.typeID === savedRow.typeID) ?? parents[0]);
  } else if (orphan) {
    activeParent = orphan;
  }

  parentSel.innerHTML = parents.map(pt => `
    <option value="${escapeAttr(pt.typeName)}" data-type-id="${pt.typeID ?? ''}"${pt.typeName === activeParent.typeName ? ' selected' : ''}>${escapeHtml(pt.typeName)}</option>
  `).join('');

  renderProductTypeChildren(activeParent, saved);
}

// Paint the child row for one parent. ONLY that parent's children appear —
// switching to Puzzle must not leave the mystery options on screen, which is the
// whole point of the dropdown. A parent with no children hides the row entirely
// and says so, because an empty bordered strip reads as a control that failed to
// load rather than one with nothing to offer.
function renderProductTypeChildren(parent, saved = null) {
  const toggle = document.getElementById('productTypeToggle');
  const hint   = document.getElementById('productTypeHint');

  const kids = parent.typeID != null ? childTypesOf(parent.typeID) : [];

  if (kids.length === 0) {
    toggle.innerHTML = '';
    toggle.style.display = 'none';
    hint.textContent = `${parent.typeName} has no sub-types — the project is filed as "${parent.typeName}".`;
    hint.style.display = '';
    applyProductType(parent.typeName);
    return;
  }

  const checked = kids.some(k => k.typeName === saved) ? saved : kids[0].typeName;

  toggle.innerHTML = kids.map(k => `
    <label class="segmented-option">
      <input type="radio" name="productType" value="${escapeAttr(k.typeName)}"${k.typeName === checked ? ' checked' : ''}>
      <span>${escapeHtml(k.typeName)}</span>
    </label>
  `).join('');
  toggle.style.display = '';
  hint.style.display = 'none';

  toggle.querySelectorAll('input[name="productType"]').forEach(radio => {
    radio.addEventListener('change', onProductTypeChange);
  });

  applyProductType(checked);
}

// Changing the parent repaints the child row and picks that parent's first
// child (or the parent itself). It goes through onProductTypeChange() so the
// to-do templates repaint too — a different type is a different checklist.
function onProductTypeParentChange() {
  const parentSel = document.getElementById('productTypeParent');
  const parent = parentTypesList().find(pt => pt.typeName === parentSel.value)
              ?? { typeID: null, typeName: parentSel.value, parentID: null };

  renderProductTypeChildren(parent, null);
  onProductTypeChange();
}


// A different type means a different set of to-do templates, so repaint them.
function onProductTypeChange() {
  const type = getProductType();
  applyProductType(type);
  if (isEditMode && projectId) loadProjectTodos(projectId);
}

// Gather the current form values the Definition of Done cares about, flattened
// into the shape dodMissing()/dodReviewChecklist() (js/dod.js) expect.
function collectDodValues() {
  return {
    // Only once the Product Line select has loaded, so the Review switch
    // (DOD_REQUIRE_CHANNEL) never blocks a form that couldn't show the field.
    ...(registryFormLoaded ? { channelID: document.getElementById('channelID').value } : {}),
    releaseDate:  document.getElementById('releaseDate').value,
    price:        document.getElementById('price').value,
    landingPage:  document.getElementById('landingPage').value,
    dropbox:      document.getElementById('dropbox').value,
    listing:      document.getElementById('listing').value,
    blurb:        document.getElementById('blurb').value,
    accessCode:   document.getElementById('accessCode').value,
    solutionCode: document.getElementById('solutionCode').value,
    deskCode:     document.getElementById('deskCode').value,
    sequenceLink: document.getElementById('sequenceLink').value,
    productType:  getProductType(),
    // An elimination puzzle owes both release dates, a difficulty, and a fully
    // seeded vault puzzle before Review — see dodReviewChecklist() in js/dod.js.
    patreonReleaseDate: document.getElementById('patreonReleaseDate').value,
    difficulty:         document.getElementById('difficulty').value,
    puzzleVault:        puzzleVaultCompleteState(),
    // An Online Puzzle's playable case and card on the Puzzle Desk — true /
    // false once the Desk row has answered, undefined (not asked) before.
    deskCase:           deskState && deskState.available ? !!deskState.valid : undefined,
    deskCard:           deskState && deskState.available ? !!(deskState.found && deskState.card) : undefined,
    // A Printable Mystery's Reveal mystery: its status, 'missing', or undefined
    // until Reveal answers (see revealDodValue()).
    reveal:             revealDodValue(),
    patreonLive:  document.getElementById('patreonLive').checked,
    // The stores in the eCommerce Platforms section and the links each one
    // owes (null = never recorded and no section: the old rules).
    salesPlatforms: getSalesPlatforms(),
    patreonListing: document.getElementById('patreonListing').value,
    amazonLink:     storeLink('amazon'),
    shopifyLink:    storeLink('shopify'),
    tptLink:        storeLink('tpt'),
    // A special project is an exception: it waives the Patreon release date
    // row for an elimination puzzle. See dodReviewChecklist() in js/dod.js.
    isSpecial:    document.getElementById('isSpecial').checked,
    // ...and owes its own one-off page in return — see dodReviewChecklist().
    specialPage:  document.getElementById('specialPage').value,
    // The free gift for joining the list owes nothing at all — see isFreeGift()
    // in js/dod.js. Read off the select, so choosing it clears the list live.
    freeOn:       document.getElementById('freeOn').value,
    // An escape room's own Review/Done inputs — see escapeRoomReviewChecklist()
    // in js/dod.js. Its "Room page" is landingPage above, relabelled.
    roomNumber:        document.getElementById('roomNumber').value,
    betaStartDate:     document.getElementById('betaStartDate').value,
    betaEndDate:       document.getElementById('betaEndDate').value,
    earlyReleaseDate:  document.getElementById('earlyReleaseDate').value,
    earlyReleasePrice: document.getElementById('earlyReleasePrice').value,
    accessLiveDate:    document.getElementById('accessLiveDate').value,
    pinterest:    document.getElementById('pinterest').checked,
    blog:         document.getElementById('blog').checked,
    socialMedia:  document.getElementById('socialMedia').checked,
    email:        document.getElementById('email').checked,
  };
}

// Repaint the live Definition of Done checklist and highlight the group that
// matches the currently-selected status.
function renderDodChecklist() {
  const v = collectDodValues();

  const paint = (el, items) => {
    el.innerHTML = '';
    items.forEach(it => {
      const li = document.createElement('li');
      li.className = 'dod-item ' + (it.met ? 'dod-met' : 'dod-unmet');
      const mark = document.createElement('span');
      mark.className = 'dod-mark';
      mark.textContent = it.met ? '✓' : '✗';
      const label = document.createElement('span');
      label.className = 'dod-label';
      label.textContent = it.label;
      li.appendChild(mark);
      li.appendChild(label);
      el.appendChild(li);
    });
  };

  paint(document.getElementById('dodReviewList'), dodReviewChecklist(v));
  paint(document.getElementById('dodDoneList'),   dodDoneExtraChecklist(v));

  // A free gift has no checklist, so say so rather than show two empty groups.
  const free = isFreeGift(v);
  document.getElementById('dodFreeNote').style.display    = free ? '' : 'none';
  document.getElementById('dodReviewGroup').style.display = free ? 'none' : '';
  document.getElementById('dodDoneGroup').style.display   = free ? 'none' : '';

  const status = document.getElementById('status').value;
  document.getElementById('dodReviewGroup').classList.toggle('dod-group-active', status === 'Review');
  document.getElementById('dodDoneGroup').classList.toggle('dod-group-active', status === 'Done');
}

async function loadThemes(selectValue = '') {
  try {
    const res    = await fetch('/api/themes.php');
    const themes = res.ok ? await res.json() : [];
    const sel    = document.getElementById('theme');
    sel.innerHTML = '<option value="">— None —</option>';
    themes.forEach(name => {
      const el       = document.createElement('option');
      el.value       = name;
      el.textContent = name;
      if (name === selectValue) el.selected = true;
      sel.appendChild(el);
    });
  } catch (err) {
    console.error('Failed to load themes', err);
  }
}

async function init() {
  const params = new URLSearchParams(window.location.search);
  const id     = params.get('id');

  // Painted for BOTH paths, before anything is loaded. A project is allowed to
  // have no Details row at all (api/projects.php treats that as valid), and in
  // that case populateDetails() below never runs — an unrendered <select> would
  // sit there as an empty box with nothing to pick. populateDetails() repaints
  // it with the saved level when there IS a row.
  renderDifficulties('');
  renderSeasons('');

  // The two pick-lists and the project are four independent reads, so they go
  // out together. They used to run one after another (themes, then types, then
  // the project): three round trips before the form showed anything. The lists
  // still land FIRST, because loadProject() waits for them before it fills the
  // form: populateDetails() selects the saved theme and type from their options.
  const listsReady = Promise.all([loadThemes(), loadProductTypes()]);
  // The registry panel (channel, platforms, season ranges): its own request,
  // which fills its own section and never holds the rest of the form.
  const registryLoad = loadRegistryForm(id);

  if (id) {
    projectId  = id;
    isEditMode = true;
    document.getElementById('pageTitle').textContent = 'Edit Project';
    document.getElementById('submitBtn').textContent = 'Save Changes';
    document.getElementById('projectInfoSection').style.display = 'block';
    await loadProject(id, listsReady);
    // The Definition of Done reads nothing but the fields loadProject() just
    // filled (collectDodValues()), so it is painted now rather than after every
    // panel below. The vault row joins it when the vault answers.
    renderDodChecklist();

    // Everything else only fills its own panel, so ask side by side: one that
    // waits on another app or database now delays itself and nothing else. Each
    // loader catches its own failure; allSettled is the backstop.
    //
    // NOT here, on purpose (2026-10-16): the two hello panels and the puzzle
    // shelf ask frenikadevon, so they wait until scrolled to (whenNearScreen());
    // the Marketing Prompts ask the Content app, so they wait for their button.
    puzzleLookupsArmed = true;
    whenNearScreen(document.getElementById('productImageGroup'), () => {
      loadHelloFeatured(id);
      loadQuickCard(id);
      loadProjectVideo(id);
    });
    document.getElementById('marketingPromptsActions').style.display = '';
    document.getElementById('launchPostsBtn').addEventListener('click', sendLaunchPosts);
    await Promise.allSettled([
      loadImportantDates(id),
      loadPatreonPosts(id),
      loadProjectEmails(id),
      loadBlogPosts(id),
      loadLaunchPosts(id),
      loadProjectPins(id),
      loadReleaseHistory(id),
      loadPriceHistory(id),
      loadProjectRevenue(id),
      loadProjectTodos(id),
      loadActionItems(id),
      loadUtmLinks(id),
      loadProjectImage(id),
      ...loadPuzzleLookups(),
      ...loadRevealLookup(),
    ]);
  } else {
    await listsReady;
    // Nothing saved to read a selection from; paint the toggle so the group is
    // ready the moment the type is switched to a puzzle.
    renderEliminationTypes('');
    document.getElementById('pageTitle').textContent = 'Create New Project';
    document.getElementById('submitBtn').textContent = 'Create Project';
  }

  await registryLoad;
  ensureStoreRows();   // needs both the project and the registry
  renderLandingActions();
  renderPuzzleVault();
  renderPuzzleShelf();
  renderReveal();
  renderProjectImage();
  renderHelloFeatured();
  renderQuickCard();
  renderMysteryShelf();   // reads the store rows
  renderDodChecklist();
}

// ── Puzzle lookups: puzzles only ─────────────────────────────────────────────
// The vault and shelf panels only mean anything for a puzzle (showPuzzleVault(),
// renderLandingActions()), yet every project used to ask both on load — the
// shelf by an HTTP call to frenikadevon.com on this same shared host, which the
// DoD waited up to 10s for. Now a puzzle asks both. Any other project asks the
// vault only when it has a puzzle code: only the vault can say whether that code
// is a real puzzle the project still owns, the one case showPuzzleVault() keeps
// the panel for. A room has no code, so it asks neither.
//
// Retyping a project into a puzzle asks then (applyProductType() calls this),
// once per panel, or both panels would say "Checking…" for good. Calls made
// before init() has loaded the project are ignored: nothing to decide from yet.
let puzzleLookupsArmed = false;
let vaultRequested     = false;
let shelfRequested     = false;

/** Start whichever puzzle lookups this project needs; returns their promises. */
function loadPuzzleLookups() {
  if (!puzzleLookupsArmed || !isEditMode || !projectId) return [];

  const isPuzzle = isPuzzleType(getProductType());
  // A Printable Mystery's code is its Reveal code, never a vault puzzle's.
  const hasCode  = document.getElementById('accessCode').value.trim() !== '' && !isRevealType(getProductType());
  const pending  = [];

  // An Online Puzzle lives on the Puzzle Desk, never in the vault: no lookup.
  if (!vaultRequested && !isDeskOnlyType(getProductType()) && (isPuzzle || hasCode)) {
    vaultRequested = true;
    pending.push(loadPuzzleVault(projectId));
  }
  if (!deskRequested && isDeskType(getProductType())) {
    deskRequested = true;
    // The Desk panel sits under the codes, like the vault's. It asks the
    // Puzzles database; the DoD checklist reads its answer (deskCase /
    // deskCard), so loadDeskRow() repaints both.
    pending.push(loadDeskRow(projectId));
  }
  // An Online Puzzle's shelf row is the Puzzle Desk section of /puzzles.
  if (!shelfRequested
      && (isPuzzle || isPuzzleBookType(getProductType()) || productLineShelf() === 'puzzle')) {
    shelfRequested = true;
    // Asked only once the shelf row is near the screen: it is an HTTP call to
    // frenikadevon, and the row says "Checking the shelf…" until then. The
    // landing actions read its answer (shelfListed), so repaint them when it
    // lands; the Create UTM Links button they decide sits in the same section.
    whenNearScreen(document.getElementById('puzzleShelf'),
      () => loadPuzzleShelf(projectId).then(renderLandingActions));
  }
  return pending;
}

// ── Load when scrolled to ────────────────────────────────────────────────────
// A panel that only shows another site's answer is asked when it comes near the
// screen, not when the page opens. The form is several screens tall and these
// panels sit far down it, so most opens never ask at all — and each ask is an
// HTTP call to an app on the same shared host, holding a PHP process on both
// sides while it waits. Fires once. Watching a hidden element is fine: it fires
// when the element is shown AND scrolled near. Without IntersectionObserver it
// just runs now, which is what every open did before.
/**
 * A panel's JSON, or an Error that says what happened. The host answers a
 * request it gave up on (502/503/504) with an HTML page, and parsing that put
 * "Unexpected token '<'" in the panel, which reads as a broken panel rather
 * than a busy server.
 */
async function panelJson(res) {
  const data = await res.json().catch(() => null);
  if (data === null) {
    throw new Error(res.status >= 500
      ? `the server was busy (HTTP ${res.status}); reload the page to try again`
      : `the server sent an unreadable answer (HTTP ${res.status})`);
  }
  if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
  return data;
}

function whenNearScreen(el, fn) {
  if (!el || typeof IntersectionObserver !== 'function') { fn(); return; }
  const observer = new IntersectionObserver(entries => {
    if (!entries.some(e => e.isIntersecting)) return;
    observer.disconnect();
    fn();
  }, { rootMargin: '600px 0px' });
  observer.observe(el);
}

/** `listsReady` settles once the theme and type options are drawn (see init()). */
async function loadProject(id, listsReady = Promise.resolve()) {
  try {
    const [projectRes, detailRes] = await Promise.all([
      fetch(`/api/projects.php?id=${id}`),
      fetch(`/api/details.php?id=${id}`),
      listsReady,   // both loaders catch their own failures, so this never rejects
    ]);

    if (projectRes.status === 404) {
      showToast('Project not found. Redirecting...', 'error');
      setTimeout(() => window.location.href = '/', 2000);
      return;
    }
    if (!projectRes.ok) throw new Error('Failed to load project');

    const project = await projectRes.json();
    populateForm(project);

    let detail = null;
    if (detailRes.ok) {
      detail = await detailRes.json();
      if (detail) populateDetails(detail);
    }

    // Pretty links resolve against the SAVED slug + listing, so seed the
    // buttons from what actually came back rather than from the inputs.
    setSavedListingState(project.slug, detail);
    savedRevealCode = revealNormalizeCode(detail?.accessCode);
    renderOpenLinks();   // the fields now hold values; light up whichever are links
  } catch (err) {
    console.error(err);
    showToast('Failed to load project. Please try again.', 'error');
  }
}

function populateForm(project) {
  document.getElementById('projectName').value = project.projectName;
  savedProjectName = project.projectName ?? '';
  savedReleaseDate = (project.releaseDate ?? '').slice(0, 10);
  renderLinkedImportButtons();
  document.getElementById('slug').value        = project.slug ?? '';
  document.getElementById('landingPage').value = project.landingPage ?? '';
  savedLandingPage = project.landingPage ?? '';
  renderOpenLinks();
  document.getElementById('status').value      = project.status ?? 'Backlog';
  document.getElementById('lane').value        = project.lane ?? '';
  originalStatus = project.status ?? 'Backlog';
  document.getElementById('releaseDate').value = project.releaseDate ?? '';
  document.getElementById('patreonReleaseDate').value = project.patreonReleaseDate ?? '';
  document.getElementById('price').value       = (project.price ?? '') === '' ? '' : Number(project.price);
  document.getElementById('blocked').checked   = !!project.blocked;
  document.getElementById('blockedReason').value = project.blockedReason ?? '';
  document.getElementById('blockedReasonWrap').style.display = project.blocked ? 'block' : 'none';
  document.getElementById('infoCreated').textContent = formatDate(project.dateCreated);
  document.getElementById('infoUpdated').textContent = formatDate(project.lastUpdated);
  document.getElementById('pageTitle').textContent   = `Edit: ${project.projectName}`;
  renderReleaseCountdowns();
}

/**
 * Paint the two release countdowns in the Project Information card.
 *
 * A row is HIDDEN when its date has passed or was never set: the card is
 * release *information*, and a product already out has no time left to run —
 * "-14 days" is not information, it is arithmetic. The two are independent
 * because Patreon usually leads Etsy, so one can be counting down while the
 * other has already gone.
 *
 * Reads the inputs rather than the loaded project, so editing a date updates
 * the countdown as you type instead of after a save.
 */
//
// An escape room counts down to its early release and access-live dates
// instead. All four rows simply follow their own inputs: a room has no Etsy or
// Patreon date, and no other type has the room's two, so each project shows
// only the pair that applies to it.
function renderReleaseCountdowns() {
  renderCompleteBy();
  [
    ['releaseDate',        'infoEtsyCountdownItem',    'infoEtsyCountdown'],
    ['patreonReleaseDate', 'infoPatreonCountdownItem', 'infoPatreonCountdown'],
    ['earlyReleaseDate',   'infoEarlyCountdownItem',   'infoEarlyCountdown'],
    ['accessLiveDate',     'infoLiveCountdownItem',    'infoLiveCountdown'],
  ].forEach(([inputId, itemId, valueId]) => {
    const item = document.getElementById(itemId);
    // A room has no Etsy date, even if a stale one is still in the (hidden)
    // input until the next save clears it.
    if (inputId === 'releaseDate' && isEscapeRoomForm()) {
      item.style.display = 'none';
      return;
    }
    // A store that isn't ticked (sql/062) has no release to count down to.
    if ((inputId === 'releaseDate' && !salesPlatformOn('etsy'))
        || (inputId === 'patreonReleaseDate' && !salesPlatformOn('patreon'))) {
      item.style.display = 'none';
      return;
    }
    const days = daysUntil(document.getElementById(inputId).value);

    if (days === null || days < 0) {
      item.style.display = 'none';
      return;
    }
    item.style.display = '';
    document.getElementById(valueId).textContent = countdownLabel(days);
  });
}

// ── Complete By (elimination puzzles and mysteries) ─────────────────────────
// The day the product has to be finished and run through its skill, so the
// launch plan it generates starts on time. The skills plan launches 28 days
// out; the Patreon drop is normally T-7, hence 21 days before it. Whichever
// release date asks for the EARLIEST finish wins. Shopify counts beside Etsy
// because an Interactive Mystery is sold only there. Computed from the inputs
// as they are typed, never stored.
const COMPLETE_DAYS_BEFORE_STORE   = 28;
const COMPLETE_DAYS_BEFORE_PATREON = 21;

/** YYYY-MM-DD minus n calendar days, or '' for a missing/bad date. */
function minusDays(dateStr, n) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr || '');
  if (!m) return '';
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]) - n);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** The skill that builds each mystery type's launch plan ('' = not named). */
const MYSTERY_SKILLS = { 'Printable Mystery': '/mysterygame', 'Online Mystery': '/onlinemystery', 'Interactive Mystery': '/immersive' };

function renderCompleteBy() {
  const group = document.getElementById('completeByGroup');
  if (!group) return;
  const type      = canonicalProductType(getProductType());
  const isMystery = SITE_MYSTERY_TYPES.includes(type);
  if (!isMystery && !isEliminationPuzzleType(type)) { group.style.display = 'none'; return; }
  const noun = isMystery ? 'mystery' : 'puzzle';
  document.getElementById('completeByLabel').textContent = isMystery ? 'Mystery Complete By' : 'Puzzle Complete By';

  // Only the stores that have a row count (sql/062).
  const dates = [
    ['Etsy',    'etsy',    document.getElementById('releaseDate').value, COMPLETE_DAYS_BEFORE_STORE],
    ['Shopify', 'shopify', storeRowFor('shopify')?.querySelector('[data-k="plannedDate"]').value, COMPLETE_DAYS_BEFORE_STORE],
    ['Patreon', 'patreon', document.getElementById('patreonReleaseDate').value, COMPLETE_DAYS_BEFORE_PATREON],
  ].filter(([, key]) => salesPlatformOn(key))
    .map(([store, , release, n]) => ({ date: minusDays(release, n), from: `${n} days before the ${store} release` }))
    .filter(d => d.date)
    .sort((a, b) => a.date.localeCompare(b.date));   // stable, so a tie names the store before Patreon

  const value = document.getElementById('completeBy');
  const hint  = document.getElementById('completeByHint');
  group.style.display = '';
  value.classList.remove('is-overdue', 'is-soon');

  if (!dates.length) {
    value.textContent = 'Set a release date';
    hint.textContent  = `${COMPLETE_DAYS_BEFORE_STORE} days before the store release (${COMPLETE_DAYS_BEFORE_PATREON} before Patreon), whichever is earlier.`;
    return;
  }
  const { date, from } = dates[0];
  const days  = daysUntil(date);
  // Only a product that hasn't been imported yet can be late: once the card is
  // In Progress or further, the skill has run and this date is history.
  const status = document.getElementById('status').value;
  const notStarted = ['Icebox', 'Backlog', 'Next', ''].includes(status);

  let when = '';
  if (days !== null && notStarted) {
    if (days < 0)       { when = ` (${Math.abs(days)} day${days === -1 ? '' : 's'} late)`; value.classList.add('is-overdue'); }
    else if (days === 0) { when = ' (today)'; value.classList.add('is-soon'); }
    else               { when = days === 1 ? ' (tomorrow)' : ` (in ${days} days)`; if (days <= 7) value.classList.add('is-soon'); }
  }
  value.textContent = formatDateOnly(date) + when;
  hint.textContent  = `Finish the ${noun} and run ${isMystery ? (MYSTERY_SKILLS[type] || 'its skill') : '/puzzle'} by then: ${from}. Moves when the release dates change.`;
}

/**
 * The Special Message box and its date (sql/069) belong to special projects.
 * Shown while Special Project is ticked, or whenever either is already filled,
 * so a saved message can't sit hidden and still go to Metrics.
 */
function renderSpecialMessage() {
  const special = document.getElementById('isSpecial').checked;
  const filled  = document.getElementById('specialMessage').value.trim() !== ''
               || document.getElementById('specialMessageDate').value !== '';
  document.getElementById('specialMessageGroup').hidden = !(special || filled);
}

// ── Send Check-In Message (sql/076) ──────────────────────────────────────────
//
// Until someone chooses, the box follows the type: off for the Mystery types,
// on at 7 days for the rest (checkInEnabled() in config/check-in.php). Only a
// change made here is sent (checkInTouched), so an ordinary save never turns
// that default into a choice.
let savedCheckIn   = null;    // true / false, or null = never chosen
let checkInTouched = false;

function renderCheckIn() {
  const box    = document.getElementById('sendCheckIn');
  const select = document.getElementById('checkInDays');
  if (!checkInTouched && savedCheckIn === null) {
    box.checked  = !SITE_MYSTERY_TYPES.includes(canonicalProductType(getProductType()));
    select.value = box.checked ? String(window.CHECK_IN_DEFAULT_DAYS) : '';
  }
  document.getElementById('checkInDaysGroup').hidden = !box.checked;
  document.getElementById('checkInHint').textContent = box.checked
    ? 'Metrics lists the check-in this many days after the order was paid. Orders still waiting move to the new date.'
    : 'Metrics never lists a check-in for this product. The thank-you still shows.';
}

function populateCheckIn(detail) {
  savedCheckIn   = detail.sendCheckIn == null ? null : Number(detail.sendCheckIn) === 1;
  checkInTouched = false;
  const select = document.getElementById('checkInDays');
  const days   = detail.checkInDays == null ? '' : String(detail.checkInDays);
  // A number no longer in the list stays selectable, so it isn't lost.
  if (days && ![...select.options].some(o => o.value === days)) select.add(new Option(`${days} days`, days));
  select.value = days;
  document.getElementById('sendCheckIn').checked = savedCheckIn === true;
}

function wireCheckIn() {
  const select = document.getElementById('checkInDays');
  select.add(new Option('Choose the days…', ''));
  (window.CHECK_IN_DAYS || []).forEach(d => select.add(new Option(`${d} days`, String(d))));
  ['sendCheckIn', 'checkInDays'].forEach(id => document.getElementById(id).addEventListener('change', () => {
    checkInTouched = true;
    renderCheckIn();
  }));
  renderCheckIn();
}

function populateDetails(detail) {
  document.getElementById('tagline').value     = detail.tagline    ?? '';
  document.getElementById('blurb').value       = detail.blurb      ?? '';
  document.getElementById('shortBlurb').value  = detail.shortBlurb ?? '';
  updateShortBlurbCount();
  document.getElementById('accessCode').value  = detail.accessCode ?? '';
  // Set before renderProductTypes() below, so applyProductType() can see an
  // existing code and keep the field on screen for a non-puzzle type.
  document.getElementById('solutionCode').value = detail.solutionCode ?? '';
  // A Combo Puzzle's Desk case code (sql/073); before renderProductTypes() too.
  document.getElementById('deskCode').value = detail.deskCode ?? '';
  // Painted before renderProductTypes() below for the same reason as the code
  // above it: applyProductType() checks for an existing value to decide whether
  // to keep the field on screen for a non-puzzle type.
  renderEliminationTypes(detail.eliminationType ?? '');
  renderDifficulties(detail.difficulty ?? '');
  renderSeasons(detail.season ?? '');
  document.getElementById('notes').value       = detail.notes ?? '';
  // Etsy follow-up messages (sql/067), copied by Metrics' follow-ups page.
  document.getElementById('followupMessage').value = detail.followupMessage ?? '';
  document.getElementById('sevenDayMessage').value = detail.sevenDayMessage ?? '';
  populateCheckIn(detail);   // before renderProductTypes(), which repaints it
  // Special Message (sql/069), shown for special projects or once saved.
  document.getElementById('specialMessage').value     = detail.specialMessage ?? '';
  document.getElementById('specialMessageDate').value = (detail.specialMessageDate ?? '').slice(0, 10);
  // The registry's marketing inputs (sql/049).
  document.getElementById('hook').value             = detail.hook ?? '';
  document.getElementById('audience').value         = detail.audience ?? '';
  document.getElementById('spineOverride').value    = detail.spineOverride ?? '';
  document.getElementById('evergreenCadence').value = detail.evergreenCadence ?? '';
  document.getElementById('canva').value       = detail.canva      ?? '';
  document.getElementById('dropbox').value     = detail.dropbox   ?? '';
  document.getElementById('mockUps').value     = (detail.mockUps ?? '').replaceAll(':', '/');
  document.getElementById('pinterest').checked  = !!detail.pinterest;
  document.getElementById('listing').value        = detail.listing        ?? '';
  document.getElementById('patreonListing').value = detail.patreonListing ?? '';
  document.getElementById('patreonLive').checked  = !!detail.patreonLive;
  // The recorded stores and the other stores' links (mirrors of the
  // eCommerce Platforms rows, sql/062): what the DoD reads when the registry
  // section can't load, and what an unrecorded project's rows are filled from.
  salesPlatformsSaved = (detail.salesPlatforms === null || detail.salesPlatforms === undefined)
    ? null : normalizeSalesPlatforms(detail.salesPlatforms);
  savedStoreLinks = { amazon: detail.amazonLink || '', shopify: detail.shopifyLink || '', tpt: detail.tptLink || '' };
  document.getElementById('isSpecial').checked    = !!detail.isSpecial;
  renderSpecialMessage();
  document.getElementById('freeOn').value         = detail.freeOn ?? '';
  document.getElementById('mysteryShelf').checked = !!Number(detail.mysteryShelf ?? 0);
  renderMysteryShelf();
  document.getElementById('sequenceLink').value   = detail.sequenceLink   ?? '';
  document.getElementById('specialPage').value   = detail.specialPage   ?? '';
  document.getElementById('expansionLink').value = detail.expansionLink ?? '';
  document.getElementById('expansion').checked  = !!detail.expansion;
  document.getElementById('hostPackLink').value = detail.hostPackLink ?? '';
  document.getElementById('hostPack').checked   = !!detail.hostPack;
  document.getElementById('addOnLink').value    = detail.addOnLink ?? '';
  document.getElementById('addOn').checked      = !!Number(detail.addOn ?? 0);
  // A saved pack slug is somebody's choice, not the automatic default.
  for (const kind of ['expansion', 'hostPack', 'addOn']) {
    const input = document.getElementById(`${kind}Slug`);
    input.value = detail[`${kind}Slug`] ?? '';
    input.dataset.auto = '';
  }
  document.getElementById('blog').checked       = !!detail.blog;
  document.getElementById('email').checked      = !!detail.email;
  document.getElementById('socialMedia').checked = !!detail.socialMedia;

  // The escape room's fields (sql/035). Set before renderProductTypes() below
  // for the same reason as the codes above: applyEscapeRoomFields() keeps the
  // block on screen for any other type that already holds a value.
  document.getElementById('roomNumber').value        = detail.roomNumber ?? '';
  document.getElementById('betaStartDate').value     = (detail.betaStartDate    ?? '').slice(0, 10);
  document.getElementById('betaEndDate').value       = (detail.betaEndDate      ?? '').slice(0, 10);
  document.getElementById('earlyReleaseDate').value  = (detail.earlyReleaseDate ?? '').slice(0, 10);
  document.getElementById('earlyReleasePrice').value = (detail.earlyReleasePrice ?? '') === '' ? '' : Number(detail.earlyReleasePrice);
  document.getElementById('accessLiveDate').value    = (detail.accessLiveDate   ?? '').slice(0, 10);

  // Selected before renderProductTypes() below for the same reason as the codes
  // above: a digital product hides an EMPTY theme, and a saved one has to be in
  // the select by then to keep the picker on screen.
  if (detail.theme) {
    const sel = document.getElementById('theme');
    for (const opt of sel.options) {
      if (opt.value === detail.theme) { opt.selected = true; break; }
    }
  }

  renderProductTypes(canonicalProductType(detail.productType));
  renderReleaseCountdowns();
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML;
}

// escapeHtml() is only safe between tags - it leaves quotes alone, which would
// let a type name containing " break out of a value="..." attribute.
function escapeAttr(str) {
  return escapeHtml(str).replace(/"/g, '&quot;');
}

// Today as YYYY-MM-DD in the server's timezone, so "past / today / upcoming"
// on the Important Dates card matches the dates the server stores.
function todayChicago() {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'America/Chicago', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date());
}

// "Etsy launch T-16" / "Patreon drop P+30" / "Pinned - no anchor date set".
// Mirrors normalizeDateAnchor() + projectDateAnchor() in config/project-dates.php:
// the row's own anchor wins, and a row without one falls back on its key's name.
function describeDateOffset(d) {
  const anchor = (d.anchor === 'patreon' || d.anchor === 'etsy')
    ? d.anchor
    : (String(d.dateKey ?? '').toLowerCase().startsWith('patreon') ? 'patreon' : 'etsy');

  if (d.offsetDays === null || d.offsetDays === undefined) {
    return 'Pinned - this date has no release date to reschedule against.';
  }
  const n     = Number(d.offsetDays);
  const base  = anchor === 'patreon' ? 'Patreon drop' : 'Etsy launch';
  const mark  = anchor === 'patreon' ? 'P' : 'T';
  const gap   = n === 0 ? 'on the day' : `${mark}${n > 0 ? '+' : '-'}${Math.abs(n)}`;
  return `${base} ${gap} - moves with the ${anchor === 'patreon' ? 'Patreon' : 'Etsy'} release date.`;
}

// Read-only Important Dates card (under the Definition of Done panel). The dates
// are seeded by the puzzle / mysterygame / onlinemystery Project Data.json import
// via PUT /api/project-dates.php, or by the card's own Import Dates button
// (submitDatesImport()) — there is no editing here by design.
async function loadImportantDates(id) {
  let dates = [];
  try {
    const res = await fetch(`/api/project-dates.php?projectId=${id}`);
    if (res.ok) dates = await res.json();
  } catch (err) {
    console.error('Failed to load important dates', err);
  }
  renderImportantDates(dates);
}

/** Paint the card from ProjectDates rows, as the GET and the PUT both return them. */
function renderImportantDates(dates) {
  const card  = document.getElementById('datesCard');
  const list  = document.getElementById('datesList');
  const empty = document.getElementById('datesEmpty');

  list.innerHTML = '';
  card.style.display = 'block';

  if (!Array.isArray(dates) || dates.length === 0) {
    empty.style.display = 'block';
    return;
  }
  empty.style.display = 'none';

  const today = todayChicago();
  // The first date that hasn't happened yet is the one to act on next.
  const nextKey = (dates.find(d => (d.dateValue ?? '') >= today) ?? {}).dateKey;

  dates.forEach(d => {
    const value = (d.dateValue ?? '').slice(0, 10);
    const li = document.createElement('li');
    li.className = 'dates-item';
    if (value && value < today)          li.classList.add('dates-past');
    if (value && value === today)        li.classList.add('dates-today');
    if (d.dateKey === nextKey)           li.classList.add('dates-next');

    const label = document.createElement('span');
    label.className = 'dates-label';
    label.textContent = d.label || d.dateKey;

    const when = document.createElement('span');
    when.className = 'dates-value';
    when.textContent = formatDateOnly(value);

    // The scheduling formula this row will be rescheduled by (sql/030): which
    // release date it hangs off and how far from it. Shown as a tooltip rather
    // than a column — it is the "why did this move?" answer, wanted only when
    // asked. A row with no offset is PINNED and a reschedule leaves it alone,
    // which is worth saying out loud.
    li.title = describeDateOffset(d);

    li.appendChild(label);
    li.appendChild(when);

    if (d.notes) {
      const note = document.createElement('span');
      note.className = 'dates-note';
      note.textContent = d.notes;
      li.appendChild(note);
    }

    list.appendChild(li);
  });
}

// ── Done marks on the copy cards (sql/066, api/copy-done.php) ───────────────
// Patreon Posts, Emails, Pinterest and Blog Posts each give every item a
// ✓ Done button. A done item moves behind the card's "N done" toggle (not
// persisted, like the completed to-dos one), so the card shows what is left.
// Read once per page, shared by the four loaders.
let copyDonePromise = null;
let copyDoneState   = { available: false, done: {} };
const copyDoneExpanded = {};

function loadCopyDone(id) {
  if (!copyDonePromise) {
    copyDonePromise = fetch(`/api/copy-done.php?projectId=${id}`)
      .then(res => res.ok ? res.json() : {})
      .then(data => {
        copyDoneState = { available: !!data.available, done: data.done || {} };
        return copyDoneState;
      })
      .catch(() => copyDoneState);
  }
  return copyDonePromise;
}

function copyIsDone(kind, key) {
  return (copyDoneState.done[kind] || []).includes(key);
}

/**
 * Put a card's rows on the page: open ones in `list`, done ones behind a
 * toggle right after it. `entries` = [{key, row}]; `rerender` redraws the card
 * after a Done/Restore. Returns {open, done} counts.
 */
function placeCopyRows(kind, list, entries, rerender) {
  const card = list.parentElement;
  card.querySelectorAll(':scope > .copy-done-section, :scope > .copy-done-empty').forEach(el => el.remove());

  const open = [], done = [];
  entries.forEach(e => {
    const isDone = !!e.key && copyIsDone(kind, e.key);
    (isDone ? done : open).push(e);
    e.row.classList.toggle('is-done', isDone);
    if (copyDoneState.available && e.key) addCopyDoneButton(e.row, kind, e.key, isDone, rerender);
  });
  open.forEach(e => list.appendChild(e.row));

  if (entries.length && !open.length) {
    const empty = document.createElement('p');
    empty.className = 'todos-empty copy-done-empty';
    empty.textContent = 'All done!';
    list.after(empty);
  }
  if (done.length) {
    const section = document.createElement('div');
    section.className = 'copy-done-section';
    const toggle = document.createElement('button');
    toggle.type = 'button';   // inside #projectForm: a bare button would submit it
    toggle.className = 'todos-completed-toggle';
    const caret = document.createElement('span');
    caret.className = 'todos-completed-caret';
    caret.setAttribute('aria-hidden', 'true');
    const count = document.createElement('span');
    count.textContent = `${done.length} done`;
    toggle.append(caret, count);
    const doneList = document.createElement('div');
    doneList.className = 'patreon-posts copy-done-list';
    done.forEach(e => doneList.appendChild(e.row));
    const apply = () => {
      const expanded = !!copyDoneExpanded[kind];
      toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      caret.textContent = expanded ? '▾' : '▸';
      doneList.style.display = expanded ? '' : 'none';
    };
    toggle.addEventListener('click', () => { copyDoneExpanded[kind] = !copyDoneExpanded[kind]; apply(); });
    apply();
    section.append(toggle, doneList);
    (card.querySelector(':scope > .copy-done-empty') || list).after(section);
  }
  return { open: open.length, done: done.length };
}

/** The ✓ Done / ↺ Restore button, beside the row's Copy (or blog links). */
function addCopyDoneButton(row, kind, key, isDone, rerender) {
  let actions = row.querySelector(':scope > .copy-done-actions, :scope > .blog-post-links');
  if (!actions) {
    actions = document.createElement('div');
    actions.className = 'copy-done-actions';
    const copy = row.querySelector(':scope > .patreon-post-copy');
    if (copy) { row.insertBefore(actions, copy); actions.append(copy); }
    else row.append(actions);
  }
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'btn btn-secondary btn-sm';
  btn.textContent = isDone ? '↺ Restore' : '✓ Done';
  btn.title = isDone ? 'Put this back on the to-do list' : 'Mark done and hide it';
  btn.addEventListener('click', () => setCopyDone(kind, key, !isDone, btn, rerender));
  actions.append(btn);
}

async function setCopyDone(kind, key, done, button, rerender) {
  button.disabled = true;
  try {
    const res = await fetch('/api/copy-done.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, kind, key, done }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    const keys = (copyDoneState.done[kind] || []).filter(k => k !== key);
    if (done) keys.push(key);
    copyDoneState.done[kind] = keys;
    rerender();
  } catch (err) {
    console.error(err);
    button.disabled = false;
    showToast(`Could not update: ${err.message}`, 'error');
  }
}

// ── Patreon Posts card (sql/058, api/patreon-posts.php) ─────────────────────
// The skill's four Patreon posts for this project. Read-only: the copy arrives
// with the Project Data.json import; this card is for copying it into Patreon.
async function loadPatreonPosts(id) {
  const card = document.getElementById('patreonPostsCard');
  const note = document.getElementById('patreonPostsNote');
  try {
    const marks = loadCopyDone(id);
    const res  = await fetch(`/api/patreon-posts.php?projectId=${id}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    if (!data.available || !(data.posts || []).length) { card.style.display = 'none'; return; }
    note.style.display = 'none';
    await marks;
    renderPatreonPosts(data.posts);
    card.style.display = '';
  } catch (err) {
    note.textContent   = `Patreon posts unavailable - ${err.message}`;
    note.style.display = 'block';
    card.style.display = '';
  }
}

function renderPatreonPosts(posts) {
  const list  = document.getElementById('patreonPostsList');
  const today = todayChicago();
  const entries = [];
  list.innerHTML = '';

  posts.forEach(post => {
    const row = document.createElement('div');
    const date = (post.date || '').slice(0, 10);
    row.className = 'patreon-post' + (date && date < today ? ' is-past' : '') + (date === today ? ' is-today' : '');

    const head = document.createElement('div');
    head.className = 'patreon-post-head';
    const label = document.createElement('span');
    label.className = 'patreon-post-label';
    label.textContent = post.label;
    const when = document.createElement('span');
    when.className = 'patreon-post-date';
    when.textContent = date ? formatDateOnly(date) : 'No date';
    if (date === today) when.textContent += ' (today)';
    head.append(label, when);

    // Who to show it to on Patreon (Public / Mystery Vault / Free members).
    const audience = document.createElement('span');
    audience.className = 'patreon-post-audience';
    audience.textContent = post.audience ? `Post to: ${post.audience}` : '';

    const titleRow = document.createElement('div');
    titleRow.className = 'patreon-post-title-row';
    const title = document.createElement('span');
    title.className = 'patreon-post-title';
    title.textContent = post.title;
    const copyTitle = document.createElement('button');
    copyTitle.type = 'button';
    copyTitle.className = 'btn btn-secondary btn-sm patreon-post-title-copy';
    copyTitle.textContent = '📋';
    copyTitle.title = 'Copy the post title';
    copyTitle.setAttribute('aria-label', `Copy the ${post.label} post title`);
    copyTitle.dataset.copiedLabel = '✓';
    copyTitle.addEventListener('click', () => copyUtmLink(post.title, copyTitle));
    titleRow.append(title, copyTitle);

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm patreon-post-copy';
    copy.textContent = '📋 Copy';
    copy.title = 'Copy the post to the clipboard';
    copy.addEventListener('click', () => copyPatreonPost(post.body, copy));

    row.append(head);
    if (post.audience) row.append(audience);
    row.append(titleRow, copy);
    entries.push({ key: post.postKey, row });
  });
  placeCopyRows('patreon', list, entries, () => renderPatreonPosts(posts));
}

// ── Pinterest card (sql/061, api/project-pins.php) ──────────────────────────
// The project's pins from its Content Calendar: the date to schedule each, the
// board, then the pin title and the description each with its own Copy. Idea-
// bank pins are marked "Pick & choose". Dates follow the Etsy release.
async function loadProjectPins(id) {
  const card = document.getElementById('pinsCard');
  const note = document.getElementById('pinsNote');
  if (!card || !id) return;
  try {
    const marks = loadCopyDone(id);
    const res  = await fetch(`/api/project-pins.php?projectId=${id}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    if (!data.available || !(data.pins || []).length) { card.style.display = 'none'; return; }
    note.style.display = 'none';
    await marks;
    renderProjectPins(data.pins);
    card.style.display = '';
  } catch (err) {
    note.textContent   = `Pins unavailable - ${err.message}`;
    note.style.display = 'block';
    card.style.display = '';
  }
}

function renderProjectPins(pins) {
  const list  = document.getElementById('pinsList');
  const today = todayChicago();
  const entries = [];
  list.innerHTML = '';

  const copyBlock = (label, text) => {
    const wrap = document.createElement('div');
    wrap.className = 'pin-block';
    const head = document.createElement('div');
    head.className = 'patreon-post-title-row';
    const name = document.createElement('span');
    name.className = 'pin-block-label';
    name.textContent = label;
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn-secondary btn-sm patreon-post-title-copy';
    btn.textContent = '📋 Copy';
    btn.title = `Copy the ${label.toLowerCase()}`;
    btn.addEventListener('click', () => copyUtmLink(text, btn));
    head.append(name, btn);
    const body = document.createElement('div');
    body.className = 'pin-block-text';
    body.textContent = text;
    wrap.append(head, body);
    return wrap;
  };

  pins.forEach(pin => {
    const row  = document.createElement('div');
    const date = (pin.date || '').slice(0, 10);
    row.className = 'patreon-post' + (date && date < today ? ' is-past' : '') + (date === today ? ' is-today' : '');

    const head = document.createElement('div');
    head.className = 'patreon-post-head';
    const label = document.createElement('span');
    label.className = 'patreon-post-label';
    label.textContent = pin.isIdea ? 'Pin idea' : 'Pin';
    const when = document.createElement('span');
    when.className = 'patreon-post-date';
    when.textContent = (date ? formatDateOnly(date) : 'No date') + (pin.time ? `, ${pin.time}` : '') + (date === today ? ' (today)' : '');
    head.append(label, when);
    row.append(head);

    const meta = [];
    if (pin.isIdea) meta.push('Pick & choose');
    if (pin.board)  meta.push(`Board: ${pin.board}`);
    if (meta.length) {
      const m = document.createElement('span');
      m.className = 'patreon-post-audience';
      m.textContent = meta.join(' · ');
      row.append(m);
    }

    row.append(copyBlock('Pin title', pin.title), copyBlock('Pin description', pin.description));
    if (pin.link) row.append(copyBlock('Destination link', pin.link));
    entries.push({ key: pin.key, row });
  });
  const counts = placeCopyRows('pin', list, entries, () => renderProjectPins(pins));
  document.getElementById('pinsCount').textContent = counts.done
    ? `${counts.open} of ${pins.length} to do`
    : `${pins.length} pin${pins.length === 1 ? '' : 's'}`;
}

// ── Blog Posts card (sql/060, GET api/blog-sync.php) ─────────────────────────
// The project's posts on the blog, with the time each is scheduled for there.
// Read from what the tracker last heard back, so opening the form makes no
// call to the blog; a Save (syncBlog()) refreshes it.
async function loadBlogPosts(id) {
  const card = document.getElementById('blogPostsCard');
  const note = document.getElementById('blogPostsNote');
  if (!card || !id) return;
  try {
    const marks = loadCopyDone(id);
    const res  = await fetch(`/api/blog-sync.php?projectId=${id}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    if (!data.available || !(data.posts || []).length) { card.style.display = 'none'; return; }
    note.style.display = 'none';
    await marks;
    renderBlogPosts(data.posts);
    card.style.display = '';
  } catch (err) {
    note.textContent   = `Blog posts unavailable - ${err.message}`;
    note.style.display = 'block';
    card.style.display = '';
  }
}

/** "2026-12-11 09:00" → "Dec 11, 2026, 9:00 AM" (Chicago wall time, as stored). */
function formatBlogWhen(when) {
  const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(when || '');
  if (!m) return 'No date yet';
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4] || 0), Number(m[5] || 0));
  return new Intl.DateTimeFormat('en-US', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(d);
}

function renderBlogPosts(posts) {
  const list  = document.getElementById('blogPostsList');
  const today = todayChicago();
  const entries = [];
  list.innerHTML = '';

  posts.forEach(post => {
    const row  = document.createElement('div');
    const date = (post.publishAt || '').slice(0, 10);
    const past = date && date < today;
    row.className = 'patreon-post' + (past ? ' is-past' : '') + (date === today ? ' is-today' : '');

    const head = document.createElement('div');
    head.className = 'patreon-post-head';
    const label = document.createElement('span');
    label.className = 'patreon-post-label';
    label.textContent = post.label;
    const when = document.createElement('span');
    when.className = 'patreon-post-date';
    when.textContent = formatBlogWhen(post.publishAt);
    head.append(label, when);

    const title = document.createElement('div');
    title.className = 'patreon-post-title';
    title.textContent = post.title || '(untitled)';

    // Status: what the blog said last, with "scheduled" read as published
    // once its time has passed (the blog publishes it on its own then).
    const status = document.createElement('div');
    status.className = 'patreon-post-audience';
    let text;
    if (post.status === 'deleted')      text = 'Deleted on the blog';
    else if (!post.created)             text = post.error ? `Not on the blog yet: ${post.error}` : 'Not on the blog yet (Save to retry)';
    else if (post.status === 'draft')   text = 'Draft on the blog (its time had passed when it was created)';
    else if (post.status === 'published' || (post.status === 'scheduled' && past)) text = 'Published';
    else                                text = 'Scheduled on the blog';
    if (post.created && post.error) text += ` - last update failed: ${post.error}`;
    status.textContent = text;
    if (post.error || !post.created) status.classList.add('is-error');

    row.append(head, title, status);

    if (post.url || post.editUrl) {
      const links = document.createElement('div');
      links.className = 'blog-post-links';
      [['View', post.url], ['Edit on blog', post.editUrl]].forEach(([text, href]) => {
        if (!href) return;
        const a = document.createElement('a');
        a.className = 'btn btn-secondary btn-sm';
        a.href = href;
        a.target = '_blank';
        a.rel = 'noopener';
        a.textContent = text;
        links.append(a);
      });
      row.append(links);
    }
    entries.push({ key: post.key, row });
  });
  placeCopyRows('blog', list, entries, () => renderBlogPosts(posts));
}

// ── Launch Posts card (sql/080, api/launch-posts.php) ───────────────────────
// Coming Soon / Available Now / Last Call on Instagram. The captions come from
// the import; "Images are ready" finds each picture in the project's Dropbox
// Images folder and schedules it in the Content app, one post per request.
async function loadLaunchPosts(id) {
  const card = document.getElementById('launchPostsCard');
  const note = document.getElementById('launchPostsNote');
  if (!card || !id) return;
  try {
    const res  = await fetch(`/api/launch-posts.php?projectId=${id}`);
    const data = await panelJson(res);
    if (!data.available || !(data.posts || []).length) { card.style.display = 'none'; return; }
    note.style.display = 'none';
    renderLaunchPosts(data.posts);
    card.style.display = '';
  } catch (err) {
    note.textContent   = `Launch posts unavailable - ${err.message}`;
    note.style.display = 'block';
    card.style.display = '';
  }
}

/** Where one post stands, as [text, isError]. */
function launchPostStatus(post) {
  if (post.status === 'published') return ['Posted', false];
  if (post.status === 'scheduled') {
    if (post.changed) return ['Scheduled, but its caption, time or product line changed since. Press Images are ready to update it.', true];
    return [post.shifted ? 'Scheduled (moved off the time of another launch post on the same account)' : 'Scheduled', false];
  }
  if (post.noDate) return [`Won't go out: ${post.reason}`, false];
  if (post.past)   return ['Not scheduled: its time has passed', false];
  return [{
    waiting:   'Not scheduled yet',
    cancelled: 'Taken off the schedule when the date changed. Press Images are ready to schedule it again.',
    removed:   'Deleted in the Content app. Press Images are ready to schedule it again.',
    draft:     'Set back to a draft in the Content app',
    failed:    'Instagram did not take it. Check it in the Content app.',
    missed:    'Its time passed without posting. Check it in the Content app.',
  }[post.status] || post.status, ['cancelled', 'removed', 'failed', 'missed'].includes(post.status)];
}

function renderLaunchPosts(posts) {
  const list  = document.getElementById('launchPostsList');
  const today = todayChicago();
  list.innerHTML = '';

  posts.forEach(post => {
    const row  = document.createElement('div');
    const date = (post.when || '').slice(0, 10);
    row.className = 'patreon-post' + (post.status === 'published' || (date && date < today) ? ' is-past' : '') + (date === today ? ' is-today' : '');
    const line = (text, cls) => {
      const el = document.createElement('div');
      el.className = cls;
      el.textContent = text;
      return el;
    };

    const head = document.createElement('div');
    head.className = 'patreon-post-head';
    const label = document.createElement('span');
    label.className = 'patreon-post-label';
    label.textContent = post.label;
    const when = document.createElement('span');
    when.className = 'patreon-post-date';
    when.textContent = post.when ? formatBlogWhen(post.when) : 'No date';
    head.append(label, when);
    row.append(head);

    const [text, isError] = launchPostStatus(post);
    row.append(line(text, 'patreon-post-audience' + (isError ? ' is-error' : '')));
    if (post.error && post.status !== 'published') row.append(line(`Last try: ${post.error}`, 'patreon-post-audience is-error'));
    if (post.status !== 'published' && !post.noDate) {
      row.append(line(`${post.reason} · ${post.files.join(' + ')}`, 'patreon-post-audience'));
    }

    const details = document.createElement('details');
    details.className = 'launch-post-caption';
    const summary = document.createElement('summary');
    summary.textContent = 'Caption';
    details.append(summary, line(post.caption, 'pin-block-text'));
    row.append(details);
    list.appendChild(row);
  });

  // Nothing left that a press could schedule: the button has no job.
  const open = posts.filter(p => p.status !== 'published' && !p.noDate && !p.past);
  const btn  = document.getElementById('launchPostsBtn');
  btn.dataset.types = JSON.stringify(open.map(p => p.key));
  btn.disabled = !open.length;
}

/** The "Images are ready" button. */
async function sendLaunchPosts() {
  const btn     = document.getElementById('launchPostsBtn');
  const results = document.getElementById('launchPostsResults');
  const types   = JSON.parse(btn.dataset.types || '[]');
  if (!projectId || !types.length || btn.dataset.busy) return;
  btn.dataset.busy = '1';
  btn.disabled = true;
  const label = btn.textContent;
  results.innerHTML = '';
  results.style.display = '';

  let failed = 0;
  for (let i = 0; i < types.length; i++) {
    btn.textContent = `Working on ${i + 1} of ${types.length}…`;
    let lines;
    try {
      const res  = await fetch('/api/launch-posts.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({ projectId, type: types[i] }),
      });
      const data = await panelJson(res);
      if (!data.ok) failed++;
      lines = [[`${data.message}.`, !data.ok]];
      if (data.warning) lines.push([`${data.warning}.`, false]);
    } catch (err) {
      failed++;
      lines = [[`${types[i].replace(/_/g, ' ')}: ${err.message}`, true]];
    }
    lines.forEach(([text, isError]) => {
      const li = document.createElement('li');
      li.textContent = text;
      if (isError) li.className = 'is-error';
      results.appendChild(li);
    });
  }

  btn.textContent = label;
  delete btn.dataset.busy;
  await loadLaunchPosts(projectId);
  showToast(failed ? `${failed} launch post${failed === 1 ? '' : 's'} could not be scheduled. See the Launch Posts card.`
                   : 'Launch posts are up to date in the Content app.', failed ? 'error' : 'success');
}

/** After a Save: scheduled posts follow the dates. Returns what happened, as sentences. */
async function syncLaunchPosts(id) {
  if (!id) return [];
  try {
    const res  = await fetch('/api/launch-posts.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: id, move: true }),
    });
    const data = await panelJson(res);
    return launchPostNotes(data);
  } catch (err) {
    console.error('Launch post sync failed', err);
    return ['The launch posts could not be checked. Save again to retry.'];
  }
}

function launchPostNotes(result) {
  return [...(result?.moved ?? []).map(m => `${m}.`), ...(result?.warnings ?? [])];
}

// ── Emails card (sql/059, api/project-emails.php) ───────────────────────────
// The skill's launch emails. Same layout as the Patreon Posts card: type and
// send date, then subject and preview each with their own 📋, then Copy for
// the email itself (rich text, links live, via copyPatreonPost()).
async function loadProjectEmails(id) {
  const card = document.getElementById('projectEmailsCard');
  const note = document.getElementById('projectEmailsNote');
  try {
    const marks = loadCopyDone(id);
    const res  = await fetch(`/api/project-emails.php?projectId=${id}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    if (!data.available || !(data.emails || []).length) { card.style.display = 'none'; return; }
    note.style.display = 'none';
    await marks;
    renderProjectEmails(data.emails);
    card.style.display = '';
  } catch (err) {
    note.textContent   = `Emails unavailable - ${err.message}`;
    note.style.display = 'block';
    card.style.display = '';
  }
}

function renderProjectEmails(emails) {
  const list  = document.getElementById('projectEmailsList');
  const today = todayChicago();
  const entries = [];
  list.innerHTML = '';

  const copyLine = (label, text) => {
    const row = document.createElement('div');
    row.className = 'patreon-post-title-row';
    const span = document.createElement('span');
    span.className = 'patreon-post-title';
    span.textContent = `${label}: ${text}`;
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn-secondary btn-sm patreon-post-title-copy';
    btn.textContent = '📋';
    btn.title = `Copy the ${label.toLowerCase()}`;
    btn.setAttribute('aria-label', `Copy the ${label.toLowerCase()}`);
    btn.dataset.copiedLabel = '✓';
    btn.addEventListener('click', () => copyUtmLink(text, btn));
    row.append(span, btn);
    return row;
  };

  emails.forEach(email => {
    const row  = document.createElement('div');
    const date = (email.date || '').slice(0, 10);
    row.className = 'patreon-post' + (date && date < today ? ' is-past' : '') + (date === today ? ' is-today' : '');

    const head = document.createElement('div');
    head.className = 'patreon-post-head';
    const label = document.createElement('span');
    label.className = 'patreon-post-label';
    label.textContent = `${email.label} email`;
    const when = document.createElement('span');
    when.className = 'patreon-post-date';
    when.textContent = (date ? formatDateOnly(date) : 'No date') + (date === today ? ' (today)' : '');
    head.append(label, when);
    row.append(head, copyLine('Subject', email.subject));
    if (email.preview) row.append(copyLine('Preview', email.preview));

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm patreon-post-copy';
    copy.textContent = '📋 Copy';
    copy.title = 'Copy the email to the clipboard';
    copy.addEventListener('click', () => copyPatreonPost(email.body, copy));
    row.append(copy);
    entries.push({ key: email.emailKey, row });
  });
  placeCopyRows('email', list, entries, () => renderProjectEmails(emails));
}

/**
 * Copy a post as rich text (paragraphs + live links, which Patreon's editor
 * keeps on paste) with a plain-text twin. Falls back to plain text.
 */
async function copyPatreonPost(text, button) {
  if (window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
    const html = text.split(/\n{2,}/).map(par =>
      '<p>' + escapeHtml(par).replace(/\n/g, '<br>')
        .replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)'"])/g, '<a href="$1">$1</a>') + '</p>'
    ).join('');
    try {
      await navigator.clipboard.write([new ClipboardItem({
        'text/html':  new Blob([html], { type: 'text/html' }),
        'text/plain': new Blob([text], { type: 'text/plain' }),
      })]);
      const original = button.dataset.label || button.textContent;
      button.dataset.label = original;
      button.textContent = 'Copied';
      button.classList.add('is-copied');
      clearTimeout(button._copyTimer);
      button._copyTimer = setTimeout(() => { button.textContent = original; button.classList.remove('is-copied'); }, 1500);
      return;
    } catch { /* fall through to plain text */ }
  }
  copyUtmLink(text, button);
}

async function loadReleaseHistory(id) {
  const box = document.getElementById('releaseHistory');
  box.style.display = 'none';
  box.innerHTML = '';

  try {
    const res = await fetch(`/api/release-history.php?projectId=${id}`);
    if (!res.ok) return;
    const history = await res.json();
    if (!Array.isArray(history) || history.length === 0) return;

    const title = document.createElement('div');
    title.className = 'release-history-title';
    title.textContent = 'Etsy release date history';
    box.appendChild(title);

    history.forEach(h => {
      const row = document.createElement('div');
      row.className = 'release-history-row';
      const from = h.oldDate ? formatDateOnly(h.oldDate) : 'Not set';
      const to   = h.newDate ? formatDateOnly(h.newDate) : 'Cleared';
      row.innerHTML =
        `<span class="release-history-change">${escapeHtml(from)} → ${escapeHtml(to)}</span>` +
        `<span class="release-history-when">${escapeHtml(formatDate(h.changedAt))}</span>`;
      box.appendChild(row);
    });

    box.style.display = 'block';
  } catch (err) {
    console.error('Failed to load release history', err);
  }
}

async function loadPriceHistory(id) {
  const box = document.getElementById('priceHistory');
  box.style.display = 'none';
  box.innerHTML = '';

  try {
    const res = await fetch(`/api/price-history.php?projectId=${id}`);
    if (!res.ok) return;
    const history = await res.json();
    if (!Array.isArray(history) || history.length === 0) return;

    const title = document.createElement('div');
    title.className = 'release-history-title';
    title.textContent = 'Price history';
    box.appendChild(title);

    history.forEach(h => {
      const row = document.createElement('div');
      row.className = 'release-history-row';
      const from = (h.oldPrice === null || h.oldPrice === undefined) ? 'Not set' : formatPrice(h.oldPrice);
      const to   = (h.newPrice === null || h.newPrice === undefined) ? 'Cleared'  : formatPrice(h.newPrice);
      row.innerHTML =
        `<span class="release-history-change">${escapeHtml(from)} → ${escapeHtml(to)}</span>` +
        `<span class="release-history-when">${escapeHtml(formatDate(h.changedAt))}</span>`;
      box.appendChild(row);
    });

    box.style.display = 'block';
  } catch (err) {
    console.error('Failed to load price history', err);
  }
}

// ── Etsy revenue, from the Metrics app ───────────────────────────────────────
// Sits directly under Price History: "what we charge" and "what that actually
// brought in" are the same question asked twice, and reading them together is
// the point of the panel.
//
// Best-effort in every direction. api/project-revenue.php answers 200 with
// available:false and a reason for a project that hasn't launched, a Metrics
// outage, a missing token or an unapplied migration — so this never throws the
// form off, and the panel says WHY it is empty rather than printing $0.00,
// which would read as a flop rather than an absence.
//
// SWITCHED OFF 2026-09-19. Opening a project made this server call the Metrics
// app, which lives on the same IONOS package, and the form waited for the answer
// before it painted the DoD. That call holds one PHP process while it waits for
// another; the shared host started timing out (504s) for every site whenever
// projects were being opened. While this is false the panel stays hidden and
// api/project-revenue.php is never called. Set it to true to bring it back.
const SHOW_PROJECT_REVENUE = false;

async function loadProjectRevenue(id) {
  const box = document.getElementById('projectRevenue');
  box.style.display = 'none';
  box.innerHTML = '';
  if (!SHOW_PROJECT_REVENUE) return;

  try {
    const res  = await fetch(`/api/project-revenue.php?projectId=${id}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    renderRevenue(data);
  } catch (err) {
    // A project the form is otherwise editing fine must not look broken because
    // another app is down; log it and leave the panel off.
    console.error('Failed to load Etsy revenue', err);
  }
}

function renderRevenue(data) {
  const box = document.getElementById('projectRevenue');
  box.innerHTML = '';

  // An escape room's numbers are its own room's sales in Metrics, filed under
  // its Room #, not Etsy's. The "unavailable" answers carry no `source`, so the
  // form's own type decides the wording for those.
  const isRoom = data.source ? data.source === 'room' : isEscapeRoomType(canonicalProductType(getProductType()));

  const title = document.createElement('div');
  title.className = 'release-history-title';
  title.textContent = isRoom
    ? (data.roomNumber ? `Room #${data.roomNumber} revenue` : 'Room revenue')
    : 'Etsy revenue';
  box.appendChild(title);

  // Not released, Metrics unreachable, migration not run — all the same shape
  // to the reader: no number, and the reason it is missing.
  if (!data.available) {
    const why = document.createElement('div');
    why.className = 'revenue-empty';
    why.textContent = `Not available — ${data.reason || 'the Metrics app had no answer.'}`;
    box.appendChild(why);
    box.style.display = 'block';
    return;
  }

  const head = document.createElement('div');
  head.className = 'revenue-head';

  const amount = document.createElement('span');
  amount.className = 'revenue-total';
  amount.textContent = formatPrice(data.revenue);

  const units = document.createElement('span');
  units.className = 'revenue-units';
  units.textContent = `${data.sales} sold, all time`;

  head.append(amount, units);
  box.appendChild(head);

  // A released product with no lines yet has earned $0.00, which is a real
  // answer — but say so explicitly, because a bare $0.00 is equally consistent
  // with "nobody has entered the numbers".
  if (!data.hasSales) {
    const none = document.createElement('div');
    none.className = 'revenue-empty';
    none.textContent = isRoom
      ? 'No sales recorded for this room in Metrics yet.'
      : 'No Etsy sales recorded for this product yet.';
    box.appendChild(none);
    box.style.display = 'block';
    return;
  }

  const rows = [
    [`This month (${data.month})`, `${formatPrice(data.monthRevenue)} · ${data.monthSales} sold`],
  ];
  if (data.firstDay && data.lastDay) {
    rows.push(['Sold on', `${data.days} day${data.days === 1 ? '' : 's'}, ${formatDateOnly(data.firstDay)} – ${formatDateOnly(data.lastDay)}`]);
  }

  rows.forEach(([label, value]) => {
    const row = document.createElement('div');
    row.className = 'release-history-row';
    const l = document.createElement('span');
    l.className = 'release-history-change';
    l.textContent = label;
    const v = document.createElement('span');
    v.className = 'release-history-when';
    v.textContent = value;
    row.append(l, v);
    box.appendChild(row);
  });

  box.style.display = 'block';
}

async function loadProjectTodos(id) {
  const panel   = document.getElementById('todosPanel');
  const loading = document.getElementById('todosLoading');
  const content = document.getElementById('todosContent');

  panel.style.display   = 'flex';
  loading.style.display = 'flex';
  content.style.display = 'none';

  try {
    // Both scopes are read off the FORM, not the saved row, so the list
    // previews the type and the Special flag as they are right now.
    const special = document.getElementById('isSpecial').checked ? '1' : '0';
    const res = await fetch(
      `/api/project-todos.php?projectId=${id}&productType=${encodeURIComponent(getProductType())}`
      + `&isSpecial=${special}`
    );
    if (!res.ok) throw new Error('Failed to fetch');
    const todos = await res.json();

    if (todos.length === 0) {
      panel.style.display = 'none';
      return;
    }

    projectTodos = todos;
    renderProjectTodos(todos);
    loading.style.display = 'none';
    content.style.display = 'block';
  } catch (err) {
    console.error(err);
    panel.style.display = 'none';
  }
}

// Whether the completed to-dos are currently revealed. Kept across a repaint —
// ticking or unticking one reloads the whole list, and the section the user was
// reading must not fold itself up underneath them. Not persisted: the panel
// opens collapsed every time the project is opened, which is the point.
let completedTodosExpanded = false;

// The last list loadProjectTodos() fetched, kept so a linked to-do can be
// re-checked against the form as it is typed, with no round trip.
let projectTodos = [];

// Whether a to-do's linked field (Todos.linkedField, sql/046) is filled. The
// server answered for the SAVED project (autoCompleted); a field the form has
// as a plain input is re-read live, so typing a value ticks the to-do at once
// and clearing it un-ticks it. The product image and the radio-drawn
// Elimination Type have no such input and keep the server's answer.
function todoLinkFilled(todo) {
  if (!todo.linkedField) return false;
  const el = document.getElementById(todo.linkedField);
  if (!el || el.type === 'checkbox' || el.type === 'radio' || el.type === 'file') return !!todo.autoCompleted;
  return el.value.trim() !== '';
}

// The completion the list shows: ticked by hand OR its field filled. Mirrors
// the server's rule in api/project-todos.php, with the live inputs on top.
function withLiveCompletion(todo) {
  const manual = todo.manualCompleted ?? todo.completed;
  const auto   = todoLinkFilled(todo);
  return { ...todo, manualCompleted: manual, autoCompleted: auto, completed: manual || auto };
}

// Repaint from the cached list when the form changes, but only if some to-do
// is linked — otherwise there is nothing a keystroke could change.
function refreshLinkedTodos(e) {
  // A tick in the list itself is toggleTodo()'s to repaint, once it has saved.
  if (e && e.target.closest && e.target.closest('#todosPanel')) return;
  if (!projectTodos.some(t => t.linkedField)) return;
  if (document.getElementById('todosContent').style.display === 'none') return;
  renderProjectTodos(projectTodos);
}

function renderProjectTodos(todos) {
  todos = todos.map(withLiveCompletion);
  const pending   = todos.filter(t => !t.completed);
  const completed = todos.filter(t => t.completed);

  const pendingList    = document.getElementById('pendingList');
  const completedList  = document.getElementById('completedList');
  const pendingEmpty   = document.getElementById('pendingEmpty');
  const completedSec   = document.getElementById('completedSection');

  pendingList.innerHTML   = '';
  completedList.innerHTML = '';

  if (pending.length === 0) {
    pendingEmpty.style.display = 'block';
  } else {
    pendingEmpty.style.display = 'none';
    pending.forEach(t => pendingList.appendChild(buildTodoItem(t)));
  }

  // A completed to-do is done with: it leaves the list rather than sitting
  // under it struck through, so the panel only ever shows work still to do.
  // The rows are still built, hidden behind the toggle, because the only way
  // to undo a mis-tick is to reach the checkbox again.
  if (completed.length > 0) {
    completedSec.style.display = 'block';
    completed.forEach(t => completedList.appendChild(buildTodoItem(t)));
    document.getElementById('completedCount').textContent =
      `${completed.length} completed`;
    setCompletedTodosExpanded(completedTodosExpanded);
  } else {
    completedSec.style.display = 'none';
  }
}

function setCompletedTodosExpanded(expanded) {
  completedTodosExpanded = expanded;

  const toggle = document.getElementById('completedToggle');
  document.getElementById('completedList').style.display = expanded ? '' : 'none';
  toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
  toggle.querySelector('.todos-completed-caret').textContent = expanded ? '▾' : '▸';
}

function buildTodoItem(todo) {
  const label = document.createElement('label');
  label.className = 'todo-item' + (todo.completed ? ' todo-completed' : '');

  const cb = document.createElement('input');
  cb.type    = 'checkbox';
  cb.checked = todo.completed;
  cb.className = 'checkbox-input';
  cb.addEventListener('change', () => toggleTodo(todo.todoID, cb.checked));

  const span = document.createElement('span');
  span.className = 'todo-item-text';
  span.textContent = todo.todoText;

  const body = document.createElement('span');
  body.appendChild(span);

  // A linked to-do says which field ticks it. While that field is filled the
  // box is locked on: unticking it would only be ticked straight back, so the
  // way to reopen it is to clear the field. Ticking by hand still works while
  // the field is empty.
  if (todo.linkedField) {
    const fieldLabel = todo.linkedLabel || todo.linkedField;
    const hint = document.createElement('span');
    hint.className = 'todo-item-link';

    if (todo.autoCompleted) {
      hint.textContent = `🔗 Done — ${fieldLabel} is filled in`;
      cb.disabled = true;
      cb.checked  = true;
      label.classList.add('todo-auto');
      label.title = `Completed because ${fieldLabel} is filled in. Clear ${fieldLabel} to reopen it.`;
    } else {
      hint.textContent = `🔗 Ticks itself once ${fieldLabel} is filled in`;
    }
    body.appendChild(hint);
  }

  label.appendChild(cb);
  label.appendChild(body);
  return label;
}

async function toggleTodo(todoID, completed) {
  try {
    const res = await fetch(`/api/project-todos.php?projectId=${projectId}&todoId=${todoID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ completed }),
    });
    if (!res.ok) throw new Error('Failed to update');
    await loadProjectTodos(projectId);
  } catch (err) {
    console.error(err);
    showToast('Failed to update to-do.', 'error');
    await loadProjectTodos(projectId);
  }
}

// ── Action Items (sourced from the separate Priorities DB) ────────────────────
// Distinct from the To-Dos checklist above: these are the project's INCOMPLETE
// Priorities tasks (matched by category = project name). Title only, checkable;
// checking one marks it complete in the Priorities app so it drops off the list.
async function loadActionItems(id) {
  const panel   = document.getElementById('actionItemsPanel');
  const loading = document.getElementById('actionItemsLoading');
  const content = document.getElementById('actionItemsContent');

  panel.style.display   = 'flex';
  loading.style.display = 'flex';
  content.style.display = 'none';

  try {
    const res = await fetch(`/api/project-action-items.php?projectId=${id}`);
    if (!res.ok) {
      const data = await res.json().catch(() => ({}));
      // Settings missing on the server: say so, or the project just looks like
      // it has no tasks. Any other failure still hides the panel.
      if (data.notConfigured) {
        renderActionItems([]);
        const empty = document.getElementById('actionItemsEmpty');
        empty.textContent = `Action items unavailable — ${data.error}`;
        loading.style.display = 'none';
        content.style.display = 'block';
        return;
      }
      throw new Error('Failed to fetch');
    }
    const items = await res.json();

    if (items.length === 0) {
      panel.style.display = 'none';
      return;
    }

    renderActionItems(items);
    loading.style.display = 'none';
    content.style.display = 'block';
  } catch (err) {
    console.error(err);
    panel.style.display = 'none';
  }
}

function renderActionItems(items) {
  const list  = document.getElementById('actionItemsList');
  const empty = document.getElementById('actionItemsEmpty');
  list.innerHTML = '';

  if (items.length === 0) {
    empty.style.display = 'block';
    return;
  }
  empty.style.display = 'none';
  items.forEach(it => list.appendChild(buildActionItem(it)));
}

function buildActionItem(item) {
  const label = document.createElement('label');
  label.className = 'todo-item';

  const cb = document.createElement('input');
  cb.type      = 'checkbox';
  cb.className = 'checkbox-input';
  cb.addEventListener('change', () => toggleActionItem(item.itemID, cb.checked));

  const span = document.createElement('span');
  span.className = 'todo-item-text';
  span.textContent = item.title;
  // A shared campaign task (lib/campaigns.php): one task for every product in it.
  if (item.campaign) {
    const tag = document.createElement('span');
    tag.className = 'action-item-campaign';
    tag.textContent = `Shared: ${item.campaign}`;
    tag.title = 'One task for every product in this campaign. Ticking it completes it for all of them.';
    span.appendChild(document.createElement('br'));
    span.appendChild(tag);
  }

  label.appendChild(cb);
  label.appendChild(span);
  return label;
}

async function toggleActionItem(itemID, completed) {
  try {
    const res = await fetch(`/api/project-action-items.php?projectId=${projectId}&itemId=${itemID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ completed }),
    });
    if (!res.ok) throw new Error('Failed to update');
    await loadActionItems(projectId);
  } catch (err) {
    console.error(err);
    showToast('Failed to update action item.', 'error');
    await loadActionItems(projectId);
  }
}

// ── Marketing Prompts (sourced from the Content Generator app) ───────────────
// The prompts flagged "Send to projects" there, with {project_name} already
// filled in by api/project-prompts.php. Copy puts the text on the clipboard;
// ✓ Done hides it from THIS project only. The "N done" toggle is not
// persisted, like the completed to-dos one.
//
// Loaded by the Show Marketing Prompts button, not on page load (2026-10-16):
// every read is an HTTP call to the Content app on the same shared host, and
// it was the slowest request the form made (about 1.5s on a quiet server).
let marketingPromptsDoneExpanded = false;

/** The Show Marketing Prompts button: ask once, then the button goes. */
async function showMarketingPrompts(button) {
  button.disabled    = true;
  button.textContent = 'Loading prompts…';
  await loadMarketingPrompts(projectId);
  document.getElementById('marketingPromptsActions').style.display = 'none';
}

async function loadMarketingPrompts(id) {
  const wrap = document.getElementById('marketingPrompts');
  const note = document.getElementById('marketingPromptsNote');
  try {
    const res  = await fetch(`/api/project-prompts.php?projectId=${id}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || 'Failed to fetch');

    const prompts = data.prompts || [];
    if (prompts.length === 0) {
      // Somebody pressed the button, so an empty answer is said, not hidden.
      renderMarketingPrompts([], false);
      note.textContent   = 'No prompts are marked “Send to projects” in the Content Generator.';
      note.style.display = 'block';
      wrap.style.display = 'block';
      return;
    }
    note.textContent   = data.canMarkDone ? '' : 'Run sql/045 under Diagnostics > Database to enable ✓ Done.';
    note.style.display = data.canMarkDone ? 'none' : 'block';
    renderMarketingPrompts(prompts, !!data.canMarkDone);
    wrap.style.display = 'block';
  } catch (err) {
    console.error(err);
    // Shown rather than hidden: an empty card would read as "no prompts".
    renderMarketingPrompts([], false);
    note.textContent   = `Prompts unavailable — ${err.message}`;
    note.style.display = 'block';
    wrap.style.display = 'block';
  }
}

function renderMarketingPrompts(prompts, canMarkDone) {
  const list        = document.getElementById('marketingPromptsList');
  const empty       = document.getElementById('marketingPromptsEmpty');
  const doneSection = document.getElementById('marketingPromptsDoneSection');
  const doneList    = document.getElementById('marketingPromptsDoneList');

  const open = prompts.filter(p => !p.done);
  const done = prompts.filter(p => p.done);

  list.innerHTML = '';
  open.forEach(p => list.appendChild(buildMarketingPrompt(p, canMarkDone)));
  empty.style.display = (prompts.length > 0 && open.length === 0) ? 'block' : 'none';

  doneList.innerHTML = '';
  done.forEach(p => doneList.appendChild(buildMarketingPrompt(p, canMarkDone)));
  doneSection.style.display = done.length ? 'block' : 'none';
  document.getElementById('marketingPromptsDoneCount').textContent = `${done.length} done`;
  setMarketingPromptsDoneExpanded(marketingPromptsDoneExpanded);
}

function setMarketingPromptsDoneExpanded(expanded) {
  marketingPromptsDoneExpanded = expanded;
  const toggle = document.getElementById('marketingPromptsDoneToggle');
  toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
  toggle.querySelector('.todos-completed-caret').textContent = expanded ? '▾' : '▸';
  document.getElementById('marketingPromptsDoneList').style.display = expanded ? 'flex' : 'none';
}

function buildMarketingPrompt(prompt, canMarkDone) {
  const row = document.createElement('div');
  row.className = 'marketing-prompt' + (prompt.done ? ' is-done' : '');

  const title = document.createElement('div');
  title.className = 'marketing-prompt-action';
  title.textContent = prompt.action;

  const text = document.createElement('div');
  text.className = 'marketing-prompt-text';
  text.textContent = prompt.text || '(no prompt saved)';

  const actions = document.createElement('div');
  actions.className = 'marketing-prompt-buttons';

  const copy = document.createElement('button');
  copy.type = 'button';
  copy.className = 'btn btn-secondary btn-sm';
  copy.textContent = '📋 Copy';
  copy.disabled = !prompt.text;
  copy.addEventListener('click', () => copyUtmLink(prompt.text, copy));
  actions.appendChild(copy);

  if (canMarkDone) {
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'btn btn-secondary btn-sm';
    toggle.textContent = prompt.done ? '↺ Restore' : '✓ Done';
    toggle.title = prompt.done ? 'Show this prompt on the list again' : "Remove from this project's list";
    toggle.addEventListener('click', () => setMarketingPromptDone(prompt.id, !prompt.done, toggle));
    actions.appendChild(toggle);
  }

  row.append(title, text, actions);
  return row;
}

async function setMarketingPromptDone(promptId, done, button) {
  button.disabled = true;
  try {
    const res = await fetch('/api/project-prompts.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, promptId, done }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || 'Failed to update');
  } catch (err) {
    console.error(err);
    showToast(`Failed to update prompt: ${err.message}`, 'error');
  }
  await loadMarketingPrompts(projectId);
}

/** Asks before Archive (askConfirm(), js/confirm-dialog.js). */
function confirmArchive(message) {
  return askConfirm(message, { title: 'Archive this project?', ok: 'Archive' });
}

async function handleSubmit(e) {
  e.preventDefault();

  const nameInput = document.getElementById('projectName');
  const name      = nameInput.value.trim();

  if (!name) {
    setFieldError(nameInput, 'Project name is required.');
    return;
  }
  clearFieldError(nameInput);

  // Archive is not a column: it saves the card as Done WITHOUT the Definition
  // of Done or the blocked check (the server honours forceDone and logs the
  // move as 'admin-forced' in StatusHistory).
  const forceDone = document.getElementById('status').value === 'Archive';
  const status  = forceDone ? 'Done' : document.getElementById('status').value;
  const blocked = document.getElementById('blocked').checked;

  if (forceDone) {
    const gaps = dodMissing('Done', collectDodValues());
    if (!await confirmArchive('Archive sets this project to Done without the Definition of Done'
        + (gaps.length ? ` (still missing: ${gaps.join(', ')})` : '')
        + (blocked ? ', even though it is blocked' : '')
        + ', marks all of its open action items done in Priorities'
        + ', and takes it off the grid and board now (it stays Done; find it under Archive). Continue?')) return;
  }

  // Client-side Definition of Done gate (the server enforces the same rules).
  // Like the server (api/projects.php), it only asks when the card MOVES into
  // Review or Done: a card already there (say, an archived Done one still
  // missing a blurb) must still be able to save its other fields.
  const missing = (forceDone || status === originalStatus) ? [] : dodMissing(status, collectDodValues());
  if (missing.length) {
    showToast(`Can't set status to ${status} — missing: ${missing.join(', ')}.`, 'error');
    return;
  }

  // A blocked card can't move forward — catch it here before saving.
  if (!forceDone && blocked && kanbanOrder(status) > kanbanOrder(originalStatus)) {
    showToast('This card is blocked. Unblock it before advancing.', 'error');
    return;
  }

  if (checkInTouched && document.getElementById('sendCheckIn').checked
      && !document.getElementById('checkInDays').value) {
    showToast('Choose how many days after the order to send the check-in message.', 'error');
    document.getElementById('checkInDays').focus();
    return;
  }

  // A Printable Mystery's Access Code is its Reveal host code, so a CHANGED one
  // must be a code Reveal accepts (the server checks the same; a code saved
  // before the rule keeps saving). Then ask what to carry over to Reveal.
  const accessInput = document.getElementById('accessCode');
  const typedReveal = revealNormalizeCode(accessInput.value);
  if (isRevealType(getProductType()) && typedReveal !== '' && !revealCodeFormatOk(typedReveal)
      && typedReveal !== savedRevealCode) {
    showToast('The Access Code is the Reveal host code: 6, 9 or 10 letters or digits (e.g. K7QMHP). Press New code for one.', 'error');
    accessInput.focus();
    return;
  }
  const revealPlan = isEditMode ? await confirmRevealSync() : null;
  if (revealPlan === false) return;

  const submitBtn    = document.getElementById('submitBtn');
  const submitBtnTop = document.getElementById('submitBtnTop');
  submitBtn.disabled    = true;
  submitBtn.textContent = isEditMode ? 'Saving...' : 'Creating...';
  if (submitBtnTop) { submitBtnTop.disabled = true; submitBtnTop.textContent = 'Saving...'; }

  const projectPayload = {
    projectName:   name,
    slug:          document.getElementById('slug').value.trim() || null,
    // The type decides the slug limit (an Online Puzzle's is longer;
    // projectSlugMax() in api/projects.php). A new project has no Details yet.
    productType:   getProductType() || null,
    landingPage:   document.getElementById('landingPage').value.trim() || null,
    status,
    ...(forceDone ? { forceDone: true } : {}),
    lane:          document.getElementById('lane').value || null,
    // An Escape Room never has an Etsy release date (the server enforces it too).
    releaseDate:   isEscapeRoomForm() ? null : (document.getElementById('releaseDate').value || null),
    patreonReleaseDate: document.getElementById('patreonReleaseDate').value || null,
    price:         document.getElementById('price').value.trim() || null,
    blocked,
    blockedReason: blocked ? (document.getElementById('blockedReason').value.trim() || null) : null,
  };
  // The channel (sql/049), sent only when the registry panel loaded, so a
  // failed load can't clear a saved channel.
  if (registryFormLoaded) projectPayload.channelID = document.getElementById('channelID').value || null;

  const buildDetailsPayload = () => ({
    tagline:     document.getElementById('tagline').value.trim()    || null,
    blurb:       document.getElementById('blurb').value.trim()      || null,
    shortBlurb:  document.getElementById('shortBlurb').value.trim() || null,
    accessCode:  document.getElementById('accessCode').value.trim() || null,
    // Uppercased here as well as server-side so the value the form shows after a
    // save is the value that was sent, not a case-shifted surprise.
    solutionCode: document.getElementById('solutionCode').value.trim().toUpperCase() || null,
    // A Combo Puzzle's Desk Code (sql/073). Sent only while its field is on
    // screen or holds a value, so a save of any other type never needs the column.
    ...(isComboPuzzleType(getProductType()) || document.getElementById('deskCode').value.trim() !== ''
      ? { deskCode: document.getElementById('deskCode').value.trim().toUpperCase() || null } : {}),
    // '' is meaningful ("no badge"), so it is sent rather than nulled away —
    // the server normalizes an unknown value to the same thing.
    eliminationType: getEliminationType(),
    // Same rule: '' is a real answer ("no rating"), so it is sent rather than
    // nulled away. Unlike the two fields above it this is not puzzle-only, so it
    // goes out for every product type.
    difficulty: document.getElementById('difficulty').value,
    theme:       document.getElementById('theme').value             || null,
    // Written by its own guarded UPDATE (sql/041); '' clears it.
    season:      document.getElementById('season').value,
    // Own guarded UPDATE (sql/042); '' clears it. Line breaks are kept.
    notes:       document.getElementById('notes').value,
    // Own guarded UPDATE (sql/067); '' clears one, and Metrics then uses its default.
    followupMessage: document.getElementById('followupMessage').value,
    sevenDayMessage: document.getElementById('sevenDayMessage').value,
    // Own guarded UPDATE (sql/076), sent only when changed on this page. The
    // days stay stored while it is off, so turning it back on finds them.
    ...(checkInTouched ? {
      sendCheckIn: document.getElementById('sendCheckIn').checked,
      checkInDays: Number(document.getElementById('checkInDays').value) || null,
    } : {}),
    // Own guarded UPDATE (sql/069); '' clears. Sent whatever the Special
    // box says, so unticking it never strands a hidden value.
    specialMessage:     document.getElementById('specialMessage').value,
    specialMessageDate: document.getElementById('specialMessageDate').value,
    canva:       document.getElementById('canva').value.trim()      || null,
    dropbox:     document.getElementById('dropbox').value.trim()    || null,
    mockUps:     document.getElementById('mockUps').value.trim()    || null,
    pinterest:   document.getElementById('pinterest').checked,
    // An Escape Room has no add-ons and no Etsy listing — sent empty for one,
    // matching what api/details.php stores for that type.
    expansion:   !isEscapeRoomForm() && document.getElementById('expansion').checked,
    hostPack:    !isEscapeRoomForm() && document.getElementById('hostPack').checked,
    // Add-On (sql/068): its own guarded write on the server.
    addOn:       !isEscapeRoomForm() && document.getElementById('addOn').checked,
    blog:        document.getElementById('blog').checked,
    email:       document.getElementById('email').checked,
    socialMedia: document.getElementById('socialMedia').checked,
    productType: getProductType(),
    listing:        isEscapeRoomForm() ? null : (document.getElementById('listing').value.trim() || null),
    patreonListing: document.getElementById('patreonListing').value.trim() || null,
    // The confirmation that the Patreon drop actually posted — a Review gate,
    // unlike patreonReleaseDate beside it, which is only the plan.
    patreonLive:    document.getElementById('patreonLive').checked,
    // The exception flag (sql/036) — sent for every type, like hostPack.
    isSpecial:      document.getElementById('isSpecial').checked,
    // Free gift page + /mystery shelf (sql/038), published on save by site-sync.
    freeOn:         document.getElementById('freeOn').value,
    mysteryShelf:   document.getElementById('mysteryShelf').checked,
    sequenceLink: document.getElementById('sequenceLink').value.trim() || null,
    specialPage:  document.getElementById('specialPage').value.trim()  || null,
    expansionLink: isEscapeRoomForm() ? null : (document.getElementById('expansionLink').value.trim() || null),
    hostPackLink:  isEscapeRoomForm() ? null : (document.getElementById('hostPackLink').value.trim()  || null),
    addOnLink:     isEscapeRoomForm() ? null : (document.getElementById('addOnLink').value.trim()     || null),
    // Each pack's own slug for its Etsy SKU (sql/044); null when not ticked.
    expansionSlug: addonSlugValue('expansion'),
    hostPackSlug:  addonSlugValue('hostPack'),
    addOnSlug:     addonSlugValue('addOn'),
    // The escape room's own fields. Sent for every type, like hostPack — the
    // server stores them unconditionally, and the form only offers them to
    // Escape Room (plus any project already holding a value).
    roomNumber:        document.getElementById('roomNumber').value.trim()        || null,
    betaStartDate:     document.getElementById('betaStartDate').value            || null,
    betaEndDate:       document.getElementById('betaEndDate').value              || null,
    earlyReleaseDate:  document.getElementById('earlyReleaseDate').value         || null,
    earlyReleasePrice: document.getElementById('earlyReleasePrice').value.trim() || null,
    accessLiveDate:    document.getElementById('accessLiveDate').value           || null,
    // The registry's marketing inputs (sql/049), sent only when the panel
    // loaded and the database has the columns.
    ...(registryFormLoaded && registryForm?.hasFields ? {
      hook:             document.getElementById('hook').value.trim(),
      audience:         document.getElementById('audience').value.trim(),
      spineOverride:    document.getElementById('spineOverride').value,
      evergreenCadence: document.getElementById('evergreenCadence').value,
    } : {}),
  });

  const jsonHeaders = { 'Content-Type': 'application/json' };
  const failMsg = async (res, fallback) => {
    const data = await res.json().catch(() => ({}));
    return data.error || data.detail || `HTTP ${res.status} — ${fallback}`;
  };

  // What the server moved when a release date changed — filled in from the
  // project PUT's response, reported in the closing toast.
  let reschedule = null;
  let archive    = null;   // what Archive closed in Priorities (api/projects.php)
  // What the server removed because this is an Escape Room (an Etsy date, an
  // Etsy listing, an add-on) — api/details.php names them so the save can say so.
  let clearedForRoom = [];
  // The id the site sync runs for — known up front when editing, after the POST when creating.
  let syncId = projectId;

  // ── eCommerce Platforms (registry, best-effort) ──────────────────────────
  // Replaced as a set; the server then mirrors which stores they are into
  // Details.salesPlatforms and the Amazon / Shopify / TPT links, which the
  // Definition of Done reads. A failure is a toast: the project itself saves.
  const saveStores = async (id) => {
    if (!(registryFormLoaded && registryForm?.ready)) return;
    try {
      const r = await fetch('/api/registry.php?action=save_product_platforms', {
        method: 'POST', headers: jsonHeaders,
        body: JSON.stringify({ projectId: id, rows: readOtherPlatforms() }),
      });
      const data = await r.json().catch(() => ({}));
      if (!r.ok) showToast(`eCommerce platforms not saved: ${data.error || `HTTP ${r.status}`}`, 'error');
      (data.warnings || []).forEach(w => showToast(w, 'error'));
    } catch (err) {
      showToast(`eCommerce platforms not saved: ${err.message}`, 'error');
    }
  };

  try {
    if (isEditMode) {
      // The stores FIRST, so the Definition of Done gate in the project save
      // below asks about the stores on screen, not the last saved ones.
      await saveStores(projectId);
      // Save details FIRST so the server's Definition of Done gate validates the
      // project's new status against freshly-saved details, then save the project.
      const detailRes = await fetch(`/api/details.php?id=${projectId}`, {
        method: 'PUT', headers: jsonHeaders, body: JSON.stringify(buildDetailsPayload()),
      });
      if (!detailRes.ok) throw new Error(await failMsg(detailRes, 'Failed to save project details'));
      const savedDetail = await detailRes.json().catch(() => ({}));
      clearedForRoom = savedDetail.clearedForEscapeRoom ?? [];
      if (savedDetail.platformsNotSaved) showToast(savedDetail.platformsNotSaved, 'error');
      if (savedDetail.specialMessageNotSaved) showToast(savedDetail.specialMessageNotSaved, 'error');
      if (savedDetail.checkInNotSaved) showToast(savedDetail.checkInNotSaved, 'error');
      // An edited Patreon listing is copied to the vault puzzle (api/details.php).
      const vaultPost = savedDetail.vaultPatreonPost;
      if (vaultPost && vaultPost.status !== 'skipped') {
        showToast(vaultPost.message, vaultPost.status === 'updated' ? 'success' : 'error');
      }

      const projectRes = await fetch(`/api/projects.php?id=${projectId}`, {
        method: 'PUT', headers: jsonHeaders, body: JSON.stringify(projectPayload),
      });
      if (!projectRes.ok) throw new Error(await failMsg(projectRes, 'Failed to save project'));
      const savedProject = await projectRes.json().catch(() => ({}));
      reschedule = savedProject.reschedule ?? null;
      archive    = savedProject.archive ?? null;
    } else {
      // Create: the project must exist first (to get its ID), then details.
      const projectRes = await fetch('/api/projects.php', {
        method: 'POST', headers: jsonHeaders, body: JSON.stringify(projectPayload),
      });
      if (!projectRes.ok) throw new Error(await failMsg(projectRes, 'Failed to save project'));

      const createdProject = await projectRes.json();
      const savedProjectId = createdProject.projectID;
      archive = createdProject.archive ?? null;
      syncId = savedProjectId;
      const detailRes = await fetch(`/api/details.php?id=${savedProjectId}`, {
        method: 'PUT', headers: jsonHeaders, body: JSON.stringify(buildDetailsPayload()),
      });
      if (!detailRes.ok) throw new Error(await failMsg(detailRes, 'Failed to save project details'));
      const createdDetail = await detailRes.json().catch(() => ({}));
      clearedForRoom = createdDetail.clearedForEscapeRoom ?? [];
      if (createdDetail.platformsNotSaved) showToast(createdDetail.platformsNotSaved, 'error');
      if (createdDetail.specialMessageNotSaved) showToast(createdDetail.specialMessageNotSaved, 'error');
      if (createdDetail.checkInNotSaved) showToast(createdDetail.checkInNotSaved, 'error');
    }

    // A new project's stores, now that it (and its Details row) exists.
    if (!isEditMode) await saveStores(syncId);

    // ── Publish to the public sites ──────────────────────────────────────
    // Puzzles and mysteries go to frenikadevon.com on every save (api/site-sync.php);
    // release dates are honoured there at render time. Awaited so it finishes
    // before the redirect; never throws, so it can't turn a good save into an error.
    const synced = (await syncToSites(syncId)) | (await syncBlog(syncId)) | (await syncQuickCard(syncId))
                 | (await syncLandingImage(syncId)) | (await syncReveal(revealPlan));
    // Instagram launch posts already scheduled follow a moved date. A date the
    // project save moved was handled there; this catches the rest (a store's own
    // date, the season). Said in the LAST toast, because each one replaces the
    // one before it and a post taken off the schedule must not go unseen.
    const launchNotes = [...launchPostNotes(reschedule?.launchPosts), ...(await syncLaunchPosts(syncId))];

    // ── Say what the reschedule moved ────────────────────────────────────
    //
    // Changing a release date silently rewrites the Important Dates card and
    // the project's open action items in Priorities (shiftProjectDates() /
    // shiftActionItemDueDates() in lib/project-dates.php). The page navigates
    // away immediately after a save, so this toast is the ONLY chance the user
    // gets to see that it happened — which is why the redirect is held back
    // long enough to read it, rather than the usual 1.5s.
    const shifted = reschedule?.datesShifted?.length ?? 0;
    const items   = reschedule?.actionItemsShifted ?? 0;
    const parts   = [];
    if (shifted) parts.push(`${shifted} important date${shifted === 1 ? '' : 's'}`);
    if (items)   parts.push(`${items} action item${items === 1 ? '' : 's'}`);

    (reschedule?.warnings ?? []).forEach(w => showToast(w, 'error'));

    // Archive marked the project's open action items done in Priorities.
    if (archive) {
      if (archive.warning) showToast(archive.warning, 'error');
      else showToast(`Archived — marked ${archive.completed} action item${archive.completed === 1 ? '' : 's'} done in Priorities.`, 'success');
    }

    if (clearedForRoom.length) {
      showToast(`Project saved — removed ${clearedForRoom.join(', ')}: escape rooms don’t have ${clearedForRoom.length === 1 ? 'one' : 'these'}.`, 'success');
      setTimeout(() => window.location.href = '/', 3800);
      return;
    }

    if (launchNotes.length) {
      const saved = parts.length ? `Project saved — rescheduled ${parts.join(' and ')}.` : 'Project saved.';
      showToast(`${saved} ${launchNotes.join(' ')}`, 'success', 7000);
      setTimeout(() => window.location.href = '/', 7300);
    } else if (parts.length) {
      showToast(`Project saved — rescheduled ${parts.join(' and ')}.`, 'success');
      setTimeout(() => window.location.href = '/', 3800);
    } else {
      showToast(isEditMode ? 'Project saved!' : 'Project created!', 'success');
      setTimeout(() => window.location.href = '/', (synced || archive) ? 3800 : 1500);
    }
  } catch (err) {
    console.error(err);
    showToast(err.message || 'An error occurred. Please try again.', 'error');
    submitBtn.disabled    = false;
    submitBtn.textContent = isEditMode ? 'Save Changes' : 'Create Project';
    if (submitBtnTop) { submitBtnTop.disabled = false; submitBtnTop.textContent = 'Save'; }
  }
}

function setFieldError(input, message) {
  input.classList.add('input-error');
  let errEl = input.parentElement.querySelector('.field-error');
  if (!errEl) {
    errEl           = document.createElement('span');
    errEl.className = 'field-error';
    input.parentElement.appendChild(errEl);
  }
  errEl.textContent = message;
  input.focus();
}

function clearFieldError(input) {
  input.classList.remove('input-error');
  const errEl = input.parentElement.querySelector('.field-error');
  if (errEl) errEl.remove();
}

function showToast(message, type = 'info', ms = 3500) {
  const toast       = document.getElementById('toast');
  toast.textContent = message;
  toast.className   = `toast toast-${type} show`;
  clearTimeout(showToast.timer);   // an earlier toast's timer must not hide this one
  showToast.timer = setTimeout(() => toast.classList.remove('show'), ms);
}


// ── Reveal (Printable Mystery only) ──────────────────────────────────────────
// The mystery in Reveal (reveal.frenikadevon.com) whose slug is this project's
// SAVED slug. The Access Code IS its host code, so a host has one code. Painted
// from api/reveal.php, which reads Reveal's database; nothing here is an input.
//
// The code only ever reaches Reveal from a button (Create in Reveal, Push) or a
// save the user confirmed (confirmRevealSync()), because changing it there locks
// out every host who unlocked with the old one. See config/reveal.php.
let revealState     = null;    // the last GET answer, or null before it lands
let revealRequested = false;
let savedRevealCode = '';      // the Access Code as loaded, normalised (an older code keeps saving)

/** A code the way Reveal compares it: capitals and digits only. Mirrors revealNormalizeCode(). */
function revealNormalizeCode(code) {
  return String(code ?? '').toUpperCase().replace(/[^A-Z0-9]/g, '');
}

/** A valid NEW host code: 6, 9 or 10 letters/digits. Mirrors revealCodeFormatOk(). */
function revealCodeFormatOk(normalized) {
  return /^([A-Z0-9]{6}|[A-Z0-9]{9,10})$/.test(normalized);
}

/** Ask Reveal once, for a saved Printable Mystery. Returns the promise, or nothing. */
function loadRevealLookup() {
  if (!puzzleLookupsArmed || !isEditMode || !projectId || revealRequested) return [];
  if (!isRevealType(getProductType())) return [];
  revealRequested = true;
  return [loadReveal(projectId)];
}

async function loadReveal(id) {
  try {
    revealState = await panelJson(await fetch(`/api/reveal.php?projectId=${id}`));
  } catch (err) {
    revealState = { applies: true, available: false, reason: err.message };
  }
  renderReveal();
  renderDodChecklist();   // the Reveal rows join the checklist once this lands
}

/** The DoD's `reveal` fact: the mystery's status, 'missing', or undefined (not asked). */
function revealDodValue() {
  if (!isRevealType(getProductType())) return undefined;
  if (!revealState || !revealState.applies || !revealState.available) return undefined;
  if (revealState.linked) return revealState.mystery.status;
  return revealState.slug ? 'missing' : undefined;
}

function renderReveal() {
  const isReveal = isRevealType(getProductType());
  document.getElementById('revealGroup').style.display    = isReveal ? '' : 'none';
  document.getElementById('revealNewCodeBtn').style.display = isReveal ? '' : 'none';
  document.getElementById('revealCodeHint').style.display  = isReveal ? '' : 'none';
  if (!isReveal) return;

  const statusEl  = document.getElementById('revealStatus');
  const hintEl    = document.getElementById('revealHint');
  const createBtn = document.getElementById('revealCreateBtn');
  const adminLink = document.getElementById('revealAdminLink');
  const facts     = document.getElementById('revealFacts');
  const drift     = document.getElementById('revealDriftActions');
  const rows      = document.getElementById('revealRows');

  const setStatus = (text, cls = '') => {
    statusEl.textContent = text;
    statusEl.className = 'puzzle-vault-status' + (cls ? ` ${cls}` : '');
  };
  const setHint = (text, cls = '') => {
    hintEl.textContent = text;
    hintEl.className = 'form-hint' + (cls ? ` ${cls}` : '');
  };
  createBtn.style.display = 'none';
  adminLink.style.display = 'none';
  facts.style.display     = 'none';
  drift.style.display     = 'none';
  rows.innerHTML          = '';

  if (!isEditMode) {
    setStatus('Not in Reveal yet.', 'is-muted');
    setHint('Save the project first; then Create in Reveal makes its mystery there.');
    return;
  }
  if (!revealState) {
    // Retyped into a Printable Mystery after the page loaded: ask now.
    if (!revealRequested) loadRevealLookup();
    setStatus('Checking Reveal…', 'is-muted');
    setHint('');
    return;
  }
  if (!revealState.applies) {
    setStatus('Not in Reveal yet.', 'is-muted');
    setHint('Save the project as a Printable Mystery first.');
    return;
  }
  if (!revealState.available) {
    setStatus('Reveal could not be checked.', 'is-warn');
    setHint(revealState.reason || '', 'is-warn');
    return;
  }
  if (!revealState.linked) {
    setStatus('Not in Reveal yet.', 'is-muted');
    if (!revealState.slug) { setHint(revealState.reason || ''); return; }
    createBtn.style.display = '';
    const unsaved = revealNormalizeCode(document.getElementById('accessCode').value) !== revealState.code
                 || document.getElementById('slug').value.trim() !== revealState.slug;
    const blocker = unsaved ? 'Save your changes to the Access Code and slug first.' : revealState.createBlocker;
    createBtn.disabled = !!blocker;
    setHint(blocker || `Creates a draft mystery in Reveal with this project's name, the slug "${revealState.slug}" `
      + `and the Access Code ${revealState.prettyCode}. Then import its script and clues in Reveal `
      + '(Import JSON, Update existing) with "code" left out of the file.', blocker ? 'is-warn' : '');
    return;
  }

  const m = revealState.mystery;
  const label = { draft: 'Draft', live: 'Live', retired: 'Retired' }[m.status] || m.status;
  setStatus(`${label} in Reveal: ${m.title}`, m.status === 'live' ? 'is-ok' : (m.status === 'retired' ? 'is-warn' : ''));
  adminLink.href = m.adminUrl;
  adminLink.style.display = '';
  facts.style.display = '';
  const codeEl = document.getElementById('revealHostCode');
  codeEl.textContent = m.prettyCode || '—';
  codeEl.classList.toggle('is-drift', !revealState.codeMatches);

  const addRow = (labelText, value, copyValue = value) => {
    const row = document.createElement('div');
    row.className = 'utm-row';
    const name = document.createElement('span');
    name.className = 'utm-channel';
    name.textContent = labelText;
    name.title = labelText;
    const val = document.createElement('span');
    val.className = 'utm-url';
    val.textContent = value;
    val.title = value;
    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm utm-copy';
    copy.textContent = 'Copy';
    copy.addEventListener('click', () => copyUtmLink(copyValue, copy));
    row.append(name, val, copy);
    rows.appendChild(row);
  };
  addRow('Host link', m.hostUrl);
  (revealState.puzzles || []).forEach(p => addRow(p.title, p.prettyCode));

  if (!revealState.codeMatches) {
    drift.style.display = '';
    setHint(revealState.code
      ? `Reveal's host code is ${m.prettyCode}, but this project's Access Code is ${revealState.prettyCode}. Hosts type Reveal's.`
      : `This project has no Access Code; Reveal's host code is ${m.prettyCode}.`, 'is-warn');
    document.getElementById('revealPushCodeBtn').disabled = !revealState.code || !revealCodeFormatOk(revealState.code);
  } else if (m.status !== 'live') {
    setHint('Put it live in Reveal\'s admin once the script and clues are imported: Done needs it live.');
  } else {
    setHint((revealState.puzzles || []).length ? '' : 'This mystery has no puzzles.', 'is-muted');
  }
}

/** The warning a code change in Reveal deserves. */
function revealLockoutWarning(from, to, live) {
  return `Change the Reveal host code from ${from} to ${to}?\n\n`
    + `Every host who already unlocked with ${from} will be locked out until they enter ${to}.`
    + (live ? `\n\nThis mystery is LIVE: buyers may have ${from} printed in their game files.` : '');
}

async function revealPost(body) {
  const res = await fetch('/api/reveal.php', {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ projectId, ...body }),
  });
  return panelJson(res);
}

async function revealNewCode() {
  const btn = document.getElementById('revealNewCodeBtn');
  btn.disabled = true;
  try {
    const data = await panelJson(await fetch(`/api/reveal.php?action=newcode&projectId=${projectId || 0}`));
    const input = document.getElementById('accessCode');
    input.value = data.prettyCode;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    renderReveal();
    showToast(`New code ${data.prettyCode}. Save to keep it.`, 'success');
  } catch (err) {
    showToast(`No new code: ${err.message}`, 'error');
  } finally {
    btn.disabled = false;
  }
}

async function revealCreate() {
  const btn = document.getElementById('revealCreateBtn');
  btn.disabled = true;
  try {
    const data = await revealPost({ action: 'create' });
    revealState = { ...revealState, linked: true, mystery: data.mystery, puzzles: data.puzzles || [], codeMatches: true };
    showToast('Created as a draft in Reveal.', 'success');
  } catch (err) {
    showToast(`Not created in Reveal: ${err.message}`, 'error');
    btn.disabled = false;
  }
  renderReveal();
  renderDodChecklist();
}

async function revealPushCode() {
  const m = revealState.mystery;
  if (!await askConfirm(revealLockoutWarning(m.prettyCode, revealState.prettyCode, m.status === 'live'),
                        { title: 'Push the code to Reveal?', ok: 'Push to Reveal', danger: m.status === 'live' })) return;
  try {
    await revealPost({ action: 'push', code: true });
    showToast(`Reveal's host code is now ${revealState.prettyCode}.`, 'success');
  } catch (err) {
    showToast(`Reveal not updated: ${err.message}`, 'error');
  }
  revealRequested = false;
  revealState = null;
  renderReveal();
}

async function revealAdoptCode() {
  const m = revealState.mystery;
  if (!await askConfirm(`Set this project's Access Code to Reveal's code, ${m.prettyCode}? It is saved straight away.`,
                        { title: 'Use Reveal’s code?', ok: 'Use Reveal’s code' })) return;
  try {
    const data = await revealPost({ action: 'adopt' });
    document.getElementById('accessCode').value = data.accessCode;
    savedRevealCode = revealNormalizeCode(data.accessCode);
    showToast(`Access Code is now ${data.accessCode}.`, 'success');
  } catch (err) {
    showToast(`Access Code not changed: ${err.message}`, 'error');
  }
  revealRequested = false;
  revealState = null;
  renderReveal();
}

/**
 * Before a save: what to send to Reveal afterwards, or false to stop the save.
 * Asked only when this edit changed something Reveal holds:
 *   - the Access Code: confirm the lock-out; Cancel saves here only, and the
 *     panel then shows the two codes differ;
 *   - the slug, which is the link itself: OK renames it in Reveal too, Cancel
 *     stops the save, since saving alone would quietly unlink the two.
 */
async function confirmRevealSync() {
  const plan = { code: false, slug: false, fromSlug: '' };
  if (!isRevealType(getProductType()) || !revealState?.available || !revealState.linked) return plan;

  const m        = revealState.mystery;
  const typed    = revealNormalizeCode(document.getElementById('accessCode').value);
  const newSlug  = document.getElementById('slug').value.trim();
  plan.fromSlug  = revealState.slug;

  if (newSlug && newSlug !== revealState.slug) {
    if (!await askConfirm(`Reveal finds this mystery by its slug. Rename it in Reveal from "${revealState.slug}" to "${newSlug}" too?\n\n`
               + 'Rename and save saves and renames it there. Stop the save keeps everything as it was.',
               { title: 'Rename it in Reveal?', ok: 'Rename and save', cancel: 'Stop the save' })) return false;
    plan.slug = true;
  }
  if (typed && typed !== revealState.code && typed !== m.code && revealCodeFormatOk(typed)) {
    plan.code = await askConfirm(revealLockoutWarning(m.prettyCode, typed, m.status === 'live'),
      { title: 'Change the code in Reveal too?', ok: 'Change it in Reveal', cancel: 'Save here only', danger: m.status === 'live' });
  }
  return plan;
}

/** After a good save: carry out confirmRevealSync()'s plan. Never throws; returns true when it said something. */
async function syncReveal(plan) {
  if (!plan || (!plan.code && !plan.slug)) return false;
  try {
    const data = await revealPost({ action: 'push', code: plan.code, slug: plan.slug, fromSlug: plan.fromSlug });
    const what = [data.codeChanged ? 'host code' : '', data.slugChanged ? 'slug' : ''].filter(Boolean).join(' and ');
    if (what) showToast(`Reveal's ${what} updated.`, 'success');
  } catch (err) {
    showToast(`Saved here, but Reveal was not updated: ${err.message}`, 'error');
  }
  return true;
}

document.addEventListener('DOMContentLoaded', () => {
  document.getElementById('revealNewCodeBtn').addEventListener('click', revealNewCode);
  document.getElementById('revealCreateBtn').addEventListener('click', revealCreate);
  document.getElementById('revealPushCodeBtn').addEventListener('click', revealPushCode);
  document.getElementById('revealAdoptCodeBtn').addEventListener('click', revealAdoptCode);
  // The Create button waits for a saved code and slug, so it follows the typing.
  ['accessCode', 'slug'].forEach(id =>
    document.getElementById(id).addEventListener('input', () => { if (revealState && !revealState.linked) renderReveal(); }));
});


// ── Pretty listing links ─────────────────────────────────────────────────────
// A short, slug-shaped link that 302s to the real Etsy / Patreon listing:
//
//     https://frenikadevon.com/go/etsy/the-code-isnt-4837
//
// The redirect target is whatever URL is stored in the field beside the button,
// verbatim — every tracking parameter Etsy or Patreon hangs off it still
// travels along, so the pretty link behaves exactly like the long one.
//
// Channel -> the input holding that channel's real URL. Mirrors
// PRETTY_LINK_CHANNELS in config/pretty-links.php; adding a channel means
// touching both, the same way PRODUCT_LABELS mirrors the type list.
const PRETTY_LINK_FIELDS = {
  etsy:    { input: 'listing',        button: 'copyEtsyPrettyBtn',    hint: 'etsyPrettyHint',    label: 'Etsy' },
  patreon: { input: 'patreonListing', button: 'copyPatreonPrettyBtn', hint: 'patreonPrettyHint', label: 'Patreon' },
};

// What the SERVER currently has. The redirector looks a project up by its saved
// slug and reads its saved listing, so a link built from unsaved edits would be
// a link that 404s. Seeded from the loaded project; a save navigates back to
// the grid, so there is nothing to refresh afterwards. On a new project these
// stay empty and the buttons stay off.
let savedSlug     = '';
let savedListings = { etsy: '', patreon: '' };
let savedShortBlurb = '';   // the Quick Card text the server holds (sql/039)
let savedSpecialLink = '';  // a special project's Special Page, when it is a real link
let savedStoreLink   = '';  // the first saved eCommerce Platforms row with a link (the Quick Card's link)

/** The pretty URL for a channel, or '' when the saved state can't support one. */
function prettyLinkFor(channel) {
  const base = (window.PRETTY_LINK_BASE || '').replace(/\/+$/, '');
  if (!base || !savedSlug) return '';
  return `${base}/${channel}/${encodeURIComponent(savedSlug)}`;
}

/**
 * Enable each Copy button only when its link would actually resolve, and say
 * why in the hint when it wouldn't. A disabled button with no explanation is
 * the thing people file bugs about.
 */
function renderPrettyLinks() {
  Object.entries(PRETTY_LINK_FIELDS).forEach(([channel, f]) => {
    const button = document.getElementById(f.button);
    const hint   = document.getElementById(f.hint);
    if (!button || !hint) return;

    const url     = prettyLinkFor(channel);
    const stored  = savedListings[channel] || '';
    const typed   = document.getElementById(f.input).value.trim();
    const enabled = url !== '' && stored !== '';

    button.disabled = !enabled;
    button.title    = enabled ? `Copy pretty link — ${url}` : '';

    if (enabled) {
      hint.textContent = url;
      hint.className   = 'pretty-link-hint';
      // Typed but not yet saved: the link works, it just still points at the
      // URL the server has. Better to say so than to silently hand out a link
      // to the old listing.
      if (typed !== stored) {
        hint.textContent = `${url} — redirects to the SAVED listing; save to update it.`;
        hint.className   = 'pretty-link-hint is-stale';
      }
    } else if (!isEditMode) {
      hint.textContent = 'Save the project first — the pretty link is built from its slug.';
      hint.className   = 'pretty-link-hint is-muted';
    } else if (!savedSlug) {
      hint.textContent = 'Add a slug and save — the pretty link is built from it.';
      hint.className   = 'pretty-link-hint is-muted';
    } else {
      hint.textContent = `Save a ${f.label} listing URL to get a pretty link.`;
      hint.className   = 'pretty-link-hint is-muted';
    }
  });
}

/** Record what the server now holds, then repaint. */
function setSavedListingState(slug, details) {
  savedSlug     = (slug || '').trim();
  savedListings = {
    etsy:    (details?.listing        ?? '').trim(),
    patreon: (details?.patreonListing ?? '').trim(),
  };
  savedShortBlurb = (details?.shortBlurb ?? '').trim();
  // Same test as api/hello-quick-cards.php: an http(s) URL or a /path on the site.
  const page = (details?.specialPage ?? '').trim();
  savedSpecialLink = Number(details?.isSpecial) && /^(https?:\/\/\S+|\/[^/\s]\S*)$/i.test(page) ? page : '';
  renderPrettyLinks();
}

// ── "Open this link" buttons ─────────────────────────────────────────────────
// A globe beside the four fields that hold a real destination, so a link can be
// followed without selecting and copying the URL out of a text input.
//
// Every one of these fields is declared "link or notes" free text — the
// placeholders say so, and api/listing-link.php already refuses a non-http
// value for exactly this reason. So the button is enabled ONLY when the value
// parses as http(s), and says why when it doesn't. Opening "ask Ashley for the
// folder" would do nothing useful, and window.open on a javascript: value is a
// hole, not a feature.
//
// mockUps is deliberately not in this list: it usually holds a folder NAME
// rather than a URL (there is a directory picker beside it), so the button
// would be off almost always.

const OPEN_LINK_FIELDS = {
  landingPage:    { button: 'openLandingBtn', label: 'landing page' },
  canva:          { button: 'openCanvaBtn',   label: 'Canva' },
  dropbox:        { button: 'openDropboxBtn', label: 'Dropbox' },
  listing:        { button: 'openEtsyBtn',    label: 'Etsy listing' },
  patreonListing: { button: 'openPatreonBtn', label: 'Patreon listing' },
  specialPage:    { button: 'openSpecialBtn',  label: 'Special page' },
  expansionLink:  { button: 'openExpansionBtn', label: 'Expansion pack' },
  hostPackLink:   { button: 'openHostPackBtn',  label: 'Host pack' },
  addOnLink:      { button: 'openAddOnBtn',     label: 'Add-on' },
};

/** The value as an openable URL, or '' when it isn't one. */
function openableUrl(value) {
  const raw = (value || '').trim();
  if (raw === '') return '';
  try {
    const url = new URL(raw);
    // Scheme-checked, not just parseable: `new URL` happily accepts
    // "javascript:alert(1)" and this value goes to window.open().
    return (url.protocol === 'http:' || url.protocol === 'https:') ? url.href : '';
  } catch (err) {
    return '';
  }
}

/** Enable each globe only when its field holds a URL, and say so in the title. */
function renderOpenLinks() {
  Object.entries(OPEN_LINK_FIELDS).forEach(([inputId, f]) => {
    const input  = document.getElementById(inputId);
    const button = document.getElementById(f.button);
    if (!input || !button) return;

    const url = openableUrl(input.value);
    setOpenLink(button, url);
    button.title    = url !== ''
      ? `Open ${url}`
      // No indefinite article: the labels are a mix of consonant and vowel
      // starts ("Canva", "Expansion pack"), and "a Expansion pack" is the kind
      // of thing that reads as a bug in everything else too.
      : (input.value.trim() === ''
          ? `No ${f.label} link to open yet`
          : `That ${f.label} value isn’t a link, so there’s nothing to open`);
  });
}

/**
 * Point one 🌐 at a URL, or switch it off ('' = off).
 *
 * The globes are real links (<a target="_blank" rel="noopener noreferrer">),
 * not buttons that open a window from script: Safari's pop-up blocker treats
 * window.open() AND a script-clicked link as pop-ups and drops both without a
 * word, so the globe did nothing there (2026-12-11, twice). A person clicking
 * an actual link is never blocked, and it opens in a new tab. noopener keeps
 * the opened page away from this one, which may hold unsaved edits.
 */
function setOpenLink(link, url) {
  if (!link) return;
  if (url) {
    link.href = url;
    link.removeAttribute('aria-disabled');
    link.removeAttribute('tabindex');
  } else {
    link.removeAttribute('href');
    link.setAttribute('aria-disabled', 'true');
    link.setAttribute('tabindex', '-1');
  }
}

// ── Landing page + UTM campaign links ────────────────────────────────────────
// Two buttons under the Landing Page field, and the list of generated links.
// "Create Landing Page" uploads the Landing Page JSON to api/landing-page.php,
// which creates the page on frenikadevon.com and generates this project's
// campaign links in one round trip. "Create UTM Links" covers the case where
// the page already exists (created by hand, or before this feature) but the
// links don't.

let utmLinks = [];   // the project's current links, as returned by the API

// The landing page this project has when it is NOT a puzzle. Puzzles pin the
// shared shelf URL into the (hidden) input, so switching the type back has to
// restore what was actually there rather than leaving the puzzles URL behind.
// Seeded from the loaded project and kept current as the field is typed in.
let savedLandingPage = '';

/**
 * Show whichever of the two buttons applies, and the panel when there are
 * links. Called after every state change so the three states can't disagree.
 */
function renderLandingActions() {
  const hasLanding = document.getElementById('landingPage').value.trim() !== '';
  const hasLinks   = utmLinks.length > 0;

  const createBtn = document.getElementById('createLandingBtn');
  const utmBtn    = document.getElementById('createUtmBtn');
  const hint      = document.getElementById('landingActionsHint');
  const panel     = document.getElementById('utmPanel');

  // PUZZLES DON'T GET A LANDING PAGE. An elimination puzzle ships as a printable
  // PDF and its public front door is the Verify page in the Puzzle Vault,
  // reached by the puzzle code — there is no frenikadevon /<slug> page to
  // create, which is also why the Definition of Done drops the requirement for
  // these types (dodReviewMissing() in config/dod.php).
  //
  // The button goes, not the field: a puzzle that already HAS a URL saved keeps
  // it, and its campaign links keep working. Offering to create a second page
  // for something that shouldn't have one is the only part that's wrong.
  //
  // A PUZZLE BOOK is the same arrangement one section down: a card on the
  // Puzzle Book Shelf of the same page (PUZZLE_BOOK_PAGE). It is treated as a
  // puzzle everywhere below, with its own pinned page.
  const isBook   = isPuzzleBookType(getProductType());
  const isPuzzle = isPuzzleType(getProductType()) || isBook;

  // AN ESCAPE ROOM HAS A ROOM PAGE INSTEAD. Same column (Projects.landingPage),
  // same job — where the product is sold from — so the UTM links below work for
  // it unchanged. What it does NOT get is Create Landing Page: that builds a
  // frenikadevon coming-soon page from a skill's Landing Page JSON, which no
  // room has. The field is required for every room (docs/DOD-Escape-Room.md).
  // Calculator and Licence (the own_site profile) work the same way; their
  // front door is called the Product Page.
  const isRoom = isEscapeRoomForm();
  const roomWord = isRoomProfileForm() ? 'Room Page' : 'Product Page';
  document.getElementById('landingPageLabel').textContent = isRoom ? roomWord : 'Landing Page';
  document.getElementById('landingPage').placeholder      = isRoom ? 'https://example.com/your-product'
                                                                    : 'https://example.com/landing';

  // Every puzzle shares ONE landing page, so there is nothing per-project to
  // type or create: the field is replaced by the shelf row, and the value is
  // pinned here as well as server-side in api/details.php. Pinning it in the
  // DOM matters — in edit mode the form saves details first and THEN the
  // project, so an empty hidden input would overwrite what the server just set.
  const field   = document.getElementById('landingPageField');
  const shelf   = document.getElementById('puzzleShelf');
  const landing = document.getElementById('landingPage');
  // A printable has no landing page at all: the field goes while empty (see
  // hiddenForPrintables()) and nothing is offered to create one. Nor does a
  // digital product (hiddenForDigital()).
  const isPrintables = isPrintablesType(canonicalProductType(getProductType()));
  const isDigital    = isDigitalType(canonicalProductType(getProductType()));
  field.style.display = (isPuzzle || hiddenForPrintables('landingPage') || hiddenForDigital('landingPage'))
    ? 'none' : '';
  // The shelf row also shows for the Simply Creative Puzzles product line
  // (SHELF_PRODUCT_LINES), but only a puzzle TYPE replaces the landing page with
  // it: another kind of product keeps its own page and just gets the + as well.
  const lineShelf = productLineShelf() === 'puzzle';
  // AN ONLINE PUZZLE'S SHELF IS THE PUZZLE DESK (isDeskType() in js/dod.js):
  // it gets the Desk row instead of the Puzzle Shelf, and its pinned landing
  // page is the Desk — never /puzzles, where it is not sold.
  // Its card on /puzzles goes in the Puzzle Desk section (shelf "desk"), on
  // the same shelf row.
  const isDesk = isDeskType(getProductType());
  shelf.style.display = (isPuzzle || lineShelf) ? '' : 'none';
  if (lineShelf && !isPuzzle) renderPuzzleShelf();

  const pinnedPage = isDesk ? window.PUZZLE_DESK_PAGE : (isBook ? window.PUZZLE_BOOK_PAGE : window.PUZZLE_LANDING_PAGE);
  const pinnedAny  = [window.PUZZLE_LANDING_PAGE, window.PUZZLE_DESK_PAGE, window.PUZZLE_BOOK_PAGE];
  // The row is one element for both shelves; its label says which.
  document.getElementById('puzzleShelfLabel').textContent = isBook ? 'Puzzle Book Shelf' : (isDesk ? 'Puzzle Desk' : 'Puzzle Shelf');
  if (isPuzzle && pinnedPage) {
    landing.value = pinnedPage;   // also switches puzzle ↔ book
    renderPuzzleShelf();
  } else if (!isPuzzle && pinnedAny.includes(landing.value)
             && !pinnedAny.includes(savedLandingPage)) {
    // Switched away from a puzzle: put back what the project really had, or a
    // blank. Skipped when the project genuinely has the shelf URL saved.
    landing.value = savedLandingPage;
  }

  // Re-read: the line above may have just filled it in.
  const landingNow = document.getElementById('landingPage').value.trim() !== '';

  // A puzzle's links are built when its card lands on the shelf, not on save —
  // before that they would point at a shelf the product isn't on. So the button
  // is offered only once it IS listed (and covers a puzzle that was listed
  // before that became automatic).
  const shelfListed = !!(shelfState && shelfState.listed);

  createBtn.style.display = (landingNow || isPuzzle || isRoom || isPrintables || isDigital) ? 'none' : '';
  utmBtn.style.display    = (landingNow && !hasLinks && (!isPuzzle || shelfListed)) ? '' : 'none';
  panel.style.display     = hasLinks ? '' : 'none';

  // A landing page belongs to a saved project: the API needs its ID, and the
  // page URL comes from its slug. Rather than silently saving a half-filled
  // form as a side effect, say so.
  const needsSave = !isEditMode;
  createBtn.disabled = needsSave;
  utmBtn.disabled    = needsSave;

  if (isPuzzle || isPrintables || isDigital) {
    // The shelf row carries its own hint; two explanations stacked under one
    // field is noise. A printable or digital product owes no landing page, so
    // there is nothing to say.
    hint.style.display = 'none';
  } else if (isRoom) {
    // Nothing is created from a room page, so the only thing worth saying is
    // that it is owed.
    hint.textContent   = 'Required for every escape room before it can move to Review.';
    hint.style.display = hasLanding ? 'none' : '';
  } else if (needsSave && !hasLanding) {
    hint.textContent   = 'Save the project first — the landing page is created from its slug.';
    hint.style.display = '';
  } else {
    hint.style.display = 'none';
  }
}

/** Load the project's existing links (edit mode only). */
async function loadUtmLinks(id) {
  try {
    const res  = await fetch(`/api/utm-links.php?projectId=${id}`);
    const data = await res.json();
    // Non-blocking, but log why: a missing table looks the same as no links.
    if (!res.ok) throw new Error(data.error || 'Failed to load UTM links');
    utmLinks = Array.isArray(data.links) ? data.links : [];
  } catch (err) {
    console.error(err);
    utmLinks = [];   // no links is a valid state; never block the form on this
  }
  renderUtmLinks();
  renderLandingActions();
}

/** Paint the link rows. Each row is channel + URL + its own Copy button. */
function renderUtmLinks() {
  const list = document.getElementById('utmList');
  list.innerHTML = '';

  utmLinks.forEach(link => {
    const row = document.createElement('div');
    row.className = 'utm-row';

    const channel = document.createElement('span');
    channel.className = 'utm-channel';
    channel.textContent = link.channel;

    const url = document.createElement('span');
    url.className = 'utm-url';
    url.textContent = link.url;
    url.title = link.url;

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm utm-copy';
    copy.textContent = 'Copy';
    copy.addEventListener('click', () => copyUtmLink(link.url, copy));

    row.append(channel, url, copy);
    list.appendChild(row);
  });
}

/** Copy one link, with a brief in-button confirmation. */
async function copyUtmLink(url, button) {
  // Captured before anything changes it: reading it inside the callback would
  // pick up "Copied" on a quick second click and latch the label there.
  const original = button.dataset.label || button.textContent;
  button.dataset.label = original;

  // An icon button opts into a one-glyph confirmation via data-copied-label,
  // so the pretty-link buttons don't jump from 📋 to the word "Copied".
  const copiedLabel = button.dataset.copiedLabel || 'Copied';

  const confirm = () => {
    button.textContent = copiedLabel;
    button.classList.add('is-copied');
    clearTimeout(button._copyTimer);
    button._copyTimer = setTimeout(() => {
      button.textContent = original;
      button.classList.remove('is-copied');
    }, 1500);
  };

  try {
    // navigator.clipboard needs a secure context; over plain http on a LAN it
    // throws, so fall back to the old selection trick rather than failing.
    await navigator.clipboard.writeText(url);
    confirm();
  } catch (err) {
    const ta = document.createElement('textarea');
    ta.value = url;
    ta.style.position = 'fixed';
    ta.style.opacity  = '0';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
      confirm();
    } catch (e2) {
      showToast('Could not copy — select the link and copy it manually.', 'error');
    }
    document.body.removeChild(ta);
  }
}

/** Generate (or rebuild) the links for the current landing page. */
async function createUtmLinks(button) {
  const original = button.textContent;
  button.disabled = true;
  button.textContent = 'Generating...';

  try {
    const res  = await fetch(`/api/utm-links.php?projectId=${projectId}`, { method: 'POST' });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Failed to generate UTM links');

    utmLinks = Array.isArray(data.links) ? data.links : [];
    renderUtmLinks();
    renderLandingActions();
    showToast(`Generated ${data.generated} campaign link${data.generated === 1 ? '' : 's'}.`, 'success');
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  } finally {
    button.disabled = false;
    button.textContent = original;
  }
}

// ── The Create Landing Page dialog ───────────────────────────────────────────

function openLandingModal() {
  document.getElementById('landingJsonInput').value = '';
  document.getElementById('landingFileInput').value = '';
  setLandingMsg('');

  const slug = document.getElementById('slug').value.trim();
  document.getElementById('landingSlugPreview').textContent = slug ? `/${slug}` : '/your-slug';

  document.getElementById('landingModal').style.display = 'flex';
  document.getElementById('landingJsonInput').focus();
}

function closeLandingModal() {
  document.getElementById('landingModal').style.display = 'none';
}

function setLandingMsg(text, kind = '') {
  const el = document.getElementById('landingModalMsg');
  el.textContent = text;
  el.className   = `landing-modal-msg${kind ? ' ' + kind : ''}`;
}

/** Upload the JSON, create the page, then adopt the URL and links it returns. */
async function submitLandingPage() {
  const raw = document.getElementById('landingJsonInput').value.trim();
  if (!raw) {
    setLandingMsg('Paste the landing-page JSON, or choose a .json file.', 'is-error');
    return;
  }

  // Parse here so a malformed file fails instantly, before any network call.
  let page;
  try {
    page = JSON.parse(raw);
  } catch (err) {
    setLandingMsg(`That isn't valid JSON: ${err.message}`, 'is-error');
    return;
  }
  if (!page || typeof page !== 'object' || Array.isArray(page)) {
    setLandingMsg('The JSON must be a single object describing one landing page.', 'is-error');
    return;
  }

  const btn = document.getElementById('landingSubmitBtn');
  btn.disabled = true;
  btn.textContent = 'Creating...';
  setLandingMsg('Creating the page on frenikadevon.com…');

  try {
    const res = await fetch('/api/landing-page.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, page }),
    });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to create the landing page');

    document.getElementById('landingPage').value = data.url;
    renderOpenLinks();
    utmLinks = Array.isArray(data.links) ? data.links : [];
    renderUtmLinks();
    renderLandingActions();
    // Landing page is a Definition of Done item, so the checklist must repaint.
    renderDodChecklist();

    closeLandingModal();
    if (data.image && !data.image.ok) {
      showToast(`Landing page created at ${data.url}, but the project’s image was not sent: ${data.image.error}. Save the project to retry.`, 'error');
    } else {
      const picture = ['updated', 'same'].includes(data.image?.image) ? ' It shows this project’s image.' : '';
      showToast(`Landing page created at ${data.url} — ${data.generated} campaign links ready.${picture}`, 'success');
    }
  } catch (err) {
    console.error(err);
    setLandingMsg(err.message, 'is-error');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Create Page';
  }
}

/** Read a chosen .json file into the textarea. */
function readLandingFile(file) {
  if (!file) return;
  const reader = new FileReader();
  reader.onload = () => {
    document.getElementById('landingJsonInput').value = String(reader.result || '');
    setLandingMsg(`Loaded ${file.name}. Review it, then Create Page.`);
  };
  reader.onerror = () => setLandingMsg('Could not read that file.', 'is-error');
  reader.readAsText(file);
}

// ── Puzzle Vault ─────────────────────────────────────────────────────────────
// The vault is the Puzzles app (puzzles.frenikadevon.com) and its own database.
// A project and a puzzle are matched by the PUZZLE CODE — Details.accessCode
// here, projects.code there — so everything below hangs off that one value.
//
// Like the pretty listing links, this panel reads SAVED state, not what is
// typed: the vault was asked about the code the server has, and the QR endpoint
// re-reads that same stored code. Painting typed-but-unsaved values here would
// promise a match nobody has checked and a QR symbol nobody can scan. When the
// two differ the panel says so rather than quietly showing the old one.

let vaultState       = null;   // the last api/puzzle-vault.php answer, or null
let savedPuzzleCode  = '';     // Details.accessCode as the SERVER has it
let vaultLoaded      = false;  // has the lookup finished? (see renderPuzzleVault)
let vaultLookupFailed = false; // did the lookup itself fail? (≠ "the vault said no")

/**
 * Is this project's puzzle fully in the vault? true / false / undefined.
 *
 * The client half of puzzleVaultComplete() in lib/puzzle-vault.php, read off
 * the panel this page has already loaded rather than by asking again. UNDEFINED
 * means "not asked" and never blocks the checklist — which covers the lookup
 * not having finished, the vault being unreachable, and a project with no code
 * saved yet. Only a vault that answered, about a code it knows, can say no.
 *
 * "Fully" is the same three things the server checks: the puzzle exists, it has
 * a completion code, and it has at least one hint. That last one is the gap the
 * Create-in-Vault button leaves by design — hints only ever arrive with the
 * skill's Project Data.json.
 */
function puzzleVaultCompleteState() {
  if (!vaultLoaded || vaultLookupFailed) return undefined;
  if (!vaultState || vaultState.vaultAvailable === false) return undefined;
  if (!savedPuzzleCode) return undefined;

  if (!vaultState.linked || !vaultState.puzzle) return false;
  const puzzle = vaultState.puzzle;
  return (puzzle.hints ?? 0) > 0 && String(puzzle.solutionCode || '').trim() !== '';
}

/** Load this project's vault state (edit mode only). Never blocks the form. */
async function loadPuzzleVault(id) {
  try {
    const res  = await fetch(`/api/puzzle-vault.php?projectId=${id}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    vaultState        = data;
    savedPuzzleCode   = data.code || '';
    vaultLookupFailed = false;

    // The server adopts the vault's answer into an empty Details.solutionCode
    // on this very read (api/puzzle-vault.php). Mirror it into the input, or
    // the next save would post the empty box straight back over it — the same
    // rule submitPuzzle() follows after Create Puzzle writes both codes.
    if (data.adoptedSolutionCode && data.solutionCode) {
      document.getElementById('solutionCode').value = data.solutionCode;
    }
  } catch (err) {
    // A vault we can't ask about is not a broken form — but it is also not a
    // project with no puzzle code. We don't know the code, so we can't offer
    // Create Puzzle (the server would refuse it) and we must not imply there
    // is nothing there. Say what actually happened.
    console.error('Failed to load the Puzzle Vault', err);
    vaultState        = null;
    savedPuzzleCode   = '';
    vaultLookupFailed = true;
  }
  vaultLoaded = true;
  renderPuzzleVault();
  // The vault is one of the Review rows for an elimination puzzle, and it lands
  // after the first paint — so the checklist has to be told.
  renderDodChecklist();
}

/**
 * Show or hide the Puzzle Code + Solution Code inputs.
 *
 * Hidden once the vault reports a matched puzzle, because the panel then shows
 * both values read-only beside the puzzle they open. Showing them again is NOT
 * "force visible": the Solution Code field is type-gated by applyProductType()
 * (puzzle types, or any type with a value already saved), so this re-applies
 * that rule rather than overriding it — otherwise unlinking a project would
 * leave a Solution Code field on an Online Mystery.
 *
 * The inputs stay in the DOM either way. handleSubmit() and collectDodValues()
 * both read them, and a hidden field still round-trips its value on save.
 */
function setCodeFieldsHidden(hidden) {
  const accessGroup   = document.getElementById('accessCodeGroup');
  const solutionGroup = document.getElementById('solutionCodeGroup');
  const linkGroup     = document.getElementById('sequenceLinkGroup');
  if (!accessGroup || !solutionGroup || !linkGroup) return;

  if (hidden) {
    accessGroup.style.display   = 'none';
    solutionGroup.style.display = 'none';
    // The Puzzle URL goes too: the vault panel's globe hands out the real
    // share links, one per platform and correctly tagged, which is strictly
    // better than whatever single URL was typed here by hand.
    linkGroup.style.display     = 'none';
    return;
  }

  // An Escape Room has no access code and no sequence link — but an empty field
  // only; a saved value stays visible so it can be cleared (see
  // hiddenForEscapeRoom()). Applied here rather than in applyProductType()
  // because renderPuzzleVault() calls this on every repaint.
  // Printables and digital products have neither, under the same rule
  // (hiddenForPrintables() / hiddenForDigital()).
  const hideAccess = hiddenForEscapeRoom('accessCode')   || hiddenForPrintables('accessCode') || hiddenForBook('accessCode')
                  || hiddenForDigital('accessCode');
  const hideLink   = hiddenForEscapeRoom('sequenceLink') || hiddenForPrintables('sequenceLink') || hiddenForBook('sequenceLink')
                  || hiddenForDigital('sequenceLink');
  accessGroup.style.display = hideAccess ? 'none' : '';
  linkGroup.style.display   = hideLink   ? 'none' : '';
  const type = getProductType();
  const show = isPuzzleType(type) || document.getElementById('solutionCode').value.trim() !== '';
  solutionGroup.style.display = show ? '' : 'none';
}

/** Should the panel be on screen at all? */
function showPuzzleVault(type) {
  // Puzzle types always; plus any project that HAS a puzzle in the vault, so
  // retyping a project can never hide a real puzzle it still owns. Same
  // reasoning as applyProductType() keeping a saved solution code visible.
  // An Online Puzzle never shows it: it is played on the Puzzle Desk, and the
  // Desk row (renderDeskRow()) is its panel.
  if (isDeskOnlyType(type)) return false;
  return isPuzzleType(type) || !!(vaultState && vaultState.linked);
}

/**
 * Paint the panel: the two codes, the vault's verdict, and whichever single
 * action applies. Called after every state change so the parts can't disagree.
 */
function renderPuzzleVault() {
  const group = document.getElementById('puzzleVaultGroup');
  const type  = getProductType();

  // Default the code fields back on every repaint; only the "matched puzzle"
  // branch below turns them off. Done BEFORE the early return, or switching a
  // linked puzzle to another type would leave its fields hidden with no panel
  // left to show the values.
  setCodeFieldsHidden(false);
  // An Online Puzzle's own panel (the Puzzle Desk) decides instead, and may
  // hide the code fields once its case is linked.
  renderDeskRow();

  group.style.display = showPuzzleVault(type) ? '' : 'none';
  if (group.style.display === 'none') return;

  const statusEl  = document.getElementById('puzzleVaultStatus');
  const hintEl    = document.getElementById('puzzleVaultHint');
  const createBtn = document.getElementById('createPuzzleBtn');
  const linkBtn   = document.getElementById('puzzleLinkBtn');
  const linksBtn  = document.getElementById('puzzleLinksBtn');
  const hintsFact = document.getElementById('vaultHintsFact');

  const typedCode     = document.getElementById('accessCode').value.trim().toUpperCase();
  const typedSolution = document.getElementById('solutionCode').value.trim().toUpperCase();

  document.getElementById('vaultPuzzleCode').textContent   = savedPuzzleCode || '—';
  const solutionEl = document.getElementById('vaultSolutionCode');
  solutionEl.textContent = (vaultState?.solutionCode || '') || '—';
  solutionEl.classList.remove('is-drift');   // re-added below only if they disagree
  solutionEl.removeAttribute('title');
  hintsFact.style.display = '';

  const setHint = (text, cls = 'form-hint') => {
    hintEl.textContent = text;
    hintEl.className   = cls;
  };
  const setStatus = (text, cls) => {
    statusEl.textContent = text;
    statusEl.className   = `puzzle-vault-status${cls ? ' ' + cls : ''}`;
  };

  // The lookup is still in flight. Without this the panel would spend that
  // moment claiming there is no puzzle code and offering to create one, which
  // is the wrong thing to flash at somebody who has a perfectly good puzzle.
  if (isEditMode && !vaultLoaded) {
    hintsFact.style.display = 'none';
    setStatus('Checking the vault…', 'is-muted');
    createBtn.style.display = 'none';
    linkBtn.style.display   = 'none';
    linksBtn.style.display  = 'none';
    setHint('');
    return;
  }

  // The lookup didn't come back at all (endpoint down, project gone, network).
  // Distinct from "the vault has no such puzzle": there we know the code, here
  // we don't, so neither action is offerable.
  if (isEditMode && vaultLookupFailed) {
    hintsFact.style.display = 'none';
    setStatus('Could not check the vault', 'is-warn');
    createBtn.style.display = 'none';
    linkBtn.style.display   = 'none';
    linksBtn.style.display  = 'none';
    setHint('Reload the page to try again — this project’s puzzle code could not be read.', 'form-hint is-warn');
    return;
  }

  // A new project has no id, so there is nothing to look up and nothing to
  // attach a puzzle to. Say that instead of offering a button that can't work —
  // the same rule the landing-page actions follow.
  if (!isEditMode) {
    hintsFact.style.display = 'none';
    setStatus('Not saved yet', 'is-muted');
    createBtn.style.display = '';
    createBtn.disabled      = true;
    linkBtn.style.display   = 'none';
    linksBtn.style.display  = 'none';
    setHint('Save the project first — a puzzle is created against a saved project.', 'form-hint is-muted');
    return;
  }

  // ── No code on the server ─────────────────────────────────────────────────
  if (!savedPuzzleCode) {
    hintsFact.style.display = 'none';
    linksBtn.style.display  = 'none';

    if (typedCode) {
      // A code is being TYPED, and this is the one place the panel reads an
      // unsaved value — it has to. "That code already belongs to another
      // project" is only useful before the save; after it, the wrong puzzle is
      // already claimed. api/puzzle-link.php answers the question without
      // changing anything, and the button below carries out whatever it said.
      createBtn.style.display = 'none';
      paintTypedCode(typedCode, setStatus, setHint, linkBtn, hintsFact);
      return;
    }

    setStatus('No puzzle code yet', 'is-warn');
    linkBtn.style.display   = 'none';
    createBtn.style.display = '';
    createBtn.disabled      = false;
    setHint('Type the puzzle code above to link or create it — or upload the Project Data JSON, which is the only way to create it WITH its hints.', 'form-hint');
    return;
  }

  // ── There is a saved code ─────────────────────────────────────────────────
  createBtn.style.display = 'none';
  linkBtn.style.display   = 'none';
  linksBtn.style.display  = '';
  linksBtn.disabled       = false;
  linksBtn.title          = `Share links for ${savedPuzzleCode}`;

  const notes = [];
  if (typedCode !== savedPuzzleCode) {
    notes.push(`Showing the saved code ${savedPuzzleCode} — save to re-check the vault.`);
  }

  if (vaultState && vaultState.linked) {
    const puzzle = vaultState.puzzle;
    // The two codes now live in this panel, read-only, beside the puzzle they
    // belong to — so the inputs above come off the form. Editing one value in
    // two places is how the codes drift apart in the first place. (They stay in
    // the DOM: handleSubmit and the DoD checklist both read them.)
    //
    // Only while the type is still a puzzle. The panel itself hangs around for
    // a linked project of any type (showPuzzleVault), and on an Online Mystery
    // "Access Code" means something else entirely — hiding that field there
    // would leave it uneditable with no way to get it back.
    setCodeFieldsHidden(isPuzzleType(type));
    document.getElementById('vaultHints').textContent =
      `${puzzle.hints} hint${puzzle.hints === 1 ? '' : 's'}`;
    setStatus(`Linked — “${puzzle.title}” in the vault`, 'is-ok');

    // ONCE IT IS LINKED, THE VAULT IS WHAT THE PANEL SHOWS. Its completion_code
    // is the string a solver actually types, so it is the answer — the tracker's
    // column is a copy of it, and a copy is not what anyone needs to read off a
    // linked project. (api/puzzle-vault.php has already adopted it into an empty
    // column on the way here, so the field, the checklist and this panel agree.)
    const vaultSolution = (puzzle.solutionCode || '').toUpperCase();
    const localSolution = typedSolution || (vaultState.solutionCode || '').toUpperCase();
    if (vaultSolution) solutionEl.textContent = vaultSolution;

    if (vaultSolution && localSolution && vaultSolution !== localSolution) {
      // Two apps, one answer, and they disagree: a solver types the vault's and
      // the tracker is lying about it. Flag the value itself, not just the
      // sentence below it — the whole panel is one glance, and a warning
      // nobody's eye lands on is a warning nobody acts on.
      solutionEl.classList.add('is-drift');
      solutionEl.title = `The vault's code, shown here. This project has ${localSolution} saved.`;
      notes.push(`The vault's solution code is ${vaultSolution}, not the ${localSolution} saved here — the vault is what a solver types.`);
    } else if (!vaultSolution) {
      notes.push('This puzzle has no solution code in the vault, so its reveal can never unlock.');
    }
  } else if (vaultState && !vaultState.vaultAvailable) {
    hintsFact.style.display = 'none';
    if (vaultState.notConfigured) {
      setStatus('Vault not set up on the server', 'is-warn');
      notes.push(`${vaultState.reason} (the $puzzle_db_* lines), so the vault cannot be asked.`);
    } else {
      setStatus('Could not reach the vault', 'is-warn');
    }
    notes.push('The links are built from the code and still work — they just could not be confirmed.');
  } else {
    hintsFact.style.display = 'none';

    // A REPLACEMENT is being typed over a code the vault never knew. Answer
    // about the new one — that is the code being decided on, and nothing is
    // linked to the old one to protect. (A LINKED project takes the branch
    // above and gets no such offer: re-pointing it needs a clear-and-save.)
    if (typedCode && typedCode !== savedPuzzleCode) {
      paintTypedCode(typedCode, setStatus, setHint, linkBtn, hintsFact);
      return;
    }

    // A saved code the vault has never heard of. Offer to make it: everything a
    // puzzle needs except its hints is already on this project, and the note
    // says which piece will be missing rather than pretending otherwise.
    setStatus(`No puzzle in the vault with the code ${savedPuzzleCode}`, 'is-warn');
    setLinkAction(linkBtn, 'create', savedPuzzleCode);
    notes.push('Create it from this project (no hints — add those in the Puzzles admin), or fix the code to match a puzzle already in the vault.');
  }

  setHint(notes.join(' '), notes.length ? 'form-hint is-warn' : 'form-hint');
}

// ── Linking a typed code to a puzzle ─────────────────────────────────────────
// Everything above paints SAVED state. This is the exception, and it is the
// point of the exception: a puzzle code is claimed the moment it is saved, so
// "that one already belongs to another project" has to arrive while it is still
// being typed. api/puzzle-link.php answers that without changing anything (GET),
// and carries out the answer when the button is pressed (POST). Its four
// verdicts are the four things that can be true of a code:
//
//   taken        another project holds it → no button; pick a different code
//   link         the vault has it, nobody here claims it → 🔗 Link Puzzle
//   create       the vault has never heard of it → ✨ Create in Vault
//   unavailable  the vault could not be asked → no button, say so

let codeCheck        = null;   // the last GET verdict, or null
let codeCheckPending = false;  // is one in flight? (so the panel can say so)
let codeCheckTimer   = null;
let codeCheckSeq     = 0;      // only the newest answer is allowed to land

/** The code the action button would act on: what is typed, else what is saved. */
function pendingLinkCode() {
  return document.getElementById('accessCode').value.trim().toUpperCase() || savedPuzzleCode;
}

/** Label the one action button for what pressing it will actually do. */
function setLinkAction(btn, mode, code) {
  btn.style.display = '';
  btn.disabled      = false;
  btn.dataset.mode  = mode;
  btn.textContent   = mode === 'link' ? '🔗 Link Puzzle' : '✨ Create in Vault';
  btn.title         = mode === 'link'
    ? `Link this project to ${code} in the vault`
    : `Create ${code} in the vault from this project`;
}

/**
 * Paint the panel for a code that is typed rather than saved.
 *
 * Called from the two branches of renderPuzzleVault where that can be true: no
 * saved code at all, and a saved code the vault has no puzzle for. It takes the
 * status/hint setters from its caller rather than keeping a second copy of them.
 */
function paintTypedCode(typedCode, setStatus, setHint, linkBtn, hintsFact) {
  hintsFact.style.display = 'none';

  // A verdict about an older keystroke says nothing about what is in the box
  // now — wait for the one that matches rather than flashing a stale answer.
  const fresh = codeCheck && codeCheck.code === typedCode;

  if (!fresh || codeCheckPending) {
    // Repaints can come from anywhere (the type toggle, a failed link, the DoD
    // listener). If nothing has actually asked about this code, ask — otherwise
    // the panel could sit on "Checking…" waiting for an answer nobody wanted.
    if (!codeCheckPending) scheduleCodeCheck();
    linkBtn.style.display = 'none';
    setStatus(`Checking ${typedCode}…`, 'is-muted');
    setHint('', 'form-hint');
    return;
  }

  if (codeCheck.state === 'taken') {
    // The refusal case. No button at all: there is nothing to press that would
    // make this code usable. api/details.php refuses the save on the same rule,
    // so this message is a warning in time rather than the only defence.
    linkBtn.style.display = 'none';
    setStatus(`${typedCode} is already used`, 'is-warn');
    setHint(codeCheck.message, 'form-hint is-warn');
    return;
  }

  if (codeCheck.state === 'link') {
    setStatus(`Found in the vault — “${codeCheck.puzzle.title}”`, 'is-ok');
    setLinkAction(linkBtn, 'link', typedCode);
    const hints = codeCheck.puzzle.hints;
    setHint(`${hints} hint${hints === 1 ? '' : 's'}, and no project claims it. Link it to attach this project to that puzzle.`, 'form-hint');
    return;
  }

  if (codeCheck.state === 'create') {
    setStatus(`${typedCode} is not in the vault yet`, 'is-warn');
    setLinkAction(linkBtn, 'create', typedCode);
    setHint('Create it from this project’s name, blurb, theme and solution code. It will have NO hints — add those in the Puzzles admin, or use the Project Data JSON instead.', 'form-hint');
    return;
  }

  // unavailable, or anything unexpected
  linkBtn.style.display = 'none';
  setStatus('Could not reach the vault', 'is-warn');
  setHint(codeCheck.message || `${typedCode} could not be checked right now.`, 'form-hint is-warn');
}

/** Ask about the typed code, once the typing pauses. */
function scheduleCodeCheck() {
  clearTimeout(codeCheckTimer);
  codeCheckTimer = setTimeout(runCodeCheck, 400);
}

async function runCodeCheck() {
  const typed = document.getElementById('accessCode').value.trim().toUpperCase();

  // Nothing to ask, or nothing to ask it against: an unsaved project has no id,
  // a non-puzzle type has no vault, and the saved code is already answered for
  // by the panel's own lookup. Nor while that lookup is still out: until it
  // lands savedPuzzleCode is '', so the saved code looked "typed" and every
  // open of a puzzle asked the vault about it twice. renderPuzzleVault() asks
  // again once the lookup lands if the box really does differ.
  if (!isEditMode || !vaultLoaded || !typed || typed === savedPuzzleCode || !isPuzzleType(getProductType())
      || isDeskOnlyType(getProductType())) {
    codeCheckSeq++;              // abandon anything still in flight
    codeCheck        = null;
    codeCheckPending = false;
    renderPuzzleVault();
    return;
  }

  const seq = ++codeCheckSeq;
  codeCheckPending = true;
  renderPuzzleVault();

  let verdict;
  try {
    const res  = await fetch(`/api/puzzle-link.php?projectId=${projectId}&code=${encodeURIComponent(typed)}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    verdict = data;
  } catch (err) {
    console.error('Could not check that puzzle code', err);
    verdict = { state: 'unavailable', code: typed, message: `${typed} could not be checked right now.` };
  }

  // A slower answer about an older keystroke must not land on top of a newer
  // one — that would leave the panel stuck on "Checking…" for a code it has
  // already been told about.
  if (seq !== codeCheckSeq) return;

  codeCheck        = verdict;
  codeCheckPending = false;
  renderPuzzleVault();
}

/**
 * Press the action: link this project to an existing puzzle, or create it.
 *
 * NOT best-effort, and NOT deferred to the save. The server writes the code onto
 * the project immediately, exactly as Create Puzzle does, so the vault's data is
 * on screen while the person who asked for it is still looking at the form —
 * the form redirects to the board on save, so a link performed there would be a
 * result nobody ever sees.
 */
async function linkPuzzle() {
  const btn  = document.getElementById('puzzleLinkBtn');
  const code = pendingLinkCode();
  if (!code) return;

  const original = btn.textContent;
  btn.disabled    = true;
  btn.textContent = btn.dataset.mode === 'link' ? 'Linking…' : 'Creating…';

  try {
    const res = await fetch('/api/puzzle-link.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, code }),
    });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Could not link that puzzle');

    // The server has already written the code; mirror both values into the form
    // so a later save can't put the old (empty) ones back over them.
    document.getElementById('accessCode').value = data.code;
    if (data.solutionCode) document.getElementById('solutionCode').value = data.solutionCode;

    savedPuzzleCode = data.code;
    vaultState = {
      ...(vaultState ?? {}),
      code:           data.code,
      solutionCode:   data.solutionCode || '',
      links:          Array.isArray(data.links) ? data.links : [],
      linked:         true,
      vaultAvailable: true,
      puzzle:         data.puzzle,
    };
    codeCheck = null;

    renderPuzzleVault();
    // Solution code is a Definition of Done item for puzzles, so repaint it.
    renderDodChecklist();

    showToast(data.action === 'created'
      ? `Puzzle ${data.code} created in the vault and linked.`
      : `Linked to “${data.puzzle.title}” (${data.code}) in the vault.`
      + (data.imageSent ? ' Product image sent as its banner.' : ''), 'success');
    (data.warnings || []).forEach(w => showToast(w, 'error'));
  } catch (err) {
    console.error(err);
    showToast(err.message || 'Could not link that puzzle.', 'error');
  } finally {
    btn.disabled    = false;
    btn.textContent = original;
    renderPuzzleVault();
  }
}

// ── The Puzzle Links dialog ──────────────────────────────────────────────────

function openPuzzleLinksModal() {
  const links = vaultState?.links ?? [];
  document.getElementById('puzzleLinksCode').textContent = savedPuzzleCode || '—';
  setPuzzleLinksMsg('');
  renderPuzzleLinkRows(links);
  document.getElementById('puzzleLinksModal').style.display = 'flex';
}

function closePuzzleLinksModal() {
  document.getElementById('puzzleLinksModal').style.display = 'none';
}

function setPuzzleLinksMsg(text, kind = '') {
  const el = document.getElementById('puzzleLinksMsg');
  el.textContent = text;
  el.className   = `landing-modal-msg${kind ? ' ' + kind : ''}`;
}

/** One row per platform: label, the URL, Copy, and a QR download. */
function renderPuzzleLinkRows(links) {
  const list = document.getElementById('puzzleLinkList');
  list.innerHTML = '';

  links.forEach(link => {
    const row = document.createElement('div');
    row.className = 'utm-row puzzle-link-row';

    const label = document.createElement('span');
    label.className = 'utm-channel';
    label.textContent = link.label;

    const url = document.createElement('span');
    url.className = 'utm-url';
    url.textContent = link.url;
    url.title = link.url;

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm utm-copy';
    copy.textContent = 'Copy';
    copy.addEventListener('click', () => copyUtmLink(link.url, copy));

    // Mini QR: downloads a PNG of THIS row's link, platform tag included, so a
    // printed symbol carries the same attribution the copied link does.
    const qr = document.createElement('button');
    qr.type = 'button';
    qr.className = 'btn btn-secondary btn-sm btn-qr';
    qr.textContent = '▦';
    qr.title = `Save a QR code for the ${link.label} link`;
    qr.setAttribute('aria-label', `Save a QR code for the ${link.label} link`);
    qr.addEventListener('click', () => downloadPuzzleQr(link.platform, link.label, qr));

    row.append(label, url, copy, qr);
    list.appendChild(row);
  });
}

/**
 * Save one link's QR code as a PNG.
 *
 * Fetched as a blob rather than pointed at with a download link: the endpoint
 * answers text/plain on failure, and a plain <a> would navigate the form away
 * to that message and lose unsaved edits. This way a failure is a line in the
 * dialog and the form is untouched.
 */
async function downloadPuzzleQr(platform, label, button) {
  const original = button.textContent;
  button.disabled = true;
  setPuzzleLinksMsg(`Building the ${label} QR code…`);

  try {
    const res = await fetch(`/api/puzzle-qr.php?projectId=${projectId}&platform=${encodeURIComponent(platform)}`);
    if (!res.ok) throw new Error((await res.text()) || `HTTP ${res.status}`);

    const blob = await res.blob();
    // Prefer the server's filename (CODE-etsy-qr.png) — it is what keeps a
    // folder of downloaded symbols sortable.
    const match    = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
    const fileName = match ? match[1] : `${savedPuzzleCode || 'puzzle'}-${platform}-qr.png`;

    const href = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href     = href;
    a.download = fileName;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(href);

    setPuzzleLinksMsg(`Saved ${fileName}.`);
  } catch (err) {
    console.error(err);
    setPuzzleLinksMsg(`Could not build that QR code: ${err.message}`, 'is-error');
  } finally {
    button.disabled = false;
    button.textContent = original;
  }
}

// ── The puzzle shelf on frenikadevon ─────────────────────────────────────────
// Elimination puzzles don't get a landing page of their own — every one of them
// is a card on the single shared shelf at frenikadevon.com/puzzles. So the
// Landing Page field is hidden for these types (renderLandingActions) and this
// takes its place: a link to that page, plus the state of THIS project's card.
//
// The card is matched to the project BY SLUG, which is why the shelf grew a slug
// field. Three states, one control each:
//   not on the shelf  → a + that posts the card (api/puzzle-listing.php POST)
//   on it, no image   → a crossed-out image marker; thumbnails are chosen by eye
//                       and uploaded by hand in landing-admin, never sent here
//   on it, with image → just the link
//
// Best-effort on load, like the vault panel: an unreachable frenikadevon leaves
// the link and says why, rather than breaking a form somebody is using.

let shelfState  = null;    // the last api/puzzle-listing.php answer, or null
let shelfLoaded = false;

/** Load this project's shelf state (edit mode, puzzle types only). */
async function loadPuzzleShelf(id) {
  try {
    const res  = await fetch(`/api/puzzle-listing.php?projectId=${id}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    shelfState = data;
  } catch (err) {
    console.error('Failed to load the puzzle shelf', err);
    shelfState = null;
  }
  shelfLoaded = true;
  renderPuzzleShelf();
}

/**
 * Paint the shelf row. Called after every state change, so the link, the + and
 * the no-image marker can never disagree about what is on the shelf.
 */
function renderPuzzleShelf() {
  const wrap = document.getElementById('puzzleShelf');
  if (!wrap || wrap.style.display === 'none') return;

  const link    = document.getElementById('puzzleShelfLink');
  const addBtn  = document.getElementById('addToShelfBtn');
  const noImage = document.getElementById('shelfNoImage');
  const hint    = document.getElementById('puzzleShelfHint');

  const isBook  = isPuzzleBookType(getProductType());
  const isDesk  = isDeskType(getProductType());
  const pageUrl = shelfState?.pageUrl || shelfPageFor(getProductType()) || '';
  link.href        = pageUrl;
  link.textContent = pageUrl.replace(/^https?:\/\//, '');

  const setHint = (text, cls = 'form-hint') => {
    hint.textContent = text;
    hint.className   = cls;
  };

  addBtn.style.display  = 'none';
  noImage.style.display = 'none';

  // A new project has no id to look a card up by, and nothing to add yet.
  if (!isEditMode) {
    setHint('Save the project first — its card is added to the shelf by slug.', 'form-hint is-muted');
    return;
  }
  if (!shelfLoaded) {
    setHint('Checking the shelf…', 'form-hint is-muted');
    return;
  }

  // Couldn't ask. Distinct from "not on the shelf": offering a + here would
  // post a card that might duplicate one already there.
  if (!shelfState || shelfState.available === false) {
    setHint(`Could not check the shelf — ${shelfState?.reason || 'frenikadevon did not answer'}.`, 'form-hint is-warn');
    return;
  }

  if (!shelfState.listed) {
    addBtn.style.display = '';
    addBtn.disabled      = false;
    setHint(isDesk
      ? 'Not in the Puzzle Desk section of /puzzles yet — Save adds it once it has a slug, a blurb and its '
        + 'Shopify link; the + adds it now from its name, slug, elimination type, difficulty and blurb.'
      : isBook
      ? 'Not on the Puzzle Book Shelf yet — Save adds it once it has a slug, a blurb and a store link '
        + '(the Etsy listing, or an Amazon KDP / Shopify / TPT link); the + adds it now.'
      : 'Not on the shelf yet — the + adds this puzzle’s card from its name, slug, elimination type, '
        + 'Etsy listing and blurb, and builds its campaign links.', 'form-hint');
    return;
  }

  // On the shelf. The + is gone for good; editing a card is landing-admin's job.
  const notes = [];
  if (shelfState.publishDate && !shelfState.published) {
    notes.push(`Scheduled — it appears ${isDesk ? 'in the Puzzle Desk section' : `on the ${isBook ? 'Puzzle Book Shelf' : 'shelf'}`} on ${formatDateOnly(shelfState.publishDate)}.`);
  } else {
    notes.push(isDesk ? 'In the Puzzle Desk section of /puzzles.' : isBook ? 'On the Puzzle Book Shelf.' : 'On the shelf.');
  }

  if (!shelfState.hasImage) {
    // The one thing this flow deliberately cannot do for you.
    noImage.style.display = '';
    notes.push(isBook || isDesk
      ? 'It still needs a picture — upload a Product Image here and Save.'
      : 'It still needs a thumbnail — upload one in landing-admin → Puzzle landing page.');
    setHint(notes.join(' '), 'form-hint is-warn');
    return;
  }

  setHint(notes.join(' '), 'form-hint');
}

/** Which /puzzles section a type's card goes in. */
function shelfPageFor(type) {
  if (isPuzzleBookType(type)) return window.PUZZLE_BOOK_PAGE;
  if (isDeskType(type))       return window.PUZZLE_DESK_SECTION_PAGE;
  return window.PUZZLE_LANDING_PAGE;
}

/** Post this project's card to the shelf. */
async function addToShelf(button) {
  const original = button.textContent;
  button.disabled    = true;
  button.textContent = '…';
  document.getElementById('puzzleShelfHint').textContent = 'Adding it to the shelf…';

  try {
    const res = await fetch('/api/puzzle-listing.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId }),
    });
    const data = await res.json();

    if (!res.ok || !data.ok) {
      // A 409 still tells us the truth — the card IS there — so adopt that
      // rather than leaving a + that can never work.
      if (data.listed) {
        shelfState = { ...(shelfState ?? {}), available: true, listed: true, hasImage: !!data.hasImage };
        renderPuzzleShelf();
      }
      throw new Error(data.error || 'Failed to add it to the shelf');
    }

    shelfState = {
      ...(shelfState ?? {}),
      available:   true,
      listed:      true,
      hasImage:    !!data.hasImage,
      published:   !!data.published,
      publishDate: data.publishDate ?? null,
      pageUrl:     data.pageUrl || shelfPageFor(getProductType()),
      card:        data.card ?? null,
    };

    // The card landing is what makes the campaign links honest, so the server
    // built them in the same call. Adopt them without a reload.
    if (Array.isArray(data.links) && data.links.length) {
      utmLinks = data.links;
      renderUtmLinks();
    }
    renderPuzzleShelf();
    renderLandingActions();

    const built = data.utmGenerated
      ? ` ${data.utmGenerated} campaign link${data.utmGenerated === 1 ? '' : 's'} built.`
      : '';
    showToast(isDeskType(getProductType())
      ? 'Added to the Puzzle Desk section of /puzzles. Upload a Product Image here and Save to give it a picture.'
      : isPuzzleBookType(getProductType())
      ? `Added to the Puzzle Book Shelf.${built}`
      : `Added to the puzzle shelf.${built} Upload its thumbnail in landing-admin.`, 'success');
    if (data.utmError) showToast('The card is on the shelf, but its campaign links failed — use Create UTM Links.', 'error');
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
    renderPuzzleShelf();
  } finally {
    button.disabled    = false;
    button.textContent = original;
  }
}

// ── The Puzzle Desk (puzzles.frenikadevon.com/desk) ──────────────────────────
// An Online Puzzle's shelf. Its playable case is authored in the Desk admin
// under this project's Puzzle Code; this row says whether that case exists,
// passes the Desk's validator and has its card art + tagline, and offers the +
// that lists it (api/desk-listing.php). States:
//   no case / not valid -> the reason, and the + (which names what is missing)
//   valid, not listed   -> the +
//   listed              -> "On the Desk" (or "opens on <date>"); later Saves
//                          re-copy the listing (api/site-sync.php)
// Best-effort on load, like the shelf: an unreachable Puzzles DB says why.

let deskState     = null;   // the last api/desk-listing.php answer, or null
let deskLoaded    = false;
let deskRequested = false;

/** Load this project's Desk state (edit mode, Online Puzzle only). */
async function loadDeskRow(id) {
  try {
    const res  = await fetch(`/api/desk-listing.php?projectId=${id}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    deskState = data;
  } catch (err) {
    console.error('Failed to load the Puzzle Desk row', err);
    deskState = null;
  }
  deskLoaded = true;
  renderDeskRow();
  renderDodChecklist();
  renderLandingActions();
}

/**
 * Paint the Puzzle Desk panel from deskState, laid out like the Puzzle Vault
 * panel: status, the two codes, the globe (opens the case on the Desk) and the
 * one action, List on the Desk. Shown for an Online Puzzle only. Once the case
 * is linked the Puzzle Code / Solution Code inputs come off the form, as they
 * do for a linked vault puzzle; they stay in the DOM and round-trip on Save.
 */
/**
 * A Combo Puzzle's Desk Code field (sql/073): on screen for that type, or
 * while it holds a saved value; off once the Desk has found the case, when the
 * Desk panel shows it instead (as a linked vault puzzle's codes come off).
 */
function renderDeskCodeField() {
  const group = document.getElementById('deskCodeGroup');
  if (!group) return;
  const input  = document.getElementById('deskCode');
  const combo  = isComboPuzzleType(getProductType());
  const linked = combo && !!(deskState && deskState.available !== false && deskState.found
                 && deskState.code === input.value.trim().toUpperCase());
  group.style.display = (combo || input.value.trim() !== '') && !linked ? '' : 'none';
}

function renderDeskRow() {
  renderDeskCodeField();
  const group = document.getElementById('puzzleDeskGroup');
  if (!group) return;
  const isDesk = isDeskType(getProductType());
  group.style.display = isDesk ? '' : 'none';
  if (!isDesk) return;

  const statusEl = document.getElementById('puzzleDeskStatus');
  const globe    = document.getElementById('deskOpenLink');
  const admin    = document.getElementById('deskAdminLink');
  const addBtn   = document.getElementById('addToDeskBtn');
  const hint     = document.getElementById('deskRowHint');
  const setHint   = (text, cls = 'form-hint') => { hint.textContent = text; hint.className = cls; };
  const setStatus = (text, cls) => {
    statusEl.textContent = text;
    statusEl.className   = `puzzle-vault-status${cls ? ' ' + cls : ''}`;
  };

  // A Combo Puzzle's case goes by its Desk Code; its Puzzle Code and Solution
  // Code belong to its Vault puzzle (the panel above), so neither is used here.
  const combo         = isComboPuzzleType(getProductType());
  const codeLabel     = combo ? 'Desk Code' : 'Puzzle Code';
  const typedCode     = document.getElementById(combo ? 'deskCode' : 'accessCode').value.trim().toUpperCase();
  const typedSolution = combo ? '' : document.getElementById('solutionCode').value.trim().toUpperCase();
  const code     = (deskState && deskState.code) || typedCode;
  const solution = (deskState && (deskState.solutionCode || deskState.trackerSolutionCode)) || typedSolution;
  document.getElementById('deskPuzzleCodeLabel').textContent = codeLabel;
  document.getElementById('deskPuzzleCode').textContent   = code || '—';
  document.getElementById('deskSolutionCode').textContent = solution || '—';
  // A Combo Puzzle's case is solved on the Desk by accusing a suspect; its
  // Solution Code is the Vault puzzle's (the panel above), so none is shown here.
  document.getElementById('deskSolutionFact').style.display = combo ? 'none' : '';

  // The globe goes straight to this case on the Desk once there is one.
  const page = window.PUZZLE_DESK_PAGE || '';
  const slug = deskState && deskState.found && deskState.slug ? deskState.slug : '';
  globe.href  = slug ? `${page}?case=${encodeURIComponent(slug)}` : page;
  globe.title = slug ? `Open “${deskState.title}” on the Puzzle Desk` : 'Open the Puzzle Desk';
  admin.href  = window.PUZZLE_DESK_ADMIN || '#';
  addBtn.style.display = 'none';

  const linked = !!(deskState && deskState.available !== false && deskState.found);
  // A Combo Puzzle's code fields are its Vault puzzle's; the Vault panel decides those.
  if (!combo) setCodeFieldsHidden(linked);

  if (!isEditMode) {
    setStatus('Not saved yet', 'is-muted');
    setHint(`Save the project first — its case is found on the Desk by its ${codeLabel}.`, 'form-hint is-muted');
    return;
  }
  if (!deskLoaded) {
    // The type was switched to Online Puzzle after the page opened: ask now.
    if (!deskRequested && projectId) { deskRequested = true; loadDeskRow(projectId); }
    setStatus('Checking the Puzzle Desk…', 'is-muted');
    setHint('');
    return;
  }
  if (!deskState || deskState.available === false) {
    setStatus('Could not reach the Puzzle Desk', 'is-warn');
    setHint(`${deskState?.reason || 'The Puzzles database did not answer'}.`, 'form-hint is-warn');
    return;
  }

  const notes = [];
  if (!deskState.found) {
    setStatus(deskState.code ? `No case on the Desk with the code ${deskState.code}` : `No ${codeLabel.toLowerCase()} yet`, 'is-warn');
    notes.push(deskState.code
      ? 'Author the case in the Desk admin with this code, then save here.'
      : `Set the ${codeLabel} and save — the Desk finds this project’s case by it.`);
  } else if (deskState.listed) {
    setStatus(`Linked — “${deskState.title}” on the Desk`, 'is-ok');
    notes.push(deskState.released || !deskState.releaseDate
      ? 'Listed and live on the Desk.'
      : `Listed — it opens on the Desk on ${formatDateOnly(deskState.releaseDate)}.`);
    notes.push('Its name, blurb, link and dates are copied across on every Save.');
  } else {
    setStatus(`Linked — “${deskState.title}” on the Desk`, 'is-ok');
    addBtn.style.display = '';
    addBtn.disabled      = false;
    notes.push(deskState.valid
      ? 'Not listed yet — List on the Desk copies this project’s name, blurb, store link and release date onto it and lists it.'
      : `It can’t be listed yet: ${deskState.problem}.`);
  }
  if (combo && deskState.code && typedCode && deskState.code !== typedCode) {
    notes.push(`The Desk Code typed (${typedCode}) is not saved yet — save to look it up on the Desk.`);
  }
  if (deskState.found && deskState.solutionCode && typedSolution && deskState.solutionCode !== typedSolution) {
    notes.push(`The Desk’s solution code is ${deskState.solutionCode}, not the ${typedSolution} saved here.`);
  }
  if (deskState.found && !deskState.card) {
    const what = [!deskState.cardArt && 'card art', !deskState.cardTagline && 'a tagline'].filter(Boolean).join(' and ');
    notes.push(`Its Case Closed card still needs ${what} (Desk admin → Card).`);
  }
  setHint(notes.join(' '), deskState.listed && deskState.card ? 'form-hint' : 'form-hint is-warn');
}

/** List this project on the Puzzle Desk. */
async function addToDesk(button) {
  const original = button.textContent;
  button.disabled    = true;
  button.textContent = '…';
  document.getElementById('deskRowHint').textContent = 'Listing it on the Puzzle Desk…';
  const keep = { solutionCode: deskState?.solutionCode, trackerSolutionCode: deskState?.trackerSolutionCode };
  try {
    const res  = await fetch('/api/desk-listing.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId }),
    });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to list it on the Puzzle Desk');
    deskState = { ...keep, ...data };
    renderDeskRow();
    renderDodChecklist();
    renderLandingActions();
    showToast(data.released || !data.releaseDate
      ? 'Listed on the Puzzle Desk — live now.'
      : `Listed on the Puzzle Desk — it opens on ${formatDateOnly(data.releaseDate)}.`, 'success');
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
    renderDeskRow();
  } finally {
    button.disabled    = false;
    button.textContent = original;
  }
}

// ── Mystery shelf (frenikadevon.com/mystery) ─────────────────────────────────
// A mystery type is listed there by every Save (api/site-sync.php), so its row
// is a status line read off the form as it stands. A Simply Creative Games
// project of another type is listed only once someone presses the +, which sets
// Details.mysteryShelf (the hidden checkbox) and publishes at once.

/** 'etsy' | 'shopify' | '': the store a mystery's card links to. Mirrors mysteryStore() in config/puzzle-vault.php. */
function mysteryStore() {
  const list    = getSalesPlatforms() || [];
  const etsy    = document.getElementById('listing').value.trim() !== '';
  const shopify = storeLink('shopify') !== '';
  if (list.includes('shopify') && !list.includes('etsy')) return shopify ? 'shopify' : '';
  return etsy ? 'etsy' : (shopify ? 'shopify' : '');
}

/** The Mystery Shelf row's sentence for a project that is listed by its Saves. */
function mysteryShelfStatus() {
  const value = id => document.getElementById(id).value.trim();
  const free  = value('freeOn');
  if (free) return `Not on the shelf: it’s the free gift for joining the list on /${free}.`;

  const store = mysteryStore();
  const needs = [];
  if (isEditMode && !value('slug')) needs.push('a slug');   // a new project gets one from its name
  if (!store)          needs.push('a store link (the Etsy Listing, or the Shopify link under eCommerce Platforms)');
  if (!value('blurb')) needs.push('the Blurb');
  if (needs.length) return `Goes on the shelf when you save it with ${needs.join(', ')}.`;

  const shopifyDate = store === 'shopify'
    ? storeRowFor('shopify')?.querySelector('[data-k="plannedDate"]').value : '';
  const date = shopifyDate || value('releaseDate');
  const days = daysUntil(date);
  return days !== null && days > 0
    ? `Every Save lists it. It shows from ${formatDateOnly(date)}, its ${store === 'shopify' ? 'Shopify' : 'Etsy'} release date, under its Theme.`
    : 'Every Save lists it, under its Theme.';
}

function renderMysteryShelf() {
  const addBtn = document.getElementById('addToMysteryShelfBtn');
  const hint   = document.getElementById('mysteryShelfHint');
  if (!addBtn || !hint) return;

  const automatic = SITE_MYSTERY_TYPES.includes(canonicalProductType(getProductType()));
  const listed    = automatic || document.getElementById('mysteryShelf').checked;
  addBtn.style.display = !listed && isEditMode ? '' : 'none';
  hint.className       = 'form-hint' + (listed || isEditMode ? '' : ' is-muted');
  hint.textContent     = listed ? mysteryShelfStatus()
    : isEditMode ? 'Not on the shelf. The + lists it under its Theme; it needs a store link (Etsy or Shopify) and the Blurb.'
    : 'Save the project first — then the + adds it to the shelf.';
}

/** Put a non-mystery type on the /mystery shelf (the +). */
async function addToMysteryShelf(button) {
  const original = button.textContent;
  button.disabled    = true;
  button.textContent = '…';

  try {
    const res  = await fetch('/api/mystery-shelf.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, on: true }),
    });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to update the mystery shelf');

    // Mirror it into the checkbox, or the next Save would post the old value back.
    document.getElementById('mysteryShelf').checked = true;
    renderMysteryShelf();
    await syncToSites(projectId);   // publishes the change and toasts the outcome
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  } finally {
    button.disabled    = false;
    button.textContent = original;
  }
}

// ── Publish to the public sites (every Save) ─────────────────────────────────
// Elimination puzzles and mysteries are pushed to frenikadevon.com on every save
// and every image upload (api/site-sync.php → catalog-sync-api.php): the
// /puzzles shelf card, hello's automatic featured tile and
// experiences.frenikadevon.com all follow from it. The Etsy release date goes
// with it and the sites honour it themselves, so a future date needs nothing
// more from anyone. Returns true when it said something worth reading, so the
// save can hold its redirect long enough. Never throws.
async function syncToSites(id) {
  if (!id) return false;
  try {
    const res  = await fetch('/api/site-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: id }),
    });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (data.skipped) return false;   // not a puzzle or mystery — nothing to say
    // An Online Puzzle: the Desk case's own outcome rides along as `desk`
    // (re-copied once the + has listed it), beside the /puzzles Desk section's.
    if (data.desk) {
      const d = data.desk;
      if (d.synced) {
        const when = d.released || !d.releaseDate ? 'live now' : `opens on ${formatDateOnly(d.releaseDate)}`;
        showToast(`Updated on the Puzzle Desk — ${when}.`, 'success');
      } else if (d.error) {
        showToast(`Saved, but ${d.error}.`, 'error');
      } else if (d.needs) {
        showToast(`Saved, but the Puzzle Desk was left as it was — it needs ${d.needs.join(', ')}.`, 'info');
      }
      if (projectId) loadDeskRow(projectId);
    }
    if (!res.ok || !data.ok) {
      showToast(`Saved, but not published to the websites: ${data.error || 'unknown error'}. Save again to retry.`, 'error');
      return true;
    }
    if (!data.synced) {
      showToast(`Saved. Not on the websites yet — add ${data.needs.join(', ')} and save again.`, 'info');
      return true;
    }
    const what  = data.freeOn
      ? `frenikadevon.com/${data.freeOn} as the free gift for joining the list`
      : (data.kind === 'puzzle'
        ? (data.shelf === 'desk' ? 'the Puzzle Desk section of /puzzles, hello and Experiences'
          : data.shelf === 'books' ? 'the Puzzle Book Shelf, hello and Experiences'
          : 'the puzzle shelf, hello and Experiences')
        : 'hello and Experiences' + (data.mysteryShelf ? ', and the /mystery shelf' : ''));
    const when  = data.released || !data.releaseDate ? 'live now' : `goes live on ${formatDateOnly(data.releaseDate)}`;
    const image = data.hasImage ? '' : ' (no product image yet)';
    showToast(`Published to ${what} — ${when}${image}.`, 'success');
    if (data.utmGenerated) showToast(`${data.utmGenerated} campaign links built.`, 'success');
    return true;
  } catch (err) {
    console.error('Site sync failed', err);
    showToast('Saved, but could not reach the websites. Save again to retry.', 'error');
    return true;
  }
}

// ── hello Quick Card (every Save) ────────────────────────────────────────────
// A project already on hello's Quick Cards gets its saved Short Blurb and link
// sent over on every Save (a special project links to its Special Page), so the
// card never shows stale text. Never adds a card — that stays the 📱 button —
// and never re-sends the image. Silent when it isn't on the cards; returns true
// when it showed a toast. Never throws.
async function syncQuickCard(id) {
  if (!id || !isEditMode) return false;
  try {
    const res  = await fetch('/api/hello-quick-cards.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: id, refresh: true }),
    });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) {
      showToast(`Saved, but the hello Quick Card was not updated: ${data.error || 'unknown error'}.`, 'error');
      return true;
    }
    if (data.needs) {
      showToast(`Saved, but the hello Quick Card was left as it was: ${data.needs}`, 'info');
      return true;
    }
    return false;   // refreshed quietly, or not on the cards
  } catch (err) {
    console.error('Quick Card refresh failed', err);
    return false;
  }
}

// ── The project's blog post (every Save and image upload) ───────────────────
// A project imported with a `blogPost` has its own post on blog.frenikadevon.com
// (lib/blog-link.php). This brings it up to date: retries a create that failed,
// sends a moved date, sends a new product image as its featured image. Silent
// when there is nothing to do; returns true when it showed a toast. Never throws.
async function syncBlog(id) {
  if (!id) return false;
  try {
    const res  = await fetch('/api/blog-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: id }),
    });
    const data = await res.json().catch(() => ({ ok: false, error: `HTTP ${res.status}` }));
    if (!data.ok) {
      showToast(`Blog posts not fully updated: ${data.error || 'unknown error'}. Save again to retry.`, 'error');
      loadBlogPosts(projectId);
      return true;
    }
    const done = [];
    (data.posts || []).forEach(p => {
      if (p.created)  done.push(`${p.label} scheduled for ${p.publishAt}`);
      if (p.existing) done.push(`${p.label} linked to the existing post`);
      if (p.moved)    done.push(`${p.label} moved to ${p.publishAt ?? 'the new date'}`);
    });
    if (data.image) done.push(`featured image updated on ${data.image} post${data.image === 1 ? '' : 's'}`);
    if (!done.length) return false;
    showToast(`Blog: ${done.join(', ')}.`, 'success');
    loadBlogPosts(projectId);
    return true;
  } catch (err) {
    console.error('Blog sync failed', err);
    showToast('Could not reach the blog to update this project’s post. Save again to retry.', 'error');
    return true;
  }
}

// ── The landing page's picture (every Save, image upload and removal) ────────
// A project's own landing page on frenikadevon.com always shows the project's
// image (api/landing-image.php → lib/landing-image.php). Silent when the page
// already has it or there is no such page; returns true when it showed a toast.
// Never throws.
async function syncLandingImage(id) {
  if (!id) return false;
  try {
    const res  = await fetch('/api/landing-image.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: id }),
    });
    const data = await res.json().catch(() => ({ ok: false, error: `HTTP ${res.status}` }));
    if (!data.ok) {
      showToast(`The landing page’s picture was not updated: ${data.error || 'unknown error'}. Save the project to retry.`, 'error');
      return true;
    }
    if (data.image === 'updated') { showToast('The landing page now shows this project’s image.', 'success'); return true; }
    if (data.image === 'removed') { showToast('Image taken off the landing page too.', 'success'); return true; }
    return false;
  } catch (err) {
    console.error('Landing page image sync failed', err);
    showToast('Could not reach the server to update the landing page’s picture. Save the project to retry.', 'error');
    return true;
  }
}

// ── Product image ────────────────────────────────────────────────────────────
// One image per project, uploaded once and stored already cut to every size the
// public sites draw (config/project-images.php). The grid shows each cut with
// where it is used, and each can be replaced by a hand-made crop when the
// automatic one loses something. Served through api/project-image.php only —
// uploads/ is not reachable over HTTP.

let projectImage = null;   // the last api/project-image.php answer, or null

/**
 * The image-generation prompt from docs/product-image-prompt.md (keep the two
 * in step; its percentages come from config/project-images.php). The name,
 * type and tagline are filled in from the form, and the style is left to the
 * STYLING.md attached alongside it. No tagline means no subtitle at all.
 */
function productImagePrompt() {
  const name    = document.getElementById('projectName').value.trim() || '[PRODUCT NAME]';
  const type    = getProductType() || '[PRODUCT TYPE]';
  const tagline = document.getElementById('tagline').value.trim();
  const words   = tagline ? `the title "${name}" and the subtitle "${tagline}"` : `the title "${name}"`;
  return `Create a square (1:1) product image, as large as you can make it (at least
2400 x 2400 pixels), for a digital product called "${name}" — a
${type}.

Style: Use attached Styling file.

This image will be automatically cropped to several shapes: a tall 2:3
Pinterest pin that keeps only the middle 67% of the width, a 3:4 cut that
keeps the middle 75%, a 4:5 cut that keeps the middle 80%, and two wide
banners (1.91:1 and 2:1) that keep only the TOP HALF of the image. It
must look finished and intentional in every one of them. Compose it like
this:

1. Put ${words} entirely inside the upper-middle area: between 25% and 75%
   of the width, and between 4% and 46% of the height. Nothing important may
   touch or cross those lines, and the title must not fill that area edge
   to edge: leave clear background on both sides of it, so the Pinterest pin
   has a margin around the title. Keep the title large, bold and readable at
   small sizes.
2. Make the top half a complete, balanced composition on its own. It will be
   used alone as a wide banner.
3. Fill the lower half with supporting, decorative content ([e.g. scattered
   clue cards, props, a textured tabletop]) that completes the square but
   holds no text, no faces and nothing essential. It will be cut off in the
   banners.
4. Let the background run all the way to every edge with no borders, frames,
   vignettes or corner decorations. The left and right 20% are trimmed or sit
   at the very edge in the tall cuts (most in the Pinterest pin), so they
   must be plain continuation of the background.
5. The only words in the image are ${words}. No other
   lettering, no watermark, no signature, no fake logos, no mock UI.`;
}

async function loadProjectImage(id) {
  try {
    const res  = await fetch(`/api/project-image.php?projectId=${id}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    projectImage = data;
  } catch (err) {
    console.error('Failed to load the product image', err);
    projectImage = null;
  }
  renderProjectImage();
}

function renderProjectImage() {
  const grid   = document.getElementById('productImageGrid');
  const hint   = document.getElementById('productImageHint');
  const input  = document.getElementById('productImageInput');
  const delBtn = document.getElementById('productImageDeleteBtn');
  const dbxBtn = document.getElementById('productImageDropboxBtn');
  if (!grid) return;

  grid.innerHTML = '';
  delBtn.style.display = 'none';
  dbxBtn.style.display = 'none';
  // The prompt is for making an image, so it goes once one is uploaded.
  document.getElementById('productImagePromptBtn').style.display = projectImage?.hasImage ? 'none' : '';

  if (!isEditMode) {
    input.disabled = true;
    hint.textContent = 'Save the project first, then upload its image.';
    hint.className   = 'form-hint is-muted';
    return;
  }
  input.disabled = false;

  if (!projectImage) {
    hint.textContent = 'Could not load this project’s image.';
    hint.className   = 'form-hint is-warn';
    return;
  }
  if (projectImage.unavailable) {
    input.disabled   = true;
    hint.textContent = projectImage.unavailable;
    hint.className   = 'form-hint is-warn';
    return;
  }
  if (!projectImage.hasImage) {
    hint.textContent = 'No image yet. Upload one large image (at least 1200 px on its short side) and it is cut to every size the websites use.';
    hint.className   = 'form-hint';
    return;
  }

  delBtn.style.display = '';
  dbxBtn.style.display = '';
  Object.entries(projectImage.variants).forEach(([key, v]) => {
    const cell = document.createElement('div');
    cell.className = 'product-image-cell';
    const frame = v.exists
      // Lazy: the grid is screens below the top, and each cut is a full-size
      // JPEG served by PHP, so six of them on every open cost six PHP requests
      // and over a megabyte for thumbnails nobody had scrolled to.
      ? `<img src="/api/project-image.php?projectId=${projectId}&variant=${key}&v=${v.updatedAt}" alt="${escapeHtml(v.label)}" loading="lazy" decoding="async" style="aspect-ratio:${v.width}/${v.height}">`
      : `<div class="product-image-missing" style="aspect-ratio:${v.width}/${v.height}">Not cut yet</div>`;
    cell.innerHTML = `${frame}
      <div class="product-image-meta"><strong>${escapeHtml(v.label)}</strong> · ${v.width}×${v.height}<br>${escapeHtml(v.usedOn)}</div>
      <label class="product-image-recrop">Replace this crop<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-variant="${key}" hidden></label>`;
    grid.appendChild(cell);
  });
  hint.textContent = 'Each size is cropped from the top-centre automatically. Use “Replace this crop” on any that cut something off.';
  hint.className   = 'form-hint';
}

/** Upload a master image (variant '') or one size's own crop. */
async function uploadProjectImage(file, variant = '') {
  if (!file) return;
  const label    = document.getElementById('productImageUploadLabel');
  const original = label.textContent;
  label.textContent = 'Uploading…';

  const form = new FormData();
  form.append('projectId', projectId);
  form.append('image', file);
  if (variant) form.append('variant', variant);

  try {
    const res  = await fetch('/api/project-image.php', { method: 'POST', body: form });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) throw new Error(data.error || 'Upload failed');
    projectImage = data;
    showToast(variant ? 'That crop was replaced.' : 'Image saved and cut to every size.', 'success');
    syncToSites(projectId);   // the new image reaches the websites straight away
    syncBlog(projectId);      // …and the project's blog post, as its featured image
    syncLandingImage(projectId);    // …and its landing page, replacing the picture there
    saveImagesToDropbox(variant);   // …and Dropbox, in the project folder's Images
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  } finally {
    label.textContent = original;
    document.getElementById('productImageInput').value = '';
    renderProjectImage();
    renderHelloFeatured();
    renderQuickCard();
    loadProjectTodos(projectId);   // a to-do linked to the Product Image ticks now
  }
}

let projectVideo = null;        // the last api/project-video.php GET answer, or null
let projectVideoBusy = false;   // an upload is running: leaving would abandon it

async function loadProjectVideo(id) {
  try {
    projectVideo = await panelJson(await fetch(`/api/project-video.php?projectId=${id}`));
  } catch (err) {
    projectVideo = { available: false, reason: err.message };
  }
  renderProjectVideo();
}

function renderProjectVideo() {
  const input   = document.getElementById('productVideoInput');
  const hint    = document.getElementById('productVideoHint');
  const delBtn  = document.getElementById('productVideoDeleteBtn');
  const preview = document.getElementById('productVideoPreview');
  const hasVideo = !!projectVideo?.hasVideo;

  delBtn.style.display = hasVideo ? '' : 'none';
  preview.style.display = hasVideo ? '' : 'none';
  if (!hasVideo) preview.removeAttribute('src');
  else if (preview.getAttribute('src') !== projectVideo.url) preview.src = projectVideo.url;
  input.disabled = !isEditMode || !projectVideo?.available;
  hint.className = 'form-hint';

  if (!isEditMode) {
    hint.textContent = 'Save the project first, then upload its video.';
    hint.classList.add('is-muted');
  } else if (!projectVideo) {
    hint.textContent = 'Checking for a video…';
    hint.classList.add('is-muted');
  } else if (!projectVideo.available) {
    hint.textContent = `Video unavailable: ${projectVideo.reason}`;
    hint.classList.add('is-warn');
  } else if (hasVideo) {
    hint.textContent = `${(projectVideo.size / 1048576).toFixed(1)} MB, on frenikadevon.com under the slug "${projectVideo.slug}". `
      + 'It plays on the /puzzles card, on hello while this is the featured product, and on a giveaway page while this is a prize.';
  } else {
    hint.textContent = 'No video yet. Upload one H.264 MP4 (up to '
      + `${Math.round((projectVideo.maxBytes || 104857600) / 1048576)} MB).`;
  }
}

/** POST one piece, trying again while the host is merely busy. Returns the answer. */
async function sendVideoChunk(form) {
  let lastError = null;
  for (const wait of [0, 2000, 5000, 10000]) {
    if (wait) await new Promise(done => setTimeout(done, wait));
    try {
      const res  = await fetch('/api/project-video.php', { method: 'POST', body: form });
      const data = await res.json().catch(() => null);
      if (res.ok && data?.ok) return data;
      if (res.status === 409 && Number.isInteger(data?.received)) return { resumeAt: data.received };
      lastError = new Error(data?.error || `the server was busy (HTTP ${res.status})`);
      if (res.status < 500) throw Object.assign(lastError, { final: true });
    } catch (err) {
      if (err.final) throw err;
      lastError = err;   // a dropped connection: worth another try
    }
  }
  throw lastError;
}

/** Send the file to frenikadevon piece by piece. The old video stays live until the new one is whole. */
async function uploadProjectVideo(file) {
  if (!file || projectVideoBusy) return;
  const label = document.getElementById('productVideoUploadLabel');
  const input = document.getElementById('productVideoInput');
  const original = label.textContent;
  try {
    if (!projectVideo?.available) throw new Error('The video panel could not reach frenikadevon. Reload and try again.');
    if (file.size > projectVideo.maxBytes) {
      throw new Error(`That video is ${Math.round(file.size / 1048576)} MB; the limit is ${Math.round(projectVideo.maxBytes / 1048576)} MB.`);
    }
    if (projectVideo.hasVideo && !await askConfirm(`Replace the video on the sites with "${file.name}"?`, { title: 'Replace the video?', ok: 'Replace' })) return;

    projectVideoBusy = true;
    input.disabled = true;
    const uploadId = Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
    let offset = 0;
    while (offset < file.size) {
      label.textContent = `Uploading… ${Math.floor(offset / file.size * 100)}%`;
      const end  = Math.min(offset + projectVideo.chunkBytes, file.size);
      const form = new FormData();
      form.append('projectId', projectId);
      form.append('uploadId', uploadId);
      form.append('offset', offset);
      form.append('total', file.size);
      form.append('chunk', file.slice(offset, end), 'chunk');
      const answer = await sendVideoChunk(form);
      offset = answer.resumeAt ?? end;
    }
    showToast('Video uploaded and on the sites.', 'success');
    await loadProjectVideo(projectId);
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  } finally {
    projectVideoBusy = false;
    label.textContent = original;
    input.value = '';
    renderProjectVideo();
  }
}

async function deleteProjectVideo() {
  if (!await askConfirm('Take this video off the /puzzles shelf, hello and giveaway pages? The file on frenikadevon.com is deleted.',
                        { title: 'Remove the video?', ok: 'Remove', danger: true })) return;
  try {
    const res  = await fetch(`/api/project-video.php?projectId=${projectId}`, { method: 'DELETE' });
    const data = await panelJson(res);
    if (!data.ok) throw new Error(data.error || 'Could not remove the video');
    showToast('Video removed from the sites.', 'success');
    await loadProjectVideo(projectId);
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

/**
 * Copy the image into <the project's Dropbox folder>/Images
 * (api/dropbox-images.php → lib/dropbox.php): the original plus every size, or
 * just `variant` when one crop was replaced. Runs after every upload and from
 * the Save to Dropbox button. The image is already saved here, so any failure
 * is a toast. Uses the SAVED Dropbox field, like the other links. Never throws.
 */
async function saveImagesToDropbox(variant = '') {
  if (!projectId) return;
  const btn = document.getElementById('productImageDropboxBtn');
  if (btn) btn.disabled = true;
  try {
    const res  = await fetch('/api/dropbox-images.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, variant }),
    });
    const data = await res.json().catch(() => ({ reason: res.status >= 500
      ? `the server was busy (HTTP ${res.status})` : `HTTP ${res.status}` }));
    if (data.ok) {
      const n = data.saved.length;
      showToast(`Saved ${n === 1 ? data.saved[0] : n + ' image files'} to Dropbox: ${data.folder}`, 'success');
    } else if (data.skipped) {
      const hint = data.reason === 'the project has no Dropbox folder'
        ? ' — add its folder link, save, then press Save to Dropbox' : '';
      showToast(`Not saved to Dropbox: ${data.reason}${hint}.`, 'info');
    } else {
      showToast(`Image not saved to Dropbox: ${data.reason || 'unknown error'}. Press Save to Dropbox to retry.`, 'error');
    }
  } catch (err) {
    console.error('Dropbox copy failed', err);
    showToast('Could not reach the server to save the image to Dropbox. Press Save to Dropbox to retry.', 'error');
  } finally {
    if (btn) btn.disabled = false;
  }
}

async function deleteProjectImage() {
  if (!await askConfirm('Remove this project’s image and every size cut from it?',
                        { title: 'Remove the image?', ok: 'Remove', danger: true })) return;
  const btn = document.getElementById('productImageDeleteBtn');
  btn.textContent = 'Removing…';
  btn.disabled = true;
  try {
    const res  = await fetch(`/api/project-image.php?projectId=${projectId}`, { method: 'DELETE' });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Could not remove the image');
    projectImage = data;
    showToast('Image removed.', 'success');
    syncLandingImage(projectId);   // the landing page goes back to its own picture
  } catch (err) {
    showToast(err.message, 'error');
  }
  btn.textContent = 'Remove';
  btn.disabled = false;
  renderProjectImage();
  renderHelloFeatured();
  renderQuickCard();
  loadProjectTodos(projectId);
}

// ── ⭐ Feature on hello ───────────────────────────────────────────────────────
// Puts this project in the featured tile at the top of hello.frenikadevon.com
// (api/hello-featured.php → frenikadevon's featured-api.php). One slot: pressing
// it REPLACES whatever is there. The button links to this project's pretty
// /go/<channel>/<slug> link, so it follows any later listing fix. Enabled only
// when the SAVED project has what the tile needs — the endpoint re-checks.

let helloFeatured = null;   // the last GET answer, or null

async function loadHelloFeatured(id) {
  try {
    helloFeatured = await panelJson(await fetch(`/api/hello-featured.php?projectId=${id}`));
  } catch (err) {
    console.error('Failed to check the hello featured slot', err);
    helloFeatured = { available: false, reason: err.message };
  }
  renderHelloFeatured();
}

function renderHelloFeatured() {
  const hint = document.getElementById('helloFeaturedHint');
  if (!hint) return;
  const hasSquare = !!projectImage?.variants?.square?.exists;

  const missing = [];
  if (!savedSlug) missing.push('a saved slug');
  if (!hasSquare) missing.push('a product image');

  ['etsy', 'patreon'].forEach(channel => {
    const btn = document.getElementById(channel === 'etsy' ? 'featureEtsyBtn' : 'featurePatreonBtn');
    btn.disabled = !isEditMode || !savedSlug || !hasSquare || !savedListings[channel];
    btn.title    = !savedListings[channel] ? `Add and save the ${channel === 'etsy' ? 'Etsy' : 'Patreon'} Listing first` : '';
  });

  const set = (text, cls = 'form-hint') => { hint.textContent = text; hint.className = cls; };
  if (!isEditMode) return set('Save the project first.', 'form-hint is-muted');

  let status = '';
  if (!helloFeatured) status = 'Checking the hello page…';
  else if (helloFeatured.available === false) status = `Could not check the hello page — ${helloFeatured.reason || 'frenikadevon did not answer'}.`;
  else if (helloFeatured.featured && helloFeatured.current?.pinned) status = '📌 Pinned to the hello page. It stays until you press Unpin; then the newest release takes over again.';
  else if (helloFeatured.featured) status = '⭐ On the hello page now as the newest release (automatic).';
  else if (helloFeatured.current?.title) status = `Hello shows “${helloFeatured.current.title}”${helloFeatured.current.pinned ? ' (pinned)' : ' automatically, as the newest release'}. This project takes the tile on its release date if it is the newest then; Feature pins it now.`;
  const unpin = document.getElementById('unpinHelloBtn');
  if (unpin) unpin.style.display = helloFeatured?.current?.pinned ? '' : 'none';

  if (missing.length) status = `Needs ${missing.join(' and ')} before it can be featured. ${status}`;
  set(status.trim(), helloFeatured?.featured ? 'form-hint' : (missing.length ? 'form-hint is-warn' : 'form-hint'));
}

async function featureOnHello(button) {
  const channel  = button.dataset.channel;
  const current  = helloFeatured?.current?.title;
  if (current && !helloFeatured.featured
      && !await askConfirm(`Replace “${current}” as the featured product on the hello page?`, { title: 'Replace the featured product?', ok: 'Replace' })) return;

  const original = button.textContent;
  button.disabled    = true;
  button.textContent = 'Featuring…';
  try {
    const res  = await fetch('/api/hello-featured.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, channel }),
    });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) throw new Error(data.error || 'Could not feature it');
    helloFeatured = { available: true, featured: true, current: { ...data.current, pinned: true }, pageUrl: data.pageUrl };
    showToast('Pinned to the hello page.', 'success');
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  } finally {
    button.textContent = original;
    renderHelloFeatured();
  }
}

/** Unpin the hello tile: it goes back to showing the newest release on its own. */
async function unpinHello() {
  try {
    const res  = await fetch(`/api/hello-featured.php?projectId=${projectId}`, { method: 'DELETE' });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) throw new Error(data.error || 'Could not unpin');
    showToast('Unpinned — hello shows the newest release again.', 'success');
  } catch (err) {
    showToast(err.message, 'error');
  }
  loadHelloFeatured(projectId);
}

// ── 📱 Hello Quick Cards ─────────────────────────────────────────────────────
// The phone-only cards at the top of hello.frenikadevon.com: this project's
// square image + its Short Blurb, linking to /go/etsy/<slug> (or Patreon when
// there is no Etsy listing). api/hello-quick-cards.php → frenikadevon's
// quick-cards-api.php. Pressing it again refreshes the card (new blurb/image).
// Built from SAVED state — the endpoint re-reads the project.

let quickCard = null;   // the last GET answer, or null

function updateShortBlurbCount() {
  const input = document.getElementById('shortBlurb');
  const count = document.getElementById('shortBlurbCount');
  if (!input || !count) return;
  count.textContent = `${input.value.length} / 75`;
}

async function loadQuickCard(id) {
  try {
    quickCard = await panelJson(await fetch(`/api/hello-quick-cards.php?projectId=${id}`));
  } catch (err) {
    console.error('Failed to check the hello Quick Cards', err);
    quickCard = { available: false, reason: err.message };
  }
  renderQuickCard();
}

function renderQuickCard() {
  const hint = document.getElementById('quickCardHint');
  if (!hint) return;
  const add    = document.getElementById('quickCardAddBtn');
  const remove = document.getElementById('quickCardRemoveBtn');
  const hasSquare = !!projectImage?.variants?.square?.exists;
  const set = (text, cls = 'form-hint') => { hint.textContent = text; hint.className = cls; };

  const missing = [];
  if (!savedSlug) missing.push('a saved slug');
  if (!savedShortBlurb) missing.push('a saved Short Blurb');
  if (!savedSpecialLink && !savedStoreLink && !savedListings.etsy && !savedListings.patreon) {
    missing.push('a listing link under eCommerce Platforms');
  }
  if (!hasSquare) missing.push('a product image');

  const on = !!quickCard?.onCards;
  add.disabled = !isEditMode || missing.length > 0;
  add.textContent = on ? '📱 Update Quick Card' : '📱 Add to Quick Cards';
  remove.style.display = on ? '' : 'none';

  if (!isEditMode) return set('Save the project first.', 'form-hint is-muted');
  let status = '';
  if (!quickCard) status = 'Checking the hello page…';
  else if (quickCard.available === false) status = `Could not check the hello page — ${quickCard.reason || 'frenikadevon did not answer'}.`;
  else if (on) status = '📱 On the hello Quick Cards (phones). Saving updates its Short Blurb and link; press Update after changing the image.';
  else status = 'Not on the hello Quick Cards yet. Once added it shows from its release date.';
  const typed = document.getElementById('shortBlurb').value.trim();
  if (typed !== savedShortBlurb) status = `Save to use the new Short Blurb. ${status}`;
  if (savedSpecialLink) status = `Links to the Special Page (${savedSpecialLink}). ${status}`;
  if (missing.length) status = `Needs ${missing.join(', ')} before it can be added. ${status}`;
  set(status.trim(), missing.length ? 'form-hint is-warn' : 'form-hint');
}

async function addQuickCard(button) {
  button.disabled    = true;
  button.textContent = 'Sending…';
  try {
    const res  = await fetch('/api/hello-quick-cards.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId }),
    });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) throw new Error(data.error || 'Could not add it');
    quickCard = { available: true, onCards: true, pageUrl: data.pageUrl };
    showToast(data.added ? 'Added to the hello Quick Cards.' : 'Quick Card updated.', 'success');
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  } finally {
    renderQuickCard();
  }
}

async function removeQuickCard() {
  if (!await askConfirm('Take this project off the hello Quick Cards?', { title: 'Remove the Quick Card?', ok: 'Remove', danger: true })) return;
  try {
    const res  = await fetch(`/api/hello-quick-cards.php?projectId=${projectId}`, { method: 'DELETE' });
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (!res.ok || !data.ok) throw new Error(data.error || 'Could not remove it');
    showToast('Removed from the hello Quick Cards.', 'success');
  } catch (err) {
    showToast(err.message, 'error');
  }
  loadQuickCard(projectId);
}

// ── Elimination type ─────────────────────────────────────────────────────────
// Which KIND of elimination puzzle this is. The VALUES are frenikadevon's own
// keys ('suspect' / 'code') because they are posted straight across as a shelf
// card's badge — window.ELIMINATION_TYPES comes from config/puzzle-vault.php via
// project-form.php, so this file holds no copy of them to drift.
//
// '' is a real, selectable value: the column is nullable, every project that
// predates it has nothing, and frenikadevon treats an unknown type as "no
// badge" rather than an error. A radio group with nothing checked could not be
// un-chosen once set, hence an explicit None.

function renderEliminationTypes(selected = '') {
  const toggle = document.getElementById('eliminationTypeToggle');
  const types  = window.ELIMINATION_TYPES || {};
  const value  = String(selected ?? '').toLowerCase();

  const options = [['', '— None —'], ...Object.entries(types)];
  toggle.innerHTML = options.map(([key, label]) => `
    <label class="segmented-option">
      <input type="radio" name="eliminationType" value="${escapeAttr(key)}"${key === value ? ' checked' : ''}>
      <span>${escapeHtml(label)}</span>
    </label>
  `).join('');
}

function getEliminationType() {
  const checked = document.querySelector('input[name="eliminationType"]:checked');
  return checked ? checked.value : '';
}

// ── Difficulty ───────────────────────────────────────────────────────────────
// How hard this is to solve. A dropdown rather than a segmented toggle like the
// two above: five options with labels this long would wrap to three rows of
// pills, and unlike the Type toggle there is nothing to compare at a glance —
// you pick one and move on.
//
// The VALUES are keys ('snacks'), because they are posted straight across as a
// shelf card's rating; window.DIFFICULTY_LEVELS comes from config/puzzle-vault.php
// via project-form.php, so this file holds no copy of them to drift. The stars
// in each label are drawn from the level's own star count rather than its
// position in the list, matching how the shelf draws them.
//
// '' is a real, selectable value: the column is nullable, every project that
// predates it has nothing, and frenikadevon treats an unknown key as "no
// rating". Shown for every product type — see the note in project-form.php.

function renderDifficulties(selected = '') {
  const select = document.getElementById('difficulty');
  const levels = window.DIFFICULTY_LEVELS || {};
  const value  = String(selected ?? '').toLowerCase();

  const options = [['', '— None —'], ...Object.entries(levels).map(([key, [label, stars]]) =>
    [key, `${'★'.repeat(stars)}${'☆'.repeat(5 - stars)}  ${label}`]
  )];

  select.innerHTML = options.map(([key, label]) => `
    <option value="${escapeAttr(key)}"${key === value ? ' selected' : ''}>${escapeHtml(label)}</option>
  `).join('');
  renderSeasonInfo();
}

// The chosen season's range and holidays, from the registry (Seasons table).
function renderSeasonInfo() {
  const el = document.getElementById('seasonInfo');
  if (!el) return;
  const key = document.getElementById('season').value;
  const s   = (registryForm?.seasonDates || []).find(x => x.key === key);
  if (!key || !s || s.source === 'none') { el.textContent = ''; return; }
  if (!s.range) {
    el.innerHTML = `No date range entered for ${escapeHtml(s.label)} yet — add it on <a href="registry.php">Registry › Seasons &amp; Holidays</a>.`;
    return;
  }
  const holidays = (s.holidays || []).map(h => `${escapeHtml(h.name)} ${h.start ? fmtRegDate(h.start) : '(no date)'}`).join(', ');
  const lead = s.leadWindow ? ` List it between ${fmtRegDate(s.leadWindow.from)} and ${fmtRegDate(s.leadWindow.to)}.` : '';
  el.innerHTML = `${fmtRegDate(s.range.start)} – ${fmtRegDate(s.range.end)}${holidays ? ` · ${holidays}` : ''}.${lead}`;
}

function fmtRegDate(d) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(d || ''));
  if (!m) return '';
  return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]))
    .toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
}

// ── Registry panel (Channel & Launch, sql/049) ───────────────────────────────
// Channel, hook, audience, release spine, the release platforms other than
// Etsy and Patreon, and the read-only anchor date / readiness. Filled from one
// GET api/registry.php?resource=form. The section stays hidden when that
// fails or the registry isn't set up, and the save then sends none of these
// fields, so nothing saved is cleared.

let registryForm = null;
let registryFormLoaded = false;
const PLATFORM_ROLES = { early_access: 'Early access', launch: 'Launch', sustain: 'Sustain', sale: 'Sale' };
const PLATFORM_STATUSES = { planned: 'Planned', live: 'Live', retired: 'Retired' };

async function loadRegistryForm(id) {
  try {
    const res = await fetch(`/api/registry.php?resource=form${id ? `&projectId=${encodeURIComponent(id)}` : ''}`);
    if (!res.ok) return;
    registryForm = await res.json();
  } catch (err) {
    return;
  }
  // The season list comes from the registry once its table is filled.
  if (registryForm.seasons && Object.keys(registryForm.seasons).length) {
    window.SEASONS = registryForm.seasons;
    renderSeasons(document.getElementById('season').value);
  } else {
    renderSeasonInfo();
  }
  if (!registryForm.ready) return;
  registryFormLoaded = true;
  document.getElementById('registrySection').style.display = '';
  ['hookGroup', 'audienceGroup', 'spineGroup'].forEach(g => {
    document.getElementById(g).style.display = registryForm.hasFields ? '' : 'none';
  });
  const proj = registryForm.project;
  // Same rule as api/hello-quick-cards.php: the first saved store row with a
  // link (Etsy / Patreon: any value; other stores: an http(s) URL).
  const firstStore = (proj?.stores || []).find(s => {
    const link = (s.listingUrl || '').trim();
    return link && (s.slug === 'etsy' || s.slug === 'patreon' || /^https?:\/\/\S+$/i.test(link));
  });
  savedStoreLink = firstStore ? firstStore.listingUrl.trim() : '';
  renderQuickCard();
  renderChannelSelect(proj ? proj.channelID : null);
  renderOtherPlatforms(proj ? (proj.stores || proj.otherPlatforms || []) : []);
  // The Etsy release-date history sits under the platforms now.
  const history = document.getElementById('releaseHistory');
  if (history) document.getElementById('salesPlatformsGroup').appendChild(history);
  renderReadiness(proj ? proj.readiness : null);
  registryOnTypeChange(true);
  onProductLineChange();
}

/** The selected product line's channel row from the registry, or null. */
function selectedProductLine() {
  const id = Number(document.getElementById('channelID')?.value || 0);
  return id ? (registryForm?.channels || []).find(c => c.channelID === id) || null : null;
}

/** 'puzzle' | 'mystery' | null: the shelf the selected product line offers (config/registry.php). */
function productLineShelf() {
  const line = selectedProductLine();
  return line ? ((registryForm?.shelfLines || {})[line.slug] || null) : null;
}

/** Show the brand beside the Product Line, and offer that line's shelf. */
function renderProductLineBrand() {
  const line  = selectedProductLine();
  const badge = document.getElementById('productLineBrand');
  if (!badge) return;
  badge.hidden = !line;
  badge.textContent = line ? `Brand: ${line.brandName}` : '';
}

function onProductLineChange() {
  renderProductLineBrand();
  applyProductType(getProductType());   // the shelf rows read the product line
  renderLandingActions();
  loadPuzzleLookups();                  // a line that offers the puzzle shelf asks it once
}

function renderChannelSelect(selected) {
  const select  = document.getElementById('channelID');
  const byBrand = {};
  (registryForm.channels || []).forEach(c => {
    if (!c.isActive && c.channelID !== selected) return;
    (byBrand[c.brandName] = byBrand[c.brandName] || []).push(c);
  });
  select.innerHTML = '<option value="">— None —</option>' + Object.entries(byBrand).map(([brand, list]) =>
    `<optgroup label="${escapeAttr(brand)}">${list.map(c =>
      `<option value="${c.channelID}"${c.channelID === selected ? ' selected' : ''}>${escapeHtml(c.name)}${c.lifecycle === 'dormant' ? ' (dormant)' : ''}</option>`).join('')}</optgroup>`).join('');
}

// Only Sales Platforms (config/registry.php PLATFORM_GROUPS) are offered, Etsy
// and Patreon included. A type sold from its own site (escape room,
// Calculator, Licence) is never on Etsy or Patreon, so those two are left out
// for it. A server without groups sends none, so everything shows.
function salesPlatforms() {
  const offEtsy = isOffEtsyType(getProductType());
  return (registryForm?.platforms || []).filter(p => (!p.group || p.group === 'sales')
    && !(offEtsy && (p.slug === 'etsy' || p.slug === 'patreon')));
}

function platformRowHtml(r) {
  // A row saved earlier may name a platform no longer offered: keep it as its
  // own option, or the select would show (and save) a different one.
  const list = salesPlatforms();
  const own = (registryForm.platforms || []).find(p => p.platformID === Number(r.platformID));
  if (own && !list.includes(own)) list.push(own);
  const opts = list.map(p =>
    `<option value="${p.platformID}"${p.platformID === Number(r.platformID) ? ' selected' : ''}>${escapeHtml(p.name)}</option>`).join('');
  const roles = Object.entries(PLATFORM_ROLES).map(([k, l]) => `<option value="${k}"${k === r.role ? ' selected' : ''}>${l}</option>`).join('');
  const sts = Object.entries(PLATFORM_STATUSES).map(([k, l]) => `<option value="${k}"${k === (r.status || 'planned') ? ' selected' : ''}>${l}</option>`).join('');
  // Etsy and Patreon: the date is the release date and the link the listing
  // (BOUND_STORE_INPUTS), with the pretty-link copy button their old fields had.
  const key   = STORE_SLUG_KEYS[own?.slug] || null;
  const bound = BOUND_STORE_INPUTS[key];
  const dateLabel = bound ? `${own.name} release date` : 'Planned date';
  const linkLabel = bound ? `${own.name} listing` : 'Listing link';
  const copy = bound
    ? `<button type="button" class="btn btn-secondary btn-sm" data-copy-pretty="${key}" title="Copy the pretty ${escapeAttr(own.name)} link" aria-label="Copy the pretty ${escapeAttr(own.name)} link">&#128203;</button>`
    : '';
  // The globe opens the listing link in a new tab, like the other link
  // fields (openableUrl(): http(s) only); off until the box holds one.
  const url  = openableUrl(r.listingUrl);
  const open = `<a class="btn btn-secondary btn-sm btn-open-link" data-open-link target="_blank" rel="noopener noreferrer" role="button"
      ${url ? `href="${escapeAttr(url)}"` : 'aria-disabled="true" tabindex="-1"'}
      title="${escapeAttr(url ? `Open ${url}` : `No ${linkLabel} link to open yet`)}" aria-label="Open the ${escapeAttr(linkLabel)} in a new tab">&#127758;</a>`;
  return `<div class="reg-row reg-row-platform">
    <select class="form-input form-select" data-k="platformID" aria-label="Platform">${opts}</select>
    <select class="form-input form-select" data-k="role" aria-label="Role">${roles}</select>
    <input type="date" class="form-input" data-k="plannedDate" value="${escapeAttr(r.plannedDate || '')}" aria-label="${escapeAttr(dateLabel)}" title="${escapeAttr(dateLabel)}">
    <input type="url" class="form-input" data-k="listingUrl" value="${escapeAttr(r.listingUrl || '')}" placeholder="${escapeAttr(linkLabel)}" aria-label="${escapeAttr(linkLabel)}">
    <select class="form-input form-select" data-k="status" aria-label="Status">${sts}</select>
    <span class="reg-row-links">${open}${copy}</span>
    <button type="button" class="btn btn-secondary btn-sm" data-remove aria-label="Remove platform">✕</button>
  </div>`;
}

/**
 * Paint the rows. An Etsy / Patreon row takes its date and link from the
 * bound inputs whenever they hold something (they are the record), so a
 * date moved elsewhere (an import, the connector, a reschedule) shows here.
 */
function renderOtherPlatforms(rows) {
  document.getElementById('otherPlatforms').innerHTML = (rows || []).map(r => {
    const slug  = (registryForm.platforms || []).find(p => p.platformID === Number(r.platformID))?.slug;
    const bound = BOUND_STORE_INPUTS[STORE_SLUG_KEYS[slug]];
    if (bound) {
      const date = document.getElementById(bound.date).value;
      const link = document.getElementById(bound.link).value;
      r = { ...r, plannedDate: date || r.plannedDate, listingUrl: link || r.listingUrl };
    }
    return platformRowHtml(r);
  }).join('');
  renderCompleteBy();   // a Shopify date lives only in its row
}

/**
 * A row's date or link was typed into: for Etsy / Patreon, write it through to
 * the field it stands for and fire that field's own events, so the countdowns,
 * the history, the Complete By label and the DoD all follow.
 */
function syncBoundStore(row) {
  const bound = BOUND_STORE_INPUTS[storeRowKey(row)];
  if (!bound) return;
  // Only the FIRST row of a store is bound; a duplicate is dropped on save.
  if (storeRowFor(storeRowKey(row)) !== row) return;
  [['date', 'plannedDate'], ['link', 'listingUrl']].forEach(([which, k]) => {
    const target = document.getElementById(bound[which]);
    const value  = row.querySelector(`[data-k="${k}"]`).value.trim();
    if (target.value === value) return;
    target.value = value;
    target.dispatchEvent(new Event('input', { bubbles: true }));
    target.dispatchEvent(new Event('change', { bubbles: true }));
  });
}

/** Repaint what depends on which stores have rows. */
function onStoresChanged() {
  applyEscapeRoomFields(canonicalProductType(getProductType()));
  renderReleaseCountdowns();
  renderDodChecklist();
  renderMysteryShelf();
}

/**
 * Bring an edit-mode project's rows in line with what it holds, once both the
 * project and the registry have loaded. A project whose stores were recorded
 * on the old checkboxes (Details.salesPlatforms) gets a row for each store it
 * lacks, Amazon / Shopify / TPT with their saved link; one never recorded gets
 * the Etsy / Patreon rows it was graded by (defaultSalesPlatforms()). Nothing
 * is saved until the next Save.
 */
function ensureStoreRows() {
  if (!registryFormLoaded || !isEditMode) return;
  const have = new Set(storeRowEls().map(storeRowKey).filter(Boolean));
  const want = salesPlatformsSaved !== null
    ? salesPlatformsSaved
    : ((have.has('etsy') || have.has('patreon')) ? [] : defaultSalesPlatforms(getProductType()));
  const slugFor = Object.fromEntries(Object.entries(STORE_SLUG_KEYS).map(([slug, key]) => [key, slug]));
  const add = want.filter(k => !have.has(k)).map(k => {
    const p = (registryForm.platforms || []).find(x => x.slug === slugFor[k]);
    if (!p) return '';
    const bound = BOUND_STORE_INPUTS[k];
    return platformRowHtml({
      platformID: p.platformID, role: k === 'patreon' ? 'early_access' : 'launch', status: 'planned',
      plannedDate: bound ? document.getElementById(bound.date).value : null,
      listingUrl:  bound ? document.getElementById(bound.link).value : (savedStoreLinks[k] || null),
    });
  }).join('');
  if (add) {
    document.getElementById('otherPlatforms').insertAdjacentHTML('beforeend', add);
    onStoresChanged();
  }
}

function readOtherPlatforms() {
  return [...document.querySelectorAll('#otherPlatforms .reg-row')].map(row => ({
    platformID:  Number(row.querySelector('[data-k="platformID"]').value),
    role:        row.querySelector('[data-k="role"]').value,
    plannedDate: row.querySelector('[data-k="plannedDate"]').value || null,
    listingUrl:  row.querySelector('[data-k="listingUrl"]').value.trim() || null,
    status:      row.querySelector('[data-k="status"]').value,
  }));
}

function typeRegistry() {
  if (!registryForm) return null;
  return registryForm.types?.[canonicalProductType(getProductType()).toLowerCase()] || null;
}

// The type's defaults: a new project (or one loaded with no channel) gets the
// type's default channel; the hint lists the type's default platforms.
function registryOnTypeChange(initial = false) {
  if (!registryFormLoaded) return;
  const t = typeRegistry();
  const channel = document.getElementById('channelID');
  if (t && t.defaultChannelID && !channel.value && (!isEditMode || initial)) {
    channel.value = String(t.defaultChannelID);
  }
  const defs = t?.defaultPlatforms || [];
  document.getElementById('typePlatformsHint').textContent = defs.length
    ? `This type's defaults: ${defs.map(d => `${d.platform} (${PLATFORM_ROLES[d.role] || d.role})`).join(', ')}.` : '';
  const spine = { early_access: 'Early access', teaser_only: 'Teaser → launch → sustain', evergreen: 'Evergreen', none: 'None' };
  document.getElementById('spineHint').textContent = t?.spineVariant ? `The type's spine: ${spine[t.spineVariant] || t.spineVariant}.` : '';
  renderEvergreen();
  renderProductLineBrand();   // a type's default line may just have been filled in
}

function renderEvergreen() {
  const t   = typeRegistry();
  const eff = document.getElementById('spineOverride').value || t?.spineVariant || '';
  const cad = document.getElementById('evergreenCadence');
  document.getElementById('evergreenGroup').style.display = (eff === 'evergreen' || cad.value) ? '' : 'none';
}

function renderReadiness(r) {
  const panel = document.getElementById('readinessPanel');
  if (!r) { panel.style.display = 'none'; return; }
  panel.style.display = '';
  document.getElementById('anchorDate').textContent   = r.anchorDate ? fmtRegDate(r.anchorDate) : 'not set';
  document.getElementById('anchorSource').textContent = r.anchorDate ? `(from the ${r.anchorSource})` : '';
  document.getElementById('readinessList').innerHTML = r.ok
    ? '<p class="readiness-ok">Ready for marketing to be generated.</p>'
    : `<p>Before marketing can be generated (as of the last save), this still needs: <strong>${r.labels.map(escapeHtml).join(', ')}</strong>.</p>`;
}

document.addEventListener('DOMContentLoaded', () => {
  document.getElementById('season').addEventListener('change', renderSeasonInfo);
  document.getElementById('spineOverride').addEventListener('change', renderEvergreen);
  document.getElementById('channelID').addEventListener('change', onProductLineChange);
  // A new row picks the first sales platform not already listed. An Etsy or
  // Patreon row starts from the release date and listing already typed.
  const newStoreRow = (platformID, role) => {
    const p = (registryForm.platforms || []).find(x => x.platformID === platformID);
    const bound = BOUND_STORE_INPUTS[STORE_SLUG_KEYS[p?.slug]];
    return platformRowHtml({ platformID, role, status: 'planned',
      plannedDate: bound ? document.getElementById(bound.date).value : null,
      listingUrl:  bound ? document.getElementById(bound.link).value : null });
  };
  document.getElementById('addPlatformBtn').addEventListener('click', () => {
    const have = new Set(readOtherPlatforms().map(r => r.platformID));
    const next = salesPlatforms().find(p => !have.has(p.platformID)) || salesPlatforms()[0];
    if (!next) return;
    document.getElementById('otherPlatforms').insertAdjacentHTML('beforeend',
      newStoreRow(next.platformID, next.slug === 'patreon' ? 'early_access' : 'launch'));
    onStoresChanged();
  });
  document.getElementById('usePlatformDefaultsBtn').addEventListener('click', () => {
    const have    = new Set(readOtherPlatforms().map(r => r.platformID));
    const allowed = new Set(salesPlatforms().map(p => p.platformID));
    const add = (typeRegistry()?.defaultPlatforms || []).filter(d => allowed.has(d.platformID) && !have.has(d.platformID));
    if (!add.length) { showToast('Nothing to add: the type has no default sales platforms, or they are already listed.', 'info'); return; }
    document.getElementById('otherPlatforms').insertAdjacentHTML('beforeend',
      add.map(d => newStoreRow(d.platformID, d.role)).join(''));
    onStoresChanged();
  });
  const storeList = document.getElementById('otherPlatforms');
  storeList.addEventListener('click', e => {
    if (e.target.matches('[data-remove]')) {
      e.target.closest('.reg-row').remove();
      onStoresChanged();
      return;
    }
    // The globe is a real link (setOpenLink()), so the browser opens it; an
    // off one has no href and goes nowhere.
    if (e.target.closest('[data-open-link]')) return;
    // The pretty-link copy on an Etsy / Patreon row is the old field's button,
    // which still knows whether the saved link would resolve.
    const copy = e.target.closest('[data-copy-pretty]');
    if (copy) {
      const btn = document.getElementById(BOUND_STORE_INPUTS[copy.dataset.copyPretty].copy);
      if (btn && !btn.disabled) btn.click();
      else showToast(btn?.title || 'Save the slug and the listing first.', 'info');
    }
  });
  storeList.addEventListener('input', e => {
    const row = e.target.closest('.reg-row');
    if (row && e.target.matches('[data-k="listingUrl"]')) {
      // Light the globe up only while the box holds an http(s) link.
      const btn = row.querySelector('[data-open-link]');
      const url = openableUrl(e.target.value);
      setOpenLink(btn, url);
      btn.title = url ? `Open ${url}` : (e.target.value.trim() ? 'That value isn’t a link, so there’s nothing to open' : 'No link to open yet');
    }
    if (row && e.target.matches('[data-k="plannedDate"], [data-k="listingUrl"]')) syncBoundStore(row);
    if (row && e.target.matches('[data-k="plannedDate"]')) renderCompleteBy();
  });
  storeList.addEventListener('change', e => {
    const row = e.target.closest('.reg-row');
    if (!row) return;
    if (e.target.matches('[data-k="platformID"]')) {
      // Re-draw the row for its new platform. Becoming Etsy / Patreon keeps
      // what was typed in the row when there is something, otherwise it
      // shows the release date and listing already on file.
      const cur = {
        platformID:  Number(e.target.value),
        role:        row.querySelector('[data-k="role"]').value,
        status:      row.querySelector('[data-k="status"]').value,
        plannedDate: row.querySelector('[data-k="plannedDate"]').value,
        listingUrl:  row.querySelector('[data-k="listingUrl"]').value,
      };
      const p = (registryForm.platforms || []).find(x => x.platformID === cur.platformID);
      const bound = BOUND_STORE_INPUTS[STORE_SLUG_KEYS[p?.slug]];
      if (bound) {
        cur.plannedDate = cur.plannedDate || document.getElementById(bound.date).value;
        cur.listingUrl  = cur.listingUrl  || document.getElementById(bound.link).value;
      }
      row.insertAdjacentHTML('afterend', platformRowHtml(cur));
      const fresh = row.nextElementSibling;
      row.remove();
      syncBoundStore(fresh);
      onStoresChanged();
    } else if (e.target.matches('[data-k="plannedDate"], [data-k="listingUrl"]')) {
      syncBoundStore(row);
    }
  });
});

// ── Season ───────────────────────────────────────────────────────────────────
// The time of year the product is made for. window.SEASONS (key → label) comes
// from config/seasons.php via project-form.php, so this file holds no copy.
// '' is "not set", which is a different answer from Anytime. A saved key that
// is no longer in the list still renders, so a save can't quietly drop it.

function renderSeasons(selected = '') {
  const select  = document.getElementById('season');
  const seasons = window.SEASONS || {};
  const value   = String(selected ?? '');

  const options = [['', '— None —'], ...Object.entries(seasons)];
  if (value && !(value in seasons)) options.push([value, value]);

  select.innerHTML = options.map(([key, label]) => `
    <option value="${escapeAttr(key)}"${key === value ? ' selected' : ''}>${escapeHtml(label)}</option>
  `).join('');
}

// ── The Create Puzzle dialog ─────────────────────────────────────────────────

function openPuzzleModal() {
  document.getElementById('puzzleJsonInput').value = '';
  document.getElementById('puzzleFileInput').value = '';
  setPuzzleMsg('');
  document.getElementById('puzzleModal').style.display = 'flex';
  document.getElementById('puzzleJsonInput').focus();
}

function closePuzzleModal() {
  document.getElementById('puzzleModal').style.display = 'none';
}

function setPuzzleMsg(text, kind = '') {
  const el = document.getElementById('puzzleModalMsg');
  el.textContent = text;
  el.className   = `landing-modal-msg${kind ? ' ' + kind : ''}`;
}

/** Upload the JSON, create the puzzle, then adopt the code it comes back with. */
async function submitPuzzle() {
  const raw = document.getElementById('puzzleJsonInput').value.trim();
  if (!raw) {
    setPuzzleMsg('Paste the Project Data JSON, or choose a .json file.', 'is-error');
    return;
  }

  // Parsed here so a malformed file fails instantly, before any network call.
  let puzzle;
  try {
    puzzle = JSON.parse(raw);
  } catch (err) {
    setPuzzleMsg(`That isn't valid JSON: ${err.message}`, 'is-error');
    return;
  }
  if (!puzzle || typeof puzzle !== 'object' || Array.isArray(puzzle)) {
    setPuzzleMsg('The JSON must be a single object describing one project.', 'is-error');
    return;
  }

  const btn = document.getElementById('puzzleSubmitBtn');
  btn.disabled = true;
  btn.textContent = 'Creating...';
  setPuzzleMsg('Creating the puzzle in the vault…');

  try {
    const res = await fetch('/api/puzzle-create.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, puzzle }),
    });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to create the puzzle');

    // The server has already written both codes; mirror them into the form so a
    // later save doesn't put the old (empty) values back over them.
    document.getElementById('accessCode').value = data.code;
    if (data.solutionCode) document.getElementById('solutionCode').value = data.solutionCode;

    savedPuzzleCode = data.code;
    vaultState = {
      ...(vaultState ?? {}),
      code:           data.code,
      solutionCode:   data.solutionCode || '',
      links:          Array.isArray(data.links) ? data.links : [],
      linked:         true,
      vaultAvailable: true,
      puzzle: { id: data.id, title: data.title, hints: data.hints, solutionCode: data.solutionCode || '' },
    };

    renderPuzzleVault();
    // Solution code is a Definition of Done item for puzzles, so repaint it.
    renderDodChecklist();

    closePuzzleModal();
    const hints = `${data.hints} hint${data.hints === 1 ? '' : 's'}`;
    showToast(`Puzzle ${data.code} created in the vault with ${hints}.`
      + (data.imageSent ? ' Product image sent as its banner.' : ''), 'success');
    if (data.warning) showToast(data.warning, 'error');
  } catch (err) {
    console.error(err);
    setPuzzleMsg(err.message, 'is-error');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Create Puzzle';
  }
}

// ── Import Tasks / Import Content / Import Dates ─────────────────────────────
// For a project with no Project Data file: take the skill's standalone
// Marketing Timeline.json or Content Calendar.json and send it through the SAME
// endpoints the bundle import uses, with this project's id. The server then
// stamps the saved project name onto every item — category for a task, product
// for a post — which is what links them here (api/project-action-items.php
// matches tasks by category = project name). A whole Project Data.json is
// accepted too; the matching section is picked out of it.
//
// Import Dates is the same idea for the Important Dates card. The skills write
// no standalone dates file, so it takes the Project Data.json and sends its
// importantDates to the PUT the bundle import uses. Its answer has a different
// shape, so it has its own submit (submitDatesImport()).

let savedProjectName = '';   // Projects.projectName as the SERVER has it
let savedReleaseDate = '';   // Projects.releaseDate (Etsy) as the SERVER has it
let linkedImportKind = 'tasks';

const LINKED_IMPORTS = {
  tasks: {
    title:       'Import Tasks',
    button:      'importTasksBtn',
    target:      'Priorities',
    file:        'Marketing Timeline JSON',
    sections:    ['schedule', 'marketing'],
    endpoint:    '/api/marketing-sync.php',
    noun:        ['task', 'tasks'],
    placeholder: '{ "import_type": "schedule", "version": "1.0", "items": [ { "title": "...", "due_date": "2026-10-01" } ] }',
  },
  content: {
    title:       'Import Content',
    button:      'importContentBtn',
    target:      'Content Generator',
    file:        'Content Calendar JSON',
    sections:    ['content_calendar', 'content'],
    endpoint:    '/api/content-sync.php',
    noun:        ['post', 'posts'],
    placeholder: '{ "type": "content_calendar", "version": "1.0", "product": "...", "items": [ { "platform": "Instagram", "caption": "..." } ] }',
  },
  dates: {
    title:       'Import Dates',
    button:      'importDatesBtn',
    file:        'Project Data JSON',
    placeholder: '{ "importantDates": { "email_coming_soon": "2026-09-12", "blog_post": "2026-09-15", "email_available_now": "2026-09-19" } }',
  },
};

// The Content Guide (Content Generator) finds a project's page by its slug
// (the guide's tracker_slug), or by its name when the project has no slug.
const CONTENT_GUIDE_URL = 'https://content.frenikadevon.com/#guide=';

/** Every button needs a SAVED project: the link is the name the server has. */
function renderLinkedImportButtons() {
  const ready = !!projectId && savedProjectName !== '';
  const guide = document.getElementById('contentGuideLink');
  guide.style.display = ready ? '' : 'none';
  guide.href  = ready ? CONTENT_GUIDE_URL + encodeURIComponent(savedSlug || savedProjectName) : '#';
  guide.title = `Step-by-step recipes for every post planned for "${savedProjectName}"`;
  for (const [kind, cfg] of Object.entries(LINKED_IMPORTS)) {
    const btn = document.getElementById(cfg.button);
    btn.disabled = !ready;
    btn.title = !ready
      ? 'Save the project first — imports are filed under its saved name'
      : kind === 'dates'
        ? 'Adds the dates in this project’s Project Data JSON to its Important Dates'
        : `Files every imported item under "${savedProjectName}"`;
  }
}

function openLinkedImportModal(kind) {
  const cfg = LINKED_IMPORTS[kind];
  linkedImportKind = kind;
  datesImportAck   = null;
  document.getElementById('linkedImportTitle').textContent = cfg.title;
  document.getElementById('linkedImportSubtitle').innerHTML = kind === 'dates'
    ? `Upload this project's <strong>Project Data JSON</strong> (or paste it, or just its ` +
      `<code>importantDates</code>, below). Its dates are added to this project's ` +
      `<strong>Important Dates</strong> exactly as a Project Data import would add them. ` +
      `Dates the file doesn't mention are left alone.`
    : `Upload this project's <strong>${cfg.file}</strong> (or its Project Data JSON, or paste either below). ` +
      `Every ${cfg.noun[0]} is added to <strong>${cfg.target}</strong> under ` +
      `<strong>${escapeHtml(savedProjectName)}</strong>, exactly as a Project Data import would file it.`;
  const input = document.getElementById('linkedImportInput');
  input.value       = '';
  input.placeholder = cfg.placeholder;
  document.getElementById('linkedImportFileInput').value = '';
  document.getElementById('linkedImportSubmitBtn').textContent = cfg.title;
  setLinkedImportMsg('');
  document.getElementById('linkedImportModal').style.display = 'flex';
  input.focus();
}

function closeLinkedImportModal() {
  document.getElementById('linkedImportModal').style.display = 'none';
}

function setLinkedImportMsg(text, kind = '') {
  const el = document.getElementById('linkedImportMsg');
  el.textContent = text;
  el.className   = `landing-modal-msg${kind ? ' ' + kind : ''}`;
}

/**
 * Pull the items array out of whatever was pasted: the standalone file
 * ({import_type:"schedule"} / {type:"content_calendar"}), a Project Data bundle
 * (the matching import_type sections, merged), or a bare array of items.
 * Returns null when nothing recognisable is there.
 */
function extractLinkedImportItems(data, cfg) {
  const isSection = el => el && typeof el === 'object' && !Array.isArray(el)
    && (cfg.sections.includes(el.import_type) || cfg.sections.includes(el.type));

  if (Array.isArray(data)) {
    const isBundle = data.some(el => el && typeof el.import_type === 'string');
    if (!isBundle) return data;
    const sections = data.filter(isSection);
    return sections.length ? sections.flatMap(el => Array.isArray(el.items) ? el.items : []) : null;
  }
  if (data && typeof data === 'object' && Array.isArray(data.items)) {
    // An envelope of the OTHER kind is a wrong file, not an empty one.
    const tag = data.import_type ?? data.type;
    if (tag && !cfg.sections.includes(tag)) return null;
    return data.items;
  }
  return null;
}

async function submitLinkedImport() {
  const cfg = LINKED_IMPORTS[linkedImportKind];
  const raw = document.getElementById('linkedImportInput').value.trim();
  if (!raw) {
    setLinkedImportMsg(`Paste the ${cfg.file}, or choose a .json file.`, 'is-error');
    return;
  }

  let data;
  try {
    data = JSON.parse(raw);
  } catch (err) {
    setLinkedImportMsg(`That isn't valid JSON: ${err.message}`, 'is-error');
    return;
  }

  // Dates go to their own endpoint and come back in their own shape.
  if (linkedImportKind === 'dates') {
    await submitDatesImport(data, raw);
    return;
  }

  const items = extractLinkedImportItems(data, cfg);
  if (items === null) {
    setLinkedImportMsg(`No ${cfg.noun[1]} found — this doesn't look like a ${cfg.file}.`, 'is-error');
    return;
  }
  if (items.length === 0) {
    setLinkedImportMsg(`The file has no ${cfg.noun[1]} in it.`, 'is-error');
    return;
  }

  const btn = document.getElementById('linkedImportSubmitBtn');
  btn.disabled = true;
  btn.textContent = 'Importing...';
  setLinkedImportMsg(`Sending ${items.length} ${cfg.noun[items.length === 1 ? 0 : 1]} to ${cfg.target}…`);

  try {
    // Unlike the bundle import this is NOT best-effort: the button was pressed
    // and is being waited on, so any failure is reported in the dialog.
    const res = await fetch(cfg.endpoint, {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId, items }),
    });
    const result = await res.json().catch(() => ({}));
    if (!res.ok)        throw new Error(result.detail || result.error || `HTTP ${res.status}`);
    if (!result.synced) throw new Error(result.reason || `${cfg.target} did not accept the import`);

    const n       = result.imported || 0;
    const skipped = result.skipped || 0;
    let msg = `${n} ${cfg.noun[n === 1 ? 0 : 1]} added to ${cfg.target} under "${savedProjectName}".`;
    if (skipped) msg += ` ${skipped} already there (skipped).`;
    // Campaign tasks that joined one another product already had (lib/campaigns.php).
    const joined = result.joined || 0;
    if (joined) msg += ` ${joined} combined with ${joined === 1 ? 'a campaign task' : 'campaign tasks'} already planned.`;

    closeLinkedImportModal();
    showToast(msg, 'success');
    // Which campaign tasks were shared or started, then what the server corrected
    // (a task's brand, a duration Priorities won't take).
    const notes = (result.campaignNotes || []).concat(result.warnings || []);
    notes.slice(0, 8).forEach((w, i) => setTimeout(() => showToast(w, 'info'), 3800 * (i + 1)));
    if (linkedImportKind === 'tasks') await loadActionItems(projectId);
    // The calendar's Pinterest entries also fill this project's Pinterest card.
    if (linkedImportKind === 'content' && items.some(i => String(i?.platform || '').toLowerCase() === 'pinterest')) {
      try {
        const pr = await fetch(`/api/project-pins.php?projectId=${projectId}`, {
          method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ items }),
        });
        const pd = await pr.json().catch(() => ({}));
        if (!pr.ok) showToast(`Pins not saved to the Pinterest card: ${pd.detail || pd.error || `HTTP ${pr.status}`}`, 'error');
        await loadProjectPins(projectId);
      } catch (e) {
        showToast(`Pins not saved to the Pinterest card: ${e.message}`, 'error');
      }
    }
  } catch (err) {
    console.error(err);
    setLinkedImportMsg(err.message, 'is-error');
  } finally {
    btn.disabled = false;
    btn.textContent = cfg.title;
  }
}

function readLinkedImportFile(file) {
  if (!file) return;
  const reader = new FileReader();
  reader.onload = () => {
    document.getElementById('linkedImportInput').value = String(reader.result || '');
    resetDatesImportAck();   // a different file is a different question
    setLinkedImportMsg(`Loaded ${file.name}. Review it, then ${LINKED_IMPORTS[linkedImportKind].title}.`);
  };
  reader.onerror = () => setLinkedImportMsg('Could not read that file.', 'is-error');
  reader.readAsText(file);
}

// ── Import Dates ─────────────────────────────────────────────────────────────
//
// The dates go through the same PUT /api/project-dates.php the bundle import
// uses, so they land exactly as that import lands them: known keys get their
// labels and order, custom keys are kept, keys the file doesn't mention are
// left alone, and `patreon_live` also writes Projects.patreonReleaseDate.
//
// THE ONE THING THE BUNDLE DOES THAT THIS CANNOT is save the Etsy release date
// first. Every PUT measures each milestone's offset from the project's SAVED
// release dates (captureDateOffsets()), and a reschedule later moves the
// milestone by that offset. Measured against the wrong date, the formula is
// wrong: correcting the release date afterwards would drag every imported date
// away from the plan. Measured against no date, the Etsy-timed milestones are
// pinned, and won't follow the release until they are imported again. So when
// the saved Etsy date is missing, or differs from the date the file says it was
// planned for, the dialog says so first and asks for a second press (Import
// Anyway).

// The pasted text the release-date warning was shown for. Pressing again on
// the SAME text is the "Import Anyway"; any edit, a new file or a reopened
// dialog asks again.
let datesImportAck = null;

function resetDatesImportAck() {
  if (datesImportAck === null) return;
  datesImportAck = null;
  document.getElementById('linkedImportSubmitBtn').textContent = LINKED_IMPORTS[linkedImportKind].title;
}

/** A plain YYYY-MM-DD out of whatever the file holds for a date, or ''. */
function importedDay(v) {
  const s = String(v ?? '').trim().slice(0, 10);
  return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s : '';
}

/**
 * Could `v` be one entry of a bare dates map: a date, a { date } object, or
 * null (which removes that date)? Only used to recognise a map with no wrapper
 * around it, so a pasted Landing Page JSON isn't read as dates called "title".
 */
function isImportedDateValue(v) {
  if (v === null) return true;
  if (typeof v === 'string') return importedDay(v) !== '';
  if (v && typeof v === 'object' && !Array.isArray(v)) {
    const d = v.date !== undefined ? v.date : v.dateValue;
    return d === null || (d !== undefined && importedDay(d) !== '');
  }
  return false;
}

/**
 * The keys api/project-dates.php will read out of `dates`, by its own rules: a
 * map is keyed by its keys unless an entry names its own `key`; a list's
 * entries name theirs. Used to tell whether an import carried `patreon_live`.
 */
function importedDateKeys(dates) {
  const isList = Array.isArray(dates);
  return Object.entries(dates).map(([k, v]) => String(
    (v && typeof v === 'object' && !Array.isArray(v)) ? (v.key ?? v.dateKey ?? (isList ? '' : k)) : k
  ).trim());
}

/**
 * Pull the dates out of whatever was pasted, plus the Etsy release date the
 * file says they were planned for when it says one:
 *   - a Project Data bundle: its `project` section,
 *   - a project object, or a list of them: `importantDates`, at the top or in
 *     `details`, exactly where the bundle import looks,
 *   - { importantDates: … } or { dates: … },
 *   - the bare map, or list of { key, date }, the endpoint itself takes.
 * Returns { dates, releaseDate } or { error }.
 */
function extractImportedDates(data) {
  let src = data;

  // A bundle, or a list of projects: the one this form is showing. A skill's
  // Project Data.json has exactly one; a file with several is matched by slug.
  if (Array.isArray(data)
      && data.some(el => el && typeof el === 'object' && ('import_type' in el || 'projectName' in el))) {
    const projects = data.filter(el => el && typeof el === 'object'
      && (el.import_type === 'project' || (!('import_type' in el) && 'projectName' in el)));
    if (projects.length === 0) return { error: 'This file has no project section, so no important dates.' };
    src = projects.length === 1 ? projects[0] : projects.find(p => (p.slug ?? '').trim() === savedSlug);
    if (!src) {
      return { error: `This file holds ${projects.length} projects and none has this project's slug `
                    + `("${savedSlug}"). Paste just this project's Project Data.` };
    }
  }

  // A bare list of { key, date } rows.
  if (Array.isArray(src)) {
    const ok = src.length > 0 && src.every(el => el && typeof el === 'object' && !Array.isArray(el)
      && String(el.key ?? el.dateKey ?? '').trim() !== '' && isImportedDateValue(el));
    return ok ? { dates: src, releaseDate: '' }
              : { error: 'No important dates found — this doesn\'t look like a Project Data JSON or a list of dates.' };
  }
  if (!src || typeof src !== 'object') {
    return { error: 'No important dates found — this doesn\'t look like a Project Data JSON.' };
  }

  const wrapped = src.importantDates ?? src.details?.importantDates ?? src.dates;
  if (wrapped !== undefined && wrapped !== null) {
    if (typeof wrapped !== 'object') return { error: 'The file\'s importantDates isn\'t a list of dates.' };
    // The Etsy launch the plan was counted back from — T in the skills. Read
    // from the same two names the bundle import reads it from.
    return { dates: wrapped, releaseDate: importedDay(src.etsyReleaseDate ?? src.releaseDate) };
  }

  // A project with nothing to import: say so, rather than "not a dates file".
  if (src.import_type === 'project' || 'projectName' in src || 'details' in src) {
    return { error: 'This Project Data has no importantDates in it.' };
  }

  // The bare map api/project-dates.php takes — only if every value is a date.
  const values = Object.values(src);
  if (values.length > 0 && values.every(isImportedDateValue)) return { dates: src, releaseDate: '' };
  return { error: 'No important dates found — this doesn\'t look like a Project Data JSON or a list of dates.' };
}

/**
 * The release-date warning, or '' when there is nothing to warn about. An
 * escape room is never on Etsy (its Etsy date is cleared on save), so it has no
 * date to match and is never asked.
 */
function datesImportWarning(fileRelease) {
  if (isEscapeRoomForm()) return '';

  if (!savedReleaseDate) {
    const planned = fileRelease ? ` (this file was planned for ${formatDateOnly(fileRelease)})` : '';
    return `This project has no Etsy Release Date saved yet${planned}. Dates timed from the Etsy `
         + 'launch would stay pinned, and not move when the release date is set later. '
         + 'Save the release date first, or press Import Anyway.';
  }
  if (fileRelease && fileRelease !== savedReleaseDate) {
    return `This file was planned for an Etsy release on ${formatDateOnly(fileRelease)}, but this `
         + `project's saved Etsy Release Date is ${formatDateOnly(savedReleaseDate)}. Dates are timed `
         + 'from the saved one, so correcting it after the import would drag the imported dates with it. '
         + 'Save the right release date first, or press Import Anyway.';
  }
  return '';
}

async function submitDatesImport(data, raw) {
  const found = extractImportedDates(data);
  if (found.error) {
    setLinkedImportMsg(found.error, 'is-error');
    return;
  }
  const { dates, releaseDate } = found;
  const count = Object.keys(dates).length;
  if (count === 0) {
    setLinkedImportMsg('The file has no important dates in it.', 'is-error');
    return;
  }

  const btn = document.getElementById('linkedImportSubmitBtn');

  // First press on a mismatch: explain, and let the second press go through.
  const warning = datesImportWarning(releaseDate);
  if (warning && datesImportAck !== raw) {
    datesImportAck  = raw;
    btn.textContent = 'Import Anyway';
    setLinkedImportMsg(warning, 'is-error');
    return;
  }

  btn.disabled = true;
  btn.textContent = 'Importing...';
  setLinkedImportMsg(`Saving ${count} date${count === 1 ? '' : 's'}…`);

  try {
    // Not best-effort, like the other two buttons: somebody is waiting on it.
    const res = await fetch(`/api/project-dates.php?projectId=${projectId}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ dates }),
    });
    const result = await res.json().catch(() => ({}));
    // `error` first: on a failed save it is the "run sql/0NN" hint.
    if (!res.ok) throw new Error(result.error || result.detail || `HTTP ${res.status}`);

    if (Array.isArray(result.dates)) renderImportantDates(result.dates);
    else await loadImportantDates(projectId);
    syncBlog(projectId);   // a new blog_tips_post date moves the project's blog post
    loadLaunchPosts(projectId);   // the PUT also moved a scheduled Coming Soon post

    const saved   = result.saved   || 0;
    const cleared = result.cleared || 0;
    let msg = `${saved} date${saved === 1 ? '' : 's'} saved to Important Dates.`;
    if (cleared) msg += ` ${cleared} removed (sent with no date).`;
    launchPostNotes(result.launchPosts).forEach(n => { msg += ` ${n}`; });

    // `patreon_live` IS the Patreon release date, and the server has just
    // written the column from it. Put the same value in the field: a save with
    // the old one still in it would "move" the date back and reschedule the
    // Patreon-timed dates that were just imported.
    if (importedDateKeys(dates).includes('patreon_live')) {
      const row   = (result.dates || []).find(d => d.dateKey === 'patreon_live');
      const value = row ? String(row.dateValue ?? '').slice(0, 10) : '';
      const input = document.getElementById('patreonReleaseDate');
      if (input.value !== value) {
        input.value = value;
        msg += value ? ` Patreon Release Date set to ${formatDateOnly(value)}.` : ' Patreon Release Date cleared.';
        // A digital product hides an empty Patreon date; a set one must show.
        applyEscapeRoomFields(canonicalProductType(getProductType()));
        renderReleaseCountdowns();
        renderDodChecklist();
      }
    }

    closeLinkedImportModal();
    showToast(msg, 'success');
  } catch (err) {
    console.error(err);
    setLinkedImportMsg(err.message, 'is-error');
  } finally {
    btn.disabled = false;
    btn.textContent = datesImportAck === raw ? 'Import Anyway' : LINKED_IMPORTS.dates.title;
  }
}

/** Read a chosen .json file into the textarea. */
function readPuzzleFile(file) {
  if (!file) return;
  const reader = new FileReader();
  reader.onload = () => {
    document.getElementById('puzzleJsonInput').value = String(reader.result || '');
    setPuzzleMsg(`Loaded ${file.name}. Review it, then Create Puzzle.`);
  };
  reader.onerror = () => setPuzzleMsg('Could not read that file.', 'is-error');
  reader.readAsText(file);
}

document.addEventListener('DOMContentLoaded', () => {
  wireCheckIn();   // first: init() fills the days a project saved
  init();
  // Repaint the checklist when js/dod.js has the registry's profile map.
  window.addEventListener('dodprofiles', () => renderDodChecklist());

  document.getElementById('projectForm').addEventListener('submit', handleSubmit);

  // Top (header) Save button mirrors the bottom Submit button.
  document.getElementById('submitBtnTop').addEventListener('click', () => {
    document.getElementById('projectForm').requestSubmit();
  });

  document.getElementById('cancelBtn').addEventListener('click', () => {
    window.location.href = '/';
  });

  document.getElementById('headerBackBtn').addEventListener('click', () => {
    window.location.href = '/';
  });

  document.getElementById('projectName').addEventListener('input', function () {
    clearFieldError(this);
  });

  // ── Blocked flag: reveal the reason input only when blocked ──────────────────
  document.getElementById('blocked').addEventListener('change', function () {
    document.getElementById('blockedReasonWrap').style.display = this.checked ? 'block' : 'none';
  });

  // ── Live Definition of Done checklist: repaint on any relevant change ─────────
  const dodForm = document.getElementById('projectForm');
  dodForm.addEventListener('input', renderDodChecklist);
  dodForm.addEventListener('input', renderMysteryShelf);    // its status reads the listing, blurb, slug and dates
  dodForm.addEventListener('change', renderMysteryShelf);
  dodForm.addEventListener('change', renderDodChecklist);

  // A to-do linked to a field ticks (or un-ticks) as that field is typed.
  dodForm.addEventListener('input', refreshLinkedTodos);
  dodForm.addEventListener('change', refreshLinkedTodos);

  // Any release date changing moves its countdown, so repaint as it is typed —
  // the escape room's early release and access-live dates included.
  ['releaseDate', 'patreonReleaseDate', 'earlyReleaseDate', 'accessLiveDate'].forEach(id => {
    document.getElementById(id).addEventListener('input', renderReleaseCountdowns);
    document.getElementById(id).addEventListener('change', renderReleaseCountdowns);
  });
  // Complete By only warns while the card hasn't started (Backlog/Next).
  document.getElementById('status').addEventListener('change', renderCompleteBy);

  // ── Landing page + UTM campaign links ────────────────────────────────────────
  // Typing or clearing the URL by hand flips which button is offered.
  document.getElementById('landingPage').addEventListener('input', function () {
    // Typed by hand on a non-puzzle type, so this is now the value to restore.
    if (!isPuzzleType(getProductType())) savedLandingPage = this.value;
    renderLandingActions();
  });

  // ── Pretty listing links ─────────────────────────────────────────────────────
  Object.entries(PRETTY_LINK_FIELDS).forEach(([channel, f]) => {
    document.getElementById(f.input).addEventListener('input', renderPrettyLinks);
    document.getElementById(f.button).addEventListener('click', function () {
      const url = prettyLinkFor(channel);
      if (url) copyUtmLink(url, this);
    });
  });
  // A new project has nothing saved yet; this paints the "save first" hints.
  renderPrettyLinks();

  document.getElementById('createLandingBtn').addEventListener('click', openLandingModal);
  document.getElementById('closeLandingModal').addEventListener('click', closeLandingModal);
  document.getElementById('landingSubmitBtn').addEventListener('click', submitLandingPage);

  document.getElementById('landingChooseFileBtn').addEventListener('click', () => {
    document.getElementById('landingFileInput').click();
  });
  document.getElementById('landingFileInput').addEventListener('change', function () {
    readLandingFile(this.files[0]);
  });

  // Click the backdrop (not the dialog) to dismiss.
  document.getElementById('landingModal').addEventListener('click', function (e) {
    if (e.target === this) closeLandingModal();
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && document.getElementById('landingModal').style.display === 'flex') {
      closeLandingModal();
    }
  });

  document.getElementById('createUtmBtn').addEventListener('click', function () {
    createUtmLinks(this);
  });
  document.getElementById('refreshUtmBtn').addEventListener('click', function () {
    createUtmLinks(this);
  });

  // ── Puzzle Vault ─────────────────────────────────────────────────────────────
  // Typing either code changes what the panel has to say (the saved code it is
  // showing is now stale, or the solution codes no longer agree), so repaint.
  // Typing a puzzle code asks the vault what would happen if this project took
  // it — debounced, so it is one question per pause and not one per keystroke.
  document.getElementById('accessCode').addEventListener('input', () => {
    renderPuzzleVault();
    scheduleCodeCheck();
  });
  document.getElementById('solutionCode').addEventListener('input', renderPuzzleVault);
  document.getElementById('deskCode').addEventListener('input', () => { renderDeskRow(); renderDodChecklist(); });
  document.getElementById('puzzleLinkBtn').addEventListener('click', linkPuzzle);

  // Ticking Expansion Pack is what reveals its link field, and clearing it hides
  // it again — so the checkbox drives the same repaint the type toggle does.
  // The parent dropdown repaints the child row beneath it; the child radios get
  // their own listener each time that row is rebuilt (renderProductTypeChildren).
  document.getElementById('productTypeParent').addEventListener('change', onProductTypeParentChange);

  document.getElementById('expansion').addEventListener('change', renderExpansionLink);
  // Same for Host Pack, which has its own checkbox and its own link field.
  document.getElementById('hostPack').addEventListener('change', renderHostPackLink);
  document.getElementById('addOn').addEventListener('change', renderAddOnLink);
  // A pack slug still on its automatic default follows the project slug (and
  // the name, while the slug is blank); typing in it makes it a choice.
  for (const id of ['slug', 'projectName']) {
    document.getElementById(id).addEventListener('input', () => {
      renderExpansionLink();
      renderHostPackLink();
      renderAddOnLink();
    });
  }
  for (const kind of ['expansion', 'hostPack', 'addOn']) {
    document.getElementById(`${kind}Slug`).addEventListener('input', (e) => {
      e.target.dataset.auto = '';
    });
  }

  document.getElementById('completedToggle').addEventListener('click', () => {
    setCompletedTodosExpanded(!completedTodosExpanded);
  });

  document.getElementById('marketingPromptsDoneToggle').addEventListener('click', () => {
    setMarketingPromptsDoneExpanded(!marketingPromptsDoneExpanded);
  });
  document.getElementById('showPromptsBtn').addEventListener('click', (e) => showMarketingPrompts(e.currentTarget));
  // Open the Content Guide from script: some browsers and app windows ignore a
  // target="_blank" link without a word. When no new tab can open, go there in
  // this tab instead, so the button never just does nothing.
  document.getElementById('contentGuideLink').addEventListener('click', function (e) {
    const url = this.href;
    if (!url || url.endsWith('#')) return;
    e.preventDefault();
    const w = window.open(url, '_blank');
    if (w) w.opener = null;
    else window.location.href = url;
  });

  // Special is a to-do scope as well as a DoD waiver (sql/037), so ticking it
  // brings in the templates written for exceptions the same way retyping the
  // project brings in that type's.
  document.getElementById('isSpecial').addEventListener('change', () => {
    if (isEditMode && projectId) loadProjectTodos(projectId);
    renderSpecialMessage();
    applyEscapeRoomFields(canonicalProductType(getProductType()));   // shows or hides Special Page
  });
  renderSpecialMessage();

  // ── Open-link buttons ────────────────────────────────────────────────────────
  Object.entries(OPEN_LINK_FIELDS).forEach(([inputId, f]) => {
    document.getElementById(inputId).addEventListener('input', renderOpenLinks);
  });
  renderOpenLinks();   // a new project starts with every one of them off

  document.getElementById('addToShelfBtn').addEventListener('click', function () {
    addToShelf(this);
  });
  document.getElementById('addToDeskBtn').addEventListener('click', function () {
    addToDesk(this);
  });
  document.getElementById('addToMysteryShelfBtn').addEventListener('click', function () {
    addToMysteryShelf(this);
  });

  document.getElementById('productImageInput').addEventListener('change', function () {
    uploadProjectImage(this.files[0]);
  });
  // The per-size inputs are redrawn with the grid, so listen on the grid.
  document.getElementById('productImageGrid').addEventListener('change', function (e) {
    if (e.target.matches('input[type=file][data-variant]')) uploadProjectImage(e.target.files[0], e.target.dataset.variant);
  });
  document.getElementById('productVideoInput').addEventListener('change', function () {
    uploadProjectVideo(this.files[0]);
  });
  document.getElementById('productVideoDeleteBtn').addEventListener('click', deleteProjectVideo);
  window.addEventListener('beforeunload', e => {
    if (projectVideoBusy) e.preventDefault();
  });
  renderProjectVideo();
  document.getElementById('productImageDeleteBtn').addEventListener('click', deleteProjectImage);
  document.getElementById('productImageDropboxBtn').addEventListener('click', () => saveImagesToDropbox());
  document.getElementById('productImagePromptBtn').addEventListener('click', function () {
    copyUtmLink(productImagePrompt(), this);
  });
  ['featureEtsyBtn', 'featurePatreonBtn'].forEach(id => {
    document.getElementById(id).addEventListener('click', function () { featureOnHello(this); });
  });
  document.getElementById('unpinHelloBtn').addEventListener('click', unpinHello);
  document.getElementById('quickCardAddBtn').addEventListener('click', function () { addQuickCard(this); });
  document.getElementById('quickCardRemoveBtn').addEventListener('click', removeQuickCard);
  document.getElementById('shortBlurb').addEventListener('input', () => { updateShortBlurbCount(); renderQuickCard(); });
  // The card carries the elimination type as its badge, so switching it changes
  // what the + would post.
  document.getElementById('eliminationTypeToggle').addEventListener('change', renderPuzzleShelf);

  document.getElementById('puzzleLinksBtn').addEventListener('click', openPuzzleLinksModal);
  document.getElementById('closePuzzleLinksModal').addEventListener('click', closePuzzleLinksModal);
  document.getElementById('puzzleLinksDoneBtn').addEventListener('click', closePuzzleLinksModal);

  document.getElementById('createPuzzleBtn').addEventListener('click', openPuzzleModal);
  document.getElementById('closePuzzleModal').addEventListener('click', closePuzzleModal);
  document.getElementById('puzzleSubmitBtn').addEventListener('click', submitPuzzle);

  document.getElementById('puzzleChooseFileBtn').addEventListener('click', () => {
    document.getElementById('puzzleFileInput').click();
  });
  document.getElementById('puzzleFileInput').addEventListener('change', function () {
    readPuzzleFile(this.files[0]);
  });

  document.getElementById('importTasksBtn').addEventListener('click', () => openLinkedImportModal('tasks'));
  document.getElementById('importContentBtn').addEventListener('click', () => openLinkedImportModal('content'));
  document.getElementById('importDatesBtn').addEventListener('click', () => openLinkedImportModal('dates'));
  document.getElementById('closeLinkedImportModal').addEventListener('click', closeLinkedImportModal);
  document.getElementById('linkedImportSubmitBtn').addEventListener('click', submitLinkedImport);
  // An edit to the pasted text withdraws an Import Anyway given for the old text.
  document.getElementById('linkedImportInput').addEventListener('input', resetDatesImportAck);
  document.getElementById('linkedImportChooseFileBtn').addEventListener('click', () => {
    document.getElementById('linkedImportFileInput').click();
  });
  document.getElementById('linkedImportFileInput').addEventListener('change', function () {
    readLinkedImportFile(this.files[0]);
  });
  document.getElementById('linkedImportModal').addEventListener('click', function (e) {
    if (e.target === this) closeLinkedImportModal();
  });

  // Click the backdrop (not the dialog) to dismiss, as the landing modal does.
  document.getElementById('puzzleLinksModal').addEventListener('click', function (e) {
    if (e.target === this) closePuzzleLinksModal();
  });
  document.getElementById('puzzleModal').addEventListener('click', function (e) {
    if (e.target === this) closePuzzleModal();
  });
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (document.getElementById('puzzleLinksModal').style.display === 'flex') closePuzzleLinksModal();
    if (document.getElementById('puzzleModal').style.display === 'flex') closePuzzleModal();
    if (document.getElementById('linkedImportModal').style.display === 'flex') closeLinkedImportModal();
  });

  // ── Theme add-new flow ───────────────────────────────────────────────────────
  document.getElementById('addThemeBtn').addEventListener('click', () => {
    document.getElementById('newThemeArea').style.display = 'block';
    document.getElementById('newThemeInput').focus();
  });

  document.getElementById('cancelThemeBtn').addEventListener('click', () => {
    document.getElementById('newThemeArea').style.display = 'none';
    document.getElementById('newThemeInput').value = '';
  });

  document.getElementById('saveThemeBtn').addEventListener('click', () => {
    const name = document.getElementById('newThemeInput').value.trim();
    if (!name) return;

    const sel = document.getElementById('theme');
    if (![...sel.options].some(o => o.value === name)) {
      const el       = document.createElement('option');
      el.value       = name;
      el.textContent = name;
      sel.appendChild(el);
    }
    sel.value = name;

    document.getElementById('newThemeArea').style.display = 'none';
    document.getElementById('newThemeInput').value = '';
  });

  document.getElementById('newThemeInput').addEventListener('keydown', e => {
    if (e.key === 'Enter') document.getElementById('saveThemeBtn').click();
    if (e.key === 'Escape') document.getElementById('cancelThemeBtn').click();
  });

  // ── Mock-ups browse ──────────────────────────────────────────────────────────
  document.getElementById('mockUpsBrowseBtn').addEventListener('click', async () => {
    if (window.showDirectoryPicker) {
      try {
        const dirHandle = await window.showDirectoryPicker();
        // macOS swaps "/" and ":" in file names — reverse it to match Finder display
        document.getElementById('mockUps').value = dirHandle.name.replaceAll(':', '/');
        return;
      } catch (err) {
        if (err.name !== 'AbortError') console.warn('showDirectoryPicker failed, falling back', err);
        else return;
      }
    }
    document.getElementById('mockUpsFilePicker').click();
  });

  document.getElementById('mockUpsFilePicker').addEventListener('change', function () {
    if (this.files && this.files[0]) {
      const folderName = this.files[0].webkitRelativePath.split('/')[0];
      document.getElementById('mockUps').value = folderName.replaceAll(':', '/');
    }
    this.value = '';
  });
});

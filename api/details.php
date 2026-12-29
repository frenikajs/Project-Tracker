<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/dod.php';          // isPuzzleType()
require_once __DIR__ . '/../config/puzzle-vault.php'; // PUZZLE_LANDING_PAGE / elimination types
require_once __DIR__ . '/../config/seasons.php';      // normalizeSeason()
require_once __DIR__ . '/../config/check-in.php';     // CHECK_IN_DAYS
require_once __DIR__ . '/../lib/schema.php';          // schemaDetailsHint()
require_once __DIR__ . '/../lib/puzzle-vault.php';    // projectUsingCode()
require_once __DIR__ . '/../lib/reveal.php';          // revealCodeFormatOk() / trackerRevealCodeHolder()
require_once __DIR__ . '/../lib/project-write.php';   // clearEscapeRoomEtsyDate()
require_once __DIR__ . '/../lib/registry.php';        // isOffEtsyType() via the DoD profile map, normalizeSeasonDb()

header('Content-Type: application/json');

/**
 * Echo the Etsy listing back under both names.
 *
 * The row is SELECT *, so it carries `listing`; `etsyListing` is added beside
 * it so a caller can read the clearer name without knowing the column history.
 * Same shape as the read side of etsyReleaseDate in api/projects.php — one
 * value, two keys, never two values that can disagree.
 */
function withListingAliases($row)
{
    if (!is_array($row)) return $row;
    $row['etsyListing'] = $row['listing'] ?? null;
    return $row;
}

/**
 * An Expansion Pack or Host Pack slug from the body (sql/044).
 *
 * Returns null for blank. Lowercased and trimmed, then held to the same
 * lowercase-hyphenated shape as a project slug and to ADDON_SLUG_MAX, because
 * Metrics matches it against an Etsy SKU and Etsy stops a SKU at 32. (The
 * project slug is held to 27 in api/projects.php, so its default
 * <slug>-exp / <slug>-host always fits.)
 */
const ADDON_SLUG_MAX = 32;
function detailsAddonSlug(array $body, string $key, string $label): ?string
{
    $raw = strtolower(trim((string)($body[$key] ?? '')));
    if ($raw === '') return null;
    if (strlen($raw) > ADDON_SLUG_MAX) {
        detailsBadRequest($label . ' slug must be ' . ADDON_SLUG_MAX . ' characters or fewer (it is ' . strlen($raw) . ').');
    }
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $raw)) {
        detailsBadRequest($label . ' slug may only use lowercase letters, numbers and single hyphens.');
    }
    return $raw;
}

/** Stop with a 400 naming what was wrong with the request. */
function detailsBadRequest(string $message): void
{
    http_response_code(400);
    echo json_encode(['error' => $message]);
    exit;
}

/**
 * A YYYY-MM-DD date from the body, or null when it was left blank.
 *
 * Anything else is refused by name rather than quietly stored as NULL: these
 * dates drive the escape room's Definition of Done, and a typo that silently
 * blanked the beta window would re-open a gate somebody thought was closed.
 */
function detailsDate(array $body, string $key, string $label): ?string
{
    $raw = trim((string)($body[$key] ?? ''));
    if ($raw === '') return null;
    $raw = substr($raw, 0, 10);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        detailsBadRequest("$label must be a date (YYYY-MM-DD).");
    }
    return $raw;
}

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;

if ($id === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Project ID is required']);
    exit;
}

// ── GET /api/details/:id ──────────────────────────────────────────────────────
if ($method === 'GET') {
    try {
        $stmt = $pdo->prepare('SELECT * FROM Details WHERE projectID = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        echo json_encode($row ? withListingAliases($row) : null);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to retrieve details', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── PUT /api/details/:id  (upsert — create or update) ────────────────────────
if ($method === 'PUT') {
    try {
        $body       = json_decode(file_get_contents('php://input'), true) ?? [];
        $canva      = ($body['canva']       ?? null) ?: null;
        $dropbox    = ($body['dropbox']     ?? null) ?: null;
        $mockUps    = ($body['mockUps']     ?? null) ?: null;
        $pinterest  = !empty($body['pinterest']) ? 1 : 0;
        // `listing` IS the Etsy listing and always was (see sql/021). It keeps
        // its name so every existing Project Data.json keeps working, and
        // accepts `etsyListing` as a write alias so a new one can use the
        // clearer name — the same arrangement as etsyReleaseDate in
        // api/projects.php. Whichever name the caller sends wins.
        $listing        = (array_key_exists('etsyListing', $body)
                            ? ($body['etsyListing'] ?? null)
                            : ($body['listing'] ?? null)) ?: null;
        $patreonListing = ($body['patreonListing'] ?? null) ?: null;
        // "The Patreon AVAILABLE NOW post is confirmed up." A REVIEW gate (see
        // dodReviewMissing() in config/dod.php): the Etsy listing is now built
        // as a draft at T-20 and published only once this is true, because a
        // drafted-but-published listing is still findable and buyable with
        // nothing announcing it. Deliberately separate from
        // Projects.patreonReleaseDate — that is the plan, this is somebody
        // having looked. See sql/029.
        $patreonLive    = !empty($body['patreonLive']) ? 1 : 0;
        // "This project is an exception." A project that was never going on
        // Patreon, or never going through the standard launch at all, should
        // not be badged forever for the parts of that launch it does not have.
        // For now it waives exactly ONE thing — the elimination puzzle's
        // Patreon release date before Review (dodReviewMissing() in
        // config/dod.php). See sql/036. Written for every product type, like
        // hostPack below: it is a property of the project, not of its type.
        $isSpecial      = !empty($body['isSpecial']) ? 1 : 0;
        $sequenceLink = ($body['sequenceLink'] ?? null) ?: null;
        // A one-off page for this project that is NOT a landing page — see
        // sql/023. It gates nothing, generates no campaign links, and is not
        // part of the Definition of Done; it is a link like canva or dropbox.
        $specialPage = ($body['specialPage'] ?? null) ?: null;
        // Where the expansion pack is sold. Revealed by the `expansion` flag,
        // and deliberately NOT folded into `listing` — that column is the
        // product's own Etsy listing, which the DoD, the pretty /go link and
        // the puzzle shelf all read. See sql/025.
        $expansionLink = ($body['expansionLink'] ?? null) ?: null;
        // The host pack is Expansion Pack's twin for printable mysteries: the
        // boolean says one exists, the link says where it is sold. Kept out of
        // `listing` for the same reason expansionLink is, and kept separate
        // from `expansion` because a project can have both — an expansion adds
        // to the game, a host pack adds to the hosting. See sql/028.
        //
        // Written for EVERY product type even though the form only offers it to
        // printable mysteries: productType is free text and a type can be
        // renamed in Diagnostics, so a server-side type gate here would quietly
        // blank a value the day somebody did that.
        $hostPack     = !empty($body['hostPack']) ? 1 : 0;
        $hostPackLink = ($body['hostPackLink'] ?? null) ?: null;
        // Add-On (sql/068): the mysteries' third pack, same shape as the two
        // above. Its own guarded UPDATE below, written only when the caller
        // sent `addOn`, so an older client, an import without it, or a
        // database without sql/068 never blanks or breaks anything.
        $addOnSent = array_key_exists('addOn', $body);
        $addOn     = !empty($body['addOn']) ? 1 : 0;
        $addOnLink = ($body['addOnLink'] ?? null) ?: null;
        $tagline    = ($body['tagline']     ?? null) ?: null;
        // `description` is a WRITE ALIAS for blurb (sql/024). The form used to
        // carry two free-text boxes — Projects.description ("Kanban card body",
        // which the board never rendered) and this one, which is the field with
        // every downstream consumer: the Definition of Done, the puzzle's
        // description in the Puzzles DB, and the card blurb on frenikadevon's
        // puzzle shelf. Description is gone; the alias means an older
        // Project Data.json that still sends one lands its text here instead of
        // dropping it. An explicit `blurb` always wins — send one, not both.
        $blurb      = ($body['blurb'] ?? null) ?: (($body['description'] ?? null) ?: null);
        $accessCode = ($body['accessCode']  ?? null) ?: null;
        // Solution code: the puzzle answer that unlocks the reveal. Stored trimmed
        // + UPPERCASE, matching how the Puzzles app normalizes both this and the
        // access code, so a value round-trips between the two apps unchanged.
        // `completionCode` is the name the puzzle import has always used for the
        // same fact — accepted here so an older Project Data.json still fills it.
        $solutionCode = trim((string)($body['solutionCode'] ?? $body['completionCode'] ?? ''));
        $solutionCode = $solutionCode !== '' ? mb_substr(mb_strtoupper($solutionCode), 0, 20) : null;
        // Which KIND of elimination puzzle: 'suspect' or 'code'. Stored as
        // frenikadevon's own key (see ELIMINATION_TYPES) because it is posted
        // straight across as a shelf card's badge. An unknown value normalizes
        // to '' — "no badge" — rather than being rejected, matching how that
        // site treats one and how productType tolerates an unknown name.
        $eliminationType = normalizeEliminationType($body['eliminationType'] ?? '') ?: null;
        // How hard it is to solve, as one of the five DIFFICULTY_LEVELS keys —
        // 'snacks', never 'Snacks Needed' and never 4. Stored as the key for the
        // same reason eliminationType is: it is posted straight across as a
        // shelf card's rating, so a label here would mean translating on every
        // call. Unknown normalizes to '' ("no rating"), and unlike the two
        // fields above this is stored for EVERY product type — a mystery has a
        // difficulty as surely as a puzzle does.
        $difficulty = normalizeDifficulty($body['difficulty'] ?? '') ?: null;
        $expansion  = !empty($body['expansion']) ? 1 : 0;
        // Each pack's own slug, which Metrics matches against its Etsy SKU
        // (sql/044). Only touched when the caller sent the key, like season
        // below, so an older client or an import without them can't blank
        // them. A pack that isn't ticked has no product, so no slug.
        $addonSlugsSent = array_key_exists('expansionSlug', $body) || array_key_exists('hostPackSlug', $body);
        $expansionSlug  = $expansion ? detailsAddonSlug($body, 'expansionSlug', 'Expansion Pack') : null;
        $hostPackSlug   = $hostPack  ? detailsAddonSlug($body, 'hostPackSlug',  'Host Pack')      : null;
        $addOnSlug      = $addOn     ? detailsAddonSlug($body, 'addOnSlug',     'Add-On')         : null;
        $blog       = !empty($body['blog'])       ? 1 : 0;
        $email      = !empty($body['email'])      ? 1 : 0;
        $socialMedia = !empty($body['socialMedia']) ? 1 : 0;
        $theme      = ($body['theme']       ?? null) ?: null;
        // Resolved through canonicalProductType() so a Project Data.json still
        // saying 'Online Sequence' stores the renamed 'Online Mystery' (sql/031)
        // rather than inventing an unrecognised type that matches no to-do
        // templates. An empty value takes the default the same way.
        $productType = canonicalProductType($body['productType'] ?? null);
        // Escape rooms and the other products sold from their own site
        // (Calculator, Licence) share the "never on Etsy" rules below. Decided
        // by the type's Definition-of-Done profile (Registry > Product Types).
        registryLoadDodProfiles($pdo);
        $offEtsy = isOffEtsyType($productType);

        // ── Escape room fields (sql/035) ─────────────────────────────────────
        //
        // Written for EVERY product type, like hostPack above and for the same
        // reason: productType is free text, and a type gate here would blank a
        // stored value the day somebody renamed the type in Diagnostics. The
        // form only offers them to Escape Room (and keeps any saved value on
        // screen for other types, so it can be cleared).
        //
        // roomNumber is "Room #" — the number the METRICS app files the room's
        // revenue under. It is the only link between the two apps, so it is a
        // positive whole number and it is unique (checked below, and backed by
        // a UNIQUE index).
        $roomNumber = null;
        $roomRaw    = trim((string)($body['roomNumber'] ?? ''));
        if ($roomRaw !== '') {
            $roomRaw = ltrim($roomRaw, '#');
            if (!preg_match('/^\d{1,9}$/', $roomRaw) || (int)$roomRaw < 1) {
                detailsBadRequest('Room # must be a whole number of 1 or more.');
            }
            $roomNumber = (int)$roomRaw;
        }
        $betaStartDate    = detailsDate($body, 'betaStartDate',    'Beta testing start');
        $betaEndDate      = detailsDate($body, 'betaEndDate',      'Beta testing end');
        $earlyReleaseDate = detailsDate($body, 'earlyReleaseDate', 'Early release date');
        $accessLiveDate   = detailsDate($body, 'accessLiveDate',   'Access live date');
        // A window that ends before it starts can never be "over" in any sense
        // the Review gate could rely on — refuse it rather than grade it.
        if ($betaStartDate !== null && $betaEndDate !== null && $betaEndDate < $betaStartDate) {
            detailsBadRequest('The beta testing window ends before it starts.');
        }
        $earlyReleasePrice = null;
        $priceRaw = trim((string)($body['earlyReleasePrice'] ?? ''));
        if ($priceRaw !== '') {
            if (!is_numeric($priceRaw) || (float)$priceRaw < 0) {
                detailsBadRequest('Early release price must be a number of 0 or more.');
            }
            $earlyReleasePrice = round((float)$priceRaw, 2);
        }

        // ── What an Escape Room never has ────────────────────────────────────
        //
        // A room is never sold on Etsy and has no add-ons, so it keeps no Etsy
        // listing, no Expansion Pack and no Host Pack (and no Etsy release
        // date — cleared after the upsert below). Unlike the other type-gated
        // fields these are CLEARED on the server rather than only hidden on the
        // form: the Etsy listing feeds the /go/etsy pretty link, and a room
        // must not carry one. Whatever was stored is named back to the form as
        // `clearedForEscapeRoom` so the save says what it removed.
        $clearedForRoom = [];
        if ($offEtsy) {
            $was = $pdo->prepare('SELECT * FROM Details WHERE projectID = ?');
            $was->execute([$id]);
            $was = $was->fetch() ?: [];
            if (trim((string)($was['listing'] ?? '')) !== '') $clearedForRoom[] = 'Etsy listing';
            if (!empty($was['expansion']) || trim((string)($was['expansionLink'] ?? '')) !== '') $clearedForRoom[] = 'Expansion pack';
            if (!empty($was['hostPack'])  || trim((string)($was['hostPackLink']  ?? '')) !== '') $clearedForRoom[] = 'Host pack';
            if (!empty($was['addOn'])     || trim((string)($was['addOnLink']     ?? '')) !== '') $clearedForRoom[] = 'Add-on';
            $listing       = null;
            $expansion     = 0;
            $expansionLink = null;
            $hostPack      = 0;
            $hostPackLink  = null;
            $expansionSlug = null;
            $hostPackSlug  = null;
            $addOn         = 0;
            $addOnLink     = null;
            $addOnSlug     = null;
        }

        // ── One SKU slug, one product (sql/044) ─────────────────────────────
        //
        // Metrics files Etsy revenue by slug, so a pack slug that matches any
        // project's slug, or another pack's, would merge two products' sales.
        // Refuse and name who has it, like Room # below. The pack columns are
        // probed so an un-migrated database still checks the project slugs.
        if ($expansionSlug !== null && $expansionSlug === $hostPackSlug) {
            detailsBadRequest('The Expansion Pack and Host Pack slugs must be different.');
        }
        if ($addOnSlug !== null && ($addOnSlug === $expansionSlug || $addOnSlug === $hostPackSlug)) {
            detailsBadRequest('The Add-On slug must be different from the Expansion Pack and Host Pack slugs.');
        }
        // sql/068's addOnSlug joins the pack lookup once it exists. Without
        // the columns, an Add-On that is actually set is refused by name
        // before anything is written (a box that saves nothing is worse).
        $packSlugCols = ['expansionSlug', 'hostPackSlug'];
        if (schemaHasColumn($pdo, 'Details', 'addOnSlug')) {
            $packSlugCols[] = 'addOnSlug';
        } elseif ($addOnSent && ($addOn || $addOnLink !== null)) {
            http_response_code(409);
            echo json_encode(['error' => 'The Add-On can\'t be saved until sql/068_add_on.sql has run (Diagnostics > Database).']);
            exit;
        }
        $packSlugWhere = '(' . implode(' OR ', array_map(fn($c) => "d.$c = ?", $packSlugCols)) . ')';
        foreach (['Expansion Pack' => $expansionSlug, 'Host Pack' => $hostPackSlug, 'Add-On' => $addOnSlug] as $label => $addonSlug) {
            if ($addonSlug === null) continue;
            $holder = $pdo->prepare('SELECT projectName FROM Projects WHERE slug = ? LIMIT 1');
            $holder->execute([$addonSlug]);
            $holderName = $holder->fetchColumn();
            $what = 'the project slug of';
            if ($holderName === false) {
                try {
                    // This project's own old values are being replaced by this
                    // save, and a clash between its two packs is checked above.
                    $holder = $pdo->prepare('SELECT p.projectName FROM Details d
                                               JOIN Projects p ON p.projectID = d.projectID
                                              WHERE ' . $packSlugWhere . ' AND d.projectID <> ?
                                              LIMIT 1');
                    $holder->execute([...array_fill(0, count($packSlugCols), $addonSlug), $id]);
                    $holderName = $holder->fetchColumn();
                    $what = 'a pack on';
                } catch (PDOException $e) {
                    // sql/044 not run yet: only the project slugs can be checked.
                }
            }
            if ($holderName !== false && $holderName !== null) {
                http_response_code(409);
                echo json_encode(['error' => 'The ' . $label . ' slug "' . $addonSlug . '" is already ' . $what
                                           . ' "' . $holderName . '". Enter a different slug.']);
                exit;
            }
        }

        // ── One Room #, one project ─────────────────────────────────────────
        //
        // Two projects holding the same Room # would each show the whole room's
        // revenue from Metrics, and the dashboard over there would name the
        // room after whichever one the feed listed last. Refuse and name who
        // has it — the same shape as the puzzle-code check below.
        if ($roomNumber !== null) {
            $claim = $pdo->prepare('SELECT p.projectID, p.projectName FROM Details d
                                      JOIN Projects p ON p.projectID = d.projectID
                                     WHERE d.roomNumber = ? AND d.projectID <> ? LIMIT 1');
            $claim->execute([$roomNumber, $id]);
            if ($row = $claim->fetch()) {
                http_response_code(409);
                echo json_encode([
                    'error'     => 'Room #' . $roomNumber . ' is already used by "' . $row['projectName'] . '". Enter a different room number.',
                    'claimedBy' => ['projectID' => (int)$row['projectID'], 'projectName' => $row['projectName']],
                ]);
                exit;
            }
        }

        // ── One puzzle code, one project ────────────────────────────────────
        //
        // The puzzle code is what matches a project to its puzzle in the vault
        // (see api/puzzle-link.php), so two projects holding the same one means
        // two projects claiming the same puzzle — and the loser's solvers get
        // somebody else's reveal. Refuse the save and name who has it, which is
        // the only form of "enter a different code" that can't be ignored.
        //
        // PUZZLE TYPES ONLY, on both sides of the comparison: accessCode is a
        // shared column, and on an Online Mystery it is that sequence's own
        // code with nothing to collide over. projectUsingCode() applies the same
        // rule to the project it finds.
        if (isPuzzleType($productType) && normalizePuzzleCode($accessCode) !== '') {
            $claim = projectUsingCode($pdo, $accessCode, $id);
            if ($claim !== null) {
                http_response_code(409);
                echo json_encode([
                    'error'     => 'The puzzle code ' . normalizePuzzleCode($accessCode) . ' is already used by "'
                                 . $claim['projectName'] . '". Enter a different code.',
                    'claimedBy' => $claim,
                ]);
                exit;
            }
        }

        // ── A Combo Puzzle's Desk Code (sql/073) ───────────────────────────
        //
        // The Desk case's code, beside the Vault puzzle's accessCode. Touched
        // only when the key is sent (the import sends it only when the bundle
        // has it). 3–20 letters, digits or hyphens; never the
        // same as this project's Puzzle Code (the Desk admin refuses a code a
        // printable puzzle owns); and one project per code, against every
        // puzzle's Puzzle Code and every other Desk Code (projectUsingCode()).
        $deskCode = null;
        $deskCodeSent = array_key_exists('deskCode', $body);
        if ($deskCodeSent) {
            $deskCode = normalizePuzzleCode($body['deskCode'] ?? '');
            if ($deskCode === '') {
                $deskCode = null;
            } else {
                if (!schemaHasColumn($pdo, 'Details', 'deskCode')) {
                    detailsBadRequest('The Desk Code was not saved: run sql/073_combo_puzzle.sql (Diagnostics > Database) first.');
                }
                if (!preg_match('/^[A-Z0-9][A-Z0-9-]{2,19}$/', $deskCode)) {
                    detailsBadRequest('The Desk Code must be 3 to 20 letters, digits or hyphens (e.g. ESCAPE-0858), as typed in the Desk admin.');
                }
                if ($deskCode === normalizePuzzleCode($accessCode)) {
                    detailsBadRequest('The Desk Code must differ from the Puzzle Code: the Puzzle Code opens the printable puzzle\'s Vault page, and the Desk admin refuses a code that already belongs to it.');
                }
                $claim = projectUsingCode($pdo, $deskCode, $id);
                if ($claim !== null) {
                    http_response_code(409);
                    echo json_encode([
                        'error'     => 'The code ' . $deskCode . ' is already used by "' . $claim['projectName'] . '". Enter a different Desk Code.',
                        'claimedBy' => $claim,
                    ]);
                    exit;
                }
            }
        }

        // ── A Printable Mystery's Access Code is its Reveal host code ───────
        //
        // So it follows Reveal's rule for a new code: 6, 9 or 10 letters or
        // digits (config/reveal.php). It is checked only when the code CHANGES
        // (compared the way Reveal compares, so K7QMHP-4KX = K7QMHP4KX), so a
        // code saved before the rule keeps saving, as it keeps working in
        // Reveal. It is stored in Reveal's display form, so the field shows
        // what Reveal shows. One code, one project: a second Printable Mystery
        // with the same code would be refused by Reveal on push, so it is
        // refused here first. Nothing is written to Reveal by this save; the
        // form asks before pushing a changed code (api/reveal.php).
        if (isRevealType($productType) && $accessCode !== null) {
            $revealCode = revealNormalizeCode($accessCode);
            $prevCode   = $pdo->prepare('SELECT accessCode FROM Details WHERE projectID = ?');
            $prevCode->execute([$id]);
            $prevCode = revealNormalizeCode($prevCode->fetchColumn() ?: '');
            if ($revealCode === '') {
                $accessCode = null;
            } elseif ($revealCode !== $prevCode || revealCodeFormatOk($revealCode)) {
                if (!revealCodeFormatOk($revealCode)) {
                    detailsBadRequest('A Printable Mystery\'s Access Code is its Reveal host code, so it '
                                    . REVEAL_CODE_FORMAT_HELP . '. Press New code for one that is unused.');
                }
                $accessCode = revealPrettyCode($revealCode);
            }
            if ($revealCode !== '' && ($claim = trackerRevealCodeHolder($pdo, $revealCode, $id))) {
                http_response_code(409);
                echo json_encode([
                    'error'     => 'The Access Code ' . revealPrettyCode($revealCode) . ' is already used by "'
                                 . $claim['projectName'] . '". Each mystery needs its own Reveal code.',
                    'claimedBy' => $claim,
                ]);
                exit;
            }
        }

        // The Patreon listing as it was before this save — a change is what
        // sends it to the Puzzle Vault below.
        $oldPatreon = $pdo->prepare('SELECT patreonListing FROM Details WHERE projectID = ?');
        $oldPatreon->execute([$id]);
        $oldPatreonListing = trim((string) ($oldPatreon->fetchColumn() ?: ''));

        $pdo->prepare("
            INSERT INTO Details
              (projectID, canva, dropbox, mockUps, pinterest, listing, patreonListing, patreonLive, isSpecial, sequenceLink, specialPage, expansionLink, hostPackLink, tagline, blurb, accessCode, solutionCode, eliminationType, difficulty, expansion, hostPack, blog, email, socialMedia, `theme`, productType,
               roomNumber, betaStartDate, betaEndDate, earlyReleaseDate, earlyReleasePrice, accessLiveDate)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
              roomNumber        = VALUES(roomNumber),
              betaStartDate     = VALUES(betaStartDate),
              betaEndDate       = VALUES(betaEndDate),
              earlyReleaseDate  = VALUES(earlyReleaseDate),
              earlyReleasePrice = VALUES(earlyReleasePrice),
              accessLiveDate    = VALUES(accessLiveDate),
              canva         = VALUES(canva),
              dropbox       = VALUES(dropbox),
              mockUps       = VALUES(mockUps),
              pinterest     = VALUES(pinterest),
              listing        = VALUES(listing),
              patreonListing = VALUES(patreonListing),
              patreonLive    = VALUES(patreonLive),
              isSpecial      = VALUES(isSpecial),
              sequenceLink  = VALUES(sequenceLink),
              specialPage   = VALUES(specialPage),
              expansionLink = VALUES(expansionLink),
              hostPackLink  = VALUES(hostPackLink),
              tagline       = VALUES(tagline),
              blurb         = VALUES(blurb),
              accessCode    = VALUES(accessCode),
              solutionCode  = VALUES(solutionCode),
              eliminationType = VALUES(eliminationType),
              difficulty    = VALUES(difficulty),
              expansion     = VALUES(expansion),
              hostPack      = VALUES(hostPack),
              blog          = VALUES(blog),
              email         = VALUES(email),
              socialMedia   = VALUES(socialMedia),
              `theme`       = VALUES(`theme`),
              productType   = VALUES(productType)
        ")->execute([$id, $canva, $dropbox, $mockUps, $pinterest, $listing, $patreonListing, $patreonLive, $isSpecial, $sequenceLink, $specialPage, $expansionLink, $hostPackLink, $tagline, $blurb, $accessCode, $solutionCode, $eliminationType, $difficulty, $expansion, $hostPack, $blog, $email, $socialMedia, $theme, $productType,
              $roomNumber, $betaStartDate, $betaEndDate, $earlyReleaseDate, $earlyReleasePrice, $accessLiveDate]);

        // ── Free lead magnet + /mystery shelf (sql/038) ─────────────────────
        //
        // Written by their OWN guarded statement, not the upsert above, so a
        // database that hasn't run sql/038 yet still saves everything else.
        // freeOn is one-per-page: choosing it here clears it from whichever
        // project held it before (frenikadevon's catalog-sync-api.php enforces
        // the same on its side). Only written when the caller sent the fields,
        // so an older client or a board drag can't clear them.
        if (array_key_exists('freeOn', $body) || array_key_exists('mysteryShelf', $body)) {
            $freeOn       = in_array($body['freeOn'] ?? '', ['puzzles', 'mystery'], true) ? $body['freeOn'] : null;
            $mysteryShelf = !empty($body['mysteryShelf']) ? 1 : 0;
            try {
                if ($freeOn !== null) {
                    $pdo->prepare('UPDATE Details SET freeOn = NULL WHERE freeOn = ? AND projectID <> ?')
                        ->execute([$freeOn, $id]);
                }
                $pdo->prepare('UPDATE Details SET freeOn = ?, mysteryShelf = ? WHERE projectID = ?')
                    ->execute([$freeOn, $mysteryShelf, $id]);
            } catch (PDOException $e) {
                // sql/038 not run yet: the rest of the save stands.
                error_log('details: freeOn/mysteryShelf not saved (run sql/038): ' . $e->getMessage());
            }
        }

        // ── Short Blurb for hello's Quick Cards (sql/039) ────────────────────
        // Its own guarded statement, like freeOn above, so an un-migrated
        // database still saves; only written when the caller sent it.
        // `quickCardBlurb` is accepted as a write alias.
        if (array_key_exists('shortBlurb', $body) || array_key_exists('quickCardBlurb', $body)) {
            $shortBlurb = trim(preg_replace('/\s+/u', ' ', (string)($body['shortBlurb'] ?? $body['quickCardBlurb'] ?? '')));
            $shortBlurb = $shortBlurb === '' ? null : mb_substr($shortBlurb, 0, 75);
            try {
                $pdo->prepare('UPDATE Details SET shortBlurb = ? WHERE projectID = ?')->execute([$shortBlurb, $id]);
            } catch (PDOException $e) {
                error_log('details: shortBlurb not saved (run sql/039): ' . $e->getMessage());
            }
        }

        // ── Puzzle facts for the /puzzles card (sql/081) ─────────────────────
        // Their own guarded statement, like shortBlurb above; only the keys
        // sent are written, and a blank or zero count is "not stated".
        $puzzleFacts = [];
        foreach (['eliminationCount' => 4294967295, 'clueCount' => 65535] as $col => $max) {
            if (!array_key_exists($col, $body)) continue;
            $n = (int) str_replace(',', '', (string) ($body[$col] ?? ''));
            $puzzleFacts[$col] = $n > 0 ? min($n, $max) : null;
        }
        if (array_key_exists('clueType', $body)) {
            $puzzleFacts['clueType'] = normalizeClueType((string) ($body['clueType'] ?? '')) ?: null;
        }
        if ($puzzleFacts) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($puzzleFacts)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")->execute([...array_values($puzzleFacts), $id]);
            } catch (PDOException $e) {
                error_log('details: puzzle facts not saved (run sql/081): ' . $e->getMessage());
            }
        }

        // ── Season (sql/041) ────────────────────────────────────────────────
        // Its own guarded statement, like shortBlurb above, so an un-migrated
        // database still saves; only written when the caller sent it. Stored
        // as a season KEY; an unknown value is saved as "not set". The list is
        // the Seasons table (sql/050) when it exists, else config/seasons.php,
        // and a HOLIDAY's name resolves to the season it belongs to (a project
        // links to a season, never a holiday). `holiday` is accepted as an old
        // name for the same field; it never writes the orphaned Details.holiday.
        $seasonKey = array_key_exists('season', $body) ? 'season' : (array_key_exists('holiday', $body) ? 'holiday' : null);
        if ($seasonKey !== null) {
            $season = normalizeSeasonDb($pdo, is_string($body[$seasonKey]) ? $body[$seasonKey] : null);
            try {
                $pdo->prepare('UPDATE Details SET season = ? WHERE projectID = ?')->execute([$season, $id]);
            } catch (PDOException $e) {
                error_log('details: season not saved (run sql/041): ' . $e->getMessage());
            }
        }

        // ── Marketing inputs and release spine (sql/049) ────────────────────
        // hook / audience feed every campaign the skills write (they are what
        // the readiness check asks for); spineOverride replaces the type's
        // release spine for one product (Archmage's Tower is 'evergreen');
        // evergreenCadence says how often an evergreen product is pushed. Their
        // own guarded statement, only the keys sent, so an import without them
        // or an un-migrated database never blanks or breaks anything.
        $registryFields = [];
        foreach (['hook' => 300, 'audience' => 300] as $col => $max) {
            if (!array_key_exists($col, $body)) continue;
            $v = trim(preg_replace('/\s+/', ' ', (string)($body[$col] ?? '')));
            $registryFields[$col] = $v === '' ? null : mb_substr($v, 0, $max);
        }
        if (array_key_exists('spineOverride', $body)) {
            $v = (string)($body['spineOverride'] ?? '');
            $registryFields['spineOverride'] = in_array($v, ['early_access', 'teaser_only', 'evergreen', 'none'], true) ? $v : null;
        }
        if (array_key_exists('evergreenCadence', $body)) {
            $v = (string)($body['evergreenCadence'] ?? '');
            $registryFields['evergreenCadence'] = in_array($v, ['monthly', 'quarterly'], true) ? $v : null;
        }
        if ($registryFields) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($registryFields)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")->execute([...array_values($registryFields), $id]);
            } catch (PDOException $e) {
                error_log('details: hook/audience/spine not saved (run sql/049): ' . $e->getMessage());
            }
        }

        // ── Expansion Pack / Host Pack slugs (sql/044) ──────────────────────
        // Their own guarded statement, like season above, so an un-migrated
        // database still saves. Validated and checked for clashes above.
        if ($addonSlugsSent || $offEtsy) {
            try {
                $pdo->prepare('UPDATE Details SET expansionSlug = ?, hostPackSlug = ? WHERE projectID = ?')
                    ->execute([$expansionSlug, $hostPackSlug, $id]);
            } catch (PDOException $e) {
                error_log('details: expansionSlug/hostPackSlug not saved (run sql/044): ' . $e->getMessage());
            }
        }

        // ── Add-On (sql/068) ────────────────────────────────────────────────
        // Its own guarded statement, like the pack slugs above. Validated and
        // checked for clashes above; an off-Etsy type always clears it.
        // The link and slug are written only when sent (or when there is no
        // add-on any more), so an import carrying just `addOn` keeps both.
        if ($addOnSent || $offEtsy) {
            $addOnSet = ['addOn' => $addOn];
            if ($offEtsy || array_key_exists('addOnLink', $body)) $addOnSet['addOnLink'] = $addOnLink;
            if ($offEtsy || !$addOn || array_key_exists('addOnSlug', $body)) $addOnSet['addOnSlug'] = $addOnSlug;
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($addOnSet)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")
                    ->execute([...array_values($addOnSet), $id]);
            } catch (PDOException $e) {
                error_log('details: addOn not saved (run sql/068): ' . $e->getMessage());
            }
        }

        // ── Notes (sql/042) ─────────────────────────────────────────────────
        // Long free text. Its own guarded statement, like season above, so an
        // un-migrated database still saves; only written when the caller sent
        // it. Line breaks are kept; only the ends are trimmed.
        if (array_key_exists('notes', $body)) {
            $notes = trim(str_replace(["\r\n", "\r"], "\n", (string)($body['notes'] ?? '')));
            $notes = $notes === '' ? null : mb_substr($notes, 0, 20000);
            try {
                $pdo->prepare('UPDATE Details SET notes = ? WHERE projectID = ?')->execute([$notes, $id]);
            } catch (PDOException $e) {
                error_log('details: notes not saved (run sql/042): ' . $e->getMessage());
            }
        }

        // ── eCommerce platforms + their links (sql/062) ─────────────────────
        // Which stores the project is sold on (config/dod.php SALES_PLATFORMS)
        // and the Amazon / Shopify / TPT links. Their own guarded statement,
        // only the keys sent, so an import or an older client never blanks
        // them. `salesPlatforms` takes a list or a comma-separated string;
        // null means "not chosen" (the old Definition of Done), an empty list
        // means none of them. Unlike the other guarded writes a failure is
        // reported back (`platformsNotSaved`): the choice changes what the
        // Definition of Done asks, so a silent loss would look like a bug there.
        $platformFields = [];
        if (array_key_exists('salesPlatforms', $body)) {
            $platformFields['salesPlatforms'] = $body['salesPlatforms'] === null
                ? null
                : implode(',', normalizeSalesPlatforms($body['salesPlatforms']));
        }
        foreach (['amazonLink', 'shopifyLink', 'tptLink'] as $col) {
            if (!array_key_exists($col, $body)) continue;
            $v = trim((string)($body[$col] ?? ''));
            $platformFields[$col] = $v === '' ? null : mb_substr($v, 0, 500);
        }
        $platformsNotSaved = false;
        if ($platformFields) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($platformFields)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")
                    ->execute([...array_values($platformFields), $id]);
            } catch (PDOException $e) {
                error_log('details: sales platforms not saved (run sql/062): ' . $e->getMessage());
                $platformsNotSaved = true;
            }
        }

        // ── Puzzle Vault copy (sql/047) ─────────────────────────────────────
        // What "Create in Vault" sends to the puzzle page: description,
        // instruction, hints and completion note. Not on the form — only the
        // import (the /puzzle skill's Project Data.json) writes them, and only
        // the keys it sent, so a form save never blanks them. `hints` and
        // `completionNote` are the names older bundles used for the same copy.
        $vaultCopy = [];
        foreach (['vaultDescription' => null, 'vaultInstruction' => null, 'vaultCompletionNote' => 'completionNote'] as $col => $alias) {
            $key = array_key_exists($col, $body) ? $col : ($alias !== null && array_key_exists($alias, $body) ? $alias : null);
            if ($key === null) continue;
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string)($body[$key] ?? '')));
            $vaultCopy[$col] = $text === '' ? null : mb_substr($text, 0, 5000);
        }
        $hintsKey = array_key_exists('vaultHints', $body) ? 'vaultHints' : (array_key_exists('hints', $body) ? 'hints' : null);
        if ($hintsKey !== null) {
            $hints = [];
            foreach (is_array($body[$hintsKey]) ? $body[$hintsKey] : [] as $hint) {
                if (is_string($hint) && trim($hint) !== '') $hints[] = trim($hint);
            }
            $vaultCopy['vaultHints'] = $hints ? json_encode(array_slice($hints, 0, 10), JSON_UNESCAPED_UNICODE) : null;
        }
        if ($vaultCopy) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($vaultCopy)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")
                    ->execute([...array_values($vaultCopy), $id]);
            } catch (PDOException $e) {
                error_log('details: vault copy not saved (run sql/047): ' . $e->getMessage());
            }
        }

        // The Desk Code, checked above (a set value needs sql/073; clearing one
        // on a database without the column is a no-op).
        if ($deskCodeSent && ($deskCode !== null || schemaHasColumn($pdo, 'Details', 'deskCode'))) {
            $pdo->prepare('UPDATE Details SET deskCode = ? WHERE projectID = ?')->execute([$deskCode, $id]);
        }

        // ── Etsy follow-up messages (sql/067) ───────────────────────────────
        // Message 1 (thank-you) and Message 2 (7-day check-in) that Metrics'
        // follow-ups page copies for this product's Etsy orders, matched by
        // SKU = slug (api/released-projects.php sends them). Only the keys
        // sent are touched, so an import without them never blanks them.
        // '' clears one, and Metrics then uses its default for that message.
        $followupCopy = [];
        foreach (['followupMessage', 'sevenDayMessage'] as $col) {
            if (!array_key_exists($col, $body)) continue;
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string)($body[$col] ?? '')));
            $followupCopy[$col] = $text === '' ? null : mb_substr($text, 0, 5000);
        }
        if ($followupCopy) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($followupCopy)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")
                    ->execute([...array_values($followupCopy), $id]);
            } catch (PDOException $e) {
                error_log('details: follow-up messages not saved (run sql/067): ' . $e->getMessage());
            }
        }

        // ── Send Check-In Message (sql/076) ─────────────────────────────────
        // Whether Metrics lists a check-in for this product's orders, and how
        // many days after the order. Only the keys sent are touched; a null
        // sendCheckIn goes back to following the type (checkInEnabled()). On
        // needs a number of days, sent now or already stored. A problem is
        // reported (`checkInNotSaved`), never a failed save.
        $checkInNotSaved = null;
        if (array_key_exists('sendCheckIn', $body) || array_key_exists('checkInDays', $body)) {
            if (!schemaHasColumn($pdo, 'Details', 'sendCheckIn') || !schemaHasColumn($pdo, 'Details', 'checkInDays')) {
                $checkInNotSaved = 'The Send Check-In Message setting was not saved: run sql/076_check_in.sql (Diagnostics > Database).';
            } else {
                $stmt = $pdo->prepare('SELECT sendCheckIn, checkInDays FROM Details WHERE projectID = ?');
                $stmt->execute([$id]);
                $checkIn = $stmt->fetch(PDO::FETCH_ASSOC);
                if (array_key_exists('sendCheckIn', $body)) {
                    $checkIn['sendCheckIn'] = $body['sendCheckIn'] === null
                        ? null : (int)filter_var($body['sendCheckIn'], FILTER_VALIDATE_BOOLEAN);
                }
                $daysOk = true;
                if (array_key_exists('checkInDays', $body)) {
                    $raw  = $body['checkInDays'];
                    $days = ($raw === null || $raw === '') ? null : filter_var($raw, FILTER_VALIDATE_INT);
                    // The stored number stays valid even if the list changes later.
                    $daysOk = $days === null || in_array($days, CHECK_IN_DAYS, true)
                           || ($days !== false && $days === (int)$checkIn['checkInDays']);
                    $checkIn['checkInDays'] = $days;
                }
                if (!$daysOk) {
                    $checkInNotSaved = 'The Send Check-In Message setting was not saved: the days must be one of '
                                     . implode(', ', CHECK_IN_DAYS) . '.';
                } elseif ((int)$checkIn['sendCheckIn'] === 1 && $checkIn['checkInDays'] === null) {
                    $checkInNotSaved = 'The Send Check-In Message setting was not saved: choose how many days after the order to send it.';
                } else {
                    $pdo->prepare('UPDATE Details SET sendCheckIn = ?, checkInDays = ? WHERE projectID = ?')
                        ->execute([$checkIn['sendCheckIn'], $checkIn['checkInDays'], $id]);
                }
            }
        }

        // ── Special Message (sql/069) ───────────────────────────────────────
        // A special project's one-off Etsy message and its Message Date, which
        // Metrics lists with every order of this slug from that day on (sent
        // in api/released-projects.php's `specialMessages`). Only the keys
        // sent are touched; '' clears. Like the platforms above, a problem is
        // reported back (`specialMessageNotSaved`) rather than failing a save
        // that has already written everything else.
        $specialMessageNotSaved = null;
        $specialCopy = [];
        if (array_key_exists('specialMessage', $body)) {
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string)($body['specialMessage'] ?? '')));
            $specialCopy['specialMessage'] = $text === '' ? null : mb_substr($text, 0, 5000);
        }
        if (array_key_exists('specialMessageDate', $body)) {
            $raw = trim((string)($body['specialMessageDate'] ?? ''));
            if ($raw === '') {
                $specialCopy['specialMessageDate'] = null;
            } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                $specialCopy['specialMessageDate'] = $raw;
            } else {
                $specialMessageNotSaved = 'The Special Message Date was not saved: it must be a real date.';
            }
        }
        if ($specialCopy) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($specialCopy)));
            try {
                $pdo->prepare("UPDATE Details SET $sets WHERE projectID = ?")
                    ->execute([...array_values($specialCopy), $id]);
            } catch (PDOException $e) {
                error_log('details: special message not saved (run sql/069): ' . $e->getMessage());
                // Named only when there was something to keep; clearing a
                // column that doesn't exist yet loses nothing.
                if (array_filter($specialCopy, fn($v) => $v !== null)) {
                    $specialMessageNotSaved = 'The Special Message was not saved: run sql/069_special_message.sql (Diagnostics > Database).';
                }
            }
        }

        // ── Puzzles: one shared landing page ────────────────────────────────
        //
        // An elimination puzzle has no page of its own — it is a card on the
        // shared shelf at frenikadevon.com/puzzles. So the Landing Page field
        // is hidden on the form for these types and the value is set HERE,
        // where the product type is known. (The project POST/PUT can't do it:
        // productType lives in Details, which is written after the project.)
        //
        // THE CAMPAIGN LINKS ARE NOT MADE HERE. They used to be, on every save,
        // on the reasoning that a puzzle's page already exists so there is
        // nothing to wait for. That was wrong: /puzzles exists, but this
        // puzzle's CARD on it does not until someone presses + — and a tagged
        // link handed out before then sends people to a shelf the product is
        // not on. So generation moved to the moment the card lands
        // (api/puzzle-listing.php), which is the event that actually makes the
        // links honest. The manual Create UTM Links button still covers a
        // puzzle that was already listed before this changed.
        $puzzleLanding = null;
        // A puzzle book is a card on the Puzzle Book Shelf of the same page,
        // so its landing page is pinned the same way (PUZZLE_BOOK_PAGE).
        if (isPuzzleType($productType) || isPuzzleBookType($productType)) {
            $proj = $pdo->prepare('SELECT landingPage FROM Projects WHERE projectID = ?');
            $proj->execute([$id]);
            if ($row = $proj->fetch()) {
                // An Online Puzzle's front door is the Puzzle Desk, not /puzzles.
                $pinned = puzzleLandingPageFor($productType);
                if (trim((string)($row['landingPage'] ?? '')) !== $pinned) {
                    $pdo->prepare('UPDATE Projects SET landingPage = ? WHERE projectID = ?')
                        ->execute([$pinned, $id]);
                }
                $puzzleLanding = $pinned;
            }
        }

        // ── Escape rooms: no Etsy release date, ever ─────────────────────────
        //
        // This is the save that sets the type, so it is where a new project —
        // whose row was POSTed before its type existed — or one just retyped
        // to Escape Room loses any Etsy date it carried. Otherwise the room
        // would sit in Metrics' Etsy product list (api/released-projects.php).
        // The project PUT applies the same rule for edits.
        $etsyDateCleared = $offEtsy && clearEscapeRoomEtsyDate($pdo, $id, CHANGED_BY_ADMIN);

        $stmt = $pdo->prepare('SELECT * FROM Details WHERE projectID = ?');
        $stmt->execute([$id]);
        $saved = withListingAliases($stmt->fetch());
        if ($etsyDateCleared) {
            array_unshift($clearedForRoom, 'Etsy release date');
        }
        if ($clearedForRoom) {
            $saved['clearedForEscapeRoom'] = $clearedForRoom;
        }
        if ($platformsNotSaved) {
            $saved['platformsNotSaved'] = 'The eCommerce platforms and the Amazon / Shopify / TPT links were not saved: run sql/062_sales_platforms.sql (Diagnostics > Database).';
        }
        if ($specialMessageNotSaved !== null) {
            $saved['specialMessageNotSaved'] = $specialMessageNotSaved;
        }
        if ($checkInNotSaved !== null) {
            $saved['checkInNotSaved'] = $checkInNotSaved;
        }

        // ── Patreon listing → the vault puzzle's Patreon post ────────────────
        //
        // Linking copies the Patreon listing into the vault puzzle's "Tell the
        // crew" link (applyPuzzleLinkSettings()); this keeps it current when
        // the listing is edited afterwards. Only on an actual CHANGE, so an
        // ordinary save never touches the Puzzles DB, and only for a puzzle
        // type — on any other type accessCode is not a vault code. An empty or
        // non-URL listing leaves the vault alone, same as linking does.
        // Best-effort: the save has already succeeded.
        $newPatreon = trim((string) ($patreonListing ?? ''));
        if ($newPatreon !== $oldPatreonListing && isPuzzleType($productType) && !isDeskOnlyType($productType)
            && normalizePuzzleCode($accessCode) !== '') {
            $saved['vaultPatreonPost'] = syncPuzzlePatreonPost(normalizePuzzleCode($accessCode), $newPatreon);
        }

        // Reported back so the form can adopt the landing page it never showed.
        if ($puzzleLanding !== null) {
            $saved['landingPage'] = $puzzleLanding;
        }
        echo json_encode($saved);
    } catch (PDOException $e) {
        // Two saves racing past the Room # check above: the UNIQUE index is the
        // backstop, and its answer is the same 409, not a generic failure.
        if ($e->getCode() === '23000' && strpos($e->getMessage(), 'uq_details_room_number') !== false) {
            http_response_code(409);
            echo json_encode(['error' => 'That Room # is already used by another project. Enter a different room number.']);
            exit;
        }
        http_response_code(500);
        // This upsert writes every Details column, so the commonest cause of a
        // failure here is new code meeting a database the migration hasn't been
        // run against yet — and errorDetail() hides the real message on the live
        // host. Name the file to run instead of leaving "Failed to save details".
        $hint = schemaDetailsHint($pdo);
        echo json_encode([
            'error'  => $hint ?? 'Failed to save details',
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

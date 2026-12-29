<?php
/**
 * The Puzzle Desk (puzzles.frenikadevon.com/desk) — what this tracker reads
 * from it and writes to it. SPEC_PuzzleDesk.md §13.
 *
 * An Online Puzzle is an online elimination puzzle played on the Desk. Its
 * playable case is AUTHORED in the Desk admin (puzzles…/desk/admin.php): the
 * ledger, the clues, the card. What the tracker owns is the LISTING — the facts
 * every product has, kept here and copied across:
 *
 *     desk_cases.title         ← Projects.projectName
 *     desk_cases.blurb         ← Details.blurb
 *     desk_cases.etsy_url      ← /go/shopify/<slug>, or /go/etsy/<slug> for a
 *                                project sold on Etsy (deskStore(); the pretty
 *                                link, so a relisted product needs no resync;
 *                                the Desk's column kept its old name)
 *     desk_cases.release_date  ← the store's release date: the Shopify row's
 *                                date under eCommerce Platforms, else
 *                                Projects.releaseDate (the Desk hides the case
 *                                until then, compared when the page loads —
 *                                no scheduled job)
 *     settings.tracker         ← {projectId, slug, difficulty, eliminationType,
 *                                 store, publicDate (the store's date: the
 *                                 Desk's New cases list waits for it even when
 *                                 a Combo Puzzle's case opens earlier),
 *                                 syncedAt}; its presence is what "listed by the
 *                                 tracker" means, and the Desk admin then shows
 *                                 those four fields read-only
 *     desk_cases.is_live = 1   ← the + itself
 *
 * The case is found by the project's ACCESS CODE: Details.accessCode = the
 * case's own `desk_cases.code` (spec §11: one shared code per case; since
 * 2026-12-06 a Desk case is not a Vault puzzle). The + (api/desk-listing.php) refuses by name when the
 * listing or blurb is missing, or when there is no valid playable case for
 * that code. Every later Save re-copies the fields (api/site-sync.php), so the
 * tracker wins over a hand edit — edit them here.
 *
 * A COMBO PUZZLE (isComboPuzzleType(), 2026-12-04) is also a printable puzzle
 * whose Vault page owns Details.accessCode, so its case is found by
 * Details.deskCode instead (sql/073). deskCodeOf() is the one place that picks.
 *
 * It writes the Vault database directly, like lib/puzzle-vault.php beside it
 * (linkedDb('puzzle')). Every function takes that PDO as an argument, so the
 * caller owns the connection and its failure — and a test can hand it a copy.
 */

require_once __DIR__ . '/../config/puzzle-vault.php';   // normalizePuzzleCode(), DIFFICULTY_LEVELS, PUZZLE_DESK_PAGE
require_once __DIR__ . '/../config/pretty-links.php';   // prettyLinkFor()
require_once __DIR__ . '/../config/dod.php';            // dodSalesPlatforms()

/**
 * The store an Online Puzzle's buy link goes to: 'shopify' or 'etsy'.
 * An Online Puzzle is sold on Shopify (Etsy doesn't allow selling access
 * codes), so Shopify unless the project says Etsy: its eCommerce Platforms
 * list names Etsy and not Shopify, or (nothing recorded) it has an Etsy
 * listing and no Shopify link. The project rows this file is given carry
 * salesPlatforms / shopifyLink / listing (NULL before sql/062).
 */
function deskStore(array $project): string
{
    $list = dodSalesPlatforms($project);
    if ($list !== null && in_array('shopify', $list, true)) return 'shopify';
    if ($list !== null && in_array('etsy', $list, true))    return 'etsy';
    if (trim((string) ($project['shopifyLink'] ?? '')) !== '') return 'shopify';
    if (trim((string) ($project['listing'] ?? '')) !== '')     return 'etsy';
    return 'shopify';
}

/** The store's listing URL as saved (the redirector reads the same column). */
function deskStoreListing(array $project): string
{
    return trim((string) ($project[deskStore($project) === 'shopify' ? 'shopifyLink' : 'listing'] ?? ''));
}

/**
 * The code this project's Desk case is found by: Details.deskCode for a Combo
 * Puzzle (its accessCode is its Vault puzzle's), accessCode for an Online Puzzle.
 * Normalized; '' when unset.
 */
function deskCodeOf(array $project): string
{
    $combo = isComboPuzzleType($project['productType'] ?? null);
    return normalizePuzzleCode($combo ? ($project['deskCode'] ?? '') : ($project['accessCode'] ?? ''));
}

/** What the form calls that code, for messages. */
function deskCodeLabel(array $project): string
{
    return isComboPuzzleType($project['productType'] ?? null) ? 'Desk Code' : 'Puzzle Code';
}

/**
 * The Desk case behind a code, or null. Throws PDOException — including for a
 * Vault without the Desk tables (sql/migrate_2026_11_desk.sql not run there).
 */
function deskCaseForCode(PDO $vault, ?string $code): ?array
{
    $code = normalizePuzzleCode($code);
    if ($code === '') return null;
    $cols = 'c.id, c.slug, c.title, c.content, c.compiled IS NOT NULL AS valid, c.is_live, c.is_demo, c.is_teaser,
             c.release_date, c.etsy_url, c.blurb, c.card_art_name, c.settings';
    try {
        // The case's own code (2026-12-06): a Desk case is not a Vault puzzle.
        // The Desk admin moved each code here and deleted the old Vault puzzle
        // (desk_adopt_vault_projects() in the Puzzles repo), so the old join
        // below finds nothing for an adopted case.
        $st = $vault->prepare("SELECT $cols, c.code FROM desk_cases c WHERE c.code = ? ORDER BY c.id LIMIT 1");
        $st->execute([$code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } catch (PDOException $e) {
        // A Vault that hasn't run sql/migrate_2026_12_desk_codes.sql yet.
        $first = $e;
    }
    // The old way: the code lives on the Vault puzzle the case points at
    // (before that migration, or a case the Desk admin hasn't adopted yet).
    try {
        $st = $vault->prepare("SELECT $cols, p.code FROM desk_cases c JOIN projects p ON p.id = c.project_id
                                WHERE p.code = ? ORDER BY c.id LIMIT 1");
        $st->execute([$code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // No Desk tables at all: both lookups failed, so say so (the caller
        // reports it). Otherwise only the old column is gone: not found.
        if (isset($first)) throw $first;
        $row = false;
    }
    return $row ?: null;
}

/**
 * The state the form and the Definition of Done need, out of one case row.
 * `valid` means the Desk's own validator passed when it was last saved there
 * (desk_cases.compiled is only written for a valid case) and it is not a
 * test fixture, a demo or a teaser — a case a buyer could actually play.
 */
function deskCaseState(?array $row): array
{
    if ($row === null) {
        return ['found' => false, 'valid' => false, 'card' => false, 'listed' => false, 'live' => false];
    }
    $content  = json_decode((string) $row['content'], true) ?: [];
    $card     = is_array($content['card'] ?? null) ? $content['card'] : [];
    $settings = json_decode((string) ($row['settings'] ?? ''), true) ?: [];
    $fixture  = !empty($content['fixture']);
    $special  = (int) $row['is_demo'] === 1 || (int) $row['is_teaser'] === 1;

    $problem = null;
    if ($fixture)                 $problem = 'it is a test fixture, which can never be sold';
    elseif ($special)             $problem = 'it is marked as the demo or the teaser in the Desk admin';
    elseif (!(int) $row['valid']) $problem = 'it does not pass the validator yet — open it in the Desk admin and fix the errors';

    $hasArt     = (string) $row['card_art_name'] !== '' || ($card['generic_art'] ?? false) === true;
    $hasTagline = trim((string) ($card['tagline'] ?? '')) !== '';

    return [
        'found'      => true,
        'slug'       => (string) $row['slug'],
        'title'      => (string) $row['title'],
        'valid'      => $problem === null,
        'problem'    => $problem,
        'card'       => $hasArt && $hasTagline,
        'cardArt'    => $hasArt,
        'cardTagline'=> $hasTagline,
        'live'       => (int) $row['is_live'] === 1,
        'listed'     => (int) $row['is_live'] === 1 && is_array($settings['tracker'] ?? null),
        'releaseDate'=> (string) $row['release_date'],
        'released'   => (string) $row['release_date'] === '' || (string) $row['release_date'] <= deskToday(),
        'etsyUrl'    => (string) $row['etsy_url'],
        // A Desk case has no Vault solution code (it is not a Vault puzzle).
        'solutionCode' => '',
    ];
}

/**
 * Is this case already this project's, just never stamped? A case made live in
 * the Desk admin (not by List on the Desk) has no settings.tracker, so it read
 * "Not listed yet" although it was on sale (The Great Christmas Escape,
 * 2026-12-16). The code is the link, and the Desk's links all carry the case's
 * slug, so a found, valid, LIVE case whose slug equals the project's slug and
 * that nothing is missing for (deskListingNeeds() empty) is adopted: the
 * tracker stamp is written and it counts as listed from then on. A case that
 * isn't live yet still waits for the button, which is what publishes it.
 */
function deskCaseAdoptable(array $state, array $needs): bool
{
    return $state['found'] && $state['valid'] && $state['live'] && !$state['listed'] && !$needs;
}

/**
 * Write only the tracker stamp (settings.tracker) onto a case, leaving its
 * title, blurb, link and date alone: the next Save copies those across.
 */
function deskStampTracker(PDO $vault, int $caseId, array $tracker): void
{
    $st = $vault->prepare('SELECT settings FROM desk_cases WHERE id = ?');
    $st->execute([$caseId]);
    $settings = json_decode((string) $st->fetchColumn(), true) ?: [];
    $settings['tracker'] = $tracker;
    $vault->prepare('UPDATE desk_cases SET settings = ? WHERE id = ?')->execute([
        json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $caseId,
    ]);
}

/** Today on the Desk's clock (it compares release dates in Central time). */
function deskToday(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format('Y-m-d');
}

/**
 * What a project still lacks before the +, each named — every one lives in a
 * different place on the form, so "which one" is the whole value of the
 * message. $project: projectName, slug, releaseDate, listing, blurb.
 */
function deskListingNeeds(array $project, array $state, string $code): array
{
    $needs = [];
    $store = deskStore($project);
    $slug = strtolower(trim((string) ($project['slug'] ?? '')));
    if ($slug === '' || !preg_match('/^[a-z0-9-]+$/', $slug)) {
        $needs[] = 'a lowercase-hyphenated slug (the buy link is /go/' . $store . '/<slug>)';
    }
    if (deskStoreListing($project) === '') {
        $needs[] = $store === 'shopify'
            ? 'the Shopify link (a Shopify row under eCommerce Platforms with its listing link; the Desk\'s buy link redirects to it)'
            : 'the Etsy Listing (the Desk\'s buy link redirects to it)';
    }
    if (trim((string) ($project['blurb'] ?? '')) === '') {
        $needs[] = 'the Blurb (it is the description on the Desk\'s New Cases shelf)';
    }
    if ($code === '') {
        $needs[] = 'the ' . deskCodeLabel($project) . ' (the Desk finds the case by it)';
    } elseif (!$state['found']) {
        $needs[] = 'a playable case with the code ' . $code . ' — author it in the Desk admin and give it that code';
    } elseif (!$state['valid']) {
        $needs[] = 'a valid playable case: the case with the code ' . $code . ' can\'t be sold because ' . $state['problem'];
    } elseif ($slug !== '' && $state['slug'] !== $slug) {
        // The case's slug is in every link the Desk makes for it — the shared
        // card's /go/<store>/<slug>, ?case=<slug> — and the redirector finds the
        // listing by THIS project's slug. Two different slugs = dead card links.
        $needs[] = 'matching slugs: the Desk case is "' . $state['slug'] . '" but this project is "' . $slug
                 . '" (the shared card links to /go/' . $store . '/<slug>, so change one to match)';
    }
    return $needs;
}

/**
 * The STORE's release date (Y-m-d or ''): the Shopify row's date when the buy
 * link goes to Shopify, else Projects.releaseDate. This is when the /puzzles
 * card appears (api/site-sync.php) for every Desk type.
 */
function deskStoreReleaseDate(array $project): string
{
    $date    = deskStore($project) === 'shopify' ? (string) ($project['shopifyDate'] ?? '') : '';
    $release = substr(trim($date !== '' ? $date : (string) ($project['releaseDate'] ?? '')), 0, 10);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $release) ? $release : '';
}

/**
 * The day the CASE opens on the Desk (desk_cases.release_date). For an Online
 * Puzzle that is the store's date: its Patreons have their own Closed beta
 * code. A COMBO PUZZLE has one Desk code for every buyer, and Patreons get the
 * PDF (with that code) at T − 7, so its case opens on the Patreon release date
 * when one is set and earlier than the store's (owner's decision, 2026-12-04).
 * Its /puzzles card still waits for the store's date.
 */
function deskCaseOpenDate(array $project): string
{
    $store = deskStoreReleaseDate($project);
    if (isComboPuzzleType($project['productType'] ?? null)) {
        $patreon = substr(trim((string) ($project['patreonReleaseDate'] ?? '')), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $patreon) && ($store === '' || $patreon < $store)) return $patreon;
    }
    return $store;
}

/** The synced fields, built from the project. */
function deskListingFields(array $project, int $projectId): array
{
    $slug    = strtolower(trim((string) ($project['slug'] ?? '')));
    $store   = deskStore($project);
    $release = deskCaseOpenDate($project);
    $level   = normalizeDifficulty($project['difficulty'] ?? '');
    return [
        'title'        => mb_substr(trim((string) $project['projectName']), 0, 250),
        'blurb'        => mb_substr(trim((string) ($project['blurb'] ?? '')), 0, 1000),
        'etsy_url'     => prettyLinkFor($store, $slug),   // the Desk's column name; any store's link
        'release_date' => $release,   // deskCaseOpenDate(): a Combo Puzzle opens at the Patreon date
        'tracker'      => [
            'projectId'       => $projectId,
            'slug'            => $slug,
            'difficulty'      => $level,
            'difficultyLabel' => $level !== '' ? (string) DIFFICULTY_LEVELS[$level][0] : '',
            'stars'           => $level !== '' ? difficultyStars($level) : 0,
            'eliminationType' => normalizeEliminationType($project['eliminationType'] ?? ''),
            'store'           => $store,
            // The day the case is shown to the PUBLIC (the Desk's New cases
            // list, its "newest case" pick): the store's date. A Combo Puzzle
            // opens earlier (release_date = Patreon date) for code holders only.
            'publicDate'      => deskStoreReleaseDate($project),
            'syncedAt'        => gmdate('Y-m-d\TH:i:s\Z'),
        ],
    ];
}

/**
 * Write the synced fields onto the case (and, with $goLive, publish it).
 * Keeps every other key of desk_cases.settings.
 */
function deskWriteListing(PDO $vault, int $caseId, array $fields, bool $goLive): void
{
    $st = $vault->prepare('SELECT settings FROM desk_cases WHERE id = ?');
    $st->execute([$caseId]);
    $settings = json_decode((string) $st->fetchColumn(), true) ?: [];
    $settings['tracker'] = $fields['tracker'];

    $sql = 'UPDATE desk_cases SET title = ?, blurb = ?, etsy_url = ?, release_date = ?, settings = ?, updated_at = ?'
         . ($goLive ? ', is_live = 1' : '') . ' WHERE id = ?';
    $vault->prepare($sql)->execute([
        $fields['title'], $fields['blurb'], $fields['etsy_url'], $fields['release_date'],
        json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        gmdate('Y-m-d H:i:s'), $caseId,
    ]);
}

/**
 * The project row this file needs, from the TRACKER database:
 * projectName, slug, releaseDate, patreonReleaseDate, listing, blurb, difficulty, eliminationType,
 * accessCode, deskCode (NULL before sql/073), solutionCode, productType, salesPlatforms and shopifyLink (NULL before
 * sql/062), and shopifyDate (the Shopify row's date under eCommerce
 * Platforms, NULL without one). Null when there is no such project.
 */
function deskProjectRow(PDO $pdo, int $projectId): ?array
{
    require_once __DIR__ . '/schema.php';
    $stores = schemaHasColumn($pdo, 'Details', 'salesPlatforms')
        ? 'd.salesPlatforms, d.shopifyLink' : 'NULL AS salesPlatforms, NULL AS shopifyLink';
    $deskCode = schemaHasColumn($pdo, 'Details', 'deskCode') ? 'd.deskCode' : 'NULL AS deskCode';
    $date = schemaHasTable($pdo, 'ProductPlatforms')
        ? "(SELECT pp.plannedDate FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
             WHERE pp.projectID = p.projectID AND pl.slug = 'shopify' LIMIT 1) AS shopifyDate"
        : 'NULL AS shopifyDate';
    $st = $pdo->prepare(
        "SELECT p.projectID, p.projectName, p.slug, p.releaseDate, p.patreonReleaseDate,
                d.listing, d.blurb, d.difficulty, d.eliminationType, d.accessCode, $deskCode, d.solutionCode, d.productType,
                $stores, $date
           FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID
          WHERE p.projectID = ?"
    );
    $st->execute([$projectId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * The Definition of Done's two Desk facts for a project, as $ctx keys:
 * ['deskCase' => bool, 'deskCard' => bool], or [] when the Desk could not be
 * asked (no code yet, unreachable Vault, tables not migrated) — absent never
 * blocks, exactly like puzzleVaultComplete().
 */
function deskDodContext(PDO $pdo, int $projectId, ?PDO $vault = null): array
{
    try {
        $code = deskCodeOf(deskProjectRow($pdo, $projectId) ?? []);
        if ($code === '') return [];
        if ($vault === null) {
            require_once __DIR__ . '/linked-db.php';
            $vault = linkedDb('puzzle');
        }
        $state = deskCaseState(deskCaseForCode($vault, $code));
        return ['deskCase' => $state['valid'], 'deskCard' => $state['found'] && $state['card']];
    } catch (Throwable $e) {
        return [];
    }
}

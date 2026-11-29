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
 *                                 syncedAt}; its presence is what "listed by the
 *                                 tracker" means, and the Desk admin then shows
 *                                 those four fields read-only
 *     desk_cases.is_live = 1   ← the + itself
 *
 * The case is found by the project's ACCESS CODE: Details.accessCode = the
 * Vault `projects.code` that desk_cases.project_id points at (spec §11: one
 * shared code per case). The + (api/desk-listing.php) refuses by name when the
 * listing or blurb is missing, or when there is no valid playable case for
 * that code. Every later Save re-copies the fields (api/site-sync.php), so the
 * tracker wins over a hand edit — edit them here.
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
 * The Desk case behind a code, or null. Throws PDOException — including for a
 * Vault without the Desk tables (sql/migrate_2026_11_desk.sql not run there).
 */
function deskCaseForCode(PDO $vault, ?string $code): ?array
{
    $code = normalizePuzzleCode($code);
    if ($code === '') return null;
    $st = $vault->prepare(
        'SELECT c.id, c.slug, c.title, c.content, c.compiled IS NOT NULL AS valid, c.is_live, c.is_demo, c.is_teaser,
                c.release_date, c.etsy_url, c.blurb, c.card_art_name, c.settings, p.code, p.completion_code
           FROM desk_cases c JOIN projects p ON p.id = c.project_id
          WHERE p.code = ? ORDER BY c.id LIMIT 1'
    );
    $st->execute([$code]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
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
        // The code that unlocks the reveal, as the Desk's vault row holds it.
        'solutionCode' => strtoupper(trim((string) ($row['completion_code'] ?? ''))),
    ];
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
        $needs[] = 'the Puzzle Code (the Desk finds the case by it)';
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

/** The synced fields, built from the project. */
function deskListingFields(array $project, int $projectId): array
{
    $slug    = strtolower(trim((string) ($project['slug'] ?? '')));
    $store   = deskStore($project);
    $date    = $store === 'shopify' ? (string) ($project['shopifyDate'] ?? '') : '';
    $release = substr(trim($date !== '' ? $date : (string) ($project['releaseDate'] ?? '')), 0, 10);
    $level   = normalizeDifficulty($project['difficulty'] ?? '');
    return [
        'title'        => mb_substr(trim((string) $project['projectName']), 0, 250),
        'blurb'        => mb_substr(trim((string) ($project['blurb'] ?? '')), 0, 1000),
        'etsy_url'     => prettyLinkFor($store, $slug),   // the Desk's column name; any store's link
        'release_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $release) ? $release : '',
        'tracker'      => [
            'projectId'       => $projectId,
            'slug'            => $slug,
            'difficulty'      => $level,
            'difficultyLabel' => $level !== '' ? (string) DIFFICULTY_LEVELS[$level][0] : '',
            'stars'           => $level !== '' ? difficultyStars($level) : 0,
            'eliminationType' => normalizeEliminationType($project['eliminationType'] ?? ''),
            'store'           => $store,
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
 * projectName, slug, releaseDate, listing, blurb, difficulty, eliminationType,
 * accessCode, solutionCode, productType, salesPlatforms and shopifyLink (NULL before
 * sql/062), and shopifyDate (the Shopify row's date under eCommerce
 * Platforms, NULL without one). Null when there is no such project.
 */
function deskProjectRow(PDO $pdo, int $projectId): ?array
{
    require_once __DIR__ . '/schema.php';
    $stores = schemaHasColumn($pdo, 'Details', 'salesPlatforms')
        ? 'd.salesPlatforms, d.shopifyLink' : 'NULL AS salesPlatforms, NULL AS shopifyLink';
    $date = schemaHasTable($pdo, 'ProductPlatforms')
        ? "(SELECT pp.plannedDate FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
             WHERE pp.projectID = p.projectID AND pl.slug = 'shopify' LIMIT 1) AS shopifyDate"
        : 'NULL AS shopifyDate';
    $st = $pdo->prepare(
        "SELECT p.projectID, p.projectName, p.slug, p.releaseDate,
                d.listing, d.blurb, d.difficulty, d.eliminationType, d.accessCode, d.solutionCode, d.productType,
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
        $st = $pdo->prepare('SELECT accessCode FROM Details WHERE projectID = ?');
        $st->execute([$projectId]);
        $code = normalizePuzzleCode($st->fetchColumn() ?: null);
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

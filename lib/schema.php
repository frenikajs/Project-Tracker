<?php
/**
 * Migration-state checks.
 *
 * Deploys here are hand-run SQL plus manual uploads, so the common failure is
 * new code meeting an old schema. errorDetail() deliberately hides the real
 * PDO message on the live host, which leaves "See the server error log" as the
 * only clue. These helpers turn that into a message that names the migration
 * to run. They only ever reveal our own table names and migration filenames,
 * never query text or data.
 */

// Both checks read information_schema with a plain SELECT, NOT `SHOW TABLES
// LIKE ?` / `SHOW COLUMNS ... LIKE ?`. The connection uses native prepares
// (ATTR_EMULATE_PREPARES false, config/db.php), and MySQL refuses SHOW TABLES /
// SHOW COLUMNS as prepared statements. The hint helpers below swallowed that
// failure into "no hint"; the migration runner (lib/migrations.php) cannot.

// True when $table exists in the current database.
function schemaHasTable(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

// True when $table has a $column (false when the table doesn't exist).
//
// Answers are remembered for the rest of the request (information_schema is
// one of the slower things to ask on a shared MySQL server, and some requests
// probe the same column several times). A request that ADDS a column — the
// migration runner — passes $fresh = true to see it.
function schemaHasColumn(PDO $pdo, string $table, string $column, bool $fresh = false): bool {
    static $known = [];
    $key = spl_object_id($pdo) . "|$table|$column";
    if (!$fresh && isset($known[$key])) return $known[$key];
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    $stmt->execute([$table, $column]);
    return $known[$key] = (bool)$stmt->fetchColumn();
}

// Columns added to `Details` by a migration, newest first, as
// column => the file that adds it. A save writes every one of these, so a
// missing one fails the whole upsert with "Unknown column" — and errorDetail()
// hides that on the live host, leaving "Failed to save details" and nothing to
// go on. schemaDetailsHint() turns it back into the filename to run.
//
// ADD A ROW HERE whenever a migration adds a Details column that api/details.php
// writes. It is two lines, and it is the difference between a five-second fix
// and a dead end.
const DETAILS_COLUMN_MIGRATIONS = [
    'sendCheckIn'       => 'sql/076_check_in.sql',
    'checkInDays'       => 'sql/076_check_in.sql',
    'salesPlatforms'    => 'sql/062_sales_platforms.sql',
    'amazonLink'        => 'sql/062_sales_platforms.sql',
    'shopifyLink'       => 'sql/062_sales_platforms.sql',
    'tptLink'           => 'sql/062_sales_platforms.sql',
    'hook'              => 'sql/049_registry.sql',
    'audience'          => 'sql/049_registry.sql',
    'spineOverride'     => 'sql/049_registry.sql',
    'evergreenCadence'  => 'sql/049_registry.sql',
    'roomNumber'        => 'sql/035_escape_room.sql',
    'betaStartDate'     => 'sql/035_escape_room.sql',
    'betaEndDate'       => 'sql/035_escape_room.sql',
    'earlyReleaseDate'  => 'sql/035_escape_room.sql',
    'earlyReleasePrice' => 'sql/035_escape_room.sql',
    'accessLiveDate'    => 'sql/035_escape_room.sql',
    'addOn'           => 'sql/068_add_on.sql',
    'deskCode'        => 'sql/073_combo_puzzle.sql',
    'eliminationCount' => 'sql/081_puzzle_facts.sql',
    'clueCount'        => 'sql/081_puzzle_facts.sql',
    'clueType'         => 'sql/081_puzzle_facts.sql',
    'addOnLink'       => 'sql/068_add_on.sql',
    'addOnSlug'       => 'sql/068_add_on.sql',
    'expansionSlug'   => 'sql/044_addon_slugs.sql',
    'hostPackSlug'    => 'sql/044_addon_slugs.sql',
    'notes'           => 'sql/042_notes.sql',
    'season'          => 'sql/041_season.sql',
    'isSpecial'       => 'sql/036_is_special.sql',
    'freeOn'          => 'sql/038_free_and_mystery_shelf.sql',
    'mysteryShelf'    => 'sql/038_free_and_mystery_shelf.sql',
    'patreonLive'     => 'sql/029_patreon_live.sql',
    'hostPack'        => 'sql/028_host_pack.sql',
    'hostPackLink'    => 'sql/028_host_pack.sql',
    'difficulty'      => 'sql/026_difficulty.sql',
    'expansionLink'   => 'sql/025_expansion_link.sql',
    'specialPage'     => 'sql/023_special_page.sql',
    'eliminationType' => 'sql/022_elimination_type.sql',
    'solutionCode'    => 'sql/020_solution_code.sql',
    'patreonListing'  => 'sql/021_patreon_listing.sql',
];

// Which Details migration hasn't been run, as a message to show the user, or
// null when every column is present (meaning the failure was something else).
// Safe to call from a catch block — a failure in here just yields null.
function schemaDetailsHint(PDO $pdo): ?string {
    try {
        $missing = [];
        foreach (DETAILS_COLUMN_MIGRATIONS as $column => $file) {
            if (!schemaHasColumn($pdo, 'Details', $column)) {
                $missing[$column] = $file;
            }
        }
        if (!$missing) return null;

        $files = array_values(array_unique(array_values($missing)));
        sort($files);
        return 'The Details table is missing ' . implode(', ', array_keys($missing))
             . ' - run ' . implode(' and ', $files) . ' against this database.';
    } catch (PDOException $e) {
        return null;
    }
}

// What's missing for the Types feature, as a message to show the user, or null
// if the schema is complete (meaning the failure was something else). Safe to
// call from a catch block — a failure in here just yields null.
function schemaTypesHint(PDO $pdo): ?string {
    try {
        if (!schemaHasTable($pdo, 'ProductTypes')) {
            return 'The ProductTypes table is missing - run sql/016_product_types.sql against this database.';
        }
        if (!schemaHasTable($pdo, 'TodoTypes')) {
            return 'The TodoTypes table is missing - run sql/018_todo_types.sql against this database.';
        }
        // Types became a two-level hierarchy in sql/031; the list query selects
        // parentID, so a database without it fails on every read of the page.
        if (!schemaHasColumn($pdo, 'ProductTypes', 'parentID')) {
            return 'The ProductTypes table is missing parentID - run sql/031_type_hierarchy.sql against this database.';
        }
    } catch (PDOException $e) {
        return null;
    }
    return null;
}

// Whether Important Dates can be rescheduled yet, as a message to show the
// user, or null when the schema is complete. Both columns arrive together in
// sql/030, and a save writes both, so one check covers it. Safe from a catch.
function schemaProjectDatesHint(PDO $pdo): ?string {
    try {
        if (!schemaHasTable($pdo, 'ProjectDates')) {
            return 'The ProjectDates table is missing - run sql/013_project_dates.sql against this database.';
        }
        if (!schemaHasColumn($pdo, 'ProjectDates', 'anchor')) {
            return 'The ProjectDates table is missing anchor/offsetDays - run sql/030_date_offsets.sql against this database.';
        }
    } catch (PDOException $e) {
        return null;
    }
    return null;
}

// What the one-off links feature needs from OTHER files, as column => the file
// that defines it. Deploys here are hand-uploaded, so the commonest failure is
// not a missing migration but a missing UPLOAD: lib/links.php calls into
// config/pretty-links.php and config/utm.php, and an older copy of either on
// the server means a "Call to undefined function" — an Error, not a
// PDOException, which used to end the request with no body at all.
//
// ADD A ROW HERE whenever lib/links.php starts calling something new from a
// config file, exactly as DETAILS_COLUMN_MIGRATIONS is kept up to date.
const LINKS_CODE_DEPENDENCIES = [
    'standaloneLinkFor'       => 'config/pretty-links.php',
    'isStandaloneLinkChannel' => 'config/pretty-links.php',
    'buildUtmUrl'             => 'config/utm.php',
];

// Which file the server is missing or running an old copy of, as a message to
// show the user, or null when everything the links code calls is present.
// Cheap enough to run before the work rather than only in a catch block.
function schemaLinksCodeHint(): ?string {
    $stale = [];
    foreach (LINKS_CODE_DEPENDENCIES as $fn => $file) {
        if (!function_exists($fn)) $stale[$file] = true;
    }
    if (!defined('PRETTY_LINK_BASE')) $stale['config/pretty-links.php'] = true;
    if (!defined('UTM_CHANNELS'))     $stale['config/utm.php']          = true;

    if (!$stale) return null;

    $files = array_keys($stale);
    sort($files);
    return 'The server is running an out-of-date ' . implode(' and ', $files)
         . ' - upload the current file(s), then reload.';
}

// Whether the one-off links feature has its table yet, as a message to show
// the user, or null when it does (meaning the failure was something else).
// Safe to call from a catch block.
function schemaLinksHint(PDO $pdo): ?string {
    try {
        if (!schemaHasTable($pdo, 'Links')) {
            return 'The Links table is missing - run sql/027_links.sql against this database.';
        }
    } catch (PDOException $e) {
        return null;
    }
    return null;
}

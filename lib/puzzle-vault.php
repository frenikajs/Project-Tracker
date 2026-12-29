<?php
require_once __DIR__ . '/../config/puzzle-vault.php';
require_once __DIR__ . '/../config/dod.php';   // isPuzzleType() — see projectUsingCode()
require_once __DIR__ . '/linked-db.php';        // linkedDb() — see puzzleVaultComplete()
require_once __DIR__ . '/outbound.php';         // outboundExec() — cap, cool-down

// ============================================================================
// lib/puzzle-vault.php — every read and write this app makes against the
// Puzzle Vault (the Puzzles DB behind puzzles.frenikadevon.com).
//
// Shared by the three endpoints that touch it so they cannot drift apart:
//   • api/puzzle-sync.php   — best-effort seeding during a JSON import
//   • api/puzzle-create.php — the interactive "Create Puzzle" button
//   • api/puzzle-vault.php  — the read the project form paints its panel from
//
// Same arrangement as lib/utm.php: two endpoints generating campaign links had
// to build identical URLs, so the builder lives in one file. Here it matters
// more — the import path and the button path write the SAME puzzle row, and a
// difference between them would show up as a puzzle that behaves differently
// depending on which way it was created.
//
// Every function takes the vault PDO as an argument rather than calling
// linkedDb('puzzle') itself, so the caller owns the connection (and its failure).
// ============================================================================

/** Max hints stored per puzzle — one per clue, in clue order. */
const PUZZLE_MAX_HINTS = 10;

/**
 * Turn plain text into the sanitized HTML the vault stores.
 *
 * description / instruction / notes / completion_note over there hold HTML and
 * the puzzle page injects them with innerHTML. We have no sanitizer, so mirror
 * that app's own rule for a markup-free value: escape it, wrap it in a
 * paragraph, and split blank-line-separated blocks into separate paragraphs.
 * $maxLen is the VARCHAR width of the destination column — never send more
 * than it holds, or MySQL truncates mid-entity.
 */
function puzzleHtml(string $text, int $maxLen): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $paras = preg_split('/\R{2,}/', $text);
    $html  = '';
    foreach ($paras as $p) {
        $p = trim($p);
        if ($p === '') continue;
        $html .= '<p>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</p>';
    }
    return mb_substr($html, 0, $maxLen);
}

/**
 * Normalize a hints array: strings only, blanks dropped, first N kept.
 * Returns the HTML bodies ready to insert as `notes` rows.
 */
function puzzleHintBodies(array $hints): array
{
    $bodies = [];
    foreach ($hints as $hint) {
        if (!is_string($hint)) continue;
        $html = puzzleHtml($hint, 5000);
        if ($html === '') continue;
        $bodies[] = $html;
        if (count($bodies) >= PUZZLE_MAX_HINTS) break;
    }
    return $bodies;
}

/**
 * Find a vault puzzle by its code, or null.
 *
 * THIS IS THE MATCH between a tracker project and its puzzle: the project's
 * `Details.accessCode` against the vault's UNIQUE `projects.code`. Both sides
 * are normalized to uppercase first (see normalizePuzzleCode), because that is
 * what the Puzzles app does on both storage and lookup — comparing raw values
 * would report "no puzzle" for a puzzle that is plainly there.
 *
 * Deliberately does NOT return completion_note: the tracker shows the code, not
 * the reveal, and there is no reason to copy solver-facing prose across apps.
 */
function findPuzzleByCode(PDO $vault, ?string $code): ?array
{
    $code = normalizePuzzleCode($code);
    if ($code === '') return null;

    $stmt = $vault->prepare(
        'SELECT id, code, title, completion_code, puzzle_type, request_feedback, created_at, updated_at
           FROM projects WHERE code = ?'
    );
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) return null;

    $notes = $vault->prepare('SELECT COUNT(*) FROM notes WHERE project_id = ?');
    $notes->execute([(int) $row['id']]);

    return [
        'id'              => (int) $row['id'],
        'code'            => (string) $row['code'],
        'title'           => (string) $row['title'],
        'solutionCode'    => (string) $row['completion_code'],
        'puzzleType'      => (string) $row['puzzle_type'],
        'requestFeedback' => (bool) $row['request_feedback'],
        'hints'           => (int) $notes->fetchColumn(),
        'createdAt'       => (string) $row['created_at'],
        'updatedAt'       => (string) $row['updated_at'],
    ];
}

/**
 * The three platform-tagged share links for a code, ready for the UI.
 *
 * Always returns all of PUZZLE_VAULT_PLATFORMS in config order (general first),
 * or [] with no code. The platform tag is the puzzle's campaign tracking — the
 * reason a scan off a printed Etsy insert registers as an Etsy visit — so the
 * Etsy and Patreon links are not decoration; using the general one everywhere
 * throws that attribution away.
 */
function puzzleShareLinks(?string $code): array
{
    $code = normalizePuzzleCode($code);
    if ($code === '') return [];

    $links = [];
    foreach (PUZZLE_VAULT_PLATFORMS as $key => $label) {
        $links[] = [
            'platform' => $key,
            'label'    => $label,
            'url'      => puzzleShareUrl($code, $key),
        ];
    }
    return $links;
}

/**
 * Insert one puzzle (and its hints) into the vault.
 *
 * $fields: code, title, description, instruction, puzzleType, solutionCode,
 * completionNote, hints[], requestFeedback. Returns:
 *   ['created' => true,  'code' => …, 'id' => …, 'hints' => n]
 *   ['created' => false, 'code' => …, 'reason' => 'code already exists', 'id' => …]
 *
 * EXISTING CODES ARE NEVER OVERWRITTEN. Both callers rely on that for different
 * reasons: the import so a re-run can't clobber hand-edits in the Puzzles
 * admin, and the Create Puzzle button so a mistyped code that happens to belong
 * to another puzzle fails loudly instead of rewriting it. The row and its hints
 * go in ONE transaction — a puzzle with no hints looks complete in the admin
 * and ships broken.
 *
 * Throws PDOException; the caller decides whether that is a warning (import) or
 * an error the user is waiting on (button).
 */
function seedPuzzle(PDO $vault, array $fields): array
{
    $code  = normalizePuzzleCode($fields['code'] ?? '');
    $title = trim((string) ($fields['title'] ?? ''));

    $existing = findPuzzleByCode($vault, $code);
    if ($existing !== null) {
        return ['created' => false, 'reason' => 'code already exists', 'code' => $code, 'id' => $existing['id']];
    }

    $hintBodies = puzzleHintBodies(is_array($fields['hints'] ?? null) ? $fields['hints'] : []);

    $own = !$vault->inTransaction();
    if ($own) $vault->beginTransaction();

    try {
        // description / puzzle_type are NOT NULL DEFAULT '' over there — send
        // '' rather than null or the insert fails on a puzzle with no blurb.
        $stmt = $vault->prepare(
            'INSERT INTO projects
                (code, title, description, instruction, puzzle_type, completion_code, completion_note, request_feedback)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $code,
            $title,
            puzzleHtml((string) ($fields['description'] ?? ''), 5000),
            puzzleHtml((string) ($fields['instruction'] ?? ''), 2000),
            mb_substr(trim((string) ($fields['puzzleType'] ?? '')), 0, 50),
            mb_substr(normalizePuzzleCode($fields['solutionCode'] ?? ''), 0, 20),
            puzzleHtml((string) ($fields['completionNote'] ?? ''), 5000),
            !empty($fields['requestFeedback']) ? 1 : 0,
        ]);
        $puzzleId = (int) $vault->lastInsertId();

        if ($hintBodies) {
            $note = $vault->prepare('INSERT INTO notes (project_id, body, position) VALUES (?, ?, ?)');
            foreach ($hintBodies as $i => $body) {
                $note->execute([$puzzleId, $body, $i + 1]);
            }
        }

        if ($own) $vault->commit();
    } catch (PDOException $e) {
        if ($own && $vault->inTransaction()) $vault->rollBack();
        throw $e;
    }

    return ['created' => true, 'code' => $code, 'id' => $puzzleId, 'hints' => count($hintBodies)];
}

/**
 * The vault's `puzzle_type` (its admin filing category) for a project: the
 * product type itself for a puzzle type — "Elimination Puzzle", the category
 * the vault's own puzzles are filed under — else the theme, as before.
 */
function puzzleVaultCategory(?string $productType, ?string $theme): string
{
    $type = canonicalProductType(trim((string) $productType));
    // A Combo Puzzle's Vault page is its printable elimination puzzle, and the
    // Vault's puzzle_types() has no 'Combo Puzzle'.
    if (isComboPuzzleType($type)) return 'Elimination Puzzle';
    return isPuzzleType($type) ? $type : trim((string) $theme);
}

/**
 * The Puzzle Vault copy out of a details-shaped array: the four vault* fields
 * the /puzzle skill writes (sql/047). `hints` / `completionNote` are what older
 * bundles called the last two. The description is NEVER the blurb — that is
 * marketing copy, and the vault page is where people come for hints and to
 * check an answer, so it gets its own short backstory summary.
 */
function puzzleVaultCopy(array $d): array
{
    $hints = $d['vaultHints'] ?? $d['hints'] ?? [];
    if (is_string($hints)) $hints = json_decode($hints, true);
    return [
        'description'    => (string) ($d['vaultDescription'] ?? ''),
        'instruction'    => (string) ($d['vaultInstruction'] ?? ''),
        'completionNote' => (string) ($d['vaultCompletionNote'] ?? $d['completionNote'] ?? ''),
        'hints'          => is_array($hints) ? $hints : [],
    ];
}

/**
 * Pull the puzzle fields out of whatever JSON was handed to Create Puzzle.
 *
 * Accepts THREE shapes, because all three are things a person plausibly has
 * open when they press the button:
 *   • a whole Project Data.json         → { projectName, details: { … } }
 *   • that file's details object alone  → { accessCode, hints, … }
 *   • a bundle wrapped in "project"     → { project: { projectName, details } }
 *
 * $fallbackTitle is the tracker project's own name, used when the JSON carries
 * none — the vault requires a title and the project already has the right one.
 *
 * `completionCode` and `solutionCode` are one fact under two names (see
 * docs/import-project.md); the explicit `solutionCode` wins when both appear,
 * matching api/details.php.
 */
function puzzleFieldsFromJson(array $json, string $fallbackTitle = ''): array
{
    if (isset($json['project']) && is_array($json['project'])) {
        $json = $json['project'];
    }
    $details = (isset($json['details']) && is_array($json['details'])) ? $json['details'] : $json;

    $title = trim((string) ($json['projectName'] ?? $details['projectName'] ?? ''));
    if ($title === '') $title = trim($fallbackTitle);

    return puzzleVaultCopy($details) + [
        'code'            => normalizePuzzleCode($details['accessCode'] ?? ''),
        'title'           => $title,
        'puzzleType'      => puzzleVaultCategory($details['productType'] ?? '', $details['theme'] ?? ''),
        'solutionCode'    => normalizePuzzleCode($details['solutionCode'] ?? $details['completionCode'] ?? ''),
        // Elimination puzzles always collect feedback; an explicit false opts out.
        'requestFeedback' => array_key_exists('requestFeedback', $details)
            ? (bool) $details['requestFeedback']
            : true,
        'productType'     => trim((string) ($details['productType'] ?? '')),
    ];
}

// ============================================================================
// THE OTHER HALF OF THE MATCH — the tracker side.
//
// findPuzzleByCode() above answers "does the vault have this code?". These two
// answer "is this code free to claim, and what do we write when it is?" — the
// questions api/puzzle-link.php asks when somebody types a puzzle code into the
// form. They live here for the same reason everything else does: the link path,
// the create path and the import path must write the same row the same way.
// ============================================================================

/**
 * The OTHER project already using this puzzle code, or null.
 *
 * The vault stores no project reference (see config/puzzle-vault.php on why the
 * code is the only identifier), so "is this puzzle already linked to a project?"
 * is a question only this database can answer: a puzzle is claimed when some
 * project's `Details.accessCode` is that code.
 *
 * ONLY PUZZLE-TYPED PROJECTS CLAIM A CODE. `accessCode` is a shared column — on
 * an Online Mystery it is the code for that sequence and never goes near the
 * vault — so a sequence that happens to hold the same string is not a competing
 * claim, and refusing a save over it would be nonsense. Filtered in PHP rather
 * than SQL because productType is free text and isPuzzleType() is
 * case-insensitive (and because Details.productType cannot be compared to
 * another column in SQL at all — see the collation note in CLAUDE.md).
 *
 * $exceptProjectId is the project doing the asking: its own code is not a
 * conflict with itself.
 */
function projectUsingCode(PDO $pdo, ?string $code, int $exceptProjectId = 0): ?array
{
    $code = normalizePuzzleCode($code);
    if ($code === '') return null;

    $stmt = $pdo->prepare(
        'SELECT p.projectID, p.projectName, d.productType
           FROM Details d
           JOIN Projects p ON p.projectID = d.projectID
          WHERE UPPER(TRIM(d.accessCode)) = ? AND d.projectID <> ?
          ORDER BY d.projectID'
    );
    $stmt->execute([$code, $exceptProjectId]);

    foreach ($stmt->fetchAll() as $row) {
        if (!isPuzzleType((string) ($row['productType'] ?? ''))) continue;
        return [
            'projectId'   => (int) $row['projectID'],
            'projectName' => (string) $row['projectName'],
        ];
    }

    // A Combo Puzzle's Desk Code (sql/073) is a Vault code too: the Desk admin
    // makes a Vault row for it, so no other project may claim it either.
    require_once __DIR__ . '/schema.php';
    if (schemaHasColumn($pdo, 'Details', 'deskCode')) {
        $desk = $pdo->prepare(
            'SELECT p.projectID, p.projectName
               FROM Details d JOIN Projects p ON p.projectID = d.projectID
              WHERE UPPER(TRIM(d.deskCode)) = ? AND d.projectID <> ?
              ORDER BY d.projectID LIMIT 1'
        );
        $desk->execute([$code, $exceptProjectId]);
        if ($row = $desk->fetch()) {
            return ['projectId' => (int) $row['projectID'], 'projectName' => (string) $row['projectName'], 'deskCode' => true];
        }
    }
    return null;
}

/**
 * Build seed fields for a puzzle out of the project itself.
 *
 * The counterpart of puzzleFieldsFromJson(): that one is for the Create Puzzle
 * button, where somebody hands over the skill's Project Data JSON and the
 * puzzle arrives complete with hints and a completion note. This one is for a
 * code typed straight into the form, where the only source is the project row.
 * The description, instruction, hints and completion note come from the vault
 * copy the import stored on Details (sql/047, written by the /puzzle skill) —
 * never from the blurb. A project imported before that has none, so its puzzle
 * arrives with NO HINTS; the caller says so out loud.
 *
 * $row is the joined Projects + Details row: projectName, theme, solutionCode,
 * productType and the vault* columns (absent before sql/047 — read as empty).
 */
function puzzleFieldsFromProject(array $row, ?string $code = null): array
{
    return puzzleVaultCopy($row) + [
        'code'            => normalizePuzzleCode($code ?? ($row['accessCode'] ?? '')),
        'title'           => trim((string) ($row['projectName'] ?? '')),
        'puzzleType'      => puzzleVaultCategory($row['productType'] ?? '', $row['theme'] ?? ''),
        'solutionCode'    => normalizePuzzleCode($row['solutionCode'] ?? ''),
        // Elimination puzzles always collect feedback — same default as an
        // import that doesn't say otherwise.
        'requestFeedback' => true,
        'productType'     => trim((string) ($row['productType'] ?? '')),
    ];
}

/**
 * Write the puzzle code (and optionally the answer) onto a project.
 *
 * UPDATE when the Details row is there, INSERT when it isn't — rather than one
 * partial-column upsert. A project CAN have no Details row (api/projects.php
 * treats that as a valid state in its isIncomplete rule), and the Details table
 * predates sql/001 so its original DDL isn't in this repo: whether every column
 * carries a DEFAULT is not something to assume from here. A partial INSERT
 * would then fail on the first NOT NULL column that has none. Naming the
 * columns explicitly is the only version that is safe either way.
 *
 * ONLY THE TWO CODE COLUMNS ARE TOUCHED. This is not a save of the form, and
 * the form it was pressed on may hold unsaved edits in every other field.
 *
 * $solutionCode === null means "leave the answer alone" — never "blank it".
 * Nothing that calls this has the authority to clear a value somebody typed:
 * the link path only ever ADOPTS the vault's answer into an empty column, and
 * the create path sends the answer it just seeded the puzzle with.
 *
 * $productTypeForNewRow only applies to a freshly inserted row, where the
 * column would otherwise take api/details.php's DEFAULT_PRODUCT_TYPE and
 * hide the very panel that is about to appear.
 */
function savePuzzleCodesToProject(
    PDO $pdo,
    int $projectId,
    string $code,
    ?string $solutionCode = null,
    string $productTypeForNewRow = 'Elimination Puzzle'
): void {
    $code     = normalizePuzzleCode($code);
    $solution = $solutionCode === null ? null : mb_substr(normalizePuzzleCode($solutionCode), 0, 20);

    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();

    try {
        $exists = $pdo->prepare('SELECT 1 FROM Details WHERE projectID = ?');
        $exists->execute([$projectId]);

        if ($exists->fetchColumn()) {
            if ($solution === null) {
                $pdo->prepare('UPDATE Details SET accessCode = ? WHERE projectID = ?')
                    ->execute([$code, $projectId]);
            } else {
                $pdo->prepare('UPDATE Details SET accessCode = ?, solutionCode = ? WHERE projectID = ?')
                    ->execute([$code, $solution, $projectId]);
            }
        } else {
            // A brand-new blank row, same defaults api/details.php writes for
            // one: nulls for the text fields, 0 for the flags.
            $pdo->prepare(
                'INSERT INTO Details
                    (projectID, canva, dropbox, mockUps, pinterest, listing, patreonListing, sequenceLink,
                     tagline, blurb, accessCode, solutionCode, expansion, blog, email, socialMedia, `theme`, productType)
                 VALUES (?, NULL, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, ?, ?, 0, 0, 0, 0, NULL, ?)'
            )->execute([
                $projectId,
                $code,
                $solution,
                isPuzzleType($productTypeForNewRow) ? $productTypeForNewRow : 'Elimination Puzzle',
            ]);
        }

        $pdo->prepare('UPDATE Projects SET lastUpdated = ? WHERE projectID = ?')
            ->execute([date('Y-m-d H:i:s'), $projectId]);

        if ($own) $pdo->commit();
    } catch (PDOException $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * What is still missing before a matched vault puzzle is FULLY seeded.
 *
 * $puzzle is a findPuzzleByCode() row, or null when nothing matched. Returns a
 * list of human-readable gaps; an empty list means the puzzle is complete.
 *
 * "Complete" is three things, and each is a way a solver gets stuck:
 *   - the puzzle EXISTS in the vault at all (no row = the code opens nothing);
 *   - it has a completion code, or the Verify page can never reveal anything;
 *   - it has at least one hint, which is the gap the Create-in-Vault button
 *     leaves behind by design (hints live only in the skill's Project Data.json,
 *     so a puzzle seeded from a typed code arrives without them).
 */
function puzzleVaultGaps(?array $puzzle): array
{
    if ($puzzle === null) return ['no puzzle in the vault for this code'];

    $gaps = [];
    if (trim((string) ($puzzle['solutionCode'] ?? '')) === '') $gaps[] = 'no completion code';
    if ((int) ($puzzle['hints'] ?? 0) === 0)                   $gaps[] = 'no hints';
    return $gaps;
}

/**
 * Is this project's puzzle fully in the vault?
 *
 * true / false / NULL, where null means "could not ask" — the project has no
 * code, or the Puzzles DB is unreachable. Null is what the Definition of Done
 * treats as not-asked, and so never blocks a move: every other read of that
 * vault is best-effort, and an outage over there must not freeze this board.
 *
 * Lives here rather than in config/dod.php because it needs a second database;
 * the gate itself stays a pure function over the two row arrays plus a context
 * flag, which is what lets js/dod.js mirror it at all.
 */
function puzzleVaultComplete(PDO $pdo, int $projectId): ?bool
{
    try {
        $stmt = $pdo->prepare('SELECT accessCode FROM Details WHERE projectID = ?');
        $stmt->execute([$projectId]);
        $code = normalizePuzzleCode($stmt->fetchColumn() ?: null);
        if ($code === '') return null;

        return puzzleVaultGaps(findPuzzleByCode(linkedDb('puzzle'), $code)) === [];
    } catch (Throwable $e) {
        // Unreachable vault, missing credentials, a schema change over there:
        // all of it means "unknown", never "incomplete".
        return null;
    }
}

// ============================================================================
// WHAT A PROJECT HANDS THE VAULT WHEN THEY ARE JOINED (create or link).
//
// Two things, both best-effort — the create/link itself has already succeeded
// by the time they run, and failing it over decoration would have somebody
// press the button again into a 409. Each returns warnings for the response.
// ============================================================================

/** The vault's 'puzzle' / 'mystery' call-to-action for a product type, or ''. */
function puzzleCtaKind(?string $type): string {
    if (isPuzzleType($type))  return 'puzzle';
    if (isMysteryType($type)) return 'mystery';
    return '';
}

/** The vault's `projects` columns (lowercased keys). Its later columns were added by hand-run migrations. */
function puzzleVaultColumns(PDO $vault): array {
    static $cols = null;
    if ($cols === null) {
        $rows = $vault->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projects'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $cols = array_flip(array_map('strtolower', $rows));
    }
    return $cols;
}

/**
 * Switch on the vault puzzle's feedback form and "next drop" CTA, point its
 * "Tell the crew" button at the project's Patreon post, and set the CTA's kind
 * from the project's type.
 *
 * The Patreon post comes from Details.patreonListing, and only when that holds
 * an http(s) URL (it is free text) — an empty listing leaves whatever the vault
 * already has rather than blanking it. The CTA kind is left alone for a type
 * that is neither a puzzle nor a mystery. A column the vault's database has not
 * been migrated to yet is skipped and named in the warnings.
 *
 * $project needs productType and patreonListing.
 */
function applyPuzzleLinkSettings(PDO $vault, string $code, array $project): array {
    $warnings = [];
    try {
        $cols = puzzleVaultColumns($vault);
        $set  = ['request_feedback = 1'];
        $args = [];

        if (isset($cols['cta_enabled'])) {
            $set[] = 'cta_enabled = 1';
            $kind  = puzzleCtaKind($project['productType'] ?? '');
            if ($kind !== '') { $set[] = 'cta_kind = ?'; $args[] = $kind; }
        } else {
            $warnings[] = 'The vault has no CTA columns yet (run sql/migrate_2026_08_portal_features.sql there), so its CTA was not switched on.';
        }

        $post = trim((string) ($project['patreonListing'] ?? ''));
        if (preg_match('~^https?://~i', $post)) {
            if (isset($cols['patreon_post_url'])) {
                $set[] = 'patreon_post_url = ?'; $args[] = mb_substr($post, 0, 500);
            } else {
                $warnings[] = 'The vault has no Patreon post column yet (run sql/migrate_2026_09_patreon_post.sql there), so the Patreon listing was not copied.';
            }
        }

        $args[] = normalizePuzzleCode($code);
        $vault->prepare('UPDATE projects SET ' . implode(', ', $set) . ' WHERE code = ?')->execute($args);
    } catch (PDOException $e) {
        $warnings[] = 'The puzzle is linked, but its feedback / CTA / Patreon post could not be set in the vault: '
                    . (function_exists('errorDetail') ? errorDetail($e) : 'database error');
    }
    return $warnings;
}

/**
 * Copy an edited Patreon listing to the vault puzzle holding $code, as its
 * `patreon_post_url`. Called by api/details.php when a save changes the
 * listing. Best-effort, and never blanks the vault's value.
 *
 * Returns ['status' => 'updated' | 'skipped' | 'failed', 'message' => string]:
 * 'skipped' covers a listing that is not an http(s) URL, a code the vault does
 * not have, and a vault already holding this URL — none worth a toast.
 */
function syncPuzzlePatreonPost(string $code, string $url): array {
    if (!preg_match('~^https?://~i', $url)) return ['status' => 'skipped', 'message' => ''];
    try {
        $vault = linkedDb('puzzle');
        if (!isset(puzzleVaultColumns($vault)['patreon_post_url'])) {
            return ['status' => 'failed', 'message' => 'The Patreon listing was saved, but the Puzzle Vault has no Patreon post column yet (run sql/migrate_2026_09_patreon_post.sql there).'];
        }
        $stmt = $vault->prepare('UPDATE projects SET patreon_post_url = ? WHERE code = ?');
        $stmt->execute([mb_substr($url, 0, 500), normalizePuzzleCode($code)]);
        return $stmt->rowCount() > 0
            ? ['status' => 'updated', 'message' => 'Patreon post updated in the Puzzle Vault.']
            : ['status' => 'skipped', 'message' => ''];
    } catch (PDOException $e) {
        return ['status' => 'failed', 'message' => 'The Patreon listing was saved, but the Puzzle Vault could not be updated: '
            . (function_exists('errorDetail') ? errorDetail($e) : 'database error') . ' Update it in the Puzzles admin.'];
    }
}

/**
 * Send the project's `vault` image cut to the puzzle as its header banner, via
 * the Puzzles app's api.php?action=SetBanner (the files live on that app's
 * disk, so there is no way to write them from here). Replaces any banner the
 * puzzle already has. Needs PUZZLES_API_TOKEN in config/integrations.php, equal
 * to `api_token` in the Puzzles app's config/config.php.
 *
 * Returns ['sent' => bool, 'warning' => string]. No image is not a warning.
 */
function pushPuzzleBanner(int $projectId, string $code): array {
    require_once __DIR__ . '/project-images.php';
    $path = projectImageEnsureVariant($projectId, 'vault');
    if ($path === null) return ['sent' => false, 'warning' => ''];

    $integrations = __DIR__ . '/../config/integrations.php';
    if (is_file($integrations)) require_once $integrations;
    if (!defined('PUZZLES_API_TOKEN') || PUZZLES_API_TOKEN === '' || PUZZLES_API_TOKEN === 'CHANGE_ME') {
        return ['sent' => false, 'warning' => 'The product image was not sent to the vault: PUZZLES_API_TOKEN is not set in config/integrations.php.'];
    }
    if (!function_exists('curl_init')) {
        return ['sent' => false, 'warning' => 'The product image was not sent to the vault: PHP cURL is not available on this server.'];
    }

    $bannerUrl = rtrim(PUZZLE_VAULT_BASE, '/') . '/api.php?action=SetBanner';
    $ch = curl_init($bannerUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            'code'         => normalizePuzzleCode($code),
            'banner_image' => new CURLFile($path, 'image/jpeg', 'banner.jpg'),
        ],
        CURLOPT_HTTPHEADER     => ['X-Api-Token: ' . PUZZLES_API_TOKEN],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 30,
    ]);
    [$body, $error, $status] = outboundExec($ch, $bannerUrl, OUTBOUND_BACKGROUND);   // best-effort
    curl_close($ch);

    $data = is_string($body) ? json_decode($body, true) : null;
    if ($status === 200 && !empty($data['ok'])) return ['sent' => true, 'warning' => ''];

    $why = $data['error'] ?? ($error !== '' ? $error : 'HTTP ' . $status);
    return ['sent' => false, 'warning' => 'The product image was not sent to the vault: ' . $why];
}

/**
 * Both of the above, for the create and link endpoints. Returns [imageSent, warnings].
 *
 * Once the banner is in, the puzzle page's text title is switched off
 * (`show_title = 0`): the header image already carries the title, and showing
 * both prints it twice.
 */
function handProjectToVault(PDO $vault, int $projectId, string $code, array $project): array {
    $warnings = applyPuzzleLinkSettings($vault, $code, $project);
    $banner   = pushPuzzleBanner($projectId, $code);
    if ($banner['warning'] !== '') $warnings[] = $banner['warning'];
    if ($banner['sent']) {
        try {
            if (isset(puzzleVaultColumns($vault)['show_title'])) {
                $vault->prepare('UPDATE projects SET show_title = 0 WHERE code = ?')
                      ->execute([normalizePuzzleCode($code)]);
            }
        } catch (PDOException $e) {
            $warnings[] = 'The header image was sent, but the puzzle title could not be hidden: '
                        . (function_exists('errorDetail') ? errorDetail($e) : 'database error')
                        . ' Untick "Show title" in the Puzzles admin.';
        }
    }
    return [$banner['sent'], $warnings];
}

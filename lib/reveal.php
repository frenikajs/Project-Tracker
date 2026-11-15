<?php
/**
 * Every read and write the tracker makes against REVEAL's database
 * (reveal.frenikadevon.com), shared by api/reveal.php, the Definition-of-Done
 * gate (lib/project-write.php) and the Access Code check in api/details.php.
 *
 * THE LINK IS THE SLUG. A Printable Mystery project is the Reveal mystery whose
 * `mysteries.slug` equals `Projects.slug`; neither side stores the other's id.
 * The project's Access Code is that mystery's host code (`mysteries.code`, kept
 * normalised: capitals and digits only), so the host has one code, not two.
 *
 * THE TRACKER WRITES THREE THINGS THERE, and only from a button or a confirmed
 * save: a DRAFT STUB (title, slug, code, empty script) that Reveal's own Import
 * JSON later fills with "Update existing", the CODE, and the SLUG. It never
 * writes content, puzzles or status. Reveal's admin is still where a mystery is
 * written and put live.
 *
 * Reached through linkedDb('reveal') (the $reveal_db_* settings in the live
 * config/db.php), so it gets the 3-second connect limit and the circuit
 * breaker like the Puzzle Vault. Reading is best-effort everywhere it decorates
 * the form; writing is not (api/reveal.php reports a failure in full).
 */

require_once __DIR__ . '/../config/reveal.php';
require_once __DIR__ . '/linked-db.php';

/** The Reveal mystery with this slug, or null. */
function revealFindBySlug(PDO $reveal, string $slug): ?array {
    if ($slug === '') return null;
    $st = $reveal->prepare('SELECT id, slug, title, code, status, product_type FROM mysteries WHERE slug = ?');
    $st->execute([$slug]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return null;
    return [
        'id'          => (int) $m['id'],
        'slug'        => (string) $m['slug'],
        'title'       => (string) $m['title'],
        'code'        => (string) $m['code'],
        'prettyCode'  => revealPrettyCode((string) $m['code']),
        'status'      => (string) $m['status'],
        'productType' => (string) $m['product_type'],
        'adminUrl'    => revealAdminUrl((int) $m['id']),
        'hostUrl'     => revealHostUrl((string) $m['code']),
    ];
}

/**
 * A mystery's player puzzles, in the host's order: title and code only. The
 * answers are deliberately not read (the owner chose not to show them here).
 * A Reveal install that predates puzzles has no table, which is "no puzzles".
 */
function revealPuzzles(PDO $reveal, int $mysteryId): array {
    try {
        $st = $reveal->prepare('SELECT title, code FROM puzzles WHERE mystery_id = ? ORDER BY sort, id');
        $st->execute([$mysteryId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') return [];   // table does not exist
        throw $e;
    }
    return array_map(fn($p) => [
        'title'      => (string) $p['title'],
        'code'       => (string) $p['code'],
        'prettyCode' => revealPrettyCode((string) $p['code']),
    ], $rows);
}

/**
 * Who in Reveal already holds this code, or null when it is free. Codes are
 * unique across mysteries AND puzzles there, because one box takes either kind
 * (code_taken() in Reveal's lib/mystery.php asks the same question).
 */
function revealCodeHolder(PDO $reveal, string $code, int $exceptMysteryId = 0): ?string {
    $st = $reveal->prepare('SELECT title FROM mysteries WHERE code = ? AND id <> ? LIMIT 1');
    $st->execute([$code, $exceptMysteryId]);
    $title = $st->fetchColumn();
    if ($title !== false) return 'the Reveal mystery "' . $title . '"';
    try {
        $st = $reveal->prepare('SELECT p.title, m.title AS mystery FROM puzzles p
                                  LEFT JOIN mysteries m ON m.id = p.mystery_id
                                 WHERE p.code = ? LIMIT 1');
        $st->execute([$code]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            return 'the puzzle "' . $row['title'] . '" in "' . ($row['mystery'] ?? '?') . '"';
        }
    } catch (PDOException $e) {
        // No puzzles table yet: nothing can hold it there.
    }
    return null;
}

/**
 * Another Printable Mystery project here whose Access Code is this code, or
 * null. Two projects with one code would both push it into Reveal and the
 * second would be refused there, so the save is refused here first. Compared
 * normalised in PHP (K7QMHP-4KX = K7QMHP4KX) over the few rows that have a code.
 */
function trackerRevealCodeHolder(PDO $pdo, string $code, int $exceptProjectId): ?array {
    if ($code === '') return null;
    $st = $pdo->prepare("SELECT p.projectID, p.projectName, d.accessCode, d.productType
                           FROM Details d JOIN Projects p ON p.projectID = d.projectID
                          WHERE d.accessCode IS NOT NULL AND d.accessCode <> '' AND d.projectID <> ?");
    $st->execute([$exceptProjectId]);
    foreach ($st->fetchAll() as $row) {
        if (isRevealType($row['productType'] ?? null) && revealNormalizeCode($row['accessCode']) === $code) {
            return ['projectID' => (int) $row['projectID'], 'projectName' => (string) $row['projectName']];
        }
    }
    return null;
}

/** A fresh 6-character code that neither Reveal nor another Printable Mystery here uses. */
function revealUniqueCode(PDO $reveal, PDO $pdo): string {
    for ($i = 0; $i < 50; $i++) {
        $code = revealGenerateCode();
        if (revealCodeHolder($reveal, $code) === null && trackerRevealCodeHolder($pdo, $code, 0) === null) return $code;
    }
    throw new RuntimeException('Could not find an unused code after 50 tries.');
}

/**
 * The empty content a stub carries: the shape validate_mystery() produces in
 * Reveal, with no script parts. Reveal's pages render it as an empty script,
 * and its Import JSON (Update existing) replaces all of it.
 */
function revealStubContent(): array {
    return [
        'subtitle'     => '',
        'suspects'     => [],
        'beforeReveal' => ['message' => '', 'checklist' => []],
        'script'       => ['intro' => '', 'sections' => [], 'guessedRight' => '', 'guessedWrong' => '', 'closing' => ''],
        'clues'        => ['intro' => '', 'steps' => [], 'timeline' => [], 'redHerrings' => [], 'summary' => ''],
    ];
}

/** Create the draft stub. Returns the new mystery's id. The caller has checked slug and code. */
function revealCreateStub(PDO $reveal, string $title, string $slug, string $code, int $projectId): int {
    $now = date('Y-m-d H:i:s');
    $notes = 'Created from Project Tracker (project #' . $projectId . ') on ' . date('Y-m-d') . '. '
           . 'Import the script and clues with Import JSON > Update existing, and leave "code" out of the file '
           . 'so the code stays the project\'s Access Code.';
    $reveal->prepare('INSERT INTO mysteries (slug, title, code, status, product_type, content, notes, created_at, updated_at)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$slug, mb_substr($title, 0, 200), $code, 'draft', 'printable',
                   json_encode(revealStubContent(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $notes, $now, $now]);
    return (int) $reveal->lastInsertId();
}

/**
 * Change a Reveal mystery's code and/or slug (null = leave it). Changing the
 * code locks out every host who unlocked with the old one (Reveal signs its
 * device pass with the code), which is why api/reveal.php only does it after
 * a confirm. Issuing a new code leaves the puzzles' codes alone, as in Reveal.
 */
function revealUpdateMystery(PDO $reveal, int $id, ?string $code, ?string $slug): void {
    $sets = [];
    $vals = [];
    if ($code !== null) { $sets[] = 'code = ?'; $vals[] = $code; }
    if ($slug !== null) { $sets[] = 'slug = ?'; $vals[] = $slug; }
    if (!$sets) return;
    $sets[] = 'updated_at = ?';
    $vals[] = date('Y-m-d H:i:s');
    $vals[] = $id;
    $reveal->prepare('UPDATE mysteries SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
}

/**
 * The Definition-of-Done fact for a Reveal-type project: the Reveal mystery's
 * status ('draft' / 'live' / 'retired'), 'missing' when there is none with this
 * slug, or null for "not asked" — not a Reveal type, no slug, or Reveal could
 * not be reached. Null never blocks a move, like the Puzzle Vault's answer: an
 * outage over there must not freeze this board.
 */
function revealDodState(PDO $pdo, int $projectId): ?string {
    try {
        $st = $pdo->prepare('SELECT p.slug, d.productType FROM Projects p
                               LEFT JOIN Details d ON d.projectID = p.projectID WHERE p.projectID = ?');
        $st->execute([$projectId]);
        $row = $st->fetch();
        if (!$row || !isRevealType($row['productType'] ?? null)) return null;
        $slug = trim((string) ($row['slug'] ?? ''));
        if ($slug === '') return 'missing';
        $m = revealFindBySlug(linkedDb('reveal'), $slug);
        return $m === null ? 'missing' : $m['status'];
    } catch (Throwable $e) {
        return null;
    }
}

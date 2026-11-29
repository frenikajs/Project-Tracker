<?php
/**
 * Schema status + migration runner for Diagnostics > Database.
 *
 * Deploys here are manual uploads plus hand-run SQL, and the hand-run half is
 * the one that gets forgotten. This reads the sql/NNN_*.sql files themselves,
 * works out which tables and columns each one CREATEs or ADDs, and compares
 * that against the live schema. A file is PENDING when anything it adds is
 * missing, and "Update Database" runs exactly those files, in order.
 *
 * WHY DERIVED FROM THE FILES rather than a hand-kept list: adding a column is
 * then just "write the migration and upload it" — nothing else to remember.
 * The one requirement on a new migration is that it says what it adds in the
 * ordinary way: `CREATE TABLE [IF NOT EXISTS] X (...)` or
 * `ALTER TABLE X ADD [COLUMN] y ...`.
 *
 * WHY NOT A "migrations applied" TABLE: every database already in use ran its
 * migrations by hand, so such a table would start out empty and wrong. Asking
 * the schema is the one answer that is true for a database of any history.
 *
 * WHAT IS NEVER RUN: a file that creates and adds nothing (001's one-time fix,
 * 008's status rename, 017's optional collation tidy-up, 024's backfill) has
 * nothing to detect, so it is never pending and never executed. That is the
 * safe direction — 001 in particular is destructive and must never re-run.
 *
 * RE-RUN SAFETY: MySQL (before 8.0.29) has no ADD COLUMN IF NOT EXISTS, and a
 * half-applied file is the common case (someone ran the ALTER but not the
 * UPDATE). So each statement is trimmed before it runs: an ALTER loses the
 * clauses that already took effect, a CREATE TABLE / CREATE INDEX for something
 * that exists is skipped, and SELECT / SHOW "verify" lines are skipped. DDL in
 * MySQL commits implicitly, so there is no transaction to roll back — a failure
 * stops the run and names the file and statement, and the next click picks up
 * where it stopped.
 */

const MIGRATIONS_DIR = __DIR__ . '/../sql';

// Words that can follow ADD / DROP in an ALTER and are NOT a column name.
const MIGRATION_NON_COLUMN_WORDS = [
    'PRIMARY', 'UNIQUE', 'KEY', 'INDEX', 'CONSTRAINT', 'FOREIGN',
    'FULLTEXT', 'SPATIAL', 'CHECK', 'PARTITION',
];

// MySQL errors that mean "this part is already applied", so the statement can
// be treated as done: table exists, duplicate column, duplicate key name,
// duplicate FK name, can't DROP (it's already gone).
const MIGRATION_ALREADY_APPLIED_ERRORS = [1050, 1060, 1061, 1826, 1091];

// ── Parsing ──────────────────────────────────────────────────────────────────

// The sql/NNN_*.sql files, in the order they must run.
function migrationFiles(): array {
    $files = glob(MIGRATIONS_DIR . '/[0-9][0-9][0-9]_*.sql') ?: [];
    sort($files, SORT_STRING);
    return $files;
}

// Split SQL text into statements, dropping comments. Quote-aware, so a `;` or
// `--` inside a string literal is left alone.
function splitSqlStatements(string $sql): array {
    $statements = [];
    $buf = '';
    $len = strlen($sql);
    $quote = null;

    for ($i = 0; $i < $len; $i++) {
        $ch   = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\' && $quote !== '`') { $buf .= $next; $i++; continue; }
            if ($ch === $quote) $quote = null;
            continue;
        }

        if ($ch === "'" || $ch === '"' || $ch === '`') { $quote = $ch; $buf .= $ch; continue; }

        // -- comment (MySQL wants whitespace after the dashes) or # comment
        if (($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) || $ch === '#') {
            $nl = strpos($sql, "\n", $i);
            $i = $nl === false ? $len : $nl;
            $buf .= "\n";
            continue;
        }
        if ($ch === '/' && $next === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = $end === false ? $len : $end + 1;
            $buf .= ' ';
            continue;
        }

        if ($ch === ';') {
            if (trim($buf) !== '') $statements[] = trim($buf);
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    if (trim($buf) !== '') $statements[] = trim($buf);
    return $statements;
}

// Split the body of an ALTER TABLE into its comma-separated clauses, ignoring
// commas inside parentheses (DECIMAL(10,2), key column lists) and quotes.
function splitAlterClauses(string $body): array {
    $clauses = [];
    $buf = '';
    $depth = 0;
    $quote = null;
    $len = strlen($body);

    for ($i = 0; $i < $len; $i++) {
        $ch = $body[$i];
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === $quote) $quote = null;
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') { $quote = $ch; $buf .= $ch; continue; }
        if ($ch === '(') $depth++;
        if ($ch === ')') $depth--;
        if ($ch === ',' && $depth === 0) {
            $clauses[] = trim($buf);
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    if (trim($buf) !== '') $clauses[] = trim($buf);
    return $clauses;
}

// ['table' => ..., 'clauses' => [...]] for an ALTER TABLE, or null.
function parseAlterTable(string $stmt): ?array {
    if (!preg_match('/^ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+(.*)$/is', $stmt, $m)) return null;
    return ['table' => $m[1], 'clauses' => splitAlterClauses($m[2])];
}

// Classify one ALTER clause. Returns [kind, name] where kind is one of
// add_column, drop_column, add_index, add_constraint, drop_fk, other.
function classifyAlterClause(string $clause): array {
    $id = '`?([A-Za-z0-9_]+)`?';

    if (preg_match("/^ADD\\s+CONSTRAINT\\s+$id/i", $clause, $m))                 return ['add_constraint', $m[1]];
    if (preg_match("/^ADD\\s+(?:UNIQUE\\s+)?(?:KEY|INDEX)\\s+$id/i", $clause, $m)) return ['add_index', $m[1]];
    if (preg_match("/^ADD\\s+UNIQUE\\s+$id/i", $clause, $m)
        && !in_array(strtoupper($m[1]), MIGRATION_NON_COLUMN_WORDS, true))         return ['add_index', $m[1]];
    if (preg_match("/^DROP\\s+FOREIGN\\s+KEY\\s+$id/i", $clause, $m))              return ['drop_fk', $m[1]];
    if (preg_match("/^ADD\\s+(?:COLUMN\\s+)?$id/i", $clause, $m)
        && !in_array(strtoupper($m[1]), MIGRATION_NON_COLUMN_WORDS, true))         return ['add_column', $m[1]];
    if (preg_match("/^DROP\\s+(?:COLUMN\\s+)?$id/i", $clause, $m)
        && !in_array(strtoupper($m[1]), MIGRATION_NON_COLUMN_WORDS, true))         return ['drop_column', $m[1]];
    return ['other', null];
}

// What one migration file adds and drops, as
// ['tables' => [T, ...], 'columns' => [[T, c], ...], 'drops' => [[T, c], ...]].
function migrationExpectations(array $statements): array {
    $out = ['tables' => [], 'columns' => [], 'drops' => []];
    foreach ($statements as $stmt) {
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $stmt, $m)) {
            $out['tables'][] = $m[1];
            continue;
        }
        $alter = parseAlterTable($stmt);
        if (!$alter) continue;
        foreach ($alter['clauses'] as $clause) {
            [$kind, $name] = classifyAlterClause($clause);
            if ($kind === 'add_column')  $out['columns'][] = [$alter['table'], $name];
            if ($kind === 'drop_column') $out['drops'][]   = [$alter['table'], $name];
        }
    }
    return $out;
}

// ── Live schema ──────────────────────────────────────────────────────────────

// lowercase table => [lowercase column => true] for the current database.
function liveSchema(PDO $pdo): array {
    $schema = [];
    foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $r) {
        $schema[strtolower($r['TABLE_NAME'])] = [];
    }
    foreach ($pdo->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $r) {
        $schema[strtolower($r['TABLE_NAME'])][strtolower($r['COLUMN_NAME'])] = true;
    }
    return $schema;
}

function migrationIndexExists(PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1');
    $stmt->execute([$table, $index]);
    return (bool)$stmt->fetchColumn();
}

function migrationConstraintExists(PDO $pdo, string $table, string $name): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1');
    $stmt->execute([$table, $name]);
    return (bool)$stmt->fetchColumn();
}

// ── Status ───────────────────────────────────────────────────────────────────

// Every migration file with something missing, oldest first:
// [['file' => 'sql/035_x.sql', 'tables' => [...], 'columns' => [['table','column'], ...]], ...]
function pendingMigrations(PDO $pdo): array {
    $files = migrationFiles();

    $parsed = [];
    foreach ($files as $path) {
        $parsed[$path] = migrationExpectations(splitSqlStatements((string)file_get_contents($path)));
    }

    // A column a LATER file drops (sql/016 adds Todos.typeID, sql/018 drops it)
    // is expected to be absent, so it must not keep the earlier file pending.
    $droppedLater = [];
    $seen = [];
    foreach (array_reverse($files) as $path) {
        $droppedLater[$path] = $seen;
        foreach ($parsed[$path]['drops'] as [$t, $c]) {
            $seen[strtolower("$t.$c")] = true;
        }
    }

    $schema  = liveSchema($pdo);
    $pending = [];
    foreach ($files as $path) {
        $missingTables  = [];
        $missingColumns = [];

        foreach ($parsed[$path]['tables'] as $t) {
            if (!isset($schema[strtolower($t)])) $missingTables[] = $t;
        }
        foreach ($parsed[$path]['columns'] as [$t, $c]) {
            if (isset($droppedLater[$path][strtolower("$t.$c")])) continue;
            if (!isset($schema[strtolower($t)][strtolower($c)])) {
                $missingColumns[] = ['table' => $t, 'column' => $c];
            }
        }

        if ($missingTables || $missingColumns) {
            $pending[] = [
                'file'    => 'sql/' . basename($path),
                'tables'  => array_values(array_unique($missingTables)),
                'columns' => $missingColumns,
            ];
        }
    }
    return $pending;
}

// ── Running ──────────────────────────────────────────────────────────────────

// The statement to actually execute, with the parts that already took effect
// removed — or null when there is nothing left to do.
function migrationStatementToRun(PDO $pdo, string $stmt): ?string {
    if (preg_match('/^(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $stmt)) return null;

    if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $stmt, $m)) {
        return schemaHasTable($pdo, $m[1]) ? null : $stmt;
    }

    if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?([A-Za-z0-9_]+)`?\s+ON\s+`?([A-Za-z0-9_]+)`?/i', $stmt, $m)) {
        return migrationIndexExists($pdo, $m[2], $m[1]) ? null : $stmt;
    }

    $alter = parseAlterTable($stmt);
    if (!$alter) return $stmt;

    $table = $alter['table'];
    $keep  = [];
    foreach ($alter['clauses'] as $clause) {
        [$kind, $name] = classifyAlterClause($clause);
        $done = false;
        if ($kind === 'add_column')     $done = schemaHasColumn($pdo, $table, $name, true);
        if ($kind === 'drop_column')    $done = !schemaHasColumn($pdo, $table, $name, true);
        if ($kind === 'add_index')      $done = migrationIndexExists($pdo, $table, $name);
        if ($kind === 'add_constraint') $done = migrationConstraintExists($pdo, $table, $name);
        if ($kind === 'drop_fk')        $done = !migrationConstraintExists($pdo, $table, $name);
        if (!$done) $keep[] = $clause;
    }
    if (!$keep) return null;
    return "ALTER TABLE `$table` " . implode(",\n  ", $keep);
}

// Run every pending migration file, oldest first. Stops at the first real
// failure. Returns ['ran' => [files], 'error' => null | [file, statement, message]].
function runPendingMigrations(PDO $pdo): array {
    @set_time_limit(300);

    $ran = [];
    foreach (pendingMigrations($pdo) as $migration) {
        $file = $migration['file'];
        $path = MIGRATIONS_DIR . '/' . basename($file);

        foreach (splitSqlStatements((string)file_get_contents($path)) as $stmt) {
            try {
                $sql = migrationStatementToRun($pdo, $stmt);
                if ($sql === null) continue;
                $pdo->exec($sql);
            } catch (PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);
                if (in_array($code, MIGRATION_ALREADY_APPLIED_ERRORS, true)) continue;
                // The real MySQL message, not errorDetail()'s "see the log":
                // this runs only our own sql/ files, behind the login, and the
                // message ("Unknown column 'x' in 'Details'") is the one thing
                // that says what to fix. Still logged as usual.
                error_log("Project Tracker migration $file: " . $e->getMessage());
                $message = $code
                    ? "MySQL error $code: " . ($e->errorInfo[2] ?? $e->getMessage())
                    : $e->getMessage();
                return [
                    'ran'   => $ran,
                    'error' => [
                        'file'      => $file,
                        'statement' => mb_strimwidth(preg_replace('/\s+/', ' ', $stmt), 0, 200, '…'),
                        'message'   => $message,
                    ],
                ];
            }
        }
        $ran[] = $file;
    }
    return ['ran' => $ran, 'error' => null];
}

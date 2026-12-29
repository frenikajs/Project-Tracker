<?php
/**
 * The Idea Board (sql/075): the ONE writer and reader of the Ideas table, used
 * by the page (ideas.php -> api/ideas.php) and by the MCP tools get_ideas /
 * add_ideas / update_idea (mcp.php), so both follow the same rules.
 *
 * An idea sits in a stage (a column on the board). 'used' is not a column: the
 * idea became a project, or was done without one. Only the page moves an idea
 * in or out of 'used', creates the project, or deletes an idea; MCP reads, adds
 * and edits.
 *
 * Writers return ['ok' => bool, ...]; a refusal carries 'error' and writes
 * nothing. Product type, product line and season are checked against the
 * registry, so an idea never stores a name the project form would not accept.
 */

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/seasons.php';

const IDEA_CATEGORIES = [
    'product'   => 'Product',
    'marketing' => 'Marketing & Content',
    'business'  => 'Business',
    'app'       => 'App & Tool',
    'other'     => 'Other',
];

// The board's columns, in order.
const IDEA_STAGES = [
    'new'       => 'New',
    'exploring' => 'Exploring',
    'ready'     => 'Ready',
    'parked'    => 'Parked',
];
const IDEA_USED = 'used';

const IDEA_TITLE_MAX = 150;
const IDEA_NOTES_MAX = 20000;   // Details.notes takes the same, so a project gets all of it
const IDEA_BATCH_MAX = 25;

function ideasReady(PDO $pdo): bool {
    return schemaHasTable($pdo, 'Ideas');
}

function ideasSchemaHint(): string {
    return 'The Idea Board is not set up yet: run sql/075_ideas.sql (Diagnostics > Database).';
}

// Two titles are the same idea when only case, spacing or punctuation differ.
function ideaTitleKey(string $title): string {
    return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($title)));
}

// One row as both surfaces return it.
function ideaShape(array $r, array $seasonLabels): array {
    return [
        'ideaID'        => (int)$r['ideaID'],
        'title'         => $r['title'],
        'notes'         => $r['notes'],
        'category'      => $r['category'],
        'categoryLabel' => IDEA_CATEGORIES[$r['category']] ?? $r['category'],
        'stage'         => $r['stage'],
        'stageLabel'    => IDEA_STAGES[$r['stage']] ?? 'Used',
        'productType'   => $r['productType'],
        'channelID'     => $r['channelID'] === null ? null : (int)$r['channelID'],
        'productLine'   => $r['channelName'],
        'season'        => $r['seasonKey'],
        'seasonLabel'   => $r['seasonKey'] === null ? null : ($seasonLabels[$r['seasonKey']] ?? $r['seasonKey']),
        'projectID'     => $r['projectID'] === null ? null : (int)$r['projectID'],
        'projectName'   => $r['projectName'],
        'projectStatus' => $r['projectStatus'],
        'addedBy'       => $r['addedBy'],
        'createdAt'     => $r['createdAt'],
        'updatedAt'     => $r['updatedAt'],
        'usedAt'        => $r['usedAt'],
    ];
}

// Every idea, newest first. Filtering is done by the callers: this is a short
// list, and titles are compared in PHP anyway.
function ideasAll(PDO $pdo): array {
    $rows = $pdo->query('SELECT i.*, c.name AS channelName, p.projectName, p.status AS projectStatus
                           FROM Ideas i
                           LEFT JOIN Channels c ON c.channelID = i.channelID
                           LEFT JOIN Projects p ON p.projectID = i.projectID
                          ORDER BY i.createdAt DESC, i.ideaID DESC')->fetchAll();
    $labels = array_column(seasonsAll($pdo, false), 'label', 'seasonKey');
    return array_map(fn($r) => ideaShape($r, $labels), $rows);
}

function ideaById(PDO $pdo, int $id): ?array {
    foreach (ideasAll($pdo) as $i) if ($i['ideaID'] === $id) return $i;
    return null;
}

// Look an idea up by id, exact title or part of its title. A partial match on
// several is refused with the candidates, never guessed (findProjectForWrite()).
function ideaFind(PDO $pdo, string $query): array {
    $needle = trim($query);
    if ($needle === '') return ['ok' => false, 'error' => 'An idea id or title is required.'];
    $all = ideasAll($pdo);
    $key = ideaTitleKey($needle);
    foreach ($all as $i) if ((string)$i['ideaID'] === $needle) return ['ok' => true, 'idea' => $i];
    foreach ($all as $i) if ($key !== '' && ideaTitleKey($i['title']) === $key) return ['ok' => true, 'idea' => $i];
    $hits = $key === '' ? [] : array_values(array_filter($all, fn($i) => str_contains(ideaTitleKey($i['title']), $key)));
    if (count($hits) === 1) return ['ok' => true, 'idea' => $hits[0]];
    $short = fn($i) => ['ideaID' => $i['ideaID'], 'title' => $i['title'], 'stage' => $i['stage']];
    return $hits
        ? ['ok' => false, 'error' => "\"$query\" matched " . count($hits) . ' ideas. Use the id or the whole title.', 'candidates' => array_map($short, $hits)]
        : ['ok' => false, 'error' => "No idea matched \"$query\".", 'candidates' => array_map($short, array_slice($all, 0, 50))];
}

// The registry's own name for a type / product line / season, or why not.
// Returns [value, problem, warning].
function ideaResolveName(PDO $pdo, string $type, string $label, string $value): array {
    $r = registryResolve($pdo, $type, $value);
    if (!in_array($r['status'], ['exact', 'alias', 'legacy'], true)) {
        $s = $r['suggestions'] ?? [];
        return [null, "\"$value\" is not a $label" . ($s ? ' (did you mean "' . $s[0] . '"?)' : '') . '.', null];
    }
    if ($type === 'product_type') {
        foreach (registryProductTypes($pdo) as $t) {
            if ($t['typeName'] !== $r['canonical'] || !$t['isGroup']) continue;
            $kids = array_column(array_filter(registryProductTypes($pdo), fn($k) => (int)($k['parentID'] ?? 0) === $t['typeID']), 'typeName');
            return [null, "\"{$t['typeName']}\" is a group of types. Pick one of: " . implode(', ', $kids) . ', or leave the type out.', null];
        }
    }
    $warning = strcasecmp($value, (string)$r['canonical']) === 0 || $type === 'season' ? null
             : "$label \"$value\" saved as \"{$r['canonical']}\".";
    return [$type === 'channel' ? (int)$r['id'] : $r['canonical'], null, $warning];
}

/**
 * Check the fields sent and turn them into columns. Only keys present in $data
 * are touched; an empty value clears a field that may be empty.
 * Keys: title, notes, category, stage, productType, channelID OR productLine, season.
 */
function ideaFields(PDO $pdo, array $data, ?array $old): array {
    $f = [];
    $warnings = [];
    $str = fn($k) => trim(is_scalar($data[$k] ?? null) ? (string)$data[$k] : '');
    $fail = fn($e) => ['ok' => false, 'error' => $e];

    if (array_key_exists('title', $data) || !$old) {
        $title = trim(preg_replace('/\s+/u', ' ', $str('title')));
        if ($title === '') return $fail('An idea needs a title.');
        if (mb_strlen($title) > IDEA_TITLE_MAX) return $fail('The title is ' . mb_strlen($title) . ' characters; the limit is ' . IDEA_TITLE_MAX . '. Put the detail in the notes.');
        $f['title'] = $title;
    }
    if (array_key_exists('notes', $data)) {
        $notes = trim(str_replace(["\r\n", "\r"], "\n", $str('notes')));
        if (mb_strlen($notes) > IDEA_NOTES_MAX) return $fail('The notes are longer than ' . number_format(IDEA_NOTES_MAX) . ' characters.');
        $f['notes'] = $notes === '' ? null : $notes;
    }
    if (array_key_exists('category', $data)) {
        if (!isset(IDEA_CATEGORIES[$str('category')])) return $fail('Category must be one of ' . implode(', ', array_keys(IDEA_CATEGORIES)) . '.');
        $f['category'] = $str('category');
    }
    if (array_key_exists('stage', $data)) {
        $stage = $str('stage');
        if (!isset(IDEA_STAGES[$stage])) return $fail('Stage must be one of ' . implode(', ', array_keys(IDEA_STAGES)) . '.');
        if ($old && $old['stage'] === IDEA_USED) return $fail("\"{$old['title']}\" is already used. Put it back on the board from the Idea Board page first.");
        $f['stage'] = $stage;
    }

    // The product fields belong to product ideas only.
    $isProduct = ($f['category'] ?? $old['category'] ?? 'product') === 'product';
    foreach ([['productType', 'productType', 'product_type', 'product type'],
              ['productLine', 'channelID', 'channel', 'product line'],
              ['season', 'seasonKey', 'season', 'season']] as [$key, $col, $type, $label]) {
        if (!array_key_exists($key, $data)) continue;
        $v = $str($key);
        if ($v === '') { $f[$col] = null; continue; }
        if (!$isProduct) { $warnings[] = ucfirst($label) . ' is kept for product ideas only, so it was left out.'; continue; }
        [$f[$col], $problem, $warning] = ideaResolveName($pdo, $type, $label, $v);
        if ($problem) return $fail($problem);
        if ($warning) $warnings[] = ucfirst($warning);
    }
    if (array_key_exists('channelID', $data)) {
        $cid = (int)$str('channelID');
        if ($cid && $isProduct) {
            if (!in_array($cid, array_map('intval', array_column(registryChannels($pdo), 'channelID')), true)) return $fail('That product line no longer exists. Reload the page.');
            $f['channelID'] = $cid;
        } else {
            $f['channelID'] = null;
        }
    }
    if (!$isProduct && $old && $old['category'] === 'product') {
        $f['productType'] = $f['channelID'] = $f['seasonKey'] = null;
    }
    return ['ok' => true, 'fields' => $f, 'warnings' => $warnings];
}

/** Add one idea ($id null) or change the fields sent on one. */
function ideaSave(PDO $pdo, ?int $id, array $data, string $actor = 'admin', bool $dryRun = false): array {
    $old = $id === null ? null : ideaById($pdo, $id);
    if ($id !== null && !$old) return ['ok' => false, 'error' => 'That idea no longer exists.', 'notFound' => true];

    $checked = ideaFields($pdo, $data, $old);
    if (!$checked['ok']) return $checked;
    $f = $checked['fields'];
    $warnings = $checked['warnings'];

    if (isset($f['title'])) {
        $key = ideaTitleKey($f['title']);
        foreach (ideasAll($pdo) as $i) {
            if ($i['ideaID'] !== $id && $key !== '' && ideaTitleKey($i['title']) === $key) {
                return ['ok' => false, 'duplicate' => true, 'existing' => $i,
                        'error' => "There is already an idea called \"{$i['title']}\" ({$i['stageLabel']})."];
            }
        }
    }

    $now = date('Y-m-d H:i:s');
    if ($dryRun) return ['ok' => true, 'dryRun' => true, 'wouldSave' => $f, 'previous' => $old, 'warnings' => $warnings];

    if (!$old) {
        $f += ['category' => 'product', 'stage' => 'new'];
        $f += ['addedBy' => $actor, 'createdAt' => $now, 'updatedAt' => $now];
        $cols = array_keys($f);
        $pdo->prepare('INSERT INTO Ideas (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($f));
        $id = (int)$pdo->lastInsertId();
    } elseif ($f) {
        $f['updatedAt'] = $now;
        $pdo->prepare('UPDATE Ideas SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($f))) . ' WHERE ideaID = ?')
            ->execute([...array_values($f), $id]);
    }
    return ['ok' => true, 'idea' => ideaById($pdo, $id), 'previous' => $old, 'warnings' => $warnings];
}

/** Take an idea off the board: it became $projectID, or (null) was done without a project. */
function ideaMarkUsed(PDO $pdo, int $id, ?int $projectID): array {
    $old = ideaById($pdo, $id);
    if (!$old) return ['ok' => false, 'error' => 'That idea no longer exists.', 'notFound' => true];
    if ($old['stage'] === IDEA_USED) return ['ok' => false, 'error' => "\"{$old['title']}\" is already used" . ($old['projectName'] ? " (project \"{$old['projectName']}\")" : '') . '.'];
    if ($projectID !== null) {
        $s = $pdo->prepare('SELECT 1 FROM Projects WHERE projectID = ?');
        $s->execute([$projectID]);
        if (!$s->fetchColumn()) return ['ok' => false, 'error' => 'That project no longer exists.', 'notFound' => true];
    }
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE Ideas SET stage = ?, projectID = ?, usedAt = ?, updatedAt = ? WHERE ideaID = ?')
        ->execute([IDEA_USED, $projectID, $now, $now, $id]);
    return ['ok' => true, 'idea' => ideaById($pdo, $id)];
}

/** Put a used idea back on the board, in Ready. Its project, if any, is untouched. */
function ideaReopen(PDO $pdo, int $id): array {
    $old = ideaById($pdo, $id);
    if (!$old) return ['ok' => false, 'error' => 'That idea no longer exists.', 'notFound' => true];
    if ($old['stage'] === IDEA_USED) {
        $pdo->prepare("UPDATE Ideas SET stage = 'ready', projectID = NULL, usedAt = NULL, updatedAt = ? WHERE ideaID = ?")
            ->execute([date('Y-m-d H:i:s'), $id]);
    }
    return ['ok' => true, 'idea' => ideaById($pdo, $id)];
}

function ideaDelete(PDO $pdo, int $id): array {
    $s = $pdo->prepare('DELETE FROM Ideas WHERE ideaID = ?');
    $s->execute([$id]);
    return $s->rowCount() ? ['ok' => true] : ['ok' => false, 'error' => 'That idea no longer exists.', 'notFound' => true];
}

// ── MCP ──────────────────────────────────────────────────────────────────────

/** get_ideas: filtered, with the counts per stage of the whole board. */
function ideasForMcp(PDO $pdo, ?string $stage, ?string $category, ?string $search, bool $includeUsed): array {
    if (!ideasReady($pdo)) return ['ok' => false, 'error' => ideasSchemaHint()];
    $all = ideasAll($pdo);
    $counts = array_fill_keys([...array_keys(IDEA_STAGES), IDEA_USED], 0);
    foreach ($all as $i) $counts[$i['stage']] = ($counts[$i['stage']] ?? 0) + 1;
    $needle = mb_strtolower(trim((string)$search));
    $out = array_values(array_filter($all, fn($i) =>
        ($stage ? $i['stage'] === $stage : ($includeUsed || $i['stage'] !== IDEA_USED))
        && (!$category || $i['category'] === $category)
        && ($needle === '' || str_contains(mb_strtolower(implode(' ', [$i['title'], $i['notes'], $i['productType'], $i['productLine'], $i['seasonLabel']])), $needle))));
    return ['ok' => true, 'countsByStage' => $counts, 'returned' => count($out), 'ideas' => $out];
}

// The tools' snake_case arguments as ideaSave() keys; "none" clears a field.
function ideaMcpData(array $args): array {
    $map = ['title' => 'title', 'notes' => 'notes', 'category' => 'category', 'stage' => 'stage',
            'product_type' => 'productType', 'product_line' => 'productLine', 'season' => 'season'];
    $out = [];
    foreach ($map as $arg => $key) {
        if (!isset($args[$arg])) continue;
        $v = $args[$arg];
        $clears = in_array($arg, ['notes', 'product_type', 'product_line', 'season'], true);
        $out[$key] = $clears && is_string($v) && strcasecmp(trim($v), 'none') === 0 ? '' : $v;
    }
    return $out;
}

/**
 * add_ideas: each idea stands alone, so one bad name or duplicate doesn't lose
 * the rest; 'ok' is true only when every one was added.
 */
function ideasAddFromMcp(PDO $pdo, array $ideas, bool $dryRun): array {
    if (!ideasReady($pdo)) return ['ok' => false, 'error' => ideasSchemaHint()];
    if (!$ideas) return ['ok' => false, 'error' => 'Pass at least one idea.'];
    if (count($ideas) > IDEA_BATCH_MAX) return ['ok' => false, 'error' => 'At most ' . IDEA_BATCH_MAX . ' ideas per call. Nothing was added.'];
    $results = [];
    $seen = [];
    $added = 0;
    foreach (array_values($ideas) as $n => $args) {
        $data = is_array($args) ? ideaMcpData($args) : [];
        $key  = ideaTitleKey(is_string($data['title'] ?? null) ? $data['title'] : '');
        if ($dryRun && $key !== '' && isset($seen[$key])) {
            $r = ['ok' => false, 'duplicate' => true, 'error' => 'The same title is in this list twice.'];
        } elseif (!isset($data['category'])) {
            $r = ['ok' => false, 'error' => 'category is required: ' . implode(', ', array_keys(IDEA_CATEGORIES)) . '.'];
        } else {
            $r = ideaSave($pdo, null, $data, 'AI', $dryRun);
        }
        $seen[$key] = true;
        unset($r['previous']);
        if ($r['ok']) $added++;
        $results[] = ['index' => $n, 'title' => $data['title'] ?? null] + $r;
    }
    return ['ok' => $added === count($results), ($dryRun ? 'wouldAdd' : 'added') => $added, 'notAdded' => count($results) - $added, 'results' => $results]
         + ($dryRun ? ['dryRun' => true] : ['undo' => 'Ideas are deleted only on the Idea Board page (open the idea, Delete).']);
}

/** update_idea: change the fields sent; returns the previous values and the undo call. */
function ideaUpdateFromMcp(PDO $pdo, string $query, array $args, bool $dryRun): array {
    if (!ideasReady($pdo)) return ['ok' => false, 'error' => ideasSchemaHint()];
    $found = ideaFind($pdo, $query);
    if (!$found['ok']) return $found;
    $data = ideaMcpData($args);
    if (!$data) return ['ok' => false, 'error' => 'Pass at least one field to change.'];
    $r = ideaSave($pdo, $found['idea']['ideaID'], $data, 'AI', $dryRun);
    if (!$r['ok'] || $dryRun) return $r;

    $undo = ['idea' => (string)$r['idea']['ideaID']];
    foreach (['title' => 'title', 'notes' => 'notes', 'category' => 'category', 'stage' => 'stage',
              'product_type' => 'productType', 'product_line' => 'productLine', 'season' => 'season'] as $arg => $key) {
        if ($r['previous'][$key] !== $r['idea'][$key]) $undo[$arg] = $r['previous'][$key] ?? 'none';
    }
    $r['undo'] = count($undo) > 1 ? ['tool' => 'update_idea', 'arguments' => $undo] : null;
    return $r;
}

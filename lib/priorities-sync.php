<?php
/**
 * The one writer of Priorities tasks from the tracker (docs/Registry_Spec.md
 * §9.2, §11). Used by api/marketing-sync.php (the bundle import and the form's
 * Import Tasks button) and, later, by the events and giveaway mini-spines.
 *
 * It writes straight into the Priorities database (linkedDb('priorities')),
 * mapping each item the way that app's own import does (api/import_helpers.php
 * there): brand -> project, category resolved/created in Categories, priority
 * High -> 1 else 2, appended after the last open task. On top of that it now:
 *
 *  - sends duration, mode, effort and impact, normalised with Priorities' own
 *    rules (the capacity model counts a task with no duration as 30 minutes,
 *    which is how a whole campaign used to look like half-hour placeholders).
 *    A value Priorities would refuse is dropped with a warning, never fatal;
 *    mode defaults to 'business';
 *  - stamps addedBy = 'Project Tracker' (when that column exists there);
 *  - sets `project` to the BRAND of the product's channel, overriding what the
 *    JSON said (with a warning when it differed), so a skill's slip can't file
 *    a launch under the wrong brand. Without a channel, an old or channel name
 *    in `brand` is corrected to its brand by the registry (also warned).
 *
 * Re-importing is safe: an item with the same title, category and due date as
 * an existing task is skipped.
 */

require_once __DIR__ . '/linked-db.php';
require_once __DIR__ . '/registry.php';

const PRIORITIES_DURATION_LABELS = [
    '1 min' => 1, '2 min' => 2, '5 min' => 5, '10 min' => 10, '15 min' => 15,
    '30 min' => 30, '45 min' => 45, '1 hour' => 60, '2 hours' => 120, 'more than 2 hours' => 999,
];
const PRIORITIES_DURATION_MINUTES = [1, 2, 5, 10, 15, 30, 45, 60, 120, 999];
const PRIORITIES_MODES = ['work', 'business', 'family', 'carpool', 'home'];

/** Minutes for a duration label or number, the way Priorities reads it; null when unusable. */
function prioritiesDuration($raw): ?int {
    if ($raw === null) return null;
    $s = strtolower(trim((string)$raw));
    if ($s === '') return null;
    $m = null;
    if (isset(PRIORITIES_DURATION_LABELS[$s]))                                $m = PRIORITIES_DURATION_LABELS[$s];
    elseif (ctype_digit($s))                                                  $m = (int)$s;
    elseif (preg_match('/^more than 2 hours?$/', $s))                         $m = 999;
    elseif (preg_match('/^(\d+)\s*(?:min|mins|minute|minutes)$/', $s, $x))    $m = (int)$x[1];
    elseif (preg_match('/^(\d+)\s*(?:h|hr|hrs|hour|hours)$/', $s, $x))        $m = (int)$x[1] * 60;
    return in_array($m, PRIORITIES_DURATION_MINUTES, true) ? $m : null;
}

function prioritiesInt($raw, int $min, int $max): ?int {
    if ($raw === null || trim((string)$raw) === '') return null;
    if (!preg_match('/^-?\d+$/', trim((string)$raw))) return null;
    $n = (int)$raw;
    return ($n >= $min && $n <= $max) ? $n : null;
}

function prioritiesDate($raw): ?string {
    $raw = trim((string)($raw ?? ''));
    if ($raw === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    if ($d && $d->format('Y-m-d') === $raw) return $raw;
    $ts = strtotime($raw);
    return $ts === false ? null : date('Y-m-d', $ts);
}

/**
 * The brand a product's tasks belong to: its channel's brand, found by project
 * id, or by an exact project name (a bound parameter, never a column-to-column
 * comparison). Null when the product has no channel or isn't found.
 */
function prioritiesBrandForProduct(PDO $trackerPdo, ?int $projectId, ?string $productName): ?string {
    if (!registryReady($trackerPdo) || !schemaHasColumn($trackerPdo, 'Projects', 'channelID')) return null;
    $sql = 'SELECT b.name FROM Projects p JOIN Channels c ON c.channelID = p.channelID JOIN Brands b ON b.brandID = c.brandID WHERE ';
    if ($projectId) {
        $s = $trackerPdo->prepare($sql . 'p.projectID = ?');
        $s->execute([$projectId]);
    } elseif ($productName !== null && $productName !== '') {
        $s = $trackerPdo->prepare($sql . 'p.projectName = ? LIMIT 1');
        $s->execute([$productName]);
    } else {
        return null;
    }
    $b = $s->fetchColumn();
    return $b === false ? null : (string)$b;
}

/**
 * Insert $items into Priorities. $forcedCategory (the Import Tasks button)
 * replaces every item's category with the project's name. Returns
 * ['synced' => true, 'imported', 'skipped', 'warnings' => [...]]; throws
 * PDOException on a database failure (the caller reports it, best-effort).
 */
function prioritiesImportItems(PDO $trackerPdo, array $items, ?int $projectId = null, ?string $forcedCategory = null): array {
    $warnings = [];
    $brandCache = [];
    $resolveCache = [];
    $priorityMap = ['low' => 2, 'medium' => 2, 'high' => 1];

    // Work out each item's brand BEFORE switching to the other database.
    $prepared = [];
    foreach ($items as $i => $item) {
        if (!is_array($item)) continue;
        $n = $i + 1;
        $title = trim((string)($item['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            $warnings[] = "Task $n skipped: a title of 1 to 200 characters is required.";
            continue;
        }
        $category = $forcedCategory ?? trim((string)($item['category'] ?? ''));
        $sent     = trim((string)($item['brand'] ?? ''));

        $key = $projectId ? "id:$projectId" : 'name:' . mb_strtolower($category);
        if (!array_key_exists($key, $brandCache)) {
            $brandCache[$key] = prioritiesBrandForProduct($trackerPdo, $projectId, $category);
        }
        $brand = $brandCache[$key];
        if ($brand !== null) {
            if ($sent !== '' && $sent !== $brand && strcasecmp($sent, REGISTRY_UMBRELLA_NAME) !== 0) {
                $warnings[] = "Task \"$title\": brand \"$sent\" replaced by \"$brand\", the brand of the product's channel.";
            }
            if ($sent !== '' && strcasecmp($sent, REGISTRY_UMBRELLA_NAME) === 0) $brand = REGISTRY_UMBRELLA_NAME;
        } elseif ($sent !== '' && registryReady($trackerPdo)) {
            if (!array_key_exists($sent, $resolveCache)) {
                $r = registryResolve($trackerPdo, 'brand', $sent);
                // Not a brand: maybe a channel name (current or old), filed under its brand.
                if (!in_array($r['status'], ['exact', 'alias', 'legacy'], true)) {
                    $c = registryResolve($trackerPdo, 'channel', $sent);
                    if (in_array($c['status'], ['exact', 'alias', 'legacy'], true)) {
                        foreach (registryChannels($trackerPdo) as $row) {
                            if ((int)$row['channelID'] === (int)$c['id'] && !empty($row['brandName'])) {
                                $r = ['status' => 'legacy', 'canonical' => $row['brandName'], 'suggestions' => []];
                                break;
                            }
                        }
                    }
                }
                $resolveCache[$sent] = $r;
            }
            $r = $resolveCache[$sent];
            if ($r['status'] === 'legacy' && $r['canonical']) {
                $warnings[] = "Task \"$title\": brand \"$sent\" is not a brand; filed under \"{$r['canonical']}\".";
                $brand = $r['canonical'];
            } elseif ($r['status'] !== 'exact' && $r['status'] !== 'alias') {
                $warnings[] = "Task \"$title\": \"$sent\" is not a known brand" . ($r['suggestions'] ? ' (did you mean "' . $r['suggestions'][0] . '"?)' : '') . '; kept as written.';
                $brand = $sent;
            } else {
                $brand = $r['canonical'];
            }
        } else {
            $brand = $sent !== '' ? $sent : null;
        }

        $duration = prioritiesDuration($item['duration'] ?? null);
        if ($duration === null && trim((string)($item['duration'] ?? '')) !== '') {
            $warnings[] = "Task \"$title\": duration \"{$item['duration']}\" isn't one Priorities accepts (e.g. \"15 min\", \"1 hour\"); left empty.";
        }
        if ($duration === null) {
            $warnings[] = "Task \"$title\": no duration, so Priorities will count it as 30 minutes.";
        }
        $modeRaw = strtolower(trim((string)($item['mode'] ?? '')));
        $mode = $modeRaw === '' ? 'business' : (in_array($modeRaw, PRIORITIES_MODES, true) ? $modeRaw : null);
        if ($mode === null) {
            $warnings[] = "Task \"$title\": mode \"{$item['mode']}\" isn't one of " . implode(', ', PRIORITIES_MODES) . '; left empty.';
        }
        $effort = prioritiesInt($item['effort'] ?? null, 1, 20);
        if ($effort === null && trim((string)($item['effort'] ?? '')) !== '') $warnings[] = "Task \"$title\": effort must be 1 to 20; left empty.";
        $impact = prioritiesInt($item['impact'] ?? null, 1, 5);
        if ($impact === null && trim((string)($item['impact'] ?? '')) !== '') $warnings[] = "Task \"$title\": impact must be 1 to 5; left empty.";

        $prepared[] = [
            'title' => $title,
            'description' => trim((string)($item['description'] ?? '')),
            'category' => $category,
            'priority' => $priorityMap[strtolower(trim((string)($item['priority'] ?? '')))] ?? 2,
            'dueDate' => prioritiesDate($item['due_date'] ?? null),
            'project' => $brand !== null && $brand !== '' ? $brand : null,
            'goal' => trim((string)($item['goal'] ?? '')) ?: null,
            'mode' => $mode, 'duration' => $duration, 'effort' => $effort, 'impact' => $impact,
        ];
    }
    // The "no duration" note once, not once per task.
    $noDur = array_filter($warnings, fn($w) => str_contains($w, 'count it as 30 minutes'));
    if (count($noDur) > 1) {
        $warnings = array_values(array_filter($warnings, fn($w) => !str_contains($w, 'count it as 30 minutes')));
        $warnings[] = count($noDur) . ' tasks have no duration, so Priorities will count each as 30 minutes.';
    }

    $pdo = linkedDb('priorities');
    $cols = [];
    foreach ($pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Priorities'") as $r) {
        $cols[strtolower($r['COLUMN_NAME'])] = true;
    }
    $optional = array_values(array_filter(['mode', 'duration', 'effort', 'impact', 'addedBy'], fn($c) => isset($cols[strtolower($c)])));

    $pdo->beginTransaction();
    try {
        $row   = $pdo->query('SELECT COALESCE(MAX(itemOrder), 0) AS maxOrder FROM Priorities WHERE isCompleted = FALSE')->fetch();
        $order = (int)$row['maxOrder'];
        $colList = 'item, description, categoryID, priority, itemOrder, dateAdded, isCompleted, dueDate, project, goal'
                 . ($optional ? ', ' . implode(', ', $optional) : '');
        $marks   = '?, ?, ?, ?, ?, NOW(), FALSE, ?, ?, ?' . str_repeat(', ?', count($optional));
        $insert  = $pdo->prepare("INSERT INTO Priorities ($colList) VALUES ($marks)");
        $findCat = $pdo->prepare('SELECT categoryID FROM Categories WHERE category = ? LIMIT 1');
        $addCat  = $pdo->prepare('INSERT INTO Categories (category) VALUES (?)');
        $exists  = $pdo->prepare('SELECT 1 FROM Priorities WHERE item = ? AND categoryID <=> ? AND dueDate <=> ? LIMIT 1');
        $catCache = [];
        $imported = 0;
        $skipped  = 0;
        foreach ($prepared as $p) {
            $categoryID = null;
            if ($p['category'] !== '') {
                $k = mb_strtolower($p['category']);
                if (!array_key_exists($k, $catCache)) {
                    $findCat->execute([$p['category']]);
                    $found = $findCat->fetchColumn();
                    if ($found === false) {
                        $addCat->execute([$p['category']]);
                        $catCache[$k] = (int)$pdo->lastInsertId();
                    } else {
                        $catCache[$k] = (int)$found;
                    }
                }
                $categoryID = $catCache[$k];
            }
            $exists->execute([$p['title'], $categoryID, $p['dueDate']]);
            if ($exists->fetchColumn()) { $skipped++; continue; }
            $order++;
            $vals = [$p['title'], $p['description'], $categoryID, $p['priority'], $order, $p['dueDate'], $p['project'], $p['goal']];
            foreach ($optional as $c) $vals[] = $c === 'addedBy' ? 'Project Tracker' : $p[$c];
            $insert->execute($vals);
            $imported++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['synced' => true, 'imported' => $imported, 'skipped' => $skipped, 'warnings' => $warnings];
}

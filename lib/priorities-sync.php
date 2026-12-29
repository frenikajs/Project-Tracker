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
 *
 * Campaign items (docs/Campaigns_Plan.md, lib/campaigns.php): an item with
 * `campaign_kind` + `campaign_step` belongs to its product's seasonal campaign.
 * It JOINS an open campaign task with the same step whose due date is inside
 * the item's `campaign_window` {from, to} (default: CAMPAIGN_DEFAULT_WINDOW_DAYS
 * either side of its due date) - the product is added to that task's
 * description and its duration grows by CAMPAIGN_JOIN_MINUTES - or else it
 * becomes a new campaign task filed under the campaign's name. The task
 * already planned never moves. Filming items are filed per product but
 * recorded with the campaign. Without sql/071, or for a product with no
 * campaign (no product line, no dates), the item imports as before.
 */

require_once __DIR__ . '/linked-db.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/campaigns.php';

/** The Priorities duration bucket at or above $minutes (999 = more than 2 hours). */
function prioritiesDurationAtLeast(int $minutes): int {
    foreach (PRIORITIES_DURATION_MINUTES as $b) if ($b >= $minutes) return $b;
    return 999;
}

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

    // Campaign items: the product's campaign, worked out here (tracker DB).
    $campaignNotes = [];
    $campaignOn = null;
    $projectByName = [];
    $campaignCache = [];
    $campaignFor = function (array $item, string $title, string $category) use ($trackerPdo, $projectId, &$warnings, &$campaignOn, &$projectByName, &$campaignCache): ?array {
        $kindRaw = trim((string)($item['campaign_kind'] ?? ''));
        $stepRaw = trim((string)($item['campaign_step'] ?? ''));
        if ($kindRaw === '' && $stepRaw === '') return null;
        if ($campaignOn === null) {
            $campaignOn = campaignsReady($trackerPdo);
            if (!$campaignOn) $warnings[] = 'Campaign tasks were imported one per product: run sql/071_campaigns.sql (Diagnostics > Database) to combine them.';
        }
        if (!$campaignOn) return null;
        $step = campaignStepName($stepRaw);
        $kind = strtolower($kindRaw);
        if ($step !== null && isset(CAMPAIGN_STEPS[$step])) {
            if ($kind !== '' && $kind !== CAMPAIGN_STEPS[$step]['kind']) {
                $warnings[] = "Task \"$title\": campaign step \"$step\" is a " . CAMPAIGN_STEPS[$step]['kind'] . " task, not $kind; used " . CAMPAIGN_STEPS[$step]['kind'] . '.';
            }
            $kind = CAMPAIGN_STEPS[$step]['kind'];
        }
        if ($step === null || !isset(CAMPAIGN_KINDS[$kind])) {
            $warnings[] = "Task \"$title\": campaign_kind must be one of " . implode(', ', array_keys(CAMPAIGN_KINDS)) . ' and campaign_step a short name; imported for this product only.';
            return null;
        }
        $due = prioritiesDate($item['due_date'] ?? null);
        if ($due === null) { $warnings[] = "Task \"$title\": a campaign task needs a due date; imported for this product only."; return null; }

        $pid = $projectId;
        if (!$pid && $category !== '') {
            $k = mb_strtolower($category);
            if (!array_key_exists($k, $projectByName)) {
                $s = $trackerPdo->prepare('SELECT projectID FROM Projects WHERE projectName = ? LIMIT 1');
                $s->execute([$category]);
                $projectByName[$k] = (int)$s->fetchColumn() ?: null;
            }
            $pid = $projectByName[$k];
        }
        if (!$pid) { $warnings[] = "Task \"$title\": no project is named \"$category\", so it has no campaign; imported for this product only."; return null; }
        if (!array_key_exists($pid, $campaignCache)) $campaignCache[$pid] = campaignForProject($trackerPdo, $pid);
        $c = $campaignCache[$pid];
        if (!$c['ok']) { $warnings[] = "Task \"$title\": {$c['reason']} Imported for this product only."; return null; }

        $w = is_array($item['campaign_window'] ?? null) ? $item['campaign_window'] : [];
        $from = prioritiesDate($w['from'] ?? null) ?? seasonAddDays($due, -CAMPAIGN_DEFAULT_WINDOW_DAYS);
        $to   = prioritiesDate($w['to'] ?? null)   ?? seasonAddDays($due, CAMPAIGN_DEFAULT_WINDOW_DAYS);
        if ($to < $from) [$from, $to] = [$to, $from];
        if ($due < $from || $due > $to) $warnings[] = "Task \"$title\": its due date $due is outside its campaign_window ($from to $to).";

        $s = $trackerPdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
        $s->execute([$pid]);
        return ['campaign' => $c, 'kind' => $kind, 'step' => $step, 'from' => $from, 'to' => $to,
                'projectID' => (int)$pid, 'product' => (string)$s->fetchColumn(),
                'scope' => CAMPAIGN_KINDS[$kind] === 'channel' ? (int)$c['channelID'] : null,
                'candidates' => campaignJoinCandidates($trackerPdo, $c, $kind, $step, $from, $to, $due)];
    };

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
            'campaign' => $campaignFor($item, $title, $category),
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
        $hasDur  = isset($cols['duration']);
        $openTask = $pdo->prepare('SELECT priorityID, isCompleted, description' . ($hasDur ? ', duration' : '') . ' FROM Priorities WHERE priorityID = ?');
        $joinTask = $pdo->prepare('UPDATE Priorities SET description = ?' . ($hasDur ? ', duration = ?' : '') . ' WHERE priorityID = ?');
        $catCache = [];
        $imported = 0;
        $skipped  = 0;
        $joined   = 0;
        // Tracker-side writes, done after this transaction commits:
        // ['new', campaignInfo, priorityID, title, due] or ['join', campaignInfo, taskRef]
        // where taskRef is a CampaignTasks id, or 'batch:<n>' for a task created above.
        $campaignWrites = [];
        $batchTasks = [];   // tasks created in this import, joinable by later items
        foreach ($prepared as $p) {
            $cp = $p['campaign'];
            if ($cp !== null && !in_array($cp['kind'], CAMPAIGN_NEVER_JOIN, true)) {
                // 1. An open task already planned for this step (tracker rows, then this batch).
                $joinedTo = null;
                $cands = [];
                foreach ($cp['candidates'] as $c) $cands[] = ['ref' => (int)$c['campaignTaskID'], 'priorityID' => (int)$c['priorityID'], 'title' => $c['title'], 'due' => $c['dueDate']];
                foreach ($batchTasks as $n => $b) {
                    if ($b['key'] === $cp['campaign']['key'] && $b['step'] === $cp['step'] && $b['scope'] === $cp['scope']
                        && $b['due'] >= $cp['from'] && $b['due'] <= $cp['to']) {
                        $cands[] = ['ref' => "batch:$n", 'priorityID' => $b['priorityID'], 'title' => $b['title'], 'due' => $b['due'], 'products' => $b['products']];
                    }
                }
                foreach ($cands as $c) {
                    $openTask->execute([$c['priorityID']]);
                    $t = $openTask->fetch();
                    if (!$t || (int)$t['isCompleted']) continue;
                    $joinedTo = $c + ['row' => $t];
                    break;
                }
                if ($joinedTo !== null) {
                    $already = is_int($joinedTo['ref'])
                        ? array_key_exists($cp['projectID'], campaignTaskProducts($trackerPdo, $joinedTo['ref']))
                        : in_array($cp['projectID'], $joinedTo['products'], true);
                    if ($already) { $skipped++; continue; }
                    // Priorities.description is VARCHAR(5000): a crowded campaign keeps
                    // each product's name and drops its detail before the limit.
                    $desc = rtrim((string)$joinedTo['row']['description']);
                    $add  = "\n\nAlso for {$cp['product']}: " . ($p['description'] !== '' ? $p['description'] : $p['title']);
                    if (mb_strlen($desc . $add) > 5000) $add = "\n\nAlso for {$cp['product']} (its own timeline has the details).";
                    $desc = mb_substr($desc . $add, 0, 5000);
                    $vals = [$desc];
                    if ($hasDur) {
                        $cur = (int)($joinedTo['row']['duration'] ?? 0);
                        $vals[] = $cur === 999 ? 999 : prioritiesDurationAtLeast(($cur ?: 30) + CAMPAIGN_JOIN_MINUTES);
                    }
                    $vals[] = $joinedTo['priorityID'];
                    $joinTask->execute($vals);
                    if (!is_int($joinedTo['ref'])) $batchTasks[(int)substr($joinedTo['ref'], 6)]['products'][] = $cp['projectID'];
                    $campaignWrites[] = ['join', $cp, $joinedTo['ref']];
                    $campaignNotes[] = "{$cp['product']}: \"{$p['title']}\" joined \"{$joinedTo['title']}\" (due {$joinedTo['due']}) in {$cp['campaign']['name']}.";
                    $joined++;
                    continue;
                }
                // 2. None: a new campaign task, filed under the campaign's name.
                $stepTitle = CAMPAIGN_STEPS[$cp['step']]['title'] ?? null;
                if ($stepTitle !== null) {
                    $line = ($cp['scope'] !== null && count(array_filter(registryChannels($trackerPdo), fn($r) => (int)$r['brandID'] === (int)$cp['campaign']['brandID'])) > 1)
                        ? " ({$cp['campaign']['channelName']})" : '';
                    $p['title'] = mb_substr("$stepTitle$line · {$cp['campaign']['period']}", 0, 200);
                }
                $p['description'] = "Shared campaign task for {$cp['campaign']['name']}: every product in the campaign that this step suits joins it instead of getting its own.\n\n"
                                  . "{$cp['product']}: " . ($p['description'] !== '' ? $p['description'] : $p['title']);
                $p['description'] = mb_substr($p['description'], 0, 5000);
                $p['category'] = $cp['campaign']['name'];
            }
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
            if ($cp !== null) {
                $newID = (int)$pdo->lastInsertId();
                $campaignWrites[] = ['new', $cp, $newID, $p['title'], $p['dueDate']];
                if (!in_array($cp['kind'], CAMPAIGN_NEVER_JOIN, true)) {
                    $batchTasks[] = ['key' => $cp['campaign']['key'], 'step' => $cp['step'], 'scope' => $cp['scope'], 'due' => $p['dueDate'],
                                     'priorityID' => $newID, 'title' => $p['title'], 'products' => [$cp['projectID']], 'write' => count($campaignWrites) - 1];
                    $campaignNotes[] = "{$cp['product']}: new campaign task \"{$p['title']}\" (due {$p['dueDate']}) in {$cp['campaign']['name']}.";
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    // The tracker's record of the campaign tasks (a second database, so after the commit).
    if ($campaignWrites) {
        try {
            $ids = [];   // index in $campaignWrites => CampaignTasks id
            foreach ($campaignWrites as $i => $w) {
                if ($w[0] === 'new') {
                    $ids[$i] = campaignRecordTask($trackerPdo, $w[1]['campaign'], $w[1]['kind'], $w[1]['step'], $w[2], $w[3], $w[4], $w[1]['projectID']);
                } else {
                    $ref = $w[2];
                    $taskID = is_int($ref) ? $ref : ($ids[$batchTasks[(int)substr($ref, 6)]['write']] ?? null);
                    if ($taskID) campaignAddProduct($trackerPdo, $taskID, $w[1]['projectID']);
                }
            }
        } catch (Throwable $e) {
            error_log('prioritiesImportItems campaign record: ' . $e->getMessage());
            $warnings[] = 'The tasks are in Priorities, but the tracker could not record which campaign they belong to (' . $e->getMessage() . '), so later products will not join them.';
        }
    }
    return ['synced' => true, 'imported' => $imported, 'skipped' => $skipped, 'joined' => $joined,
            'campaignNotes' => $campaignNotes, 'warnings' => $warnings];
}

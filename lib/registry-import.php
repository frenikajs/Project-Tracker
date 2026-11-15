<?php
/**
 * The registry half of a Project Data import (docs/Registry_Spec.md §10.1).
 *
 * api/projects.php and api/details.php store what an import has always sent;
 * hook / audience / spineOverride / evergreenCadence / season (a holiday name
 * included) go through api/details.php too. What is left is what needs a name
 * RESOLVED against the registry, and that is this file:
 *
 *  - `channel`  -> Projects.channelID. Unknown = a warning and no change. A
 *    `brand` that disagrees with the channel's brand is warned and ignored.
 *    No channel at all = the type's default channel, but only when the project
 *    has none yet, so a re-import never undoes a channel picked on the form.
 *  - `details.platforms[]` -> ProductPlatforms, replaced as a set, the same as
 *    the form's save. Etsy / Patreon are refused (they have their own fields).
 *  - `details.productType` not in ProductTypes -> a warning (still stored).
 *  - `details.season` / `holiday` -> a note when a holiday stood in for its
 *    season, a warning when it matched nothing.
 *
 * Never throws for bad input and never blocks the import: every problem is a
 * warning `{field, value, message, suggestion}` the import shows as a toast.
 */

require_once __DIR__ . '/registry.php';

function registryImportProject(PDO $pdo, int $projectId, array $item): array {
    $warnings = [];
    $warn = function (string $field, $value, string $message, ?string $suggestion = null) use (&$warnings) {
        $warnings[] = ['field' => $field, 'value' => is_scalar($value) ? (string)$value : json_encode($value),
                       'message' => $message, 'suggestion' => $suggestion];
    };
    if (!registryReady($pdo)) {
        return ['warnings' => [], 'channel' => null, 'registry' => false];
    }
    registryLoadDodProfiles($pdo);
    $details = is_array($item['details'] ?? null) ? $item['details'] : $item;

    $stmt = $pdo->prepare('SELECT projectID, channelID FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $project = $stmt->fetch();
    if (!$project) {
        return ['warnings' => [['field' => 'project', 'value' => (string)$projectId, 'message' => 'Project not found.', 'suggestion' => null]], 'channel' => null];
    }
    $hasChannelCol = schemaHasColumn($pdo, 'Projects', 'channelID');

    // ── Product type ──────────────────────────────────────────────────────────
    $typeName = trim((string)($details['productType'] ?? ''));
    $type = $typeName !== '' ? registryTypeByName($pdo, $typeName) : null;
    if ($typeName !== '') {
        $r = registryResolve($pdo, 'product_type', $typeName);
        if ($r['status'] === 'legacy') {
            $warn('productType', $typeName, "\"$typeName\" is an old name; stored as \"{$r['canonical']}\".", $r['canonical']);
        } elseif (!in_array($r['status'], ['exact', 'alias'], true)) {
            $warn('productType', $typeName, "\"$typeName\" is not a product type in the registry; stored as written.",
                  $r['suggestions'][0] ?? null);
        }
    }

    // ── Channel (and the brand it implies) ────────────────────────────────────
    $channelName = trim((string)($item['channel'] ?? $details['channel'] ?? ''));
    $brandSent   = trim((string)($item['brand'] ?? $details['brand'] ?? ''));
    $channels    = [];
    foreach (registryChannels($pdo) as $c) $channels[(int)$c['channelID']] = $c;
    $newChannel = null;
    if ($channelName !== '') {
        $r = registryResolve($pdo, 'channel', $channelName);
        if (in_array($r['status'], ['exact', 'alias', 'legacy'], true) && isset($channels[(int)$r['id']])) {
            $newChannel = (int)$r['id'];
            if ($r['status'] === 'legacy') {
                $warn('channel', $channelName, "\"$channelName\" is the old name of \"{$r['canonical']}\"; used that.", $r['canonical']);
            }
        } else {
            $warn('channel', $channelName, "\"$channelName\" is not a channel; the channel was left unchanged.",
                  $r['suggestions'][0] ?? null);
        }
    } elseif ($type && !empty($type['defaultChannelID']) && empty($project['channelID'])) {
        $newChannel = (int)$type['defaultChannelID'];
        $warn('channel', '', 'No channel in the file; used the type\'s default, "'
              . ($channels[$newChannel]['name'] ?? '?') . '".');
    }
    $finalChannel = $newChannel ?? (empty($project['channelID']) ? null : (int)$project['channelID']);
    if ($brandSent !== '' && $finalChannel && isset($channels[$finalChannel])) {
        $brandOfChannel = $channels[$finalChannel]['brandName'];
        if (strcasecmp($brandSent, $brandOfChannel) !== 0 && strcasecmp($brandSent, REGISTRY_UMBRELLA_NAME) !== 0) {
            $warn('brand', $brandSent, "Ignored: the brand comes from the channel, and \"{$channels[$finalChannel]['name']}\" belongs to \"$brandOfChannel\".", $brandOfChannel);
        }
    }
    if ($hasChannelCol && $newChannel !== null && $newChannel !== (int)($project['channelID'] ?? 0)) {
        $pdo->prepare('UPDATE Projects SET channelID = ? WHERE projectID = ?')->execute([$newChannel, $projectId]);
        registryBump($pdo, 'project_channel', $projectId, 'update',
                     ['channelID' => $project['channelID'] === null ? null : (int)$project['channelID']],
                     ['channelID' => $newChannel], 'import');
    }

    // ── Season / holiday (stored by api/details.php; here only the notes) ─────
    foreach (['season', 'holiday'] as $key) {
        if (!array_key_exists($key, $details)) continue;
        $v = trim((string)($details[$key] ?? ''));
        if ($v === '') continue;
        $r = seasonResolve($pdo, $v);
        if ($r['status'] === 'alias') {
            $warn($key, $v, "$v → season \"{$r['key']}\" (a holiday is stored as its season).", $r['key']);
        } elseif (!in_array($r['status'], ['exact'], true)) {
            $warn($key, $v, "\"$v\" is not a season or holiday; the season was left empty.", $r['suggestions'][0] ?? null);
        }
        break; // season wins over holiday, as in api/details.php
    }

    // ── Other release platforms ───────────────────────────────────────────────
    if (array_key_exists('platforms', $details) && is_array($details['platforms']) && schemaHasTable($pdo, 'ProductPlatforms')) {
        $clean = [];
        foreach ($details['platforms'] as $i => $p) {
            if (!is_array($p)) continue;
            $name = trim((string)($p['platform'] ?? ''));
            $r = registryResolve($pdo, 'platform', $name);
            if (!in_array($r['status'], ['exact', 'alias', 'legacy'], true)) {
                $warn("platforms[$i]", $name, "\"$name\" is not a platform; skipped.", $r['suggestions'][0] ?? null);
                continue;
            }
            $slugStmt = $pdo->prepare('SELECT slug FROM Platforms WHERE platformID = ?');
            $slugStmt->execute([(int)$r['id']]);
            if (in_array($slugStmt->fetchColumn(), ['etsy', 'patreon'], true)) {
                $warn("platforms[$i]", $name, "$name is set with the release date and listing fields, not in platforms; skipped.");
                continue;
            }
            $role = (string)($p['role'] ?? 'launch');
            if (!in_array($role, ['early_access', 'launch', 'sustain', 'sale'], true)) {
                $warn("platforms[$i].role", $role, "Unknown role; used \"launch\".");
                $role = 'launch';
            }
            $date = trim((string)($p['plannedDate'] ?? ''));
            if ($date !== '' && !(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4)))) {
                $warn("platforms[$i].plannedDate", $date, 'Not a YYYY-MM-DD date; left empty.');
                $date = '';
            }
            $url = trim((string)($p['listingUrl'] ?? ''));
            if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                $warn("platforms[$i].listingUrl", $url, 'Not an http(s) link; left empty.');
                $url = '';
            }
            $status = (string)($p['status'] ?? 'planned');
            if (!in_array($status, ['planned', 'live', 'retired'], true)) $status = 'planned';
            $clean[(int)$r['id']] = [$role, $date !== '' ? $date : null, $url !== '' ? mb_substr($url, 0, 500) : null, $status];
        }
        $pdo->beginTransaction();
        try {
            // Replaces every store EXCEPT Etsy and Patreon, which a bundle sets
            // through releaseDate / listing / the patreon_live milestone and
            // whose rows (role, status) belong to the form's eCommerce
            // Platforms section. Then the DoD's store list and the Amazon /
            // Shopify / TPT links follow (registrySyncSalesPlatforms()).
            $pdo->prepare("DELETE pp FROM ProductPlatforms pp JOIN Platforms pl ON pl.platformID = pp.platformID
                            WHERE pp.projectID = ? AND pl.slug NOT IN ('etsy', 'patreon')")->execute([$projectId]);
            $ins = $pdo->prepare('INSERT INTO ProductPlatforms (projectID, platformID, role, plannedDate, listingUrl, status) VALUES (?,?,?,?,?,?)');
            foreach ($clean as $platformID => $row) $ins->execute(array_merge([$projectId, $platformID], $row));
            registryBump($pdo, 'product_platforms', $projectId, 'update', null, ['rows' => count($clean)], 'import');
            registrySyncSalesPlatforms($pdo, $projectId, false);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    return ['warnings' => $warnings, 'channel' => $finalChannel ? ($channels[$finalChannel]['name'] ?? null) : null];
}

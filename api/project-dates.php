<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/project-dates.php';
require_once __DIR__ . '/../lib/project-dates.php';   // captureDateOffsets()
require_once __DIR__ . '/../lib/schema.php';          // schemaProjectDatesHint()
require_once __DIR__ . '/../lib/launch-posts.php';    // launchPostsMove()

header('Content-Type: application/json');

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int)$_GET['projectId'] : null;

if ($projectId === null) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

/** Coerce a raw value to YYYY-MM-DD, or null when empty/unparseable. */
function normalizeProjectDate($raw): ?string
{
    if ($raw === null) return null;
    $raw = trim((string) $raw);
    if ($raw === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    if ($d && $d->format('Y-m-d') === $raw) return $raw;
    $ts = strtotime($raw);
    return $ts === false ? null : date('Y-m-d', $ts);
}

// ── GET /api/project-dates.php?projectId=  — milestones in display order ──────
if ($method === 'GET') {
    try {
        $stmt = $pdo->prepare(
            'SELECT dateID, projectID, dateKey, label, dateValue, anchor, offsetDays, notes, sortOrder
             FROM ProjectDates
             WHERE projectID = ?
             ORDER BY sortOrder ASC, dateValue ASC, dateID ASC'
        );
        $stmt->execute([$projectId]);
        echo json_encode($stmt->fetchAll());
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to retrieve important dates', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── PUT /api/project-dates.php?projectId=  — upsert the supplied milestones ───
//
// Body: { "dates": { "<dateKey>": "YYYY-MM-DD", ... } }
//   or  { "dates": [ { "key": "...", "date": "...", "label": "...", "notes": "..." }, ... ] }
//
// Keys present with a usable date are upserted; keys present with null/"" are
// deleted. Keys NOT in the payload are left alone, so a re-import can revise one
// milestone without wiping the rest.
if ($method === 'PUT') {
    try {
        $body  = json_decode(file_get_contents('php://input'), true) ?? [];
        $dates = $body['dates'] ?? $body['importantDates'] ?? null;

        if (!is_array($dates)) {
            http_response_code(400);
            echo json_encode(['error' => 'dates must be an object or array']);
            exit;
        }

        // Normalize both accepted shapes into [key => ['date','label','notes']].
        $rows = [];
        foreach ($dates as $k => $v) {
            if (is_array($v)) {
                $key = trim((string) ($v['key'] ?? $v['dateKey'] ?? (is_string($k) ? $k : '')));
                $row = [
                    'date'  => normalizeProjectDate($v['date'] ?? $v['dateValue'] ?? null),
                    'label' => $v['label'] ?? null,
                    'notes' => $v['notes'] ?? null,
                ];
            } else {
                $key = trim((string) $k);
                $row = ['date' => normalizeProjectDate($v), 'label' => null, 'notes' => null];
            }
            if ($key === '') continue;
            $rows[mb_substr($key, 0, 50)] = $row;
        }

        $exists = $pdo->prepare('SELECT 1 FROM Projects WHERE projectID = ?');
        $exists->execute([$projectId]);
        if (!$exists->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }

        $upsert = $pdo->prepare(
            'INSERT INTO ProjectDates (projectID, dateKey, label, dateValue, anchor, notes, sortOrder)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               label     = VALUES(label),
               dateValue = VALUES(dateValue),
               notes     = VALUES(notes),
               sortOrder = VALUES(sortOrder)'
        );
        $remove = $pdo->prepare('DELETE FROM ProjectDates WHERE projectID = ? AND dateKey = ?');

        // The `patreon_live` milestone and Projects.patreonReleaseDate are the same
        // fact: the day the product goes live on Patreon. So writing the milestone
        // writes the column too, and an import that only revises dates still lands
        // the Patreon release date on the project.
        //
        // ONE WAY, deliberately. The milestone is import-fed and the column is what
        // the form edits, so this keeps an import authoritative without a form save
        // silently rewriting the imported launch plan. The Etsy date has no
        // milestone at all -- the skills are explicit that the launch date is the
        // project's own field and must not be repeated in importantDates.
        $syncPatreonColumn = function (?string $date) use ($pdo, $projectId): void {
            $pdo->prepare('UPDATE Projects SET patreonReleaseDate = ? WHERE projectID = ?')
                ->execute([$date, $projectId]);
        };

        $saved = 0;
        $cleared = 0;
        foreach ($rows as $key => $row) {
            if ($row['date'] === null) {
                $remove->execute([$projectId, $key]);
                if ($key === 'patreon_live') { $syncPatreonColumn(null); }
                $cleared++;
                continue;
            }
            $notes = trim((string) ($row['notes'] ?? ''));
            $upsert->execute([
                $projectId,
                $key,
                projectDateLabel($key, $row['label']),
                $row['date'],
                // Which release date this milestone hangs off (sql/030). Set on
                // INSERT only — an existing row keeps the anchor it has, which
                // is the same rule captureDateOffsets() follows.
                projectDateAnchor($key),
                $notes === '' ? null : mb_substr($notes, 0, 255),
                projectDateSortOrder($key),
            ]);
            if ($key === 'patreon_live') { $syncPatreonColumn($row['date']); }
            $saved++;
        }

        // ── Capture the launch formula ──────────────────────────────────────
        //
        // Measure every milestone's gap from its anchor and store it (sql/030),
        // so a later reschedule can re-derive the plan instead of stranding it.
        // Run AFTER the loop, not inside it: `patreon_live` writes
        // Projects.patreonReleaseDate as it goes, and the Patreon-anchored rows
        // must be measured against the date this import actually landed.
        //
        // It re-measures EVERY row of the project, not just the ones sent, which
        // is also how rows written before sql/030 pick up their offsets — the
        // dates on file are still the ones the skill built, so measuring them
        // now records the real formula rather than a guess.
        captureDateOffsets($pdo, $projectId);

        $stmt = $pdo->prepare(
            'SELECT dateID, projectID, dateKey, label, dateValue, anchor, offsetDays, notes, sortOrder
             FROM ProjectDates
             WHERE projectID = ?
             ORDER BY sortOrder ASC, dateValue ASC, dateID ASC'
        );
        $stmt->execute([$projectId]);
        $dates = $stmt->fetchAll();
        // A Coming Soon post already scheduled follows its email's date
        // (lib/launch-posts.php). Never throws; nothing scheduled = one query.
        $launch = launchPostsMove($pdo, $projectId);
        echo json_encode(['saved' => $saved, 'cleared' => $cleared, 'dates' => $dates,
                          'launchPosts' => ['moved' => $launch['moved'], 'warnings' => $launch['warnings']]]);
    } catch (PDOException $e) {
        http_response_code(500);
        // Same trap as api/details.php: this writes the columns sql/030 adds,
        // so the commonest failure here is new code on an old schema — and
        // errorDetail() hides the real message on the live host.
        echo json_encode([
            'error'  => schemaProjectDatesHint($pdo) ?? 'Failed to save important dates',
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

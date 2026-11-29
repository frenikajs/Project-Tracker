<?php
// ============================================================
// Pinterest pins — the project's pins, for the form's Pinterest card (sql/061).
//
// GET  ?projectId=   → { available, pins: [{title, description, date, time, board, link, isIdea}] }
//                      in date order; `date` = the Etsy release + offsetDays
//                      (so a slipped release moves every pin), else the date
//                      as imported.
// PUT  ?projectId=   → body { items: [...] }: Content Calendar items, as the
//                      bundle's content_calendar section or the form's Import
//                      Content button sends them. Only the Pinterest entries
//                      are kept, and they REPLACE the project's pins. A body
//                      with no Pinterest entries changes nothing.
//
// The pins are written by the puzzle skill into Content Calendar.json (the
// dated Pinterest posts and the pin-ideas bank): `pin_title` is the title,
// `caption` the description, `date` / `time` when to schedule it, the board is
// named in `steps` ("board: 'Printable Puzzle Games'"), `optional` marks an
// idea-bank pin.
// ============================================================
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';      // schemaHasTable()
require_once __DIR__ . '/../lib/copy-links.php';  // copyDate()

header('Content-Type: application/json');

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

if (!schemaHasTable($pdo, 'ProjectPins')) {
    if ($method === 'GET') {
        echo json_encode(['available' => false, 'reason' => 'Run sql/061_project_pins.sql (Diagnostics > Database).', 'pins' => []]);
    } else {
        http_response_code(409);
        echo json_encode(['error' => 'The ProjectPins table is missing - run sql/061_project_pins.sql (Diagnostics > Database).']);
    }
    exit;
}

/** The project's Etsy release date (Y-m-d) or null. */
function pinsReleaseDate(PDO $pdo, int $projectId): ?string {
    $s = $pdo->prepare('SELECT releaseDate FROM Projects WHERE projectID = ?');
    $s->execute([$projectId]);
    $d = $s->fetchColumn();
    return $d ? substr((string) $d, 0, 10) : null;
}

/** The board an entry names in its steps or notes ("board: 'Game Night Ideas'"), or null. */
function pinBoardFrom(array $item): ?string {
    $text = implode("\n", array_merge(
        array_map('strval', is_array($item['steps'] ?? null) ? $item['steps'] : []),
        [(string) ($item['notes'] ?? '')]
    ));
    if (preg_match('/board\s*[:=]\s*["\'\x{2018}\x{201C}]([^"\'\x{2019}\x{201D}\n]{2,150})["\'\x{2019}\x{201D}]/iu', $text, $m)) return trim($m[1]);
    if (preg_match('/board\s*[:=]\s*([^.\n,;]{2,150})/iu', $text, $m)) return trim($m[1], " \t*_'\"");
    return null;
}

// ── GET ────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    try {
        $release = pinsReleaseDate($pdo, $projectId);
        $stmt = $pdo->prepare('SELECT * FROM ProjectPins WHERE projectID = ? ORDER BY sortOrder, pinID');
        $stmt->execute([$projectId]);
        $pins = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $date = $r['pinDate'] ? substr((string) $r['pinDate'], 0, 10) : null;
            if ($release && $r['offsetDays'] !== null) {
                $date = (new DateTimeImmutable($release))->modify(((int) $r['offsetDays'] >= 0 ? '+' : '') . (int) $r['offsetDays'] . ' days')->format('Y-m-d');
            }
            $pins[] = [
                // The Done mark's key (api/copy-done.php): pins are replaced on
                // re-import, so their ids change; an unchanged pin keeps this.
                'key'         => sha1($r['title'] . "\n" . $r['description']),
                'title'       => (string) $r['title'],
                'description' => (string) $r['description'],
                'date'        => $date,
                'time'        => $r['pinTime'],
                'board'       => $r['board'],
                'link'        => $r['link'],
                'isIdea'      => (bool) $r['isIdea'],
            ];
        }
        // Date order (undated last); the import order breaks ties.
        usort($pins, fn($a, $b) => [$a['date'] === null, $a['date']] <=> [$b['date'] === null, $b['date']]);
        echo json_encode(['available' => true, 'pins' => $pins]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load pins', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── PUT (an import) ─────────────────────────────────────────────────────────
if ($method === 'PUT' || $method === 'POST') {
    $body  = json_decode(file_get_contents('php://input'), true) ?? [];
    $items = $body['items'] ?? null;
    if (!is_array($items)) {
        http_response_code(400);
        echo json_encode(['error' => 'items must be an array of Content Calendar entries']);
        exit;
    }

    $pins = [];
    $warnings = [];
    foreach ($items as $i => $item) {
        if (!is_array($item) || strcasecmp(trim((string) ($item['platform'] ?? '')), 'Pinterest') !== 0) continue;
        $title = trim((string) ($item['pin_title'] ?? ''));
        $desc  = trim((string) ($item['caption'] ?? ''));
        if ($title === '' || $desc === '') {
            $warnings[] = 'a Pinterest entry ("' . mb_substr((string) ($item['title'] ?? '#' . ($i + 1)), 0, 60) . '") was skipped: it needs a pin_title and a caption';
            continue;
        }
        $link = trim((string) ($item['link'] ?? ''));
        $pins[] = [
            'title'  => mb_substr($title, 0, 255),
            'desc'   => mb_substr($desc, 0, 5000),
            'date'   => copyDate($item['date'] ?? ''),
            'time'   => ($t = trim((string) ($item['time'] ?? ''))) !== '' ? mb_substr($t, 0, 30) : null,
            'board'  => ($b = pinBoardFrom($item)) !== null ? mb_substr($b, 0, 150) : null,
            'link'   => preg_match('#^https?://#i', $link) ? mb_substr($link, 0, 1000) : null,
            'isIdea' => !empty($item['optional']) && $item['optional'] !== 'false' ? 1 : 0,
        ];
    }
    if (!$pins) {
        echo json_encode(['ok' => true, 'saved' => 0, 'warnings' => $warnings]);
        exit;
    }

    try {
        $exists = $pdo->prepare('SELECT 1 FROM Projects WHERE projectID = ?');
        $exists->execute([$projectId]);
        if (!$exists->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }
        $release = pinsReleaseDate($pdo, $projectId);

        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM ProjectPins WHERE projectID = ?')->execute([$projectId]);
        $ins = $pdo->prepare(
            'INSERT INTO ProjectPins (projectID, title, description, pinDate, offsetDays, pinTime, board, link, isIdea, sortOrder)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($pins as $n => $p) {
            $offset = null;
            if ($release && $p['date']) {
                $offset = (int) (new DateTimeImmutable($release))->diff(new DateTimeImmutable($p['date']))->format('%r%a');
            }
            $ins->execute([$projectId, $p['title'], $p['desc'], $p['date'], $offset, $p['time'], $p['board'], $p['link'], $p['isIdea'], $n]);
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'saved' => count($pins), 'warnings' => $warnings]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save pins', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

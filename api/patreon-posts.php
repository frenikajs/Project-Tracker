<?php
// ============================================================
// Patreon posts — the copy for a project's Patreon posts (sql/058).
//
// GET  ?projectId=   → { available, posts: [{postKey, label, title, body, date, dateKey}] }
//                      in posting order. `date` comes from the ProjectDates
//                      milestone named by dateKey (so a rescheduled plan moves
//                      the post), else the post's own fallback date.
//                      {puzzle_preview_link} (the vault's preview page) and {etsy_link} in the body are
//                      filled in from the SAVED puzzle code and slug.
// PUT  ?projectId=   → body { posts: [...] } from the bundle import
//                      (importOne() in js/main.js). Each post is upserted by
//                      its key; posts not in the payload are left alone.
//
// The puzzle skill writes six per elimination puzzle (coming_soon, sneak_peek,
// sale, free_tier, hint_drop, review). Any other key is stored too, labelled
// from its name.
// ============================================================
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/copy-links.php';         // copyLinkMap(), copyDate()
require_once __DIR__ . '/../lib/schema.php';            // schemaHasTable()

header('Content-Type: application/json');

// The post types the skill writes: display label, the milestone each one
// publishes on, and the posting order. The milestones are in
// config/project-dates.php, so a reschedule moves them.
// `audience` is who the post is shown to on Patreon, printed on the card so the
// right visibility gets picked when it is scheduled.
const PATREON_POST_TYPES = [
    'coming_soon' => ['label' => 'Coming Soon', 'dateKey' => 'patreon_coming_soon', 'sortOrder' => 10, 'audience' => 'Public'],
    'sneak_peek'  => ['label' => 'Sneak Peek',  'dateKey' => 'patreon_sneak_peek',  'sortOrder' => 20, 'audience' => 'Public'],
    'sale'        => ['label' => 'Sale',        'dateKey' => 'patreon_live',        'sortOrder' => 30, 'audience' => 'Mystery Vault (attach the files)'],
    'free_tier'   => ['label' => 'Free Tier',   'dateKey' => 'patreon_free_tier',   'sortOrder' => 35, 'audience' => 'Free members + public'],
    'hint_drop'   => ['label' => 'Hint Drop',   'dateKey' => 'patreon_hint_drop',   'sortOrder' => 38, 'audience' => 'Mystery Vault'],
    'review'      => ['label' => 'Review',      'dateKey' => 'patreon_review',      'sortOrder' => 40, 'audience' => 'Public'],
];

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

/** Normalise a post key: lowercase, `-`/space → `_`. "Coming Soon" → coming_soon. */
function patreonPostKey($raw): string
{
    $key = strtolower(trim((string) $raw));
    $key = preg_replace('/[^a-z0-9]+/', '_', $key);
    $key = trim($key, '_');
    $aliases = ['comingsoon' => 'coming_soon', 'sneakpeek' => 'sneak_peek', 'available_now' => 'sale',
                'sales' => 'sale', 'release' => 'sale', 'reviews' => 'review',
                'free' => 'free_tier', 'freetier' => 'free_tier', 'hint' => 'hint_drop', 'hintdrop' => 'hint_drop'];
    return substr($aliases[$key] ?? $key, 0, 30);
}

if (!schemaHasTable($pdo, 'ProjectPatreonPosts')) {
    if ($method === 'GET') {
        echo json_encode(['available' => false, 'reason' => 'Run sql/058_patreon_posts.sql (Diagnostics > Database).', 'posts' => []]);
    } else {
        http_response_code(409);
        echo json_encode(['error' => 'The ProjectPatreonPosts table is missing - run sql/058_patreon_posts.sql (Diagnostics > Database).']);
    }
    exit;
}

// ── GET ────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    try {
        $stmt = $pdo->prepare(
            'SELECT pp.postKey, pp.title, pp.body, pp.dateKey, pp.postDate, pp.sortOrder,
                    pd.dateValue AS milestoneDate
               FROM ProjectPatreonPosts pp
               LEFT JOIN ProjectDates pd ON pd.projectID = pp.projectID AND pd.dateKey = pp.dateKey
              WHERE pp.projectID = ?
              ORDER BY pp.sortOrder ASC, pp.postID ASC'
        );
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // The vault link is tagged as a Patreon visit (lib/copy-links.php).
        $links = copyLinkMap($pdo, $projectId, 'patreon');

        $posts = array_map(function ($r) use ($links) {
            $body = strtr((string) $r['body'], $links);
            $key = (string) $r['postKey'];
            return [
                'postKey' => $key,
                'label'   => PATREON_POST_TYPES[$key]['label'] ?? ucwords(str_replace('_', ' ', $key)),
                'audience'=> PATREON_POST_TYPES[$key]['audience'] ?? null,
                'title'   => (string) $r['title'],
                'body'    => $body,
                'dateKey' => $r['dateKey'],
                'date'    => $r['milestoneDate'] ?: $r['postDate'],
            ];
        }, $rows);

        echo json_encode(['available' => true, 'posts' => $posts]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load Patreon posts', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── PUT (the bundle import) ─────────────────────────────────────────────────
if ($method === 'PUT' || $method === 'POST') {
    $body  = json_decode(file_get_contents('php://input'), true) ?? [];
    $posts = $body['posts'] ?? null;
    if (!is_array($posts) || $posts === []) {
        http_response_code(400);
        echo json_encode(['error' => 'posts must be a non-empty array']);
        exit;
    }
    // Also accept an object keyed by post type: { "coming_soon": {...}, ... }.
    if (array_keys($posts) !== range(0, count($posts) - 1)) {
        $list = [];
        foreach ($posts as $k => $v) { if (is_array($v)) $list[] = ['type' => $k] + $v; }
        $posts = $list;
    }

    $saved = 0;
    $warnings = [];
    try {
        $exists = $pdo->prepare('SELECT 1 FROM Projects WHERE projectID = ?');
        $exists->execute([$projectId]);
        if (!$exists->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }

        $up = $pdo->prepare(
            'INSERT INTO ProjectPatreonPosts (projectID, postKey, title, body, dateKey, postDate, sortOrder)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body), dateKey = VALUES(dateKey),
                                     postDate = VALUES(postDate), sortOrder = VALUES(sortOrder)'
        );
        $pdo->beginTransaction();
        foreach ($posts as $i => $post) {
            if (!is_array($post)) { $warnings[] = "post #" . ($i + 1) . " is not an object"; continue; }
            $key   = patreonPostKey($post['type'] ?? $post['key'] ?? $post['postKey'] ?? '');
            $title = trim((string) ($post['title'] ?? ''));
            $text  = trim((string) ($post['body'] ?? $post['content'] ?? ''));
            if ($key === '' || $title === '' || $text === '') {
                $warnings[] = 'post #' . ($i + 1) . ' skipped (needs type, title and body)';
                continue;
            }
            $known   = PATREON_POST_TYPES[$key] ?? null;
            $dateKey = trim((string) ($post['dateKey'] ?? '')) ?: ($known['dateKey'] ?? null);
            $up->execute([
                $projectId, $key, mb_substr($title, 0, 255), mb_substr($text, 0, 20000),
                $dateKey !== null ? substr($dateKey, 0, 50) : null,
                copyDate($post['date'] ?? ''),
                $known['sortOrder'] ?? (100 + $i),
            ]);
            $saved++;
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'saved' => $saved, 'warnings' => $warnings]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save Patreon posts', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

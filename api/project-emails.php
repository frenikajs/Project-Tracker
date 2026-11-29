<?php
// ============================================================
// Launch emails — the copy for a project's emails to the list (sql/059).
//
// GET  ?projectId=   → { available, emails: [{emailKey, label, subject, preview, body, date, dateKey}] }
//                      in send order. `date` comes from the ProjectDates
//                      milestone named by dateKey (so a rescheduled plan moves
//                      the email), else the email's own fallback date.
//                      {puzzle_preview_link} / {etsy_link} are filled in from the
//                      SAVED puzzle code and slug (lib/copy-links.php).
// PUT  ?projectId=   → body { emails: [...] } from the bundle import
//                      (importOne() in js/main.js). Each email is upserted by
//                      its key; emails not in the payload are left alone.
//
// The puzzle skill writes two per elimination puzzle: teaser (the day before
// the Patreon drop) and launch (the Etsy release day). Same shape as
// api/patreon-posts.php.
// ============================================================
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/copy-links.php';   // copyLinkMap(), copyDate()
require_once __DIR__ . '/../lib/schema.php';       // schemaHasTable()

header('Content-Type: application/json');

const PROJECT_EMAIL_TYPES = [
    'teaser' => ['label' => 'Teaser', 'dateKey' => 'email_coming_soon',   'sortOrder' => 10],
    'launch' => ['label' => 'Launch', 'dateKey' => 'email_available_now', 'sortOrder' => 20],
];

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

/** "Coming Soon" / "teaser-email" → teaser; "available_now" → launch. */
function projectEmailKey($raw): string
{
    $key = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $raw))), '_');
    $key = preg_replace('/_email$/', '', $key);
    $aliases = ['coming_soon' => 'teaser', 'email_coming_soon' => 'teaser', 'tease' => 'teaser',
                'available_now' => 'launch', 'email_available_now' => 'launch', 'release' => 'launch'];
    return substr($aliases[$key] ?? $key, 0, 30);
}

if (!schemaHasTable($pdo, 'ProjectEmails')) {
    if ($method === 'GET') {
        echo json_encode(['available' => false, 'reason' => 'Run sql/059_project_emails.sql (Diagnostics > Database).', 'emails' => []]);
    } else {
        http_response_code(409);
        echo json_encode(['error' => 'The ProjectEmails table is missing - run sql/059_project_emails.sql (Diagnostics > Database).']);
    }
    exit;
}

// ── GET ────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    try {
        $stmt = $pdo->prepare(
            'SELECT e.emailKey, e.subject, e.preview, e.body, e.dateKey, e.sendDate,
                    pd.dateValue AS milestoneDate
               FROM ProjectEmails e
               LEFT JOIN ProjectDates pd ON pd.projectID = e.projectID AND pd.dateKey = e.dateKey
              WHERE e.projectID = ?
              ORDER BY e.sortOrder ASC, e.emailID ASC'
        );
        $stmt->execute([$projectId]);
        $links = copyLinkMap($pdo, $projectId, 'email');

        $emails = array_map(function ($r) use ($links) {
            $key = (string) $r['emailKey'];
            return [
                'emailKey' => $key,
                'label'    => PROJECT_EMAIL_TYPES[$key]['label'] ?? ucwords(str_replace('_', ' ', $key)),
                'subject'  => strtr((string) $r['subject'], $links),
                'preview'  => strtr((string) ($r['preview'] ?? ''), $links),
                'body'     => strtr((string) $r['body'], $links),
                'dateKey'  => $r['dateKey'],
                'date'     => $r['milestoneDate'] ?: $r['sendDate'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        echo json_encode(['available' => true, 'emails' => $emails]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load emails', 'detail' => errorDetail($e)]);
    }
    exit;
}

// ── PUT (the bundle import) ─────────────────────────────────────────────────
if ($method === 'PUT' || $method === 'POST') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $emails = $body['emails'] ?? null;
    if (!is_array($emails) || $emails === []) {
        http_response_code(400);
        echo json_encode(['error' => 'emails must be a non-empty array']);
        exit;
    }
    if (array_keys($emails) !== range(0, count($emails) - 1)) {   // { "teaser": {...}, ... }
        $list = [];
        foreach ($emails as $k => $v) { if (is_array($v)) $list[] = ['type' => $k] + $v; }
        $emails = $list;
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
            'INSERT INTO ProjectEmails (projectID, emailKey, subject, preview, body, dateKey, sendDate, sortOrder)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE subject = VALUES(subject), preview = VALUES(preview), body = VALUES(body),
                                     dateKey = VALUES(dateKey), sendDate = VALUES(sendDate), sortOrder = VALUES(sortOrder)'
        );
        $pdo->beginTransaction();
        foreach ($emails as $i => $email) {
            if (!is_array($email)) { $warnings[] = 'email #' . ($i + 1) . ' is not an object'; continue; }
            $key     = projectEmailKey($email['type'] ?? $email['key'] ?? $email['emailKey'] ?? '');
            $subject = trim((string) ($email['subject'] ?? ''));
            $text    = trim((string) ($email['body'] ?? ''));
            if ($key === '' || $subject === '' || $text === '') {
                $warnings[] = 'email #' . ($i + 1) . ' skipped (needs type, subject and body)';
                continue;
            }
            $preview = trim((string) ($email['preview'] ?? ''));
            $known   = PROJECT_EMAIL_TYPES[$key] ?? null;
            $dateKey = trim((string) ($email['dateKey'] ?? '')) ?: ($known['dateKey'] ?? null);
            $up->execute([
                $projectId, $key, mb_substr($subject, 0, 255),
                $preview !== '' ? mb_substr($preview, 0, 255) : null,
                mb_substr($text, 0, 20000),
                $dateKey !== null ? substr($dateKey, 0, 50) : null,
                copyDate($email['date'] ?? ''),
                $known['sortOrder'] ?? (100 + $i),
            ]);
            $saved++;
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'saved' => $saved, 'warnings' => $warnings]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save emails', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

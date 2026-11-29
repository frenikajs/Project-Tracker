<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';
require_once __DIR__ . '/../lib/outbound.php';   // outboundExec() — cap, cool-down, cache

header('Content-Type: application/json');

// ── /api/project-prompts ──────────────────────────────────────────────────────
// The Content Generator's prompts flagged "Send to projects", shown in the
// project form's Marketing card with {project_name} replaced by this project's
// name, ready to copy.
//
// GET  ?projectId=          → { prompts: [{id, action, text, done}] }
// POST {projectId, promptId, done}  → mark one done (hidden from this project)
//                                     or bring it back.
//
// The prompts are read over HTTP from the Content app's token-authenticated
// `projectprompts` action — the same host and token as api/content-sync.php,
// so nothing new needs configuring. The URL is $content_prompts_api_url when
// config/db.php sets it, otherwise $content_api_url with its action swapped.
// Only the done marks are stored here (ProjectPromptsDone, sql/045).
//
// Best-effort on read: a Content app that can't be reached answers 502 with
// the reason, and the form shows that in place of the list.

$method = $_SERVER['REQUEST_METHOD'];

/** The Content app's prompt feed URL, derived from the import URL by default. */
function projectPromptsFeedUrl(): string {
    global $content_prompts_api_url, $content_api_url;
    if (!empty($content_prompts_api_url)) {
        return (string) $content_prompts_api_url;
    }
    $base = (string) ($content_api_url ?? '');
    if ($base === '') {
        return '';
    }
    if (preg_match('/([?&])action=[^&]*/', $base)) {
        return preg_replace('/([?&])action=[^&]*/', '$1action=projectprompts', $base, 1);
    }
    return $base . (strpos($base, '?') === false ? '?' : '&') . 'action=projectprompts';
}

/** Fetch the flagged prompts. Returns [prompts, errorMessage|null]. */
function fetchProjectPrompts(): array {
    global $content_api_token;
    $url = projectPromptsFeedUrl();
    if ($url === '' || !$content_api_token || $content_api_token === 'CHANGE_ME_API_TOKEN') {
        return [[], 'Content API URL/token not configured in config/db.php'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => ['X-Api-Token: ' . $content_api_token, 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 10,
    ]);
    // Read on every form load: short, cached, skipped while the app struggles.
    [$body, $error, $status] = outboundExec($ch, $url, OUTBOUND_DECORATE);
    curl_close($ch);

    if ($body === false) {
        return [[], 'Content app unreachable: ' . $error];
    }
    $data = json_decode((string) $body, true);
    if ($status !== 200 || !is_array($data) || !isset($data['prompts']) || !is_array($data['prompts'])) {
        $reason = is_array($data) && isset($data['error']) ? (string) $data['error'] : "HTTP {$status}";
        return [[], 'Content app: ' . $reason];
    }
    return [$data['prompts'], null];
}

/** Replace {project_name} (any case, inner spaces allowed) with the name. */
function fillProjectPrompt(string $text, string $projectName): string {
    return preg_replace_callback(
        '/\{\s*project[_ ]?name\s*\}/i',
        static fn() => $projectName,
        $text
    );
}

if ($method === 'GET') {
    $projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
    if ($projectId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'projectId is required']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
        $stmt->execute([$projectId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            http_response_code(404);
            echo json_encode(['error' => 'Unknown project']);
            exit;
        }

        // A database that hasn't run sql/045 still lists the prompts; it just
        // can't remember a Done, and says so.
        $doneIds   = [];
        $canMark   = schemaHasTable($pdo, 'ProjectPromptsDone');
        if ($canMark) {
            $d = $pdo->prepare('SELECT promptID FROM ProjectPromptsDone WHERE projectID = ?');
            $d->execute([$projectId]);
            $doneIds = array_map('intval', $d->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to read the project', 'detail' => errorDetail($e)]);
        exit;
    }

    [$prompts, $error] = fetchProjectPrompts();
    if ($error !== null) {
        http_response_code(502);
        echo json_encode(['error' => $error]);
        exit;
    }

    $out = [];
    foreach ($prompts as $p) {
        $id = (int) ($p['id'] ?? 0);
        if ($id <= 0) continue;
        $out[] = [
            'id'     => $id,
            'action' => (string) ($p['action'] ?? ''),
            'text'   => fillProjectPrompt((string) ($p['prompt'] ?? ''), (string) $name),
            'done'   => in_array($id, $doneIds, true),
        ];
    }
    echo json_encode(['prompts' => $out, 'canMarkDone' => $canMark]);
    exit;
}

if ($method === 'POST') {
    $body      = json_decode(file_get_contents('php://input'), true) ?? [];
    $projectId = (int) ($body['projectId'] ?? 0);
    $promptId  = (int) ($body['promptId'] ?? 0);
    $done      = !empty($body['done']);
    if ($projectId <= 0 || $promptId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'projectId and promptId are required']);
        exit;
    }

    try {
        if (!schemaHasTable($pdo, 'ProjectPromptsDone')) {
            http_response_code(409);
            echo json_encode(['error' => 'Run sql/045 (Diagnostics > Database) before marking prompts done.']);
            exit;
        }
        if ($done) {
            $pdo->prepare('INSERT IGNORE INTO ProjectPromptsDone (projectID, promptID) VALUES (?, ?)')
                ->execute([$projectId, $promptId]);
        } else {
            $pdo->prepare('DELETE FROM ProjectPromptsDone WHERE projectID = ? AND promptID = ?')
                ->execute([$projectId, $promptId]);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update the prompt', 'detail' => errorDetail($e)]);
        exit;
    }
    echo json_encode(['ok' => true, 'done' => $done]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

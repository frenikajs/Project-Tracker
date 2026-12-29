<?php
// ============================================================================
// /api/ideas.php — the Idea Board (session-authed, for ideas.php).
//
//   GET    /api/ideas.php                 every idea plus the pick lists
//   GET    /api/ideas.php?id=7            one idea
//   POST   /api/ideas.php                 add one
//   PUT    /api/ideas.php?id=7            change the fields sent
//   POST   /api/ideas.php?id=7&action=use      { projectID? }  off the board
//   POST   /api/ideas.php?id=7&action=reopen   back on the board, in Ready
//   DELETE /api/ideas.php?id=7            remove it
//
// Fields: title, notes, category, stage, productType, channelID, season.
// Claude reaches the same rows through mcp.php (get_ideas, add_ideas,
// update_idea); every rule is in lib/ideas.php.
// ============================================================================

require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ideas.php';
require_once __DIR__ . '/../lib/release-plan.php';   // releasePlanKindFor()

header('Content-Type: application/json');

function ideasSend(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// A writer's answer, with the HTTP status its refusal deserves.
function ideasSendResult(array $r, int $okStatus = 200): void {
    if ($r['ok']) ideasSend($r, $okStatus);
    ideasSend($r, !empty($r['notFound']) ? 404 : (!empty($r['duplicate']) ? 409 : 422));
}

// What the form's selects and the create-project dialog need. Types carry
// their defaults so the dialog can fill the product line and the stores.
function ideasPickLists(PDO $pdo): array {
    $types = [];
    foreach (registryProductTypes($pdo) as $t) {
        if ($t['isGroup']) continue;
        $types[] = ['typeName' => $t['typeName'], 'parentName' => $t['parentName'],
                    'kind' => releasePlanKindFor($t['typeName'], $t['parentName']),
                    'defaultChannelID' => isset($t['defaultChannelID']) ? (int)$t['defaultChannelID'] : null,
                    'defaultPlatforms' => $t['defaultPlatforms']];
    }
    return [
        'categories'  => IDEA_CATEGORIES,
        'stages'      => IDEA_STAGES,
        'types'       => $types,
        'channels'    => array_values(array_map(
            fn($c) => ['channelID' => (int)$c['channelID'], 'name' => $c['name'], 'brand' => $c['brandName']],
            registryChannels($pdo, true))),
        'platforms'   => array_map(fn($p) => ['platformID' => (int)$p['platformID'], 'slug' => $p['slug']], registryPlatforms($pdo)),
        'seasons'     => seasonOptions($pdo),
    ];
}

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;
$body   = json_decode(file_get_contents('php://input'), true);
$body   = is_array($body) ? $body : [];

try {
    if (!ideasReady($pdo)) ideasSend(['error' => ideasSchemaHint()], 409);

    if ($method === 'GET') {
        if ($id === null) ideasSend(['ideas' => ideasAll($pdo), 'lists' => ideasPickLists($pdo)]);
        $idea = ideaById($pdo, $id);
        $idea ? ideasSend(['idea' => $idea]) : ideasSend(['error' => 'That idea no longer exists.'], 404);
    }
    if ($method === 'POST' && $id === null) ideasSendResult(ideaSave($pdo, null, $body), 201);
    if ($id === null) ideasSend(['error' => 'An idea id is required.'], 400);

    if ($method === 'POST') {
        $action = $_GET['action'] ?? '';
        if ($action === 'use')    ideasSendResult(ideaMarkUsed($pdo, $id, empty($body['projectID']) ? null : (int)$body['projectID']));
        if ($action === 'reopen') ideasSendResult(ideaReopen($pdo, $id));
        ideasSend(['error' => 'Unknown action.'], 400);
    }
    if ($method === 'PUT')    ideasSendResult(ideaSave($pdo, $id, $body));
    if ($method === 'DELETE') ideasSendResult(ideaDelete($pdo, $id));
    ideasSend(['error' => 'Method not allowed'], 405);
} catch (PDOException $e) {
    ideasSend(['error' => 'The ideas could not be read or saved.', 'detail' => errorDetail($e)], 500);
}

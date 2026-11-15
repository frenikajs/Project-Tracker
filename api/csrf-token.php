<?php
// GET /api/csrf-token.php — this session's CSRF token.
//
// js/csrf.js asks for it when a write comes back `csrfExpired`: the page was
// loaded before the session it now rides on (signed in again in another tab,
// or through the connector's consent screen), so the token in its <meta> tag
// is the old session's. Safe as a GET: another site can make the request but
// can never read the answer.
//
// Not requireAuth(), because creating a missing token WRITES the session and
// requireAuth() releases it first. Deliberately needs no database, so it still
// answers while the database is struggling.
require_once __DIR__ . '/../config/auth_check.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
if (empty($_SESSION['authenticated'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}
echo json_encode(['token' => csrfToken()]);

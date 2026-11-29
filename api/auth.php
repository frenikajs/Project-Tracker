<?php
require_once __DIR__ . '/../config/auth_check.php';
require_once __DIR__ . '/../lib/login-throttle.php';
require_once __DIR__ . '/../lib/app-password.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// ── POST /api/auth/login ──────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'login') {
    // No session yet, so no CSRF token to check — but a login form posted
    // from somebody else's site is still refused.
    requireSameOrigin();
    if (loginThrottled()) {
        loginThrottleRespondJson();
    }

    $body     = json_decode(file_get_contents('php://input'), true) ?? [];
    $password = trim($body['password'] ?? '');

    // The owner-set password (lib/app-password.php), stored only as a hash
    // in AppSettings; `abc123` until the owner changes it.
    if (appPasswordVerify($password)) {
        // New session id on privilege change — otherwise an id planted before
        // login (session fixation) would come out the other side authenticated.
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        csrfRotate();
        loginRecordSuccess('login');
        echo json_encode(['success' => true]);
    } else {
        loginRecordFailure('login');
        usleep(400000);   // a small, constant brake on password guessing
        http_response_code(401);
        echo json_encode(['error' => 'Incorrect password']);
    }
    exit;
}

// ── GET /api/auth.php?action=status — has a password been set? ──────────────
if ($method === 'GET' && $action === 'status') {
    requireAuth();
    $storage = appPasswordStorage();
    echo json_encode([
        'storedIn'    => $storage['where'],       // 'database' | 'unknown'
        'algorithm'   => $storage['algorithm'],   // e.g. 'bcrypt'; never the hash itself
        'isDefault'   => $storage['isDefault'],   // still the abc123 default
        'changedAt'   => $storage['changedAt'],
        'minLength'   => APP_PASSWORD_MIN,
        'maxAttempts' => LOGIN_MAX_ATTEMPTS,
        'lockMinutes' => intdiv(LOGIN_WINDOW, 60),
        'history'     => loginHistory(5),        // null until sql/054 has run
    ]);
    exit;
}

// ── POST /api/auth.php?action=change — set a new password ───────────────────
// Needs the CURRENT password as well as the session, so a left-open tab is not
// enough to take the app over. Wrong guesses count against the login throttle.
if ($method === 'POST' && $action === 'change') {
    requireAuth();   // session + Origin + CSRF token
    if (loginThrottled()) {
        loginThrottleRespondJson();
    }
    $body    = json_decode(file_get_contents('php://input'), true) ?? [];
    $current = (string)($body['currentPassword'] ?? '');
    $new     = (string)($body['newPassword'] ?? '');

    if (!appPasswordVerify($current)) {
        loginRecordFailure('change');
        usleep(400000);
        http_response_code(403);
        echo json_encode(['error' => 'Current password is incorrect.']);
        exit;
    }
    $err = appPasswordSet($new);
    if ($err !== null) {
        http_response_code(strpos($err, 'Could not save') === 0 ? 500 : 400);
        echo json_encode(['error' => $err]);
        exit;
    }
    loginRecordSuccess('change');
    echo json_encode(['success' => true]);
    exit;
}

// ── POST /api/auth/logout ─────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'logout') {
    requireSameOrigin();
    requireCsrfToken();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Not found']);

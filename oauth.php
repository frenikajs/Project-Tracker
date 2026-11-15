<?php
// ============================================================
// Project Tracker — OAuth 2.1 front controller: one file, five operations,
// selected by ?op=. Kept as a single file so deploying it is one upload and
// .htaccess only has to rewrite the two /.well-known/ paths.
//
//   ?op=as-metadata  →  /.well-known/oauth-authorization-server   (RFC 8414)
//   ?op=pr-metadata  →  /.well-known/oauth-protected-resource     (RFC 9728)
//   ?op=register     →  Dynamic Client Registration               (RFC 7591)
//   ?op=authorize    →  the human-facing approval screen
//   ?op=token        →  code → token, and refresh
//
// The approval screen reuses the app's own PASSWORD (lib/app-password.php, the same
// one login.html takes — see api/auth.php) and the same $_SESSION flag, so
// there is no second credential to remember and being signed in to the tracker
// is enough to approve.
// ============================================================

require_once __DIR__ . '/config/auth_check.php';   // starts the session
require_once __DIR__ . '/lib/login-throttle.php';  // shared with api/auth.php
require_once __DIR__ . '/lib/app-password.php';    // the one password check
require_once __DIR__ . '/config/db.php';           // $pdo
require_once __DIR__ . '/lib/oauth.php';

$config = require __DIR__ . '/config/mcp.php';

oauth_gc($pdo);

$base = oauth_base_url($config);
$op   = $_GET['op'] ?? '';

/** HTML-escape for the views below. */
function oh($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}


/** Per-session CSRF token for the consent form. */
function tracker_csrf_token(): string {
    if (empty($_SESSION['oauth_csrf'])) {
        $_SESSION['oauth_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['oauth_csrf'];
}

function tracker_check_csrf($presented): bool {
    return is_string($presented) && !empty($_SESSION['oauth_csrf'])
        && hash_equals($_SESSION['oauth_csrf'], $presented);
}

switch ($op) {

// ---------------------------------------------------------------------------
// Authorization Server Metadata — how the client discovers the endpoints.
// ---------------------------------------------------------------------------
case 'as-metadata':
    oauth_json([
        'issuer'                                => $base,
        'authorization_endpoint'                => $base . '/oauth.php?op=authorize',
        'token_endpoint'                        => $base . '/oauth.php?op=token',
        'registration_endpoint'                 => $base . '/oauth.php?op=register',
        'response_types_supported'              => ['code'],
        'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported'      => ['S256'],   // PKCE required
        'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic', 'none'],
        'scopes_supported'                      => [OAUTH_SCOPE_READ, OAUTH_SCOPE_WRITE],
    ]);

// ---------------------------------------------------------------------------
// Protected Resource Metadata — points the client from mcp.php back to us.
// ---------------------------------------------------------------------------
case 'pr-metadata':
    oauth_json([
        'resource'                 => $base . '/mcp.php',
        'authorization_servers'    => [$base],
        'scopes_supported'         => [OAUTH_SCOPE_READ, OAUTH_SCOPE_WRITE],
        'bearer_methods_supported' => ['header'],
    ]);

// ---------------------------------------------------------------------------
// Dynamic Client Registration. Supporting this is what makes "press Connect"
// work with nothing typed into Advanced settings.
// ---------------------------------------------------------------------------
case 'register':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        oauth_error('invalid_request', 'POST required.', 405);
    }
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) {
        oauth_error('invalid_client_metadata', 'Body must be JSON.');
    }
    $uris = $body['redirect_uris'] ?? [];
    if (!is_array($uris) || $uris === []) {
        oauth_error('invalid_redirect_uri', 'redirect_uris is required.');
    }
    foreach ($uris as $u) {
        // Only absolute https:// callbacks. http is allowed for localhost only,
        // which is what local MCP clients use during development.
        $parts   = parse_url((string)$u);
        $host    = $parts['host'] ?? '';
        $isLocal = $host === 'localhost' || $host === '127.0.0.1';
        if (($parts['scheme'] ?? '') !== 'https' && !(($parts['scheme'] ?? '') === 'http' && $isLocal)) {
            oauth_error('invalid_redirect_uri', 'redirect_uris must be https (or http on localhost).');
        }
    }
    $client = oauth_register_client($pdo, $uris, (string)($body['client_name'] ?? 'MCP client'));
    oauth_json([
        'client_id'                  => $client['client_id'],
        'client_secret'              => $client['client_secret'],
        'client_id_issued_at'        => time(),
        'client_secret_expires_at'   => 0,           // 0 = never expires
        'redirect_uris'              => array_values($uris),
        'token_endpoint_auth_method' => 'client_secret_post',
        'grant_types'                => ['authorization_code', 'refresh_token'],
        'response_types'             => ['code'],
    ], 201);

// ---------------------------------------------------------------------------
// Authorization endpoint — the only part a human ever sees.
// ---------------------------------------------------------------------------
case 'authorize':
    $client_id     = (string)($_GET['client_id'] ?? '');
    $redirect_uri  = (string)($_GET['redirect_uri'] ?? '');
    $state         = (string)($_GET['state'] ?? '');
    $challenge     = (string)($_GET['code_challenge'] ?? '');
    $method        = (string)($_GET['code_challenge_method'] ?? '');
    $response_type = (string)($_GET['response_type'] ?? '');

    $client = $client_id !== '' ? oauth_get_client($pdo, $client_id) : null;

    // Before trusting redirect_uri enough to bounce errors back to it, it must
    // belong to a registered client. Otherwise render the error here instead —
    // redirecting to an unverified URI is how open redirects happen.
    if ($client === null || !oauth_redirect_uri_allowed($client, $redirect_uri)) {
        http_response_code(400);
        oauth_render_error('Unrecognised application',
            'This connection request did not come from a registered client, or its redirect URL does not match the one it registered. Nothing was approved.');
        exit;
    }

    $bounce = function (array $params) use ($redirect_uri, $state): void {
        if ($state !== '') { $params['state'] = $state; }
        header('Location: ' . $redirect_uri . (str_contains($redirect_uri, '?') ? '&' : '?') . http_build_query($params));
        exit;
    };

    if ($response_type !== 'code') { $bounce(['error' => 'unsupported_response_type']); }
    if ($challenge === '' || $method !== 'S256') {
        $bounce(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.']);
    }

    // --- Not signed in? Ask for the password, keeping the request. ---
    $login_error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
        if (!tracker_check_csrf($_POST['csrf'] ?? null)) {
            $login_error = 'Your session expired. Please try again.';
        } elseif (loginThrottled()) {
            http_response_code(429);
            header('Retry-After: ' . LOGIN_WINDOW);
            $login_error = 'Too many attempts. Try again later.';
        } elseif (appPasswordVerify((string)($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['authenticated'] = true;
            csrfRotate();
            loginRecordSuccess('oauth');
        } else {
            loginRecordFailure('oauth');
            usleep(400000);   // a small, constant brake on password guessing
            $login_error = 'Incorrect password.';
        }
    }

    if (empty($_SESSION['authenticated'])) {
        oauth_render_consent($client, $_GET, tracker_csrf_token(), false, $login_error);
        exit;
    }

    // --- Signed in: approve or deny. ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'deny') {
        $bounce(['error' => 'access_denied']);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'approve') {
        if (!tracker_check_csrf($_POST['csrf'] ?? null)) {
            oauth_render_consent($client, $_GET, tracker_csrf_token(), true, 'Your session expired. Please try again.');
            exit;
        }
        // WRITE ACCESS IS A SEPARATE, VISIBLE DECISION on this screen — a
        // checkbox, not something the client can ask for and be granted
        // silently. It is ticked by default because the three write tools are
        // what make a decision taken in chat reach the board at all, but
        // unticking it issues a read-only token and every write tool then
        // refuses with "reconnect to grant write access".
        $allow_write = !empty($_POST['allow_write']);
        $code = oauth_issue_code($pdo, $client_id, $redirect_uri, $challenge, oauth_scope_string($allow_write));
        $bounce(['code' => $code]);
    }

    oauth_render_consent($client, $_GET, tracker_csrf_token(), true, '');
    exit;

// ---------------------------------------------------------------------------
// Token endpoint.
// ---------------------------------------------------------------------------
case 'token':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        oauth_error('invalid_request', 'POST required.', 405);
    }
    header('Cache-Control: no-store');

    // Client credentials may arrive as form fields or HTTP Basic.
    $client_id     = (string)($_POST['client_id'] ?? '');
    $client_secret = (string)($_POST['client_secret'] ?? '');
    if ($client_id === '' && !empty($_SERVER['PHP_AUTH_USER'])) {
        $client_id     = (string)$_SERVER['PHP_AUTH_USER'];
        $client_secret = (string)($_SERVER['PHP_AUTH_PW'] ?? '');
    }

    $client = $client_id !== '' ? oauth_get_client($pdo, $client_id) : null;
    if ($client === null) {
        oauth_error('invalid_client', 'Unknown client.', 401);
    }
    // A secret is optional (public clients rely on PKCE), but a WRONG one is fatal.
    if ($client_secret !== '' && !hash_equals($client['clientSecretHash'], oauth_hash($client_secret))) {
        oauth_error('invalid_client', 'Bad client secret.', 401);
    }

    $grant = (string)($_POST['grant_type'] ?? '');

    if ($grant === 'authorization_code') {
        $code     = (string)($_POST['code'] ?? '');
        $verifier = (string)($_POST['code_verifier'] ?? '');
        $redirect = (string)($_POST['redirect_uri'] ?? '');

        $row = $code !== '' ? oauth_consume_code($pdo, $code) : null;
        if ($row === null) {
            oauth_error('invalid_grant', 'Code is invalid, expired, or already used.');
        }
        if (!hash_equals($row['clientID'], $client_id)) {
            oauth_error('invalid_grant', 'Code was issued to a different client.');
        }
        if (!hash_equals($row['redirectUri'], $redirect)) {
            oauth_error('invalid_grant', 'redirect_uri does not match the authorization request.');
        }
        if ($verifier === '' || !oauth_verify_pkce($verifier, $row['codeChallenge'])) {
            oauth_error('invalid_grant', 'PKCE verification failed.');
        }
        oauth_json(oauth_issue_tokens($pdo, $client_id, $row['scope']));
    }

    if ($grant === 'refresh_token') {
        $row = oauth_consume_refresh_token($pdo, (string)($_POST['refresh_token'] ?? ''));
        if ($row === null || !hash_equals($row['clientID'], $client_id)) {
            oauth_error('invalid_grant', 'Refresh token is invalid or expired.');
        }
        oauth_json(oauth_issue_tokens($pdo, $client_id, $row['scope']));
    }

    oauth_error('unsupported_grant_type', 'Supported: authorization_code, refresh_token.');

default:
    oauth_error('invalid_request', 'Unknown operation.', 404);
}

// ---------------------------------------------------------------------------
// Views. Plain HTML reusing css/styles.css and login.html's classes, so the
// approval screen looks like the app rather than a stray system page.
// ---------------------------------------------------------------------------

function oauth_render_error(string $title, string $message): void {
    ?><!DOCTYPE html>
    <html lang="en"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= oh($title) ?> — Project Tracker</title>
    <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>"></head>
    <body class="login-page">
      <div class="login-container"><div class="login-card">
        <div class="login-icon">📋</div>
        <h1 class="login-title">Project Tracker</h1>
        <p class="field-error" role="alert"><strong><?= oh($title) ?></strong><br><?= oh($message) ?></p>
      </div></div>
    </body></html><?php
}

/**
 * The consent screen. Doubles as the password prompt when not yet signed in —
 * every original query parameter is preserved in the form action so the
 * authorization request survives the round trip.
 */
function oauth_render_consent(array $client, array $query, string $csrf, bool $logged_in, string $error): void {
    $action = 'oauth.php?' . http_build_query($query);
    ?><!DOCTYPE html>
    <html lang="en"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Authorize — Project Tracker</title>
    <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>"></head>
    <body class="login-page">
      <div class="login-container"><div class="login-card">
        <div class="login-icon">📋</div>
        <h1 class="login-title">Project Tracker</h1>
        <p><strong><?= oh($client['clientName'] ?: 'An application') ?></strong> wants to connect to your project board.</p>

        <?php if ($error !== ''): ?>
          <p class="field-error" role="alert"><?= oh($error) ?></p>
        <?php endif; ?>

        <p class="form-hint">
          It will be able to read your projects, statuses, release dates, Definition-of-Done
          progress, to-dos and marketing milestones — the same data the board shows.
          It never sees your password.
        </p>

        <form method="post" action="<?= oh($action) ?>" autocomplete="off">
          <input type="hidden" name="csrf" value="<?= oh($csrf) ?>">
          <?php if (!$logged_in): ?>
            <div class="form-group">
              <label class="form-label" for="password">Password</label>
              <input class="form-input" type="password" id="password" name="password"
                     autofocus required autocomplete="current-password" enterkeyhint="go">
            </div>
            <input type="hidden" name="action" value="login">
            <button class="btn btn-primary btn-full" type="submit">Sign in to continue</button>
          <?php else: ?>
            <div class="form-group">
              <label class="form-label" for="allow_write">
                <input type="checkbox" id="allow_write" name="allow_write" value="1" checked>
                Also allow it to change three things
              </label>
              <p class="form-hint">
                Release dates, a card's column, and the blocked flag — nothing else.
                Every change is written to the same history the form writes, marked
                as made by AI, and each one can be undone in a single step. Untick
                this to connect read-only.
              </p>
            </div>
            <button class="btn btn-primary btn-full" type="submit" name="action" value="approve">Allow access</button>
            <button class="btn btn-full" type="submit" name="action" value="deny">Deny</button>
          <?php endif; ?>
        </form>
      </div></div>
    </body></html><?php
}

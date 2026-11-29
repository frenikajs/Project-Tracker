<?php
require_once __DIR__ . '/errors.php';

if (session_status() === PHP_SESSION_NONE) {
    // Harden the session cookie before it is created:
    //  - httponly  keeps JS (and any XSS) away from the session id
    //  - secure    only sends it over TLS, when the request arrived over TLS
    //  - samesite  Lax blocks the cross-site POSTs that CSRF relies on while
    //              still allowing ordinary top-level navigation into the app
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
          || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;

    // Strict mode refuses a session id the server never issued (the other
    // half of session-fixation defence, beside session_regenerate_id() on
    // login), and only-cookies keeps the id out of URLs.
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    @ini_set('session.use_trans_sid', '0');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $https,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Reject state-changing requests that did not originate from this site.
 *
 * SameSite=Lax already blocks cross-site cookie-bearing POSTs in current
 * browsers; this is the belt to that suspenders, and also covers the
 * form-encoded / text-plain "simple request" shapes that skip CORS preflight.
 * GET/HEAD are exempt because they must not change state anyway.
 */
function requireSameOrigin(): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $host   = $_SERVER['HTTP_HOST'] ?? '';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '' && !empty($_SERVER['HTTP_REFERER'])) {
        $origin = $_SERVER['HTTP_REFERER'];
    }

    // No Origin and no Referer: same-origin XHR from some clients, and every
    // non-browser caller. Cross-site attacker-driven requests always carry one.
    if ($origin === '') {
        return;
    }

    $originHost = parse_url($origin, PHP_URL_HOST);
    $port       = parse_url($origin, PHP_URL_PORT);
    if ($port) {
        $originHost .= ':' . $port;
    }

    if ($originHost === '' || strcasecmp((string)$originHost, $host) !== 0) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Cross-origin request rejected']);
        exit;
    }
}

/**
 * Per-session CSRF token. Pages print it into <meta name="csrf-token"> and
 * js/csrf.js sends it back as an X-CSRF-Token header on every same-origin
 * fetch that isn't a GET. Creating it WRITES the session, so it must happen
 * before releaseSession() — requireAuthRedirect() does that for every page.
 */
function csrfToken(): string {
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** A new token for a new login, so one from before sign-in can't carry over. */
function csrfRotate(): void {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/** The <meta> tag every authenticated page puts in its <head>. */
function csrfMetaTag(): string {
    return '<meta name="csrf-token" content="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Refuse a state-changing request that doesn't carry this session's token.
 * A custom header can't be set cross-site without a CORS preflight this app
 * never answers, so this holds even where the Origin check has nothing to
 * read. A page loaded before its session had a token gets told to reload.
 */
function requireCsrfToken(): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    $sent     = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf'] ?? '';
    if (!is_string($sent) || !is_string($expected) || $expected === ''
        || !hash_equals($expected, $sent)) {
        http_response_code(403);
        header('Content-Type: application/json');
        // `csrfExpired` lets js/csrf.js fetch the session's current token and
        // retry once, so a tab left open across a new sign-in recovers itself.
        echo json_encode([
            'error'       => 'Security token missing or expired. Reload the page and try again.',
            'csrfExpired' => true,
        ]);
        exit;
    }
}

/**
 * Let go of the session file once the login has been checked.
 *
 * PHP locks the session file from session_start() until the script ends, so
 * every request from one browser runs ONE AT A TIME. The project form fires a
 * dozen requests on load, and one of them waiting on Metrics or a second
 * database held all the others in a queue behind it — each queued request
 * occupying a PHP process on shared hosting while doing nothing.
 *
 * Nothing that passes these checks writes to the session: the only writers are
 * api/auth.php (login/logout), api/csrf-token.php and oauth.php, and none of
 * them calls requireAuth(). $_SESSION
 * stays readable after this; a write to it would silently not be saved, so an
 * endpoint that ever needs one must not go through requireAuth().
 */
function releaseSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

// Call from API endpoints — returns 401 JSON and exits if not authenticated
function requireAuth() {
    requireSameOrigin();
    if (empty($_SESSION['authenticated'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    requireCsrfToken();
    releaseSession();
}

// Call from HTML pages — redirects to login page if not authenticated
function requireAuthRedirect() {
    if (empty($_SESSION['authenticated'])) {
        header('Location: /login.html');
        exit;
    }
    csrfToken();   // make sure the page's <meta> tag has a token to print
    // The page carries this session's CSRF token, which a login rotates. A copy
    // the browser restored from its cache (back button, reopened tab) would
    // hold the old one and every save would fail "token missing or expired".
    header('Cache-Control: no-store, no-cache, must-revalidate');
    releaseSession();
}

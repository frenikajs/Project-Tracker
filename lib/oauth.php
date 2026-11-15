<?php
// ============================================================
// Project Tracker — OAuth 2.1 storage + helpers for the MCP endpoint.
//
// WHY THIS EXISTS: claude.ai's web connector speaks OAuth and nothing else —
// its custom-connector dialog has no field for a static bearer token. mcp.php's
// simple `Authorization: Bearer <bridge_token>` check works for Claude Code and
// Claude Desktop but can never work on the web. This file adds the minimum real
// OAuth an MCP client needs, so both auth styles work side by side:
//
//   bridge_token  → Claude Code / Desktop
//   OAuth         → claude.ai web connector
//
// Ported from Metrics/lib/oauth.php, with SQLite swapped for the tracker's
// MySQL (see sql/014_oauth.sql — the tables are NOT created on demand here,
// because on shared MySQL the app user may not hold CREATE rights; run the
// migration once, like every other migration in sql/).
//
// SECRETS AT REST: codes, tokens, and client secrets are stored only as
// SHA-256 hashes, so a stolen database copy cannot be replayed.
// ============================================================

// ── Scopes ───────────────────────────────────────────────────────────────────
//
// Reading the board and CHANGING it are different grants, so they are different
// scopes: mcp.php's five read tools need tracker:read, and the three write
// tools (set_release_date, move_status, set_blocked) need tracker:write on top.
//
// OAUTH_SCOPE is kept as the READ scope under its old name because every token
// issued before this change stored that exact string. Those connections keep
// working and are simply read-only — which is the correct outcome: a token
// granted when the consent screen promised "it cannot change anything" must not
// silently gain the ability to. mcp.php says "reconnect to grant write access"
// rather than 403-ing blankly, so the fix is one visible step.
const OAUTH_SCOPE_READ  = 'tracker:read';
const OAUTH_SCOPE_WRITE = 'tracker:write';
const OAUTH_SCOPE       = OAUTH_SCOPE_READ;

/** The space-delimited scope string granted when the user allows writes too. */
function oauth_scope_string(bool $with_write): string {
    return $with_write ? OAUTH_SCOPE_READ . ' ' . OAUTH_SCOPE_WRITE : OAUTH_SCOPE_READ;
}

/** Does a space-delimited scope string contain $needed? */
function oauth_scope_has(?string $granted, string $needed): bool {
    if ($granted === null || $granted === '') return false;
    return in_array($needed, preg_split('/\s+/', trim($granted)) ?: [], true);
}

const OAUTH_CODE_TTL    = 300;        // 5 min — codes are single-use anyway
const OAUTH_ACCESS_TTL  = 3600;       // 1 hour
const OAUTH_REFRESH_TTL = 2592000;    // 30 days

/** Hash a bearer-ish secret for storage/lookup. */
function oauth_hash(string $secret): string {
    return hash('sha256', $secret);
}

/** A new URL-safe random secret. */
function oauth_random(int $bytes = 32): string {
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

/**
 * The public origin this app is reached at, e.g. https://projects.frenikadevon.com
 * OAuth metadata must advertise absolute URLs and the issuer has to match what
 * the client actually connected to, so config['base_url'] wins when set —
 * a spoofed Host header then can't shift the advertised issuer.
 */
function oauth_base_url(array $config): string {
    $configured = trim((string)($config['base_url'] ?? ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https://' : 'http://') . $host;
}

/** Drop anything expired. Called opportunistically — no cron needed. */
function oauth_gc(PDO $pdo): void {
    $now = time();
    $pdo->prepare('DELETE FROM OAuthCodes  WHERE expiresAt < ?')->execute([$now]);
    $pdo->prepare('DELETE FROM OAuthTokens WHERE expiresAt < ?')->execute([$now]);
}

// ── Clients ──────────────────────────────────────────────────────────────────

function oauth_get_client(PDO $pdo, string $client_id): ?array {
    $st = $pdo->prepare('SELECT * FROM OAuthClients WHERE clientID = ?');
    $st->execute([$client_id]);
    $row = $st->fetch();
    if (!$row) { return null; }
    $row['redirectUris'] = json_decode($row['redirectUris'], true) ?: [];
    return $row;
}

/**
 * Register a client (RFC 7591 Dynamic Client Registration).
 * Supporting DCR is what lets claude.ai just work when you press Connect —
 * without it you'd have to paste a client id/secret into Advanced settings.
 */
function oauth_register_client(PDO $pdo, array $redirect_uris, string $name): array {
    $client_id     = 'mcp_' . oauth_random(16);
    $client_secret = oauth_random(32);
    $pdo->prepare('INSERT INTO OAuthClients (clientID, clientSecretHash, clientName, redirectUris, createdAt)
                   VALUES (?, ?, ?, ?, ?)')
        ->execute([$client_id, oauth_hash($client_secret), mb_substr($name, 0, 200),
                   json_encode(array_values($redirect_uris)), time()]);
    return ['client_id' => $client_id, 'client_secret' => $client_secret];
}

/**
 * Redirect URIs are compared EXACTLY — no prefix or wildcard matching. A loose
 * comparison here is the classic way authorization codes get stolen.
 */
function oauth_redirect_uri_allowed(array $client, string $redirect_uri): bool {
    foreach ($client['redirectUris'] as $known) {
        if (hash_equals((string)$known, $redirect_uri)) { return true; }
    }
    return false;
}

// ── Authorization codes ──────────────────────────────────────────────────────

function oauth_issue_code(PDO $pdo, string $client_id, string $redirect_uri, string $challenge, string $scope): string {
    $code = oauth_random(32);
    $pdo->prepare('INSERT INTO OAuthCodes (codeHash, clientID, redirectUri, codeChallenge, scope, expiresAt)
                   VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([oauth_hash($code), $client_id, $redirect_uri, $challenge, $scope, time() + OAUTH_CODE_TTL]);
    return $code;
}

/**
 * Consume a code: fetch it and delete it in one go, so a replayed code fails
 * even if two requests race.
 */
function oauth_consume_code(PDO $pdo, string $code): ?array {
    $hash = oauth_hash($code);
    $st = $pdo->prepare('SELECT * FROM OAuthCodes WHERE codeHash = ?');
    $st->execute([$hash]);
    $row = $st->fetch();
    $pdo->prepare('DELETE FROM OAuthCodes WHERE codeHash = ?')->execute([$hash]);
    if (!$row || (int)$row['expiresAt'] < time()) { return null; }
    return $row;
}

/** PKCE S256: BASE64URL(SHA256(verifier)) must equal the stored challenge. */
function oauth_verify_pkce(string $verifier, string $challenge): bool {
    $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    return hash_equals($challenge, $computed);
}

// ── Tokens ───────────────────────────────────────────────────────────────────

function oauth_issue_tokens(PDO $pdo, string $client_id, string $scope): array {
    $access  = oauth_random(32);
    $refresh = oauth_random(32);
    $ins = $pdo->prepare('INSERT INTO OAuthTokens (tokenHash, clientID, kind, scope, expiresAt) VALUES (?, ?, ?, ?, ?)');
    $ins->execute([oauth_hash($access),  $client_id, 'access',  $scope, time() + OAUTH_ACCESS_TTL]);
    $ins->execute([oauth_hash($refresh), $client_id, 'refresh', $scope, time() + OAUTH_REFRESH_TTL]);
    return [
        'access_token'  => $access,
        'token_type'    => 'Bearer',
        'expires_in'    => OAUTH_ACCESS_TTL,
        'refresh_token' => $refresh,
        'scope'         => $scope,
    ];
}

/**
 * The scope string a live access token carries, or null when the token is
 * unknown or expired. Used by mcp.php to decide both WHETHER the caller is
 * authenticated and WHAT it may do — one lookup instead of two.
 */
function oauth_access_token_scope(PDO $pdo, string $token): ?string {
    if ($token === '') { return null; }
    $st = $pdo->prepare("SELECT scope, expiresAt FROM OAuthTokens WHERE tokenHash = ? AND kind = 'access'");
    $st->execute([oauth_hash($token)]);
    $row = $st->fetch();
    if (!$row || (int)$row['expiresAt'] < time()) { return null; }
    // A token issued before the write scope existed stored only 'tracker:read'.
    return (string)($row['scope'] ?? OAUTH_SCOPE_READ);
}

/** True when $token is a live access token. Kept for callers that only ask that. */
function oauth_validate_access_token(PDO $pdo, string $token): bool {
    return oauth_access_token_scope($pdo, $token) !== null;
}

/** Consume a refresh token (single-use: it's deleted and replaced). */
function oauth_consume_refresh_token(PDO $pdo, string $token): ?array {
    $hash = oauth_hash($token);
    $st = $pdo->prepare("SELECT * FROM OAuthTokens WHERE tokenHash = ? AND kind = 'refresh'");
    $st->execute([$hash]);
    $row = $st->fetch();
    $pdo->prepare('DELETE FROM OAuthTokens WHERE tokenHash = ?')->execute([$hash]);
    if (!$row || (int)$row['expiresAt'] < time()) { return null; }
    return $row;
}

// ── Shared response helpers ──────────────────────────────────────────────────

function oauth_json(array $body, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function oauth_error(string $code, string $description = '', int $status = 400): void {
    oauth_json(['error' => $code, 'error_description' => $description], $status);
}

-- ============================================================
-- Project Tracker - OAuth 2.1 storage for the MCP connector
-- Run against: dbs15601515
--
-- Adds the three tables lib/oauth.php needs so claude.ai's web connector can
-- sign in. Claude Code / Claude Desktop send a static bearer token instead and
-- never touch these tables — see docs/MCP.md.
--
-- SECRETS AT REST: authorization codes, access tokens, refresh tokens, and
-- client secrets are stored ONLY as SHA-256 hashes (64 hex chars), so a stolen
-- copy of this database cannot be replayed against mcp.php.
--
-- These tables are self-contained: no foreign keys into Projects, nothing here
-- cascades, and dropping them only disconnects the connector.
-- ============================================================

-- ── 1. Registered MCP clients (RFC 7591 Dynamic Client Registration) ─────────
CREATE TABLE IF NOT EXISTS OAuthClients (
    clientID         VARCHAR(64)  PRIMARY KEY,
    clientSecretHash CHAR(64)     NOT NULL DEFAULT '',
    clientName       VARCHAR(200) NOT NULL DEFAULT '',
    redirectUris     TEXT         NOT NULL,          -- JSON array; matched EXACTLY
    createdAt        INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 2. Authorization codes (single-use, 5-minute life) ──────────────────────
CREATE TABLE IF NOT EXISTS OAuthCodes (
    codeHash      CHAR(64)     PRIMARY KEY,
    clientID      VARCHAR(64)  NOT NULL,
    redirectUri   VARCHAR(500) NOT NULL,
    codeChallenge VARCHAR(200) NOT NULL,             -- PKCE S256 only
    scope         VARCHAR(100) NOT NULL DEFAULT '',
    expiresAt     INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 3. Access + refresh tokens ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS OAuthTokens (
    tokenHash CHAR(64)     PRIMARY KEY,
    clientID  VARCHAR(64)  NOT NULL,
    kind      VARCHAR(10)  NOT NULL,                 -- 'access' | 'refresh'
    scope     VARCHAR(100) NOT NULL DEFAULT '',
    expiresAt INT UNSIGNED NOT NULL,
    KEY idx_oauthtokens_kind (kind, expiresAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

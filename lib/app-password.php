<?php
/**
 * The app's login password: one owner-chosen password, stored only as a
 * password_hash(). Every place that accepts the password — api/auth.php and
 * the OAuth consent login in oauth.php — asks appPasswordVerify(), so the two
 * doors can never disagree.
 *
 * WHERE THE HASH LIVES (2026-10-15): the `AppSettings` table (sql/048), row
 * `password_hash`. It used to live only in config/password.php, a file that
 * exists only on the host — so uploading or syncing the project folder from a
 * machine without it deleted it, and the old daily password quietly started
 * working again after it had been "changed". A file upload can't touch a row.
 * config/password.php is still READ (and copied into the table on first sight)
 * so a host that set its password before this change keeps it.
 *
 * DEFAULT PASSWORD (2026-10-19): when no password is stored anywhere, the
 * hash of APP_PASSWORD_DEFAULT (`abc123`) is written into the row and that is
 * the password, so a deploy can't lock anyone out. It replaced the old daily
 * DDMMYYFS password, which no longer works at all. Diagnostics > Password
 * warns while the default is still in use. To reset to the default
 * deliberately, delete the row (and config/password.php). If the settings
 * can't be read, the default is NOT accepted: a database error must never
 * open a door.
 */

require_once __DIR__ . '/../config/db.php';   // $pdo, in the includer's (global) scope

const APP_PASSWORD_FILE = __DIR__ . '/../config/password.php';
const APP_PASSWORD_MIN  = 10;
const APP_PASSWORD_KEY  = 'password_hash';
const APP_PASSWORD_DEFAULT = 'abc123';   // only until the owner changes it

/** The hash in config/password.php (the pre-database store), or null. */
function appPasswordFileHash(): ?string {
    if (!is_file(APP_PASSWORD_FILE)) {
        return null;
    }
    $hash = include APP_PASSWORD_FILE;
    return (is_string($hash) && $hash !== '') ? $hash : null;
}

/** Create AppSettings when sql/048 hasn't been run. Idempotent. */
function appSettingsEnsureTable(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS AppSettings (
        name      VARCHAR(64) NOT NULL PRIMARY KEY,
        value     TEXT        NULL,
        updatedAt TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function appSettingsWrite(PDO $pdo, string $name, string $value): void {
    appSettingsEnsureTable($pdo);
    $stmt = $pdo->prepare('INSERT INTO AppSettings (name, value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->execute([$name, $value]);
}

/**
 * The stored hash; the default's hash is seeded when none is stored yet.
 *
 * Throws RuntimeException when the answer is UNKNOWN (the settings table
 * exists but can't be read). appPasswordVerify() then refuses the default,
 * so a database hiccup never opens the door.
 */
function appPasswordHash(): ?string {
    static $cached = false;
    if ($cached !== false) return $cached;

    $pdo = $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('No database connection for the password check.');
    }

    $hash = null;
    try {
        $stmt = $pdo->prepare('SELECT value FROM AppSettings WHERE name = ?');
        $stmt->execute([APP_PASSWORD_KEY]);
        $v = $stmt->fetchColumn();
        $hash = (is_string($v) && $v !== '') ? $v : null;
    } catch (PDOException $e) {
        // 42S02 / MySQL error 1146 = the table doesn't exist yet: nothing has
        // been stored there. Anything else means we can't tell, which must
        // fail closed.
        if ($e->getCode() !== '42S02' && (int) ($e->errorInfo[1] ?? 0) !== 1146) {
            error_log('Project Tracker: password settings unreadable: ' . $e->getMessage());
            throw new RuntimeException('Password settings unreadable.');
        }
    }

    if ($hash === null) {
        // A password set before the table existed: adopt it. Otherwise seed
        // the default. Best-effort either way; the hash is still returned.
        $hash = appPasswordFileHash() ?? password_hash(APP_PASSWORD_DEFAULT, PASSWORD_DEFAULT);
        try { appSettingsWrite($pdo, APP_PASSWORD_KEY, $hash); }
        catch (PDOException $e) { error_log('Project Tracker: could not store the password hash in AppSettings: ' . $e->getMessage()); }
    }
    return $cached = $hash;
}

/**
 * Where the password lives, for Diagnostics > Password — so the owner can see
 * it is stored as a hash in the database without opening phpMyAdmin.
 * Never returns the hash itself.
 */
function appPasswordStorage(): array {
    try {
        $hash = appPasswordHash();
    } catch (RuntimeException $e) {
        return ['where' => 'unknown', 'algorithm' => null, 'isDefault' => false, 'changedAt' => null];
    }
    $info = password_get_info($hash);
    return [
        'where'     => 'database',
        // 'unknown' would mean the stored value is not a password_hash() at all.
        'algorithm' => ($info['algoName'] ?? 'unknown') ?: 'unknown',
        'isDefault' => password_verify(APP_PASSWORD_DEFAULT, $hash),
        'changedAt' => appSettingUpdatedAt(APP_PASSWORD_KEY),
    ];
}

/** When a setting row last changed ('Y-m-d H:i:s', server time), or null. */
function appSettingUpdatedAt(string $name): ?string {
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) return null;
    try {
        $stmt = $pdo->prepare('SELECT updatedAt FROM AppSettings WHERE name = ?');
        $stmt->execute([$name]);
        $v = $stmt->fetchColumn();
        return is_string($v) ? $v : null;
    } catch (PDOException $e) {
        return null;
    }
}

function appPasswordVerify(string $password): bool {
    $password = trim($password);
    try {
        $hash = appPasswordHash();
    } catch (RuntimeException $e) {
        // The settings can't be read: only the file can vouch, and the
        // default password is never accepted on a guess.
        $hash = appPasswordFileHash();
        return $hash !== null && password_verify($password, $hash);
    }
    return password_verify($password, $hash);
}

/**
 * Store a new password. Returns null on success or a message saying why not.
 * The database row is the record; config/password.php is no longer written,
 * and a stale one is removed so it can't disagree with the row.
 */
function appPasswordSet(string $password): ?string {
    $password = trim($password);
    if (strlen($password) < APP_PASSWORD_MIN) {
        return 'The new password must be at least ' . APP_PASSWORD_MIN . ' characters.';
    }
    if ($password === APP_PASSWORD_DEFAULT) {
        return 'Pick something other than the default password.';
    }
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        return 'Could not save the password: no database connection.';
    }
    try {
        appSettingsWrite($pdo, APP_PASSWORD_KEY, password_hash($password, PASSWORD_DEFAULT));
    } catch (PDOException $e) {
        error_log('Project Tracker: could not save the password: ' . $e->getMessage());
        return 'Could not save the password to the database (AppSettings). See the server error log.';
    }
    if (is_file(APP_PASSWORD_FILE)) {
        @unlink(APP_PASSWORD_FILE);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(APP_PASSWORD_FILE, true);
        }
    }
    return null;
}

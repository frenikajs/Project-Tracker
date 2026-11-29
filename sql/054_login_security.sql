-- ============================================================
-- Project Tracker — Login history + the default password
-- Run against: dbs15601515
--
-- LoginLog: one row per sign-in attempt (success or failure) at any password
-- door — the login page, the connector's consent screen, and the "current
-- password" box on Diagnostics > Password. It is what Diagnostics shows as
-- "last login" and "recent attempts", and the database half of the lockout in
-- lib/login-throttle.php (the temp-dir counter is the other half; a host that
-- clears its temp dir no longer resets the count).
--
-- The INSERT IGNORE seeds the default password `abc123` (bcrypt hash only)
-- ONLY when no password is stored yet; an existing one is never replaced.
-- To force the default back, delete the `password_hash` row: the app re-seeds
-- it on the next sign-in. lib/app-password.php does the same seeding on its
-- own, so this file is optional. Change the default under Diagnostics >
-- Password right after the first sign-in.
-- ============================================================

CREATE TABLE IF NOT EXISTS LoginLog (
    logID       INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attemptedAt DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip          VARCHAR(45)  NOT NULL,
    userAgent   VARCHAR(255) NULL,
    door        VARCHAR(20)  NOT NULL,   -- 'login' | 'oauth' | 'change'
    success     TINYINT(1)   NOT NULL,
    INDEX idx_loginlog_ip_time (ip, attemptedAt),
    INDEX idx_loginlog_time (attemptedAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS AppSettings (
    name      VARCHAR(64)  NOT NULL PRIMARY KEY,
    value     TEXT         NULL,
    updatedAt TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO AppSettings (name, value) VALUES
    ('password_hash', '$2y$10$JxTgh.t/yx0PQwkG59CC8ef388ClwFlWVpG4wNJ2nFDQFtNCLPh1O');

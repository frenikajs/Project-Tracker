-- ============================================================
-- Project Tracker — App settings (the login password hash)
-- Run against: dbs15601515
--
-- One row per setting. Today it holds one: `password_hash`, the owner-set
-- login password (lib/app-password.php).
--
-- The hash used to live only in config/password.php. That file exists only on
-- the host, so uploading or syncing the project folder from a machine without
-- it removed it, and the old daily DDMMYYFS password quietly worked again. The
-- database is the one store a file upload can't touch.
--
-- lib/app-password.php also creates this table on the first password save, so
-- running this file by hand is optional.
-- ============================================================

CREATE TABLE IF NOT EXISTS AppSettings (
    name      VARCHAR(64)  NOT NULL PRIMARY KEY,
    value     TEXT         NULL,
    updatedAt TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

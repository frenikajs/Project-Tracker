-- ============================================================
-- Project Tracker — launch email copy (2026-11-11)
-- Run against: dbs15601515
--
-- The puzzle skill writes two emails per elimination puzzle (the Teaser,
-- the day before the Patreon drop, and the Launch, on the Etsy release day)
-- into Project Data.json as `emails`. The import stores them here
-- (api/project-emails.php) and the project form's Emails card lists them
-- with their send date and Copy buttons for subject, preview and body.
--
-- Like ProjectPatreonPosts (sql/058), the send DATE is not stored as a fact
-- of its own: `dateKey` names the ProjectDates milestone it goes out on
-- (email_coming_soon, email_available_now), so a rescheduled plan moves it.
--
-- Diagnostics > Database runs this file (it creates a table).
-- ============================================================

CREATE TABLE IF NOT EXISTS ProjectEmails (
    emailID    INT AUTO_INCREMENT PRIMARY KEY,
    projectID  INT NOT NULL,
    emailKey   VARCHAR(30)  NOT NULL,          -- teaser | launch (or a custom key)
    subject    VARCHAR(255) NOT NULL,
    preview    VARCHAR(255) NULL,              -- the inbox preview line
    body       TEXT         NOT NULL,          -- {puzzle_vault_link} / {etsy_link} filled in on read
    dateKey    VARCHAR(50)  NULL,              -- the ProjectDates milestone it is sent on
    sendDate   DATE         NULL,              -- fallback date when that milestone is missing
    sortOrder  INT          NOT NULL DEFAULT 0,
    updatedAt  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_project_email (projectID, emailKey),
    CONSTRAINT fk_project_emails_project FOREIGN KEY (projectID)
        REFERENCES Projects (projectID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

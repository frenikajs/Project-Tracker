-- ============================================================
-- Project Tracker — Seasons (date ranges) and holidays (dates)
-- Run against: dbs15601515
--
-- A SEASON is a date range a product is made and marketed for, and is what a
-- project links to — through the existing Details.season, which stores the
-- season's KEY (sql/041). A HOLIDAY is a date (or short span) inside exactly
-- one season. Projects never link to a holiday directly.
--
-- config/seasons.php was the season list; this table replaces it as the list
-- (the file stays as the fallback while this table is missing, and as the seed
-- source). The keys never change: they are what every project already stores.
--
-- Dates come from a rule (lib/seasons.php) unless a SeasonDates / HolidayDates
-- row for that year says otherwise — a hand-entered date always wins.
--
-- Rows come from scripts/seed_registry.php (docs/Registry_Spec.md §14.7).
-- Safe to re-run.
-- ============================================================

CREATE TABLE IF NOT EXISTS Seasons (
    seasonID       INT AUTO_INCREMENT PRIMARY KEY,
    seasonKey      VARCHAR(50)  NOT NULL,
    label          VARCHAR(100) NOT NULL,
    rangeRule      ENUM('none','fixed','around_holidays','manual') NOT NULL DEFAULT 'manual',
    startMonth     TINYINT NULL,
    startDay       TINYINT NULL,
    endMonth       TINYINT NULL,
    endDay         TINYINT NULL,
    daysBefore     SMALLINT NULL,
    daysAfter      SMALLINT NULL,
    leadWeeksMin   TINYINT NOT NULL DEFAULT 6,
    leadWeeksMax   TINYINT NOT NULL DEFAULT 10,
    sortOrder      INT NOT NULL DEFAULT 0,
    isActive       TINYINT(1) NOT NULL DEFAULT 1,
    notes          VARCHAR(500) NULL,
    UNIQUE KEY uq_season_key (seasonKey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A hand-entered range for one year (the year the range STARTS in).
CREATE TABLE IF NOT EXISTS SeasonDates (
    seasonID    INT NOT NULL,
    year        SMALLINT NOT NULL,
    startDate   DATE NOT NULL,
    endDate     DATE NOT NULL,
    PRIMARY KEY (seasonID, year),
    CONSTRAINT fk_sd_season FOREIGN KEY (seasonID) REFERENCES Seasons(seasonID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS Holidays (
    holidayID      INT AUTO_INCREMENT PRIMARY KEY,
    holidayKey     VARCHAR(50)  NOT NULL,
    name           VARCHAR(100) NOT NULL,
    seasonID       INT NOT NULL,
    dateRule       ENUM('fixed','nth_weekday','easter','offset','manual') NOT NULL DEFAULT 'manual',
    ruleMonth      TINYINT NULL,
    ruleDay        TINYINT NULL,
    ruleNth        TINYINT NULL,
    ruleWeekday    TINYINT NULL,
    ruleBaseKey    VARCHAR(50) NULL,
    ruleOffsetDays SMALLINT NULL,
    durationDays   SMALLINT NOT NULL DEFAULT 1,
    isPeak         TINYINT(1) NOT NULL DEFAULT 0,
    sortOrder      INT NOT NULL DEFAULT 0,
    isActive       TINYINT(1) NOT NULL DEFAULT 1,
    notes          VARCHAR(500) NULL,
    UNIQUE KEY uq_holiday_key (holidayKey),
    CONSTRAINT fk_holiday_season FOREIGN KEY (seasonID) REFERENCES Seasons(seasonID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A hand-entered date for one year.
CREATE TABLE IF NOT EXISTS HolidayDates (
    holidayID   INT NOT NULL,
    year        SMALLINT NOT NULL,
    startDate   DATE NOT NULL,
    endDate     DATE NULL,
    PRIMARY KEY (holidayID, year),
    CONSTRAINT fk_hd_holiday FOREIGN KEY (holidayID) REFERENCES Holidays(holidayID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

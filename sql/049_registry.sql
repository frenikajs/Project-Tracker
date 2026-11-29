-- ============================================================
-- Project Tracker — The registry: brands, channels, platforms, accounts,
-- aliases, product-type defaults and per-product registry fields
-- Run against: dbs15601515
--
-- The tracker becomes the one place brand, channel, platform and product-type
-- names are kept; every other app and skill reads them from here
-- (docs/Registry_Spec.md §4). Every app used to type these names itself and
-- they drifted ("Online Escape Rooms", "Simply Creative Parties").
--
-- Names are mutable, IDs are not: anything that joins does so on an integer
-- ID, never on a name string (collations differ between tables created years
-- apart — see CLAUDE.md).
--
-- This file only creates structure. The rows (3 brands, 8 channels, the
-- platforms, accounts, aliases and the type defaults) come from
-- scripts/seed_registry.php, which is idempotent — Diagnostics > Database
-- never runs a data-only file, so seed data does not belong here.
--
-- Safe to re-run (Diagnostics > Database skips whatever already exists).
-- ============================================================

CREATE TABLE IF NOT EXISTS Brands (
    brandID      INT AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(100) NOT NULL,
    slug         VARCHAR(100) NOT NULL,
    tagline      VARCHAR(255) NULL,
    notes        TEXT NULL,
    sortOrder    INT NOT NULL DEFAULT 0,
    isActive     TINYINT(1) NOT NULL DEFAULT 1,
    dateCreated  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lastUpdated  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_brand_name (name),
    UNIQUE KEY uq_brand_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A product line under a brand. Frenika's word; not a marketing channel (the
-- UTM "channel" column in ProjectUtmLinks holds PLATFORMS).
CREATE TABLE IF NOT EXISTS Channels (
    channelID        INT AUTO_INCREMENT PRIMARY KEY,
    brandID          INT NOT NULL,
    name             VARCHAR(100) NOT NULL,
    slug             VARCHAR(100) NOT NULL,
    description      VARCHAR(500) NULL,
    frontDoorName    VARCHAR(150) NULL,
    frontDoorUrl     VARCHAR(500) NULL,
    frontDoorStatus  ENUM('live','building','open_decision') NOT NULL DEFAULT 'open_decision',
    lifecycle        ENUM('active','dormant','planned') NOT NULL DEFAULT 'active',
    dormantUntil     VARCHAR(40) NULL,
    sortOrder        INT NOT NULL DEFAULT 0,
    isActive         TINYINT(1) NOT NULL DEFAULT 1,
    dateCreated      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lastUpdated      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_channel_name (name),
    UNIQUE KEY uq_channel_slug (slug),
    CONSTRAINT fk_channel_brand FOREIGN KEY (brandID) REFERENCES Brands(brandID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Where something is sold, posted or sent. utmSource/utmMedium are read by the
-- campaign-link generator before config/utm.php.
CREATE TABLE IF NOT EXISTS Platforms (
    platformID   INT AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(100) NOT NULL,
    slug         VARCHAR(100) NOT NULL,
    kind         ENUM('sales','membership','social','email','owned_media','event') NOT NULL,
    automation   ENUM('auto','manual','none') NOT NULL DEFAULT 'manual',
    publisher    VARCHAR(50) NULL,
    charLimit    INT NULL,
    needsImage   TINYINT(1) NOT NULL DEFAULT 0,
    utmSource    VARCHAR(50) NULL,
    utmMedium    VARCHAR(50) NULL,
    notes        VARCHAR(500) NULL,
    sortOrder    INT NOT NULL DEFAULT 0,
    isActive     TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_platform_name (name),
    UNIQUE KEY uq_platform_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Handles and public URLs only. NEVER a token, password or API key.
-- PHP enforces: umbrella => no brandID/channelID; brand => brandID only;
-- channel => channelID only.
CREATE TABLE IF NOT EXISTS PlatformAccounts (
    accountID    INT AUTO_INCREMENT PRIMARY KEY,
    platformID   INT NOT NULL,
    ownerType    ENUM('umbrella','brand','channel') NOT NULL,
    brandID      INT NULL,
    channelID    INT NULL,
    handle       VARCHAR(150) NULL,
    url          VARCHAR(500) NULL,
    status       ENUM('active','planned','pending_rename','inactive') NOT NULL DEFAULT 'active',
    notes        VARCHAR(500) NULL,
    lastUpdated  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_pa_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID),
    CONSTRAINT fk_pa_brand    FOREIGN KEY (brandID)    REFERENCES Brands(brandID),
    CONSTRAINT fk_pa_channel  FOREIGN KEY (channelID)  REFERENCES Channels(channelID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The strings another app uses for one of our entities (a MailerLite group
-- name, a Metrics shop key, a legacy name). appKey values live in
-- config/registry.php. entityID is 0 for the umbrella.
CREATE TABLE IF NOT EXISTS RegistryAliases (
    aliasID      INT AUTO_INCREMENT PRIMARY KEY,
    entityType   ENUM('umbrella','brand','channel','platform','product_type','season','holiday') NOT NULL,
    entityID     INT NOT NULL,
    appKey       VARCHAR(50) NOT NULL,
    aliasValue   VARCHAR(255) NOT NULL,
    notes        VARCHAR(255) NULL,
    UNIQUE KEY uq_alias (entityType, appKey, aliasValue),
    KEY ix_alias_entity (entityType, entityID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Per-type defaults. dodProfile NULL = derive the Definition-of-Done profile
-- from the type name exactly as config/dod.php always has, so nothing changes
-- for any project until a profile is set on purpose.
ALTER TABLE ProductTypes
    ADD COLUMN spineVariant ENUM('early_access','teaser_only','evergreen','none') NOT NULL DEFAULT 'teaser_only',
    ADD COLUMN defaultChannelID INT NULL,
    ADD COLUMN engine ENUM('recurring','high_ticket','catalog') NULL,
    ADD COLUMN dodProfile VARCHAR(30) NULL,
    ADD CONSTRAINT fk_pt_channel FOREIGN KEY (defaultChannelID) REFERENCES Channels(channelID);

-- Which platforms a type releases on by default, and in what role. The
-- offsets (T-7, T+14 ...) are not here; they live in the launch playbook.
CREATE TABLE IF NOT EXISTS ProductTypePlatforms (
    typeID       INT NOT NULL,
    platformID   INT NOT NULL,
    role         ENUM('early_access','launch','sustain','sale') NOT NULL,
    sortOrder    INT NOT NULL DEFAULT 0,
    PRIMARY KEY (typeID, platformID),
    CONSTRAINT fk_ptp_type     FOREIGN KEY (typeID)     REFERENCES ProductTypes(typeID) ON DELETE CASCADE,
    CONSTRAINT fk_ptp_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The product's channel (its brand is the channel's brand). Not in the grid's
-- "!" badge: every existing project predates it.
ALTER TABLE Projects
    ADD COLUMN channelID INT NULL,
    ADD CONSTRAINT fk_proj_channel FOREIGN KEY (channelID) REFERENCES Channels(channelID);

-- The marketing inputs every campaign needs (hook, audience) and the release
-- spine overrides. No holiday column: a project links to a SEASON through the
-- existing Details.season. No new date columns: escape rooms, Calculator and
-- Licence use the sql/035 dates.
ALTER TABLE Details
    ADD COLUMN hook             VARCHAR(300) NULL,
    ADD COLUMN audience         VARCHAR(300) NULL,
    ADD COLUMN spineOverride    ENUM('early_access','teaser_only','evergreen','none') NULL,
    ADD COLUMN evergreenCadence ENUM('monthly','quarterly') NULL;

-- Release platforms OTHER than Etsy and Patreon (those stay in releaseDate /
-- listing and patreonReleaseDate / patreonListing; PHP refuses rows for them).
CREATE TABLE IF NOT EXISTS ProductPlatforms (
    projectID    INT NOT NULL,
    platformID   INT NOT NULL,
    role         ENUM('early_access','launch','sustain','sale') NOT NULL DEFAULT 'launch',
    plannedDate  DATE NULL,
    listingUrl   VARCHAR(500) NULL,
    status       ENUM('planned','live','retired') NOT NULL DEFAULT 'planned',
    PRIMARY KEY (projectID, platformID),
    CONSTRAINT fk_pp_project  FOREIGN KEY (projectID)  REFERENCES Projects(projectID) ON DELETE CASCADE,
    CONSTRAINT fk_pp_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One row (id = 1). Every registry write bumps `version`; the feed sends it as
-- the ETag. The row itself is inserted by scripts/seed_registry.php.
CREATE TABLE IF NOT EXISTS RegistryMeta (
    id          TINYINT PRIMARY KEY DEFAULT 1,
    version     INT NOT NULL DEFAULT 1,
    updatedAt   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- What changed, from what, by whom (the surface, like changedBy elsewhere).
CREATE TABLE IF NOT EXISTS RegistryChangeLog (
    logID        INT AUTO_INCREMENT PRIMARY KEY,
    entityType   VARCHAR(30) NOT NULL,
    entityID     INT NOT NULL,
    action       ENUM('create','update','deactivate','reactivate') NOT NULL,
    oldValue     TEXT NULL,
    newValue     TEXT NULL,
    actor        VARCHAR(20) NOT NULL DEFAULT 'admin',
    changedAt    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_rcl_entity (entityType, entityID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Which feed consumer read what, so an unused token can be retired.
CREATE TABLE IF NOT EXISTS RegistryFeedLog (
    consumer     VARCHAR(30) NOT NULL,
    resource     VARCHAR(30) NOT NULL,
    lastSeenAt   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    hits         INT NOT NULL DEFAULT 0,
    PRIMARY KEY (consumer, resource)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

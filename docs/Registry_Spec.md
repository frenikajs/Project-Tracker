# Project Tracker — Registry, Events, Seasons & Holidays: Build Specification

**Version:** 1.3 — October 17, 2026 (1.2.1: seasons are date ranges linked to projects, holidays are dates linked to seasons; 1.3: **giveaways**, merged from the v1.3 draft and checked against the code, §4.3a, §11a, §14.9)
**Owner:** Frenika Devon
**Audience:** Claude Code (or any developer) working in the Project Tracker repo and in each consumer app's repo.
**Status:** Phases 1–2 built 2026-10-17 (Phase 1: schema, seed, Registry page, DoD profiles + own_site, seasons/holidays, project-form fields, channel backfill; Phase 2: token feed, MCP registry tools, health warnings + banner; Phase 3: Content Generator syncs its Brands from the registry and its timezone defaults to Chicago; Phase 4: `lib/priorities-sync.php` sends duration/mode/effort/impact + addedBy and files tasks under the channel's brand, Priorities warns on brands and has a data-fix script, Rainbow Organizer's brand pills and Beast Mode's products read the feed; Phase 5 (2026-10-18): the import resolves channel/platforms/type/season with warnings (`lib/registry-import.php`), `post_drafts` reaches the Content Generator's new `importdrafts` as drafts with an Approve & schedule step; Phase 6 (2026-10-18): Events and Giveaways tabs, `lib/events-giveaways.php` (one writer, share link, both mini-spines, cancel → close open tasks), giveaway import, health rows, four MCP writes, frenikadevon `giveaway.php` + `subscribe.php` giveaway mode; Phase 7 (2026-10-18): Metrics names + revenue by brand/channel, blog and landing label fixes, Puzzle Generator footer dropdown, Escape-Room and calculator registry clients, every app on America/Chicago with Escape-Room and Immersive keeping UTC storage; Phase 8 (2026-10-18): the puzzle, mysterygame and onlinemystery skills read the registry through `references/registry.md`, and `docs/skills-registry-contract.md` holds the blocks to paste into the three claude.ai-account skills). All phases built. Ready to build. v1.2 replaces v1.1 (`Downloads/Project_Tracker_Registry_Spec.md`). It was checked against the code of every app in `C:\Development` on Oct 17, 2026 and rewritten with Frenika's answers to the conflicts that check found (§0.2). Items still open are marked ⚠ and state the assumption the build uses.

---

## 0. Purpose

The same brand and product-line names are typed in at least five places (Content Generator's Brands list, Priorities' `project` field, Rainbow Organizer's brand pills, the skills' timeline JSON, MailerLite, plus the Escape-Room, calculator, Puzzle Generator and blog configs). They have drifted: Content Generator uses "Online Escape Rooms" and "Makers Profit Project / Calculator", Rainbow Organizer still offers "Simply Creative Parties", the blog labels MailerLite groups "VIP Mystery" and "VIP Party Club", and the skills write `brand: "Simply Creative Games"`. Content Generator silently skips an Image Queue line whose brand doesn't match exactly.

**Decision (Frenika, Oct 17, 2026): the Project Tracker (`projects.frenikadevon.com`) is the single source of truth for Brands, Channels, Platforms, Product Types, Events, Seasons (date ranges), Holidays (dates) and Giveaways. Every other app and every skill reads from it.**

This spec defines:

1. The new tracker data model, admin UI and seed data.
2. A token-authenticated **feed API** every app uses to read the registry.
3. New **MCP tools** so Claude and the skills read the registry at run time.
4. The exact change needed in each consuming app.
5. Extensions to the Project Data bundle import (new product fields; posts landing as drafts).
6. The events "mini-spine", the season/holiday date warnings, and **giveaways** (list-growth campaigns with their own mini-spine).
7. The contract the skills follow (validate every name before writing any JSON).
8. Migration, secrets, deploy order and acceptance tests.

**Principles for every section:**

- *Two copies of one fact can disagree.* Never add a second column for a fact that already has one. (This is why v1.2 has no `Details.holidayID` and no `ProductPhases` table: a project's seasonal link is the existing `Details.season`.)
- *Never compare strings across tables in SQL* (collation mismatches already bit this app). Join on integer IDs, or on a key compared to a bound parameter.
- *Values are stored as keys, not labels.*
- *Best-effort vs. loud:* a consumer outage must never break the consumer (use the last good cached copy); a name mismatch must never be silent.
- **Migrations:** numbered `sql/NNN_*.sql` files, applied from **Diagnostics > Database** (it runs any file whose `CREATE TABLE` / `ALTER TABLE … ADD COLUMN` isn't in the schema yet) or by hand. A file that only inserts data is never run by that page, so **seed data goes in `scripts/seed_registry.php`**, not in SQL.
- **Timezone:** every app uses **America/Chicago** (decision D22).

### 0.1 What was checked

v1.1 was written from the Dropbox docs and the ABOUT files. v1.2 was checked against the code in: Project-Tracker, Content, Priorities, Planner (Rainbow Organizer + Beast Mode), Metrics, Blog, frenikadevon (landing site), Simply-Business-Support, Simply-Creative-Experiences, Puzzles (Puzzle Vault), Puzzles-Creator (Puzzle Generator), Immersive, Escape-Room, Pricing-Calculator (Makers Profit Calculator), Sequence (Online Detective Portal), Order-Tracker and Mystery-Tracker. Each now has an ABOUT file with an "Integration contract" section dated 2026-10-17. `Mailing_List.md` (Oct 7, 2026) is the source for MailerLite group names and IDs.

`Technical_Reference.md` is still not fully read (the Dropbox reader truncated it in v1.1). Re-check its Imports 2–5 before building §10.

### 0.2 Decisions made Oct 17, 2026 after the code check (v1.2 changes)

| # | Question | Decision |
|---|---|---|
| A1 | "Online Sequence" vs "Online Mystery" | **Online Mystery** is the type name (as `sql/031` already made it). `Online Sequence` is a legacy alias. |
| A2 | Escape rooms, phases, `own_site` | Escape rooms **keep their current Definition of Done**. Phases are **read from the existing `Details` date columns** (beta start/end, early release date/price, access live). No `ProductPhases` table. |
| A3 | Calculator / Licence types | The type is named **Calculator** (not "Calculator Feature"). It follows the escape-room pattern: no Etsy release date, its own dates, its own DoD profile. ⚠ **Licence** was not answered; this spec treats it the same way as Calculator. |
| A4 | Holiday vs Season | **Two levels.** A **season** is a **date range** (e.g. Christmas season Nov 15 – Dec 25) and is what a **project** links to, through the existing `Details.season`. A **holiday** is a **date** (fixed, "2nd Sunday of May", Easter, offset, or entered by hand) and links to **one season**. Projects never link to a holiday directly. The missing holidays (**Easter, July 4, Christmas Advent**) are holidays; Easter gets a new season of its own, July 4 sits in Summer, Christmas Advent in Christmas. |
| A5 | Product types / DoD profiles | Use the **profile approach**, but the profiles are **today's rules in `config/dod.php`**, unchanged in behaviour. The hierarchy uses the existing **`ProductTypes.parentID`**. |
| A6 | MailerLite groups | `Mailing_List.md` is the truth (§14.5). The blog's labels and its extra "waiting list" group are wrong and get fixed. |
| A7 | Metrics names | Use Metrics' **keys** (`games`, `cm`, `sbs`; `puzzles`, `cm`; `mpc`, `escapes`), each attached to the Brand/Channel it belongs to. |
| A8 | Priorities fields | `api/marketing-sync.php` is fixed to send `duration`, `mode`, `effort`, `impact` (and `addedBy`). |
| A9 | Hard-coded names in other apps | **Puzzle Generator** gets a footer dropdown filled from the tracker. **Escape-Room** is the Simply Creative Escapes channel and **Pricing-Calculator** is the Makers Profit Calculator channel: both read their names from the registry. Sequence and Simply-Creative-Experiences are documented only (v2). |
| A11 | Giveaways (v1.3 draft) | Merged. Changed against the draft after the code check: a seasonal giveaway links to a **season** (not a holiday); the entry link is a **one-off `/go/` link** (not written over `Details.specialPage`); the per-giveaway MailerLite `source` needs a frenikadevon change; rest days come from the Priorities capacity model; writes use the `tracker:write` scope. See §4.3a, §9.5a, §11a. |
| A10 | Timezones | **All apps use America/Chicago**, including Order-Tracker (Europe/London today), Immersive and Escape-Room (UTC today) and the landing site's `LANDING_TIMEZONE` (US Eastern today). See §9.9 for how to switch an app that stores UTC without corrupting its data. |

---

## 1. Decisions (do not re-ask)

| # | Decision |
|---|---|
| D1 | Hierarchy is **Brand → Channel → Product → Product Type**. |
| D2 | Brands are exactly: **Simply Creative Experiences**, **Simply Art & Designs**, **Simply Business Support**. |
| D3 | "Frenika Devon" is the person/umbrella, **not a Brand**. It owns umbrella assets only (blog, Substack, link hub, MailerLite umbrella group, @frenikadevon TikTok, KDP author page). |
| D4 | Everywhere an app has a field called "brand", the value is a **Brand**, with one exception: business-level tasks may use the umbrella value `Frenika Devon` (§9.2). |
| D5 | Priorities convention stays: `category` = **product name**, `project` = **Brand**. |
| D6 | Rainbow Organizer's brand pills read the registry. "Simply Creative Parties" disappears from every dropdown. |
| D7 | Events, seasons, holidays and the brand/channel registry live **in the Project Tracker**. No Notion. |
| D8 | **Holidays** (dates) cover at least: Valentine's Day, Galentine's Day, Easter, Mother's Day, Father's Day, July 4, Back to School, Halloween, Thanksgiving, Black Friday, Christmas Advent (always **Dec 1–25**), Christmas, New Year's Day. Each belongs to a **season** (a date range). Seasons keep today's keys (`valentines` … `new-years`) plus `easter`; `Anytime` is a season with no range. Frenika enters/overrides any date or range in the tracker. |
| D9 | Pop-ups have no fixed date; each is entered as booked. Archmage's Tower is year-round (evergreen, monthly push). |
| D10 | Adding a pop-up triggers a **mini-spine**: announcement at T−14, capture-kit check T−10, countdown at T−3, Stories on the day, recap at T+1. |
| D11 | Claude warns when the next 90 days contain a season with no resolvable range, or a holiday with no resolvable date. |
| D12 | One release spine for every product (Thursday anchor); non-Etsy products skip early access (teaser → launch → sustain). |
| D13 | Required before any marketing is generated: release/anchor date(s), price, hook, audience, front door, channels/platforms, season range (if seasonal). |
| D14 | Imported posts land in Content Generator as **drafts** Frenika approves; Instagram never auto-queues (needs an image) and instead produces a Priorities task. |
| D15 | Claude is the only AI layer. No app gains an AI API key. |
| D16 | Content Generator's timezone is America/Chicago (already set in its local `config.php`; verify the live copy). |
| D17 | Every Product Type carries an **engine** tag (`recurring` / `high_ticket` / `catalog`). |
| D18 | A Channel can be **dormant** (`lifecycle='dormant'`, e.g. Colorfully Mindful until Year 3). Dormant channels stay in every list but raise no front-door/account warnings. |
| D19 | The `give-high-priority` skill is a read-only registry consumer (§13.1). |
| D20 | Creating a fourth Brand shows a confirmation citing Freedom Constraint #3 and raises an `info` health row. Allowed, not blocked. |
| D21 | Two non-evergreen launches in the same ISO week raise `launch_window_overlap`. |
| D22 | **Every app's timezone is America/Chicago** (A10). |
| D24 | **Giveaways are a first-class campaign type whose job is growing the email list.** Every giveaway has an email sign-up into the owning Channel's MailerLite group and may also offer **comment, tag and share** entries on social posts. Giveaway posts are the **Engagement** pillar, not Promo. |
| D25 | Giveaways follow the one spine: they start on the **Thursday anchor**, run 7 days (Thu → Wed 11:59 pm Central), the email goes out on the Wednesday send day, and the draw is the next Thursday. Defaults are config (`config/giveaways.php`). |
| D26 | Giveaways are planned and tracked in the Project Tracker (`Giveaways` table, Registry → Giveaways tab). Tasks go to Priorities, post copy lands as drafts, Claude proposes and Frenika approves. The registry stores **no entrant data, winner names, emails or entry counts**. |
| D23 | Products that are not sold on Etsy (Escape Room, Calculator, Licence) never store `Projects.releaseDate`, which **is** the Etsy release date and feeds Metrics' Etsy list (A2, A3). |

---

## 2. Open items

| # | Item | Assumption used |
|---|---|---|
| ⚠1 | Channel name: "Simply Creative **Parties**" in Frenika's list is the retired name. | Channel is **Simply Creative Puzzles**. |
| ⚠2 | "Maker's" vs "Makers". | **Makers Profit Calculator** (no apostrophe), matching `Mailing_List.md` and the domain. The landing site's label "Maker's Profit Calculator" is corrected (§9.5a). |
| ⚠3 | Art, books and Business Support's own products need channels. | Channels **Simply Art & Designs**, **Books & Journals**, **Simply Business Support**. |
| ⚠4 | Colorfully Mindful's parent brand. | **Simply Art & Designs** (per `Mailing_List.md`). |
| ⚠5 | Social handles. Brand_Reference lists per-brand handles; the Escape-Room site links Instagram and TikTok to `@simplycreativeparties`. | Seed from Brand_Reference (§14.4) and **Frenika verifies in the UI**. TikTok `@simplycreativeparties` is `pending_rename`. |
| ⚠6 | Front door for Simply Art & Designs is undecided. | `open_decision`, raises a health warning. |
| ⚠7 | Handles not found in the docs (Pinterest, Threads for Experiences, Substack). | `TBD` rows; Frenika fills them in. |
| ⚠8 | Recurring series (weekly Patreon drops, Hint Hotline, Crew Pick, Competition Engine, monthly themes). | Not modelled in v1; names only. |
| ⚠9 | Mystery early access. | Oct 17 decision: Printable Mystery and Online Mystery use `early_access`. Dropbox docs to update (§2.1). |
| ⚠10 | Archmage price. The Escape-Room code charges solo **$24.99 on sale / $29.99 regular**, group $34.99 / $39.99. | `Projects.price` stays the product's price; `Details.earlyReleasePrice` is the early price. The registry stores no prices. Frenika to confirm the number on the project. |
| ⚠11 | **Licence** type (A3). | Same profile and date pattern as Calculator. |
| ⚠12 | Default season ranges (§14.7) are a first draft: no document states them. | Seeded as listed; Frenika edits them on Registry → Seasons. Graduation and Back to School are `manual` (regional; entered each year). |
| ⚠13 | Sequence and Simply-Creative-Experiences hard-code brand/line names. | Documented in their ABOUT files; registry consumers in v2. |
| ⚠14 | **Prize type.** Not stated. | Digital prizes from the catalog (a Printable Mystery, an Elimination Puzzle, an Archmage's Tower access code, a month of Patreon): no cost, no shipping. Physical prizes allowed with `prizeKind='physical'` and an `info` row about shipping and eligibility. |
| ⚠15 | **Official rules and platform terms.** | The registry stores a `rulesUrl` and warns when a giveaway has none. A rules template (`Giveaway_Official_Rules.md`) is a later Dropbox deliverable. Claude is not a lawyer: have the template reviewed once, and check each platform's current promotion terms and any state rules before the first run. |
| ⚠16 | **Cadence limits.** No frequency given. | Never two giveaways live at once; **14 days** between a draw and the next start; a standalone giveaway doesn't overlap another product's T−7…T window. All warn, none blocks. `no_giveaway_90_days` nudges. |
| ⚠17 | **Entry method** (comment, tag, share). | An **email sign-up is required to win** (it is how the list grows); social actions earn **bonus entries** (default 1 each). `requireEmail=0` allows social-only entry and raises `giveaway_no_email`. Allowed actions per platform are the §14.9 matrix: **Facebook does not allow tag-a-friend or share-to-timeline entries.** |
| ⚠18 | **Winner selection and consolation.** | Random draw by hand, winner emailed personally, prize delivered by email, winner announced by first name or initial only with permission. Optional consolation (discount code or free sample) in the post-draw email. Frenika to confirm. |
| ⚠19 | **Per-giveaway signup `source`.** frenikadevon's `subscribe.php` takes `source` from the **group's** config entry, not from the page, and MailerLite keeps **one** `source` per subscriber, so a current subscriber who enters would have their original source overwritten. | frenikadevon gains a giveaway entry mode (§9.5a) that tags entrants without overwriting an existing source: a separate MailerLite field `giveaway` (set to the slug) is written on every entry, and `source` is set only for **new** subscribers. Frenika to confirm the field name. |
| ⚠20 | **Where a launch-teaser giveaway's tasks show.** The tracker's Action Items panel lists Priorities tasks whose `category` = the project name. | `category` = the **giveaway title** for list-builder and seasonal giveaways, and = the **linked product's name** for a launch teaser, so its tasks appear on that product's form beside the launch plan. |
| ⚠21 | **Rest days.** The v1.3 draft moved tasks off "Friday or Sunday (rest days)". Priorities' capacity model (`config/mcp.php` there) has **only Sunday** at 0 minutes (Friday 240, Saturday 120). | Tasks move off any day the Priorities capacity model rates 0 minutes (today: Sunday), read from that config, not hard-coded. If Friday is meant to be a rest day, change it in Priorities. |

### 2.1 Conflicts between your own documents (fix in Dropbox, not in code)

| # | Conflict | Fix |
|---|---|---|
| C1 | Mystery early access (⚠9). | Add the Patreon window to `Launch Timelines.md` Timeline A and `Business_Plan.md` "Mystery Games". |
| C2 | `Launch Timelines.md` Timeline B #5 says "landing page" for puzzles. | Reword to "Queue the puzzle shelf card". |
| C3 | Archmage price (⚠10). | Set `Projects.price` / `earlyReleasePrice`; update `Business_Plan.md`'s price register. |
| C4 | `Escape Room/_BRAND_OVERVIEW.md` lists four rooms; five are built. | Updated Oct 19, 2026, then the whole `Escape Room/` Dropbox folder was deleted the same day (D48). Still open: The Great Santa Search and the other unreleased rooms need project rows. |
| C5 | Threads posting days disagree. | `Posting_Strategy.md` picks one. |
| C6 | `Kanban_For_Your_Business.md` has four lanes. | Already true in the code and the tracker ABOUT. |
| C7 | Existing Priorities JSON puts a Channel name or "Frenika Devon" in `brand`. | Aliases and the umbrella rule (§9.2). |
| C8 | Docs call the puzzle line different names. | Registry names settle it. |
| C9 | Docs mix "holiday" and "season". | A season is a range a product belongs to; a holiday is a date inside one (A4). |

---

## 3. Vocabulary (use these words exactly in code, UI, JSON and docs)

| Term | Meaning | Examples | Never confuse with |
|---|---|---|---|
| **Brand** | One of three storefront identities. | Simply Creative Experiences | The "Frenika Devon" umbrella |
| **Channel** | A product line under a Brand. *(Frenika's word, not a marketing channel.)* | Simply Creative Puzzles, Simply Creative Games, Simply Creative Escapes | A **Platform** |
| **Platform** | Where something is sold, posted or sent. | Etsy, Patreon, Shopify, Amazon KDP, Own Website, Pop-up, Instagram, Facebook, Threads, TikTok, Pinterest, Substack, Email, Blog, Puzzle Shelf | A Channel |
| **Product** | One row in `Projects`. | "The Killer Is in the Ledger" | — |
| **Product Type** | The kind of product (a leaf in `ProductTypes`); drives to-dos, labels, DoD profile and spine. | Elimination Puzzle, Online Mystery, Escape Room, Calculator | A Kanban lane |
| **Kanban lane** | `Projects.lane`, the board swimlane (four lanes). **Unchanged.** | Lane 1 · Puzzles & Games | Content Generator "lanes" (those are Channels) |
| **Event** | A dated occasion Frenika attends. | A pop-up | A Season or Holiday |
| **Season** | A **date range** products are made and marketed for, stored by **key** in `Details.season`. | `christmas` (Nov 15 – Dec 25), `summer`, `anytime` | A Holiday |
| **Giveaway** | A time-boxed prize draw whose purpose is growing a Channel's MailerLite list: an email sign-up plus optional comment / tag / share entries. A row in `Giveaways`. | Spring Mystery Giveaway; a launch-teaser giveaway for an upcoming puzzle | A **front door** (the Channel's evergreen free offer), a **free gift** (`Details.freeOn`: a product given to everyone who joins a list, outside the DoD), or a Patreon contest (Competition Engine) |
| **Holiday** | A **date** (or short span) inside one season. Posts and countdowns key off it. Never linked to a project directly. | Christmas Day (Dec 25), Christmas Advent (Dec 1–25), Mother's Day | A Season |

**Collisions to document, not change** (each ABOUT says which meaning it uses — done Oct 17):

| Word | Where | Means there | In this spec |
|---|---|---|---|
| lane | Content Generator | A **brand/line** (`lanes`, `brand_accounts`) | A **Channel** (§9.1) |
| lane | Tracker `Projects.lane` | Kanban swimlane | "Kanban lane" |
| channel | `/go/<channel>/<slug>` | `etsy` / `patreon` / `link` (destination kind) | Not a Channel |
| channel | `ProjectUtmLinks.channel`, `config/utm.php` | A **Platform** (`tiktok`, `instagram`, … `purchase`) | Platform |
| puzzle_type | Puzzle Vault | Its own puzzle kinds | Not a Product Type |
| drop type | Puzzle Generator | Weekly Patreon drop kinds | Not a Product Type |
| game id | Escape-Room `rooms.game_id`, Metrics `metadata.game` | A room (`archmage`, `christmas`, …) | Should equal that room's project **slug** (§9.4) |
| shop / site / store | Metrics | Keys `games`, `cm`, `sbs` / `puzzles`, `cm` / `mpc`, `escapes` | Aliases on Channels (§14.5) |
| brand | Priorities `project`, Planner `brand` | A **Brand** (or `Frenika Devon`) | Brand |
| free / freebie | Tracker `Details.freeOn`, frenikadevon `/puzzles` and `/mystery` | The product every new subscriber of that page gets | Not a giveaway (nobody is drawn) |

**Hierarchy:**

```
Brand ──< Channel ──< Product (Projects row) ── Product Type (Details.productType = leaf name)
                         └──< Platforms it releases on (Etsy/Patreon via existing columns; others via ProductPlatforms)
Brand ──< Platform accounts            Umbrella ──< Platform accounts
Season (key, date range) ──< Holiday (date rule)     Season ──< SeasonDates by year     Holiday ──< HolidayDates by year
Event (pop-up, market)
```

---

## 4. Data model

Create **`sql/049_registry.sql`** (the next free number; `048_app_settings.sql` is the latest). Split it if it grows (e.g. `049_registry.sql`, `050_seasons_holidays.sql`, `051_events.sql`); each file must declare what it adds with ordinary `CREATE TABLE` / `ALTER TABLE … ADD COLUMN` so Diagnostics > Database can see and run it.

**Rules for the migration author**

- Same engine, charset and **collation** as `Projects`. Never join or compare on name strings.
- New tables use `AUTO_INCREMENT` (the `MAX()+1` rule is specific to `Projects`).
- Enforce "exactly one of" rules in PHP (CHECK constraints may not be enforced on this host).
- Every column added to `Details` gets a row in `DETAILS_COLUMN_MIGRATIONS` in `lib/schema.php`, and is written by its own **guarded UPDATE** in `api/details.php` (the pattern `season`, `notes`, `freeOn` use), so an un-migrated database still saves.
- Seed data goes in the idempotent `scripts/seed_registry.php` (§14).

### 4.1 Registry tables

```sql
CREATE TABLE Brands (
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
);

CREATE TABLE Channels (
  channelID        INT AUTO_INCREMENT PRIMARY KEY,
  brandID          INT NOT NULL,
  name             VARCHAR(100) NOT NULL,
  slug             VARCHAR(100) NOT NULL,
  description      VARCHAR(500) NULL,
  frontDoorName    VARCHAR(150) NULL,
  frontDoorUrl     VARCHAR(500) NULL,
  frontDoorStatus  ENUM('live','building','open_decision') NOT NULL DEFAULT 'open_decision',
  lifecycle        ENUM('active','dormant','planned') NOT NULL DEFAULT 'active',
  dormantUntil     VARCHAR(40) NULL,       -- display only, e.g. 'Year 3 (Aug 2028)'
  sortOrder        INT NOT NULL DEFAULT 0,
  isActive         TINYINT(1) NOT NULL DEFAULT 1,
  dateCreated      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lastUpdated      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_channel_name (name),
  UNIQUE KEY uq_channel_slug (slug),
  CONSTRAINT fk_channel_brand FOREIGN KEY (brandID) REFERENCES Brands(brandID)
);

CREATE TABLE Platforms (
  platformID   INT AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(100) NOT NULL,
  slug         VARCHAR(100) NOT NULL,
  kind         ENUM('sales','membership','social','email','owned_media','event') NOT NULL,
  automation   ENUM('auto','manual','none') NOT NULL DEFAULT 'manual',
  publisher    VARCHAR(50) NULL,           -- 'content_generator' | 'tracker' when automation='auto'
  charLimit    INT NULL,
  needsImage   TINYINT(1) NOT NULL DEFAULT 0,
  utmSource    VARCHAR(50) NULL,           -- read by the UTM generator before config/utm.php
  utmMedium    VARCHAR(50) NULL,
  notes        VARCHAR(500) NULL,
  sortOrder    INT NOT NULL DEFAULT 0,
  isActive     TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_platform_name (name),
  UNIQUE KEY uq_platform_slug (slug)
);

CREATE TABLE PlatformAccounts (
  accountID    INT AUTO_INCREMENT PRIMARY KEY,
  platformID   INT NOT NULL,
  ownerType    ENUM('umbrella','brand','channel') NOT NULL,
  brandID      INT NULL,                   -- set iff ownerType='brand'
  channelID    INT NULL,                   -- set iff ownerType='channel'
  handle       VARCHAR(150) NULL,
  url          VARCHAR(500) NULL,
  status       ENUM('active','planned','pending_rename','inactive') NOT NULL DEFAULT 'active',
  notes        VARCHAR(500) NULL,
  lastUpdated  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_pa_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID),
  CONSTRAINT fk_pa_brand    FOREIGN KEY (brandID)    REFERENCES Brands(brandID),
  CONSTRAINT fk_pa_channel  FOREIGN KEY (channelID)  REFERENCES Channels(channelID)
);
-- NEVER store tokens, passwords or API keys here.

CREATE TABLE RegistryAliases (
  aliasID      INT AUTO_INCREMENT PRIMARY KEY,
  entityType   ENUM('umbrella','brand','channel','platform','product_type','season','holiday') NOT NULL,
  entityID     INT NOT NULL,               -- 0 for the umbrella; typeID for product_type; seasonID / holidayID
  appKey       VARCHAR(50) NOT NULL,
  aliasValue   VARCHAR(255) NOT NULL,
  notes        VARCHAR(255) NULL,
  UNIQUE KEY uq_alias (entityType, appKey, aliasValue)
);
```

**`appKey` values** (`config/registry.php`, extendable without a migration):

| appKey | Meaning |
|---|---|
| `mailerlite_group_name` | Exact MailerLite group name (`Mailing_List.md`) |
| `mailerlite_group_id` | MailerLite group ID (an identifier, not a secret) |
| `landing_group_key` | The key in frenikadevon's `MAILERLITE_GROUPS` (`vip_puzzle`, `vip_mystery`, `escapes`, `business`, `calculator`, `art_club`, `mindful`, `newsletter`) |
| `content_generator` | Only when Content Generator must use a different string (target: none) |
| `legacy` | Old names importers recognise and flag. A legacy match is *accepted with a warning and the canonical name returned*. |
| `metrics_etsy_shop` | Metrics' Etsy shop key: `games`, `cm`, `sbs` |
| `metrics_patreon_site` | Metrics' Patreon site key: `puzzles`, `cm` |
| `metrics_stripe_store` | Metrics' Stripe store key: `mpc`, `escapes` |
| `blog_page_key` | The blog's `homepage-feed.php` page key: `frenikadevon`, `hello`, `experiences`, `support` |
| `signup_page_key` | frenikadevon's `MAILERLITE_PAGES` key: `subscribe`, `frenikadevon`, `hello`, `experiences`, `support` |

> **Rule:** with no alias, an app uses the canonical `name`. Aliases exist only where an app's string differs.

### 4.2 Product types and products

`ProductTypes` already has `typeID`, `typeName`, **`parentID`** (`sql/031`, one level deep), `sortOrder`, `createdAt`. A type with children is a heading; projects carry a leaf.

```sql
ALTER TABLE ProductTypes
  ADD COLUMN spineVariant ENUM('early_access','teaser_only','evergreen','none') NOT NULL DEFAULT 'teaser_only',
  ADD COLUMN defaultChannelID INT NULL,
  ADD COLUMN engine ENUM('recurring','high_ticket','catalog') NULL,
  ADD COLUMN dodProfile VARCHAR(30) NULL,   -- NULL = derive from the type name (§4.2a), so nothing changes before the seed runs
  ADD CONSTRAINT fk_pt_channel FOREIGN KEY (defaultChannelID) REFERENCES Channels(channelID);
-- Details.productType keeps storing the leaf's NAME (no FK). Never compare it to ProductTypes in SQL;
-- resolve the type in PHP (canonicalProductType(), then look the row up by bound parameter).

CREATE TABLE ProductTypePlatforms (
  typeID       INT NOT NULL,
  platformID   INT NOT NULL,
  role         ENUM('early_access','launch','sustain','sale') NOT NULL,
  sortOrder    INT NOT NULL DEFAULT 0,
  PRIMARY KEY (typeID, platformID),
  CONSTRAINT fk_ptp_type     FOREIGN KEY (typeID)     REFERENCES ProductTypes(typeID) ON DELETE CASCADE,
  CONSTRAINT fk_ptp_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID)
);

ALTER TABLE Projects
  ADD COLUMN channelID INT NULL,
  ADD CONSTRAINT fk_proj_channel FOREIGN KEY (channelID) REFERENCES Channels(channelID);

ALTER TABLE Details
  ADD COLUMN hook              VARCHAR(300) NULL,
  ADD COLUMN audience          VARCHAR(300) NULL,
  ADD COLUMN spineOverride     ENUM('early_access','teaser_only','evergreen','none') NULL,
  ADD COLUMN evergreenCadence  ENUM('monthly','quarterly') NULL;
-- NO holidayID: a project links to a SEASON (the existing Details.season); holidays link to seasons (A4).
-- NO new date columns: escape rooms, Calculator and Licence use the existing
-- betaStartDate / betaEndDate / earlyReleaseDate / earlyReleasePrice / accessLiveDate (sql/035).
-- Details.holiday (free text) stays orphaned; do not reuse it.

CREATE TABLE ProductPlatforms (           -- release platforms OTHER than Etsy and Patreon
  projectID    INT NOT NULL,
  platformID   INT NOT NULL,
  role         ENUM('early_access','launch','sustain','sale') NOT NULL DEFAULT 'launch',
  plannedDate  DATE NULL,
  listingUrl   VARCHAR(500) NULL,
  status       ENUM('planned','live','retired') NOT NULL DEFAULT 'planned',
  PRIMARY KEY (projectID, platformID),
  CONSTRAINT fk_pp_project  FOREIGN KEY (projectID)  REFERENCES Projects(projectID) ON DELETE CASCADE,
  CONSTRAINT fk_pp_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID)
);
-- PHP refuses rows for Etsy and Patreon (they live in releaseDate/listing and patreonReleaseDate/patreonListing).
```

**Phases (A2).** There is no phase table. The feed and the MCP tools **derive** `phases[]` from the `Details` columns `sql/035` already added, for any product whose profile is `escape_room` or `own_site`:

| phaseKey | From | To | Price |
|---|---|---|---|
| `beta` | `betaStartDate` | `betaEndDate` | — |
| `early_access` | `earlyReleaseDate` | the day before `accessLiveDate` (or open) | `earlyReleasePrice` |
| `live` | `accessLiveDate` | — | `Projects.price` |
| `price_change` | `accessLiveDate` (only when `earlyReleasePrice` ≠ `price`) | — | `Projects.price` |

The skill creates a High-priority Priorities task on the `price_change` date ("Change checkout to $X") plus one the day before (§13 rule 9).

**The server already clears an escape room's Etsy release date, listing and add-ons** (`clearEscapeRoomEtsyDate()` / `projectIsEscapeRoom()` in `lib/project-write.php`, and `api/details.php`), and `api/released-projects.php` excludes the type. **Extend all three to every type whose profile is `escape_room` or `own_site`** (Calculator, Licence), so none of them reaches Metrics' Etsy list (D23). On the form, the fields `ESCAPE_ROOM_NEVER_GROUPS` hides are hidden for `own_site` too, and the escape-room date fields (beta, early release, access live) are shown. Room # stays escape-room only.

**The anchor date (T).** No new release-date column. Computed **`anchorDate`**:

> `anchorDate` = `Projects.releaseDate` if set; otherwise the earliest `ProductPlatforms.plannedDate` with `role='launch'`; otherwise `Details.earlyReleaseDate`; otherwise `Details.accessLiveDate`; otherwise NULL.

Returned by the feed, the MCP tools and the readiness check.

### 4.2a Definition of Done profiles (A5)

**Profiles are a name for today's rules, not new rules.** `config/dod.php` keeps every rule it has now; the change is that `dodReviewMissing()` / `dodDoneMissing()` pick a **profile** first, then apply that profile's rows plus the cross-cutting modifiers. `js/dod.js`, `lib/insights.php` and the `isIncomplete` SQL in `api/projects.php` follow the same profile. **Change all four together.**

**Which profile a type uses:** `ProductTypes.dodProfile` if set; otherwise derived from the type name exactly as today (`isEscapeRoomType()`, `isEliminationPuzzleType()`, `isPuzzleType()`, `isOnlineMysteryType()`, `isPrintablesType()`, `isDigitalType()`), so a database where the seed hasn't run behaves identically. The derivation is the fallback forever; it is how a free-text `Details.productType` with no matching row is graded.

| Profile | Used by | Review rows (exactly today's rules) | Done adds | Grid `!` badge waives |
|---|---|---|---|---|
| `standard` | Printable Mystery, Interactive Mystery, Combo Mystery, Other, any unknown type | Etsy release date, Price, Landing page, Dropbox, Listing, Blurb | — | none |
| `online_mystery` | Online Mystery (alias Online Sequence) | `standard` + Access code + Sequence link | — | none |
| `puzzle` | Online Puzzle | Etsy release date, Price, Dropbox, Blurb, Solution code (no Landing page, no Listing) | Listing | `mockUps` |
| `elimination_puzzle` | Elimination Puzzle | `puzzle` + Patreon release date (waived by `isSpecial`) + Difficulty + Puzzle vault (only when the caller asked: tri-state `$ctx['puzzleVault']`) | Listing | `mockUps` |
| `printable` | Stickers, Trackers, Journal (parent Printables) | Etsy release date, Price, Dropbox, Listing, Blurb (no Landing page; never Special page) | — | none |
| `digital` | Digital | Etsy release date, Price, Dropbox, Listing, Blurb (no Landing page; never Special page; **never** Patreon live) | — | none |
| `escape_room` | Escape Room | `dodEscapeRoomReviewMissing()` unchanged: Room #, Room page, Price, Dropbox, Blurb, Beta testing window, Beta testing finished (end < today), Early release date, Early release price, Access live date | Access live date reached (≤ today) | `listing` |
| `own_site` | **Calculator**, **Licence** | The escape-room rules **without Room #**, with "Room page" labelled **Product page** (`Projects.landingPage`) | Access live date reached | `listing` |

**Cross-cutting modifiers, applied after the profile (all exist today):**

1. **Free gift** (`Details.freeOn` set): owes nothing at Review or Done; never badged. Applies to every profile.
2. **Patreon live**: required whenever `patreonReleaseDate` is set — except the `digital`, `escape_room` and `own_site` profiles.
3. **Special project** (`isSpecial`): requires Special page — except `printable`, `digital`, `escape_room`, `own_site`. In `elimination_puzzle` it also waives the Patreon release date.
4. **Done for every profile**: the four marketing flags Pinterest, Blog, Social media, Email.
5. **Channel** (new, §15 step 4): once the backfill is reviewed, `Channel` joins Review for every profile. Not part of the `!` badge.

The grid `!` badge keeps today's rule (Details row missing, or any of canva / dropbox / mockUps / listing / pinterest empty) minus the profile's waivers. A new type with no to-do templates raises the `type_no_templates` info row.

### 4.3 Seasons, holidays (A4) and events

**A season is a date range; a holiday is a date inside one season; a project links to a season.**

`config/seasons.php` today is a key → label list stored by key in `Details.season`. It becomes the `Seasons` table so seasons can carry ranges; **the keys never change** (they are what every project already stores).

```sql
CREATE TABLE Seasons (
  seasonID       INT AUTO_INCREMENT PRIMARY KEY,
  seasonKey      VARCHAR(50)  NOT NULL,       -- the value stored in Details.season
  label          VARCHAR(100) NOT NULL,       -- display text (may contain an apostrophe)
  rangeRule      ENUM('none','fixed','around_holidays','manual') NOT NULL DEFAULT 'manual',
  startMonth     TINYINT NULL,                -- fixed
  startDay       TINYINT NULL,                -- fixed
  endMonth       TINYINT NULL,                -- fixed (may be earlier than start: the range crosses New Year)
  endDay         TINYINT NULL,                -- fixed
  daysBefore     SMALLINT NULL,               -- around_holidays: start = first linked holiday - daysBefore
  daysAfter      SMALLINT NULL,               -- around_holidays: end   = last linked holiday's end + daysAfter
  leadWeeksMin   TINYINT NOT NULL DEFAULT 6,  -- seasonal listings go live 6–10 weeks before the season's peak
  leadWeeksMax   TINYINT NOT NULL DEFAULT 10,
  sortOrder      INT NOT NULL DEFAULT 0,
  isActive       TINYINT(1) NOT NULL DEFAULT 1,
  notes          VARCHAR(500) NULL,
  UNIQUE KEY uq_season_key (seasonKey)
);

CREATE TABLE SeasonDates (                  -- a manual range for one year; ALWAYS overrides the rule
  seasonID    INT NOT NULL,
  year        SMALLINT NOT NULL,            -- the year the range STARTS in
  startDate   DATE NOT NULL,
  endDate     DATE NOT NULL,
  PRIMARY KEY (seasonID, year),
  CONSTRAINT fk_sd_season FOREIGN KEY (seasonID) REFERENCES Seasons(seasonID) ON DELETE CASCADE
);

CREATE TABLE Holidays (
  holidayID      INT AUTO_INCREMENT PRIMARY KEY,
  holidayKey     VARCHAR(50)  NOT NULL,       -- lowercase-hyphenated, e.g. 'mothers-day'
  name           VARCHAR(100) NOT NULL,       -- display text
  seasonID       INT NOT NULL,                -- the ONE season this holiday belongs to
  dateRule       ENUM('fixed','nth_weekday','easter','offset','manual') NOT NULL DEFAULT 'manual',
  ruleMonth      TINYINT NULL,                -- fixed, nth_weekday
  ruleDay        TINYINT NULL,                -- fixed
  ruleNth        TINYINT NULL,                -- nth_weekday: 1..4, 5 = last
  ruleWeekday    TINYINT NULL,                -- nth_weekday: 0=Sun … 6=Sat
  ruleBaseKey    VARCHAR(50) NULL,            -- offset: another holiday's key
  ruleOffsetDays SMALLINT NULL,               -- offset: days after the base holiday
  durationDays   SMALLINT NOT NULL DEFAULT 1, -- Christmas Advent = 25
  isPeak         TINYINT(1) NOT NULL DEFAULT 0, -- the season's main holiday (the lead window counts back from it)
  sortOrder      INT NOT NULL DEFAULT 0,
  isActive       TINYINT(1) NOT NULL DEFAULT 1,
  notes          VARCHAR(500) NULL,
  UNIQUE KEY uq_holiday_key (holidayKey),
  CONSTRAINT fk_holiday_season FOREIGN KEY (seasonID) REFERENCES Seasons(seasonID)
);

CREATE TABLE HolidayDates (                 -- manual entries; ALWAYS override a rule-computed date
  holidayID   INT NOT NULL,
  year        SMALLINT NOT NULL,
  startDate   DATE NOT NULL,
  endDate     DATE NULL,
  PRIMARY KEY (holidayID, year),
  CONSTRAINT fk_hd_holiday FOREIGN KEY (holidayID) REFERENCES Holidays(holidayID) ON DELETE CASCADE
);
```

- **The `Seasons` table is the list.** The project form, `normalizeSeason()` and the import read it (active rows, `sortOrder`); `config/seasons.php` stays the **fallback** when the table doesn't exist yet, and the seed source. A season or holiday is deactivated, never deleted.
- **Projects link to seasons only** (`Details.season` = `seasonKey`). A project's holidays are the active holidays of its season.
- `Anytime` has `rangeRule='none'`: no range, no holidays, never warns.

**Holiday date rules** (`lib/seasons.php`, `holiday_dates_for(array $holiday, int $year): ?array` → `[start, end]`):

| dateRule | Meaning | Example |
|---|---|---|
| `fixed` | `ruleMonth`/`ruleDay` every year, span `durationDays` | Halloween 10/31; Christmas Advent 12/1 × 25 days |
| `nth_weekday` | Nth `ruleWeekday` of `ruleMonth` | Mother's Day = 2nd Sunday of May |
| `easter` | Western Easter Sunday | — |
| `offset` | `ruleOffsetDays` after holiday `ruleBaseKey` | Black Friday = Thanksgiving + 1 |
| `manual` | Only `HolidayDates` rows | Back to School day |

**Season range rules** (`season_range_for(array $season, int $year): ?array` → `[start, end]`):

| rangeRule | Meaning | Example |
|---|---|---|
| `none` | Never dated | Anytime |
| `fixed` | `startMonth/startDay` → `endMonth/endDay`; an end before the start means the range crosses New Year | Summer Jun 1 – Aug 31; New Year's Dec 26 – Jan 1 |
| `around_holidays` | From `daysBefore` before its earliest holiday to `daysAfter` after its latest holiday's end | Easter: 21 days before Easter → Easter; Mother's Day: 21 days before → the day |
| `manual` | Only `SeasonDates` rows | Graduation, Back to School |

`SeasonDates` / `HolidayDates` rows **always win**. A season's **peak** is its `isPeak` holiday (else its latest holiday, else the range start); the **lead window** is peak − `leadWeeksMax` weeks … peak − `leadWeeksMin` weeks. A holiday whose date falls outside its season's range for that year raises `holiday_outside_season`.

```sql
CREATE TABLE Events (
  eventID            INT AUTO_INCREMENT PRIMARY KEY,
  name               VARCHAR(200) NOT NULL,
  eventType          ENUM('popup','market','live_event','other') NOT NULL DEFAULT 'popup',
  brandID            INT NULL,
  startDate          DATE NOT NULL,
  endDate            DATE NULL,
  startTime          TIME NULL,
  endTime            TIME NULL,
  venue              VARCHAR(200) NULL,
  city               VARCHAR(100) NULL,
  status             ENUM('tentative','booked','done','cancelled') NOT NULL DEFAULT 'booked',
  captureKitChecked  TINYINT(1) NOT NULL DEFAULT 0,
  planGeneratedAt    DATETIME NULL,
  copyDraftedAt      DATETIME NULL,          -- set by the optional write tool when the skill has drafted the posts
  notes              TEXT NULL,
  dateCreated        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lastUpdated        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_event_brand FOREIGN KEY (brandID) REFERENCES Brands(brandID)
);
```

### 4.3a Giveaways (D24–D26)

```sql
CREATE TABLE Giveaways (
  giveawayID        INT AUTO_INCREMENT PRIMARY KEY,
  title             VARCHAR(200) NOT NULL,
  slug              VARCHAR(80)  NOT NULL,     -- lowercase-hyphenated; also the one-off link slug and UTM campaign
  kind              ENUM('list_builder','launch_teaser','seasonal') NOT NULL DEFAULT 'list_builder',
  channelID         INT NOT NULL,              -- whose list this grows; Brand is derived
  linkedProjectID   INT NULL,                  -- launch_teaser: the product being launched
  seasonID          INT NULL,                  -- seasonal: the season it rides on (its peak holiday sets the dates)
  prizeProjectID    INT NULL,                  -- preferred: a Product from the catalog
  prizeText         VARCHAR(255) NULL,         -- when the prize is not a Product (e.g. 'One month of Patreon')
  prizeKind         ENUM('digital','physical') NOT NULL DEFAULT 'digital',
  winnerCount       TINYINT NOT NULL DEFAULT 1,
  requireEmail      TINYINT(1) NOT NULL DEFAULT 1,   -- email sign-up required to be eligible to win (⚠17)
  entryGroupName    VARCHAR(100) NOT NULL,     -- MailerLite group NAME; must equal the Channel's mailerlite_group_name alias
  entryUrl          VARCHAR(500) NULL,         -- the sign-up page (the real URL behind the one-off link)
  linkID            INT NULL,                  -- the Links row for frenikadevon.com/go/giveaway-<slug> (see rules)
  rulesUrl          VARCHAR(500) NULL,
  eligibility       VARCHAR(255) NULL,         -- e.g. 'US residents 18+'
  startDate         DATE NOT NULL,             -- T (a Thursday by default)
  endDate           DATE NOT NULL,             -- E, inclusive, 11:59 pm Central
  drawDate          DATE NULL,                 -- default E+1
  status            ENUM('planned','live','drawn','delivered','cancelled') NOT NULL DEFAULT 'planned',
  deliveredAt       DATE NULL,
  planGeneratedAt   DATETIME NULL,             -- set when the mini-spine tasks were created (§11a)
  copyDraftedAt     DATETIME NULL,             -- set when the post_drafts were sent
  notes             TEXT NULL,
  dateCreated       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lastUpdated       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_giveaway_slug (slug),
  CONSTRAINT fk_gw_channel FOREIGN KEY (channelID)       REFERENCES Channels(channelID),
  CONSTRAINT fk_gw_linked  FOREIGN KEY (linkedProjectID) REFERENCES Projects(projectID) ON DELETE SET NULL,
  CONSTRAINT fk_gw_prize   FOREIGN KEY (prizeProjectID)  REFERENCES Projects(projectID) ON DELETE SET NULL,
  CONSTRAINT fk_gw_season  FOREIGN KEY (seasonID)        REFERENCES Seasons(seasonID)   ON DELETE SET NULL,
  CONSTRAINT fk_gw_link    FOREIGN KEY (linkID)          REFERENCES Links(linkID)       ON DELETE SET NULL
);

CREATE TABLE GiveawayEntryActions (          -- the social ways to earn entries, one row per (platform, action)
  giveawayID    INT NOT NULL,
  platformID    INT NOT NULL,                -- the host platform whose post carries the instruction
  action        ENUM('comment','tag_friend','share','like','follow') NOT NULL,
  bonusEntries  TINYINT NOT NULL DEFAULT 1,
  instruction   VARCHAR(255) NULL,           -- exact wording for posts and rules, e.g. 'Tag a friend in the comments'
  PRIMARY KEY (giveawayID, platformID, action),
  CONSTRAINT fk_gea_giveaway FOREIGN KEY (giveawayID) REFERENCES Giveaways(giveawayID) ON DELETE CASCADE,
  CONSTRAINT fk_gea_platform FOREIGN KEY (platformID) REFERENCES Platforms(platformID)
);
```

**Rules**

- **Entry actions** are checked against the §14.9 matrix. A disallowed combination (e.g. Facebook + `tag_friend`) is saved with a warning, raises `giveaway_action_not_allowed` and is returned in the feed with `allowed:false`, so skills never write copy asking for it. A host platform must be a `social` platform.
- **Drawing** is done by hand outside the tracker (§11a task): eligible entrants are people on the list with this giveaway's tag (when `requireEmail=1`) who also appear in the platform entries; bonus entries add weight. The tracker never collects comments, tags or shares.
- Exactly one of `prizeProjectID` / `prizeText`. Enforced in PHP.
- `entryGroupName` must equal the Channel's `mailerlite_group_name` alias (§14.5), else refused. A **dormant** Channel (D18) is refused with a reason. The Channel select only offers Channels with that alias.
- `kind='launch_teaser'`: `linkedProjectID` required; the window starts at or after **T−21** and the **draw is on or before T−8** (T = the product's `anchorDate`), so the winner gets the file when Patreon opens at T−7. A later draw raises `giveaway_after_launch`.
- `kind='seasonal'`: `seasonID` required. The draw should land before the season's lead window opens (peak − `leadWeeksMin` weeks, §4.3); a later draw raises `giveaway_after_lead_window` (info).
- **Status** moves `planned → live` (Mark live, or automatically shown as "should be live" after `startDate`; the tracker never changes status on its own), `live → drawn`, `drawn → delivered`. Set from the Giveaways tab or the MCP write.
- **Never stored:** entrant counts or lists, winner names or emails, MailerLite totals (Goals AI rule 22).
- **The entry link is a one-off link, not `Details.specialPage`.** Saving a giveaway with an `entryUrl` creates (or updates) a row in the existing `Links` table named after the giveaway with slug **`giveaway-<slug>`** (through `lib/links.php`), so the link to share is `frenikadevon.com/go/giveaway-<slug>`. Two reasons, both from the code: the `/go` redirector never reads `specialPage`, and **one-off links are the only `/go/` URLs whose clicks Metrics counts** (the redirector's beacon fires for the `link` channel). `specialPage` is left alone: on a special project it is the required front door, and on others it may already hold a bonus download. The platform-tagged variants (`linkUtmUrls()`) give each post its own tracked link.
- Giveaway slugs and one-off link slugs share the `giveaway-` prefix, so they never collide with a product's landing-page slug (both report to Metrics under the slug).

### 4.4 Audit and versioning

```sql
CREATE TABLE RegistryMeta (
  id          TINYINT PRIMARY KEY DEFAULT 1,
  version     INT NOT NULL DEFAULT 1,
  updatedAt   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
-- The row (id=1, version=1) is inserted by scripts/seed_registry.php, not by the migration.

CREATE TABLE RegistryChangeLog (
  logID        INT AUTO_INCREMENT PRIMARY KEY,
  entityType   VARCHAR(30) NOT NULL,
  entityID     INT NOT NULL,
  action       ENUM('create','update','deactivate','reactivate') NOT NULL,
  oldValue     TEXT NULL,
  newValue     TEXT NULL,
  actor        VARCHAR(20) NOT NULL DEFAULT 'admin',   -- 'admin' | 'AI' (same convention as changedBy)
  changedAt    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE RegistryFeedLog (             -- which consumer read what, so unused tokens can be retired
  consumer     VARCHAR(30) NOT NULL,
  resource     VARCHAR(30) NOT NULL,
  lastSeenAt   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  hits         INT NOT NULL DEFAULT 0,
  PRIMARY KEY (consumer, resource)
);
```

Every registry write (the tables above, `Seasons`/`SeasonDates`/`Holidays`/`HolidayDates`, `Giveaways`/`GiveawayEntryActions`, `ProductTypes` registry columns, `Projects.channelID`) runs in one transaction that bumps `RegistryMeta.version` and writes `RegistryChangeLog`.

---

## 5. Registry rules

1. **Stable IDs, mutable names.** On every Brand/Channel rename the UI shows *"These apps store this name as text and need updating: …"* (list in §9) and logs the change.
2. **No hard deletes.** `isActive = 0` only. Refuse deactivating a Brand with active Channels, or a Channel with products not in Done. Inactive entities stay in the feed with `isActive:false`.
3. **Name hygiene** (Brands, Channels, Platforms): no apostrophes, no leading/trailing or double spaces, ≤100 chars, `&` allowed. Season and holiday **keys** follow the same rule (lowercase-hyphenated); their **labels/names** may contain apostrophes.
4. **Matching key (suggestions only).** `matchKey(s)` = lowercase, trim, collapse whitespace, `&` → `and`, strip apostrophes. Exact-match consumers still receive the exact string.
5. **Resolution order** for `resolve_names` and the feed's validate helper: exact canonical → exact alias for that app → `legacy` alias (flag `legacy`) → matchKey suggestion (flag `suggest`) → `unknown`. Never auto-create from an import. For seasons and holidays, the key and the label both count as exact. A **holiday** given where a season is expected (e.g. an import's `season: "Mother's Day"` when the season label differs) resolves to **its season** with flag `alias`.
6. **Same-name Brand and Channel.** Every resolve call names the expected `entityType`.

---

## 6. Tracker admin UI

Conventions: vanilla PHP/JS, `requireAuth()` / `requireAuthRedirect()`, `config/errors.php`, `.php` endpoints, `{ "error": "…" }` with the HTTP status. **Every new page prints `<?= csrfMetaTag() ?>` and loads `js/csrf.js` before its other scripts**, and links every `.js`/`.css` with `?v=<?= filemtime(...) ?>`.

**New page:** `registry.php` + `js/registry.js`, linked from the grid and board headers ("Registry"). Tabs:

| Tab | Content |
|---|---|
| **Brands & Channels** | Tree Brand → Channels. Add / rename / reorder / deactivate. Per channel: front door (name, URL, status), lifecycle. Aliases inline (MailerLite group name + ID, Metrics keys, legacy names). |
| **Platforms & Accounts** | Platforms, listed in three groups derived from `kind` (`PLATFORM_GROUPS` in `config/registry.php`, Oct 18, 2026): **Sales Platforms** (sales, membership, event), **Social Media Platforms** (social), **Email & Owned Media** (email, owned_media). Each platform: kind, automation, publisher, char limit, needs image, UTM source/medium. Accounts: platform × owner × handle × URL × status. |
| **Product Types** | The two-level list (moved here from Diagnostics > Types, with a link left on Diagnostics) plus spine variant, engine, DoD profile, default channel, default platforms with roles. |
| **Seasons & Holidays** | Each season with its range rule and, nested under it, its holidays with their date rules. A year grid (this year and next) showing each season's range and each holiday's date, computed vs manual; **missing ones highlighted**. Entering a range writes `SeasonDates`; entering a date writes `HolidayDates`. A holiday can be moved to another season. |
| **Events** | List + calendar. Add event (name, type, brand, dates, times, venue, city, status, capture-kit). Mini-spine status (§11). |
| **Giveaways** | List + calendar. Add / edit (title, kind, Channel, prize, linked product or season, dates, entry URL, rules URL, eligibility, require email, entry actions per platform with bonus entries and wording, disallowed ones flagged inline). Status buttons (Mark live, Mark drawn, Mark delivered, Cancel). Shows the one-off link to share, the mini-spine status (§11a) and "Copy drafted?". |
| **Health** | §12 warnings, also a banner on the grid and board when any `warn` row exists. |

**Project form changes** (`project-form.php`, `js/project-form.js`):

- **Channel** select grouped by Brand, pre-filled from the type's default channel on a new project. Required at Review only after the backfill (§15). Not in the `!` badge.
- New fields: **Hook**, **Audience**, **Spine override**, **Evergreen cadence**. (No Holiday field: the existing **Season** select is the seasonal link; beside it the form shows this year's range and the season's holidays with their dates.)
- **Other platforms** panel for `ProductPlatforms`, pre-filled from the type's defaults.
- For `own_site` types (Calculator, Licence): the escape-room date fields, Product page label, Etsy fields hidden.
- Read-only **Anchor date (T)** with how it was derived, and a read-only **Readiness** panel (§12).

**UTM:** the generator reads `Platforms WHERE utmSource IS NOT NULL AND isActive=1` first and falls back to `config/utm.php`. Seed the `purchase` link (`utm_medium=product`) as a platform row "Purchase (in-product link)", kind `owned_media`, so nothing is lost.

---

## 7. Feed API (every app reads through this)

### 7.1 Endpoint

`GET https://projects.frenikadevon.com/api/registry-feed.php`

Same pattern as `api/released-projects.php`: requires `config/errors.php` + `config/db.php`, **not** `config/auth_check.php` (no session); `X-Api-Token`; fails closed on an unset or `CHANGE_ME` token.

**Tokens, one per consumer**, in gitignored `config/integrations.php`:

```php
const REGISTRY_FEED_TOKENS = [
  'content_generator' => 'CHANGE_ME',
  'priorities'        => 'CHANGE_ME',
  'planner'           => 'CHANGE_ME',   // Rainbow Organizer + Beast Mode
  'metrics'           => 'CHANGE_ME',
  'blog'              => 'CHANGE_ME',
  'landing'           => 'CHANGE_ME',   // frenikadevon.com
  'puzzles'           => 'CHANGE_ME',   // Puzzle Vault + Puzzle Generator (footer dropdown)
  'escapes'           => 'CHANGE_ME',   // Escape-Room
  'calculator'        => 'CHANGE_ME',   // Pricing-Calculator
  'reveal'            => 'CHANGE_ME',   // Reveal (added 2026-10-19)
];
```

Each request upserts `RegistryFeedLog`. Rate limit 60 requests/minute per token (file counter under `flock()`, like `lib/login-throttle.php`).

| Param | Values | Notes |
|---|---|---|
| `resource` | `all` (default) · `brands` · `channels` · `platforms` · `accounts` · `product-types` · `seasons` (each with its `holidays[]`) · `holidays` · `events` · `giveaways` · `giveaway-stats` · `products` | `all` = everything except `events`, `products` and `giveaway-stats` |
| `from`, `to` | `YYYY-MM-DD` | `events`, `seasons`, `holidays`, `giveaways`, `giveaway-stats` (default −30 … +120 days) |
| `giveaway` | slug or id | `giveaway-stats` only: one giveaway, whatever its dates. Each row is `{id, slug, title, brand, channel, status, startDate, endDate, drawDate, entryUrl, shareLink, statistics}`; `statistics` = `{counted, visits, visitors, entries, newSubscribers, entryRate, sources[], days[]}` read from frenikadevon.com (cached 60s), or `null` with top-level `statistics.available: false` + `reason` |
| `year` | `YYYY` | `seasons`, `holidays` |
| `status` | comma list | `products` |
| `app` | consumer name | Resolves aliases for that app (`appName`) |

`version` in the body and `ETag: "<version>"`; honour `If-None-Match` → `304`. Errors: `401` bad/missing token, `405` non-GET, `429` rate limit, `503` token not configured, `500` generic (detail logged, never sent).

### 7.2 Response shape (`resource=all`)

```json
{
  "ok": true,
  "version": 42,
  "generatedAt": "2026-10-17T13:25:00-05:00",
  "timezone": "America/Chicago",
  "umbrella": { "name": "Frenika Devon",
                "aliases": { "mailerlite_group_name": "Frenika Devon", "mailerlite_group_id": "192293723684472178",
                             "blog_page_key": ["frenikadevon", "hello"] },
                "accounts": [ { "platform": "TikTok", "handle": "@frenikadevon", "status": "active" } ] },
  "brands": [
    { "id": 1, "name": "Simply Creative Experiences", "slug": "simply-creative-experiences",
      "isActive": true, "sortOrder": 1, "appName": "Simply Creative Experiences",
      "aliases": { "blog_page_key": "experiences", "signup_page_key": "experiences", "legacy": ["Simply Creative Parties"] } }
  ],
  "channels": [
    { "id": 1, "brandId": 1, "brandName": "Simply Creative Experiences",
      "name": "Simply Creative Puzzles", "slug": "simply-creative-puzzles", "appName": "Simply Creative Puzzles",
      "lifecycle": "active",
      "frontDoor": { "name": "Free mini-mystery", "url": null, "status": "live" },
      "aliases": { "mailerlite_group_name": "Puzzle Lovers", "mailerlite_group_id": "197086839406855984",
                   "landing_group_key": "vip_puzzle", "metrics_patreon_site": "puzzles", "legacy": [] },
      "accounts": [ { "platform": "Patreon", "url": "https://www.patreon.com/SimplyCreativePuzzles",
                      "status": "active", "inheritedFrom": "channel" } ],
      "isActive": true }
  ],
  "platforms": [
    { "id": 3, "name": "Threads", "slug": "threads", "kind": "social", "automation": "auto",
      "publisher": "content_generator", "charLimit": 500, "needsImage": false,
      "utmSource": "threads", "utmMedium": "social" } ],
  "productTypes": [
    { "id": 5, "name": "Elimination Puzzle", "parent": "Puzzle", "spineVariant": "early_access",
      "engine": "catalog", "dodProfile": "elimination_puzzle", "defaultChannel": "Simply Creative Puzzles",
      "defaultPlatforms": [ { "platform": "Patreon", "role": "early_access" },
                            { "platform": "Etsy", "role": "launch" },
                            { "platform": "Puzzle Shelf", "role": "launch" } ],
      "legacyNames": [] } ],
  "seasons": [
    { "id": 12, "key": "christmas", "label": "Christmas", "rangeRule": "fixed",
      "range": { "start": "2026-11-15", "end": "2026-12-25", "source": "rule" },
      "peak": "2026-12-25", "leadWindow": { "from": "2026-10-16", "to": "2026-11-13" },
      "holidays": [
        { "id": 14, "key": "christmas-advent", "name": "Christmas Advent", "dateRule": "fixed",
          "start": "2026-12-01", "end": "2026-12-25", "dateSource": "rule", "isPeak": false },
        { "id": 15, "key": "christmas-day", "name": "Christmas Day", "dateRule": "fixed",
          "start": "2026-12-25", "end": null, "dateSource": "rule", "isPeak": true } ] } ]
}
```

`accounts[].inheritedFrom` is `channel`, `brand` or `umbrella`.

**`resource=products`**, per project: `id`, `name`, `slug`, `status`, `brand`, `channel`, `productType`, `dodProfile`, `engine`, `spineVariant` (override → type), `price`, `anchorDate`, `releaseDate` (Etsy), `patreonReleaseDate`, `platforms[]` (Etsy, Patreon and `ProductPlatforms` merged), `phases[]` (§4.2, derived), `landingPage`, `season` (key, label, this year's range, its holidays with dates), `hook`, `audience`, `frontDoor`, `evergreenCadence`, `roomNumber` (escape rooms), `readiness` (`ok` + `missing[]`).

**`resource=events`**: events in `[from, to]` with `miniSpine` status (`planGeneratedAt`, `copyDraftedAt`).

**`resource=giveaways`**: giveaways in `[from, to]` with `slug`, `title`, `kind`, `brand`, `channel`, `prize`, `linkedProduct`, `season`, dates, `status`, `entryGroupName`, `entryUrl`, `shareLink` (the `/go/giveaway-<slug>` URL), `rulesUrl`, `eligibility`, `requireEmail`, `entryActions[]` (`platform`, `action`, `bonusEntries`, `instruction`, `allowed`), `miniSpine` and `copyDraftedAt`. **Never any entrant data.** `resource=all` adds the giveaways of the next 120 days and `giveawayRules` (the §14.9 matrix), so skills read allowed actions from the registry.

### 7.3 Additive change to the Metrics feed

`api/released-projects.php` gains `brand` and `channel` per row (and per room in `rooms`). Existing fields, and the "only projects with an Etsy release date" rule, are unchanged. The exclusion of escape rooms widens to the `own_site` profile.

### 7.4 Shared PHP

- `lib/registry.php`: `registry_snapshot($app = null)`, `registry_resolve($entityType, $value, $app = null)`, `registry_product($projectId)`, `product_readiness($projectId)`, `product_anchor_date()`, `product_phases()`, `registry_health()`, `registry_bump_version($pdo, $entityType, $id, $action, $old, $new, $actor)`.
- `lib/seasons.php`: `seasons_all()` (table, falling back to `config/seasons.php`), `season_range_for()`, `holiday_dates_for()`, `season_peak()`, `season_resolve($keyOrLabel)` (accepts a holiday and returns its season).
- `lib/priorities-sync.php`: the direct-SQL Priorities writer extracted from `api/marketing-sync.php` (§9.2, §11).

---

## 8. MCP tools (Claude and the skills)

Add to `mcp.php` using `lib/registry.php`. Read tools need `tracker:read`; write tools need **`tracker:write`** (the existing scope, granted on the consent screen or by `bridge_scopes`). Update `docs/MCP.md`. After deploy, remove and re-add the connector in claude.ai and restart Claude Desktop/Code.

| Tool | Input | Returns |
|---|---|---|
| `get_registry` | `{ app? }` | The `resource=all` payload |
| `resolve_names` | `{ items: [{ type: "brand"\|"channel"\|"platform"\|"product_type"\|"season"\|"holiday"\|"product", value, app? }] }` | Per item: `status` (`exact`/`alias`/`legacy`/`suggest`/`unknown`), `canonical`, `appName`, `id`, `suggestions[]` |
| `get_product_readiness` | `{ projectId \| slug }` | `{ ok, missing[], anchorDate, effectiveSpine, platforms, phases, frontDoor, season }` |
| `get_seasons` | `{ year?, withinDays? }` | Seasons with their range, `source` (`rule`/`manual`/`missing`/`none`), peak and lead window, each with its holidays and their dates |
| `get_events` | `{ from?, to?, type?, needsPlan? }` | Events; `needsPlan=true` → booked events whose copy isn't drafted |
| `get_giveaways` | `{ from?, to?, status?, needsPlan?, needsCopy? }` | Giveaways; `needsPlan` → tasks not created; `needsCopy` → posts/entry-page copy not drafted |
| `get_upcoming_dates` | `{ days: 120 }` | One sorted list: giveaway start / end / draw dates, season starts/ends, holiday dates, events, Etsy/Patreon/other-platform releases, phase starts and price changes, evergreen pushes due |
| `get_registry_health` | `{}` | §12 warnings |
| `add_event` *(write)* | `{ name, type, brand, startDate, …, dry_run? }` | Creates an event and runs the mini-spine (§11) |
| `set_season_range` *(write)* | `{ season, year, startDate, endDate, dry_run? }` | Writes `SeasonDates` |
| `set_holiday_date` *(write)* | `{ holiday, year, startDate, endDate?, dry_run? }` | Writes `HolidayDates` |
| `mark_event_copy_drafted` *(write)* | `{ eventId, dry_run? }` | Sets `copyDraftedAt` |
| `add_giveaway` *(write)* | `{ …§4.3a fields, entryActions[], dry_run? }` | Creates a giveaway (and its one-off link and §11a tasks) |
| `set_giveaway_status` *(write)* | `{ giveaway, status?, copyDrafted?, dry_run? }` | Moves it `live → drawn → delivered` / `cancelled`; can set `copyDraftedAt` |

Writes stamp `actor='AI'`, return the previous value and an `undo`, and support `dry_run` (same discipline as the existing three write tools).

---

## 9. What each app must change

**Shared client pattern (every PHP consumer):** `includes/registry_client.php` (or the app's equivalent folder), ≈60 lines:

```php
function registry_get(string $resource = 'all'): array {
  $cache = load_cache($resource);                       // JSON file outside the web root
  if ($cache && $cache['fetched_at'] > time() - 3600) return $cache['data'];
  $r = http_get(REGISTRY_URL . "?resource=$resource&app=" . APP_KEY,
                ['X-Api-Token: ' . REGISTRY_TOKEN, 'If-None-Match: "' . ($cache['version'] ?? '') . '"'],
                $timeout = 3);
  if ($r->status === 304) { touch_cache($resource); return $cache['data']; }
  if ($r->status === 200) { save_cache($resource, $r->json); return $r->json; }
  record_sync_error($r);                                // shown on an admin screen
  return $cache['data'] ?? [];                          // outage ⇒ last good copy
}
function registry_valid_names(string $type): array;
```

Rules: 3-second timeout, refresh when >1 hour old or on **Refresh**, never write to the tracker, never block a page on a failed fetch, keep the previous hard-coded values as the fallback behind `registry_enabled` (default off until verified).

### 9.1 Content Generator — highest priority

1. **Timezone:** `app_timezone` is already `America/Chicago` in the local `config.php`. Verify the live copy; if it isn't, follow §9.9 (list every `scheduled` post and confirm its Chicago time).
2. **Lanes become registry-managed.** Add `registry_channel_id` (nullable INT) to `lanes`. On Brands panel open and on the hourly staleness check, upsert lanes from the feed's `channels` by `registry_channel_id` (create missing; rename through the existing `save_lane` rename logic so queued posts, quick posts, replies, image lines, `brand_accounts` and tokens follow; deactivate when `isActive=false`). The name field becomes read-only: "Managed in Project Tracker → Registry".
3. **First sync = rename map**, stored as `legacy` aliases:

   | Current lane | Becomes |
   |---|---|
   | Colorfully Mindful | Colorfully Mindful |
   | Books & Journals | Books & Journals |
   | Art & Creative Experiences | Simply Art & Designs |
   | Simply Creative Games | Simply Creative Games |
   | Simply Creative Puzzles | Simply Creative Puzzles |
   | Online Escape Rooms | Simply Creative Escapes |
   | Makers Profit Project / Calculator | Makers Profit Calculator |
   | Simply Business Support | Simply Business Support |

4. `brand_accounts` stays keyed by lane; show the registry's handle beside each connection.
5. **Import validation:** Threads Posts / Image Queue (`brand`/`lane`) and Content Calendar (`product`) keep exact matching, but warnings say *"unknown brand — did you mean X?"* and name legacy matches.
6. **`importdrafts`** endpoint — §10.2.
7. `projects_db` stays (read-only product list).
8. **`default_lanes()`** reads the feed's channels (cached copy as fallback). A fresh install must never recreate "Online Escape Rooms".
9. Verify the rename with a before/after row count per lane (test 15).
10. **Giveaway posts:** `importdrafts` accepts an optional `giveaway` (slug) per item, stored in a new nullable `posts.giveaway` column; the Posts page can filter by it so a giveaway's drafts are approved together.

### 9.2 Priorities / Simply Dailies

- **No schema change.** `project` = Brand; `category` = product name.
- **Import soft-validation:** `import_preview.php` adds per-row `warnings[]` (amber, never blocking) when `brand` isn't an active Brand or `Frenika Devon`, or `category` isn't a known product or plain admin category.
- **Autocomplete:** `get_projects.php` returns registry Brand names first, then distinct names in use.
- **One-time data fix** (after backup):

  | Old `project` | New |
  |---|---|
  | Simply Creative Parties, Simply Creative Games, Simply Creative Puzzles, Simply Creative Escapes | Simply Creative Experiences |
  | Colorfully Mindful, Simply Art & Designs, Books & Journals | Simply Art & Designs |
  | Makers Profit Calculator, Simply Business Support | Simply Business Support |
  | Frenika Devon | leave (umbrella) |
  | anything else | leave, list for review |

- **Tracker side — `api/marketing-sync.php` (A8):** move the writer into `lib/priorities-sync.php` and (a) send **`duration`**, **`mode`**, **`effort`**, **`impact`** from each item, normalised with the same rules as Priorities' `import_helpers.php` (duration labels → minutes; mode in `work|business|family|carpool|home`; effort 1–20; impact 1–5; invalid → NULL with a warning), defaulting `mode` to `business`; (b) set **`addedBy = 'Project Tracker'`** (probe for the column); (c) set `project` = the Brand of the product's Channel when the product has one, overriding the JSON's `brand` with a warning if they differ.

### 9.3 Rainbow Organizer / Planner (+ Beast Mode)

- **Brand pills:** `brand_options()` returns `registry_get('brands')` active names + `Frenika Devon` + `Other` (fallback: the current list with "Simply Creative Parties" replaced by "Simply Creative Experiences").
- **Data fix:** `UPDATE tasks SET brand='Simply Creative Experiences' WHERE brand='Simply Creative Parties'`; list other strays.
- **Beast Mode products:** `bm_sync_projects()` reads `resource=products&status=Done,Review,In Progress` instead of MySQL. `bm_products` gains `brand`, `channel`, `anchor_date`, `hook`, `audience`, `front_door_url`. Then delete `config/projects_db.php`.
- **Timezone:** already America/Chicago.
- Config: `registry_url`, `registry_token`, `app_key = 'planner'`, `registry_enabled`.

### 9.4 Metrics (A7)

- Keep the stored keys. The registry attaches them to Channels (§14.5): Etsy `games` → Simply Creative Games, `cm` → Colorfully Mindful, `sbs` → Simply Business Support; Patreon `puzzles` → Simply Creative Puzzles, `cm` → Colorfully Mindful; Stripe `mpc` → Makers Profit Calculator, `escapes` → Simply Creative Escapes.
- `lib/snapshot.php`'s display names come from the feed (by those keys), falling back to the current arrays. The snapshot groups revenue by **Brand and Channel** using the new `brand`/`channel` fields from `released-projects.php` and the key aliases.
- **Escape rooms:** Metrics maps a Stripe sale's `metadata.game` to a room through `config['stripe']['escapes']['game_rooms']`, else a tracker room **whose slug equals the game id**. Every escape-room project's slug must equal its Escape-Room game id (`archmage`, `nineties`, `casino`, `bigtop`, `christmas`) or be listed in `game_rooms`. Health row `room_slug_not_game_id` (info) lists rooms that don't match a known game id.
- Email list: total only. Timezone already Chicago.

### 9.5 Blog

- **Fix the MailerLite labels (A6)** in `config.php` `MAILERLITE_GROUPS` to the names in `Mailing_List.md`: `194257382873761427` → Mystery Fans, `174628163004925394` → Simply Art Club, `192293723684472178` → Frenika Devon. Remove `192246846847976489` ("Maker Profit Calculator - Waiting List"), which is not a group in `Mailing_List.md`, **after** checking no post still has it selected (re-point any to Makers Profit Calculator `192207411593873257`). Add a comment pointing to the registry as the source; a feed-driven list is v2.
- `homepage-feed.php` page keys are `blog_page_key` aliases. Health row `brand_no_blog_page_key` (info) lists a Brand without one.
- Blog Post Import `categories` are free tags; skills may suggest Brand/Channel names but unknown categories are fine.
- The Blog platform is `automation='auto'`, `publisher='tracker'` **for puzzle-typed products only** (via `project-api.php`); a note on the platform row, not a second row.
- Timezone already Chicago.

### 9.5a Landing site (frenikadevon.com)

- **`LANDING_TIMEZONE` → `America/Chicago` (A10).** Before switching, list every `games/*.json` `launchDate`; a launch stored as midnight now opens one hour later than before. Re-save any page whose cut-over time matters.
- `mailerlite_config.php`: correct the calculator label "Maker's Profit Calculator" → **Makers Profit Calculator** (⚠2). Every `mlName` already matches `Mailing_List.md`. Extend `mailerlite-groups-check.php` (v2) to compare against the feed.
- Shelf cards and catalog join on `Projects.slug`; unchanged.
- **Giveaway entry pages** (⚠19). `subscribe.php` today takes the MailerLite `source` from the **group's** config entry. Add a giveaway entry mode: a POSTed `giveaway` slug is checked against the registry feed (token `landing`; only `planned`/`live` giveaways inside their window are accepted, else a friendly "this giveaway has closed"); the subscriber is added to the giveaway's Channel group, a MailerLite field **`giveaway`** is set to the slug on every entry, and `source` is set to `giveaway-<slug>` **only for a new subscriber** (MailerLite keeps one source; overwriting a current subscriber's would break the funnel's source segments). The page states the rules link, the eligibility line, that entering joins the list, and every way to earn entries in each action's `instruction` wording. v1: one hand-built page per giveaway using a shared include; v2: the page is generated from the feed.
- **Count entry-page visits:** the entry page includes `lib/metrics-beacon.php` with slug `giveaway-<slug>` (as `mystery-landing.php` does), so UTM-tagged visits reach Metrics beside the one-off link's click count.
- `landing-api.php` / `puzzle-api.php` / `catalog-sync-api.php`: no change in v1.

### 9.5b Simply Business Support site

No change: it no longer stores a MailerLite group (signups go through frenikadevon's page key `support`). Document only.

### 9.5c Puzzle apps

- **Puzzle Vault:** `puzzle_type` is its own vocabulary; left alone. The hard-coded brand link list in `play/rules.php` and `fun/index.php` is a v2 consumer.
- **Puzzle Generator (A9):** the Mystery Pack **footer** becomes a dropdown on the Mystery Pack tab, filled from the registry (`registry_get('all')` through the server, token `puzzles`): the umbrella `Frenika Devon`, each active Brand, and each active Channel grouped under its Brand, values = canonical names. An imported pack whose `footer` isn't in the list is shown with a warning and the matchKey suggestion (legacy "Simply Creative Parties" → Simply Creative Experiences). Fix the two sample files (`docs/examples/mystery-pack-template.json`, `The_Golden_Shriek_pack.json`). Fallback when the registry is unreachable: the cached list, then free text.

### 9.6 Escape-Room (A9)

- It is the **Simply Creative Escapes** channel. Add the registry client (token `escapes`); read the channel's display name, MailerLite group ID (alias) and social accounts from the feed, falling back to `api/config.php` (`MAILERLITE_GROUP_ID`, `SOCIAL_*`).
- The social links today point Instagram and TikTok at `@simplycreativeparties` (⚠5); once the registry is filled, they come from it.
- Game ids are the room identifiers Metrics keys on (§9.4).
- **Timezone → Chicago** per §9.9 (it stores UTC on purpose).

### 9.7 Pricing-Calculator (A9)

- It is the **Makers Profit Calculator** channel. Add the registry client (token `calculator`); read the product name, MailerLite group ID and social links from the feed with the current config as fallback (app `src/Newsletter.php` and `landing/index.php`).
- **Timezone:** set `date_default_timezone_set('America/Chicago')` in `src/bootstrap.php` (it sets none today).

### 9.8 Other apps

| App | Change |
|---|---|
| Simply-Creative-Experiences | Documented only (⚠13). Timezone: set Chicago (none set today). |
| Sequence | Documented only (⚠13). Already Chicago. |
| Immersive | Timezone → Chicago per §9.9 (UTC today). `SHARE_BRAND` default stays `Simply Creative Games` (a Channel name; valid). |
| Order-Tracker | `BUSINESS_TIMEZONE` → `America/Chicago` (JSON storage; no data conversion needed beyond the daily reset hour). |
| Mystery-Tracker | Set `date_default_timezone_set('America/Chicago')` (none set today). |

### 9.9 Switching an app to America/Chicago without corrupting data (A10)

Apps that **store** timestamps as UTC strings (Escape-Room, Immersive) compare them with PHP times that are also UTC. Changing `date_default_timezone_set('UTC')` alone would shift every comparison against existing rows by 5–6 hours. For those two:

1. Keep stored values in UTC: replace bare `date()` / `strtotime()` / `time()`-to-string conversions used for **storage and comparison** with an explicit UTC helper (`gmdate()`, or `new DateTimeImmutable('now', new DateTimeZone('UTC'))`).
2. Then set the app timezone to `America/Chicago`, so everything **shown** and every **day boundary** (reports, "today", cron windows, retention days) is Chicago.
3. Set the MySQL session time zone explicitly (`SET time_zone = '+00:00'`) on connect wherever SQL uses `NOW()` / `CURDATE()` against UTC columns.
4. Test with a backdated row and a row created after the switch.

Apps that store local dates or no timestamps (Order-Tracker, Calculator, Mystery-Tracker, Experiences, the landing site) only change the setting.

### 9.10 MailerLite (external)

Group names and IDs are registry aliases (§14.5). Signup configs that hard-code a group ID (frenikadevon `mailerlite_config.php`, blog `MAILERLITE_GROUPS`, Escape-Room, calculator, Immersive, Sequence, Puzzle Vault) read `aliases.mailerlite_group_id` from the feed in v2; in v1 each carries a comment naming the registry as the source.

---

## 10. Bundle import extension (Project Data JSON → tracker)

### 10.1 New fields on the project section

All optional; problems go in `warnings[]`, the field stays NULL, the import never blocks.

```json
{
  "import_type": "project",
  "version": "1.2",
  "projectName": "The Killer Is in the Ledger",
  "slug": "killer-in-the-ledger",
  "channel": "Simply Creative Puzzles",
  "releaseDate": "2026-11-12",
  "importantDates": { "patreon_live": "2026-11-05" },
  "price": 5.99,
  "details": {
    "productType": "Elimination Puzzle",
    "hook": "Somebody lied, and it was probably the lighthouse keeper.",
    "audience": "Cozy solo puzzlers and true-crime fans",
    "season": "halloween",
    "spineOverride": null,
    "evergreenCadence": null,
    "platforms": [ { "platform": "Shopify", "role": "sale", "plannedDate": "2026-11-12", "listingUrl": "https://…" } ]
  }
}
```

| Field | Rule |
|---|---|
| `channel` | `registry_resolve('channel', …)`. Unknown → warning, `channelID` NULL. `brand` is derived; a disagreeing `brand` is warned and ignored. Missing → the type's default channel, with an info note. |
| `details.season` | Existing field. Key or label, resolved against `Seasons` (fallback `config/seasons.php`). A **holiday** name or key is accepted too and stored as **its season's** key with a note ("Mother's Day → season mothers-day"). `details.holiday` (an older skill may send it) is resolved the same way; it never writes `Details.holiday`. |
| `details.platforms[]` | Resolved by name; Etsy/Patreon entries refused with a warning. |
| `details.productType` | Existing behaviour (unknown is stored) **plus** a warning when it isn't in `ProductTypes`. `Online Sequence` → `Online Mystery`. |
| Response | Gains `warnings: [ { field, value, message, suggestion } ]`, shown as a toast list. |

Update `docs/import-project.md` and `docs/import-project.example.json` (which still show `Online Sequence` and `status: "Draft"`).

### 10.2 Posts landing as drafts (`post_drafts` section)

> **Changed 2026-12-29:** a section imported with its project is scheduled, not left as drafts (`docs/import-project.md`).

```json
{ "import_type": "post_drafts", "version": "1.0", "product": "The Killer Is in the Ledger",
  "items": [
    { "platform": "threads", "brand": "Simply Creative Puzzles", "text": "…",
      "link": "https://frenikadevon.com/go/etsy/killer-in-the-ledger", "hashtags": "#puzzlenight",
      "proposed_at": "2026-11-09 19:00", "pillar": "Engagement", "giveaway": "giveaway-spring-mystery" },
    { "platform": "facebook", "brand": "Simply Creative Puzzles", "text": "…", "proposed_at": "2026-11-10 12:00" },
    { "platform": "instagram", "brand": "Simply Creative Puzzles", "text": "…", "proposed_at": "2026-11-11 12:00", "needs_image": true }
  ] }
```

**Tracker:** `api/post-drafts-sync.php` forwards the section (HTTP + token through `outboundExec(…, OUTBOUND_BACKGROUND)`, best-effort like `content-sync.php`) and relays the response.

**Content Generator:** `POST api.php?action=importdrafts` (same `X-Api-Token` as `importcontent`):

- Accepts `threads` and `facebook`; `instagram` is refused with `"needs an image"` (the skill makes a Priorities task instead).
- Items land in the Posts pen with the existing **`draft`** status; one new nullable `proposed_at` column (not a live schedule).
- Posts page: a `draft` filter and an "Imported" badge; **Approve & schedule** runs the schedule-readiness check and sets `scheduled` with `scheduled_at = proposed_at` (editable).
- `publish_due.php` never publishes `draft` rows (add a test).
- Optional `giveaway` (a giveaway slug) is stored on the draft (§9.1 item 10); an unknown slug is accepted with a warning. Giveaway posts use `"pillar": "Engagement"`.
- Duplicate rule: text + brand + platform. `brand` must match a registry-synced lane exactly, else refused with a suggestion.
- Response: `{ imported, refused: [ { index, reason, suggestion } ] }`.

### 10.3 What the bundle fans out to

| Section | Destination | Mechanism | Failure mode |
|---|---|---|---|
| `project` | Tracker (+ Puzzles DB for puzzles, blog post for puzzles) | existing | warnings toast |
| `marketing` | Priorities | `lib/priorities-sync.php` (direct SQL), with Brand override and duration/mode/effort/impact | best-effort |
| `content_calendar` | Content Generator calendar | existing `content-sync.php` | best-effort |
| `post_drafts` | Content Generator drafts | `post-drafts-sync.php` → `importdrafts` | best-effort |
| `giveaway` | Tracker `Giveaways` (+ one-off link + §11a tasks via `lib/priorities-sync.php`) | §10.4 | warnings toast |

### 10.4 Giveaway import

A skill proposes a giveaway as its own tagged section, or as `giveaway` inside a `project` bundle for a launch teaser:

```json
{ "import_type": "giveaway", "version": "1.0",
  "title": "Win The Killer Is in the Ledger Early",
  "slug": "giveaway-killer-in-the-ledger",
  "kind": "launch_teaser",
  "channel": "Simply Creative Puzzles",
  "linkedProduct": "The Killer Is in the Ledger",
  "prize": { "product": "The Killer Is in the Ledger", "kind": "digital", "winnerCount": 1 },
  "entryGroup": "Puzzle Lovers",
  "startDate": "2026-10-22", "endDate": "2026-10-28", "drawDate": "2026-10-29",
  "eligibility": "US residents 18+",
  "requireEmail": true,
  "entryActions": [
    { "platform": "Instagram", "action": "comment",    "bonusEntries": 1, "instruction": "Comment your top suspect" },
    { "platform": "Instagram", "action": "tag_friend", "bonusEntries": 1, "instruction": "Tag a friend in the comments" },
    { "platform": "Instagram", "action": "share",      "bonusEntries": 2, "instruction": "Share this post to your Story and tag us" },
    { "platform": "Facebook",  "action": "comment",    "bonusEntries": 1, "instruction": "Comment your top suspect" } ],
  "rulesUrl": null, "entryUrl": null }
```

Required: `title`, `channel`, `startDate`, `endDate`, and a prize. `slug` defaults to `giveaway-` + the title slugified; `drawDate` to `endDate` + 1; `entryGroup` to the Channel's group. A seasonal giveaway sends `"season": "<key or label>"` (a holiday name resolves to its season). Names are resolved with `registry_resolve` (channel, product, season, platform). Validation never blocks: problems go to `warnings[]`, the row is saved as `planned`, and Health lists what is missing. Add `docs/import-giveaway.md` and `docs/import-giveaway.example.json`.

---

## 11. Events mini-spine (D10)

**Trigger:** an Event created as `booked` (or moved `tentative` → `booked`) with `planGeneratedAt IS NULL`.

**The tracker creates Priorities tasks** through `lib/priorities-sync.php`. Offsets in `config/events.php`:

| Offset (T = `startDate`) | Task title | Category | Duration |
|---|---|---|---|
| T−14 | `Announce {event}` (post + Stories) | event name | 30 min |
| T−10 | `Capture-kit check for {event}` (QR sign, clipboard, business cards, stock count) | event name | 30 min |
| T−3 | `Countdown post for {event}` | event name | 20 min |
| T (each day) | `Stories from {event}` | event name | 15 min |
| T+1 | `Recap post + thank-yous for {event}` | event name | 30 min |

`project` = the Event's Brand (default Simply Art & Designs), `priority` High for the announcement and capture-kit tasks, `mode` `business`, **`duration` always sent**. Set `planGeneratedAt`. Cancelling shows "Remove its open tasks?" with the list.

**Claude drafts the copy:** `get_events(needsPlan=true)` → the skill writes captions and sends them as `post_drafts`, then calls `mark_event_copy_drafted`.

**Evergreen products** (Archmage's Tower: `spineOverride='evergreen'`, `evergreenCadence='monthly'`): `get_upcoming_dates` lists the next push; the skill creates the tasks/drafts from `archmage.md`'s template; seasonal overlays come from `get_seasons` (season ranges and their holidays).

**Phased launches** (escape rooms, Calculator, Licence): `get_upcoming_dates` lists each derived phase start and price change (§4.2); the skill creates the price-change tasks. Rooms release every 6–8 weeks, so D21 applies.

## 11a. Giveaway mini-spine (D24–D26)

**Trigger:** a Giveaway saved with `status='planned'`, a resolved Channel, `startDate`, `endDate` and a prize, where `planGeneratedAt IS NULL`. Missing fields are warnings and delay generation.

**The tracker creates the tasks** through `lib/priorities-sync.php`; offsets, titles and durations are config (`config/giveaways.php`). `T` = `startDate` (a Thursday), `E` = `endDate` (the following Wednesday).

| Offset | Task | Priority | Duration |
|---|---|---|---|
| T−10 | `Build entry page for {giveaway}`: sign-up into {group} with the giveaway tag; test a sign-up end to end and confirm the welcome email fires | High | 45 min |
| T−7 | `Giveaway rules and prize ready for {giveaway}`: rules URL, eligibility, platform disclaimer, prize file or code, winner-email draft | High | 30 min |
| T−3 | `Approve giveaway drafts for {giveaway}` (Threads/Facebook in Content Generator) and `Make the Instagram image for {giveaway}, then schedule` | Low | 30 min |
| T−1 (Wed) | `Email: {giveaway} opens tomorrow` (manual send) | Low | 30 min |
| T (Thu) | `Giveaway goes live: {giveaway}` (Mark live; Stories; check the entry page and the automated posts) | High | 20 min |
| T+2 (Sat) | `TikTok + Pinterest for {giveaway}` (manual) | Low | 25 min |
| T+4 (Mon) / T+5 (Tue) | `Reminder post for {giveaway}` (Threads Monday, Instagram Tuesday) plus a pass over the comments | Low | 20 min |
| E (Wed) | `Last-call email + Stories for {giveaway}` (closes 11:59 pm Central) | High | 30 min |
| E+1 (Thu) | `Compile entries, draw, announce and deliver {giveaway}`: export the subscribers tagged with the giveaway, collect valid commenters/taggers/sharers from each host post, drop anyone not on the list (if `requireEmail`), apply bonus weights, pick the winner, email them, post the announcement, send the prize, send the consolation if used, Mark drawn / delivered | High | 75 min |
| E+3 | `Check welcome sequence and bounces for {giveaway}` | Low | 20 min |
| E+7 | `Recap {giveaway}`: list growth (from MailerLite, not stored here) and what worked, in the task notes; decide the next giveaway | Low | 20 min |

Priorities stores priority as High or Low only (Medium imports as Low), so "Normal" in the draft is **Low** here. `project` = the giveaway's Brand; `category` = the giveaway title, or the linked product's name for a launch teaser (⚠20); `goal` names the list it grows and the engine it feeds; `mode` `business`; **`duration` always sent**. A task landing on a day the Priorities capacity model rates 0 minutes (today: Sunday) moves to the nearest working day (⚠21). Set `planGeneratedAt`. Cancelling shows "Remove its open tasks?" with the list. These tasks add to the weekly Wednesday email and Saturday scheduling tasks; they replace nothing.

**Claude drafts the copy:** `get_giveaways(needsCopy=true)` → the skill writes the announcement, reminders, last call, winner announcement, emails, entry-page copy and (once the template exists) the rules text in Frenika's voice; sends social posts as `post_drafts` tagged with the slug (Engagement pillar; Instagram items become "make the image, then schedule" tasks, D14); and calls `set_giveaway_status(copyDrafted: true)`.

**Entry copy rules:** use only actions the feed marks `allowed`, in their stored `instruction` wording. Instagram tagging is always *in the comments*, never "tag yourself in the photo". Every social post carries the platform's no-affiliation line, the rules link (the share link) and the eligibility line.

**Launch-paired giveaways** sit inside the product's teaser period (T−21 → T−8) and do not trigger `launch_window_overlap`; the launch skill adds the giveaway tasks to the same timeline and says so.

**Funnel:** after entering, the subscriber gets the Channel's normal welcome sequence and front door. A giveaway is a burst of traffic into the same funnel, never a separate one.

---

## 12. Health warnings (D11)

`registry_health()` returns `{ severity: "warn"|"info", code, message, fix }`, shown on Registry → Health, as a grid/board banner, and via `get_registry_health`.

| Code | Fires when |
|---|---|
| `season_range_missing` | An active season (`rangeRule ≠ none`) has no resolvable range for the current or next year, or within the next 90 days. Names the season and when it's needed. |
| `holiday_date_missing` | An active holiday has no resolvable date for the current or next year, or within the next 90 days. |
| `holiday_outside_season` | A holiday's date for a year falls outside its season's range for that year |
| `season_lead_window_open` | A season's lead window (peak − `leadWeeksMax` … − `leadWeeksMin`) starts within 14 days and no product has that season |
| `channel_no_front_door` | `frontDoorStatus='open_decision'` (skipped for dormant channels) |
| `channel_no_accounts` | No own or inherited account on any social platform (skipped for dormant) |
| `account_pending` | Account `planned` or `pending_rename` |
| `product_no_channel` | A non-Done, non-Icebox product with `channelID IS NULL` |
| `product_not_ready` | Anchor date within 45 days and `product_readiness` fails |
| `event_no_plan` | A `booked` event within 21 days with `planGeneratedAt IS NULL` |
| `alias_gap` | A `mailerlite_group_name` without a `mailerlite_group_id` or vice-versa |
| `launch_window_overlap` | Two non-evergreen products with `anchorDate`s in the same ISO week, or overlapping T−7…T windows |
| `new_brand_created` | *(info)* A fourth Brand exists (Freedom Constraint #3) |
| `type_no_templates` | *(info)* A leaf Product Type has no typed to-do templates |
| `type_no_profile` | *(info)* A leaf type whose DoD profile is only derived from its name (fallback `standard`) |
| `phase_price_change_missing` | A derived `price_change` within 14 days and no open Priorities task naming it |
| `room_slug_not_game_id` | *(info)* An escape-room project whose slug isn't an Escape-Room game id (§9.4) |
| `brand_no_blog_page_key` | *(info)* A Brand without a `blog_page_key` alias |
| `giveaway_no_rules` | A giveaway starting within 14 days has no `rulesUrl` |
| `giveaway_no_entry_url` | A giveaway starting within 10 days has no `entryUrl` (so no share link) |
| `giveaway_group_mismatch` | `entryGroupName` no longer equals the Channel's MailerLite alias (after an alias edit) |
| `giveaway_should_be_live` | *(info)* `startDate` has arrived and status is still `planned` |
| `giveaway_draw_overdue` | `drawDate` has passed and status is not `drawn`, `delivered` or `cancelled` |
| `giveaway_prize_undelivered` | Status `drawn` for more than 3 days |
| `giveaway_overlap` | Two giveaways with overlapping windows, or a start less than 14 days after another's draw (⚠16) |
| `giveaway_launch_conflict` | A standalone giveaway overlaps another product's T−7…T window |
| `giveaway_after_launch` | A `launch_teaser` giveaway draws after its product's T−8 |
| `giveaway_after_lead_window` | *(info)* A seasonal giveaway draws after its season's lead window opens |
| `giveaway_not_thursday` | *(info)* A giveaway starts on a day other than Thursday |
| `giveaway_physical_prize` | *(info)* `prizeKind='physical'`: shipping, cost and eligibility need a decision |
| `giveaway_action_not_allowed` | An entry action the §14.9 matrix disallows (e.g. Facebook `tag_friend` / `share`). Fix: move it to Instagram or Threads, or use `comment` |
| `giveaway_action_unverified` | *(info)* An entry action on a `verify` cell of §14.9 |
| `giveaway_no_email` | *(info)* `requireEmail=0`: the giveaway won't grow the list |
| `giveaway_no_actions` | *(info)* No social entry actions |
| `no_giveaway_90_days` | *(info)* No giveaway planned or live in the next 90 days. Fix: "Create a list-builder giveaway for the Channel whose list you most want to grow; use an existing digital product as the prize and let the skill draft everything." |

**Readiness rules** (`product_readiness`, D13). Missing = any of: `channelID`; `productType`; `anchorDate`; `price`; `Details.hook`; `Details.audience`; the Channel's front door (`frontDoorStatus ≠ open_decision`); at least one release platform (Etsy listing/date, Patreon listing/date, a `ProductPlatforms` row, or the type's defaults); and, when `Details.season` is set and isn't `anytime`, a **resolvable season range** (and a resolvable date for its peak holiday, when it has one).

---

## 13. Skills contract (`puzzle`, `mysterygame`, `onlinemystery`, `create-printable-mystery`, `create-online-mystery`, `give-high-priority`, future skills)

1. **Start:** call `get_registry` once per session. If it fails, stop and tell Frenika.
2. **Readiness gate:** call `get_product_readiness` before generating marketing; list gaps and ask; never invent a hook or audience.
3. **Validate every name in one `resolve_names` call** before writing any JSON: `exact`/`alias` → use `appName`; `legacy`/`suggest` → use canonical and mention it once; `unknown` → stop and ask.
4. **Field mapping:**

   | Output file / field | Value |
   |---|---|
   | Marketing Timeline `brand` → Priorities `project` | **Brand** name |
   | Marketing Timeline `category` | Product name |
   | Marketing Timeline items | Always `duration`, `mode: "business"`; `effort`/`impact` when known |
   | Content Calendar `product` | Product name |
   | Content Calendar `platform` | Platform `name` |
   | `post_drafts` / Threads Posts / Image Queue `brand` | Channel `appName` for `content_generator` |
   | Project Data `channel` | Channel name |
   | Project Data `details.productType` | Leaf type name (`Online Mystery`, not `Online Sequence`) |
   | Project Data `details.season` | Season **key** |
   | Mystery Pack `footer` | A registry name (umbrella, Brand or Channel) |
   | UTM `utm_source` | Platform `utmSource` |
   | Giveaway JSON `channel` / `entryGroup` | Channel name / its `mailerlite_group_name` |
   | `post_drafts` items `giveaway` | Giveaway slug; `pillar` = `Engagement` |

5. **Dates:** `T` = `anchorDate`. For a seasonal product, `E` = its season's **peak** from `get_seasons`, the season's **range** bounds the campaign, and each of the season's **holidays** is a dated post opportunity. If the range or the peak holiday's date is missing, stop and ask Frenika to enter it.
6. **Spine:** read the effective `spineVariant`; never hard-code which types get early access.
7. **Reminders:** Saturday scheduling task, T−16 scheduling task, "review and approve drafts" task, one Instagram "make the image, then schedule" task per Instagram draft.
8. **Name the engine and the goal** in every Priorities item's `goal` and every summary.
9. **Phases:** if `phases[]` is non-empty, a High-priority task on the `price_change` date and the day before; never put a phase price in copy unless that phase is current.
10. **Dormant channels:** say so and ask before generating a campaign.
11. **Report back:** end with the warnings/corrections list.
12. **Giveaways:** call `get_giveaways` with the other date calls so campaigns never collide. When a launch or strategy run finds no giveaway in the product's teaser period, or none in the next 90 days, add a **proposal** line (kind, prize, Thursday start, the Channel's list it would grow). Never create a giveaway, or write rules or a prize claim, without Frenika's approval. Copy asks only for actions the feed marks `allowed`, in their stored wording. A `/create-giveaway` skill is a later deliverable.

### 13.1 `give-high-priority`

Read-only consumer: calls `get_registry`, `get_registry_health` and `get_upcoming_dates`; treats `season_range_missing` / `holiday_date_missing` (2-minute quick wins), `product_not_ready` and `launch_window_overlap` as candidates; names the engine; respects Freedom Constraint #5; treats the registry as authoritative over older docs; never writes.

---

## 14. Seed data (`scripts/seed_registry.php`, idempotent, matched on slug/key/name; CLI or a button on Registry → Health)

### 14.1 Brands

| sortOrder | name | slug |
|---|---|---|
| 1 | Simply Creative Experiences | simply-creative-experiences |
| 2 | Simply Art & Designs | simply-art-and-designs |
| 3 | Simply Business Support | simply-business-support |

### 14.2 Channels

| Brand | Channel | slug | Front door | Status | Lifecycle |
|---|---|---|---|---|---|
| Experiences | Simply Creative Puzzles | simply-creative-puzzles | Free mini-mystery — URL TBD | live | active |
| Experiences | Simply Creative Games | simply-creative-games | Free mini-mystery (same page) — URL TBD | live | active |
| Experiences | Simply Creative Escapes | simply-creative-escapes | Escape site signup — https://escape.frenikadevon.com | building | active |
| Art & Designs | Simply Art & Designs | simply-art-and-designs-art | *(none)* | open_decision | active |
| Art & Designs | Colorfully Mindful | colorfully-mindful | "Your Brain Is Being Dramatic Again" (PDF) — URL TBD | building | **dormant**, until "Year 3 (Aug 2028)" |
| Art & Designs | Books & Journals | books-and-journals | Book back-matter signup — URL TBD | building | active |
| Business Support | Makers Profit Calculator | makers-profit-calculator | Handmade Pricing Cheat Sheet — URL TBD | live | active |
| Business Support | Simply Business Support | simply-business-support-services | Handmade Pricing Cheat Sheet (shared) | live | active |

### 14.3 Platforms

| name | slug | kind | automation | publisher | charLimit | needsImage | utmSource | utmMedium |
|---|---|---|---|---|---|---|---|---|
| Etsy | etsy | sales | manual | | | 0 | | |
| Patreon | patreon | membership | manual | | | 0 | | |
| Shopify | shopify | sales | manual | | | 0 | | |
| Amazon KDP | amazon-kdp | sales | manual | | | 0 | | |
| Own Website | own-website | sales | manual | | | 0 | | |
| Pop-up | popup | event | manual | | | 0 | | |
| Instagram | instagram | social | auto | content_generator | 2200 | 1 | instagram | social |
| Facebook | facebook | social | auto | content_generator | | 0 | facebook | social |
| Threads | threads | social | auto | content_generator | 500 | 0 | threads | social |
| TikTok | tiktok | social | manual | | | 0 | tiktok | social |
| Pinterest | pinterest | social | manual | | 500 | 1 | pinterest | social |
| Substack | substack | email | manual | | | 0 | | |
| Email | email | email | manual | | | 0 | email | email |
| Blog | blog | owned_media | manual | | | 0 | blog | referral |
| Puzzle Shelf | puzzle-shelf | owned_media | auto | tracker | | 0 | | |
| Purchase (in-product link) | purchase | owned_media | none | | | 0 | purchase | product |

### 14.4 Platform accounts

| Platform | Owner | Handle / URL | Status |
|---|---|---|---|
| Instagram | Brand: Experiences | @simplycreativeexperiences (⚠5: Escape-Room links `@simplycreativeparties`) | active |
| Instagram | Brand: Art & Designs | @simplyartanddesigns | active |
| Instagram | Brand: Business Support | @simplybusinesssupport | active |
| TikTok | Umbrella | @frenikadevon | active |
| TikTok | Brand: Experiences | @simplycreativeparties | pending_rename |
| Threads | Brand: Art & Designs | @simplyartanddesigns | active |
| Threads | Brand: Business Support | @simplybusinesssupport | active |
| Threads | Brand: Experiences | TBD | planned |
| Facebook | Brand: Experiences | https://www.facebook.com/simplycreativeexperiences (the former Simply Creative Parties page) | active |
| Facebook | Brand: Art & Designs | facebook.com/simplyartanddesigns | active |
| Facebook | Brand: Business Support | facebook.com/simplybusinesssupport | active |
| Pinterest | all | TBD | planned |
| Etsy | Channel: Games | https://www.etsy.com/shop/SimplyCreativeGames | active |
| Etsy | Channel: Simply Business Support | https://www.etsy.com/shop/simplybizsupport | active |
| Etsy | Channel: Colorfully Mindful | https://www.etsy.com/shop/ColorfullyMindful | active |
| Patreon | Channel: Puzzles | https://www.patreon.com/SimplyCreativePuzzles | active |
| Patreon | Channel: Colorfully Mindful | https://www.patreon.com/ColorfullyMindful | active |
| Shopify | Channel: Simply Art & Designs | https://simplyartanddesigns.com | active |
| Amazon KDP | Umbrella | Author: Frenika Devon (affiliate tag frenikadevon-20) | active |
| Blog | Umbrella | https://blog.frenikadevon.com | active |
| Substack | Umbrella | https://frenikadevon.substack.com | active |
| Own Website | Umbrella | https://frenikadevon.com · https://hello.frenikadevon.com | active |

**Websites are not accounts (Oct 18, 2026, `sql/052`).** A brand's or channel's own site is the `website` field on that brand or channel, not an Own Website account. Seeded: Brand Experiences → https://experiences.frenikadevon.com; Channels Escapes → https://escape.frenikadevon.com, Makers Profit Calculator → https://calculator.frenikadevon.com, Simply Business Support → https://support.frenikadevon.com. A channel with no website of its own inherits its brand's (feed: `website` + `websiteFrom`). The Own Website *platform* stays (product types release on it); the umbrella's website is `RegistryMeta.umbrellaWebsite` (`sql/053`, seeded https://frenikadevon.com; feed: `umbrella.website`), since it has no brand row.

### 14.5 Aliases

**MailerLite** (`Mailing_List.md`, Oct 7, 2026; IDs are identifiers, never the API key):

| Entity | `mailerlite_group_name` | `mailerlite_group_id` | `landing_group_key` |
|---|---|---|---|
| Channel: Simply Creative Puzzles | Puzzle Lovers | 197086839406855984 | vip_puzzle |
| Channel: Simply Creative Games | Mystery Fans | 194257382873761427 | vip_mystery |
| Channel: Simply Creative Escapes | Simply Creative Escapes | 192480833712424572 | escapes |
| Brand: Simply Business Support | Business Besties | 192294546262984644 | business |
| Channel: Makers Profit Calculator | Makers Profit Calculator | 192207411593873257 | calculator |
| Brand: Simply Art & Designs | Simply Art Club | 174628163004925394 | art_club |
| Channel: Colorfully Mindful | Mindful Circle | 198872660559529604 | mindful |
| Umbrella | Frenika Devon | 192293723684472178 | newsletter |

**Metrics keys (A7):**

| Entity | appKey | Value |
|---|---|---|
| Channel: Simply Creative Games | `metrics_etsy_shop` | games |
| Channel: Colorfully Mindful | `metrics_etsy_shop` | cm |
| Channel: Simply Business Support | `metrics_etsy_shop` | sbs |
| Channel: Simply Creative Puzzles | `metrics_patreon_site` | puzzles |
| Channel: Colorfully Mindful | `metrics_patreon_site` | cm |
| Channel: Makers Profit Calculator | `metrics_stripe_store` | mpc |
| Channel: Simply Creative Escapes | `metrics_stripe_store` | escapes |

**Page keys:**

| Entity | appKey | Value |
|---|---|---|
| Umbrella | `blog_page_key` | frenikadevon, hello |
| Brand: Simply Creative Experiences | `blog_page_key` | experiences |
| Brand: Simply Business Support | `blog_page_key` | support |
| Umbrella | `signup_page_key` | subscribe, frenikadevon, hello |
| Brand: Simply Creative Experiences | `signup_page_key` | experiences |
| Brand: Simply Business Support | `signup_page_key` | support |

(Simply Art & Designs has no blog or signup page key yet; `brand_no_blog_page_key` reports it.)

**Legacy names** (accepted with a warning, canonical returned):

| Entity | Legacy value | Where it appears |
|---|---|---|
| Brand: Simply Creative Experiences | Simply Creative Parties | Rainbow Organizer, Priorities, Puzzle Generator samples, social handles |
| Channel: Simply Creative Escapes | Online Escape Rooms | Content Generator |
| Channel: Makers Profit Calculator | Makers Profit Project / Calculator; Makers Profit Project; Maker's Profit Calculator; Maker Profit Calculator | Content Generator; landing label; blog label |
| Channel: Simply Art & Designs | Art & Creative Experiences | Content Generator |
| Channel: Simply Creative Puzzles | Simply Creative Puzzles / Patreon | Content Generator default |
| Channel: Simply Business Support | Makers Profit Project / Simply Business Support | Content Generator default |
| Channel (as `mailerlite_group_name`) | VIP Puzzle → Puzzle Lovers; VIP Mystery → Mystery Fans; VIP Party Club → Simply Art Club | Old landing/blog labels |
| Brand (as a `brand` value) | Simply Creative Escapes, Simply Creative Games, Simply Creative Puzzles, Colorfully Mindful, Books & Journals, Makers Profit Calculator | Old Priorities JSON; resolved to the owning Brand with a warning |
| Product type: Online Mystery | Online Sequence | Old bundles (`PRODUCT_TYPE_ALIASES` already maps it) |
| Product type: Printable Mystery | Mystery Game | Skills and docs |
| Product type: Calculator | Calculator Feature | v1.1 spec |

### 14.6 Product types

Existing rows keep their names and `parentID`. New rows are inserted only if missing. `dodProfile` per §4.2a.

| Parent | Type | New? | spineVariant | engine | dodProfile | Default channel | Default platforms (role) |
|---|---|---|---|---|---|---|---|
| Mystery | Printable Mystery | existing | early_access | catalog | standard | Simply Creative Games | Patreon (early_access), Etsy (launch) |
| Mystery | Online Mystery | existing | early_access | catalog | online_mystery | Simply Creative Games | Patreon (early_access), Etsy (launch) |
| Mystery | Interactive Mystery | existing | early_access | catalog | standard | Simply Creative Games | Patreon (early_access), Etsy (launch) |
| Mystery | Combo Mystery | existing | early_access | catalog | standard | Simply Creative Games | Patreon (early_access), Etsy (launch) |
| Puzzle | Elimination Puzzle | existing | early_access | catalog | elimination_puzzle | Simply Creative Puzzles | Patreon (early_access), Etsy (launch), Puzzle Shelf (launch) |
| Puzzle | Online Puzzle | existing (legacy) | early_access | catalog | puzzle | Simply Creative Puzzles | Patreon (early_access), Etsy (launch) |
| — | Escape Room | existing | teaser_only | catalog | escape_room | Simply Creative Escapes | Own Website (launch) |
| Printables | Stickers / Trackers / Journal | existing | teaser_only | catalog | printable | Simply Business Support | Etsy (launch) |
| — | Digital | existing | teaser_only | catalog | digital | Simply Business Support | Etsy (launch) |
| — | Other | existing | teaser_only | — | standard | — | — |
| — | **Calculator** | **new** | teaser_only | recurring | own_site | Makers Profit Calculator | Own Website (launch) |
| — | **Licence** ⚠11 | **new** | teaser_only | recurring | own_site | Simply Creative Escapes | Own Website (launch) |
| — | **Book** | **new** | teaser_only | catalog | standard ⚠ | Books & Journals | Amazon KDP (launch), Shopify (sale), Pop-up (sale) |
| — | **Art Piece** | **new** | teaser_only | catalog | standard ⚠ | Simply Art & Designs | Shopify (launch), Pop-up (sale) |
| — | **Mindful Printable** ⚠ | **new** | teaser_only | catalog | standard | Colorfully Mindful | Etsy (launch) |
| — | **Service** | **new** | none | high_ticket | standard ⚠ | Simply Business Support | Own Website (sale) |

⚠ Book, Art Piece and Service get the `standard` profile until Frenika states their rules (no existing rule covers them; v1.1's `retail` and `service` profiles were proposals and are dropped per A5). They raise `type_no_profile` until a profile is chosen. "Mindful Printable" is a working name.

New top-level types are childless, so each is selectable; adding a child later makes it a heading (move its projects first, as `api/product-types.php` already enforces).

**Code lists to update with the new types** (same change): `config/dod.php` + `js/dod.js` (profile derivation and an `OWN_SITE_TYPES` list for Calculator/Licence), `lib/project-write.php` / `api/details.php` / `api/released-projects.php` (the escape-room clearing and exclusion widened to `own_site`), `js/project-form.js` (`hiddenForEscapeRoom()` / `ESCAPE_ROOM_NEVER_GROUPS` and the date fields for `own_site`), `PRODUCT_LABELS` in `js/main.js` + `js/project-form.js`.

**Evergreen:** Archmage's Tower is an Escape Room with `spineOverride='evergreen'`, `evergreenCadence='monthly'`; its phases come from its `sql/035` dates. Every room (Archmage's Tower, The Great Santa Search, Escape the 90s, Under the Big Top, The House Always Wins) needs a project row whose **slug is its Escape-Room game id**.

### 14.7 Seasons and holidays

⚠12: the ranges are a first draft; Frenika edits them in the UI. Existing season keys and labels are kept; one season (`easter`) is added. `leadWeeksMin/Max` 6/10.

**Seasons** (what projects link to):

| sortOrder | seasonKey | label | rangeRule | Default range |
|---|---|---|---|---|
| 0 | anytime | Anytime | none | — |
| 10 | valentines | Valentine's Day | fixed | Jan 15 – Feb 14 |
| 15 | galentines | Galentine's Day | fixed | Jan 15 – Feb 13 |
| 20 | **easter** | **Easter** | around_holidays | 28 days before Easter → Easter |
| 25 | mothers-day | Mother's Day | around_holidays | 21 days before → the day |
| 30 | graduation | Graduation | manual | entered each year (regional) |
| 35 | fathers-day | Father's Day | around_holidays | 21 days before → the day |
| 40 | summer | Summer | fixed | Jun 1 – Aug 31 |
| 45 | back-to-school | Back to School | manual | entered each year (regional) |
| 50 | halloween | Halloween | fixed | Oct 1 – Oct 31 |
| 55 | thanksgiving | Thanksgiving | around_holidays | 21 days before → the day |
| 60 | black-friday | Black Friday | around_holidays | Black Friday → 3 days after (Cyber Monday) |
| 65 | christmas | Christmas | fixed | Nov 15 – Dec 25 |
| 70 | new-years | New Year's | fixed | Dec 26 – Jan 1 (crosses the year) |

**Holidays** (dates; each in one season):

| holidayKey | name | Season | dateRule | Rule | durationDays | Peak |
|---|---|---|---|---|---|---|
| galentines-day | Galentine's Day | galentines | fixed | Feb 13 | 1 | ✓ |
| valentines-day | Valentine's Day | valentines | fixed | Feb 14 | 1 | ✓ |
| easter-sunday | Easter | easter | easter | Western Easter Sunday | 1 | ✓ |
| mothers-day | Mother's Day | mothers-day | nth_weekday | 2nd Sunday of May | 1 | ✓ |
| fathers-day | Father's Day | fathers-day | nth_weekday | 3rd Sunday of June | 1 | ✓ |
| july-4 | July 4 | summer | fixed | Jul 4 | 1 | ✓ |
| back-to-school-day | Back to School | back-to-school | manual | entered each year | 1 | ✓ |
| halloween-day | Halloween | halloween | fixed | Oct 31 | 1 | ✓ |
| thanksgiving-day | Thanksgiving | thanksgiving | nth_weekday | 4th Thursday of November | 1 | ✓ |
| black-friday-day | Black Friday | black-friday | offset | thanksgiving-day + 1 | 1 | ✓ |
| christmas-advent | Christmas Advent | christmas | fixed | Dec 1 (Dec 1–25 every year) | 25 | |
| christmas-day | Christmas Day | christmas | fixed | Dec 25 | 1 | ✓ |
| new-years-day | New Year's Day | new-years | fixed | Jan 1 | 1 | ✓ |

Graduation has no holiday (a regional range only). `config/seasons.php` gains `easter` after `galentines`, so the fallback list matches the table.

### 14.8 Events

No seed rows.

### 14.9 Giveaway entry-action matrix (`config/giveaways.php`, returned in the feed as `giveawayRules`)

Config, not code. **Sources and confidence:** the Facebook and Instagram rows come from third-party summaries of Meta's promotion guidelines (checked Oct 17, 2026 in the v1.3 draft), not Meta's own text. Frenika: confirm against Meta's current promotion policies before the first run, and re-check yearly. Threads and TikTok are unverified.

| Platform | comment | tag_friend | share | like | follow | Required wording / notes |
|---|---|---|---|---|---|---|
| Instagram | allowed | allowed *(friends tagged **in the comments** only)* | allowed *(Story share; can't be verified, so the entrant must tag the account)* | allowed | allowed | State that the promotion is not sponsored, endorsed, administered by or associated with Instagram; entrants release Instagram; never ask anyone to tag themselves or others in a photo they're not in |
| Facebook | allowed | **not allowed** (personal timelines and friend connections can't be used to administer a Page promotion) | **not allowed** ("share on your Timeline to enter") | allowed | allowed *(Page like/follow)* | Complete release of Facebook by each entrant; state the promotion is not sponsored, endorsed, administered by or associated with Facebook; entrants consent to your use of their data |
| Threads | allowed | verify | verify *(repost)* | allowed | allowed | Meta property: use the Instagram wording until confirmed |
| TikTok | verify | verify | verify | verify | verify | Manual platform; not a default host |
| Pinterest, Substack, Email, Blog | not hosts in v1 | | | | | Email and the entry page are the sign-up path, not social entries |

`verify` cells are allowed with a `giveaway_action_unverified` info row; `not allowed` cells warn loudly and are never used by the skills. No seed rows for giveaways.

---

## 15. Migration and backfill

1. **Back up** the tracker, Priorities, Content Generator and Planner databases.
2. Upload `sql/049…` (including `Giveaways` / `GiveawayEntryActions`, which reference `Links`, `Seasons` and `Channels`) and apply from Diagnostics > Database; run `scripts/seed_registry.php`. Giveaways are not seeded.
3. **Backfill `Projects.channelID`** from each project's type default channel (§14.6). Produce a CSV (project, type, assigned channel) for Frenika to review. Run only after the Channel select is on the form.
4. After the review, turn on **Channel required at Review** in `config/dod.php`, `js/dod.js` and `lib/insights.php`, together with the profile refactor (§4.2a) and the `own_site` widening, so no type is ever blocked by a field it cannot have.
5. Deploy the feed and MCP tools; set the per-consumer tokens on both sides in the same deploy.
6. Roll out consumers one at a time: **Content Generator → Priorities (+ tracker `marketing-sync` fix) → Rainbow Organizer → Metrics → Blog/landing label fixes → Puzzle Generator footer → Escape-Room → Pricing-Calculator → timezone switches (§9.9)**.
7. Remove and re-add the claude.ai connector.
8. Switch the skills to §13.

**Rollback:** every consumer keeps its old behaviour behind `registry_enabled` (default off until verified). Registry tables are additive; nothing is dropped. The DoD profile refactor must produce **identical** results for every existing project before it ships (test 20).

**Hard-coded name discovery** (§15.3 grep) was run Oct 17, 2026; results are in each ABOUT's Vocabulary section.

---

## 16. Configuration, secrets and deploy

- **Tracker `config/integrations.php`:** add `REGISTRY_FEED_TOKENS`; update the shared-secrets table in `ABOUT_ProjectTracker.md`.
- **Tracker `config/giveaways.php`** (committed, no secrets): length 7 days, start weekday Thursday, draw offset +1 day, minimum gap 14 days, the §11a offsets/titles/durations/priorities, `no_giveaway_days` = 90, and the §14.9 matrix.
- **Each consumer's gitignored config:** `registry_url`, `registry_token`, `app_key`, `registry_enabled`.
- **Security:** feeds are read-only and hold no personal data; accounts hold handles and public URLs only. New endpoints use `config/errors.php`, never `$e->getMessage()`. New session-authenticated write endpoints go through `requireAuth()`, so they get the CSRF check automatically.
- **Outbound calls** from the tracker (e.g. `post-drafts-sync.php`) go through `outboundExec()`.
- **Deploy:** upload files; apply SQL from Diagnostics > Database; run the seed; confirm `GET /api/health.php`; `curl` the feed (§18).

---

## 17. Documentation to update when built

| File | Change |
|---|---|
| `ABOUT_ProjectTracker.md`, `CLAUDE.md` | New tables, Registry page, feed, tools, import fields, seasons and holidays tables, DoD profiles, `own_site`, secrets |
| Every other ABOUT | Integration contract: registry consumption, timezone change |
| `ABOUT_ContentGenerator.md` | Lanes synced from the registry; `importdrafts`; `proposed_at`; "Imported" badge |
| `ABOUT_SimplyDailies.md` / `TASK_IMPORT.md` | Brand = Brand; preview warnings; tracker now sends duration/mode/effort/impact |
| `ABOUT_RainbowOrganizer.md`, `BEAST_MODE.md` | Pills from the registry; feed replaces the DB read; `projects_db.php` removed |
| `ABOUT_Metrics.md` | Key aliases; Brand/Channel grouping; room slug = game id |
| `ABOUT_FrenikaDevonBlog.md` | Corrected group labels |
| `ABOUT_FrenikaDevon.md` | Chicago `LANDING_TIMEZONE`; calculator label |
| `ABOUT_PuzzleGenerator.md` | Footer dropdown |
| `ABOUT_Escape-Room.md`, `ABOUT_MakersProfitCalculator.md` | Registry client; timezone |
| `Mailing_List.md`, `Sales_Funnel.md` §3 | "Mirrored in the registry; registry is the source" |
| `Launch Timelines.md`, `Business_Plan.md` (`_BRAND_OVERVIEW.md` was deleted Oct 19, 2026) | §2.1 fixes; "season" wording |
| `00_System_Map.md` (new) | Ownership table. Dropbox layout since Oct 19, 2026: per-line guides in `Channel Guides/`, import formats in `Internal Applications/schemas/` |
| `Mailing_List.md`, `Sales_Funnel.md` | Giveaways as a list-growth tactic feeding each Channel's group and front door; the `giveaway` MailerLite field (⚠19) |
| `Marketing_Playbook.md`, `Efficiency_Playbook.md`, Goals | The giveaway campaign type in the cadence (Thursday start, Wednesday email, Engagement pillar) and the list-growth goal; no list totals |
| `docs/import-giveaway.md` (new) | §10.4 |
| Skills in `/Skills/` | §13 contract |

---

## 18. Acceptance tests

**Registry & UI**

1. Seed produces 3 Brands, 8 Channels, 16 Platforms, 14 Seasons, 13 Holidays, and inserts only the 6 new Product Types (Calculator, Licence, Book, Art Piece, Mindful Printable, Service); re-running changes nothing.
2. Renaming a Channel bumps `RegistryMeta.version`, writes a change-log row and shows the "apps that store this as text" panel.
3. Deactivating a Brand with active Channels is refused.
4. Holiday dates: **Easter 2027 = 2027-03-28; Mother's Day 2027 = 2027-05-09; Father's Day 2027 = 2027-06-20; Thanksgiving 2026 = 2026-11-26; Black Friday 2026 = 2026-11-27; Christmas Advent 2026 = 2026-12-01 → 2026-12-25.** Season ranges: **Easter season 2027 = 2027-02-28 → 2027-03-28; Thanksgiving season 2026 = 2026-11-05 → 2026-11-26; New Year's 2026 = 2026-12-26 → 2027-01-01.** `HolidayDates` / `SeasonDates` rows override the rules.
5. Graduation and Back to School raise `season_range_missing` (and Back to School `holiday_date_missing`) until entered; `anytime` never warns. Moving July 4 into a season whose range excludes it raises `holiday_outside_season`.
6. The project form's Season list comes from `Seasons` (14 entries including Easter, no holidays); beside the chosen season it shows the range and its holidays. With the table missing it falls back to `config/seasons.php`.

**Feed**

7. No token → `401`; unset token → `503`; valid → `200` with `version`.
8. `If-None-Match: "<version>"` → `304`.
9. `resource=channels&app=content_generator` returns `appName`.
10. `resource=products&status=Done,Review,In Progress` includes `brand`, `channel`, `anchorDate`, `phases`, `readiness`.
11. `released-projects.php` returns its previous fields unchanged plus `brand` and `channel`, and never lists a Calculator or Licence project.

**MCP & skills**

12. `resolve_names`: `exact` for "Simply Creative Escapes"; `legacy` for "Online Escape Rooms"; `suggest` for "Makers Profit Calculater"; `unknown` for "Foo Brand"; `exact` for season "Valentine's Day" and "valentines"; `alias` (canonical season `christmas`) for "Christmas Advent" given as a season; `legacy` for product type "Online Sequence".
13. `get_product_readiness` on a project with no hook lists `hook`; after saving it the list shrinks.
14. A skill run with an unknown brand stops before writing any file.

**Consumers**

15. Content Generator: 8 lanes with registry names; the renamed lanes kept every queued post, quick post and image line; names read-only; scheduled posts still publish at their intended Chicago time.
16. `importdrafts`: Threads/Facebook land as `draft`; Instagram refused "needs an image"; `publish_due.php` never publishes a draft; Approve & schedule flips the status.
17. Priorities: `brand: "Simply Creative Parties"` previews with an amber warning; the tracker's sync stores the Channel's Brand **and** `duration`, `mode`, `effort`, `impact`, `addedBy`.
18. Rainbow Organizer: pills list three Brands + Frenika Devon + Other; existing tasks migrated; Not Done export emits a registry-valid `brand`.
19. Beast Mode: products from the feed, including In Progress; works with `config/projects_db.php` deleted; uses its cache when the registry is down.
20. **DoD profiles change nothing:** for every existing project, `dodMissing('Review'|'Done')` returns exactly the same list before and after the refactor (script compares both), and the `!` badge is unchanged.
21. **own_site:** a Calculator project with price, product page, dropbox, blurb, a finished beta window, early release date + price and access-live date reaches Review without an Etsy date or listing, has its Etsy date cleared on save, and never appears in `released-projects.php`.
22. A booked pop-up creates the five task groups in Priorities with durations and sets `planGeneratedAt`.
23. Dormant Colorfully Mindful resolves and raises no front-door/account warning.
24. **Phases:** an escape room with early release Oct 1 at $24.99, access live Nov 1 and price $29.99 returns `phases[]` with a `price_change` on Nov 1; `phase_price_change_missing` fires 14 days out until the task exists.
25. Umbrella and channel-as-brand: `brand: "Frenika Devon"` has no warning; `brand: "Simply Creative Escapes"` warns and stores `Simply Creative Experiences`.
26. Two products with anchor dates in the same ISO week raise `launch_window_overlap`; an evergreen one does not.
27. Every leaf Product Type except Other has an engine; the feed returns it per product.
28. An Elimination Puzzle's default platforms include Puzzle Shelf; a Printable Mystery's do not.
29. Puzzle Generator: the footer dropdown lists the umbrella, three Brands and eight Channels; the two sample files no longer say "Simply Creative Parties".
30. Blog: the post editor's group dropdown shows Frenika Devon, Mystery Fans, Simply Art Club (and no waiting-list group).
31. **Timezones:** every app reports `America/Chicago`; Escape-Room's existing rooms keep the same deadlines and retention dates after the switch (backdated-row test).
32. **Giveaway basics:** a `launch_teaser` for an Elimination Puzzle with T = 2026-11-12, `startDate` 2026-10-22, `endDate` 2026-10-28, `drawDate` 2026-10-29 is accepted; moving `drawDate` to 2026-11-06 raises `giveaway_after_launch`; the row has no entrant fields.
33. **Entry group:** an `entryGroupName` other than the Channel's alias is refused; a giveaway on Colorfully Mindful (dormant) is refused with a reason.
34. **Share link:** saving the giveaway with an `entryUrl` creates `Links` slug `giveaway-<slug>`; `frenikadevon.com/go/giveaway-<slug>` redirects to the entry page and its click reaches Metrics; the linked product's `specialPage` is unchanged.
35. **Mini-spine:** the giveaway in test 32 creates the §11a tasks with durations, High/Low priorities and the right weekdays (T−1 Wednesday email, E Wednesday last call, E+1 Thursday draw); a task falling on Sunday moves to a working day; the launch-teaser tasks use the product's name as category and appear on its Action Items panel; `planGeneratedAt` is set; it shows in `get_giveaways(needsCopy=true)` until copy is marked drafted.
36. **Overlap:** overlapping windows, or a start 10 days after another's draw, raise `giveaway_overlap`; a standalone giveaway inside another product's T−7…T raises `giveaway_launch_conflict`; a launch-paired one raises neither and no `launch_window_overlap`.
37. **Health nudges:** no giveaway in 90 days → `no_giveaway_90_days`; a giveaway starting in 10 days without `rulesUrl` → `giveaway_no_rules`; one past `drawDate` still `live` → `giveaway_draw_overdue`.
38. **Drafts:** `importdrafts` stores `giveaway`; Posts filter by it; `publish_due.php` still never publishes a draft.
39. **Feed:** `resource=giveaways` returns the §4.3a fields and `shareLink`, no entrant data; `get_upcoming_dates` lists start, end and draw dates.
40. **Entry actions:** Instagram `comment`, `tag_friend`, `share` and Facebook `comment` save clean; adding Facebook `tag_friend` warns, raises `giveaway_action_not_allowed` and returns `allowed:false`; `giveawayRules` is in `resource=all`.
41. **Entry page:** a sign-up through the giveaway mode lands in the Channel's group with `giveaway` = the slug; an existing subscriber keeps their original `source`; a closed giveaway shows "this giveaway has closed" and subscribes nobody.
42. **Require email:** `requireEmail=0` raises `giveaway_no_email`; the entry copy and draw task mention the email requirement only when `requireEmail=1`.

---

## 19. Build order

| Phase | Work | Why first |
|---|---|---|
| 0 | Backups; confirm `sql/049` is free; DoD comparison script (test 20) written before touching `config/dod.php` | Removes surprises |
| 1 | Schema, seed, `lib/registry.php`, `lib/seasons.php` (seasons + holidays; form reads `Seasons`), Registry page, project-form fields, DoD profiles + `own_site`, channel backfill | Everything depends on it |
| 2 | Feed + tokens, MCP tools, health | Apps and skills can read |
| 3 | Content Generator | Where silent drops happen |
| 4 | `lib/priorities-sync.php` (duration etc.), Priorities validation + data fix, Rainbow Organizer + Beast Mode | Brand drift fixed |
| 5 | Bundle extension, `post_drafts`, `importdrafts`, Drafts UI | Skills can schedule |
| 6 | Events and giveaway mini-spines, Giveaways tab, giveaway import, frenikadevon giveaway entry mode | Pop-ups and list growth |
| 7 | Metrics, blog and landing label fixes, Puzzle Generator footer, Escape-Room, Pricing-Calculator, timezone switches (§9.9), ABOUT updates | Close-out |
| 8 | Skills rewired to §13 | Cohesion |

*Interim:* save §14 as `Registry_Seed.md` in Dropbox so skills have something to validate against before Phase 2 ships.

---

## 20. Out of scope

- Writing `Posting_Strategy.md`, `Release_Strategy.md`, `00_System_Map.md`.
- Beast Mode's hook/CTA library rewrite.
- A `channel` column on Priorities (v2).
- Feed-driven MailerLite group IDs inside signup forms (v2).
- Registry consumers for Sequence, Simply-Creative-Experiences, Puzzle Vault's link list (v2).
- Any AI call from inside an app (D15).
- Recurring series (⚠8).
- A `/create-giveaway` skill, `Giveaway_Official_Rules.md`, the giveaway section of `Posting_Strategy.md` and an entry-page generator: later deliverables.
- Refer-a-friend or tiered rewards, entrant exports, automatic collection of comments/tags/shares, a winner picker in the tracker, and per-giveaway MailerLite groups: v2.
- Visual tokens (colors, fonts) and prices: the registry stores neither.

# About Project Tracker

**Live app:** <https://projects.frenikadevon.com>

**Last reviewed:** 2026-10-17, against the code in this repository at that date. The integration contract (what this app owns, its inputs, outputs, dependencies, vocabulary, constraints and quirks) is in §15.

## 1. Purpose & objective

Project Tracker is the internal production-management hub for **Frenika Devon** (all three brands: Simply Creative Experiences, Simply Art & Designs, Simply Business Support): every mystery game, elimination puzzle, online mystery, escape room, printable and digital product moves through it from idea to launch. Its job is narrower than a generic project-management tool — it exists to answer three operational questions at a glance:

1. **What's in flight, and where is it stuck?** (Kanban board, WIP limit, dwell-time aging)
2. **Is it actually ready to move forward?** (Definition-of-Done checklist gating Review/Done)
3. **What should I work on next?** (MCP connector's recommendation engine, for use from Claude)

It is also the **system of record that seeds the other apps** in the product pipeline at launch time — see §8. A single JSON import can create the project card here *and* push its marketing tasks into the Priorities app, its social posts into the Content Generator, and (for puzzles) its solver-facing content into the Puzzles app — so the tracker is the one place a launch's data gets typed in. From the project form it can also create the product's landing page, put an elimination puzzle on the public puzzle shelf, seed the Puzzle Vault, build campaign links, and hand out short branded `/go/` links, store the product image cut to every size the public sites draw, and publish puzzles and mysteries to frenikadevon.com on every Save (the `/puzzles` and `/mystery` shelves, hello.frenikadevon.com's featured tile and Quick Cards), and schedule the project's own post on blog.frenikadevon.com and keep it in step with the release date and product image. It can also read Etsy revenue back from the Metrics app (currently switched off — see §5).

It is a small internal tool, not a public product: single shared password, one operator at a time in practice, no user accounts, no multi-tenant concerns.

## 2. Stack & hosting

- **Backend:** vanilla PHP 8, PDO/MySQL, no framework.
- **Frontend:** vanilla HTML/CSS/JS, no build step, no bundler, no npm.
- **Hosting:** IONOS shared hosting, Apache + `mod_rewrite`, served at <https://projects.frenikadevon.com>. Deploys are manual file uploads — there is no CI/CD. Schema changes are `.sql` files in `sql/`, applied from **Diagnostics > Database** (see §11) or by hand.
- **Gitignored config that must still be uploaded:** `config/db.php`, `config/mcp.php`, and `config/integrations.php` (the frenikadevon endpoints + every shared token). A deploy that forgets one of these leaves the corresponding feature broken on the server while working locally — the endpoints that need `integrations.php` say so explicitly when the file is missing, rather than failing obscurely.
- **Timezone:** `America/Chicago`, set once in `config/db.php` and relied on everywhere dates are compared or formatted (daily password, `formatDate()`, DoD/aging math, release countdowns, the puzzle shelf's publish gate).
- **PHP GD extension** is required for product images (the panel says so when it's missing).
- **The one dependency:** `logiscape/mcp-sdk-php` (via Composer), used only by the MCP connector (`mcp.php`). `vendor/` is committed because the host has no Composer.

## 3. Authentication

There are no user accounts — a single **owner-set password** (since 2026-10-15), stored only as a bcrypt hash in the `AppSettings` table, row `password_hash` (`sql/048`; `lib/app-password.php` holds the one check, `appPasswordVerify()`). It is set and changed under **Diagnostics > Password**, which also shows the previous sign-in, wrong passwords since, and recent attempts (`LoginLog`, `sql/054`). When no password is stored, the default **`abc123`** is seeded (as a hash) so a deploy can't lock anyone out, and Diagnostics warns until it is changed; the old daily `DDMMYYFS` password no longer works, and the default is refused if `AppSettings` can't be read. Logins are throttled (5 failures per IP per 15 minutes → 429, counted in a temp file and in `LoginLog`, shared with the OAuth consent login), and every non-GET request needs a same-origin check plus an `X-CSRF-Token` header that `js/csrf.js` adds automatically. `api/auth.php` checks it and sets `$_SESSION['authenticated'] = true`; `config/auth_check.php` enforces it everywhere else — HTML pages redirect to `login.html`, API endpoints return `401` JSON. Both release the PHP session lock as soon as the login is checked, so one browser's parallel requests no longer queue behind each other; a consequence is that a write to `$_SESSION` after `requireAuth()` is silently lost (only `api/auth.php` and `oauth.php` write the session).

Three kinds of caller, three kinds of auth:

| Caller | How it authenticates | Endpoints |
|---|---|---|
| A person in a browser | The app password → PHP session (+ CSRF token on writes) | Everything under `api/` except the ones below. |
| A sibling **server** (Metrics, the `/go` redirector) | `X-Api-Token` header matched against a constant in `config/integrations.php` — **no session is started at all** | `api/released-projects.php` (`METRICS_FEED_TOKEN`), `api/listing-link.php` (`LINK_FEED_TOKEN`). A server can't type a daily password. Both fail closed on an unset or placeholder token. |
| Claude (AI) | Static bridge token, or OAuth 2.1 — see §9 | `mcp.php`, `oauth.php`. Five read tools plus three narrow write tools (`tracker:write` scope). |

`GET /api/health.php` is the sole route with no auth of any kind — it's the connectivity check and touches no database.

## 4. Data model

Two core tables in a 1:1 relationship on `projectID`, plus auxiliary tables that log history, power a specific feature, or hold managed lists.

### `Projects` (one row per product)
| Column | Notes |
|---|---|
| `projectID` | PK. Assigned as `MAX(projectID)+1` on create, not AUTO_INCREMENT (deliberate — see `CLAUDE.md`). Also the id Metrics stores as `project_ref`, which is how revenue comes back per product. |
| `projectName` | Required. |
| `slug` | Lowercase-hyphenated, **must match the product's Dropbox folder name**. UNIQUE, **max 27 characters** (`PROJECT_SLUG_MAX`, so `<slug>-exp` / `<slug>-host` fit Etsy's 32-character SKU; a typed slug over that is refused, a name-derived one is cut back to a whole word, and a longer slug saved before the limit keeps saving). Imports are matched/updated by slug; it is also the landing-page path, the `utm_campaign` value, the `/go/<channel>/<slug>` pretty link, and the key the puzzle shelf matches a card by. |
| `description` | **Retired** by sql/024 — folded into `Details.blurb`, which is the field with downstream consumers. Nothing reads this column; it is kept, unread, so no text is destroyed. |
| `status` | Kanban column: `Backlog`, `Next`, `In Progress`, `Review`, `Done` — or **`Icebox`**, a parked status that is deliberately not a column (see §5). |
| `lane` | Swimlane: `Lane 1 · Puzzles & Games`, `Lane 2 · Growth Bet`, `Lane 3 · Mindful & Shopify`, `Lane 4 · Business Support`, or blank/Unassigned. All lanes share one WIP limit. |
| `landingPage` | URL. For the puzzle types this is pinned to the shared shelf page (`PUZZLE_LANDING_PAGE`) on every save, so the column keeps meaning "where this product is sold from" for every reader of it. |
| `releaseDate` | **The Etsy release date** — labelled that way on the form. Drives DoD gating, MCP risk scoring, `ReleaseDateHistory`, the form's countdown, the puzzle shelf card's `publishDate`, and is what the Metrics app attributes Etsy revenue by. Keeps its old column name so existing imports (`releaseDate`) and `config/dod.php` / `lib/insights.php` / `js/board.js` keep working; `etsyReleaseDate` is accepted as a write alias and both names come back on read. |
| `patreonReleaseDate` | The day the product goes live on Patreon — usually days apart from Etsy. Added by `sql/019`, which also **backfills it from each project's existing `patreon_live` milestone**. Fed on import from that same milestone (the milestone wins if a JSON sends both). Not gated by the Definition of Done, no history table, and preserved on a PUT that omits it. |
| `price` | Drives `PriceHistory`. |
| `blocked` / `blockedReason` | Manual flag; blocks forward Kanban moves until cleared. Rendered as a red toggle **button** in the form sidebar, not a tick box (the checkbox is still in the DOM, clipped, so tab order and screen readers are unaffected). |
| `statusChangedAt` | Timestamp of the last status transition; feeds board aging and metrics dwell time. |
| `dateCreated`, `lastUpdated` | Standard timestamps. |

### `Details` (1:1 with `Projects`, upserted — never separately created)

| Column | Added by | Notes |
|---|---|---|
| `productType` | `sql/016` | The **name** of a leaf row in `ProductTypes` (no FK — see §7). Default `DEFAULT_PRODUCT_TYPE`; the legacy `Online Sequence` is accepted as an alias for `Online Mystery`. Selects the to-do templates, the field labels, and every puzzle-only behaviour. |
| `theme`, `tagline`, `blurb` | 004 / 006 | `blurb` is **the one free-text description field** (sql/024 folded `Projects.description` into it). It gates Review, becomes the puzzle's `description` in the Puzzles DB and the card blurb on the shelf, and shows in the grid's summary panel. |
| `canva`, `dropbox`, `mockUps` | original | Free text ("link or notes"). `canva`, `dropbox`, `listing` and `pinterest` feed the grid's `!` badge. |
| `listing` | original | **The Etsy listing.** Kept its name; `etsyListing` is a write alias and comes back on read. Target of `/go/etsy/<slug>` and of the puzzle shelf card's buy button. |
| `patreonListing` | `sql/021` | The Patreon post. Target of `/go/patreon/<slug>`. Deliberately **not** in the DoD or the `!` badge — every project predates the column. |
| `sequenceLink` | original | The Online Mystery's play URL (the type was called Online Sequence before `sql/031`). |
| `specialPage` | `sql/023` | A one-off page the project needs a link to (bonus download, giveaway form). VARCHAR(500). Gates nothing — that is why it lives here and not beside `landingPage`. |
| `expansionLink` | `sql/025` | Where the expansion pack is, revealed by the `expansion` checkbox. Deliberately **not** part of `listing`, which is the product's own listing. |
| `accessCode` | original | The puzzle code (`Access Code` on non-puzzle types). Matched against `projects.code` in the Puzzles DB — the only identifier the two apps share. |
| `solutionCode` | `sql/020` | The answer a solver types to unlock the reveal. Stored trimmed + **uppercase**; `completionCode` is a write alias. Gates Review **for puzzle types only**. |
| `eliminationType` | `sql/022` | `suspect` or `code` — frenikadevon's own keys, posted straight across as the shelf card's badge. Empty is legal, so not in the DoD. |
| `difficulty` | `sql/026` | One of five **keys**: `relaxing`, `thinking`, `scratching`, `snacks`, `einstein` (1–5 stars). The key is stored, never the label or the star count. Shown for **every** product type. Not in the DoD or the `!` badge. |
| `pinterest`, `expansion`, `blog`, `email`, `socialMedia` | original / 004 | Booleans. All but `expansion` are the four **marketing flags** the Definition of Done requires before Done; they live in their own sidebar "Marketing" card. |
| `hostPack`, `hostPackLink` | `sql/028` | Expansion Pack's twin for printable mysteries. |
| `expansionSlug`, `hostPackSlug` | `sql/044` | Each pack's own slug (VARCHAR 32 — Etsy's SKU limit), so Metrics can file a pack's sales apart from the game. The form fills `<project slug>-exp` / `-host` while the box is ticked (editable). Lowercased, shape- and length-checked, and **unique across every project slug and every other pack** (409 otherwise — two products under one SKU would merge their revenue). Nulled when the pack is unticked or the type is an escape room. Guarded UPDATE; sent to Metrics by `api/released-projects.php`. |
| `addOn`, `addOnLink`, `addOnSlug` | `sql/068` | The Mystery types' third pack, the same shape as Host Pack: the box, where it is sold, and its own SKU slug (default `<slug>-addon`, unique like the other pack slugs). Offered to every child of the Mystery parent (kept on screen once ticked); cleared for off-Etsy types. Its own guarded UPDATE, written only when `addOn` is sent; `addOnSlug` goes to Metrics in `api/released-projects.php`. |
| `patreonLive` | `sql/029` | **Patreon Live (Scheduled)** — confirmation the Patreon post is up or queued. A Review gate whenever a Patreon date is set. |
| `roomNumber`, `betaStartDate`, `betaEndDate`, `earlyReleaseDate`, `earlyReleasePrice`, `accessLiveDate` | `sql/035` | Escape-room fields. `roomNumber` is UNIQUE and is the only link to Metrics' room revenue. |
| `isSpecial` | `sql/036` | The exception flag (collaboration, freebie, not on Patreon). Waives the elimination puzzle's Patreon date; requires `specialPage` in return. |
| `freeOn`, `mysteryShelf` | `sql/038` | `freeOn` = `puzzles`, `mystery` or NULL — the free gift for joining the list on that page (one project per page). `mysteryShelf` opts a mystery onto `/mystery`, grouped by `theme`. Written by a separate guarded UPDATE. |
| `shortBlurb` | `sql/039` | VARCHAR(75) — the only text on a hello Quick Card. Guarded UPDATE. |
| `season` | `sql/041` | A key from `SEASONS` in `config/seasons.php` (`anytime`, `valentines`, `halloween`, …); NULL = not set. Guarded UPDATE. |
| `notes` | `sql/042` | TEXT (max 20,000 chars) — free-form notes; feeds nothing. Guarded UPDATE. |
| `blogPostJson`, `blogPostId`, `blogPostAt`, `blogImageSha` | `sql/043` | The project's own blog post (see §5 *Blog post*): the imported Import Post JSON (kept so a failed create retries on the next Save), the blog's post id, the publish time last sent, and the sha1 of the `blog` image last sent. Written **only** by `blogLinkStore()` in `lib/blog-link.php`, never by the details upsert — so deliberately not in `DETAILS_COLUMN_MIGRATIONS`. |
| `vaultDescription`, `vaultInstruction`, `vaultHints`, `vaultCompletionNote` | `sql/047` | The Puzzle Vault copy a vault puzzle is created from. **Not on the form** — written only by the import (guarded UPDATE), read by ✨ Create in Vault via `puzzleVaultCopy()`. `vaultHints` is a JSON array, max 10. |
| `holiday` | pre-`sql/001` | Orphaned in the live schema — no UI field or endpoint writes it any more. |

**`isIncomplete`** (grid `!` badge) is computed in SQL, not stored: true if the Details row is missing, or any of `canva`/`dropbox`/`mockUps`/`listing`/`pinterest` is empty. **`mockUps` is exempt for `Elimination Puzzle`** — those ship as printable PDFs and never get a mock-up link, so requiring one would badge every puzzle forever. `lib/insights.php` recomputes the same rule for the MCP connector; change both together. Nothing added since `sql/020` joins this badge, deliberately: every existing project predates those columns, so folding one in would badge the whole board the day the migration runs.

### Auxiliary tables
| Table | Written by | Purpose |
|---|---|---|
| `ReleaseDateHistory` | `api/projects.php`, automatically whenever `releaseDate` changes | Audit trail, shown on the form. |
| `PriceHistory` | `api/projects.php`, automatically whenever `price` changes | Audit trail, shown on the form — with the live Etsy revenue panel beneath it. |
| `StatusHistory` | `api/projects.php`, automatically on every status change | Powers `api/metrics.php`'s dwell-time/lead-time replay and the MCP "stuck" detector. |
| `ProjectDates` | `PUT /api/project-dates.php` — **only via import**, no manual form field | Named milestones (Patreon Coming Soon, blog post, etc.) shown read-only on the form; known keys/order in `config/project-dates.php`. Writing **`patreon_live`** also sets `Projects.patreonReleaseDate` — the milestone and the column are the same fact. One-way: a form save doesn't rewrite the milestone. |
| `Todos` / `ProjectTodos` | `api/todos.php` (templates) / `api/project-todos.php` (per-project completion) | The to-do checklist template projects inherit, managed on the Diagnostics page. |
| `ProductTypes` | `api/product-types.php` (Diagnostics > Types) | `typeID`, `typeName` (UNIQUE, ≤50), `parentID` (`sql/031`, one level deep), `sortOrder`, `createdAt`. Parents **Mystery** (Printable / Online / Interactive / Combo Mystery), **Puzzle** (Elimination / Online Puzzle), **Printables** (Stickers, Trackers, Journal — `sql/040`), plus childless **Escape Room**, **Digital** and **Other**. A type with children is a heading, never a value. Renaming one also rewrites `Details.productType` everywhere in the same transaction; deleting one is **refused** while a project still uses it. |
| `TodoTypes` | `api/todos.php` | `(todoID, typeID)` composite PK, both FKs `ON DELETE CASCADE`. Added by `sql/018` (replacing the single `Todos.typeID` from 016). **The absence of rows is meaningful** — it stores "applies to every type" (while `Todos.appliesSpecial` is 0). Never backfill it one-row-per-type. `Todos.appliesSpecial` (`sql/037`) scopes a template to special projects, whatever their type. |
| `ProjectUtmLinks` | `api/utm-links.php`, `api/landing-page.php`, `api/puzzle-listing.php` — generated, never typed | One row per (project, channel) campaign link: `channel` (= `utm_source`), `medium`, `campaign` (the project slug), `url`, `dateCreated`. `UNIQUE (projectID, channel)` + `ON DELETE CASCADE` is what makes regeneration an update rather than a pile of duplicates. Channel list in `config/utm.php` — adding one needs no migration. |
| `Links` | `api/links.php` (the Links page) | The **one-off links**, and the only table here with no `projectID`: `linkID`, `name`, `slug` (UNIQUE), `url` (VARCHAR(2000) — a share URL with tracking parameters runs long), `dateCreated`, `lastUpdated`. Added by `sql/027`. Its UTM variants are **derived, never stored** (see §5). |
| `AppSettings` | `lib/app-password.php` (`sql/048`) | Key/value settings; today only `password_hash`. |
| `ProjectPromptsDone` | `api/project-prompts.php` (`sql/045`) | One row per project + Content-app prompt marked ✓ Done. No FK to the other database. |
| `Todos.linkedField` | `api/todos.php` (`sql/046`) | A key from `TODO_LINK_FIELDS` in `config/todo-fields.php`; the to-do counts as complete while that field is filled (derived, never written). |
| `OAuthClients` / `OAuthCodes` / `OAuthTokens` | `oauth.php` | OAuth 2.1 state for the claude.ai web MCP connector only. Self-contained, no FK into `Projects`. Secrets stored as SHA-256 hashes only. |

## 5. Feature tour

| Page | File | What it's for |
|---|---|---|
| Grid view | `index.php` / `js/main.js` | Default landing page. Search + theme filter, client-side sort on every column (Name, Status, Theme, Etsy Release, Patreon Release, Last Updated — blanks always sink), `!`-incomplete badges, row click opens a summary/edit modal (with 📋 pretty-link buttons beside each listing), **Import JSON** button, **Archive** view (`?archived=1`, Done cards released more than 60 days ago), **Icebox** view (`?icebox=1`). Nav buttons to Board, Metrics, Links, Diagnostics. |
| Kanban board | `board.php` / `js/board.js` | Drag-and-drop across the 5 columns and 4 lanes. Client-side WIP limit (3 "In Progress"), blocked-card guard, and Definition-of-Done gate on moves into Review/Done — all re-enforced server-side. Shows a readiness pill (what's still missing for the next gate) and a dwell/age pill (14-day aging highlight) per card. |
| Project form | `project-form.php` / `js/project-form.js` | Create/edit — the app's centre of gravity. See the breakdown below. |
| Links | `links.php` / `js/links.js` | The **one-off link shortener** — paste `Name \| URL` lines, get `frenikadevon.com/go/<slug>` back on the clipboard, plus seven platform-tagged variants. |
| Metrics | `metrics.php` / `js/metrics.js` | Average and per-project time-In-Progress, time-In-Review, and lead time (Next→Done), replayed from `StatusHistory`. |
| Registry | `registry.php` / `js/registry.js` | Brands & channels (with aliases: MailerLite groups, Metrics keys, legacy names), platforms & accounts, product-type defaults (DoD profile, release spine, engine, default channel and platforms), seasons & holidays with their dates, and Health (warnings, Seed missing rows, channel backfill). |
| Diagnostics | `diagnostics.php` / `js/diagnostics.js` | Despite the name, this is the **managed-data page**: the to-do template manager (add/edit/delete/reorder, each template linkable to one or more Types and/or Special projects), the two-level **Types** list, and **Database**, which shows pending migrations and applies them. |
| Login | `login.html` / `js/login.js` | Password form. |

### The project form, panel by panel

- **Left column — core fields:** name, slug, type toggle (rendered from `GET /api/product-types.php`, wrapping, and relabelling "Access/Puzzle Code" and "Sequence Link/Puzzle URL" per `PRODUCT_LABELS`), theme picker with inline "+ New", both release dates, price, tagline, blurb, difficulty, elimination type, the two codes and the Puzzle Vault panel, the Definition-of-Done checklist, the read-only Important Dates card, To Dos, Action Items, price/release history, and the Etsy revenue panel.
- **Loading:** the form loads the project, paints the Definition-of-Done checklist at once, then loads every other panel in parallel (`Promise.allSettled`), so a slow sibling app can't hold the checklist hostage. The shelf lookup only runs for puzzle types.
- **Type picker:** a parent `<select>` with a segmented row of only that parent's children; a childless parent (Escape Room, Digital, Other) is itself the value.
- **Product Image:** one image per project, cut server-side (GD) into `square` 1200², `portrait` 900×1200, `poster` 1200×1500, `share` 1200×630, `vault` 1520×760 and `blog` 1600×1000 (the blog post's featured image). Stored under `uploads/project-images/<id>/` (no DB column; denied over HTTP; served only via `api/project-image.php`). The same group holds **⭐ Feature on hello** (pin/unpin the hello.frenikadevon.com featured tile) and **📱 Add to Quick Cards** (posts the saved Short Blurb, `square` image and pretty link).
- **Import buttons:** **Import Tasks** / **Import Content** (Marketing card) and **Import Dates** (Important Dates card) link a skill's standalone JSON to a saved project; Import Dates warns when the file's release date differs from the saved one.
- **Add-on slugs:** ticking Expansion Pack or Host Pack reveals that pack's slug field, pre-filled `<project slug>-exp` / `-host`; a default keeps following the project slug until someone types in it.
- **To Dos:** ticked items collapse behind an "N completed" toggle.
- **Sidebar:** **Project Information** first (the "what am I looking at" summary, carrying the two **release countdowns** — a row disappears once its date has passed or was never set, and the count is calendar-day to calendar-day off Chicago time, read from the *inputs* so it moves as you type), then Status (including `Icebox — parked`), then **Marketing** (the four launch flags the DoD grades), then the blocked toggle.
- **Project Links & Details:** canva, dropbox, mock-ups, both listings, sequence link, special page, expansion link — each of the free-text link fields carrying a 🌐 that opens it in a new tab, enabled only when the value actually parses as `http(s)` (`mockUps` excluded — it usually holds a folder name). The **puzzle shelf** row and the **campaign-links panel** live here too.
- **Fields that hide themselves** — always under the rule *never hide a value someone already entered*: Solution Code, Elimination Type and Expansion Pack are puzzle- or checkbox-conditional but stay visible when a value is saved; the Landing Page field is replaced entirely by the shelf row for puzzle types; and Puzzle Code / Solution Code / Puzzle URL come off the form once the Puzzle Vault matches, because the panel shows them read-only beside the puzzle they open.

### Landing page & campaign links

Full detail in [landing-page-automation.md](landing-page-automation.md).

- **Create Landing Page** (shown when the field is empty, for non-puzzle types) opens a dialog to upload or paste the Landing Page JSON the `puzzle` / `mysterygame` / `onlinemystery` skills already generate. That goes to frenikadevon.com, which creates `games/<slug>.json` + the pretty-URL stub and returns the live URL. The URL is saved, the campaign links are generated, and the DoD "Landing page" item ticks.
- **Create UTM Links** (shown when there's a landing page but no links) covers pages made by hand or before this existed. It sits in `#utmActions` beside the links panel in Project Links & Details.
- **The links panel** lists one row per channel with its own **Copy** button, plus **Regenerate** to rebuild them all from the current URL.

Eight channels — the seven from playbook task 5.2: tiktok / instagram / facebook / threads / pinterest (`medium=social`), email (`email`), blog (`referral`) — plus purchase (`product`), for links placed inside a product a customer already bought; `utm_campaign` is the project slug. The list lives in `config/utm.php` — adding a channel is a config edit, not a migration.

Clicks on these links are recorded by frenikadevon and read in the **Metrics** app's daily entry form. This app stores the links; it never sees the click data.

### Pretty listing links (`/go/etsy/<slug>`, `/go/patreon/<slug>`)

A 📋 beside each listing field on the form, and beside each listing in the grid's summary panel, copies a **short branded link** instead of the field's contents: `frenikadevon.com/go/etsy/<slug>` 302s to the real Etsy or Patreon listing, tracking parameters and all. Etsy and Patreon won't serve a vanity path on their own domains, so the link had to live on a domain we control.

- The redirect target is the stored listing URL **verbatim**, so `ref` / `click_key` / `share_time` still travel — the pretty link behaves exactly like the long one.
- **The lookup runs on every click, deliberately** (`api/listing-link.php`), so fixing a wrong listing on the form fixes every pretty link already printed in a caption.
- The button is disabled until the link would actually resolve — the redirector reads the *saved* slug and *saved* listing — and says which piece is missing.
- The redirector itself runs on frenikadevon (`docs/pretty-links/go.php` + `listing-redirect.php`, kept in this repo so both halves of the feature stay together). Full flow: [pretty-links.md](pretty-links.md).

### One-off links (the Links page)

A one-off link is a pretty link with no project behind it — a supplier page, a tutorial, an affiliate URL. Paste lines, get `frenikadevon.com/go/<slug>`. Full flow: [one-off-links.md](one-off-links.md).

- **Path depth tells the two kinds apart:** one segment (`/go/patreon`) is a one-off link resolved against the `Links` table; two (`/go/patreon/the-code-isnt`) is a project's listing on that channel. They cannot collide, so a one-off link may safely be named after a channel.
- **A rename does not change the slug** — the slug is the half already printed in captions. Re-slugging is possible behind a confirmation.
- **The platform-tagged variants are derived, never stored** (`linkUtmUrls()` in `lib/links.php`), because a one-off link's base is built from its slug and its `utm_campaign` *is* that slug. A stored table could only disagree, and adding a channel would need a regenerate pass instead of taking effect on save.
- **The tag rides on the short link, not the destination:** the redirector merges appended parameters onto the target — **replacing** a same-named parameter rather than appending a duplicate, so a pre-tagged Patreon share URL doesn't leave the destination to pick — and everything not overridden survives byte for byte. The click also passes through a server we own on the way, which is the only place a click on somebody else's site can be counted at all. `/go/link/` fires the Metrics beacon; `/go/etsy/` and `/go/patreon/` deliberately stay silent (their project's landing page already reports its own visits, so counting both would double-count).
- Keep link slugs distinct from landing-page slugs — nothing enforces it and both report to Metrics under `slug`.

### The Puzzle Vault

The Puzzles app (`puzzles.frenikadevon.com`) seen from the project form, matched **by the puzzle code** — `Details.accessCode` here against `projects.code` there, both normalized to trimmed uppercase. No stored id on either side, deliberately: the code is what's printed on the PDF, so it is the one identifier that can't be quietly wrong. Full flow: [puzzle-vault.md](puzzle-vault.md).

- The panel shows the matched puzzle, its hint count, its **solution code read straight from the vault** (the vault is the system of record; where the tracker's column is empty it is backfilled on read — best-effort, and pointedly without touching `lastUpdated`), and a 🌐 that opens the three platform-tagged share links (general / Etsy / Patreon) with **Copy** and a **QR download** each.
- **The panel reads saved state, not the inputs** — the vault was asked about the code the server has. The one exception is a code being typed into an unlinked project, which is what `api/puzzle-link.php` answers live.
- **A typed code has exactly four answers:** `taken` (another project holds it — no button, pick another), `link` (🔗 Link Puzzle), `create` (✨ Create in Vault, seeded from the project itself), `unavailable` (the vault couldn't be asked). `api/details.php` refuses the save on the same rule with a `409`, naming the project that holds the code — the panel's message is a warning in time, the save refusal is what actually stops two projects claiming one puzzle.
- **Two create paths, one difference:** ✨ **Create Puzzle** takes the skill's `Project Data.json` and seeds the hints; ✨ **Create in Vault** builds from the project alone and therefore has **no hints** — the response says so rather than leaving it for a solver to discover. Both write the same row through `seedPuzzle()`.
- **Drift is reported, not resolved:** two non-empty codes that disagree show the vault's value with a wavy underline and name the tracker's in the tooltip. Adoption only ever fills an empty column.

### The puzzle shelf (`frenikadevon.com/puzzles`)

An elimination puzzle has no landing page of its own — it is one card on a shared shelf. So for the puzzle types the Landing Page field is hidden and replaced by a shelf row. Full flow: [puzzle-shelf.md](puzzle-shelf.md).

- **The card is matched to the project by slug**, and is built entirely from what the project already holds: name → title, slug → slug, `eliminationType` → badge, `difficulty` → stars, `listing` → the Etsy link, `blurb` → description, `releaseDate` → `publishDate`. A missing listing or blurb is refused **by name**, because each lives somewhere different on the form.
- **`publishDate` holds the card back until launch day** — a scheduled card neither widens the shelf grid nor appears in its JSON-LD early. A missing or unparseable date publishes immediately, because every pre-existing card has none.
- **The thumbnail is never sent.** Images are chosen by eye and uploaded by hand in landing-admin; the reply's `hasImage:false` keeps a crossed-out image marker beside the link until one is.
- **The + never comes back once a card exists**, and is withheld entirely when the shelf can't be reached — posting blind could duplicate a card that is already there.
- **Campaign links are generated when the card lands**, not on save — a tagged link handed out before the card exists sends people to a shelf the product isn't on. The manual **Create UTM Links** button covers a puzzle listed before this changed.

### The Puzzle Desk (`puzzles.frenikadevon.com/desk`) — Online Puzzle's shelf

**`Online Puzzle` means an online elimination puzzle played on the Puzzle Desk** (no longer a legacy name; SPEC_PuzzleDesk.md §13). Its playable case — ledger, clues, Threads, Side Cases, the Case Closed card — is authored in the **Desk admin** (`puzzles.frenikadevon.com/desk/admin.php`, behind the Vault admin login) under the project's **Puzzle Code** (`Details.accessCode` = the Vault `projects.code` the case points at). What the tracker owns is the *listing*, exactly as it owns a shelf card:

- **The form shows a Puzzle Desk row instead of the Puzzle Shelf** (`renderDeskRow()` in `js/project-form.js`), and the pinned landing page is the Desk (`puzzleLandingPageFor()` in `config/puzzle-vault.php`), never `/puzzles` — an Online Puzzle is not sold from there. `api/site-sync.php` never sends it to `/puzzles`, and `api/puzzle-listing.php` refuses it.
- **The + (`api/desk-listing.php` POST)** copies name → listing title, `blurb`, `/go/etsy/<slug>` (the pretty link), `releaseDate`, `difficulty` and `eliminationType` onto the case (`desk_cases`, `settings.tracker`) and publishes it. It is refused **by name** when the slug, the Etsy listing or the blurb is missing, when **no valid playable case exists for the code** (none, a test fixture, the demo/teaser, or one that fails the Desk's validator), or when the case's slug differs from the project's (the shared card links to `/go/etsy/<slug>`).
- **It stays hidden until the release date** — the Desk compares dates in Central time when the page loads, so no scheduled job is needed.
- **Every later Save re-copies the listing** (`api/site-sync.php`), so the tracker wins over a hand edit; the Desk admin shows those four fields read-only once the tracker has listed the case.
- Writes go straight into the Vault database (`linkedDb('puzzle')`, `lib/puzzle-desk.php`), like the vault panel; the GET is best-effort and an unreachable database says why.
- **Registry:** release platform **Puzzle Desk** (`puzzle-desk`; owned media, automation auto, publisher tracker), a launch default for Online Puzzle — `sql/057_puzzle_desk_platform.sql` (data only; run by hand).

### Etsy revenue on the form

**Switched off since 2026-09-19** (`SHOW_PROJECT_REVENUE = false` in `js/project-form.js`): the call to Metrics on the same shared host was causing 504s for every site. The endpoint and the Metrics side are untouched; flipping the constant restores it.

Under Price History, because "what we charge" and "what that brought in" are one question asked twice. `api/project-revenue.php` asks the Metrics app what this project has earned, keyed on `Projects.projectID` — the same id that travelled *out* to Metrics via `api/released-projects.php`, so neither side keeps a mapping table. It **always answers 200 when the project exists**: an outage, a missing config file, a token mismatch or an unapplied migration over there each come back as `available:false` plus a printable `reason`. A product with no Etsy release date short-circuits before the call — "not released yet" beats a `$0.00` that reads like a flop. Full flow: [project-revenue.md](project-revenue.md).

### Publishing to the public sites (every Save)

After a successful Save (and after an image upload), `api/site-sync.php` sends puzzles (`Elimination Puzzle`) and mysteries (Printable / Online / Interactive / Combo Mystery) to frenikadevon's `catalog-sync-api.php`, which upserts the `/puzzles` card and the catalog; hello's featured tile and experiences.frenikadevon.com follow. It sends the `/go/etsy/<slug>` link, the Etsy release date, type/difficulty, `freeOn`, `mysteryShelf`, `theme` and the `square` + `poster` cuts. A project missing its slug, listing or blurb answers `{synced:false, needs:[…]}` — not an error (a freebie needs no listing). Release dates are compared by the sites at render time, so no scheduled job is needed. Best-effort: a failure is a toast and saving again retries. frenikadevon **overwrites** hand edits to synced fields. The first time a puzzle's card lands, its UTM links are generated.

### Blog post (blog.frenikadevon.com)

A project can own **one** blog post — the "best times to do an elimination puzzle" post the `puzzle` skill writes into `Project Data.json` as `blogPost` (the blog's own Import Post JSON). `importOne()` sends it to `api/blog-sync.php`, which stores it in `Details.blogPostJson` and creates the post through the blog's token API (`project-api.php`), linked to the project by **slug** and **scheduled for 9:00 on the `blog_tips_post` Important Date** (Etsy-anchored, T+1; falls back to the Etsy release date + 1).

`blogSyncProject()` in `lib/blog-link.php` is the one reconcile function, run from every form Save and image upload (`syncBlog()`), after **Import Dates**, and from `rescheduleProjectPlan()` — so the MCP `set_release_date` moves the post too. It retries a create that failed, sends the date only when it differs from `blogPostAt`, and sends the product image's `blog` cut only when its sha1 differs from `blogImageSha`. The blog only moves a post that is still scheduled. A post deleted on the blog answers `gone`, and the link **and** the JSON are cleared so it is never silently re-created. Never throws — failures are warning toasts, and saving again retries. Needs `BLOG_API_TOKEN` (see §8).

### Free gift & the /mystery shelf

`Details.freeOn` makes a project the free gift for joining the mailing list on `/puzzles` or `/mystery` — one per page; setting it clears the previous holder. A free gift is **outside the Definition of Done entirely**: no Review/Done requirements, no `!` badge, no insights risk. `Details.mysteryShelf` puts a mystery on `/mystery`, grouped by theme.

### Vault hand-off

Linking or creating a vault puzzle (`api/puzzle-link.php`, `api/puzzle-create.php`) also sets `request_feedback`, `cta_enabled`, `cta_kind` and `patreon_post_url` on the vault puzzle, and POSTs the `vault` image cut to the Puzzles app's `SetBanner` (needs `PUZZLES_API_TOKEN`). An edited Patreon Listing follows to the vault on Save. Both are best-effort.

### Icebox

A status that is deliberately not a board column, ordered before Backlog, for work ruled out for the current horizon. Icing is always a backwards move (no DoD gate); un-icing is forward. Iced cards are hidden from the grid, board and MCP snapshot (`?icebox=1` shows them); `?id=` / `?slug=` lookups still find them.

### Escape rooms

A different kind of project with its own Definition of Done (`dodEscapeRoomReviewMissing()`; people-facing criteria in [DOD-Escape-Room.md](DOD-Escape-Room.md)). No Etsy/Patreon release, listing, access code, expansion or host pack — the **server clears** a stray Etsy date, listing and add-ons so a room never enters Metrics' Etsy feed. Room Page is `landingPage` relabelled. **Review** = beta window ended; **Done** adds the access-live date having arrived, plus the marketing flags. Room # is UNIQUE and is how Metrics attributes room revenue; `api/released-projects.php` sends a separate `rooms` list.

### Product-type exemptions

- **Printables** (Stickers, Trackers, Journal) and **Digital** drop the Landing page and Special page Review rows; Digital also drops Patreon Live. Their unused fields hide while empty.
- **Special projects** (`isSpecial`) waive the elimination puzzle's Patreon date and owe a Special Page instead; the grid summary shows Special Page in place of Landing Page.

### Definition of Done

Server-authoritative in `config/dod.php` (client mirror in `js/dod.js` for instant UI feedback; both must stay in sync). Gates forward Kanban moves:

- **To reach Review:** `releaseDate`, `price`, `landingPage`, `dropbox`, `listing`, `blurb` — plus `accessCode` and `sequenceLink` **only if** the type is `Online Mystery` (`isOnlineMysteryType()`, which also accepts the legacy name `Online Sequence`), and `solutionCode` **only if** it is a puzzle type (`Elimination Puzzle` / `Online Puzzle`, per `PUZZLE_TYPES`). Without the solution code a puzzle's Verify page can never reveal anything. **For the puzzle types, `landingPage` and `listing` are skipped here** — a puzzle sells from the shared shelf and has no page of its own, and it is finished and reviewable as a PDF before the listing is written from its blurb and mock-ups.
- **To reach Done:** everything above, plus `pinterest`, `blog`, `socialMedia`, `email` — and, for the puzzle types only, the Etsy `listing` that Review let through (`dodDoneMissing()`, mirrored by `dodDoneExtraChecklist()` in `js/dod.js`).

**Elimination puzzles additionally owe before Review:** a Patreon release date (unless special), Patreon Live, difficulty, and the puzzle **fully in the vault** (matched, with a completion code and at least one hint). The vault check is passed in as context and only asked on an actual status change. **Patreon Live** is required for every type whenever a Patreon date is set (except Digital). Escape rooms, printables, digital, special projects and free gifts vary as described above.

**Online Puzzles additionally owe before Review:** a **playable case** on the Puzzle Desk for the project's code that passes the Desk's validator, and that case's **Case Closed card art and tagline** (`deskDodContext()` in `lib/puzzle-desk.php`, passed in as context exactly like the vault check — absent = not asked, which never blocks). The form fills both from its Puzzle Desk row. They keep the puzzle rules too: solution code at Review, Etsy listing at Done.

Note this is the **Definition of Done only**: the grid's `!` badge still counts a missing listing for every type, because it answers "is this record filled in", not "may this card advance".

The same rules back the board's readiness pill, the form's checklist, and the MCP connector's risk scoring (`lib/insights.php` imports `config/dod.php` directly), so all three surfaces agree on what's actually missing.

### WIP limit & archiving

`WIP_LIMIT = 3` for "In Progress", enforced server-side in `lib/project-write.php` and mirrored (for instant feedback) in `js/board.js` and `lib/insights.php`'s `WIP_LIMIT_FOR_INSIGHTS` — all three must change together. `ARCHIVE_DAYS = 60`: the grid auto-hides Done cards whose **Etsy release date** (access-live date for rooms) is more than 60 days ago; the Archive toggle shows them. A Done card with no release date never archives.

## 6. JSON specifications

### Import JSON (single project)

Full field-by-field spec: [import-project.md](import-project.md); template: [import-project.example.json](import-project.example.json).

- Accepts one project object or an array of them.
- Matched to an existing project **by `slug`** — same slug updates in place, otherwise creates new.
- Forces the project into `In Progress` on import (unless the WIP limit is full, in which case it's imported but left in its current column with a warning).
- Details may be nested under `"details"` **or** placed flat alongside the project fields — both work.
- An optional `importantDates` object (top-level or nested in `details`) seeds `ProjectDates` milestones — the *only* way those get populated; there is no manual form field.
- Project IDs and timestamps are assigned by the server — don't send them.

A complete template, with every currently-supported field:

```json
{
  "projectName": "Midnight at the Manor",
  "slug": "midnight-at-the-manor",
  "status": "In Progress",
  "releaseDate": "2026-08-15",
  "patreonReleaseDate": "2026-08-01",
  "price": 12.00,
  "importantDates": {
    "patreon_coming_soon": "2026-08-08",
    "email_coming_soon":   "2026-08-12",
    "blog_post":           "2026-08-15",
    "patreon_live":        "2026-08-15",
    "email_available_now": "2026-08-15",
    "patreon_remove":      "2026-09-14"
  },
  "details": {
    "productType":     "Elimination Puzzle",
    "theme":           "Halloween",
    "tagline":         "A short one-line tagline.",
    "blurb":           "A short marketing blurb describing the project.",
    "difficulty":      "scratching",
    "eliminationType": "suspect",
    "accessCode":      "MANOR26",
    "solutionCode":    "BUTLER",
    "canva":           "https://www.canva.com/design/xxxxxxxx",
    "dropbox":         "https://www.dropbox.com/scl/fo/xxxxxxxx",
    "mockUps":         "https://example.com/mockups or a folder name",
    "listing":         "https://www.etsy.com/listing/000000000",
    "patreonListing":  "https://www.patreon.com/posts/00000000",
    "sequenceLink":    "https://example.com/play/manor",
    "specialPage":     "https://frenikadevon.com/bonus-download",
    "shortBlurb":      "Up to 75 characters for a Quick Card.",
    "freeOn":          null,
    "mysteryShelf":    false,
    "season":          "halloween",
    "notes":           "Free-form notes.",
    "expansionLink":   "https://www.etsy.com/listing/111111111",
    "expansionSlug":   "midnight-at-the-manor-exp",
    "pinterest":   false,
    "expansion":   false,
    "blog":        false,
    "email":       false,
    "socialMedia": false,

    "hints":           ["Hint for clue 1", "Hint for clue 2"],
    "completionNote":  "Text revealed after the correct solution code is entered.",
    "requestFeedback": true
  },
  "blogPost": { "…": "the blog's Import Post JSON (puzzle skill only)" }
}
```

**Important dates — the known keys**, in the order the form shows them:

| Key | Milestone |
|---|---|
| `patreon_coming_soon` | Coming Soon post goes up on Patreon |
| `email_coming_soon` | "Coming Soon" email to subscribers |
| `blog_post` | Blog post published |
| `patreon_live` | The product itself is posted on Patreon — **also fills `Projects.patreonReleaseDate`** |
| `email_available_now` | "Available Now / It's Live" email |
| `blog_tips_post` | The project's own blog post goes live at 9:00 (Etsy-anchored, T+1) — drives the post's schedule |
| `patreon_remove` | Product removed from Patreon (end of run) |

The Etsy release date is **not** repeated here — it stays the project's `releaseDate`. If a file sends both `patreon_live` and a top-level `patreonReleaseDate` with different dates, **the milestone wins** (it's written last, and it's the date the marketing timeline computed).

**Accepted aliases** — send one name, never both; two copies of one fact can disagree:

| Alias | Canonical field | Why it exists |
|---|---|---|
| `etsyReleaseDate` | `releaseDate` | The column kept its old name so every skill-generated bundle keeps working. Both names come back on read. |
| `etsyListing` | `listing` (Details) | Same arrangement, for `sql/021`'s rename that wasn't. |
| `completionCode` | `solutionCode` (Details) | The name older puzzle bundles used before the tracker stored the answer. |
| `description` (project level) | `details.blurb` | `sql/024` folded the two description fields into one. |

**Value constraints worth knowing:** dates are `YYYY-MM-DD`; `difficulty` must be one of `relaxing` / `thinking` / `scratching` / `snacks` / `einstein` (the *key*, never the label and never the star count); `eliminationType` must be `suspect` or `code`; `solutionCode` is stored uppercase, max 20 chars; `hints` is capped at 10 (extras dropped, blanks skipped); an unrecognised `productType` is legal and simply matches no typed to-do templates. `season` is a `SEASONS` key (the label is accepted too); `expansionSlug` / `hostPackSlug` follow the form's rules (≤32 chars, unique); `blogPost` is optional and only the puzzle skill emits it. `shortBlurb` / `freeOn` / `mysteryShelf` / `season` / `notes` / `expansionSlug` / `hostPackSlug` are only sent when the bundle carries them, so a re-import never blanks values set on the form. Omitted fields fall back to their defaults — `productType` to `DEFAULT_PRODUCT_TYPE`, booleans to `false`, everything else to null.

### Bundled import (project + marketing + content)

A tagged array whose elements carry `import_type` — one file that seeds three apps in one Import JSON action. This is exactly the shape the mystery/puzzle-generation skills write as `Project Data.json`.

```json
[
  { "import_type": "project",          "version": "1.0", "projectName": "…", "details": { "…": "…" } },
  { "import_type": "marketing",        "version": "1.0",
    "items": [ { "title": "…", "due_date": "2026-09-01", "category": "…", "priority": "High", "goal": "…", "brand": "…" } ] },
  { "import_type": "content_calendar", "version": "1.0", "product": "…",
    "items": [ { "platform": "…", "caption": "…", "date": "2026-09-01", "time": "10:00", "pillar": "…", "title": "…", "hashtags": "…", "link": "…", "asset": "…", "notes": "…" } ] }
]
```

- `project` sections import exactly like a plain project object (and trigger the Puzzles-DB sync below, if applicable).
- `marketing` sections → `POST /api/marketing-sync.php` (the Priorities app).
- `content_calendar` sections → `POST /api/content-sync.php` (legacy `import_type: "content"` still accepted).

All three syncs are **best-effort**: a sibling app being unreachable never fails the project import itself — the UI shows a toast warning instead.

### Puzzle payload (forwarded to the Puzzles app)

When an imported project's `productType` is `Elimination Puzzle` (or `Online Puzzle`, the Puzzle Desk type), these fields are *not* stored in the tracker's own `Details` table — they're forwarded whole to `POST /api/puzzle-sync.php`:

```json
{
  "hints":           ["Hint for clue 1", "Hint for clue 2"],
  "completionNote":  "Text revealed after the correct completion code is entered.",
  "requestFeedback": true
}
```

The code that unlocks that note is the project's own `solutionCode`, forwarded to the Puzzles DB as `completion_code` (`completionCode` is still accepted as its alias, and either name fills both the tracker field and the puzzle page). `solutionCode` and `accessCode` are stored uppercase to match the Puzzles app's own normalization. A duplicate code is **skipped**, never overwritten, so re-running an import can't clobber edits made in the Puzzles admin.

### Create Puzzle (from the form, not an import)

`POST /api/puzzle-create.php` accepts a whole `Project Data.json`, just its `details`, or a `{project:{…}}` wrapper:

```json
{ "projectId": 12, "puzzle": { "…": "a Project Data.json, or its details object" } }
```

Unlike the import path this is **not best-effort** — a failure is reported in full, nothing is written locally, and an already-existing code is **refused** rather than adopted (silently pointing a project at somebody else's puzzle only surfaces when a solver gets the wrong reveal).

### Landing Page JSON

Passed through to frenikadevon verbatim by `POST /api/landing-page.php` — the tracker does not interpret it. The schema is frenikadevon's (`docs/landing-page-json-guide.md` over there); the `puzzle` / `mysterygame` / `onlinemystery` skills emit it ready to upload.

```json
{ "projectId": 12, "page": { "…": "the Landing Page JSON from the skill" } }
```

Malformed JSON is caught in the browser before any network call. A slug that already has a page, or a project that already has a landing page, comes back `409`.

### One-off links (paste format)

`POST /api/links.php` takes either a pasted blob or explicit items:

```json
{ "text": "Supplier catalogue | https://example.com/catalogue\nOur Patreon | https://patreon.com/frenikadevon" }
```
```json
{ "items": [ { "name": "Supplier catalogue", "url": "https://example.com/catalogue" } ] }
```

One link per line, `Name | URL` — a **tab** separates just as well (which is what a spreadsheet paste gives you), and whichever of the two comes first wins, so a name may contain the other. A line that is only a URL is accepted and named after itself. **Every line comes back, including the bad ones, each carrying its own error** — nine good links out of ten should land, and the tenth should say what's wrong with it. A line is refused when it has no URL, isn't `http(s)` (the redirector will only ever send a browser to those), or is longer than 2000 characters. Re-pasting a line whose name *and* target both already exist returns the existing row rather than minting `summer-sale-2`; a different target under the same name gets the suffix.

## 7. Automation / business logic worth knowing about

- **History is written automatically, never edited by hand.** `PriceHistory` and `ReleaseDateHistory` rows are inserted as a side effect inside `api/projects.php`'s create/update handlers whenever those fields change; their `GET` endpoints are read-only.
- **`StatusHistory` is replayed, not aggregated live.** `api/metrics.php` walks every transition row in PHP to compute dwell time per status and Next→Done lead time — there's no running total column to keep in sync.
- **Definition-of-Done gates are enforced twice** (client for UX, server for correctness) from the same rule file, so a UI bypass can't skip a real requirement.
- **Import always forces `In Progress`** (subject to the WIP limit) — imported projects don't sit in Backlog waiting to be manually started.
- **The MCP connector's "next action" recommendation is a fixed priority ladder**, not a model call: (1) blocked cards holding a WIP slot, (2) overdue releases, (3) In Review, (4) In Progress by urgency/dwell, (5) pull from Next only if a WIP slot is free, (6) an imminent-release Backlog card. See `lib/insights.php::recommend_next_actions()`.
- **Best-effort vs. not is a deliberate split, and it follows who is waiting.** Anything inside an import degrades to a toast warning so the project still lands (`puzzle-sync`, `marketing-sync`, `content-sync`). Anything decorating a form somebody is already using answers `200` with `available:false` and a printable reason (`puzzle-vault`, `puzzle-listing` GET, `puzzle-link` GET, `project-revenue`, `project-action-items`). Anything triggered by a **button click someone is watching** is not best-effort at all: `landing-page`, `puzzle-create`, `puzzle-link` POST and `puzzle-listing` POST report the failure in full, pass the remote message through verbatim, and write nothing locally.
- **UTM links are generated, never typed, and regeneration is an upsert.** `generateUtmLinks()` writes one row per channel with `ON DUPLICATE KEY UPDATE` on `(projectID, channel)`, so re-running rewrites URLs in place and picks up newly-added channels without ever duplicating. The whole point is that the launch playbook's T-16 link-building task **cannot be done retroactively**: skip it and "best post by clicks" is permanently unavailable in the retro.
- **Types drive the to-do templates.** A template with **no** rows in `TodoTypes` applies to every type; one with rows applies only to those. `api/project-todos.php` returns the untyped templates plus the ones linked to the project's type, and the form passes `&productType=` so switching the toggle previews the right list before saving. Reordering renumbers the **whole** `Todos` table, not the filtered subset — renumbering a subset would collide with other types' numbering, and the global pass also repairs the duplicate `sortOrder` values older rows are full of.
- **`Details.productType` has no FK to `ProductTypes`** — it stores the type *name*, so an unrecognised value is legal and simply matches no typed templates. That is what keeps imports lenient and old rows readable. It follows that renaming a type rewrites every project's stored name in the same transaction, that deleting a type in use is refused, and that a project whose saved type has since been deleted still renders it as a checked option so editing an old project can't quietly change its type.
- **Never compare `Details.productType` to `ProductTypes.typeName` in SQL** — the two tables were created years apart, their collations differ, and MySQL raises "Illegal mix of collations". `api/product-types.php` counts per type with a `GROUP BY` matched in PHP for that reason. Comparing a *bound parameter* to either column is fine, which is why the rename, the delete-guard and `api/project-todos.php` are safe. `sql/017` is the optional tidy-up.
- **The puzzle types gate several behaviours at once** — the Puzzles-DB mirror, the solution-code DoD requirement, the landing-page exemption, the listing moving from Review to Done, the shelf row, the hidden Expansion Pack box, the mock-ups exemption on the `!` badge. The authoritative list is `PUZZLE_TYPES` / `isPuzzleType()` in `config/dod.php`; `js/dod.js` and `js/main.js` mirror it client-side. The test is case-insensitive, because `Details.productType` is free text.
- **Values are stored as keys, not labels.** `difficulty` stores `snacks`, not "Snacks Needed" and not `4`; `eliminationType` stores `suspect`, not "Suspect Elimination". Storing the label would pin the wording forever; storing the number would silently re-rate every card the day a level is renamed.

## 8. How this app talks to the rest of the Frenika Devon ecosystem

Project Tracker is the hub of several other applications, all **separate databases/apps**.

```
                        ┌──────────────────────────┐
                        │     Project Tracker      │  ← this app (main MySQL DB)
                        │ projects.frenikadevon.com│
                        └───┬──────────────────┬───┘
       Import JSON / bundle │                  │ buttons on the project form
        ┌──────────┬────────┘                  └────┬───────────┬──────────┐
        ▼          ▼                                ▼           ▼          ▼
   Puzzles DB  Priorities DB   Content Generator   frenikadevon.com    MCP / Claude
  (direct SQL) (direct SQL)     (HTTP + token)     (HTTP + token)      (narrow writes)
        ▲                                            │
        │ Puzzle Vault reads back                    │  a visitor clicks a UTM
        └────────────────────────────────────────────┘  or /go link
                                                        ▼
                                                    Metrics app
   Metrics   ──GET api/released-projects.php──▶  (inbound)   │
   /go       ──GET api/listing-link.php───────▶  (inbound)   │
   this app  ──GET metrics api.php?action=project_revenue──▶ ┘  (outbound, read-only)
```

| Sibling app | Endpoint | Direction & connection | What happens |
|---|---|---|---|
| **Puzzles app** (`puzzles.frenikadevon.com`) | `api/puzzle-sync.php`, `api/puzzle-create.php`, `api/puzzle-link.php`, `api/puzzle-vault.php`, `api/puzzle-qr.php` | **Out & back**, direct MySQL via `linkedDb('puzzle')` (lazy, so an outage there can't break the tracker) | Writes a `projects` row (`code`, `title`, `description`, `puzzle_type`, `completion_code` ← the project's `solutionCode`, `completion_note`, `request_feedback`) plus one `notes` row per hint (max 10), keyed and deduplicated on the uppercased `code`. Also **reads** it back to paint the Puzzle Vault panel and to backfill an empty `Details.solutionCode`. Every read and write goes through `lib/puzzle-vault.php`, so the import path and the buttons write the same row the same way. |
| **Daily Issue Prioritizer** ("Priorities app") | `api/marketing-sync.php`, `api/project-action-items.php` | **Out & back**, direct MySQL via `linkedDb('priorities')` | `marketing-sync` inserts `Priorities` rows through `lib/priorities-sync.php` (title/description/category/priority/due date/goal, `project` = the brand of the product's channel, plus duration/mode/effort/impact and `addedBy = 'Project Tracker'`), creating `Categories` on demand. `project-action-items` reads/toggles that same DB's items where `category` = the tracker project's name — this is the form's Action Items panel. |
| **Content Generator** (`content.frenikadevon.com`) | `api/content-sync.php` | **Out**, HTTP POST + `X-Api-Token` (a server-side proxy — the token never reaches the browser) | A `content_calendar` JSON envelope. The Content app de-duplicates on platform+date+caption. A direct-DB path (`contentDb()`) also exists but is dormant. |
| **frenikadevon.com** — landing pages | `api/landing-page.php` → their `landing-api.php` | **Out**, HTTP POST + `FRENIKADEVON_LANDING_TOKEN`, 10s timeout | Creates `games/<slug>.json` + the `<slug>.php` stub and returns the public URL, which is saved to `Projects.landingPage`; the seven `ProjectUtmLinks` rows are generated in the same transaction. **Not best-effort.** Refuses to overwrite an existing page (`409`). |
| **frenikadevon.com** — puzzle shelf | `api/puzzle-listing.php` → their `puzzle-api.php` | **Out**, HTTP GET/POST, **sharing `LANDING_API_TOKEN`** on purpose (both are "the tracker writing content to that site"; a sixth secret would buy nothing) | Reads whether this project's card is on `/puzzles` and whether it has a thumbnail; posts a new card built from the project's own fields. GET best-effort, POST not. |
| **Puzzle Desk** (`puzzles.frenikadevon.com/desk`) | `api/desk-listing.php`, `api/site-sync.php` (Online Puzzle) | **Out & back**, direct MySQL via `linkedDb('puzzle')` (`lib/puzzle-desk.php`) | Reads the `desk_cases` row behind the project's code (found / valid / card art + tagline / listed); the + and every later Save write `title`, `blurb`, `etsy_url`, `release_date`, `settings.tracker` (and the + sets `is_live`). |
| **frenikadevon.com `/go` redirector** — **INBOUND** | `api/listing-link.php` | **In**, HTTP GET + `LINK_FEED_TOKEN` | Nothing is written. On every click the redirector asks which URL a slug's Etsy/Patreon listing — or a one-off link — points at, then 302s the visitor there. Bounded by a 4s timeout on their side; a failure gives the visitor a plain "link not found" page. |
| **Metrics app** (`metrics.frenikadevon.com`) — **INBOUND** | `api/released-projects.php` | **In**, HTTP GET + `METRICS_FEED_TOKEN` | Nothing is written. Metrics reads the projects that have an Etsy release date (each with its `expansionSlug` / `hostPackSlug` when set, plus a separate `rooms` list) and caches them, so its Etsy entry form can attribute each day's sales to a product. Best-effort on their side — if this endpoint is down, their form falls back to its cached list. |
| **Metrics app** — **OUTBOUND** | `api/project-revenue.php` → their `api.php?action=project_revenue` | **Out**, HTTP GET + `METRICS_API_TOKEN`, 4s timeout (short, because this runs on every form load) | Nothing is written. Reads this project's Etsy revenue back for the form panel, keyed on `projectID` = their `project_ref`. They answer `503`, not zeros, before their `db/019_etsy_project_daily.sql` is applied. |
| **frenikadevon.com** — catalog & hello | `api/site-sync.php` → `catalog-sync-api.php`; `api/hello-featured.php` → `featured-api.php`; `api/hello-quick-cards.php` → `quick-cards-api.php` | **Out**, HTTP + token | Every Save publishes puzzles/mysteries (best-effort). The ⭐ pin replaces the featured tile (Unpin hands it back to the automatic pick); Quick Cards add/refresh/remove a phone card. |
| **blog.frenikadevon.com** | `api/blog-sync.php` → their `project-api.php` (via `lib/blog-link.php`) | **Out**, HTTP + `BLOG_API_TOKEN` | Creates the project's blog post from the imported `blogPost`, scheduled for the `blog_tips_post` date, and keeps its date and featured image in step on every Save / image upload / reschedule. Best-effort; a post deleted there clears the link. |
| **Puzzles app** — banner | `SetBanner` via `handProjectToVault()` | **Out**, HTTP + `PUZZLES_API_TOKEN` | Sends the `vault` image cut on link/create. Best-effort. |
| **Every consuming app** — registry feed — **INBOUND** | `api/registry-feed.php` | **In**, HTTP GET + that app's own entry in `REGISTRY_FEED_TOKENS` | Nothing is written. The other apps read the registry (brands, channels, platforms, accounts, product types, seasons, holidays, events, giveaways, products) instead of keeping their own name lists. Tokens exist for `content_generator`, `priorities`, `planner` (Rainbow Organizer + Beast Mode), `metrics`, `blog`, `landing` (frenikadevon.com), `puzzles` (Puzzle Vault + Puzzle Generator), `escapes` (Escape-Room) `calculator` (Pricing-Calculator) and `reveal` (Reveal, reveal.frenikadevon.com: the Mystery Fans group id and the Simply Creative Games Etsy link, added 2026-10-19; upload this app's `config/integrations.php` before Reveal goes live). As of 2026-10-17 the **Content Generator** (Brands list), **Priorities** and the **Rainbow Organizer / Beast Mode** have a `registry_client.php` that calls it; the others hold a token but don't call it yet. One token per app so one can be revoked alone; reads are counted in `RegistryFeedLog`. |
| **Dropbox** | `api/dropbox-images.php` (via `lib/dropbox.php`) | **Out**, Dropbox API with the app's refresh token | Copies the product image (the original and every size) into `<Details.dropbox folder>/Images`, creating the folder when missing — right after an upload and from the form's **Save to Dropbox** button. Best-effort: Dropbox being unset or down is a toast, never a failed upload. Otherwise `Projects.slug` and `Details.dropbox`/`mockUps` only *match* a real folder by convention. |
| **Claude (AI)** | `mcp.php` / `oauth.php` | MCP over HTTP | Five board read tools plus three narrow writes (`set_release_date`, `move_status`, `set_blocked`), and the registry tools (eight reads, two date writes) — see §9. |

**The shared secrets**, all in the gitignored `config/integrations.php` (plus the MCP bridge token in `config/mcp.php`). Each must match its counterpart on the other side after a deploy:

| Constant | Matches | Used by |
|---|---|---|
| `FRENIKADEVON_LANDING_TOKEN` | frenikadevon's `landing-api.php` **and** `puzzle-api.php` | `api/landing-page.php`, `api/puzzle-listing.php` |
| `METRICS_FEED_TOKEN` | the token Metrics sends us | `api/released-projects.php` (inbound) |
| `METRICS_API_TOKEN` | `api_token` in `Metrics/config/config.php` | `api/project-revenue.php` (outbound) — deliberately **not** the same secret as the feed token: that one guards what Metrics reads from us, this is what we send |
| `LINK_FEED_TOKEN` | the token frenikadevon's `go.php` sends us | `api/listing-link.php` (inbound) |
| `PUZZLES_API_TOKEN` | `api_token` in the Puzzles app's `config/config.php` | the vault banner hand-off |
| `BLOG_API_TOKEN` (+ `BLOG_PROJECT_API`) | `PROJECT_API_TOKEN` in the blog's `config.php` | `api/blog-sync.php`, `lib/blog-link.php` |
| `$content_api_token` (+ `$content_api_url`) in `config/db.php` | `api_token` in the Content Generator's `config.php` | `api/content-sync.php`, `api/project-prompts.php` |
| `DROPBOX_APP_KEY` / `_SECRET` / `_REFRESH_TOKEN` | a Dropbox app in the owner's account | `lib/dropbox.php` (image copies) |
| `REGISTRY_FEED_TOKENS` (one per app) | the registry token in each consuming app's config (e.g. `registry.token` in the Content Generator's `config.php`; `REGISTRY_FEED_TOKEN` in the blog's and frenikadevon's configs; `registry.token` in the Puzzle Vault's, which shares `puzzles` with Puzzle Creator). The `blog` token was issued 2026-10-19. | `api/registry-feed.php` (inbound) |
| *(bridge token)* in `config/mcp.php` | the Claude Code / Desktop connector config | `mcp.php` |

There is no polling and no scheduled sync from this side — everything above happens synchronously inside a single user action (an import, a button, a Save, or a form load). The one exception is the registry feed, which the consuming apps read on their own schedule (each caches the answer, typically for an hour). Connections to the other apps' databases go through `linkedDb()` with a **3-second connect limit**.

## 9. AI connector (MCP)

`mcp.php` exposes the board to Claude as **five read tools and three narrow write tools**, plus the registry tools below them. Full deployment/connection instructions: [MCP.md](MCP.md).

| Tool | Answers |
|---|---|
| `get_board_snapshot` | Every active project — column, lane, days-in-status, blocked flag, release date, DoD gaps, open to-dos, milestone dates, computed risk — plus column counts, WIP usage, average lead time. |
| `get_at_risk_projects` | Falling behind: overdue releases, releases landing soon with DoD gaps, blocked cards, past-due marketing milestones, stuck cards — each with the reason. |
| `get_stuck_projects` | Cards past their column's dwell threshold (`config/mcp.php`'s `stale_days`, per column — deliberately different from the board's flat 14-day pill), longest-sitting first. |
| `get_next_actions` | Ranked "what to work on next", each with a `why` and concrete `nextSteps` (the priority ladder in §7). |
| `get_project` | One project in full, by ID, slug, or partial name. |

**The registry tools (2026-10-17)** run the same functions as the token feed (`lib/registry-feed.php`), so a skill gets exactly the names the other apps get. Full detail in [MCP.md](MCP.md).

| Tool | Access | Answers |
|---|---|---|
| `get_registry` | read | The whole registry in one call (umbrella, brands, channels with aliases and accounts, platforms, product types, seasons and holidays, upcoming giveaways). `app` resolves names for one consumer. |
| `resolve_names` | read | Checks every name a skill is about to write: `exact` / `alias` / `legacy` / `suggest` / `unknown`. |
| `get_product_readiness` | read | What a product still needs before marketing, plus its anchor date, spine, platforms, phases and season. |
| `get_seasons` | read | Season ranges for a year or the next N days. |
| `get_events` / `get_giveaways` | read | Events and giveaways in a window. |
| `get_giveaway_stats` | read | Each giveaway's status and its entry-page statistics (visits, entries, by source and day), read from frenikadevon.com. |
| `get_upcoming_dates` | read | One sorted list of the next N days' dates of every kind. |
| `get_registry_health` | read | The Health warnings, each with a fix. |
| `set_season_range` / `set_holiday_date` | **write** | Enters or clears one year's season range / holiday date; `dry_run`; logged with actor `AI`. |

It does **not** call `api/*.php` over HTTP — it calls `build_board_snapshot()` in `lib/insights.php` directly, the same "one shared PHP function, no round-trip" arrangement the Metrics app uses.

### The three write tools

| Tool | Does |
|---|---|
| `set_release_date` | Sets or clears `releaseDate` and/or `patreonReleaseDate` (`YYYY-MM-DD`, or `"none"`), **and reschedules the plan with it** — the Important Dates milestones move with their anchor, the Priorities action items shift as a block. |
| `move_status` | Moves a card between the five columns (or Icebox), through the same blocked / Definition-of-Done / WIP gate a board drag runs. A failed gate writes nothing and lists the missing items. `force: true` bypasses the readiness gate for the one case it was never built for — sending a card **back** after a postponement — and is logged distinctly; it never bypasses the WIP limit. |
| `set_blocked` | Sets or clears `blocked` + `blockedReason`. A reason is required when blocking. |

Four things make these safe, and they are the whole design:
- **No general-purpose "update project" tool.** CRUD-by-AI is what makes a board untrustworthy. Price, listing, blurb and the DoD flags stay form-only — they feed Etsy revenue attribution, the Definition of Done and the puzzle shelf. A real need gets its own narrow tool rather than widening one of these three.
- **Every write runs the code the form runs.** `lib/project-write.php` holds the WIP limit, the DoD gate, the history inserts and the reschedule; `api/projects.php` and `mcp.php` both call it, so there is no parallel write path to drift.
- **History is written exactly as from the form**, plus `changedBy` (`sql/032`–`034`): `admin`, `AI`, or `AI-forced`. The surface, never the person — the same pattern as `addedBy`/`checkedBy` in the Priorities schema.
- **Every response reports the previous value** and spells out the undoing call in `undo`, so any single write is reversible in one step.

**Two auth styles**, because Claude's surfaces differ:
- **Claude Code / Claude Desktop:** a static bridge token (Bearer header), configured in `config/mcp.php` (gitignored — never commit it).
- **claude.ai (web):** OAuth 2.1 with Dynamic Client Registration (`oauth.php` + `lib/oauth.php` + the `OAuth*` tables) — the connector self-registers, and the user approves by logging in with the normal app password. Access tokens last 1 hour and silently refresh for 30 days.

**Write access is a separate scope.** Reading needs `tracker:read`; the three write tools need `tracker:write` as well — granted by a checkbox on the approval screen (ticked by default) for the web connector, and by `bridge_scopes` in `config/mcp.php` for Claude Code / Desktop. A connection approved before the write tools existed carries only `tracker:read` and stays read-only, which is correct: it was approved on a screen that promised nothing would change. A write tool then says "reconnect to grant write access" rather than 403-ing blankly. Codes, tokens and client secrets are stored only as SHA-256 hashes. The root `.htaccess` additions (Authorization re-injection, `-MultiViews`, and the two `/.well-known/` rules above the SPA fallback) are load-bearing.

Tuning knobs live in `config/mcp.php`: `stale_days` (per column), `release_soon_days` (14 — how near a release makes a DoD gap urgent), `milestone_soon_days` (7). The scoring lives in `lib/insights.php`, which imports `config/dod.php` directly, so the AI is checking the same rules the UI enforces rather than a separate opinion.

## 10. Full API reference

All endpoints are `api/*.php`, called directly by the frontend JS. The `.htaccess` clean-URL rewrites (`/api/projects/123` → `projects.php?id=123`) exist and work, but the current client doesn't use them — when adding an endpoint, follow the existing convention and call the `.php` file. Every endpoint requires session auth (`requireAuth()`) except where noted. Errors are JSON `{ "error": "…" }` carrying the HTTP status.

### Core

| Endpoint | Methods | Parameters / body | Purpose |
|---|---|---|---|
| `auth.php` | POST / GET | `?action=login` + `{password}` / `?action=logout` / `?action=change` / GET `?action=status` | The app password (hash in `AppSettings`), change, and sign-in history. Login is unauthenticated by nature. |
| `health.php` | any | — | Liveness ping, `{"status":"ok"}`. **No auth, no DB touch** — the connectivity check. |
| `projects.php` | GET / POST / PUT / DELETE | `?id=`, `?archived=1`; body = the project object | Project CRUD. `BASE_SELECT` joins Details and computes `isIncomplete`. Enforces the WIP limit and the DoD gate on status moves; auto-writes `PriceHistory` / `ReleaseDateHistory` / `StatusHistory`. `blocked`, `lane` and `patreonReleaseDate` are **preserved when the caller omits them**, so a board drag can't clear them. New ids are `MAX(projectID)+1`, not AUTO_INCREMENT. |
| `details.php` | GET / PUT | `?projectId=`; body = the details object | Upserts the 1:1 Details row (`INSERT … ON DUPLICATE KEY UPDATE`) — the same call works for new and existing projects. Accepts the `etsyListing` / `completionCode` / `description` aliases; pins the shelf URL into `landingPage` for puzzle types. Returns **409** if another puzzle-typed project already holds the `accessCode`, naming it. |
| `project-dates.php` | GET / PUT | `?projectId=`; body = `{key: "YYYY-MM-DD"}` | `ProjectDates` milestones — import-populated only, partial-update-safe. Writing `patreon_live` also sets `Projects.patreonReleaseDate`. |
| `price-history.php` | GET | `?projectId=` | Read-only. |
| `release-history.php` | GET | `?projectId=` | Read-only. |
| `themes.php` | GET | — | Distinct `Details.theme` values; powers the theme select and the grid filter. |
| `metrics.php` | GET | — | Per-project and average dwell/lead time, replayed from `StatusHistory`. |
| `project-image.php` | GET / POST / DELETE | `?projectId=`, `&variant=` | The product image: info, one cut, upload (optionally one size's own crop), delete. |
| `site-sync.php` | POST | `{projectId}` | Publishes a puzzle/mystery to frenikadevon's catalog. Best-effort. |
| `blog-sync.php` | POST | `{projectId}` (+ `blogPost` on import) | Stores / creates / reconciles the project's blog post (`blogSyncProject()`). Best-effort — a failure comes back for a toast and the next Save retries. |
| `hello-featured.php` | GET / POST / DELETE | `?projectId=` | Pin / unpin a project on hello's featured tile. |
| `hello-quick-cards.php` | GET / POST / DELETE | `?projectId=` | Add / refresh / remove a hello Quick Card. |
| `db-migrations.php` | GET / POST | — | Lists pending `sql/` files; POST runs them oldest first. |
| `link-qr.php` | GET | `?id=` | QR PNG for a one-off link's variant. |
| `csrf-token.php` | GET | — | This session's CSRF token. `js/csrf.js` asks for it when a write comes back `csrfExpired` (the page was loaded under an older session) and retries. Needs no database. |
| `dropbox-images.php` | POST | `{projectId}` or `{projectId, variant}` | Copies the product image (all sizes, or one) into the project's Dropbox `Images` folder. Always 200; `skipped` when there's no image or no Dropbox folder. |
| `file-versions.php` | GET | — | A sha1, size and modified time of every file as the **server** has it, so the live copy can be compared with the local one after hand uploads. Credential files are listed under `secret` with no hash; `vendor/` and `uploads/` aren't walked. Signed-in only, no database. |
| `mystery-shelf.php` | POST | `{projectId, on}` | Puts a mystery on (or takes it off) `frenikadevon.com/mystery` by flipping `Details.mysteryShelf`; the client then calls `site-sync.php` to publish. **Not best-effort**: turning it on refuses, by name, anything the shelf card needs and the project lacks. |

### Lists & to-dos

| Endpoint | Methods | Parameters / body | Purpose |
|---|---|---|---|
| `product-types.php` | GET / POST / PUT / DELETE | `?id=`; PUT with **no** `?id=` reorders | The managed Type list (Diagnostics > Types), which also drives the form's Type toggle. A rename rewrites `Details.productType` everywhere in one transaction; a delete is refused while a project uses the type, and otherwise cascades to that type's to-do templates. |
| `todos.php` | GET / POST / PUT / DELETE | `?id=`, `?typeID=` to filter; `typeIDs` in the body links a template to several Types (**an empty list means every Type**) | Global to-do **templates**. Reordering renumbers the whole table, not the filtered subset. |
| `project-todos.php` | GET / PUT | `?projectId=`, `&productType=` | Per-project completion state. Returns the untyped templates plus those linked to the project's type; `productType` lets the form preview the right list before saving. |
| `project-action-items.php` | GET / PUT | `?projectId=` | Reads/toggles the Priorities-app DB, filtered to this project's name as the category. Best-effort — a DB outage hides the panel rather than breaking the form. |

### Landing pages, campaign links & pretty links

| Endpoint | Methods | Parameters / body | Purpose |
|---|---|---|---|
| `landing-page.php` | POST | `{projectId, page}` | Creates the landing page on frenikadevon.com, saves the returned URL to `Projects.landingPage` and generates the UTM links in one transaction. **Not best-effort** — nothing is written locally on failure, and the remote error passes through verbatim. |
| `utm-links.php` | GET / POST | `GET ?projectId=`; `POST {projectId}` | Lists / generates-refreshes a project's campaign links. Upserts on `(projectID, channel)` — never duplicates, and picks up newly-configured channels. |
| `links.php` | GET / POST / PUT / DELETE | `GET` (all, newest first) or `?id=`; `POST {text}` or `{items:[…]}`; `PUT ?id=` + `{name, url, slug?}`; `DELETE ?id=` | The one-off links CRUD behind the Links page. Every row comes back with its derived UTM variants. **A rename does not change the slug** unless `slug` is sent explicitly. |
| `listing-link.php` | GET | `?slug=&channel=etsy\|patreon\|link` — **`X-Api-Token` = `LINK_FEED_TOKEN`, no session** | Resolves one pretty link to the URL the redirector should 302 to. Refuses anything that isn't `http(s)`, because the listing field is free text and a note is not somewhere to send a visitor. |
| `released-projects.php` | GET | `?asOf=YYYY-MM-DD` (optional) — **`X-Api-Token` = `METRICS_FEED_TOKEN`, no session** | The product list Metrics fills its Etsy entry dropdown from: id, name, slug, both dates, price, type, status — **only projects with an Etsy release date**, because a product never on Etsy must not be offered as somewhere to attribute Etsy revenue. `asOf` limits it to what was released by that day, for back-filling. |
| `project-revenue.php` | GET | `?projectId=` | This project's Etsy revenue, read live from Metrics. **Always 200 when the project exists**; every degradation comes back as `available:false` + `reason`. `hasSales` separates a real `$0.00` from no data. |

### Puzzles

| Endpoint | Methods | Parameters / body | Purpose |
|---|---|---|---|
| `puzzle-sync.php` | POST | the imported project's puzzle payload | Import → Puzzles DB. **Best-effort**; an existing code is a quiet skip. |
| `puzzle-vault.php` | GET | `?projectId=` | Paints the Puzzle Vault panel: whether this project's saved code matches a puzzle, its title/hints/solution code, and the three share links. **Best-effort** (`vaultAvailable:false` + reason). Backfills an empty `Details.solutionCode` from the vault — an idempotent write inside a GET that pointedly does not touch `lastUpdated`. |
| `puzzle-create.php` | POST | `{projectId, puzzle}` — a whole `Project Data.json`, its `details`, or a `{project:{…}}` wrapper | Creates the puzzle **with its hints** and records the codes on the project. **Not best-effort**; an existing code is **refused**, not adopted. |
| `puzzle-link.php` | GET / POST | `GET ?projectId=&code=` → the verdict, changing nothing (the panel calls it debounced as the code is typed); `POST {projectId, code}` carries it out | The four answers: `taken` / `link` / `create` / `unavailable`. A puzzle created this way has **no hints** (they only exist in the skill's JSON) and the response says so. Re-pointing an already-linked project is refused — clear the code and save first. |
| `puzzle-qr.php` | GET | `?projectId=&platform=general\|etsy\|patreon`, `&view=1` to view instead of download | The platform-tagged share link as a QR PNG, encoding the same `puzzleShareUrl()` the Copy button uses, so a printed symbol can't point somewhere the on-screen link doesn't. Answers **`text/plain`, never JSON**, on failure — the client fetches it as a blob so a plain `<a download>` can't navigate the form away and lose unsaved edits. |
| `puzzle-listing.php` | GET / POST | `GET ?projectId=`; `POST {projectId}` | This project's card on `frenikadevon.com/puzzles`. GET is best-effort (`available:false` + reason); POST is not, and passes the remote message through verbatim. A successful POST also generates the campaign links, best-effort. |

### Registry

| Endpoint | Methods | Parameters / body | Purpose |
|---|---|---|---|
| `registry.php` | GET / POST | `GET ?resource=all`, `health`, `project&projectId=`, `backfill[&format=csv]`; `POST ?action=` one of `save_brand`, `save_channel`, `save_platform`, `save_account`, `delete_account`, `save_alias`, `delete_alias`, `save_type`, `save_season`, `save_holiday`, `set_season_date`, `set_holiday_date`, `backfill_apply`, `save_product_platforms` | The Registry page (`registry.php` + `js/registry.js`), the project form's registry panel, and the health banner on the grid and board (`js/registry-banner.js`, warning counts cached 10 minutes). Every write runs in one transaction that bumps `RegistryMeta.version` and writes `RegistryChangeLog`. No hard deletes of brands, channels, platforms, seasons or holidays (`isActive = 0`); accounts and aliases can be removed. Session + CSRF. |
| `registry-feed.php` | GET | `?resource=` `all` (default), `brands`, `channels`, `platforms`, `accounts`, `product-types`, `seasons`, `holidays`, `events`, `giveaways`, `products`; `&from=&to=`, `&year=`, `&status=` (products), `&app=` (resolve aliases for that consumer) — **`X-Api-Token` = the caller's entry in `REGISTRY_FEED_TOKENS`, no session** | The registry for the other apps. Every answer carries `version` and an ETag; `If-None-Match` with the current version gets 304. Fails closed on a missing or placeholder token; 60 requests a minute per consumer; each read logged in `RegistryFeedLog`. Read-only: no personal data, no secrets, no entrant data. |

The registry's starting rows come from `lib/registry-seed.php` — insert-only and idempotent (an edited row is never overwritten) — run from **Registry > Health > Seed missing rows** or `php scripts/seed_registry.php`.

### Imports & sibling syncs

| Endpoint | Methods | Purpose |
|---|---|---|
| `marketing-sync.php` | POST | Bundle-import → Priorities DB. Best-effort. |
| `content-sync.php` | POST | Bundle-import → Content Generator (HTTP proxy). Best-effort. |

### Connector & dead code

| Endpoint | Methods | Purpose |
|---|---|---|
| `mcp.php` (repo root) | POST (MCP protocol) | AI connector — see §9. |
| `oauth.php` (repo root) | GET / POST | OAuth 2.1 endpoints backing the claude.ai web connector. |
| `statuses.php` | GET | **Legacy/dead** — queries an unused `Status` table; the app hardcodes its 5 Kanban statuses. |
| `options.php` | GET | **Orphaned** — distinct `Details.holiday` values; nothing references it. |

## 11. Deploying & troubleshooting

**Deploying** is uploading the changed files. There is no build step, so the whole cycle is: upload the `.php` / `.js` / `.css` files **and the `sql/` folder**, open **Diagnostics > Database** and apply pending migrations (it compares each file's `CREATE TABLE` / `ADD COLUMN` against `information_schema`, makes statements re-runnable, and on failure names the file and statement; data-only files such as 001, 008, 017, 024 and 040 still run by hand), and make sure the three gitignored config files are present on the host. `GET /api/health.php` confirms the app is up without needing a login.

- **"Failed to save details" with no further explanation** — almost always an **unrun migration**. The details upsert writes every column, so one missing column fails the whole statement, and `errorDetail()` hides the real message on the live host (correct for security, useless for diagnosis). `schemaDetailsHint()` in `lib/schema.php` closes the gap by naming the file to run — *"The Details table is missing difficulty — run sql/026_difficulty.sql"*. **Add a row to `DETAILS_COLUMN_MIGRATIONS` whenever a migration adds a Details column**: two lines, and the difference between a five-second fix and a dead end.
- **A feature works locally and is dead on the server** — check the gitignored config files reached the host: `config/db.php`, `config/mcp.php`, `config/integrations.php`. The endpoints that need `integrations.php` say so by name rather than 401-ing a correct caller.
- **A cross-app call returns 401** — the two halves of a shared secret have drifted. They are listed at the end of §8; each must be updated on both sides in the same deploy.
- **Revenue shows "not available"** — the panel prints the reason. `503` from Metrics means their `db/019_etsy_project_daily.sql` hasn't been applied; a project with no Etsy release date short-circuits before the call and says so.
- **The Puzzle Vault says "no puzzle" for a puzzle that plainly exists** — check the code's case and whitespace (both sides normalize to trimmed uppercase, but a mismatch elsewhere shows up here), and remember the panel reads the **saved** code, not what's currently typed.
- **A shelf card doesn't appear on `/puzzles`** — its `publishDate` (the Etsy release date) may still be in the future, or the card has no **project slug** filled in on the landing-admin side, in which case nothing can match it to a project. The three cards made before that field existed need theirs filled in by hand once.
- **Never add a `/go/` `RewriteRule` outside frenikadevon's `<IfModule mod_rewrite.c>` block** — an unguarded rule there returns 500 for every request on that site, static files included (it took the site down once). It needs no rule at all: MultiViews resolves `/go/<channel>/<slug>` to `go.php` on its own.

## 12. Known issues (for whoever picks this up next)

- **Live DB credentials are committed** in `config/db.php` (tracked by git) — they should be rotated, moved out of the tracked file, and scrubbed from history.
- **`migrate.php` and `migrate-todos.php` have no auth check** and can alter the schema if ever left on the live server. Both are one-time fixup scripts, meant to be run once and deleted from the host — not a repeatable schema source of truth.
- **API errors leak internals** — older `catch` blocks return `$e->getMessage()` as `detail` (including `config/db.php`'s own connection-failure path, which also affects `mcp.php`). `config/errors.php` is the newer, suppressed path; endpoints that predate it haven't been converted.
- **Auth hardening (fixed 2026-10-12 / 10-15 / 10-19)** — login throttle, sign-in history, CSRF tokens, `HttpOnly`/`SameSite=Lax`/`Secure` cookie flags and an owner-set password (hash in the database) are in place. The daily password is gone; change the seeded `abc123` default under Diagnostics > Password.
- **`config/db - Copy.php`** is a stray local backup — unreferenced by any code, but it duplicates live credentials on disk. Worth deleting.
- **`api/statuses.php` and `api/options.php` are dead code** — neither is called from any JS; safe candidates for removal.
- **`vendor/` is committed** (3.6 MB, the MCP SDK). Deliberate: no Composer on the host, and deploys are manual uploads, so the files have to be in the repo to reach the server.
- **Duplicated-by-design code that must be changed in pairs:** `formatDate()` (`js/main.js` + `js/project-form.js`), `PRODUCT_LABELS` (the same two), the DoD rules (`config/dod.php` + `js/dod.js`), the type lists — puzzle, elimination, printables, digital, escape room, mystery-shelf, and the `Online Sequence` alias (`config/dod.php` + `js/dod.js`, some also `js/main.js` or `api/site-sync.php`), `WIP_LIMIT` (`lib/project-write.php` + `js/board.js` + `lib/insights.php`), `isIncomplete` (`api/projects.php`'s SQL + `lib/insights.php`'s PHP), `lib/qr.php` (a verbatim copy of the Puzzles app's), `puzzleShareUrl()` (a byte-for-byte port of that app's `share_url_for_code()`), and the difficulty / elimination-type lists (`config/puzzle-vault.php` here + `landing-styles.php` on frenikadevon). Note `prettyLinkFor()` exists twice in JS but the two are *not* the same function — one builds from the saved slug, the other takes it as an argument.

## 13. Schema migration history

| File | Change |
|---|---|
| `001_initial_schema_fix.sql` | Bootstrap fixes: `projectID` 0→1, dedupe Details, Details PK/FK, drop the old `Status` FK for a plain `status` VARCHAR. |
| `002_add_todos.sql` | `Todos` + `ProjectTodos`. |
| `003_add_todo_sort_order.sql` | `Todos.sortOrder`. |
| `004_release_type_social.sql` | `Projects.releaseDate`, `ReleaseDateHistory`, `Details.productType` / `socialMedia`. |
| `005_add_price.sql` | `Projects.price`, `PriceHistory`. |
| `006_add_tagline.sql` | `Details.tagline`. |
| `007_add_kanban_fields.sql` | `Projects.description`, `Projects.slug` (UNIQUE). |
| `008_kanban_statuses.sql` | Remaps statuses to the current 5-column Kanban set. |
| `009_add_landingpage.sql` | `Projects.landingPage`. |
| `010_definition_of_done.sql` | `Projects.blocked` / `blockedReason` / `statusChangedAt`. |
| `011_add_lane.sql` | `Projects.lane` (swimlanes). |
| `012_status_history.sql` | `StatusHistory` (feeds Metrics + MCP). |
| `013_project_dates.sql` | `ProjectDates` (Important Dates card + MCP milestones). |
| `014_oauth.sql` | `OAuthClients` / `OAuthCodes` / `OAuthTokens` (MCP web connector). |
| `015_landing_utm.sql` | `ProjectUtmLinks` (campaign links per project). |
| `016_product_types.sql` | `ProductTypes`, seeded with the four types, plus a single `Todos.typeID`; `Details.productType` widened with a default. |
| `017_align_producttypes_collation.sql` | Optional tidy-up: aligns `ProductTypes`' collation with `Details`. |
| `018_todo_types.sql` | `TodoTypes` join table; **drops** `Todos.typeID` — a template can now belong to several types, and none means "all". |
| `019_patreon_release_date.sql` | `Projects.patreonReleaseDate`, backfilled from each project's `patreon_live` milestone. |
| `020_solution_code.sql` | `Details.solutionCode` — the puzzle answer, stored uppercase. |
| `021_patreon_listing.sql` | `Details.patreonListing` beside `listing`, which keeps its name. |
| `022_elimination_type.sql` | `Details.eliminationType` (`suspect` / `code` — frenikadevon's own keys). |
| `023_special_page.sql` | `Details.specialPage`, VARCHAR(500) — a plain link that gates nothing. |
| `024_description_into_blurb.sql` | Copies `Projects.description` into `Details.blurb` wherever blurb was empty (blurb wins any conflict). **Deliberately does not drop the column** — nothing reads it, but dropping it destroys the only copy of any text the backfill declined to move. |
| `025_expansion_link.sql` | `Details.expansionLink`, revealed by the `expansion` checkbox. |
| `026_difficulty.sql` | `Details.difficulty` — one of five level keys. |
| `027_links.sql` | `Links` — the one-off links, the only table here with no `projectID`. |
| `028_host_pack.sql` | `Details.hostPack` + `hostPackLink` — Expansion Pack's twin, for printable mysteries. |
| `029_patreon_live.sql` | `Details.patreonLive` — the Review gate confirming the Patreon drop actually went up. Backfills `Done` only. |
| `030_date_offsets.sql` | `ProjectDates.anchor` + `offsetDays` — the scheduling formula, measured rather than invented. NULL offset = pinned. |
| `031_type_hierarchy.sql` | `ProductTypes.parentID`; seeds the four parents and **renames** `Online Sequence` → `Online Mystery` (same `typeID`, `Details.productType` rewritten in the same migration). |
| `032_release_history_changed_by.sql` | `ReleaseDateHistory.changedBy` — which surface made the change (`admin` / `AI`). |
| `033_price_history_changed_by.sql` | `PriceHistory.changedBy` — the same column for consistency; price isn't writable from MCP, so every row says `admin` today. |
| `034_status_history_changed_by.sql` | `StatusHistory.changedBy` — `admin`, `AI`, or `AI-forced` for a move that bypassed the Definition-of-Done gate. |
| `035_escape_room.sql` | Escape-room `Details` columns; `roomNumber` UNIQUE. |
| `036_is_special.sql` | `Details.isSpecial`. |
| `037_todo_special.sql` | `Todos.appliesSpecial`. |
| `038_free_and_mystery_shelf.sql` | `Details.freeOn` + `mysteryShelf`. |
| `039_short_blurb.sql` | `Details.shortBlurb` (VARCHAR 75). |
| `040_printables_types.sql` | Data only: Stickers, Trackers, Journal. Run by hand, or add them under Diagnostics > Types. |
| `041_season.sql` | `Details.season`. |
| `042_notes.sql` | `Details.notes` (TEXT). |
| `043_blog_link.sql` | `Details.blogPostJson` / `blogPostId` / `blogPostAt` / `blogImageSha` — the project's blog post link. |
| `044_addon_slugs.sql` | `Details.expansionSlug` / `hostPackSlug` (VARCHAR 32) — per-pack SKU slugs for Metrics. |
| `068_add_on.sql` | `Details.addOn` + `addOnLink` + `addOnSlug` — the Mystery types' Add-On. |
| `045_project_prompts_done.sql` | `ProjectPromptsDone` — per-project ✓ Done marks for the Content app's Marketing Prompts. |
| `046_todo_linked_field.sql` | `Todos.linkedField` — a to-do that completes itself when a project field is filled. |
| `047_puzzle_vault_copy.sql` | `Details.vaultDescription` / `vaultInstruction` / `vaultHints` / `vaultCompletionNote`. |
| `048_app_settings.sql` | `AppSettings` — holds the owner-set password hash. |
| `049_registry.sql` | The registry: `Brands`, `Channels`, `Platforms`, `PlatformAccounts`, `RegistryAliases`, `ProductTypePlatforms`, `ProductPlatforms`, `RegistryMeta`, `RegistryChangeLog`, `RegistryFeedLog`; `ProductTypes.spineVariant/defaultChannelID/engine/dodProfile`; `Projects.channelID`; `Details.hook/audience/spineOverride/evergreenCadence`. Rows from `scripts/seed_registry.php`. |
| `050_seasons_holidays.sql` | `Seasons` (date ranges; the season list, keys unchanged), `SeasonDates`, `Holidays` (dates, each in one season), `HolidayDates`. |
| `051_events_giveaways.sql` | `Events`, `Giveaways`, `GiveawayEntryActions` (tables only; the Events and Giveaways screens are a later phase). |

`migrate.sql` and `migrate.php` predate this numbered series and are one-time fixups, not part of the ongoing migration story. Apply the numbered files from Diagnostics > Database (or by hand, in order) alongside the deploy that needs them.

## 14. See also

| Doc | Covers |
|---|---|
| [import-project.md](import-project.md) + [import-project.example.json](import-project.example.json) | The Import JSON spec, field by field. |
| [landing-page-automation.md](landing-page-automation.md) | The landing page + UTM chain, both halves. |
| [pretty-links.md](pretty-links.md) | `/go/etsy/<slug>` and `/go/patreon/<slug>`, including the redirector in `docs/pretty-links/`. |
| [one-off-links.md](one-off-links.md) | The Links page, the paste format, the derived UTM variants, the Metrics beacon. |
| [puzzle-vault.md](puzzle-vault.md) | The Puzzles-DB relationship, the four link verdicts, the QR codes. |
| [puzzle-shelf.md](puzzle-shelf.md) | The `/puzzles` card, its fields, and the publish gate. |
| [project-revenue.md](project-revenue.md) | The Metrics return leg. |
| [MCP.md](MCP.md) | Deploying and connecting the AI connector. |
| `CLAUDE.md` (repo root) | The same ground at implementation depth, with the reasoning behind each decision. |

## 14a. The registry (Phase 1, 2026-10-17)

The tracker is the source of truth for brands, channels, platforms, product types, seasons, holidays (and, in later phases, events and giveaways). The plan is [Registry_Spec.md](Registry_Spec.md). Phase 1 delivered the schema (049–051), the seed, the Registry page, the per-type Definition-of-Done profiles (today's rules, unchanged), the `own_site` profile for **Calculator** and **Licence**, seasons with date ranges and holidays with dates, and the project form's Channel & Launch section. Since then: the token feed for other apps (`api/registry-feed.php`, one token per app), the registry MCP tools (§9), the `Events` and `Giveaways` tables (`051_events_giveaways.sql` — giveaways store the plan only, never entrant data; their share link is a one-off `giveaway-<slug>` link), the health banner on the grid and board, and the first consumers (Content Generator Brands, Priorities, Rainbow Organizer / Beast Mode). All eight phases are built (2026-10-18); the per-phase detail is in `CLAUDE.md`. Beyond the above:

- **Product Line.** The form calls the channel **Product Line** (section *Product Line & Launch*) and shows its brand beside it; where a product is sold is the release platforms. The line also offers a shelf: Simply Creative Puzzles → the Puzzle Shelf row, Simply Creative Games → the Mystery Shelf row (`SHELF_PRODUCT_LINES` in `config/registry.php`). **Product line required at Review** is a switch, `DOD_REQUIRE_CHANNEL` in `config/dod.php` and `js/dod.js` (off until the channel backfill is reviewed; turn both on together).
- **Bundle import.** `channel`, `details.platforms[]`, `hook`, `audience`, `spineOverride`, `evergreenCadence` and a holiday-as-season are resolved by `api/registry-import.php` with warnings, never failures. A `post_drafts` section goes to the Content Generator as drafts (`api/post-drafts-sync.php` → its `importdrafts`). A `content_guide` section goes to the Content Generator's Guide page (`api/guide-sync.php` → its `importguide`). A `giveaway` section (or a launch-teaser `giveaway` inside a project section) saves through the giveaway writer (`docs/import-giveaway.md`).
- **Events and giveaways** have their own Registry tabs, Priorities task plans (`config/events.php`, `config/giveaways.php`), health rows and four MCP writes. Their task plans skip the days Priorities rates at 0 minutes, read from Priorities' `api/capacity.php` (`PRIORITIES_CAPACITY_API` / `PRIORITIES_API_KEY` in `config/integrations.php`; Sunday is the fallback).
- **Campaign links** use the registry's active platforms with a UTM source (`utmChannels()` in `config/utm.php`), with `UTM_CHANNELS` as the fallback.
- **Consumers:** Content Generator, Priorities, Rainbow Organizer / Beast Mode, Metrics, Puzzle Generator (footer), Escape-Room and the calculator read the feed with their own tokens, each switched off until deployed. The launch skills read it through the connector (`docs/skills-registry-contract.md`).

## 15. Integration contract

The short version for any other app, skill or person that needs to work with this one. The sections above give the detail.

### Owns / does not own

| Owns (source of truth) | Does not own |
|---|---|
| The **product list**: one `Projects` row per product, its `projectID`, `slug` (≤27 chars), name, Kanban `status`, `lane`, `price`. | **Tasks.** Marketing/action items live in Priorities; this app writes them there and reads them back by `category` = project name. |
| **Release dates**: `releaseDate` (= the **Etsy** release date) and `patreonReleaseDate`; the Important Dates milestones (`ProjectDates`) and their offsets. | **Social posts / content calendar.** Content Generator owns them; this app forwards a calendar section. |
| **Product types** (`ProductTypes`, two levels) and the **Definition of Done** (`config/dod.php`, mirrored in `js/dod.js`). | **Revenue.** Metrics owns it, keyed on this app's `projectID` (`project_ref`) and the escape-room `roomNumber`. |
| Per-product links and copy: Etsy/Patreon listings, blurb, short blurb, season, difficulty, elimination type, codes, product image (all sizes). | **The puzzle itself** (hints, reveal, feedback). The Puzzles app owns `projects`/`notes`; this app seeds and links by `accessCode` = `code`. |
| **One-off links** (`Links`) and campaign (UTM) links (`ProjectUtmLinks`). | **Public pages.** frenikadevon.com owns landing pages, the `/puzzles` and `/mystery` shelves and hello; the blog owns posts. This app pushes to them. |
| Escape-room facts: `roomNumber`, beta / early-release / access-live dates. | **Events and giveaways' screens** (tables exist; Phase 6). Subscribers and sales stay in MailerLite / Etsy / Stripe. |
| The owner-set app password (`AppSettings`). | MailerLite groups themselves and the Etsy/Patreon accounts (the registry stores their names/IDs/handles only). |
| **The registry** (since 2026-10-17): brands, channels, platforms and account handles, aliases (MailerLite group names/IDs, Metrics keys, legacy names), product-type defaults, **seasons (date ranges) and holidays (dates)**. | |

### Inputs

| Input | Where | Required | Optional fields and allowed values |
|---|---|---|---|
| **Project Data JSON** (one project, or a tagged bundle) | Grid → **Import JSON** (`importOne()` in `js/main.js`). Matched to an existing project by `slug`, otherwise created. | `projectName` | `slug`; `releaseDate` (alias `etsyReleaseDate`) and `patreonReleaseDate` as `YYYY-MM-DD`; `price`; `importantDates` (map or list, keys in `config/project-dates.php`; `patreon_live` also sets `patreonReleaseDate` and wins over it); `details.productType` (a leaf type name such as `Elimination Puzzle`, `Printable Mystery`, `Online Mystery`; `Online Sequence` is accepted as an alias; unknown names are stored as-is); `details.theme`, `tagline`, `blurb` (alias `description`), `shortBlurb` (≤75), `accessCode`, `solutionCode` (alias `completionCode`; stored uppercase, ≤20), `canva`, `dropbox`, `mockUps`, `listing` (alias `etsyListing`), `patreonListing`, `sequenceLink`, `specialPage`, `expansionLink`, `eliminationType` (`suspect` or `code`), `difficulty` (`relaxing`, `thinking`, `scratching`, `snacks`, `einstein`), `season` (key or label from `config/seasons.php`), `freeOn` (`puzzles` or `mystery`), `mysteryShelf`, `notes`, `vaultDescription` / `vaultInstruction` / `vaultHints` / `vaultCompletionNote`, and the booleans `pinterest`, `expansion`, `blog`, `email`, `socialMedia`. `status` is ignored: an import always lands in **In Progress** (the WIP limit applies). |
| Bundle sections (an array of objects, each with `import_type`) | Same button | One `project` section | `marketing` → Priorities (`api/marketing-sync.php`); `content_calendar` → Content Generator (`api/content-sync.php`); the puzzle payload → Puzzles DB (puzzle types only); `blogPost` → blog (`api/blog-sync.php`). |
| Marketing Timeline / Content Calendar JSON for an existing project | Form → **Import Tasks** / **Import Content** | A saved project | The project's name is forced onto every item's `category` / `product`. A task with the same title, category and due date as an existing one is skipped. |
| Important Dates | Form → **Import Dates** | A saved project | A Project Data.json, `{importantDates}`, or the bare map. Warns when the file's `releaseDate` differs from the saved one. |
| One-off links | Links page | One `Name \| URL` per line | — |

**Working example** (a minimal import):

```json
{
  "projectName": "The Killer Is in the Ledger",
  "slug": "killer-in-the-ledger",
  "releaseDate": "2026-11-12",
  "importantDates": { "patreon_live": "2026-11-05" },
  "price": 5.99,
  "details": {
    "productType": "Elimination Puzzle",
    "blurb": "Cross off the suspects and find who cooked the books.",
    "accessCode": "LEDGER26",
    "solutionCode": "INKWELL",
    "difficulty": "thinking",
    "eliminationType": "suspect",
    "season": "halloween"
  }
}
```

Full field list: [import-project.md](import-project.md). Its example JSON still shows `"productType": "Online Sequence"` and `"status": "Draft"`. Both are accepted, but the canonical type name is `Online Mystery` and the status is ignored.

### Outputs and API

| Endpoint | Auth | Returns |
|---|---|---|
| `GET /api/health.php` | None | `{"status":"ok"}` |
| `api/*.php` (projects, details, dates, to-dos, types, links, images …) | Session (app password), plus `X-CSRF-Token` on writes | JSON. Errors are `{ "error": "…" }` with the HTTP status. Full list in §10. |
| `GET /api/released-projects.php[?asOf=YYYY-MM-DD]` | `X-Api-Token` = `METRICS_FEED_TOKEN` | Projects **with an Etsy release date** (id, name, slug, both dates, price, type, status, `expansionSlug`, `hostPackSlug`), plus a separate `rooms` list (escape rooms by `roomNumber`). Escape-room types never appear in the Etsy list. |
| `GET /api/listing-link.php?slug=&channel=` | `X-Api-Token` = `LINK_FEED_TOKEN` | One URL for `/go/etsy/<slug>`, `/go/patreon/<slug>`, or a one-off `/go/<slug>` (`channel=link`). Refuses anything that is not `http(s)`. |
| `GET /api/registry-feed.php?resource=…` | `X-Api-Token` = this app's entry in `REGISTRY_FEED_TOKENS` | The registry for other apps: all, brands, channels, platforms, accounts, product-types, seasons, holidays, events, giveaways, products. ETag/304, 60 requests a minute per app, reads logged in `RegistryFeedLog`. 401 bad token, 405 non-GET, 429 rate limit, 503 not configured. |
| `mcp.php` | MCP bridge token, or OAuth 2.1 with scopes `tracker:read` / `tracker:write` | Read tools `get_board_snapshot`, `get_at_risk_projects`, `get_stuck_projects`, `get_next_actions`, `get_project`, and the registry's `get_registry`, `resolve_names`, `get_product_readiness`, `get_seasons`, `get_events`, `get_giveaways`, `get_upcoming_dates`, `get_registry_health`. Write tools `set_release_date`, `move_status`, `set_blocked`, `set_season_range`, `set_holiday_date`. **The connector is not read-only.** |

### Reads from and writes to other apps

| App | Reads | Writes |
|---|---|---|
| **Priorities** (direct MySQL through `linkedDb('priorities')`) | Action items where `category` = the project name (the form's Action Items panel). | `Priorities` rows from a `marketing` section: `item`, `description`, `categoryID`, `priority`, `dueDate`, `project` ← the brand of the product's channel (else the JSON's `brand`, corrected through the registry), `goal`, `duration`, `mode` (default `business`), `effort`, `impact`, `addedBy = 'Project Tracker'` (optional columns probed). Values Priorities would refuse are dropped with a warning. Creates `Categories` rows as needed, toggles completion, and shifts incomplete items' due dates when a release date moves. |
| **Puzzles app** (direct MySQL through `linkedDb('puzzle')`, plus HTTP `api.php?action=SetBanner`) | The `projects` row by `code`, its `completion_code` and hint count (vault panel, DoD). | `projects` + `notes` rows (seed / create / link), `request_feedback`, CTA fields, `patreon_post_url`, `show_title`, and the banner image. |
| **Content Generator** (HTTP + token) | Marketing Prompts (`api.php?action=projectprompts`). | A `content_calendar` section (`api.php?action=importcontent`). |
| **frenikadevon.com** (HTTP + token) | Shelf-card state; featured and Quick Card state. | Landing pages (`landing-api.php`), shelf cards (`puzzle-api.php`), the catalog on every Save (`catalog-sync-api.php`), hello's featured tile and Quick Cards. |
| **Blog** (HTTP + `BLOG_API_TOKEN`) | — | Creates and reschedules the project's post (`project-api.php`). |
| **Metrics** (HTTP + `METRICS_API_TOKEN`) | Project / room revenue. The panel is switched off (`SHOW_PROJECT_REVENUE = false`). | — |
| **Dropbox** (API, refresh token) | The folder named in `Details.dropbox`. | Image copies into `<folder>/Images` (`api/dropbox-images.php`). |
| Inbound | Metrics reads `released-projects.php`; the `/go` redirector reads `listing-link.php`; the Content Generator, Priorities and the Rainbow Organizer / Beast Mode read `registry-feed.php`; Claude reads and writes through `mcp.php`. | — |

### Vocabulary it depends on

- **Kanban statuses** (exact): `Icebox`, `Backlog`, `Next`, `In Progress`, `Review`, `Done`. Mirrored in `config/dod.php`, `js/dod.js`, `lib/project-write.php` and `project-form.php`.
- **Kanban lanes** (exact): `Lane 1 · Puzzles & Games`, `Lane 2 · Growth Bet`, `Lane 3 · Mindful & Shopify`, `Lane 4 · Business Support` (blank = Unassigned). These are swimlanes, not brands.
- **Product types** (leaf names, matched by name in code, case-insensitively for the puzzle test): Mystery → `Printable Mystery`, `Online Mystery`, `Interactive Mystery`, `Combo Mystery`; Puzzle → `Elimination Puzzle`, `Online Puzzle` (an online elimination puzzle played on the Puzzle Desk); Printables → `Stickers`, `Trackers`, `Journal`; and the childless `Escape Room`, `Digital`, `Other`. Legacy alias: `Online Sequence` → `Online Mystery`. Renaming a type in Diagnostics means editing the name lists in `config/dod.php`, `js/dod.js`, `js/main.js` and `js/project-form.js`.
- **Seasons** (keys; the registry's `Seasons` table is the list, `config/seasons.php` the fallback): `anytime`, `valentines`, `galentines`, `easter`, `mothers-day`, `fathers-day`, `graduation`, `summer`, `back-to-school`, `halloween`, `thanksgiving`, `black-friday`, `christmas`, `new-years`.
- **UTM channels** (`config/utm.php`; the column is `ProjectUtmLinks.channel`, but these are platforms): `tiktok`, `instagram`, `facebook`, `threads`, `pinterest`, `email`, `blog`, `purchase`.
- **`/go/` channels**: `etsy`, `patreon`, `link`. These are destination kinds, not brands.
- **Keys stored, not labels**: `difficulty` and `eliminationType` (both must match frenikadevon's `landing-styles.php`), `season`, `freeOn`.
- **Brand names**: none are hard-coded in this app's code.

### Constraints

- **Timezone `America/Chicago`** for every date comparison (DoD date gates, countdowns, archiving, the daily password).
- `slug` ≤ 27 characters, lowercase-hyphenated, UNIQUE. Pack slugs ≤ 32 and unique across every slug. `shortBlurb` ≤ 75. `solutionCode` ≤ 20, uppercase. `notes` ≤ 20,000. `specialPage` / `landingPage` ≤ 500. `ProductTypes.typeName` ≤ 50. Vault hints ≤ 10.
- WIP limit of **3** In Progress, shared by every lane. Done cards archive 60 days after their Etsy release date.
- An escape room never keeps `releaseDate`, `listing`, an Expansion Pack or a Host Pack: the server clears them.
- **Things that fail silently or quietly:**
  - An unknown `productType` is stored and simply matches no to-do templates or type-specific DoD rules. An unknown `season` becomes NULL.
  - The `marketing` and `content_calendar` sections, the puzzle sync, the blog, the site sync, Dropbox copies and the quick-card refresh are **best-effort**: a failure is a toast and the import or save still succeeds.
  - A page missing the CSRF meta tag gets a 403 on every write.
  - A write to `$_SESSION` after `requireAuth()` is lost.
- `config/db.php`, `config/mcp.php` and `config/integrations.php` are gitignored and must exist on the host. Never upload the local `config/db.php` over the live one.

### Known quirks

- **Transient SQLSTATE errors.** The owner has reported intermittent database errors from Projects that succeed on retry. The code records no cause. Measurements on 2026-10-15 showed the whole IONOS package stalling for 3–25s at random (including `api/health.php`, which uses no database). `linkedDb()` connections to the other apps' databases have also failed in about 0.1s for a stretch and then recovered with no change. The main `$pdo` connect still uses pdo_mysql's 30s default timeout. Retry once before investigating.
- `releaseDate` and `listing` mean **Etsy** but keep their old names; `etsyReleaseDate` and `etsyListing` are aliases.
- `Details.productType` stores a **name** with no FK, so never compare it to `ProductTypes.typeName` in SQL (collation error).
- New project IDs use `MAX(projectID)+1`, not AUTO_INCREMENT.
- `Details.holiday` and `Projects.description` exist but are unused.
- Rules that are duplicated by design must be changed in pairs (see §12).
- `lib/insights.php` (behind the connector) does not check the Puzzle Vault, so the connector can under-report that one DoD gap.
- Every dialog is capped at the screen height (2026-10-19): its header and footer stay put and the middle scrolls. Dialogs with several fields per row use the wider `modal-wide` (680px).


**Last verified:** 2026-10-19, against the code in this repository (registry feed, registry MCP tools and the newer endpoints included).

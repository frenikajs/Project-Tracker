# Importing projects from JSON

Use the **Import JSON** button on the main project grid to create projects from a
JSON document. You can paste JSON directly or choose a `.json` file.

Each import upserts the project and then upserts its details
(`PUT /api/details.php`). See [`import-project.example.json`](import-project.example.json)
for a ready-to-use template.

**Imports are matched to an existing project by `slug`.** If a project with the
same `slug` already exists it is **updated in place** (`PUT /api/projects.php?id=`);
otherwise a new project is created (`POST`). This is how the puzzle skill updates
the project record you created earlier — the skill requires you to enter the slug
so the import knows which card to update.

**Imported projects move into `In Progress`.** Every import sets the project's
Kanban status to `In Progress`, subject to the WIP limit below. If In Progress is
already full (**max 3**), the project is still imported/updated but left in its
current column, and the result reports a warning.

## Format

Provide **one project object**, or an **array of project objects** to import
several at once.

### Project fields

| Field         | Required | Default            | Notes                                   |
|---------------|----------|--------------------|-----------------------------------------|
| `projectName` | yes      | —                  | Must be a non-empty string.             |
| `slug`        | no       | from `projectName` | Lowercase, hyphenated identifier that must match the Dropbox folder name (e.g. `midnight-at-the-manor`). Auto-derived from `projectName` when omitted. |
| `description` | no       | `null`             | **Legacy alias for `details.blurb`** (sql/024). The project no longer stores a description of its own — the value is written to the blurb when the bundle's `details` doesn't carry one. Send `blurb`; this is here so older files keep working. |
| `status`      | no       | `"In Progress"`    | Kanban column: `Backlog`, `Next`, `In Progress`, `Review`, `Done`. Imports force `In Progress` regardless of this value (subject to the WIP limit). |
| `releaseDate` | no       | `null`             | `YYYY-MM-DD`. **This is the Etsy release date** (the form labels it that way). `etsyReleaseDate` is accepted as an alias and wins when both are sent. |
| `patreonReleaseDate` | no | `null`        | `YYYY-MM-DD`. The Patreon go-live day, tracked separately from Etsy. Omit it on an update and the stored value is kept. |
| `price`       | no       | `null`             | Number, e.g. `12.00`.                   |
| `channel`     | no       | the type's default | A registry **channel** name (`Simply Creative Puzzles`). An old name is accepted and corrected with a note; an unknown one is warned and the channel left unchanged. With no channel, the product type's default channel is used, but only if the project has none yet. The **brand** comes from the channel: a `brand` that disagrees is warned and ignored. (Registry_Spec.md §10.1) |

### Details fields

Details may be nested under a `"details"` key (as in the example) **or** placed
flat alongside the project fields — both work.

| Field          | Default             | Notes                               |
|----------------|---------------------|-------------------------------------|
| `theme`        | `null`              | Theme name.                         |
| `productType`  | `"Online Mystery"`  | The **name** of a leaf Type from Diagnostics > Types (`Elimination Puzzle`, `Printable Mystery`, `Online Mystery`, …). `Online Sequence` is accepted as the old name of `Online Mystery`. A name not in the list is still stored, with a warning. Also selects which to-do templates the project shows. |
| `season`       | *(left as is)*      | A season **key** from the registry's Seasons (Registry > Seasons & Holidays; `config/seasons.php` is the fallback). The label is accepted too, and so is a **holiday** name, which is stored as its season's key with a note ("Christmas Advent → season christmas"). Anything else saves as not set, with a warning. `holiday` is accepted as an older name for this field. Sent only when the bundle carries it. |
| `hook`         | *(left as is)*      | One line (max 300) the marketing leads with. Part of the product's readiness check. Sent only when present. |
| `audience`     | *(left as is)*      | Who it is for (max 300). Part of the readiness check. Sent only when present. |
| `spineOverride` | *(left as is)*     | `early_access`, `teaser_only`, `evergreen` or `none`; replaces the type's launch spine. Sent only when present. |
| `evergreenCadence` | *(left as is)*  | `monthly` or `quarterly` — how often an evergreen product is pushed. Sent only when present. |
| `platforms`    | *(left as is)*      | The project's **eCommerce Platforms** rows **other than Etsy and Patreon** (those come from `releaseDate` / `listing` and the `patreon_live` milestone / `patreonListing`): `[ { "platform": "TPT", "role": "sale", "plannedDate": "YYYY-MM-DD", "listingUrl": "https://…", "status": "planned" } ]`. `role` is `early_access`, `launch`, `sustain` or `sale`. Names are resolved against the registry (Sales Platforms: Shopify, Amazon KDP, TPT, Own Website, Pop-up); Etsy/Patreon entries and unknown names are skipped with a warning. When present it **replaces** every row except Etsy's and Patreon's. An **Amazon KDP**, **Shopify** or **TPT** row makes its listing link required by the Definition of Done (at the Etsy listing's stage). A project whose stores were never recorded also gets Etsy (and Patreon, when it has a Patreon date or is an elimination puzzle) added, the stores it was already graded by. |
| `notes`        | *(left as is)*      | Long free text (max 20,000 chars; sql/042). Sent only when the bundle carries it. |
| `tagline`      | `null`              | Short one-line tagline (above blurb). |
| `blurb`        | `null`              | Marketing blurb text.               |
| `shortBlurb`   | *(left as is)*      | One line, **max 75 characters** — the text on a puzzle's card at frenikadevon.com/puzzles, and the only text on the project's **Quick Card** at the top of hello.frenikadevon.com on phones (the form's 📱 Add to Quick Cards button; sql/039). `quickCardBlurb` is accepted as an alias. Sent only when the bundle carries it, so a re-import never blanks one typed on the form. |
| `accessCode`   | `null`              | Access / puzzle code. Free text for every type **except `Printable Mystery`**, where it is also the **Reveal host code** ([reveal.md](reveal.md)) and must be **6, 9 or 10 letters or digits**: `XXXXXX`, `XXXXXX-XXX` or `XXXXXX-XXXX` (e.g. `K7QMHP`). Any other length (`MANOR26`) fails the details save for a new code; a code already saved on the project keeps working. Online Mystery start codes, puzzle codes and every other type are unchanged. |
| `solutionCode` | `null`              | The answer that unlocks the reveal — the counterpart to `accessCode`. Stored **uppercase**, max 20 chars. `completionCode` is accepted as an alias (they are the same fact), so an older puzzle bundle still fills it. Required by the Definition of Done before an `Elimination Puzzle`, `Online Puzzle` or `Combo Puzzle` can reach **Review**. |
| `deskCode` | *(omit)* | **Combo Puzzle only** (sql/073): the Puzzle Desk case's code, which buyers type on the Desk (the same on Etsy, Shopify and Patreon). 3–20 letters, digits or hyphens, stored uppercase, and **different from `accessCode`**, which is the printable puzzle's Puzzle Vault code. Sent only when present. The import seeds the Vault puzzle from `accessCode` as for any elimination puzzle; the Desk case is authored in the Desk admin under `deskCode`. Required before **Review**. |
| `canva`        | `null`              | URL.                                |
| `dropbox`      | `null`              | URL.                                |
| `mockUps`      | `null`              | URL or folder name. Optional for `Elimination Puzzle` — every other type needs it to clear the grid's `!` badge. |
| `listing`      | `null`              | The **Etsy** listing URL. `etsyListing` is accepted as an alias for the same field — send one name, not both. |
| `patreonListing` | `null`            | The **Patreon** post URL. Owed before **Done** when Patreon is one of the project's eCommerce Platforms; not part of the grid's `!` badge. |
| `sequenceLink` | `null`              | URL.                                |
| `specialPage`  | `null`              | A one-off page the project needs a link to (bonus download, printable extra, giveaway form). Up to 500 chars. Required before **Review** for a special project only; never in the grid's `!` badge. |
| `expansionLink` | `null`             | Where the expansion pack is, revealed on the form by the `expansion` checkbox. Deliberately **not** the same field as `listing`, which is the product's own Etsy listing. |
| `expansionSlug` / `hostPackSlug` | *(left as is)* | Each pack's own Etsy SKU slug (max 32, lowercase, unique across every project and pack slug; sql/044). Default on the form: `<slug>-exp` / `<slug>-host`. Sent only when present. |
| `addOn`, `addOnLink`, `addOnSlug` | *(left as is)* | The Mystery types' Add-On pack (sql/068): the flag, where it is sold, and its SKU slug (default `<slug>-addon`). Sent only when present; cleared for off-Etsy types. |
| `followupMessage`, `sevenDayMessage` | *(left as is)* | Etsy follow-up Message 1 (thank-you) and Message 2 (the check-in; `sendCheckIn` / `checkInDays` say when) (sql/067). `''` clears. Metrics copies them on its Follow-ups page for orders of this slug. Sent only when present. |
| `sendCheckIn`, `checkInDays` | *(left as is)* | Whether Metrics lists a check-in (Message 2) for this product's orders, and how many days after the order was paid: 7, 14, 21, 30, 45 or 60 (sql/076). `true` needs days. Never sent or chosen = off for the Mystery types, on at 7 days for every other type. Sent only when present. |
| `specialMessage`, `specialMessageDate` | *(left as is)* | A special project's extra Etsy message and the day it starts (`YYYY-MM-DD`; sql/069). Metrics lists it under Special Messages from that date. Sent only when present. |
| `eliminationType` | `null`           | `suspect` or `code` — the badge on the product's card on frenikadevon's puzzle shelf. These are that site's own keys, so send the **key**, not a label. Empty is legal ("no badge"), so it is not part of the Definition of Done. |
| `eliminationCount`, `clueCount` | *(left as is)* | Whole numbers: how many suspects or codes, and how many clues. Printed on the puzzle's /puzzles card (sql/081). Sent only when present. |
| `clueType`     | *(left as is)*      | `visual`, `math` or `both` (the key, not a label): what the clues ask of the solver. Printed on the same card. Sent only when present. |
| `difficulty`   | `null`              | How hard it is to solve: one of `relaxing`, `thinking`, `scratching`, `snacks`, `einstein` (1–5 stars). Send the **key** — never the label and never the star count. Applies to **every** product type, not just puzzles. Empty draws nothing at all on the shelf, because "ungraded" and "Relaxing" are different claims. |
| `pinterest`    | `false`             | Boolean.                            |
| `expansion`    | `false`             | Boolean.                            |
| `blog`         | `false`             | Boolean.                            |
| `email`        | `false`             | Boolean.                            |
| `socialMedia`  | `false`             | Boolean.                            |
| `freeOn`       | *(left as is)*      | `puzzles` or `mystery` — makes this project the free gift for joining the list on that frenikadevon page (one per page; sql/038). Sent only when present. |
| `mysteryShelf` | *(left as is)*      | Boolean — list a Games-line project that is not a mystery type on the /mystery shelf (mystery types are listed by every Save). Sent only when present. (The API writes `freeOn` and `mysteryShelf` together, so send both if you send either.) |

**Elimination Puzzle only** — these are *not* stored in the tracker's `Details` table;
they are forwarded straight to the Puzzles DB (see below) and ignored otherwise:

| Field             | Default | Notes                                            |
|-------------------|---------|--------------------------------------------------|
| `hints`           | `[]`    | Array of hint strings, one per clue in clue order. **Max 10** — extras are dropped, blanks skipped. |
| `completionNote`  | `null`  | The reveal shown after a solver enters the completion code. |
| `completionCode`  | `null`  | **Legacy alias for `solutionCode` above** — the same fact under the name this file used before the tracker stored it. Either name fills the tracker field *and* seeds the Puzzles DB; send one, not both. |
| `requestFeedback` | `true`  | Turns on the puzzle page's rating + feedback form. |

Any omitted field falls back to its default. Project IDs and timestamps are
assigned by the server, so do not include them.

**Warnings never block an import.** Names the registry corrects or doesn't know
(channel, brand, product type, season, platforms) come back from
`POST /api/registry-import.php` as `warnings: [ {field, value, message, suggestion} ]`
and are shown in the import's warning toast.

### Important dates

An optional `importantDates` object (top level, or nested inside `details`) seeds
the read-only **Important Dates** card under the Definition of Done panel on the
project form. (The card's own **Import Dates** button takes the same object for a
project that isn't imported whole — see the last section.) It is a plain map of
date key → `YYYY-MM-DD`:

```json
"importantDates": {
  "patreon_coming_soon": "2026-09-08",
  "email_coming_soon":   "2026-09-12",
  "blog_post":           "2026-09-15",
  "patreon_live":        "2026-09-15",
  "email_available_now": "2026-09-15",
  "patreon_remove":      "2026-10-15"
}
```

| Key | Milestone |
|-----|-----------|
| `patreon_coming_soon` | Coming Soon post goes up on Patreon |
| `patreon_sneak_peek`  | Sneak Peek post goes up on Patreon (see **Patreon posts** below) |
| `email_coming_soon`   | "Coming Soon" email to subscribers |
| `blog_craft_post`     | Behind-the-design blog post (see **Blog posts** below) |
| `blog_post`           | Launch blog post (see **Blog posts** below) |
| `patreon_live`        | The product itself is posted on Patreon — **also fills `Projects.patreonReleaseDate`** (see below) |
| `patreon_free_tier`   | Free Tier post (elimination puzzles; see **Patreon posts** below) |
| `patreon_hint_drop`   | Hint Drop post (elimination puzzles; see **Patreon posts** below) |
| `email_available_now` | "Available Now / It's Live" email |
| `patreon_review`      | Review post goes up on Patreon (see **Patreon posts** below) |
| `patreon_remove`      | Product removed from Patreon (end of run; elimination puzzles stay on Patreon and don't send it) |
| `blog_tips_post`      | The tips blog post goes live (9:00) — see **Blog posts** below. Etsy-anchored, so it moves with the release date |
| `blog_evergreen_post` | The evergreen SEO blog post (see **Blog posts** below) |

Notes:

- These are **milestone dates, not tasks.** The matching to-do items still go in
  the `marketing` section (Priorities app) — the card is the at-a-glance summary.
- The **Etsy release date** is not repeated here; it stays the project's
  `releaseDate` (`etsyReleaseDate` is accepted as an alias).
- **`patreon_live` fills the Patreon Release Date field.** The milestone and
  `Projects.patreonReleaseDate` are the same fact — the day the product goes live
  on Patreon — so importing the milestone sets the field, and every
  skill-generated `Project Data.json` already carries it (T−7 for puzzles, D for
  the mystery games). Nothing had to change in the skills, and no JSON has to
  state the date twice.
  - If a JSON sends **both** `patreon_live` and a top-level `patreonReleaseDate`
    with different dates, **the milestone wins** — it's written last and it's the
    date the marketing timeline computed. A `patreonReleaseDate` sent without a
    `patreon_live` milestone is used as-is.
  - The sync is **one-way**: editing the Patreon Release Date on the form does
    *not* rewrite the milestone, so the Important Dates card keeps showing the
    launch plan as imported while the field shows what's true now.
- Keys are stored in `ProjectDates` (`sql/013_project_dates.sql`) and upserted by
  `PUT /api/project-dates.php?projectId=`. A key sent with `null` is deleted; keys
  left out of the payload are untouched, so a re-import can revise one date.
- **Custom keys are allowed.** An unknown key is stored as-is with a title-cased
  label and sorts after the known milestones. To give it a proper label, send an
  object instead of a string: `{"key": "print_run", "date": "2026-09-01", "label":
  "Print run ordered", "notes": "…"}`. Known keys and their order live in
  `config/project-dates.php`.
- The sync is **best-effort**: a failure is a toast warning, not a failed import.

### Blog posts (`blogPosts`)

An optional **`blogPosts`** array at the top level of a project holds its posts for
blog.frenikadevon.com, each in the blog's own **Import Post** format (the blog repo's
`docs/BLOG_IMPORT.md`), tagged with its type. The puzzle skill writes four for every elimination
puzzle:

| `type` | What it is | Publishes at 9:00 on (`importantDates`) |
|---|---|---|
| `craft` | Behind the design | `blog_craft_post` (T−14) |
| `launch` | The launch post | `blog_post` (T) |
| `tips` | Best times to do an elimination puzzle | `blog_tips_post` (T+1) |
| `evergreen` | An evergreen SEO post | `blog_evergreen_post` (T+14) |

Each item is `{"type", "post"}` (plus an optional `dateKey`). After the dates are saved, the import
posts them to `api/blog-sync.php` (`lib/blog-link.php`, table `ProjectBlogPosts`,
`sql/060_project_blog_posts.sql`), which creates each on the blog through its token API, **scheduled**
for 9:00 on its date (a date already past makes a draft) and linked to the project by its **slug**.
`{etsy_link}` and `{puzzle_preview_link}` in a post's content are filled in at that moment. From then
on every post follows the project: a release-date change moves it while it is still scheduled, and the
product image's **`blog`** size (1600×1000) becomes its featured image. A failed create is retried on
the next Save. A **re-import never makes a second post or overwrites one already on the blog**. The
form's **Blog Posts** card lists each post with the date and time it is scheduled for, its status
and links to view or edit it on the blog. An older bundle's single **`blogPost`** object is still
accepted and becomes the `tips` post. Best-effort: failures are toast warnings.

### Patreon posts (`patreonPosts`)

An optional **`patreonPosts`** array at the top level of a project is the copy for the product's
Patreon posts. The puzzle skill writes six for every elimination puzzle:

| `type` | Title | Date (from `importantDates`) |
|---|---|---|
| `coming_soon` | `Coming Soon :: <name>` | `patreon_coming_soon` |
| `sneak_peek` | `Sneak Peek :: <name>` | `patreon_sneak_peek` |
| `sale` | `Elimination Puzzle :: <name>` (the post the files go on; Mystery Vault) | `patreon_live` |
| `free_tier` | a catchy title (free members + public; a mini-puzzle that sells the upgrade) | `patreon_free_tier` |
| `hint_drop` | a catchy title (Mystery Vault; a spoiler-free nudge) | `patreon_hint_drop` |
| `review` | a catchy title of its own | `patreon_review` |

Each item is `{"type", "title", "body"}` (plus an optional `dateKey` to point at another milestone,
and an optional fallback `date`). After the dates are saved, the import PUTs them to
`api/patreon-posts.php`, which stores one row per type in `ProjectPatreonPosts`
(`sql/058_patreon_posts.sql`). The project form's **Patreon Posts** card lists them in order with the
date each one goes out, who to post it to, the title (with its own 📋) and a **Copy** button that copies the post as
rich text, links live. The date is read from the milestone at display time, so a rescheduled
project moves its posts. In the body, `{puzzle_preview_link}` becomes the puzzle's Puzzle Vault **preview** page (`&preview=1`:
the story and hints, no answer box or reveal), tagged as a Patreon visit (from the saved Puzzle Code) and `{etsy_link}` the `/go/etsy/<slug>` pretty link.
A re-import replaces a post of the same type and leaves the others alone. Best-effort: a failure is a
toast warning.

### Emails (`emails`)

An optional **`emails`** array at the top level of a project is the copy for its launch emails to the
list. The puzzle skill writes two for every elimination puzzle:

| `type` | Sent on (`importantDates`) | What it is |
|---|---|---|
| `teaser` | `email_coming_soon` (T−8, the day before the Patreon drop) | A teaser of the puzzle: Patreons get it tomorrow, a week before Etsy, and what Patreon members get |
| `launch` | `email_available_now` (T, the Etsy release) | More about the puzzle, with the Etsy link |

Each item is `{"type", "subject", "body"}` plus an optional `preview` (the inbox preview line), and the
same optional `dateKey` / `date` as a Patreon post. After the dates are saved, the import PUTs them to
`api/project-emails.php` (`ProjectEmails`, `sql/059_project_emails.sql`). The form's **Emails** card
shows each one's send date and Copy buttons for the subject, the preview and the email (rich text,
links live). `{puzzle_preview_link}` (the untagged preview page) and `{etsy_link}` are filled as for
the Patreon posts. `{puzzle_vault_link}`, the older name, gives the same preview link. A
re-import replaces an email of the same type. Best-effort.

### Launch posts (`launchPosts`)

An optional **`launchPosts`** array at the top level of a project holds the captions of its three
Instagram posts:

```json
"launchPosts": [
  { "type": "coming_soon",   "time": "15:00", "caption": "…", "hashtags": "#…" },
  { "type": "available_now", "time": "15:00", "caption": "…", "hashtags": "#…" },
  { "type": "last_call",     "time": "15:00", "caption": "…", "hashtags": "#…" }
]
```

- **No dates.** The tracker works them out: Coming Soon on the `email_coming_soon` date (7 days before
  release without one), Available Now on the public release date, Last Call 3 days before the season's
  main holiday. Only `last_call` may carry a `date` (`YYYY-MM-DD`), which replaces the holiday rule.
- `time` is Central, 3:00 PM when left out. `hashtags` may be text or a list. Caption plus hashtags:
  2,200 characters and 30 hashtags at most.
- The import only **stores** them (`api/launch-posts.php`, `ProjectLaunchPosts`, `sql/080_launch_posts.sql`).
  Nothing is scheduled until **Images are ready** is pressed on the form's **Launch Posts** card.
- A re-import replaces the caption of the same type. A post already scheduled keeps its old caption until
  the button is pressed again, and the card says so. Best-effort.

The pictures, the rules and the Content app's half: `docs/Launch_Posts_Plan.md`.

## Importing multiple projects

```json
[
  { "projectName": "Project One", "status": "Backlog" },
  { "projectName": "Project Two", "details": { "theme": "Christmas" } }
]
```

## Bundled imports (one file, every app)

The importer also accepts a **tagged bundle**: an array whose elements each carry
an `import_type`: `project`, `marketing`, `content_calendar` (the older `content` still
works), `post_drafts`, `threads_posts`, `content_guide`, `landing_page` (or `landing`),
`giveaway` or `launch_posts`. This is what the launch skills' `Project Data.json` holds —
one file that seeds every app at once. **Choose File** also takes several files together.

```json
[
  { "import_type": "project",          "version": "1.0", "projectName": "…", "details": { … } },
  { "import_type": "marketing",        "version": "1.0", "items": [ … ] },
  { "import_type": "content_calendar", "version": "1.0", "product": "…", "items": [ … ] },
  { "import_type": "post_drafts",      "version": "1.0", "product": "…", "items": [ … ] },
  { "import_type": "threads_posts",    "version": "1.0", "brand": "…", "platform": "threads", "posts": [ … ] },
  { "import_type": "launch_posts",     "version": "1.0", "slug": "…", "launchPosts": [ … ] },
  { "import_type": "content_guide",    "version": 1,     "guide": { "name": "…", … } }
]
```

- **`project`** sections are imported here exactly like a plain project object
  (create project + upsert details, and seed the Puzzles DB for elimination puzzles).
- **`marketing`** sections are forwarded to `POST /api/marketing-sync.php`, which
  inserts each `items[]` task into the **separate Priorities database** (the Daily
  Issue Prioritizer app). Items use that app's schedule format
  (`title`, `due_date`, `description`, `category`, `priority`, `goal`, `brand`);
  `brand` maps to the task's Project and categories are created on demand.
  **Hand tasks** (2026-12-29): tasks a person has to do are listed on the project's **Needs You** list (its
  summary and its form), grouped by how their title reads (`NEEDS_YOU_KINDS` in `lib/needs-you.php`); a title that fits no
  type goes under Other tasks. The text of a first comment follows the line `First comment to paste:`. A description line
  `Checks itself off when posted: Instagram, May 11, 2027 (starts: <how the caption starts>)` lets the Content app's
  published post complete the task; a `Blog … goes live` task due on its publish day completes once the blog has it.
  **Campaign tasks** (2026-12-01, `docs/Campaigns_Plan.md`): an item with
  `campaign_kind` (`email` / `social` / `giveaway` / `filming`), `campaign_step`
  (`teaser_email`, `launch_email`, `review_email`, `social_schedule`, `ads_outreach`,
  `promotion_push`, `promotion_end`, `giveaway`, `filming_day`) and an optional
  `campaign_window` `{from, to}` belongs to its product's seasonal campaign (brand +
  season, or brand + launch month for Anytime). It JOINS an open campaign task with the
  same step due inside the window (email and giveaway only on the same product line),
  or becomes a new task filed under the campaign's name. Filming is filed per product
  and only recorded. Needs `sql/071_campaigns.sql`; without it these import as before.
- **`content_calendar`** sections are forwarded to `POST /api/content-sync.php`, which
  acts as a **server-side proxy** to the Content Generator app's token-authenticated
  import endpoint (`POST https://content.frenikadevon.com/api.php?action=importcontent`,
  `X-Api-Token` header). It wraps the `items[]` in a `content_calendar` envelope and
  posts it; the Content app inserts each entry into its own `calendar_items` table and
  de-duplicates on platform + date + caption. Items use that app's content calendar
  format (`platform`, `caption`, `date`, `time`, `pillar`, `title`, `hashtags`, `link`,
  `asset`, `notes`, `product`). The API URL and shared token live in `config/db.php`
  (`$content_api_url` / `$content_api_token`). The direct Content-DB write
  (`$content_db_*` / `linkedDb('content')`) is retained for possible future use but is no
  longer the path imports take.

- **Its Pinterest entries are also kept on the project** (`PUT /api/project-pins.php`, table `ProjectPins`,
  `sql/061_project_pins.sql`), filed under the project named by the section's `product` (or the only
  project in the bundle). Each pin keeps its `pin_title`, its `caption` as the description, its `date`
  (stored as an offset from the Etsy release, so it moves when the release does), `time`, `link`, the
  board named in its `steps` (`board: 'Board Name'`) and whether it is an idea-bank pin (`optional`).
  The form's **Pinterest** card lists them with Copy buttons. A re-import replaces the project's pins.
  The form's **Import Content** button does the same. Best-effort.
- **`content_guide`** sections are forwarded to `POST /api/guide-sync.php`, which proxies
  them to the Content Generator's `api.php?action=importguide` (same URL and token as
  `content-sync`, action swapped; `$content_guide_api_url` in `config/db.php` overrides it).
  The `guide` becomes that product's page in the Content Guide (filming scripts, shots,
  props and spoiler rules for each Content Calendar post), replacing one with the same
  name. Best-effort: a failure is a "Content Guide not sent" warning. The **Content Guide**
  button on the project form's Marketing card opens it
  (`https://content.frenikadevon.com/#guide=<project slug>`, matched there by the guide's `tracker_slug`, else by name).
  Spec: the Content app's `docs/content-guide.md`.

- **`landing_page`** sections (2026-12-11) create the project's landing page on frenikadevon.com.
  The section is `{ "import_type": "landing_page", "slug": "…", "page": { …Landing Page.json… } }`,
  but the skills' **`Landing Page.json` needs no wrapper**: choose it together with
  `Project Data.json` (**Choose File…** takes several files and joins them into one bundle), or
  paste it into the bundle array, and any object with `title`, `theme` and `style` and no
  `projectName` is taken as a landing page. A project item may also carry it as `landingPageJson`.
  It is matched to the project by slug (the section's or the page's), then by `product` = project
  name, then to the only project in the bundle. After the project is saved, `importOne()` POSTs it
  to `api/landing-page.php` with `fromImport: true`, the same endpoint as the form's
  **Create Landing Page** (frenikadevon's `landing-api.php`, then `Projects.landingPage` and the
  campaign links). Differences from the button: a `landingPage` in the bundle that is this slug's
  frenikadevon address is not stored first (the endpoint records it once the page exists), a
  stored value that is already that address doesn't block, and a page **already on frenikadevon
  is kept, never overwritten** (re-imports must not undo landing-admin edits). Best-effort: a
  failure is a "landing page not created" warning. A bundle whose `landingPage` is
  `frenikadevon.com/<slug>` but which carries no Landing Page JSON imports as before, with a
  warning that the page was not created.

- **`post_drafts`** sections are forwarded to `POST /api/post-drafts-sync.php`, which
  proxies them to the Content Generator's `api.php?action=importdrafts` (same URL and
  token as `content-sync`, with the action swapped; `$content_drafts_api_url` in
  `config/db.php` overrides it). **With a project in the same bundle they are scheduled** (since
  2026-12-29) at `proposed_at` on the Content app's **Posts** page, and every item's `brand` is set to the
  project's own Product Line, which decides the Facebook Page (a different one in the file is a warning).
  `{etsy_link}` and `{puzzle_preview_link}` are filled in. Giveaway posts, a post with any other
  placeholder, one that can't be scheduled, and every post of a project with no Product Line wait there as
  drafts for **Approve & schedule**; so does a section imported without a project. A post already waiting or
  published is skipped and one whose time has passed is left out, so importing again is safe. Items:
  `{ platform, brand, text, link, hashtags, proposed_at ("YYYY-MM-DD HH:MM", Chicago),
  pillar, giveaway, title }`. Only `threads` and `facebook` are accepted; `instagram`
  is refused "needs an image" (make a Priorities task to create the image instead).
  `brand` must be a Brands lane spelled exactly (the channel's name). The same text +
  brand + platform already waiting is refused. Refusals and warnings are listed in
  the import's warning toast.

- **`launch_posts`** sections (2026-12-27, a skill's **`Launch Posts.json`**) save Instagram launch
  captions for a project that is **already here**, found by `slug`. Nothing else on the project changes,
  unlike re-importing its `project` section. Same `launchPosts` list as in a `project` section.

- **`threads_posts`** sections (2026-12-13, the skills' **`Threads Posts.json`**) are forwarded to
  `POST /api/threads-sync.php`, which proxies them to the Content Generator's
  `api.php?action=importthreads` (same URL and token as `content-sync`, action swapped;
  `$content_threads_api_url` in `config/db.php` overrides it). Each post is
  `{ title, text, scheduled_at ("YYYY-MM-DD HH:MM", Chicago) }`, or `parts` in place of `text` for a
  chain (the link goes in the last part, which Threads shows as the first reply). They are **scheduled** on the
  Content app's **Posts** page at that time (since 2026-12-29; drafts before); one that can't be scheduled waits
  there as an imported draft. A post already waiting or already published is skipped and one whose
  time has passed is left out, so importing a bundle again is safe. The bare `Threads Posts.json` also works
  here, alone or chosen beside `Project Data.json`. Uploading it in the Content app (Posts →
  Import Posts JSON…) does the same. The Threads posts belong only here:
  never repeat them in `post_drafts` or `content_calendar`. Full format: the Content app's
  `docs/posts-import.md`.

All these syncs are **best-effort**, exactly like the Puzzles sync: if the Priorities
or Content DB is unreachable the project import still succeeds and the failure is
shown as a toast warning. Their credentials live in `config/db.php`
(`$priorities_db_*` / `linkedDb('priorities')` and `$content_db_*` / `linkedDb('content')`) — fill
those in before the syncs work on a live host. A plain project object or array of
project objects (no `import_type`) still imports as before.

## Linking tasks, content and dates to a project without a Project Data import

On an existing project, the **Marketing** card of the form has **Import Tasks** and
**Import Content**, and the **Important Dates** card has **Import Dates**. Each opens
the same dialog. Import Tasks and Import Content take:

- the skill's standalone `Marketing Timeline.json` (`{"import_type":"schedule", "items":[…]}`)
  or `Content Calendar.json` (`{"type":"content_calendar", "items":[…]}`),
- a whole `Project Data.json` bundle (only the matching `marketing` / `content_calendar`
  section is used), or
- a bare array of items.

The items go to the same endpoints as a bundle import, with the project's id. The server
sets every task's `category`, and every post's `product`, to the project's **saved name**,
so they are filed under the project exactly as a bundle import would file them, whatever
name the file carried. Tasks whose title, category and due date already exist in
Priorities are skipped, so importing twice does not create duplicates.

**Import Dates** takes the `importantDates` out of a whole `Project Data.json` (the
skills write no standalone dates file), a single project object, an
`{"importantDates": …}` wrapper, or the bare map / list of dates itself. It sends them
to the same `PUT /api/project-dates.php` as a bundle import, so they land the same way:
dates the file doesn't mention are left alone, and `patreon_live` also sets the Patreon
Release Date (the form's field is updated to match). Nothing else in the file is
imported — not the status, not the details, not the Etsy release date.

That last point is why the dialog can ask twice. Every milestone is stored with its
offset from the project's **saved** Etsy Release Date, which is what lets a later
change to the release date drag the plan with it. A bundle import saves the release
date first; Import Dates cannot. So when the project has no Etsy Release Date saved, or
the file's `releaseDate` differs from the saved one, the dialog says so and the button
becomes **Import Anyway**. The fix is to save the right release date first, because
correcting it after the import would move every imported date by the difference. An
Online Escape Room is never asked, since it has no Etsy date.

## Elimination and Combo Puzzles also seed the Puzzles DB

When an imported project's `productType` is `"Elimination Puzzle"` or `"Combo Puzzle"`
(never `"Online Puzzle"`, which is played on the Puzzle Desk and whose case is made in
the Desk admin), the import does one extra step after creating the project + details: it `POST`s to
`/api/puzzle-sync.php`, which seeds a matching puzzle row in the **separate
Puzzles database** that backs `puzzles.frenikadevon.com`.

- **Keyed on the Puzzle Code** — `accessCode` becomes the puzzle's `code` (the
  `?code=` value in its Puzzle URL), which is UNIQUE over there. Codes are stored
  **uppercase**, matching that app's `normalize_code()`, or its lookups would miss.
- **Field mapping:** `projectName → title`, `accessCode → code`,
  `vaultDescription → description` (**never the blurb**), `vaultInstruction → instruction`,
  `productType → puzzle_type` (`Elimination Puzzle`), `vaultCompletionNote → completion_note`,
  `solutionCode` (or its `completionCode` alias) `→ completion_code`,
  `requestFeedback → request_feedback`
  (defaults to **on** — every elimination puzzle collects feedback).
  The four `vault*` fields are also stored on the project (sql/047, hidden from the form)
  so **Create in Vault** can send them later. `hints` / `completionNote` are accepted as
  older names for `vaultHints` / `vaultCompletionNote`.
- **Hints become the puzzle's notes.** Each entry of `vaultHints` is inserted as one
  `notes` row in clue order (`position` 1…N, capped at **10**) — that's what the
  puzzle's page shows as the per-clue hints.
- **The completion code is what makes the note reachable.** `complete.php` refuses
  to reveal a completion note on a puzzle with no code, so sending the note without
  the code leaves it hidden until you fill the code in via the Puzzles admin.
- **The puzzle row and its hints are written in one transaction**, so a failure
  part-way never leaves a puzzle that looks complete but has no hints.
- The **solution file** is still uploaded by hand in the Puzzles admin.
- **Duplicate codes are skipped**, never overwritten — re-importing the same
  puzzle won't clobber anything you've since edited in the Puzzles DB.
- **Best-effort:** if the Puzzles DB is unreachable, the tracker import still
  succeeds; the failure is shown as a toast warning, not a hard error.

Connection credentials for the Puzzles DB live in `config/db.php` (the
`$puzzle_db_*` constants / `linkedDb('puzzle')`). Fill those in before this works on a
live host. Other product types never touch the Puzzles DB.

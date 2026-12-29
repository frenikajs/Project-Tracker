# MCP Connector — Project Tracker

Lets Claude read the board and answer the three questions the board itself
can't: **is a project falling behind**, **has it sat in a column too long**, and
**what should I work on next**.

Same shape as the Metrics app's connector (`Metrics/mcp.php`), ported to this
app's MySQL and extended with an analysis layer. It has **27 tools: 16 that read
and 11 that each make one narrow change** (release dates, a card's column, the
blocked flag, season and holiday dates, events, giveaways, ideas), so a decision
taken in chat reaches the app instead of becoming a discrepancy somebody notices
weeks later.

---

## What Claude can ask for

The board tools. The registry, campaign and Idea Board tools are listed further down.

| Tool | Answers |
|------|---------|
| `get_board_snapshot` | The whole board in one call — every active project with column, lane, days-in-status, blocked flag, release date, Definition-of-Done gaps, open to-dos, milestone dates and a computed risk list; plus column counts, WIP usage, and average lead time. |
| `get_at_risk_projects` | **Falling behind.** Overdue releases, releases landing soon with DoD items missing, blocked cards, past-due marketing milestones, stuck cards — each with the reason spelled out. |
| `get_stuck_projects` | **Sat in a column too long.** Cards past their column's dwell threshold, longest-sitting first. |
| `get_next_actions` | **What to work on next**, ranked, with the reasoning and concrete next steps. |
| `get_project` | One project in full, by ID, slug, or partial name. |

## What Claude can change on the board

Three tools, each doing one job. (The other eight write tools cover the registry's dates,
events, giveaways and ideas, below.) There is deliberately **no general-purpose
"update project" tool** — CRUD-by-AI is exactly the failure mode that makes a
board untrustworthy, and the same discipline the Priorities app's `reschedule_*`
tools follow.

| Tool | Does |
|------|------|
| `set_release_date` | Sets or clears the Etsy and/or Patreon release date, **and reschedules the whole plan** with it. |
| `move_status` | Moves a card between columns, through the same gate a board drag runs. |
| `set_blocked` | Sets or clears the blocked flag and its reason. |

Four rules make these safe to hand to a model:

1. **Every write goes through the code the form already runs.** `lib/project-write.php`
   holds the WIP limit, the Definition-of-Done gate, the history inserts and the
   reschedule; `api/projects.php` and `mcp.php` both call it. There is no
   parallel write path, so the board cannot enforce one thing on a drag and
   another on an MCP call. (Same arrangement as the reads calling
   `build_board_snapshot()` directly rather than proxying through HTTP.)
2. **History is written exactly as it is from the form**, with one addition:
   `changedBy` (`sql/032`–`034`) records the *surface* — `admin` for the form,
   `AI` for a write tool, `AI-forced` for a bypass. The surface, never the
   person, the same pattern as `addedBy`/`checkedBy` in the Priorities schema.
3. **Every response reports the previous value**, and spells out the call that
   would undo it in `undo`. Any single write is reversible in one step.
4. **Nothing else on a project is writable.** Price, listing, blurb, the DoD flags and the
   puzzle fields stay form-only: they feed Etsy revenue attribution, the
   Definition of Done and the puzzle shelf, so a wrong edit there costs more
   than the convenience. A real need gets its own narrow tool.

### `set_release_date`

`project` (id, slug, or name) plus `release_date` and/or `patreon_release_date`
— `YYYY-MM-DD`, or `"none"` to clear. A date you omit is left exactly as it was;
at least one is required.

It reschedules, because **a release date never moves alone**: each Important
Dates milestone moves with the anchor it was measured from (Patreon-named
milestones follow the Patreon date, everything else follows Etsy — so slipping
Etsy alone leaves the Patreon drop where it is), and the project's *incomplete*
action items in the Priorities app shift as a block. That half is best-effort —
a second host — and comes back as a warning rather than failing the write.

### `move_status`

`project`, `status` (`Icebox` | `Backlog` | `Next` | `In Progress` | `Review` | `Done`),
and `force` (default `false`).

Runs the same gate a drag runs: a blocked card can't advance, Review and Done
require their Definition-of-Done items (including the elimination puzzle's vault
check), and In Progress is capped at the WIP limit. **A move that fails the gate
writes nothing** and returns the specific missing items — the same shape as the
board's readiness pill and `get_at_risk_projects`.

`force: true` is for the one case the gate was never built for: sending a card
**back** because a launch was postponed. It bypasses the readiness gate and the
blocked check, and is logged as `AI-forced` so it's visible on audit. It does
**not** bypass the WIP limit — that's a capacity rule, not a readiness one, and
a postponement is never a reason to put a fourth card In Progress.

### `set_blocked`

`project`, `blocked`, and `reason` (**required** when blocking — a blocker
nobody can describe is one nobody can clear). Unblocking clears the reason too.

### What this fixes

A release pushed in conversation used to update the Dropbox docs and the
Priorities tasks and never reach the board. Now it's two calls:

```
set_release_date(project: "murder-at-the-moonlight-monster-parade", release_date: "none")
move_status(project: "murder-at-the-moonlight-monster-parade", status: "Backlog", force: true)
```

Both write the audit trail a manual form edit would, so `get_board_snapshot` and
`get_project` are correct for every later chat.

### How "next" is decided

`recommend_next_actions()` in `lib/insights.php` encodes how a Kanban board is
meant to be worked — **finish and unblock what is already in flight before
pulling anything new**:

1. Blocked while holding a WIP slot (nothing new can start until it clears)
2. Past its release date and not shipped
3. In Review (the shortest distance to shipped)
4. In Progress, by release urgency then dwell
5. Pull from Next — **only when a WIP slot is genuinely free**
6. A Backlog card whose release date is already imminent

Within a tier, the riskiest card wins, then the nearest release date, then the
longest-sitting — so nothing can be starved forever. Every recommendation
carries a `why` and a `nextSteps` list, so the answer is checkable rather than
a vibe.

### Tuning it

`config/mcp.php` holds the thresholds:

- `stale_days` — days a card may sit per column before it counts as stuck
  (`Next` 21, `In Progress` 14, `Review` 7; `Backlog`/`Done` unlimited). The
  board's own aging pill (`AGING_DAYS` in `js/board.js`) is a single flat 14 —
  these are deliberately per-column and can be stricter.
- `release_soon_days` (14) — a release this near makes any DoD gap a real risk.
- `milestone_soon_days` (7) — how far ahead `ProjectDates` milestones count as
  upcoming.

Definition-of-Done gaps are evaluated with `config/dod.php` — the *same* rules
`api/projects.php` enforces on a move — so "missing" here is exactly what would
block the card, not a second opinion.

---

## The registry tools (2026-10-17)

The registry (docs/Registry_Spec.md §8) is the list of names every skill must use: brands, channels, platforms, product types, seasons (date ranges) and holidays (dates). These tools run the same functions as the token feed (`lib/registry-feed.php`):

| Tool | Access | Answers |
|---|---|---|
| `get_registry` | read | Everything: umbrella, brands, channels (front door, lifecycle, aliases, accounts), platforms, product types (DoD profile, spine, engine, defaults), seasons with ranges and holidays, giveaways of the next 120 days, giveaway entry-action rules. `app` resolves names for one consumer. |
| `resolve_names` | read | One call for every name a skill is about to write: `exact` / `alias` / `legacy` / `suggest` / `unknown` per item. Unknown means stop and ask. |
| `get_product_readiness` | read | What a product still needs before marketing (channel, type, anchor date, price, hook, audience, front door, a platform, season dates), plus anchor date, spine, platforms, phases, season. |
| `get_seasons` | read | Season ranges for a year (or the next N days), with peak, listing window and holidays. |
| `get_events` / `get_giveaways` | read | Events and giveaways in a window; `needs_plan` / `needs_copy` filters. |
| `get_giveaway_stats` | read | Each giveaway's status plus its entry-page statistics from frenikadevon.com: visits, unique visitors, entries, new subscribers, entry rate, by source and by day. `giveaway` (slug or id) for one, else a `from` / `to` window. `statistics.available` false + `reason` when frenikadevon could not be asked. |
| `get_upcoming_dates` | read | One sorted list of the next N days: seasons, holidays, events, releases, phases, price changes, giveaway dates, evergreen pushes. |
| `get_registry_health` | read | The Health warnings, each with a fix. |
| `set_season_range` / `set_holiday_date` | **write** (`tracker:write`) | Enter or clear one year's range/date; `dry_run`; returns previous, new and the undo call. Logged with actor `AI`. |
| `add_event` | **write** | Add a pop-up / market / live event Frenika confirmed; a booked one gets its §11 Priorities tasks at once. `dry_run`. |
| `mark_event_copy_drafted` | **write** | Record that the event's posts were sent as `post_drafts` (clears it from `get_events(needs_plan)`). |
| `add_giveaway` | **write** | Create a giveaway Frenika APPROVED: names resolved, dormant channels and a missing MailerLite group refused, share link made from `entry_url`, §11a tasks created. Returns warnings and `undo` (= `set_giveaway_status` cancelled). `dry_run`. |
| `set_giveaway_status` | **write** | planned → live → drawn → delivered, any → cancelled (lists the open tasks), cancelled → planned; `copy_drafted`. Returns previous and `undo`. |
| `get_campaign` | read | The seasonal campaign a product belongs to (by `project`, or `product_line` + `season` + `launch_date`): its name, the products in it and its open shared tasks, so a skill plans a timeline that JOINS them (`campaign_kind` / `campaign_step` / `campaign_window` on each item; docs/Campaigns_Plan.md). Needs sql/071. |

After deploying, **remove and re-add the connector in claude.ai** (and restart Claude Desktop / Code) so the new tool list is picked up.

## The Idea Board tools (2026-12-12)

The Idea Board (`ideas.php`, table `Ideas`, sql/075) holds ideas of any kind before they are projects. `lib/ideas.php` is the one writer, used by the page and these tools:

| Tool | Access | Does |
|---|---|---|
| `get_ideas` | read | Ideas newest first, with counts per stage. Filter by `stage`, `category` or `search`; used ideas only with `include_used` (or `stage: "used"`). |
| `add_ideas` | **write** (`tracker:write`) | 1 to 25 ideas: `title` and `category` (product, marketing, business, app, other) required; `notes`, `stage`, and for product ideas `product_type`, `product_line`, `season`. Registry names are checked (an unknown one is refused with a suggestion) and a title already on the board is not added again. Each idea has its own result. `dry_run`. |
| `update_idea` | **write** | Changes only the fields passed, by idea id or title; `"none"` clears notes, type, line or season. Returns the previous values and the `undo` call. `dry_run`. |

Creating the project, marking an idea used, putting it back and deleting it are buttons on the page, never tools.

## Deploying

### 1. Run the migrations

`sql/032_release_history_changed_by.sql`, `sql/033_price_history_changed_by.sql`
and `sql/034_status_history_changed_by.sql` add `changedBy` to the three history
tables, so a change made from a chat is distinguishable from one made on the
form. They are pure `ALTER … ADD COLUMN … DEFAULT 'admin'` — every existing row
predates the write tools, so the default backfills them correctly with no
`UPDATE` pass.

**The write tools work before these have run** — `lib/project-write.php` probes
for the column and omits it when it's missing, rather than failing a history
insert over a bookkeeping field. Deploys here are files first and SQL second, so
that window is real; the writes just aren't attributable until the SQL lands.

Then, if it hasn't been run already: `sql/014_oauth.sql` against `dbs15601515`. It creates `OAuthClients`,
`OAuthCodes`, `OAuthTokens` — self-contained, no foreign keys into `Projects`.
Only the claude.ai web connector uses them; Claude Code / Desktop never touch
them.

Unlike the Metrics app, the tables are **not** created on demand: on shared
MySQL the app user may not hold `CREATE` rights, so this is a normal one-time
migration like every other file in `sql/`.

### 2. Set a fresh bridge token

`config/mcp.php` ships with a generated token. Rotate it with:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Also confirm `base_url` matches the real origin — `https://projects.frenikadevon.com`.
Pinning it means a spoofed `Host` header can't shift the issuer the OAuth
metadata advertises.

`config/mcp.php` is gitignored (it holds the token) and denied web access by the
new `config/.htaccess`.

### 3. Upload

`mcp.php` now uses most of `lib/`, so upload `lib/` and `config/` whole (never the
local `config/db.php`) rather than picking files:

```
.htaccess          (MERGED — re-injects Authorization + routes /.well-known/; REQUIRED)
mcp.php
oauth.php
api/projects.php   (now calls the shared write path — upload it WITH lib/project-write.php)
lib/               (the whole folder)
config/            (mcp.php, .htaccess and the tracked files; NOT db.php)
vendor/            (the MCP SDK — with its .htaccess)
```

`api/projects.php` and `lib/project-write.php` go up **together**: the WIP limit,
`inProgressCount()` and the history inserts moved out of the endpoint into the
library, so the old endpoint with the new library (or vice versa) is a fatal
error on every save.

`vendor/` is committed to the repo because there's no Composer on the dev
machine and deploys are manual uploads. To rebuild it instead:
`composer require logiscape/mcp-sdk-php`.

**The root `.htaccess` changes are not optional.** Three things matter:

- Apache on shared hosting **strips `Authorization`** before PHP sees it, so the
  bearer token never arrives and every request 401s with a perfectly correct
  config. `SetEnvIf` + `mod_rewrite` re-inject it; `mcp.php` reads
  `REDIRECT_HTTP_AUTHORIZATION` too, because mod_rewrite lands it there.
- `Options -MultiViews` — without it Apache content-negotiates the extensionless
  `/.well-known/…` paths and answers `300` instead of reaching the rewrite.
- The two `/.well-known/` rules must stay **above the SPA fallback**, or the
  fallback swallows them into `index.php`.

### 4. Verify

```bash
curl -i https://projects.frenikadevon.com/mcp.php
```

Expect `401` with a `WWW-Authenticate: Bearer …` header and an
`auth_sources_seen` object — that object is the diagnostic: it reports *which*
auth sources arrived (never their values), so you can tell "the host ate the
header" apart from "the token is wrong".

```bash
curl -s https://projects.frenikadevon.com/.well-known/oauth-protected-resource
```

Expect JSON naming `.../mcp.php` as the resource. A `300`, a `404`, or the
tracker's HTML means the `.htaccess` merge didn't take.

---

## Connecting

Two auth styles are accepted side by side, because Claude's surfaces differ.

### claude.ai (web) — OAuth

Settings → Connectors → **Add custom connector**, URL:

```
https://projects.frenikadevon.com/mcp.php
```

Leave the OAuth Client ID/Secret fields **blank** — the server implements
Dynamic Client Registration (RFC 7591), so Claude registers itself. Press
Connect and an approval screen appears, styled like the app: sign in with the
**app password** (the one set under Diagnostics > Password) and press Allow. There is no second
credential to remember, and the connector never sees the password.

The approval screen carries a checkbox — **"Also allow it to make
changes"**, ticked by default — which is what grants `tracker:write` alongside
`tracker:read`. Untick it to connect read-only.

Access tokens last 1 hour and refresh silently for 30 days.

**Connections approved before the write tools existed stay read-only**, because
their tokens stored `tracker:read` and nothing else. That is deliberate: they
were approved on a screen that promised nothing would change. A write tool then
answers with "reconnect to grant write access" rather than a blank 403, so the
fix is one visible step — remove the connector and add it again.

### Claude Code

```bash
claude mcp add --transport http project-tracker https://projects.frenikadevon.com/mcp.php --header "Authorization: Bearer YOUR_BRIDGE_TOKEN"
```

Check with `/mcp`. `claude mcp add` saves the config without validating the
credential, so a bad token shows up there as `failed` with the HTTP status, not
at add time.

The bridge token can't be asked anything at connect time, so what it may do is
set in `config/mcp.php` instead: `'bridge_scopes' => ['tracker:read',
'tracker:write']`. Drop `tracker:write` from that list to make Claude Code and
Desktop read-only without rotating the token or touching any code.

### Claude Desktop

```json
{
  "mcpServers": {
    "project-tracker": {
      "type": "streamable-http",
      "url": "https://projects.frenikadevon.com/mcp.php",
      "headers": { "Authorization": "Bearer YOUR_BRIDGE_TOKEN" }
    }
  }
}
```

---

## Security notes

- Codes, access tokens, refresh tokens and client secrets are stored **only as
  SHA-256 hashes** — a stolen database copy can't be replayed against `mcp.php`.
- PKCE (S256) is **required**; redirect URIs are matched **exactly**, never by
  prefix, and only `https` (or `http` on localhost) is accepted.
- The approval screen refuses to bounce errors to an unverified `redirect_uri` —
  it renders the error in place instead, which is what stops it being an open
  redirect.
- Authorization codes are single-use and deleted on read even when the request
  races; refresh tokens are rotated on every use.
- Expired codes and tokens are swept opportunistically on each `oauth.php` hit —
  no cron needed.
- **Write access is a separate, visible grant.** Reading needs `tracker:read`;
  the write tools need `tracker:write` on top, granted by a checkbox on
  the approval screen (web) or by `bridge_scopes` in `config/mcp.php` (Claude
  Code / Desktop). A read-only connection is refused by name, not silently.
- **What write access is NOT.** Even a fully-granted connection can only change
  what a write tool covers: release dates, a card's column, the blocked flag,
  season and holiday dates, events, giveaways, and ideas. It can't edit a
  project's other fields, toggle a to-do, delete anything, or create a project. The
  gate a board drag runs still applies, so it cannot push a card into Review
  that isn't ready.

## Known gap

The connector doesn't check the Puzzle Vault or the Puzzle Desk when it grades a
project, so `get_at_risk_projects` can miss those two Definition-of-Done rows. A
`move_status` call does check them.

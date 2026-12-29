# Etsy revenue on the project form

> **Switched off since September 19, 2026** (`SHOW_PROJECT_REVENUE = false` in `js/project-form.js`): asking
> Metrics on every form load was timing out the shared host. Read a product's revenue in the Metrics app.
> Everything below still works if the switch is turned back on.

What a product has actually earned, shown directly under its price history.

```
PRICE HISTORY
$5.00 → $6.00                                    Aug 10, 2026, 11:00 AM

ETSY REVENUE
$184.50   31 sold, all time
This month (2026-08)                                    $42.00 · 7 sold
Sold on                        11 days, Aug 15, 2026 – Aug 28, 2026
```

---

## Why this exists

Price history answered "what have we charged?" and stopped there. "What did that bring in?" lived
in the Metrics dashboard, keyed by a project id that came from this app in the first place — so the
number existed, it was just two apps away from the page where you edit the product.

Putting it under Price History is the point: **"what we charge" and "what that has brought in" are
the same question asked twice**, and a launch retro reads them together.

---

## The return leg

The tracker and Metrics already talked, in one direction. This closes the loop.

```
        ┌───────────────────────── Project Tracker ─────────────────────────┐
        │                                                                   │
        │  api/released-projects.php  ──────────────────────────┐           │
        │    (which products exist, and when they launched)     │           │
        │                                                        ▼          │
        │                                       Metrics  lib/projects_feed.php
        │                                       caches them in `tracked_projects`,
        │                                       fills the Etsy entry-form dropdown
        │                                                        │          │
        │                                       a day is entered per product│
        │                                       → etsy_project_daily        │
        │                                         (project_ref = projectID) │
        │                                                        │          │
        │  api/project-revenue.php  ◄────────────────────────────┘          │
        │    "what has project 12 earned?"                                  │
        └───────────────────────────────────────────────────────────────────┘
```

**`project_ref` IS `Projects.projectID`.** The id traveled to Metrics through the product feed, so
neither side maintains a mapping table and neither can drift out of step with the other.

---

## The Metrics endpoint

```
GET /api.php?action=project_revenue&project_ref=12[&month=YYYY-MM]
X-Api-Token: <api_token>
```

```json
{ "ok": true, "currency": "USD", "project_ref": 12, "has_lines": true,
  "sales": 31, "revenue": 184.50,
  "month": "2026-08", "month_sales": 7, "month_revenue": 42.00,
  "first_day": "2026-08-15", "last_day": "2026-08-28", "days": 11, "name": "…" }
```

Backed by `etsy_project_summary()` in `Metrics/lib/etsy_projects.php` — one aggregate over one
project's rows, deliberately **not** `etsy_project_totals()` filtered in PHP (that reads every line
in the table and runs a second query per project, which is right for the dashboard's whole-shop
table and wasteful for one id).

Gated by **`api_token`**, the machine-read token, like every other read there. The write-only
`ingest_token` does not work on it.

`month` defaults to today in the **configured timezone**, never UTC — both apps run
`America/Chicago`, and a UTC "this month" reports the wrong month for the last few hours of every
month.

**503, not zeros**, when `db/019_etsy_project_daily.sql` hasn't been applied. That app deploys
files first and SQL second often enough for it to matter, and a panel reading `$0.00` because a
table is missing is a lie.

---

## The tracker endpoint

```
GET /api/project-revenue.php?projectId=12
```

**Always answers 200 when the project exists.** This decorates a form somebody is already using, so
a Metrics outage, a missing `config/integrations.php`, a token mismatch or an unapplied migration
each come back as `available: false` with a `reason` the panel prints — never an error the form has
to treat as a bug. The only hard failures are a missing `projectId` and an unknown project, which
are caller mistakes rather than things to degrade around.

It short-circuits **before** calling Metrics when the project has no Etsy release date: a product
that has never been on Etsy cannot have Etsy revenue, which is the same rule
`api/released-projects.php` applies in the other direction. Saying *"not released on Etsy yet"*
beats `$0.00`, which next to a card still in Backlog reads like a flop.

Four things the panel distinguishes, all of which would otherwise be one blank number:

| | Shown |
|---|---|
| Sales exist | the total, units, this month, and the day range |
| Released, nothing sold | `$0.00` **and** "No Etsy sales recorded for this product yet" |
| Not released | "Not available — not released on Etsy yet" |
| Metrics unreachable / misconfigured | "Not available — " + the actual reason |

No caching, deliberately: yesterday's number shown as today's is worse than a one-second wait. The
call is bounded by `METRICS_API_TIMEOUT` (4s) — short, unlike `FRENIKADEVON_TIMEOUT`, because this
runs on **every** project-form load and a slow Metrics must not become a slow form.

---

## The shared secret

`METRICS_API_TOKEN` in the tracker's (gitignored) `config/integrations.php` must equal `api_token`
in `Metrics/config/config.php`. On a mismatch the panel says so in as many words — *"the Metrics
app rejected the API token (401) — METRICS_API_TOKEN and its api_token have drifted apart"* —
rather than reporting no revenue.

It is deliberately **not** the same credential as `METRICS_FEED_TOKEN` beside it: that one guards
what Metrics may read from us, this one is what we send to Metrics, and rotating one must not
silently break the other.

Note `api_token` is broader than strictly needed — it also unlocks Metrics' full snapshot. Reused
rather than minted narrower because this app already holds Metrics' feed token, so a leak here
doesn't widen the blast radius much, and a fifth shared secret to keep in step across two manual
deploys is a real cost.

---

## Files

| File | Role |
|---|---|
| `Metrics/lib/etsy_projects.php` | `etsy_project_summary()` — the per-project aggregate |
| `Metrics/api.php` | `action=project_revenue` |
| `config/integrations.php` | `METRICS_API`, `METRICS_API_TOKEN`, `METRICS_API_TIMEOUT` (gitignored) |
| `api/project-revenue.php` | The tracker's call, and every reason it might have no answer |
| `project-form.php` / `js/project-form.js` | `#projectRevenue`, `loadProjectRevenue()`, `renderRevenue()` |

**No migration on either side.** `etsy_project_daily` already exists
(`Metrics/db/019_etsy_project_daily.sql`).

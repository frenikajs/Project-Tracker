# Landing pages, UTM links, and campaign traffic

How a project gets a landing page, its campaign links, and click data — across three apps.

---

## Why this exists

The launch playbook builds UTM links by hand at **T-16** ("one tagged link per channel … Save them
in a table"), and the timeline is blunt about the consequence of skipping it:

> This cannot be done retroactively. Skip it and "best post by clicks" is permanently unavailable
> in your retro.

Before this, three manual steps sat between "a puzzle is ready" and "I can measure the launch":
build the page by hand in `landing-admin.php`, copy its URL back into the project, and assemble
fourteen links in a spreadsheet. Nothing recorded a visit, so even with the links there was no
click data to read at T+14.

Now: upload the Landing Page JSON the `puzzle` / `mysterygame` / `onlinemystery` skills already
generate, and the page, the URL, and the links all exist. Tagged visits report themselves.

---

## The chain

```
project-form.php  ──upload JSON──▶  api/landing-page.php
  (Project Tracker)                    │ POST + shared token (cURL, 10s)
                                       ▼
                            frenikadevon/landing-api.php
                              writes games/<slug>.json + <slug>.php stub
                                       │ returns { ok, url }
                                       ▼
                        Projects.landingPage = url;  ProjectUtmLinks generated

visitor ─?utm_source=…─▶ /<slug>  →  mystery-landing.php
                                       │ lib/metrics-beacon.php
                                       │ (deferred to shutdown, 2s, silent)
                                       ▼
                            Metrics api.php?action=landing_event
                              INSERT INTO landing_events
                                       │
                                       ▼
                            Metrics entry.php — read-only day breakdown
```

Every hop is one-directional. The tracker never hears from Metrics; Metrics never calls anything.

The tracker→frenikadevon call uses the same pattern as `api/content-sync.php` (cURL +
`X-Api-Token`, token server-side only). It differs from every other cross-app call in this app in
one way: **it is not best-effort.** The Puzzles/Priorities/Content syncs swallow a failure into a
toast warning so an import still succeeds; here a failure is reported and nothing is written.

---

## Using it

**Create Landing Page** sits under the **Landing Page** field on the project form; **Create UTM Links** and the
links sit in **Project Links & Details**. Importing a bundle that carries the Landing Page JSON creates the page
too. Exactly one button shows at
a time:

| Project state | What you see |
|---|---|
| Not saved yet | **Create Landing Page**, disabled — "Save the project first." The page URL comes from the saved slug. |
| Saved, no landing page | **Create Landing Page** |
| Landing page, no links | **Create UTM Links** |
| Landing page + links | Neither button — just the links panel, with **Regenerate** |

**Create Landing Page** opens a dialog: upload the `.json` or paste it. Malformed JSON is caught in
the browser before any network call. On success the URL fills in, the campaign links appear, the
Definition-of-Done checklist ticks "Landing page", and a toast confirms.

Each link has its own **Copy** button. Copy the one for the channel you're posting to.

**Regenerate** rebuilds every link from the current landing-page URL — use it if the URL changes,
or after giving another platform a UTM source in the registry. It updates in place; it never duplicates.

### The picture on the page

A project's landing page always shows the project's **product image** (2026-12-29):

- The `square` cut is drawn in the hero; the `share` cut (1200 x 630) is the link preview.
- It wins over the JSON's `heroArt` / `heroImage`, so landing-admin edits and re-imports can't
  bring an older picture back. With no project image, the page uses the JSON's own artwork.
- It is sent when the page is created, when an image (or one crop) is uploaded, when the image is
  removed (the page goes back to its own artwork), and on every Save. A Save sends only two sha1s;
  the pictures follow when frenikadevon answers `needed`. So a page made earlier is corrected by
  the project's next Save.
- The page is found from the **Landing Page address**, so a changed project slug doesn't lose it.
- Here: `lib/landing-image.php`, `api/landing-image.php`. There: `landing-api.php`
  (`projectImages`), files `images/project-<slug>-hero.jpg` and `-share.jpg`,
  `project_landing_image()` in `landing-styles.php`.
- **Upload frenikadevon's files with this app's.** Until then a Save says the copy there is older.

### The channels

The registry's active platforms with a **UTM source** (Registry > Platforms & Accounts; `utmChannels()` in
`config/utm.php`). To add one, fill in a platform's UTM source and medium, then press **Regenerate**. The
list below is what the registry starts with, and the fallback when it isn't set up.

| Channel (`utm_source`) | `utm_medium` |
|---|---|
| tiktok, instagram, facebook, threads, pinterest | `social` |
| email | `email` |
| blog | `referral` |
| purchase | `product` — a link placed inside a product somebody already bought |

`utm_campaign` is the project's **slug** — already lowercase-hyphenated and unique, and it works for
any project type (a project with no slug falls back to `project-<id>`).

Email and blog deliberately don't use `medium=social`, even though the playbook's base string writes
one medium for everything: they aren't social traffic, and lumping them in makes "best social
channel" wrong at retro time.

> **Scope note.** The playbook's T-16 task builds 14 links — 7 channels × (Etsy listing + Patreon).
> This builds the ones that point at the **landing page**. For a link straight to a store, use the
> pretty links (`/go/etsy/<slug>`, [pretty-links.md](pretty-links.md)); add `?utm_source=…` yourself if you need a tag.

---

## Reading the numbers

A visit is recorded **only** when the URL carries `utm_source`. Someone typing the address, a
crawler, or a plain share link is not a campaign click and isn't counted.

Each day's traffic shows read-only at the bottom of the Metrics entry form
(`entry.php?date=YYYY-MM-DD`) — one block per landing page, with source / medium / campaign
beneath, ordered most-visited first. The same numbers come back as JSON from
`GET metrics.frenikadevon.com/api.php?action=landing_day&date=…`.

**Unique-visitor counts do not add up.** They're `COUNT(DISTINCT visitor_hash)` computed separately
at each level, so per-source uniques don't sum to the page total and page totals don't sum to the
day. One person clicking a TikTok link and then an email link is 2 visits, 2 source-uniques, and 1
unique visitor for the day.

---

## Configuration

Three files hold secrets; **none is in version control**, and all three must be uploaded by hand.

| App | File | Holds |
|---|---|---|
| Project Tracker | `config/integrations.php` | `FRENIKADEVON_LANDING_API`, `FRENIKADEVON_LANDING_TOKEN`, `FRENIKADEVON_TIMEOUT` |
| frenikadevon | `integrations_config.php` | `LANDING_API_TOKEN`, `SITE_BASE_URL`, `METRICS_INGEST_URL`, `METRICS_INGEST_TOKEN`, `METRICS_VISITOR_SALT` |
| Metrics | `config/config.php` | `ingest_token` |

**Two shared secrets must match, or the chain breaks silently at that hop:**

- `FRENIKADEVON_LANDING_TOKEN` (tracker) **=** `LANDING_API_TOKEN` (frenikadevon)
- `METRICS_INGEST_TOKEN` (frenikadevon) **=** `ingest_token` (Metrics)

Generate any of them with:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

`METRICS_VISITOR_SALT` is not shared — it stays on frenikadevon and never reaches Metrics. That's
what makes `visitor_hash` un-reversible by anyone holding `metrics.sqlite`.

**Metrics' `ingest_token` is separate from its `api_token` on purpose.** The beacon's copy sits in a
config file on a public web server; if it leaked it must not also unlock the revenue snapshot. It
permits recording one visit and nothing else.

---

## Deploying

1. **Migrations, hand-run** as usual:
   - Tracker MySQL: `sql/015_landing_utm.sql`
   - Metrics SQLite:
     ```bash
     php -r "$p=new PDO('sqlite:db/metrics.sqlite'); $p->exec(file_get_contents('db/016_landing_events.sql'));"
     ```
     Safe to re-run. Until it's applied, incoming visits are lost — apply it *before* the beacon
     goes live.
2. **Upload** the changed files in all three apps, plus the three config files above.
3. **Smoke-test** end to end: create a page from a project, open one of its UTM links, then check
   that day in `entry.php`.

---

## Failure behavior (all deliberate)

| What breaks | What happens |
|---|---|
| frenikadevon unreachable | Create Landing Page reports it. **Nothing** is written to the tracker — no half-created project. |
| Page created, but the tracker's write fails | The error names the live URL so you can paste it in by hand, and so you don't create it twice. |
| `config/integrations.php` missing | The endpoint says exactly that, rather than failing obscurely. |
| Metrics down | Landing pages are **unaffected**. The beacon runs after the response is delivered (verified: time-to-first-byte stayed under 20ms with Metrics stopped). You lose those data points; visitors notice nothing. |
| Slug already has a page | `409` — the API refuses to clobber an existing `games/<slug>.json`, and never overwrites a hand-written `<slug>.php`. |
| Project already has a landing page | `409`. Clear the field **and save**, then try again — the check is against the stored value. |

---

## See also

- `docs/ABOUT_ProjectTracker.md` — this app in full
- frenikadevon `docs/ABOUT_FrenikaDevon.md` §6.4 (inbound API) and §6.5 (the beacon)
- frenikadevon `docs/landing-page-json-guide.md` — the JSON schema you upload
- Metrics `docs/API.md` — `landing_event` and `landing_day`
- Metrics `docs/DATA_MODEL.md` — the `landing_events` table

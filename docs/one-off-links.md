# One-off links

A short link for a URL that belongs to no project — a supplier page, a tutorial, an affiliate URL,
a form — plus a tagged variant per platform so the click is counted in Metrics.

```
https://frenikadevon.com/go/patreon
https://frenikadevon.com/go/patreon?utm_source=pinterest&utm_medium=social&utm_campaign=patreon
```

**One segment, no channel** — that is the shape that says which kind of link it is. `/go/patreon` is
*my Patreon page*; `/go/patreon/<slug>` is *that product's Patreon listing*. Different depths, so
the two coexist and a one-off link may safely be named after a channel. `/go/link/<slug>` resolves
to the same row and keeps working — it is the two-segment spelling the redirector maps this to
internally.

---

## Why it exists

The pretty-link machinery (`docs/pretty-links.md`) already turns a long, junk-laden URL into
something printable — but only for a **product**, and only through a project's Etsy or Patreon
listing field. Plenty of links worth shortening have no project behind them and never will, and
inventing a project to hang one on would put a phantom card on the board.

The second half is the tag. A link to somebody else's site is a click we otherwise never see: their
analytics record it, ours cannot. The redirect is the one moment the click passes through a server
we own, so it is the only place it can be counted at all.

---

## The chain

```
links.php  ──paste "Name | URL"──▶  api/links.php
                                       │ slug from the name, INSERT INTO Links
                                       ▼
                          the short links land on the clipboard
                                       │
                  posted in a caption / bio / email
                                       ▼
visitor clicks  https://frenikadevon.com/go/patreon?utm_source=pinterest
                                       │
                     frenikadevon: go.php → listing-redirect.php
                       (one segment = channel `link`)
                          │                          │
                          │ lib/metrics-beacon.php   │ GET + shared token (4s)
                          ▼                          ▼
        Metrics api.php?action=landing_event   api/listing-link.php
          INSERT INTO landing_events             SELECT url FROM Links
          (slug = patreon)                            │
                                                      ▼
                                       302 → the real destination,
                                          our utm parameters merged in
```

**frenikadevon.com barely had to be taught about this.** `link` is a channel exactly like `etsy` and
`patreon` as far as `listing-redirect.php` is concerned; the tracker decides what it means. Two
small changes to that site: `go.php` learns that a **one-segment** path is a one-off link, and
`listing-redirect.php` fires the beacon that was already there reporting landing-page visits.

---

## Using it

**Links** in the grid header, or `links.php`.

Paste into the box, one per line:

```
Summer Sale | https://www.etsy.com/listing/1234567890/…?ref=hp_rv-1
Printer Paper	https://www.amazon.com/dp/B0123456
https://www.etsy.com/listing/999/hollow-lantern-inn/
```

A tab separates as well as a `|`, so a paste out of a spreadsheet lands correctly. A line that is
**only a URL** is accepted and named after where it points (`etsy hollow lantern inn`) — refusing
it would be a worse answer than a name you can edit. **Add & Copy** stores them and puts the short
links straight on the clipboard, one per line. Ctrl/Cmd+Enter does the same thing.

Bad lines are reported by line number and the good ones still land: nine links out of ten should
not be held up by the tenth.

### Worked example — the Patreon page

The first one, and the reason the short shape exists. Paste:

```
Patreon | https://patreon.com/SimplyCreativePuzzles?utm_medium=unknown&utm_source=join_link&utm_campaign=creatorshare_creator&utm_content=copyLink
```

The name gives the slug, so the link is **`https://frenikadevon.com/go/patreon`** — and posting the
Pinterest variant sends someone to

```
https://patreon.com/SimplyCreativePuzzles?utm_content=copyLink&utm_source=pinterest&utm_medium=social&utm_campaign=patreon
```

Patreon's own `join_link` / `unknown` / `creatorshare_creator` tags are **replaced** by ours, and
Metrics records the click under `patreon`.

Note what this does *not* collide with: `/go/patreon/<slug>` still resolves a product's Patreon
listing, exactly as before.

### Copy as

The **Copy as** selector governs every Copy button on the page, including the automatic copy after
adding:

| Choice | What you get |
|---|---|
| Plain link | `…/go/summer-sale` — untagged. For a bio, or print, where there is nothing to attribute. |
| A platform | The same link with that platform's `utm_source`. Post it there and the click is attributed. |

**Copy All Shown** copies every link matching the current search, in the selected platform — which
is how you get one platform's worth of links for a scheduled batch of posts.

The 🎯 on a row opens every variant (plain, plus one per platform), each with its own Copy button
and a **▦ QR code** to download, for when one link is going to several places at once or into print.

### Editing

**Renaming a link does not change its slug**, and that asymmetry is deliberate: the slug is the
half that has already been printed in captions. Changing it is still allowed — behind its own
confirmation, because every copy of the old link stops working the moment you save.

Changing the **target** re-points every copy already posted. That is the entire point of the short
link, and the one thing a raw URL in a caption can never do.

Deleting is the same trade in reverse: the link stops resolving and every posted copy becomes a
"link not found" page. There is no undo.

---

## The platforms

The same list as a project's campaign links, from `config/utm.php` — **adding one is a config
edit, not a migration**, and it takes effect on every existing link the moment the file is saved.

| `utm_source` | `utm_medium` |
|---|---|
| tiktok, instagram, facebook, threads, pinterest | `social` |
| email | `email` |
| blog | `referral` |
| purchase | `product` — a link placed inside a product somebody already bought |

`utm_campaign` is the link's **slug**.

**The tagged links are derived, never stored** — the one real difference from `ProjectUtmLinks`. A
project's campaign links are stored because their base (the landing-page URL) is a value somebody
typed and can change. A one-off link's base is its own short URL, built from the slug, and its
campaign *is* the slug: the same URLs fall out of the same slug every time. A table of them could
only ever disagree with `linkUtmUrls()`, and adding a platform would then need a regenerate pass
over every link.

**The tag rides on the short link, not on the destination.** Appending it to `/go/<slug>` gets it
counted here on the way past, and the redirector merges it onto the target before redirecting — so
the destination still receives it. Tagging the destination directly would do only the second half.

**It is a merge, and ours win.** Plenty of targets arrive pre-tagged: a Patreon share link carries
`utm_source=join_link&utm_medium=unknown&utm_campaign=creatorshare_creator` of its own. Appending
would send `utm_source` twice and leave the destination to pick one. `listing-redirect.php` replaces
a same-named parameter and keeps everything else byte for byte — Etsy's `ref`, a `click_key`, a
`share_time`, and any `utm_content` we are not setting ourselves.

An **untagged** short link is still a verbatim pass-through: `/go/patreon` redirects to exactly what
is stored, pre-existing parameters and all.

---

## Reading the numbers in Metrics

A one-off link's clicks arrive through the **same beacon and the same table** as landing-page
visits (`landing_events`), so they show up in the same place: the read-only block at the bottom of
the Metrics entry form, and `GET api.php?action=landing_day&date=…`.

**It shows as the slug** — `summer-sale` — with source / medium / campaign beneath. There is no
project name to show and none is wanted: a one-off link is its own campaign.

A click is recorded **only** when the URL carries `utm_source`. A plain short link redirects and
counts nothing, which is why the platform selector exists.

> **Keep link slugs distinct from landing-page slugs.** Both report under `slug`, so a link named
> after an existing landing page would merge with it in the day breakdown. Nothing enforces this —
> the two live in different databases on different servers.

**Only the `link` channel beacons.** `/go/etsy/<slug>` and `/go/patreon/<slug>` deliberately do
not: those resolve to a project that already has a landing page reporting its own visits, and
counting them under the same slug would double-count it.

---

## The two halves

### In this repo (the tracker)

| File | Role |
|---|---|
| `sql/027_links.sql` | The `Links` table. **Run it — nothing else works until you do.** |
| `config/pretty-links.php` | `STANDALONE_LINK_CHANNEL` + `standaloneLinkFor()`. |
| `lib/links.php` | Slugs, the paste parser, and `linkUtmUrls()`. |
| `api/links.php` | Session-authed CRUD, for the page. |
| `api/listing-link.php` | The `link` branch — token-authed, called by the redirector on every click. |
| `links.php` / `js/links.js` | The page. |

### On frenikadevon.com (upload by hand)

| File | Role |
|---|---|
| `docs/pretty-links/go.php` | **Re-upload — required.** Teaches it the one-segment shape. Without it `/go/<slug>` 404s (`/go/link/<slug>` still works). |
| `docs/pretty-links/listing-redirect.php` | **Re-upload.** Fires the Metrics beacon on a `link` click, and merges rather than appends query parameters. |
| `lib/metrics-beacon.php` | Unchanged, and already there. |

Still **no `.htaccess` change**: MultiViews maps `/go/anything` to `go.php` before mod_rewrite runs,
one segment or two. That is the rule that must not be touched on that site — an unguarded
`RewriteRule` there 500s every request, static files included.

### Nothing changes in Metrics

`landing_event` accepts any slug, and `entry.php` groups by it. No migration, no config, no new
token: the beacon's `METRICS_INGEST_TOKEN` is the one already in `integrations_config.php`.

---

## Deploying

1. Run `sql/027_links.sql` against the tracker's database.
2. Upload `sql/027_links.sql`, `config/pretty-links.php`, `lib/links.php`, `lib/schema.php`,
   `api/links.php`, `api/listing-link.php`, `links.php`, `js/links.js`, `css/styles.css`,
   `index.php`.
3. Upload `docs/pretty-links/go.php` **and** `docs/pretty-links/listing-redirect.php` to
   **frenikadevon.com's document root**, under those names. `go.php` is what makes the short
   `/go/<slug>` form resolve at all; `listing-redirect.php` is what counts the click.
4. Check it end to end:

```bash
curl -sI "https://frenikadevon.com/go/<a-slug-you-just-made>" | head -3
```

Expect `HTTP/1.1 302` and a `Location:` header holding the target. A 404 page means the tracker
said no — `LINK_FEED_TOKEN` in `config/integrations.php` is the usual reason, and it is the same
token the Etsy and Patreon links already use.

---

## See also

- `docs/pretty-links.md` — the redirector these ride on, and why `/go` needs no `.htaccess` rule.
- `docs/landing-page-automation.md` — the beacon, its tokens, and how `landing_events` is read.

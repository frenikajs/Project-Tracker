# Pretty listing links

A short, slug-shaped link that redirects to a product's real Etsy, Patreon or Shopify listing.

```
https://frenikadevon.com/go/etsy/the-code-isnt-4837
https://frenikadevon.com/go/patreon/the-code-isnt-4837
https://frenikadevon.com/go/shopify/the-code-isnt-4837
```

---

## Why this exists

The URL Etsy and Patreon hand you when you press **Share** is the listing plus a pile of session
junk — `?ref=hp_rv-1`, `click_key`, `share_time`, creator parameters. It works, but it is
unreadable in a caption, it is too long for a bio, and it leaks a browsing session into a public
post.

The fix has to be a redirect, not a rewrite: **Etsy and Patreon will not serve a vanity path on
their own domains.** So the pretty link lives on `frenikadevon.com` — a domain that is already
serving `/<slug>` landing pages — and 302s to the real listing.

The redirect target is the URL stored on the project, **verbatim**. Every tracking parameter the
real link carries still travels with it. The pretty link behaves exactly like the long one; it just
doesn't look like it.

---

## The chain

```
                    ┌── Project Tracker ──────────────────────────┐
project-form.php    │  Etsy Listing    [ https://…?ref=… ]   📋   │
  (or the grid's    │  Patreon Listing [ https://…          ]   📋 │
   summary panel)   └─────────────────────────────────────────────┘
                                  │ 📋 copies the PRETTY link
                                  ▼
                    https://frenikadevon.com/go/etsy/<slug>
                                  │
visitor clicks it  ───────────────┤
                                  ▼
                    frenikadevon/.htaccess  →  go.php?channel=etsy&slug=…
                                  │ GET + shared token (cURL, 4s)
                                  ▼
              projects.frenikadevon.com/api/listing-link.php
                    SELECT Details.listing WHERE Projects.slug = ?
                                  │ { ok, url }
                                  ▼
                         302 → the real Etsy listing
```

**The lookup happens on every click, on purpose.** Fixing a wrong listing URL on the project form
has to fix every pretty link already printed in a caption — a copy pushed to frenikadevon on save
could not do that. The cost is one indexed query on the redirect path, bounded by a 4-second
timeout; a failure shows a plain "link not found" page rather than hanging or redirecting somewhere
wrong.

`302`, never `301`: a relisted Etsy product gets a new listing ID, and a `301` would be cached in
every browser that already followed the old one, permanently.

---

## The two halves

### In this repo (the tracker)

| File | Role |
|---|---|
| `config/pretty-links.php` | `PRETTY_LINK_BASE` and the channel list. **Adding a channel is a config edit plus a migration for its column** — nothing else. |
| `api/listing-link.php` | `GET ?slug=&channel=` → the real URL. Token-authed, read-only. |
| `sql/021_patreon_listing.sql` | Adds `Details.patreonListing`. |
| `config/integrations.php` | `LINK_FEED_TOKEN` — **gitignored, upload by hand.** |
| `project-form.php` / `js/project-form.js` | The two fields and their 📋 buttons. |
| `index.php` / `js/main.js` | The same two links in the summary panel. |

### On frenikadevon.com (upload by hand)

| File | Role |
|---|---|
| `docs/pretty-links/go.php` | → document root. The front door. MultiViews routes every `/go/...` URL here. |
| `docs/pretty-links/listing-redirect.php` | → document root, beside it. The logic. Set `LISTING_LINK_TOKEN` in it. |
| `docs/pretty-links/htaccess-snippet.txt` | **Optional.** Not needed — MultiViews does the routing. Only useful if MultiViews is ever turned off. |

`docs/` is blocked from the web by this app's own `.htaccess` (`RewriteRule ^(sql|docs|vendor)/ -
[F,L]`), so keeping the redirector here does not expose it on the tracker.

---

## Setting it up

1. Run `sql/021_patreon_listing.sql` against `dbs15601515`.
2. Upload the tracker files, including `config/integrations.php` with its new `LINK_FEED_TOKEN`.
3. Upload `go.php` **and** `listing-redirect.php` to frenikadevon's document root, and paste the
   same token into `LISTING_LINK_TOKEN` in `listing-redirect.php`.
4. **No `.htaccess` change is needed.** MultiViews maps `/go/<channel>/<slug>` to `go.php` on its
   own; `go.php` recovers the two values from the request URI. This is deliberate — it removes the
   one deployment step that has to edit a dotfile, which is easy to get wrong (see the warnings in
   `htaccess-snippet.txt` if you ever do add the rules).
5. Check it:

```bash
curl -sI "https://frenikadevon.com/go/etsy/the-code-isnt-4837" | head -3
```

A working link answers `HTTP/1.1 302` with a `Location:` header pointing at Etsy.

Check the site itself came through the edit, too — this is the check that catches a broken
`.htaccess`, because `robots.txt` never touches PHP:

```bash
curl -s -o /dev/null -w "%{http_code}
" https://frenikadevon.com/robots.txt
```

| Symptom | Cause |
|---|---|
| **500 on `robots.txt`** (or on any static file) | The `.htaccess` is malformed — an unguarded directive, or a UTF-8 BOM. **The whole site is down.** Restore the backup. |
| `200` with HTML on the pretty link | The rewrite is below the `<name>.php` rule, or MultiViews resolved it to `go.php` as PATH_INFO. |
| `404` from the redirector's own page (`charset=utf-8`) | The token, the slug, or the listing is missing — it logs which to frenikadevon's PHP error log. |
| `404` from Apache (`charset=iso-8859-1`) | The rewrite is not live — the `.htaccess` did not upload, or went to the wrong directory. |

---

## Using it

The 📋 button sits on each store's row under **eCommerce Platforms** on the project form, and next to each listing in the
grid's summary panel. It copies the pretty link, never the field's own contents — the ugly URL is
already selectable in the input, and handing out something short is the whole point.

On the form the button is **off** until the pretty link would actually resolve, because the
redirector looks the project up by its **saved** slug and reads its **saved** listing. The hint under
the field says which piece is missing:

| State | Hint |
|---|---|
| New, unsaved project | *Save the project first — the pretty link is built from its slug.* |
| Saved, no slug | *Add a slug and save — the pretty link is built from it.* |
| Saved, no listing on that channel | *Save an Etsy listing URL to get a pretty link.* |
| Listing typed but not saved | the link, plus *redirects to the SAVED listing; save to update it.* |

That last one is the case worth knowing about: the link works, it just still points where the
server thinks it points.

Appending your own parameters is supported — `/go/etsy/<slug>?utm_source=tiktok` merges them onto
the target — but the default link is bare, which is the point.

---

## Notes for later

- **The Patreon listing is owed before Done when Patreon is one of the project's eCommerce Platforms.**
  It is not part of the `isIncomplete` badge in `api/projects.php`.
- **`Details.listing` is the Etsy listing and keeps its name.** Renaming it would break every
  skill-generated `Project Data.json` (they all send `listing`) and `config/dod.php` with it.
  `api/details.php` accepts `etsyListing` as a write alias and echoes one back on read — the same
  arrangement as `etsyReleaseDate` in `sql/019`.
- **No caching in `go.php`.** Per-click freshness was the explicit trade. If click volume ever makes
  that hurt, a 5-minute file cache keyed on `channel/slug` is the obvious addition — at the cost of
  a corrected URL taking up to five minutes to take effect.
- **Every `RewriteRule` on frenikadevon lives inside `<IfModule mod_rewrite.c>`.** That is not
  decoration: an unguarded directive 500s the entire site, static files included. Landing pages
  there are per-slug `.php` stubs served by a `RewriteCond %{REQUEST_FILENAME}.php -f` rule, so
  they never compete with a `/go/` URL.
- **MultiViews is what routes these links, not mod_rewrite.** It runs in Apache's type_checker
  phase, *before* mod_rewrite's per-directory rules in fixup, so a `go.php` next to a `/go/` URL
  space wins every time. That started as the bug — it stole the request from the rewrite rule and
  handed the script no query string — and is now the mechanism: `go.php` is a thin front door that
  recovers the channel and slug from `REQUEST_URI` and requires `listing-redirect.php`. It accepts
  query parameters too, so it still works if the rewrite rules are ever added.
- Frenikadevon's own `.htaccess` warns about this in rule 2 at the top: *nothing may share a page's
  basename*. Here the collision is load-bearing rather than accidental.
- **Source-tagged product clicks ARE counted, in the Puzzle Vault (2026-11-08).** A product link
  with `?src=<tag>` (`[a-z0-9_]`, ≤ 30) — the Puzzle Desk's `card` and `card_demo` — is reported
  after the redirect to `puzzles.frenikadevon.com/go_click.php`, which keeps a per-slug, per-tag
  count for the Desk's share-card funnel. `VAULT_CLICK_TOKEN` is written by
  `php tools/desk_click_token.php` in the Vault repo. Untagged clicks are still not counted (below).
  Etsy ignores the forwarded `src`, so this counts clicks, not sales.
- **The redirector counts clicks on exactly one channel, and it is not a product one.** For `etsy`,
  `patreon` and `shopify` it still logs nothing but failures: those resolve to a project that already has a
  landing page reporting its own visits, and counting the pretty link under the same slug would
  double-count it. Campaign attribution for a product is what `ProjectUtmLinks` and the landing-page
  beacon are for (`docs/landing-page-automation.md`).
- **A ONE-SEGMENT `/go/<slug>` is a different thing entirely** — a one-off link with no project
  behind it, stored in the `Links` table and edited on `links.php`. `go.php` maps that shape to the
  `link` channel and `api/listing-link.php` resolves it against that table. **The depth is the
  distinction:** `/go/patreon` is our own Patreon page, `/go/patreon/<slug>` is a product's Patreon
  listing, and neither shadows the other. (`/go/link/<slug>` is the same lookup spelled with two
  segments, and still resolves.) Those *do* fire the Metrics beacon, because a link to somebody
  else's site has no other place a click could ever be counted. See `docs/one-off-links.md`.
- **Appended parameters are MERGED onto the target, and ours replace a same-named one.** A stored
  target is often pre-tagged — a Patreon share link carries its own `utm_source=join_link` — and
  appending would send the key twice. Everything not overridden survives byte for byte, `ref` and
  `click_key` included.

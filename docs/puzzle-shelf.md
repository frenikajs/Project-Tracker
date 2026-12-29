# The puzzle shelf

Every elimination puzzle is a card on **one** page — `frenikadevon.com/puzzles` — and the project
form puts it there.

```
Puzzle Shelf
frenikadevon.com/puzzles  🖼̸
Scheduled — it appears on the shelf on Sep 12, 2026. It still needs a thumbnail.
```

> **Three shelves on `/puzzles` (2026-11-15, 2026-11-20).** The **Puzzle Shelf** holds Elimination Puzzles; a **Puzzle Book** goes on the **Puzzle Book Shelf** (`#puzzle-books`, shelf `books`, linking to its Etsy pretty link or else its Amazon KDP / Shopify / TPT link); an **Online Puzzle** or **Combo Puzzle** goes in the **Puzzle Desk** section (`#puzzle-desk`, shelf `desk`, linking to `/go/shopify/<slug>`, no UTM links). `api/site-sync.php` publishes all three on every Save and `api/puzzle-listing.php` takes the `shelf`. Everything below describes the Puzzle Shelf; the other two follow the same rules.

---

## Why puzzles have no landing page of their own

A mystery gets a generated `/<slug>` page on frenikadevon. A puzzle doesn't: it is a printable PDF
sold on Etsy, and the whole range is browsed from a single shelf. So for the puzzle types the
project form **hides the Landing Page field entirely** and shows this row instead — a link to the
shared page, plus the state of *this* project's card on it.

The value is still stored. `api/details.php` writes `PUZZLE_LANDING_PAGE` to `Projects.landingPage`
on every save of a puzzle-typed project, so that column keeps meaning "where this product is sold
from" for every reader of it, and so the campaign links have a base URL to hang off when they are
built (which happens later — see below).

`PUZZLE_LANDING_PAGE` lives in `config/puzzle-vault.php` and is emitted to the page as
`window.PUZZLE_LANDING_PAGE`. **The client pins it into the hidden input as well as the server
writing it**, and that is load-bearing rather than belt-and-braces: in edit mode the form saves
details *first* and the project *second*, so an empty hidden input would overwrite the value the
details endpoint had just set.

---

## The match is the slug

A card carries the tracker's `Projects.slug`, and that is the only thing tying the two together.
The shelf grew a **Project slug** field for it (`landing-admin.php` → Puzzle landing page).

**Cards created before that field existed have no slug and match nothing** — which is the honest
answer, not a bug: no project claims them. The three puzzles already on the shelf need their slug
filled in by hand once, in the admin, before their projects will show as listed.

---

## The three states

| | Shown |
|---|---|
| Not on the shelf | the link + a **+** |
| On it, no thumbnail | the link + a **crossed-out image** marker |
| On it, with a thumbnail | just the link |

Plus two the row has to be honest about: a **new project** ("save first — the card is added by
slug") and a **shelf that can't be reached** ("could not check the shelf — …"). In that last case
the **+ is deliberately withheld**: posting blind could duplicate a card that is already there.

The **+ never comes back** once a card exists. After that, **every Save updates the card** from the
project (title, link, blurb, type, difficulty, date and image), so the tracker wins over a hand edit
in `landing-admin`. Change the project, not the card.

### The thumbnail comes from the project's product image

The **+** itself sends no image. **Every Save does** (`api/site-sync.php`), along with every upload
in the form's Product Image panel: it sends the `square` and `poster` cuts, and the card uses them.
Until a project has a product image, the reply's `hasImage:false` keeps the crossed-out marker on
screen. That marker is drawn (a grayscale 🖼️ with a struck-through bar) rather than picked from the
emoji set — there is no "crossed-out image" glyph, and 🚫 beside 🖼️ reads as two unrelated icons.

---

## What the + sends

Everything comes from what the project already holds. Nothing is typed twice.

| Card field | From |
|---|---|
| `title` | `Projects.projectName` |
| `slug` | `Projects.slug` |
| `type` | `Details.eliminationType` — `suspect` / `code` / none |
| `difficulty` | `Details.difficulty` — one of the five levels, or none |
| `link` | `Details.listing` (the Etsy listing). A later Save changes it to the `/go/etsy/<slug>` pretty link |
| `description` | `Details.blurb` (the card shows it only while there is no Short Blurb) |
| `shortBlurb` | `Details.shortBlurb` — the card's text |
| `eliminationCount`, `clueCount`, `clueType` | the same `Details` columns (`sql/081`) |
| `publishDate` | `Projects.releaseDate` (the Etsy release date) |
| `image` | *nothing — the next Save sends the product image* |

A missing listing or blurb is refused **by name** ("Add the Etsy Listing and save…"), because each
lives somewhere different on the form and knowing which one to go and fill in is the whole value of
the message.

---

## Difficulty

`Details.difficulty` (`sql/026`) — one of **five** levels, printed as stars under the card's title
with the level's name in the tooltip:

| | | |
|---|---|---|
| ★☆☆☆☆ | `relaxing` | Relaxing |
| ★★☆☆☆ | `thinking` | Some Thinking Involved |
| ★★★☆☆ | `scratching` | Mild Head-Scratching |
| ★★★★☆ | `snacks` | Snacks Needed |
| ★★★★★ | `einstein` | Einstein-level |

**The stored value is the key** — `snacks`, never `Snacks Needed` and never `4`. Same arrangement as
the elimination type: it is posted straight across, so a label here would mean translating on every
call. A star count would be worse — it would pin the wording of a level to a number, so renaming one
would silently rewrite what every older card claims.

`DIFFICULTY_LEVELS` in `config/puzzle-vault.php` is this app's copy (key → label + stars);
`$PUZZLE_DIFFICULTIES` in frenikadevon's `landing-styles.php` is the other half, holding the same
five keys with its own label and star count. **A sixth level means editing both.**

**All five stars are always drawn** — the unearned ones faint rather than absent, because a lone ★
reads as a one-star *review* where ★ out of five reads as a scale. An unset or unrecognized level
draws **nothing at all**, deliberately: "ungraded" and "Relaxing" are different claims, and defaulting
to one star would have the site make the second on its own. Empty is legal on the shelf, but an
Elimination or Combo Puzzle owes a difficulty before **Review** (`config/dod.php`).

**Unlike the elimination type, the dropdown is shown for every product type except the printables and
Digital.** A mystery is as easy
or hard as a puzzle is, and the value is stored on `Details` for all of them. The shelf is simply the
only surface that prints it today — that is a fact about who has somewhere to show it, not about who
may have one.

### Grading a card that is already on the shelf

Set the difficulty on the project and press Save. `api/site-sync.php` sends it with everything else.

---

## Publish date

`publishDate` is the Etsy release date, and **the card stays off the public page until that day**
(`puzzle_is_published()` in frenikadevon's `landing-styles.php`, pinned to `America/Chicago`). So a
puzzle can be queued on the shelf the moment its project exists rather than added by hand on launch
morning.

The filter runs in `puzzles.php` *before* anything counts or lists the cards — `shelf_columns()`
sizes the grid from it and the JSON-LD `itemList` is built from it, so a scheduled card can neither
widen the grid nor surface in search ahead of its own launch. The admin still shows it, with a
**🕑 Live \<date\>** pill.

**A missing or unparseable date publishes immediately.** Every card added before this existed has
none, and a typo must not hide a live product forever with nothing on the page to say why.

---

## Elimination type

`Details.eliminationType` (`sql/022`) — **`suspect`** (cross off names to unmask a culprit) or
**`code`** (cross off multi-digit codes until one works), or empty.

**The values are frenikadevon's keys, not labels.** They are posted straight across as the card's
badge and must match `$PUZZLE_TYPES` in that site's `landing-styles.php`. `ELIMINATION_TYPES` in
`config/puzzle-vault.php` is this app's authoritative copy and is emitted to the page, so the JS
holds none to drift. A third kind means editing the migration's note, the config, and that site.

Empty is legal and means "no badge" — so it is **not** part of the Definition of Done. A puzzle with
no stated kind still ships.

---

## Suspects or codes, clues, and clue type (2026-12-29)

`Details.eliminationCount`, `clueCount` and `clueType` (`sql/081`) are the three fields under
Elimination Type on the form. The card prints them as **Suspects: 9,990** (or **Codes:**, named after
the elimination type), **Clues: 11** and **Clue Type: Visual**; a blank one is left off, and none is
in the Definition of Done. The clue type keys (`visual` / `math` / `both`, `CLUE_TYPES` in
`config/puzzle-vault.php`) must match `$PUZZLE_CLUE_TYPES` in frenikadevon's `landing-styles.php`.
`puzzleCardFacts()` builds what every Save and the + send, with the Short Blurb.

---

## Campaign links, and when they get built

The launch playbook's UTM task cannot be done retroactively — skip it and "best post by clicks" is
permanently unavailable in the retro. For a mystery that means pressing **Create UTM Links** once
the page exists.

For a puzzle they are built **the moment its card lands on the shelf** — inside the same `POST` the
**+** makes. They were briefly generated on every save instead, on the reasoning that `/puzzles`
already exists so there was nothing to wait for. That reasoning was wrong: the *page* exists, but
*this puzzle's card on it* does not until the + is pressed, and a tagged link handed out before then
sends people to a shelf the product is not on.

Generation is **best-effort**, unlike the add itself: by the time it runs the card is already on the
shelf, and failing the whole request over the links would leave you thinking the add failed and
pressing + again — into a 409. The reply carries `utmGenerated`, so the toast can say how many were
built, and **Create UTM Links** is still there for a puzzle that was listed before this changed
(`renderLandingActions()` offers it to a puzzle only once its card is confirmed on the shelf).

They stay per-project despite the shared page, because `utm_campaign` is the project's slug:

```
https://frenikadevon.com/puzzles?utm_source=tiktok&utm_medium=social&utm_campaign=the-code-isnt-4837
```

so Metrics can still answer "which puzzle did this visit come for?". `generateUtmLinks()` upserts on
`(projectID, channel)`, so pressing **Regenerate** refreshes them in place rather than piling up
duplicates, and picks up any channel newly added to `config/utm.php`.

---

## Files

| File | Role |
|---|---|
| `config/puzzle-vault.php` | `PUZZLE_LANDING_PAGE`, `ELIMINATION_TYPES`, `DIFFICULTY_LEVELS`, the normalizers |
| `config/integrations.php` | `FRENIKADEVON_PUZZLE_API` (gitignored; shares `FRENIKADEVON_LANDING_TOKEN`) |
| `api/puzzle-listing.php` | `GET` the card's state (best-effort), `POST` to add it (not) |
| `api/details.php` | Stores the elimination type; pins `Projects.landingPage` to the shelf URL on save |
| `sql/022_elimination_type.sql` | The elimination type column |
| `sql/026_difficulty.sql` | The difficulty column |
| `project-form.php` / `js/project-form.js` | The shelf row, the type toggle, `renderPuzzleShelf()` |
| **frenikadevon** `puzzle-api.php` | The endpoint the + talks to |
| **frenikadevon** `landing-styles.php` | `$PUZZLE_DIFFICULTIES`, `puzzle_difficulty()`, `puzzle_is_published()`, `puzzle_find_by_slug()`, `load/save_puzzles()` |
| **frenikadevon** `landing-admin.php` | The Project slug, Publish date + Difficulty fields |
| **frenikadevon** `puzzles.php` | The publish-date filter, the star rating |

**Two migrations on the tracker**, `sql/022_elimination_type.sql` and `sql/026_difficulty.sql`.
Nothing to run on frenikadevon — every card field added this way is optional, and absent means
something sensible (no badge, publish now, no stars).

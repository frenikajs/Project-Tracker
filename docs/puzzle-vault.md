# Puzzle Vault

The project form's window into the Puzzles app — a puzzle's code, its answer as the vault
holds it, its three platform-tagged share links, and one button to attach a puzzle to this
project: link the one that code already opens, or create it when the vault has none.

```
Puzzle Vault
┌──────────────────────────────────────────────────────────────┐
│ Linked — "The Code Isn't 4837" in the vault              🌐  │
│                                                              │
│ PUZZLE CODE     SOLUTION CODE     HINTS                       │
│ CODE4837        SUSPECT3          6 hints                     │
└──────────────────────────────────────────────────────────────┘
```

---

## Why this exists

An elimination puzzle's operational facts lived in two apps and agreed only by hand. The tracker
held the puzzle code and (since `sql/020`) the solution code; the Puzzles app at
`puzzles.frenikadevon.com` held the puzzle a solver actually meets — its hints, its completion
note, and the code that unlocks them. Nothing checked that the two matched, and nothing in the
tracker could tell you the URL to put on a printed insert.

So three things were true at once and all three were annoying:

- You could not tell, from the project, whether its puzzle existed at all. A skipped import
  (`"code already exists"`) and a puzzle nobody ever created looked identical: an empty field.
- The share links only existed inside the Puzzles admin, behind a second login.
- A puzzle's answer could differ between the two apps with nothing to say so. The vault's copy is
  the one a solver types, so a tracker showing a different code is simply wrong.

---

## Which types use the vault (2026-11-20, 2026-12-04)

- **Elimination Puzzle** and **Combo Puzzle** are linked to a vault puzzle by `Details.accessCode`, as described below.
- **Online Puzzle never is.** It is played on the Puzzle Desk: the form shows the Puzzle Desk panel in this panel's place, `api/puzzle-link.php` POST and `api/puzzle-create.php` refuse it (409), the import does not seed a vault row, and a Patreon listing is not copied to the vault. The Desk admin makes the vault row for the case's code itself. The test is `isDeskOnlyType()`.
- **A Combo Puzzle has two codes:** `accessCode` (this vault puzzle) and `Details.deskCode` (its Desk case). They must differ, and `projectUsingCode()` checks both, so no code is held twice.

## The match is the code

**A project and a puzzle are matched by the puzzle code and nothing else** — `Details.accessCode`
here, `projects.code` (UNIQUE) there. There is no stored id on either side, deliberately: the code
is the value printed on the PDF, so it is the one identifier that cannot be quietly wrong. If they
match, the puzzle a solver reaches is the puzzle this project describes.

Both sides normalize to **trimmed uppercase** before comparing (`normalizePuzzleCode()` here
mirrors `normalize_code()` there). A lower-case code in an old import would otherwise report "no
puzzle in the vault" for a puzzle plainly sitting in it.

---

## The links, and why there are three

```
General   https://puzzles.frenikadevon.com/?code=CODE4837
Etsy      https://puzzles.frenikadevon.com/?code=CODE4837&platform=Etsy
Patreon   https://puzzles.frenikadevon.com/?code=CODE4837&platform=Patreon
```

The trailing `&platform=` is **the Puzzles app's campaign tracking** — the same job `utm_source`
does for a landing page. It is what makes a scan off a printed Etsy insert count as an Etsy visit
in that app's Analytics tab. Using the General link everywhere throws that attribution away, which
is why the dialog says so rather than just listing three URLs.

`config/puzzle-vault.php` builds them, and `puzzleShareUrl()` is a byte-for-byte port of
`share_url_for_code()` in the Puzzles app: same `?code=` first, same `&platform=<Label>` second,
same `urlencode` on both. **A link copied here is identical to one copied there.** If that function
changes, this one changes with it.

**They are not on the page.** Three URLs differing only in a trailing tag is an unreadable stack,
so the globe (🌐) opens a dialog instead. Inside it each row wraps rather than ellipsising —
`.utm-url`'s ellipsis, right for a list of campaign links, would cut off the only part that
differs and make the three rows look like triplicates.

### QR codes

Each row has a **▦** button that saves that link as a PNG. `api/puzzle-qr.php` encodes
`puzzleShareUrl()` — the same function the Copy button beside it uses — so **a printed symbol can
never point somewhere the on-screen link doesn't.** The platform rides along inside the symbol,
which is the whole point: that is what makes the scan attributable.

The file is named `CODE4837-etsy-qr.png` (platform in the name, so a folder of downloaded symbols
stays sortable — an Etsy symbol and a Patreon one are identical to the eye). The browser fetches it
as a **blob**, not through a download link: the endpoint answers `text/plain` on failure, and a
plain `<a>` would navigate the form away to that message and lose unsaved edits.

`lib/qr.php` is a **verbatim copy** of `includes/qr.php` in the Puzzles app — self-contained, no
GD, no package manager, zlib only. Copied rather than shared because the two apps are separate
deployments on separate hosts with no common include path. The Puzzles admin prints symbols for the
same links from its own copy; if that file changes, replace this one.

---

## Create Puzzle

When a project has **no puzzle code**, the panel offers **✨ Create Puzzle** instead of the globe.
It takes the **Project Data JSON** the puzzle skill already wrote — the same file Import JSON
takes — and accepts three shapes, because all three are things you plausibly have open:

```jsonc
{ "projectName": "…", "details": { "accessCode": "…", "hints": [ … ] } }   // the whole file
{ "accessCode": "…", "hints": [ … ] }                                      // just its details
{ "project": { "projectName": "…", "details": { … } } }                    // a wrapped bundle
```

It creates the puzzle in the vault (row + hints, one transaction) and writes `accessCode` +
`solutionCode` onto the project.

### It is deliberately not best-effort

This is the puzzle counterpart of **Create Landing Page**, and it takes that endpoint's posture,
not `api/puzzle-sync.php`'s:

| | `api/puzzle-sync.php` | `api/puzzle-create.php` |
|---|---|---|
| Runs during | a JSON import | a button click |
| A vault failure | a toast warning; the import still succeeds | reported in full; **nothing is written locally** |
| An existing code | a quiet skip | **refused**, naming the code |

Why the difference: an import that half-worked still gave you a project, and blocking it on another
app's outage would be worse. Here somebody pressed a button and is waiting.

Why refusing an existing code matters: adopting it would silently point this project at somebody
else's puzzle, and that only surfaces when a solver gets the wrong reveal.

**Both paths write through the same `seedPuzzle()`** in `lib/puzzle-vault.php`, so an imported
puzzle and a hand-created one are the same row built the same way.

---

## Typing a code: link it, or create it

A puzzle code typed into the form is a question — *what happens if this project takes
this code?* — and there are exactly four answers. `api/puzzle-link.php` gives them, and
they are the four states the panel paints:

| Verdict | Means | The panel offers |
|---|---|---|
| **taken** | another project already holds that code | nothing — *"already used by X. Enter a different code."* |
| **link** | the vault has it and no project claims it | **🔗 Link Puzzle** |
| **create** | the vault has never heard of it | **✨ Create in Vault** |
| **unavailable** | the vault could not be asked | nothing, and it says so |

**`GET` answers without changing anything, and the panel calls it as the code is typed**
(debounced). That timing is the whole point: a puzzle code is claimed the moment it is
saved, so *"that one belongs to another project"* is only useful **before** the save. It
is the one place this panel reads an unsaved value, and the reason is the same one that
keeps it reading saved state everywhere else — being honest about which puzzle is
actually attached.

**`POST` carries the verdict out, immediately.** It writes the code onto the project the
way Create Puzzle does, rather than waiting for a save, because the form redirects to the
board on save — a link performed there would be a result nobody ever sees. The vault's
data is on screen while the person who asked for it is still looking at the form.

### "Already used" is a tracker-side question

The vault stores **no project reference** — the code is the only identifier either side
keeps — so *"is this puzzle already linked to a project?"* can only be asked here: it is
linked when some other project's `Details.accessCode` is that code. `projectUsingCode()`
in `lib/puzzle-vault.php` is that query.

It counts **only puzzle-typed projects**. `accessCode` is a shared column; on an Online
Mystery it is that sequence's own code and never goes near the vault, so a sequence
holding the same string is not a competing claim.

**`api/details.php` refuses the save on the same rule** (409, naming the project that has
it), for puzzle-typed projects only. The panel's message is a warning in time; the save
refusal is what actually stops two projects claiming one puzzle.

### A puzzle created from a typed code uses the stored vault copy (sql/047)

Everything comes off the project: title ← `projectName`, `puzzle_type` ← the product type
(`Elimination Puzzle`), `completion_code` ← `solutionCode`, and description / instruction /
hints / completion note ← the four hidden `Details` columns `vaultDescription`,
`vaultInstruction`, `vaultHints` (a JSON array) and `vaultCompletionNote`. **The blurb is
never used** — it is marketing copy, and the vault page is for hints and checking an answer.

Those columns are not on the form. The /puzzle skill writes them into `Project Data.json`,
the import stores them (a guarded UPDATE in `api/details.php`, only for the keys sent; the
old names `hints` / `completionNote` are accepted as aliases), and **✨ Create in Vault**
sends them. A project imported before sql/047 has none, and the response names each piece
the new puzzle is missing. The solution file is uploaded by hand in the Puzzles admin.

Once the header image (the `vault` cut) is sent, `handProjectToVault()` sets the puzzle's
`show_title = 0`, because the banner already carries the title.

| | **✨ Create Puzzle** (the JSON) | **✨ Create in Vault** (a typed code) |
|---|---|---|
| Source | the skill's `Project Data.json` | the project row + its stored vault copy |
| Description / instruction / hints / note | from the JSON | from the stored vault copy |

Both build their fields through `puzzleVaultCopy()` and write through the same
`seedPuzzle()`, so the row itself is built identically.

### Re-pointing a linked project takes a clear-and-save

`POST` refuses when the project's saved code already **matches a puzzle in the vault** and
a different code is sent: silently re-pointing a linked project hands its solvers somebody
else's reveal. A saved code the vault has never heard of is not a link, and is replaced
without ceremony — fixing a typo is the normal case.

---

## What the panel reads

Like the pretty listing links, this panel shows **saved** state, not what is typed. The vault was
asked about the code the server has, and `api/puzzle-qr.php` re-reads that same stored code.
Painting an unsaved value would promise a match nobody has checked and a QR nobody can scan. When
the two differ the panel says *"Showing the saved code CODE4837 — save to re-check the vault."*

| State | Shown |
|---|---|
| Not yet loaded | *Checking the vault…* — no action offered, so it can't flash "no puzzle" at a project that has one |
| New project | *Not saved yet*; Create Puzzle disabled |
| No code | *No puzzle code yet*; **Create Puzzle** |
| A code being typed | the verdict on THAT code — see [Typing a code](#typing-a-code-link-it-or-create-it) |
| Code, matched | *Linked — "<title>" in the vault*; **the vault's solution code**; hint count; **🌐** |
| Code, no match | *No puzzle in the vault with the code X*; **✨ Create in Vault**; **🌐** (the links still resolve) |
| Vault unreachable | *Could not reach the vault*; **🌐** — the links are built from the code alone, so they still work, they just couldn't be confirmed |

### Once it's matched, three fields come off the form

When the vault reports a match, the **Puzzle Code**, **Solution Code** and **Puzzle URL** inputs are
hidden. The two codes are shown right here, read-only, beside the puzzle they open — editing one
value in two places is how the two apps drift apart in the first place. The Puzzle URL goes because
the globe above hands out the *real* share links, one per platform and correctly tagged, which is
strictly better than whichever single URL was typed into that box by hand.

All three stay in the DOM — `handleSubmit()` and the Definition of Done checklist both read them,
and a hidden input still round-trips its value on save. They come back if the vault stops matching,
and they are only hidden **while the type is still a puzzle**: the panel itself survives a retype
(so a project can't lose sight of a puzzle it owns), but on an Online Mystery "Access Code" and
"Sequence Link" mean something else entirely and must stay editable.

To change a matched code, change it in the Puzzles admin — or retype the project, edit, and set it
back.

### Once it's matched, the vault is the answer

**A linked project shows the vault's `completion_code`, not its own copy of it.** That string is
what a solver actually types; the tracker's column is a copy, and a copy is not what anyone needs to
read off a linked project. This is what the panel used to get wrong — it showed `Details.solutionCode`
and so displayed **—** beside a puzzle that plainly had an answer.

**Where the tracker's column is empty, `api/puzzle-vault.php` adopts the vault's value into it** on
the read that paints the panel, and the client mirrors it into the (hidden) input so the next save
can't post the empty box back over it. That is a write during a `GET`: an idempotent backfill of a
missing value from the system of record, deliberately **not** touching `Projects.lastUpdated`, and
best-effort — a failure still leaves the vault's value on screen. It also stops the Definition of
Done reporting a missing solution code for a puzzle that demonstrably has one.

**Adoption only ever fills an empty column, never overwrites.** Two non-empty codes that disagree
are drift, and drift is reported rather than silently resolved:

> The vault's solution code is SUSPECT5, not the SUSPECT3 saved here — the vault is what a solver types.

The panel shows the vault's value with a wavy underline, and the tooltip names the tracker's. A
warning nobody's eye lands on is a warning nobody acts on, hence flagging the value and not only the
sentence.

---

## Puzzles don't get a landing page of their own

An elimination puzzle ships as a printable PDF. Its public front door is the Verify page in the
vault, reached by the code, and it is sold from **one shared shelf** at
`frenikadevon.com/puzzles` — there is no `frenikadevon.com/<slug>` page to create. So:

- **`Landing page` is dropped from the Definition of Done for puzzle types** (`dodReviewMissing()`
  in `config/dod.php`, mirrored in `js/dod.js`). Requiring one badged every puzzle forever for
  something that was never going to exist.
- **The Landing Page field is hidden entirely** for those types, replaced by the shelf row — the
  link to that shared page plus the state of this project's card on it. The value is still stored
  (`api/details.php` pins `PUZZLE_LANDING_PAGE` on save), so `Projects.landingPage` keeps meaning
  what it always meant.
- **Campaign links are generated when the card lands on the shelf**, since a tagged link shared
  before that leads to a page the puzzle isn't on yet.

Full flow in [puzzle-shelf.md](puzzle-shelf.md).

---

## Files

| File | Role |
|---|---|
| `config/puzzle-vault.php` | `PUZZLE_VAULT_BASE`, the platform list, `puzzleShareUrl()`. Config-vs-lib split like `config/utm.php` |
| `lib/puzzle-vault.php` | `findPuzzleByCode()`, `seedPuzzle()`, `puzzleShareLinks()`, `puzzleFieldsFromJson()`, `puzzleFieldsFromProject()`, `projectUsingCode()`, `savePuzzleCodesToProject()` — every read and write against the vault, and the two tracker-side queries that decide whether a code is free |
| `lib/qr.php` | The QR encoder, copied from the Puzzles app |
| `api/puzzle-vault.php` | `GET ?projectId=` → the panel's state, and the one place the vault's answer is adopted into an empty column. Best-effort: a vault outage answers 200 with `vaultAvailable:false` |
| `api/puzzle-link.php` | `GET ?projectId=&code=` → the verdict on a typed code; `POST {projectId, code}` → link it or create it |
| `api/puzzle-qr.php` | `GET ?projectId=&platform=` → the PNG. `text/plain` on failure, never JSON |
| `api/puzzle-create.php` | `POST {projectId, puzzle}` → creates the puzzle from the JSON (hints and all), records the code |
| `api/puzzle-sync.php` | The import path, now on the shared `seedPuzzle()` |
| `project-form.php` / `js/project-form.js` | The panel and both dialogs |

**Columns:** `Details.accessCode`, `Details.solutionCode` (`sql/020`) and the four `vault…` copy columns
(`sql/047`);
nothing is added to the Puzzles DB — including no "linked project" column: adding one would make the
vault's own admin responsible for a fact the tracker owns, and the code already answers it.

**One thing changed in the Puzzles app itself** (separate deployment, `~/Development/Puzzles`):
`renderHintsUsed()` in `assets/js/app.js` no longer prints the hints-used tally after a correct
solution code. They solved it; the first thing the page says back should be the reveal, not a count
of the help they took. The line still appears on the **emergency reveal**, where "how far did I get
before giving up" is an honest summary rather than a mark against a win. Hint tracking itself
(`track('hint')` → the Analytics tab) is untouched.

The vault's credentials are `$puzzle_db_*` / `linkedDb('puzzle')` (`lib/linked-db.php`) — the lazy connection
that already existed for the import, so a Puzzles-DB outage still cannot break the tracker.

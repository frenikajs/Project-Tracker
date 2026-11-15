# Reveal link (Printable Mysteries)

Reveal (https://reveal.frenikadevon.com, its own app and database) is where a host reads the solution
at the end of a printed mystery. Each **Printable Mystery** project is linked to one Reveal mystery.

## The rules

- **Matched by slug.** The Reveal mystery whose `slug` equals the project's slug. Neither side stores
  the other's id.
- **One code.** The project's **Access Code is the Reveal host code.** There is no separate Reveal
  code column in this app; Reveal's database holds its copy in `mysteries.code`.
- **Printable Mystery only** (`REVEAL_TYPES` in `config/dod.php`, mirrored in `js/dod.js`). No other
  type reads or writes Reveal. Reveal's "custom" mysteries are not tracked here.
- **Code format.** A Printable Mystery's Access Code must be 6, 9 or 10 letters or digits (`K7QMHP`,
  `K7QMHP-4KX`), Reveal's rule for a new host code. Checked only when the code changes, so an older
  code keeps saving. Stored in Reveal's display form (dash after the sixth character). Capitals,
  spaces and dashes don't matter when comparing (`k7qmhp-4kx` = `K7QMHP4KX`). Two Printable Mysteries
  can't share a code (409 naming the other project).
- **New code** (beside Access Code) makes a random 6-character code that neither Reveal (mysteries
  and puzzles) nor another Printable Mystery here uses. Save to keep it.

## The Reveal section on the form

Under Access Code. Painted by `renderReveal()` in `js/project-form.js` from `GET api/reveal.php`.

| State | Shows |
|---|---|
| No Reveal mystery with this slug | **Create in Reveal**: a draft stub with the project name, slug and saved Access Code, an empty script and a note saying it came from here. Disabled (with the reason) until the code and slug are saved, the code is valid, and Reveal doesn't already use it. |
| Linked | Status (Draft / Live / Retired) and title, **Open in Reveal** (admin edit page), the host code, the **Host link** (`/?code=…`, what the QR code points at) and each puzzle's title and code, each with Copy. Puzzle answers are not shown. |
| Codes differ | Both codes, plus **Push Access Code to Reveal** (confirm warns about lock-out) and **Use Reveal's code** (saves it into the Access Code at once). |
| Reveal unreachable / not configured | The reason. Nothing blocks the form. |

After creating the stub, fill it in Reveal: **Admin > Import JSON**, same `slug`, **Update existing**
ticked, and **no `code`** in the file (Reveal keeps the existing code when `code` is left out).

## On Save

`confirmRevealSync()` asks before anything reaches Reveal, only when this edit changed what Reveal holds:

- **Access Code changed:** confirm "Change the Reveal host code from X to Y?" (every host who unlocked
  with X is locked out; stronger warning when live). OK saves and pushes; Cancel saves here only and
  the panel then shows the codes differ.
- **Slug changed:** Reveal finds the mystery by slug, so OK saves and renames it in Reveal too;
  Cancel stops the save.

The push runs after a good save (`syncReveal()` → `POST api/reveal.php {action:"push"}`). A failure
there is a toast; the tracker save stands.

## Definition of Done

`reveal` in the DoD context (`revealDodState()` in `lib/reveal.php`, passed by `projectDodMissing()`):
the mystery's status, `missing`, or absent when Reveal couldn't be asked (never blocks, like the
Puzzle Vault).

- **Review:** `Reveal mystery`: a Reveal mystery with this slug exists (any status).
- **Done:** `Reveal live`: its status is `live`.

The board and the MCP snapshot (`lib/insights.php`) don't ask Reveal; the server checks it on the move.

## Files

`config/reveal.php` (code rules, URLs), `lib/reveal.php` (every read/write of Reveal's database),
`api/reveal.php` (GET state / `newcode`; POST `create` / `push` / `adopt`), the Access Code check in
`api/details.php`, the panel in `project-form.php` + `js/project-form.js`.

## Setup

Add Reveal's MySQL settings to the **live** `config/db.php` by hand (same values as `DB_*` in
Reveal's `config/config.php`):

```php
$reveal_db_host = '…';
$reveal_db_port = '3306';
$reveal_db_name = '…';
$reveal_db_user = '…';
$reveal_db_pass = '…';
```

Without them the panel says "config/db.php on the server has no Reveal database settings" and the
DoD rows are skipped.

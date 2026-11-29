# Skills and the registry (Registry_Spec.md §13, Phase 8)

Every skill that writes a name another app stores (a brand, product line, platform, product type,
season) reads it from the Project Tracker registry through the Project Tracker connector, so no file
is ever imported under a wrong or retired name.

## Done here (2026-10-18): the three launch skills in `~/.claude/skills`

`puzzle`, `mysterygame` and `onlinemystery` each carry **`references/registry.md`** (the full contract,
one identical copy per skill) and were rewired:

- **Step 0b — Read the registry:** `get_registry` (stop if it fails), `get_product_readiness` by slug
  (T = `anchorDate`, `brand`, the product line, `spineVariant`, season, readiness gaps),
  one `resolve_names` call for every name, `get_upcoming_dates` + `get_giveaways` for clashes, and a
  dormant-line check.
- **Names:** the Marketing Timeline `brand` is the registry's Brand (Simply Creative Experiences), not
  the retired "Simply Creative Parties"; documents are footed with the product line (Simply Creative
  Puzzles / Simply Creative Games).
- **Timeline:** every task has `duration` + `mode`, a `goal` naming the engine, the four reminder
  tasks (Saturday scheduling, T−16 scheduling, review drafts, one Instagram-image task per Instagram
  post), phase price-change tasks when the product has phases, and the spine from the registry.
- **Project Data:** `channel` (the product line), `details.season` (key), `details.hook` /
  `details.audience` (all three skills), the leaf product type, and a **fourth `post_drafts` section**
  with the Threads/Facebook posts as drafts (never Instagram).
- **Step 7 — Report back:** corrected names, readiness gaps, clashes, giveaway proposal.

## To add by hand: the three skills in the claude.ai account

`create-printable-mystery`, `create-online-mystery` and `give-high-priority` live in the claude.ai
account (Settings → Capabilities → Skills), so they can't be edited from Claude Code. Paste the block
for each into its SKILL.md.

### create-printable-mystery and create-online-mystery

```markdown
## Names come from the Project Tracker registry

Before writing any file, call the Project Tracker connector's `get_registry` once (app
`content_generator`). If it fails, stop and tell Frenika; never use names from memory.

- The brand is **Simply Creative Experiences** and the product line is **Simply Creative Games**
  (read both from the registry). "Simply Creative Parties" is retired: never write it.
- The product type is the leaf name: `Printable Mystery` (printable) or `Online Mystery` (online,
  never "Online Sequence").
- Any `brand` in a marketing timeline = the Brand; any Content brand = the product line.
- Check every name you are about to write with ONE `resolve_names` call. `legacy` / `suggest` → use
  the canonical name and mention it once; `unknown` → stop and ask.
- For a seasonal game, `get_seasons` gives the season's range, peak holiday and holidays; use the
  season **key** in any JSON.
- End with a short Registry list of any names you corrected.
```

### give-high-priority

```markdown
## The registry (read-only)

Also call the Project Tracker connector's `get_registry`, `get_registry_health` and
`get_upcoming_dates` (120 days). Treat the registry as authoritative over older planning docs for
brand, product-line, platform and season names and dates.

Candidates from the registry:
- `season_range_missing` / `holiday_date_missing` — two-minute quick wins (enter the range or date on
  Registry → Seasons & Holidays, or with `set_season_range` / `set_holiday_date` once Frenika gives it).
- `product_not_ready` — a launch within 45 days still missing readiness items (name them).
- `launch_window_overlap` — two launches in the same week (rule of one: suggest moving one).
- Giveaway rows (`giveaway_no_rules`, `giveaway_draw_overdue`, `no_giveaway_90_days`, …) as list-growth
  candidates.

Name the **engine** each recommendation feeds, respect Freedom Constraint #5, and never write to the
registry from this skill.
```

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
  with the Facebook posts, which the import schedules (since 2026-12-29; `references/facebook-posts.md` in each skill). Never Instagram or Threads.
- **Threads Posts:** every skill also writes `Threads Posts.json` (dated conversation starters,
  `references/threads-posts.md` in each skill), copied into Project Data as a `threads_posts` section. The import schedules them (since 2026-12-29).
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

## Threads Posts.json (write it on every run)

One more file beside the marketing timeline: the launch's Threads posts, imported in the Content
Generator (Posts > Import Posts JSON) or the Project Tracker (Import JSON).
`{"type":"threads_posts","version":"1.0","brand":"Simply Creative Games","platform":"threads","posts":[...]}`,
each post `{"title","text","scheduled_at":"YYYY-MM-DD HH:MM"}` in Central time.

- 12 to 18 posts on Mondays, Wednesdays and Thursdays at 19:00, one a day, from the launch's tease
  week to about two weeks after it (to the holiday for a seasonal game).
- Every post starts an argument people enjoy having, about THIS game: its characters, missions,
  puzzles and setup. Take a side, or make two sides fight, then ask one question that is easy to answer.
  Tease the behavior, never a group of people. No asking for likes, tags or "comment YES."
- Each one teaches something true about the game. At least half name a character or a mission.
- No spoilers: never the culprit, a clue, a code or an answer, and no solo post about the culprit.
- 500 characters at most, at most one hashtag. A link goes in a second part, never the post itself:
  use `"parts": ["the post", {"text": "a short line", "link": "https://..."}]` instead of `text`.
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

## Campaigns (2026-12-01)

The eight launch skills in `~/.claude/skills` (puzzle, puzzlebook, onlinepuzzle, immersive,
mysterygame, onlinemystery, escaperoom, advent) each carry `references/campaigns.md`: before
`plan_timeline` they call the MCP tool **`get_campaign`** (by `project`, or `product_line` +
`season` + `launch_date` for a product not imported yet), mark the shared promotion rows with
`campaign_kind` / `campaign_step` / `campaign_window`, put a row that joins an existing campaign
task on that task's date (locked, 15 minutes), book filming day next to the campaign's other
filming days, and name the campaign in the summary. The tracker does the final join on import
(`lib/priorities-sync.php`, `lib/campaigns.php`). The `marketing-timeline` schema in
`Internal Applications/schemas` allows the three fields. Full design: `docs/Campaigns_Plan.md`.

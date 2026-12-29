# Seasonal Campaigns: Plan (approved and built, 2026-12-01)

## The problem

Every launch skill builds a **full, separate** promotion plan for its product: its own teaser
email, launch email, social scheduling session, promotion push and giveaway. The skills already
load-balance through Priorities (`plan_timeline` in each skill's `references/schedule-load.md`),
but that only **moves** tasks to quieter days. It never removes one. So three launches in the
same season still meant three teaser emails, three launch emails and three social sessions, and
the morning business review found all three new launches buried in overdue milestones.

## The idea

Products that launch in the same season for the same brand form one **campaign**. Each product
keeps its own product work. Promotion work is done **once per campaign**, and a later product
**joins** the task that is already planned instead of adding another one.

## 1. Which campaign a product belongs to

Worked out by the tracker from data every project already has. Nothing new to fill in.

| Product's season | Campaign | Example |
|---|---|---|
| A season (Halloween, Christmas…) | brand + season + year | *Halloween 2026 · Simply Creative Puzzles* |
| Anytime, or none | brand + launch month | *March 2027 · Simply Creative Puzzles* |

- **Brand** = the brand of the project's product line (`Projects.channelID` → Channels → Brands),
  the same brand `prioritiesImportItems()` already files tasks under.
- **Season year** = the year of the season's range (`seasonCalendar()` / `seasonRangeFor()` in
  `lib/seasons.php`) that contains the launch date. A launch just before the range starts belongs
  to that season's coming range.
- **Launch date** = the project's next release (the same date the grid's Next Release column
  shows), so a Shopify-only or Amazon-only product gets the right one.
- A project with no product line has no brand, so it is never in a campaign. Its tasks import
  exactly as they do today.

## 2. Which tasks are shared

You chose **email blasts, social campaign posts and giveaways**. Everything else stays per
product: listings, mock-ups, filming, Pinterest, blog posts, Patreon posts and store setup.

Mapped onto the skills' timeline rows:

| Kind | Rows in the skills today | Shared? |
|---|---|---|
| `email` | Teaser / "Coming Soon" email, Launch / "Available Now" email | Yes |
| `social` | "Schedule all social media content" session | Yes |
| `social` | Other marketing / ads / outreach | Yes |
| `social` | Special promotion / last-chance push, and End the promotion | **Your call (question A)** |
| `giveaway` | A giveaway the bundle asks for | Yes |
| — | Filming day | **Your call (question B)** |
| — | Each product's social **posts** in its Content Calendar | No. The posts stay per product; only the scheduling session is shared. |

## 3. The rule for joining a task

The skills already know how far each task may move: `schedule-load.md` gives every flexible row a
`not_before` (today) and a `not_after` deadline (for example, the social session must happen
before the first post goes out). The same window decides whether a product can join:

> A shared task **joins** an open task in the same campaign with the same step if that task's due
> date falls inside the new product's allowed window. Otherwise it is created as a new campaign
> task.

- **The task that is already planned never moves.** Project A's launch email stays on A's launch
  day. Project B joins it only if that day also works for B (B is out by then and it is within B's
  window). If not, B gets its own campaign task, so the result is never worse than today.
- Per-step windows the skills will send (they already compute most of them):
  - **Teaser email:** from 14 days before this product's release up to the day before it.
  - **Launch email:** from this product's release to 7 days after it.
  - **Social scheduling session:** from today to this product's first social post.
  - **Ads / outreach:** from this product's release to 14 days after it.
- A task that is done never takes a new product. That work has already happened.

### Email and giveaways also need the same mailing list

Your campaigns are brand + season, but a mailing list (MailerLite group) belongs to a **product
line** (channel), not a brand. Two products from one brand on different product lines email
different lists. So **email and giveaway tasks join only when the two products also share a
product line**. Social tasks join across the whole brand. (Question C.)

## 4. What lands in Priorities

- A shared task's **category** is the campaign name (*Halloween 2026 · Simply Creative Puzzles*)
  instead of the product's name, and its **project** is the brand, as now.
- Its **title** names the step, not one product: *Send the Halloween launch email*.
- Its **description** lists every product it covers, with where to copy each one's text, for
  example: *Features: Hex Marks the Spot (launch email on its Emails card), The Lantern Murders
  (launch email on its Emails card).* When a product joins, its line is added.
- Its **duration** grows a little per product joined (by default 15 minutes), so the load
  balancer sees the real weight without counting the whole task again.

## 5. What changes in the tracker

| Piece | Change |
|---|---|
| `sql/071_campaigns.sql` | New tables: `CampaignTasks` (campaign key and name, brand, channel, kind, step, Priorities task id, due date) and `CampaignTaskProducts` (which projects each task covers). |
| `lib/campaigns.php` (new) | `campaignForProject()` (section 1) and `campaignFindJoinable()` (section 3). |
| `lib/priorities-sync.php` | Items marked as campaign tasks go through the join step. Unmarked items import exactly as today. The result reports what joined (for example, *"Launch email joined Halloween 2026 · Simply Creative Puzzles"*) and the import toast shows it. |
| `api/project-action-items.php` | Also lists the campaign tasks a project belongs to, labeled with the campaign name, so the project form still shows every task the project is part of. |
| `lib/events-giveaways.php` | An imported giveaway whose campaign already has a planned or live giveaway on the same product line adds its product to that giveaway's prizes (prize lists already allow several products) and makes no new giveaway or giveaway tasks. |
| `mcp.php` | New read tool `get_campaign` (for a project, or by campaign name): the campaign, its shared tasks and dates, and the products in each. Skills call it before planning so their timeline can say "joins the launch email on Oct 10" instead of finding out at import. |
| `docs/` | `docs/import-project.md` and `docs/skills-registry-contract.md` gain the new fields. |

Without sql/071 the import ignores the campaign fields and works as today, with a warning that
names the file, which is the same pattern as the other migrations.

## 6. What changes in the skills

In `~/.claude/skills`: puzzle, puzzlebook, onlinepuzzle, immersive, mysterygame, onlinemystery,
escaperoom and advent. `create-marketing` builds no import bundle and is unchanged.

1. **Marketing Timeline rows for shared tasks get three new fields:**
   ```json
   { "title": "Send the Launch email for Hex Marks the Spot", "due_date": "2026-10-15",
     "campaign_kind": "email", "campaign_step": "launch_email",
     "campaign_window": { "from": "2026-10-15", "to": "2026-10-22" }, "...": "..." }
   ```
   Fixed step names shared by every skill: `teaser_email`, `launch_email`, `social_schedule`,
   `ads_outreach` (plus `promotion_push` / `promotion_end` if question A is yes).
2. **A new step in `schedule-load.md`, before `plan_timeline`:** call `get_campaign` for the
   project. A shared row that already has a joinable task is written on **that task's date**, its
   description says it is shared and with what, and it is sent to `plan_timeline` as `locked`
   with a duration of 15 minutes, so the planner does not count the work twice.
3. **The skill's summary says what was combined**, for example: *"Shares Halloween 2026 ·
   Simply Creative Puzzles with The Lantern Murders: the teaser email, launch email and social
   session are combined."*
4. **Giveaways:** when the campaign already has a giveaway, the skill adds the product to it
   instead of proposing a new one.

The tracker still does the final join on import, so a timeline built before another product was
imported is still combined correctly.

## 7. The three current launches

After this is built and deployed, I list their promotion tasks from Priorities, show which ones
would combine, and merge them **only with your OK** (complete the duplicates, add the products to
the remaining task). Nothing in Priorities changes without that OK.

## 8. Order of work

1. sql/071, `lib/campaigns.php`, and the join step in `lib/priorities-sync.php`.
2. Project form: campaign tasks in Action Items, and the import toast.
3. Giveaway joining.
4. `get_campaign` MCP tool.
5. The eight skills, and the docs.
6. The cleanup of the current launches, with you.

This goes on its own branch: `copy-cards-done` has unrelated uncommitted work (Special Message,
Archive).

## Decisions (2026-12-01)

- **A. The special promotion and its end are shared** (`promotion_push`, `promotion_end`), but only
  when the row does nothing else: "End the promotion & remove the game from Patreon" stays per
  product.
- **B. Filming day stays per product, booked close to the others.** It is recorded as kind
  `filming` (never joined) so `get_campaign` lists the campaign's filming days and the skill books
  the new one next to them.
- **C. Email and giveaways combine only within one product line.** Social tasks combine across the
  brand.

## As built

- `sql/071_campaigns.sql`, `lib/campaigns.php`, the join in `prioritiesImportItems()`
  (`lib/priorities-sync.php`), campaign tasks on the form's Action Items panel
  (`api/project-action-items.php`, labeled "Shared: <campaign>"), the giveaway join
  (`giveawayJoinCampaign()` in `lib/events-giveaways.php`) and the MCP tool `get_campaign`.
- A shared task joins only an **open** task, due inside the new item's window; a done task never
  takes a new product. A re-import of the same product is skipped.
- A joined task's Priorities description gets "Also for <product>: …" (kept under its 5,000
  characters) and its duration grows by 15 minutes.
- The eight skills carry `references/campaigns.md`; the `marketing-timeline` schema in Dropbox
  allows `campaign_kind`, `campaign_step` and `campaign_window`.
- Still to do: the cleanup of the three current launches (section 7), with you.

# Importing a giveaway

A skill proposes a giveaway as its own section in a `Project Data.json` bundle
(or as a file of its own), and the grid's **Import JSON** saves it to the
registry (Registry > Giveaways). The spec is `docs/Registry_Spec.md` §4.3a,
§10.4 and §11a; the writer is `giveawaySave()` in `lib/events-giveaways.php`,
the same one the Registry page and the MCP `add_giveaway` tool use.

**Never import a giveaway Frenika has not approved.** A skill proposes one in its
summary; it is only written once she says yes.

## Shape

```json
{ "import_type": "giveaway", "version": "1.0",
  "title": "Win The Killer Is in the Ledger Early",
  "slug": "giveaway-killer-in-the-ledger",
  "kind": "launch_teaser",
  "channel": "Simply Creative Puzzles",
  "linkedProduct": "The Killer Is in the Ledger",
  "prize": { "product": "The Killer Is in the Ledger", "kind": "digital", "winnerCount": 1 },
  "entryGroup": "Puzzle Lovers",
  "startDate": "2026-10-22", "endDate": "2026-10-28", "drawDate": "2026-10-29",
  "eligibility": "US residents 18+",
  "requireEmail": true,
  "entryActions": [
    { "platform": "Instagram", "action": "comment",    "bonusEntries": 1, "instruction": "Comment your top suspect" },
    { "platform": "Instagram", "action": "tag_friend", "bonusEntries": 1, "instruction": "Tag a friend in the comments" },
    { "platform": "Instagram", "action": "share",      "bonusEntries": 2, "instruction": "Share this post to your Story and tag us" },
    { "platform": "Facebook",  "action": "comment",    "bonusEntries": 1, "instruction": "Comment your top suspect" } ],
  "rulesUrl": null,
  "entryUrl": null }
```

A prize made of several catalog products uses `"products"`; each winner gets all
of them: `"prize": { "products": ["The Killer Is in the Ledger", "Hollow Lantern Inn"], "kind": "digital", "winnerCount": 1 }`.

A launch teaser can also ride inside the product's own `project` section as
`"giveaway": { … }`; it is then linked to that project and defaults to
`kind: "launch_teaser"`.

## Fields

| Field | Required | Rule |
|---|---|---|
| `title` | yes | 1–200 characters. |
| `slug` | no | Defaults to `giveaway-` + the title. Re-importing the same slug (or the same title with no slug) **updates** that giveaway. It is the share link and the UTM campaign. |
| `kind` | no | `list_builder` (default), `launch_teaser` (needs `linkedProduct`; window T−21 to T−8), `seasonal` (needs `season`). |
| `channel` | yes | A registry channel name; old names are corrected. It must have a MailerLite group alias, and a **dormant** channel is refused. The brand comes from the channel. |
| `linkedProduct` | launch teaser | A product name. Draw after the product's T−8 = a warning (and `giveaway_after_launch` in Health). |
| `season` | seasonal | A season key or label; a holiday name resolves to its season. |
| `prize` | yes | `{ products: [...] }` (one or more catalog products, at most 10; each winner gets all of them), `{ product }` (just one) **or** `{ text }`, plus `kind` (`digital` / `physical`) and `winnerCount`. An unknown product name is left out with a warning; when none of them is known, the names are kept as the prize text. More than one product needs `sql/055_giveaway_prizes.sql`; before it runs only the first is kept, with a warning. |
| `entryGroup` | no | Must equal the channel's `mailerlite_group_name`; anything else is replaced by it, with a warning. |
| `startDate`, `endDate` | yes | `YYYY-MM-DD`. Thursday to Wednesday by default (another weekday = a note). The end day counts until 11:59 pm Central. |
| `drawDate` | no | Defaults to the day after `endDate`. |
| `eligibility` | no | Who can enter, up to 255 characters, e.g. `Open to US residents 18 and older.` Shown in full on the entry page as "Who can enter" and as the Eligibility section of its rules. Required once the giveaway has its own page. |
| `requireEmail` | no | Default true. False = the giveaway won't grow the list (a note). |
| `entryActions` | no | Social platforms only. `action`: `comment`, `tag_friend`, `share`, `like`, `follow`. An optional `url` (http or https) is the post or profile the action happens on; the giveaway page links to it. Checked against `config/giveaways.php`: a not-allowed one (Facebook `tag_friend` / `share`) is saved with a warning and returned by the feed with `allowed:false`, so skills never ask for it; Threads and TikTok are "unverified". |
| `rulesUrl`, `entryUrl` | no | Normally left `null`: **Create giveaway page** on Registry > Giveaways makes the entry page `https://frenikadevon.com/<slug>` (after checking nothing is live at that address) and sets both, the rules being the `#rules` section of that page. When `entryUrl` is that page, `rulesUrl` is always `<entryUrl>#rules` and the slug can no longer change (a different slug is a warning and is ignored). Otherwise http(s). With `entryUrl` the tracker creates the one-off link **`frenikadevon.com/go/giveaway-<slug>`** (the `giveaway-` prefix is never doubled), whose clicks Metrics counts. The older `https://frenikadevon.com/giveaway?g=<slug>` still works. |

**Never blocks.** Fixable slips become warnings in the import toast. Only a
missing title, channel, prize or dates, a dormant channel or a channel with no
MailerLite group stops the save.

## What happens on save

- A complete **planned** giveaway gets its Priorities tasks at once (§11a: build
  the entry page T−10, rules and prize T−7, approve drafts and make the Instagram
  image T−3, email T−1, go live T, TikTok/Pinterest T+2, reminders T+4/T+5, last
  call E, draw E+1, welcome check E+3, recap E+7), filed under the giveaway title
  (or the linked product, for a launch teaser) with the brand, durations and
  High/Low priorities. A task that would land on Sunday moves to Saturday (before
  the start) or Monday (after). Priorities being down is a warning; **Create
  tasks** on Registry > Giveaways retries.
- Entrants and winners are **never** stored in the tracker. MailerLite holds the
  sign-ups, tagged with the slug in a `giveaway` field.

See `docs/import-giveaway.example.json`.

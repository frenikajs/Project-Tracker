# Launch posts: Coming Soon, Available Now, Last Call

**Status: built December 27, 2026 in both apps and tested together on local copies, with stand-ins for
Dropbox and Instagram. Not uploaded yet. The nine product skills write `launchPosts` (their
`references/launch-posts.md`).**

Import a product's `Project Data.json`, put the finished images in its Dropbox folder, press
**Images are ready** on the project, and three Instagram posts schedule themselves in the Content app.

## The three posts

| Post | Goes out | Image (in the project's Dropbox `Images` folder) |
|---|---|---|
| **Coming Soon** | The project's **Email: Coming Soon** date | The cover art **Save to Dropbox** writes there, `<slug>-original.png` (an `image.png` put there by hand wins) |
| **Available Now** | The public release date (not the Patreon early-access date) | `feature.png`. Combo puzzle: `printable-feature.png` then `online-feature.png`, as a carousel |
| **Last Call** | **3 days before the holiday** the product is for | `promo-etsy.png` when the product is sold on Etsy, otherwise `promo.png` |

## Decisions

| Question | Answer |
|---|---|
| Where they post | Instagram only |
| How the app knows the files are there | The **Images are ready** button. No timer |
| Approval | None. Pressing the button schedules them right away. They can still be edited or deleted on the Content app's Posts page |
| Captions | A new `launchPosts` section in `Project Data.json`, written by the product skills |
| A file is missing | The posts whose files were found are scheduled, the missing file is named, and pressing again schedules the rest |
| The release date changes | Coming Soon and Available Now move with it. Last Call stays on its holiday. A published post is never touched |

## What happens, step by step

1. **Import.** `launchPosts` is stored with the project. Nothing is scheduled.
2. **The form shows a Launch Posts card**: each post's date, time, caption, the file it needs, and its
   state (not scheduled yet / scheduled / posted / its time has passed).
3. **Images are ready.** The server opens the project's Dropbox link, looks in `Images`, and for each file
   it finds: downloads it, makes an Instagram-size JPEG, and sends it with its caption, date and brand to the
   Content app, which schedules it.
4. **On the day** the Content app's existing 15-minute cron publishes it.
5. **Pressing the button again is safe.** A changed image or caption replaces the waiting post. A
   published post is never sent twice.

## The JSON

Inside the project section, beside `patreonPosts` and `emails`:

```json
"launchPosts": [
  { "type": "coming_soon",   "time": "12:00", "caption": "…", "hashtags": "#…" },
  { "type": "available_now", "time": "12:00", "caption": "…", "hashtags": "#…" },
  { "type": "last_call",     "time": "12:00", "caption": "…", "hashtags": "#…" }
]
```

- **No dates in the file.** The tracker works them out from the dates it already holds, so there is only one
  copy of each. An optional `date` on `last_call` overrides the holiday rule.
- `time` is Central and defaults to 12:00 PM.
- Caption plus hashtags: 2,200 characters at most. Links are not clickable in Instagram captions, so the
  call to action is "link in bio".

## Rules filled in from how the apps work today

These were not asked about. Change any that are wrong.

1. **Which holiday:** the peak of the project's season, the first one on or after its release date. Seasons
   with no single day (Anytime, Graduation, Back to School) and Black Friday get no Last Call unless the
   JSON gives a `date`. If the 3-day mark is on or before the release date, there is no Last Call.
2. **A date that has already passed** is skipped and named, never posted late.
3. **No Email: Coming Soon date** on the project: Coming Soon uses 7 days before release.
4. **Which Instagram account:** the one connected to the project's product line in the Content app. If none
   is connected, the button says so.
5. **Puzzles, Games and Escapes share one Instagram account** (@simplycreativeexperiences), so two products
   for the same holiday would both send a Last Call that day. The second takes a slot 3 hours later, and
   the card says so.
6. **Shape:** Instagram refuses pictures taller than 4:5. `promo.png` is exactly 4:5 and `feature.png` is
   square. A taller cover gets side borders, never a crop.
7. **The Content Calendar** already plans Instagram launch entries ("Launch graphic", "Available Now post").
   The skills no longer write those entries, so nothing is posted twice. A calendar made before
   December 27, 2026 still has them: skip those by hand.
8. **Captions for a project already here:** `Launch Posts.json`, a `launch_posts` section with the `slug` and
   `launchPosts`. Import JSON saves the captions and touches nothing else on the project.

## Needed from the owner

1. **The cover art in each product's `Images` folder:** upload it on the project and press **Save to
   Dropbox**. `feature.png` comes from the create-thumbnail skill; `promo.png` / `promo-etsy.png` are made by
   hand.
2. **A new Dropbox login for the tracker.** The saved one can write files but not read them. In the Dropbox
   app's Permissions tab add `files.metadata.read` and `files.content.read`, make a new refresh token, and
   put it in `config/integrations.php` on the live server. On a Mac: `sh docs/dropbox-refresh-token.sh`
   (steps in `docs/dropbox-images.md`).
3. **Upload both apps** and run the new migration under Diagnostics > Database.

## How it is built

**Project Tracker**
- `sql/080_launch_posts.sql`: `ProjectLaunchPosts`, one row per project and type.
- `config/launch-posts.php`: the posts, their files, the 3 days, the default time, the seasons with no Last Call.
- `lib/launch-posts.php`: `launchPostsImport()` stores captions, `launchPostSend()` is the button (one post per
  request, the only thing that schedules), `launchPostsMove()` follows the dates. The move runs after a Save, a
  date import and `rescheduleProjectPlan()` (so the MCP `set_release_date` too). It calls the Content app only
  when a date really changed, never schedules a post that wasn't, and takes a post **off** the schedule when its
  day no longer applies (no date, already passed, or Last Call not after the release). That one needs the button
  again. A holiday date edited on the Registry page reaches a project on its next Save.
- `lib/dropbox.php`: `dropboxListFiles()` and `dropboxDownload()`. An unchanged file is recognized by Dropbox's own
  hash and not downloaded again.
- `api/launch-posts.php`, `syncLaunchPosts()` in `js/main.js`, the **Launch Posts** card in `js/project-form.js`.
- Pictures become JPEGs at most 1440 px wide. Borders take the color of the picture's own edges.

**Content app** (`launch_lib.php`)
- `ScheduleLaunchPost` creates the post, or replaces the waiting one with the same reference
  (`<project id>:<type>`, `posts.external_ref`). `MoveLaunchPost` changes its time or takes it off.
  `LaunchPostStatus` says where each one stands.
- `published_refs` remembers what went out, because a post is deleted once it publishes. A published reference
  is refused.
- A post someone set back to a draft or deleted there is left alone by date changes. Pressing the button
  schedules it again.

**Upload order:** the Content app first (its files, then sign in once so it can update its database), then the
tracker's files, then Diagnostics > Database for `080`.

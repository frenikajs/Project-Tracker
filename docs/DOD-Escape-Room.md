# Definition of Done — Online Escape Room

> **Online rooms only (Dec 27, 2026).** Escape Room is now a parent type with two
> children. Everything here is for **Online Escape Room**. A **Printable Escape
> Room** is a standard product: no Room #, beta or Access Live date, and the
> ordinary Definition of Done.

Escape Room projects work differently from everything else on the board. A room
is never sold on Etsy or Patreon, so it has **no** Etsy or Patreon release date,
access code, Etsy or Patreon listing, sequence link, or special page, and **no
Etsy revenue**. It also has **no Expansion Pack or Host Pack**. Instead it has a
**Room #**, a **beta testing window**, an **early release**, and an **access live
date**. Its revenue comes from the **Metrics** app, by Room #.

The rules below are enforced by `dodEscapeRoomReviewMissing()` and
`dodDoneMissing()` in `config/dod.php`, and mirrored in `js/dod.js` so the
form's checklist and the board show the same thing. The server checks them
again whenever a card moves to Review or Done, from the form, the board, or the
MCP connector.

---

## Escape Room fields

The form shows these when **Type** is set to **Online Escape Room**. They are stored
on `Details` (`sql/035_escape_room.sql`), except for Room Page.

| Field (on the form) | Stored as | What it is |
|---|---|---|
| **Room #** | `Details.roomNumber` | The room's number in the Metrics app. Must be a whole number of 1 or more, and **each room needs a different one**. The tracker won't save a number another project already uses. There's no limit on how many rooms you can have. |
| **Room Page** | `Projects.landingPage` | The room's public page. It's the Landing Page field under another name, so UTM campaign links work the same way. **Required for every escape room.** |
| **Beta Testing Window: Starts / Ends** | `Details.betaStartDate` / `betaEndDate` | When beta users test the room. The end date can't be before the start date. |
| **Early Release Date** | `Details.earlyReleaseDate` | When the room opens early. |
| **Early Release Price** | `Details.earlyReleasePrice` | The price during early release. |
| **Access Live Date** | `Details.accessLiveDate` | When the room opens to everyone. |

These fields still apply to rooms: **Price** (the regular price), **Dropbox**,
**Blurb**, the four **Marketing** flags, and everything else in Project Links &
Details.

The fields a room doesn't have are hidden for this type:

- **Etsy Release Date, Etsy Listing, Expansion Pack and Host Pack** are always
  hidden, and **saving a room clears them**. After the save, a message names
  anything that was removed. The tracker enforces this on every save (the
  form, the JSON import, and the board). The connector's `set_release_date`
  tool refuses to set dates on a room. This keeps rooms out of Metrics' Etsy
  product list, so nothing can file Etsy revenue under a room.
- **Patreon Release Date, Patreon Live, Patreon Listing, Access Code, Sequence
  Link and Special Page** are hidden while empty. If one already has a value
  saved, it stays visible so you can see it and clear it.

### Revenue

Revenue for a room appears in the revenue panel under Price, labeled
**Room #N revenue** (switched off for now; see [project-revenue.md](project-revenue.md)). It shows total revenue and sales, plus this month's
figures, all pulled live from the Metrics app using the **Room #**:

- The tracker's **Room #** is the room number in Metrics
  (`escape_room_daily.room_number`).
- The tracker's **project name** is the room's name in Metrics. Rename the
  project and the Metrics dashboard picks up the new name on its next refresh.
- Metrics shows a room on its daily entry form from the room's **Early Release
  Date** onward (or its **Access Live Date** if there's no early release).
- If the Room # is missing, the panel says so instead of showing $0.00.

---

## Review

A room can move to **Review** once beta testing is over and everything needed
to launch it has been filled in.

| Requirement | Met when |
|---|---|
| Room # | A Room # is set. |
| Room page | The Room Page field has a URL. |
| Price | A regular price is set. |
| Dropbox | The Dropbox field is filled in. |
| Blurb | The Blurb is filled in. |
| Beta testing window | Both the start and end dates are set. |
| **Beta testing finished** | The beta window's **end date is before today**. The last day of testing still counts as a testing day, so a room whose window ends today moves to Review tomorrow. |
| Early release date | Set. |
| Early release price | Set. |
| Access live date | Set. |

**Not required for rooms:** Etsy release date, Etsy listing, and Patreon Live.
Every other product type needs them before Review. Rooms don't, because they're
never sold on Etsy or Patreon.

## Done

Done includes **everything required for Review**, plus:

| Requirement | Met when |
|---|---|
| **Access live date reached** | The access live date is **today or earlier**. The room is live on its live date, so it can be marked Done that same day. |
| Pinterest | Ticked in the Marketing card. |
| Blog | Ticked. |
| Social media | Ticked. |
| Email | Ticked. |

"Today" means today in **America/Chicago**, the server's timezone, on both the
server and in the browser.

---

## Other things that work differently for rooms

- **Archiving.** A Done card normally archives 60 days after its Etsy release
  date. A room has no Etsy date, so it archives 60 days after its **Access Live
  Date**.
- **The grid's `!` badge.** Rooms aren't flagged for a missing Etsy listing,
  since they never have one. Canva, Dropbox, Mock-Ups and Pinterest still
  count.
- **The MCP connector.** For rooms, the "release overdue / release soon"
  warnings go by the **Access Live Date** instead of the Etsy date.
- **Create Landing Page** isn't offered for rooms, because nothing generates a
  room page. **Create UTM Links** works as usual once a Room Page is saved.
- **Metrics' Etsy product list** never includes rooms. Rooms have no Etsy
  release date, and the feed also excludes the Online Escape Room type outright.
  Rooms reach Metrics through a separate `rooms` list in the same feed
  (`api/released-projects.php`), and their revenue is never Etsy revenue.

# Project Tracker

A small internal Kanban/CRM-style tracker for **Frenika Devon** product launches — mystery games, puzzles, escape rooms, books and other products — and the registry of brands, product lines, platforms, seasons, events and giveaways the other apps read. Vanilla PHP + MySQL (PDO) backend, vanilla JS/HTML/CSS frontend, no framework, no build step, no package manager (besides one Composer dependency for the MCP connector — see below). Served by Apache on IONOS shared hosting.

For the full picture — purpose, feature tour, data model, JSON import specs, cross-app integrations, and the AI (MCP) connector — see **[docs/ABOUT_ProjectTracker.md](docs/ABOUT_ProjectTracker.md)**. To learn how to *use* it to grow the email list and revenue, start with **[docs/GROWTH_GUIDE.md](docs/GROWTH_GUIDE.md)**.

## What it does

- **Grid view** (`index.php`) — searchable/filterable project table with an edit/summary modal and JSON import.
- **Kanban board** (`board.php`) — drag-and-drop across `Backlog → Next → In Progress → Review → Done`, four swimlanes, a WIP limit of 3, blocked-card flags, and Definition-of-Done gates on forward moves.
- **Idea Board** (`ideas.php`) — ideas of any kind (product, marketing, business, app) in stage columns `New → Exploring → Ready → Parked`; one button turns an idea into a Backlog project. Claude can read, add and edit ideas through MCP.
- **Metrics dashboard** (`metrics.php`) — per-project and average dwell time and lead time, computed from a full status-change history.
- **Project form** (`project-form.php`) — create/edit projects, every store it sells on with its date and link, Definition-of-Done checklist, launch milestones that move with the release date, product image and video, campaign links, to-dos and action items. The sidebar holds the launch copy (Patreon posts, emails, Instagram launch posts, Pinterest pins, blog posts), each with Copy and ✓ Done.
- **Diagnostics** (`diagnostics.php`) — the to-do template manager, the product Types list, the app password, and **Database** (applies pending `sql/` migrations).
- **Registry** (`registry.php`) — brands & product lines, platforms & accounts, product-type defaults, seasons & holidays, events, giveaways, the yearly release plan (Planning), and Health.
- **Links** (`links.php`) — one-off `frenikadevon.com/go/<slug>` short links with per-platform tags and QR codes.
- **Publishing** — every Save updates the public shelves and hello.frenikadevon.com; buttons create landing pages, giveaway pages and Instagram launch posts.
- **JSON import** — creates/updates a project (and its Details) from a single JSON document; a "bundle" also sends marketing tasks, content-calendar posts, drafts, blog posts, a landing page and giveaways to the apps that own them, and Elimination / Combo Puzzle imports seed a puzzle record in the Puzzles app.
- **MCP connector** (`mcp.php`) — exposes the board and registry to Claude: 16 read tools (board snapshot, at-risk, stuck, next actions, project, registry, seasons, events, giveaways, campaigns, ideas) and 11 narrow write tools (release date, status, blocked, season/holiday dates, events, giveaways, ideas) behind the `tracker:write` scope.

## Requirements to run locally

- PHP 8.0+ with `pdo` and `pdo_mysql`.
- MySQL, with `sql/*.sql` migrations applied in order.
- Apache with `mod_rewrite` honoring `.htaccess` (only needed for the MCP `/.well-known/` routes and the unused SPA fallback — the app's own JS calls `api/*.php` directly).
- `composer install` only if you're touching the MCP connector (`vendor/logiscape/mcp-sdk-php` is committed to the repo, since deploys are manual file uploads with no Composer on the host).

There are no lint/test/build commands — this app has none. `GET /api/health.php` returns `{"status":"ok"}` and needs no auth; use it as a connectivity check.

## Deploying

Edit a file locally, upload it to the IONOS host. That's the entire deploy cycle — there is no CI/CD. Schema changes are `.sql` files in `sql/`: upload the folder and apply pending ones from **Diagnostics > Database**. Data-only files are run by hand.

## Docs

- [docs/ABOUT_ProjectTracker.md](docs/ABOUT_ProjectTracker.md) — full application overview: features, data model, JSON specs, automation, sibling-app integrations, API reference, AI connector.
- [docs/GROWTH_GUIDE.md](docs/GROWTH_GUIDE.md) — how to get full use of the app: launches, routines, and what each feature does for subscribers and revenue.
- [docs/MCP.md](docs/MCP.md) — deploying and connecting the Claude/MCP connector.
- [docs/import-project.md](docs/import-project.md) — the JSON Import format, field-by-field, including the multi-app bundle import.
- [docs/Registry_Spec.md](docs/Registry_Spec.md), [docs/Campaigns_Plan.md](docs/Campaigns_Plan.md), [docs/Launch_Posts_Plan.md](docs/Launch_Posts_Plan.md) — the registry, seasonal campaigns and Instagram launch posts.
- [docs/import-giveaway.md](docs/import-giveaway.md) — the giveaway import format.
- The rest of `docs/` covers one feature each; the full list is in §14 of the ABOUT guide.
- [CLAUDE.md](CLAUDE.md) — architecture notes and known issues, written for Claude Code / AI coding assistants working in this repo.

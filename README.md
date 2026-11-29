# Project Tracker

A small internal Kanban/CRM-style tracker for **Frenika Devon / Simply Creative Parties** product launches — mystery games, puzzles, and sequence experiences. Vanilla PHP + MySQL (PDO) backend, vanilla JS/HTML/CSS frontend, no framework, no build step, no package manager (besides one Composer dependency for the MCP connector — see below). Served by Apache on IONOS shared hosting.

For the full picture — purpose, feature tour, data model, JSON import specs, cross-app integrations, and the AI (MCP) connector — see **[docs/ABOUT_ProjectTracker.md](docs/ABOUT_ProjectTracker.md)**.

## What it does

- **Grid view** (`index.php`) — searchable/filterable project table with an edit/summary modal and JSON import.
- **Kanban board** (`board.php`) — drag-and-drop across `Backlog → Next → In Progress → Review → Done`, three swimlanes, a WIP limit of 3, blocked-card flags, and Definition-of-Done gates on forward moves.
- **Metrics dashboard** (`metrics.php`) — per-project and average dwell time and lead time, computed from a full status-change history.
- **Project form** (`project-form.php`) — create/edit projects, Definition-of-Done checklist, price/release-date history, per-project to-dos and action items, read-only "Important Dates" milestones.
- **Diagnostics** (`diagnostics.php`) — actually a to-do *template* manager (add/edit/reorder the checklist items every project inherits), not system diagnostics.
- **JSON import** — creates/updates a project (and its Details) from a single JSON document; a "bundle" variant also seeds marketing tasks and content-calendar posts in sibling apps, and Online Puzzle imports seed a puzzle record in the Puzzles app.
- **MCP connector** (`mcp.php`) — exposes the board **read-only** to Claude (board snapshot, at-risk projects, stuck projects, next-action recommendations, single-project lookup).

## Requirements to run locally

- PHP 8.0+ with `pdo` and `pdo_mysql`.
- MySQL, with `sql/*.sql` migrations applied in order.
- Apache with `mod_rewrite` honoring `.htaccess` (only needed for the MCP `/.well-known/` routes and the unused SPA fallback — the app's own JS calls `api/*.php` directly).
- `composer install` only if you're touching the MCP connector (`vendor/logiscape/mcp-sdk-php` is committed to the repo, since deploys are manual file uploads with no Composer on the host).

There are no lint/test/build commands — this app has none. `GET /api/health.php` returns `{"status":"ok"}` and needs no auth; use it as a connectivity check.

## Deploying

Edit a file locally, upload it to the IONOS host. That's the entire deploy cycle — there is no CI/CD. Schema changes are one-time `.sql` files in `sql/`, run by hand against the live database; there is no migration runner.

## Docs

- [docs/ABOUT_ProjectTracker.md](docs/ABOUT_ProjectTracker.md) — full application overview: features, data model, JSON specs, automation, sibling-app integrations, API reference, AI connector.
- [docs/MCP.md](docs/MCP.md) — deploying and connecting the Claude/MCP connector.
- [docs/import-project.md](docs/import-project.md) — the JSON Import format, field-by-field, including the multi-app bundle import.
- [CLAUDE.md](CLAUDE.md) — architecture notes and known issues, written for Claude Code / AI coding assistants working in this repo.

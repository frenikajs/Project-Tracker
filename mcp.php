<?php
// ============================================================
// Project Tracker — MCP endpoint.
//
// Runs on the same PHP-only IONOS shared hosting as the rest of the app: no
// Node, no separate service to deploy. Built on logiscape/mcp-sdk-php, which
// targets exactly this environment, and it calls lib/insights.php directly —
// no HTTP round-trip to api/*.php, just a shared PHP function.
//
// FIVE READ TOOLS AND THREE NARROW WRITE TOOLS. The reads answer questions; the
// writes do exactly three jobs — set a release date, move a column, set the
// blocked flag — and nothing else. There is deliberately no general-purpose
// "update project" tool: CRUD-by-AI is what makes a board untrustworthy, and
// price, listing, blurb and the Definition-of-Done flags feed Etsy revenue
// attribution, the DoD and the puzzle shelf, so a wrong edit there costs more
// than the convenience is worth. If a real need shows up, it gets its own
// narrow tool rather than widening one of these three.
//
// Every write goes through lib/project-write.php — the SAME functions
// api/projects.php runs on a form save, so the DoD gate, the WIP limit, the
// history tables and the reschedule all behave identically from either surface.
// Nothing in this file talks to the database directly.
//
// TWO auth styles are accepted, because Claude's surfaces differ:
//   * static bridge_token  — Claude Code / Desktop, which can send a header
//   * OAuth access token   — claude.ai's web connector, which cannot
//                            (see oauth.php and docs/MCP.md)
// Both arrive as `Authorization: Bearer <something>`; which one it is depends
// only on whether it matches the configured bridge_token.
//
// Deploy: upload this file, .htaccess, config/, lib/, oauth.php and vendor/
// (from `composer require logiscape/mcp-sdk-php`) — see docs/MCP.md.
// ============================================================

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/db.php';        // $pdo (main tracker DB)
require_once __DIR__ . '/lib/oauth.php';
require_once __DIR__ . '/lib/insights.php';
require_once __DIR__ . '/lib/project-write.php';   // the shared write path
require_once __DIR__ . '/lib/registry-feed.php';   // the registry (docs/Registry_Spec.md §8)
require_once __DIR__ . '/lib/campaigns.php';       // seasonal campaigns (docs/Campaigns_Plan.md)
require_once __DIR__ . '/lib/linked-db.php';
require_once __DIR__ . '/lib/ideas.php';           // the Idea Board (sql/075)

use Mcp\Server\McpServer;
use Mcp\Server\Transport\Http\FileSessionStore;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;

$config = require __DIR__ . '/config/mcp.php';

// The SDK's FileSessionStore writes one file per connector session and never
// deletes an expired one, so every Claude conversation that ever touched the
// tracker left a file in the temp dir for good. About one request in fifty
// sweeps out files untouched for a day (sessions expire after an hour).
function mcpSessionDir(): string {
    $dir = sys_get_temp_dir() . '/mcp_tracker_sessions';
    if (is_dir($dir) && random_int(1, 50) === 1) {
        $cutoff = time() - 86400;
        foreach (glob($dir . '/session-*.json') ?: [] as $file) {
            if (@filemtime($file) < $cutoff) @unlink($file);
        }
    }
    return $dir;
}

// Finding the Authorization header is the fiddly part on shared hosting:
//   - Apache/CGI often STRIPS Authorization before PHP sees it (it's reserved
//     for the server's own auth), so it must be re-injected by .htaccess into
//     HTTP_AUTHORIZATION — and mod_rewrite lands it in REDIRECT_HTTP_AUTHORIZATION.
//   - HTTP/2 lowercases every header name, so getallheaders() may hand back
//     'authorization', not 'Authorization'. Match case-insensitively.
// X-Api-Token is accepted as a fallback because custom headers survive hosts
// that eat Authorization entirely.
$headers   = function_exists('getallheaders') ? getallheaders() : [];
$header_ci = [];
foreach ($headers as $k => $v) { $header_ci[strtolower($k)] = $v; }

// Take the first NON-EMPTY source: SetEnvIf can define HTTP_AUTHORIZATION as an
// empty string, which would otherwise shadow the populated REDIRECT_ copy.
$auth = '';
foreach ([$header_ci['authorization'] ?? '',
          $_SERVER['HTTP_AUTHORIZATION'] ?? '',
          $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''] as $candidate) {
    if (trim((string)$candidate) !== '') { $auth = trim((string)$candidate); break; }
}
$x_token = $header_ci['x-api-token'] ?? ($_SERVER['HTTP_X_API_TOKEN'] ?? '');

$presented = preg_match('/^Bearer\s+(.+)$/i', $auth, $m) ? $m[1] : '';
$expected  = (string)($config['bridge_token'] ?? '');

// Either credential is enough: the static token (Claude Code / Desktop) or a
// live OAuth access token (claude.ai web — see oauth.php).
//
// The credential also decides WHAT the caller may do. The bridge token carries
// whatever config/mcp.php grants it; an OAuth token carries the scopes the
// consent screen actually issued — and a token issued before the write scope
// existed carries only tracker:read, so old connections stay read-only until
// they are reconnected. That is the correct outcome: a grant made when the
// screen said "it cannot change anything" must not widen itself.
$is_bridge = ($expected !== '' && $presented !== '' && hash_equals($expected, $presented))
          || ($expected !== '' && $x_token !== '' && hash_equals($expected, (string)$x_token));

$granted_scope = null;
if ($is_bridge) {
    $bridge_scopes = $config['bridge_scopes'] ?? [OAUTH_SCOPE_READ, OAUTH_SCOPE_WRITE];
    $granted_scope = implode(' ', array_map('strval', (array)$bridge_scopes));
} elseif ($presented !== '') {
    $granted_scope = oauth_access_token_scope($pdo, $presented);
}

$ok = $granted_scope !== null;

if (!$ok) {
    http_response_code(401);
    header('Content-Type: application/json');
    // RFC 9728: this header is how an MCP client discovers WHERE to log in.
    // Without it, claude.ai has nothing to go on and its OAuth attempt fails.
    header('WWW-Authenticate: Bearer realm="project-tracker", '
        . 'resource_metadata="' . oauth_base_url($config) . '/.well-known/oauth-protected-resource"');
    // Report only WHICH auth sources arrived, never their values — enough to
    // tell "the host ate the header" apart from "the token is wrong".
    echo json_encode([
        'error' => 'Unauthorized',
        'auth_sources_seen' => [
            'getallheaders_authorization' => isset($header_ci['authorization']),
            'HTTP_AUTHORIZATION'          => isset($_SERVER['HTTP_AUTHORIZATION']),
            'REDIRECT_HTTP_AUTHORIZATION' => isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']),
            'x_api_token'                 => $x_token !== '',
            'bridge_token_configured'     => $expected !== '',
        ],
    ]);
    exit;
}

/** Wrap any payload as the single pretty-printed JSON block a tool returns. */
function tracker_result($data): CallToolResult {
    return new CallToolResult(
        content: [new TextContent(text: json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))]
    );
}

/**
 * The refusal a write tool returns when the connection was only granted read
 * access — or null when it may proceed.
 *
 * Deliberately NOT a silent 403: the caller can't tell a permissions problem
 * from a broken tool, and the person reading the answer needs to know the fix
 * is one visible step (reconnect, and tick the box). Every connection made
 * before the write scope existed lands here, which is correct — it was approved
 * on a screen that promised nothing would change.
 */
function tracker_write_denied(?string $granted): ?array {
    if (oauth_scope_has($granted, OAUTH_SCOPE_WRITE)) return null;
    return [
        'ok'    => false,
        'error' => 'This connection has read-only access to the project board. '
                 . 'Nothing was changed. To allow changes, reconnect the Project Tracker '
                 . 'connector and tick "Also allow it to make changes" on the approval '
                 . 'screen (or, for Claude Code / Desktop, add "tracker:write" to bridge_scopes '
                 . 'in config/mcp.php).',
        'neededScope'  => OAUTH_SCOPE_WRITE,
        'grantedScope' => $granted ?? '',
    ];
}

try {
    $server = new McpServer('frenika-project-tracker');

    $server
        // ── The whole board, with every health signal already computed ───────
        ->tool(
            'get_board_snapshot',
            'The entire Kanban board in one call: every active project with its column, '
                . 'lane, days-in-status, blocked flag, release date, Definition-of-Done gaps, '
                . 'open to-dos, marketing milestones, and a computed risk list. Also returns '
                . 'column counts, WIP usage against the limit of 3, and average lead time. '
                . 'Read-only. Done projects are excluded unless include_done is true, and '
                . 'projects parked in the Icebox are excluded unless include_icebox is true — '
                . 'both are still counted in the column totals. An iced project is one that has '
                . 'already been deliberately deferred, so its risks are not news.',
            function (bool $include_done = false, bool $include_icebox = false) use ($pdo, $config): CallToolResult {
                return tracker_result(build_board_snapshot($pdo, $config, [
                    'include_done'   => $include_done,
                    'include_icebox' => $include_icebox,
                ]));
            }
        )

        // ── Falling behind ──────────────────────────────────────────────────
        ->tool(
            'get_at_risk_projects',
            'Projects that are falling behind, most at risk first. Flags overdue release '
                . 'dates, releases landing soon with Definition-of-Done items still missing, '
                . 'blocked cards (especially ones holding a WIP slot), past-due marketing '
                . 'milestones, and cards stuck in a column too long. Each project carries a '
                . 'plain-English list of exactly why it is flagged. Read-only.',
            function () use ($pdo, $config): CallToolResult {
                $snapshot = build_board_snapshot($pdo, $config);
                return tracker_result([
                    'generatedAt' => $snapshot['generatedAt'],
                    'summary'     => $snapshot['summary'],
                    'thresholds'  => $snapshot['thresholds'],
                    'projects'    => projects_at_risk($snapshot),
                ]);
            }
        )

        // ── Stuck in a column too long ──────────────────────────────────────
        ->tool(
            'get_stuck_projects',
            'Projects that have sat in the same Kanban column past its threshold '
                . '(Next 21 days, In Progress 14, Review 7 by default), longest-sitting first. '
                . 'Returns how long each has been parked, when it entered the column, and what '
                . 'is standing between it and the next column. Read-only.',
            function () use ($pdo, $config): CallToolResult {
                $snapshot = build_board_snapshot($pdo, $config);
                return tracker_result([
                    'generatedAt' => $snapshot['generatedAt'],
                    'thresholds'  => $snapshot['thresholds']['staleDays'],
                    'board'       => $snapshot['board'],
                    'projects'    => projects_stuck($snapshot),
                ]);
            }
        )

        // ── What to work on next ────────────────────────────────────────────
        ->tool(
            'get_next_actions',
            'What to work on next, as a ranked list with the reasoning shown. Follows how a '
                . 'Kanban board is meant to be worked: unblock and finish what is already in '
                . 'flight before pulling anything new, and only pull from Next when a WIP slot '
                . 'is genuinely free. Each entry gives the project, the action, why it ranks '
                . 'there, and the concrete next steps (missing Definition-of-Done items, open '
                . 'to-dos, overdue milestones). Read-only.',
            function (int $limit = 5) use ($pdo, $config): CallToolResult {
                $snapshot = build_board_snapshot($pdo, $config);
                return tracker_result([
                    'generatedAt'     => $snapshot['generatedAt'],
                    'board'           => $snapshot['board'],
                    'recommendations' => recommend_next_actions($snapshot, max(1, min(20, $limit))),
                ]);
            }
        )

        // ── One project in full ─────────────────────────────────────────────
        ->tool(
            'get_project',
            'Everything known about one project, looked up by numeric project ID, by slug, or '
                . 'by a partial name match. Includes its column history timings, Definition-of-Done '
                . 'gaps for both Review and Done, open to-dos, marketing action items, milestone '
                . 'dates, and its risk list. Read-only.',
            function (string $query) use ($pdo, $config): CallToolResult {
                $snapshot = build_board_snapshot($pdo, $config, ['include_done' => true]);
                $needle   = strtolower(trim($query));

                $match = null;
                foreach ($snapshot['projects'] as $p) {
                    if ((string)$p['projectID'] === $needle
                        || strtolower((string)$p['slug']) === $needle
                        || strtolower($p['projectName']) === $needle) {
                        $match = $p;
                        break;
                    }
                }
                if ($match === null) {   // fall back to a substring match on the name
                    foreach ($snapshot['projects'] as $p) {
                        if ($needle !== '' && str_contains(strtolower($p['projectName']), $needle)) {
                            $match = $p;
                            break;
                        }
                    }
                }
                if ($match === null) {
                    return tracker_result([
                        'error'      => 'No project matched "' . $query . '".',
                        'candidates' => array_map(
                            fn($p) => ['projectID' => $p['projectID'], 'projectName' => $p['projectName'], 'status' => $p['status']],
                            $snapshot['projects']
                        ),
                    ]);
                }
                return tracker_result($match);
            }
        )

        // ════════════════════════════════════════════════════════════════════
        // WRITE TOOLS. Three of them, each doing one job.
        //
        // Every one calls lib/project-write.php — the same functions a form
        // save runs — so the Definition-of-Done gate, the WIP limit, the
        // history tables and the reschedule behave identically whether a card
        // moved because somebody dragged it or because somebody asked for it in
        // a chat. The only difference on the record is the history row's
        // changedBy, which says 'AI'.
        //
        // Each returns the PREVIOUS value alongside the new one, so any single
        // write is undoable with one follow-up call — the result even spells
        // that call out in `undo`.
        // ════════════════════════════════════════════════════════════════════

        // ── Move a release date ─────────────────────────────────────────────
        ->tool(
            'set_release_date',
            'Set or clear a project\'s Etsy release date and/or its Patreon release date. '
                . 'Dates are YYYY-MM-DD, or "none" to clear one; at least one of the two is '
                . 'required, and a date you leave out is left exactly as it was. '
                . 'THIS RESCHEDULES THE WHOLE PLAN, the same way the form does: every '
                . 'Important Dates milestone moves with the anchor it was measured from '
                . '(Patreon-named milestones follow the Patreon date, everything else follows '
                . 'Etsy), and the project\'s incomplete action items in the Priorities app '
                . 'shift as a block. The change is logged to ReleaseDateHistory. Returns the '
                . 'previous and new values for both dates, plus exactly what was rescheduled.',
            function (string $project, ?string $release_date = null, ?string $patreon_release_date = null)
                use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(writeSetReleaseDates($pdo, $project, $release_date, $patreon_release_date));
            },
            inputSchema: [
                'properties' => [
                    'project'      => ['type' => 'string', 'description' => 'Project id, slug, or name (a partial name works when it matches only one project).'],
                    'release_date' => ['type' => 'string', 'description' => 'The ETSY release date as YYYY-MM-DD, or "none" to clear it. Omit to leave it unchanged.'],
                    'patreon_release_date' => ['type' => 'string', 'description' => 'The PATREON release date as YYYY-MM-DD, or "none" to clear it. Omit to leave it unchanged.'],
                ],
                'required' => ['project'],
            ]
        )

        // ── Move a card between columns ─────────────────────────────────────
        ->tool(
            'move_status',
            'Move a project to a different Kanban column: Icebox, Backlog, Next, In Progress, '
                . 'Review, or Done. Icebox is the parked column, off the board — it holds work '
                . 'deferred past the current horizon, and moving a card there is how you clear '
                . 'the Backlog without losing anything; move it back to Backlog to pick it up. '
                . 'Runs the exact same gate a board drag runs — a blocked card cannot '
                . 'advance, Review and Done require their Definition-of-Done items, and In '
                . 'Progress is capped at the WIP limit. A move that fails the gate writes '
                . 'NOTHING and comes back with the specific missing items listed. '
                . 'force:true bypasses the readiness gate for the one case it was never built '
                . 'for — sending a card BACKWARDS because a launch was postponed — and that '
                . 'bypass is recorded distinctly in the status history. It does not bypass the '
                . 'WIP limit. Returns the previous and new column.',
            function (string $project, string $status, bool $force = false)
                use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(writeMoveStatus($pdo, $project, $status, $force));
            },
            inputSchema: [
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Project id, slug, or name (a partial name works when it matches only one project).'],
                    'status'  => ['type' => 'string', 'description' => 'The column to move it to.', 'enum' => KANBAN_STATUSES],
                    'force'   => ['type' => 'boolean', 'description' => 'Bypass the Definition-of-Done and blocked gates. Intended for moving a card BACK after a postponement; logged as a forced move. Never bypasses the WIP limit.'],
                ],
                'required' => ['project', 'status'],
            ]
        )

        // ── Block / unblock ─────────────────────────────────────────────────
        ->tool(
            'set_blocked',
            'Set or clear a project\'s blocked flag. A reason is required when blocking — it '
                . 'is what the board shows and what get_at_risk_projects reports, and a blocker '
                . 'nobody can describe is one nobody can clear. Unblocking clears the reason '
                . 'with it. A blocked card cannot advance a column until it is unblocked. '
                . 'Returns the previous and new state.',
            function (string $project, bool $blocked, ?string $reason = null)
                use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(writeSetBlocked($pdo, $project, $blocked, $reason));
            },
            inputSchema: [
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Project id, slug, or name (a partial name works when it matches only one project).'],
                    'blocked' => ['type' => 'boolean', 'description' => 'true to block the card, false to unblock it.'],
                    'reason'  => ['type' => 'string', 'description' => 'Why it is blocked — required when blocked is true, ignored when clearing.'],
                ],
                'required' => ['project', 'blocked'],
            ]
        )

        // ════════════════════════════════════════════════════════════════════
        // THE REGISTRY (docs/Registry_Spec.md §8). Brands, channels, platforms,
        // product types, seasons (date ranges) and holidays (dates): the names
        // every skill must use. A skill calls get_registry once, checks every
        // name it is about to write with ONE resolve_names call, and stops on
        // an unknown. All read-only except set_season_range / set_holiday_date.
        // Same functions as the token feed (lib/registry-feed.php).
        // ════════════════════════════════════════════════════════════════════

        ->tool(
            'get_registry',
            'The whole registry in one call: the umbrella (Frenika Devon) with its website, the three brands, every '
                . 'channel (product line) with its brand, website (its own, else its brand website), front door, lifecycle (dormant channels '
                . 'raise no warnings), aliases (MailerLite group name and ID, Metrics keys, legacy '
                . 'names) and accounts (own, inherited from the brand or the umbrella), every '
                . 'platform (group: sales / social / owned media, kind, automation, character limit, needs-image, UTM source/medium), every '
                . 'product type (parent, Definition-of-Done profile, release spine, engine, default '
                . 'channel and platforms, legacy names), every season with its current-or-next date '
                . 'range, peak and listing window and its holidays with dates, the giveaways of the '
                . 'next 120 days, and the giveaway entry-action rules. Pass app (e.g. '
                . 'content_generator) to get each name as that app must write it (appName). Read-only.',
            function (?string $app = null) use ($pdo): CallToolResult {
                if (!registryReady($pdo)) return tracker_result(['ok' => false, 'error' => registrySchemaHint($pdo) ?? 'The registry is not set up.']);
                return tracker_result(registryFeedResource($pdo, 'all', ['app' => $app]));
            },
            inputSchema: [
                'properties' => [
                    'app' => ['type' => 'string', 'description' => 'Optional consumer name (content_generator, priorities, planner, metrics, blog, landing, puzzles, escapes, calculator) to resolve app-specific names.'],
                ],
            ]
        )

        ->tool(
            'resolve_names',
            'Check every brand, channel, platform, product type, season, holiday or product name '
                . 'you are about to write, in ONE call, BEFORE writing any file. Each item comes back '
                . 'with status: exact (use appName), alias (use appName), legacy (an old name: use '
                . 'canonical and mention the correction once), suggest (a near miss: use the '
                . 'suggestion only if it is clearly what was meant), or unknown (STOP and ask Frenika; '
                . 'never write the unresolved string). A channel name given as a brand resolves to its '
                . 'brand (legacy). A holiday given as a season resolves to its season (alias). '
                . '"Frenika Devon" is a valid brand value for business-level tasks. Read-only.',
            function (array $items) use ($pdo): CallToolResult {
                if (!registryReady($pdo)) return tracker_result(['ok' => false, 'error' => registrySchemaHint($pdo) ?? 'The registry is not set up.']);
                $types = ['brand', 'channel', 'platform', 'product_type', 'season', 'holiday', 'product'];
                $out = [];
                foreach (array_slice($items, 0, 200) as $i => $item) {
                    $type  = is_array($item) ? (string)($item['type'] ?? '') : '';
                    $value = is_array($item) ? (string)($item['value'] ?? '') : '';
                    if (!in_array($type, $types, true)) {
                        $out[] = ['index' => $i, 'type' => $type, 'value' => $value, 'status' => 'unknown', 'error' => 'type must be one of ' . implode(', ', $types)];
                        continue;
                    }
                    $r = registryResolve($pdo, $type, $value, isset($item['app']) ? (string)$item['app'] : null);
                    $out[] = ['index' => $i, 'type' => $type, 'value' => $value] + $r;
                }
                $bad = array_filter($out, fn($r) => $r['status'] === 'unknown');
                return tracker_result(['ok' => !$bad, 'unknownCount' => count($bad), 'results' => $out]);
            },
            inputSchema: [
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'description' => 'Every name to check.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type'  => ['type' => 'string', 'enum' => ['brand', 'channel', 'platform', 'product_type', 'season', 'holiday', 'product']],
                                'value' => ['type' => 'string'],
                                'app'   => ['type' => 'string', 'description' => 'Optional consumer, e.g. content_generator.'],
                            ],
                            'required' => ['type', 'value'],
                        ],
                    ],
                ],
                'required' => ['items'],
            ]
        )

        ->tool(
            'get_product_readiness',
            'What one product is still missing before any marketing may be generated for it: '
                . 'channel, product type, anchor date, price, hook, audience, the channel\'s front door, '
                . 'a release platform, and (when it has a season) that season\'s date range. If the '
                . 'missing list is not empty, list the gaps and ask; never invent a hook or audience. '
                . 'Also returns the anchor date T (Etsy release date, else the earliest planned launch '
                . 'elsewhere, else the early release date, else the access-live date), the effective '
                . 'release spine, every release platform, phases (beta / early access / live / price '
                . 'change for escape rooms, Calculator and Licence), brand, channel, engine, the front '
                . 'door and the season with its range and holidays. Look up by id, slug or name. Read-only.',
            function (string $project) use ($pdo): CallToolResult {
                if (!registryReady($pdo)) return tracker_result(['ok' => false, 'error' => registrySchemaHint($pdo) ?? 'The registry is not set up.']);
                $found = findProjectForWrite($pdo, $project);
                if (!$found['ok']) return tracker_result($found);
                $row = registryProductRow($pdo, (int)$found['project']['projectID']);
                return tracker_result(['ok' => true] + registryProductPayload($pdo, $row));
            },
            inputSchema: [
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Project id, slug, or name (a partial name works when it matches only one project).'],
                ],
                'required' => ['project'],
            ]
        )

        ->tool(
            'get_seasons',
            'Seasons (date ranges a product is made for; what a project links to) with their range '
                . 'for a year, where the range came from (rule, manual, missing, none), the peak '
                . 'holiday, and the listing window (seasonal listings go live 6 to 10 weeks before the '
                . 'peak), each with its holidays and their dates. With within_days instead, only the '
                . 'seasons and holidays that touch the next N days. If a range or the peak holiday\'s '
                . 'date is missing, stop and ask Frenika to enter it (set_season_range / '
                . 'set_holiday_date, or Registry > Seasons & Holidays). Read-only.',
            function (?int $year = null, ?int $within_days = null) use ($pdo): CallToolResult {
                if ($within_days !== null) {
                    $today = date('Y-m-d');
                    return tracker_result(['ok' => true, 'from' => $today] + registrySeasonWindow($pdo, $today, seasonAddDays($today, max(1, min(730, $within_days)))));
                }
                $y = $year ?? (int)date('Y');
                return tracker_result(['ok' => true, 'year' => $y, 'seasons' => seasonCalendar($pdo, $y)]);
            },
            inputSchema: [
                'properties' => [
                    'year'        => ['type' => 'integer', 'description' => 'The year whose ranges to return (default this year).'],
                    'within_days' => ['type' => 'integer', 'description' => 'Instead: only what touches the next N days.'],
                ],
            ]
        )

        ->tool(
            'get_events',
            'Dated occasions Frenika attends (pop-ups, markets, live events) between from and to '
                . '(default 30 days ago to 120 days ahead), with brand, dates, venue, status and the '
                . 'mini-spine state. needs_plan=true returns only booked events whose post copy has not '
                . 'been drafted yet. Read-only.',
            function (?string $from = null, ?string $to = null, ?string $type = null, bool $needs_plan = false) use ($pdo): CallToolResult {
                $today = date('Y-m-d');
                return tracker_result(['ok' => true, 'events' => registryEventsList($pdo,
                    feedDateParam($from) ?? seasonAddDays($today, -30), feedDateParam($to) ?? seasonAddDays($today, 120), $type, $needs_plan)]);
            },
            inputSchema: [
                'properties' => [
                    'from'       => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'to'         => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'type'       => ['type' => 'string', 'enum' => ['popup', 'market', 'live_event', 'other']],
                    'needs_plan' => ['type' => 'boolean'],
                ],
            ]
        )

        ->tool(
            'get_giveaways',
            'Giveaways (list-growth prize draws: an email sign-up into the channel\'s MailerLite group '
                . 'plus optional comment / tag / share entries) between from and to (default 30 days '
                . 'ago to 120 ahead): kind, brand, channel, prize, dates, status, entry group, entry URL '
                . 'and share link, rules URL, eligibility, and the entry actions each marked allowed or '
                . 'not by the platform rules. needs_plan: tasks not created yet; needs_copy: posts not '
                . 'drafted yet. Copy may only ask for actions marked allowed, in their stored wording. '
                . 'Never contains entrant data. Visits and entries are in get_giveaway_stats. Read-only.',
            function (?string $from = null, ?string $to = null, ?string $status = null, bool $needs_plan = false, bool $needs_copy = false) use ($pdo): CallToolResult {
                $today = date('Y-m-d');
                $statuses = $status ? array_values(array_filter(array_map('trim', explode(',', $status)))) : null;
                return tracker_result(['ok' => true, 'giveaways' => registryGiveawaysList($pdo,
                    feedDateParam($from) ?? seasonAddDays($today, -30), feedDateParam($to) ?? seasonAddDays($today, 120),
                    $statuses, $needs_plan, $needs_copy), 'giveawayRules' => giveawayRules()]);
            },
            inputSchema: [
                'properties' => [
                    'from'       => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'to'         => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'status'     => ['type' => 'string', 'description' => 'Comma list of planned, live, drawn, delivered, cancelled.'],
                    'needs_plan' => ['type' => 'boolean'],
                    'needs_copy' => ['type' => 'boolean'],
                ],
            ]
        )

        ->tool(
            'get_giveaway_stats',
            'How each giveaway is doing: its status (planned, live, drawn, delivered, cancelled) and the '
                . 'statistics frenikadevon.com counts on its entry page: page visits, unique visitors, people '
                . 'who entered, how many of them were new to the mailing list, entryRate (% of unique visitors '
                . 'who entered), the same split by source (the link\'s utm_source, else the referring site, '
                . 'else "direct") and by day (Central time). Pass giveaway (slug or id) for one, whatever its '
                . 'dates; otherwise every giveaway between from and to (default 30 days ago to 120 ahead). '
                . 'counted=false means no visit has been counted yet. If statistics.available is false the '
                . 'counts could not be read and statistics.reason says why; the statuses are still right. '
                . 'Counts only: never entrant or visitor data. Read-only.',
            function (?string $giveaway = null, ?string $from = null, ?string $to = null) use ($pdo): CallToolResult {
                require_once __DIR__ . '/lib/giveaway-stats.php';
                $today = date('Y-m-d');
                try {
                    return tracker_result(['ok' => true] + giveawayStatsList($pdo,
                        feedDateParam($from) ?? seasonAddDays($today, -30), feedDateParam($to) ?? seasonAddDays($today, 120), $giveaway));
                } catch (InvalidArgumentException $e) {
                    return tracker_result(['ok' => false, 'error' => $e->getMessage()]);
                }
            },
            inputSchema: [
                'properties' => [
                    'giveaway' => ['type' => 'string', 'description' => 'Slug or id of one giveaway.'],
                    'from'     => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'to'       => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                ],
            ]
        )

        ->tool(
            'get_campaign',
            'The seasonal campaign a product belongs to, and the promotion tasks already planned in it. '
                . 'A campaign is brand + season + year ("Halloween 2026 · Simply Creative Puzzles"); an '
                . 'Anytime product (or one with no season) is grouped by brand + launch month. Promotion work '
                . 'is done once per campaign: a Marketing Timeline item with campaign_kind + campaign_step JOINS '
                . 'an open task with the same step whose dueDate is inside the item\'s campaign_window, instead '
                . 'of stacking a new one (email and giveaway tasks only within the same productLine; social '
                . 'tasks brand-wide). Filming days are listed (kind filming) so a new product can book its own '
                . 'session near them; they are never shared. Call this before load-balancing a timeline: write '
                . 'a joining row on the existing task\'s dueDate. Pass project (id, slug or name) for a product '
                . 'in the tracker; for one not imported yet pass product_line, season and launch_date instead. '
                . 'Each task: kind, step, title, dueDate, productLine, products, status (open / done / deleted). '
                . 'Read-only.',
            function (?string $project = null, ?string $product_line = null, ?string $season = null, ?string $launch_date = null) use ($pdo): CallToolResult {
                if (!campaignsReady($pdo)) return tracker_result(['ok' => false, 'error' => 'Campaigns are not set up: run sql/071_campaigns.sql under Diagnostics > Database.']);
                $found = null;
                if ($project !== null && trim($project) !== '') {
                    $f = findProjectForWrite($pdo, $project);
                    if ($f['ok']) $found = (int)$f['project']['projectID'];
                    elseif (($product_line ?? '') === '') return tracker_result($f);
                }
                if ($found !== null) {
                    $c = campaignForProject($pdo, $found, $launch_date);
                } else {
                    if (trim((string)$product_line) === '') return tracker_result(['ok' => false, 'error' => 'Pass project, or product_line with season and launch_date.']);
                    $r = registryResolve($pdo, 'channel', (string)$product_line);
                    if (!in_array($r['status'], ['exact', 'alias', 'legacy'], true)) {
                        return tracker_result(['ok' => false, 'error' => "\"$product_line\" is not a product line" . ($r['suggestions'] ? ' (did you mean "' . $r['suggestions'][0] . '"?)' : '') . '.']);
                    }
                    $line = campaignLine($pdo, (int)$r['id']);
                    $key = null;
                    if ($season !== null && trim($season) !== '') {
                        $sr = seasonResolve($pdo, $season);
                        if (!in_array($sr['status'], ['exact', 'alias'], true)) return tracker_result(['ok' => false, 'error' => "\"$season\" is not a season."]);
                        $key = $sr['key'];
                    }
                    $c = $line ? campaignBuild($pdo, $line, $key, $launch_date) : ['ok' => false, 'reason' => 'That product line no longer exists.'];
                }
                if (!$c['ok']) return tracker_result(['ok' => false, 'error' => $c['reason']]);
                $prio = null;
                $note = null;
                try { $prio = linkedDb('priorities'); } catch (Throwable $e) { $note = 'Priorities could not be reached, so task status is missing.'; }
                $out = ['ok' => true, 'productLine' => $c['channelName'], 'launchDate' => $c['launchDate']] + campaignSummary($pdo, $c, $prio);
                if ($note) $out['note'] = $note;
                return tracker_result($out);
            },
            inputSchema: [
                'properties' => [
                    'project'      => ['type' => 'string', 'description' => 'Project id, slug or name, for a product already in the tracker.'],
                    'product_line' => ['type' => 'string', 'description' => 'The product line (channel), for a product not imported yet.'],
                    'season'       => ['type' => 'string', 'description' => 'Season key or name (a holiday works); omit or "anytime" to group by launch month.'],
                    'launch_date'  => ['type' => 'string', 'description' => 'YYYY-MM-DD, the first public release (not Patreon early access).'],
                ],
            ]
        )

        ->tool(
            'get_upcoming_dates',
            'One merged, date-sorted list of everything coming in the next N days (default 120): '
                . 'season starts and ends and listing windows, holidays, events, Etsy / Patreon / other '
                . 'platform release dates, phase starts and price changes, giveaway open / close / draw '
                . 'dates, and evergreen pushes due (first Monday of the month, or of the quarter). Use it '
                . 'before proposing any schedule so nothing collides. Read-only.',
            function (int $days = 120) use ($pdo): CallToolResult {
                return tracker_result(['ok' => true] + registryUpcomingDates($pdo, $days));
            },
            inputSchema: [
                'properties' => [
                    'days' => ['type' => 'integer', 'description' => 'How many days ahead (1 to 730, default 120).'],
                ],
            ]
        )

        ->tool(
            'get_registry_health',
            'The registry\'s warnings, each with a suggested fix: seasons or holidays with no date, '
                . 'a season listing window opening with nothing planned, channels with no front door or '
                . 'no social account (dormant channels excluded), pending accounts, products with no '
                . 'channel, products launching within 45 days that are not ready for marketing, two '
                . 'launches in the same week, a price change with no task, and more. Any skill that '
                . 'writes a strategy or timeline weaves these into its summary. Read-only.',
            function () use ($pdo): CallToolResult {
                $rows = registryHealth($pdo);
                return tracker_result(['ok' => true, 'warnCount' => count(array_filter($rows, fn($h) => $h['severity'] === 'warn')), 'health' => $rows]);
            }
        )

        ->tool(
            'set_season_range',
            'Enter (or clear) one season\'s date range for one year. A range entered here always wins '
                . 'over the season\'s rule; leave start_date out to go back to the rule. dry_run=true '
                . 'shows what would change and writes nothing. Returns the previous and new range and '
                . 'the call that undoes it. Needs write access.',
            function (string $season, int $year, ?string $start_date = null, ?string $end_date = null, bool $dry_run = false)
                use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(registrySetSeasonOrHolidayDate($pdo, 'season', $season, $year, $start_date, $end_date, 'AI', $dry_run));
            },
            inputSchema: [
                'properties' => [
                    'season'     => ['type' => 'string', 'description' => 'Season key or label, e.g. back-to-school.'],
                    'year'       => ['type' => 'integer', 'description' => 'The year the range starts in.'],
                    'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Omit to clear (back to the rule).'],
                    'end_date'   => ['type' => 'string', 'description' => 'YYYY-MM-DD (required with start_date).'],
                    'dry_run'    => ['type' => 'boolean'],
                ],
                'required' => ['season', 'year'],
            ]
        )

        ->tool(
            'set_holiday_date',
            'Enter (or clear) one holiday\'s date for one year, e.g. Back to School, which has no rule. '
                . 'A date entered here always wins over the holiday\'s rule; leave start_date out to go '
                . 'back to the rule. end_date is only for a span (like Christmas Advent). dry_run=true '
                . 'shows what would change and writes nothing. Returns the previous and new date and the '
                . 'call that undoes it. Needs write access.',
            function (string $holiday, int $year, ?string $start_date = null, ?string $end_date = null, bool $dry_run = false)
                use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(registrySetSeasonOrHolidayDate($pdo, 'holiday', $holiday, $year, $start_date, $end_date, 'AI', $dry_run));
            },
            inputSchema: [
                'properties' => [
                    'holiday'    => ['type' => 'string', 'description' => 'Holiday key or name, e.g. back-to-school-day.'],
                    'year'       => ['type' => 'integer'],
                    'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Omit to clear (back to the rule).'],
                    'end_date'   => ['type' => 'string', 'description' => 'YYYY-MM-DD, only for a span.'],
                    'dry_run'    => ['type' => 'boolean'],
                ],
                'required' => ['holiday', 'year'],
            ]
        )

        // ── Events and giveaways: writes (lib/events-giveaways.php, the same
        // writer the Registry page uses). All need write access, stamp the
        // actor 'AI' in the change log, support dry_run and return an undo.
        ->tool(
            'add_event',
            'Add a dated occasion Frenika attends (a pop-up, market or live event). A booked event gets its '
                . 'Priorities tasks at once (announce T-14, capture-kit check T-10, countdown T-3, Stories each day, '
                . 'recap the day after), filed under the event name with durations. Only add an event Frenika has '
                . 'confirmed. dry_run=true shows what would be saved. Needs write access.',
            function (string $name, string $start_date, ?string $type = null, ?string $brand = null, ?string $end_date = null,
                      ?string $start_time = null, ?string $end_time = null, ?string $venue = null, ?string $city = null,
                      ?string $status = null, ?string $notes = null, bool $dry_run = false) use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                $data = array_filter(['name' => $name, 'startDate' => $start_date, 'type' => $type, 'brand' => $brand, 'endDate' => $end_date,
                    'startTime' => $start_time, 'endTime' => $end_time, 'venue' => $venue, 'city' => $city,
                    'status' => $status, 'notes' => $notes], fn($v) => $v !== null);
                $r = eventSave($pdo, $data, 'AI', $dry_run);
                if (!empty($r['ok']) && empty($r['dryRun'])) $r['undo'] = 'Set the event to cancelled on Registry > Events (and remove its open tasks).';
                return tracker_result($r);
            },
            inputSchema: [
                'properties' => [
                    'name' => ['type' => 'string'], 'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'type' => ['type' => 'string', 'enum' => array_keys(EVENT_TYPES)],
                    'brand' => ['type' => 'string', 'description' => 'Brand name; default Simply Art & Designs.'],
                    'end_date' => ['type' => 'string'], 'start_time' => ['type' => 'string', 'description' => 'HH:MM'],
                    'end_time' => ['type' => 'string'], 'venue' => ['type' => 'string'], 'city' => ['type' => 'string'],
                    'status' => ['type' => 'string', 'enum' => array_keys(EVENT_STATUSES), 'description' => 'Default booked.'],
                    'notes' => ['type' => 'string'], 'dry_run' => ['type' => 'boolean'],
                ],
                'required' => ['name', 'start_date'],
            ]
        )

        ->tool(
            'mark_event_copy_drafted',
            'Record that the posts for an event have been drafted (after sending them as post_drafts), so '
                . 'get_events(needs_plan=true) stops listing it. drafted=false clears it. Needs write access.',
            function (int $event_id, bool $drafted = true, bool $dry_run = false) use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(eventSetCopyDrafted($pdo, $event_id, $drafted, 'AI', $dry_run));
            },
            inputSchema: [
                'properties' => ['event_id' => ['type' => 'integer'], 'drafted' => ['type' => 'boolean'], 'dry_run' => ['type' => 'boolean']],
                'required' => ['event_id'],
            ]
        )

        ->tool(
            'add_giveaway',
            'Create a giveaway Frenika has APPROVED (never propose one by creating it). Names are resolved '
                . 'like resolve_names: channel (whose list it grows; dormant channels are refused), linked_product '
                . '(launch_teaser), season (seasonal), prize_products (one or more catalog products; each winner gets all of them; '
                . 'prize_product for just one) or prize_text (a prize that is not a product). The entry group '
                . 'is the channel\'s MailerLite group. Defaults: slug giveaway-<title>, draw = end + 1. Saving '
                . 'with entry_url creates the share link frenikadevon.com/go/giveaway-<slug>, and a complete planned '
                . 'giveaway gets its Priorities tasks. entry_actions: [{platform, action (comment, tag_friend, '
                . 'share, like, follow), bonus_entries, instruction, url}], using only actions get_giveaways marks allowed. '
                . 'Returns warnings (e.g. the draw is after the product\'s T-8). dry_run=true writes nothing. Needs write access.',
            function (string $title, string $channel, string $start_date, string $end_date, ?string $kind = null,
                      ?string $prize_product = null, ?array $prize_products = null, ?string $prize_text = null, ?string $prize_kind = null, ?int $winner_count = null,
                      ?string $slug = null, ?string $linked_product = null, ?string $season = null, ?string $draw_date = null,
                      ?string $eligibility = null, ?bool $require_email = null, ?string $entry_url = null, ?string $rules_url = null,
                      ?array $entry_actions = null, ?string $notes = null, bool $dry_run = false) use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                if ($slug !== null && giveawayFind($pdo, $slug)) {
                    return tracker_result(['ok' => false, 'error' => "A giveaway with the slug $slug already exists; change it on Registry > Giveaways or with set_giveaway_status."]);
                }
                $data = array_filter(['title' => $title, 'channel' => $channel, 'startDate' => $start_date, 'endDate' => $end_date,
                    'kind' => $kind, 'slug' => $slug, 'linkedProduct' => $linked_product, 'season' => $season, 'drawDate' => $draw_date,
                    'eligibility' => $eligibility, 'requireEmail' => $require_email, 'entryUrl' => $entry_url, 'rulesUrl' => $rules_url,
                    'notes' => $notes], fn($v) => $v !== null);
                $data['prize'] = array_filter(['product' => $prize_product, 'products' => $prize_products, 'text' => $prize_text,
                                               'kind' => $prize_kind, 'winnerCount' => $winner_count], fn($v) => $v !== null);
                if ($entry_actions !== null) {
                    $data['entryActions'] = array_map(fn($a) => ['platform' => $a['platform'] ?? '', 'action' => $a['action'] ?? '',
                        'bonusEntries' => $a['bonus_entries'] ?? ($a['bonusEntries'] ?? 1), 'instruction' => $a['instruction'] ?? null,
                        'url' => $a['url'] ?? null], $entry_actions);
                }
                $r = giveawaySave($pdo, $data, 'strict', 'AI', $dry_run);
                if (!empty($r['ok']) && empty($r['dryRun'])) {
                    $r['undo'] = ['tool' => 'set_giveaway_status', 'arguments' => ['giveaway' => $r['saved']['slug'], 'status' => 'cancelled']];
                    $r['saved'] = ['id' => $r['id'], 'slug' => $r['saved']['slug'], 'status' => $r['saved']['status'], 'shareLink' => $r['saved']['shareLink']];
                    unset($r['previous']);
                }
                return tracker_result($r);
            },
            inputSchema: [
                'properties' => [
                    'title' => ['type' => 'string'], 'channel' => ['type' => 'string', 'description' => 'Channel name, e.g. Simply Creative Puzzles.'],
                    'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, a Thursday by default.'],
                    'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, inclusive (closes 11:59 pm Central).'],
                    'kind' => ['type' => 'string', 'enum' => array_keys(GIVEAWAY_KINDS)],
                    'prize_product' => ['type' => 'string'],
                    'prize_products' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Catalog product names; each winner gets all of them.'],
                    'prize_text' => ['type' => 'string'],
                    'prize_kind' => ['type' => 'string', 'enum' => ['digital', 'physical']], 'winner_count' => ['type' => 'integer'],
                    'slug' => ['type' => 'string'], 'linked_product' => ['type' => 'string'], 'season' => ['type' => 'string'],
                    'draw_date' => ['type' => 'string'], 'eligibility' => ['type' => 'string'], 'require_email' => ['type' => 'boolean'],
                    'entry_url' => ['type' => 'string'], 'rules_url' => ['type' => 'string'],
                    'entry_actions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'platform' => ['type' => 'string'], 'action' => ['type' => 'string', 'enum' => GIVEAWAY_ACTIONS],
                        'bonus_entries' => ['type' => 'integer'], 'instruction' => ['type' => 'string'],
                        'url' => ['type' => 'string', 'description' => 'Optional http(s) link to the post or profile; the page shows "Go to <platform>".']]]],
                    'notes' => ['type' => 'string'], 'dry_run' => ['type' => 'boolean'],
                ],
                'required' => ['title', 'channel', 'start_date', 'end_date'],
            ]
        )

        ->tool(
            'set_giveaway_status',
            'Move a giveaway planned -> live -> drawn -> delivered (or to cancelled, or cancelled back to '
                . 'planned), and/or record that its copy has been drafted (copy_drafted=true, after the posts were '
                . 'sent as post_drafts tagged with the slug). Cancelling lists its open Priorities tasks; '
                . 'Frenika removes them on Registry > Giveaways. Never stores entrants or winners. dry_run=true '
                . 'writes nothing. Returns the previous state and the undo. Needs write access.',
            function (string $giveaway, ?string $status = null, ?bool $copy_drafted = null, bool $dry_run = false) use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                if ($status === null && $copy_drafted === null) return tracker_result(['ok' => false, 'error' => 'Pass status and/or copy_drafted.']);
                return tracker_result(giveawaySetStatus($pdo, $giveaway, $status, $copy_drafted, 'AI', $dry_run));
            },
            inputSchema: [
                'properties' => [
                    'giveaway' => ['type' => 'string', 'description' => 'Slug or id.'],
                    'status' => ['type' => 'string', 'enum' => array_keys(GIVEAWAY_STATUSES)],
                    'copy_drafted' => ['type' => 'boolean'], 'dry_run' => ['type' => 'boolean'],
                ],
                'required' => ['giveaway'],
            ]
        )

        // ── The Idea Board (lib/ideas.php, the same rules as the page). Claude
        // reads, adds and edits; turning an idea into a project, marking it
        // used and deleting it are buttons on ideas.php.
        ->tool(
            'get_ideas',
            'The Idea Board: ideas not yet started, newest first, each with its id, title, notes, category '
                . '(product, marketing, business, app, other), stage (new, exploring, ready, parked), and for a '
                . 'product idea its product type, product line and season. Filter by stage, category or search '
                . '(title, notes, type, line, season). Ideas already used (turned into a project, or done) are '
                . 'left out unless include_used is true or stage is "used"; those carry projectID and '
                . 'projectName. Look here before proposing new ideas, so none is suggested twice. Read-only.',
            function (?string $stage = null, ?string $category = null, ?string $search = null, bool $include_used = false) use ($pdo): CallToolResult {
                return tracker_result(ideasForMcp($pdo, $stage, $category, $search, $include_used));
            },
            inputSchema: [
                'properties' => [
                    'stage'        => ['type' => 'string', 'enum' => [...array_keys(IDEA_STAGES), IDEA_USED]],
                    'category'     => ['type' => 'string', 'enum' => array_keys(IDEA_CATEGORIES)],
                    'search'       => ['type' => 'string'],
                    'include_used' => ['type' => 'boolean', 'description' => 'Also return ideas already used. Default false.'],
                ],
            ]
        )

        ->tool(
            'add_ideas',
            'Save one or more ideas (up to 25) to the Idea Board. Use it when Frenika asks to save, note or '
                . 'add an idea; do not add ideas Frenika has not asked to keep. Each needs a title and a category. '
                . 'A product idea can also name its product_type, product_line and season, which must be registry '
                . 'names (a holiday resolves to its season); an unknown name is refused with a suggestion, so '
                . 'leave a field out when it is not decided. An idea whose title is already on the board is not '
                . 'added again. Each idea gets its own result, so one refusal does not lose the others. '
                . 'dry_run=true writes nothing. Needs write access.',
            function (array $ideas, bool $dry_run = false) use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(ideasAddFromMcp($pdo, $ideas, $dry_run));
            },
            inputSchema: [
                'properties' => [
                    'ideas' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'title'        => ['type' => 'string', 'description' => 'Short name, up to 150 characters. Becomes the project name later.'],
                        'category'     => ['type' => 'string', 'enum' => array_keys(IDEA_CATEGORIES)],
                        'notes'        => ['type' => 'string', 'description' => 'The idea itself: concept, hook, links, why it is worth doing.'],
                        'stage'        => ['type' => 'string', 'enum' => array_keys(IDEA_STAGES), 'description' => 'Default new.'],
                        'product_type' => ['type' => 'string', 'description' => 'Product ideas only, e.g. Elimination Puzzle.'],
                        'product_line' => ['type' => 'string', 'description' => 'Product ideas only, e.g. Simply Creative Puzzles.'],
                        'season'       => ['type' => 'string', 'description' => 'Product ideas only: a season or holiday name.'],
                    ], 'required' => ['title', 'category']]],
                    'dry_run' => ['type' => 'boolean'],
                ],
                'required' => ['ideas'],
            ]
        )

        ->tool(
            'update_idea',
            'Change an idea on the Idea Board: its title, notes, category, stage (new, exploring, ready, '
                . 'parked), product type, product line or season. Only the fields passed change; "none" clears '
                . 'notes, product_type, product_line or season. notes REPLACES the stored notes, so to add to '
                . 'them read the idea first and send the whole text. It cannot delete an idea, mark it used or '
                . 'create its project; Frenika does those on the Idea Board page. dry_run=true writes nothing. '
                . 'Returns the previous values and the call that undoes it. Needs write access.',
            function (string $idea, ?string $title = null, ?string $notes = null, ?string $category = null, ?string $stage = null,
                      ?string $product_type = null, ?string $product_line = null, ?string $season = null, bool $dry_run = false) use ($pdo, $granted_scope): CallToolResult {
                $denied = tracker_write_denied($granted_scope);
                if ($denied) return tracker_result($denied);
                return tracker_result(ideaUpdateFromMcp($pdo, $idea, compact('title', 'notes', 'category', 'stage', 'product_type', 'product_line', 'season'), $dry_run));
            },
            inputSchema: [
                'properties' => [
                    'idea'         => ['type' => 'string', 'description' => 'Idea id, or its title (a partial title works when it matches only one idea).'],
                    'title'        => ['type' => 'string'],
                    'notes'        => ['type' => 'string'],
                    'category'     => ['type' => 'string', 'enum' => array_keys(IDEA_CATEGORIES)],
                    'stage'        => ['type' => 'string', 'enum' => array_keys(IDEA_STAGES)],
                    'product_type' => ['type' => 'string'],
                    'product_line' => ['type' => 'string'],
                    'season'       => ['type' => 'string'],
                    'dry_run'      => ['type' => 'boolean'],
                ],
                'required' => ['idea'],
            ]
        )

        ->httpOptions([
            'enable_sse'     => false, // plain JSON responses — simplest, works everywhere
            'shared_hosting' => true,  // conservative behavior for cPanel/Apache-style hosts
        ])
        ->sessionStore(new FileSessionStore(mcpSessionDir()))
        ->runHttp();
} catch (\Throwable $e) {
    error_log('Project Tracker MCP server error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Internal Server Error']);
}

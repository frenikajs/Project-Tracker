<?php
// ============================================================================
// GET /api/listing-link.php?slug=<slug>&channel=<etsy|patreon|link>
//
// Resolves one pretty link to the real URL it should redirect to.
//
// Two kinds, one answer shape. `etsy` and `patreon` are a project's listings,
// read from a Details column. `link` is a one-off link that belongs to no
// project at all (the Links table, sql/027_links.sql) — see the branch below
// and docs/one-off-links.md.
//
// The SECOND endpoint authenticated by a token instead of the session (after
// api/released-projects.php), and for the same reason: the caller is
// frenikadevon.com's /go redirector, which is a server handling a click from
// someone who has never seen the tracker's login page.
//
//   visitor -> https://frenikadevon.com/go/etsy/the-code-isnt-4837
//           -> go.php  (X-Api-Token)  -> here
//           -> 302 to the stored Etsy listing URL, parameters and all
//
// The lookup happens per click ON PURPOSE. Fixing a wrong listing URL on the
// project form has to fix every pretty link already printed in a caption, and
// a copy pushed to frenikadevon on save could not do that. The cost is one
// fast query on the redirect path; the redirector bounds it with a timeout and
// degrades to a plain 404 page rather than hanging (docs/pretty-links.md).
//
// Read-only, and narrow: it answers "where does this one link go" and returns
// nothing else about the project. See config/pretty-links.php for the channel
// list — adding a channel there is all it takes to make one resolvable here.
// ============================================================================

require_once __DIR__ . '/../config/errors.php';
require_once __DIR__ . '/../config/pretty-links.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Gitignored and uploaded by hand — say so plainly rather than 401-ing a
// correct caller, same as api/released-projects.php.
$integrations = __DIR__ . '/../config/integrations.php';
if (!file_exists($integrations)) {
    http_response_code(500);
    echo json_encode(['error' => 'config/integrations.php is missing on this server. '
        . 'Upload it (it is gitignored) to enable pretty links.']);
    exit;
}
require_once $integrations;

$expected = defined('LINK_FEED_TOKEN') ? (string) LINK_FEED_TOKEN : '';
$headers  = function_exists('getallheaders') ? getallheaders() : [];
$supplied = $headers['X-Api-Token'] ?? ($_SERVER['HTTP_X_API_TOKEN'] ?? '');

// An unset or placeholder token rejects everyone rather than admitting anyone.
if ($expected === '' || strpos($expected, 'CHANGE') === 0
    || !hash_equals($expected, (string) $supplied)) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid or missing X-Api-Token']);
    exit;
}

$slug    = trim((string) ($_GET['slug'] ?? ''));
$channel = strtolower(trim((string) ($_GET['channel'] ?? '')));

if ($slug === '') {
    http_response_code(400);
    echo json_encode(['error' => 'slug is required']);
    exit;
}

// ── The one-off links ───────────────────────────────────────────────────────
//
// `link` is a channel with no project behind it: /go/link/<slug> resolves
// against the Links table (sql/027_links.sql) instead of a Details column. It
// is answered HERE, before the channel is looked up in PRETTY_LINK_CHANNELS,
// because that list only ever holds project channels — see
// config/pretty-links.php.
//
// The response has the same shape either way, so go.php cannot tell the two
// apart and needs no change to serve both.
if (isStandaloneLinkChannel($channel)) {
    require_once __DIR__ . '/../config/db.php';
    require_once __DIR__ . '/../lib/links.php';

    try {
        $stmt = $pdo->prepare('SELECT linkID, name, url FROM Links WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'No link with that slug', 'slug' => $slug]);
            exit;
        }

        $target = trim((string) $row['url']);

        // Same guard as the project channels below: this value reaches a
        // browser as a Location header, and only http(s) may.
        $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
        if ($target === '' || ($scheme !== 'http' && $scheme !== 'https')) {
            http_response_code(422);
            echo json_encode([
                'error'   => 'That link has no usable http(s) target',
                'slug'    => $slug,
                'channel' => $channel,
            ]);
            exit;
        }

        echo json_encode([
            'ok'        => true,
            'slug'      => $slug,
            'channel'   => $channel,
            'linkID'    => (int) $row['linkID'],
            'linkName'  => (string) $row['name'],
            'url'       => $target,
            'prettyUrl' => standaloneLinkFor($slug),
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to resolve link', 'detail' => errorDetail($e)]);
    }
    exit;
}

$column = prettyLinkColumn($channel);
if ($column === null) {
    http_response_code(400);
    echo json_encode([
        'error'    => 'Unknown channel',
        'channels' => array_merge(array_keys(PRETTY_LINK_CHANNELS), [STANDALONE_LINK_CHANNEL]),
    ]);
    exit;
}

require_once __DIR__ . '/../config/db.php';

try {
    // $column comes from PRETTY_LINK_CHANNELS, never from the request — the
    // channel was validated against that list above, so interpolating it here
    // cannot carry anything a caller supplied.
    $stmt = $pdo->prepare(
        "SELECT p.projectID, p.projectName, d.`$column` AS target
         FROM Projects p
         LEFT JOIN Details d ON d.projectID = p.projectID
         WHERE p.slug = ?
         LIMIT 1"
    );
    $stmt->execute([$slug]);
    $row = $stmt->fetch();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'No project with that slug', 'slug' => $slug]);
        exit;
    }

    $target = trim((string) ($row['target'] ?? ''));

    // A project that exists but has no listing on this channel yet is a
    // DIFFERENT answer from a slug that means nothing, and the redirector says
    // so differently: "not listed there yet" vs. "no such link". Both are 404s
    // to the visitor, but only one of them is a typo.
    if ($target === '') {
        http_response_code(404);
        echo json_encode([
            'error'       => 'No ' . PRETTY_LINK_CHANNELS[$channel]['label'] . ' listing recorded for this project',
            'slug'        => $slug,
            'channel'     => $channel,
            'projectID'   => (int) $row['projectID'],
            'projectName' => $row['projectName'],
        ]);
        exit;
    }

    // Only http(s) may be handed back as a redirect target. The field is free
    // text on the form ("listing link or notes"), so it can hold a note, or a
    // javascript: URL somebody pasted by accident — neither is somewhere to
    // send a visitor.
    $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
    if ($scheme !== 'http' && $scheme !== 'https') {
        http_response_code(422);
        echo json_encode([
            'error'   => 'The recorded listing is not an http(s) URL',
            'slug'    => $slug,
            'channel' => $channel,
        ]);
        exit;
    }

    echo json_encode([
        'ok'          => true,
        'slug'        => $slug,
        'channel'     => $channel,
        'projectID'   => (int) $row['projectID'],
        'projectName' => $row['projectName'],
        'url'         => $target,
        'prettyUrl'   => prettyLinkFor($channel, $slug),
    ]);
} catch (PDOException $e) {
    // 42S22 = unknown column: the channel's column was added by a migration
    // this database hasn't run yet (shopifyLink is sql/062). Nothing can be
    // recorded there, so it is "not listed", not a server fault.
    if ($e->getCode() === '42S22') {
        http_response_code(404);
        echo json_encode(['error' => 'No ' . PRETTY_LINK_CHANNELS[$channel]['label'] . ' listings can be recorded yet (run the migration that adds Details.' . $column . ')', 'slug' => $slug, 'channel' => $channel]);
        exit;
    }
    http_response_code(500);
    echo json_encode(['error' => 'Failed to resolve listing link', 'detail' => errorDetail($e)]);
}

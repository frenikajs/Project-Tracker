<?php
// ============================================================================
// /api/links.php — the one-off links (session-authed, for links.php).
//
//   GET    /api/links.php            every link, newest first
//   GET    /api/links.php?id=7       one link
//   POST   /api/links.php            add a batch  { text } or { items: [...] }
//   PUT    /api/links.php?id=7       edit one     { name, url, slug? }
//   DELETE /api/links.php?id=7       remove one
//
// This is the EDITING side of the feature. The reading side — the one the
// redirector on frenikadevon.com calls when somebody clicks a /go/link/<slug>
// URL — is api/listing-link.php, which is token-authed because its caller has
// never seen the login page.
//
// A link's tagged (UTM) variants come back on every row and are derived, not
// stored: see lib/links.php for why.
// ============================================================================

require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/links.php';
require_once __DIR__ . '/../lib/schema.php';

header('Content-Type: application/json');

/**
 * Encode and send, or say why it could not be.
 *
 * json_encode() returns FALSE on malformed UTF-8 — which a pasted name or URL
 * can easily carry, since a paste out of a spreadsheet arrives in the host's
 * own encoding. The header is already sent by then, so the browser gets a
 * 200 with an EMPTY body and reports "malformed JSON" about an endpoint that
 * read the rows perfectly well.
 *
 * JSON_INVALID_UTF8_SUBSTITUTE replaces the bad bytes with U+FFFD instead of
 * refusing the whole document: one link's name looks slightly wrong, which is
 * visible and fixable, rather than the entire page failing to load. The
 * fallback covers anything else json_encode can object to (a recursion or NAN
 * it cannot reach here, but an empty body must never be a possible outcome).
 */
function sendLinksJson($payload): void
{
    $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        http_response_code(500);
        echo json_encode([
            'error'  => 'The links could not be encoded: ' . json_last_error_msg(),
            'detail' => 'One of the stored names or URLs is not valid text. Edit or delete it.',
        ]);
        return;
    }
    echo $json;
}

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int) $_GET['id'] : null;

// ── Is everything this endpoint calls actually on the server? ──────────────
//
// Deploys are hand-uploaded one file at a time, so a half-uploaded feature is a
// normal state to be in. lib/links.php calls standaloneLinkFor() and
// buildUtmUrl() from two config files; an older copy of either means a "Call to
// undefined function", which is an ERROR, not a PDOException — it used to kill
// the request with no body, and now reports as a flat "Failed to retrieve
// links" that names nothing. Check first and say which file to upload.
//
// Checked before the method switch so every verb gets the same answer, and
// skipped for ?diag=1, whose whole job is to report this rather than refuse.
if (!isset($_GET['diag'])) {
    $codeHint = schemaLinksCodeHint();
    if ($codeHint !== null) {
        http_response_code(500);
        echo json_encode(['error' => $codeHint]);
        exit;
    }
}

// ── GET ─────────────────────────────────────────────────────────────────────
// ── GET ?diag=1 ─ what is actually wrong with this endpoint ───────────────
//
// "Malformed JSON" and an empty body say nothing about the cause, and this app
// cannot be run locally - the only way to reproduce a live-host failure is to
// ask the live host. This answers in PLAIN VALUES assembled one at a time, so
// it keeps working when the thing that is broken is exactly what the normal
// path does: the table, the row data, or json_encode choking on bytes in it.
//
// Reachable only with the session cookie (requireAuth above), and it reveals
// nothing an authenticated user cannot already see on the page.
if ($method === 'GET' && isset($_GET['diag'])) {
    $out = [
        'php'      => PHP_VERSION,
        'mbstring' => function_exists('mb_substr'),
        'iconv'    => function_exists('iconv'),
        // The likeliest cause on a hand-uploaded deploy: one of the two config
        // files this endpoint calls into is missing or out of date.
        'staleFiles'              => schemaLinksCodeHint(),
        'has_standaloneLinkFor'   => function_exists('standaloneLinkFor'),
        'has_buildUtmUrl'         => function_exists('buildUtmUrl'),
        'has_PRETTY_LINK_BASE'    => defined('PRETTY_LINK_BASE'),
        'has_UTM_CHANNELS'        => defined('UTM_CHANNELS'),
    ];

    try {
        $out['linksTable'] = schemaHasTable($pdo, 'Links');
        if ($out['linksTable']) {
            $out['rowCount'] = (int) $pdo->query('SELECT COUNT(*) FROM Links')->fetchColumn();

            // Which rows carry bytes json_encode() would refuse. THAT failure
            // is what sends a 200 with an empty body, and it is invisible from
            // the page it breaks.
            $bad = [];
            // Guarded: mbstring is one of the things this is here to report on,
            // so calling it unconditionally would make the diagnostic fail in
            // exactly the case it exists to describe.
            if (function_exists('mb_check_encoding')) {
                foreach ($pdo->query('SELECT linkID, name, slug, url FROM Links')->fetchAll() as $r) {
                    foreach (['name', 'slug', 'url'] as $col) {
                        if (!mb_check_encoding((string) $r[$col], 'UTF-8')) {
                            $bad[] = 'linkID ' . (int) $r['linkID'] . ' has invalid UTF-8 in ' . $col;
                        }
                    }
                }
                $out['invalidUtf8'] = $bad;
            } else {
                $out['invalidUtf8'] = 'not checked - mbstring is not installed';
            }

            // And whether the real payload encodes at all.
            $encoded = json_encode(fetchLinks($pdo));
            $out['encodes'] = $encoded !== false;
            if ($encoded === false) $out['encodeError'] = json_last_error_msg();
        }
    } catch (Throwable $e) {
        $out['threw'] = get_class($e) . ': ' . $e->getMessage();
    }

    echo json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($method === 'GET') {
    try {
        if ($id !== null) {
            $link = fetchLink($pdo, $id);
            if (!$link) {
                http_response_code(404);
                echo json_encode(['error' => 'Link not found']);
                exit;
            }
            sendLinksJson($link);
            exit;
        }

        sendLinksJson(fetchLinks($pdo));
    } catch (Throwable $e) {
        // Throwable, not just PDOException. A TypeError or an undefined function
        // inside shapeLink() is not a database error, and left uncaught it ends
        // the request with NO BODY AT ALL - which is unreadable from the page.
        http_response_code(500);
        echo json_encode([
            'error'  => ($e instanceof PDOException ? schemaLinksHint($pdo) : schemaLinksCodeHint())
                        ?? 'Failed to retrieve links',
            // The CLASS of a non-database throwable is safe to name and is the
            // single most useful word here: "Error" means a missing function or
            // constant (an upload), "TypeError" means a value is the wrong
            // shape (a bug). The message itself still goes only to the log.
            'type'   => $e instanceof PDOException ? null : get_class($e),
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

// ── POST — add one or many ──────────────────────────────────────────────────
//
// Takes a pasted blob (`text`, one "Name | URL" per line), a list of `items`,
// or a single { name, url }. The blob is parsed HERE rather than in the
// browser so there is one parser: the same rules apply whether the lines were
// typed into the page or posted by something else later.
//
// It answers 200 with a per-line verdict rather than failing the request on
// the first bad line — a batch of ten with one typo should land nine links and
// name the tenth.
if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];

    if (isset($body['text']) && is_string($body['text'])) {
        $items = parseLinkLines($body['text']);
    } elseif (isset($body['items']) && is_array($body['items'])) {
        $items = [];
        foreach ($body['items'] as $i => $raw) {
            if (!is_array($raw)) continue;
            $line  = trim((string) ($raw['name'] ?? '')) . ' | ' . trim((string) ($raw['url'] ?? ''));
            $parsed = parseLinkLines($line);
            if ($parsed) {
                $parsed[0]['line'] = $i + 1;
                $items[] = $parsed[0];
            }
        }
    } elseif (isset($body['url'])) {
        $items = parseLinkLines(trim((string) ($body['name'] ?? '')) . ' | ' . trim((string) $body['url']));
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Paste at least one link']);
        exit;
    }

    if (!$items) {
        http_response_code(400);
        echo json_encode(['error' => 'Nothing to add — every line was blank']);
        exit;
    }

    $added    = [];
    $existing = [];
    $errors   = [];

    try {
        foreach ($items as $item) {
            if ($item['error'] !== null) {
                $errors[] = ['line' => $item['line'], 'url' => $item['url'], 'error' => $item['error']];
                continue;
            }

            [$link, $how] = saveNewLink($pdo, $item['name'], $item['url']);
            if ($how === 'existing') {
                $existing[] = $link;
            } else {
                $added[] = $link;
            }
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'error'  => schemaLinksHint($pdo) ?? 'Failed to save links',
            'detail' => errorDetail($e),
            // Whatever landed before the failure still landed — say so, or the
            // obvious next move is to paste the whole list again.
            'added'  => $added,
        ]);
        exit;
    }

    http_response_code($added ? 201 : 200);
    echo json_encode([
        'ok'       => true,
        'added'    => $added,
        'existing' => $existing,
        'errors'   => $errors,
    ]);
    exit;
}

// ── PUT — edit one ──────────────────────────────────────────────────────────
//
// The NAME may be changed freely; the SLUG is left alone unless it is sent
// explicitly. That asymmetry is the point: the slug is the half of the link
// that has already been printed in captions, and renaming "Summer Sale" to
// "Summer Sale 2026" must not silently kill every one of them. Changing the
// slug deliberately is still allowed — the page warns first.
if ($method === 'PUT') {
    if ($id === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Link ID is required']);
        exit;
    }

    $body = json_decode(file_get_contents('php://input'), true) ?? [];

    try {
        $current = fetchLink($pdo, $id);
        if (!$current) {
            http_response_code(404);
            echo json_encode(['error' => 'Link not found']);
            exit;
        }

        $name = array_key_exists('name', $body) ? trim((string) $body['name']) : $current['name'];
        $url  = array_key_exists('url', $body)  ? trim((string) $body['url'])  : $current['url'];
        $slug = $current['slug'];

        if ($name === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Name is required']);
            exit;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            http_response_code(400);
            echo json_encode(['error' => 'The target must be an http(s) URL']);
            exit;
        }

        if (array_key_exists('slug', $body)) {
            $wanted = linkSlugify((string) $body['slug']);
            if ($wanted === '') {
                http_response_code(400);
                echo json_encode(['error' => 'That slug has no letters or numbers in it']);
                exit;
            }
            // Suffixed rather than refused, same as on creation.
            $slug = uniqueLinkSlug($pdo, $wanted, $id);
        }

        $stmt = $pdo->prepare('UPDATE Links SET name = ?, slug = ?, url = ? WHERE linkID = ?');
        $stmt->execute([mb_substr($name, 0, 150), $slug, mb_substr($url, 0, 2000), $id]);

        echo json_encode(fetchLink($pdo, $id));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'error'  => schemaLinksHint($pdo) ?? 'Failed to save link',
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

// ── DELETE — remove one ─────────────────────────────────────────────────────
//
// A deleted link stops resolving: every copy of it already posted becomes a
// "link not found" page. Nothing here can undo that, so the page confirms
// first and says what it means.
if ($method === 'DELETE') {
    if ($id === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Link ID is required']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('DELETE FROM Links WHERE linkID = ?');
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['error' => 'Link not found']);
            exit;
        }

        echo json_encode(['ok' => true, 'deleted' => $id]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'error'  => schemaLinksHint($pdo) ?? 'Failed to delete link',
            'detail' => errorDetail($e),
        ]);
    }
    exit;
}

http_response_code(405);
header('Allow: GET, POST, PUT, DELETE');
echo json_encode(['error' => 'Method not allowed']);

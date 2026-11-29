<?php
// ============================================================================
// lib/links.php — one-off pretty links: slugs, parsing, and the tagged URLs.
//
// The config-vs-lib split of config/utm.php and config/pretty-links.php: the
// URL shapes and the channel lists are config, everything that touches the
// database or a pasted blob of text is here.
//
// A one-off link is a URL with no project behind it — a supplier page, a
// tutorial, a form, an affiliate URL — given a short address on a domain we
// own so it can be printed in a caption:
//
//     https://frenikadevon.com/go/link/summer-sale
//
// ---------------------------------------------------------------------------
// The tagged (UTM) variants are DERIVED, never stored, which is the one real
// difference from ProjectUtmLinks.
//
// A project's campaign links are stored because their base — the landing page
// URL — is a value somebody typed and can change under them. A one-off link's
// base is its own pretty URL, which is built from the slug, and its campaign
// IS the slug. There is nothing to remember: the same seven URLs fall out of
// the same slug every time. Storing them would buy a second table that can
// only ever disagree with linkUtmUrls(), and adding a platform to
// config/utm.php would then need a regenerate pass over every link instead of
// taking effect the moment the file is saved.
// ============================================================================

require_once __DIR__ . '/../config/pretty-links.php';
require_once __DIR__ . '/../config/utm.php';

/**
 * A name turned into a slug the redirector will accept.
 *
 * listing-redirect.php validates the slug against /^[a-z0-9-]+$/ before it
 * asks anything, so anything this produces has to survive that test — an
 * accented or non-Latin name folds to ASCII where it can, and yields '' rather
 * than a slug that would 404 on every click.
 */
function linkSlugify(string $name): string
{
    $slug = strtolower(trim($name));

    // Strip accents where the platform can (é -> e); harmless when it can't.
    if (function_exists('iconv')) {
        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT', $slug);
        if ($folded !== false) $slug = strtolower($folded);
    }

    // Drop the marks rather than hyphenating them. iconv's TRANSLIT writes an
    // accent as a quote before the letter on some platforms (Windows gives
    // "caf'e"), which would otherwise slug "Café" as "caf-e"; the same pass
    // turns "Frenika's Shop" into "frenikas-shop" rather than "frenika-s-shop".
    $slug = str_replace(["'", '`', '^', '"', '~'], '', $slug);

    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim((string) $slug, '-');

    return mb_substr((string) $slug, 0, 150);
}

/**
 * $base, or $base-2 / $base-3 … if that slug is already taken.
 *
 * A clash is resolved rather than refused because these arrive in batches: one
 * repeated name in a pasted list must not reject the other nine lines. The
 * caller is told which slug it actually got — the copied link is the proof.
 *
 * @param int|null $exceptId Ignore this row's own slug (an edit re-saving it).
 */
function uniqueLinkSlug(PDO $pdo, string $base, ?int $exceptId = null): string
{
    $base = $base !== '' ? $base : 'link';

    $sql = 'SELECT linkID FROM Links WHERE slug = ?';
    if ($exceptId !== null) $sql .= ' AND linkID <> ' . (int) $exceptId;
    $stmt = $pdo->prepare($sql . ' LIMIT 1');

    $slug = $base;
    for ($n = 2; $n < 500; $n++) {
        $stmt->execute([$slug]);
        if (!$stmt->fetchColumn()) return $slug;
        // Keep the suffix inside the column: trim the stem, not the number.
        $slug = mb_substr($base, 0, 150 - strlen('-' . $n)) . '-' . $n;
    }

    return $base . '-' . bin2hex(random_bytes(3));
}

/**
 * A readable name for a URL somebody pasted without one.
 *
 * The paste box asks for "Name | URL", but a bare URL is the most likely slip
 * and refusing the line would be a worse answer than naming it after where it
 * points. The name is a starting point, not a decision — it shows in the list
 * and can be edited.
 */
function linkNameFromUrl(string $url): string
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    $host = (string) preg_replace('/^www\./i', '', $host);
    $host = (string) preg_replace('/\.[a-z.]+$/i', '', $host);

    $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
    $last = '';
    if ($path !== '') {
        // Numeric segments are ids, not names (etsy.com/listing/123/the-name).
        $parts = array_values(array_filter(
            explode('/', $path),
            static function ($p) { return $p !== '' && !preg_match('/^\d+$/', $p); }
        ));
        if ($parts) {
            $last = (string) end($parts);
            $last = (string) preg_replace('/\.[a-z0-9]{2,5}$/i', '', $last);   // drop .html
            $last = str_replace(['-', '_'], ' ', $last);
        }
    }

    $name = trim($host . ' ' . $last);
    return $name !== '' ? mb_substr($name, 0, 150) : 'Link';
}

/**
 * Turn a pasted blob into { name, url } items.
 *
 * One link per line, "Name | URL" — a tab separates just as well, which is
 * what a paste out of a spreadsheet gives you. A line that is only a URL is
 * accepted and named after itself (see linkNameFromUrl).
 *
 * Every line comes back, including the bad ones, each carrying its own error.
 * A batch is reported line by line rather than rejected whole: nine good links
 * out of ten should land, and the tenth should say what is wrong with it.
 */
function parseLinkLines(string $text): array
{
    $items = [];

    foreach (preg_split('/\R/', $text) as $i => $raw) {
        $line = trim($raw);
        if ($line === '') continue;

        $name = '';
        $url  = $line;

        // The separator is whichever of tab or | comes first, so a name may
        // contain the other one.
        $cut = null;
        foreach (["\t", '|'] as $sep) {
            $at = strpos($line, $sep);
            if ($at !== false && ($cut === null || $at < $cut)) {
                $cut  = $at;
                $name = trim(substr($line, 0, $at));
                $url  = trim(substr($line, $at + strlen($sep)));
            }
        }

        $item = [
            'line'  => $i + 1,
            'name'  => mb_substr($name, 0, 150),
            'url'   => $url,
            'error' => null,
        ];

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($url === '') {
            $item['error'] = 'No URL on this line';
        } elseif ($scheme !== 'http' && $scheme !== 'https') {
            // The redirector will only ever send a browser to http(s), so a
            // line it could not serve is refused here, where it can be fixed,
            // rather than becoming a link that fails on every click.
            $item['error'] = 'Not an http(s) URL';
        } elseif (mb_strlen($url) > 2000) {
            $item['error'] = 'URL is longer than 2000 characters';
        } elseif ($item['name'] === '') {
            $item['name'] = linkNameFromUrl($url);
        }

        $items[] = $item;
    }

    return $items;
}

/**
 * The platform-tagged variants of one link's pretty URL.
 *
 * utm_source is the platform, utm_medium comes from config/utm.php (social /
 * email / referral, so "best social channel" stays a real question), and
 * utm_campaign is the SLUG — which is all Metrics is ever shown. A one-off
 * link has no project name to report and needs none: the slug is the campaign.
 *
 * The parameters ride on the PRETTY link, not on the destination, on purpose.
 * The redirector merges anything appended to /go/… onto the target before it
 * redirects, so the tag still reaches the destination — and the click is
 * counted on our own domain on the way past, which is the only place it can be
 * counted at all when the target is somebody else's site.
 */
function linkUtmUrls(?string $slug): array
{
    $pretty = standaloneLinkFor($slug);
    if ($pretty === '') return [];

    $campaign = mb_substr(trim((string) $slug), 0, 150);

    $out = [];
    foreach (utmChannels() as $channel => $medium) {
        $out[] = [
            'channel'  => $channel,
            'medium'   => $medium,
            'campaign' => $campaign,
            'url'      => buildUtmUrl($pretty, $channel, $medium, $campaign),
        ];
    }

    return $out;
}

/** One database row as the API returns it: ids typed, links attached. */
function shapeLink(array $row): array
{
    $slug = (string) $row['slug'];

    return [
        'linkID'      => (int) $row['linkID'],
        'name'        => (string) $row['name'],
        'slug'        => $slug,
        'url'         => (string) $row['url'],
        'prettyUrl'   => standaloneLinkFor($slug),
        'utm'         => linkUtmUrls($slug),
        'dateCreated' => $row['dateCreated'],
        'lastUpdated' => $row['lastUpdated'],
    ];
}

/** Every link, newest first — the order they were pasted in, reversed. */
function fetchLinks(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT linkID, name, slug, url, dateCreated, lastUpdated
         FROM Links ORDER BY linkID DESC'
    )->fetchAll();

    return array_map('shapeLink', $rows);
}

/** One link by id, or null. */
function fetchLink(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT linkID, name, slug, url, dateCreated, lastUpdated FROM Links WHERE linkID = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    return $row ? shapeLink($row) : null;
}

/**
 * Store one link, or hand back the one that is already there.
 *
 * Re-pasting a list you pasted an hour ago is a normal thing to do, and it must
 * not silently mint summer-sale-2 pointing at the same place: when the slug a
 * name produces is taken by a row with the SAME target, that row is returned
 * unchanged and reported as existing. A different target under the same name is
 * a genuinely new link and gets the suffix.
 *
 * @return array [ shaped link, 'created'|'existing' ]
 */
function saveNewLink(PDO $pdo, string $name, string $url): array
{
    $name = trim($name);
    $url  = trim($url);

    $base = linkSlugify($name);
    if ($base === '') $base = linkSlugify(linkNameFromUrl($url));

    $stmt = $pdo->prepare(
        'SELECT linkID, name, slug, url, dateCreated, lastUpdated
         FROM Links WHERE slug = ? LIMIT 1'
    );
    $stmt->execute([$base]);
    $existing = $stmt->fetch();

    if ($existing && trim((string) $existing['url']) === $url) {
        return [shapeLink($existing), 'existing'];
    }

    $slug = uniqueLinkSlug($pdo, $base);

    $ins = $pdo->prepare('INSERT INTO Links (name, slug, url) VALUES (?, ?, ?)');
    $ins->execute([mb_substr($name, 0, 150), $slug, mb_substr($url, 0, 2000)]);

    return [fetchLink($pdo, (int) $pdo->lastInsertId()), 'created'];
}

<?php
// ============================================================================
// listing-redirect.php - the pretty-link redirector.
//
// >>> THIS FILE DOES NOT RUN IN THE PROJECT TRACKER. <<<
// This file holds the logic; go.php beside it is the front door. MultiViews maps
// every /go/... URL to go.php before mod_rewrite runs, so go.php recovers the
// channel and slug from the request URI and requires this file. That is why the
// pretty links need NO .htaccess rule -- see docs/pretty-links.md.
// Upload it to the DOCUMENT ROOT of frenikadevon.com, beside landing-api.php.
// It lives in the tracker's repo only so the two halves of one feature stay
// together; see docs/pretty-links.md for the whole picture.
//
//   visitor -> https://frenikadevon.com/go/etsy/the-code-isnt-4837
//           -> .htaccess rewrite -> listing-redirect.php?channel=..&slug=..
//           -> GET projects.frenikadevon.com/api/listing-link.php  (X-Api-Token)
//           -> 302 to the real Etsy listing, tracking parameters and all
//
// WHY it asks the tracker on every click instead of holding a copy: fixing a
// wrong listing URL on the project form has to fix every pretty link already
// printed in a caption. A pushed copy could not do that. The lookup is one
// indexed query behind a short timeout; if it fails, the visitor gets a plain
// "link not found" page rather than a hang or a redirect somewhere wrong.
//
// 302, never 301: the target is expected to change (a relisted Etsy product
// gets a new ID), and a 301 would be cached in browsers that already followed
// the old one, permanently.
// ============================================================================

// ── Configuration ────────────────────────────────────────────────────────────
// LISTING_LINK_TOKEN must equal LINK_FEED_TOKEN in the tracker's
// config/integrations.php — two copies of one shared secret. Rotate by
// changing BOTH, in either order; a mismatch shows the not-found page.
const LISTING_LINK_API   = 'https://projects.frenikadevon.com/api/listing-link.php';
const LISTING_LINK_TOKEN = 'a1c0d549655b7a6968bb8717789d0373fbc2056b50aea1ae7de3726637163fef';
const LISTING_LINK_TIMEOUT = 4;   // seconds; a click must not hang on a slow tracker

// Where to send someone whose link doesn't resolve. The shop front page is a
// better landing spot than an error: they clicked a product link in good faith.
const LISTING_LINK_FALLBACK = 'https://frenikadevon.com/';

// Source-tagged product clicks (/go/etsy/<slug>?src=card) are counted in the
// Puzzle Vault (puzzles.frenikadevon.com/go_click.php) for the Puzzle Desk's
// share-card funnel. VAULT_CLICK_TOKEN is derived from the Vault's api_token
// and written here by `php tools/desk_click_token.php` in the Vault repo —
// never by hand. Blank = tagged clicks are simply not counted.
const VAULT_CLICK_API     = 'https://puzzles.frenikadevon.com/go_click.php';
const VAULT_CLICK_TOKEN = '9aee0a8ea4824290f4489fc68c6845a9d49e6d6cd4690a697b8a4304151b9d23';
const VAULT_CLICK_TIMEOUT = 2;   // seconds; runs after the visitor has been redirected

// ── Input ────────────────────────────────────────────────────────────────────
$channel = strtolower(trim((string) ($_GET['channel'] ?? '')));
$slug    = trim((string) ($_GET['slug'] ?? ''));

// The .htaccess rule already constrains both, but this file must be safe if it
// is ever hit directly.
if (!preg_match('/^[a-z]+$/', $channel) || !preg_match('/^[a-z0-9-]+$/', $slug)) {
    notFound('That link is not valid.');
}

// ── Ask the tracker where this goes ──────────────────────────────────────────
$url = LISTING_LINK_API
     . '?slug=' . rawurlencode($slug)
     . '&channel=' . rawurlencode($channel);

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Accept: application/json', 'X-Api-Token: ' . LISTING_LINK_TOKEN],
    CURLOPT_TIMEOUT        => LISTING_LINK_TIMEOUT,
    CURLOPT_CONNECTTIMEOUT => LISTING_LINK_TIMEOUT,
    CURLOPT_FOLLOWLOCATION => false,
]);
$body   = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err    = curl_error($ch);
curl_close($ch);

if ($body === false || $status !== 200) {
    // Log the real reason (a bad token and a missing slug look identical to a
    // visitor, and only one of them is your problem to fix).
    error_log(sprintf('listing-redirect: %s/%s -> HTTP %d %s', $channel, $slug, $status, $err ?: substr((string) $body, 0, 200)));
    notFound('We could not find that link.');
}

$data   = json_decode((string) $body, true);
$target = is_array($data) ? trim((string) ($data['url'] ?? '')) : '';

// Belt and braces: the tracker already rejects anything that isn't http(s), but
// this is the line that actually sends a browser somewhere.
$scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
if ($target === '' || ($scheme !== 'http' && $scheme !== 'https')) {
    error_log('listing-redirect: no usable target for ' . $channel . '/' . $slug);
    notFound('We could not find that link.');
}

// ── Pass through anything appended to the pretty link ────────────────────────
// The default pretty link has no query string — that is the point. But
// /go/etsy/<slug>?utm_source=tiktok is a legitimate thing to want, so extra
// parameters are merged onto the target rather than dropped. `channel` and
// `slug` are ours and never forwarded.
//
// A real MERGE, not an append: OURS REPLACE a same-named parameter already on
// the target. Plenty of stored targets arrive pre-tagged — a Patreon share
// link carries utm_source=join_link, utm_medium=unknown and a campaign of its
// own — and appending would send both, leaving the destination to pick. The
// tagged link exists to say where the click came from, so it must win.
//
// Everything the target carries that we are NOT overriding is kept byte for
// byte (Etsy's ?ref=, a click_key, a share_time). The pairs are filtered as
// raw strings rather than through parse_str(), which rewrites a key containing
// a dot or a space and would quietly corrupt a parameter we only meant to
// pass along.
$extra = $_GET;
unset($extra['channel'], $extra['slug']);
if ($extra) {
    $fragment = '';
    if (($hash = strpos($target, '#')) !== false) {
        $fragment = substr($target, $hash);
        $target   = substr($target, 0, $hash);
    }

    $base  = $target;
    $kept  = [];
    if (($mark = strpos($target, '?')) !== false) {
        $base  = substr($target, 0, $mark);
        $query = substr($target, $mark + 1);

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') continue;
            $eq   = strpos($pair, '=');
            $name = urldecode($eq === false ? $pair : substr($pair, 0, $eq));
            if (!array_key_exists($name, $extra)) {
                $kept[] = $pair;
            }
        }
    }

    $kept[]  = http_build_query($extra, '', '&', PHP_QUERY_RFC3986);
    $target  = $base . '?' . implode('&', array_filter($kept, 'strlen')) . $fragment;
}

// ── Count the click, if it was a campaign click ──────────────────────────────
// A one-off link (/go/link/<slug>) points at somebody else's site, so this
// redirect is the ONLY place its traffic can ever be counted. The beacon that
// already reports landing-page visits does the job unchanged: it fires only
// when ?utm_source= is present, defers the HTTP call to shutdown — after the
// 302 has gone — and swallows every error, so a dead Metrics costs a click,
// never a redirect.
//
// The slug is reported as-is, which is all Metrics is shown: a one-off link
// has no project behind it, so the slug IS the campaign. (Keep link slugs from
// colliding with landing-page slugs or the two would share a row over there.)
//
// Deliberately only the `link` channel. The product channels resolve to a
// project that already has its own landing page reporting visits, and counting
// /go/etsy/<slug> under the same slug would double-count that project.
if ($channel === 'link') {
    $beacon = __DIR__ . '/lib/metrics-beacon.php';
    if (is_file($beacon)) {
        require_once $beacon;
        if (function_exists('metrics_track_visit')) {
            metrics_track_visit($slug);
        }
    }
}

// ── Count a source-tagged product click in the Puzzle Vault ─────────────────
// /go/etsy/<slug>?src=card is how a Puzzle Desk "Case Closed" card links to a
// case's Etsy listing when no demo is published, and ?src=card_demo is the
// demo's "Try a full game" button for a visitor who came from a card. This
// redirect is the only thing that sees every such click, so it tells the
// Vault (go_click.php), which counts it per slug and tag.
//
// Only TAGGED clicks are sent. An untagged /go/etsy/<slug> click stays
// uncounted here, as before — the product's landing page counts its visits,
// and counting the bare pretty link too would double-count it (see above).
// The `src` parameter is still forwarded onto the target like any other.
//
// Like the Metrics beacon: deferred to shutdown, after the 302 has gone,
// every error swallowed. A dead Vault costs a count, never a redirect.
$src = isset($_GET['src']) && is_string($_GET['src']) ? strtolower(trim($_GET['src'])) : '';
if ($channel !== 'link' && VAULT_CLICK_TOKEN !== '' && preg_match('/^[a-z0-9_]{1,30}$/', $src)) {
    register_shutdown_function(static function () use ($channel, $slug, $src): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();   // let the visitor go before we talk to the Vault
        }
        $ch = curl_init(VAULT_CLICK_API);
        if ($ch === false) {
            return;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['channel' => $channel, 'slug' => strtolower($slug), 'src' => $src]),
            CURLOPT_HTTPHEADER     => ['X-Click-Token: ' . VAULT_CLICK_TOKEN],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => VAULT_CLICK_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => VAULT_CLICK_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status !== 200) {
            error_log(sprintf('listing-redirect: vault click %s/%s src=%s -> HTTP %d %s', $channel, $slug, $src, $status, substr((string) $body, 0, 120)));
        }
    });
}

header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer-when-downgrade');
header('Location: ' . $target, true, 302);
exit;

// ── A plain, honest dead end ─────────────────────────────────────────────────
function notFound(string $message): void
{
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    $msg  = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $home = htmlspecialchars(LISTING_LINK_FALLBACK, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Link not found</title>
<style>
  body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;
       background:#faf6fb;color:#24112f;font:16px/1.5 'Inter',-apple-system,'Segoe UI',sans-serif;padding:24px}
  .card{max-width:420px;text-align:center;background:#fff;border:1px solid #ece2f1;
        border-radius:22px;padding:36px;box-shadow:0 8px 22px rgba(36,17,47,.10)}
  h1{margin:0 0 10px;font-size:1.35rem}
  p{margin:0 0 22px;color:#6d5a78}
  a{display:inline-block;padding:11px 22px;border-radius:999px;text-decoration:none;color:#fff;font-weight:600;
    background:linear-gradient(135deg,#ff4fb8 0%,#7b2ff7 100%)}
</style></head>
<body><div class="card">
  <h1>Link not found</h1>
  <p>$msg</p>
  <a href="$home">Browse the shop</a>
</div></body></html>
HTML;
    exit;
}

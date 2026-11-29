<?php
// ============================================================================
// go.php - the front door for pretty product links.
//
// >>> THIS FILE DOES NOT RUN IN THE PROJECT TRACKER. <<<
// Upload it to the DOCUMENT ROOT of frenikadevon.com, beside
// listing-redirect.php, which holds the actual logic.
//
// Why this file exists at all:
//
// This site runs MultiViews (MultiViewsMatch Any, near the top of .htaccess),
// and MultiViews resolves in Apache's type_checker phase - BEFORE mod_rewrite's
// per-directory rules. So a request for /go/etsy/the-code-isnt-4837 is mapped
// to go.php automatically, with "/etsy/the-code-isnt-4837" left over, WITHOUT
// any rewrite rule being involved.
//
// That behaviour was originally the bug: it stole the request from the rewrite
// and handed the script no query string. Here it is the feature. Naming the
// front door go.php means the pretty links work with NO .htaccess change at
// all, which removes the one deployment step that has to edit a dotfile.
//
// Three ways in, tried in order, so every arrangement works:
//   1. ?channel=&slug=   - a rewrite rule supplied them (either .htaccess
//                          version does this); these win if present.
//   2. PATH_INFO         - the usual MultiViews leftovers.
//   3. REQUEST_URI       - parsed directly. Always available, even where
//                          PATH_INFO is not populated. This is the one that
//                          actually carries the load today.
//
// Two URL shapes, and the shape is what says which kind of link it is:
//
//   /go/etsy/the-code-isnt-4837   two segments - a PRODUCT's listing on a
//                                 channel, resolved against that project.
//   /go/patreon                   one segment  - a ONE-OFF link, resolved by
//                                 slug alone against the Links table.
//
// They cannot collide: /go/patreon is "my Patreon page" and
// /go/patreon/<slug> is "that product on Patreon", at different depths.
// ============================================================================

if (empty($_GET['channel']) || empty($_GET['slug'])) {
    // PATH_INFO first (cheap and unambiguous), then the raw URI.
    $candidates = [];
    if (!empty($_SERVER['PATH_INFO'])) {
        $candidates[] = '/go' . $_SERVER['PATH_INFO'];
    }
    $candidates[] = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

    foreach ($candidates as $path) {
        // Tolerate /go/... and /go.php/... so the file is testable directly.

        // Two segments: a channel and a slug. /go/etsy/the-code-isnt-4837
        if (preg_match('#/go(?:\.php)?/([^/]+)/([^/]+?)/?$#', $path, $m)) {
            $_GET['channel'] = rawurldecode($m[1]);
            $_GET['slug']    = rawurldecode($m[2]);
            break;
        }

        // ONE segment: a one-off link, by its slug alone. /go/patreon
        //
        // These belong to no project, so there is no channel to name — the
        // shape says which kind it is, and the tracker's `link` channel is
        // what resolves it (api/listing-link.php -> the Links table).
        //
        // It cannot collide with the form above: /go/patreon and
        // /go/patreon/<slug> are different depths, so "my Patreon page" and
        // "that product on Patreon" coexist. /go/link/<slug> still resolves
        // too — it is just the two-segment spelling of the same lookup.
        if (preg_match('#/go(?:\.php)?/([^/]+?)/?$#', $path, $m)) {
            $_GET['channel'] = 'link';
            $_GET['slug']    = rawurldecode($m[1]);
            break;
        }
    }
}

require __DIR__ . '/listing-redirect.php';

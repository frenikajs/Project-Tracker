<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/links.php';   // fetchLink() → prettyUrl + utm
require_once __DIR__ . '/../lib/qr.php';      // qr_encode() / qr_png()

// ── GET /api/link-qr.php?id=N&channel=instagram ──────────────────────────────
// Download one one-off link as a QR code PNG — the ▦ button beside each row of
// the Platform Links dialog on links.php. No channel (or an empty one) is the
// plain, untagged short link.
//
// The encoded text is picked out of fetchLink(), the same row the page's Copy
// buttons read, so a printed symbol can never point somewhere the on-screen
// link doesn't. The tag rides inside the symbol on purpose: a scan off a
// printed insert (the Purchase channel) must count as that channel.
//
// Same shape as api/puzzle-qr.php: sent as an attachment (add &view=1 to see it
// in a tab), and every failure answers text/plain rather than JSON, because the
// client fetches it as a blob and prints the body as the error.

function qrFail(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    qrFail(405, 'Method not allowed');
}

$id      = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$channel = strtolower(trim((string) ($_GET['channel'] ?? '')));

if ($id <= 0) {
    qrFail(400, 'id is required');
}

try {
    $link = fetchLink($pdo, $id);
} catch (PDOException $e) {
    errorDetail($e);
    qrFail(500, 'Could not read this link.');
}

if (!$link) {
    qrFail(404, 'That link no longer exists - reload the page.');
}

if ($channel === '') {
    $url = $link['prettyUrl'];
} else {
    $url = '';
    foreach ($link['utm'] as $tagged) {
        if ($tagged['channel'] === $channel) {
            $url = $tagged['url'];
            break;
        }
    }
    if ($url === '') {
        qrFail(404, "There is no '{$channel}' platform in config/utm.php.");
    }
}

if ($url === '') {
    qrFail(404, 'This link has no slug, so there is nothing to encode.');
}

try {
    $qr = qr_encode($url, 'M');
} catch (RuntimeException $e) {
    qrFail(500, 'Could not build a QR code for this link: ' . $e->getMessage());
}

$png = qr_png($qr['matrix'], qr_scale_for($qr['size']));

// slug-channel-qr.png, so a folder of saved symbols stays sortable and a
// Purchase symbol can't be mistaken for an Instagram one.
$safeSlug    = preg_replace('/[^A-Za-z0-9_-]+/', '', $link['slug']);
$safeChannel = preg_replace('/[^a-z0-9_-]+/', '', $channel);
$fileName    = ($safeSlug !== '' ? $safeSlug : 'link')
             . ($safeChannel !== '' ? '-' . $safeChannel : '')
             . '-qr.png';
$disposition = isset($_GET['view']) ? 'inline' : 'attachment';

header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
header('Content-Disposition: ' . $disposition . '; filename="' . $fileName . '"');
header('X-Content-Type-Options: nosniff');
// Derived from the slug, which can be re-slugged — never cache a stale symbol.
header('Cache-Control: no-store, private');

echo $png;

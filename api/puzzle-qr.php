<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/puzzle-vault.php';   // puzzleShareUrl() via config
require_once __DIR__ . '/../lib/qr.php';             // qr_encode() / qr_png()

// ── GET /api/puzzle-qr.php?projectId=N&platform=etsy ─────────────────────────
// Download a puzzle's platform-tagged share link as a QR code PNG — the "mini
// QR" button beside each link in the Puzzle Links dialog.
//
// The encoded text is ALWAYS puzzleShareUrl(), the same function that builds
// the link the Copy button beside it copies, so a printed symbol can never
// point somewhere the on-screen link doesn't. The platform rides along, which
// is the whole point: a scan off a printed Etsy insert has to register as an
// Etsy visit in the Puzzles app's analytics, and it only does that if the tag
// is inside the symbol.
//
// This is the tracker's own copy of the Puzzles app's qr.php, which is
// admin-only over there and gated by ITS session — a session this app does not
// have. Same output, reached with the daily password instead.
//
// Sent as an attachment so the browser saves it; add &view=1 to look at it in a
// tab instead. NOT JSON, so every failure answers text/plain: an <img> or a
// download that gets a JSON body shows the user nothing useful.

function qrFail(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    qrFail(405, 'Method not allowed');
}

$projectId = isset($_GET['projectId']) ? (int) $_GET['projectId'] : 0;
$platform  = normalizePuzzlePlatform($_GET['platform'] ?? '');

if ($projectId <= 0) {
    qrFail(400, 'projectId is required');
}

try {
    $stmt = $pdo->prepare('SELECT accessCode FROM Details WHERE projectID = ?');
    $stmt->execute([$projectId]);
    $code = normalizePuzzleCode($stmt->fetchColumn() ?: '');
} catch (PDOException $e) {
    errorDetail($e);
    qrFail(500, 'Could not read this project.');
}

// The code IS the link. Without one there is nothing to encode, and a symbol
// pointing at a bare /?code= would scan to an error page.
if ($code === '') {
    qrFail(404, 'This project has no puzzle code yet, so there is no link to encode.');
}

$url = puzzleShareUrl($code, $platform);

try {
    $qr = qr_encode($url, 'M');
} catch (RuntimeException $e) {
    // Only reachable with an absurdly long PUZZLE_VAULT_BASE; better a clear
    // message than a corrupt image discovered at print time.
    qrFail(500, 'Could not build a QR code for this link: ' . $e->getMessage());
}

$png = qr_png($qr['matrix'], qr_scale_for($qr['size']));

// The platform is part of the filename so a folder of downloaded codes stays
// sortable — an Etsy symbol and a Patreon one for the same puzzle are
// indistinguishable by eye. Matches the naming the Puzzles admin uses.
$safeCode    = preg_replace('/[^A-Za-z0-9_-]+/', '', $code);
$suffix      = $platform !== 'general' ? '-' . $platform : '';
$fileName    = ($safeCode !== '' ? $safeCode : 'puzzle') . $suffix . '-qr.png';
$disposition = isset($_GET['view']) ? 'inline' : 'attachment';

header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
header('Content-Disposition: ' . $disposition . '; filename="' . $fileName . '"');
header('X-Content-Type-Options: nosniff');
// Derived from the code, which the form can change — never let a stale one sit
// in a cache and hand out a symbol for the previous puzzle.
header('Cache-Control: no-store, private');

echo $png;

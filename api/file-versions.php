<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();

header('Content-Type: application/json');

// ── GET /api/file-versions.php ───────────────────────────────────────────────
// A sha1 of every file this app is made of, as the SERVER has it, so the live
// copy can be compared with the local one. Deploys are hand uploads and the two
// drift in both directions. A .js or .css file can be fetched and hashed by
// anyone, but a .php file runs instead of being served, so this is the only way
// to tell whether a live PHP file is the current one. Signed-in only, GET only,
// no database.
//
//   { "files": { "api/projects.php": { "sha1": "…", "size": 1234,
//                                       "modified": "2026-10-16T09:31:00-05:00" }, … },
//     "secret": [ "config/db.php", … ] }
//
// Files that hold credentials are listed under "secret" WITHOUT a hash: they
// differ from the local copy by design, and the hash of a file holding a short
// password is a guessing aid. vendor/ (third-party) and uploads/ (data) are not
// walked.

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$root = realpath(__DIR__ . '/..');

// Relative paths, matched with forward slashes. The db*.php patterns also catch
// the copies people make beside the real one (db3.php, "db - Copy.php").
const FILE_VERSIONS_SECRET = [
    '#^(config/)?db[^/]*\.php$#i',
    '#^config/(integrations|mcp|password)\.php$#i',
];
const FILE_VERSIONS_SKIP_DIRS = ['vendor', 'uploads', '.git', 'node_modules'];
const FILE_VERSIONS_EXTENSIONS = ['php', 'js', 'css', 'html', 'sql'];
const FILE_VERSIONS_MAX = 3000;   // a runaway tree must not tie up the process

$files  = [];
$secret = [];

$dirs = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
$filter = new RecursiveCallbackFilterIterator($dirs, function ($item) use ($root) {
    if ($item->isDir()) {
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
        return !in_array(explode('/', $rel)[0], FILE_VERSIONS_SKIP_DIRS, true);
    }
    return true;
});

foreach (new RecursiveIteratorIterator($filter) as $item) {
    if (count($files) + count($secret) >= FILE_VERSIONS_MAX) break;
    $rel  = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
    $name = $item->getFilename();
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($name !== '.htaccess' && !in_array($ext, FILE_VERSIONS_EXTENSIONS, true)) continue;

    foreach (FILE_VERSIONS_SECRET as $pattern) {
        if (preg_match($pattern, $rel)) {
            $secret[] = $rel;
            continue 2;
        }
    }

    $files[$rel] = [
        'sha1'     => (string) @sha1_file($item->getPathname()),
        'size'     => $item->getSize(),
        'modified' => date('c', $item->getMTime()),
    ];
}

ksort($files);
sort($secret);
echo json_encode(['files' => $files, 'secret' => $secret], JSON_UNESCAPED_SLASHES);

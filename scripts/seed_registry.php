<?php
/**
 * CLI: insert the registry's missing starting rows (docs/Registry_Spec.md §14).
 *
 *   php scripts/seed_registry.php
 *
 * Insert-only and idempotent: re-running it changes nothing, and it never
 * overwrites a row edited on the Registry page. The same seed runs from
 * Registry > Health ("Seed missing rows") for a host without a shell.
 * scripts/ is denied over HTTP (root .htaccess).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/errors.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/registry-seed.php';

try {
    $r = registrySeed($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}
foreach ($r['inserted'] as $section => $count) {
    echo str_pad($section, 14) . " +$count\n";
}
foreach ($r['skipped'] as $msg) {
    echo "skipped: $msg\n";
}

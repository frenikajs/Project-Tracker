<?php
/**
 * Diagnostics > Database.
 *
 *   GET  — which sql/NNN_*.sql files still have a table or column missing.
 *   POST — run exactly those files, oldest first, then report the new status.
 *
 * The client never names a file: POST recomputes the pending list server-side,
 * so the only SQL this can ever execute is what is already in sql/ on the host.
 * The logic lives in lib/migrations.php.
 */
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';
require_once __DIR__ . '/../lib/migrations.php';

header('Content-Type: application/json');

function migrationStatusPayload(PDO $pdo): array {
    $pending = pendingMigrations($pdo);
    return [
        'upToDate' => !$pending,
        'pending'  => $pending,
        'checked'  => count(migrationFiles()),
    ];
}

$method = $_SERVER['REQUEST_METHOD'];

if (!migrationFiles()) {
    http_response_code(500);
    echo json_encode(['error' => 'No migration files found - upload the sql/ folder to the server.']);
    exit;
}

if ($method === 'GET') {
    try {
        echo json_encode(migrationStatusPayload($pdo));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to read the database schema', 'detail' => errorDetail($e)]);
    }
    exit;
}

if ($method === 'POST') {
    try {
        $result = runPendingMigrations($pdo);
        $status = migrationStatusPayload($pdo);
        $status['ran'] = $result['ran'];

        if ($result['error']) {
            $err = $result['error'];
            http_response_code(500);
            $status['error']  = "{$err['file']} failed - the database was updated up to that file.";
            $status['detail'] = $err['message'];
            $status['failed'] = $err;
        }
        echo json_encode($status);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update the database', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);

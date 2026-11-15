<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/dropbox.php';

header('Content-Type: application/json');

// ── /api/dropbox-images.php — copy the product image into Dropbox ────────────
//
//   POST {projectId: 12}                    the original + every size
//   POST {projectId: 12, variant: "square"} one size (a replaced crop)
//
// Saves into <the project's Dropbox folder>/Images, creating it when missing
// (lib/dropbox.php). Called by the form right after an image upload, and by its
// "Save to Dropbox" button. Always 200 with projectImagesToDropbox()'s answer:
// the image is already saved here, so Dropbox being unset or down is a toast,
// never a failed upload. `skipped` means there was nothing to do (no image, or
// no Dropbox folder on the project).

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$input     = json_decode(file_get_contents('php://input'), true) ?: [];
$projectId = (int) ($input['projectId'] ?? 0);
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

$variant = trim((string) ($input['variant'] ?? ''));
echo json_encode(projectImagesToDropbox($pdo, $projectId, $variant !== '' ? $variant : null));

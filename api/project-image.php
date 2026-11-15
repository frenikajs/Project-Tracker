<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/project-images.php';

// ── /api/project-image.php — a project's product image ───────────────────────
//
//   GET    ?projectId=12                  which sizes exist (JSON)
//   GET    ?projectId=12&variant=square   the image itself (image/jpeg)
//   POST   projectId=12, image=<file>     new image: every size regenerated
//   POST   projectId=12, image=<file>, variant=square
//                                         a hand-made crop for that one size
//   DELETE ?projectId=12                  remove the image and every size
//
// The sizes, and why they are cut here rather than on the sites that show
// them, are in config/project-images.php. The files are served only through
// this endpoint — uploads/ is denied over HTTP — because an unreleased
// product's art must not be one guessed URL away.

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = (int) ($_GET['projectId'] ?? $_POST['projectId'] ?? 0);

function imageFail(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

if ($projectId <= 0) imageFail(400, 'projectId is required');

try {
    $stmt = $pdo->prepare('SELECT projectID FROM Projects WHERE projectID = ?');
    $stmt->execute([$projectId]);
    if (!$stmt->fetch()) imageFail(404, 'Project not found');
} catch (PDOException $e) {
    imageFail(500, 'Failed to load the project');
}

if ($method === 'GET') {
    $variant = (string) ($_GET['variant'] ?? '');
    if ($variant === '') {
        header('Content-Type: application/json');
        echo json_encode(projectImageInfo($projectId) + ['unavailable' => projectImageUnavailable()]);
        exit;
    }
    if (!isset(PROJECT_IMAGE_VARIANTS[$variant])) imageFail(400, 'Unknown image size');
    $path = projectImagePath($projectId, $variant);
    if (!is_file($path)) imageFail(404, 'No image of that size yet');

    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    // The form adds ?v=<mtime>, so a replaced image is a new URL; private so a
    // shared cache never holds an unreleased product.
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

header('Content-Type: application/json');

if ($method === 'POST') {
    $file = $_FILES['image'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) imageFail(400, 'Choose an image to upload.');
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        imageFail(413, 'That image is larger than this server accepts (upload_max_filesize is ' . ini_get('upload_max_filesize') . ').');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        imageFail(400, 'The upload failed (code ' . (int) $file['error'] . '). Please try again.');
    }

    $variant = trim((string) ($_POST['variant'] ?? ''));
    $error   = projectImageSave($projectId, $file['tmp_name'], $variant !== '' ? $variant : null);
    if ($error !== '') imageFail(422, $error);

    echo json_encode(['ok' => true] + projectImageInfo($projectId));
    exit;
}

if ($method === 'DELETE') {
    projectImageDelete($projectId);
    echo json_encode(['ok' => true] + projectImageInfo($projectId));
    exit;
}

imageFail(405, 'Method not allowed');

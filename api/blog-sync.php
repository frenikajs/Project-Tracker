<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/blog-link.php';

header('Content-Type: application/json');

// ── /api/blog-sync.php — the project's posts on blog.frenikadevon.com ────────
//
//   GET  ?projectId=12                       the Blog Posts card: each post's
//                                            title, publish time, status, links
//                                            (from what was last heard; no call
//                                            to the blog)
//   POST {projectId: 12}                     bring every post up to date (every
//                                            Save): retry a failed create, send
//                                            a moved date, give a new post its
//                                            first image
//   POST {projectId: 12, images: true}       the same, and replace the featured
//                                            images (the Update Image button)
//   POST {projectId: 12, posts: [{type, post}, …]}
//                                            the import: store the bundle's
//                                            `blogPosts` and create them
//   POST {projectId: 12, post: {…}}          an older bundle's single
//                                            `blogPost`, stored as the tips post
//
// POST always answers 200 with the result of blogSyncProject() (lib/blog-link.php)
// — a blog that is down is a toast, never a failed save. `skipped` means there
// is nothing to do (most projects have no blog posts).

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $projectId = (int) ($_GET['projectId'] ?? 0);
    if ($projectId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'projectId is required']);
        exit;
    }
    if (!blogPostsMigrated($pdo)) {
        echo json_encode(['available' => false, 'reason' => 'Run sql/060_project_blog_posts.sql (Diagnostics > Database).', 'posts' => []]);
        exit;
    }
    try {
        echo json_encode(['available' => true, 'posts' => blogPostsForCard($pdo, $projectId)]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load blog posts', 'detail' => errorDetail($e)]);
    }
    exit;
}

if ($method !== 'POST') {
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

$posts = null;
if (isset($input['posts']) && is_array($input['posts']) && $input['posts']) {
    $posts = $input['posts'];
} elseif (isset($input['post']) && is_array($input['post'])) {
    if (trim((string) ($input['post']['title'] ?? '')) === '') {
        echo json_encode(['ok' => false, 'error' => 'the blogPost has no "title"']);
        exit;
    }
    $posts = [['type' => 'tips', 'post' => $input['post']]];
}

echo json_encode(blogSyncProject($pdo, $projectId, $posts, !empty($input['images'])));

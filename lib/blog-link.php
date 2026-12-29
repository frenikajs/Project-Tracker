<?php
/**
 * lib/blog-link.php — a project's posts on blog.frenikadevon.com.
 *
 * The puzzle skill writes FOUR posts into Project Data.json as `blogPosts`
 * (each a blog Import Post JSON object, tagged with its type):
 *
 *   craft      behind the design     blog_craft_post      T - 14
 *   launch     "<Title> is here"     blog_post            T
 *   tips       best times to do one  blog_tips_post       T + 1
 *   evergreen  an SEO post           blog_evergreen_post  T + 14
 *
 * This file turns each into a real post and keeps it in step with the project,
 * through the blog's token-protected project-api.php (which addresses a post by
 * its own id AND the project slug, so one project can own several):
 *
 *   IMPORT  js/main.js -> api/blog-sync.php stores each post on ProjectBlogPosts
 *           (sql/060) and creates it, SCHEDULED for 9:00 on its Important Date.
 *           A bundle's older single `blogPost` is the `tips` post.
 *   SAVE    every form Save calls api/blog-sync.php again: a create that
 *           failed is retried, a moved date is sent, and a post with no
 *           image yet gets its first one.
 *   SLIP    rescheduleProjectPlan() (lib/project-write.php) moves the dates and
 *           then calls this, so a release date changed from the form or the MCP
 *           connector moves the posts. The blog only moves a post still scheduled.
 *   IMAGE   the `blog` size of the product image (1600x1000) is every post's
 *           featured image. A new image replaces it only when Update Image is
 *           pressed on the form ($newImage).
 *   LINKS   {puzzle_preview_link} / {etsy_link} in a post's content are filled
 *           in when it is created (lib/copy-links.php): the vault preview page
 *           and the /go/etsy/<slug> pretty link.
 *
 * WHAT IS REMEMBERED (per post): the blog's id, the publish time and image hash
 * last sent, and the status / URLs last heard (the form's Blog Posts card reads
 * them, with no call to the blog). A re-import never makes a second post or
 * overwrites one already created. A post deleted on the blog answers "gone";
 * its JSON is dropped so it is not re-created behind the deletion's back.
 *
 * BEST-EFFORT everywhere: a second server being down must never cost a save.
 * Every function returns a result array and never throws.
 */

require_once __DIR__ . '/project-dates.php';      // dateFromOffset()
require_once __DIR__ . '/project-images.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/outbound.php';           // outboundExec() — cap, cool-down
require_once __DIR__ . '/copy-links.php';         // copyLinkMap()

// The time of day every post publishes (America/Chicago, the blog's timezone).
const BLOG_POST_TIME = '09:00';
// The product-image size sent as each post's featured image.
const BLOG_POST_IMAGE_VARIANT = 'blog';

// The post types: label, the Important Date it publishes on, the fallback
// offset from the Etsy release when that date is missing, and the order.
const BLOG_POST_TYPES = [
    'craft'     => ['label' => 'Behind the design', 'dateKey' => 'blog_craft_post',     'days' => -14, 'sortOrder' => 10],
    'launch'    => ['label' => 'Launch',            'dateKey' => 'blog_post',           'days' => 0,   'sortOrder' => 20],
    'tips'      => ['label' => 'Puzzle tips',       'dateKey' => 'blog_tips_post',      'days' => 1,   'sortOrder' => 30],
    'evergreen' => ['label' => 'Evergreen',         'dateKey' => 'blog_evergreen_post', 'days' => 14,  'sortOrder' => 40],
];

/** [apiUrl, token], or null with $why set when the link is not configured. */
function blogLinkConfig(?string &$why = null): ?array {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (is_file($integrations)) require_once $integrations;
    $url   = defined('BLOG_PROJECT_API') ? BLOG_PROJECT_API : 'https://blog.frenikadevon.com/project-api.php';
    $token = defined('BLOG_API_TOKEN') ? (string) BLOG_API_TOKEN : '';
    if (strlen($token) < 32) {
        $why = 'BLOG_API_TOKEN is not set in config/integrations.php (it must equal PROJECT_API_TOKEN in the blog\'s config.php)';
        return null;
    }
    return [$url, $token];
}

/** Whether sql/060 has run. */
function blogPostsMigrated(PDO $pdo): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = schemaHasTable($pdo, 'ProjectBlogPosts'); }
        catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** Call the blog. Returns [$decodedBody|null, $httpStatus, $curlError]. */
function blogCall(array $cfg, string $method, array $payload): array {
    if (!function_exists('curl_init')) return [null, 0, 'PHP cURL is not available on this server'];
    [$url, $token] = $cfg;
    $target = $method === 'GET' ? $url . '?' . http_build_query($payload) : $url;
    $ch = curl_init($target);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Token: ' . $token],
        CURLOPT_CONNECTTIMEOUT => 5,
        // An image upload gets longer than a date change.
        CURLOPT_TIMEOUT        => isset($payload['image']) ? 30 : 10,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opts);
    // Best-effort, from a save / import / reschedule: never holds a process
    // on a blog that is struggling.
    [$body, $error, $status] = outboundExec($ch, $target, OUTBOUND_BACKGROUND);
    curl_close($ch);
    if ($body === false) return [null, $status, $error];
    return [json_decode((string) $body, true), $status, ''];
}

/** The blog's reply as one readable reason. */
function blogCallError(?array $body, int $status, string $error): string {
    if ($error !== '') return 'could not reach the blog (' . $error . ')';
    if (is_array($body) && isset($body['error'])) return (string) $body['error'];
    return 'the blog returned HTTP ' . $status;
}

/** Normalise a post type: "Behind the Design" / "blog-1" -> craft, etc. */
function blogPostKey($raw): string {
    $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $raw))), '_');
    $aliases = ['behind_the_design' => 'craft', 'design' => 'craft', 'blog_1' => 'craft', 'blog1' => 'craft',
                'blog_2' => 'launch', 'blog2' => 'launch', 'is_here' => 'launch',
                'best_times' => 'tips', 'blog_3' => 'evergreen', 'blog3' => 'evergreen', 'seo' => 'evergreen'];
    return substr($aliases[$key] ?? $key, 0, 30);
}

/**
 * When a post should publish: 'YYYY-MM-DD 09:00', from its Important Date,
 * else its offset from the Etsy release, else null (no date yet).
 */
function blogPostWhen(PDO $pdo, int $projectId, ?string $dateKey, int $fallbackDays = 1): ?string {
    $date = null;
    if ($dateKey) {
        $stmt = $pdo->prepare('SELECT dateValue FROM ProjectDates WHERE projectID = ? AND dateKey = ?');
        $stmt->execute([$projectId, $dateKey]);
        $date = $stmt->fetchColumn() ?: null;
    }
    if (!$date) {
        $stmt = $pdo->prepare('SELECT releaseDate FROM Projects WHERE projectID = ?');
        $stmt->execute([$projectId]);
        $release = $stmt->fetchColumn();
        $date = $release ? dateFromOffset((string) $release, $fallbackDays) : null;
    }
    return $date ? substr((string) $date, 0, 10) . ' ' . BLOG_POST_TIME : null;
}

/** Update one ProjectBlogPosts row. */
function blogPostStore(PDO $pdo, int $rowId, array $fields): void {
    if (!$fields) return;
    $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($fields)));
    $pdo->prepare("UPDATE ProjectBlogPosts SET $sets WHERE blogRowID = ?")
        ->execute(array_merge(array_values($fields), [$rowId]));
}

/** The blog's post summary as columns to remember. */
function blogPostSummaryFields(array $post): array {
    return [
        'title'       => mb_substr((string) ($post['title'] ?? ''), 0, 500) ?: null,
        'blogStatus'  => isset($post['status']) ? substr((string) $post['status'], 0, 20) : null,
        'blogUrl'     => isset($post['url']) ? substr((string) $post['url'], 0, 500) : null,
        'blogEditUrl' => isset($post['editUrl']) ? substr((string) $post['editUrl'], 0, 500) : null,
    ];
}

/**
 * Store newly imported posts. $posts is a list of {type, post} (or a map
 * type => post). A post the blog already has is left alone; one not created
 * yet has its JSON replaced. Returns warnings.
 */
function blogPostsImport(PDO $pdo, int $projectId, array $posts): array {
    $warnings = [];
    if (array_keys($posts) !== range(0, count($posts) - 1)) {
        $list = [];
        foreach ($posts as $k => $v) $list[] = ['type' => $k, 'post' => $v];
        $posts = $list;
    }
    $up = $pdo->prepare(
        'INSERT INTO ProjectBlogPosts (projectID, postKey, postJson, title, dateKey, sortOrder)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            postJson  = IF(blogPostId IS NULL, VALUES(postJson), postJson),
            title     = IF(blogPostId IS NULL, VALUES(title), title),
            lastError = IF(blogPostId IS NULL, NULL, lastError),
            dateKey   = VALUES(dateKey)'
    );
    foreach ($posts as $i => $item) {
        $json = is_array($item) && is_array($item['post'] ?? null) ? $item['post'] : null;
        $key  = is_array($item) ? blogPostKey($item['type'] ?? $item['key'] ?? '') : '';
        if ($json === null || $key === '' || trim((string) ($json['title'] ?? '')) === '') {
            $warnings[] = 'blog post #' . ($i + 1) . ' skipped (needs a type and a post with a title)';
            continue;
        }
        $known   = BLOG_POST_TYPES[$key] ?? null;
        $dateKey = trim((string) ($item['dateKey'] ?? '')) ?: ($known['dateKey'] ?? null);
        $up->execute([
            $projectId, $key, json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            mb_substr(trim((string) $json['title']), 0, 500), $dateKey, $known['sortOrder'] ?? (100 + $i),
        ]);
    }
    return $warnings;
}

/**
 * Bring every one of the project's blog posts up to date. $posts, when given,
 * are newly imported posts (blogPostsImport() shape), stored first. $newImage is
 * the Update Image button: replace a featured image that has changed. Without it
 * only a post that has never had one gets the image.
 *
 * Returns ['ok' => bool, 'skipped' => ?string, 'created' => int, 'existing' => int,
 *          'moved' => int, 'image' => int, 'post' => ?array (the last summary),
 *          'posts' => [{key, label, ok, created, existing, moved, image, publishAt, error}],
 *          'warnings' => [...], 'error' => ?string]
 * `ok` is false when any post failed; `error` then names them.
 */
function blogSyncProject(PDO $pdo, int $projectId, ?array $posts = null, bool $newImage = false): array {
    $out = ['ok' => true, 'skipped' => null, 'created' => 0, 'existing' => 0, 'moved' => 0,
            'image' => 0, 'post' => null, 'posts' => [], 'warnings' => [], 'error' => null];
    $fail = function (string $why) use (&$out) { $out['ok'] = false; $out['error'] = $why; return $out; };

    try {
        if (!blogPostsMigrated($pdo)) {
            if ($posts === null) { $out['skipped'] = 'not migrated'; return $out; }
            return $fail('run sql/060_project_blog_posts.sql (Diagnostics → Database → Update Database), then Save the project');
        }
        if ($posts) $out['warnings'] = blogPostsImport($pdo, $projectId, $posts);

        $stmt = $pdo->prepare('SELECT * FROM ProjectBlogPosts WHERE projectID = ? AND (blogPostId IS NOT NULL OR postJson IS NOT NULL) ORDER BY sortOrder, blogRowID');
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) { $out['skipped'] = 'no blog posts'; return $out; }   // most projects

        $p = $pdo->prepare('SELECT slug FROM Projects WHERE projectID = ?');
        $p->execute([$projectId]);
        $slug = strtolower(trim((string) $p->fetchColumn()));
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            return $fail('the project needs a lowercase-hyphenated slug — its blog posts are linked to the project by it');
        }
        $cfg = blogLinkConfig($why);
        if ($cfg === null) return $fail($why);

        $imagePath = projectImageEnsureVariant($projectId, BLOG_POST_IMAGE_VARIANT);
        $imageSha  = $imagePath ? sha1_file($imagePath) : null;
        $links     = null;
        $errors    = [];

        foreach ($rows as $row) {
            $key   = (string) $row['postKey'];
            $type  = BLOG_POST_TYPES[$key] ?? null;
            $label = $type['label'] ?? ucwords(str_replace('_', ' ', $key));
            $res   = ['key' => $key, 'label' => $label, 'ok' => true, 'created' => false, 'existing' => false,
                      'moved' => false, 'image' => false, 'publishAt' => null, 'error' => null];
            $rowId  = (int) $row['blogRowID'];
            $postId = (int) ($row['blogPostId'] ?? 0);
            $when   = blogPostWhen($pdo, $projectId, $row['dateKey'], (int) ($type['days'] ?? 1));
            $store  = [];

            // ── Create (first time, or a retry after a failed create) ──
            if ($postId === 0) {
                $json = json_decode((string) $row['postJson'], true);
                if ($when === null) {
                    $res['ok'] = false; $res['error'] = 'set the Etsy release date first';
                } elseif (!is_array($json)) {
                    $res['ok'] = false; $res['error'] = 'the stored post JSON is not valid';
                } else {
                    $links = $links ?? copyLinkMap($pdo, $projectId, 'general');
                    foreach (['content', 'excerpt'] as $f) {
                        if (isset($json[$f]) && is_string($json[$f])) $json[$f] = strtr($json[$f], $links);
                    }
                    [$body, $status, $err] = blogCall($cfg, 'POST', [
                        'action' => 'create', 'project_slug' => $slug, 'publish_at' => $when, 'post' => $json,
                    ]);
                    if (!is_array($body) || empty($body['ok'])) {
                        $res['ok'] = false; $res['error'] = blogCallError($body, $status, $err);
                    } else {
                        $postId = (int) $body['post']['id'];
                        $res['existing']  = !empty($body['existing']);
                        $res['created']   = !$res['existing'];
                        $res['publishAt'] = $body['post']['publishAt'] ?? $when;
                        $out['post'] = $body['post'];
                        $store = ['blogPostId' => $postId, 'blogPostAt' => $when . ':00', 'lastError' => null]
                               + blogPostSummaryFields($body['post']);
                        $row['blogPostAt'] = $when . ':00';
                    }
                }
            }

            // ── Update: a moved date, a new image ──
            if ($res['ok'] && $postId > 0) {
                $payload = ['action' => 'update', 'project_slug' => $slug, 'post_id' => $postId];
                $sentAt  = $row['blogPostAt'] ? substr((string) $row['blogPostAt'], 0, 16) : null;
                if ($when !== null && $when !== $sentAt) $payload['publish_at'] = $when;
                if ($imageSha && ($newImage ? $imageSha !== ($row['blogImageSha'] ?? null) : empty($row['blogImageSha']))) {
                    $payload['image'] = ['data' => base64_encode((string) file_get_contents($imagePath))];
                }
                if (isset($payload['publish_at']) || isset($payload['image'])) {
                    [$body, $status, $err] = blogCall($cfg, 'POST', $payload);
                    if (is_array($body) && !empty($body['gone'])) {
                        // Deleted (or unlinked) on the blog: forget it, JSON
                        // included, so the next Save does not make it again.
                        $store = ['blogPostId' => null, 'postJson' => null, 'blogPostAt' => null,
                                  'blogImageSha' => null, 'blogStatus' => 'deleted', 'lastError' => null];
                        $res['ok'] = false; $res['error'] = 'deleted on the blog, so the link was removed';
                    } elseif (!is_array($body) || empty($body['ok'])) {
                        $res['ok'] = false; $res['error'] = blogCallError($body, $status, $err);
                    } else {
                        if (isset($payload['publish_at'])) {
                            $store['blogPostAt'] = $when . ':00';   // remembered even when the blog declined (already live)
                            $res['moved'] = !empty($body['date']['moved']);
                        }
                        if (isset($payload['image'])) {
                            $store['blogImageSha'] = $imageSha;
                            $res['image'] = true;
                        }
                        if (!empty($body['post'])) {
                            $store += blogPostSummaryFields($body['post']);
                            $res['publishAt'] = $body['post']['publishAt'] ?? null;
                            $out['post'] = $body['post'];
                        }
                        $store['lastError'] = null;
                    }
                }
            }

            if (!$res['ok'] && !array_key_exists('blogStatus', $store)) {
                $store['lastError'] = mb_substr((string) $res['error'], 0, 500);
            }
            blogPostStore($pdo, $rowId, $store);

            if (!$res['ok']) $errors[] = "$label post: " . $res['error'];
            foreach (['created', 'existing', 'moved', 'image'] as $k) $out[$k] += $res[$k] ? 1 : 0;
            $out['posts'][] = $res;
        }

        if ($errors) { $out['ok'] = false; $out['error'] = implode('; ', $errors); }
        return $out;
    } catch (Throwable $e) {
        error_log('blog-link: ' . $e->getMessage());
        return $fail('the blog link failed — see the server error log');
    }
}

/** The project's posts for the Blog Posts card: no call to the blog. */
function blogPostsForCard(PDO $pdo, int $projectId): array {
    $stmt = $pdo->prepare('SELECT * FROM ProjectBlogPosts WHERE projectID = ? ORDER BY sortOrder, blogRowID');
    $stmt->execute([$projectId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key  = (string) $row['postKey'];
        $type = BLOG_POST_TYPES[$key] ?? null;
        $json = json_decode((string) ($row['postJson'] ?? ''), true);
        $when = $row['blogPostAt'] ? substr((string) $row['blogPostAt'], 0, 16)
              : blogPostWhen($pdo, $projectId, $row['dateKey'], (int) ($type['days'] ?? 1));
        $out[] = [
            'key'       => $key,
            'label'     => $type['label'] ?? ucwords(str_replace('_', ' ', $key)),
            'title'     => (string) ($row['title'] ?: (is_array($json) ? ($json['title'] ?? '') : '')),
            'metaTitle' => is_array($json) ? (string) ($json['meta_title'] ?? '') : '',
            'publishAt' => $when,
            'created'   => !empty($row['blogPostId']),
            'status'    => $row['blogStatus'],
            'url'       => $row['blogUrl'],
            'editUrl'   => $row['blogEditUrl'],
            'error'     => $row['lastError'],
        ];
    }
    return $out;
}

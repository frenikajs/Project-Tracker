<?php
/**
 * The hand work behind the automation, read from and written to Priorities.
 *
 *  - needsYouTasks(): the running list on needs-you.php. Every open task that a
 *    person has to do or check, across all products, found by how its title
 *    starts (NEEDS_YOU_KINDS), so tasks already in Priorities are on it too.
 *  - completePostedTasks(): the Content Generator says a post went out
 *    (api/post-published.php) and the task about that post is checked off.
 *  - completePublishedBlogs(): the same for blog posts, asked of the blog.
 */

require_once __DIR__ . '/linked-db.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/blog-link.php';

/** kind => [label, SQL LIKE patterns for the task's title]. First match wins. */
const NEEDS_YOU_KINDS = [
    'comment' => ['First comment', ['Add the first comment%']],
    'page'    => ['Landing page', ['Verify the landing page%']],
    'read'    => ['Read posts', ['Read the scheduled posts%', 'Review and approve%']],
    'import'  => ['Import', ['Import Project Data%']],
    'listing' => ['Listing', ['Publish the Etsy listing%', 'Publish the Shopify product%']],
    'blog'    => ['Blog', ['Blog % goes live%', 'Publish the blog post%', 'Publish the evergreen blog%', 'Publish Blog%']],
    'patreon' => ['Patreon', ['Patreon:%', 'Publish the Patreon%', 'Schedule the % Patreon posts%']],
    'image'   => ['Instagram', ['Make the Instagram%']],
];

/**
 * What a task's description says when a published post finishes it. The skills
 * write it, as a line of its own:
 *   Checks itself off when posted: Instagram, May 11, 2027 (starts: You don't need)
 */
const POSTED_MARKER = 'Checks itself off when posted: ';

/** Launch posts have no marker: their tasks are known by title. */
const POSTED_LAUNCH_TITLES = ['coming_soon' => 'Coming Soon', 'available_now' => 'Available Now', 'last_call' => 'Last Call'];

/** Every open hand task, soonest first (undated last): [{itemID, title, description, dueDate, category, brand, kind, label}]. */
function needsYouTasks(): array {
    $like = [];
    foreach (NEEDS_YOU_KINDS as [, $patterns]) array_push($like, ...$patterns);
    // Some tasks carry a pin in front of their title.
    $title = "TRIM(LEADING '📌 ' FROM p.item)";
    $s = linkedDb('priorities')->prepare(
        "SELECT p.priorityID AS itemID, p.item AS title, p.description, p.dueDate, p.project AS brand, c.category
           FROM Priorities p LEFT JOIN Categories c ON c.categoryID = p.categoryID
          WHERE p.isCompleted = FALSE AND (" . implode(' OR ', array_fill(0, count($like), "$title LIKE ?")) . ')
          ORDER BY p.dueDate IS NULL, p.dueDate, p.priority, p.priorityID');
    $s->execute($like);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) {
        $r['itemID'] = (int)$r['itemID'];
        $r['kind'] = needsYouKind((string)$r['title']);
        $r['label'] = NEEDS_YOU_KINDS[$r['kind']][0] ?? 'Task';
    }
    return $rows;
}

function needsYouKind(string $title): string {
    $title = preg_replace('/^📌\s*/u', '', $title);
    foreach (NEEDS_YOU_KINDS as $kind => [, $patterns]) {
        foreach ($patterns as $p) {
            if (preg_match('/^' . str_replace('%', '.*', preg_quote($p, '/')) . '$/isu', $title)) return $kind;
        }
    }
    return '';
}

/** Check one task off (or put it back). */
function needsYouComplete(int $itemID, bool $done): bool {
    $by = prioritiesHasCheckedBy() ? ', checkedBy = ' . ($done ? "'Project Tracker'" : 'NULL') : '';
    $s = linkedDb('priorities')->prepare("UPDATE Priorities SET isCompleted = ?$by WHERE priorityID = ? AND isCompleted = ?");
    $s->execute([$done ? 1 : 0, $itemID, $done ? 0 : 1]);
    return $s->rowCount() > 0;
}

function prioritiesHasCheckedBy(): bool {
    return (bool)linkedDb('priorities')->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Priorities' AND COLUMN_NAME = 'checkedBy'")->fetchColumn();
}

/** Check off these open tasks ([{priorityID, item}]) and return their titles. */
function needsYouCheckOff(array $tasks, string $by): array {
    $set = prioritiesHasCheckedBy() ? ', checkedBy = ' . linkedDb('priorities')->quote($by) : '';
    $done = linkedDb('priorities')->prepare("UPDATE Priorities SET isCompleted = TRUE$set WHERE priorityID = ? AND isCompleted = FALSE");
    $titles = [];
    foreach ($tasks as $t) {
        $done->execute([(int)$t['priorityID']]);
        if ($done->rowCount()) $titles[] = (string)$t['item'];
    }
    return $titles;
}

/** Lower case, straight quotes, single spaces: a caption pasted by hand still matches. */
function needsYouPlain(string $text): string {
    $text = strtr($text, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"']);
    return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
}

/**
 * One published post {platform, ref, product, planned: Y-m-d, text}: check off the
 * open tasks it finishes. Returns their titles. Throws when a database can't be
 * reached, so the caller sends the post again.
 *
 *  - a launch post ("<project id>:<type>") finishes that project's Instagram task
 *    named after it;
 *  - any other post finishes the task whose marker names its platform and either
 *    how its text starts, or its own product and day.
 */
function completePostedTasks(PDO $pdo, array $post): array {
    $db = linkedDb('priorities');
    if (preg_match('/^(\d+):([a-z_]+)$/', (string)($post['ref'] ?? ''), $m)) {
        if (!isset(POSTED_LAUNCH_TITLES[$m[2]])) return [];
        $s = $pdo->prepare('SELECT projectName FROM Projects WHERE projectID = ?');
        $s->execute([(int)$m[1]]);
        $q = $db->prepare("SELECT p.priorityID, p.item FROM Priorities p JOIN Categories c ON c.categoryID = p.categoryID
                            WHERE c.category = ? AND p.isCompleted = FALSE AND p.item LIKE ?
                              AND (p.item LIKE '%Instagram%' OR p.item LIKE 'IG %' OR p.item LIKE '% IG %')");
        $q->execute([(string)$s->fetchColumn(), '%' . POSTED_LAUNCH_TITLES[$m[2]] . '%']);
        return needsYouCheckOff($q->fetchAll(), 'Content (posted)');
    }

    $platform = ucfirst(strtolower(trim((string)($post['platform'] ?? ''))));
    if ($platform === '') return [];
    $q = $db->prepare('SELECT p.priorityID, p.item, p.description, c.category FROM Priorities p
                         JOIN Categories c ON c.categoryID = p.categoryID
                        WHERE p.isCompleted = FALSE AND p.description LIKE ?');
    $q->execute(['%' . POSTED_MARKER . $platform . ', %']);
    $text = needsYouPlain((string)($post['text'] ?? ''));
    $product = needsYouPlain((string)($post['product'] ?? ''));
    $day = DateTime::createFromFormat('!Y-m-d', (string)($post['planned'] ?? ''));
    $match = array_filter($q->fetchAll(), function ($t) use ($platform, $text, $product, $day) {
        $line = '/' . preg_quote(POSTED_MARKER . $platform, '/') . ', (\w+ \d+, \d{4})(?: \(starts: (.+)\))?\s*$/mu';
        if (!preg_match($line, (string)$t['description'], $m)) return false;
        $start = needsYouPlain($m[2] ?? '');
        if (mb_strlen($start) >= 15 && str_starts_with($text, $start)) return true;
        return $product !== '' && $day && $product === needsYouPlain((string)$t['category']) && $m[1] === $day->format('F j, Y');
    });
    return needsYouCheckOff($match, 'Content (posted)');
}

/**
 * Blog posts whose time has come: ask the blog whether each one really went out
 * and check off its "Blog ... goes live" task. One already known to be published
 * is not asked about again. Best-effort: a blog that is down waits for next time.
 */
function completePublishedBlogs(PDO $pdo): array {
    if (!blogPostsMigrated($pdo)) return [];
    $cfg = blogLinkConfig($why);
    if ($cfg === null) return [];
    $rows = $pdo->query("SELECT b.blogRowID, b.blogPostId, DATE(b.blogPostAt) AS day, p.slug, p.projectName
                           FROM ProjectBlogPosts b JOIN Projects p ON p.projectID = b.projectID
                          WHERE b.blogPostId IS NOT NULL AND COALESCE(b.blogStatus, '') NOT IN ('published', 'deleted')
                            AND b.blogPostAt BETWEEN " . $pdo->quote(date('Y-m-d H:i:s', strtotime('-30 days'))) . ' AND ' . $pdo->quote(date('Y-m-d H:i:s')) . '
                          ORDER BY b.blogPostAt DESC LIMIT 5')->fetchAll();
    $titles = [];
    foreach ($rows as $r) {
        [$body, $status] = blogCall($cfg, 'GET', ['post_id' => (int)$r['blogPostId'], 'project_slug' => (string)$r['slug']]);
        if ($status === 0) break;   // the blog is unreachable: don't wait on it again
        if (($body['post']['status'] ?? '') !== 'published') continue;
        $q = linkedDb('priorities')->prepare("SELECT p.priorityID, p.item FROM Priorities p JOIN Categories c ON c.categoryID = p.categoryID
                                               WHERE c.category = ? AND p.isCompleted = FALSE AND p.dueDate = ? AND p.item LIKE '%Blog %goes live%'");
        $q->execute([(string)$r['projectName'], $r['day']]);
        array_push($titles, ...needsYouCheckOff($q->fetchAll(), 'Blog (published)'));
        // Last, so a Priorities outage above leaves this post to be tried again.
        $pdo->prepare("UPDATE ProjectBlogPosts SET blogStatus = 'published' WHERE blogRowID = ?")->execute([(int)$r['blogRowID']]);
    }
    return $titles;
}

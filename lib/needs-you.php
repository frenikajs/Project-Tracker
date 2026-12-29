<?php
/**
 * The hand work behind the automation, read from and written to Priorities.
 *
 *  - needsYouTasks(): one project's open by-hand tasks, for its Needs You list
 *    (js/needs-you.js), grouped by NEEDS_YOU_KINDS from how each title reads.
 *  - completePostedTasks(): the Content Generator says a post went out
 *    (api/post-published.php) and the task about that post is checked off.
 *  - completePublishedBlogs(): the same for blog posts, asked of the blog.
 */

require_once __DIR__ . '/linked-db.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/blog-link.php';
require_once __DIR__ . '/campaigns.php';   // campaignTasksForProject()

/**
 * kind => [label, regex on the task's title, without its product's name]. First match
 * wins. Any other product task is 'other'.
 */
const NEEDS_YOU_KINDS = [
    'comment'  => ['First comments', '^Add the first comment'],
    'page'     => ['Landing pages', 'landing page'],
    'read'     => ['Posts to read', '^(Read the scheduled posts|Review and approve)'],
    'email'    => ['Emails', '^Email:|^Send .*\bemail\b|^Email the|\bemails and links\b'],
    'patreon'  => ['Patreon posts', '^Patreon:|Patreon posts?\b|^Publish the Patreon|^Post .*\bon Patreon\b'],
    'blog'     => ['Blog posts', '^Blog\b|\bblog post\b|^Publish (the )?.*\bblog\b'],
    'after'    => ['After launch', '^Retro\b|^Archive\b|look-?back|review requests?|honest reviews|cross-?sell|\b(tag|SEO|keyword)\b.*refresh|^Refresh |follow-?up|^Share real|^Re-?share|^Point other|^Watch the first|^Check Metrics|Desk numbers|Licenses tab'],
    'promo'    => ['Ads and promotions', '^Other marketing|\bads\b|outreach|^(Run|End) the\b|^End .*promotion|^Share it with|promotion\b|\bpush\b.*(for|before|:)|last-?call before'],
    'image'    => ['Instagram images', '^Make the (Instagram|Reel)|^Pick the cover'],
    'media'    => ['Other images and filming', '^Make the|^Filming|^Recording|cover art|card art|product image|social templates|launch art'],
    'pins'     => ['Pinterest', '\bpins?\b|Pinterest'],
    'social'   => ['Social posts to schedule', '^(IG|Instagram|TikTok)\b.*:|^Schedule this week|social (media )?(content|posts)|^Schedule the launch campaign|unlock posts|(carousel|post|story|reel)\b.* is scheduled'],
    'ready'    => ['Checks and testing', '^(Finalize|Final check|Fix|Play|Playtest|Invite|Import)|^Confirm (?!.*\bcodes?\b)|^Test (families|both ways)|privacy rules|finalized|complete:|dry run|\bbeta\b'],
    'desk'     => ['Puzzle Desk and codes', '\bDesk\b|\bcodes?\b'],
    'shop'     => ['Shop and listings', 'listing|Shopify|Etsy|Amazon|KDP|Stripe|\bprices?\b|\bsale\b|^Access Live|^Go live|test purchase|store launch'],
    'other'    => ['Other tasks', '.'],
];

/**
 * What a task's description says when a published post finishes it. The skills
 * write it, as a line of its own:
 *   Checks itself off when posted: Instagram, May 11, 2027 (starts: You don't need)
 */
const POSTED_MARKER = 'Checks itself off when posted: ';

/** Launch posts have no marker: their tasks are known by title. */
const POSTED_LAUNCH_TITLES = ['coming_soon' => 'Coming Soon', 'available_now' => 'Available Now', 'last_call' => 'Last Call'];

/**
 * Every open task a person has to do for one project: its own Priorities tasks (filed
 * under its name) and the campaign tasks it shares. By kind, then soonest first (undated
 * last): [{itemID, title, description, dueDate, campaign, kind, label}].
 *
 * A blog post the blog has scheduled finishes its own task, so that task is left out
 * until the day after it was due: still open then, the post did not go out.
 */
function needsYouTasks(PDO $pdo, int $projectId, string $projectName): array {
    $shared = needsYouShared($pdo, $projectId);
    $scheduled = [];
    if (blogPostsMigrated($pdo)) {
        $s = $pdo->prepare("SELECT DATE(blogPostAt) FROM ProjectBlogPosts
                             WHERE projectID = ? AND blogPostId IS NOT NULL AND blogPostAt IS NOT NULL
                               AND COALESCE(blogStatus, 'scheduled') IN ('scheduled', 'published')");
        $s->execute([$projectId]);
        $scheduled = array_flip($s->fetchAll(PDO::FETCH_COLUMN));
    }

    $in = $shared ? ' OR p.priorityID IN (' . implode(',', array_fill(0, count($shared), '?')) . ')' : '';
    $q = linkedDb('priorities')->prepare(
        "SELECT p.priorityID AS itemID, p.item AS title, p.description, p.dueDate
           FROM Priorities p LEFT JOIN Categories c ON c.categoryID = p.categoryID
          WHERE p.isCompleted = FALSE AND (c.category = ?$in)
          ORDER BY p.dueDate IS NULL, p.dueDate, p.priority, p.priorityID");
    $q->execute([$projectName, ...array_keys($shared)]);
    $today = date('Y-m-d');
    // Shown in the order of NEEDS_YOU_KINDS, with the work that follows a launch at the end.
    $last = ['promo', 'after', 'other'];
    $byKind = array_fill_keys([...array_diff(array_keys(NEEDS_YOU_KINDS), $last), ...$last], []);
    foreach ($q->fetchAll() as $r) {
        $r['itemID'] = (int)$r['itemID'];
        $r['title'] = trim((string)preg_replace('/^📌\s*/u', '', (string)$r['title']));
        $r['dueDate'] = substr((string)$r['dueDate'], 0, 10) ?: null;
        if ($r['dueDate'] >= $today && isset($scheduled[$r['dueDate']]) && preg_match('/Blog .*goes live/iu', $r['title'])) continue;
        $r['campaign'] = $shared[$r['itemID']] ?? null;
        $r['kind'] = needsYouKind($r['title'], $projectName);
        $r['label'] = NEEDS_YOU_KINDS[$r['kind']][0];
        $byKind[$r['kind']][] = $r;
    }
    return array_merge(...array_values($byKind));
}

/** The campaign tasks a project shares: priorityID => campaign name. Best-effort. */
function needsYouShared(PDO $pdo, int $projectId): array {
    try {
        return array_column(campaignTasksForProject($pdo, $projectId), 'campaignName', 'priorityID');
    } catch (Throwable $e) {
        error_log('needs-you campaign tasks: ' . $e->getMessage());
        return [];
    }
}

/** The product's name is left out first: "The Sunset Cinema Code" is not about a code. */
function needsYouKind(string $title, string $product = ''): string {
    if ($product !== '') $title = trim(str_ireplace($product, '', $title));
    foreach (NEEDS_YOU_KINDS as $kind => [, $pattern]) {
        if (preg_match('~' . $pattern . '~iu', $title)) return $kind;
    }
    return 'other';
}

/** Check one of a project's tasks off, or put it back. False when the task isn't the project's. */
function needsYouComplete(PDO $pdo, int $projectId, string $projectName, int $itemID, bool $done): bool {
    $db = linkedDb('priorities');
    if (!isset(needsYouShared($pdo, $projectId)[$itemID])) {
        $q = $db->prepare('SELECT 1 FROM Priorities p JOIN Categories c ON c.categoryID = p.categoryID WHERE p.priorityID = ? AND c.category = ?');
        $q->execute([$itemID, $projectName]);
        if (!$q->fetchColumn()) return false;
    }
    $by = prioritiesHasCheckedBy() ? ', checkedBy = ' . ($done ? "'Project Tracker'" : 'NULL') : '';
    $db->prepare("UPDATE Priorities SET isCompleted = ?$by WHERE priorityID = ? AND isCompleted = ?")->execute([$done ? 1 : 0, $itemID, $done ? 0 : 1]);
    return true;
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

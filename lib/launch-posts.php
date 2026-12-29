<?php
/**
 * lib/launch-posts.php: a launch's three Instagram posts, scheduled in the
 * Content app from the images in the project's Dropbox folder
 * (docs/Launch_Posts_Plan.md, rules in config/launch-posts.php).
 *
 * Three ways in:
 *   launchPostsImport()  the bundle's `launchPosts` captions (sql/080). Sends nothing.
 *   launchPostSend()     the form's "Images are ready" button, ONE post per call:
 *                        find the picture in Dropbox, make it an Instagram JPEG,
 *                        schedule it. The only thing that ever schedules a post.
 *   launchPostsMove()    after a save, a date import or a reschedule: posts that
 *                        are already scheduled follow the project's dates. It never
 *                        schedules one that wasn't, and never touches one that is out.
 *
 * The Content app keeps each post under the reference "<projectID>:<postKey>"
 * (its launch_lib.php), so a second press replaces the waiting post and a
 * published one can't be sent again.
 *
 * Nothing here throws; every problem comes back as a sentence.
 */

require_once __DIR__ . '/../config/errors.php';
require_once __DIR__ . '/../config/launch-posts.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/registry.php';      // registryResolve(), registryInferStorePlatforms()
require_once __DIR__ . '/campaigns.php';     // campaignLaunchDate(), campaignDay()
require_once __DIR__ . '/copy-links.php';    // copyLinkMap()
require_once __DIR__ . '/dropbox.php';
require_once __DIR__ . '/outbound.php';

function launchPostsEnabled(PDO $pdo): bool {
    return schemaHasTable($pdo, 'ProjectLaunchPosts');
}

/** "Coming Soon" / "coming-soon-post" / "last chance" → the post's key, or ''. */
function launchPostKey($raw): string {
    $k = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $raw))), '_');
    $k = preg_replace('/_post$/', '', $k);
    $k = ['teaser' => 'coming_soon', 'launch' => 'available_now', 'release' => 'available_now',
          'last_chance' => 'last_call'][$k] ?? $k;
    return isset(LAUNCH_POST_TYPES[$k]) ? $k : '';
}

/** "12:00", "9:30 AM", "7 pm" → HH:MM, or null. */
function launchPostTime($raw): ?string {
    if (!preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)?$/i', trim((string) $raw), $m)) return null;
    $h = (int) $m[1];
    $i = (int) ($m[2] ?? 0);
    $ap = strtolower($m[3] ?? '');
    if ($ap === '' && ($m[2] ?? '') === '') return null;          // a bare "7" says too little
    if ($ap !== '') { if ($h < 1 || $h > 12) return null; $h = $h % 12 + ($ap === 'pm' ? 12 : 0); }
    return $h > 23 || $i > 59 ? null : sprintf('%02d:%02d', $h, $i);
}

function launchPostDay(string $date): string {
    return (new DateTimeImmutable($date))->format('M j, Y');
}

// ── What the project says ────────────────────────────────────────────────────

/** Everything the posts are worked out from, or null for an unknown project. */
function launchPostProject(PDO $pdo, int $projectId): ?array {
    $s = $pdo->prepare('SELECT d.*, p.* FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID WHERE p.projectID = ?');
    $s->execute([$projectId]);
    $p = $s->fetch(PDO::FETCH_ASSOC);
    if (!$p) return null;
    registryLoadDodProfiles($pdo);

    $p['stores'] = dodSalesPlatforms($p) ?? registryInferStorePlatforms($p, $p);
    // The public release. The Patreon date is early access, so it counts only
    // for a product sold on Patreon and nowhere else.
    $p['launch'] = campaignLaunchDate($pdo, $projectId, $p['stores'] === ['patreon']);

    $m = $pdo->prepare('SELECT dateValue FROM ProjectDates WHERE projectID = ? AND dateKey = ?');
    $m->execute([$projectId, LAUNCH_POST_COMING_SOON_DATE_KEY]);
    $p['comingSoon'] = campaignDay($m->fetchColumn() ?: null);
    return $p;
}

/** The holiday the Last Call counts down to: [date, name], or [null, why not]. */
function launchPostHoliday(PDO $pdo, ?string $season, string $launch): array {
    if (!$season) return [null, 'the project has no season'];
    $year = (int) substr($launch, 0, 4);
    $best = null;
    $label = $season;
    foreach ([$year - 1, $year, $year + 1] as $y) {
        foreach (seasonCalendar($pdo, $y) as $s) {
            if ($s['key'] !== $season) continue;
            $label = $s['label'];
            if (in_array($season, LAUNCH_POST_NO_LAST_CALL_SEASONS, true)) return [null, "{$label} has no single day to count down to"];
            if ($s['peak'] === null || $s['peak'] < $launch || ($best && $best[0] <= $s['peak'])) continue;
            $name = $label;
            foreach ($s['holidays'] as $h) if ($h['start'] === $s['peak']) { $name = $h['name']; break; }
            $best = [$s['peak'], $name];
        }
    }
    if (!$best || $best[0] > seasonAddDays($launch, LAUNCH_POST_LAST_CALL_WITHIN_DAYS)) {
        return [null, "this launch comes after {$label}"];
    }
    return $best;
}

/**
 * The day one post goes out: ['date' => ?Y-m-d, 'reason' => why that day, or why none].
 * $ownDate is the row's postDate (last_call only).
 */
function launchPostDate(PDO $pdo, array $p, string $key, ?string $ownDate): array {
    $launch = $p['launch'];
    if (!$launch) return ['date' => null, 'reason' => 'the project has no public release date'];

    if ($key === 'available_now') return ['date' => $launch, 'reason' => 'Release day'];

    if ($key === 'coming_soon') {
        [$date, $why] = $p['comingSoon'] ? [$p['comingSoon'], 'Same day as the Coming Soon email']
            : [seasonAddDays($launch, -LAUNCH_POST_COMING_SOON_DAYS), LAUNCH_POST_COMING_SOON_DAYS . ' days before release'];
        return $date < $launch ? ['date' => $date, 'reason' => $why]
            : ['date' => null, 'reason' => 'its day (' . launchPostDay($date) . ') is not before the release'];
    }

    if ($ownDate) {
        [$date, $why] = [$ownDate, 'Date from the import'];
    } else {
        [$holiday, $name] = launchPostHoliday($pdo, $p['season'] ?? null, $launch);
        if (!$holiday) return ['date' => null, 'reason' => $name];
        $date = seasonAddDays($holiday, -LAUNCH_POST_LAST_CALL_DAYS);
        $why  = LAUNCH_POST_LAST_CALL_DAYS . " days before {$name}";
    }
    return $date > $launch ? ['date' => $date, 'reason' => $why]
        : ['date' => null, 'reason' => 'its day (' . launchPostDay($date) . ') is not after the release'];
}

/** The caption as Instagram gets it: links filled in, hashtags last. */
function launchPostCaption(PDO $pdo, int $projectId, array $row): string {
    $text = trim((string) $row['caption']);
    $tags = trim((string) ($row['hashtags'] ?? ''));
    if ($tags !== '') $text .= "\n\n" . $tags;
    return strpos($text, '{') === false ? $text : strtr($text, copyLinkMap($pdo, $projectId, 'general'));
}

/** What Instagram would refuse about a caption, or null. */
function launchPostCaptionProblem(string $caption): ?string {
    if (mb_strlen($caption) > LAUNCH_POST_MAX_CHARS) {
        return 'the caption with its hashtags is ' . mb_strlen($caption) . ' characters; Instagram allows ' . LAUNCH_POST_MAX_CHARS;
    }
    $tags = preg_match_all('/#[\p{L}\p{N}_]+/u', $caption);
    return $tags > LAUNCH_POST_MAX_HASHTAGS ? "the caption has {$tags} hashtags; Instagram allows " . LAUNCH_POST_MAX_HASHTAGS : null;
}

/** The Content app's brand for the project: its product line, or '' . */
function launchPostBrand(PDO $pdo, array $p): string {
    if (empty($p['channelID'])) return '';
    $s = $pdo->prepare('SELECT name FROM Channels WHERE channelID = ?');
    $s->execute([(int) $p['channelID']]);
    $name = (string) $s->fetchColumn();
    return $name === '' ? '' : (string) (registryResolve($pdo, 'channel', $name, 'content_generator')['appName'] ?? $name);
}

/** What a caption hash covers: the words and the account they go to. */
function launchPostCaptionSha(string $brand, string $caption): string {
    return sha1($brand . "\n" . $caption);
}

function launchPostRows(PDO $pdo, int $projectId): array {
    $s = $pdo->prepare('SELECT * FROM ProjectLaunchPosts WHERE projectID = ?');
    $s->execute([$projectId]);
    $rows = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset(LAUNCH_POST_TYPES[$r['postKey']])) $rows[$r['postKey']] = $r;
    uksort($rows, fn($a, $b) => LAUNCH_POST_TYPES[$a]['sortOrder'] <=> LAUNCH_POST_TYPES[$b]['sortOrder']);
    return $rows;
}

function launchPostStore(PDO $pdo, int $id, array $set): void {
    $pdo->prepare('UPDATE ProjectLaunchPosts SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE launchPostID = ?')
        ->execute([...array_values($set), $id]);
}

// ── The Content app ──────────────────────────────────────────────────────────

/**
 * One call to the Content app. $fields null = GET, a string = JSON body, an
 * array = multipart. Returns [answer|null, error, answer's state|null].
 */
function launchPostCall(string $action, $fields, string $mode, string $query = ''): array {
    global $content_api_url, $content_api_token;
    if (empty($content_api_url) || empty($content_api_token) || $content_api_token === 'CHANGE_ME_API_TOKEN') {
        return [null, 'the Content app is not set up in config/db.php ($content_api_url / $content_api_token)', null];
    }
    $url = preg_replace('/([?&])action=[^&]*/', '${1}action=' . $action, (string) $content_api_url, 1, $n);
    if (!$n) $url .= (strpos($url, '?') === false ? '?' : '&') . 'action=' . $action;
    $url .= $query;

    $headers = ['X-Api-Token: ' . $content_api_token];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    if ($fields !== null) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields]);
        if (is_string($fields)) $headers[] = 'Content-Type: application/json';
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    [$body, $err, $status] = outboundExec($ch, $url, $mode);

    if ($body === false) return [null, "could not reach the Content app ({$err})", null];
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        return [null, $status >= 500 ? "the Content app was busy (HTTP {$status}); try again in a minute"
            : "the Content app sent an unreadable answer (HTTP {$status})", null];
    }
    // An app without launch_lib.php takes the call for a page visit and asks for a login.
    if (($data['error'] ?? '') === 'Not authenticated') return [null, 'the Content app does not know launch posts yet: upload its current files', null];
    if (empty($data['ok'])) return [null, rtrim((string) ($data['error'] ?? "HTTP {$status}"), '.'), $data['state'] ?? null];
    return [$data, '', $data['state'] ?? null];
}

/** "2026-12-22T12:00" or a DATETIME, as a person reads it. */
function launchPostWhen($at): string {
    return $at ? (new DateTimeImmutable((string) $at))->format('M j, Y, g:i A') : 'an unknown time';
}

/** The Content app's "2026-12-22T12:00" as a DATETIME, or null. */
function launchPostAt($at): ?string {
    return $at ? str_replace('T', ' ', substr((string) $at, 0, 16)) . ':00' : null;
}

/** Store what the Content app says about a post. 'none' = it was deleted there. */
function launchPostStoreState(PDO $pdo, array $row, array $state): string {
    $status = $state['state'] === 'none' ? 'removed' : ($state['state'] === 'publishing' ? 'scheduled' : (string) $state['state']);
    launchPostStore($pdo, (int) $row['launchPostID'], [
        'status'      => $status,
        'scheduledAt' => launchPostAt($state['at'] ?? null) ?? ($status === 'removed' ? null : $row['scheduledAt']),
        'lastError'   => isset($state['error']) && $state['error'] !== null ? mb_substr((string) $state['error'], 0, 500) : null,
    ]);
    return $status;
}

// ── The picture ──────────────────────────────────────────────────────────────

/**
 * An Instagram JPEG from a Dropbox image: at most 1440 px wide, and inside the
 * shapes Instagram takes. One that is too tall or too wide gets borders in the
 * color of its own edges; nothing is ever cropped.
 * Returns the temp file's path, or null with $why set. The caller deletes it.
 */
function launchPostImage(string $bytes, ?string &$why): ?string {
    if (!function_exists('imagecreatetruecolor')) { $why = 'this server has no PHP GD extension'; return null; }
    @ini_set('memory_limit', '512M');
    $tmp = tempnam(sys_get_temp_dir(), 'launch');
    file_put_contents($tmp, $bytes);
    $info = @getimagesize($tmp);
    $src  = null;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) $why = 'it is not a PNG, JPEG or WebP image';
    elseif ($info[0] * $info[1] > PROJECT_IMAGE_MAX_PIXELS)                  $why = "it is too large ({$info[0]} × {$info[1]})";
    else {
        $src = projectImageLoad($tmp, $info[2]);
        if (!$src) $why = 'it could not be read';
    }
    if (!$src) { @unlink($tmp); return null; }

    $sw = imagesx($src); $sh = imagesy($src);
    // The canvas the picture sits on, in the picture's own pixels.
    $cw = max($sw, $sh * LAUNCH_POST_MIN_RATIO);
    $ch = max($sh, $sw / LAUNCH_POST_MAX_RATIO);
    $scale = min(1, LAUNCH_POST_IMAGE_WIDTH / $cw);
    // Round so a picture sitting on a limit lands inside it, never a pixel past.
    $tooWide = $ch > $sh;
    $w  = (int) ($tooWide ? floor($cw * $scale) : ceil($cw * $scale));
    $h  = (int) ($tooWide ? ceil($ch * $scale) : floor($ch * $scale));
    $dw = min($w, (int) round($sw * $scale));
    $dh = min($h, (int) round($sh * $scale));

    $out = imagecreatetruecolor($w, $h);
    if ($dw < $w - 1 || $dh < $h - 1) {
        // Average the two edges that get a border down to one pixel.
        $edge = imagecreatetruecolor(2, 1);
        $side = $dw < $w - 1;
        $t = max(1, (int) round(($side ? $sw : $sh) * 0.01));
        imagecopyresampled($edge, $src, 0, 0, 0, 0, 1, 1, $side ? $t : $sw, $side ? $sh : $t);
        imagecopyresampled($edge, $src, 1, 0, $side ? $sw - $t : 0, $side ? 0 : $sh - $t, 1, 1, $side ? $t : $sw, $side ? $sh : $t);
        $a = imagecolorsforindex($edge, imagecolorat($edge, 0, 0));
        $b = imagecolorsforindex($edge, imagecolorat($edge, 1, 0));
        imagefill($out, 0, 0, imagecolorallocate($out, intdiv($a['red'] + $b['red'], 2), intdiv($a['green'] + $b['green'], 2), intdiv($a['blue'] + $b['blue'], 2)));
    } else { $dw = $w; $dh = $h; }
    imagecopyresampled($out, $src, intdiv($w - $dw, 2), intdiv($h - $dh, 2), 0, 0, $dw, $dh, $sw, $sh);
    $src = null;
    $ok = imagejpeg($out, $tmp, LAUNCH_POST_IMAGE_QUALITY);
    if (!$ok) { @unlink($tmp); $why = 'it could not be saved as a JPEG'; return null; }
    return $tmp;
}

/** The post's Dropbox files, or null with $why naming the missing ones. */
function launchPostFindFiles(array $files, array $listing, string $folder, ?string &$why): ?array {
    $found = $missing = [];
    foreach ($files as $names) {
        $hit = null;
        foreach ($names as $base) {
            foreach (['png', 'jpg', 'jpeg', 'webp'] as $ext) if ($hit = $listing[mb_strtolower("{$base}.{$ext}")] ?? null) break 2;
        }
        if ($hit) $found[] = $hit; else $missing[] = "{$names[0]}.png";
    }
    if (!$missing) return $found;
    if ($missing === ['image.png']) {
        $why = "the cover art is not in {$folder}: press Save to Dropbox under Product Image, then try again";
        return null;
    }
    $why = implode(' and ', $missing) . (count($missing) > 1 ? ' are' : ' is') . " not in {$folder}";
    return null;
}

// ── The button ───────────────────────────────────────────────────────────────

/**
 * Schedule one post. Returns
 *   ['ok' => bool, 'key', 'label', 'result' => scheduled|updated|unchanged|published|skipped|failed,
 *    'message' => a sentence, 'warning' => ?sentence]
 * `skipped` = there is nothing to schedule (no date, or its time has passed),
 * which is not a failure.
 */
function launchPostSend(PDO $pdo, int $projectId, string $key): array {
    $label = LAUNCH_POST_TYPES[$key]['label'];
    $out = fn(string $result, string $message, ?string $warning = null) =>
        ['ok' => $result !== 'failed', 'key' => $key, 'label' => $label, 'result' => $result, 'message' => $message, 'warning' => $warning];
    $row = null;
    $tmp = [];
    try {
        $row = launchPostRows($pdo, $projectId)[$key] ?? null;
        $p   = launchPostProject($pdo, $projectId);
        if (!$p || !$row) return $out('failed', "{$label} has no caption yet: import the project's JSON with its launchPosts");
        $fail = function (string $why) use ($pdo, $row, $out, $label) {
            launchPostStore($pdo, (int) $row['launchPostID'], ['lastError' => mb_substr($why, 0, 500)]);
            return $out('failed', "{$label}: {$why}");
        };

        $ref = "{$projectId}:{$key}";
        [$answer, $err] = launchPostCall('LaunchPostStatus', null, OUTBOUND_USER, '&refs=' . rawurlencode($ref));
        if (!$answer) return $fail($err);
        $state = $answer['posts'][$ref] ?? ['state' => 'none'];
        if ($state['state'] === 'published') {
            launchPostStoreState($pdo, $row, $state);
            return $out('published', "{$label} already went out" . (!empty($state['at']) ? ' (' . launchPostWhen($state['at']) . ')' : ''));
        }
        if ($state['state'] === 'publishing') return $out('unchanged', "{$label} is being published right now");

        $plan = launchPostDate($pdo, $p, $key, $row['postDate']);
        $when = $plan['date'] ? "{$plan['date']} {$row['postTime']}" : null;
        if (!$when || $when . ':00' <= date('Y-m-d H:i:s')) {
            $why  = !$when ? $plan['reason'] : 'its time (' . launchPostDay($plan['date']) . ') has passed';
            // A post still waiting for a day that no longer applies must not go out.
            $gone = launchPostCancel($pdo, $row, $ref, $state);
            if ($gone === null && $row['status'] !== 'waiting') launchPostStoreState($pdo, $row, $state);
            return $gone !== null && $gone !== '' ? $fail($gone) : $out('skipped', "{$label} not scheduled: {$why}");
        }

        $brand = launchPostBrand($pdo, $p);
        if ($brand === '') return $fail('the project has no Product Line, which decides the Instagram account');
        $caption = launchPostCaption($pdo, $projectId, $row);
        if ($why = launchPostCaptionProblem($caption)) return $fail($why);

        $why = null;
        $cfg = dropboxConfig($why);
        $folder = $cfg ? dropboxFolderPath($cfg, (string) ($p['dropbox'] ?? ''), $why) : null;
        if (!$folder) return $fail((string) $why);
        $folder .= '/' . PROJECT_IMAGE_DROPBOX_FOLDER;
        $listing = dropboxListFiles($cfg, $folder, $why);
        if ($listing === null) return $fail((string) $why);
        $files = launchPostFindFiles(launchPostFiles($key, $p['productType'] ?? null, in_array('etsy', $p['stores'], true), (string) ($p['slug'] ?? '')), $listing, $folder, $why);
        if (!$files) return $fail((string) $why);

        $captionSha = launchPostCaptionSha($brand, $caption);
        $imageSha   = sha1(implode('|', array_column($files, 'hash')));
        $sentAt     = "{$when}:00";
        $same = $state['state'] === 'scheduled' && $row['captionSha'] === $captionSha && $row['imageSha'] === $imageSha;
        if ($same && $row['sentAt'] === $sentAt) {
            launchPostStoreState($pdo, $row, $state);
            return $out('unchanged', "{$label} is already scheduled for " . launchPostWhen($state['at']));
        }

        if ($same) {
            [$answer, $err] = launchPostCall('MoveLaunchPost', json_encode(['ref' => $ref, 'scheduled_at' => str_replace(' ', 'T', $when)]), OUTBOUND_USER);
            if ($answer && empty($answer['moved'])) { $answer = null; $err = 'the post changed in the Content app just now; press the button again'; }
        } else {
            $fields = ['ref' => $ref, 'platform' => LAUNCH_POST_PLATFORM, 'brand' => $brand, 'caption' => $caption,
                       'title' => mb_substr("{$label}: {$p['projectName']}", 0, 200), 'scheduled_at' => str_replace(' ', 'T', $when)];
            foreach ($files as $i => $f) {
                $bytes = dropboxDownload($cfg, $f['path'], $why);
                if ($bytes === null) return $fail("{$f['name']}: {$why}");
                $jpg = launchPostImage($bytes, $why);
                if ($jpg === null) return $fail("{$f['name']}: {$why}");
                $bytes = null;
                $tmp[] = $jpg;
                $fields['file' . ($i + 1)] = new CURLFile($jpg, 'image/jpeg', pathinfo($f['name'], PATHINFO_FILENAME) . '.jpg');
            }
            [$answer, $err] = launchPostCall('ScheduleLaunchPost', $fields, OUTBOUND_USER);
        }
        if (!$answer) return $fail($err);

        launchPostStore($pdo, (int) $row['launchPostID'], [
            'status' => 'scheduled', 'sentAt' => $sentAt, 'scheduledAt' => launchPostAt($answer['at']) ?? $sentAt,
            'captionSha' => $captionSha, 'imageSha' => $imageSha,
            'imageFiles' => mb_substr(implode(', ', array_column($files, 'name')), 0, 255), 'lastError' => null,
        ]);
        $again = $state['state'] === 'scheduled';
        $goes  = launchPostWhen($answer['at']);
        return $out($again ? 'updated' : 'scheduled', "{$label} " . ($again ? 'updated, going out' : 'scheduled for') . " {$goes}",
            !empty($answer['shifted']) ? "{$label} moved to {$goes}: another launch post on the same Instagram account has the time asked for" : null);
    } catch (Throwable $e) {
        error_log('launchPostSend: ' . $e->getMessage());
        return $out('failed', "{$label}: " . errorDetail($e));
    } finally {
        foreach ($tmp as $f) @unlink($f);
    }
}

/**
 * Take a waiting post off the Content app's schedule. '' = done, null = there
 * was nothing scheduled, otherwise why it could not be.
 */
function launchPostCancel(PDO $pdo, array $row, string $ref, array $state, string $mode = OUTBOUND_USER): ?string {
    if ($state['state'] !== 'scheduled') return null;
    [$answer, $err] = launchPostCall('MoveLaunchPost', json_encode(['ref' => $ref, 'scheduled_at' => '']), $mode);
    if (!$answer) return $err;
    if (empty($answer['moved'])) { launchPostStoreState($pdo, $row, $answer); return null; }
    launchPostStore($pdo, (int) $row['launchPostID'], ['status' => 'cancelled', 'sentAt' => null, 'scheduledAt' => null, 'lastError' => null]);
    return '';
}

// ── Following the dates ──────────────────────────────────────────────────────

/**
 * Bring the posts already scheduled in line with the project's dates.
 * Returns ['ok', 'moved' => [sentences], 'warnings' => [sentences]]. Asks the
 * Content app only when a date really changed, so an ordinary save costs one query.
 */
function launchPostsMove(PDO $pdo, int $projectId): array {
    $out = ['ok' => true, 'moved' => [], 'warnings' => []];
    try {
        if (!launchPostsEnabled($pdo)) return $out;
        $rows = array_filter(launchPostRows($pdo, $projectId), fn($r) => $r['status'] === 'scheduled');
        if (!$rows) return $out;
        $p = launchPostProject($pdo, $projectId);
        if (!$p) return $out;
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $key => $row) {
            if ($row['scheduledAt'] !== null && $row['scheduledAt'] <= $now) continue;   // out, or about to be
            $label = LAUNCH_POST_TYPES[$key]['label'];
            $plan  = launchPostDate($pdo, $p, $key, $row['postDate']);
            $when  = $plan['date'] ? "{$plan['date']} {$row['postTime']}:00" : null;
            if ($when === $row['sentAt']) continue;
            $ref = "{$projectId}:{$key}";

            if (!$when || $when <= $now) {
                $err = launchPostCancel($pdo, $row, $ref, ['state' => 'scheduled'], OUTBOUND_BACKGROUND);
                $why = !$when ? $plan['reason'] : 'its new time (' . launchPostDay($plan['date']) . ') has already passed';
                if ($err === '')        $out['warnings'][] = "The {$label} post was taken off the schedule: {$why}.";
                elseif ($err !== null) { $out['ok'] = false; $out['warnings'][] = "The {$label} post could not be taken off the schedule ({$err}). Save again to retry."; }
                continue;
            }
            [$answer, $err] = launchPostCall('MoveLaunchPost', json_encode(['ref' => $ref, 'scheduled_at' => str_replace(' ', 'T', substr($when, 0, 16))]), OUTBOUND_BACKGROUND);
            if (!$answer) {
                $out['ok'] = false;
                $out['warnings'][] = "The {$label} post could not be moved ({$err}). Save again to retry.";
                launchPostStore($pdo, (int) $row['launchPostID'], ['lastError' => mb_substr("could not be moved: {$err}", 0, 500)]);
            } elseif (empty($answer['moved'])) {
                // Deleted, parked or published over there: take its word, change nothing.
                launchPostStoreState($pdo, $row, $answer);
            } else {
                launchPostStore($pdo, (int) $row['launchPostID'], ['sentAt' => $when, 'scheduledAt' => launchPostAt($answer['at']) ?? $when, 'lastError' => null]);
                $out['moved'][] = "{$label} post moved to " . launchPostWhen($answer['at']);
            }
        }
    } catch (Throwable $e) {
        error_log('launchPostsMove: ' . $e->getMessage());
        $out['ok'] = false;
        $out['warnings'][] = 'The launch posts could not be checked: ' . errorDetail($e);
    }
    return $out;
}

// ── The import and the card ──────────────────────────────────────────────────

/** Store a bundle's `launchPosts`. Returns ['saved' => n, 'warnings' => [...]]. */
function launchPostsImport(PDO $pdo, int $projectId, array $posts): array {
    if ($posts && array_keys($posts) !== range(0, count($posts) - 1)) {     // { "coming_soon": {...}, ... }
        $list = [];
        foreach ($posts as $k => $v) $list[] = is_array($v) ? $v + ['type' => $k] : ['type' => $k, 'caption' => $v];
        $posts = $list;
    }
    $up = $pdo->prepare(
        'INSERT INTO ProjectLaunchPosts (projectID, postKey, caption, hashtags, postTime, postDate) VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE caption = VALUES(caption), hashtags = VALUES(hashtags), postTime = VALUES(postTime), postDate = VALUES(postDate)'
    );
    $saved = 0;
    $warnings = [];
    foreach ($posts as $i => $post) {
        $key = is_array($post) ? launchPostKey($post['type'] ?? $post['key'] ?? '') : '';
        if ($key === '') {
            $warnings[] = 'launch post #' . ($i + 1) . ' skipped (its type must be coming_soon, available_now or last_call)';
            continue;
        }
        $label   = LAUNCH_POST_TYPES[$key]['label'];
        $caption = trim((string) ($post['caption'] ?? ''));
        if ($caption === '') { $warnings[] = "{$label} skipped (it has no caption)"; continue; }

        $tags = $post['hashtags'] ?? '';
        if (is_array($tags)) $tags = implode(' ', array_map(fn($t) => '#' . ltrim(trim((string) $t), '#'), array_filter($tags)));
        $tags = trim((string) $tags);

        $time = LAUNCH_POST_DEFAULT_TIME;
        if (trim((string) ($post['time'] ?? '')) !== '') {
            $time = launchPostTime($post['time']);
            if ($time === null) { $time = LAUNCH_POST_DEFAULT_TIME; $warnings[] = "{$label}: \"{$post['time']}\" is not a time, so 12:00 PM is used"; }
        }
        $date = null;
        if (trim((string) ($post['date'] ?? '')) !== '') {
            if ($key !== 'last_call')                              $warnings[] = "{$label}: its date comes from the project, so \"{$post['date']}\" was ignored";
            elseif (!($date = copyDate($post['date'])))            $warnings[] = "{$label}: \"{$post['date']}\" is not a date (use YYYY-MM-DD)";
        }
        if ($why = launchPostCaptionProblem($tags === '' ? $caption : "{$caption}\n\n{$tags}")) $warnings[] = "{$label}: {$why}";
        $up->execute([$projectId, $key, $caption, $tags === '' ? null : mb_substr($tags, 0, 1000), $time, $date]);
        $saved++;
    }
    return ['saved' => $saved, 'warnings' => $warnings];
}

/** The form's card: each post with its day, its files and where it stands. */
function launchPostsForCard(PDO $pdo, int $projectId): array {
    $rows = launchPostRows($pdo, $projectId);
    $p    = $rows ? launchPostProject($pdo, $projectId) : null;
    if (!$p) return [];

    // A post whose time has come: ask once whether it really went out. Only
    // then, so opening the form is otherwise no call to the Content app.
    $now = date('Y-m-d H:i:s');
    $due = array_filter($rows, fn($r) => $r['status'] === 'scheduled' && $r['scheduledAt'] !== null && $r['scheduledAt'] <= $now);
    if ($due) {
        $refs = array_map(fn($k) => "{$projectId}:{$k}", array_keys($due));
        [$answer] = launchPostCall('LaunchPostStatus', null, OUTBOUND_DECORATE, '&refs=' . rawurlencode(implode(',', $refs)));
        foreach ($answer ? array_keys($due) : [] as $key) {
            if (isset($answer['posts']["{$projectId}:{$key}"])) launchPostStoreState($pdo, $rows[$key], $answer['posts']["{$projectId}:{$key}"]);
        }
        if ($answer) $rows = launchPostRows($pdo, $projectId);
    }

    $brand  = launchPostBrand($pdo, $p);
    $onEtsy = in_array('etsy', $p['stores'], true);
    $cards  = [];
    foreach ($rows as $key => $row) {
        $plan    = launchPostDate($pdo, $p, $key, $row['postDate']);
        $caption = launchPostCaption($pdo, $projectId, $row);
        $when    = $plan['date'] ? "{$plan['date']} {$row['postTime']}" : null;
        $sent    = $row['status'] === 'scheduled';
        $cards[] = [
            'key'     => $key,
            'label'   => LAUNCH_POST_TYPES[$key]['label'],
            'when'    => $sent || $row['status'] === 'published' ? substr((string) $row['scheduledAt'], 0, 16) : $when,
            'reason'  => $plan['reason'],
            'noDate'  => $when === null,
            'past'    => $when !== null && $when . ':00' <= $now,
            'files'   => $key === 'coming_soon' ? ['cover art (Save to Dropbox)']
                         : array_map(fn($f) => "{$f[0]}.png", launchPostFiles($key, $p['productType'] ?? null, $onEtsy)),
            'caption' => $caption,
            'status'  => $row['status'],
            // The words, the product line or the time are not what was sent: press again.
            'changed' => $sent && ($row['captionSha'] !== launchPostCaptionSha($brand, $caption) || $row['sentAt'] !== "{$when}:00"),
            'shifted' => $sent && $row['scheduledAt'] !== $row['sentAt'],
            'error'   => $row['lastError'],
        ];
    }
    return $cards;
}

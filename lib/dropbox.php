<?php
/**
 * lib/dropbox.php — copy a project's product image into its Dropbox folder.
 *
 * After an upload is cut to every size (lib/project-images.php), the original
 * and each cut are saved to an `Images` subfolder (PROJECT_IMAGE_DROPBOX_FOLDER)
 * of the folder named in the project's Dropbox field (the project's own
 * folder), created when it is not there yet. Dropbox names are
 * case-insensitive, so an existing `images` folder is reused. (From 2026-12-11
 * to 2026-12-16 they went to the PARENT's Images folder instead; that put them
 * beside every other product in the type's folder.) Files are named after the project's slug:
 *     <slug>-original.<ext>   <slug>-square.jpg   <slug>-poster.jpg   …
 * and are overwritten on the next upload, so the folder always holds the
 * current set. Removing the image on the form does NOT remove these copies:
 * the Dropbox folder is the project's archive.
 *
 * Which folder: Details.dropbox is "link or notes" free text. The first
 * dropbox.com link in it is used: a share link (dropbox.com/scl/fo/…) is
 * resolved to its path through the API, which works for any folder in this
 * Dropbox account; a dropbox.com/home/<path> link is read directly; a value
 * starting with "/" is taken as the path itself. A link to a single file, or to
 * a folder someone else shared, is refused by name.
 *
 * Auth: a Dropbox app with a refresh token (DROPBOX_APP_KEY / _SECRET /
 * _REFRESH_TOKEN in the gitignored config/integrations.php). Short-lived access
 * tokens are fetched from it and cached in the temp dir until shortly before
 * they expire. One-time setup is in docs/dropbox-images.md.
 *
 * Best-effort: nothing here throws, and the image is already saved on this
 * server before any of it runs. Every call goes through outboundExec().
 */

require_once __DIR__ . '/../config/project-images.php';
require_once __DIR__ . '/project-images.php';
require_once __DIR__ . '/outbound.php';

const DROPBOX_API      = 'https://api.dropboxapi.com/2/';
const DROPBOX_CONTENT  = 'https://content.dropboxapi.com/2/';
const DROPBOX_TOKEN_URL = 'https://api.dropboxapi.com/oauth2/token';

/** [appKey, appSecret, refreshToken], or null with $why set. */
function dropboxConfig(?string &$why = null): ?array {
    $integrations = __DIR__ . '/../config/integrations.php';
    if (is_file($integrations)) require_once $integrations;
    $key     = defined('DROPBOX_APP_KEY')       ? trim((string) DROPBOX_APP_KEY)       : '';
    $secret  = defined('DROPBOX_APP_SECRET')    ? trim((string) DROPBOX_APP_SECRET)    : '';
    $refresh = defined('DROPBOX_REFRESH_TOKEN') ? trim((string) DROPBOX_REFRESH_TOKEN) : '';
    if ($key === '' || $secret === '' || $refresh === '' || stripos($refresh, 'CHANGE_ME') !== false) {
        $why = 'Dropbox is not connected: DROPBOX_APP_KEY, DROPBOX_APP_SECRET and DROPBOX_REFRESH_TOKEN '
             . 'are not all set in config/integrations.php (see docs/dropbox-images.md)';
        return null;
    }
    return [$key, $secret, $refresh];
}

function dropboxTokenCacheFile(): ?string {
    $dir = outboundDir();
    return $dir === null ? null : $dir . '/dropbox-token.json';
}

/** A usable access token, or null with $why set. $fresh skips the cache. */
function dropboxAccessToken(array $cfg, bool $fresh, ?string &$why = null): ?string {
    $cache = dropboxTokenCacheFile();
    if (!$fresh && $cache !== null && is_file($cache)) {
        $hit = json_decode((string) @file_get_contents($cache), true);
        if (is_array($hit) && ($hit['expires'] ?? 0) > time() + 300 && !empty($hit['token'])) return $hit['token'];
    }

    [$key, $secret, $refresh] = $cfg;
    $ch = curl_init(DROPBOX_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id'     => $key,
            'client_secret' => $secret,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
    ]);
    [$body, $err, $status] = outboundExec($ch, DROPBOX_TOKEN_URL, OUTBOUND_USER);
    curl_close($ch);

    $data = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || empty($data['access_token'])) {
        $why = $body === false
            ? "could not reach Dropbox ({$err})"
            : 'Dropbox refused the saved login (' . ($data['error_description'] ?? $data['error'] ?? "HTTP {$status}")
              . ') — the refresh token may have been revoked; see docs/dropbox-images.md';
        return null;
    }
    if ($cache !== null) {
        @file_put_contents($cache, json_encode([
            'token'   => $data['access_token'],
            'expires' => time() + (int) ($data['expires_in'] ?? 14400),
        ]), LOCK_EX);
        @chmod($cache, 0600);
    }
    return $data['access_token'];
}

/**
 * One Dropbox API call. $endpoint is relative to DROPBOX_API (RPC, JSON body)
 * or, when $content is given, to DROPBOX_CONTENT (upload: args in the header,
 * file bytes as the body). A 401 is retried once with a new token.
 *
 * Returns [$httpStatus, $decodedBody|null, $error]. $httpStatus is 0 when
 * Dropbox could not be reached at all.
 */
function dropboxCall(array $cfg, string $endpoint, array $args, ?string $content = null): array {
    $url  = ($content === null ? DROPBOX_API : DROPBOX_CONTENT) . $endpoint;
    $json = json_encode($args, JSON_UNESCAPED_SLASHES);   // \u-escaped: header-safe

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $token = dropboxAccessToken($cfg, $attempt > 0, $why);
        if ($token === null) return [0, null, $why];

        $headers = ['Authorization: Bearer ' . $token];
        if ($content === null) {
            $headers[] = 'Content-Type: application/json';
        } else {
            $headers[] = 'Content-Type: application/octet-stream';
            $headers[] = 'Dropbox-API-Arg: ' . $json;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $content ?? $json,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $content === null ? 15 : 60,
        ]);
        [$body, $err, $status] = outboundExec($ch, $url, OUTBOUND_USER);
        curl_close($ch);

        if ($body === false) return [0, null, "could not reach Dropbox ({$err})"];
        if ($status === 401 && $attempt === 0) continue;   // expired or revoked token: try a new one

        $data = json_decode((string) $body, true);
        $error = $status === 200 ? '' : (string) ($data['error_summary'] ?? trim(strip_tags((string) $body)) ?: "HTTP {$status}");
        return [$status, is_array($data) ? $data : null, $error];
    }
    return [401, null, 'Dropbox refused the access token'];
}

/**
 * The Dropbox path of the folder a Details.dropbox value names, or null with
 * $why set. See the header for the three shapes it accepts.
 */
function dropboxFolderPath(array $cfg, string $value, ?string &$why = null): ?string {
    $value = trim($value);
    if ($value === '') { $why = 'the project has no Dropbox folder'; return null; }

    if ($value[0] === '/' && substr($value, 0, 2) !== '//') {
        return rtrim($value, '/') ?: null;
    }

    if (!preg_match('~https?://(?:www\.)?dropbox\.com/\S+~i', $value, $m)) {
        $why = 'the Dropbox field holds no dropbox.com link';
        return null;
    }
    $link = rtrim($m[0], '.,;)');
    $path = (string) parse_url($link, PHP_URL_PATH);

    if (preg_match('~^/home(/.*)?$~', $path, $h)) {
        return rtrim(rawurldecode($h[1] ?? ''), '/') ?: null;
    }

    [$status, $meta, $error] = dropboxCall($cfg, 'sharing/get_shared_link_metadata', ['url' => $link]);
    if ($status !== 200) {
        $why = $status === 0 ? $error : "Dropbox could not open the project's Dropbox link ({$error})";
        return null;
    }
    if (($meta['.tag'] ?? '') !== 'folder') {
        $why = "the project's Dropbox link is to a file, not a folder";
        return null;
    }
    if (empty($meta['path_lower'])) {
        $why = "the project's Dropbox link is to a folder that is not in this Dropbox account";
        return null;
    }
    return rtrim($meta['path_lower'], '/');
}

/** Create $path, or accept that it is already there. '' on success. */
function dropboxEnsureFolder(array $cfg, string $path): string {
    [$status, , $error] = dropboxCall($cfg, 'files/create_folder_v2', ['path' => $path, 'autorename' => false]);
    if ($status === 200 || ($status === 409 && strpos($error, 'path/conflict/folder') === 0)) return '';
    if ($status === 409 && strpos($error, 'path/conflict/file') === 0) {
        return "a file named \"" . basename($path) . "\" is in the way of the image folder";
    }
    return $status === 0 ? $error : "could not create {$path} ({$error})";
}

/** Dropbox's error as something to act on: reading needs permissions uploading did not. */
function dropboxReadError(string $error): string {
    if (stripos($error, 'missing_scope') !== false) {
        return 'the saved Dropbox login may only write files. Turn on files.metadata.read and files.content.read '
             . 'and make a new refresh token (docs/dropbox-images.md)';
    }
    return $error;
}

/**
 * The files directly in $path: [lowercase name => ['name', 'path', 'hash', 'size']],
 * or null with $why set. `hash` is Dropbox's content hash, so an unchanged file
 * is recognized without downloading it.
 */
function dropboxListFiles(array $cfg, string $path, ?string &$why = null): ?array {
    $out  = [];
    $call = ['files/list_folder', ['path' => $path, 'limit' => 1000]];
    for ($page = 0; $page < 10; $page++) {
        [$status, $data, $error] = dropboxCall($cfg, $call[0], $call[1]);
        if ($status !== 200 || !is_array($data)) {
            $why = strpos($error, 'path/not_found') === 0 ? "there is no {$path} folder in Dropbox" : dropboxReadError($error);
            return null;
        }
        foreach ($data['entries'] ?? [] as $e) {
            if (($e['.tag'] ?? '') !== 'file') continue;
            $out[mb_strtolower($e['name'])] = [
                'name' => $e['name'], 'path' => $e['path_lower'] ?? ($path . '/' . $e['name']),
                'hash' => (string) ($e['content_hash'] ?? $e['rev'] ?? ''), 'size' => (int) ($e['size'] ?? 0),
            ];
        }
        if (empty($data['has_more'])) break;
        $call = ['files/list_folder/continue', ['cursor' => $data['cursor']]];
    }
    return $out;
}

/** One file's bytes, or null with $why set. */
function dropboxDownload(array $cfg, string $path, ?string &$why = null): ?string {
    $url = DROPBOX_CONTENT . 'files/download';
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $token = dropboxAccessToken($cfg, $attempt > 0, $why);
        if ($token === null) return null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            // No body, but Dropbox refuses curl's default form content type.
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream',
                                       'Dropbox-API-Arg: ' . json_encode(['path' => $path], JSON_UNESCAPED_SLASHES)],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
        ]);
        [$body, $err, $status] = outboundExec($ch, $url, OUTBOUND_USER);
        curl_close($ch);
        if ($body === false) { $why = "could not reach Dropbox ({$err})"; return null; }
        if ($status === 200) return $body;
        $error = json_decode((string) $body, true)['error_summary'] ?? "HTTP {$status}";
        if ($status !== 401) break;   // a 401 may be the cached token: one fresh try
    }
    $why = dropboxReadError((string) $error);
    return null;
}

/**
 * Save the project's image files to <its Dropbox folder>/Images.
 *
 * $onlyVariant null → the original plus every size (a new master image);
 * 'square' etc.     → just that size (a hand-made crop replaced one).
 *
 * Returns ['ok' => bool, 'skipped' => bool, 'reason' => …, 'folder' => …,
 * 'saved' => [file names], 'failed' => [file => error]]. Never throws.
 */
function projectImagesToDropbox(PDO $pdo, int $projectId, ?string $onlyVariant = null): array {
    $out = ['ok' => false, 'skipped' => false, 'reason' => '', 'folder' => null, 'saved' => [], 'failed' => []];
    if (!function_exists('curl_init')) return ['reason' => 'PHP cURL is not available on this server'] + $out;
    if ($onlyVariant !== null && !isset(PROJECT_IMAGE_VARIANTS[$onlyVariant])) return ['reason' => 'Unknown image size'] + $out;

    try {
        $stmt = $pdo->prepare('SELECT p.slug, d.dropbox FROM Projects p
                                 LEFT JOIN Details d ON d.projectID = p.projectID
                                WHERE p.projectID = ?');
        $stmt->execute([$projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return ['reason' => 'could not read the project'] + $out;
    }
    if (!$row) return ['reason' => 'project not found'] + $out;

    // What to send: [file name in Dropbox => file on this server].
    $base  = trim((string) ($row['slug'] ?? '')) !== '' ? $row['slug'] : 'project-' . $projectId;
    $files = [];
    if ($onlyVariant === null) {
        $original = (glob(projectImageDir($projectId) . '/original.*') ?: [])[0] ?? null;
        if ($original !== null) {
            $files[$base . '-original.' . pathinfo($original, PATHINFO_EXTENSION)] = $original;
        }
    }
    foreach ($onlyVariant !== null ? [$onlyVariant] : array_keys(PROJECT_IMAGE_VARIANTS) as $key) {
        $path = projectImagePath($projectId, $key);
        if (is_file($path)) $files["{$base}-{$key}.jpg"] = $path;
    }
    if (!$files) return ['skipped' => true, 'reason' => 'the project has no image yet'] + $out;

    if (trim((string) ($row['dropbox'] ?? '')) === '') {
        return ['skipped' => true, 'reason' => 'the project has no Dropbox folder'] + $out;
    }
    $cfg = dropboxConfig($why);
    if ($cfg === null) return ['reason' => $why] + $out;

    $folder = dropboxFolderPath($cfg, (string) $row['dropbox'], $why);
    if ($folder === null) return ['reason' => $why] + $out;
    $target = rtrim($folder, '/') . '/' . PROJECT_IMAGE_DROPBOX_FOLDER;
    $out['folder'] = $target;

    if (($error = dropboxEnsureFolder($cfg, $target)) !== '') return ['reason' => $error] + $out;

    foreach ($files as $name => $local) {
        $bytes = @file_get_contents($local);
        if ($bytes === false) { $out['failed'][$name] = 'could not read it on this server'; continue; }
        [$status, , $error] = dropboxCall($cfg, 'files/upload', [
            'path'            => $target . '/' . $name,
            'mode'            => 'overwrite',
            'mute'            => true,
            'strict_conflict' => false,
        ], $bytes);
        if ($status === 200) {
            $out['saved'][] = $name;
        } else {
            $out['failed'][$name] = $error;
            if ($status === 0 || $status >= 500) break;   // Dropbox is down: don't queue the rest behind it
        }
    }
    $out['ok'] = !$out['failed'] && count($out['saved']) === count($files);
    if (!$out['ok'] && $out['reason'] === '') {
        $out['reason'] = count($out['saved']) . ' of ' . count($files) . ' files saved; '
                       . reset($out['failed']) . ' (' . key($out['failed']) . ')';
    }
    return $out;
}

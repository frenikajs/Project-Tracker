<?php
/**
 * lib/outbound.php — every call this app makes to ANOTHER app goes through here.
 *
 * Why it exists (2026-10-15): the host started answering "the page you are
 * looking for is temporarily unavailable" for the whole site. Opening one
 * project fired four HTTP calls to frenikadevon.com / the Content app, which
 * live on the SAME shared hosting package, with 10-30 second timeouts and no
 * cache. Each call holds a PHP process here while it holds another one over
 * there, so when that package slowed down every page reload doubled the load
 * it was already struggling with, until no process was left to serve anything.
 *
 * Three guards, all keyed off small files in the temp dir (the same mechanism
 * lib/login-throttle.php uses) and all failing OPEN if that dir is unwritable:
 *
 *  1. A CAP on simultaneous outbound calls across every PHP process of this
 *     app (OUTBOUND_MAX_CONCURRENT slots, held with flock(), which the OS
 *     releases if a process dies — no slot can leak).
 *  2. A CIRCUIT BREAKER per host: a timeout, a refused connection or a
 *     502/503/504/508 marks the host "cooling down" for OUTBOUND_COOLDOWN
 *     seconds, and best-effort calls skip it at once instead of queueing up
 *     behind it. A button somebody pressed still tries (and a success clears
 *     the mark).
 *  3. A short CACHE for the GETs that only decorate the project form, so a
 *     reload doesn't ask again. Any write to a host clears that host's cache,
 *     so a pin / sync / save is reflected on the very next read.
 *
 * Modes — pass the one that matches who is waiting:
 *   OUTBOUND_DECORATE   a GET that fills a panel. Short timeout (6s), cached,
 *                       skipped when the host is cooling down or no slot is free.
 *   OUTBOUND_BACKGROUND a best-effort write that follows a save (site sync,
 *                       blog sync, vault banner). Skipped while cooling down,
 *                       waits briefly for a slot, at most 20s.
 *   OUTBOUND_USER       a button somebody pressed. Always tried, waits up to
 *                       10s for a slot, keeps the caller's own timeout.
 */

const OUTBOUND_DECORATE  = 'decorate';
const OUTBOUND_BACKGROUND = 'background';
const OUTBOUND_USER      = 'user';

const OUTBOUND_MAX_CONCURRENT = 4;    // across all PHP processes of this app
const OUTBOUND_COOLDOWN       = 60;   // seconds a failing host is left alone
const OUTBOUND_CACHE_TTL      = 60;   // seconds a decorating GET is reused

/** The guard's working dir, or null (= no guards, fail open). */
function outboundDir(): ?string {
    static $dir = false;
    if ($dir !== false) return $dir;
    $d = sys_get_temp_dir() . '/pt-outbound';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $dir = (is_dir($d) && is_writable($d)) ? $d : null;
}

function outboundKey(string $s): string {
    return substr(sha1($s), 0, 16);
}

// ── Circuit breaker ──────────────────────────────────────────────────────────

/** Seconds left on $name's cool-down, or 0 when it may be called. */
function outboundCoolingDown(string $name): int {
    $dir = outboundDir();
    if ($dir === null) return 0;
    $until = (int) @file_get_contents("$dir/down-" . outboundKey($name));
    return max(0, $until - time());
}

function outboundTrip(string $name, int $seconds = OUTBOUND_COOLDOWN): void {
    $dir = outboundDir();
    if ($dir !== null) @file_put_contents("$dir/down-" . outboundKey($name), (string) (time() + $seconds), LOCK_EX);
}

function outboundReset(string $name): void {
    $dir = outboundDir();
    if ($dir !== null) @unlink("$dir/down-" . outboundKey($name));
}

// ── Concurrency cap ──────────────────────────────────────────────────────────

/**
 * Take one of the OUTBOUND_MAX_CONCURRENT slots, waiting up to $waitSeconds.
 * Returns the locked handle (pass it to outboundRelease), true when the guard
 * is unavailable (fail open), or null when every slot stayed busy.
 */
function outboundAcquire(float $waitSeconds) {
    $dir = outboundDir();
    if ($dir === null) return true;
    $deadline = microtime(true) + $waitSeconds;
    do {
        for ($i = 0; $i < OUTBOUND_MAX_CONCURRENT; $i++) {
            $fh = @fopen("$dir/slot-$i.lock", 'c');
            if ($fh === false) return true;
            if (flock($fh, LOCK_EX | LOCK_NB)) return $fh;
            fclose($fh);
        }
        if (microtime(true) >= $deadline) return null;
        usleep(150000);
    } while (true);
}

function outboundRelease($slot): void {
    if (is_resource($slot)) {
        flock($slot, LOCK_UN);
        fclose($slot);
    }
}

// ── Cache ────────────────────────────────────────────────────────────────────

function outboundCacheFile(string $host, string $url): ?string {
    $dir = outboundDir();
    return $dir === null ? null : "$dir/cache-" . outboundKey($host) . '-' . outboundKey($url) . '.json';
}

function outboundCacheClear(string $host): void {
    $dir = outboundDir();
    if ($dir === null) return;
    foreach (glob("$dir/cache-" . outboundKey($host) . '-*.json') ?: [] as $f) @unlink($f);
}

// ── The call ─────────────────────────────────────────────────────────────────

/**
 * curl_exec() with the guards above. $ch is fully set up by the caller; $url
 * is the URL it was created with (names the host and the cache entry).
 *
 * Returns [$body (string|false), $error (string), $httpStatus (int)] — the
 * same three values every caller used to read off curl_exec / curl_error /
 * curl_getinfo. The caller still owns curl_close().
 */
function outboundExec($ch, string $url, string $mode): array {
    $host = strtolower((string) parse_url($url, PHP_URL_HOST)) ?: $url;

    if ($mode === OUTBOUND_DECORATE) {
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        $cache = outboundCacheFile($host, $url);
        if ($cache !== null && is_file($cache) && (time() - (int) @filemtime($cache)) < OUTBOUND_CACHE_TTL) {
            $hit = @file_get_contents($cache);
            if ($hit !== false) return [$hit, '', 200];
        }
    } elseif ($mode === OUTBOUND_BACKGROUND) {
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    } else {
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    }

    if ($mode !== OUTBOUND_USER && ($left = outboundCoolingDown($host)) > 0) {
        return [false, "{$host} was not answering a moment ago, so it was not asked again (retrying in {$left}s)", 0];
    }

    $wait = $mode === OUTBOUND_DECORATE ? 0.0 : ($mode === OUTBOUND_BACKGROUND ? 3.0 : 10.0);
    $slot = outboundAcquire($wait);
    if ($slot === null) {
        return [false, 'the server is already busy with ' . OUTBOUND_MAX_CONCURRENT
                     . ' calls to other apps; try again in a moment', 0];
    }

    try {
        $body   = curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    } finally {
        outboundRelease($slot);
    }

    // 6 = DNS, 7 = refused, 28 = timed out; 502/503/504/508 = the host (or
    // the shared package's resource limiter) is overloaded.
    if (in_array($errno, [6, 7, 28], true) || in_array($status, [502, 503, 504, 508], true)) {
        outboundTrip($host);
    } elseif ($body !== false && $status > 0 && $status < 500) {
        outboundReset($host);
    }

    if ($mode === OUTBOUND_DECORATE) {
        if ($body !== false && $status === 200 && isset($cache) && $cache !== null) {
            @file_put_contents($cache, $body, LOCK_EX);
        }
    } else {
        // Anything that may have changed the host's state: its cached reads are stale.
        outboundCacheClear($host);
    }

    return [$body, $error, $status];
}

<?php
/**
 * Failed-login throttle and login history, shared by every place that accepts
 * the password (api/auth.php, the OAuth consent screen in oauth.php, and the
 * "current password" check on Diagnostics > Password). One counter per client
 * IP, so guessing on one door also locks the other.
 *
 * Two counters, and the HIGHER one wins:
 *  - one small JSON file per IP in the system temp dir, updated under flock(),
 *    so a burst of parallel guesses cannot all read "4" and all get through;
 *  - the LoginLog table (sql/054): failures from this IP inside the window
 *    since its last success. It survives a host that clears its temp dir.
 * Either may be missing (unwritable temp dir, sql/054 not run, database
 * down); the throttle then works on what is left, and fails open only when
 * both are gone, because locking the owner out of their own app is the worse
 * failure.
 *
 * LoginLog also records every success, which is what Diagnostics > Password
 * shows as "last sign-in" and "recent attempts" (loginHistory()).
 */

const LOGIN_MAX_ATTEMPTS = 5;      // failures allowed inside the window
const LOGIN_WINDOW       = 900;    // 15 minutes, in seconds
const LOGIN_LOG_KEEP_DAYS = 180;   // LoginLog rows older than this are pruned

function loginClientIp(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
}

function loginThrottleFile(): string {
    return sys_get_temp_dir() . '/pt-login-' . sha1(loginClientIp()) . '.json';
}

/** The main connection, if the includer has one. */
function loginPdo(): ?PDO {
    $pdo = $GLOBALS['pdo'] ?? null;
    return $pdo instanceof PDO ? $pdo : null;
}

/**
 * Run $fn with the current counter under an exclusive lock and store what it
 * returns. Returns null when the temp dir is unwritable.
 *
 * @param callable(array{count:int,first:int}):array{count:int,first:int} $fn
 * @return array{count:int,first:int}|null
 */
function loginThrottleUpdate(callable $fn): ?array {
    $fresh = ['count' => 0, 'first' => time()];
    $fh = @fopen(loginThrottleFile(), 'c+');
    if ($fh === false) {
        return null;
    }
    try {
        flock($fh, LOCK_EX);
        $data = json_decode((string)stream_get_contents($fh), true);
        $cur  = (is_array($data) && (time() - (int)($data['first'] ?? 0)) <= LOGIN_WINDOW)
            ? ['count' => (int)($data['count'] ?? 0), 'first' => (int)$data['first']]
            : $fresh;
        $new = $fn($cur);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($new));
        fflush($fh);
        return $new;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Failures from this IP in the window since its last success, per LoginLog.
 * Null when the table can't be read.
 */
function loginDbFailureCount(): ?int {
    $pdo = loginPdo();
    if (!$pdo) return null;
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM LoginLog
              WHERE ip = ? AND success = 0
                AND attemptedAt > DATE_SUB(NOW(), INTERVAL ' . LOGIN_WINDOW . ' SECOND)
                AND attemptedAt > COALESCE(
                      (SELECT MAX(s.attemptedAt) FROM LoginLog s WHERE s.ip = ? AND s.success = 1),
                      \'1970-01-01\')'
        );
        $stmt->execute([loginClientIp(), loginClientIp()]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
}

/** True when this IP has used up its failures for the current window. */
function loginThrottled(): bool {
    $file = loginThrottleUpdate(fn(array $a) => $a);
    $db   = loginDbFailureCount();
    return max($file['count'] ?? 0, $db ?? 0) >= LOGIN_MAX_ATTEMPTS;
}

/** Write one LoginLog row. Best-effort: a missing table never fails a login. */
function loginLog(bool $success, string $door): void {
    $pdo = loginPdo();
    if (!$pdo) return;
    try {
        $stmt = $pdo->prepare('INSERT INTO LoginLog (ip, userAgent, door, success) VALUES (?, ?, ?, ?)');
        $stmt->execute([
            loginClientIp(),
            mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
            $door,
            $success ? 1 : 0,
        ]);
        if (mt_rand(1, 50) === 1) {
            $pdo->exec('DELETE FROM LoginLog WHERE attemptedAt < DATE_SUB(NOW(), INTERVAL ' . LOGIN_LOG_KEEP_DAYS . ' DAY)');
        }
    } catch (PDOException $e) {
        // 42S02 = sql/054 not run yet; anything else is worth a log line.
        if ($e->getCode() !== '42S02') {
            error_log('Project Tracker: could not write LoginLog: ' . $e->getMessage());
        }
    }
}

/** A wrong password at $door ('login' | 'oauth' | 'change'). */
function loginRecordFailure(string $door = 'login'): void {
    loginThrottleUpdate(function (array $a) {
        $a['count']++;
        return $a;
    });
    loginLog(false, $door);
}

/** A correct password at $door: logs it and clears this IP's counter. */
function loginRecordSuccess(string $door = 'login'): void {
    @unlink(loginThrottleFile());
    loginLog(true, $door);
}

/**
 * For Diagnostics > Password: the last successful sign-in BEFORE this one
 * (the one just made is the newest row), failures since then, and the last
 * $limit attempts. Null when LoginLog can't be read (sql/054 not run).
 */
function loginHistory(int $limit = 15): ?array {
    $pdo = loginPdo();
    if (!$pdo) return null;
    try {
        $wins = $pdo->query(
            "SELECT attemptedAt, ip, door FROM LoginLog
              WHERE success = 1 AND door IN ('login', 'oauth')
              ORDER BY attemptedAt DESC, logID DESC LIMIT 2"
        )->fetchAll(PDO::FETCH_ASSOC);
        $current  = $wins[0] ?? null;
        $previous = $wins[1] ?? null;

        $since = $previous['attemptedAt'] ?? '1970-01-01';
        $stmt  = $pdo->prepare('SELECT COUNT(*) FROM LoginLog WHERE success = 0 AND attemptedAt > ?');
        $stmt->execute([$since]);
        $failedSincePrevious = (int)$stmt->fetchColumn();

        $stmt = $pdo->prepare(
            'SELECT attemptedAt, ip, door, success, userAgent FROM LoginLog
              ORDER BY attemptedAt DESC, logID DESC LIMIT ' . max(1, min(100, $limit))
        );
        $stmt->execute();
        $recent = array_map(fn($r) => [
            'at'        => $r['attemptedAt'],
            'ip'        => $r['ip'],
            'door'      => $r['door'],
            'success'   => (bool)$r['success'],
            'userAgent' => $r['userAgent'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));

        return [
            'currentLogin'        => $current,
            'previousLogin'       => $previous,
            'failedSincePrevious' => $failedSincePrevious,
            'recent'              => $recent,
        ];
    } catch (PDOException $e) {
        return null;
    }
}

/** Send the 429 the JSON login endpoint answers with, and stop. */
function loginThrottleRespondJson(): void {
    http_response_code(429);
    header('Retry-After: ' . LOGIN_WINDOW);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Too many wrong passwords. Sign-in is locked for 15 minutes.']);
    exit;
}

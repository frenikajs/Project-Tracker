<?php
/**
 * Connections to the OTHER apps' databases — Puzzles and Priorities (and the
 * unused Content one) — with a connect time limit.
 *
 * Every one of these is a second MySQL host that the tracker treats as
 * best-effort, and every caller already catches the failure. What they could
 * not survive was a host that doesn't answer: pdo_mysql waits 30 seconds by
 * default before it gives up, and the project form asks the Priorities DB on
 * every load. On shared hosting that is 30 seconds of a PHP process sitting
 * idle, which is how a slow second database turns into a slow — and then an
 * unavailable — tracker. LINKED_DB_CONNECT_TIMEOUT makes "down" answer in a
 * few seconds instead, and the caller's existing fallback takes over.
 *
 * WHY THIS FILE AND NOT config/db.php: that file is gitignored and holds the
 * real credentials, so it is uploaded by hand and the local copy carries
 * CHANGE_ME placeholders for these three databases. A fix that lived there
 * would need somebody to edit the live copy on the server. This file only
 * READS the credential variables db.php already defines, so it ships like any
 * other code. puzzleDb() / prioritiesDb() / contentDb() in db.php are now
 * unused — call linkedDb() instead, or the time limit is bypassed.
 */

// Seconds to wait for the TCP connect + handshake. These hosts normally answer
// in milliseconds; matches the 3s connect limit api/project-revenue.php gives
// the Metrics call. Note it bounds the CONNECT only — a query on a connection
// that did open is not limited by it.
const LINKED_DB_CONNECT_TIMEOUT = 3;

// Seconds a linked database that failed to connect is left alone, and the most
// a single read on one may run (see linkedDb()).
const LINKED_DB_COOLDOWN      = 30;
const LINKED_DB_QUERY_TIMEOUT = 5;

require_once __DIR__ . '/outbound.php';   // outboundCoolingDown() / outboundTrip()

/**
 * Does config/db.php hold real settings for this linked database?
 *
 * False for a missing host or the local copy's CHANGE_ME placeholder — what
 * the live site gets if that local file is ever uploaded over the real one.
 * Callers use it to say THAT instead of "could not be reached": errorDetail()
 * hides the message on the live host, and the two need opposite fixes (edit
 * the server's config/db.php vs. wait for the other database).
 */
function linkedDbConfigured(string $which): bool {
    $host = $GLOBALS["{$which}_db_host"] ?? '';
    return is_string($host) && $host !== '' && strpos($host, 'CHANGE_ME') !== 0;
}

/**
 * Lazily connect to one of the linked databases and return a shared PDO.
 *
 * $which is the prefix of the credential variables in config/db.php:
 * 'puzzle' reads $puzzle_db_host / _port / _name / _user / _pass, and likewise
 * 'priorities' and 'content'.
 *
 * Throws PDOException on every failure — including credentials that were never
 * filled in — because that is what the callers catch.
 */
function linkedDb(string $which): PDO {
    static $connections = [];
    if (isset($connections[$which])) {
        return $connections[$which];
    }

    $host = $GLOBALS["{$which}_db_host"] ?? '';
    $port = $GLOBALS["{$which}_db_port"] ?? '3306';
    $name = $GLOBALS["{$which}_db_name"] ?? '';
    $user = $GLOBALS["{$which}_db_user"] ?? '';
    $pass = $GLOBALS["{$which}_db_pass"] ?? '';

    // A placeholder host would otherwise cost a DNS lookup that is certain to
    // fail, and then report it as an unreachable server rather than as the
    // missing config it is.
    if (!linkedDbConfigured($which)) {
        throw new PDOException("config/db.php has no {$which} database settings.");
    }

    // A database that just failed to connect is not asked again for a short
    // while (lib/outbound.php's cool-down): the form asks the Priorities DB on
    // every load, and three seconds per load of a host that is down is how a
    // reload storm piles up PHP processes.
    $breaker = "db:{$which}";
    if (($left = outboundCoolingDown($breaker)) > 0) {
        throw new PDOException("The {$which} database did not answer a moment ago; not retrying for {$left}s.");
    }

    try {
        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            $user,
            $pass,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => LINKED_DB_CONNECT_TIMEOUT,
            ]
        );
    } catch (PDOException $e) {
        outboundTrip($breaker, LINKED_DB_COOLDOWN);
        throw $e;
    }

    // Bound how long one SELECT may run over there (MySQL 5.7.8+; MariaDB
    // spells it max_statement_time, in seconds). Whichever the server doesn't
    // know is simply refused, so both are tried and failures ignored.
    try { $pdo->exec('SET SESSION MAX_EXECUTION_TIME = ' . (LINKED_DB_QUERY_TIMEOUT * 1000)); }
    catch (PDOException $e) {
        try { $pdo->exec('SET SESSION max_statement_time = ' . LINKED_DB_QUERY_TIMEOUT); }
        catch (PDOException $e2) { /* neither supported: connect limit still applies */ }
    }

    return $connections[$which] = $pdo;
}

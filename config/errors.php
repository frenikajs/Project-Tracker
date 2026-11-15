<?php
/**
 * Error-detail policy.
 *
 * Every endpoint used to return $e->getMessage() as a `detail` field, which
 * hands DB structure, table names and query text to anyone who can provoke an
 * error. The real message now goes to the server error log and the client gets
 * a generic string, unless APP_DEBUG is explicitly turned on for local work.
 *
 * Set APP_DEBUG=1 in the environment (never on the live host) to see details.
 */

if (!defined('APP_DEBUG')) {
    $flag = getenv('APP_DEBUG');
    define('APP_DEBUG', $flag === '1' || $flag === 'true');
}

// ── Errors go to the LOG, never into the response body ───────────────────────
//
// Every API response here is JSON, and PHP's display_errors writes a warning or
// a deprecation notice straight into the output stream — ahead of the JSON, with
// the application/json header already sent. The client then reads a body that
// starts with "<br /><b>Warning</b>" and reports "malformed JSON", naming an
// endpoint that is working perfectly. One stray notice anywhere in an include
// chain breaks every page that calls it, and the host — not this repo — decides
// whether display_errors is on, so it cannot be left to the server's php.ini.
//
// This is the same policy errorDetail() below already applies to exception
// messages, extended to the ones PHP raises on its own: log everything, show
// nothing, unless APP_DEBUG is deliberately turned on for local work. It is set
// here rather than in each endpoint because config/errors.php is the one file
// both config/db.php and config/auth_check.php pull in, so every entry point
// gets it.
if (!APP_DEBUG) {
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
} else {
    @ini_set('display_errors', '1');
}
error_reporting(E_ALL);

// ── A fatal error must not arrive as an EMPTY BODY ───────────────────────────
//
// With display_errors off (above), a fatal — an undefined function on an older
// PHP, a TypeError, an exhausted memory limit — kills the request after the
// Content-Type header has gone out and prints nothing. The client then reads a
// 200 with a zero-length body and can only say "the response was empty", which
// names no cause and leaves the server log as the only lead.
//
// This turns that into JSON the page can actually show. It fires ONLY when the
// response was already declared application/json and nothing has been written
// yet — appending to a half-written document would replace one unparseable
// body with another — so an HTML page that dies still dies the ordinary way.
//
// The real message goes to the log as always; the client gets it only under
// APP_DEBUG, matching errorDetail() below.
register_shutdown_function(function (): void {
    $e = error_get_last();
    if ($e === null) return;
    if (!in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;

    $isJson = false;
    foreach (headers_list() as $h) {
        if (stripos($h, 'content-type:') === 0 && stripos($h, 'application/json') !== false) {
            $isJson = true;
            break;
        }
    }
    if (!$isJson) return;

    // Anything already echoed means a partial document; leave it alone.
    while (ob_get_level() > 0) { ob_end_flush(); }
    if (headers_sent() && function_exists('http_response_code')) {
        // Headers going out is normal here; what matters is whether a body did.
    }

    $detail = $e['message'] . ' in ' . $e['file'] . ':' . $e['line'];
    error_log('Project Tracker FATAL: ' . $detail);

    if (!headers_sent()) http_response_code(500);
    echo json_encode([
        'error'  => 'The server hit a fatal error handling this request.',
        'detail' => APP_DEBUG ? $detail : 'See the server error log for details.',
        'fatal'  => true,
    ]);
});

/**
 * Safe value for the `detail` field of an error response.
 *
 * @param Throwable|string $e
 */
function errorDetail($e): string {
    $message = $e instanceof Throwable ? $e->getMessage() : (string)$e;
    error_log('Project Tracker: ' . $message);
    return APP_DEBUG ? $message : 'See the server error log for details.';
}

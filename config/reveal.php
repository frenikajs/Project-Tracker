<?php
/**
 * Reveal — the solution-reveal app for printed mysteries (reveal.frenikadevon.com).
 *
 * A Printable Mystery project is linked to the Reveal mystery whose SLUG equals
 * the project's slug, and the project's Access Code IS that mystery's host
 * unlock code, so a host only ever has one code. Reveal's database holds the
 * code; the tracker holds its copy in Details.accessCode and can write it there
 * (lib/reveal.php, api/reveal.php). Only REVEAL_TYPES ever touch Reveal.
 *
 * Config-vs-lib split like config/puzzle-vault.php ↔ lib/puzzle-vault.php: the
 * code rules here are pure functions with no database, so api/details.php can
 * check a code's format without connecting to Reveal.
 */

require_once __DIR__ . '/dod.php';   // isRevealType() / REVEAL_TYPES live with the other type lists

const REVEAL_BASE = 'https://reveal.frenikadevon.com';

/**
 * A code the way Reveal stores it: capitals and digits only. A port of
 * normalize_code() in Reveal's lib/bootstrap.php — change them together.
 * 'moonlt-gala' and 'MOONLTGALA' are the same code over there.
 */
function revealNormalizeCode(?string $code): string {
    return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $code))) ?? '';
}

/**
 * Is this (normalised) code a valid NEW host code? 6, 9 or 10 letters/digits,
 * the rule code_format_ok($code, true) applies in Reveal. Codes saved before
 * the rule are grandfathered by the callers, not here.
 */
function revealCodeFormatOk(string $normalized): bool {
    return preg_match('/^([A-Z0-9]{6}|[A-Z0-9]{9,10})$/', $normalized) === 1;
}

const REVEAL_CODE_FORMAT_HELP = 'must be 6, 9 or 10 letters or digits (XXXXXX, XXXXXX-XXX or XXXXXX-XXXX)';

/**
 * A code as people see it: "K7QMHP", "K7QMHP-4KX", or groups of four for an
 * older code ("PENS-1920"). A port of pretty_code() in Reveal. The Access Code
 * field stores this form, so the tracker shows what Reveal shows.
 */
function revealPrettyCode(string $normalized): string {
    $n = strlen($normalized);
    if ($n === 0 || $n === 6) return $normalized;
    if ($n === 9 || $n === 10) return substr($normalized, 0, 6) . '-' . substr($normalized, 6);
    return implode('-', str_split($normalized, 4));
}

/**
 * A fresh, easy-to-read 6-character code (no 0/O or 1/I/L). The alphabet of
 * generate_code() in Reveal, so a code made here looks like one made there.
 */
function revealGenerateCode(int $length = 6): string {
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < $length; $i++) $out .= $abc[random_int(0, strlen($abc) - 1)];
    return $out;
}

/** The link a host QR code points at: the home page with the code pre-filled (never auto-submitted). */
function revealHostUrl(string $normalized): string {
    return REVEAL_BASE . '/?code=' . rawurlencode($normalized);
}

/** The mystery's page in Reveal's admin. */
function revealAdminUrl(int $id): string {
    return REVEAL_BASE . '/admin/edit.php?id=' . $id;
}

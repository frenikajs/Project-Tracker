<?php
// ============================================================
// Link placeholders in skill-written copy (Patreon posts, launch emails).
//
// The puzzle skill writes {puzzle_preview_link} and {etsy_link} instead of
// URLs, so the copy stays right when the puzzle code or the listing changes.
// They are filled on READ from what is SAVED on the project, like the
// pretty-link buttons: the Puzzle Vault PREVIEW page for the puzzle code
// (`&preview=1`: story and hints, no answer box or reveal; tagged with the
// channel it is pasted into) and the /go/etsy/<slug> pretty link.
// {puzzle_vault_link}, the name used before preview links existed, gives the
// same preview link, so copy imported earlier never links the playable page.
// Used by api/patreon-posts.php and api/project-emails.php.
// ============================================================
require_once __DIR__ . '/../config/puzzle-vault.php';   // puzzleShareUrl()
require_once __DIR__ . '/../config/pretty-links.php';   // prettyLinkFor()

/**
 * The placeholder → URL map for one project. $vaultPlatform tags the vault
 * link ('patreon', 'email', …; anything unknown becomes the untagged link).
 */
function copyLinkMap(PDO $pdo, int $projectId, string $vaultPlatform): array
{
    $p = $pdo->prepare('SELECT p.slug, d.accessCode FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID WHERE p.projectID = ?');
    $p->execute([$projectId]);
    $proj  = $p->fetch(PDO::FETCH_ASSOC) ?: [];
    $vault = puzzleShareUrl($proj['accessCode'] ?? '', $vaultPlatform, true) ?: rtrim(PUZZLE_VAULT_BASE, '/');
    $etsy  = prettyLinkFor('etsy', $proj['slug'] ?? '');
    return [
        '{puzzle_preview_link}' => $vault,
        '{puzzle_vault_link}'   => $vault,
        '{etsy_link}'         => $etsy !== '' ? $etsy : '[Etsy link]',
    ];
}

/** A YYYY-MM-DD (or longer) string's date part, or null when it isn't one. */
function copyDate($raw): ?string
{
    $raw = substr(trim((string) $raw), 0, 10);
    if ($raw === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    return ($d && $d->format('Y-m-d') === $raw) ? $raw : null;
}

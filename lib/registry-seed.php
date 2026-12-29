<?php
/**
 * The registry's starting rows — docs/Registry_Spec.md §14.
 *
 * INSERT-ONLY AND IDEMPOTENT. Each row is matched on its slug / key / name and
 * inserted only when missing; an existing row is never overwritten, so running
 * the seed again after Frenika has edited the registry changes nothing. A
 * product type's registry fields are filled only while they have never been
 * set (dodProfile, engine and defaultChannelID all still NULL).
 *
 * Run from Registry > Health ("Seed missing rows") or the CLI wrapper
 * scripts/seed_registry.php. Values marked TBD in the spec are left empty for
 * Frenika to fill in on the Registry page — nothing here is invented.
 */

require_once __DIR__ . '/registry.php';

const SEED_BRANDS = [
    ['Simply Creative Experiences', 'simply-creative-experiences', 1],
    ['Simply Art & Designs',        'simply-art-and-designs',      2],
    ['Simply Business Support',     'simply-business-support',     3],
];

// brand slug, name, slug, front door name, front door url, status, lifecycle, dormantUntil, sort
const SEED_CHANNELS = [
    ['simply-creative-experiences', 'Simply Creative Puzzles', 'simply-creative-puzzles', 'Free mini-mystery', null, 'live', 'active', null, 1],
    ['simply-creative-experiences', 'Simply Creative Games', 'simply-creative-games', 'Free mini-mystery (same page as Puzzles)', null, 'live', 'active', null, 2],
    ['simply-creative-experiences', 'Simply Creative Escapes', 'simply-creative-escapes', 'Escape site signup', 'https://escape.frenikadevon.com', 'building', 'active', null, 3],
    ['simply-art-and-designs', 'Simply Art & Designs', 'simply-art-and-designs-art', null, null, 'open_decision', 'active', null, 1],
    ['simply-art-and-designs', 'Colorfully Mindful', 'colorfully-mindful', 'Your Brain Is Being Dramatic Again (PDF)', null, 'building', 'dormant', 'Year 3 (Aug 2028)', 2],
    ['simply-art-and-designs', 'Books & Journals', 'books-and-journals', 'Book back-matter signup', null, 'building', 'active', null, 3],
    ['simply-business-support', 'Makers Profit Calculator', 'makers-profit-calculator', 'Handmade Pricing Cheat Sheet', null, 'live', 'active', null, 1],
    ['simply-business-support', 'Simply Business Support', 'simply-business-support-services', 'Handmade Pricing Cheat Sheet (shared)', null, 'live', 'active', null, 2],
];

// name, slug, kind, automation, publisher, charLimit, needsImage, utmSource, utmMedium, notes
const SEED_PLATFORMS = [
    ['Etsy', 'etsy', 'sales', 'manual', null, null, 0, null, null, null],
    ['Patreon', 'patreon', 'membership', 'manual', null, null, 0, null, null, null],
    ['Shopify', 'shopify', 'sales', 'manual', null, null, 0, null, null, null],
    ['Amazon KDP', 'amazon-kdp', 'sales', 'manual', null, null, 0, null, null, null],
    ['TPT', 'tpt', 'sales', 'manual', null, null, 0, null, null, 'Teachers Pay Teachers. Its sales are typed into Metrics per product (platform_project_daily).'],
    ['Own Website', 'own-website', 'sales', 'manual', null, null, 0, null, null, null],
    ['Pop-up', 'popup', 'event', 'manual', null, null, 0, null, null, null],
    ['Instagram', 'instagram', 'social', 'auto', 'content_generator', 2200, 1, 'instagram', 'social', null],
    ['Facebook', 'facebook', 'social', 'auto', 'content_generator', null, 0, 'facebook', 'social', null],
    ['Threads', 'threads', 'social', 'auto', 'content_generator', 500, 0, 'threads', 'social', null],
    ['TikTok', 'tiktok', 'social', 'manual', null, null, 0, 'tiktok', 'social', null],
    ['Pinterest', 'pinterest', 'social', 'manual', null, 500, 1, 'pinterest', 'social', null],
    ['Substack', 'substack', 'email', 'manual', null, null, 0, null, null, null],
    ['Email', 'email', 'email', 'manual', null, null, 0, 'email', 'email', null],
    ['Blog', 'blog', 'owned_media', 'manual', null, null, 0, 'blog', 'referral', 'Automated by the tracker (project-api.php) for puzzle-typed products only; manual Blog Post Import for everything else.'],
    ['Puzzle Shelf', 'puzzle-shelf', 'owned_media', 'auto', 'tracker', null, 0, null, null, 'The shared /puzzles page on frenikadevon.com; the tracker adds the card through puzzle-api.php.'],
    ['Puzzle Desk', 'puzzle-desk', 'owned_media', 'auto', 'tracker', null, 0, null, null, 'puzzles.frenikadevon.com/desk, where an Online Puzzle is played; the tracker lists the case with the + on the Desk row (api/desk-listing.php).'],
    ['Purchase (in-product link)', 'purchase', 'owned_media', 'none', null, null, 0, 'purchase', 'product', 'Links placed inside a product a customer already bought (config/utm.php `purchase`).'],
];

// A brand's or channel's own site (Brands.website / Channels.website, sql/052).
// These used to be "Own Website" accounts; an account is now a handle on a
// platform. Written only when the row is first inserted, so a cleared website
// stays cleared; an existing database got them from sql/052's copy.
const SEED_WEBSITES = [
    'umbrella' => 'https://frenikadevon.com',   // RegistryMeta.umbrellaWebsite (sql/053)
    'brand'   => ['simply-creative-experiences' => 'https://experiences.frenikadevon.com'],
    'channel' => ['simply-creative-escapes' => 'https://escape.frenikadevon.com',
                  'makers-profit-calculator' => 'https://calculator.frenikadevon.com',
                  'simply-business-support-services' => 'https://support.frenikadevon.com'],
];

// platform slug, owner type, owner slug (brand or channel; null = umbrella), handle, url, status, notes
const SEED_ACCOUNTS = [
    ['instagram', 'brand', 'simply-creative-experiences', '@simplycreativeexperiences', null, 'active', 'Verify: the Escape-Room site links Instagram to @simplycreativeparties.'],
    ['instagram', 'brand', 'simply-art-and-designs', '@simplyartanddesigns', null, 'active', null],
    ['instagram', 'brand', 'simply-business-support', '@simplybusinesssupport', null, 'active', null],
    ['tiktok', 'umbrella', null, '@frenikadevon', null, 'active', null],
    ['tiktok', 'brand', 'simply-creative-experiences', '@simplycreativeparties', null, 'pending_rename', 'Old brand name; rename to the Experiences handle.'],
    ['threads', 'brand', 'simply-art-and-designs', '@simplyartanddesigns', null, 'active', null],
    ['threads', 'brand', 'simply-business-support', '@simplybusinesssupport', null, 'active', null],
    ['threads', 'brand', 'simply-creative-experiences', null, null, 'planned', 'New profile (Oct 2026): handle TBD.'],
    ['facebook', 'brand', 'simply-creative-experiences', null, 'https://www.facebook.com/simplycreativeexperiences', 'active', 'The former Simply Creative Parties page.'],
    ['facebook', 'brand', 'simply-art-and-designs', null, 'https://www.facebook.com/simplyartanddesigns', 'active', null],
    ['facebook', 'brand', 'simply-business-support', null, 'https://www.facebook.com/simplybusinesssupport', 'active', null],
    ['pinterest', 'umbrella', null, null, null, 'planned', 'Handle TBD.'],
    ['etsy', 'channel', 'simply-creative-games', null, 'https://www.etsy.com/shop/SimplyCreativeGames', 'active', null],
    ['etsy', 'channel', 'simply-business-support-services', null, 'https://www.etsy.com/shop/simplybizsupport', 'active', null],
    ['etsy', 'channel', 'colorfully-mindful', null, 'https://www.etsy.com/shop/ColorfullyMindful', 'active', null],
    ['patreon', 'channel', 'simply-creative-puzzles', null, 'https://www.patreon.com/SimplyCreativePuzzles', 'active', null],
    ['patreon', 'channel', 'colorfully-mindful', null, 'https://www.patreon.com/ColorfullyMindful', 'active', null],
    ['shopify', 'channel', 'simply-art-and-designs-art', null, 'https://simplyartanddesigns.com', 'active', null],
    ['amazon-kdp', 'umbrella', null, 'Author: Frenika Devon', null, 'active', 'Affiliate tag frenikadevon-20.'],
    ['blog', 'umbrella', null, null, 'https://blog.frenikadevon.com', 'active', null],
    ['substack', 'umbrella', null, null, 'https://frenikadevon.substack.com', 'active', null],
];

// entity type, entity slug (null = umbrella), appKey, value
const SEED_ALIASES = [
    ['channel', 'simply-creative-puzzles', 'mailerlite_group_name', 'Puzzle Lovers'],
    ['channel', 'simply-creative-puzzles', 'mailerlite_group_id', '197086839406855984'],
    ['channel', 'simply-creative-puzzles', 'landing_group_key', 'vip_puzzle'],
    ['channel', 'simply-creative-games', 'mailerlite_group_name', 'Mystery Fans'],
    ['channel', 'simply-creative-games', 'mailerlite_group_id', '194257382873761427'],
    ['channel', 'simply-creative-games', 'landing_group_key', 'vip_mystery'],
    ['channel', 'simply-creative-escapes', 'mailerlite_group_name', 'Simply Creative Escapes'],
    ['channel', 'simply-creative-escapes', 'mailerlite_group_id', '192480833712424572'],
    ['channel', 'simply-creative-escapes', 'landing_group_key', 'escapes'],
    ['brand', 'simply-business-support', 'mailerlite_group_name', 'Business Besties'],
    ['brand', 'simply-business-support', 'mailerlite_group_id', '192294546262984644'],
    ['brand', 'simply-business-support', 'landing_group_key', 'business'],
    ['channel', 'makers-profit-calculator', 'mailerlite_group_name', 'Makers Profit Calculator'],
    ['channel', 'makers-profit-calculator', 'mailerlite_group_id', '192207411593873257'],
    ['channel', 'makers-profit-calculator', 'landing_group_key', 'calculator'],
    ['brand', 'simply-art-and-designs', 'mailerlite_group_name', 'Simply Art Club'],
    ['brand', 'simply-art-and-designs', 'mailerlite_group_id', '174628163004925394'],
    ['brand', 'simply-art-and-designs', 'landing_group_key', 'art_club'],
    ['channel', 'colorfully-mindful', 'mailerlite_group_name', 'Mindful Circle'],
    ['channel', 'colorfully-mindful', 'mailerlite_group_id', '198872660559529604'],
    ['channel', 'colorfully-mindful', 'landing_group_key', 'mindful'],
    ['umbrella', null, 'mailerlite_group_name', 'Frenika Devon'],
    ['umbrella', null, 'mailerlite_group_id', '192293723684472178'],
    ['umbrella', null, 'landing_group_key', 'newsletter'],
    ['channel', 'simply-creative-games', 'metrics_etsy_shop', 'games'],
    ['channel', 'colorfully-mindful', 'metrics_etsy_shop', 'cm'],
    ['channel', 'simply-business-support-services', 'metrics_etsy_shop', 'sbs'],
    ['channel', 'simply-creative-puzzles', 'metrics_patreon_site', 'puzzles'],
    ['channel', 'colorfully-mindful', 'metrics_patreon_site', 'cm'],
    ['channel', 'makers-profit-calculator', 'metrics_stripe_store', 'mpc'],
    ['channel', 'simply-creative-escapes', 'metrics_stripe_store', 'escapes'],
    ['umbrella', null, 'blog_page_key', 'frenikadevon'],
    ['umbrella', null, 'blog_page_key', 'hello'],
    ['brand', 'simply-creative-experiences', 'blog_page_key', 'experiences'],
    ['brand', 'simply-business-support', 'blog_page_key', 'support'],
    ['umbrella', null, 'signup_page_key', 'subscribe'],
    ['umbrella', null, 'signup_page_key', 'frenikadevon'],
    ['umbrella', null, 'signup_page_key', 'hello'],
    ['brand', 'simply-creative-experiences', 'signup_page_key', 'experiences'],
    ['brand', 'simply-business-support', 'signup_page_key', 'support'],
    ['brand', 'simply-creative-experiences', 'legacy', 'Simply Creative Parties'],
    ['channel', 'simply-creative-escapes', 'legacy', 'Online Escape Rooms'],
    ['channel', 'makers-profit-calculator', 'legacy', 'Makers Profit Project / Calculator'],
    ['channel', 'makers-profit-calculator', 'legacy', 'Makers Profit Project'],
    ['channel', 'makers-profit-calculator', 'legacy', "Maker's Profit Calculator"],
    ['channel', 'makers-profit-calculator', 'legacy', 'Maker Profit Calculator'],
    ['channel', 'simply-art-and-designs-art', 'legacy', 'Art & Creative Experiences'],
    ['channel', 'simply-creative-puzzles', 'legacy', 'Simply Creative Puzzles / Patreon'],
    ['channel', 'simply-business-support-services', 'legacy', 'Makers Profit Project / Simply Business Support'],
    ['channel', 'simply-creative-puzzles', 'legacy', 'VIP Puzzle'],
    ['channel', 'simply-creative-games', 'legacy', 'VIP Mystery'],
];

// type name, parent name (null = top level), spine, engine, dodProfile, default channel slug, [[platform slug, role], ...], sortOrder for new rows
const SEED_TYPES = [
    ['Printable Mystery', 'Mystery', 'early_access', 'catalog', 'standard', 'simply-creative-games', [['patreon', 'early_access'], ['etsy', 'launch']], null],
    ['Online Mystery', 'Mystery', 'early_access', 'catalog', 'online_mystery', 'simply-creative-games', [['patreon', 'early_access'], ['etsy', 'launch']], null],
    // Interactive Mystery (an Immersive party game) sells only on Shopify, with no Patreon early access, so its plan is teaser_only (sql/065).
    ['Interactive Mystery', 'Mystery', 'teaser_only', 'catalog', 'standard', 'simply-creative-games', [['shopify', 'launch']], null],
    ['Combo Mystery', 'Mystery', 'early_access', 'catalog', 'standard', 'simply-creative-games', [['patreon', 'early_access'], ['etsy', 'launch']], null],
    ['Elimination Puzzle', 'Puzzle', 'early_access', 'catalog', 'elimination_puzzle', 'simply-creative-puzzles', [['patreon', 'early_access'], ['etsy', 'launch'], ['puzzle-shelf', 'launch']], null],
    // Online Puzzle sells on Shopify, never Etsy (Etsy doesn't allow selling access codes; sql/064).
    ['Online Puzzle', 'Puzzle', 'early_access', 'catalog', 'puzzle', 'simply-creative-puzzles', [['patreon', 'early_access'], ['shopify', 'launch'], ['puzzle-desk', 'launch']], null],
    // Combo Puzzle: the printable + its Puzzle Desk case, on Etsy and Shopify (sql/073).
    ['Combo Puzzle', 'Puzzle', 'early_access', 'catalog', 'elimination_puzzle', 'simply-creative-puzzles', [['patreon', 'early_access'], ['etsy', 'launch'], ['shopify', 'launch'], ['puzzle-desk', 'launch']], null],
    // Escape Room and Book are parents (made by sql/031 and below); a project is one of their children (sql/078).
    ['Online Escape Room', 'Escape Room', 'teaser_only', 'catalog', 'escape_room', 'simply-creative-escapes', [['own-website', 'launch']], null],
    ['Printable Escape Room', 'Escape Room', 'teaser_only', 'catalog', 'standard', 'simply-creative-escapes', [], null],   // stores: not decided yet
    // Scavenger Hunt is a parent too (sql/077, sql/079). The printable one is the yearly plan's, one per holiday.
    ['Scavenger Hunt', null, 'teaser_only', 'catalog', null, 'simply-creative-games', [['etsy', 'launch']], null],
    ['Online Scavenger Hunt', 'Scavenger Hunt', 'teaser_only', 'catalog', 'standard', 'simply-creative-games', [], null],   // stores: not decided yet
    ['Printable Scavenger Hunt', 'Scavenger Hunt', 'teaser_only', 'catalog', 'standard', 'simply-creative-games', [['etsy', 'launch']], null],
    ['Stickers', 'Printables', 'teaser_only', 'catalog', 'printable', 'simply-business-support-services', [['etsy', 'launch']], null],
    ['Trackers', 'Printables', 'teaser_only', 'catalog', 'printable', 'simply-business-support-services', [['etsy', 'launch']], null],
    ['Journal', 'Printables', 'teaser_only', 'catalog', 'printable', 'simply-business-support-services', [['etsy', 'launch']], null],
    ['Digital', null, 'teaser_only', 'catalog', 'digital', 'simply-business-support-services', [['etsy', 'launch']], null],
    ['Other', null, 'teaser_only', null, 'standard', null, [], null],
    ['Calculator', null, 'teaser_only', 'recurring', 'own_site', 'makers-profit-calculator', [['own-website', 'launch']], 60],
    ['Licence', null, 'teaser_only', 'recurring', 'own_site', 'simply-creative-escapes', [['own-website', 'launch']], 61],
    ['Book', null, 'teaser_only', 'catalog', null, 'books-and-journals', [['amazon-kdp', 'launch'], ['shopify', 'sale'], ['popup', 'sale']], 62],
    ['Puzzle Book', 'Book', 'teaser_only', 'catalog', 'standard', 'simply-creative-puzzles', [['amazon-kdp', 'launch'], ['shopify', 'sale'], ['popup', 'sale']], null],
    ['Art Piece', null, 'teaser_only', 'catalog', null, 'simply-art-and-designs-art', [['shopify', 'launch'], ['popup', 'sale']], 63],
    ['Mindful Printable', null, 'teaser_only', 'catalog', 'standard', 'colorfully-mindful', [['etsy', 'launch']], 64],
    ['Service', null, 'none', 'high_ticket', null, 'simply-business-support-services', [['own-website', 'sale']], 65],
];

// key, label, rangeRule, startM, startD, endM, endD, daysBefore, daysAfter, sort
const SEED_SEASONS = [
    ['anytime', 'Anytime', 'none', null, null, null, null, null, null, 0],
    ['valentines', "Valentine's Day", 'fixed', 1, 15, 2, 14, null, null, 10],
    ['galentines', "Galentine's Day", 'fixed', 1, 15, 2, 13, null, null, 15],
    ['easter', 'Easter', 'around_holidays', null, null, null, null, 28, 0, 20],
    ['mothers-day', "Mother's Day", 'around_holidays', null, null, null, null, 21, 0, 25],
    ['graduation', 'Graduation', 'manual', null, null, null, null, null, null, 30],
    ['fathers-day', "Father's Day", 'around_holidays', null, null, null, null, 21, 0, 35],
    ['summer', 'Summer', 'fixed', 6, 1, 8, 31, null, null, 40],
    ['back-to-school', 'Back to School', 'manual', null, null, null, null, null, null, 45],
    ['halloween', 'Halloween', 'fixed', 10, 1, 10, 31, null, null, 50],
    ['thanksgiving', 'Thanksgiving', 'around_holidays', null, null, null, null, 21, 0, 55],
    ['black-friday', 'Black Friday', 'around_holidays', null, null, null, null, 0, 3, 60],
    ['christmas', 'Christmas', 'fixed', 11, 15, 12, 25, null, null, 65],
    ['new-years', "New Year's", 'fixed', 12, 26, 1, 1, null, null, 70],
];

// key, name, season key, rule, month, day, nth, weekday, baseKey, offset, duration, peak, sort
const SEED_HOLIDAYS = [
    ['galentines-day', "Galentine's Day", 'galentines', 'fixed', 2, 13, null, null, null, null, 1, 1, 10],
    ['valentines-day', "Valentine's Day", 'valentines', 'fixed', 2, 14, null, null, null, null, 1, 1, 15],
    ['easter-sunday', 'Easter', 'easter', 'easter', null, null, null, null, null, null, 1, 1, 20],
    ['mothers-day', "Mother's Day", 'mothers-day', 'nth_weekday', 5, null, 2, 0, null, null, 1, 1, 25],
    ['fathers-day', "Father's Day", 'fathers-day', 'nth_weekday', 6, null, 3, 0, null, null, 1, 1, 35],
    ['july-4', 'July 4', 'summer', 'fixed', 7, 4, null, null, null, null, 1, 1, 40],
    ['back-to-school-day', 'Back to School', 'back-to-school', 'manual', null, null, null, null, null, null, 1, 1, 45],
    ['halloween-day', 'Halloween', 'halloween', 'fixed', 10, 31, null, null, null, null, 1, 1, 50],
    ['thanksgiving-day', 'Thanksgiving', 'thanksgiving', 'nth_weekday', 11, null, 4, 4, null, null, 1, 1, 55],
    ['black-friday-day', 'Black Friday', 'black-friday', 'offset', null, null, null, null, 'thanksgiving-day', 1, 1, 1, 60],
    ['christmas-advent', 'Christmas Advent', 'christmas', 'fixed', 12, 1, null, null, null, null, 25, 0, 65],
    ['christmas-day', 'Christmas Day', 'christmas', 'fixed', 12, 25, null, null, null, null, 1, 1, 66],
    ['new-years-day', "New Year's Day", 'new-years', 'fixed', 1, 1, null, null, null, null, 1, 1, 70],
];

// Insert every missing seed row. Returns ['inserted' => [section => n], 'skipped' => [...messages]].
function registrySeed(PDO $pdo): array {
    if ($hint = registrySchemaHint($pdo)) throw new RuntimeException($hint);
    $n = ['brands' => 0, 'channels' => 0, 'platforms' => 0, 'accounts' => 0, 'aliases' => 0,
          'productTypes' => 0, 'typeDefaults' => 0, 'seasons' => 0, 'holidays' => 0];
    $skipped = [];

    $pdo->beginTransaction();
    try {
        $pdo->exec('INSERT IGNORE INTO RegistryMeta (id, version) VALUES (1, 1)');
        // The umbrella's website: filled only on a fresh registry (meta row just
        // created, version still 1, no website), so a cleared one stays cleared.
        if (schemaHasColumn($pdo, 'RegistryMeta', 'umbrellaWebsite')) {
            $pdo->prepare('UPDATE RegistryMeta SET umbrellaWebsite = ? WHERE id = 1 AND version = 1 AND umbrellaWebsite IS NULL')
                ->execute([SEED_WEBSITES['umbrella']]);
        }

        $id = function (string $sql, array $args) use ($pdo) {
            $s = $pdo->prepare($sql);
            $s->execute($args);
            $v = $s->fetchColumn();
            return $v === false ? null : (int)$v;
        };

        foreach (SEED_BRANDS as [$name, $slug, $sort]) {
            if ($id('SELECT brandID FROM Brands WHERE slug = ? OR name = ?', [$slug, $name]) !== null) continue;
            $pdo->prepare('INSERT INTO Brands (name, slug, sortOrder) VALUES (?,?,?)')->execute([$name, $slug, $sort]);
            if (isset(SEED_WEBSITES['brand'][$slug]) && schemaHasColumn($pdo, 'Brands', 'website')) {
                $pdo->prepare('UPDATE Brands SET website = ? WHERE brandID = ?')->execute([SEED_WEBSITES['brand'][$slug], (int)$pdo->lastInsertId()]);
            }
            $n['brands']++;
        }
        $brand = fn($slug) => $id('SELECT brandID FROM Brands WHERE slug = ?', [$slug]);

        foreach (SEED_CHANNELS as [$bslug, $name, $slug, $fdName, $fdUrl, $fdStatus, $life, $until, $sort]) {
            if ($id('SELECT channelID FROM Channels WHERE slug = ? OR name = ?', [$slug, $name]) !== null) continue;
            $b = $brand($bslug);
            if ($b === null) { $skipped[] = "Channel $name: brand $bslug missing"; continue; }
            $pdo->prepare('INSERT INTO Channels (brandID, name, slug, frontDoorName, frontDoorUrl, frontDoorStatus, lifecycle, dormantUntil, sortOrder)
                           VALUES (?,?,?,?,?,?,?,?,?)')->execute([$b, $name, $slug, $fdName, $fdUrl, $fdStatus, $life, $until, $sort]);
            if (isset(SEED_WEBSITES['channel'][$slug]) && schemaHasColumn($pdo, 'Channels', 'website')) {
                $pdo->prepare('UPDATE Channels SET website = ? WHERE channelID = ?')->execute([SEED_WEBSITES['channel'][$slug], (int)$pdo->lastInsertId()]);
            }
            $n['channels']++;
        }
        $channel = fn($slug) => $id('SELECT channelID FROM Channels WHERE slug = ?', [$slug]);

        $sort = 0;
        foreach (SEED_PLATFORMS as [$name, $slug, $kind, $auto, $pub, $limit, $img, $src, $med, $notes]) {
            $sort += 10;
            if ($id('SELECT platformID FROM Platforms WHERE slug = ? OR name = ?', [$slug, $name]) !== null) continue;
            $pdo->prepare('INSERT INTO Platforms (name, slug, kind, automation, publisher, charLimit, needsImage, utmSource, utmMedium, notes, sortOrder)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$name, $slug, $kind, $auto, $pub, $limit, $img, $src, $med, $notes, $sort]);
            $n['platforms']++;
        }
        $platform = fn($slug) => $id('SELECT platformID FROM Platforms WHERE slug = ?', [$slug]);

        foreach (SEED_ACCOUNTS as [$pslug, $owner, $oslug, $handle, $url, $status, $notes]) {
            $p = $platform($pslug);
            $b = $owner === 'brand' ? $brand($oslug) : null;
            $c = $owner === 'channel' ? $channel($oslug) : null;
            if ($p === null || ($owner === 'brand' && $b === null) || ($owner === 'channel' && $c === null)) {
                $skipped[] = "Account $pslug/$owner/$oslug: platform or owner missing";
                continue;
            }
            $exists = $id('SELECT accountID FROM PlatformAccounts WHERE platformID = ? AND ownerType = ? AND brandID <=> ? AND channelID <=> ?
                             AND (handle <=> ? AND url <=> ?) LIMIT 1', [$p, $owner, $b, $c, $handle, $url]);
            if ($exists !== null) continue;
            $pdo->prepare('INSERT INTO PlatformAccounts (platformID, ownerType, brandID, channelID, handle, url, status, notes) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$p, $owner, $b, $c, $handle, $url, $status, $notes]);
            $n['accounts']++;
        }

        foreach (SEED_ALIASES as [$type, $slug, $appKey, $value]) {
            $eid = $type === 'umbrella' ? 0 : ($type === 'brand' ? $brand($slug) : $channel($slug));
            if ($eid === null) { $skipped[] = "Alias $appKey=$value: $type $slug missing"; continue; }
            $s = $pdo->prepare('INSERT IGNORE INTO RegistryAliases (entityType, entityID, appKey, aliasValue) VALUES (?,?,?,?)');
            $s->execute([$type, $eid, $appKey, $value]);
            $n['aliases'] += $s->rowCount();
        }

        $nextSort = (int)$pdo->query('SELECT COALESCE(MAX(sortOrder), 0) FROM ProductTypes')->fetchColumn();
        foreach (SEED_TYPES as [$name, $parent, $spine, $engine, $profile, $chSlug, $platforms, $newSort]) {
            $tid = $id('SELECT typeID FROM ProductTypes WHERE typeName = ?', [$name]);
            if ($tid === null) {
                $parentID = $parent !== null ? $id('SELECT typeID FROM ProductTypes WHERE typeName = ?', [$parent]) : null;
                if ($parent !== null && $parentID === null) { $skipped[] = "Type $name: parent $parent missing"; continue; }
                $pdo->prepare('INSERT INTO ProductTypes (typeName, parentID, sortOrder) VALUES (?,?,?)')
                    ->execute([$name, $parentID, $newSort ?? ++$nextSort]);
                $tid = (int)$pdo->lastInsertId();
                $n['productTypes']++;
            }
            $row = $pdo->prepare('SELECT dodProfile, engine, defaultChannelID FROM ProductTypes WHERE typeID = ?');
            $row->execute([$tid]);
            $cur = $row->fetch();
            if ($cur['dodProfile'] === null && $cur['engine'] === null && $cur['defaultChannelID'] === null) {
                $pdo->prepare('UPDATE ProductTypes SET spineVariant = ?, engine = ?, dodProfile = ?, defaultChannelID = ? WHERE typeID = ?')
                    ->execute([$spine, $engine, $profile, $chSlug ? $channel($chSlug) : null, $tid]);
                $has = $id('SELECT COUNT(*) FROM ProductTypePlatforms WHERE typeID = ?', [$tid]);
                if (!$has) {
                    $i = 0;
                    foreach ($platforms as [$pslug, $role]) {
                        $p = $platform($pslug);
                        if ($p === null) continue;
                        $pdo->prepare('INSERT IGNORE INTO ProductTypePlatforms (typeID, platformID, role, sortOrder) VALUES (?,?,?,?)')
                            ->execute([$tid, $p, $role, $i++]);
                    }
                }
                $n['typeDefaults']++;
            }
        }

        foreach (SEED_SEASONS as [$key, $label, $rule, $sm, $sd, $em, $ed, $before, $after, $sortS]) {
            if ($id('SELECT seasonID FROM Seasons WHERE seasonKey = ?', [$key]) !== null) continue;
            $pdo->prepare('INSERT INTO Seasons (seasonKey, label, rangeRule, startMonth, startDay, endMonth, endDay, daysBefore, daysAfter, sortOrder)
                           VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$key, $label, $rule, $sm, $sd, $em, $ed, $before, $after, $sortS]);
            $n['seasons']++;
        }
        // A season key that projects already use but the seed doesn't know
        // (added to config/seasons.php by hand) still gets a row, undated.
        foreach (SEASONS as $key => $label) {
            if ($id('SELECT seasonID FROM Seasons WHERE seasonKey = ?', [$key]) !== null) continue;
            $pdo->prepare('INSERT INTO Seasons (seasonKey, label, rangeRule, sortOrder) VALUES (?,?,?,?)')->execute([$key, $label, 'manual', 90]);
            $n['seasons']++;
        }
        foreach (SEED_HOLIDAYS as [$key, $name, $skey, $rule, $m, $d, $nth, $wd, $base, $off, $dur, $peak, $sortH]) {
            if ($id('SELECT holidayID FROM Holidays WHERE holidayKey = ?', [$key]) !== null) continue;
            $sid = $id('SELECT seasonID FROM Seasons WHERE seasonKey = ?', [$skey]);
            if ($sid === null) { $skipped[] = "Holiday $name: season $skey missing"; continue; }
            $pdo->prepare('INSERT INTO Holidays (holidayKey, name, seasonID, dateRule, ruleMonth, ruleDay, ruleNth, ruleWeekday, ruleBaseKey, ruleOffsetDays, durationDays, isPeak, sortOrder)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$key, $name, $sid, $rule, $m, $d, $nth, $wd, $base, $off, $dur, $peak, $sortH]);
            $n['holidays']++;
        }

        if (array_sum($n) > 0) registryBump($pdo, 'seed', 0, 'create', null, $n);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['inserted' => $n, 'skipped' => $skipped];
}

<?php
// ============================================================================
// config/giveaways.php — giveaway defaults and the entry-action matrix
// (docs/Registry_Spec.md §4.3a, §11a, §14.9).
//
// Config, not code, so a platform rule change is an edit here. The matrix is
// returned in the registry feed as `giveawayRules`, so the skills read which
// entry actions each platform allows from the registry, never from memory.
//
// SOURCES: the Facebook and Instagram rows come from third-party summaries of
// Meta's promotion guidelines (checked Oct 17, 2026), not Meta's own text.
// Confirm against Meta's current promotion policies before the first run and
// re-check yearly. Threads and TikTok are unverified ('verify').
// ============================================================================

const GIVEAWAY_DEFAULTS = [
    'lengthDays'      => 7,          // Thursday -> Wednesday
    'startWeekday'    => 4,          // 0 = Sunday ... 4 = Thursday
    'drawOffsetDays'  => 1,          // draw the day after it closes
    'closesAt'        => '23:59',    // America/Chicago
    'minGapDays'      => 14,         // between a draw and the next start
    'noGiveawayDays'  => 90,         // nudge when nothing is planned this far ahead
];

const GIVEAWAY_ACTIONS = ['comment', 'tag_friend', 'share', 'like', 'follow'];

// A prize can be several catalog products (GiveawayPrizes, sql/055); every
// winner receives all of them.
const GIVEAWAY_MAX_PRIZES = 10;

// A giveaway's own entry page is <base>/<giveaway slug>, made by Registry >
// Giveaways > Create giveaway page (lib/giveaway-page.php). Its official rules
// are the #rules section of that page, not a page of their own.
const GIVEAWAY_PAGE_BASE = 'https://frenikadevon.com';

/** https://frenikadevon.com/<slug>, the address Create giveaway page uses. */
function giveawayPageUrl(string $slug): string {
    return rtrim(GIVEAWAY_PAGE_BASE, '/') . '/' . $slug;
}

/** True when $url is the giveaway's own page (www, a trailing slash, a #fragment or ?query ignored). */
function giveawayIsOwnPage(?string $url, string $slug): bool {
    if ($url === null || trim($url) === '' || $slug === '') return false;
    $norm = fn(string $u) => preg_replace('#^https?://(www\.)?#i', '', rtrim(strtolower(preg_replace('/[?#].*$/s', '', trim($u))), '/'));
    return $norm($url) === $norm(giveawayPageUrl($slug));
}

// platform slug => action => 'allowed' | 'not_allowed' | 'verify'
const GIVEAWAY_ACTION_MATRIX = [
    'instagram' => ['comment' => 'allowed', 'tag_friend' => 'allowed', 'share' => 'allowed', 'like' => 'allowed', 'follow' => 'allowed'],
    'facebook'  => ['comment' => 'allowed', 'tag_friend' => 'not_allowed', 'share' => 'not_allowed', 'like' => 'allowed', 'follow' => 'allowed'],
    'threads'   => ['comment' => 'allowed', 'tag_friend' => 'verify', 'share' => 'verify', 'like' => 'allowed', 'follow' => 'allowed'],
    'tiktok'    => ['comment' => 'verify', 'tag_friend' => 'verify', 'share' => 'verify', 'like' => 'verify', 'follow' => 'verify'],
];

// The wording each platform requires on every giveaway post and in the rules.
const GIVEAWAY_PLATFORM_NOTES = [
    'instagram' => 'State that the promotion is not sponsored, endorsed, administered by or associated with Instagram; entrants release Instagram. Tag friends in the comments only; never ask anyone to tag themselves or others in a photo they are not in.',
    'facebook'  => 'Complete release of Facebook by each entrant; state the promotion is not sponsored, endorsed, administered by or associated with Facebook; entrants consent to your use of their data. No tag-a-friend or share-to-timeline entries.',
    'threads'   => 'A Meta property: use the Instagram wording until confirmed.',
    'tiktok'    => 'Manual platform; not a default host. Check TikTok\'s own promotion rules before using.',
];

const GIVEAWAY_KINDS    = ['list_builder' => 'List builder', 'launch_teaser' => 'Launch teaser', 'seasonal' => 'Seasonal'];
const GIVEAWAY_STATUSES = ['planned' => 'Planned', 'live' => 'Live', 'drawn' => 'Drawn', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled'];
// The moves the Giveaways tab and set_giveaway_status allow (any -> cancelled too).
const GIVEAWAY_STATUS_NEXT = ['planned' => ['live'], 'live' => ['drawn'], 'drawn' => ['delivered'], 'delivered' => [], 'cancelled' => ['planned']];

// The FALLBACK rest days (0 = Sunday), used only when Priorities' capacity
// model can't be read. Normally egIsRestDay() in lib/events-giveaways.php asks
// Priorities (api/capacity.php) which days it rates at 0 minutes, dated
// overrides included. A spine task landing on one moves to the nearest working
// day: earlier before the start, later from the start on (Registry_Spec.md ⚠21).
const GIVEAWAY_REST_WEEKDAYS = [0];

// The giveaway mini-spine (§11a). `from` is 'start' (T) or 'end' (E); `offset`
// is days from it. `{giveaway}` is the title, `{group}` the MailerLite group.
// Priorities stores High or Low only. Durations in minutes, rounded to the
// nearest Priorities bucket.
const GIVEAWAY_SPINE = [
    ['from' => 'start', 'offset' => -10, 'priority' => 'High', 'duration' => 45,
     'title' => 'Build entry page for {giveaway}',
     'description' => 'Press Create giveaway page on Registry > Giveaways (frenikadevon.com/<slug>, rules at #rules on it). Sign-up into {group} with the giveaway tag; test a sign-up end to end and confirm the welcome email fires.'],
    ['from' => 'start', 'offset' => -7, 'priority' => 'High', 'duration' => 30,
     'title' => 'Giveaway rules and prize ready for {giveaway}',
     'description' => 'Read the #rules section of the entry page (eligibility, dates, prize, entry actions, platform disclaimer), prize file or code, winner-email draft.'],
    ['from' => 'start', 'offset' => -3, 'priority' => 'Low', 'duration' => 30,
     'title' => 'Approve giveaway drafts for {giveaway}',
     'description' => 'Threads/Facebook drafts in Content Generator (Posts > Imported drafts, Giveaway filter).'],
    ['from' => 'start', 'offset' => -3, 'priority' => 'Low', 'duration' => 30,
     'title' => 'Make the Instagram image for {giveaway}, then schedule', 'description' => ''],
    ['from' => 'start', 'offset' => -1, 'priority' => 'Low', 'duration' => 30,
     'title' => 'Email: {giveaway} opens tomorrow', 'description' => 'Manual send.'],
    ['from' => 'start', 'offset' => 0, 'priority' => 'High', 'duration' => 20,
     'title' => 'Giveaway goes live: {giveaway}',
     'description' => 'Mark live in the tracker (that also puts its card at the top of hello.frenikadevon.com); Stories; check the entry page, the hello card and the automated posts.'],
    ['from' => 'start', 'offset' => 2, 'priority' => 'Low', 'duration' => 25,
     'title' => 'TikTok + Pinterest for {giveaway}', 'description' => 'Manual.'],
    ['from' => 'start', 'offset' => 4, 'priority' => 'Low', 'duration' => 20,
     'title' => 'Reminder post for {giveaway} (Threads)', 'description' => 'Plus a pass over the comments.'],
    ['from' => 'start', 'offset' => 5, 'priority' => 'Low', 'duration' => 20,
     'title' => 'Reminder post for {giveaway} (Instagram)', 'description' => 'Plus a pass over the comments.'],
    ['from' => 'end', 'offset' => 0, 'priority' => 'High', 'duration' => 30,
     'title' => 'Last-call email + Stories for {giveaway}', 'description' => 'Closes 11:59 pm Central.'],
    ['from' => 'end', 'offset' => 1, 'priority' => 'High', 'duration' => 75,
     'title' => 'Compile entries, draw, announce and deliver {giveaway}',
     'description' => 'Export the subscribers tagged with the giveaway, collect valid commenters/taggers/sharers from each host post, {emailRule}apply bonus weights, pick the winner, email them, post the announcement, send the prize, send the consolation if used, then Mark drawn / delivered in the tracker.'],
    ['from' => 'end', 'offset' => 3, 'priority' => 'Low', 'duration' => 20,
     'title' => 'Check welcome sequence and bounces for {giveaway}', 'description' => ''],
    ['from' => 'end', 'offset' => 7, 'priority' => 'Low', 'duration' => 20,
     'title' => 'Recap {giveaway}',
     'description' => 'List growth (from MailerLite, not stored in the tracker) and what worked, in the task notes; decide the next giveaway.'],
];

/** 'allowed' | 'not_allowed' | 'verify' | 'not_host' for a platform slug + action. */
function giveawayActionRule(string $platformSlug, string $action): string {
    $row = GIVEAWAY_ACTION_MATRIX[strtolower($platformSlug)] ?? null;
    if ($row === null) return 'not_host';
    return $row[$action] ?? 'not_allowed';
}

/** The matrix as the feed returns it. */
function giveawayRules(): array {
    return [
        'defaults' => GIVEAWAY_DEFAULTS,
        'actions'  => GIVEAWAY_ACTIONS,
        'matrix'   => GIVEAWAY_ACTION_MATRIX,
        'notes'    => GIVEAWAY_PLATFORM_NOTES,
        'source'   => 'Third-party summaries of Meta promotion guidelines, checked 2026-10-17; Threads and TikTok unverified.',
    ];
}

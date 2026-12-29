<?php
// ============================================================
// Launch posts: the three Instagram posts of a launch and their rules
// (docs/Launch_Posts_Plan.md). lib/launch-posts.php does the work.
// ============================================================

// The posts, in the order they go out. Change a file name here and the button
// looks for the new one; names are matched ignoring case, .png / .jpg / .jpeg / .webp.
const LAUNCH_POST_TYPES = [
    'coming_soon'   => ['label' => 'Coming Soon',   'sortOrder' => 10],
    'available_now' => ['label' => 'Available Now', 'sortOrder' => 20],
    'last_call'     => ['label' => 'Last Call',     'sortOrder' => 30],
];

const LAUNCH_POST_PLATFORM     = 'instagram';
const LAUNCH_POST_DEFAULT_TIME = '15:00';    // America/Chicago

// Instagram's own limits, checked before anything is sent.
const LAUNCH_POST_MAX_CHARS    = 2200;
const LAUNCH_POST_MAX_HASHTAGS = 30;

// Coming Soon goes out with the Coming Soon email; without that date, this
// many days before the release.
const LAUNCH_POST_COMING_SOON_DATE_KEY = 'email_coming_soon';
const LAUNCH_POST_COMING_SOON_DAYS     = 7;

// Last Call: this many days before the season's main holiday.
const LAUNCH_POST_LAST_CALL_DAYS = 3;
// Seasons with no single day to count down to get none (unless the JSON names a date).
const LAUNCH_POST_NO_LAST_CALL_SEASONS = ['anytime', 'graduation', 'back-to-school', 'black-friday'];
// A holiday further off than this after the release is next year's, not this launch's.
const LAUNCH_POST_LAST_CALL_WITHIN_DAYS = 120;

// Instagram: 4:5 to 1.91:1, and 1440 px is the widest it keeps.
const LAUNCH_POST_IMAGE_WIDTH = 1440;
const LAUNCH_POST_MIN_RATIO   = 0.8;
const LAUNCH_POST_MAX_RATIO   = 1.91;
const LAUNCH_POST_IMAGE_QUALITY = 90;

/**
 * The image(s) a post uses, in slide order. Each is a list of base names, the
 * first one found wins. $onEtsy is whether the product is sold there.
 *
 * Coming Soon is the cover art: an `image` put there by hand, else the copy the
 * form's Save to Dropbox writes (projectImagesToDropbox(): "<slug>-original").
 */
function launchPostFiles(string $key, ?string $productType, bool $onEtsy, string $slug = ''): array {
    switch ($key) {
        case 'coming_soon':   return [$slug === '' ? ['image'] : ['image', "{$slug}-original"]];
        case 'available_now': return isComboPuzzleType($productType) ? [['printable-feature'], ['online-feature']] : [['feature']];
        case 'last_call':     return [[$onEtsy ? 'promo-etsy' : 'promo']];
    }
    return [];
}

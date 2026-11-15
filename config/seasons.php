<?php
// ============================================================================
// config/seasons.php — the seasons a product can be made for.
//
// SINCE sql/050 THE `Seasons` TABLE IS THE LIST (edited on Registry > Seasons
// & Holidays, with date ranges and holidays — lib/seasons.php). This file is
// the fallback while that table is missing or empty, and the seed source for
// scripts/seed_registry.php. Keep the keys here equal to the table's.
//
// Stored in `Details.season` (sql/041) as the KEY ('valentines'), never the
// label, so rewording a label doesn't rewrite every project. Emitted to the
// project form as window.SEASONS, so js/project-form.js holds no copy to drift.
// Adding a season is an edit to this list; the order here is the dropdown's.
//
// '' (None) is a legal value and means "not set" — a different claim from
// 'anytime', which says the product deliberately isn't seasonal.
// ============================================================================

const SEASONS = [
    'anytime'        => 'Anytime',
    'valentines'     => "Valentine's Day",
    'galentines'     => "Galentine's Day",
    'easter'         => 'Easter',
    'mothers-day'    => "Mother's Day",
    'fathers-day'    => "Father's Day",
    'graduation'     => 'Graduation',
    'summer'         => 'Summer',
    'back-to-school' => 'Back to School',
    'halloween'      => 'Halloween',
    'thanksgiving'   => 'Thanksgiving',
    'black-friday'   => 'Black Friday',
    'christmas'      => 'Christmas',
    'new-years'      => "New Year's",
];

/**
 * Coerce a submitted season to a known key, or null for none. Accepts the
 * label as well as the key, so a bundle that writes "Valentine's Day" lands.
 */
function normalizeSeason(?string $season): ?string
{
    $season = trim((string) $season);
    if ($season === '') return null;
    $lower = strtolower($season);
    if (array_key_exists($lower, SEASONS)) return $lower;
    foreach (SEASONS as $key => $label) {
        if (strcasecmp($label, $season) === 0) return $key;
    }
    return null;
}

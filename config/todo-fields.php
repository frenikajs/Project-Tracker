<?php
/**
 * config/todo-fields.php — the project fields a to-do template can be linked to
 * (Todos.linkedField, sql/046). A linked to-do reads as completed once its
 * field holds a value; lib/todo-fields.php does the checking.
 *
 * Key → label + where the value lives. The key is the form input's id on
 * project-form.php where it has one (and always the column name), so the form
 * can re-check a field live as it is typed; a field drawn as radios
 * (eliminationType) falls back to the saved answer. 'image' is the product image, which has no column:
 * the files in uploads/project-images/ are the record.
 *
 * Booleans are left out on purpose — a checkbox is already a to-do of its own.
 * Adding a field is an edit to this list; removing one leaves any template
 * still linked to it simply unlinked (it never completes itself again).
 */

const TODO_LINK_FIELDS = [
    'productImage'       => ['label' => 'Product Image',          'source' => 'image'],
    'slug'               => ['label' => 'Slug',                   'source' => 'Projects'],
    'landingPage'        => ['label' => 'Landing Page',           'source' => 'Projects'],
    'releaseDate'        => ['label' => 'Etsy Release Date',      'source' => 'Projects'],
    'patreonReleaseDate' => ['label' => 'Patreon Release Date',   'source' => 'Projects'],
    'price'              => ['label' => 'Price',                  'source' => 'Projects'],
    'difficulty'         => ['label' => 'Difficulty',             'source' => 'Details'],
    'tagline'            => ['label' => 'Tagline',                'source' => 'Details'],
    'blurb'              => ['label' => 'Blurb',                  'source' => 'Details'],
    'shortBlurb'         => ['label' => 'Short Blurb',            'source' => 'Details'],
    'accessCode'         => ['label' => 'Access Code',            'source' => 'Details'],
    'solutionCode'       => ['label' => 'Solution Code',          'source' => 'Details'],
    'eliminationType'    => ['label' => 'Elimination Type',       'source' => 'Details'],
    'theme'              => ['label' => 'Theme',                  'source' => 'Details'],
    'season'             => ['label' => 'Season',                 'source' => 'Details'],
    'freeOn'             => ['label' => 'Free Gift For Joining the List', 'source' => 'Details'],
    'canva'              => ['label' => 'Canva',                  'source' => 'Details'],
    'dropbox'            => ['label' => 'Dropbox',                'source' => 'Details'],
    'mockUps'            => ['label' => 'Mock-Ups',               'source' => 'Details'],
    'listing'            => ['label' => 'Etsy Listing',           'source' => 'Details'],
    'patreonListing'     => ['label' => 'Patreon Listing',        'source' => 'Details'],
    'sequenceLink'       => ['label' => 'Sequence Link',          'source' => 'Details'],
    'specialPage'        => ['label' => 'Special Page',           'source' => 'Details'],
    'expansionSlug'      => ['label' => 'Expansion Pack Slug',    'source' => 'Details'],
    'expansionLink'      => ['label' => 'Expansion Pack Link',    'source' => 'Details'],
    'hostPackSlug'       => ['label' => 'Host Pack Slug',         'source' => 'Details'],
    'hostPackLink'       => ['label' => 'Host Pack Link',         'source' => 'Details'],
    'addOnSlug'          => ['label' => 'Add-On Slug',            'source' => 'Details'],
    'addOnLink'          => ['label' => 'Add-On Link',            'source' => 'Details'],
    'roomNumber'         => ['label' => 'Room #',                 'source' => 'Details'],
    'betaStartDate'      => ['label' => 'Beta Start Date',        'source' => 'Details'],
    'betaEndDate'        => ['label' => 'Beta End Date',          'source' => 'Details'],
    'earlyReleaseDate'   => ['label' => 'Early Release Date',     'source' => 'Details'],
    'earlyReleasePrice'  => ['label' => 'Early Release Price',    'source' => 'Details'],
    'accessLiveDate'     => ['label' => 'Access Live Date',       'source' => 'Details'],
    'notes'              => ['label' => 'Notes',                  'source' => 'Details'],
];

/** The label for a key, or null when the key isn't (or is no longer) in the list. */
function todoLinkFieldLabel(?string $key): ?string {
    return ($key !== null && isset(TODO_LINK_FIELDS[$key])) ? TODO_LINK_FIELDS[$key]['label'] : null;
}

<?php
// ============================================================================
// config/project-images.php — the ONE product image each project may carry,
// and the sizes it is cut to.
//
// The image is uploaded once on the project form and stored here already
// cropped to every slot the public sites draw, so frenikadevon.com and
// hello.frenikadevon.com never resize anything themselves and never receive an
// image in the wrong shape. api/hello-featured.php sends the `square` cut to
// the hello page's featured tile; the others are ready for the next page that
// needs one.
//
// Each crop is a CENTRED COVER with the focus pulled toward the top
// (PROJECT_IMAGE_FOCUS_Y) — poster titles sit at the top, which is the same
// reason /puzzles anchors its art at `50% 15%`. When an automatic crop cuts
// something important, the form lets that one size be replaced with an upload
// of its own.
//
// Config vs. lib split like config/utm.php ↔ lib/utm.php: the sizes are here,
// the image work is in lib/project-images.php.
//
// Adding a size is an edit to this list and nothing else; existing images get
// it cut from their stored original the next time the form loads the image
// (projectImageInfo() in lib/project-images.php). Changing a size means re-uploading
// the images that use it.
// ============================================================================

// Where the files live. Denied over HTTP by .htaccess (they may show a product
// before it launches) and served only through the authenticated
// api/project-image.php. Gitignored: they are content, not code.
const PROJECT_IMAGE_DIR = __DIR__ . '/../uploads/project-images';

// Upload limits. The pixel cap guards GD's memory: a decoded image costs about
// 4-5 bytes per pixel, and shared hosting has a modest memory_limit.
const PROJECT_IMAGE_MAX_BYTES  = 15 * 1024 * 1024;
const PROJECT_IMAGE_MAX_PIXELS = 40000000;   // e.g. 5000 x 8000

// 0 = keep the top edge, 0.5 = true centre, 1 = keep the bottom edge.
const PROJECT_IMAGE_FOCUS_Y = 0.15;

// JPEG quality for every generated size.
const PROJECT_IMAGE_QUALITY = 88;

// After every upload the original and each size are also saved to this
// subfolder of the project's Dropbox folder (lib/dropbox.php). Created
// when it is missing. Dropbox paths ignore case, so an existing "images" folder is used.
const PROJECT_IMAGE_DROPBOX_FOLDER = 'Images';

// key => width, height, what the form calls it, and where it is used.
const PROJECT_IMAGE_VARIANTS = [
    'square'   => ['w' => 1200, 'h' => 1200, 'label' => 'Square 1:1',     'usedOn' => 'Hello page featured tile'],
    'portrait' => ['w' => 900,  'h' => 1200, 'label' => 'Portrait 3:4',   'usedOn' => 'Hello page book & game cards'],
    'poster'   => ['w' => 1200, 'h' => 1500, 'label' => 'Poster 4:5',     'usedOn' => '/puzzles shelf card'],
    // A wide cut of a tall poster keeps under half its height, so it is pinned
    // to the very top, where the title is, rather than the usual 15% down.
    'share'    => ['w' => 1200, 'h' => 630,  'label' => 'Share 1.91:1',   'usedOn' => 'Social share previews', 'focusY' => 0.0],
    // The Puzzle Vault's header banner (puzzles.frenikadevon.com), drawn full
    // width in a 760px column — so 2x that, at 2:1. Pinned to the top like
    // `share`, for the same reason. Sent when a puzzle is created in or linked
    // to the vault (pushPuzzleBanner() in lib/puzzle-vault.php).
    'vault'    => ['w' => 1520, 'h' => 760,  'label' => 'Vault banner 2:1', 'usedOn' => 'Puzzle Vault header banner', 'focusY' => 0.0],
    // The featured image of the project's blog post (lib/blog-link.php sends it
    // to blog.frenikadevon.com). 16:10 is the blog's featured-card frame and
    // 1600 wide its full-width post image, so the blog cuts its other sizes
    // from this one without upscaling. Pinned to the top like `share`.
    'blog'     => ['w' => 1600, 'h' => 1000, 'label' => 'Blog featured 16:10', 'usedOn' => 'Blog post featured image', 'focusY' => 0.0],
    // A Pinterest pin. 2:3 at 1000x1500 is Pinterest's recommended pin size;
    // taller pins get cut off in the feed. Saved to Dropbox with the rest.
    'pinterest' => ['w' => 1000, 'h' => 1500, 'label' => 'Pinterest 2:3', 'usedOn' => 'Pinterest pins'],
];

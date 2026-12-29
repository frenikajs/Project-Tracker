<?php
/**
 * lib/project-images.php — store a project's product image, cut to every size
 * in PROJECT_IMAGE_VARIANTS (config/project-images.php).
 *
 * On disk, per project:
 *     uploads/project-images/<projectID>/original.<ext>   the upload as sent
 *     uploads/project-images/<projectID>/<variant>.jpg    one per size
 *
 * No database column: the files ARE the record. Whether a project has an image,
 * and when each size last changed, is read straight off the folder, so there is
 * no migration to run and nothing that can disagree with what is on disk.
 */

require_once __DIR__ . '/../config/project-images.php';

// Name of the marker projectImageDelete() leaves in the project's folder.
const PROJECT_IMAGE_REMOVED = 'removed';

function projectImageDir(int $projectId): string {
    return PROJECT_IMAGE_DIR . '/' . $projectId;
}

function projectImagePath(int $projectId, string $variant): string {
    return projectImageDir($projectId) . '/' . $variant . '.jpg';
}

/** What the form shows: each size, whether it exists, and a cache-busting stamp. */
function projectImageInfo(int $projectId): array {
    // A size added after this image was uploaded (Pinterest, say) is cut from
    // the stored original here, once, so it appears without a re-upload.
    if (projectImageUnavailable() === '' && glob(projectImageDir($projectId) . '/original.*')) {
        foreach (array_keys(PROJECT_IMAGE_VARIANTS) as $key) {
            if (!is_file(projectImagePath($projectId, $key))) projectImageEnsureVariant($projectId, $key);
        }
    }
    $variants = [];
    $any = false;
    foreach (PROJECT_IMAGE_VARIANTS as $key => $v) {
        $path   = projectImagePath($projectId, $key);
        $exists = is_file($path);
        $any    = $any || $exists;
        $variants[$key] = [
            'width'     => $v['w'],
            'height'    => $v['h'],
            'label'     => $v['label'],
            'usedOn'    => $v['usedOn'],
            'exists'    => $exists,
            'updatedAt' => $exists ? filemtime($path) : null,
        ];
    }
    return ['projectId' => $projectId, 'hasImage' => $any, 'variants' => $variants];
}

/** Whether GD can do this work here, and if not, why. '' when it can. */
function projectImageUnavailable(): string {
    if (!function_exists('imagecreatetruecolor')) {
        return 'The PHP GD extension is not enabled on this server, so images cannot be resized.';
    }
    return '';
}

/**
 * Save an uploaded file as the project's image.
 *
 * $onlyVariant null  → a new master image: every size is regenerated from it.
 * $onlyVariant 'x'   → a hand-made crop for that one size only; the others and
 *                      the stored original are left alone.
 *
 * Returns '' on success or a message fit to show on the form.
 */
function projectImageSave(int $projectId, string $tmpFile, ?string $onlyVariant = null): string {
    if (($why = projectImageUnavailable()) !== '') return $why;
    if ($onlyVariant !== null && !isset(PROJECT_IMAGE_VARIANTS[$onlyVariant])) return 'Unknown image size.';

    $size = @filesize($tmpFile);
    if (!$size) return 'The upload was empty.';
    if ($size > PROJECT_IMAGE_MAX_BYTES) return 'That image is larger than ' . (PROJECT_IMAGE_MAX_BYTES / 1024 / 1024) . ' MB.';

    $info = @getimagesize($tmpFile);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($types[$info[2]])) return 'That file is not a supported image (use JPG, PNG, WEBP or GIF).';
    if ($info[0] * $info[1] > PROJECT_IMAGE_MAX_PIXELS) return 'That image is too large to process — please export it under 5000 × 8000 pixels.';

    // Decoding + one working canvas per size is the heavy part.
    @ini_set('memory_limit', '512M');

    $src = projectImageLoad($tmpFile, $info[2]);
    if (!$src) return 'Could not read that image.';

    $dir = projectImageDir($projectId);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        imagedestroy($src);
        return 'Could not create the image folder (check uploads/ permissions on the server).';
    }
    // Belt to the root .htaccess's braces: the folder is gitignored, so this
    // file is written here rather than shipped.
    if (!is_file(PROJECT_IMAGE_DIR . '/.htaccess')) {
        @file_put_contents(PROJECT_IMAGE_DIR . '/.htaccess', "Require all denied\n");
    }

    $targets = $onlyVariant !== null ? [$onlyVariant => PROJECT_IMAGE_VARIANTS[$onlyVariant]] : PROJECT_IMAGE_VARIANTS;
    foreach ($targets as $key => $v) {
        $out = projectImageCover($src, $v['w'], $v['h'], $v['focusY'] ?? PROJECT_IMAGE_FOCUS_Y);
        $ok  = imagejpeg($out, projectImagePath($projectId, $key) . '.tmp', PROJECT_IMAGE_QUALITY);
        imagedestroy($out);
        if (!$ok || !@rename(projectImagePath($projectId, $key) . '.tmp', projectImagePath($projectId, $key))) {
            imagedestroy($src);
            @unlink(projectImagePath($projectId, $key) . '.tmp');
            return 'Could not write the ' . $v['label'] . ' image (check uploads/ permissions on the server).';
        }
    }
    imagedestroy($src);

    @unlink($dir . '/' . PROJECT_IMAGE_REMOVED);

    if ($onlyVariant === null) {
        foreach (glob($dir . '/original.*') ?: [] as $old) @unlink($old);
        @copy($tmpFile, $dir . '/original.' . $types[$info[2]]);
    }
    return '';
}

/**
 * Path to one size of the project's image, cutting it from the stored original
 * first when it is missing — which is every image uploaded before that size was
 * added to PROJECT_IMAGE_VARIANTS. null when there is no image to cut from (or
 * the cut failed). A hand-made crop already on disk is never replaced.
 */
function projectImageEnsureVariant(int $projectId, string $variant): ?string {
    if (!isset(PROJECT_IMAGE_VARIANTS[$variant])) return null;
    $path = projectImagePath($projectId, $variant);
    if (is_file($path)) return $path;

    $original = (glob(projectImageDir($projectId) . '/original.*') ?: [])[0] ?? null;
    if ($original === null) return null;
    return projectImageSave($projectId, $original, $variant) === '' && is_file($path) ? $path : null;
}

/**
 * Remove the project's image and every size of it. Leaves a small "removed"
 * marker, which is what tells lib/landing-image.php the image was taken away on
 * purpose (not lost with the folder), until the landing page has dropped it too.
 */
function projectImageDelete(int $projectId): void {
    $dir   = projectImageDir($projectId);
    $files = glob($dir . '/*') ?: [];
    foreach ($files as $f) @unlink($f);
    if ($files) @file_put_contents($dir . '/' . PROJECT_IMAGE_REMOVED, date('c'));
}

/** Load an image into a truecolor canvas, upright, on white (JPEG has no alpha). */
function projectImageLoad(string $file, int $type) {
    switch ($type) {
        case IMAGETYPE_JPEG: $img = @imagecreatefromjpeg($file); break;
        case IMAGETYPE_PNG:  $img = @imagecreatefrompng($file);  break;
        case IMAGETYPE_WEBP: $img = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false; break;
        case IMAGETYPE_GIF:  $img = @imagecreatefromgif($file);  break;
        default: $img = false;
    }
    if (!$img) return null;

    // Phone photos are stored sideways with an EXIF note saying so.
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file);
        $turn = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($turn) {
            $rotated = imagerotate($img, $turn, 0);
            if ($rotated) { imagedestroy($img); $img = $rotated; }
        }
    }

    // Flatten any transparency onto white.
    $w = imagesx($img); $h = imagesy($img);
    $flat = imagecreatetruecolor($w, $h);
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
    imagecopy($flat, $img, 0, 0, 0, 0, $w, $h);
    imagedestroy($img);
    return $flat;
}

/** Scale to cover $w x $h, then crop — centred across, $focusY down. */
function projectImageCover($src, int $w, int $h, float $focusY) {
    $sw = imagesx($src); $sh = imagesy($src);
    $scale = max($w / $sw, $h / $sh);
    $cw = (int)round($w / $scale);   // the part of the source that is kept
    $ch = (int)round($h / $scale);
    $sx = (int)round(($sw - $cw) / 2);
    $sy = (int)round(($sh - $ch) * max(0.0, min(1.0, $focusY)));

    $out = imagecreatetruecolor($w, $h);
    imagecopyresampled($out, $src, 0, 0, $sx, $sy, $w, $h, $cw, $ch);
    return $out;
}

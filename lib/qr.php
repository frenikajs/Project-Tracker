<?php
declare(strict_types=1);

/**
 * Minimal QR Code encoder + PNG writer.
 *
 * A VERBATIM COPY of includes/qr.php in the Puzzles app (puzzles.frenikadevon.com).
 * The two apps print QR symbols for the SAME share links — the Puzzles admin
 * from its share dialog, this tracker from the Puzzle Vault panel — and a
 * symbol has to scan to the identical URL whichever one produced it. Copied
 * rather than shared because the apps are separate deployments on separate
 * hosts with no common include path; if that file changes, replace this one.
 *
 * Self-contained on purpose: neither app has a package manager or a CDN, and
 * GD is not guaranteed on the host, so both the symbol and the image file are
 * built here from scratch. The only requirement is zlib (`gzcompress`), which
 * PHP ships with by default.
 *
 * Scope: byte mode, versions 1–6, EC levels L and M. That is up to 134 bytes
 * of payload — far more than any share URL this app produces. Anything longer
 * throws, rather than silently emitting a symbol that can't hold the data.
 *
 * Everything here is deterministic: the same text always produces the same
 * matrix, so the output can be regression-tested (see the round-trip reader in
 * the developer notes for CLAUDE.md).
 */

/** Error-correction level bit values used inside the format information. */
const QR_EC_BITS = ['L' => 1, 'M' => 0];

/**
 * Block structure per version/EC level: total codewords in the symbol, the
 * number of EC codewords per block, and the data codewords in each block.
 *
 * blocks => [[blockCount, dataCodewordsPerBlock], …]
 */
function qr_block_spec(int $version, string $ec): ?array
{
    static $table = [
        1 => [
            'L' => ['ecPerBlock' => 7,  'blocks' => [[1, 19]]],
            'M' => ['ecPerBlock' => 10, 'blocks' => [[1, 16]]],
        ],
        2 => [
            'L' => ['ecPerBlock' => 10, 'blocks' => [[1, 34]]],
            'M' => ['ecPerBlock' => 16, 'blocks' => [[1, 28]]],
        ],
        3 => [
            'L' => ['ecPerBlock' => 15, 'blocks' => [[1, 55]]],
            'M' => ['ecPerBlock' => 26, 'blocks' => [[1, 44]]],
        ],
        4 => [
            'L' => ['ecPerBlock' => 20, 'blocks' => [[1, 80]]],
            'M' => ['ecPerBlock' => 18, 'blocks' => [[2, 32]]],
        ],
        5 => [
            'L' => ['ecPerBlock' => 26, 'blocks' => [[1, 108]]],
            'M' => ['ecPerBlock' => 24, 'blocks' => [[2, 43]]],
        ],
        6 => [
            'L' => ['ecPerBlock' => 18, 'blocks' => [[2, 68]]],
            'M' => ['ecPerBlock' => 16, 'blocks' => [[4, 27]]],
        ],
    ];

    return $table[$version][$ec] ?? null;
}

/** Total data codewords available at a version/EC level. */
function qr_data_capacity(int $version, string $ec): int
{
    $spec = qr_block_spec($version, $ec);
    if ($spec === null) {
        return 0;
    }
    $total = 0;
    foreach ($spec['blocks'] as [$count, $dataLen]) {
        $total += $count * $dataLen;
    }
    return $total;
}

/**
 * Byte-mode payload capacity: the data codewords minus the 4-bit mode
 * indicator and the 8-bit character count (12 bits = 1.5 codewords, rounded
 * up to 2 because the payload itself is whole bytes).
 */
function qr_byte_capacity(int $version, string $ec): int
{
    $data = qr_data_capacity($version, $ec);
    return $data > 0 ? $data - 2 : 0;
}

/** The module count along one edge of the symbol. */
function qr_size(int $version): int
{
    return 17 + 4 * $version;
}

/* =====================================================================
   GF(256) arithmetic + Reed-Solomon
   ===================================================================== */

/** Exponent/log tables for GF(256) with primitive polynomial 0x11D. */
function qr_gf_tables(): array
{
    static $exp = null;
    static $log = null;

    if ($exp === null) {
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i]  = $x;
            $log[$x]  = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        // Mirror the table so exponents can be added without wrapping by hand.
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
    }

    return [$exp, $log];
}

function qr_gf_mul(int $a, int $b): int
{
    if ($a === 0 || $b === 0) {
        return 0;
    }
    [$exp, $log] = qr_gf_tables();
    return $exp[$log[$a] + $log[$b]];
}

/** Reed-Solomon generator polynomial of the given degree (highest term first). */
function qr_rs_generator(int $degree): array
{
    [$exp] = qr_gf_tables();

    $g = [1];
    for ($i = 0; $i < $degree; $i++) {
        $next = array_fill(0, count($g) + 1, 0);
        foreach ($g as $j => $coef) {
            $next[$j]     ^= $coef;                          // × x
            $next[$j + 1] ^= qr_gf_mul($coef, $exp[$i]);     // × α^i
        }
        $g = $next;
    }

    return $g;
}

/** The EC codewords for one block of data codewords. */
function qr_rs_ec(array $data, int $ecLen): array
{
    $gen = qr_rs_generator($ecLen);
    $res = array_merge($data, array_fill(0, $ecLen, 0));

    $dataLen = count($data);
    for ($i = 0; $i < $dataLen; $i++) {
        $factor = $res[$i];
        if ($factor === 0) {
            continue;
        }
        for ($j = 0; $j <= $ecLen; $j++) {
            $res[$i + $j] ^= qr_gf_mul($gen[$j], $factor);
        }
    }

    return array_slice($res, $dataLen, $ecLen);
}

/* =====================================================================
   Bit stream → interleaved codewords
   ===================================================================== */

/**
 * Build the full codeword sequence (data + EC, interleaved) for a payload.
 */
function qr_codewords(string $text, int $version, string $ec): array
{
    $spec     = qr_block_spec($version, $ec);
    $capacity = qr_data_capacity($version, $ec);
    $len      = strlen($text);

    // ---- bit stream: mode (0100) + 8-bit length + payload ----
    $bits = '0100' . str_pad(decbin($len), 8, '0', STR_PAD_LEFT);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
    }

    // Terminator: up to four zero bits, truncated if the symbol is full.
    $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
    // Pad to a whole codeword.
    if (strlen($bits) % 8 !== 0) {
        $bits .= str_repeat('0', 8 - strlen($bits) % 8);
    }

    $data = [];
    foreach (str_split($bits, 8) as $byte) {
        $data[] = bindec($byte);
    }
    // Fill the remaining codewords with the specified alternating pad bytes.
    $pad = [0xEC, 0x11];
    for ($i = 0; count($data) < $capacity; $i++) {
        $data[] = $pad[$i % 2];
    }

    // ---- split into blocks, compute EC for each ----
    $dataBlocks = [];
    $ecBlocks   = [];
    $offset     = 0;
    foreach ($spec['blocks'] as [$count, $dataLen]) {
        for ($b = 0; $b < $count; $b++) {
            $block        = array_slice($data, $offset, $dataLen);
            $offset      += $dataLen;
            $dataBlocks[] = $block;
            $ecBlocks[]   = qr_rs_ec($block, $spec['ecPerBlock']);
        }
    }

    // ---- interleave: data column-wise, then EC column-wise ----
    $out = [];
    $maxData = 0;
    foreach ($dataBlocks as $block) {
        $maxData = max($maxData, count($block));
    }
    for ($i = 0; $i < $maxData; $i++) {
        foreach ($dataBlocks as $block) {
            if ($i < count($block)) {
                $out[] = $block[$i];
            }
        }
    }
    for ($i = 0; $i < $spec['ecPerBlock']; $i++) {
        foreach ($ecBlocks as $block) {
            $out[] = $block[$i];
        }
    }

    return $out;
}

/* =====================================================================
   Matrix construction
   ===================================================================== */

/**
 * Lay down the function patterns (finders, separators, timing, alignment,
 * dark module) and mark which modules are reserved.
 *
 * Returns [$modules, $isFunction], both size × size arrays indexed [row][col].
 */
function qr_function_patterns(int $version): array
{
    $size     = qr_size($version);
    $modules  = array_fill(0, $size, array_fill(0, $size, 0));
    $reserved = array_fill(0, $size, array_fill(0, $size, false));

    $set = static function (int $row, int $col, int $dark) use (&$modules, &$reserved, $size): void {
        if ($row < 0 || $col < 0 || $row >= $size || $col >= $size) {
            return;
        }
        $modules[$row][$col]  = $dark;
        $reserved[$row][$col] = true;
    };

    // Finder patterns + their separators, at three corners.
    foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$r0, $c0]) {
        for ($dr = -1; $dr <= 7; $dr++) {
            for ($dc = -1; $dc <= 7; $dc++) {
                $inRing = ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6)
                          && $dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6;
                $inCore = $dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4;
                $set($r0 + $dr, $c0 + $dc, ($inRing || $inCore) ? 1 : 0);
            }
        }
    }

    // Timing patterns along row 6 and column 6.
    for ($i = 8; $i < $size - 8; $i++) {
        $dark = ($i % 2 === 0) ? 1 : 0;
        $set(6, $i, $dark);
        $set($i, 6, $dark);
    }

    // Alignment pattern. For versions 2–6 there is exactly one, at the
    // bottom-right; the other candidate centres collide with the finders.
    if ($version >= 2) {
        $centre = 4 * $version + 10; // v2→18, v3→22, v4→26, v5→30, v6→34
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $dark = (max(abs($dr), abs($dc)) !== 1) ? 1 : 0;
                $set($centre + $dr, $centre + $dc, $dark);
            }
        }
    }

    // Reserve the two format-information strips. Index 6 is skipped in the
    // first copy: those two modules belong to the timing patterns drawn above,
    // and the format bits step over them.
    for ($i = 0; $i <= 8; $i++) {
        if ($i === 6) {
            continue;
        }
        $set(8, $i, 0);
        $set($i, 8, 0);
    }
    for ($i = 0; $i < 8; $i++) {
        $set(8, $size - 1 - $i, 0);
        $set($size - 1 - $i, 8, 0);
    }

    // The always-dark module beside the lower-left format strip.
    $set($size - 8, 8, 1);

    return [$modules, $reserved];
}

/** The 15-bit format information for an EC level + mask. */
function qr_format_bits(string $ec, int $mask): int
{
    $data = (QR_EC_BITS[$ec] << 3) | $mask;
    $rem  = $data;
    for ($i = 0; $i < 10; $i++) {
        $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
    }
    return ((($data << 10) | $rem) ^ 0x5412) & 0x7FFF;
}

/** Write both copies of the format information into the matrix. */
function qr_draw_format(array &$modules, int $size, string $ec, int $mask): void
{
    $bits = qr_format_bits($ec, $mask);
    $bit  = static fn(int $i): int => ($bits >> $i) & 1;

    // First copy, around the top-left finder.
    for ($i = 0; $i <= 5; $i++) {
        $modules[$i][8] = $bit($i);
    }
    $modules[7][8] = $bit(6);
    $modules[8][8] = $bit(7);
    $modules[8][7] = $bit(8);
    for ($i = 9; $i < 15; $i++) {
        $modules[8][14 - $i] = $bit($i);
    }

    // Second copy, split between the top-right and bottom-left finders.
    for ($i = 0; $i < 8; $i++) {
        $modules[8][$size - 1 - $i] = $bit($i);
    }
    for ($i = 8; $i < 15; $i++) {
        $modules[$size - 15 + $i][8] = $bit($i);
    }

    $modules[$size - 8][8] = 1; // always dark
}

/** Place the codeword bits in the zigzag order defined by the spec. */
function qr_draw_codewords(array &$modules, array $reserved, int $size, array $codewords): void
{
    $bitCount = count($codewords) * 8;
    $i = 0;

    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5; // column 6 is the vertical timing pattern
        }
        for ($vert = 0; $vert < $size; $vert++) {
            for ($j = 0; $j < 2; $j++) {
                $col    = $right - $j;
                $upward = ((($right + 1) & 2) === 0);
                $row    = $upward ? $size - 1 - $vert : $vert;

                if (!$reserved[$row][$col] && $i < $bitCount) {
                    $modules[$row][$col] = ($codewords[$i >> 3] >> (7 - ($i & 7))) & 1;
                    $i++;
                }
            }
        }
    }
}

/** True when the given mask inverts the module at (row, col). */
function qr_mask_applies(int $mask, int $row, int $col): bool
{
    switch ($mask) {
        case 0: return ($col + $row) % 2 === 0;
        case 1: return $row % 2 === 0;
        case 2: return $col % 3 === 0;
        case 3: return ($col + $row) % 3 === 0;
        case 4: return (intdiv($col, 3) + intdiv($row, 2)) % 2 === 0;
        case 5: return ($col * $row) % 2 + ($col * $row) % 3 === 0;
        case 6: return (($col * $row) % 2 + ($col * $row) % 3) % 2 === 0;
        default: return ((($col + $row) % 2) + ($col * $row) % 3) % 2 === 0;
    }
}

/** XOR the mask over every non-function module. */
function qr_apply_mask(array &$modules, array $reserved, int $size, int $mask): void
{
    for ($row = 0; $row < $size; $row++) {
        for ($col = 0; $col < $size; $col++) {
            if (!$reserved[$row][$col] && qr_mask_applies($mask, $row, $col)) {
                $modules[$row][$col] ^= 1;
            }
        }
    }
}

/**
 * Score a masked symbol with the four penalty rules. Lower is better.
 *
 * Any mask yields a readable symbol; this only picks the most scannable one,
 * so small deviations from the reference scoring are harmless.
 */
function qr_penalty(array $modules, int $size): int
{
    $score = 0;

    // Rules 1 & 3: runs of five or more, and finder-like sequences.
    $needles = ['10111010000', '00001011101'];
    for ($i = 0; $i < $size; $i++) {
        $row = '';
        $col = '';
        for ($j = 0; $j < $size; $j++) {
            $row .= $modules[$i][$j];
            $col .= $modules[$j][$i];
        }
        foreach ([$row, $col] as $line) {
            // Rule 1
            preg_match_all('/(.)\1{4,}/', $line, $runs);
            foreach ($runs[0] as $run) {
                $score += 3 + (strlen($run) - 5);
            }
            // Rule 3
            foreach ($needles as $needle) {
                $score += 40 * substr_count($line, $needle);
            }
        }
    }

    // Rule 2: 2×2 blocks of one colour.
    for ($row = 0; $row < $size - 1; $row++) {
        for ($col = 0; $col < $size - 1; $col++) {
            $v = $modules[$row][$col];
            if ($v === $modules[$row][$col + 1]
                && $v === $modules[$row + 1][$col]
                && $v === $modules[$row + 1][$col + 1]) {
                $score += 3;
            }
        }
    }

    // Rule 4: how far the dark/light balance strays from 50%.
    $dark = 0;
    foreach ($modules as $row) {
        $dark += array_sum($row);
    }
    $total = $size * $size;
    $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
    $score += max(0, $k) * 10;

    return $score;
}

/**
 * Encode text as a QR symbol.
 *
 * Returns ['matrix' => int[][], 'version' => int, 'ec' => string,
 *          'mask' => int, 'size' => int]. The matrix is [row][col], 1 = dark.
 *
 * @throws RuntimeException when the payload is too long for version 6.
 */
function qr_encode(string $text, string $ec = 'M'): array
{
    $ec = strtoupper($ec) === 'L' ? 'L' : 'M';

    // Smallest version that fits, dropping to level L only if M can't hold it.
    $version = 0;
    foreach ([$ec, 'L'] as $level) {
        for ($v = 1; $v <= 6; $v++) {
            if (strlen($text) <= qr_byte_capacity($v, $level)) {
                $version = $v;
                $ec      = $level;
                break 2;
            }
        }
    }
    if ($version === 0) {
        throw new RuntimeException(
            'Text is too long for a QR code (max ' . qr_byte_capacity(6, 'L') . ' bytes).'
        );
    }

    $size       = qr_size($version);
    $codewords  = qr_codewords($text, $version, $ec);
    [$base, $reserved] = qr_function_patterns($version);
    qr_draw_codewords($base, $reserved, $size, $codewords);

    // Try every mask, keep the lowest-penalty one.
    $best = null;
    $bestScore = PHP_INT_MAX;
    $bestMask = 0;
    for ($mask = 0; $mask < 8; $mask++) {
        $candidate = $base;
        qr_apply_mask($candidate, $reserved, $size, $mask);
        qr_draw_format($candidate, $size, $ec, $mask);

        $score = qr_penalty($candidate, $size);
        if ($score < $bestScore) {
            $bestScore = $score;
            $best      = $candidate;
            $bestMask  = $mask;
        }
    }

    return [
        'matrix'  => $best,
        'version' => $version,
        'ec'      => $ec,
        'mask'    => $bestMask,
        'size'    => $size,
    ];
}

/* =====================================================================
   PNG output (no GD — the chunks are assembled by hand)
   ===================================================================== */

/** Wrap a payload in a PNG chunk with its length and CRC. */
function qr_png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/**
 * Render a QR matrix as an 8-bit greyscale PNG.
 *
 * $scale is the pixel size of one module; $quiet is the mandatory light
 * border, in modules (the spec requires at least 4).
 */
function qr_png(array $matrix, int $scale = 12, int $quiet = 4): string
{
    $size  = count($matrix);
    $dim   = ($size + 2 * $quiet) * $scale;
    $white = "\xFF";
    $black = "\x00";

    // One all-light scanline, reused for the quiet zone above and below.
    $blankRow  = "\x00" . str_repeat($white, $dim);
    $quietRows = str_repeat($blankRow, $quiet * $scale);

    $raw = $quietRows;
    foreach ($matrix as $row) {
        $line = str_repeat($white, $quiet * $scale);
        foreach ($row as $module) {
            $line .= str_repeat($module ? $black : $white, $scale);
        }
        $line .= str_repeat($white, $quiet * $scale);
        // Every pixel row of this module row is identical.
        $raw .= str_repeat("\x00" . $line, $scale);
    }
    $raw .= $quietRows;

    $ihdr = pack('NN', $dim, $dim) . pack('CCCCC', 8, 0, 0, 0, 0); // 8-bit greyscale

    return "\x89PNG\r\n\x1a\n"
        . qr_png_chunk('IHDR', $ihdr)
        . qr_png_chunk('IDAT', gzcompress($raw, 9))
        . qr_png_chunk('IEND', '');
}

/**
 * Pick a module scale that lands the finished image near $target pixels —
 * big enough to print sharply, without producing a needlessly huge file.
 */
function qr_scale_for(int $size, int $quiet = 4, int $target = 900): int
{
    $modules = $size + 2 * $quiet;
    return max(4, min(30, (int) round($target / $modules)));
}

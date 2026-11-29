<?php
/**
 * Seasons (date ranges) and holidays (dates) — docs/Registry_Spec.md §4.3.
 *
 * A SEASON is a date range a product is made and marketed for. It is what a
 * project links to: Details.season stores the season's KEY (sql/041). A
 * HOLIDAY is a date (or a short span, like Christmas Advent) inside exactly one
 * season. Projects never link to a holiday directly; a project's holidays are
 * its season's.
 *
 * The `Seasons` table (sql/050) is the list. config/seasons.php stays as the
 * fallback while that table is missing or empty, so the form and the import
 * keep working on a database that hasn't run the migration or the seed.
 *
 * Dates come from a rule unless a SeasonDates / HolidayDates row for that year
 * says otherwise — a hand-entered date always wins. Everything is in
 * America/Chicago calendar days (config/db.php), as plain YYYY-MM-DD strings,
 * so string comparison is date comparison.
 */

require_once __DIR__ . '/../config/seasons.php';
require_once __DIR__ . '/schema.php';

// ── Reading ──────────────────────────────────────────────────────────────────

// True when the Seasons table exists and has rows.
function seasonsTableReady(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $ready = schemaHasTable($pdo, 'Seasons')
              && (int)$pdo->query('SELECT COUNT(*) FROM Seasons')->fetchColumn() > 0;
    } catch (PDOException $e) {
        $ready = false;
    }
    return $ready;
}

// Every season, in sortOrder. From the table when it is ready; otherwise the
// config list, shaped the same way (no rules, so no dates).
function seasonsAll(PDO $pdo, bool $activeOnly = true): array {
    if (seasonsTableReady($pdo)) {
        $sql = 'SELECT * FROM Seasons' . ($activeOnly ? ' WHERE isActive = 1' : '') . ' ORDER BY sortOrder, label';
        return $pdo->query($sql)->fetchAll();
    }
    $out = [];
    $i = 0;
    foreach (SEASONS as $key => $label) {
        $out[] = ['seasonID' => null, 'seasonKey' => $key, 'label' => $label,
                  'rangeRule' => $key === 'anytime' ? 'none' : 'manual',
                  'leadWeeksMin' => 6, 'leadWeeksMax' => 10, 'sortOrder' => $i++ * 5, 'isActive' => 1];
    }
    return $out;
}

// key => label for the form's Season select (active seasons only).
function seasonOptions(PDO $pdo): array {
    $out = [];
    foreach (seasonsAll($pdo) as $s) $out[$s['seasonKey']] = $s['label'];
    return $out;
}

// Every holiday (empty before the table exists).
function holidaysAll(PDO $pdo, bool $activeOnly = true): array {
    try {
        if (!schemaHasTable($pdo, 'Holidays')) return [];
        $sql = 'SELECT h.*, s.seasonKey FROM Holidays h JOIN Seasons s ON s.seasonID = h.seasonID'
             . ($activeOnly ? ' WHERE h.isActive = 1' : '') . ' ORDER BY h.sortOrder, h.name';
        return $pdo->query($sql)->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

// [id => [year => [start, end]]] for one of the two override tables.
function seasonOverrides(PDO $pdo, string $table): array {
    $out = [];
    try {
        if (!schemaHasTable($pdo, $table)) return [];
        $idCol = $table === 'SeasonDates' ? 'seasonID' : 'holidayID';
        foreach ($pdo->query("SELECT $idCol AS id, year, startDate, endDate FROM $table") as $r) {
            $out[(int)$r['id']][(int)$r['year']] = [substr($r['startDate'], 0, 10), $r['endDate'] ? substr($r['endDate'], 0, 10) : null];
        }
    } catch (PDOException $e) {
        return [];
    }
    return $out;
}

// ── Normalising what a form or import sent ───────────────────────────────────

// A submitted season → its key, or null for none / unknown. Accepts the key or
// the label (any case) and — since a project links to a season, never a
// holiday — a HOLIDAY's key or name, which resolves to that holiday's season.
// Falls back on config/seasons.php's normalizeSeason() without the table.
function normalizeSeasonDb(PDO $pdo, ?string $value): ?string {
    $res = seasonResolve($pdo, $value);
    return $res['status'] === 'unknown' || $res['status'] === 'empty' ? null : $res['key'];
}

// How a season name resolves: ['status' => exact|alias|suggest|unknown|empty,
// 'key' => ?string, 'label' => ?string, 'via' => ?string (the holiday, for
// status alias), 'suggestions' => [keys]].
function seasonResolve(PDO $pdo, ?string $value): array {
    $value = trim((string)$value);
    $out = ['status' => 'empty', 'key' => null, 'label' => null, 'via' => null, 'suggestions' => []];
    if ($value === '') return $out;
    $lower = mb_strtolower($value);
    $seasons = seasonsAll($pdo, false);
    foreach ($seasons as $s) {
        if ($lower === mb_strtolower($s['seasonKey']) || $lower === mb_strtolower($s['label'])) {
            return ['status' => 'exact', 'key' => $s['seasonKey'], 'label' => $s['label'], 'via' => null, 'suggestions' => []];
        }
    }
    foreach (holidaysAll($pdo, false) as $h) {
        if ($lower === mb_strtolower($h['holidayKey']) || $lower === mb_strtolower($h['name'])) {
            foreach ($seasons as $s) {
                if ($s['seasonKey'] === $h['seasonKey']) {
                    return ['status' => 'alias', 'key' => $s['seasonKey'], 'label' => $s['label'], 'via' => $h['name'], 'suggestions' => []];
                }
            }
        }
    }
    $mk = seasonMatchKey($value);
    foreach ($seasons as $s) {
        $a = seasonMatchKey($s['seasonKey']);
        $b = seasonMatchKey($s['label']);
        if ($mk === $a || $mk === $b || levenshtein($mk, $b) <= 2 || levenshtein($mk, $a) <= 2) {
            $out['suggestions'][] = $s['seasonKey'];
        }
    }
    $out['status'] = $out['suggestions'] ? 'suggest' : 'unknown';
    return $out;
}

// Lowercase, no apostrophes or punctuation, hyphens/space collapsed.
function seasonMatchKey(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = str_replace(["'", '’', '&'], ['', '', 'and'], $s);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

// ── Date rules ───────────────────────────────────────────────────────────────

// Western (Gregorian) Easter Sunday as YYYY-MM-DD (the anonymous Gregorian
// algorithm; PHP's easter_date() needs the calendar extension, which IONOS
// may not load).
function seasonEasterDate(int $year): string {
    $a = $year % 19;
    $b = intdiv($year, 100);
    $c = $year % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day   = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

// The Nth $weekday (0 = Sunday) of $month in $year; $nth = 5 means the last.
function seasonNthWeekday(int $year, int $month, int $nth, int $weekday): ?string {
    if ($month < 1 || $month > 12 || $weekday < 0 || $weekday > 6 || $nth < 1 || $nth > 5) return null;
    if ($nth === 5) {
        $d = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $d = $d->modify('last day of this month');
        while ((int)$d->format('w') !== $weekday) $d = $d->modify('-1 day');
        return $d->format('Y-m-d');
    }
    $d = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    while ((int)$d->format('w') !== $weekday) $d = $d->modify('+1 day');
    return $d->modify('+' . (7 * ($nth - 1)) . ' days')->format('Y-m-d');
}

function seasonAddDays(string $date, int $days): string {
    return (new DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

function seasonValidDate(int $y, ?int $m, ?int $d): ?string {
    if (!$m || !$d || !checkdate($m, $d, $y)) return null;
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

// A holiday's [start, end, source] for $year, or null when it can't be
// resolved. $byKey = every holiday keyed by holidayKey (for `offset`);
// $overrides = seasonOverrides($pdo, 'HolidayDates'). source is 'manual' or
// 'rule'. end is null for a one-day holiday.
function holidayDatesFor(array $h, int $year, array $byKey, array $overrides, int $depth = 0): ?array {
    $id = (int)($h['holidayID'] ?? 0);
    if ($id && isset($overrides[$id][$year])) {
        [$s, $e] = $overrides[$id][$year];
        return [$s, $e, 'manual'];
    }
    $dur = max(1, (int)($h['durationDays'] ?? 1));
    $start = null;
    switch ($h['dateRule'] ?? 'manual') {
        case 'fixed':
            $start = seasonValidDate($year, (int)$h['ruleMonth'], (int)$h['ruleDay']);
            break;
        case 'nth_weekday':
            $start = seasonNthWeekday($year, (int)$h['ruleMonth'], (int)$h['ruleNth'], (int)$h['ruleWeekday']);
            break;
        case 'easter':
            $start = seasonEasterDate($year);
            break;
        case 'offset':
            $base = $byKey[$h['ruleBaseKey'] ?? ''] ?? null;
            if ($base && $depth < 5) {
                $b = holidayDatesFor($base, $year, $byKey, $overrides, $depth + 1);
                if ($b) $start = seasonAddDays($b[0], (int)($h['ruleOffsetDays'] ?? 0));
            }
            break;
    }
    if ($start === null) return null;
    return [$start, $dur > 1 ? seasonAddDays($start, $dur - 1) : null, 'rule'];
}

// A season's [start, end, source] for the range that STARTS in $year, or null.
// $holidays = this season's holidays; the other arguments as above.
function seasonRangeFor(array $s, int $year, array $holidays, array $byKey, array $hOverrides, array $sOverrides): ?array {
    $id = (int)($s['seasonID'] ?? 0);
    if ($id && isset($sOverrides[$id][$year])) {
        [$a, $b] = $sOverrides[$id][$year];
        return [$a, $b ?: $a, 'manual'];
    }
    switch ($s['rangeRule'] ?? 'manual') {
        case 'fixed':
            $start = seasonValidDate($year, (int)$s['startMonth'], (int)$s['startDay']);
            if (!$start) return null;
            $endYear = ((int)$s['endMonth'] * 100 + (int)$s['endDay']) < ((int)$s['startMonth'] * 100 + (int)$s['startDay'])
                ? $year + 1 : $year;
            $end = seasonValidDate($endYear, (int)$s['endMonth'], (int)$s['endDay']);
            return $end ? [$start, $end, 'rule'] : null;
        case 'around_holidays':
            $first = null;
            $last  = null;
            foreach ($holidays as $h) {
                $d = holidayDatesFor($h, $year, $byKey, $hOverrides);
                if (!$d) return null;   // a holiday it depends on has no date yet
                $end = $d[1] ?? $d[0];
                if ($first === null || $d[0] < $first) $first = $d[0];
                if ($last === null || $end > $last) $last = $end;
            }
            if ($first === null) return null;
            return [seasonAddDays($first, -(int)($s['daysBefore'] ?? 0)),
                    seasonAddDays($last, (int)($s['daysAfter'] ?? 0)), 'rule'];
    }
    return null;   // none / manual without a row
}

// ── The calendar ─────────────────────────────────────────────────────────────

// Every active season for $year, each with its range, its holidays and their
// dates, its peak and its lead window:
// [['seasonID','key','label','rangeRule','range'=>['start','end','source']|null,
//   'source' => rule|manual|missing|none, 'peak' => ?date, 'leadWindow' => ?[from,to],
//   'holidays' => [['holidayID','key','name','dateRule','start','end','dateSource','isPeak','outsideSeason']]], ...]
function seasonCalendar(PDO $pdo, int $year): array {
    $seasons  = seasonsAll($pdo);
    $holidays = holidaysAll($pdo);
    $byKey = [];
    foreach ($holidays as $h) $byKey[$h['holidayKey']] = $h;
    $hOv = seasonOverrides($pdo, 'HolidayDates');
    $sOv = seasonOverrides($pdo, 'SeasonDates');

    $out = [];
    foreach ($seasons as $s) {
        $mine = array_values(array_filter($holidays, fn($h) => $h['seasonKey'] === $s['seasonKey']));
        $range = ($s['rangeRule'] ?? '') === 'none' ? null
               : seasonRangeFor($s, $year, $mine, $byKey, $hOv, $sOv);
        $hs = [];
        $peak = null;
        $latest = null;
        foreach ($mine as $h) {
            $d = holidayDatesFor($h, $year, $byKey, $hOv);
            // A range that crosses New Year (New Year's: Dec 26 - Jan 1) holds
            // the NEXT year's Jan 1, so take whichever year's date falls inside.
            if ($d && $range && ($d[0] < $range[0] || ($d[1] ?? $d[0]) > $range[1])) {
                $next = holidayDatesFor($h, $year + 1, $byKey, $hOv);
                if ($next && $next[0] >= $range[0] && ($next[1] ?? $next[0]) <= $range[1]) $d = $next;
            }
            $row = [
                'holidayID'  => (int)$h['holidayID'],
                'key'        => $h['holidayKey'],
                'name'       => $h['name'],
                'dateRule'   => $h['dateRule'],
                'start'      => $d[0] ?? null,
                'end'        => $d[1] ?? null,
                'dateSource' => $d ? $d[2] : 'missing',
                'isPeak'     => (bool)$h['isPeak'],
                'outsideSeason' => false,
            ];
            if ($d && $range) {
                $hEnd = $d[1] ?? $d[0];
                $row['outsideSeason'] = $d[0] < $range[0] || $hEnd > $range[1];
            }
            if ($d && $row['isPeak'] && $peak === null) $peak = $d[0];
            if ($d && ($latest === null || $d[0] > $latest)) $latest = $d[0];
            $hs[] = $row;
        }
        if ($peak === null) $peak = $latest ?? ($range[0] ?? null);
        $lead = null;
        if ($peak !== null) {
            $lead = [seasonAddDays($peak, -7 * (int)($s['leadWeeksMax'] ?? 10)),
                     seasonAddDays($peak, -7 * (int)($s['leadWeeksMin'] ?? 6))];
        }
        $out[] = [
            'seasonID'   => $s['seasonID'] !== null ? (int)$s['seasonID'] : null,
            'key'        => $s['seasonKey'],
            'label'      => $s['label'],
            'rangeRule'  => $s['rangeRule'] ?? 'manual',
            'range'      => $range ? ['start' => $range[0], 'end' => $range[1], 'source' => $range[2]] : null,
            'source'     => ($s['rangeRule'] ?? '') === 'none' ? 'none' : ($range ? $range[2] : 'missing'),
            'peak'       => ($s['rangeRule'] ?? '') === 'none' ? null : $peak,
            'leadWindow' => ($s['rangeRule'] ?? '') === 'none' ? null : ($lead ? ['from' => $lead[0], 'to' => $lead[1]] : null),
            'holidays'   => $hs,
        ];
    }
    return $out;
}

// One season's current-or-next range for a project form: this year's range if
// it hasn't ended yet, otherwise next year's. Null for an unknown key.
function seasonUpcoming(PDO $pdo, ?string $key, ?string $today = null): ?array {
    if ($key === null || $key === '') return null;
    $today = $today ?? date('Y-m-d');
    $year  = (int)substr($today, 0, 4);
    foreach ([$year - 1, $year, $year + 1] as $y) {
        foreach (seasonCalendar($pdo, $y) as $s) {
            if ($s['key'] !== $key) continue;
            if ($s['source'] === 'none') return $s;
            if ($s['range'] && $s['range']['end'] >= $today) return $s + ['year' => $y];
            if (!$s['range'] && $y === $year) $missing = $s + ['year' => $y];
        }
    }
    return $missing ?? null;
}

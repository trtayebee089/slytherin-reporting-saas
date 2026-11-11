<?php

namespace App\Support\Reporting;

/**
 * Period maths, ported one to one from frontend/shared/utils/period.ts so presets, comparison
 * ranges and week buckets match the UI exactly. Pure UTC calendar arithmetic on Y-m-d strings.
 */
final class Period
{
    private const DAY = 86400;

    /** Team weeks run Thursday → Wednesday */
    private const WEDNESDAY = 3;

    public static function toDayNum(string $date): int
    {
        return intdiv(gmmktime(0, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)), self::DAY);
    }

    public static function fromDayNum(int $n): string
    {
        return gmdate('Y-m-d', $n * self::DAY);
    }

    public static function addDays(string $date, int $days): string
    {
        return self::fromDayNum(self::toDayNum($date) + $days);
    }

    public static function daysBetween(string $from, string $to): int
    {
        return self::toDayNum($to) - self::toDayNum($from);
    }

    /** Inclusive number of days in a range */
    public static function length(DateRange $range): int
    {
        return self::daysBetween($range->from, $range->to) + 1;
    }

    public static function weekday(string $date): int
    {
        return (int) gmdate('w', self::toDayNum($date) * self::DAY);
    }

    /** @return list<string> */
    public static function eachDay(DateRange $range): array
    {
        $out = [];
        $end = self::toDayNum($range->to);
        for ($n = self::toDayNum($range->from); $n <= $end; $n++) {
            $out[] = self::fromDayNum($n);
        }

        return $out;
    }

    /** JS Date.UTC(y, m, d) semantics: month is 0-based and overflows into other years. */
    public static function ymd(int $y, int $m, int $d): string
    {
        return gmdate('Y-m-d', gmmktime(0, 0, 0, $m + 1, $d, $y));
    }

    public static function lastDayOfMonth(int $y, int $m): string
    {
        return self::ymd($y, $m + 1, 0);
    }

    private static function lastWednesday(string $date): string
    {
        $back = (self::weekday($date) - self::WEDNESDAY + 7) % 7;

        return self::addDays($date, -$back);
    }

    /**
     * Resolve a preset (biweek | week | month | quarter | ytd) to concrete dates.
     * `anchor` is the latest complete data day; `offset` steps back whole periods.
     */
    public static function resolve(string $preset, string $anchor, int $offset = 0): DateRange
    {
        $y = (int) substr($anchor, 0, 4);
        $m = (int) substr($anchor, 5, 2) - 1;

        switch ($preset) {
            case 'week':
            case 'biweek':
                $len = $preset === 'biweek' ? 14 : 7;
                $to = self::addDays(self::lastWednesday($anchor), -$offset * $len);

                return new DateRange(self::addDays($to, -($len - 1)), $to);
            case 'month':
                $complete = $anchor === self::lastDayOfMonth($y, $m) ? $m : $m - 1;
                $mm = $complete - $offset;

                return new DateRange(self::ymd($y, $mm, 1), self::lastDayOfMonth($y, $mm));
            case 'quarter':
                $currentQ = intdiv($m, 3);
                $qEnd = self::lastDayOfMonth($y, $currentQ * 3 + 2);
                $complete = $anchor === $qEnd ? $currentQ : $currentQ - 1;
                $startMonth = ($complete - $offset) * 3;

                return new DateRange(self::ymd($y, $startMonth, 1), self::lastDayOfMonth($y, $startMonth + 2));
            default: // ytd
                $year = $y - $offset;
                $to = $offset === 0 ? $anchor : self::ymd($year, $m, (int) substr($anchor, 8, 2));

                return new DateRange(self::ymd($year, 0, 1), $to);
        }
    }

    public static function comparison(DateRange $range, string $compare, string $preset = 'custom'): ?DateRange
    {
        if ($compare === 'none') {
            return null;
        }
        if ($compare === 'previous') {
            $len = self::length($range);
            if ($preset === 'month' || $preset === 'quarter') {
                $months = $preset === 'month' ? 1 : 3;
                $y = (int) substr($range->from, 0, 4);
                $mm = (int) substr($range->from, 5, 2) - 1 - $months;

                return new DateRange(self::ymd($y, $mm, 1), self::lastDayOfMonth($y, $mm + $months - 1));
            }

            return new DateRange(self::addDays($range->from, -$len), self::addDays($range->from, -1));
        }

        return self::lastYear($range, $preset);
    }

    /**
     * The same calendar dates a year earlier (29 Feb → 28 Feb) for every period, as the bi-weekly
     * sheet does. Decided 4 Nov 2026 (was 364 days back for week-based periods). $preset is kept
     * for callers.
     */
    public static function lastYear(DateRange $range, string $preset = 'custom'): DateRange
    {
        $shift = fn (string $d) => preg_replace('/-02-29$/', '-02-28', ((int) substr($d, 0, 4) - 1).substr($d, 4));

        return new DateRange($shift($range->from), $shift($range->to));
    }

    /** Infer the preset that produced a range (the API only receives from/to). */
    public static function inferPreset(DateRange $range): string
    {
        $len = self::length($range);
        $startsMonth = str_ends_with($range->from, '-01');
        $y = (int) substr($range->to, 0, 4);
        $m = (int) substr($range->to, 5, 2) - 1;
        $endsMonth = $range->to === self::lastDayOfMonth($y, $m);

        if ($startsMonth && $endsMonth && $len <= 31) {
            return 'month';
        }
        if ($startsMonth && $endsMonth && $len >= 89 && $len <= 92) {
            return 'quarter';
        }
        if (str_ends_with($range->from, '-01-01')) {
            return 'ytd';
        }
        if (self::weekday($range->from) === 4 && ($len === 7 || $len === 14)) {
            return $len === 7 ? 'week' : 'biweek';
        }

        return 'custom';
    }

    /** Bucket start for a date (weeks start Thursday, matching team weeks). */
    public static function bucketStart(string $date, string $granularity): string
    {
        if ($granularity === 'day') {
            return $date;
        }
        if ($granularity === 'month') {
            return substr($date, 0, 7).'-01';
        }
        $back = (self::weekday($date) - 4 + 7) % 7;

        return self::addDays($date, -$back);
    }

    public static function daysInMonth(string $month): int
    {
        return (int) gmdate('t', gmmktime(0, 0, 0, (int) substr($month, 5, 2), 1, (int) substr($month, 0, 4)));
    }
}

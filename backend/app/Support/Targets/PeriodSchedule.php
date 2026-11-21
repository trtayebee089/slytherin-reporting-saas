<?php

namespace App\Support\Targets;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Splits a calendar month into performance periods. With the default end days [10, 20]:
 * 1–10, 11–20 and 21–end of month, so a 30-day month is 10/10/10, a 31-day month 10/10/11 and
 * February 10/10/8 (or 10/10/9 in a leap year). The final period always ends on the month's
 * last day, so any end days that fit inside 28 days work for every month.
 *
 * Mirrors frontend shared/utils/targets.ts (monthPeriods).
 */
final class PeriodSchedule
{
    /** @return list<int> */
    public static function defaultEndDays(): array
    {
        return array_map('intval', config('targets.period_end_days', [10, 20]));
    }

    /**
     * @param  list<int>  $endDays  last day of every period but the final one, strictly increasing, 1–27
     * @return list<array{number: int, start: string, end: string, days: int}>
     */
    public static function periods(int $year, int $month, ?array $endDays = null): array
    {
        $endDays ??= self::defaultEndDays();
        self::assertValid($endDays);
        $first = CarbonImmutable::create($year, $month, 1);
        $last = (int) $first->daysInMonth;

        $out = [];
        $startDay = 1;
        foreach ([...$endDays, $last] as $i => $endDay) {
            $out[] = [
                'number' => $i + 1,
                'start' => $first->setDay($startDay)->toDateString(),
                'end' => $first->setDay($endDay)->toDateString(),
                'days' => $endDay - $startDay + 1,
            ];
            $startDay = $endDay + 1;
        }

        return $out;
    }

    /** @param list<int> $endDays */
    public static function assertValid(array $endDays): void
    {
        $prev = 0;
        foreach ($endDays as $d) {
            if (! is_int($d) || $d <= $prev || $d > 27) {
                throw new InvalidArgumentException('Period end days must be increasing whole days between 1 and 27.');
            }
            $prev = $d;
        }
        if (count($endDays) < 1 || count($endDays) > 5) {
            throw new InvalidArgumentException('A month has between 2 and 6 periods.');
        }
    }

    public static function daysInMonth(int $year, int $month): int
    {
        return (int) CarbonImmutable::create($year, $month, 1)->daysInMonth;
    }

    /** "2026-11" → [2026, 11] */
    public static function parseMonth(string $ym): array
    {
        [$y, $m] = array_map('intval', explode('-', $ym));

        return [$y, $m];
    }

    public static function monthKey(int $year, int $month): string
    {
        return sprintf('%04d-%02d', $year, $month);
    }

    /** Whole days from $from to $to inclusive (0 when $to is before $from) */
    public static function daysBetween(string $from, string $to): int
    {
        if ($to < $from) {
            return 0;
        }

        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
    }
}

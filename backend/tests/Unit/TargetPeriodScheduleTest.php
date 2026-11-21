<?php

namespace Tests\Unit;

use App\Support\Targets\PeriodSchedule;
use InvalidArgumentException;
use Tests\TestCase;

/** Parity with frontend shared/utils/targets.ts (monthPeriods): same inputs, same outputs. */
class TargetPeriodScheduleTest extends TestCase
{
    private function shape(int $y, int $m, ?array $ends = null): array
    {
        return array_map(fn ($p) => [$p['start'], $p['end'], $p['days']], PeriodSchedule::periods($y, $m, $ends));
    }

    public function test_30_day_month_is_10_10_10(): void
    {
        $this->assertSame([
            ['2026-11-01', '2026-11-10', 10],
            ['2026-11-11', '2026-11-20', 10],
            ['2026-11-21', '2026-11-30', 10],
        ], $this->shape(2026, 11));
    }

    public function test_31_day_month_is_10_10_11(): void
    {
        $this->assertSame([
            ['2026-12-01', '2026-12-10', 10],
            ['2026-12-11', '2026-12-20', 10],
            ['2026-12-21', '2026-12-31', 11],
        ], $this->shape(2026, 12));
    }

    public function test_february_adjusts_the_last_period(): void
    {
        // 28 days (2026) and 29 days (leap year 2028)
        $this->assertSame(['2026-02-21', '2026-02-28', 8], $this->shape(2026, 2)[2]);
        $this->assertSame(['2028-02-21', '2028-02-29', 9], $this->shape(2028, 2)[2]);
        $this->assertSame(28, array_sum(array_column(PeriodSchedule::periods(2026, 2), 'days')));
        $this->assertSame(29, array_sum(array_column(PeriodSchedule::periods(2028, 2), 'days')));
    }

    public function test_periods_are_contiguous_for_every_month_length(): void
    {
        foreach ([[2026, 2], [2028, 2], [2026, 4], [2026, 1]] as [$y, $m]) {
            $periods = PeriodSchedule::periods($y, $m);
            $this->assertCount(3, $periods);
            $this->assertSame(sprintf('%04d-%02d-01', $y, $m), $periods[0]['start']);
            $this->assertSame(PeriodSchedule::daysInMonth($y, $m), array_sum(array_column($periods, 'days')));
            foreach ([1, 2] as $i) {
                $this->assertSame(
                    date('Y-m-d', strtotime($periods[$i - 1]['end'].' +1 day')),
                    $periods[$i]['start'],
                );
            }
        }
    }

    public function test_boundaries_are_configurable(): void
    {
        $this->assertSame([
            ['2026-11-01', '2026-11-07', 7],
            ['2026-11-08', '2026-11-14', 7],
            ['2026-11-15', '2026-11-21', 7],
            ['2026-11-22', '2026-11-30', 9],
        ], $this->shape(2026, 11, [7, 14, 21]));

        config(['targets.period_end_days' => [15]]);
        $this->assertSame([['2026-11-01', '2026-11-15', 15], ['2026-11-16', '2026-11-30', 15]], $this->shape(2026, 11));
    }

    public function test_invalid_boundaries_are_rejected(): void
    {
        foreach ([[20, 10], [10, 10], [0, 10], [10, 28], []] as $bad) {
            try {
                PeriodSchedule::periods(2026, 11, $bad);
                $this->fail('Accepted '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_days_between(): void
    {
        $this->assertSame(10, PeriodSchedule::daysBetween('2026-11-01', '2026-11-10'));
        $this->assertSame(1, PeriodSchedule::daysBetween('2026-11-01', '2026-11-01'));
        $this->assertSame(0, PeriodSchedule::daysBetween('2026-11-02', '2026-11-01'));
        $this->assertSame(2, PeriodSchedule::daysBetween('2026-02-28', '2026-03-01'));
    }
}

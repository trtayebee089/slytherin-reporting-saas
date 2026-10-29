<?php

namespace Tests\Unit;

use App\Support\Reporting\DateRange;
use App\Support\Reporting\Period;
use PHPUnit\Framework\TestCase;

/** Parity with frontend/shared/utils/period.ts (same inputs, same outputs). */
class PeriodTest extends TestCase
{
    public function test_presets_anchor_on_the_last_complete_period(): void
    {
        // 2026-10-25 is a Sunday; the last Wednesday is 2026-10-21
        $this->assertEquals(new DateRange('2026-10-08', '2026-10-21'), Period::resolve('biweek', '2026-10-25'));
        $this->assertEquals(new DateRange('2026-09-24', '2026-10-07'), Period::resolve('biweek', '2026-10-25', 1));
        $this->assertEquals(new DateRange('2026-10-15', '2026-10-21'), Period::resolve('week', '2026-10-25'));
        $this->assertEquals(new DateRange('2026-09-01', '2026-09-30'), Period::resolve('month', '2026-10-25'));
        $this->assertEquals(new DateRange('2026-10-01', '2026-10-31'), Period::resolve('month', '2026-10-31'));
        $this->assertEquals(new DateRange('2025-12-01', '2025-12-31'), Period::resolve('month', '2026-01-15'));
        $this->assertEquals(new DateRange('2026-07-01', '2026-09-30'), Period::resolve('quarter', '2026-10-25'));
        $this->assertEquals(new DateRange('2026-01-01', '2026-10-25'), Period::resolve('ytd', '2026-10-25'));
    }

    public function test_comparison_ranges(): void
    {
        $r = new DateRange('2026-10-08', '2026-10-21');
        $this->assertEquals(new DateRange('2026-09-24', '2026-10-07'), Period::comparison($r, 'previous', 'biweek'));
        $this->assertEquals(new DateRange('2025-10-09', '2025-10-22'), Period::comparison($r, 'last_year', 'biweek'));
        $this->assertNull(Period::comparison($r, 'none'));

        $m = new DateRange('2026-03-01', '2026-03-31');
        $this->assertEquals(new DateRange('2026-02-01', '2026-02-28'), Period::comparison($m, 'previous', 'month'));
        $this->assertEquals(new DateRange('2023-02-28', '2023-02-28'), Period::lastYear(new DateRange('2024-02-29', '2024-02-29'), 'month'));
    }

    public function test_infer_preset_and_buckets(): void
    {
        $this->assertSame('biweek', Period::inferPreset(new DateRange('2026-10-08', '2026-10-21')));
        $this->assertSame('week', Period::inferPreset(new DateRange('2026-10-15', '2026-10-21')));
        $this->assertSame('month', Period::inferPreset(new DateRange('2026-02-01', '2026-02-28')));
        $this->assertSame('quarter', Period::inferPreset(new DateRange('2026-07-01', '2026-09-30')));
        $this->assertSame('ytd', Period::inferPreset(new DateRange('2026-01-01', '2026-10-25')));
        $this->assertSame('custom', Period::inferPreset(new DateRange('2026-10-02', '2026-10-09')));

        $this->assertSame('2026-10-15', Period::bucketStart('2026-10-21', 'week')); // Thu
        $this->assertSame('2026-10-01', Period::bucketStart('2026-10-21', 'month'));
        $this->assertCount(14, Period::eachDay(new DateRange('2026-10-08', '2026-10-21')));
        $this->assertSame(31, Period::daysInMonth('2026-10'));
    }
}

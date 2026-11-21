<?php

namespace App\Support\Targets;

/**
 * Target pacing math (pure functions; no database). Mirrors frontend shared/utils/targets.ts.
 *
 * Additive metrics (sales, units, orders, ad spend, ad sales, net profit):
 *   achievement            = actual to date / target
 *   remaining              = max(target − actual to date, 0)
 *   required daily         = remaining / remaining days
 *   current daily average  = actual to date / elapsed days
 *   projected final        = current daily average × total days
 *   projected achievement  = projected final / target
 *   expected to date       = target × elapsed days / total days
 *   variance               = actual to date − expected to date
 * Achievements are fractions (1.2 = 120 %).
 *
 * Ratios (ACOS = ad spend ÷ ad sales, TACoS = ad spend ÷ sales) are always recomputed from their
 * summed numerator and denominator, never summed or averaged per day. Their projection is the
 * ratio to date (a run rate does not change a ratio); "required ratio" is the ratio the rest of
 * the period must run at for the whole period to land on the target, assuming the denominator
 * keeps its current daily pace.
 *
 * Elapsed days count only days with complete data (see TargetPerformanceService::asOf), never
 * future days.
 */
final class Pacing
{
    /** Calendar has not reached the period yet */
    public const UPCOMING = 'upcoming';

    /** The period has started on the calendar but no day of it has data yet */
    public const AWAITING_DATA = 'awaiting_data';

    public const IN_PROGRESS = 'in_progress';

    public const COMPLETED = 'completed';

    /** Period state from its length, the days with data and whether the calendar reached it */
    public static function state(int $days, int $elapsed, bool $started): string
    {
        if ($elapsed >= $days) {
            return self::COMPLETED;
        }
        if ($elapsed > 0) {
            return self::IN_PROGRESS;
        }

        return $started ? self::AWAITING_DATA : self::UPCOMING;
    }

    /**
     * @param  'higher'|'budget'  $direction
     * @param  float|null  $expectedToDate  override for months made of periods with uneven targets
     * @return array<string, mixed> MetricPerformance
     */
    public static function additive(string $direction, ?float $target, float $actual, int $days, int $elapsed, string $state, ?float $expectedToDate = null): array
    {
        $elapsed = max(0, min($elapsed, $days));
        $remainingDays = $days - $elapsed;
        $currentDaily = $elapsed > 0 ? $actual / $elapsed : null;
        $projected = $currentDaily !== null ? $currentDaily * $days : null;

        $out = [
            'target' => $target,
            'actual' => $actual,
            'achievement' => null,
            'remaining' => null,
            'requiredDaily' => null,
            'currentDaily' => $currentDaily,
            'projected' => $projected,
            'projectedAchievement' => null,
            'expectedToDate' => null,
            'variance' => null,
            'status' => 'no_target',
        ];
        if ($target === null) {
            return $out;
        }

        $remaining = max($target - $actual, 0.0);
        $expected = $expectedToDate ?? ($days > 0 ? $target * $elapsed / $days : 0.0);
        $out['remaining'] = $remaining;
        $out['requiredDaily'] = $remainingDays > 0 ? $remaining / $remainingDays : null;
        $out['expectedToDate'] = $expected;
        $out['variance'] = $actual - $expected;
        if ($target > 0) {
            $out['achievement'] = $actual / $target;
            $out['projectedAchievement'] = $projected !== null ? $projected / $target : null;
        }
        $out['status'] = self::additiveStatus($direction, $target, $actual, $projected, $state);

        return $out;
    }

    private static function additiveStatus(string $direction, float $target, float $actual, ?float $projected, string $state): string
    {
        if ($state === self::UPCOMING) {
            return 'not_started';
        }
        if ($state === self::AWAITING_DATA || $projected === null) {
            return 'awaiting_data';
        }
        $t = config('targets.thresholds');
        $done = $state === self::COMPLETED;
        $value = $done ? $actual : $projected;

        if ($direction === 'budget') {
            if ($target <= 0) {
                return $actual <= 0 ? ($done ? 'achieved' : 'on_track') : 'at_risk';
            }
            $deviation = abs($value / $target - 1);
            if ($deviation <= $t['budget_on_track']) {
                return $done ? 'achieved' : 'on_track';
            }

            return $deviation <= $t['budget_behind'] ? 'behind' : 'at_risk';
        }

        // Higher is better. A zero or negative target (a planned loss) has no meaningful
        // percentage, so it is simply met or missed.
        if ($target <= 0) {
            if ($done) {
                return $actual >= $target ? 'achieved' : 'at_risk';
            }

            return $value >= $target ? 'on_track' : 'at_risk';
        }
        if ($done || $actual >= $target) {
            $a = $actual / $target;

            return $a >= 1 ? 'achieved' : ($a >= $t['behind'] ? 'behind' : 'at_risk');
        }
        $p = $value / $target;

        return match (true) {
            $p >= $t['ahead'] => 'ahead',
            $p >= $t['on_track'] => 'on_track',
            $p >= $t['behind'] => 'behind',
            default => 'at_risk',
        };
    }

    /**
     * Ratio where lower is better (ACOS, TACoS).
     *
     * @return array<string, mixed> MetricPerformance
     */
    public static function ratio(?float $target, float $numerator, float $denominator, int $days, int $elapsed, string $state): array
    {
        $elapsed = max(0, min($elapsed, $days));
        $remainingDays = $days - $elapsed;
        $actual = $denominator > 0 ? $numerator / $denominator : null;

        $required = null;
        if ($target !== null) {
            if ($elapsed === 0) {
                $required = $target;
            } elseif ($remainingDays > 0 && $denominator > 0) {
                $finalDenominator = $denominator / $elapsed * $days;
                $required = max(($target * $finalDenominator - $numerator) / ($finalDenominator - $denominator), 0.0);
            }
        }

        return [
            'target' => $target,
            'actual' => $actual,
            'achievement' => null,
            'remaining' => null,
            'requiredDaily' => null,
            'requiredRatio' => $required,
            'currentDaily' => null,
            'projected' => $elapsed > 0 ? $actual : null,
            'projectedAchievement' => null,
            'expectedToDate' => null,
            'variance' => $target !== null && $actual !== null ? $actual - $target : null,
            'numerator' => $numerator,
            'denominator' => $denominator,
            'status' => $target === null ? 'no_target' : self::ratioStatus($target, $actual, $numerator, $state),
        ];
    }

    private static function ratioStatus(float $target, ?float $actual, float $numerator, string $state): string
    {
        if ($state === self::UPCOMING) {
            return 'not_started';
        }
        if ($state === self::AWAITING_DATA) {
            return 'awaiting_data';
        }
        $done = $state === self::COMPLETED;
        if ($actual === null) {
            // No denominator: spending without sales is over any target; no activity meets it
            return $numerator > 0 ? 'at_risk' : ($done ? 'achieved' : 'on_track');
        }
        $t = config('targets.thresholds');
        if ($done) {
            return $actual <= $target ? 'achieved' : ($actual <= $target * $t['ratio_behind'] ? 'behind' : 'at_risk');
        }

        return match (true) {
            $actual <= $target * $t['ratio_ahead'] => 'ahead',
            $actual <= $target => 'on_track',
            $actual <= $target * $t['ratio_behind'] => 'behind',
            default => 'at_risk',
        };
    }

    /**
     * Monthly target of a ratio from its period targets: weighted by the denominator's period
     * targets when every period has one (so 30 % ACOS on $10k ad sales and 20 % on $30k is
     * 22.5 %), otherwise weighted by period length. Null unless every period has a target.
     *
     * @param  list<float|null>  $ratioTargets
     * @param  list<float|null>  $denominatorTargets
     * @param  list<int>  $days
     */
    public static function monthlyRatioTarget(array $ratioTargets, array $denominatorTargets, array $days): ?float
    {
        if (in_array(null, $ratioTargets, true)) {
            return null;
        }
        $weights = ! in_array(null, $denominatorTargets, true) && array_sum($denominatorTargets) > 0
            ? $denominatorTargets
            : $days;
        $total = array_sum($weights);
        if ($total <= 0) {
            return null;
        }
        $sum = 0.0;
        foreach ($ratioTargets as $i => $t) {
            $sum += $t * $weights[$i];
        }

        return $sum / $total;
    }

    /**
     * Monthly target of an additive metric: the sum of its period targets, or null unless every
     * period has one (a partial plan has no meaningful monthly total).
     *
     * @param  list<float|null>  $periodTargets
     */
    public static function monthlySum(array $periodTargets): ?float
    {
        return in_array(null, $periodTargets, true) ? null : (float) array_sum($periodTargets);
    }

    /** Overall status of a set of metrics: the sales status when sales has a target, else the worst one */
    public static function overall(array $metrics): string
    {
        $byKey = [];
        foreach ($metrics as $m) {
            $byKey[$m['metric']] = $m['status'];
        }
        if (isset($byKey['sales']) && $byKey['sales'] !== 'no_target') {
            return $byKey['sales'];
        }
        $rank = ['at_risk' => 0, 'behind' => 1, 'on_track' => 2, 'ahead' => 3, 'achieved' => 4, 'awaiting_data' => 5, 'not_started' => 6, 'no_target' => 7];
        $worst = 'no_target';
        foreach ($byKey as $s) {
            if (($rank[$s] ?? 7) < $rank[$worst]) {
                $worst = $s;
            }
        }

        return $worst;
    }
}

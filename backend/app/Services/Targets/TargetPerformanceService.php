<?php

namespace App\Services\Targets;

use App\Enums\TargetMetric;
use App\Models\Client;
use App\Models\TargetPlan;
use App\Models\User;
use App\Support\Reporting\DataFreshness;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\Scope;
use App\Support\Targets\Pacing;
use App\Support\Targets\PeriodSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Target vs actual for a month and its periods. Actuals are read live from the reporting facts
 * through MetricsRepository (the same aggregation rules as every report: imported marketplace
 * totals when the client has them, otherwise per-ASIN facts, never both; USD roll-up for several
 * marketplaces), so a new import shows up on the next request.
 */
class TargetPerformanceService
{
    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly DataFreshness $freshness,
        private readonly TargetPlanService $plans,
    ) {}

    /** Reporting scope of a marketplace filter: every marketplace of the client for ALL */
    public function scope(Client $client, string $marketplace): Scope
    {
        $mps = $marketplace === 'ALL' ? $client->marketplaceCodes() : [$marketplace];

        return new Scope($client->id, $mps, null, count($mps) > 1);
    }

    /**
     * The last day that counts as elapsed: yesterday in the client's reporting timezone (today
     * is still in progress), or the last day with data when imports lag behind. Null when the
     * scope has no data at all.
     */
    public function asOf(Client $client, string $marketplace): ?string
    {
        $through = $this->dataThrough($client, $marketplace);
        if ($through === null) {
            return null;
        }

        return min($through, $this->yesterday($client));
    }

    public function dataThrough(Client $client, string $marketplace): ?string
    {
        $mps = $this->scope($client, $marketplace)->marketplaces;
        $dates = array_intersect_key($this->freshness->byMarketplace($client), array_flip($mps));

        return $dates ? min($dates) : null;
    }

    private function yesterday(Client $client): string
    {
        return CarbonImmutable::now($client->timezone ?: 'UTC')->subDay()->toDateString();
    }

    /** When the facts of this scope last changed (import, re-import or sync) */
    public function lastUpdatedAt(Client $client, string $marketplace): ?string
    {
        $mps = $this->scope($client, $marketplace)->marketplaces;
        if (! $mps) {
            return null;
        }
        [$table, $column] = $this->metrics->hasImported($client->id)
            ? ['marketplace_daily_metrics', 'market']
            : ['daily_product_metrics', 'marketplace'];
        $at = DB::table($table)->where('client_id', $client->id)->whereIn($column, $mps)->max('updated_at');

        return $at ? CarbonImmutable::parse($at, 'UTC')->toIso8601ZuluString() : null;
    }

    /** @return array<string, mixed> TargetPerformanceResponse */
    public function performance(Client $client, User $user, string $marketplace, int $year, int $month, bool $withDaily = true): array
    {
        $visible = TargetMetric::visibleTo($user);
        $plan = $this->plans->find($client, $marketplace, $year, $month);
        $periods = $plan
            ? $plan->periods->map(fn ($p) => [
                'number' => $p->period_number,
                'start' => $p->start_date->toDateString(),
                'end' => $p->end_date->toDateString(),
                'days' => PeriodSchedule::daysBetween($p->start_date->toDateString(), $p->end_date->toDateString()),
            ])->values()->all()
            : PeriodSchedule::periods($year, $month);
        $targets = $this->targetMap($plan);

        $monthStart = $periods[0]['start'];
        $monthEnd = $periods[count($periods) - 1]['end'];
        $monthDays = PeriodSchedule::daysBetween($monthStart, $monthEnd);
        $asOf = $this->asOf($client, $marketplace);
        $yesterday = $this->yesterday($client);
        $scope = $this->scope($client, $marketplace);
        $currency = TargetPlanService::currencyFor($client, $marketplace);

        // One query for every day of the month that has elapsed
        $lastDay = $asOf !== null ? min($asOf, $monthEnd) : null;
        $daily = $lastDay !== null && $lastDay >= $monthStart
            ? $this->metrics->byDay($scope, new DateRange($monthStart, $lastDay))
            : [];

        $periodOut = [];
        $monthElapsed = 0;
        $periodTargets = [];
        foreach ($periods as $p) {
            $elapsed = $lastDay !== null ? PeriodSchedule::daysBetween($p['start'], min($p['end'], $lastDay)) : 0;
            $monthElapsed += $elapsed;
            $state = Pacing::state($p['days'], $elapsed, $yesterday >= $p['start']);
            $facts = $this->sumFacts($daily, $p['start'], min($p['end'], $lastDay ?? $p['start']), $elapsed > 0);
            $metrics = [];
            foreach ($visible as $metric) {
                $target = $targets[$p['number']][$metric->value] ?? null;
                $periodTargets[$metric->value][] = $target;
                $metrics[] = $this->metric($metric, $target, $facts, $p['days'], $elapsed, $state);
            }
            $periodOut[] = [
                'period' => $p,
                'state' => $state,
                'elapsedDays' => $elapsed,
                'remainingDays' => $p['days'] - $elapsed,
                'status' => Pacing::overall($metrics),
                'metrics' => $metrics,
            ];
        }

        // Month: totals of the elapsed days; targets from the periods
        $monthState = Pacing::state($monthDays, $monthElapsed, $yesterday >= $monthStart);
        $monthFacts = $this->sumFacts($daily, $monthStart, $lastDay ?? $monthStart, $monthElapsed > 0);
        $monthMetrics = [];
        foreach ($visible as $metric) {
            $list = $periodTargets[$metric->value];
            if ($metric->isRatio()) {
                [, $den] = $metric->ratioParts();
                $target = Pacing::monthlyRatioTarget($list, $periodTargets[$den->value] ?? array_fill(0, count($list), null), array_column($periods, 'days'));
                $monthMetrics[] = $this->metric($metric, $target, $monthFacts, $monthDays, $monthElapsed, $monthState);

                continue;
            }
            $target = Pacing::monthlySum($list);
            // Expected to date follows each period's own target, so uneven periods pace correctly
            $expected = null;
            if ($target !== null) {
                $expected = 0.0;
                foreach ($periodOut as $i => $po) {
                    $expected += $list[$i] * $po['elapsedDays'] / max(1, $po['period']['days']);
                }
            }
            $monthMetrics[] = $this->metric($metric, $target, $monthFacts, $monthDays, $monthElapsed, $monthState, $expected);
        }

        $out = [
            'marketplace' => $marketplace,
            'month' => PeriodSchedule::monthKey($year, $month),
            'currency' => $currency,
            'currencyMismatch' => $plan !== null && $plan->currency !== $currency,
            'asOf' => $asOf,
            'today' => CarbonImmutable::now($client->timezone ?: 'UTC')->toDateString(),
            'timezone' => $client->timezone ?: 'UTC',
            'dataThrough' => $this->dataThrough($client, $marketplace),
            'lastUpdatedAt' => $this->lastUpdatedAt($client, $marketplace),
            'metrics' => array_map(fn (TargetMetric $m) => $m->definition(), $visible),
            'plan' => $plan ? TargetPlanService::serialize($plan, array_map(fn ($m) => $m->value, $visible)) : null,
            'summary' => [
                'days' => $monthDays,
                'elapsedDays' => $monthElapsed,
                'remainingDays' => $monthDays - $monthElapsed,
                'state' => $monthState,
                'status' => Pacing::overall($monthMetrics),
                'metrics' => $monthMetrics,
            ],
            'periods' => $periodOut,
        ];
        if ($withDaily) {
            $out['daily'] = $this->dailyRows($daily, $monthStart, $lastDay, $visible);
        }

        return $out;
    }

    /**
     * Sales and net profit target vs actual for every planned month of a year.
     *
     * @return array<string, mixed> TargetSummaryResponse
     */
    public function summary(Client $client, User $user, string $marketplace, int $year): array
    {
        $months = TargetPlan::query()->where('client_id', $client->id)->where('marketplace', $marketplace)
            ->where('year', $year)->orderBy('month')->pluck('month')->all();
        $rows = [];
        foreach ($months as $m) {
            $perf = $this->performance($client, $user, $marketplace, $year, (int) $m, false);
            $pick = fn (string $key) => collect($perf['summary']['metrics'])->firstWhere('metric', $key);
            $rows[] = [
                'month' => $perf['month'],
                'planId' => $perf['plan']['id'] ?? null,
                'state' => $perf['summary']['state'],
                'status' => $perf['summary']['status'],
                'sales' => $pick('sales'),
                'netProfit' => $pick('netProfit'),
            ];
        }

        return [
            'marketplace' => $marketplace,
            'year' => $year,
            'currency' => TargetPlanService::currencyFor($client, $marketplace),
            'months' => $rows,
        ];
    }

    /** @return array<int, array<string, float>> period number => metric => target */
    private function targetMap(?TargetPlan $plan): array
    {
        if (! $plan) {
            return [];
        }
        $numbers = $plan->periods->pluck('period_number', 'id');
        $out = [];
        foreach ($plan->values as $v) {
            $out[(int) $numbers[$v->target_period_id]][$v->metric] = (float) $v->value;
        }

        return $out;
    }

    /** @param array<string, array<string, float>> $daily */
    private function sumFacts(array $daily, string $from, string $to, bool $any): array
    {
        $sum = Facts::empty();
        if (! $any) {
            return $sum;
        }
        foreach ($daily as $date => $f) {
            if ($date >= $from && $date <= $to) {
                $sum = Facts::add($sum, $f);
            }
        }

        return $sum;
    }

    /** @return array<string, mixed> MetricPerformance */
    private function metric(TargetMetric $metric, ?float $target, array $facts, int $days, int $elapsed, string $state, ?float $expected = null): array
    {
        if ($metric->isRatio()) {
            [$num, $den] = $metric->ratioParts();
            $r = Pacing::ratio($target, $num->fromFacts($facts), $den->fromFacts($facts), $days, $elapsed, $state);

            return ['metric' => $metric->value] + $this->round($r, 4);
        }
        $r = Pacing::additive($metric->direction(), $target, $metric->fromFacts($facts), $days, $elapsed, $state, $expected);

        return ['metric' => $metric->value] + $this->round($r, 2);
    }

    /** Money and counts to 2 decimals (daily averages can be fractional), ratios and achievements to 4 */
    private function round(array $r, int $valueDecimals): array
    {
        foreach ($r as $k => $v) {
            if (is_float($v) || is_int($v)) {
                $decimals = in_array($k, ['achievement', 'projectedAchievement'], true) ? 4 : $valueDecimals;
                $r[$k] = round((float) $v, $decimals);
            }
        }

        return $r;
    }

    /**
     * One row per elapsed day of the month (days without data are 0 with hasData false). Ratio
     * metrics are not listed per day: charts derive them from cumulative ad spend, ad sales and
     * sales, as the totals do.
     *
     * @param  list<TargetMetric>  $visible
     * @return list<array<string, mixed>>
     */
    private function dailyRows(array $daily, string $from, ?string $to, array $visible): array
    {
        if ($to === null || $to < $from) {
            return [];
        }
        $rows = [];
        foreach (Period::eachDay(new DateRange($from, $to)) as $d) {
            $f = $daily[$d] ?? null;
            $row = ['date' => $d, 'hasData' => $f !== null];
            foreach ($visible as $m) {
                if (! $m->isRatio()) {
                    $row[$m->value] = round($f ? $m->fromFacts($f) : 0.0, 2);
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }
}

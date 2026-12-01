<?php

namespace App\Services\Targets;

use App\Models\Client;
use App\Models\TargetParentSetting;
use App\Models\TargetParentValue;
use App\Models\TargetPlan;
use App\Models\User;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Targets\PeriodSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Parent forecasts the way the team's sheet makes them: for each period, a base times
 * (1 + growth). The base is the same period last year, the days right before the month (scaled
 * to each period's length), or a monthly sales / PPC amount typed in for new products. Sales
 * growth applies to sales, units, promo, refunds, Amazon fees, COGS and sessions; PPC growth to
 * ad spend. A typed-in amount gets its units and costs from the account's ratios last year.
 */
class TargetForecastService
{
    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly TargetPerformanceService $tracker,
        private readonly TargetPlanService $plans,
        private readonly TargetBreakdownService $breakdown,
    ) {}

    /** @return array<string, mixed> TargetForecastResponse */
    public function editor(Client $client, string $marketplace, int $year, int $month): array
    {
        $plan = $this->plans->find($client, $marketplace, $year, $month);
        $periods = $this->periods($plan, $year, $month);
        $bases = $this->bases($client, $marketplace, $periods, $year, $month);
        $scope = $this->tracker->scope($client, $marketplace);

        $settings = $plan ? TargetParentSetting::query()->with('updater:id,name')->where('target_plan_id', $plan->id)->get()->keyBy('parent_asin') : collect();
        $current = [];
        $sources = [];
        if ($plan) {
            foreach (TargetParentValue::query()->where('target_plan_id', $plan->id)->get() as $v) {
                $current[$v->parent_asin][$v->metric] = ($current[$v->parent_asin][$v->metric] ?? 0) + (float) $v->value;
                $sources[$v->parent_asin] = $v->source;
            }
        }

        $keys = $this->breakdown->onlyActive($client, array_values(array_unique(array_map('strval', [
            ...$this->breakdown->catalogParents($client, $scope->marketplaces),
            ...array_keys($bases['ly']),
            ...array_keys($bases['previous']),
            ...array_keys($current),
        ]))));
        $info = $this->breakdown->parentInfo($client, $keys, $scope->marketplaces);

        $rows = [];
        foreach ($keys as $key) {
            $s = $settings[$key] ?? null;
            $rows[] = ($info[$key] ?? ['asin' => $key, 'title' => $key, 'imageUrl' => null, 'stock' => null, 'childCount' => 0]) + [
                'key' => $key,
                'base' => [
                    'ly' => $this->monthSummary($bases['ly'][$key] ?? []),
                    'previous' => $this->monthSummary($bases['previous'][$key] ?? []),
                ],
                'setting' => $s ? [
                    'base' => $s->base,
                    'salesGrowth' => (float) $s->sales_growth,
                    'adGrowth' => (float) $s->ad_growth,
                    'manualSales' => $s->manual_sales !== null ? (float) $s->manual_sales : null,
                    'manualAdSpend' => $s->manual_ad_spend !== null ? (float) $s->manual_ad_spend : null,
                    'updatedBy' => $s->updater?->name,
                    'updatedAt' => $s->updated_at?->toIso8601ZuluString(),
                ] : null,
                'forecast' => isset($current[$key]) ? [
                    'sales' => round($current[$key]['sales'] ?? 0, 2),
                    'units' => round($current[$key]['units'] ?? 0),
                    'adSpend' => round($current[$key]['adSpend'] ?? 0, 2),
                ] : null,
                'source' => $s ? 'growth' : ($sources[$key] ?? null),
            ];
        }
        // Biggest last year first, then by name
        usort($rows, fn ($a, $b) => ([$b['base']['ly']['sales'], $b['base']['previous']['sales']] <=> [$a['base']['ly']['sales'], $a['base']['previous']['sales']])
            ?: strcasecmp($a['title'], $b['title']));

        return [
            'month' => PeriodSchedule::monthKey($year, $month),
            'marketplace' => $marketplace,
            'currency' => TargetPlanService::currencyFor($client, $marketplace),
            'planId' => $plan?->id,
            'periods' => $periods,
            'previousRange' => $bases['previousRange'],
            'lyRange' => $bases['lyRange'],
            'parents' => $rows,
        ];
    }

    /**
     * Save settings for some parents and recompute their forecasts. base = none removes the
     * parent's forecast. Creates the month's plan when there is none yet.
     *
     * @param  list<array{parent: string, base: string, salesGrowth?: float|null, adGrowth?: float|null, manualSales?: float|null, manualAdSpend?: float|null}>  $rows
     */
    public function save(Client $client, User $user, string $marketplace, int $year, int $month, array $rows): void
    {
        $plan = $this->plans->find($client, $marketplace, $year, $month);
        if (! $plan) {
            $this->plans->create($client, $user, ['marketplace' => $marketplace, 'month' => PeriodSchedule::monthKey($year, $month)]);
            $plan = $this->plans->find($client, $marketplace, $year, $month);
        }
        $periods = $this->periods($plan, $year, $month);
        $bases = $this->bases($client, $marketplace, $periods, $year, $month);
        $ratios = $this->accountRatios($client, $marketplace, $year, $month);
        $monthDays = array_sum(array_column($periods, 'days'));

        DB::transaction(function () use ($plan, $user, $rows, $periods, $bases, $ratios, $monthDays) {
            $now = now();
            foreach ($rows as $r) {
                $parent = (string) $r['parent'];
                TargetParentValue::query()->where('target_plan_id', $plan->id)->where('parent_asin', $parent)->delete();
                if ($r['base'] === 'none') {
                    TargetParentSetting::query()->where('target_plan_id', $plan->id)->where('parent_asin', $parent)->delete();

                    continue;
                }
                $g = (float) ($r['salesGrowth'] ?? 0);
                $ga = (float) ($r['adGrowth'] ?? 0);
                TargetParentSetting::query()->updateOrCreate(
                    ['target_plan_id' => $plan->id, 'parent_asin' => $parent],
                    [
                        'base' => $r['base'], 'sales_growth' => $g, 'ad_growth' => $ga,
                        'manual_sales' => $r['base'] === 'manual' ? (float) ($r['manualSales'] ?? 0) : null,
                        'manual_ad_spend' => $r['base'] === 'manual' ? (float) ($r['manualAdSpend'] ?? 0) : null,
                        'updated_by' => $user->id,
                    ],
                );

                $insert = [];
                foreach ($periods as $p) {
                    $values = $r['base'] === 'manual'
                        ? $this->fromAmounts((float) ($r['manualSales'] ?? 0) * $p['days'] / $monthDays, (float) ($r['manualAdSpend'] ?? 0) * $p['days'] / $monthDays, $ratios)
                        : self::grow($bases[$r['base']][$parent][$p['number']] ?? Facts::empty(), $g, $ga);
                    foreach ($values as $metric => $value) {
                        $insert[] = [
                            'target_plan_id' => $plan->id, 'parent_asin' => $parent, 'period_number' => $p['number'], 'metric' => $metric,
                            'value' => round($value, 4), 'source' => 'manual', 'updated_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                }
                TargetParentValue::query()->insert($insert);
            }
            $plan->forceFill(['updated_by' => $user->id])->touch();
        });
    }

    /** @return array<string, float> additive forecast metrics */
    public static function grow(array $f, float $g, float $ga): array
    {
        $k = 1 + $g;

        return [
            'sales' => $f['sales'] * $k,
            'units' => round($f['units'] * $k),
            'promo' => $f['promo'] * $k,
            'refunds' => $f['refunds'] * $k,
            'amazonFees' => ($f['referralFees'] + $f['fbaFees'] + $f['storage']) * $k,
            'cogs' => $f['cogs'] * $k,
            'adSpend' => $f['adSpend'] * (1 + $ga),
            'sessions' => round($f['sessions'] * $k),
        ];
    }

    /** A typed-in amount: units and costs follow the account's ratios last year */
    private function fromAmounts(float $sales, float $ad, array $r): array
    {
        $units = $r['asp'] > 0 ? round($sales / $r['asp']) : 0;

        return [
            'sales' => $sales,
            'units' => $units,
            'promo' => $sales * $r['promo'],
            'refunds' => $sales * $r['refunds'],
            'amazonFees' => $sales * $r['fees'],
            'cogs' => $sales * $r['cogs'],
            'adSpend' => $ad,
            'sessions' => $r['conversion'] > 0 ? round($units / $r['conversion']) : 0,
        ];
    }

    /** @return array{asp: float, promo: float, refunds: float, fees: float, cogs: float, conversion: float} */
    private function accountRatios(Client $client, string $marketplace, int $year, int $month): array
    {
        $from = CarbonImmutable::create($year - 1, $month, 1);
        $f = $this->metrics->totals($this->tracker->scope($client, $marketplace), new DateRange($from->toDateString(), $from->endOfMonth()->toDateString()));
        $s = $f['sales'];
        $per = fn (float $x) => $s > 0 ? $x / $s : 0.0;

        return [
            'asp' => $f['units'] > 0 ? $s / $f['units'] : 0.0,
            'promo' => $per($f['promo']),
            'refunds' => $per($f['refunds']),
            'fees' => $per($f['referralFees'] + $f['fbaFees'] + $f['storage']),
            'cogs' => $per($f['cogs']),
            'conversion' => $f['sessions'] > 0 ? $f['units'] / $f['sessions'] : 0.0,
        ];
    }

    /**
     * Per-ASIN facts by parent and period: last year's same days, and the days right before the
     * month scaled to each period's length.
     *
     * @return array{ly: array<string, array<int, array<string, float>>>, previous: array<string, array<int, array<string, float>>>, lyRange: array{from: string, to: string}, previousRange: array{from: string, to: string}}
     */
    private function bases(Client $client, string $marketplace, array $periods, int $year, int $month): array
    {
        $scope = $this->tracker->scope($client, $marketplace);
        $ly = fn (string $d) => CarbonImmutable::parse($d)->subYearNoOverflow()->toDateString();
        $lyFrom = CarbonImmutable::create($year - 1, $month, 1)->toDateString();
        $lyTo = CarbonImmutable::create($year - 1, $month, 1)->endOfMonth()->toDateString();
        $first = $periods[0];
        $prevFrom = CarbonImmutable::parse($first['start'])->subDays($first['days'])->toDateString();
        $prevTo = CarbonImmutable::parse($first['start'])->subDay()->toDateString();

        $out = ['ly' => [], 'previous' => []];
        $days = [];
        foreach ($this->metrics->byParentAndDay($scope, new DateRange($lyFrom, $lyTo)) as $key => $f) {
            [$parent, $date] = explode('|', $key, 2);
            $days[$parent][substr($date, 0, 10)] = $f;
        }
        $last = $periods[count($periods) - 1]['number'];
        foreach ($days as $parent => $byDate) {
            foreach ($periods as $p) {
                $from = $ly($p['start']);
                $to = $p['number'] === $last ? $lyTo : $ly($p['end']);
                $sum = Facts::empty();
                foreach ($byDate as $d => $f) {
                    if ($d >= $from && $d <= $to) {
                        $sum = Facts::add($sum, $f);
                    }
                }
                $out['ly'][(string) $parent][$p['number']] = $sum;
            }
        }

        $prev = [];
        foreach ($this->metrics->byParentAndDay($scope, new DateRange($prevFrom, $prevTo)) as $key => $f) {
            [$parent] = explode('|', $key, 2);
            $prev[$parent] = Facts::add($prev[$parent] ?? Facts::empty(), $f);
        }
        foreach ($prev as $parent => $f) {
            foreach ($periods as $p) {
                $scale = $p['days'] / $first['days'];
                $out['previous'][(string) $parent][$p['number']] = array_map(fn ($x) => $x * $scale, $f);
            }
        }

        return $out + ['lyRange' => ['from' => $lyFrom, 'to' => $lyTo], 'previousRange' => ['from' => $prevFrom, 'to' => $prevTo]];
    }

    /** @return array{sales: float, units: float, adSpend: float} */
    private function monthSummary(array $byPeriod): array
    {
        $f = Facts::sum($byPeriod);

        return ['sales' => round($f['sales'], 2), 'units' => round($f['units']), 'adSpend' => round($f['adSpend'], 2)];
    }

    /** @return list<array{number: int, start: string, end: string, days: int}> */
    private function periods(?TargetPlan $plan, int $year, int $month): array
    {
        return $plan
            ? $plan->periods->map(fn ($p) => [
                'number' => $p->period_number,
                'start' => $p->start_date->toDateString(),
                'end' => $p->end_date->toDateString(),
                'days' => PeriodSchedule::daysBetween($p->start_date->toDateString(), $p->end_date->toDateString()),
            ])->values()->all()
            : PeriodSchedule::periods($year, $month);
    }
}

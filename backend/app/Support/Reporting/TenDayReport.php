<?php

namespace App\Support\Reporting;

use App\Enums\Marketplace;
use App\Services\Sellerboard\ParentReportService;
use App\Services\Targets\TargetPlanService;
use App\Support\Targets\PeriodSchedule;

/**
 * The 10-day performance report (Overview › Period report, 1 Dec 2026), one block per Amazon
 * marketplace, laid out like the agency's "Overall USA Performance WoW & YoY" sheet:
 *
 *   Previous 10 days · WoW Δ · Prediction · Actual vs forecast · Actual 10 days · YoY Δ · Same period last year
 *
 * - Windows are the Target Planner's performance periods (1–10, 11–20, 21–end of month). The
 *   current period is the one the day after the newest data day falls into, unless the report's
 *   period picker (`tenDay`) asks for another; previous = the period before it; last year = the
 *   same dates a year earlier.
 * - Figures per window: the Sellerboard "Products, group by parent" import for exactly that
 *   marketplace and window when there is one (PPC sales and units still come from the daily
 *   facts, Sellerboard has no ad sales), else the daily facts. Only the client's active parents
 *   count when an active parent list is set.
 * - Prediction: the Target Planner targets of the period where set; every other figure is the
 *   previous period's run rate scaled to the predicted sales (sales-driven costs) or units
 *   (unit-driven costs).
 * - WoW and YoY compare the actual figures once the whole period is loaded, the prediction
 *   until then. Actual vs forecast (actual ÷ prediction) stays empty until then.
 * - Contribution profit = sales − refund cost − advertising − promo − Amazon fees − COGS
 *   (replaces net profit and margin, requested by Roger).
 */
class TenDayReport
{
    /** key, label, format, which direction is good, cost row (shown negative), needs profit.view */
    public const ROWS = [
        ['sales', 'Sales', 'money', 'up', false, false],
        ['units', 'Units', 'number', 'up', false, false],
        ['asp', 'Avg Sales Price', 'money', 'up', false, false],
        ['ppcSales', 'PPC Sales', 'money', 'up', false, false],
        ['ppcUnits', 'PPC Units', 'number', 'up', false, false],
        ['ppcShare', 'PPC Sales %', 'percent', 'down', false, false],
        ['refundCost', 'Refund Cost', 'money', 'down', true, false],
        ['refundUnits', 'Refunds', 'number', 'down', false, false],
        ['refundRate', 'Refund %', 'percent', 'down', false, false],
        ['adSpend', 'Advertising cost', 'money', 'down', true, false],
        ['promo', 'Promo', 'money', 'down', true, true],
        ['amazonFees', 'Amazon Fees', 'money', 'down', true, true],
        ['cogs', 'Cost of Goods', 'money', 'down', true, true],
        ['tacos', 'TACOS', 'percent', 'down', false, false],
        ['sessions', 'Sessions', 'number', 'up', false, false],
        ['conversion', 'Conversion', 'percent', 'up', false, false],
        ['contribution', 'Contribution Profit', 'money', 'up', false, true],
        ['margin', 'Contribution Margin', 'percent', 'up', false, true],
    ];

    /** Additive base figures every row is derived from */
    private const BASE = ['sales', 'units', 'ppcSales', 'ppcUnits', 'refundCost', 'refundUnits', 'adSpend', 'promo', 'amazonFees', 'cogs', 'sessions'];

    /** Scaled with predicted sales; the rest of BASE (but ppc*) scales with predicted units */
    private const SALES_DRIVEN = ['refundCost', 'promo'];

    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly ParentReportService $parents,
        private readonly TargetPlanService $plans,
    ) {}

    /** @return array{previous: DateRange, current: DateRange, lastYear: DateRange} */
    public static function windows(ReportQuery $q): array
    {
        $current = isset($q->raw['tenDay']) ? self::periodOf($q->raw['tenDay']) : self::defaultPeriod($q);

        return [
            'previous' => self::periodOf(Period::addDays($current->from, -1)),
            'current' => $current,
            'lastYear' => Period::lastYear($current),
        ];
    }

    /**
     * The period the day after the newest data day falls into: the one in progress, or the next
     * one when the newest period is complete (as the sheet is prepared at the start of a period).
     * Independent of the page's date filter; earlier periods are picked with `tenDay`.
     */
    public static function defaultPeriod(ReportQuery $q): DateRange
    {
        return self::periodOf(Period::addDays($q->anchor, 1));
    }

    /** The default period and the eight before it, newest first (the report's period picker) */
    public static function options(ReportQuery $q): array
    {
        $out = [self::defaultPeriod($q)];
        while (count($out) < 9) {
            $out[] = self::periodOf(Period::addDays(end($out)->from, -1));
        }

        return array_map(fn (DateRange $r) => $r->toArray(), $out);
    }

    /** The performance period (1–10, 11–20, 21–end by default) a day falls into */
    public static function periodOf(string $date): DateRange
    {
        [$y, $m] = [(int) substr($date, 0, 4), (int) substr($date, 5, 2)];
        foreach (PeriodSchedule::periods($y, $m) as $p) {
            if ($date >= $p['start'] && $date <= $p['end']) {
                return new DateRange($p['start'], $p['end']);
            }
        }

        return new DateRange($date, $date); // unreachable: the periods cover the month
    }

    public function build(ReportQuery $q, bool $withProfit, array $dataThrough): array
    {
        $w = self::windows($q);
        $client = $q->client;
        $first = $this->metrics->firstDate($client->id);

        // Active parents: their products only (a product filter narrows it further)
        $active = $this->parents->activeAsins($client);
        $productIds = $this->parents->activeProductIds($client);
        if ($q->productIds !== null) {
            $productIds = $productIds === null ? $q->productIds : array_values(array_intersect($productIds, $q->productIds));
        }

        $blocks = [];
        foreach ($q->mps as $mp) {
            $through = $dataThrough[$mp] ?? null;
            $get = fn (DateRange $r) => $this->figures($q, $mp, $r, $productIds, $first, $through);
            [$prev, $prevSource] = $get($w['previous']);
            [$cur, $curSource] = $get($w['current']);
            [$ly, $lySource] = $get($w['lastYear']);

            $status = match (true) {
                $curSource === 'sellerboard', $through !== null && $through >= $w['current']->to => 'complete',
                $through !== null && $through >= $w['current']->from => 'partial',
                default => 'pending',
            };
            [$pred, $predSource, $targetContribution] = $this->predict($q, $mp, $w, $prev);

            $rows = [];
            $vals = [
                'previous' => $prev ? self::derive($prev) : null,
                'prediction' => $pred ? self::derive($pred, $targetContribution) : null,
                'actual' => $cur && $status !== 'pending' ? self::derive($cur) : null,
                'lastYear' => $ly ? self::derive($ly) : null,
            ];
            foreach (self::ROWS as [$key, $label, $format, $better, $cost, $needsProfit]) {
                if ($needsProfit && ! $withProfit) {
                    continue; // costs and profit are internal (profit.view)
                }
                $dp = $format === 'percent' ? 4 : 2;
                $v = fn (string $col) => isset($vals[$col][$key]) ? round($vals[$col][$key], $dp) : null;
                $actual = $v('actual');
                $prediction = $v('prediction');
                $useActual = $status === 'complete' && $actual !== null;
                $basis = $useActual ? $actual : $prediction;
                $rows[] = [
                    'key' => $key,
                    'label' => $label,
                    'format' => $format,
                    'better' => $better,
                    'cost' => $cost,
                    'previous' => $v('previous'),
                    'prediction' => $prediction,
                    'actual' => $actual,
                    'lastYear' => $v('lastYear'),
                    'basis' => $basis === null ? null : ($useActual ? 'actual' : 'prediction'),
                    'previousChange' => $basis === null ? null : Calc::change($basis, $v('previous')),
                    'lastYearChange' => $basis === null ? null : Calc::change($basis, $v('lastYear')),
                    // Share of the forecast achieved; empty until the actual period is complete
                    'achievement' => $useActual && $prediction ? round($actual / $prediction, 4) : null,
                ];
            }

            $blocks[] = [
                'marketplace' => $mp,
                'currency' => Marketplace::from($mp)->currency(),
                'status' => $status,
                'dataThrough' => $through,
                'predictionSource' => $predSource,
                'sources' => ['previous' => $prevSource, 'current' => $curSource, 'lastYear' => $lySource],
                'rows' => $rows,
            ];
        }

        return [
            'ranges' => array_map(fn (DateRange $r) => $r->toArray(), $w),
            'options' => self::options($q),
            'activeParents' => count($active),
            'blocks' => $blocks,
        ];
    }

    /**
     * Base figures of one marketplace and window, and where they came from.
     *
     * @param  list<int>|null  $productIds
     * @return array{0: array<string, float|null>|null, 1: 'sellerboard'|'facts'|null}
     */
    private function figures(ReportQuery $q, string $mp, DateRange $range, ?array $productIds, ?string $first, ?string $through): array
    {
        $loaded = $first !== null && $range->from >= $first && $through !== null && $through >= $range->from;
        $facts = null;
        if ($loaded && $productIds !== []) {
            $f = $this->metrics->totals(new Scope($q->client->id, [$mp], $productIds, false), $range);
            $facts = [
                'sales' => $f['sales'], 'units' => $f['units'], 'ppcSales' => $f['adSales'], 'ppcUnits' => $f['adUnits'],
                'refundCost' => $f['refunds'], 'refundUnits' => $f['refundUnits'], 'adSpend' => $f['adSpend'],
                'promo' => $f['promo'], 'amazonFees' => $f['referralFees'] + $f['fbaFees'] + $f['storage'],
                'cogs' => $f['cogs'], 'sessions' => $f['sessions'],
            ];
        }

        // Parent-level Sellerboard data cannot be narrowed to a product filter
        $sb = $q->productIds === null ? $this->parents->totals($q->client, $mp, $range) : null;
        if ($sb !== null) {
            return [[
                'sales' => $sb['sales'], 'units' => $sb['units'],
                'ppcSales' => $facts['ppcSales'] ?? null, 'ppcUnits' => $facts['ppcUnits'] ?? null,
                'refundCost' => $sb['refundCost'], 'refundUnits' => $sb['refundUnits'], 'adSpend' => $sb['adSpend'],
                'promo' => $sb['promo'], 'amazonFees' => $sb['amazonFees'], 'cogs' => $sb['cogs'], 'sessions' => $sb['sessions'],
            ], 'sellerboard'];
        }

        return $facts ? [$facts, 'facts'] : [null, null];
    }

    /**
     * Predicted base figures for the current period.
     *
     * @param  array{previous: DateRange, current: DateRange, lastYear: DateRange}  $w
     * @param  array<string, float|null>|null  $prev
     * @return array{0: array<string, float|null>|null, 1: 'targets'|'run_rate'|null, 2: float|null}
     */
    private function predict(ReportQuery $q, string $mp, array $w, ?array $prev): array
    {
        $t = $this->targets($q, $mp, $w['current']);
        if (! $prev && ! isset($t['sales'])) {
            return [null, null, null];
        }

        // Previous period's run rate, scaled to the current period's length
        $scale = Period::length($w['current']) / max(1, Period::length($w['previous']));
        $base = [];
        foreach (self::BASE as $k) {
            $base[$k] = isset($prev[$k]) ? $prev[$k] * $scale : null;
        }
        $ratio = fn (?float $new, ?float $old) => $new !== null && $old ? $new / $old : 1.0;

        $p = $base;
        $p['sales'] = $t['sales'] ?? $base['sales'];
        $kSales = $ratio($p['sales'], $base['sales']);
        $p['units'] = $t['units'] ?? (isset($base['units']) ? $base['units'] * $kSales : null);
        $kUnits = $ratio($p['units'], $base['units']);
        foreach (['refundUnits', 'amazonFees', 'cogs', 'sessions'] as $k) {
            $p[$k] = isset($base[$k]) ? $base[$k] * $kUnits : null;
        }
        foreach (self::SALES_DRIVEN as $k) {
            $p[$k] = isset($base[$k]) ? $base[$k] * $kSales : null;
        }
        $p['adSpend'] = $t['adSpend']
            ?? (isset($t['tacos'], $p['sales']) ? $t['tacos'] * $p['sales'] : (isset($base['adSpend']) ? $base['adSpend'] * $kSales : null));
        $p['ppcSales'] = $t['adSales']
            ?? (isset($t['acos']) && $t['acos'] > 0 && $p['adSpend'] !== null ? $p['adSpend'] / $t['acos']
                : (isset($base['ppcSales']) ? $base['ppcSales'] * $kSales : null));
        $p['ppcUnits'] = isset($base['ppcUnits']) ? $base['ppcUnits'] * $ratio($p['ppcSales'], $base['ppcSales']) : null;

        return [$p, $t ? 'targets' : 'run_rate', $t['netProfit'] ?? null];
    }

    /** Target Planner targets of exactly this period: metric => value */
    private function targets(ReportQuery $q, string $mp, DateRange $range): array
    {
        $plan = $this->plans->find($q->client, $mp, (int) substr($range->from, 0, 4), (int) substr($range->from, 5, 2));
        $period = $plan?->periods->first(fn ($p) => substr((string) $p->start_date, 0, 10) === $range->from
            && substr((string) $p->end_date, 0, 10) === $range->to);
        if (! $period) {
            return [];
        }

        return $plan->values->where('target_period_id', $period->id)
            ->mapWithKeys(fn ($v) => [$v->metric => (float) $v->value])->all();
    }

    /**
     * Every row's value from the base figures.
     *
     * @param  array<string, float|null>  $b
     * @return array<string, float|null>
     */
    public static function derive(array $b, ?float $contributionOverride = null): array
    {
        $div = fn (?float $n, ?float $d) => $n !== null && $d ? $n / $d : null;
        $sales = $b['sales'] ?? null;
        $contribution = $contributionOverride ?? ($sales === null ? null
            : $sales - ($b['refundCost'] ?? 0) - ($b['adSpend'] ?? 0) - ($b['promo'] ?? 0) - ($b['amazonFees'] ?? 0) - ($b['cogs'] ?? 0));

        return $b + [
            'asp' => $div($sales, $b['units'] ?? null),
            'ppcShare' => $div($b['ppcSales'] ?? null, $sales),
            'refundRate' => $div($b['refundUnits'] ?? null, $b['units'] ?? null),
            'tacos' => $div($b['adSpend'] ?? null, $sales),
            'conversion' => $div($b['units'] ?? null, $b['sessions'] ?? null),
            'contribution' => $contribution,
            'margin' => $div($contribution, $sales),
        ];
    }
}

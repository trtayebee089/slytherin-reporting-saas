<?php

namespace App\Services\Reporting;

use App\Enums\Marketplace;
use App\Enums\Role;
use App\Models\MonthlyGoal;
use App\Models\ReviewDocument;
use App\Services\Collaboration\AlertService;
use App\Support\Reporting\Calc;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\Rates;
use App\Support\Reporting\ReportQuery;
use App\Support\Reporting\Scorecard;
use App\Support\Reporting\ShopifyReport;
use App\Support\Reporting\TenDayReport;

class OverviewService
{
    private const CHECK_KINDS = [
        ['sales_note', 'Sales note'],
        ['tacos_note', 'TACoS note'],
        ['top_movers', 'Top movers'],
        ['risks', 'Risks & asks'],
    ];

    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly AlertService $alerts,
        private readonly Scorecard $scorecard,
        private readonly TenDayReport $tenDay,
    ) {}

    /** GET /overview → OverviewResponse */
    public function overview(ReportQuery $q, bool $withProfit = true): array
    {
        $daily = $this->metrics->byDay($q->scope, $q->current);
        $prevDaily = $q->comparison ? $this->metrics->byDay($q->scope, $q->comparison) : [];
        $lyDaily = $this->metrics->byDay($q->scope, $q->lastYear);
        $cur = Facts::sum($daily);
        $prev = $q->comparison ? Facts::sum($prevDaily) : null;

        $curDays = Period::eachDay($q->current);
        $prevDays = $q->comparison ? Period::eachDay($q->comparison) : [];
        $lyDays = Period::eachDay($q->lastYear);
        $points = [];
        foreach ($curDays as $i => $date) {
            $points[] = [
                'date' => $date,
                'previousDate' => $prevDays[$i] ?? null,
                'lastYearDate' => $lyDays[$i] ?? $date,
                'current' => round($daily[$date]['sales'] ?? 0, 2),
                'previous' => $q->comparison ? round($prevDaily[$prevDays[$i] ?? '']['sales'] ?? 0, 2) : null,
                'lastYear' => round($lyDaily[$lyDays[$i] ?? '']['sales'] ?? 0, 2),
            ];
        }

        return [
            'period' => $q->periodContext(),
            'kpis' => [
                'sales' => Calc::kpi('sales', $cur, $prev, $daily, $q->current),
                'units' => Calc::kpi('units', $cur, $prev, $daily, $q->current, 0),
                'orders' => Calc::kpi('orders', $cur, $prev, $daily, $q->current, 0),
                'tacos' => Calc::kpi('tacos', $cur, $prev, $daily, $q->current, 4),
                'adSalesShare' => Calc::kpi('adShare', $cur, $prev, $daily, $q->current, 4),
                'contributionMargin' => Calc::kpi('contribution', $cur, $prev, $daily, $q->current),
            ],
            'tacosTarget' => $this->tacosTarget($q),
            'daily' => $points,
            'goals' => $this->goalPacing($q),
            'attention' => $this->alerts->open($q->client, $q->mps, 6),
            'checklist' => $this->checklist($q),
            'marketplaces' => $this->marketplaceBreakdown($q),
            'scorecard' => $this->scorecard->build($q, $withProfit),
            // 10-day report (Previous · Prediction · Actual · WoW · YoY · Last year): the Amazon part
            // of Overview › Period report; the Shopify block still comes from the scorecard
            'tenDay' => $this->tenDay->build($q, $withProfit, $this->metrics->dataThroughByMarketplace($q->client->id)),
            'channels' => $this->channels($q, $daily, $lyDaily),
            'periodTrends' => $this->periodTrends($q),
        ];
    }

    /**
     * Daily sales per sales channel, as the bi-weekly sheet charts them: Amazon (the selected
     * marketplaces) and the Shopify store, each with the current period, the previous period and
     * the same dates last year, day by day.
     */
    private function channels(ReportQuery $q, array $daily, array $lyDaily): array
    {
        $prevWindow = Period::comparison($q->current, 'previous', $q->preset) ?? $q->previousOrDefault();
        $prevDaily = $this->metrics->byDay($q->scope, $prevWindow);
        $sales = fn (array $byDay) => array_map(fn ($f) => (float) $f['sales'], $byDay);
        $mpLabel = $q->marketplace === 'ALL' ? 'All marketplaces' : $q->marketplace;
        $out = [[
            'key' => 'amazon',
            'label' => "Amazon ($mpLabel · {$q->currency})",
            'currency' => $q->currency,
            'daily' => $this->dailyPoints($q, $prevWindow, $sales($daily), $sales($prevDaily), $sales($lyDaily)),
        ]];

        if (in_array($q->marketplace, ['ALL', 'US'], true) && $q->productIds === null && ShopifyReport::has($q->client->id)) {
            $id = $q->client->id;
            $out[] = [
                'key' => 'shopify',
                'label' => 'Shopify (US · USD)',
                'currency' => 'USD',
                'daily' => $this->dailyPoints($q, $prevWindow, ShopifyReport::dailySales($id, $q->current),
                    ShopifyReport::dailySales($id, $prevWindow), ShopifyReport::dailySales($id, $q->lastYear)),
            ];
        }

        return $out;
    }

    /** @param  array<string, float>  $cur  sales by date, likewise $prev and $ly */
    private function dailyPoints(ReportQuery $q, DateRange $prevWindow, array $cur, array $prev, array $ly): array
    {
        $prevDays = Period::eachDay($prevWindow);
        $lyDays = Period::eachDay($q->lastYear);
        $points = [];
        foreach (Period::eachDay($q->current) as $i => $date) {
            $pd = $prevDays[$i] ?? null;
            $ld = $lyDays[$i] ?? null;
            $points[] = [
                'date' => $date,
                'previousDate' => $pd,
                'lastYearDate' => $ld,
                'current' => array_key_exists($date, $cur) ? round($cur[$date], 2) : null,
                'previous' => $pd !== null && array_key_exists($pd, $prev) ? round($prev[$pd], 2) : null,
                'lastYear' => $ld !== null && array_key_exists($ld, $ly) ? round($ly[$ld], 2) : null,
            ];
        }

        return $points;
    }

    /**
     * Ads sales % of total sales, PPC CVR (ad orders ÷ clicks) and TACoS for the last five
     * periods of the selected length, each against the same dates a year earlier. A window with
     * no loaded data is null, not 0.
     */
    private function periodTrends(ReportQuery $q, int $count = 5): array
    {
        $windows = [$q->current];
        while (count($windows) < $count) {
            $windows[] = Period::comparison(end($windows), 'previous', $q->preset);
        }
        $first = $this->metrics->firstDate($q->client->id);
        $metrics = function (DateRange $range) use ($q, $first): ?array {
            if ($first === null || $range->to < $first) {
                return null;
            }
            $f = $this->metrics->totals($q->scope, $range);
            if (! $f['sales'] && ! $f['adSpend']) {
                return null;
            }

            return [
                'adShare' => round(Facts::adShare($f), 4),
                'cvr' => round(Scorecard::value('cvr', $f), 4),
                'tacos' => round(Facts::tacos($f), 4),
            ];
        };

        return array_map(fn (DateRange $w) => [
            'current' => $w->toArray(),
            'lastYear' => Period::lastYear($w, $q->preset)->toArray(),
            'values' => $metrics($w),
            'lastYearValues' => $metrics(Period::lastYear($w, $q->preset)),
        ], array_reverse($windows));
    }

    /** TACoS ceiling for the anchor month: the strictest goal in scope, else the configured default */
    private function tacosTarget(ReportQuery $q): float
    {
        $ceiling = MonthlyGoal::query()
            ->where('client_id', $q->client->id)
            ->whereIn('marketplace', $q->mps)
            ->where('month', substr($q->anchor, 0, 7))
            ->min('tacos_ceiling');

        return $ceiling !== null ? (float) $ceiling : (float) config('zonalytics.reporting.tacos_ceiling');
    }

    public function marketplaceBreakdown(ReportQuery $q): array
    {
        $local = $q->scope->local();
        $cur = $this->metrics->byMarketplace($local, $q->current);
        $prev = $this->metrics->byMarketplace($local, $q->comparison);
        $out = [];
        foreach ($q->mps as $mp) {
            $f = $cur[$mp] ?? Facts::empty();
            $p = $prev[$mp] ?? null;
            $out[] = [
                'marketplace' => $mp,
                'currency' => Marketplace::from($mp)->currency(),
                'sales' => round($f['sales'], 2),
                'salesUsd' => round($f['sales'] * Rates::usd($mp), 2),
                'units' => (int) $f['units'],
                'tacos' => round(Facts::tacos($f), 4),
                'margin' => round(Facts::margin($f), 4),
                'salesChange' => $p ? Calc::change($f['sales'], $p['sales']) : null,
                'unitsChange' => $p ? Calc::change($f['units'], $p['units']) : null,
            ];
        }

        return $out;
    }

    /** Month-to-date pacing against the client's monthly goals for the anchor month */
    private function goalPacing(ReportQuery $q): array
    {
        $month = substr($q->anchor, 0, 7);
        $mtd = new DateRange($month.'-01', $q->anchor);
        $elapsed = Period::length($mtd) / Period::daysInMonth($month);
        $goals = MonthlyGoal::query()
            ->where('client_id', $q->client->id)
            ->where('month', $month)
            ->whereIn('marketplace', $q->mps)
            ->get();
        if ($goals->isEmpty()) {
            return [];
        }

        $salesTarget = $goals->sum(fn ($g) => (float) $g->sales_target * ($q->scope->toUsd ? Rates::usd($g->marketplace) : 1));
        $f = $this->metrics->totals($q->scope, $mtd);
        $status = fn (float $pace) => $pace >= 0.98 ? 'on_track' : ($pace >= 0.9 ? 'at_risk' : 'behind');
        $salesPace = $salesTarget ? $f['sales'] / ($salesTarget * $elapsed) : 0;
        $margin = Facts::margin($f);
        // Several marketplaces: the sales-weighted margin target
        $weights = $goals->sum(fn ($g) => (float) $g->sales_target);
        $marginTarget = $weights
            ? $goals->sum(fn ($g) => (float) $g->margin_target * (float) $g->sales_target) / $weights
            : (float) $goals->first()->margin_target;

        return [
            [
                'id' => 'goal_sales',
                'label' => 'Monthly sales',
                'metric' => 'sales',
                'marketplace' => $q->marketplace,
                'month' => $month,
                'target' => round($salesTarget, 2),
                'actual' => round($f['sales'], 2),
                'elapsed' => round($elapsed, 4),
                'pace' => round($salesPace, 4),
                'status' => $status($salesPace),
                'format' => 'money',
            ],
            [
                'id' => 'goal_margin',
                'label' => 'Contribution margin',
                'metric' => 'margin',
                'marketplace' => $q->marketplace,
                'month' => $month,
                'target' => round($marginTarget, 4),
                'actual' => round($margin, 4),
                'elapsed' => round($elapsed, 4),
                'pace' => $marginTarget ? round($margin / $marginTarget, 4) : 0,
                'status' => $status($marginTarget ? $margin / $marginTarget : 0),
                'format' => 'percent',
            ],
        ];
    }

    /**
     * "Ready for Thursday" checklist, derived from the weekly review of the current period:
     * no section or an untouched system draft → missing; edited draft → draft; in review or
     * approved → ready. The four items of a marketplace share its section's state.
     */
    private function checklist(ReportQuery $q): array
    {
        $doc = ReviewDocument::query()
            ->where('client_id', $q->client->id)
            ->where('type', 'weekly')
            ->where('period_from', $q->current->from)
            ->where('period_to', $q->current->to)
            ->with('sections')
            ->first();
        $sections = $doc?->sections->keyBy('marketplace') ?? collect();
        $lead = $q->client->users()->where('role', Role::TeamLead)->orderBy('name')->value('name') ?? 'Unassigned';

        $out = [];
        foreach ($q->mps as $mp) {
            $s = $sections[$mp] ?? null;
            $status = match (true) {
                ! $s => 'missing',
                in_array($s->status, ['in_review', 'approved'], true) => 'ready',
                $s->updated_by_id !== null => 'draft',
                default => 'missing',
            };
            foreach (self::CHECK_KINDS as [$kind, $label]) {
                $out[] = [
                    'id' => "chk_{$mp}_{$kind}",
                    'marketplace' => $mp,
                    'kind' => $kind,
                    'label' => $label,
                    'status' => $status,
                    'owner' => $s && $s->updated_by_id ? $s->updated_by_name : $lead,
                ];
            }
        }

        return $out;
    }
}

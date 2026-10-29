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
    ) {}

    /** GET /overview → OverviewResponse */
    public function overview(ReportQuery $q): array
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
        ];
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

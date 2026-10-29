<?php

namespace App\Services\Reporting;

use App\Models\Product;
use App\Support\Reporting\Calc;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;

class SalesService
{
    public function __construct(private readonly MetricsRepository $metrics) {}

    /** GET /sales → SalesResponse */
    public function sales(ReportQuery $q, string $granularity): array
    {
        $daily = $this->metrics->byDay($q->scope, $q->current);
        $prevDaily = $q->comparison ? $this->metrics->byDay($q->scope, $q->comparison) : [];
        $cur = Facts::sum($daily);
        $prev = $q->comparison ? Facts::sum($prevDaily) : null;

        return [
            'period' => $q->periodContext(),
            'granularity' => $granularity,
            'kpis' => [
                'sales' => Calc::kpi('sales', $cur, $prev, $daily, $q->current),
                'units' => Calc::kpi('units', $cur, $prev, $daily, $q->current, 0),
                'sessions' => Calc::kpi('sessions', $cur, $prev, $daily, $q->current, 0),
                'conversionRate' => Calc::kpi('conversion', $cur, $prev, $daily, $q->current, 4),
                'buyBoxPct' => Calc::kpi('buyBox', $cur, $prev, $daily, $q->current, 4),
                'averageOrderValue' => Calc::kpi('aov', $cur, $prev, $daily, $q->current),
            ],
            'trend' => $this->trend($daily, Period::eachDay($q->current), $granularity),
            'comparisonTrend' => $q->comparison ? $this->trend($prevDaily, Period::eachDay($q->comparison), $granularity) : [],
        ];
    }

    private function trend(array $daily, array $days, string $granularity): array
    {
        $buckets = [];
        foreach ($days as $d) {
            $k = Period::bucketStart($d, $granularity);
            $buckets[$k] = Facts::add($buckets[$k] ?? Facts::empty(), $daily[$d] ?? Facts::empty());
        }
        $out = [];
        foreach ($buckets as $date => $f) {
            $out[] = [
                'date' => $date,
                'sales' => round($f['sales'], 2),
                'units' => (int) $f['units'],
                'orders' => (int) $f['orders'],
                'sessions' => (int) $f['sessions'],
                'conversionRate' => round(Facts::conversion($f), 4),
                'buyBoxPct' => round(Facts::buyBox($f), 4),
                'averageOrderValue' => round(Facts::aov($f), 2),
            ];
        }

        return $out;
    }

    /** GET /sales/asins → SalesAsinsResponse (parents with nested children, paginated over top level) */
    public function asins(ReportQuery $q): array
    {
        $cur = $this->metrics->byAsin($q->scope, $q->current);
        $prev = $this->metrics->byAsin($q->scope, $q->comparison);
        $has = (bool) $q->comparison;
        $ids = $q->productIds;

        $products = $q->catalog->products->filter(
            fn (Product $p) => ($ids === null || in_array($p->id, $ids, true)) && $q->catalog->listedIn($p, $q->mps)
        );
        $inScope = $products->keyBy('asin');

        $rows = [];
        foreach ($q->catalog->parents as $parent) {
            $children = array_values(array_filter($parent['children'], fn (Product $c) => isset($inScope[$c->asin])));
            if (! $children) {
                continue;
            }
            $f = Facts::sum(array_map(fn ($c) => $cur[$c->asin] ?? Facts::empty(), $children));
            $p = Facts::sum(array_map(fn ($c) => $prev[$c->asin] ?? Facts::empty(), $children));
            $childRows = array_map(fn (Product $c) => $this->row(
                $c->asin,
                ['parentAsin' => $parent['product']->asin, 'title' => $c->title, 'sku' => $c->sku, 'isParent' => false],
                $cur[$c->asin] ?? Facts::empty(),
                $prev[$c->asin] ?? null,
                $has,
            ), $children);
            $rows[] = $this->row(
                $parent['product']->asin,
                ['parentAsin' => null, 'title' => $parent['product']->title, 'sku' => null, 'isParent' => true],
                $f,
                $p,
                $has,
            ) + ['children' => Calc::sortRows($childRows, $q->sort, 'sales')];
        }
        foreach ($products->whereNull('parent_asin') as $p) {
            $rows[] = $this->row(
                $p->asin,
                ['parentAsin' => null, 'title' => $p->title, 'sku' => $p->sku, 'isParent' => false],
                $cur[$p->asin] ?? Facts::empty(),
                $prev[$p->asin] ?? null,
                $has,
            );
        }

        return Calc::paginate(Calc::sortRows($rows, $q->sort, 'sales'), $q->page, $q->pageSize)
            + ['period' => $q->periodContext()];
    }

    private function row(string $asin, array $meta, array $f, ?array $p, bool $has): array
    {
        return ['asin' => $asin] + $meta + [
            'sales' => round($f['sales'], 2),
            'salesChange' => $has ? Calc::change($f['sales'], $p['sales'] ?? 0.0) : null,
            'units' => (int) $f['units'],
            'unitsChange' => $has ? Calc::change($f['units'], $p['units'] ?? 0.0) : null,
            'orders' => (int) $f['orders'],
            'sessions' => (int) $f['sessions'],
            'conversionRate' => round(Facts::conversion($f), 4),
            'buyBoxPct' => round(Facts::buyBox($f), 4),
            'averageOrderValue' => round(Facts::aov($f), 2),
            'adSales' => round($f['adSales'], 2),
            'tacos' => round(Facts::tacos($f), 4),
        ];
    }
}

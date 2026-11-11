<?php

namespace App\Support\Reporting;

use App\Enums\Marketplace;
use Illuminate\Support\Facades\DB;

/**
 * The bi-weekly report grid (one block per marketplace, like the agency's Google Sheet):
 * each metric for the previous period, the current period and the same period last year, with
 * the relative change of the current period against both. Every value is derived from stored
 * facts; nothing is estimated. A window with no loaded data comes back as null, not 0.
 */
class Scorecard
{
    /**
     * key, label, format, which direction is good, and whether it needs profit.view.
     * PPC "units" are ad orders: imported totals and ASIN facts both carry orders, not units.
     */
    public const ROWS = [
        ['sales', 'Total Sales', 'money', 'up', false],
        ['units', 'Sales Units', 'number', 'up', false],
        ['organicSales', 'Organic Sales', 'money', 'up', false],
        ['ppcSales', 'PPC Sales', 'money', 'up', false],
        ['ppcSpend', 'PPC Spend', 'money', 'down', false],
        ['ppcOrders', 'PPC Orders', 'number', 'up', false],
        ['ppcShare', 'PPC Sales %', 'percent', 'down', false],
        ['acos', 'ACOS', 'percent', 'down', false],
        ['tacos', 'TACOS', 'percent', 'down', false],
        ['impressions', 'Impressions', 'number', 'up', false],
        ['clicks', 'Clicks', 'number', 'up', false],
        ['cvr', 'CVR', 'percent', 'up', false],
        ['ctr', 'CTR', 'percent', 'up', false],
        ['cpc', 'CPC', 'money', 'down', false],
        ['sellerboardProfit', 'Profit (Sellerboard)', 'money', 'up', true],
        ['contribution', 'Contribution Profit', 'money', 'up', true],
        ['margin', 'Contribution Margin', 'percent', 'up', true],
        ['refunds', 'Refund Cost', 'money', 'down', false],
    ];

    public function __construct(private readonly MetricsRepository $metrics) {}

    /** Ad-attributed orders ÷ ad clicks, the sheet's CVR */
    public static function value(string $key, array $f): float
    {
        return match ($key) {
            'organicSales' => $f['sales'] - $f['adSales'],
            'ppcSales' => $f['adSales'],
            'ppcSpend' => $f['adSpend'],
            'ppcOrders' => $f['adOrders'],
            'ppcShare' => Facts::adShare($f),
            'cvr' => $f['clicks'] ? $f['adOrders'] / $f['clicks'] : 0.0,
            default => Facts::get($key, $f),
        };
    }

    /** @return array{ranges: array, blocks: list<array>} */
    public function build(ReportQuery $q, bool $withProfit): array
    {
        // The grid always shows both the previous period and last year, whatever `compare` says
        $prevWindow = Period::comparison($q->current, 'previous', $q->preset) ?? $q->previousOrDefault();
        $lastYear = $this->available($q, $q->lastYear) ? $q->lastYear : null;
        $previous = $this->available($q, $prevWindow) ? $prevWindow : null;

        $local = $q->scope->local();
        $cur = $this->metrics->byMarketplace($local, $q->current);
        $prev = $previous ? $this->metrics->byMarketplace($local, $previous) : [];
        $ly = $lastYear ? $this->metrics->byMarketplace($local, $lastYear) : [];

        $blocks = [];
        if (count($q->mps) > 1) {
            $blocks[] = $this->block('ALL', 'All marketplaces', 'USD',
                $this->metrics->totals($q->scope, $q->current),
                $previous ? $this->metrics->totals($q->scope, $previous) : null,
                $lastYear ? $this->metrics->totals($q->scope, $lastYear) : null,
                $withProfit ? $this->sellerboard($q, $q->mps, [$q->current, $previous, $lastYear], true) : null,
                $withProfit);
        }
        foreach ($q->mps as $mp) {
            $m = Marketplace::from($mp);
            $blocks[] = $this->block($mp, $mp, $m->currency(),
                $cur[$mp] ?? Facts::empty(),
                $previous ? ($prev[$mp] ?? Facts::empty()) : null,
                $lastYear ? ($ly[$mp] ?? Facts::empty()) : null,
                $withProfit ? $this->sellerboard($q, [$mp], [$q->current, $previous, $lastYear], false) : null,
                $withProfit);
        }

        // Shopify (US) store, when loaded: shown for "all marketplaces" or US, never with a product filter
        if (in_array($q->marketplace, ['ALL', 'US'], true) && $q->productIds === null) {
            $shopify = ShopifyReport::block($q->client->id, $q->current, $prevWindow, $q->lastYear, $withProfit);
            if ($shopify) {
                $blocks[] = $shopify;
                // The store may have history the Amazon data does not: label the windows it uses
                $first = ShopifyReport::firstDate($q->client->id);
                $previous ??= $prevWindow->from >= $first ? $prevWindow : null;
                $lastYear ??= $q->lastYear->from >= $first ? $q->lastYear : null;
            }
        }

        return [
            'ranges' => [
                'current' => $q->current->toArray(),
                'previous' => $previous?->toArray(),
                'lastYear' => $lastYear?->toArray(),
            ],
            'blocks' => $blocks,
        ];
    }

    /** A window that starts before the client's first loaded day would compare against nothing */
    private function available(ReportQuery $q, DateRange $range): bool
    {
        $first = $this->metrics->firstDate($q->client->id);

        return $first !== null && $range->from >= $first;
    }

    /** @param  array{0: ?float, 1: ?float, 2: ?float}|null  $sb  Sellerboard profit per window */
    private function block(string $mp, string $label, string $currency, array $cur, ?array $prev, ?array $ly, ?array $sb, bool $withProfit): array
    {
        $rows = [];
        foreach (self::ROWS as [$key, $rowLabel, $format, $better, $needsProfit]) {
            if ($needsProfit && ! $withProfit) {
                continue;
            }
            if ($key === 'sellerboardProfit') {
                [$c, $p, $l] = $sb ?? [null, null, null];
                if ($c === null && $p === null && $l === null) {
                    continue; // no Sellerboard period import matches these windows
                }
            } else {
                $c = self::value($key, $cur);
                $p = $prev ? self::value($key, $prev) : null;
                $l = $ly ? self::value($key, $ly) : null;
            }
            $dp = $format === 'percent' ? 4 : 2;
            $rows[] = [
                'key' => $key,
                'label' => $rowLabel,
                'format' => $format,
                'better' => $better,
                'current' => $c === null ? null : round($c, $dp),
                'previous' => $p === null ? null : round($p, $dp),
                'lastYear' => $l === null ? null : round($l, $dp),
                'previousChange' => $c === null ? null : Calc::change($c, $p),
                'lastYearChange' => $c === null ? null : Calc::change($c, $l),
            ];
        }

        return ['channel' => 'amazon', 'marketplace' => $mp, 'label' => $label, 'currency' => $currency, 'rows' => $rows];
    }

    /**
     * Net profit from Sellerboard period imports whose period is exactly the window (several
     * markets: only when every market has one). Converted from the import currency.
     *
     * @param  list<string>  $mps
     * @param  array<int, DateRange|null>  $ranges
     * @return list<float|null>
     */
    private function sellerboard(ReportQuery $q, array $mps, array $ranges, bool $toUsd): array
    {
        $out = [];
        foreach ($ranges as $range) {
            if (! $range) {
                $out[] = null;

                continue;
            }
            $rows = DB::table('marketplace_period_metrics as s')
                ->join('marketplaces as cr', 'cr.currency', '=', 's.currency')
                ->join('marketplaces as mk', 'mk.code', '=', 's.market')
                ->where('s.client_id', $q->client->id)
                ->whereIn('s.market', $mps)
                ->where('s.period_start', $range->from)
                ->where('s.period_end', $range->to)
                ->orderByRaw("s.source = 'sellerboard' DESC")->orderByDesc('s.id')
                ->selectRaw('s.market, s.net_profit * cr.usd_rate'.($toUsd ? '' : ' / mk.usd_rate').' AS profit')
                ->get()
                ->unique('market');
            $out[] = $rows->count() === count($mps) ? (float) $rows->sum('profit') : null;
        }

        return $out;
    }
}

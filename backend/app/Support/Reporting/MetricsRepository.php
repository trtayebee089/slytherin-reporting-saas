<?php

namespace App\Support\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Aggregates daily_product_metrics in SQL. Sums of DECIMAL columns stay exact in the database;
 * money is converted to USD (marketplaces.usd_rate) only when the scope asks for it.
 */
class MetricsRepository
{
    /** Facts field => SQL expression (before currency conversion) */
    private const COLUMNS = [
        'units' => 'm.units',
        'orders' => 'm.orders',
        'sales' => 'm.sales',
        'sessions' => 'm.sessions',
        'buyBoxWeighted' => 'm.buy_box_pct * m.sessions',
        'adSpend' => 'm.ad_spend',
        'adSales' => 'm.ad_sales',
        'adOrders' => 'm.ad_orders',
        'clicks' => 'm.clicks',
        'impressions' => 'm.impressions',
        'spSpend' => 'm.sp_spend',
        'sbSpend' => 'm.sb_spend',
        'sdSpend' => 'm.sd_spend',
        'spSales' => 'm.sp_sales',
        'sbSales' => 'm.sb_sales',
        'sdSales' => 'm.sd_sales',
        'referralFees' => 'm.referral_fees',
        'fbaFees' => 'm.fba_fees',
        'storage' => 'm.storage_fees',
        'refunds' => 'm.refunds',
        'cogs' => 'm.cogs',
    ];

    /**
     * @param  'none'|'date'|'asin'|'marketplace'|'asin_marketplace'  $by
     * @return array<string, array<string, float>> bucket key => facts ('*' when $by = none)
     */
    public function aggregate(Scope $scope, ?DateRange $range, string $by = 'none'): array
    {
        if (! $range || ! $scope->marketplaces || $scope->productIds === []) {
            return [];
        }

        $selects = [];
        $columns = self::COLUMNS;
        if ($this->hasCosts($scope->clientId)) {
            // Effective-dated manual COGS win; otherwise the COGS the data source reported
            $columns['cogs'] = 'COALESCE(m.units * '.self::costSubquery().', m.cogs)';
        }
        foreach ($columns as $field => $expr) {
            $money = in_array($field, Facts::MONEY, true) && $scope->toUsd;
            $selects[] = sprintf('SUM(%s%s) AS `%s`', $expr, $money ? ' * mk.usd_rate' : '', $field);
        }

        $query = DB::table('daily_product_metrics as m')
            ->where('m.client_id', $scope->clientId)
            ->whereIn('m.marketplace', $scope->marketplaces)
            ->whereBetween('m.date', [$range->from, $range->to]);

        if ($scope->toUsd) {
            $query->join('marketplaces as mk', 'mk.code', '=', 'm.marketplace');
        }
        if ($scope->productIds !== null) {
            $query->whereIn('m.product_id', $scope->productIds);
        }

        $key = match ($by) {
            'none' => "'*'",
            'date' => 'm.date',
            'marketplace' => 'm.marketplace',
            'asin' => 'p.asin',
            'asin_marketplace' => "CONCAT(p.asin, '|', m.marketplace)",
        };
        if (str_contains($key, 'p.asin')) {
            $query->join('products as p', 'p.id', '=', 'm.product_id');
        }

        $query->selectRaw($key.' AS bucket, '.implode(', ', $selects));
        if ($by !== 'none') {
            $query->groupByRaw($key);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $facts = [];
            foreach (Facts::FIELDS as $field) {
                $facts[$field] = (float) ($row->{$field} ?? 0);
            }
            $out[(string) $row->bucket] = $facts;
        }

        return $out;
    }

    /** @var array<int, bool> */
    private array $costsKnown = [];

    private function hasCosts(int $clientId): bool
    {
        return $this->costsKnown[$clientId] ??= DB::table('product_costs')->where('client_id', $clientId)->whereNull('superseded_at')->exists();
    }

    /**
     * Unit cost (in the row's marketplace currency) that applies to a fact row: the latest active
     * marketplace-specific cost effective on that day, else the latest default (USD) cost converted
     * with the marketplace's fixed rate. NULL when no cost is configured.
     */
    public static function costSubquery(): string
    {
        return '(SELECT CASE WHEN pc.marketplace IS NULL THEN pc.unit_cost / mkc.usd_rate ELSE pc.unit_cost END'
            .' FROM product_costs pc JOIN marketplaces mkc ON mkc.code = m.marketplace'
            .' WHERE pc.product_id = m.product_id AND pc.superseded_at IS NULL AND pc.effective_from <= m.date'
            .' AND (pc.marketplace = m.marketplace OR pc.marketplace IS NULL)'
            .' ORDER BY (pc.marketplace IS NULL), pc.effective_from DESC LIMIT 1)';
    }

    /**
     * Where the COGS of sold units comes from: manual effective-dated costs, the source's reported
     * COGS, or nowhere (counted as 0 and listed so the gap is visible).
     *
     * @return array{manualUnits: int, reportedUnits: int, missingUnits: int, missingAsins: list<string>}
     */
    public function cogsCoverage(Scope $scope, ?DateRange $range): array
    {
        $empty = ['manualUnits' => 0, 'reportedUnits' => 0, 'missingUnits' => 0, 'missingAsins' => []];
        if (! $range || ! $scope->marketplaces || $scope->productIds === []) {
            return $empty;
        }
        $cost = $this->hasCosts($scope->clientId) ? self::costSubquery() : 'NULL';
        $rows = DB::table('daily_product_metrics as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.client_id', $scope->clientId)
            ->whereIn('m.marketplace', $scope->marketplaces)
            ->whereBetween('m.date', [$range->from, $range->to])
            ->where('m.units', '>', 0)
            ->when($scope->productIds !== null, fn ($q) => $q->whereIn('m.product_id', $scope->productIds))
            ->groupBy('p.asin')
            ->selectRaw("p.asin, SUM(CASE WHEN $cost IS NOT NULL THEN m.units ELSE 0 END) AS manual_units,"
                ." SUM(CASE WHEN $cost IS NULL AND m.cogs <> 0 THEN m.units ELSE 0 END) AS reported_units,"
                ." SUM(CASE WHEN $cost IS NULL AND m.cogs = 0 THEN m.units ELSE 0 END) AS missing_units")
            ->get();
        foreach ($rows as $r) {
            $empty['manualUnits'] += (int) $r->manual_units;
            $empty['reportedUnits'] += (int) $r->reported_units;
            $empty['missingUnits'] += (int) $r->missing_units;
            if ((int) $r->missing_units > 0) {
                $empty['missingAsins'][] = $r->asin;
            }
        }
        sort($empty['missingAsins']);

        return $empty;
    }

    public function totals(Scope $scope, ?DateRange $range): array
    {
        return $this->aggregate($scope, $range)['*'] ?? Facts::empty();
    }

    public function byDay(Scope $scope, ?DateRange $range): array
    {
        return $this->aggregate($scope, $range, 'date');
    }

    public function byAsin(Scope $scope, ?DateRange $range): array
    {
        return $this->aggregate($scope, $range, 'asin');
    }

    public function byMarketplace(Scope $scope, ?DateRange $range): array
    {
        return $this->aggregate($scope, $range, 'marketplace');
    }

    public function byAsinAndMarketplace(Scope $scope, ?DateRange $range): array
    {
        return $this->aggregate($scope, $range, 'asin_marketplace');
    }

    /** First date with any data for a client (null when nothing is loaded) */
    public function firstDate(int $clientId): ?string
    {
        $d = DB::table('daily_product_metrics')->where('client_id', $clientId)->min('date');

        return $d ? substr((string) $d, 0, 10) : null;
    }

    /** Latest date with data per marketplace for a client */
    public function dataThroughByMarketplace(int $clientId): array
    {
        return DB::table('daily_product_metrics')
            ->where('client_id', $clientId)
            ->groupBy('marketplace')
            ->selectRaw('marketplace, MAX(date) AS through')
            ->pluck('through', 'marketplace')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->all();
    }
}

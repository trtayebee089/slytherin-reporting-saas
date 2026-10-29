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
        foreach (self::COLUMNS as $field => $expr) {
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

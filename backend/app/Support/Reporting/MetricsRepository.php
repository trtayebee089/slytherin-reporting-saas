<?php

namespace App\Support\Reporting;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates daily facts in SQL. Sums of DECIMAL columns stay exact in the database; money is
 * converted to USD (marketplaces.usd_rate) only when the scope asks for it.
 *
 * Two sources:
 * - imported marketplace totals (marketplace_daily_metrics, from Data Feeder imports such as
 *   Scale Insights) answer every marketplace-level question (totals, by day, by marketplace)
 *   for a client that has imported any;
 * - per-ASIN facts (daily_product_metrics) answer per-product questions, and marketplace-level
 *   ones for clients without imports. They are never added together, which would double count.
 */
class MetricsRepository
{
    /** Parent bucket of a product row: its parent ASIN, or its own ASIN when it has none */
    public const PARENT_KEY = "COALESCE(NULLIF(p.parent_asin, ''), p.asin)";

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
        // Promotion discounts as a positive cost (null when the source does not report them)
        'promo' => 'ABS(COALESCE(m.promotion_value, 0))',
        'refundUnits' => 'COALESCE(m.refund_units, 0)',
        'adUnits' => 'COALESCE(m.ppc_units, m.ad_orders)',
    ];

    /**
     * Imported marketplace totals mapped onto the same facts. Exports carry no Buy Box share, ad
     * type split (SP/SB/SD) or storage fees, so those stay 0; missing optional columns count as 0.
     */
    private const IMPORTED_COLUMNS = [
        'units' => 'i.units',
        'orders' => 'COALESCE(i.orders, 0)',
        'sales' => 'i.sales',
        'sessions' => 'COALESCE(i.sessions, 0)',
        'buyBoxWeighted' => '0',
        'adSpend' => 'i.ppc_cost',
        'adSales' => 'i.ppc_sales',
        'adOrders' => 'i.ppc_orders',
        'clicks' => 'i.ppc_clicks',
        'impressions' => 'i.ppc_impressions',
        'spSpend' => '0',
        'sbSpend' => '0',
        'sdSpend' => '0',
        'spSales' => '0',
        'sbSales' => '0',
        'sdSales' => '0',
        'referralFees' => 'COALESCE(i.referral_fees, 0)',
        'fbaFees' => 'COALESCE(i.fulfillment_fees, 0)',
        'storage' => '0',
        'refunds' => 'COALESCE(i.refund_cost, 0)',
        'cogs' => 'COALESCE(i.cost_of_goods, 0)',
        'promo' => 'ABS(COALESCE(i.promotion_value, 0))',
        'refundUnits' => 'COALESCE(i.refund_units, 0)',
        'adUnits' => 'i.ppc_units',
    ];

    /**
     * Parent buckets group children under their parent ASIN and standalone products under their
     * own ASIN; 'parent_date' keys are "PARENT|YYYY-MM-DD".
     *
     * @param  'none'|'date'|'asin'|'marketplace'|'asin_marketplace'|'parent'|'parent_date'  $by
     * @return array<string, array<string, float>> bucket key => facts ('*' when $by = none)
     */
    public function aggregate(Scope $scope, ?DateRange $range, string $by = 'none'): array
    {
        if (! $range || ! $scope->marketplaces || $scope->productIds === []) {
            return [];
        }
        if ($this->useImported($scope, $by)) {
            return $this->aggregateImported($scope, $range, $by);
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
            'parent' => self::PARENT_KEY,
            'parent_date' => 'CONCAT('.self::PARENT_KEY.", '|', m.date)",
        };
        if (str_contains($key, 'p.asin')) {
            $query->join('products as p', 'p.id', '=', 'm.product_id');
        }

        $query->selectRaw($key.' AS bucket, '.implode(', ', $selects));
        if ($by !== 'none') {
            // Parent keys are grouped by their alias: ONLY_FULL_GROUP_BY rejects the NULLIF expression
            $query->groupByRaw(str_starts_with($by, 'parent') ? 'bucket' : $key);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $facts = [];
            foreach (Facts::FIELDS as $field) {
                $facts[$field] = (float) ($row->{$field} ?? 0);
            }
            $out[(string) $row->bucket] = $facts;
        }

        // Marketplace-level totals built from product rows also count the ad spend no product owns
        if ($scope->productIds === null && in_array($by, ['none', 'date', 'marketplace'], true)) {
            $this->addUnattributedAds($out, $scope, $range, $by);
        }

        return $out;
    }

    /** Ad facts of daily_unattributed_ad_metrics (e.g. Sponsored Brands spend with no ASIN) */
    private const UNATTRIBUTED_AD_COLUMNS = [
        'adSpend' => 'u.ad_spend', 'adSales' => 'u.ad_sales', 'adOrders' => 'u.ad_orders', 'clicks' => 'u.clicks',
        'impressions' => 'u.impressions', 'sales' => 'u.sales',
    ];

    private function addUnattributedAds(array &$out, Scope $scope, DateRange $range, string $by): void
    {
        $key = ['none' => "'*'", 'date' => 'u.date', 'marketplace' => 'u.marketplace'][$by];
        $selects = [];
        foreach (self::UNATTRIBUTED_AD_COLUMNS as $field => $expr) {
            $money = in_array($field, Facts::MONEY, true) && $scope->toUsd;
            $selects[] = sprintf('SUM(%s%s) AS `%s`', $expr, $money ? ' * mk.usd_rate' : '', $field);
        }
        $query = DB::table('daily_unattributed_ad_metrics as u')
            ->where('u.client_id', $scope->clientId)
            ->whereIn('u.marketplace', $scope->marketplaces)
            ->whereBetween('u.date', [$range->from, $range->to])
            ->selectRaw($key.' AS bucket, COUNT(*) AS n, '.implode(', ', $selects));
        if ($scope->toUsd) {
            $query->join('marketplaces as mk', 'mk.code', '=', 'u.marketplace');
        }
        if ($by !== 'none') {
            $query->groupByRaw($key);
        }
        foreach ($query->get() as $row) {
            if ((int) $row->n === 0) {
                continue;
            }
            $bucket = (string) $row->bucket;
            $out[$bucket] ??= Facts::empty();
            foreach (array_keys(self::UNATTRIBUTED_AD_COLUMNS) as $field) {
                $out[$bucket][$field] += (float) ($row->{$field} ?? 0);
            }
        }
    }

    /** Marketplace-level questions for a client with imported totals are answered from them */
    private function useImported(Scope $scope, string $by): bool
    {
        return $scope->productIds === null && in_array($by, ['none', 'date', 'marketplace'], true)
            && $this->hasImported($scope->clientId);
    }

    /** @var array<int, bool> */
    private array $importedKnown = [];

    public function hasImported(int $clientId): bool
    {
        return $this->importedKnown[$clientId] ??= DB::table('marketplace_daily_metrics')->where('client_id', $clientId)->exists();
    }

    /**
     * One row per client, market and day: when several sources imported the same day, the first
     * source in data_feeder.daily_source_priority wins (sources are never added together).
     */
    private function importedQuery(Scope $scope, DateRange $range): Builder
    {
        $priority = config('data_feeder.daily_source_priority');
        $list = implode(', ', array_map(fn ($s) => DB::getPdo()->quote($s), $priority));
        // Position in the priority list; unknown sources rank last
        $rank = fn (string $alias) => "IF(FIELD($alias.source, $list) = 0, 999, FIELD($alias.source, $list))";

        return DB::table('marketplace_daily_metrics as i')
            ->where('i.client_id', $scope->clientId)
            ->whereIn('i.market', $scope->marketplaces)
            ->whereBetween('i.date', [$range->from, $range->to])
            ->whereNotExists(fn ($q) => $q->from('marketplace_daily_metrics as o')
                ->whereColumn('o.client_id', 'i.client_id')->whereColumn('o.market', 'i.market')->whereColumn('o.date', 'i.date')
                ->whereRaw('o.id <> i.id')
                // A better-ranked source, or an equally ranked one imported earlier
                ->whereRaw("({$rank('o')} < {$rank('i')} OR ({$rank('o')} = {$rank('i')} AND o.id < i.id))"));
    }

    /** @return array<string, array<string, float>> */
    private function aggregateImported(Scope $scope, DateRange $range, string $by): array
    {
        $query = $this->importedQuery($scope, $range)
            // Amounts are stored in the currency they were imported in (normally the market's)
            ->join('marketplaces as cr', 'cr.currency', '=', 'i.currency')
            ->join('marketplaces as mk', 'mk.code', '=', 'i.market');
        $factor = $scope->toUsd ? ' * cr.usd_rate' : ' * cr.usd_rate / mk.usd_rate';

        $selects = [];
        foreach (self::IMPORTED_COLUMNS as $field => $expr) {
            $money = in_array($field, Facts::MONEY, true);
            $selects[] = sprintf('SUM(%s%s) AS `%s`', $expr, $money ? $factor : '', $field);
        }
        $key = match ($by) {
            'none' => "'*'",
            'date' => 'i.date',
            'marketplace' => 'i.market',
        };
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
            $out[substr((string) $row->bucket, 0, 10)] = $facts;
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
        if ($this->useImported($scope, 'none')) {
            // Imported totals carry the source's own COGS; days without it are the gap
            $r = $this->importedQuery($scope, $range)->where('i.units', '>', 0)
                ->selectRaw('SUM(CASE WHEN COALESCE(i.cost_of_goods, 0) <> 0 THEN i.units ELSE 0 END) AS reported,'
                    .' SUM(CASE WHEN COALESCE(i.cost_of_goods, 0) = 0 THEN i.units ELSE 0 END) AS missing')
                ->first();

            return ['manualUnits' => 0, 'reportedUnits' => (int) ($r->reported ?? 0), 'missingUnits' => (int) ($r->missing ?? 0), 'missingAsins' => []];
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

    /** Per-ASIN facts grouped by parent and day (keys "PARENT|YYYY-MM-DD") */
    public function byParentAndDay(Scope $scope, ?DateRange $range): array
    {
        return $this->aggregate($scope, $range, 'parent_date');
    }

    /** First date with any data for a client (null when nothing is loaded) */
    public function firstDate(int $clientId): ?string
    {
        $d = $this->hasImported($clientId)
            ? DB::table('marketplace_daily_metrics')->where('client_id', $clientId)->min('date')
            : DB::table('daily_product_metrics')->where('client_id', $clientId)->min('date');

        return $d ? substr((string) $d, 0, 10) : null;
    }

    /** Latest date with data per marketplace for a client */
    public function dataThroughByMarketplace(int $clientId): array
    {
        [$table, $column] = $this->hasImported($clientId)
            ? ['marketplace_daily_metrics', 'market']
            : ['daily_product_metrics', 'marketplace'];

        return DB::table($table)
            ->where('client_id', $clientId)
            ->groupBy($column)
            ->selectRaw("$column AS marketplace, MAX(date) AS through")
            ->pluck('through', 'marketplace')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->all();
    }
}

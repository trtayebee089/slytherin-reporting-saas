<?php

namespace App\Support\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Shopify (US) block of the bi-weekly report, as the agency builds it by hand:
 * - store figures from Shopify's daily sales report (shopify_daily_metrics);
 * - Meta Ads results and the Sellerboard-tracked costs (shopify_period_costs).
 *
 * The period financials' Shopify Sales is not a row of the grid (removed 11 Nov 2026) but is still
 * the revenue that contribution profit, margin and TROAS are worked out from.
 *
 * Contribution profit = Shopify Sales (period financials) − shipping − payment fees − COGS − taxes − Meta spend −
 * Google spend − Amazon MCF fees.
 *
 * Cost and ad rows count for a window only when their period lies inside it, and a figure is
 * shown only when those periods cover every day of the window: partial coverage would make
 * profit look better than it is, and spreading a longer period over days would be an estimate.
 * When two sources give the same field for the same days, the first source in
 * data_feeder.shopify_cost_source_priority wins (a period of a lower-ranked source that overlaps
 * days already given is left out whole).
 */
class ShopifyReport
{
    public const ROWS = [
        ['totalSales', 'Total Sales (daily report)', 'money', 'up', false],
        ['sessions', 'Sessions', 'number', 'up', false],
        ['orders', 'Orders', 'number', 'up', false],
        ['conversionRate', 'Conversion Rate', 'percent', 'up', false],
        ['aov', 'AOV', 'money', 'up', false],
        ['cartSessions', 'Add to Cart', 'number', 'up', false],
        ['cartRate', 'Add to Cart Rate', 'percent', 'up', false],
        ['returningCustomers', 'Returning Customers', 'number', 'up', false],
        ['metaAdSales', 'Ad Sales (Meta)', 'money', 'up', false],
        ['metaAdOrders', 'Ad Orders (Meta)', 'number', 'up', false],
        ['metaRoas', 'ROAS (Meta)', 'decimal', 'up', false],
        // Adds to Cart (Meta) and Content Views (Meta) were removed from the grid on 12 Nov 2026 at
        // the client's request; the figures are still imported and stored (value() still knows them)
        ['totalAdSpend', 'Total Ad Spend', 'money', 'down', false],
        ['metaAdSpend', 'Ad Spend (Meta)', 'money', 'down', false],
        ['googleAdSpend', 'Ad Spend (Google)', 'money', 'down', false],
        ['troas', 'Total ROAS (TROAS)', 'decimal', 'up', false],
        ['ctr', 'CTR (Meta, all)', 'percent', 'up', false],
        ['cpc', 'CPC (Meta, all)', 'money', 'down', false],
        ['shippingCosts', 'Shipping Costs', 'money', 'down', true],
        ['paymentFees', 'Payment Fees', 'money', 'down', true],
        ['cogs', 'Cost of Goods', 'money', 'down', true],
        ['taxes', 'Tax', 'money', 'down', true],
        ['mcfFees', 'Amazon MCF Fees', 'money', 'down', true],
        ['contribution', 'Contribution Profit', 'money', 'up', true],
        ['margin', 'Margin', 'percent', 'up', true],
    ];

    /**
     * Costs subtracted from Shopify Sales. They are amounts spent, so their sign is ignored:
     * Sellerboard exports costs as negative numbers, typed-in figures are usually positive, and
     * either way a cost must lower contribution profit (12 Nov 2026).
     */
    public const COST_COLUMNS = ['shipping_costs', 'payment_fees', 'cost_of_goods', 'taxes', 'meta_ad_spend', 'google_ad_spend', 'mcf_fees'];

    private const COST_FIELDS = [
        'shopify_sales', 'meta_ad_sales', 'meta_ad_orders', 'meta_ad_spend', 'meta_clicks', 'meta_impressions',
        'meta_adds_to_cart', 'meta_content_views', 'google_ad_spend', 'shipping_costs', 'payment_fees', 'cost_of_goods', 'taxes', 'mcf_fees',
    ];

    public static function has(int $clientId): bool
    {
        return DB::table('shopify_daily_metrics')->where('client_id', $clientId)->exists();
    }

    public static function firstDate(int $clientId): ?string
    {
        $d = DB::table('shopify_daily_metrics')->where('client_id', $clientId)->min('date');

        return $d ? substr((string) $d, 0, 10) : null;
    }

    /** Total sales per day of the window (daily report, Shopify export winning over a generic import) */
    public static function dailySales(int $clientId, DateRange $range): array
    {
        return DB::table('shopify_daily_metrics')
            ->where('client_id', $clientId)->whereBetween('date', [$range->from, $range->to])
            ->where(fn ($q) => $q->where('source', 'shopify')->orWhereNotExists(fn ($o) => $o->from('shopify_daily_metrics as o')
                ->whereColumn('o.client_id', 'shopify_daily_metrics.client_id')->whereColumn('o.date', 'shopify_daily_metrics.date')
                ->where('o.source', 'shopify')))
            ->get(['date', 'total_sales'])
            ->mapWithKeys(fn ($r) => [substr((string) $r->date, 0, 10) => (float) $r->total_sales])
            ->all();
    }

    /**
     * Store figures and costs for one window (null fields = not loaded / not fully covered).
     *
     * @return array<string, float|null>
     */
    public static function facts(int $clientId, DateRange $range): array
    {
        $s = DB::table('shopify_daily_metrics')
            ->where('client_id', $clientId)->whereBetween('date', [$range->from, $range->to])
            // One row per day: the Shopify export wins over a generic import of the same day
            ->where(fn ($q) => $q->where('source', 'shopify')->orWhereNotExists(fn ($o) => $o->from('shopify_daily_metrics as o')
                ->whereColumn('o.client_id', 'shopify_daily_metrics.client_id')->whereColumn('o.date', 'shopify_daily_metrics.date')
                ->where('o.source', 'shopify')))
            ->selectRaw('COUNT(*) AS days, SUM(total_sales) AS total_sales, SUM(sessions) AS sessions, SUM(orders) AS orders, SUM(gross_sales) AS gross_sales, SUM(discounts) AS discounts,'
                .' SUM(checkout_sessions) AS checkout_sessions, SUM(cart_sessions) AS cart_sessions, SUM(returning_customers) AS returning_customers')
            ->first();
        $out = ['days' => (int) $s->days];
        foreach (['total_sales', 'sessions', 'orders', 'gross_sales', 'discounts', 'checkout_sessions', 'cart_sessions', 'returning_customers'] as $f) {
            $out[$f] = $s->days ? ($s->{$f} === null ? null : (float) $s->{$f}) : null;
        }

        return $out + self::costs($clientId, $range);
    }

    /** @return array<string, float|null> */
    private static function costs(int $clientId, DateRange $range): array
    {
        $priority = array_flip(config('data_feeder.shopify_cost_source_priority'));
        $rows = DB::table('shopify_period_costs')
            ->where('client_id', $clientId)
            ->where('period_start', '>=', $range->from)->where('period_end', '<=', $range->to)
            ->get()
            ->sortBy(fn ($r) => [$priority[$r->source] ?? 999, $r->id]);

        $days = Period::eachDay($range);
        // Rows are already in priority order, so grouping keeps the best-ranked source first
        $bySource = $rows->groupBy('source');
        $out = [];
        foreach (self::COST_FIELDS as $f) {
            $covered = [];
            $total = 0.0;
            $overlap = false;
            foreach ($bySource as $sourceRows) {
                // This source's periods that reported the field (first row of a period wins)
                $periods = [];
                foreach ($sourceRows as $r) {
                    $key = substr((string) $r->period_start, 0, 10).'|'.substr((string) $r->period_end, 0, 10);
                    if ($r->{$f} !== null && ! isset($periods[$key])) {
                        $periods[$key] = in_array($f, self::COST_COLUMNS, true) ? abs((float) $r->{$f}) : (float) $r->{$f};
                    }
                }
                $taken = [];
                foreach ($periods as $key => $value) {
                    [$a, $b] = explode('|', $key);
                    $periodDays = Period::eachDay(new DateRange($a, $b));
                    // A better-ranked source already gave some of these days: it wins them all
                    // (e.g. a bi-weekly Ads Manager export over the API's daily rows)
                    if (array_intersect_key(array_flip($periodDays), $covered)) {
                        continue;
                    }
                    // Within one source, overlapping periods are ambiguous: show nothing
                    foreach ($periodDays as $d) {
                        $overlap = $overlap || isset($taken[$d]);
                        $taken[$d] = true;
                    }
                    $total += $value;
                }
                $covered += $taken;
            }
            // Every day of the window must be covered exactly once
            $out[$f] = ! $overlap && count($covered) === count($days) ? $total : null;
        }

        return $out;
    }

    /** One metric from the facts; null when an input is missing */
    public static function value(string $key, array $f): ?float
    {
        $div = fn (?float $a, ?float $b) => $a === null || ! $b ? null : $a / $b;
        $sum = function (array $fields) use ($f): ?float {
            $t = 0.0;
            foreach ($fields as $x) {
                if ($f[$x] === null) {
                    return null;
                }
                $t += $f[$x];
            }

            return $t;
        };
        $adSpend = $sum(['meta_ad_spend', 'google_ad_spend']);
        // Contribution, margin and TROAS use the period financials' Shopify Sales, never the daily
        // report's total sales as a stand-in (reports/REPORTING-MVP-SPEC.md §4)
        $costs = $sum(['shipping_costs', 'payment_fees', 'cost_of_goods', 'taxes', 'meta_ad_spend', 'google_ad_spend', 'mcf_fees']);
        $contribution = $f['shopify_sales'] === null || $costs === null ? null : $f['shopify_sales'] - $costs;

        return match ($key) {
            'shopifySales' => $f['shopify_sales'],
            'totalSales' => $f['total_sales'],
            'sessions' => $f['sessions'],
            'orders' => $f['orders'],
            'conversionRate' => $div($f['checkout_sessions'], $f['sessions']),
            // Shopify's AOV: (gross sales + discounts) ÷ orders, i.e. before returns, shipping and taxes
            'aov' => $f['gross_sales'] !== null ? $div($f['gross_sales'] + ($f['discounts'] ?? 0), $f['orders']) : $div($f['total_sales'], $f['orders']),
            'cartSessions' => $f['cart_sessions'],
            'cartRate' => $div($f['cart_sessions'], $f['sessions']),
            'returningCustomers' => $f['returning_customers'],
            'metaAdSales' => $f['meta_ad_sales'],
            'metaAdOrders' => $f['meta_ad_orders'],
            'metaRoas' => $div($f['meta_ad_sales'], $f['meta_ad_spend']),
            'metaAddsToCart' => $f['meta_adds_to_cart'],
            'metaContentViews' => $f['meta_content_views'],
            'totalAdSpend' => $adSpend,
            'metaAdSpend' => $f['meta_ad_spend'],
            'googleAdSpend' => $f['google_ad_spend'],
            'troas' => $div($f['shopify_sales'], $adSpend),
            'ctr' => $div($f['meta_clicks'], $f['meta_impressions']),
            'cpc' => $div($f['meta_ad_spend'], $f['meta_clicks']),
            'shippingCosts' => $f['shipping_costs'],
            'paymentFees' => $f['payment_fees'],
            'cogs' => $f['cost_of_goods'],
            'taxes' => $f['taxes'],
            'mcfFees' => $f['mcf_fees'],
            'contribution' => $contribution,
            'margin' => $div($contribution, $f['shopify_sales']),
        };
    }

    /**
     * The block for the report grid (same shape as an Amazon marketplace block), or null when the
     * client has no Shopify data.
     */
    public static function block(int $clientId, DateRange $current, ?DateRange $previous, ?DateRange $lastYear, bool $withProfit): ?array
    {
        if (! self::has($clientId)) {
            return null;
        }
        $first = self::firstDate($clientId);
        $previous = $previous && $previous->from >= $first ? $previous : null;
        $lastYear = $lastYear && $lastYear->from >= $first ? $lastYear : null;
        $c = self::facts($clientId, $current);
        $p = $previous ? self::facts($clientId, $previous) : null;
        $l = $lastYear ? self::facts($clientId, $lastYear) : null;

        $rows = [];
        foreach (self::ROWS as [$key, $label, $format, $better, $needsProfit]) {
            if ($needsProfit && ! $withProfit) {
                continue;
            }
            $cv = $c['days'] ? self::value($key, $c) : null;
            $pv = $p && $p['days'] ? self::value($key, $p) : null;
            $lv = $l && $l['days'] ? self::value($key, $l) : null;
            $dp = in_array($format, ['percent'], true) ? 4 : 2;
            $rows[] = [
                'key' => $key, 'label' => $label, 'format' => $format, 'better' => $better,
                'current' => $cv === null ? null : round($cv, $dp),
                'previous' => $pv === null ? null : round($pv, $dp),
                'lastYear' => $lv === null ? null : round($lv, $dp),
                'previousChange' => $cv === null ? null : Calc::change($cv, $pv),
                'lastYearChange' => $cv === null ? null : Calc::change($cv, $lv),
            ];
        }

        return ['channel' => 'shopify', 'marketplace' => 'US', 'label' => 'Shopify (US)', 'currency' => 'USD', 'rows' => $rows];
    }
}

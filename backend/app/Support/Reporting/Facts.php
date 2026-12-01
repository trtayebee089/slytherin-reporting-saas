<?php

namespace App\Support\Reporting;

/**
 * Additive daily facts (the same fields as the mock engine's Facts) and the metrics derived
 * from them. Facts are plain arrays so aggregation over thousands of rows stays cheap.
 */
final class Facts
{
    public const FIELDS = [
        'units', 'orders', 'sales', 'sessions', 'buyBoxWeighted',
        'adSpend', 'adSales', 'adOrders', 'clicks', 'impressions',
        'spSpend', 'sbSpend', 'sdSpend', 'spSales', 'sbSales', 'sdSales',
        'referralFees', 'fbaFees', 'storage', 'refunds', 'cogs',
        // Added 1 Dec 2026 for the 10-day report: promotion value, refunded units, PPC units
        'promo', 'refundUnits', 'adUnits',
    ];

    /** Fields that hold money (converted to USD when several marketplaces are rolled up) */
    public const MONEY = [
        'sales', 'adSpend', 'adSales', 'spSpend', 'sbSpend', 'sdSpend', 'spSales', 'sbSales', 'sdSales',
        'referralFees', 'fbaFees', 'storage', 'refunds', 'cogs', 'promo',
    ];

    /** @return array<string, float> */
    public static function empty(): array
    {
        return array_fill_keys(self::FIELDS, 0.0);
    }

    /**
     * @param  array<string, float>  $into
     * @param  array<string, float>  $f
     * @return array<string, float>
     */
    public static function add(array $into, array $f): array
    {
        foreach (self::FIELDS as $k) {
            $into[$k] += $f[$k];
        }

        return $into;
    }

    /** @param iterable<array<string, float>> $list */
    public static function sum(iterable $list): array
    {
        $out = self::empty();
        foreach ($list as $f) {
            $out = self::add($out, $f);
        }

        return $out;
    }

    private static function safe(float $n, float $d): float
    {
        return $d != 0.0 ? $n / $d : 0.0;
    }

    public static function tacos(array $f): float
    {
        return self::safe($f['adSpend'], $f['sales']);
    }

    public static function acos(array $f): float
    {
        return self::safe($f['adSpend'], $f['adSales']);
    }

    public static function roas(array $f): float
    {
        return self::safe($f['adSales'], $f['adSpend']);
    }

    public static function cpc(array $f): float
    {
        return self::safe($f['adSpend'], $f['clicks']);
    }

    public static function ctr(array $f): float
    {
        return self::safe($f['clicks'], $f['impressions']);
    }

    public static function conversion(array $f): float
    {
        return self::safe($f['orders'], $f['sessions']);
    }

    public static function buyBox(array $f): float
    {
        return self::safe($f['buyBoxWeighted'], $f['sessions']);
    }

    public static function aov(array $f): float
    {
        return self::safe($f['sales'], $f['orders']);
    }

    public static function adShare(array $f): float
    {
        return self::safe($f['adSales'], $f['sales']);
    }

    public static function contribution(array $f): float
    {
        return $f['sales'] - $f['referralFees'] - $f['fbaFees'] - $f['storage'] - $f['adSpend'] - $f['refunds'] - $f['cogs'];
    }

    public static function margin(array $f): float
    {
        return self::safe(self::contribution($f), $f['sales']);
    }

    /** Accessor by name, used for KPI building ('sales', 'tacos', 'contribution'…) */
    public static function get(string $name, array $f): float
    {
        return in_array($name, self::FIELDS, true) ? $f[$name] : self::{$name}($f);
    }
}

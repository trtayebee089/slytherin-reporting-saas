<?php

namespace App\Support\Reporting;

/**
 * Number and list helpers shared by the report builders (ported from the mock's query.ts).
 */
final class Calc
{
    public static function round(float $n, int $decimals = 2): float
    {
        return round($n, $decimals);
    }

    /** Relative change, or null when there is no (non-zero) baseline */
    public static function change(float $current, ?float $previous): ?float
    {
        if ($previous === null || $previous == 0.0) {
            return null;
        }

        return round(($current - $previous) / abs($previous), 4);
    }

    /** @return array{value: float, previous: float|null, change: float|null} */
    public static function metric(float $current, ?float $previous, int $decimals = 2): array
    {
        return [
            'value' => round($current, $decimals),
            'previous' => $previous === null ? null : round($previous, $decimals),
            'change' => self::change($current, $previous),
        ];
    }

    /**
     * KPI with a daily sparkline over the current range.
     *
     * @param  array<string, float>  $cur
     * @param  array<string, float>|null  $prev
     * @param  array<string, array<string, float>>  $daily
     */
    public static function kpi(string $metric, array $cur, ?array $prev, array $daily, DateRange $range, int $decimals = 2): array
    {
        $spark = [];
        foreach (Period::eachDay($range) as $d) {
            $spark[] = isset($daily[$d]) ? round(Facts::get($metric, $daily[$d]), $decimals + 2) : 0;
        }

        return self::metric(Facts::get($metric, $cur), $prev !== null ? Facts::get($metric, $prev) : null, $decimals) + ['spark' => $spark];
    }

    /**
     * Sort rows by a key (numbers numerically, everything else as text). Default direction desc.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{key: string, dir: string}|null  $sort
     * @return list<array<string, mixed>>
     */
    public static function sortRows(array $rows, ?array $sort, string $fallback): array
    {
        $key = $sort['key'] ?? $fallback;
        $dir = ($sort['dir'] ?? 'desc') === 'asc' ? 1 : -1;
        usort($rows, function ($a, $b) use ($key, $dir) {
            $av = $a[$key] ?? null;
            $bv = $b[$key] ?? null;
            if (is_numeric($av) && is_numeric($bv)) {
                return ($av <=> $bv) * $dir;
            }

            return strcmp((string) $av, (string) $bv) * $dir;
        });

        return $rows;
    }

    /** @return array{items: list<mixed>, total: int, page: int, pageSize: int} */
    public static function paginate(array $rows, int $page, int $pageSize): array
    {
        return [
            'items' => array_values(array_slice($rows, ($page - 1) * $pageSize, $pageSize)),
            'total' => count($rows),
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    public static function money(float $v, string $currency): string
    {
        $abs = abs($v);
        $symbol = ['USD' => '$', 'GBP' => '£', 'CAD' => 'CA$', 'AUD' => 'A$'][$currency] ?? '';
        $sign = $v < 0 ? '-' : '';
        if ($abs >= 10000) {
            $units = [[1e9, 'B'], [1e6, 'M'], [1e3, 'K']];
            foreach ($units as [$div, $suffix]) {
                if ($abs >= $div) {
                    return $sign.$symbol.rtrim(rtrim(number_format($abs / $div, 1), '0'), '.').$suffix;
                }
            }
        }

        return $sign.$symbol.number_format($abs, 0);
    }

    public static function pct(float $v, bool $signed = false): string
    {
        return ($signed && $v > 0 ? '+' : '').number_format($v * 100, 1).'%';
    }
}

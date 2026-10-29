<?php

namespace App\Services\Reporting;

use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;

/**
 * Baseline statistical forecast (no machine learning):
 * - level: average daily sales over the last 28 days, de-seasonalised;
 * - weekly shape: weekday index over the last 12 weeks;
 * - yearly shape: last year's 7-day average around the same date, relative to last year's level
 *   for the 28 days before the anchor (only when a year of history exists);
 * - band: ±(7 % + 2.2 % × √days ahead), the same widening as the mock.
 */
class ForecastService
{
    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly InventoryService $inventory,
    ) {}

    /** GET /forecast → ForecastResponse */
    public function forecast(ReportQuery $q): array
    {
        $cfg = config('zonalytics.reporting');
        $horizon = $cfg['forecast_horizon_days'];
        $historyDays = $cfg['forecast_history_days'];
        $end = $q->anchor;

        $hist = new DateRange(Period::addDays($end, -($historyDays - 1)), $end);
        $daily = $this->metrics->byDay($q->scope, $hist);
        $season = $this->seasonality($q, $end, $horizon);

        $last28 = Period::eachDay(new DateRange(Period::addDays($end, -27), $end));
        $level = array_sum(array_map(fn ($d) => $daily[$d]['sales'] ?? 0, $last28))
            / max(1e-9, array_sum(array_map(fn ($d) => $season($d), $last28)));

        $sales = [];
        foreach (Period::eachDay($hist) as $date) {
            $sales[] = ['date' => $date, 'actual' => round($daily[$date]['sales'] ?? 0, 2), 'forecast' => null, 'lower' => null, 'upper' => null];
        }
        // Connect the forecast line to the last actual
        $sales[count($sales) - 1]['forecast'] = $sales[count($sales) - 1]['actual'];
        for ($i = 0; $i < $horizon; $i++) {
            $date = Period::addDays($end, $i + 1);
            $f = $level * $season($date);
            $width = $f * (0.07 + 0.022 * sqrt($i + 1));
            $sales[] = ['date' => $date, 'actual' => null, 'forecast' => round($f, 2), 'lower' => round(max(0, $f - $width), 2), 'upper' => round($f + $width, 2)];
        }

        $recent = $this->metrics->totals($q->scope, new DateRange(Period::addDays($end, -27), $end));
        $next30 = array_sum(array_map(fn ($p) => $p['forecast'] ?? 0, array_slice($sales, $historyDays, 30)));
        $adShare = Facts::adShare($recent);
        $tacos = Facts::tacos($recent);

        return [
            'period' => $q->periodContext(),
            'horizonDays' => $horizon,
            'sales' => $sales,
            'runway' => $this->runway($q, $season, $horizon),
            'scenario' => [
                'sales' => round($next30, 2),
                'adSales' => round($next30 * $adShare, 2),
                'organicSales' => round($next30 * (1 - $adShare), 2),
                'adSpend' => round($next30 * $tacos, 2),
                'tacos' => round($tacos, 4),
                'adSalesElasticity' => $cfg['ad_sales_elasticity'],
                'organicHalo' => $cfg['organic_halo'],
            ],
        ];
    }

    /** @return callable(string): float multiplicative seasonal factor for a date */
    private function seasonality(ReportQuery $q, string $end, int $horizon): callable
    {
        // Weekday index from the last 12 weeks
        $weeks = $this->metrics->byDay($q->scope, new DateRange(Period::addDays($end, -83), $end));
        $byDow = array_fill(0, 7, [0.0, 0]);
        foreach ($weeks as $d => $f) {
            $w = Period::weekday($d);
            $byDow[$w][0] += $f['sales'];
            $byDow[$w][1]++;
        }
        $avg = array_map(fn ($x) => $x[1] ? $x[0] / $x[1] : 0, $byDow);
        $mean = array_sum($avg) / 7;
        $weekday = array_map(fn ($a) => $mean > 0 && $a > 0 ? $a / $mean : 1.0, $avg);

        // Yearly shape from last year's data, when there is enough of it
        $ly = $this->metrics->byDay($q->scope, new DateRange(Period::addDays($end, -364 - 31), Period::addDays($end, -364 + $horizon + 4)));
        $lyBase = 0.0;
        for ($i = 0; $i < 28; $i++) {
            $lyBase += $ly[Period::addDays($end, -364 - $i)]['sales'] ?? 0;
        }
        $lyBase /= 28;
        $yearly = function (string $date) use ($ly, $lyBase): float {
            if ($lyBase <= 0) {
                return 1.0;
            }
            $sum = 0.0;
            for ($k = -3; $k <= 3; $k++) {
                $sum += $ly[Period::addDays($date, -364 + $k)]['sales'] ?? 0;
            }
            $r = ($sum / 7) / $lyBase;

            return $r > 0 ? min(3.0, max(0.33, $r)) : 1.0;
        };

        return fn (string $date) => $weekday[Period::weekday($date)] * $yearly($date);
    }

    private function runway(ReportQuery $q, callable $season, int $horizon): array
    {
        $rows = array_filter($this->inventory->rowsFor($q), fn ($x) => $x['velocity'] > 0.2);
        usort($rows, fn ($a, $b) => ($a['daysOfCover'] ?? 999) <=> ($b['daysOfCover'] ?? 999));
        $anchorSeason = max(1e-9, $season($q->anchor));

        $out = [];
        foreach (array_slice($rows, 0, 8) as $x) {
            $stock = (float) $x['available'];
            $stockout = null;
            $points = [];
            for ($i = 0; $i < $horizon; $i++) {
                $date = Period::addDays($q->anchor, $i + 1);
                // Inbound stock is assumed to land three weeks out until shipments carry ETAs per SKU
                if ($i === 20) {
                    $stock += $x['inbound'];
                }
                $stock = max(0, $stock - $x['velocity'] * $season($date) / $anchorSeason);
                if ($stock == 0 && ! $stockout) {
                    $stockout = $date;
                }
                $points[] = ['date' => $date, 'units' => (int) round($stock)];
            }
            $p = $q->catalog->find($x['asin']);
            $out[] = [
                'asin' => $x['asin'],
                'title' => $p?->shortTitle() ?? $x['title'],
                'marketplace' => $x['marketplace'],
                'stockoutDate' => $stockout,
                'points' => $points,
            ];
        }

        return $out;
    }
}

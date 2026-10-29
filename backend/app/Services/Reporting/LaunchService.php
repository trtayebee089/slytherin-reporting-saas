<?php

namespace App\Services\Reporting;

use App\Models\Product;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;

/**
 * New launches: cumulative sales curves from launch day, compared with the average curve of
 * the client's earlier launches (the benchmark).
 */
class LaunchService
{
    /** @var array<string, array{curve: list<float>, n: int}> */
    private array $benchmarks = [];

    public function __construct(private readonly MetricsRepository $metrics) {}

    private function days(): int
    {
        return config('zonalytics.reporting.launch_curve_days');
    }

    /** First data day of the client, so products launched before tracking started are skipped */
    private function dataStart(ReportQuery $q): ?string
    {
        $d = \DB::table('daily_product_metrics')->where('client_id', $q->client->id)->min('date');

        return $d ? substr((string) $d, 0, 10) : null;
    }

    /** @return list<float> cumulative sales by day since launch */
    private function curve(ReportQuery $q, Product $p): array
    {
        $launch = $p->launch_date->toDateString();
        $end = min(Period::addDays($launch, $this->days() - 1), $q->anchor);
        if ($end < $launch) {
            return [];
        }
        $daily = $this->metrics->byDay($q->scope->withProducts([$p->id]), new DateRange($launch, $end));
        $sum = 0.0;
        $out = [];
        for ($i = 0; $i < $this->days(); $i++) {
            $d = Period::addDays($launch, $i);
            if ($d > $q->anchor) {
                break;
            }
            $sum += $daily[$d]['sales'] ?? 0;
            $out[] = round($sum, 2);
        }

        return $out;
    }

    private function benchmark(ReportQuery $q): array
    {
        $key = $q->client->id.'|'.implode(',', $q->mps);
        if (isset($this->benchmarks[$key])) {
            return $this->benchmarks[$key];
        }
        $start = $this->dataStart($q);
        $past = $q->catalog->products->filter(fn (Product $p) => $p->launch_date
            && $start && $p->launch_date->toDateString() > $start
            && Period::daysBetween($p->launch_date->toDateString(), $q->anchor) >= $this->days() + 30
            && $q->catalog->listedIn($p, $q->mps));
        $curves = $past->map(fn ($p) => $this->curve($q, $p))->values()->all();
        if (! $curves) {
            return $this->benchmarks[$key] = ['curve' => array_fill(0, $this->days(), 0.0), 'n' => 0];
        }
        $curve = [];
        for ($i = 0; $i < $this->days(); $i++) {
            $curve[] = round(array_sum(array_map(fn ($c) => $c[$i] ?? 0, $curves)) / count($curves), 2);
        }

        return $this->benchmarks[$key] = ['curve' => $curve, 'n' => count($curves)];
    }

    /** GET /launches → LaunchesResponse */
    public function launches(ReportQuery $q): array
    {
        $recent = config('zonalytics.reporting.recent_launch_days');
        $curve = $this->benchmark($q)['curve'];
        $launches = [];
        foreach ($q->catalog->products as $p) {
            if (! $p->launch_date) {
                continue;
            }
            $days = Period::daysBetween($p->launch_date->toDateString(), $q->anchor);
            if ($days < 0 || $days > $recent || ! $q->catalog->listedIn($p, $q->mps)) {
                continue;
            }
            $c = $this->curve($q, $p);
            $cum = $c ? end($c) : 0.0;
            $units = $this->metrics->totals($q->scope->withProducts([$p->id]), new DateRange($p->launch_date->toDateString(), $q->anchor))['units'];
            $bench = $curve[min(count($c), $this->days()) - 1] ?? 0;
            $launches[] = [
                'asin' => $p->asin,
                'title' => $p->title,
                'marketplace' => $q->marketplace === 'ALL' ? ($q->catalog->marketplacesOf($p)[0] ?? 'US') : $q->marketplace,
                'launchDate' => $p->launch_date->toDateString(),
                'daysSinceLaunch' => $days,
                'cumulativeSales' => $cum,
                'cumulativeUnits' => (int) $units,
                'vsBenchmark' => $bench ? round($cum / $bench, 3) : 0,
                'stage' => $days < 45 ? 'launch' : ($days < $this->days() ? 'ramp' : 'established'),
            ];
        }
        usort($launches, fn ($a, $b) => $a['daysSinceLaunch'] <=> $b['daysSinceLaunch']);

        return ['currency' => $q->currency, 'launches' => $launches];
    }

    /** GET /launches/:asin/curve → LaunchCurveResponse, or null for an unknown ASIN */
    public function curveFor(ReportQuery $q, string $asin): ?array
    {
        $p = $q->catalog->find($asin);
        if (! $p || ! $p->launch_date) {
            return null;
        }
        ['curve' => $curve, 'n' => $n] = $this->benchmark($q);
        $c = $this->curve($q, $p);
        $days = range(1, $this->days());

        return [
            'asin' => $p->asin,
            'currency' => $q->currency,
            'days' => $days,
            'launch' => array_map(fn ($i) => $c[$i - 1] ?? null, $days),
            'benchmark' => $curve,
            'benchmarkSampleSize' => $n,
            'milestones' => array_map(fn ($day) => [
                'day' => $day,
                'launch' => $c[$day - 1] ?? null,
                'benchmark' => $curve[$day - 1] ?? 0,
            ], [30, 60, 90]),
        ];
    }
}

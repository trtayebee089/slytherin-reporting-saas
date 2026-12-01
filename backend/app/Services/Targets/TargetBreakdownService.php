<?php

namespace App\Services\Targets;

use App\Enums\Permission;
use App\Models\Client;
use App\Models\TargetFeedback;
use App\Models\TargetParentValue;
use App\Models\TargetPlan;
use App\Models\User;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Targets\Pacing;
use App\Support\Targets\PeriodSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Month breakdown in the layout of the team's "Product Performance" sheet: an account block
 * plus one block per parent ASIN, each with the month's periods (1–10, 11–20, 21–end) and, for
 * every period, the actuals so far, the first 5 days (mid-period checkpoint), the previous
 * window of the same length, the same window last year, and the change against both.
 *
 * Changes compare like with like: an in-progress period is compared with the same number of
 * days of the previous window and of last year, never with their full totals.
 *
 * The account block uses the same totals as every report (imported marketplace totals when the
 * client has them); parent blocks are built from per-ASIN facts, so their sum can differ from
 * the account block when the client's product-level data is incomplete.
 */
class TargetBreakdownService
{
    /** Length of the mid-period checkpoint */
    public const CHECKPOINT_DAYS = 5;

    /**
     * Rows of a block, in the sheet's order. kind: money | count | ratio; direction: whether a
     * rise is good (higher) or bad (lower: costs and TACoS); cost: shown as a negative amount.
     */
    private const METRICS = [
        'sales' => ['Sales', 'money', 'higher', false, false],
        'units' => ['Units', 'count', 'higher', false, false],
        'asp' => ['Avg sales price', 'money', 'higher', false, false],
        'promo' => ['Promo', 'money', 'lower', true, true],
        'refunds' => ['Refund cost', 'money', 'lower', true, true],
        'amazonFees' => ['Amazon fees', 'money', 'lower', true, true],
        'fbaFees' => ['FBA fulfilment fee', 'money', 'lower', true, true],
        'referralFees' => ['Referral fee', 'money', 'lower', true, true],
        'cogs' => ['Cost of goods', 'money', 'lower', true, true],
        'adSpend' => ['PPC spend', 'money', 'lower', true, false],
        'tacos' => ['TACoS', 'ratio', 'lower', false, false],
        // Contribution profit and margin replace net profit and margin (requested by Roger, 1 Dec 2026)
        'contributionProfit' => ['Contribution profit', 'money', 'higher', false, true],
        'contributionMargin' => ['Contribution margin', 'ratio', 'higher', false, true],
        'sessions' => ['Sessions', 'count', 'higher', false, false],
        'conversion' => ['Conversion', 'ratio', 'higher', false, false],
    ];

    /** Rows only the account block shows (the sheet's parent blocks do not split fees) */
    private const ACCOUNT_ONLY = ['fbaFees', 'referralFees'];

    /** Plan metrics whose definition matches a breakdown row (the plan's net profit does not) */
    private const PLAN_METRICS = ['sales', 'units', 'adSpend', 'tacos'];

    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly TargetPerformanceService $tracker,
        private readonly TargetPlanService $plans,
        private readonly ActiveParentList $parentList,
    ) {}

    /**
     * Parent keys narrowed to the client's active parent list (in the list's order of the input,
     * plus listed parents with no data yet). A listed child ASIN counts as its parent, so only
     * parents get blocks. Unchanged when there is no list.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function onlyActive(Client $client, array $keys): array
    {
        $active = $this->parentList->parentKeys($client);
        if (! $active) {
            return $keys;
        }

        return array_values(array_unique([...array_filter($keys, fn ($k) => isset($active[$k])), ...array_map('strval', array_keys($active))]));
    }

    /** @return array<string, mixed> TargetBreakdownResponse */
    public function breakdown(Client $client, User $user, string $marketplace, int $year, int $month): array
    {
        $profit = $user->hasPermission(Permission::ProfitView);
        $keys = array_values(array_filter(array_keys(self::METRICS), fn ($k) => $profit || ! self::METRICS[$k][4]));

        $plan = $this->plans->find($client, $marketplace, $year, $month);
        $periods = $plan
            ? $plan->periods->map(fn ($p) => [
                'number' => $p->period_number,
                'start' => $p->start_date->toDateString(),
                'end' => $p->end_date->toDateString(),
                'days' => PeriodSchedule::daysBetween($p->start_date->toDateString(), $p->end_date->toDateString()),
            ])->values()->all()
            : PeriodSchedule::periods($year, $month);

        $tz = $client->timezone ?: 'UTC';
        $yesterday = CarbonImmutable::now($tz)->subDay()->toDateString();
        $asOf = $this->tracker->asOf($client, $marketplace);
        $monthStart = $periods[0]['start'];
        $monthEnd = $periods[count($periods) - 1]['end'];
        $lastDay = $asOf !== null ? min($asOf, $monthEnd) : null;
        $lyMonthStart = CarbonImmutable::create($year - 1, $month, 1)->toDateString();
        $lyMonthEnd = CarbonImmutable::create($year - 1, $month, 1)->endOfMonth()->toDateString();

        // Every window of every period, as [from, to] (to = null when nothing has elapsed)
        $windows = [];
        $from = $monthStart;
        $monthElapsed = 0;
        foreach ($periods as $p) {
            $s = $p['start'];
            $d = $p['days'];
            $isLast = $p['end'] === $monthEnd;
            $elapsedTo = $lastDay !== null && $lastDay >= $s ? min($p['end'], $lastDay) : null;
            $elapsed = $elapsedTo !== null ? PeriodSchedule::daysBetween($s, $elapsedTo) : 0;
            $monthElapsed += $elapsed;
            $prevFrom = self::add($s, -$d);
            $from = min($from, $prevFrom);
            $checkEnd = min($p['end'], self::add($s, self::CHECKPOINT_DAYS - 1));
            $lyFrom = self::ly($s);
            $lyTo = $isLast ? $lyMonthEnd : self::ly($p['end']);

            $windows[$p['number']] = [
                'period' => $p,
                'state' => Pacing::state($d, $elapsed, $yesterday >= $s),
                'elapsed' => $elapsed,
                'ranges' => [
                    'actual' => [$s, $elapsedTo],
                    'checkpoint' => [$s, $elapsedTo !== null ? min($checkEnd, $elapsedTo) : null],
                    // Only once the whole window has elapsed (an upcoming period's previous window may still be running)
                    'previous' => [$prevFrom, $lastDay !== null && self::add($s, -1) <= $lastDay ? self::add($s, -1) : null],
                    'previousToDate' => [$prevFrom, $elapsed > 0 ? self::add($prevFrom, $elapsed - 1) : null],
                    'ly' => [$lyFrom, $lyTo],
                    'lyToDate' => [$lyFrom, $elapsed > 0 ? min($lyTo, self::add($lyFrom, $elapsed - 1)) : null],
                    'previousLy' => [self::ly($prevFrom), self::ly(self::add($s, -1))],
                ],
                'checkpointRange' => [$s, $checkEnd],
            ];
        }
        $monthRanges = [
            'actual' => [$monthStart, $lastDay !== null && $lastDay >= $monthStart ? $lastDay : null],
            'ly' => [$lyMonthStart, $lyMonthEnd],
            'lyToDate' => [$lyMonthStart, $monthElapsed > 0 ? min($lyMonthEnd, self::add($lyMonthStart, $monthElapsed - 1)) : null],
        ];

        // Two queries per level: this year's days (from the earliest "previous" window) and last year's
        $scope = $this->tracker->scope($client, $marketplace);
        $thisYear = $lastDay !== null ? new DateRange($from, $lastDay) : null;
        $lastYear = new DateRange(self::ly($from), $lyMonthEnd);
        $accountDays = ($thisYear ? $this->metrics->byDay($scope, $thisYear) : []) + $this->metrics->byDay($scope, $lastYear);

        $parentDays = [];
        foreach ([$thisYear, $lastYear] as $range) {
            if (! $range) {
                continue;
            }
            foreach ($this->metrics->byParentAndDay($scope, $range) as $key => $facts) {
                [$parent, $date] = explode('|', $key, 2);
                $parentDays[$parent][substr($date, 0, 10)] = $facts;
            }
        }

        // Forecasts per parent and period; the account forecast is their sum
        $forecasts = $this->forecasts($plan);

        // Active parent list: only these parents are shown, and the account block is their total
        $active = $this->parentList->parentKeys($client);
        if ($active) {
            $forecasts = array_intersect_key($forecasts, $active);
            $parentDays = array_intersect_key($parentDays, $active);
            $accountDays = [];
            foreach ($parentDays as $byDate) {
                foreach ($byDate as $date => $f) {
                    $accountDays[$date] = Facts::add($accountDays[$date] ?? Facts::empty(), $f);
                }
            }
        }
        $accountForecast = [];
        foreach ($forecasts as $byPeriod) {
            foreach ($byPeriod as $n => $f) {
                $accountForecast[$n] = Facts::add($accountForecast[$n] ?? Facts::empty(), $f);
            }
        }

        $accountKeys = $keys;
        $parentKeys = array_values(array_diff($keys, self::ACCOUNT_ONLY));
        $account = $this->block($accountDays, $windows, $monthRanges, $accountKeys, $accountForecast)
            + ['targets' => $this->targets($plan, array_intersect(self::PLAN_METRICS, $keys))];

        // Every parent of the catalog listed in this scope, plus any with data or a forecast
        $keysOfParents = $this->onlyActive($client, array_values(array_unique(array_map('strval', [
            ...$this->catalogParents($client, $scope->marketplaces),
            ...array_keys($parentDays),
            ...array_keys($forecasts),
        ]))));
        $info = $this->parentInfo($client, $keysOfParents, $scope->marketplaces);
        $parents = [];
        foreach ($keysOfParents as $parent) {
            $parents[] = ['key' => $parent] + ($info[$parent] ?? ['asin' => $parent, 'title' => $parent, 'imageUrl' => null, 'stock' => null, 'childCount' => 0])
                + $this->block($parentDays[$parent] ?? [], $windows, $monthRanges, $parentKeys, $forecasts[$parent] ?? []);
        }
        // Biggest first: this month's sales so far, then the forecast, then last year's month, then by name
        $rank = fn ($p) => [$p['month']['actual']['sales'] ?? 0, $p['month']['forecast']['sales'] ?? 0, $p['month']['ly']['sales'] ?? 0];
        usort($parents, fn ($a, $b) => ($rank($b) <=> $rank($a)) ?: strcasecmp($a['title'], $b['title']));

        return [
            'month' => PeriodSchedule::monthKey($year, $month),
            'marketplace' => $marketplace,
            'currency' => TargetPlanService::currencyFor($client, $marketplace),
            'asOf' => $asOf,
            'dataThrough' => $this->tracker->dataThrough($client, $marketplace),
            'lastUpdatedAt' => $this->tracker->lastUpdatedAt($client, $marketplace),
            'timezone' => $tz,
            'checkpointDays' => self::CHECKPOINT_DAYS,
            'hasForecast' => $forecasts !== [],
            'feedbackSide' => TargetFeedback::sideOf($user),
            'feedback' => $this->feedback($plan),
            'accountSource' => $active ? 'active_parents' : ($this->metrics->hasImported($client->id) ? 'imported' : 'products'),
            'activeParents' => count($active),
            'metrics' => array_map(fn ($k) => $this->definition($k, in_array($k, self::ACCOUNT_ONLY, true)), $keys),
            'periods' => array_values(array_map(fn ($w) => [
                'number' => $w['period']['number'],
                'start' => $w['period']['start'],
                'end' => $w['period']['end'],
                'days' => $w['period']['days'],
                'state' => $w['state'],
                'elapsedDays' => $w['elapsed'],
                'checkpoint' => ['from' => $w['checkpointRange'][0], 'to' => $w['checkpointRange'][1]],
                'previous' => ['from' => $w['ranges']['previous'][0], 'to' => $w['ranges']['previous'][1]],
                'ly' => ['from' => $w['ranges']['ly'][0], 'to' => $w['ranges']['ly'][1]],
                'previousLy' => ['from' => $w['ranges']['previousLy'][0], 'to' => $w['ranges']['previousLy'][1]],
            ], $windows)),
            'monthLy' => ['from' => $lyMonthStart, 'to' => $lyMonthEnd],
            'account' => $account,
            'parents' => $parents,
        ];
    }

    /**
     * One block: per period the values of each window and the changes, plus the month.
     *
     * @param  array<string, array<string, float>>  $days  date => facts
     */
    private function block(array $days, array $windows, array $monthRanges, array $keys, array $forecast = []): array
    {
        $periods = [];
        $monthForecast = null;
        $monthComplete = true;
        foreach ($windows as $number => $w) {
            $v = [];
            foreach ($w['ranges'] as $name => [$from, $to]) {
                $v[$name] = $to !== null ? $this->values($this->sum($days, $from, $to), $keys) : null;
            }
            $fc = isset($forecast[$number]) ? $this->forecastValues($forecast[$number], $keys) : null;
            if (isset($forecast[$number])) {
                $monthForecast = Facts::add($monthForecast ?? Facts::empty(), $forecast[$number]);
            }
            // WoW and YoY use the prediction while actual data is pending and switch to the actual
            // once the whole period is loaded; actual vs forecast stays empty until then
            $complete = $w['state'] === Pacing::COMPLETED;
            $monthComplete = $monthComplete && $complete;
            $basis = $complete ? $v['actual'] : $fc;
            $periods[] = [
                'number' => $number,
                'basis' => $basis === null ? null : ($complete ? 'actual' : 'prediction'),
                'forecast' => $fc,
                'vsForecast' => $complete ? $this->ratioTo($v['actual'], $fc, $keys) : null,
                'actual' => $v['actual'],
                'checkpoint' => $v['checkpoint'],
                'previous' => $v['previous'],
                'previousLy' => $v['previousLy'],
                'ly' => $v['ly'],
                'wow' => $this->changes($basis, $v['previous'], $keys),
                'yoy' => $this->changes($basis, $v['ly'], $keys),
            ];
        }
        $m = [];
        foreach ($monthRanges as $name => [$from, $to]) {
            $m[$name] = $to !== null ? $this->values($this->sum($days, $from, $to), $keys) : null;
        }

        $mf = $monthForecast !== null ? $this->forecastValues($monthForecast, $keys) : null;
        $monthBasis = $monthComplete ? $m['actual'] : $mf;

        return [
            'periods' => $periods,
            'month' => [
                'basis' => $monthBasis === null ? null : ($monthComplete ? 'actual' : 'prediction'),
                'actual' => $m['actual'],
                'forecast' => $mf,
                'vsForecast' => $monthComplete ? $this->ratioTo($m['actual'], $mf, $keys) : null,
                'ly' => $m['ly'],
                'yoy' => $this->changes($monthBasis, $m['ly'], $keys),
            ],
        ];
    }

    /** @param array<string, array<string, float>> $days */
    private function sum(array $days, string $from, string $to): array
    {
        $out = Facts::empty();
        foreach ($days as $date => $f) {
            if ($date >= $from && $date <= $to) {
                $out = Facts::add($out, $f);
            }
        }

        return $out;
    }

    /** @return array<string, float|null> */
    private function values(array $f, array $keys): array
    {
        $safe = fn (float $n, float $d) => $d != 0.0 ? $n / $d : null;
        $fees = $f['referralFees'] + $f['fbaFees'] + $f['storage'];
        // The sheet's contribution profit: sales − promo − refund cost − Amazon fees − COGS − advertising
        $contribution = $f['sales'] - $f['promo'] - $f['refunds'] - $fees - $f['cogs'] - $f['adSpend'];
        $all = [
            'sales' => $f['sales'],
            'units' => $f['units'],
            'asp' => $safe($f['sales'], $f['units']),
            'promo' => $f['promo'],
            'refunds' => $f['refunds'],
            'amazonFees' => $fees,
            'fbaFees' => $f['fbaFees'],
            'referralFees' => $f['referralFees'],
            'cogs' => $f['cogs'],
            'adSpend' => $f['adSpend'],
            'tacos' => $safe($f['adSpend'], $f['sales']),
            'contributionProfit' => $contribution,
            'contributionMargin' => $safe($contribution, $f['sales']),
            'sessions' => $f['sessions'],
            'conversion' => $safe($f['units'], $f['sessions']),
        ];
        $out = [];
        foreach ($keys as $k) {
            $x = $all[$k];
            $out[$k] = $x === null ? null : round($x, self::METRICS[$k][1] === 'ratio' ? 4 : 2);
        }

        return $out;
    }

    /**
     * Relative change for amounts and counts (0.12 = +12 %); for ratios the difference in
     * points (0.012 = +1.2 pts). Null when there is nothing to compare with.
     */
    private function changes(?array $cur, ?array $base, array $keys): ?array
    {
        if ($cur === null || $base === null) {
            return null;
        }
        $out = [];
        foreach ($keys as $k) {
            $c = $cur[$k];
            $b = $base[$k];
            if ($c === null || $b === null) {
                $out[$k] = null;
            } elseif (self::METRICS[$k][1] === 'ratio') {
                $out[$k] = round($c - $b, 4);
            } else {
                $out[$k] = $b != 0.0 ? round($c / $b - 1, 4) : null;
            }
        }

        return $out;
    }

    /**
     * The plan's targets for the rows defined the same way: per period and for the month
     * (TACoS for the month from the summed ad spend and sales targets).
     */
    private function targets(?TargetPlan $plan, array $keys): ?array
    {
        if (! $plan || ! $keys) {
            return null;
        }
        $numbers = $plan->periods->pluck('period_number', 'id');
        $periods = [];
        foreach ($plan->values as $v) {
            if (in_array($v->metric, $keys, true) && isset($numbers[$v->target_period_id])) {
                $periods[$numbers[$v->target_period_id]][$v->metric] = (float) $v->value;
            }
        }
        if (! $periods) {
            return null;
        }
        ksort($periods);
        $month = [];
        foreach (['sales', 'units', 'adSpend'] as $k) {
            $vals = array_filter(array_column($periods, $k), fn ($x) => $x !== null);
            if (in_array($k, $keys, true) && count($vals) === count($periods)) {
                $month[$k] = array_sum($vals);
            }
        }
        if (in_array('tacos', $keys, true) && isset($month['adSpend'], $month['sales']) && $month['sales'] > 0) {
            $month['tacos'] = round($month['adSpend'] / $month['sales'], 4);
        }

        return ['periods' => (object) $periods, 'month' => (object) $month];
    }

    /**
     * Title, image, child count and current stock of each parent bucket. A bucket without a
     * parent row (a standalone product, or a parent ASIN missing from the catalog) uses its
     * first child's details.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $marketplaces
     * @return array<string, array<string, mixed>>
     */
    public function parentInfo(Client $client, array $keys, array $marketplaces): array
    {
        if (! $keys) {
            return [];
        }
        $products = DB::table('products as p')
            ->where('p.client_id', $client->id)
            ->where(fn ($q) => $q->whereIn('p.asin', $keys)->orWhereIn('p.parent_asin', $keys))
            ->orderBy('p.id')
            ->get(['p.id', 'p.asin', 'p.parent_asin', 'p.is_parent', 'p.title', 'p.short_title', 'p.image_url']);

        $snapshot = DB::table('inventory_snapshots')->where('client_id', $client->id)->max('snapshot_date');
        $stock = $snapshot
            ? DB::table('inventory_snapshots')->where('client_id', $client->id)->where('snapshot_date', $snapshot)
                ->whereIn('marketplace', $marketplaces)->groupBy('product_id')
                ->selectRaw('product_id, SUM(available) AS available')->pluck('available', 'product_id')->all()
            : [];

        $out = [];
        foreach ($keys as $key) {
            $own = $products->firstWhere('asin', $key);
            $children = $products->filter(fn ($p) => $p->parent_asin === $key)->values();
            $members = $children->isNotEmpty() ? $children : collect($own ? [$own] : []);
            $first = $members->first();
            $named = $own ?? $first;
            $hasStock = $members->contains(fn ($p) => isset($stock[$p->id]));
            $out[$key] = [
                'asin' => $key,
                'title' => $named ? ($named->short_title ?: $named->title) : $key,
                'imageUrl' => $own->image_url ?? $members->firstWhere('image_url', '!=', null)?->image_url,
                'stock' => $hasStock ? (int) $members->sum(fn ($p) => (int) ($stock[$p->id] ?? 0)) : null,
                'childCount' => $children->count(),
            ];
        }

        return $out;
    }

    /**
     * Every feedback slot with text: account ('' parent → null) or parent, period (0 → null for
     * the month), and each side's text.
     *
     * @return list<array<string, mixed>>
     */
    private function feedback(?TargetPlan $plan): array
    {
        if (! $plan) {
            return [];
        }
        $slots = [];
        foreach (TargetFeedback::query()->where('target_plan_id', $plan->id)->orderBy('id')->get() as $f) {
            $key = $f->parent_asin.'|'.$f->period_number;
            $slots[$key] ??= [
                'parent' => $f->parent_asin !== '' ? $f->parent_asin : null,
                'period' => $f->period_number ?: null,
                'team' => null,
                'client' => null,
            ];
            $slots[$key][$f->side] = [
                'body' => $f->body,
                'by' => $f->user_name,
                'at' => $f->updated_at?->toIso8601ZuluString(),
            ];
        }

        return array_values($slots);
    }

    /** Save (or with an empty body remove) the user's side of one feedback slot */
    public function saveFeedback(Client $client, User $user, string $marketplace, int $year, int $month, ?string $parent, ?int $period, ?string $body): void
    {
        $plan = $this->plans->find($client, $marketplace, $year, $month);
        if (! $plan) {
            $this->plans->create($client, $user, ['marketplace' => $marketplace, 'month' => PeriodSchedule::monthKey($year, $month)]);
            $plan = $this->plans->find($client, $marketplace, $year, $month);
        }
        $slot = ['target_plan_id' => $plan->id, 'parent_asin' => (string) $parent, 'period_number' => (int) $period, 'side' => TargetFeedback::sideOf($user)];
        $text = trim((string) $body);
        if ($text === '') {
            TargetFeedback::query()->where($slot)->delete();

            return;
        }
        TargetFeedback::query()->updateOrCreate($slot, ['body' => $text, 'user_id' => $user->id, 'user_name' => $user->name]);
    }

    /**
     * Forecast facts per parent and period. Amazon fees are stored as one figure, so they are
     * carried as FBA fees and the fee split / contribution rows stay empty for forecasts.
     *
     * @return array<string, array<int, array<string, float>>>
     */
    private function forecasts(?TargetPlan $plan): array
    {
        if (! $plan) {
            return [];
        }
        $map = [
            'sales' => 'sales', 'units' => 'units', 'promo' => 'promo', 'refunds' => 'refunds',
            'amazonFees' => 'fbaFees', 'cogs' => 'cogs', 'adSpend' => 'adSpend', 'sessions' => 'sessions',
        ];
        $out = [];
        foreach (TargetParentValue::query()->where('target_plan_id', $plan->id)->get() as $v) {
            $field = $map[$v->metric] ?? null;
            if ($field === null) {
                continue;
            }
            $out[$v->parent_asin][$v->period_number] ??= Facts::empty();
            $out[$v->parent_asin][$v->period_number][$field] += (float) $v->value;
        }

        return $out;
    }

    private function forecastValues(array $facts, array $keys): array
    {
        $v = $this->values($facts, $keys);
        // Forecast fees are one figure: the split stays empty, the contribution uses the total
        foreach (['fbaFees', 'referralFees'] as $k) {
            if (array_key_exists($k, $v)) {
                $v[$k] = null;
            }
        }

        return $v;
    }

    /** Actual divided by forecast per metric (the sheet's "Actual vs. Forecast"); null without a forecast */
    private function ratioTo(?array $actual, ?array $forecast, array $keys): ?array
    {
        if ($actual === null || $forecast === null) {
            return null;
        }
        $out = [];
        foreach ($keys as $k) {
            $a = $actual[$k] ?? null;
            $f = $forecast[$k] ?? null;
            $out[$k] = $a !== null && $f !== null && $f != 0.0 ? round($a / $f, 4) : null;
        }

        return $out;
    }

    /**
     * Parent buckets of the products listed in these marketplaces (children under their parent
     * ASIN, standalone products under their own).
     *
     * @param  list<string>  $marketplaces
     * @return list<string>
     */
    public function catalogParents(Client $client, array $marketplaces): array
    {
        return DB::table('products as p')
            ->where('p.client_id', $client->id)
            ->where('p.is_parent', false)
            ->whereExists(fn ($q) => $q->from('product_marketplaces as pm')->whereColumn('pm.product_id', 'p.id')->whereIn('pm.marketplace', $marketplaces))
            ->selectRaw(MetricsRepository::PARENT_KEY.' AS bucket')
            ->distinct()
            ->pluck('bucket')
            ->map(fn ($b) => (string) $b)
            ->all();
    }

    /** @return array<string, mixed> TargetBreakdownMetricDef */
    private function definition(string $key, bool $accountOnly): array
    {
        [$label, $kind, $direction, $cost] = self::METRICS[$key];

        return compact('key', 'label', 'kind', 'direction', 'cost', 'accountOnly');
    }

    private static function add(string $date, int $days): string
    {
        return CarbonImmutable::parse($date)->addDays($days)->toDateString();
    }

    /** The same calendar day last year (29 Feb → 28 Feb) */
    private static function ly(string $date): string
    {
        return CarbonImmutable::parse($date)->subYearNoOverflow()->toDateString();
    }
}

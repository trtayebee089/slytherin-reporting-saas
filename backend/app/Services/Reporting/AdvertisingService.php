<?php

namespace App\Services\Reporting;

use App\Support\Reporting\Calc;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Advertising. Page-level KPIs come from the ASIN fact table (so they reconcile with Sales and
 * Profit); the campaign tables roll up target and search-term metrics from the Ads reports.
 */
class AdvertisingService
{
    private const TYPES = ['SP', 'SB', 'SD'];

    public function __construct(private readonly MetricsRepository $metrics) {}

    /** Campaigns in scope: client, marketplaces and (when filtering by ASIN) advertised products */
    private function campaigns(ReportQuery $q): Collection
    {
        $query = DB::table('ad_campaigns')
            ->where('client_id', $q->client->id)
            ->whereIn('marketplace', $q->mps);
        if ($q->productIds !== null) {
            $query->whereIn('id', DB::table('ad_campaign_products')->whereIn('product_id', $q->productIds ?: [0])->select('ad_campaign_id'));
        }

        return $query->orderBy('id')->get()->keyBy('id');
    }

    private static function emptyAd(): array
    {
        return ['impressions' => 0.0, 'clicks' => 0.0, 'spend' => 0.0, 'sales' => 0.0, 'orders' => 0.0];
    }

    /**
     * Sum a metrics table by an id column over a range, converting money when needed.
     *
     * @return array<int, array<string, float>>
     */
    private function sumBy(string $table, string $idColumn, array $campaignIds, ?DateRange $range, bool $toUsd, ?string $groupBy = null): array
    {
        if (! $range || ! $campaignIds) {
            return [];
        }
        $rate = $toUsd ? ' * mk.usd_rate' : '';
        $group = $groupBy ?? "t.$idColumn";
        $query = DB::table("$table as t")
            ->whereIn('t.ad_campaign_id', $campaignIds)
            ->whereBetween('t.date', [$range->from, $range->to])
            ->selectRaw("$group AS id, SUM(t.impressions) AS impressions, SUM(t.clicks) AS clicks, SUM(t.spend$rate) AS spend, SUM(t.sales$rate) AS sales, SUM(t.orders) AS orders")
            ->groupByRaw($group);
        if ($toUsd) {
            $query->join('ad_campaigns as c', 'c.id', '=', 't.ad_campaign_id')->join('marketplaces as mk', 'mk.code', '=', 'c.marketplace');
        }
        $out = [];
        foreach ($query->get() as $r) {
            $out[(int) $r->id] = [
                'impressions' => (float) $r->impressions,
                'clicks' => (float) $r->clicks,
                'spend' => (float) $r->spend,
                'sales' => (float) $r->sales,
                'orders' => (float) $r->orders,
            ];
        }

        return $out;
    }

    private static function addAd(array $a, array $b): array
    {
        foreach ($a as $k => $v) {
            $a[$k] = $v + $b[$k];
        }

        return $a;
    }

    private function perf(array $f, ?array $prev, bool $hasPrev): array
    {
        return [
            'impressions' => (int) round($f['impressions']),
            'clicks' => (int) round($f['clicks']),
            'spend' => round($f['spend'], 2),
            'sales' => round($f['sales'], 2),
            'orders' => (int) round($f['orders']),
            'ctr' => $f['impressions'] ? round($f['clicks'] / $f['impressions'], 4) : 0,
            'cpc' => $f['clicks'] ? round($f['spend'] / $f['clicks'], 2) : 0,
            'acos' => $f['sales'] ? round($f['spend'] / $f['sales'], 4) : 0,
            'roas' => $f['spend'] ? round($f['sales'] / $f['spend'], 2) : 0,
            'conversionRate' => $f['clicks'] ? round($f['orders'] / $f['clicks'], 4) : 0,
            'spendChange' => $hasPrev ? Calc::change($f['spend'], $prev['spend'] ?? 0.0) : null,
            'salesChange' => $hasPrev ? Calc::change($f['sales'], $prev['sales'] ?? 0.0) : null,
        ];
    }

    /** GET /advertising → AdvertisingResponse */
    public function overview(ReportQuery $q): array
    {
        $daily = $this->metrics->byDay($q->scope, $q->current);
        $prevDaily = $q->comparison ? $this->metrics->byDay($q->scope, $q->comparison) : [];
        $cur = Facts::sum($daily);
        $prev = $q->comparison ? Facts::sum($prevDaily) : null;

        $campaigns = $this->campaigns($q);
        $ids = $campaigns->keys()->all();
        $toUsd = $q->scope->toUsd;

        // Wasted spend: targets that spent without a sale, and search terms that spent without a
        // sale under targets that do convert
        $targetFacts = $this->sumBy('ad_target_daily_metrics', 'ad_target_id', $ids, $q->current, $toUsd);
        $termFacts = $this->sumBy('ad_search_term_daily_metrics', 'ad_search_term_id', $ids, $q->current, $toUsd);
        $targets = DB::table('ad_targets')->whereIn('ad_campaign_id', $ids ?: [0])->get()->keyBy('id');
        $terms = DB::table('ad_search_terms')->whereIn('ad_campaign_id', $ids ?: [0])->get();

        $wasted = [];
        foreach ($targetFacts as $id => $f) {
            if ($f['spend'] > 1 && $f['sales'] == 0 && isset($targets[$id])) {
                $c = $campaigns[$targets[$id]->ad_campaign_id];
                $wasted[] = ['id' => (string) $id, 'level' => 'target', 'text' => $targets[$id]->text, 'campaignId' => (string) $c->id, 'campaignName' => $c->name, 'marketplace' => $c->marketplace, 'spend' => round($f['spend'], 2), 'clicks' => (int) round($f['clicks'])];
            }
        }
        foreach ($terms as $term) {
            $tf = $termFacts[$term->id] ?? null;
            $parent = $targetFacts[$term->ad_target_id] ?? null;
            if ($tf && $parent && $parent['sales'] > 0 && $tf['spend'] > 1 && $tf['sales'] == 0) {
                $c = $campaigns[$term->ad_campaign_id];
                $wasted[] = ['id' => 'st'.$term->id, 'level' => 'search_term', 'text' => $term->text, 'campaignId' => (string) $c->id, 'campaignName' => $c->name, 'marketplace' => $c->marketplace, 'spend' => round($tf['spend'], 2), 'clicks' => (int) round($tf['clicks'])];
            }
        }
        usort($wasted, fn ($a, $b) => $b['spend'] <=> $a['spend']);

        // Month-to-date pacing (local currency) for the month containing the last data day
        $month = substr($q->anchor, 0, 7);
        $daysInMonth = Period::daysInMonth($month);
        $mtd = new DateRange($month.'-01', $q->anchor);
        $elapsed = Period::length($mtd) / $daysInMonth;
        $mtdSpend = $this->sumBy('ad_target_daily_metrics', 'ad_campaign_id', $ids, $mtd, false, 't.ad_campaign_id');
        $pacing = [];
        foreach ($campaigns->where('status', 'enabled') as $c) {
            $monthly = (float) $c->daily_budget * $daysInMonth;
            $spend = $mtdSpend[$c->id]['spend'] ?? 0.0;
            $pace = $monthly ? $spend / ($monthly * $elapsed) : 0;
            $pacing[] = [
                'campaignId' => (string) $c->id,
                'campaignName' => $c->name,
                'type' => $c->type,
                'marketplace' => $c->marketplace,
                'monthlyBudget' => round($monthly, 2),
                'spendMtd' => round($spend, 2),
                'elapsed' => round($elapsed, 4),
                'pace' => round($pace, 4),
                'status' => $pace > 1.05 ? 'over' : ($pace < 0.85 ? 'under' : 'on_pace'),
            ];
        }
        usort($pacing, fn ($a, $b) => abs($b['pace'] - 1) <=> abs($a['pace'] - 1));

        $dailyRows = [];
        foreach (Period::eachDay($q->current) as $date) {
            $f = $daily[$date] ?? Facts::empty();
            $dailyRows[] = [
                'date' => $date,
                'spend' => ['SP' => round($f['spSpend'], 2), 'SB' => round($f['sbSpend'], 2), 'SD' => round($f['sdSpend'], 2)],
                'sales' => ['SP' => round($f['spSales'], 2), 'SB' => round($f['sbSales'], 2), 'SD' => round($f['sdSales'], 2)],
                'totalSales' => round($f['sales'], 2),
            ];
        }

        return [
            'period' => $q->periodContext(),
            'kpis' => [
                'spend' => Calc::kpi('adSpend', $cur, $prev, $daily, $q->current),
                'adSales' => Calc::kpi('adSales', $cur, $prev, $daily, $q->current),
                'acos' => Calc::kpi('acos', $cur, $prev, $daily, $q->current, 4),
                'roas' => Calc::kpi('roas', $cur, $prev, $daily, $q->current),
                'tacos' => Calc::kpi('tacos', $cur, $prev, $daily, $q->current, 4),
                'cpc' => Calc::kpi('cpc', $cur, $prev, $daily, $q->current),
                'ctr' => Calc::kpi('ctr', $cur, $prev, $daily, $q->current, 4),
            ],
            'daily' => $dailyRows,
            'byType' => array_map(function ($type) use ($cur) {
                $spend = $cur[strtolower($type).'Spend'];
                $sales = $cur[strtolower($type).'Sales'];

                return ['type' => $type, 'spend' => round($spend, 2), 'sales' => round($sales, 2), 'acos' => $sales ? round($spend / $sales, 4) : 0];
            }, self::TYPES),
            'budgetPacing' => $pacing,
            'wastedSpend' => array_slice($wasted, 0, 20),
            'wastedTotal' => round(array_sum(array_map(fn ($w) => $w['level'] === 'target' ? $w['spend'] : 0, $wasted)), 2),
        ];
    }

    /**
     * GET /advertising/{campaigns|ad-groups|targets|search-terms}
     *
     * @param  'campaigns'|'ad-groups'|'targets'|'search-terms'  $level
     */
    public function table(ReportQuery $q, string $level): array
    {
        $statuses = $q->csv('status');
        $types = $q->csv('type');
        $minSpend = (float) ($q->param('minSpend') ?? 0);
        $search = mb_strtolower((string) $q->param('search'));
        $campaignId = $q->param('campaignId');

        $campaigns = $this->campaigns($q);
        if ($types) {
            $campaigns = $campaigns->filter(fn ($c) => in_array($c->type, $types, true));
        }
        if ($campaignId !== null) {
            $campaigns = $campaigns->filter(fn ($c) => (string) $c->id === $campaignId);
        }
        $ids = $campaigns->keys()->all();
        $has = (bool) $q->comparison;
        $toUsd = $q->scope->toUsd;

        $targetsCur = $this->sumBy('ad_target_daily_metrics', 'ad_target_id', $ids, $q->current, $toUsd);
        $targetsPrev = $this->sumBy('ad_target_daily_metrics', 'ad_target_id', $ids, $q->comparison, $toUsd);
        $targets = DB::table('ad_targets')->whereIn('ad_campaign_id', $ids ?: [0])->orderBy('id')->get();

        $rows = [];
        if ($level === 'campaigns' || $level === 'ad-groups') {
            $byKey = fn (array $facts, string $col) => $targets->groupBy($col)->map(
                fn ($list) => $list->reduce(fn ($acc, $t) => self::addAd($acc, $facts[$t->id] ?? self::emptyAd()), self::emptyAd())
            );
            if ($level === 'campaigns') {
                $cur = $byKey($targetsCur, 'ad_campaign_id');
                $prev = $byKey($targetsPrev, 'ad_campaign_id');
                foreach ($campaigns as $c) {
                    $rows[] = [
                        'id' => (string) $c->id,
                        'name' => $c->name,
                        'type' => $c->type,
                        'status' => $c->status,
                        'marketplace' => $c->marketplace,
                        'dailyBudget' => (float) $c->daily_budget,
                        'targeting' => $c->targeting,
                    ] + $this->perf($cur[$c->id] ?? self::emptyAd(), $prev[$c->id] ?? null, $has);
                }
            } else {
                $cur = $byKey($targetsCur, 'ad_group_id');
                $prev = $byKey($targetsPrev, 'ad_group_id');
                $groups = DB::table('ad_groups')->whereIn('ad_campaign_id', $ids ?: [0])->orderBy('id')->get();
                foreach ($groups as $g) {
                    $c = $campaigns[$g->ad_campaign_id];
                    $rows[] = [
                        'id' => (string) $g->id,
                        'name' => $g->name,
                        'campaignId' => (string) $c->id,
                        'campaignName' => $c->name,
                        'type' => $c->type,
                        'status' => $c->status === 'enabled' ? $g->status : $c->status,
                        'marketplace' => $c->marketplace,
                        'defaultBid' => (float) $g->default_bid,
                    ] + $this->perf($cur[$g->id] ?? self::emptyAd(), $prev[$g->id] ?? null, $has);
                }
            }
        } elseif ($level === 'targets') {
            foreach ($targets as $t) {
                $c = $campaigns[$t->ad_campaign_id];
                $rows[] = [
                    'id' => (string) $t->id,
                    'text' => $t->text,
                    'matchType' => $t->match_type,
                    'adGroupId' => (string) $t->ad_group_id,
                    'campaignId' => (string) $c->id,
                    'campaignName' => $c->name,
                    'type' => $c->type,
                    'status' => $c->status === 'enabled' ? $t->status : $c->status,
                    'marketplace' => $c->marketplace,
                    'bid' => (float) $t->bid,
                ] + $this->perf($targetsCur[$t->id] ?? self::emptyAd(), $targetsPrev[$t->id] ?? null, $has);
            }
        } else {
            $termsCur = $this->sumBy('ad_search_term_daily_metrics', 'ad_search_term_id', $ids, $q->current, $toUsd);
            $termsPrev = $this->sumBy('ad_search_term_daily_metrics', 'ad_search_term_id', $ids, $q->comparison, $toUsd);
            $targetsById = $targets->keyBy('id');
            $terms = DB::table('ad_search_terms')->whereIn('ad_campaign_id', $ids ?: [0])->orderBy('id')->get();
            foreach ($terms as $term) {
                $c = $campaigns[$term->ad_campaign_id];
                $t = $targetsById[$term->ad_target_id] ?? null;
                $rows[] = [
                    'id' => (string) $term->id,
                    'searchTerm' => $term->text,
                    'targetId' => (string) $term->ad_target_id,
                    'targetText' => $t->text ?? '',
                    'campaignId' => (string) $c->id,
                    'campaignName' => $c->name,
                    'type' => $c->type,
                    'marketplace' => $c->marketplace,
                ] + $this->perf($termsCur[$term->id] ?? self::emptyAd(), $termsPrev[$term->id] ?? null, $has);
            }
        }

        $rows = array_values(array_filter($rows, function ($r) use ($statuses, $minSpend, $search) {
            if ($statuses && isset($r['status']) && ! in_array($r['status'], $statuses, true)) {
                return false;
            }
            if ($minSpend && $r['spend'] < $minSpend) {
                return false;
            }
            if ($search !== '') {
                $text = mb_strtolower($r['name'] ?? $r['text'] ?? $r['searchTerm'] ?? '');
                if (! str_contains($text, $search)) {
                    return false;
                }
            }

            return true;
        }));

        return Calc::paginate(Calc::sortRows($rows, $q->sort, 'spend'), $q->page, $q->pageSize);
    }
}

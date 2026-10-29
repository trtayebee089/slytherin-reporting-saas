<?php

namespace App\Services\Collaboration;

use App\Models\AskQuery;
use App\Models\User;
use App\Services\Reporting\InventoryService;
use App\Support\Reporting\Calc;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\ReportQuery;

/**
 * Ask the Data, rule-based: the question is matched to one of five intents (top products,
 * TACoS by marketplace, stock risk, marketplace comparison, daily trend) and answered from the
 * persisted data with the current filters. There is no language model behind this yet; an
 * AI-backed version is a separate workstream (see docs/architecture.md).
 */
class AskService
{
    public const SUGGESTIONS = [
        'What were my top 5 products by sales?',
        'How did TACoS trend by marketplace?',
        'Show daily sales for this period',
        'Which products are at risk of stocking out?',
        'Compare sales by marketplace',
    ];

    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly InventoryService $inventory,
    ) {}

    public static function intent(string $question): string
    {
        $t = mb_strtolower($question);

        return match (true) {
            (bool) preg_match('/top|best|product/', $t) && ! str_contains($t, 'stock') => 'top_products',
            (bool) preg_match('/tacos|acos|ad spend/', $t) => 'tacos_by_marketplace',
            (bool) preg_match('/stock|inventory|run out/', $t) => 'stock_risk',
            (bool) preg_match('/marketplace|compare|country/', $t) => 'marketplace_compare',
            default => 'daily_sales',
        };
    }

    /** POST /ask → AskResponse */
    public function answer(ReportQuery $q, string $question, User $user): array
    {
        $intent = self::intent($question);
        $log = AskQuery::create([
            'client_id' => $q->client->id,
            'user_id' => $user->id,
            'question' => mb_substr($question, 0, 500),
            'intent' => $intent,
            'created_at' => now(),
        ]);

        $cur = $q->currency;
        $where = "client = '{$q->client->slug}' AND date BETWEEN '{$q->current->from}' AND '{$q->current->to}'"
            .($q->marketplace === 'ALL' ? '' : " AND marketplace = '{$q->marketplace}'");
        $whereAllMps = "client = '{$q->client->slug}' AND date BETWEEN '{$q->current->from}' AND '{$q->current->to}'";
        $base = [
            'id' => 'ask_'.$log->id,
            'question' => $question,
            'currency' => $cur,
            'suggestions' => array_slice(array_values(array_filter(self::SUGGESTIONS, fn ($s) => mb_strtolower($s) !== mb_strtolower($question))), 0, 3),
        ];

        switch ($intent) {
            case 'top_products':
                $rows = [];
                foreach ($this->metrics->byAsin($q->scope, $q->current) as $asin => $f) {
                    $p = $q->catalog->find($asin);
                    $rows[] = ['asin' => $asin, 'title' => $p?->shortTitle() ?? $asin, 'sales' => round($f['sales'], 2), 'units' => (int) $f['units'], 'tacos' => round(Facts::tacos($f), 4)];
                }
                usort($rows, fn ($a, $b) => $b['sales'] <=> $a['sales']);
                $rows = array_slice($rows, 0, 5);

                return $base + [
                    'answer' => $rows
                        ? "Your top product was {$rows[0]['title']} with ".Calc::money($rows[0]['sales'], $cur).' in sales. The top '.count($rows).' together made '.Calc::money(array_sum(array_column($rows, 'sales')), $cur).'.'
                        : 'There are no sales in this period yet.',
                    'visualization' => [
                        'type' => 'table',
                        'columns' => [
                            ['key' => 'title', 'label' => 'Product', 'format' => 'text'],
                            ['key' => 'asin', 'label' => 'ASIN', 'format' => 'text'],
                            ['key' => 'sales', 'label' => 'Sales', 'format' => 'money'],
                            ['key' => 'units', 'label' => 'Units', 'format' => 'number'],
                            ['key' => 'tacos', 'label' => 'TACoS', 'format' => 'percent'],
                        ],
                        'rows' => $rows,
                    ],
                    'query' => "SELECT asin, title, SUM(sales) AS sales, SUM(units) AS units, SUM(ad_spend)/SUM(sales) AS tacos\nFROM daily_product_metrics\nWHERE $where\nGROUP BY asin, title\nORDER BY sales DESC\nLIMIT 5;",
                ];

            case 'tacos_by_marketplace':
                $ceiling = (float) config('zonalytics.reporting.tacos_ceiling');
                $per = [];
                foreach ($q->client->marketplaceCodes() as $mp) {
                    $per[$mp] = $this->metrics->totals($q->scope->withMarketplaces([$mp], false), $q->current);
                }
                $above = array_keys(array_filter($per, fn ($f) => Facts::tacos($f) > $ceiling));

                return $base + [
                    'answer' => 'TACoS was '.implode(', ', array_map(fn ($mp, $f) => Calc::pct(Facts::tacos($f))." in $mp", array_keys($per), $per)).'. '
                        .($above ? implode(' and ', $above) : 'No marketplace').' ran above the '.Calc::pct($ceiling).' ceiling.',
                    'visualization' => [
                        'type' => 'bar',
                        'xLabel' => 'Marketplace',
                        'yFormat' => 'percent',
                        'categories' => array_keys($per),
                        'series' => [['name' => 'TACoS', 'data' => array_values(array_map(fn ($f) => round(Facts::tacos($f), 4), $per))]],
                    ],
                    'query' => "SELECT marketplace, SUM(ad_spend)/SUM(sales) AS tacos\nFROM daily_product_metrics\nWHERE $whereAllMps\nGROUP BY marketplace;",
                ];

            case 'stock_risk':
                $rows = array_filter($this->inventory->rowsFor($q), fn ($r) => $r['daysOfCover'] !== null);
                usort($rows, fn ($a, $b) => $a['daysOfCover'] <=> $b['daysOfCover']);
                $rows = array_map(fn ($r) => [
                    'title' => $q->catalog->find($r['asin'])?->shortTitle() ?? $r['title'],
                    'marketplace' => $r['marketplace'],
                    'available' => $r['available'],
                    'daysOfCover' => (int) round($r['daysOfCover']),
                    'stockout' => $r['projectedStockout'] ? date('M j', strtotime($r['projectedStockout'])) : '—',
                    'restock' => $r['suggestedRestock'],
                ], array_slice($rows, 0, 8));
                $cfg = config('zonalytics.reporting');

                return $base + [
                    'answer' => count(array_filter($rows, fn ($r) => $r['daysOfCover'] < 14))." products are under 14 days of cover. Restock suggestions assume a {$cfg['lead_time_days']}-day lead time and {$cfg['target_cover_days']} days target cover.",
                    'visualization' => [
                        'type' => 'table',
                        'columns' => [
                            ['key' => 'title', 'label' => 'Product', 'format' => 'text'],
                            ['key' => 'marketplace', 'label' => 'MP', 'format' => 'text'],
                            ['key' => 'available', 'label' => 'Available', 'format' => 'number'],
                            ['key' => 'daysOfCover', 'label' => 'Days cover', 'format' => 'number'],
                            ['key' => 'stockout', 'label' => 'Stockout', 'format' => 'text'],
                            ['key' => 'restock', 'label' => 'Restock qty', 'format' => 'number'],
                        ],
                        'rows' => $rows,
                    ],
                    'query' => "SELECT asin, marketplace, available, days_of_cover\nFROM inventory_snapshots\nWHERE client = '{$q->client->slug}'\nORDER BY days_of_cover ASC\nLIMIT 10;",
                ];

            case 'marketplace_compare':
                $per = [];
                foreach ($q->client->marketplaceCodes() as $mp) {
                    $per[$mp] = $this->metrics->totals($q->scope->withMarketplaces([$mp], true), $q->current)['sales'];
                }
                arsort($per);

                return array_merge($base, [
                    'currency' => 'USD',
                    'answer' => ($per ? array_key_first($per) : 'No marketplace').' was the largest marketplace. Values are converted to USD.',
                    'visualization' => [
                        'type' => 'bar',
                        'xLabel' => 'Marketplace',
                        'yFormat' => 'money',
                        'categories' => array_keys($per),
                        'series' => [['name' => 'Sales (USD)', 'data' => array_values(array_map(fn ($v) => round($v, 2), $per))]],
                    ],
                    'query' => "SELECT marketplace, SUM(sales * usd_rate) AS sales_usd\nFROM daily_product_metrics\nWHERE $whereAllMps\nGROUP BY marketplace;",
                ]);

            default:
                $daily = $this->metrics->byDay($q->scope, $q->current);
                ksort($daily);

                return $base + [
                    'answer' => 'Sales totalled '.Calc::money(array_sum(array_column($daily, 'sales')), $cur)." between {$q->current->from} and {$q->current->to}. Here is the daily trend.",
                    'visualization' => [
                        'type' => 'line',
                        'xLabel' => 'Date',
                        'yFormat' => 'money',
                        'categories' => array_keys($daily),
                        'series' => [['name' => 'Sales', 'data' => array_values(array_map(fn ($f) => round($f['sales'], 2), $daily))]],
                    ],
                    'query' => "SELECT date, SUM(sales) AS sales\nFROM daily_product_metrics\nWHERE $where\nGROUP BY date\nORDER BY date;",
                ];
        }
    }
}

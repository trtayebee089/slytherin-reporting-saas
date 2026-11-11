<?php

namespace App\Services\Collaboration;

use App\Enums\Marketplace;
use App\Enums\Permission;
use App\Models\AskQuery;
use App\Models\User;
use App\Services\Ask\AskModel;
use App\Services\Reporting\InventoryService;
use App\Support\Ask\QuestionParser;
use App\Support\Reporting\Calc;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;
use App\Support\Reporting\Scorecard;
use App\Support\Reporting\ShopifyReport;

/**
 * Ask the Data. The question is parsed into metrics, marketplaces, dates and a breakdown
 * (QuestionParser) and answered from the client's stored data through the same repository the
 * dashboard uses, so tenant scoping, currency rules and source precedence are identical.
 * Intents: top products, stock risk, and any metric question (totals vs the previous period,
 * by marketplace, or by day). Profit figures need profit.view.
 *
 * Wording: when an AskModel (OpenAI) is configured it phrases the answer from the computed
 * figures only; otherwise the rule engine's own sentence is returned. See OpenAiAskModel.
 */
class AskService
{
    public const SUGGESTIONS = [
        'How did sales and TACoS change vs the previous period?',
        'PPC spend and ACOS by marketplace for the last 30 days',
        'How did the Shopify store do vs the previous period?',
        'What were my top 5 products by sales?',
        'Show daily sales for this month',
        'What was my profit and margin last month?',
        'Which products are at risk of stocking out?',
    ];

    /** Metric key => [label, format, better] for metrics the Scorecard does not list */
    private const EXTRA = [
        'orders' => ['Orders', 'number', 'up'],
        'sessions' => ['Sessions', 'number', 'up'],
        'roas' => ['ROAS', 'ratio', 'up'],
    ];

    private const PROFIT_METRICS = ['contribution', 'margin', 'sellerboardProfit'];

    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly InventoryService $inventory,
        private readonly AskModel $model,
    ) {}

    public static function suggestionsFor(User $user): array
    {
        return array_values(array_filter(self::SUGGESTIONS, fn ($s) => $user->hasPermission(Permission::ProfitView) || ! str_contains(strtolower($s), 'profit')));
    }

    public static function intent(string $question): string
    {
        $t = mb_strtolower($question);

        return match (true) {
            (bool) preg_match('/shopify|\bmeta\b|facebook|google ads|\bstore\b|website|\bdtc\b/', $t) => 'shopify',
            (bool) preg_match('/stock|inventory|run out|restock/', $t) => 'stock_risk',
            (bool) preg_match('/\b(top|best|worst|bottom)\b.*\b(products?|asins?|items?|sellers?)\b|\b(products?|asins?)\b.*\b(top|best|most)\b/', $t) => 'top_products',
            default => 'metrics',
        };
    }

    /** @return array{0: string, 1: string, 2: string} label, format, better */
    public static function meta(string $key): array
    {
        foreach (Scorecard::ROWS as [$k, $label, $format, $better]) {
            if ($k === $key) {
                return [$label, $format, $better];
            }
        }

        return self::EXTRA[$key];
    }

    /** POST /ask → AskResponse */
    public function answer(ReportQuery $q, string $question, User $user): array
    {
        $intent = self::intent($question);
        $parsed = $intent === 'metrics' ? QuestionParser::parse($question, $q->anchor, $q->client->marketplaceCodes()) : null;
        if ($parsed && $parsed['breakdown']) {
            $intent .= '_by_'.$parsed['breakdown'];
        }
        $log = AskQuery::create([
            'client_id' => $q->client->id,
            'user_id' => $user->id,
            'question' => mb_substr($question, 0, 500),
            'intent' => $intent,
            'created_at' => now(),
        ]);

        $base = [
            'id' => 'ask_'.$log->id,
            'question' => $question,
            'currency' => $q->currency,
            'engine' => 'rules',
            'suggestions' => array_slice(array_values(array_filter(self::suggestionsFor($user), fn ($s) => mb_strtolower($s) !== mb_strtolower($question))), 0, 3),
        ];

        [$result, $grounding] = match (true) {
            $intent === 'top_products' => $this->topProducts($q),
            $intent === 'stock_risk' => $this->stockRisk($q),
            $intent === 'shopify' => $this->shopify($q, $question, $user),
            default => $this->metricAnswer($q, $parsed, $user),
        };

        $response = array_merge($base, $result);
        if ($grounding !== null && $this->model->enabled()) {
            $text = $this->model->answer($question, $grounding);
            if ($text !== null) {
                $response['answer'] = $text;
                $response['engine'] = $this->model->name();
            }
        }

        return $response;
    }

    // ── Metric questions ───────────────────────────────────────────────────────────────────

    /** @return array{0: array, 1: array|null} */
    private function metricAnswer(ReportQuery $q, array $p, User $user): array
    {
        $range = $p['range'] ?? $q->current;
        $rangeLabel = $p['rangeLabel'] ? "{$p['rangeLabel']} ({$range->from} to {$range->to})" : "{$range->from} to {$range->to}";
        $mps = $p['marketplaces'] ?: ($p['breakdown'] === 'marketplace' ? $q->client->marketplaceCodes() : $q->mps);
        $metrics = $p['metrics'] ?: ($p['breakdown'] ? ['sales'] : QuestionParser::SUMMARY_SET);

        $note = '';
        if (! $user->hasPermission(Permission::ProfitView) && array_intersect($metrics, self::PROFIT_METRICS)) {
            $metrics = array_values(array_diff($metrics, self::PROFIT_METRICS));
            $note = ' Profit figures are not available for your role.';
            if (! $metrics) {
                $metrics = ['sales'];
            }
        }

        $toUsd = count($mps) > 1;
        $currency = $toUsd ? 'USD' : Marketplace::from($mps[0])->currency();
        $scope = $q->scope->withMarketplaces($mps, $toUsd);
        $where = $this->where($q, $mps, $range);
        $mpLabel = count($mps) === count($q->client->marketplaceCodes()) && count($mps) > 1 ? 'all marketplaces' : implode(', ', $mps);

        if ($p['breakdown'] === 'marketplace') {
            $rows = [];
            $series = [];
            foreach ($mps as $mp) {
                $f = $this->metrics->totals($q->scope->withMarketplaces([$mp], true), $range);
                $row = ['marketplace' => $mp];
                foreach ($metrics as $m) {
                    $row[$m] = $this->fmt(Scorecard::value($m, $f), self::meta($m)[1], 'USD');
                    $series[$m][] = round(Scorecard::value($m, $f), 4);
                }
                $rows[] = $row;
            }
            $first = $metrics[0];
            $order = $series[$first];
            arsort($order);
            $lead = $mps[array_key_first($order)] ?? null;
            [$label, $format] = self::meta($first);
            $answer = $this->hasData($scope, $range)
                ? "$label by marketplace for $rangeLabel, in USD: ".implode(', ', array_map(fn ($r) => "{$r['marketplace']} {$r[$first]}", $rows)).'.'
                    .(count($mps) > 1 && $lead ? " $lead is highest." : '')
                : "There is no data loaded for $mpLabel in $rangeLabel.";
            $viz = count($metrics) === 1 && $format !== 'ratio'
                ? ['type' => 'bar', 'xLabel' => 'Marketplace', 'yFormat' => $format, 'categories' => $mps, 'series' => [['name' => "$label (USD)", 'data' => $series[$first]]]]
                : ['type' => 'table', 'columns' => array_merge([['key' => 'marketplace', 'label' => 'Marketplace', 'format' => 'text']], array_map(fn ($m) => ['key' => $m, 'label' => self::meta($m)[0].' (USD)', 'format' => 'text'], $metrics)), 'rows' => $rows];

            return [[
                'currency' => 'USD',
                'answer' => $answer.$note,
                'visualization' => $viz,
                'query' => 'SELECT market, '.implode(', ', $metrics)." (in USD)\nFROM {$where}\nGROUP BY market;",
            ], ['period' => $range->toArray(), 'currency' => 'USD', 'byMarketplace' => $rows, 'note' => trim($note)]];
        }

        if ($p['breakdown'] === 'day') {
            $m = $metrics[0];
            [$label, $format] = self::meta($m);
            $daily = $this->metrics->byDay($scope, $range);
            $days = Period::eachDay($range);
            $data = array_map(fn ($d) => round(isset($daily[$d]) ? Scorecard::value($m, $daily[$d]) : 0, 4), $days);
            $total = $this->metrics->totals($scope, $range);
            $answer = $daily
                ? "$label in $mpLabel was ".$this->fmt(Scorecard::value($m, $total), $format, $currency)." over $rangeLabel. Here is the daily trend."
                : "There is no data loaded for $mpLabel in $rangeLabel.";

            return [[
                'currency' => $currency,
                'answer' => $answer.$note,
                'visualization' => ['type' => 'line', 'xLabel' => 'Date', 'yFormat' => $format === 'ratio' ? 'number' : $format, 'categories' => $days, 'series' => [['name' => $label, 'data' => $data]]],
                'query' => "SELECT date, $m\nFROM {$where}\nGROUP BY date\nORDER BY date;",
            ], ['period' => $range->toArray(), 'currency' => $currency, 'marketplaces' => $mps, 'metric' => $label, 'total' => Scorecard::value($m, $total), 'daily' => array_combine($days, $data), 'note' => trim($note)]];
        }

        // Totals for the window vs the previous window of the same length
        $prevRange = Period::comparison($range, 'previous', Period::inferPreset($range));
        $first = $this->metrics->firstDate($q->client->id);
        if (! $prevRange || $first === null || $prevRange->from < $first) {
            $prevRange = null;
        }
        $cur = $this->metrics->totals($scope, $range);
        $prev = $prevRange ? $this->metrics->totals($scope, $prevRange) : null;

        if (! $this->hasData($scope, $range)) {
            return [[
                'currency' => $currency,
                'answer' => "There is no data loaded for $mpLabel in $rangeLabel.".$note,
                'visualization' => null,
                'query' => 'SELECT '.implode(', ', $metrics)."\nFROM {$where};",
            ], null];
        }

        $rows = [];
        $parts = [];
        $grounded = [];
        foreach ($metrics as $m) {
            [$label, $format, $better] = self::meta($m);
            $v = Scorecard::value($m, $cur);
            $pv = $prev ? Scorecard::value($m, $prev) : null;
            $chg = Calc::change($v, $pv);
            $rows[] = [
                'metric' => $label,
                'value' => $this->fmt($v, $format, $currency),
                'previous' => $pv === null ? '—' : $this->fmt($pv, $format, $currency),
                'change' => $chg === null ? '—' : ($chg >= 0 ? '▲ ' : '▼ ').number_format(abs($chg) * 100, 2).'%',
            ];
            $parts[] = "$label ".$this->fmt($v, $format, $currency)
                .($chg === null ? '' : ' ('.($chg >= 0 ? 'up ' : 'down ').number_format(abs($chg) * 100, 1).'%)');
            $grounded[] = ['metric' => $label, 'format' => $format, 'betterWhen' => $better, 'value' => round($v, 4), 'previous' => $pv === null ? null : round($pv, 4), 'change' => $chg];
        }
        $answer = "For $mpLabel, $rangeLabel: ".implode('; ', $parts).'.'
            .($prevRange ? " Changes compare with {$prevRange->from} to {$prevRange->to}." : ' No earlier data to compare with.');

        return [[
            'currency' => $currency,
            'answer' => $answer.$note,
            'visualization' => [
                'type' => 'table',
                'columns' => [
                    ['key' => 'metric', 'label' => 'Metric', 'format' => 'text'],
                    ['key' => 'value', 'label' => "{$range->from} → {$range->to}", 'format' => 'text'],
                    ['key' => 'previous', 'label' => $prevRange ? "{$prevRange->from} → {$prevRange->to}" : 'Previous', 'format' => 'text'],
                    ['key' => 'change', 'label' => 'Change', 'format' => 'text'],
                ],
                'rows' => $rows,
            ],
            'query' => 'SELECT '.implode(', ', $metrics)."\nFROM {$where};",
        ], [
            'period' => $range->toArray(),
            'previousPeriod' => $prevRange?->toArray(),
            'currency' => $currency,
            'marketplaces' => $mps,
            'metrics' => $grounded,
            'note' => trim($note),
        ]];
    }

    private function hasData($scope, DateRange $range): bool
    {
        return $this->metrics->byDay($scope, $range) !== [];
    }

    /** Readable description of the source and filters (shown under "Query used") */
    private function where(ReportQuery $q, array $mps, DateRange $range): string
    {
        $table = $q->productIds === null && $this->metrics->hasImported($q->client->id) ? 'marketplace_daily_metrics' : 'daily_product_metrics';
        $col = $table === 'marketplace_daily_metrics' ? 'market' : 'marketplace';

        return "$table\nWHERE client = '{$q->client->slug}' AND $col IN ('".implode("', '", $mps)."')\n  AND date BETWEEN '{$range->from}' AND '{$range->to}'"
            .($q->productIds !== null ? "\n  AND asin IN (<product filter>)" : '');
    }

    private function fmt(float $v, string $format, string $currency): string
    {
        return match ($format) {
            'money' => ($v < 0 ? '-' : '').(['USD' => '$', 'GBP' => '£', 'CAD' => 'CA$', 'AUD' => 'A$'][$currency] ?? '').number_format(abs($v), 2),
            'percent' => number_format($v * 100, 2).'%',
            'ratio' => number_format($v, 2),
            default => number_format($v, fmod($v, 1.0) == 0.0 ? 0 : 2),
        };
    }

    // ── Shopify store questions ────────────────────────────────────────────────────────────

    /** @return array{0: array, 1: array|null} */
    private function shopify(ReportQuery $q, string $question, User $user): array
    {
        [$range, $label] = QuestionParser::range(' '.mb_strtolower($question).' ', $q->anchor);
        $range ??= $q->current;
        $rangeLabel = $label ? "$label ({$range->from} to {$range->to})" : "{$range->from} to {$range->to}";
        $query = "SELECT day totals FROM shopify_daily_metrics, ads & costs FROM shopify_period_costs\nWHERE client = '{$q->client->slug}' AND date BETWEEN '{$range->from}' AND '{$range->to}';";
        if (! ShopifyReport::has($q->client->id)) {
            return [['currency' => 'USD', 'answer' => 'No Shopify data is loaded for this client yet. Import the Shopify daily sales report in Data Feeder.', 'visualization' => null, 'query' => $query], null];
        }
        $cur = ShopifyReport::facts($q->client->id, $range);
        if (! $cur['days']) {
            return [['currency' => 'USD', 'answer' => "There is no Shopify data for $rangeLabel.", 'visualization' => null, 'query' => $query], null];
        }
        $prevRange = Period::comparison($range, 'previous', Period::inferPreset($range));
        $first = ShopifyReport::firstDate($q->client->id);
        $prev = $prevRange && $prevRange->from >= $first ? ShopifyReport::facts($q->client->id, $prevRange) : null;
        $withProfit = $user->hasPermission(Permission::ProfitView);

        $rows = [];
        $grounded = [];
        foreach (ShopifyReport::ROWS as [$key, $rowLabel, $format, $better, $needsProfit]) {
            if ($needsProfit && ! $withProfit) {
                continue;
            }
            $v = ShopifyReport::value($key, $cur);
            $pv = $prev ? ShopifyReport::value($key, $prev) : null;
            $chg = $v === null ? null : Calc::change($v, $pv);
            $fmt = $format === 'decimal' ? 'ratio' : $format;
            $rows[] = [
                'metric' => $rowLabel,
                'value' => $v === null ? '—' : $this->fmt($v, $fmt, 'USD'),
                'previous' => $pv === null ? '—' : $this->fmt($pv, $fmt, 'USD'),
                'change' => $chg === null ? '—' : ($chg >= 0 ? '▲ ' : '▼ ').number_format(abs($chg) * 100, 2).'%',
            ];
            $grounded[] = ['metric' => $rowLabel, 'betterWhen' => $better, 'value' => $v, 'previous' => $pv, 'change' => $chg];
        }
        $contribution = ShopifyReport::value('contribution', $cur);
        $answer = "Shopify (US), $rangeLabel: total sales ".$this->fmt((float) $cur['total_sales'], 'money', 'USD')
            .' from '.number_format((float) $cur['orders']).' orders and '.number_format((float) $cur['sessions']).' sessions.'
            .($withProfit ? ($contribution === null
                ? ' Contribution profit needs Meta Ads and Sellerboard costs covering every day of this period.'
                : ' Contribution profit was '.$this->fmt($contribution, 'money', 'USD').'.') : '');

        return [[
            'currency' => 'USD',
            'answer' => $answer,
            'visualization' => ['type' => 'table', 'columns' => [
                ['key' => 'metric', 'label' => 'Metric', 'format' => 'text'],
                ['key' => 'value', 'label' => "{$range->from} → {$range->to}", 'format' => 'text'],
                ['key' => 'previous', 'label' => $prev ? "{$prevRange->from} → {$prevRange->to}" : 'Previous', 'format' => 'text'],
                ['key' => 'change', 'label' => 'Change', 'format' => 'text'],
            ], 'rows' => $rows],
            'query' => $query,
        ], ['channel' => 'Shopify (US)', 'period' => $range->toArray(), 'previousPeriod' => $prev ? $prevRange->toArray() : null, 'currency' => 'USD', 'metrics' => $grounded]];
    }

    // ── Product questions ──────────────────────────────────────────────────────────────────

    /** @return array{0: array, 1: array|null} */
    private function topProducts(ReportQuery $q): array
    {
        $cur = $q->currency;
        $rows = [];
        foreach ($this->metrics->byAsin($q->scope, $q->current) as $asin => $f) {
            $p = $q->catalog->find($asin);
            $rows[] = ['asin' => $asin, 'title' => $p?->shortTitle() ?? $asin, 'sales' => round($f['sales'], 2), 'units' => (int) $f['units'], 'tacos' => round(Facts::tacos($f), 4)];
        }
        usort($rows, fn ($a, $b) => $b['sales'] <=> $a['sales']);
        $rows = array_slice($rows, 0, 5);
        $where = "client = '{$q->client->slug}' AND date BETWEEN '{$q->current->from}' AND '{$q->current->to}'"
            .($q->marketplace === 'ALL' ? '' : " AND marketplace = '{$q->marketplace}'");

        return [[
            'answer' => $rows
                ? "Your top product was {$rows[0]['title']} with ".Calc::money($rows[0]['sales'], $cur).' in sales. The top '.count($rows).' together made '.Calc::money(array_sum(array_column($rows, 'sales')), $cur).'.'
                : 'There are no per-product sales in this period yet. Import the Scale Insights "Product Sales Trend" export in Data Feeder (as Product daily metrics) to answer product questions.',
            'visualization' => $rows ? [
                'type' => 'table',
                'columns' => [
                    ['key' => 'title', 'label' => 'Product', 'format' => 'text'],
                    ['key' => 'asin', 'label' => 'ASIN', 'format' => 'text'],
                    ['key' => 'sales', 'label' => 'Sales', 'format' => 'money'],
                    ['key' => 'units', 'label' => 'Units', 'format' => 'number'],
                    ['key' => 'tacos', 'label' => 'TACoS', 'format' => 'percent'],
                ],
                'rows' => $rows,
            ] : null,
            'query' => "SELECT asin, title, SUM(sales) AS sales, SUM(units) AS units, SUM(ad_spend)/SUM(sales) AS tacos\nFROM daily_product_metrics\nWHERE $where\nGROUP BY asin, title\nORDER BY sales DESC\nLIMIT 5;",
        ], $rows ? ['period' => $q->current->toArray(), 'currency' => $cur, 'topProducts' => $rows] : null];
    }

    /** @return array{0: array, 1: array|null} */
    private function stockRisk(ReportQuery $q): array
    {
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

        return [[
            'answer' => $rows
                ? count(array_filter($rows, fn ($r) => $r['daysOfCover'] < 14))." products are under 14 days of cover. Restock suggestions assume a {$cfg['lead_time_days']}-day lead time and {$cfg['target_cover_days']} days target cover."
                : 'No inventory snapshots are loaded yet, so stock cover cannot be calculated.',
            'visualization' => $rows ? [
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
            ] : null,
            'query' => "SELECT asin, marketplace, available, days_of_cover\nFROM inventory_snapshots\nWHERE client = '{$q->client->slug}'\nORDER BY days_of_cover ASC\nLIMIT 10;",
        ], $rows ? ['stockRisk' => $rows] : null];
    }
}

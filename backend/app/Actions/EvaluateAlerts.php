<?php

namespace App\Actions;

use App\Enums\Marketplace;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Client;
use App\Services\Reporting\InventoryService;
use App\Support\Reporting\Calc;
use App\Support\Reporting\Catalog;
use App\Support\Reporting\DataFreshness;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\Scope;

/**
 * Raises alerts from persisted data using the enabled alert rules:
 *   days_of_cover (inventory), tacos (per ASIN, 14 days), buy_box_pct (per ASIN, 14 days),
 *   sales_change (per marketplace, week over week).
 * Each alert has a fingerprint (rule + subject + week), so re-running never duplicates and a
 * resolved alert is not reopened within the same week. Rules for metrics that need data we do
 * not ingest yet (rating, spend_no_sales, acos) are skipped.
 */
class EvaluateAlerts
{
    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly InventoryService $inventory,
        private readonly DataFreshness $freshness,
    ) {}

    /** @return int number of alerts created */
    public function __invoke(Client $client): int
    {
        $client->loadMissing('marketplaces');
        $catalog = new Catalog($client);
        $anchor = $this->freshness->anchor($client);
        $week = Period::bucketStart($anchor, 'week');
        $created = 0;
        $window = new DateRange(Period::addDays($anchor, -27), $anchor);
        $days = Period::eachDay($window);

        $rules = AlertRule::query()->where('enabled', true)->get();
        $applies = fn (AlertRule $r, string $mp) => $r->marketplace === 'ALL' || $r->marketplace === $mp;

        $raise = function (AlertRule $rule, string $subject, array $data) use ($client, $week, &$created) {
            $alert = Alert::query()->firstOrCreate(
                ['client_id' => $client->id, 'fingerprint' => substr(hash('sha256', "{$rule->public_id}|{$subject}|{$week}"), 0, 64)],
                $data + ['alert_rule_id' => $rule->id, 'severity' => $rule->severity, 'status' => 'open', 'is_read' => false],
            );
            if ($alert->wasRecentlyCreated) {
                $created++;
                $rule->forceFill(['last_triggered_at' => now()])->save();
            }
        };

        $series = function (array $daily, callable $fn) use ($days) {
            return array_map(fn ($d) => ['date' => $d, 'value' => round(isset($daily[$d]) ? $fn($daily[$d]) : 0, 4)], $days);
        };

        foreach ($rules as $rule) {
            switch ($rule->metric) {
                case 'days_of_cover':
                    foreach ($this->inventory->snapshot($catalog)['rows'] as $row) {
                        $cover = $row['daysOfCover'];
                        $hit = $row['status'] === 'out_of_stock' || ($cover !== null && ($rule->condition === 'below' ? $cover < $rule->threshold : $cover > $rule->threshold));
                        if (! $hit || ! $applies($rule, $row['marketplace'])) {
                            continue;
                        }
                        $p = $catalog->find($row['asin']);
                        $daily = $this->metrics->byDay(new Scope($client->id, [$row['marketplace']], [$p->id], false), $window);
                        $raise($rule, "{$row['asin']}|{$row['marketplace']}", [
                            'marketplace' => $row['marketplace'],
                            'product_id' => $p->id,
                            'severity' => $row['status'] === 'out_of_stock' ? 'critical' : $rule->severity,
                            'source' => 'Inventory',
                            'title' => $row['status'] === 'out_of_stock'
                                ? "{$p->shortTitle()} is out of stock in {$row['marketplace']}"
                                : "{$p->shortTitle()} runs out in ".round($cover)." days ({$row['marketplace']})",
                            'description' => "{$row['available']} units available, selling {$row['velocity']}/day. "
                                .($row['inbound'] ? "{$row['inbound']} units inbound." : 'No inbound shipment.')
                                ." Suggested restock: {$row['suggestedRestock']} units.",
                            'metric' => ['name' => 'Units sold per day', 'format' => 'number', 'threshold' => null, 'series' => $series($daily, fn ($f) => $f['units'])],
                        ]);
                    }
                    break;

                case 'tacos':
                case 'buy_box_pct':
                    $last14 = new DateRange(Period::addDays($anchor, -13), $anchor);
                    foreach ($client->marketplaceCodes() as $mp) {
                        if (! $applies($rule, $mp)) {
                            continue;
                        }
                        $currency = Marketplace::from($mp)->currency();
                        $perAsin = $this->metrics->byAsin(new Scope($client->id, [$mp], null, false), $last14);
                        foreach ($perAsin as $asin => $f) {
                            $value = $rule->metric === 'tacos' ? Facts::tacos($f) : Facts::buyBox($f);
                            $hit = $rule->condition === 'below' ? $value < $rule->threshold : $value > $rule->threshold;
                            if (! $hit || $f['sales'] < 200 || ! ($p = $catalog->find($asin))) {
                                continue;
                            }
                            $daily = $this->metrics->byDay(new Scope($client->id, [$mp], [$p->id], false), $window);
                            $isTacos = $rule->metric === 'tacos';
                            $raise($rule, "$asin|$mp", [
                                'marketplace' => $mp,
                                'product_id' => $p->id,
                                'source' => $isTacos ? 'Ads' : 'Sales',
                                'title' => $isTacos
                                    ? 'TACoS '.Calc::pct($value)." on {$p->shortTitle()} ($mp)"
                                    : 'Buy Box at '.Calc::pct($value)." on {$p->shortTitle()} ($mp)",
                                'description' => $isTacos
                                    ? 'Ad spend of '.Calc::money($f['adSpend'], $currency).' against '.Calc::money($f['sales'], $currency).' sales over the last 14 days, above the '.Calc::pct((float) $rule->threshold).' ceiling.'
                                    : 'The Buy Box share over the last 14 days is below '.Calc::pct((float) $rule->threshold).'. Check for another seller on the listing.',
                                'metric' => [
                                    'name' => $isTacos ? 'TACoS' : 'Buy Box %',
                                    'format' => 'percent',
                                    'threshold' => (float) $rule->threshold,
                                    'series' => $series($daily, $isTacos ? [Facts::class, 'tacos'] : [Facts::class, 'buyBox']),
                                ],
                            ]);
                        }
                    }
                    break;

                case 'sales_change':
                    foreach ($client->marketplaceCodes() as $mp) {
                        if (! $applies($rule, $mp)) {
                            continue;
                        }
                        $scope = new Scope($client->id, [$mp], null, false);
                        $cur = $this->metrics->totals($scope, new DateRange(Period::addDays($anchor, -6), $anchor))['sales'];
                        $prev = $this->metrics->totals($scope, new DateRange(Period::addDays($anchor, -13), Period::addDays($anchor, -7)))['sales'];
                        if (! $prev) {
                            continue;
                        }
                        $change = ($cur - $prev) / $prev;
                        $hit = $rule->condition === 'drops_by' ? $change <= -$rule->threshold : $change >= $rule->threshold;
                        if (! $hit) {
                            continue;
                        }
                        $currency = Marketplace::from($mp)->currency();
                        $raise($rule, $mp, [
                            'marketplace' => $mp,
                            'product_id' => null,
                            'source' => 'Sales',
                            'title' => "$mp sales ".($change < 0 ? 'down ' : 'up ').round(abs($change) * 100).'% week over week',
                            'description' => Calc::money($cur, $currency).' in the last 7 days vs '.Calc::money($prev, $currency).' the week before.',
                            'metric' => ['name' => 'Sales', 'format' => 'money', 'threshold' => null, 'series' => $series($this->metrics->byDay($scope, $window), fn ($f) => $f['sales'])],
                        ]);
                    }
                    break;
            }
        }

        return $created;
    }
}

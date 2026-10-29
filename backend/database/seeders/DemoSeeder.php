<?php

namespace Database\Seeders;

use App\Actions\EvaluateAlerts;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Client;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Period;
use Database\Seeders\Demo\DemoClients;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * DEMO DATA, local development only. Synthetic, seeded (repeatable) numbers that mirror the
 * Nuxt mock server so the dashboard can be exercised against the real API. Nothing here comes
 * from Amazon. Never run in production (DatabaseSeeder guards on APP_ENV and SEED_DEMO_DATA).
 *
 * Demo sign-in: any user below with the password in DemoSeeder::PASSWORD.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'Demo-pass-2026';

    /** Years of daily history to generate */
    private const YEARS = 3;

    /** Days of campaign / target / search-term detail */
    private const AD_DAYS = 90;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoSeeder must never run in production.');
        }
        if (Client::query()->where('is_demo', true)->exists()) {
            $this->command?->warn('Demo data already present; run migrate:fresh --seed to rebuild it.');

            return;
        }

        $end = now('UTC')->subDay()->toDateString();
        $start = Period::addDays($end, -(365 * self::YEARS) + 1);
        $clients = [];
        foreach (DemoClients::definitions() as $def) {
            $this->command?->info("Seeding demo client {$def['name']} ({$start} → {$end})…");
            // One transaction per client: hundreds of thousands of rows, one commit
            $clients[$def['slug']] = DB::transaction(fn () => $this->seedClient($def, $start, $end));
        }
        $this->seedUsers($clients);
        $this->seedWorkspace($clients, $end);

        $evaluate = app(EvaluateAlerts::class);
        foreach ($clients as $client) {
            $n = $evaluate($client->fresh('marketplaces'));
            $this->command?->info("  {$client->name}: {$n} alerts raised from the data");
        }
    }

    /* ───────────── Random helpers (seeded, repeatable) ───────────── */

    private function rand(): float
    {
        return mt_rand() / (mt_getrandmax() + 1);
    }

    private function between(float $a, float $b): float
    {
        return $a + $this->rand() * ($b - $a);
    }

    private function gauss(): float
    {
        return sqrt(-2 * log(1 - $this->rand())) * cos(2 * M_PI * $this->rand());
    }

    private function lognormal(float $sigma): float
    {
        return exp($this->gauss() * $sigma - $sigma * $sigma / 2);
    }

    private function asin(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ0123456789';
        $s = 'B0';
        for ($i = 0; $i < 8; $i++) {
            $s .= $chars[mt_rand(0, strlen($chars) - 1)];
        }

        return $s;
    }

    /* ───────────── Seasonality ───────────── */

    private const WEEKLY = [1.07, 1.04, 0.98, 0.95, 0.96, 0.97, 1.03]; // Sun → Sat

    private const MONTHLY = [0.86, 0.88, 0.97, 1.06, 1.1, 1.08, 1.0, 0.98, 0.97, 1.02, 1.22, 1.3];

    private function season(string $date, string $start): array
    {
        $mmdd = substr($date, 5);
        $season = self::MONTHLY[(int) substr($date, 5, 2) - 1] * self::WEEKLY[Period::weekday($date)];
        $event = false;
        if ($mmdd >= '07-08' && $mmdd <= '07-11') {
            $season *= 1.9; // Prime Day
            $event = true;
        } elseif ($mmdd >= '10-07' && $mmdd <= '10-08') {
            $season *= 1.4; // fall deal days
            $event = true;
        } elseif ($mmdd >= '11-24' && $mmdd <= '12-02') {
            $season *= 1.55; // Black Friday → Cyber Monday
            $event = true;
        } elseif ($mmdd >= '12-20') {
            $season *= 0.78;
        }
        $season *= 1.22 ** (Period::daysBetween($start, $date) / 365);

        return [$season, $event];
    }

    /* ───────────── One client ───────────── */

    private function seedClient(array $def, string $start, string $end): Client
    {
        mt_srand(crc32($def['slug']));
        $now = now();

        $client = Client::create(['slug' => $def['slug'], 'name' => $def['name'], 'timezone' => $def['timezone'], 'is_demo' => true]);
        foreach ($def['marketplaces'] as $mp) {
            $client->marketplaces()->create(['marketplace' => $mp]);
        }
        foreach (array_keys(SettingsService::CONNECTIONS) as $provider) {
            DB::table('data_connections')->insert([
                'client_id' => $client->id, 'provider' => $provider, 'status' => 'not_connected',
                'detail' => 'Demo data is loaded. No live connection yet.', 'accounts' => json_encode([]),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $products = $this->seedProducts($client, $def, $start, $end);
        $adDaily = $this->seedMetrics($client, $def, $products, $start, $end);
        $this->seedAds($client, $def, $products, $adDaily, $end);
        $this->seedOperations($client, $def, $products, $end);
        $this->seedGoals($client, $def, $end);

        return $client;
    }

    /** @return list<array<string, mixed>> sellable products with their simulation parameters */
    private function seedProducts(Client $client, array $def, string $start, string $end): array
    {
        $now = now();
        $products = [];
        $recentLaunches = 0;
        $pastLaunches = 0;
        foreach ($def['families'] as $fi => $fam) {
            $parentAsin = $fam['variations'] ? $this->asin() : null;
            if ($parentAsin) {
                DB::table('products')->insert([
                    'client_id' => $client->id, 'asin' => $parentAsin, 'parent_asin' => null, 'is_parent' => true,
                    'title' => "{$def['brand']} {$fam['name']}", 'short_title' => $fam['short'], 'brand' => $def['brand'],
                    'category' => $fam['category'], 'bsr_category' => $fam['bsr'], 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $sizeStep = $this->between(0.45, 0.9);
            foreach ($fam['variations'] ?: [null] as $vi => $variation) {
                $idx = count($products);
                $price = $vi ? round($fam['price'] * (1 + $vi * $sizeStep)) - 0.01 : $fam['price'];
                // A few launches inside the data window feed the New launches page and benchmark
                if ($vi > 0 && $recentLaunches < 3 && $this->rand() < 0.25) {
                    $launch = Period::addDays($end, -mt_rand(20, 190));
                    $recentLaunches++;
                } elseif ($vi > 0 && $pastLaunches < 6 && $this->rand() < 0.3) {
                    $launch = Period::addDays($start, mt_rand(40, 600));
                    $pastLaunches++;
                } else {
                    $launch = Period::addDays($start, -mt_rand(120, 1200));
                }
                $baseUnits = 33 * $fam['demand'] * $def['scale'] / (1 + $vi * 0.55) * $this->between(0.7, 1.3);
                $reach = $this->rand();
                $mps = array_values(array_filter($def['marketplaces'], fn ($mp) => $mp === 'US' || $vi === 0
                    || $reach > ['UK' => 0.25, 'CA' => 0.35, 'AU' => 0.5][$mp]));
                $title = $variation ? "{$def['brand']} {$fam['name']}, {$variation}" : "{$def['brand']} {$fam['name']}";
                $rating = round($this->between(3.9, 4.8), 1);
                $p = [
                    'idx' => $idx,
                    'asin' => $this->asin(),
                    'parent' => $parentAsin,
                    'family' => $fi,
                    'title' => $title,
                    'short' => $variation ? "{$fam['short']} {$variation}" : $fam['short'],
                    'price' => $price,
                    'cogsRatio' => $this->between(0.22, 0.32),
                    'fbaFee' => min(3.4 + $price * 0.06, 14) * $this->between(0.9, 1.1),
                    'refundRate' => $this->between(0.012, 0.045),
                    'baseUnits' => $baseUnits,
                    'conversion' => $this->between(0.085, 0.175),
                    'buyBox' => $this->between(0.93, 0.995),
                    'tacosBase' => $this->between(0.06, 0.13),
                    'roas' => $this->between(2.6, 5.2),
                    'ctr' => $this->between(0.0032, 0.0062),
                    'launch' => $launch,
                    'mps' => $mps,
                    'keywords' => $fam['keywords'],
                    'category' => $fam['category'],
                ];
                $images = $this->rand() < 0.4 ? 5 : 7;
                $p['id'] = DB::table('products')->insertGetId([
                    'client_id' => $client->id, 'asin' => $p['asin'], 'parent_asin' => $parentAsin, 'is_parent' => false,
                    'title' => $title, 'short_title' => $p['short'], 'sku' => strtoupper(substr($def['brand'], 0, 2)).'-'.strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $fam['short']), 0, 4)).'-'.str_pad((string) ($vi + 1), 2, '0', STR_PAD_LEFT),
                    'brand' => $def['brand'], 'category' => $fam['category'], 'bsr_category' => $fam['bsr'],
                    'launch_date' => $launch, 'rating' => $rating,
                    'review_count' => (int) round($baseUnits * $this->between(25, 60) * min(1, max(0, Period::daysBetween($launch, $end)) / 900) + 12),
                    'cubic_feet' => ['resin' => 0.32, 'adhesive' => 0.06, 'pigment' => 0.05, 'mold' => 0.18, 'tool' => 0.2][$fam['category']] ?? 0.15,
                    'bullet_count' => 5, 'image_count' => $images, 'has_aplus' => $this->rand() > 0.35,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($mps as $mp) {
                    $level = DemoClients::PRICE_LEVEL[$mp];
                    DB::table('product_marketplaces')->insert([
                        'product_id' => $p['id'], 'marketplace' => $mp, 'price' => round($price * $level, 2),
                        'bsr' => (int) round(9000 / ($baseUnits * DemoClients::MARKET_SCALE[$mp] + 0.4) * $this->between(0.7, 1.3)),
                        'active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                // Listing issues and monthly review stats
                if ($images === 5) {
                    DB::table('listing_issues')->insert(['client_id' => $client->id, 'product_id' => $p['id'], 'severity' => 'low', 'title' => 'Only 5 of 7 images', 'detail' => 'Add a lifestyle image and an infographic to fill all image slots.', 'detected_on' => Period::addDays($end, -mt_rand(1, 30)), 'created_at' => $now, 'updated_at' => $now]);
                }
                if ($fam['category'] === 'resin' && $this->rand() < 0.6) {
                    DB::table('listing_issues')->insert(['client_id' => $client->id, 'product_id' => $p['id'], 'severity' => 'high', 'title' => 'Hazmat Safety Data Sheet expiring', 'detail' => 'The SDS on file expires within 30 days. An expired SDS leads to suppression.', 'detected_on' => Period::addDays($end, -mt_rand(1, 20)), 'created_at' => $now, 'updated_at' => $now]);
                }
                $stats = [];
                for ($m = 11; $m >= 0; $m--) {
                    $month = date('Y-m-01', strtotime(substr($end, 0, 7).'-01 -'.$m.' months'));
                    $age = Period::daysBetween($launch, $month);
                    if ($age < 0) {
                        continue;
                    }
                    $stats[] = ['product_id' => $p['id'], 'month' => $month, 'rating' => min(5, round($rating + sin($m / 2 + $idx) * 0.12, 1)), 'reviews' => (int) round($baseUnits * 40 * min(1, $age / 900)), 'new_reviews' => (int) round($baseUnits * $this->between(0.4, 1.4)), 'created_at' => $now, 'updated_at' => $now];
                }
                DB::table('product_review_stats')->insert($stats);
                $products[] = $p;
            }
        }

        return $products;
    }

    /** Anomalies relative to the last data day, like the mock's */
    private function anomalies(string $end): array
    {
        $d = fn (int $n) => Period::addDays($end, $n);

        return [
            ['mp' => 'UK', 'idx' => [0], 'from' => $d(-47), 'to' => $d(-28), 'units' => 0, 'sessions' => 0.55],
            ['mp' => 'US', 'idx' => [0, 1, 2, 3], 'from' => $d(-11), 'to' => $d(-9), 'units' => 0.15, 'sessions' => 0.2],
            ['mp' => 'CA', 'idx' => [13], 'from' => $d(-16), 'to' => $end, 'adSpend' => 3.6],
            ['mp' => 'AU', 'idx' => [16], 'from' => $d(-13), 'to' => $end, 'buyBox' => 0.55, 'units' => 0.6],
            ['mp' => 'US', 'idx' => [22], 'from' => $d(-29), 'to' => $d(-27), 'units' => 3.2, 'sessions' => 2.4],
        ];
    }

    /**
     * Daily product metrics for the whole window. Returns per product × marketplace × day ad
     * figures for the last AD_DAYS days, which the campaign tables are carved out of.
     */
    private function seedMetrics(Client $client, array $def, array $products, string $start, string $end): array
    {
        $anomalies = $this->anomalies($end);
        $adFrom = Period::addDays($end, -(self::AD_DAYS - 1));
        $adDaily = [];
        $rows = [];
        $now = now()->toDateTimeString();
        $flush = function () use (&$rows) {
            if ($rows) {
                DB::table('daily_product_metrics')->insert($rows);
                $rows = [];
            }
        };

        foreach (Period::eachDay(new DateRange($start, $end)) as $date) {
            [$season, $event] = $this->season($date, $start);
            $month = (int) substr($date, 5, 2) - 1;
            foreach ($products as $p) {
                $age = Period::daysBetween($p['launch'], $date);
                if ($age < 0) {
                    continue;
                }
                foreach ($p['mps'] as $mp) {
                    $an = ['units' => 1, 'sessions' => 1, 'adSpend' => 1, 'buyBox' => 1];
                    foreach ($anomalies as $a) {
                        if ($a['mp'] === $mp && in_array($p['idx'], $a['idx'], true) && $date >= $a['from'] && $date <= $a['to']) {
                            foreach (['units', 'sessions', 'adSpend', 'buyBox'] as $k) {
                                $an[$k] *= $a[$k] ?? 1;
                            }
                        }
                    }
                    $ramp = 1 - exp(-($age + 1) / 26);
                    $demand = $p['baseUnits'] * DemoClients::MARKET_SCALE[$mp] * $season * $ramp * $this->lognormal(0.22);
                    $units = (int) floor($demand * $an['units'] + $this->rand());
                    $list = $p['price'] * DemoClients::PRICE_LEVEL[$mp];
                    $price = $list * (1 - ($event ? 0.12 + $this->rand() * 0.06 : $this->rand() * 0.03));
                    $sales = $units * $price;
                    $orders = $units ? max(1, (int) round($units / (1.03 + $this->rand() * 0.08))) : 0;
                    $conv = $p['conversion'] * $this->lognormal(0.1) * ($event ? 1.25 : 1);
                    $sessions = (int) round($demand / $conv * $an['sessions']);
                    $buyBox = min(0.999, $p['buyBox'] * (1 + $this->gauss() * 0.008)) * $an['buyBox'];

                    $tacos = $p['tacosBase'] * $this->lognormal(0.25) * ($month >= 10 ? 1.12 : 1);
                    $adSpend = max($sales, $demand * $list * 0.18) * $tacos * $an['adSpend'];
                    $adSales = min($adSpend * $p['roas'] * $this->lognormal(0.2) / $an['adSpend'] ** 0.8, $sales * 0.78);
                    $sp = 0.66 + $this->rand() * 0.06;
                    $sb = 0.18 + $this->rand() * 0.05;
                    $sd = 1 - $sp - $sb;
                    $w = [$sp * 1.12, $sb * 0.92, $sd * 0.6];
                    $wSum = array_sum($w);
                    $cpc = DemoClients::CPC_LEVEL[$mp] * (0.85 + $this->rand() * 0.3) * ($p['price'] > 40 ? 1.35 : 1);
                    $clicks = $adSpend / $cpc;
                    $impressions = $clicks / ($p['ctr'] * $this->lognormal(0.15));
                    $storageRate = $month >= 9 ? 0.026 : 0.011;
                    $m = [
                        'sp_spend' => round($adSpend * $sp, 2), 'sb_spend' => round($adSpend * $sb, 2), 'sd_spend' => round($adSpend * $sd, 2),
                        'sp_sales' => round($adSales * $w[0] / $wSum, 2), 'sb_sales' => round($adSales * $w[1] / $wSum, 2), 'sd_sales' => round($adSales * $w[2] / $wSum, 2),
                    ];

                    $rows[] = [
                        'client_id' => $client->id, 'product_id' => $p['id'], 'marketplace' => $mp, 'date' => $date,
                        'units' => $units, 'orders' => $orders, 'sessions' => $sessions, 'buy_box_pct' => round($buyBox, 4),
                        'sales' => round($sales, 2),
                        'ad_spend' => $m['sp_spend'] + $m['sb_spend'] + $m['sd_spend'],
                        'ad_sales' => $m['sp_sales'] + $m['sb_sales'] + $m['sd_sales'],
                        'ad_orders' => (int) round($price > 0 ? $adSales / $price : 0),
                        'clicks' => (int) round($clicks), 'impressions' => (int) round($impressions),
                        ...$m,
                        'referral_fees' => round($sales * 0.15, 2),
                        'fba_fees' => round($units * $p['fbaFee'] * DemoClients::PRICE_LEVEL[$mp], 2),
                        'storage_fees' => round($sales * $storageRate + $list * 0.05, 2),
                        'refunds' => round($sales * $p['refundRate'] * $this->lognormal(0.3), 2),
                        'cogs' => round($units * $list * $p['cogsRatio'], 2),
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                    if ($date >= $adFrom) {
                        $adDaily[$p['id']][$mp][$date] = $m + ['price' => $price, 'cpc' => $cpc, 'ctr' => $p['ctr']];
                    }
                    if (count($rows) >= 1000) {
                        $flush();
                    }
                }
            }
        }
        $flush();

        return $adDaily;
    }

    /** Campaigns per product family × marketplace, with metrics carved out of the ASIN ad totals */
    private function seedAds(Client $client, array $def, array $products, array $adDaily, string $end): void
    {
        $now = now()->toDateTimeString();
        $families = [];
        foreach ($products as $p) {
            $families[$p['family']][] = $p;
        }
        $targetRows = [];
        $termRows = [];
        $flush = function (bool $force = false) use (&$targetRows, &$termRows) {
            if ($force || count($targetRows) >= 1000) {
                $targetRows && DB::table('ad_target_daily_metrics')->insert($targetRows);
                $targetRows = [];
            }
            if ($force || count($termRows) >= 1000) {
                $termRows && DB::table('ad_search_term_daily_metrics')->insert($termRows);
                $termRows = [];
            }
        };
        $n = 0;

        foreach ($families as $fi => $list) {
            $fam = $def['families'][$fi];
            foreach ($def['marketplaces'] as $mp) {
                $listed = array_values(array_filter($list, fn ($p) => in_array($mp, $p['mps'], true)));
                if (! $listed) {
                    continue;
                }
                $kw = $fam['keywords'];
                $plans = [
                    ['SP', 'manual', "SP | {$fam['short']} | Exact", 'sp_spend', 'sp_sales', 0.65, array_map(fn ($k) => [$k, 'exact', [$k, "best $k", "$k kit"]], array_slice($kw, 0, 3))],
                    ['SP', 'auto', "SP | {$fam['short']} | Auto", 'sp_spend', 'sp_sales', 0.35, [['Close match', 'broad', [$kw[0].' for beginners', 'cheap '.$kw[0]]], ['Substitutes', 'asin', []]]],
                    ['SB', 'manual', "SB | {$fam['short']} | Brand", 'sb_spend', 'sb_sales', 1.0, [[$kw[0], 'phrase', [$kw[0], $kw[0].' brand']]]],
                    ['SD', 'manual', "SD | {$fam['short']} | Retargeting", 'sd_spend', 'sd_sales', 1.0, [['Views remarketing – 30 days', 'audience', []], ['Similar to advertised products', 'category', []]]],
                ];
                foreach ($plans as [$type, $targeting, $name, $spendKey, $salesKey, $share, $targets]) {
                    $status = $this->rand() < 0.08 ? 'paused' : 'enabled';
                    // Budget from the recent average daily spend (local currency)
                    $avg = 0.0;
                    foreach ($listed as $p) {
                        foreach ($adDaily[$p['id']][$mp] ?? [] as $d) {
                            $avg += $d[$spendKey] * $share;
                        }
                    }
                    $avg /= self::AD_DAYS;
                    $campaignId = DB::table('ad_campaigns')->insertGetId([
                        'client_id' => $client->id, 'marketplace' => $mp, 'external_id' => 'demo-'.(++$n), 'name' => "$name ($mp)",
                        'type' => $type, 'status' => $status, 'targeting' => $targeting,
                        'daily_budget' => max(5, round($avg * $this->between(0.85, 1.35) / 5) * 5),
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    DB::table('ad_campaign_products')->insert(array_map(fn ($p) => ['ad_campaign_id' => $campaignId, 'product_id' => $p['id']], $listed));
                    $groupId = DB::table('ad_groups')->insertGetId([
                        'ad_campaign_id' => $campaignId, 'external_id' => 'demo-ag-'.$n, 'name' => "{$fam['short']} – ".($targeting === 'auto' ? 'Auto' : 'Main'),
                        'status' => 'enabled', 'default_bid' => round(DemoClients::CPC_LEVEL[$mp] * $this->between(0.8, 1.3), 2), 'created_at' => $now, 'updated_at' => $now,
                    ]);

                    // Targets: weights, one in ~8 spends without converting (wasted spend)
                    $tDefs = [];
                    foreach ($targets as $ti => [$text, $match, $terms]) {
                        $tid = DB::table('ad_targets')->insertGetId([
                            'ad_group_id' => $groupId, 'ad_campaign_id' => $campaignId, 'external_id' => "demo-t-$n-$ti", 'text' => $text,
                            'match_type' => $match, 'status' => $this->rand() < 0.06 ? 'paused' : 'enabled',
                            'bid' => round(DemoClients::CPC_LEVEL[$mp] * $this->between(0.7, 1.5), 2), 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $termDefs = [];
                        foreach ($terms as $text2) {
                            $termDefs[] = [
                                'id' => DB::table('ad_search_terms')->insertGetId(['ad_target_id' => $tid, 'ad_campaign_id' => $campaignId, 'text' => $text2, 'created_at' => $now, 'updated_at' => $now]),
                                'w' => $this->between(0.3, 1.0),
                                'wasted' => $this->rand() < 0.15,
                            ];
                        }
                        $tDefs[] = ['id' => $tid, 'w' => $this->between(0.4, 1.0), 'wasted' => $ti > 0 && $this->rand() < 0.12, 'terms' => $termDefs];
                    }
                    $wSum = array_sum(array_column($tDefs, 'w'));
                    $salesW = array_sum(array_map(fn ($t) => $t['wasted'] ? 0 : $t['w'], $tDefs)) ?: 1;

                    foreach (array_keys($adDaily[$listed[0]['id']][$mp] ?? []) as $date) {
                        $spend = 0.0;
                        $sales = 0.0;
                        $price = 0.0;
                        $cpc = 1.0;
                        $ctr = 0.004;
                        foreach ($listed as $p) {
                            if ($d = $adDaily[$p['id']][$mp][$date] ?? null) {
                                $spend += $d[$spendKey] * $share;
                                $sales += $d[$salesKey] * $share;
                                [$price, $cpc, $ctr] = [$d['price'], $d['cpc'], $d['ctr']];
                            }
                        }
                        if ($status === 'paused') {
                            continue;
                        }
                        foreach ($tDefs as $t) {
                            $tSpend = $spend * $t['w'] / $wSum;
                            $tSales = $t['wasted'] ? 0.0 : $sales * $t['w'] / $salesW;
                            $tClicks = $tSpend / $cpc;
                            $row = fn ($s, $sa, $c) => [
                                'date' => $date, 'impressions' => (int) round($c / $ctr), 'clicks' => (int) round($c),
                                'spend' => round($s, 2), 'sales' => round($sa, 2), 'orders' => (int) round($price > 0 ? $sa / $price : 0),
                                'created_at' => $now, 'updated_at' => $now,
                            ];
                            $targetRows[] = ['ad_target_id' => $t['id'], 'ad_campaign_id' => $campaignId] + $row($tSpend, $tSales, $tClicks);
                            if ($t['terms']) {
                                $termW = array_sum(array_column($t['terms'], 'w'));
                                $termSalesW = array_sum(array_map(fn ($x) => $x['wasted'] ? 0 : $x['w'], $t['terms'])) ?: 1;
                                foreach ($t['terms'] as $term) {
                                    $share2 = $term['w'] / $termW;
                                    $termSales = $term['wasted'] ? 0.0 : $tSales * $term['w'] / $termSalesW;
                                    $termRows[] = ['ad_search_term_id' => $term['id'], 'ad_campaign_id' => $campaignId] + $row($tSpend * $share2, $termSales, $tClicks * $share2);
                                }
                            }
                        }
                        $flush();
                    }
                }
            }
        }
        $flush(true);
    }

    /** Inventory snapshot, FBA capacity, inbound shipments and account health as of the last day */
    private function seedOperations(Client $client, array $def, array $products, string $end): void
    {
        $now = now();
        $velocity = DB::table('daily_product_metrics')
            ->where('client_id', $client->id)
            ->whereBetween('date', [Period::addDays($end, -29), $end])
            ->groupBy('product_id', 'marketplace')
            ->selectRaw('product_id, marketplace, SUM(units) / 30 AS v')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->product_id.'|'.$r->marketplace => (float) $r->v]);

        $overrides = ['0|UK' => 6, '2|US' => 11, '5|US' => 23, '17|CA' => 19, '27|US' => 168, '13|AU' => 0];
        $needs = [];
        $used = array_fill_keys($def['marketplaces'], 0.0);
        foreach ($products as $p) {
            foreach ($p['mps'] as $mp) {
                $v = $velocity[$p['id'].'|'.$mp] ?? 0;
                $cover = $overrides["{$p['idx']}|$mp"] ?? max(16, 62 * $this->lognormal(0.45));
                $available = (int) round($v * $cover);
                $inbound = $cover < 45 && $this->rand() < 0.75 ? (int) (round($v * $this->between(35, 60) / 12) * 12) : 0;
                $reserved = (int) round($available * $this->between(0.04, 0.12));
                DB::table('inventory_snapshots')->insert([
                    'client_id' => $client->id, 'product_id' => $p['id'], 'marketplace' => $mp, 'snapshot_date' => $end,
                    'available' => $available, 'inbound' => $inbound, 'reserved' => $reserved, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $used[$mp] += ($available + $reserved) * (['resin' => 0.32, 'adhesive' => 0.06, 'pigment' => 0.05, 'mold' => 0.18, 'tool' => 0.2][$p['category']] ?? 0.15);
                if ($inbound) {
                    $needs[$mp][] = ['units' => $inbound];
                }
            }
        }

        $utilisation = ['US' => 0.87, 'UK' => 0.64, 'CA' => 0.93, 'AU' => 0.52];
        $fc = ['US' => ['ONT8', 'AVP1', 'FTW1', 'MDW2'], 'UK' => ['LBA4', 'BHX4'], 'CA' => ['YYZ4', 'YVR3'], 'AU' => ['SYD1', 'MEL1']];
        $health = [
            'US' => [0.962, 0.012, 0.004, 1], 'UK' => [0.934, 0.021, 0.006, 0],
            'CA' => [0.884, 0.043, 0.008, 2], 'AU' => [0.951, 0.018, 0.003, 0],
        ];
        $month = substr($end, 0, 7).'-01';
        foreach ($def['marketplaces'] as $mp) {
            $limit = ceil($used[$mp] / $utilisation[$mp] / 50) * 50;
            DB::table('fba_capacity')->insert(['client_id' => $client->id, 'marketplace' => $mp, 'month' => $month, 'limit_cubic_feet' => $limit, 'used_cubic_feet' => round($used[$mp]), 'created_at' => $now, 'updated_at' => $now]);
            foreach ([[1, 0.92, 1.12], [2, 0.85, 0.94], [3, 1.0, 0.78]] as [$k, $lf, $uf]) {
                DB::table('fba_capacity')->insert(['client_id' => $client->id, 'marketplace' => $mp, 'month' => date('Y-m-01', strtotime("$month +$k months")), 'limit_cubic_feet' => round($limit * $lf), 'projected_cubic_feet' => round($used[$mp] * $uf), 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach (array_chunk($needs[$mp] ?? [], 3) as $i => $chunk) {
                $created = Period::addDays($end, -mt_rand(3, 24));
                DB::table('inbound_shipments')->insert([
                    'client_id' => $client->id, 'marketplace' => $mp, 'external_id' => 'FBA'.strtoupper(substr(md5($client->slug.$mp.$i), 0, 8)),
                    'name' => "$mp restock ".substr($created, 5, 2).'/'.substr($created, 8, 2).' ('.count($chunk).' SKUs)',
                    'status' => ['working', 'shipped', 'in_transit', 'receiving'][mt_rand(0, 3)],
                    'units' => array_sum(array_column($chunk, 'units')), 'skus' => count($chunk),
                    'created_on' => $created, 'eta' => Period::addDays($end, mt_rand(2, 21)), 'destination' => $fc[$mp][mt_rand(0, count($fc[$mp]) - 1)],
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            [$otd, $late, $odr, $issues] = $health[$mp];
            DB::table('account_health_snapshots')->insert([
                'client_id' => $client->id, 'marketplace' => $mp, 'snapshot_date' => $end,
                'on_time_delivery_rate' => $otd, 'on_time_delivery_target' => 0.9, 'late_shipment_rate' => $late, 'late_shipment_target' => 0.04,
                'order_defect_rate' => $odr, 'compliance_issues' => $issues, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** Goals for the current and next two months, a little above the recent run rate */
    private function seedGoals(Client $client, array $def, string $end): void
    {
        $now = now();
        $recent = DB::table('daily_product_metrics')
            ->where('client_id', $client->id)
            ->whereBetween('date', [Period::addDays($end, -29), $end])
            ->groupBy('marketplace')
            ->selectRaw('marketplace, SUM(sales) / 30 AS daily')
            ->pluck('daily', 'marketplace');
        foreach ($def['marketplaces'] as $mp) {
            foreach ([0, 1, 2] as $i) {
                $month = date('Y-m', strtotime(substr($end, 0, 7)."-01 +$i months"));
                DB::table('monthly_goals')->insert([
                    'client_id' => $client->id, 'marketplace' => $mp, 'month' => $month,
                    'sales_target' => round((float) ($recent[$mp] ?? 0) * Period::daysInMonth($month) * [$this->between(0.98, 1.12), 1.3, 1.42][$i] / 100) * 100,
                    'margin_target' => 0.22, 'tacos_ceiling' => 0.165, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** Agency staff and client viewers. Fictional people; emails use the reserved .test domain. */
    private function seedUsers(array $clients): void
    {
        $people = [
            ['Demo Admin', 'admin@zonalytics.test', Role::Admin, UserStatus::Active, []],
            ['Ayesha Rahman', 'ayesha@zonalytics.test', Role::TeamLead, UserStatus::Active, ['wavesrx', 'northwind']],
            ['Maria Lopez', 'maria@zonalytics.test', Role::TeamLead, UserStatus::Active, ['kestrel', 'wavesrx']],
            ['Tanvir Hasan', 'tanvir@zonalytics.test', Role::Analyst, UserStatus::Active, ['wavesrx']],
            ['Nusrat Jahan', 'nusrat@zonalytics.test', Role::Analyst, UserStatus::Active, ['wavesrx', 'kestrel']],
            ['Rafiq Ahmed', 'rafiq@zonalytics.test', Role::Analyst, UserStatus::Active, ['northwind']],
            ['Waves RX Founder', 'founder@wavesrx.test', Role::ClientViewer, UserStatus::Active, ['wavesrx']],
            ['', 'ops@wavesrx.test', Role::ClientViewer, UserStatus::Invited, ['wavesrx']],
            ['Former Analyst', 'former@zonalytics.test', Role::Analyst, UserStatus::Disabled, ['kestrel']],
        ];
        foreach ($people as [$name, $email, $role, $status, $slugs]) {
            $user = User::create([
                'name' => $name, 'email' => $email, 'role' => $role, 'status' => $status,
                'password' => $status === UserStatus::Invited ? null : self::PASSWORD,
                'timezone' => 'Asia/Dhaka', 'default_marketplace' => 'ALL',
                'last_active_at' => $status === UserStatus::Active ? now()->subHours(mt_rand(1, 96)) : null,
            ]);
            $user->clients()->sync(array_map(fn ($s) => $clients[$s]->id, $slugs));
        }
    }

    /** Workspace tasks, marketplace notes and a starter activity feed */
    private function seedWorkspace(array $clients, string $end): void
    {
        $titles = DemoClients::TASKS;
        foreach ($clients as $client) {
            $team = User::query()->where('status', UserStatus::Active)->where('role', '!=', Role::ClientViewer)
                ->where(fn ($q) => $q->where('role', Role::Admin)->orWhereHas('clients', fn ($c) => $c->whereKey($client->id)))
                ->pluck('id', 'name')->all();
            $ids = array_values($team);
            $mps = $client->marketplaceCodes();
            foreach ($titles as $i => $title) {
                preg_match('/\b(US|UK|CA|AU)\b/', $title, $m);
                $mp = $m[1] ?? $mps[$i % count($mps)];
                if (! in_array($mp, $mps, true)) {
                    continue;
                }
                DB::table('workspace_tasks')->insert([
                    'client_id' => $client->id, 'marketplace' => $mp, 'title' => $title,
                    'status' => $i < 6 ? 'todo' : ($i < 10 ? 'in_progress' : 'done'),
                    'assignee_id' => $ids[$i % count($ids)], 'due_date' => Period::addDays($end, mt_rand(-3, 9)),
                    'priority' => ['urgent', 'high', 'normal', 'normal', 'low'][mt_rand(0, 4)],
                    'tags' => json_encode([['review', 'ads', 'inventory', 'listing', 'finance'][mt_rand(0, 4)]]),
                    'clickup_url' => null, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ($mps as $mp) {
                $name = array_key_first($team);
                DB::table('marketplace_notes')->insert([
                    'client_id' => $client->id, 'marketplace' => $mp,
                    'body' => DemoClients::NOTES[$mp], 'updated_by_id' => $team[$name], 'updated_by_name' => $name,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('activity_logs')->insert([
                'client_id' => $client->id, 'user_id' => null, 'actor_name' => 'System',
                'action' => 'loaded', 'target' => 'demo data for this client', 'icon' => 'i-lucide-database', 'created_at' => now(),
            ]);
        }
    }
}

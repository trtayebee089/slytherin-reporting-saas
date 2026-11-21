<?php

namespace App\Services\Integrations\Meta;

use App\Models\Client;
use App\Models\DataConnection;
use App\Models\SyncRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pulls a client's Meta Ads results into shopify_period_costs, one row per day with source
 * "meta_api", so the Shopify report fills itself without an Ads Manager export.
 *
 * - The client's ad accounts are the "meta_ads" data connection's accounts (meta:connect);
 *   several accounts are added up per day.
 * - Every run fetches the last `lookback_days` again and overwrites them, because Meta keeps
 *   attributing purchases to past days.
 * - Days without delivery are written as zeros: the report shows a figure only when every day of
 *   the window is covered, and "no spend" is a real answer, not missing data.
 * - Only the Meta columns are written; other sources (typed in, imports) still provide the rest,
 *   and an imported or typed-in Meta figure for the same days wins (shopify_cost_source_priority).
 */
class MetaAdsSync
{
    public const SOURCE = 'meta_api';

    public const PROVIDER = 'meta_ads';

    /** Meta accepts long ranges with time_increment=1, but smaller requests are faster and safer */
    private const CHUNK_DAYS = 90;

    public function __construct(private readonly MetaInsightsClient $meta) {}

    public function connection(Client $client): ?DataConnection
    {
        return DataConnection::query()->where('client_id', $client->id)->where('provider', self::PROVIDER)->first();
    }

    /**
     * @return array{status: string, rows: int, since: string, until: string, error: ?string}
     */
    public function sync(Client $client, ?string $since = null, ?string $until = null): array
    {
        $today = Carbon::now($client->timezone ?: 'UTC')->startOfDay();
        // Through yesterday by default: today is still filling up
        $until ??= $today->copy()->subDay()->toDateString();
        $since ??= $today->copy()->subDays(max(1, (int) config('services.meta.lookback_days', 28)))->toDateString();

        $connection = $this->connection($client);
        $accounts = $connection?->accounts ?? [];
        if (! $accounts) {
            return ['status' => 'skipped', 'rows' => 0, 'since' => $since, 'until' => $until, 'error' => 'No Meta ad account linked.'];
        }

        $run = SyncRun::create(['client_id' => $client->id, 'provider' => self::PROVIDER, 'status' => 'running', 'started_at' => now()]);
        try {
            [$days, $currency] = $this->fetch($accounts, $since, $until);
            $rows = $this->store($client, $days, $currency, $since, $until);

            $run->update(['status' => 'succeeded', 'data_through' => $until, 'rows_upserted' => $rows, 'finished_at' => now()]);
            $connection->update(['status' => 'connected', 'last_sync_at' => now(),
                'detail' => $currency === 'USD' ? null : "The ad account reports in $currency; figures are stored as Meta gives them, without conversion to USD."]);

            return ['status' => 'succeeded', 'rows' => $rows, 'since' => $since, 'until' => $until, 'error' => null];
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 480);
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
            $connection->update(['status' => 'error', 'detail' => "Last sync failed: $message"]);
            report($e);

            return ['status' => 'failed', 'rows' => 0, 'since' => $since, 'until' => $until, 'error' => $message];
        }
    }

    /** @return array{0: array<string, array<string, float|int>>, 1: string} figures per day, summed over the accounts; their currency */
    private function fetch(array $accounts, string $since, string $until): array
    {
        $currencies = [];
        $days = [];
        foreach ($accounts as $account) {
            $currencies[$this->meta->account($account)['currency'] ?: 'USD'] = true;
            $from = Carbon::parse($since);
            $end = Carbon::parse($until);
            while ($from->lte($end)) {
                $to = $from->copy()->addDays(self::CHUNK_DAYS - 1)->min($end)->copy();
                foreach ($this->meta->dailyInsights($account, $from->toDateString(), $to->toDateString()) as $day => $f) {
                    foreach ($f as $k => $v) {
                        $days[$day][$k] = ($days[$day][$k] ?? 0) + $v;
                    }
                }
                $from = $to->copy()->addDay();
            }
        }
        if (count($currencies) > 1) {
            throw new \RuntimeException('The linked ad accounts use different currencies ('.implode(', ', array_keys($currencies)).'); they cannot be added up.');
        }

        return [$days, array_key_first($currencies)];
    }

    private function store(Client $client, array $days, string $currency, string $since, string $until): int
    {
        $now = now();
        $rows = [];
        for ($d = Carbon::parse($since); $d->lte(Carbon::parse($until)); $d->addDay()) {
            $day = $d->toDateString();
            $f = $days[$day] ?? [];
            $rows[] = [
                'client_id' => $client->id,
                'source' => self::SOURCE,
                'period_start' => $day,
                'period_end' => $day,
                'currency' => $currency,
                'meta_ad_spend' => round((float) ($f['spend'] ?? 0), 4),
                'meta_ad_sales' => round((float) ($f['purchase_value'] ?? 0), 4),
                'meta_ad_orders' => (int) ($f['purchases'] ?? 0),
                'meta_clicks' => (int) ($f['clicks'] ?? 0),
                'meta_impressions' => (int) ($f['impressions'] ?? 0),
                'meta_adds_to_cart' => (int) ($f['adds_to_cart'] ?? 0),
                'meta_content_views' => (int) ($f['content_views'] ?? 0),
                'notes' => 'Meta Marketing API',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $update = ['currency', 'meta_ad_spend', 'meta_ad_sales', 'meta_ad_orders', 'meta_clicks', 'meta_impressions', 'meta_adds_to_cart', 'meta_content_views', 'updated_at'];
        DB::transaction(function () use ($rows, $update) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('shopify_period_costs')->upsert($chunk, ['client_id', 'source', 'period_start', 'period_end'], $update);
            }
        });

        return count($rows);
    }
}

<?php

namespace App\Support\Reporting;

use App\Models\Client;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Data through" dates per marketplace, derived from what has actually been ingested.
 * Period presets anchor on the latest date with complete data across a client's marketplaces.
 */
class DataFreshness
{
    /** @var array<int, array<string, string>> */
    private array $cache = [];

    public function __construct(private readonly MetricsRepository $metrics) {}

    /** @return array<string, string> marketplace => Y-m-d */
    public function byMarketplace(Client $client): array
    {
        return $this->cache[$client->id] ??= $this->metrics->dataThroughByMarketplace($client->id);
    }

    /** Earliest "latest day" across the client's marketplaces; yesterday when nothing is loaded. */
    public function anchor(Client $client): string
    {
        $dates = array_intersect_key($this->byMarketplace($client), array_flip($client->marketplaceCodes()));

        return $dates ? min($dates) : Carbon::now($client->timezone)->subDay()->toDateString();
    }

    /** Last successful sync per marketplace (any provider) */
    public function lastSyncAt(Client $client): array
    {
        return DB::table('sync_runs')
            ->where('client_id', $client->id)
            ->where('status', 'succeeded')
            ->whereNotNull('marketplace')
            ->groupBy('marketplace')
            ->selectRaw('marketplace, MAX(finished_at) AS at')
            ->pluck('at', 'marketplace')
            ->all();
    }
}

<?php

namespace App\Services;

use App\Enums\Marketplace;
use App\Http\Resources\ClientResource;
use App\Models\User;
use App\Support\Reporting\DataFreshness;
use App\Support\Reporting\Period;
use Illuminate\Support\Carbon;

class MetaService
{
    public function __construct(private readonly DataFreshness $freshness) {}

    /**
     * GET /meta → MetaResponse. The request has no client, so freshness is computed across the
     * clients the user can access: per marketplace, the earliest "latest day" of any client that
     * sells there (complete for everyone), and dataThrough is the earliest of those.
     */
    public function meta(User $user): array
    {
        $clients = $user->accessibleClientList();
        $through = [];
        $synced = [];
        foreach ($clients as $client) {
            foreach ($this->freshness->byMarketplace($client) as $mp => $date) {
                $through[$mp] = isset($through[$mp]) ? min($through[$mp], $date) : $date;
            }
            foreach ($this->freshness->lastSyncAt($client) as $mp => $at) {
                $synced[$mp] = isset($synced[$mp]) ? max($synced[$mp], (string) $at) : (string) $at;
            }
        }

        $cfg = config('zonalytics.reporting');
        $yesterday = Carbon::now('UTC')->subDay()->toDateString();
        $freshness = [];
        foreach (Marketplace::codes() as $mp) {
            if (! isset($through[$mp])) {
                continue;
            }
            $lag = Period::daysBetween($through[$mp], $yesterday);
            $freshness[] = [
                'marketplace' => $mp,
                'dataThrough' => $through[$mp],
                'lastSyncAt' => isset($synced[$mp])
                    ? Carbon::parse($synced[$mp], 'UTC')->toIso8601ZuluString()
                    : $through[$mp].'T23:59:59Z',
                'status' => $lag >= $cfg['outdated_after_days'] ? 'outdated' : ($lag >= $cfg['stale_after_days'] ? 'stale' : 'fresh'),
            ];
        }

        return [
            'clients' => ClientResource::collection($clients)->resolve(),
            'freshness' => $freshness,
            'dataThrough' => $through ? min($through) : $yesterday,
        ];
    }
}

<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Reference data: the four supported marketplaces and their fixed USD rates. */
class MarketplaceSeeder extends Seeder
{
    public const MARKETPLACES = [
        ['code' => 'US', 'name' => 'United States', 'currency' => 'USD', 'usd_rate' => 1.0],
        ['code' => 'UK', 'name' => 'United Kingdom', 'currency' => 'GBP', 'usd_rate' => 1.27],
        ['code' => 'CA', 'name' => 'Canada', 'currency' => 'CAD', 'usd_rate' => 0.73],
        ['code' => 'AU', 'name' => 'Australia', 'currency' => 'AUD', 'usd_rate' => 0.66],
    ];

    public function run(): void
    {
        $now = now();
        DB::table('marketplaces')->upsert(
            array_map(fn ($m) => $m + ['created_at' => $now, 'updated_at' => $now], self::MARKETPLACES),
            ['code'],
            ['name', 'currency', 'usd_rate', 'updated_at'],
        );
    }
}

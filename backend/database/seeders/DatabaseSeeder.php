<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Reference data is safe everywhere. Demo clients, users and synthetic metrics are only
     * loaded in local/testing environments and only when SEED_DEMO_DATA=true.
     */
    public function run(): void
    {
        $this->call([MarketplaceSeeder::class, AlertRuleSeeder::class]);

        if (app()->environment(['local', 'testing']) && config('zonalytics.demo.enabled')) {
            $this->call(DemoSeeder::class);
        } else {
            $this->command?->info('Demo data skipped (needs APP_ENV=local|testing and SEED_DEMO_DATA=true).');
        }
    }
}

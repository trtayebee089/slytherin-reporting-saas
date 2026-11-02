<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Reference data only (marketplaces and default alert rules). Clients, users and metrics are
     * real: create an admin with `php artisan app:create-admin`, add clients in Settings and import
     * their exports in Data Feeder.
     */
    public function run(): void
    {
        $this->call([MarketplaceSeeder::class, AlertRuleSeeder::class]);
    }
}
